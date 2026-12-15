//go:build linux

package main

// 0.39.0: de Go-agent als daemon: één dienst die blijft draaien (rzsense.service, Type=simple, Restart=always) in plaats
// van een timer die elke minuut een losse ronde start.
//
// De daemon doet zelf de planning: elke minuut op een vaste plek in de minuut (per server verschillend, 0-19 seconden,
// zoals RandomizedDelaySec=20 van de oude timer). Elke ronde draait als apart deelproces ("rzsense shadow --quiet"),
// met een tijdslimiet. Zo begint elke ronde schoon: hangt er een of lekt er geheugen, dan raakt dat de daemon niet, en
// alles wat een ronde doet (proefronde, echte ronde, de afscherming, de eenheden buiten de afscherming) blijft precies
// zoals het was. Loopt een ronde nog, dan slaat de daemon de volgende over.
//
// Bijwerken: is het bestand van de agent vervangen (automatisch of met "rzsense update"), dan stopt de daemon na de
// ronde netjes; systemd start hem meteen opnieuw, nu met de nieuwe versie.
//
// 0.40.0: de daemon is een worker. De rondes lopen in het proces zelf (zoals de Windows-service), met één verbinding naar
// RzSense die open blijft; elke ronde met foutopvang en een tijdslimiet (hangt er een, dan stopt de daemon en start
// systemd hem opnieuw). De systemd-watchdog (Type=notify, WatchdogSec) ziet het als de daemon zelf vastloopt. Doet de
// Go-agent het werk, dan vraagt hij elke paar seconden of er iets klaarstaat (queue.go) en draait hij dan meteen een
// ronde. Met RZSENSE_ROUNDS=process in de instellingen (of in de omgeving) weer elke ronde als apart proces.
//
// Overstappen: bestaande servers hebben een timer (rzsense-shadow.timer). Bij de eerste ronde met deze versie schrijft
// de agent (buiten zijn afscherming, als bijwerken vanuit RzSense aan staat) rzsense.service met dezelfde afscherming,
// zet hem aan en de timer uit. Lukt dat niet, dan blijft de timer. Met de hand: sudo rzsense unit-refresh.

import (
	"context"
	"errors"
	"fmt"
	"hash/fnv"
	"net"
	"os"
	"os/exec"
	"os/signal"
	"path/filepath"
	"runtime"
	"runtime/debug"
	"strings"
	"syscall"
	"time"

	"golang.org/x/sys/unix"
)

const (
	daemonName  = "rzsense.service"
	shadowTimer = "rzsense-shadow.timer"
	// roundLimit: zo lang mag één ronde duren (zoals TimeoutStartSec=5min van de oude dienst)
	roundLimit = 5 * time.Minute
	// stopGrace: bij stoppen mag een lopende ronde nog zo lang afmaken
	stopGrace = 25 * time.Second
)

func daemonUnitPath() string {
	if p := os.Getenv("RZSENSE_TEST_DAEMON_UNIT"); p != "" {
		return p
	}
	return "/etc/systemd/system/" + daemonName
}

// 0.45.1: rzsense.service kan ook van iets anders zijn: de RzSense-container zelf heet via quadlet ook "rzsense"
// (/etc/containers/systemd/rzsense.container, de dienst staat dan in /run/systemd/generator). Een eigen
// /etc/systemd/system/rzsense.service gaat daar vóór en zou de container stoppen en weghalen. Dan nooit de daemon: de
// Go-agent blijft op zijn timer.
var quadletRzsense = []string{"/etc/containers/systemd/rzsense.container", "/usr/share/containers/systemd/rzsense.container"}

// ownDaemonUnit: staat er een daemon-dienst van de Go-agent zelf?
func ownDaemonUnit() bool {
	b, err := os.ReadFile(daemonUnitPath())
	return err == nil && strings.Contains(string(b), "RzSense Go-agent")
}

// foreignDaemon: hoort rzsense.service bij iets anders (bv. de RzSense-container)? Dan blijft de Go-agent eraf.
func foreignDaemon() bool {
	if ownDaemonUnit() {
		return false
	}
	if _, err := os.Stat(daemonUnitPath()); err == nil {
		return true // een rzsense.service die niet van ons is
	}
	if os.Getenv("RZSENSE_TEST_DAEMON_UNIT") != "" {
		return os.Getenv("RZSENSE_TEST_FOREIGN") == "1"
	}
	for _, q := range quadletRzsense {
		if _, err := os.Stat(q); err == nil {
			return true
		}
	}
	if !haveCmd("systemctl") {
		return false
	}
	out, _ := exec.Command("systemctl", "show", "-p", "LoadState", "--value", daemonName).Output()
	return strings.TrimSpace(string(out)) == "loaded"
}

