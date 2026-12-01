package main

// 0.41.0: wat er over de verbindingen met RzSense bekend is (Windows en Linux), voor "rzsense status", het statusbestand
// van de daemon en het overzicht in de Agent Manager. Per adres (host:poort): hoeveel verbindingen er open staan
// (keep-alive), hoeveel verzoeken en fouten, de laatste TLS-handdruk (versie, cipher, certificaat, vastgezette
// vingerafdruk) en de laatste controle van de versleuteling (antwoord ondertekend met de eigen sleutel, nonce klopt).
// Alleen tellers en namen: nooit sleutels of inhoud.

import (
	"context"
	"crypto/tls"
	"net"
	"net/http"
	"net/url"
	"sort"
	"sync"
	"time"
)

type tlsInfo struct {
	Version  string `json:"version"`
	Cipher   string `json:"cipher"`
	Subject  string `json:"subject"`
	Issuer   string `json:"issuer"`
	NotAfter int64  `json:"not_after"`
	Pinned   bool   `json:"pinned"` // gecontroleerd op de vastgezette vingerafdruk (anders: gewone controle)
}

type connStat struct {
	Addr     string   `json:"addr"`
	Open     int      `json:"open"`
	OpenedAt int64    `json:"opened_at,omitempty"` // sinds wanneer de oudste open verbinding bestaat
	Requests int64    `json:"requests"`
	Errors   int64    `json:"errors"`
	LastAt   int64    `json:"last_at,omitempty"`
	LastErr  string   `json:"last_err,omitempty"`
	TLS      *tlsInfo `json:"tls,omitempty"`
	SealAt   int64    `json:"seal_at,omitempty"` // laatste antwoord dat goed ontsleuteld en gecontroleerd is
	SealErr  string   `json:"seal_err,omitempty"`
	opened   []time.Time
}

var (
	csMu  sync.Mutex
	stats = map[string]*connStat{}
)

func statFor(addr string) *connStat {
	s, ok := stats[addr]
	if !ok {
		s = &connStat{Addr: addr}
		stats[addr] = s
	}
	return s
}

// addrOf: host:poort van een adres (https://x → x:443)
func addrOf(base string) string {
	u, err := url.Parse(base)
	if err != nil || u.Host == "" {
		return base
	}
	if u.Port() != "" {
		return u.Host
	}
	if u.Scheme == "http" {
		return net.JoinHostPort(u.Hostname(), "80")
	}
	return net.JoinHostPort(u.Hostname(), "443")
}

// countingDial: telt open verbindingen per adres (de transport van client.go gebruikt dit)
func countingDial(d *net.Dialer) func(ctx context.Context, network, addr string) (net.Conn, error) {
	return func(ctx context.Context, network, addr string) (net.Conn, error) {
		c, err := d.DialContext(ctx, network, addr)
		if err != nil {
			return nil, err
		}
		now := time.Now()
		csMu.Lock()
		s := statFor(addr)
		s.Open++
		s.opened = append(s.opened, now)
		csMu.Unlock()
		return &countedConn{Conn: c, addr: addr, at: now}, nil
	}
}

type countedConn struct {
	net.Conn
	addr string
	at   time.Time
	once sync.Once
}

func (c *countedConn) Close() error {
	c.once.Do(func() {
		csMu.Lock()
		s := statFor(c.addr)
		if s.Open > 0 {
			s.Open--
		}
		for i, t := range s.opened {
			if t.Equal(c.at) {
				s.opened = append(s.opened[:i], s.opened[i+1:]...)
				break
			}
		}
		csMu.Unlock()
	})
	return c.Conn.Close()
}

// noteRequest: na elk verzoek (call in client.go)
func noteRequest(base, pin string, r *http.Response, err error) {
	csMu.Lock()
	defer csMu.Unlock()
	s := statFor(addrOf(base))
	s.Requests++
	s.LastAt = time.Now().Unix()
	if err != nil {
		s.Errors++
		s.LastErr = clip(err.Error(), 200)
		return
	}
	s.LastErr = ""
	if r != nil && r.TLS != nil {
		s.TLS = tlsFrom(r.TLS, pin != "")
	}
}

func tlsFrom(cs *tls.ConnectionState, pinned bool) *tlsInfo {
	t := &tlsInfo{Version: tls.VersionName(cs.Version), Cipher: tls.CipherSuiteName(cs.CipherSuite), Pinned: pinned}
	if len(cs.PeerCertificates) > 0 {
		c := cs.PeerCertificates[0]
		t.Subject, t.Issuer, t.NotAfter = c.Subject.String(), c.Issuer.String(), c.NotAfter.Unix()
	}
	return t
}

// noteSeal: een versleuteld antwoord gecontroleerd (err == nil: ondertekend met de eigen sleutel, nonce klopt)
func noteSeal(base string, err error) {
	csMu.Lock()
	defer csMu.Unlock()
	s := statFor(addrOf(base))
	if err != nil {
		s.SealErr = clip(err.Error(), 200)
		return
	}
	s.SealAt, s.SealErr = time.Now().Unix(), ""
}

// connSnapshot: de stand per adres, gesorteerd
func connSnapshot() []connStat {
	csMu.Lock()
	defer csMu.Unlock()
	out := make([]connStat, 0, len(stats))
	for _, s := range stats {
		c := *s
		c.opened = nil
		if len(s.opened) > 0 {
			c.OpenedAt = s.opened[0].Unix()
		}
		if s.TLS != nil {
			t := *s.TLS
			c.TLS = &t
		}
		out = append(out, c)
	}
	sort.Slice(out, func(i, j int) bool { return out[i].Addr < out[j].Addr })
	return out
}
