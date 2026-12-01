//go:build linux

package main

// 0.41.0: inzicht in de worker. De daemon schrijft elke 20 seconden daemon.json in zijn datamap (alleen voor root): welke
// workers er lopen, de verbindingen met RzSense, de laatste TLS-handdruk en de laatste controle van de versleuteling.
// "rzsense status" leest dat; "rzsense connect" test de verbinding live per adres; "rzsense test" loopt alles na
// (verbinding, hash en handtekening van het eigen bestand, testlijst, rechten, systemd). De kern gaat mee in het rapport
// (onderdeel "daemon"), voor het overzicht in de Agent Manager. Geen extra poort of socket: niets van buiten bereikbaar.

import (
	"crypto/sha1"
	"crypto/sha256"
	"crypto/tls"
	"crypto/x509"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"net"
	"net/http"
	"net/url"
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"sync"
	"time"
)

// ---------------------------------------------------------------- de stand van de daemon

type daemonState struct {
	mu        sync.Mutex
	started   time.Time
	kind      string
	rounds    int64
	fails     int64
	lastStart time.Time
	lastDur   time.Duration
	lastOK    bool
	lastMsg   string
	busy      bool
	next      time.Time
	pollEvery time.Duration
	pollAt    time.Time
	pollState string
	pollN     int64
	pollKicks int64
}

var dState = &daemonState{}

func (d *daemonState) roundStart() {
	d.mu.Lock()
	d.busy, d.lastStart = true, time.Now()
	d.mu.Unlock()
}

func (d *daemonState) roundEnd(ok bool, msg string) {
	d.mu.Lock()
	d.busy, d.lastDur, d.lastOK, d.lastMsg = false, time.Since(d.lastStart), ok, msg
	d.rounds++
	if !ok {
		d.fails++
	}
	d.mu.Unlock()
}

func (d *daemonState) pollNote(state string, kicked bool) {
	d.mu.Lock()
	d.pollAt, d.pollState = time.Now(), state
	d.pollN++
	if kicked {
		d.pollKicks++
	}
	d.mu.Unlock()
}

// daemonSnap: de stand voor daemon.json en het rapport
func daemonSnap() map[string]any {
	d := dState
	d.mu.Lock()
	defer d.mu.Unlock()
	var m runtime.MemStats
	runtime.ReadMemStats(&m)
	unix := func(t time.Time) int64 {
		if t.IsZero() {
			return 0
		}
		return t.Unix()
	}
	watch := "uit"
	if active, known := systemctlActive(watchUnit); known && active {
		watch = "actief"
	}
	return map[string]any{
		"at": time.Now().Unix(), "pid": os.Getpid(), "version": Version, "started": unix(d.started), "kind": d.kind,
		"mem_mb": m.Sys >> 20, "goroutines": runtime.NumGoroutine(), "work": map[bool]string{true: "active", false: "shadow"}[modeActive()],
		"rounds": map[string]any{"n": d.rounds, "fails": d.fails, "last": unix(d.lastStart), "ms": d.lastDur.Milliseconds(), "ok": d.lastOK,
			"msg": d.lastMsg, "busy": d.busy, "next": unix(d.next)},
		"poll":   map[string]any{"every": int(d.pollEvery.Seconds()), "last": unix(d.pollAt), "state": d.pollState, "n": d.pollN, "kicks": d.pollKicks},
		"watch":  watch,
		"conns":  connSnapshot(),
		"queue":  queueLen(),
		"exe":    selfSHA(),
		"arch":   goArch(),
		"remote": readState("update.last"),
	}
}

func daemonSnapPath() string { return filepath.Join(dataDir(), "daemon.json") }

func writeDaemonSnap() {
	b, err := json.Marshal(daemonSnap())
	if err != nil {
		return
	}
	tmp := daemonSnapPath() + ".tmp"
	if os.WriteFile(tmp, b, 0o600) == nil {
		_ = os.Rename(tmp, daemonSnapPath())
	}
}

// readDaemonSnap: de laatste stand van de daemon (nil als er geen is of hij ouder is dan 2 minuten)
func readDaemonSnap() map[string]any {
	b, err := os.ReadFile(daemonSnapPath())
	if err != nil {
		return nil
	}
	var m map[string]any
	if json.Unmarshal(b, &m) != nil {
		return nil
	}
	if at, _ := m["at"].(float64); time.Now().Unix()-int64(at) > 120 {
		m["stale"] = true
	}
	return m
}