// daemonActive: draait de daemon van de Go-agent? known = systemd is er. Een rzsense.service van iets anders telt niet.
func daemonActive() (active, known bool) {
	active, known = systemctlActive(daemonName)
	if active && foreignDaemon() {
		return false, known
	}
	return active, known
}

// daemonOffset: de vaste plek in de minuut voor deze server (0-19 seconden), zodat niet alle servers tegelijk sturen
func daemonOffset(host string) time.Duration {
	h := fnv.New32a()
	_, _ = h.Write([]byte(host))
	return time.Duration(h.Sum32()%20) * time.Second
}

// nextRound: het eerstvolgende begin na now (elke "every", op "off" na het begin van de periode)
func nextRound(now time.Time, every, off time.Duration) time.Time {
	t := now.Truncate(every).Add(off)
	for !t.After(now) {
		t = t.Add(every)
	}
	return t
}

// daemonLoop: de planning. round draait één ronde (met zijn eigen tijdslimiet); kick vraagt meteen een ronde (snel
// vragen: er staat iets klaar); beat wordt elke 20 seconden aangeroepen vanuit de lus zelf (de systemd-watchdog: zo is
// zeker dat de lus nog loopt); stop zegt na een ronde of de daemon moet stoppen (nieuwe versie, te veel geheugen).
// Geeft terug waarom hij stopte: "" (ctx klaar) of de reden van stop.
func daemonLoop(ctx context.Context, every, off time.Duration, kick <-chan struct{}, beat func(), round func(ctx context.Context), stop func() string) string {
	t := time.NewTimer(time.Until(nextRound(time.Now(), every, off)))
	defer t.Stop()
	hb := time.NewTicker(20 * time.Second)
	defer hb.Stop()
	done := make(chan struct{}, 1)
	busy := false
	start := func() {
		busy = true
		go func() {
			defer func() { done <- struct{}{} }()
			round(ctx)
		}()
	}
	for {
		select {
		case <-ctx.Done():
			if busy {
				// een lopende ronde mag nog even afmaken (round stopt hem zelf na stopGrace)
				<-done
			}
			return ""
		case <-hb.C:
			if beat != nil {
				beat()
			}
		case <-kick:
			if !busy {
				start()
			}
		case <-t.C:
			if !busy {
				start()
			}
			t.Reset(time.Until(nextRound(time.Now(), every, off)))
		case <-done:
			busy = false
			if why := stop(); why != "" {
				return why
			}
		}
	}
}

// runRoundChild: één ronde als deelproces ("rzsense shadow --quiet"), met tijdslimiet. Bij stoppen van de daemon krijgt
// hij SIGTERM en nog stopGrace om af te maken.
func runRoundChild(ctx context.Context, self string) {
	start := time.Now()
	cmd := exec.Command(self, "shadow", "--quiet")
	cmd.Env = os.Environ() // NOTIFY_SOCKET en WATCHDOG_* zijn bij het starten van de daemon al weggehaald
	var out tailBuf
	cmd.Stdout, cmd.Stderr = &out, &out
	// Eigen procesgroep: stoppen raakt de hele ronde (ook wat die startte), en Wait wacht niet eindeloos op de uitvoer
	cmd.SysProcAttr = &syscall.SysProcAttr{Setpgid: true}
	cmd.WaitDelay = 5 * time.Second
	stamp := start.Format("2006-01-02 15:04:05")
	if err := cmd.Start(); err != nil {
		writeState("daemon.last", stamp+" ✘ ronde niet gestart: "+err.Error())
		fmt.Fprintln(os.Stderr, "✘ ronde niet gestart:", err)
		return
	}
	wait := make(chan error, 1)
	dState.roundStart()
	defer func() { dState.roundEnd(strings.Contains(readState("daemon.last"), "✔"), ""); writeDaemonSnap() }()
	go func() { wait <- cmd.Wait() }()
	limit := time.NewTimer(roundLimit)
	defer limit.Stop()
	var err error
	why := ""
	select {
	case err = <-wait:
	case <-limit.C:
		why = fmt.Sprintf("na %s afgebroken", roundLimit)
		_ = syscall.Kill(-cmd.Process.Pid, syscall.SIGTERM)
		err = waitOrKill(cmd, wait, 10*time.Second)
	case <-ctx.Done():
		why = "afgebroken (de dienst stopt)"
		_ = syscall.Kill(-cmd.Process.Pid, syscall.SIGTERM)
		err = waitOrKill(cmd, wait, stopGrace)
	}
	secs := time.Since(start).Round(time.Second)
	if err == nil && why == "" {
		writeState("daemon.last", fmt.Sprintf("%s ✔ ronde klaar in %s", stamp, secs))
		return
	}
	msg := why
	if msg == "" {
		msg = err.Error()
	}
	if l := out.last(); l != "" {
		msg += ": " + l
	}
	writeState("daemon.last", fmt.Sprintf("%s ✘ ronde %s", stamp, cutRunes(msg, 300)))
	fmt.Fprintln(os.Stderr, "✘ ronde", cutRunes(msg, 300))
}

