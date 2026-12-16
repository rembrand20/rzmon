package main

import (
	"bytes"
	"crypto/sha256"
	"crypto/tls"
	"crypto/x509"
	"encoding/base64"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"runtime"
	"strings"
	"sync"
	"syscall"
	"time"
)

// Met RzSense praten. Heeft RzSense een eigen (self-signed) certificaat, dan zetten we de vingerafdruk van de publieke
// sleutel vast (PIN = sha256//base64, zoals curl --pinnedpubkey); anders controleert Windows het certificaat gewoon.

const maxBody = 32 << 20

// 0.40.0: één transport per vingerafdruk, hergebruikt: de verbinding met RzSense blijft open (keep-alive), dus niet bij
// elk verzoek een nieuwe TLS-handdruk. In de daemon (die blijft draaien) geldt dat ook tussen de rondes.
var (
	trMu    sync.Mutex
	trCache = map[string]*http.Transport{}
)

func httpClient(host, pin string, timeout time.Duration) *http.Client {
	trMu.Lock()
	defer trMu.Unlock()
	key := pin
	if strings.HasPrefix(pin, "ca:") {
		key = host + "|" + pin // 0.54.0: RzPKI controleert de naam of het IP-adres, dus per adres
	}
	if tr, ok := trCache[key]; ok {
		return &http.Client{Transport: tr, Timeout: timeout}
	}
	tr := newTransport(host, pin)
	trCache[key] = tr
	return &http.Client{Transport: tr, Timeout: timeout}
}

func newTransport(host, pin string) *http.Transport {
	tr := http.DefaultTransport.(*http.Transport).Clone()
	tr.MaxIdleConnsPerHost = 2
	tr.IdleConnTimeout = 150 * time.Second                                                             // langer dan een ronde: de volgende ronde gebruikt dezelfde verbinding
	tr.DialContext = countingDial(&net.Dialer{Timeout: 30 * time.Second, KeepAlive: 30 * time.Second}) // 0.41.0: open verbindingen tellen
	tr.Proxy = http.ProxyFromEnvironment
	// Fase 4: ook twee vingerafdrukken ("sha256//A;sha256//B"): het huidige en een klaargezet nieuw certificaat
	var wants []string
	for _, p := range strings.Split(pin, ";") {
		if w, ok := strings.CutPrefix(strings.TrimSpace(p), "sha256//"); ok && w != "" {
			wants = append(wants, w)
		}
	}
	if t := pkiTLS(host, pin); t != nil { // 0.54.0: met de root van RzPKI (en de vingerafdrukken als terugval)
		tr.TLSClientConfig = t
	} else if len(wants) > 0 {
		tr.TLSClientConfig = &tls.Config{
			InsecureSkipVerify: true, // vervangen door de controle hieronder: alleen dit ene certificaat
			VerifyPeerCertificate: func(raw [][]byte, _ [][]*x509.Certificate) error {
				for _, c := range raw {
					cert, err := x509.ParseCertificate(c)
					if err != nil {
						continue
					}
					sum := sha256.Sum256(cert.RawSubjectPublicKeyInfo)
					got := base64.StdEncoding.EncodeToString(sum[:])
					for _, want := range wants {
						if got == want {
							return nil
						}
					}
				}
				return errPin
			},
			MinVersion: tls.VersionTLS12,
		}
	} else {
		tr.TLSClientConfig = &tls.Config{MinVersion: tls.VersionTLS12}
	}
	return tr
}

var errPin = errors.New("certificaat van RzSense past niet bij de vastgezette vingerafdruk (PIN)")

type resp struct {
	Code int
	Body []byte
	Date string // 0.41.0: de klok van RzSense (kopregel Date), voor rzsense connect
	// 0.56.0 (RzSense 1.430.0): bij een weigering de reden en wie weigerde (active of standby)
	Reason, Node string
}

// denyText (0.56.0): de reden van een weigering, met erbij als het de Standby was. Eerst de kopregel van RzSense
// (1.430.0), anders de fout uit het antwoord; zonder het woord "Geweigerd" vooraan (dat zegt de melding zelf al).
func denyText(r *resp) string {
	s := r.Reason
	if s == "" {
		s = shortErr(r.Body)
	}
	s = strings.TrimSpace(strings.Map(func(c rune) rune {
		if c < 0x20 || c == 0x7f {
			return ' '
		}
		return c
	}, s))
	if r.Code == 403 {
		for _, w := range []string{"Geweigerd:", "Refused:"} {
			s = strings.TrimSpace(strings.TrimPrefix(s, w))
		}
		if r.Node == "standby" {
			return "de Standby weigerde: " + s
		}
		return "geweigerd: " + s
	}
	return s
}