var (
	selfMu    sync.Mutex
	selfStamp string
	selfHash  string
)

// selfSHA: SHA-256 van het eigen bestand (opnieuw berekend als het bestand veranderd is)
func selfSHA() string {
	p, err := os.Executable()
	if err != nil {
		return ""
	}
	if r, err := filepath.EvalSymlinks(p); err == nil {
		p = r
	}
	st := exeStamp(p)
	selfMu.Lock()
	defer selfMu.Unlock()
	if st != "" && st == selfStamp {
		return selfHash
	}
	b, err := os.ReadFile(p)
	if err != nil {
		return ""
	}
	sum := sha256.Sum256(b)
	selfStamp, selfHash = st, hex.EncodeToString(sum[:])
	return selfHash
}

// daemonReport: het onderdeel "daemon" van het rapport (uit het proces zelf, of uit daemon.json)
func daemonReport() map[string]any {
	if dState.kind != "" {
		return daemonSnap()
	}
	if m := readDaemonSnap(); m != nil {
		m["exe"] = selfSHA()
		return m
	}
	return nil
}

// ---------------------------------------------------------------- rzsense connect

type probeLine struct {
	K      string `json:"k"`
	OK     string `json:"ok"` // ok, warn, bad, info
	Label  string `json:"label"`
	Detail string `json:"detail"`
}

type probeAddr struct {
	Role  string      `json:"role"`
	URL   string      `json:"url"`
	Lines []probeLine `json:"lines"`
}

