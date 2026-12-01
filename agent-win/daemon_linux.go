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
// Overstappen: bestaande servers hebben een timer (rzsense-shadow.timer). Bij de eerste ronde met deze versie schrijft
// de agent (buiten zijn afscherming, als bijwerken vanuit RzSense aan staat) rzsense.service met dezelfde afscherming,
// zet hem aan en de timer uit. Lukt dat niet, dan blijft de timer. Met de hand: sudo rzsense unit-refresh.

import (
	"context"
	"errors"
	"fmt"
	"hash/fnv"
	"os"
	"os/exec"
	"os/signal"
	"path/filepath"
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

// daemonLoop: de planning. round draait één ronde (met zijn eigen tijdslimiet); stop zegt na een ronde of de daemon
// moet stoppen (nieuwe versie). Geeft terug waarom hij stopte: "" (ctx klaar) of de reden van stop.
func daemonLoop(ctx context.Context, every, off time.Duration, round func(ctx context.Context), stop func() string) string {
	t := time.NewTimer(time.Until(nextRound(time.Now(), every, off)))
	defer t.Stop()
	done := make(chan struct{}, 1)
	busy := false
	for {
		select {
		case <-ctx.Done():
			if busy {
				// een lopende ronde mag nog even afmaken (round stopt hem zelf na stopGrace)
				<-done
			}
			return ""
		case <-t.C:
			if !busy {
				busy = true
				go func() {
					defer func() { done <- struct{}{} }()
					round(ctx)
				}()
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
	cmd.Env = os.Environ()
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

// exeStamp: om te zien of het bestand van de agent vervangen is (bijwerken)
func exeStamp(p string) string {
	st, err := os.Stat(p)
	if err != nil {
		return ""
	}
	return fmt.Sprintf("%d/%d", st.Size(), st.ModTime().UnixNano())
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
	// Zo lang hij draait, de timer uit (anders twee rondes per minuut); systemd doet dat zelf, buiten de afscherming
	if active, _ := systemctlActive(shadowTimer); active {
		_, _ = run(30*time.Second, "systemctl", "disable", "--now", shadowTimer)
	}
	ctx, cancel := signal.NotifyContext(context.Background(), syscall.SIGTERM, syscall.SIGINT)
	defer cancel()
	host, _ := os.Hostname()
	stamp := exeStamp(self)
	fmt.Printf("rzsense %s gestart als daemon: elke minuut een ronde (op %ds)\n", Version, int(daemonOffset(host).Seconds()))
	writeState("daemon.start", time.Now().Format("2006-01-02 15:04:05")+" "+Version)
	why := daemonLoop(ctx, time.Minute, daemonOffset(host), func(ctx context.Context) { runRoundChild(ctx, self) }, func() string {
		if s := exeStamp(self); s != "" && s != stamp {
			return "nieuwe versie van de agent"
		}
		return ""
	})
	if why != "" {
		// systemd (Restart=always) start de daemon meteen opnieuw, nu met het nieuwe bestand
		fmt.Println("rzsense: opnieuw starten:", why)
		return 0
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
Type=simple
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

// toDaemon: de daemon neerzetten en aanzetten, de timer uit. changed = er is overgestapt.
func toDaemon() (changed bool, err error) {
	if _, err := os.Stat(daemonUnitPath()); err == nil {
		return false, nil // er is al een daemon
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
	_, err := os.Stat(unitPath())
	return err == nil
}

// schedText: hoe de rondes gepland worden, voor status en de zelftest. ok = er is een planning.
func schedText() (string, bool) {
	if active, known := systemctlActive(daemonName); known && active {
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
	if active, _ := systemctlActive(daemonName); active {
		return daemonName
	}
	return "rzsense-shadow.service"
}