// call: één verzoek naar base/api.php?action=…
func call(base, pin, method, action string, body []byte, hdr map[string]string, timeout time.Duration) (*resp, error) {
	url := strings.TrimRight(base, "/") + "/api.php?action=" + action
	var rd io.Reader
	if body != nil {
		rd = bytes.NewReader(body)
	}
	req, err := http.NewRequest(method, url, rd)
	if err != nil {
		return nil, err
	}
	req.Header.Set("User-Agent", "rzsense-agent-"+runtime.GOOS+"/"+Version)
	if body != nil {
		req.Header.Set("Content-Type", "application/json")
	}
	for k, v := range hdr {
		req.Header.Set(k, v)
	}
	r, err := httpClient(req.URL.Hostname(), pin, timeout).Do(req)
	noteRequest(base, pin, r, err) // 0.41.0
	if err != nil {
		return nil, err
	}
	defer r.Body.Close()
	b, err := io.ReadAll(io.LimitReader(r.Body, maxBody))
	if err != nil {
		return nil, err
	}
	out := &resp{Code: r.StatusCode, Body: b, Date: r.Header.Get("Date")}
	if r.StatusCode == 403 {
		out.Reason, out.Node = r.Header.Get("X-RzSense-Reason"), strings.ToLower(r.Header.Get("X-RzSense-Node"))
	}
	return out, nil
}

// serverDown (0.45.3): RzSense zelf is (even) weg: 502-504, een time-out of de verbinding geweigerd. Dan helpt
// teruggaan naar de bash-agent niets (die praat met dezelfde server). Een fout in TLS, DNS of de sandbox van de
// Go-agent zelf telt hier niet: daar kan de bash-agent het wel.
func serverDown(r *resp, err error) bool {
	if err == nil {
		return r != nil && (r.Code == 502 || r.Code == 503 || r.Code == 504)
	}
	var ne net.Error
	return (errors.As(err, &ne) && ne.Timeout()) || errors.Is(err, syscall.ECONNREFUSED) || errors.Is(err, syscall.ECONNRESET) ||
		errors.Is(err, syscall.EHOSTUNREACH) || errors.Is(err, syscall.ENETUNREACH) || errors.Is(err, io.ErrUnexpectedEOF) // 0.51.0
}

// lastServerDown: het laatste versleutelde verzoek mislukte omdat RzSense zelf weg was (zie serverDown). 0.51.0: blijft
// waar voor de rest van het verzoek: weigert daarna ook het reserve-adres, dan ligt het nog steeds niet aan de Go-agent.
var lastServerDown bool

// noteServerDown (0.51.0): meteen als RzSense weg blijkt, nog vóór de ronde klaar is. Op Linux houdt dit het bewakertje
// (rzsense-fallback) tevreden: duurt een ronde door time-outs zo lang dat hij afgebroken wordt, dan zette de Go-agent de
// bash-agent anders na 10 minuten terug, terwijl die met dezelfde onbereikbare server praat.
var noteServerDown = func() {}

// unreachable: geen verbinding of de proxy ervoor geeft 502-504: dan het reserve-adres proberen (zoals de Linux-agent)
func unreachable(r *resp, err error) bool {
	if err != nil {
		return true
	}
	return r.Code == 502 || r.Code == 503 || r.Code == 504
}