func waitOrKill(cmd *exec.Cmd, wait <-chan error, grace time.Duration) error {
	select {
	case err := <-wait:
		return err
	case <-time.After(grace):
		_ = syscall.Kill(-cmd.Process.Pid, syscall.SIGKILL)
		return <-wait
	}
}

// tailBuf: houdt alleen de laatste 4 KB uitvoer van een ronde vast (voor de melding bij een fout)
type tailBuf struct{ b []byte }

func (t *tailBuf) Write(p []byte) (int, error) {
	t.b = append(t.b, p...)
	if len(t.b) > 4096 {
		t.b = t.b[len(t.b)-4096:]
	}
	return len(p), nil
}

func (t *tailBuf) last() string {
	ls := strings.Split(strings.TrimSpace(string(t.b)), "\n")
	return strings.TrimSpace(ls[len(ls)-1])
}

// daemonKick: meteen een ronde vragen (bv. na een verzoek om de verbinding te testen); nil buiten de daemon
var daemonKick chan<- struct{}

func kickNow() {
	if daemonKick == nil {
		return
	}
	select {
	case daemonKick <- struct{}{}:
	default:
	}
}

// roundInProc: één ronde in het proces zelf (zoals "rzsense shadow --quiet"), met foutopvang
func roundInProc() (rc int, msg string) {
	defer func() {
		if r := recover(); r != nil {
			rc, msg = 2, fmt.Sprintf("fout in de ronde: %v", r)
			fmt.Fprintln(os.Stderr, "✘", msg)
		}
	}()
	release, ok := roundLock()
	if !ok {
		return 0, "overgeslagen (er liep al een ronde)"
	}
	defer release()
	resetRoundState()
	if modeActive() {
		return cmdRun(true), ""
	}
	return cmdShadow(true), ""
}

// resetRoundState: wat een ronde onthoudt tot na het versturen, leeg aan het begin van elke ronde (in het proces zelf)
func resetRoundState() {
	lastVia = ""
	sentHbFiles = nil
	sentPkgsHash = ""
	sentPkgID = ""
	sentIds = idsRun{}
	sentAct = false
	sentEdr = edrRun{}
}

// runRoundWorker: een ronde in het proces, met tijdslimiet. Hangt hij, dan stopt de daemon (systemd start hem opnieuw):
// een vastgelopen ronde in het proces zelf kun je niet afbreken.
func runRoundWorker(ctx context.Context) {
	start := time.Now()
	stamp := start.Format("2006-01-02 15:04:05")
	type res struct {
		rc  int
		msg string
	}
	done := make(chan res, 1)
	dState.roundStart()
	go func() {
		rc, msg := roundInProc()
		done <- res{rc, msg}
	}()
	limit := time.NewTimer(roundLimit)
	defer limit.Stop()
	select {
	case r := <-done:
		dState.roundEnd(r.rc == 0, r.msg)
		secs := time.Since(start).Round(100 * time.Millisecond)
		if r.rc == 0 {
			writeState("daemon.last", fmt.Sprintf("%s ✔ ronde klaar in %s%s", stamp, secs, map[bool]string{true: " (" + r.msg + ")", false: ""}[r.msg != ""]))
		} else {
			m := r.msg
			if m == "" {
				m = lineOne(readState("shadow.last"))
			}
			writeState("daemon.last", fmt.Sprintf("%s ✘ ronde mislukt na %s: %s", stamp, secs, cutRunes(m, 300)))
		}
	case <-limit.C:
		writeState("daemon.last", fmt.Sprintf("%s ✘ ronde na %s afgebroken: de daemon start opnieuw", stamp, roundLimit))
		fmt.Fprintf(os.Stderr, "✘ ronde hangt (langer dan %s): opnieuw starten\n", roundLimit)
		os.Exit(3) // systemd (Restart=always) start de daemon opnieuw
	case <-ctx.Done():
		select {
		case <-done:
		case <-time.After(stopGrace):
			writeState("daemon.last", stamp+" ✘ ronde afgebroken (de dienst stopt)")
		}
	}
	debug.FreeOSMemory() // tussen de rondes zo weinig mogelijk geheugen vasthouden
	writeDaemonSnap()
}