// probe: één adres live nalopen: DNS, TCP, TLS, certificaat, vingerafdruk, versleuteling en de klok
func probe(c *Config, role, base, pin string) probeAddr {
	out := probeAddr{Role: role, URL: base}
	add := func(k, ok, label, detail string) {
		out.Lines = append(out.Lines, probeLine{k, ok, label, detail})
	}
	u, err := url.Parse(base)
	if err != nil || u.Hostname() == "" {
		add("url", "bad", "Adres", "ongeldig adres")
		return out
	}
	host := u.Hostname()
	addr := addrOf(base)
	// DNS
	if net.ParseIP(host) == nil {
		ips, err := net.LookupHost(host)
		if err != nil {
			add("dns", "bad", "DNS", err.Error())
			return out
		}
		add("dns", "ok", "DNS", strings.Join(ips, ", "))
	} else {
		add("dns", "ok", "IP", host)
	}
	// TCP
	t0 := time.Now()
	conn, err := net.DialTimeout("tcp", addr, 5*time.Second)
	if err != nil {
		add("tcp", "bad", "TCP", err.Error())
		return out
	}
	add("tcp", "ok", "TCP", fmt.Sprintf("%s in %d ms", addr, time.Since(t0).Milliseconds()))
	// TLS en certificaat
	if u.Scheme == "https" {
		tc := tls.Client(conn, &tls.Config{InsecureSkipVerify: true, ServerName: host, MinVersion: tls.VersionTLS12}) // hieronder zelf gecontroleerd
		_ = tc.SetDeadline(time.Now().Add(10 * time.Second))
		if err := tc.Handshake(); err != nil {
			add("tls", "bad", "TLS", err.Error())
			conn.Close()
			return out
		}
		cs := tc.ConnectionState()
		tc.Close()
		add("tls", "ok", "TLS", tls.VersionName(cs.Version)+" · "+tls.CipherSuiteName(cs.CipherSuite))
		if len(cs.PeerCertificates) > 0 {
			cert := cs.PeerCertificates[0]
			days := int(time.Until(cert.NotAfter).Hours() / 24)
			st := "ok"
			if days < 0 {
				st = "bad"
			} else if days < 14 {
				st = "warn"
			}
			add("cert", st, "Certificaat", fmt.Sprintf("%s · uitgever %s · geldig tot %s (nog %d dagen)", certName(cert.Subject.CommonName, cert.DNSNames),
				certName(cert.Issuer.CommonName, nil), cert.NotAfter.Format("2 Jan 2006"), days))
			if pin != "" {
				sum := sha256.Sum256(cert.RawSubjectPublicKeyInfo)
				got := base64.StdEncoding.EncodeToString(sum[:])
				if strings.Contains(";"+pin+";", ";sha256//"+got+";") || strings.Contains(pin, "sha256//"+got) {
					add("pin", "ok", "Vingerafdruk", "sha256//"+got[:4]+"…"+got[len(got)-4:]+" komt overeen met de vastgezette vingerafdruk")
				} else {
					add("pin", "bad", "Vingerafdruk", "sha256//"+got[:4]+"…"+got[len(got)-4:]+" komt NIET overeen met de vastgezette vingerafdruk")
				}
			} else {
				inter := x509.NewCertPool()
				for _, ic := range cs.PeerCertificates[1:] {
					inter.AddCert(ic)
				}
				if _, err := cert.Verify(x509.VerifyOptions{DNSName: host, Intermediates: inter}); err != nil {
					add("pin", "bad", "Certificaat vertrouwd", err.Error())
				} else {
					add("pin", "ok", "Certificaat vertrouwd", "geldig voor "+host+" (gewone controle, geen vastgezette vingerafdruk)")
				}
			}
		}
	} else {
		conn.Close()
		add("tls", "warn", "TLS", "geen https: het verkeer zelf is niet versleuteld (de rapporten wel, met de eigen sleutel)")
	}
	// Versleuteling: een klein, versleuteld verzoek; het antwoord moet ondertekend zijn met de eigen sleutel
	if c.Key == "" {
		add("seal", "bad", "Versleuteling", "geen eigen sleutel")
		return out
	}
	plain, _ := json.Marshal(map[string]any{"poll": 1, "go": true, "os": "linux", "agent_version": Version, "tests_rev": readState("tests.rev")})
	env, nonce, err := seal(plain, c.Key, time.Now())
	if err != nil {
		add("seal", "bad", "Versleuteling", err.Error())
		return out
	}
	t1 := time.Now()
	r, err := call(base, pin, "POST", "agent", env, map[string]string{"X-Agent-Key": keyID(c.Key)}, 10*time.Second)
	switch {
	case err != nil:
		add("seal", "bad", "Versleuteling", err.Error())
		return out
	case r.Code == 503 && role == "reserve":
		add("seal", "info", "Versleuteling", "de reserve is in stand-by (503): dat hoort zo; hij neemt pas over als de hoofdserver weg is")
	case r.Code != 200 || !isSealed(r.Body):
		add("seal", "bad", "Versleuteling", fmt.Sprintf("HTTP %d: %s", r.Code, shortErr(r.Body)))
	default:
		if _, err := openReply(r.Body, c.Key, nonce, time.Now()); err != nil {
			add("seal", "bad", "Versleuteling", err.Error())
		} else {
			add("seal", "ok", "Versleuteling", fmt.Sprintf("eigen sleutel (ID %s…) · antwoord ondertekend, nonce klopt · %d ms", keyID(c.Key)[:6], time.Since(t1).Milliseconds()))
		}
	}
	if r != nil && r.Date != "" {
		if t, err := http.ParseTime(r.Date); err == nil {
			skew := time.Since(t).Seconds()
			if skew < 0 {
				skew = -skew
			}
			st := "ok"
			if skew > 120 {
				st = "warn"
			}
			if skew > 300 {
				st = "bad"
			}
			add("clock", st, "Klok", fmt.Sprintf("%.0f s verschil met RzSense (grens 300 s)", skew))
		}
	}
	return out
}

func certName(cn string, dns []string) string {
	if cn != "" {
		return cn
	}
	if len(dns) > 0 {
		return dns[0]
	}
	return "?"
}

// connectAll: alle adressen (hoofdadres, tweede adres, reserve)
func connectAll(c *Config) []probeAddr {
	var out []probeAddr
	if c.URL != "" {
		p := probe(c, "main", c.URL, c.Pin)
		if name, ip, err := checkAgent(c); err == nil {
			p.Lines = append(p.Lines, probeLine{"host", "ok", "RzSense", fmt.Sprintf("herkent deze server als %q (vanaf %s)", name, ip)})
		} else {
			d, _ := explain(err)
			p.Lines = append(p.Lines, probeLine{"host", "bad", "RzSense", d})
		}
		out = append(out, p)
	}
	if c.URLFallback != "" {
		out = append(out, probe(c, "fallback", c.URLFallback, c.PinFallback))
	}
	if ru, rpin := reserveURL(c); ru != "" {
		out = append(out, probe(c, "reserve", ru, rpin))
	}
	return out
}