// sealedCall: versleuteld verzoek met onze sleutel; het antwoord moet met dezelfde sleutel ondertekend zijn.
// Lukt het gewone adres niet, dan via het reserve-adres (opnieuw versleuteld, met een nieuwe nonce).
func sealedCall(c *Config, action string, plain []byte, hdr map[string]string, timeout time.Duration) ([]byte, int, error) {
	try := func(base, pin string, extra map[string]string) ([]byte, int, error, bool) {
		env, nonce, err := seal(plain, c.Key, time.Now())
		if err != nil {
			return nil, 0, err, false
		}
		h := map[string]string{"X-Agent-Key": keyID(c.Key)}
		for k, v := range hdr {
			h[k] = v
		}
		for k, v := range extra {
			h[k] = v
		}
		r, err := call(base, pin, "POST", action, env, h, timeout)
		if serverDown(r, err) {
			lastServerDown = true
			noteServerDown()
		}
		if unreachable(r, err) {
			if err == nil {
				err = fmt.Errorf("HTTP %d", r.Code)
			}
			return nil, 0, err, true
		}
		if !isSealed(r.Body) {
			return r.Body, r.Code, fmt.Errorf("HTTP %d: %s", r.Code, denyText(r)), false
		}
		out, err := openReply(r.Body, c.Key, nonce, time.Now())
		noteSeal(base, err) // 0.41.0
		return out, r.Code, err, false
	}
	lastVia = ""
	lastServerDown = false
	// 0.45.0 (RzSense 1.393.0): de actieve node volgen. Heeft de reserve-RzSense het werk overgenomen (hij nam een rapport
	// aan), dan gaat alles daarheen, zonder eerst de hoofdserver te proberen. Zegt de reserve dat hij weer stand-by is (503)
	// of is hij weg, dan terug naar de hoofdserver; neemt die het nog niet aan, dan blijven de metingen bewaard.
	ru, rpin := reserveURL(c)
	nodeTried := false
	if ru != "" && readState("node.active") == "reserve" {
		lastVia = "reserve"
		out, code, err, down := try(ru, rpin, map[string]string{"X-Agent-Reserve": "1"})
		if !down {
			if err == nil && code < 400 {
				reserveDone(action)
			}
			return out, code, err
		}
		logf("Actieve node (reserve-RzSense) %s niet bereikbaar of weer stand-by (%v); terug naar de hoofdserver %s", ru, err, c.URL)
		lastVia = ""
		nodeTried = true
	}
	out, code, err, down := try(c.URL, c.Pin, nil)
	if down && c.URLFallback != "" {
		logf("RzSense niet bereikbaar via %s (%v); via het reserve-adres %s", c.URL, err, c.URLFallback)
		lastVia = "fallback"
		out, code, err, down = try(c.URLFallback, c.PinFallback, map[string]string{"X-Agent-Fallback": "1"})
	}
	// Fase 4: ook dat niet? Dan de reserve-RzSense (een tweede RzSense die het werk overneemt; alleen RzSense zet dit adres)
	// 0.38.0: pas na een aantal mislukte rapporten achter elkaar (reserve.go)
	if down && !nodeTried && ru != "" && reserveTurn(c, action) {
		logf("RzSense niet bereikbaar (%v); via de reserve-RzSense %s", err, ru)
		lastVia = "reserve"
		out, code, err, _ = try(ru, rpin, map[string]string{"X-Agent-Reserve": "1"})
	}
	if err == nil && code < 400 {
		reserveDone(action)
	}
	return out, code, err
}

// lastVia: hoe het laatste versleutelde verzoek aankwam ("" = gewone adres, fallback, reserve)
var lastVia string

// signedGet: GET met X-Agent-Auth; het antwoord komt versleuteld terug (bv. de lijst met tests)
func signedGet(c *Config, action string, timeout time.Duration) ([]byte, error) {
	auth, nonce, err := getAuth(c.Key, action, time.Now())
	if err != nil {
		return nil, err
	}
	r, err := call(c.URL, c.Pin, "GET", action, nil, map[string]string{"X-Agent-Auth": auth}, timeout)
	if err != nil {
		return nil, err
	}
	if r.Code != 200 {
		return nil, fmt.Errorf("HTTP %d: %s", r.Code, shortErr(r.Body))
	}
	if !isSealed(r.Body) {
		noteSeal(c.URL, errors.New("antwoord niet versleuteld"))
		return nil, errors.New("antwoord niet versleuteld: niet te vertrouwen")
	}
	out, err := openReply(r.Body, c.Key, nonce, time.Now())
	noteSeal(c.URL, err)
	return out, err
}

func shortErr(b []byte) string {
	s := strings.TrimSpace(string(b))
	if i := strings.Index(s, `"error":"`); i >= 0 {
		s = s[i+9:]
		if j := strings.Index(s, `"`); j >= 0 {
			s = s[:j]
		}
	}
	if len(s) > 200 {
		s = s[:200]
	}
	return s
}