func lineOne(s string) string {
	if i := strings.IndexByte(s, '\n'); i >= 0 {
		return s[:i]
	}
	return s
}

// sdNotify: een bericht aan systemd (Type=notify): READY=1, WATCHDOG=1, STOPPING=1. Zonder NOTIFY_SOCKET niets.
func sdNotify(sock, state string) bool {
	if sock == "" {
		return false
	}
	if sock[0] == '@' {
		sock = "\x00" + sock[1:]
	}
	conn, err := net.DialUnix("unixgram", nil, &net.UnixAddr{Name: sock, Net: "unixgram"})
	if err != nil {
		return false
	}
	defer conn.Close()
	_, err = conn.Write([]byte(state))
	return err == nil
}

// roundsAsProcess: elke ronde als apart proces (RZSENSE_ROUNDS=process), zoals 0.39.0
func roundsAsProcess() bool {
	if os.Getenv("RZSENSE_ROUNDS") == "process" {
		return true
	}
	conf, _ := agentConf()
	return conf["RZSENSE_ROUNDS"] == "process"
}

// pollLoop: doet de Go-agent het werk, dan elke paar seconden vragen of er iets klaarstaat; zo ja, kick
func pollLoop(ctx context.Context, off time.Duration, kick chan<- struct{}) {
	last := ""
	note := func(s string) {
		if s != last { // alleen bij een verandering naar schijf
			last = s
			writeState("poll.last", time.Now().Format("2006-01-02 15:04:05")+" "+s)
		}
	}
	for {
		every := pollEvery()
		dState.mu.Lock()
		dState.pollEvery = every
		dState.mu.Unlock()
		wait := every
		if wait <= 0 {
			wait = time.Minute // uit: af en toe kijken of RzSense het weer aanzet
		}
		select {
		case <-ctx.Done():
			return
		case <-time.After(time.Until(nextRound(time.Now(), wait, off%wait))):
		}
		if every <= 0 || !modeActive() {
			continue
		}
		c, err := loadBashConfig()
		if err != nil {
			continue
		}
		goNow, why, err := pollOnce(c, "linux")
		switch {
		case err != nil:
			note("✘ " + cutRunes(err.Error(), 120))
			dState.pollNote("✘ "+cutRunes(err.Error(), 120), false)
		case goNow:
			note("→ meteen een ronde (" + why + ")")
			dState.pollNote("→ meteen een ronde ("+why+")", true)
			last = "" // de volgende "niets" weer opschrijven
			select {
			case kick <- struct{}{}:
			default:
			}
		default:
			note("✔ niets klaar")
			dState.pollNote("niets klaar", false)
		}
	}
}