var roleName = map[string]string{"main": "hoofdadres", "fallback": "tweede adres", "reserve": "reserve"}

func mark(ok string) string {
	return map[string]string{"ok": "✔", "warn": "⚠", "bad": "✘", "info": "·"}[ok]
}

func cmdConnect(asJSON bool) int {
	c, err := loadBashConfig()
	if err != nil {
		fmt.Fprintln(os.Stderr, "✘", err)
		return 1
	}
	res := connectAll(c)
	if asJSON {
		b, _ := json.MarshalIndent(res, "", "  ")
		fmt.Println(string(b))
	}
	rc := 0
	for _, a := range res {
		if !asJSON {
			fmt.Printf("%s (%s)\n", a.URL, roleName[a.Role])
		}
		for _, l := range a.Lines {
			if l.OK == "bad" {
				rc = 1
			}
			if !asJSON {
				fmt.Printf("  %s %-16s %s\n", mark(l.OK), l.Label, l.Detail)
			}
		}
	}
	return rc
}

// ---------------------------------------------------------------- rzsense test

// testAll: verbinding (hoofdadres), integriteit, bestanden en systemd. Elke regel met wat je moet doen bij een ✘.
func testAll(c *Config) []probeLine {
	var out []probeLine
	add := func(k, ok, label, detail string) { out = append(out, probeLine{k, ok, label, detail}) }
	// Verbinding
	if c.URL != "" {
		p := probe(c, "main", c.URL, c.Pin)
		worst := "ok"
		var bad []string
		for _, l := range p.Lines {
			if l.OK == "bad" || l.OK == "warn" {
				bad = append(bad, l.Label+": "+l.Detail)
				if l.OK == "bad" || worst == "ok" {
					worst = l.OK
				}
			}
		}
		if len(bad) == 0 {
			add("conn", "ok", "Verbinding", c.URL+": TLS, certificaat, vingerafdruk, versleuteling en klok in orde")
		} else {
			add("conn", worst, "Verbinding", strings.Join(bad, " · ")+" (details: sudo rzsense connect)")
		}
		if name, ip, err := checkAgent(c); err == nil {
			add("host", "ok", "RzSense", fmt.Sprintf("herkent deze server als %q (vanaf %s)", name, ip))
		} else {
			d, fix := explain(err)
			add("host", "bad", "RzSense", strings.TrimSpace(d+" "+fix))
		}
	}
	// Integriteit: het eigen bestand tegen de ondertekende versie bij RzSense
	self, _ := os.Executable()
	if r, err := filepath.EvalSymlinks(self); err == nil {
		self = r
	}
	if b, err := os.ReadFile(self); err != nil {
		add("exe", "bad", "Eigen bestand", err.Error())
	} else {
		sum := sha256.Sum256(b)
		h := hex.EncodeToString(sum[:])
		sig, err := call(c.URL, c.Pin, "GET", "agent_go_sig&arch="+goArch(), nil, nil, 20*time.Second)
		switch {
		case err != nil || sig.Code != 200:
			add("exe", "warn", "Hash en handtekening", "SHA-256 "+h[:12]+"…; de handtekening bij RzSense is niet op te halen")
		case verifyExe(b, string(sig.Body), "") == nil:
			add("exe", "ok", "Hash en handtekening", fmt.Sprintf("%s (SHA-256 %s…) is precies de versie die RzSense aanbiedt, ondertekend door de ontwikkelaar", Version, h[:12]))
		default:
			add("exe", "warn", "Hash en handtekening", fmt.Sprintf("%s (SHA-256 %s…) is niet de versie die RzSense nu aanbiedt (nieuwer of ouder): sudo rzsense update --check", Version, h[:12]))
		}
	}
	// De testlijst: dezelfde als bij RzSense?
	if tc, err := os.ReadFile(filepath.Join(dataDir(), "tests.cache")); err == nil {
		sum := sha1.Sum(tc)
		if rev := readState("tests.rev"); rev != "" && hex.EncodeToString(sum[:])[:12] == rev {
			add("tests", "ok", "Testlijst", "hash "+rev+" klopt met de lijst van RzSense")
		} else if rev != "" {
			add("tests", "warn", "Testlijst", "de lijst hier past niet bij hash "+rev+"; de volgende ronde haalt hem opnieuw")
		}
	}
	// Rechten op instellingen en sleutel
	for _, f := range []string{bashConfPath(), keyFile()} {
		if f == "" {
			continue
		}
		if st, err := os.Stat(f); err == nil {
			if p := st.Mode().Perm(); p&0o077 == 0 {
				add("perm", "ok", "Rechten", fmt.Sprintf("%s (%o)", f, p))
			} else {
				add("perm", "bad", "Rechten", fmt.Sprintf("%s heeft rechten %o: sudo chmod 600 %s", f, p, f))
			}
		}
	}
	// Systemd
	if active, known := systemctlActive(daemonName); known {
		if active {
			wd, _ := stdoutOf(5*time.Second, "systemctl", "show", "-p", "WatchdogUSec", "--value", daemonName)
			wd = strings.TrimSpace(wd)
			if wd != "" && wd != "0" && wd != "infinity" {
				add("systemd", "ok", "Daemon", daemonName+" draait, met watchdog ("+wd+")")
			} else {
				add("systemd", "warn", "Daemon", daemonName+" draait, zonder watchdog: sudo rzsense unit-refresh")
			}
		} else if s, ok := schedText(); ok {
			add("systemd", "warn", "Daemon", "geen daemon, wel "+s+": sudo rzsense unit-refresh")
		} else {
			add("systemd", "bad", "Daemon", "de daemon draait niet: sudo systemctl enable --now "+daemonName)
		}
		if modeActive() {
			if a, _ := systemctlActive("rzsense-fallback.timer"); a {
				add("fallback", "ok", "Terugval", "rzsense-fallback.timer actief (de bash-agent staat klaar als terugval)")
			} else {
				add("fallback", "warn", "Terugval", "rzsense-fallback.timer staat uit")
			}
		}
	}
	if n := queueLen(); n > 0 {
		add("queue", "warn", "Wachtrij", fmt.Sprintf("%d meting(en) wachten nog op RzSense", n))
	}
	return out
}

