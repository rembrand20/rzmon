package main

// 0.42.0: het gedeelde deel van het inzicht in de agent (Windows en Linux): de stand van de daemon of service (rondes,
// snel vragen), de hash van het eigen bestand en de live test van de verbinding per adres (DNS, TCP, TLS, certificaat,
// vingerafdruk, versleuteling, klok). Wat per besturingssysteem verschilt (systemd of de Windows-service, de bestanden
// met instellingen en sleutel) staat in diag_linux.go en diag_windows.go.

import (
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
	plain, _ := json.Marshal(map[string]any{"poll": 1, "go": true, "os": runtime.GOOS, "agent_version": Version, "tests_rev": readState("tests.rev")})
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
			p.Lines = append(p.Lines, probeLine{"host", "bad", "RzSense", describeErr(err)})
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

// exeStamp: om te zien of het bestand van de agent vervangen is (bijwerken)
func exeStamp(p string) string {
	st, err := os.Stat(p)
	if err != nil {
		return ""
	}
	return fmt.Sprintf("%d/%d", st.Size(), st.ModTime().UnixNano())
}

// checkAgent: de signed test bij RzSense (agent_check); het antwoord moet met onze sleutel versleuteld zijn
func checkAgent(c *Config) (host, ip string, err error) {
	b, err := signedGet(c, "agent_check", 15*time.Second)
	if err != nil {
		return "", "", err
	}
	var r struct {
		OK     bool   `json:"ok"`
		Host   string `json:"host"`
		YourIP string `json:"your_ip"`
	}
	if err := json.Unmarshal(b, &r); err != nil || !r.OK {
		return "", "", fmt.Errorf("onverwacht antwoord van RzSense")
	}
	return r.Host, r.YourIP, nil
}

// ---------------------------------------------------------------- daemon.json

func daemonSnapPath() string { return filepath.Join(dataDir(), "daemon.json") }

// writeSnap: de stand naar daemon.json (alleen voor root of SYSTEM en beheerders: de datamap)
func writeSnap(m map[string]any) {
	b, err := json.Marshal(m)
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

// ---------------------------------------------------------------- rzsense connect

func cmdConnect(asJSON bool) int {
	c, err := loadAgentConfig()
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

// ---------------------------------------------------------------- test

// testAll: verbinding (hoofdadres), integriteit, bestanden en systemd. Elke regel met wat je moet doen bij een ✘.
func testAll(c *Config) []probeLine {
	out := testCore(c)
	out = append(out, platformTests(c)...)
	if n := queueLen(); n > 0 {
		out = append(out, probeLine{"queue", "warn", "Wachtrij", fmt.Sprintf("%d meting(en) wachten nog op RzSense", n)})
	}
	return out
}

// testCore: de verbinding met het hoofdadres, of RzSense de server herkent, en het eigen bestand (hash en handtekening)
func testCore(c *Config) []probeLine {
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
			add("conn", worst, "Verbinding", strings.Join(bad, " · ")+" (details: "+connectHint+")")
		}
		if name, ip, err := checkAgent(c); err == nil {
			add("host", "ok", "RzSense", fmt.Sprintf("herkent deze server als %q (vanaf %s)", name, ip))
		} else {
			add("host", "bad", "RzSense", describeErr(err))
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
		sig, err := call(c.URL, c.Pin, "GET", sigAction(), nil, nil, 20*time.Second)
		switch {
		case err != nil || sig.Code != 200:
			add("exe", "warn", "Hash en handtekening", "SHA-256 "+h[:12]+"…; de handtekening bij RzSense is niet op te halen")
		case verifyExe(b, string(sig.Body), "") == nil:
			add("exe", "ok", "Hash en handtekening", fmt.Sprintf("%s (SHA-256 %s…) is precies de versie die RzSense aanbiedt, ondertekend door de ontwikkelaar", Version, h[:12]))
		default:
			add("exe", "warn", "Hash en handtekening", fmt.Sprintf("%s (SHA-256 %s…) is niet de versie die RzSense nu aanbiedt (nieuwer of ouder): "+updateHint, Version, h[:12]))
		}
	}
	return out
}

// cmdTestFull: "rzsense test" / "rzsense-agent.exe test" (0.41.0: alles op een rij; het oude korte antwoord met --quick)
func cmdTestFull(asJSON bool) int {
	c, err := loadAgentConfig()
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

// printConns: de verbindingen en de wachtrij uit daemon.json (voor status)
func printConns(m map[string]any) {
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

// sendBye: 0.43.0: de daemon of service stopt netjes (systemctl stop, uitzetten, herstarten): RzSense toont dan
// "Stopped" in plaats van "Not connected". Een klein, versleuteld verzoek; lukt het niet, dan niet erg.
func sendBye(c *Config, osName string) {
	if c == nil || c.Key == "" || c.URL == "" {
		return
	}
	plain, _ := json.Marshal(map[string]any{"bye": 1, "go": true, "os": osName, "agent_version": Version})
	env, _, err := seal(plain, c.Key, time.Now())
	if err != nil {
		return
	}
	_, _ = call(c.URL, c.Pin, "POST", "agent", env, map[string]string{"X-Agent-Key": keyID(c.Key)}, 5*time.Second)
}