// cmdDaemon: "rzsense daemon" (de dienst rzsense.service)
func cmdDaemon() int {
	self, err := os.Executable()
	if err != nil {
		fmt.Fprintln(os.Stderr, "✘ eigen bestand niet gevonden:", err)
		return 1
	}
	if r, err := filepath.EvalSymlinks(self); err == nil {
		self = r
	}
	// systemd: alleen de daemon zelf praat met systemd, niet wat hij start
	sock := os.Getenv("NOTIFY_SOCKET")
	for _, k := range []string{"NOTIFY_SOCKET", "WATCHDOG_USEC", "WATCHDOG_PID"} {
		_ = os.Unsetenv(k)
	}
	// Zo lang hij draait, de timer uit (anders twee rondes per minuut); systemd doet dat zelf, buiten de afscherming
	if active, _ := systemctlActive(shadowTimer); active {
		_, _ = run(30*time.Second, "systemctl", "disable", "--now", shadowTimer)
	}
	if m := hbRelink(setupBin); m != "" { // 0.55.0: een kapotte rzmon-hb (na het opruimen van de bash-agent) herstellen
		logf("rzmon-hb: %s", m)
	}
	ctx, cancel := signal.NotifyContext(context.Background(), syscall.SIGTERM, syscall.SIGINT)
	defer cancel()
	host, _ := os.Hostname()
	stamp := exeStamp(self)
	off := daemonOffset(host)
	worker := !roundsAsProcess()
	kind := "worker (rondes in het proces, één verbinding)"
	round := runRoundWorker
	if !worker {
		kind = "elke ronde een apart proces"
		round = func(ctx context.Context) { runRoundChild(ctx, self) }
	}
	fmt.Printf("rzsense %s gestart als daemon: %s, elke minuut een ronde (op %ds)\n", Version, kind, int(off.Seconds()))
	writeState("daemon.start", time.Now().Format("2006-01-02 15:04:05")+" "+Version)
	writeState("daemon.kind", kind)
	dState.mu.Lock()
	dState.started, dState.kind, dState.next = time.Now(), kind, nextRound(time.Now(), time.Minute, off)
	dState.mu.Unlock()
	goMemSoft() // 0.49.0: grenzen (limits_linux.go)
	applyLimits()
	kick := make(chan struct{}, 1)
	daemonKick = kick
	go pollLoop(ctx, off, kick)
	writeDaemonSnap()
	sdNotify(sock, "READY=1\nSTATUS=elke minuut een ronde")
	why := daemonLoop(ctx, time.Minute, off, kick, func() {
		sdNotify(sock, "WATCHDOG=1")
		dState.mu.Lock()
		dState.next = nextRound(time.Now(), time.Minute, off)
		dState.mu.Unlock()
		writeDaemonSnap() // 0.41.0: de stand voor rzsense status
	}, round, func() string {
		applyLimits() // 0.49.0: veranderd in RzSense of in het instellingenbestand? Dan meteen
		if s := exeStamp(self); s != "" && s != stamp {
			return "nieuwe versie van de agent"
		}
		var m runtime.MemStats
		runtime.ReadMemStats(&m)
		if m.Sys > memLimit {
			return fmt.Sprintf("te veel geheugen (%d MB)", m.Sys>>20)
		}
		return ""
	})
	sdNotify(sock, "STOPPING=1")
	if why != "" {
		// systemd (Restart=always) start de daemon meteen opnieuw, nu met het nieuwe bestand
		fmt.Println("rzsense: opnieuw starten:", why)
		return 0
	}
	if modeActive() { // 0.43.0: RzSense laten weten dat de daemon netjes stopt ("Stopped")
		if c, err := loadBashConfig(); err == nil {
			sendBye(c, "linux")
		}
	}
	fmt.Println("rzsense: gestopt")
	return 0
}

// roundLock: niet twee rondes tegelijk (bij het overstappen van timer naar daemon, of een ronde met de hand)
func roundLock() (release func(), ok bool) {
	p := filepath.Join(dataDir(), "round.lock")
	f, err := os.OpenFile(p, os.O_CREATE|os.O_RDWR, 0o600)
	if err != nil {
		return func() {}, true // geen slot mogelijk: gewoon doorgaan, zoals vroeger
	}
	if err := unix.Flock(int(f.Fd()), unix.LOCK_EX|unix.LOCK_NB); err != nil {
		f.Close()
		if errors.Is(err, unix.EWOULDBLOCK) {
			return func() {}, false
		}
		return func() {}, true
	}
	return func() { _ = unix.Flock(int(f.Fd()), unix.LOCK_UN); f.Close() }, true
}

// ---------------------------------------------------------------- overstappen van de timer naar de daemon

// daemonUnitFrom: rzsense.service met dezelfde afscherming als de proefdienst (rzsense-shadow.service)
func daemonUnitFrom(shadow, bin string) string {
	keep := []string{}
	for _, l := range strings.Split(shadow, "\n") {
		l = strings.TrimSpace(l)
		for _, k := range []string{"NoNewPrivileges=", "ProtectSystem=", "ProtectHome=", "ReadWritePaths=", "PrivateTmp=", "Nice="} {
			if strings.HasPrefix(l, k) {
				keep = append(keep, l)
			}
		}
	}
	if len(keep) == 0 { // onbekende dienst: de strenge afscherming van install-rzsense.sh
		keep = []string{"Nice=10", "PrivateTmp=yes", "NoNewPrivileges=yes", "ProtectSystem=strict", "ProtectHome=read-only",
			"ReadWritePaths=" + dataDir() + " /usr/local/bin /var/lib/rzmon-agent -/var/cache/rzmon-agent"}
	}
	return `[Unit]
Description=RzSense Go-agent (daemon): elke minuut een ronde
After=network-online.target
Wants=network-online.target
StartLimitIntervalSec=0

[Service]
Type=notify
NotifyAccess=main
WatchdogSec=120
ExecStart=` + bin + ` daemon
Restart=always
RestartSec=10
KillMode=mixed
TimeoutStopSec=45
` + strings.Join(keep, "\n") + `

[Install]
WantedBy=multi-user.target
`
}