// keyFile: het bestand met de eigen sleutel (zoals loadBashConfig het vindt)
func keyFile() string {
	conf, _ := readShellConf(bashConfPath())
	for _, d := range bashKeyDirs(conf) {
		for _, n := range []string{"agent.key", "key"} {
			p := filepath.Join(d, n)
			if _, err := os.Stat(p); err == nil {
				return p
			}
		}
	}
	return ""
}

// cmdTestFull: "rzsense test" (0.41.0: alles op een rij; het oude korte antwoord met --quick)
func cmdTestFull(asJSON bool) int {
	c, err := loadBashConfig()
	if err != nil {
		fmt.Fprintln(os.Stderr, "✘", err)
		return 1
	}
	res := testAll(c)
	rc := 0
	for _, l := range res {
		if l.OK == "bad" {
			rc = 1
		}
	}
	if asJSON {
		b, _ := json.MarshalIndent(res, "", "  ")
		fmt.Println(string(b))
		return rc
	}
	for _, l := range res {
		fmt.Printf("%s %-22s %s\n", mark(l.OK), l.Label, l.Detail)
	}
	return rc
}

// ---------------------------------------------------------------- rzsense status: de workers en verbindingen

func ago(ts int64) string {
	if ts <= 0 {
		return "nog niet"
	}
	d := time.Since(time.Unix(ts, 0)).Round(time.Second)
	switch {
	case d < time.Minute:
		return fmt.Sprintf("%d s geleden", int(d.Seconds()))
	case d < time.Hour:
		return fmt.Sprintf("%d min geleden", int(d.Minutes()))
	case d < 48*time.Hour:
		return fmt.Sprintf("%d u %d min geleden", int(d.Hours()), int(d.Minutes())%60)
	}
	return fmt.Sprintf("%d dagen geleden", int(d.Hours()/24))
}

func num(m map[string]any, k string) int64 {
	f, _ := m[k].(float64)
	return int64(f)
}