// unitNotify: een daemon-dienst van 0.39.0 (Type=simple) krijgt de systemd-watchdog (0.40.0). ok = er verandert iets.
func unitNotify(s string) (string, bool) {
	if !strings.Contains(s, "Description=RzSense Go-agent (daemon)") || !strings.Contains(s, "\nType=simple\n") {
		return s, false
	}
	return strings.Replace(s, "\nType=simple\n", "\nType=notify\nNotifyAccess=main\nWatchdogSec=120\n", 1), true
}

// toDaemon: de daemon neerzetten en aanzetten, de timer uit. changed = er is overgestapt.
func toDaemon() (changed bool, err error) {
	if _, err := os.Stat(daemonUnitPath()); err == nil {
		return false, nil // er is al een daemon
	}
	if foreignDaemon() {
		return false, nil // 0.45.1: rzsense.service is van iets anders (de RzSense-container): de timer blijft
	}
	shadow, err := os.ReadFile(unitPath())
	if err != nil {
		return false, nil // geen proefdienst (cron of geen systemd): niets te doen
	}
	bin := "/usr/local/bin/rzsense"
	if self, err := os.Executable(); err == nil && os.Getenv("RZSENSE_TEST_DAEMON_UNIT") != "" {
		bin = self
	}
	p := daemonUnitPath()
	tmp := filepath.Join(filepath.Dir(p), ".rzsense.service.new")
	if err := os.WriteFile(tmp, []byte(daemonUnitFrom(string(shadow), bin)), 0o644); err != nil {
		return false, err
	}
	if err := os.Rename(tmp, p); err != nil {
		_ = os.Remove(tmp)
		return false, err
	}
	if os.Getenv("RZSENSE_TEST_DAEMON_UNIT") != "" {
		return true, nil
	}
	_, _ = run(30*time.Second, "systemctl", "daemon-reload")
	if out, rc := stdoutOf(30*time.Second, "systemctl", "enable", daemonName); rc != 0 {
		_ = os.Remove(p)
		_, _ = run(30*time.Second, "systemctl", "daemon-reload")
		return false, fmt.Errorf("systemctl enable %s: %s", daemonName, strings.TrimSpace(out))
	}
	// Eerst de timer uit (een lopende ronde mag uitlopen), dan de daemon starten (zonder te wachten: deze ronde loopt nog)
	_, _ = run(30*time.Second, "systemctl", "disable", "--now", shadowTimer)
	if out, rc := stdoutOf(30*time.Second, "systemctl", "start", "--no-block", daemonName); rc != 0 {
		// terug naar de timer
		_, _ = run(30*time.Second, "systemctl", "disable", daemonName)
		_ = os.Remove(p)
		_, _ = run(30*time.Second, "systemctl", "daemon-reload")
		_, _ = run(30*time.Second, "systemctl", "enable", "--now", shadowTimer)
		return false, fmt.Errorf("systemctl start %s: %s", daemonName, strings.TrimSpace(out))
	}
	return true, nil
}

// daemonWanted: hoort deze server over te stappen? (systemd, een proefdienst en nog geen daemon)
func daemonWanted() bool {
	if _, err := os.Stat(daemonUnitPath()); err == nil {
		return false
	}
	if foreignDaemon() {
		return false
	}
	_, err := os.Stat(unitPath())
	return err == nil
}

// schedText: hoe de rondes gepland worden, voor status en de zelftest. ok = er is een planning.
func schedText() (string, bool) {
	if active, known := daemonActive(); known && active {
		return daemonName + " (daemon, elke minuut een ronde)", true
	}
	if active, _ := systemctlActive(shadowTimer); active {
		return shadowTimer + " (timer, elke minuut een ronde)", true
	}
	if _, err := os.Stat("/etc/cron.d/rzsense-shadow"); err == nil {
		return "cronjob /etc/cron.d/rzsense-shadow (elke minuut)", true
	}
	return "geen daemon, timer of cronjob", false
}

// schedUnit: de systemd-eenheid waarin de rondes lopen (voor het log)
func schedUnit() string {
	if active, _ := daemonActive(); active {
		return daemonName
	}
	return "rzsense-shadow.service"
}