func subMap(m map[string]any, k string) map[string]any {
	s, _ := m[k].(map[string]any)
	if s == nil {
		return map[string]any{}
	}
	return s
}

// printWorkers: het deel van "rzsense status" over de daemon, uit daemon.json
func printWorkers() {
	m := readDaemonSnap()
	if m == nil {
		return
	}
	since := num(m, "started")
	fmt.Printf("\nDaemon:       %s · pid %d · %d MB · draait sinds %s (%s)%s\n", m["kind"], num(m, "pid"), num(m, "mem_mb"),
		time.Unix(since, 0).Format("2 Jan 15:04"), strings.TrimSuffix(ago(since), " geleden"), map[bool]string{true: " · ⚠ geen nieuwe stand (draait hij nog?)", false: ""}[m["stale"] == true])
	r, p := subMap(m, "rounds"), subMap(m, "poll")
	fmt.Println("Workers")
	st := "✔"
	if ok, _ := r["ok"].(bool); !ok && num(r, "n") > 0 {
		st = "✘"
	}
	busy := ""
	if b, _ := r["busy"].(bool); b {
		busy = " · nu bezig"
	}
	fmt.Printf("  %s rondes         %d gedaan (%d mislukt) · laatste %s, %d ms%s\n", st, num(r, "n"), num(r, "fails"), ago(num(r, "last")), num(r, "ms"), busy)
	if m["work"] == "active" {
		ps := "✔"
		if s, _ := p["state"].(string); strings.HasPrefix(s, "✘") {
			ps = "✘"
		}
		fmt.Printf("  %s snel vragen    elke %d s · laatste %s · %v · %d keer meteen een ronde\n", ps, num(p, "every"), ago(num(p, "last")), p["state"], num(p, "kicks"))
	} else {
		fmt.Println("  · snel vragen    alleen als de Go-agent het werk doet")
	}
	fmt.Printf("  %s watcher        %s (Realtime, EDR) · %v\n", map[bool]string{true: "✔", false: "·"}[m["watch"] == "actief"], watchUnit, m["watch"])
	if out, _ := stdoutOf(5*time.Second, "systemctl", "list-units", "--type=service", "--state=active", "--no-legend", "--plain", "rzsense-*"); true {
		var bg []string
		for _, l := range lines(out) {
			f := strings.Fields(l)
			if len(f) > 0 && f[0] != daemonName && f[0] != watchUnit {
				bg = append(bg, f[0])
			}
		}
		if len(bg) == 0 {
			fmt.Println("  · achtergrond     geen taken bezig")
		} else {
			fmt.Printf("  ⏳ achtergrond    %s\n", strings.Join(bg, ", "))
		}
	}
	fmt.Println("Verbindingen")
	conns, _ := m["conns"].([]any)
	if len(conns) == 0 {
		fmt.Println("  · nog geen (de eerste ronde volgt)")
	}
	for _, x := range conns {
		s, _ := x.(map[string]any)
		mk := "✔"
		if e, _ := s["last_err"].(string); e != "" {
			mk = "✘"
		}
		line := fmt.Sprintf("  %s %-22s %d open", mk, s["addr"], num(s, "open"))
		if o := num(s, "opened_at"); o > 0 {
			line += " (keep-alive, sinds " + strings.TrimSuffix(ago(o), " geleden") + ")"
		}
		line += fmt.Sprintf(" · %d verzoeken, %d fouten", num(s, "requests"), num(s, "errors"))
		if t := subMap(s, "tls"); len(t) > 0 {
			line += fmt.Sprintf(" · %v", t["version"])
			if pin, _ := t["pinned"].(bool); pin {
				line += " · vastgezet ✔"
			}
		}
		if sa := num(s, "seal_at"); sa > 0 {
			line += " · versleuteld ✔ " + ago(sa)
		}
		if e, _ := s["seal_err"].(string); e != "" {
			line += " · versleuteling ✘ " + e
		}
		if e, _ := s["last_err"].(string); e != "" {
			line += " · laatste fout: " + e
		}
		fmt.Println(line)
	}
	if q := num(m, "queue"); q > 0 {
		fmt.Printf("Wachtrij:     %d meting(en)\n", q)
	}
}
