//go:build windows

package main

// 0.42.0: inzicht in de Windows-service, zoals op Linux: "rzsense-agent.exe status" (de service, zijn workers en de
// verbindingen), "connect" (de verbinding live per adres) en "test" (alles op een rij). De service schrijft zijn stand
// elke 20 seconden in daemon.json in de datamap (alleen SYSTEM en beheerders). De kern gaat mee in het rapport.

import (
	"errors"
	"fmt"
	"os"
	"runtime"
	"strings"
	"time"

	"golang.org/x/sys/windows/svc"
	"golang.org/x/sys/windows/svc/mgr"
)

// serviceKick: meteen een ronde vragen (verbindingstest); nil buiten de service
var serviceKick chan<- struct{}

func kickNow() {
	if serviceKick == nil {
		return
	}
	select {
	case serviceKick <- struct{}{}:
	default:
	}
}

func describeErr(err error) string {
	s := err.Error()
	switch {
	case errors.Is(err, errPin) || strings.Contains(s, "vingerafdruk"):
		return "het certificaat van RzSense is anders dan het certificaat dat deze server kent. Koppel de agent opnieuw met een koppelcode."
	case strings.Contains(s, "certificate") || strings.Contains(s, "x509"):
		return "het certificaat van RzSense wordt niet vertrouwd: " + s
	case strings.Contains(s, "HTTP 403"):
		return "RzSense weigert deze server: " + s + ". Kijk in RzSense bij Meldingen; meestal helpt opnieuw koppelen."
	case strings.Contains(s, "no such host"):
		return "de naam van RzSense is niet te vinden (DNS)"
	case strings.Contains(s, "refused"):
		return "RzSense weigert de verbinding (er luistert niets op die poort)"
	case strings.Contains(s, "timeout") || strings.Contains(s, "deadline"):
		return "geen antwoord van RzSense binnen de tijd: houdt een firewall het verkeer tegen?"
	}
	return s
}

func loadAgentConfig() (*Config, error) { return loadConfig() }

func sigAction() string { return "agent_win_sig" }

const connectHint, updateHint = "rzsense-agent.exe connect", "knop ⬆ in de Agent Manager"

// serviceSnap: de stand van de service, voor daemon.json en het rapport
func serviceSnap() map[string]any {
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
	return map[string]any{
		"at": time.Now().Unix(), "pid": os.Getpid(), "version": Version, "started": unix(d.started), "kind": d.kind,
		"mem_mb": m.Sys >> 20, "goroutines": runtime.NumGoroutine(), "work": "active",
		"rounds": map[string]any{"n": d.rounds, "fails": d.fails, "last": unix(d.lastStart), "ms": d.lastDur.Milliseconds(), "ok": d.lastOK,
			"msg": d.lastMsg, "busy": d.busy, "next": unix(d.next)},
		"poll":  map[string]any{"every": int(d.pollEvery.Seconds()), "last": unix(d.pollAt), "state": d.pollState, "n": d.pollN, "kicks": d.pollKicks},
		"conns": connSnapshot(), "queue": queueLen(), "exe": selfSHA(), "arch": "windows",
	}
}

// serviceReport: het onderdeel "daemon" van het rapport (alleen als service)
func serviceReport() map[string]any {
	if dState.kind == "" {
		return nil
	}
	return serviceSnap()
}

// platformTests: de service (draait, start automatisch, herstelopties) en de sleutel
func platformTests(c *Config) []probeLine {
	var out []probeLine
	add := func(k, ok, label, detail string) { out = append(out, probeLine{k, ok, label, detail}) }
	if c.Key != "" {
		add("key", "ok", "Sleutel", "eigen sleutel, beschermd met DPAPI (alleen te lezen op deze computer)")
	}
	m, err := mgr.Connect()
	if err != nil {
		add("service", "warn", "Service", "niet op te vragen (start als beheerder): "+err.Error())
		return out
	}
	defer m.Disconnect()
	s, err := m.OpenService(serviceName)
	if err != nil {
		add("service", "bad", "Service", "de service "+serviceName+" bestaat niet: rzsense-agent.exe install …")
		return out
	}
	defer s.Close()
	if st, err := s.Query(); err == nil && st.State == svc.Running {
		add("service", "ok", "Service", serviceName+" draait")
	} else {
		add("service", "bad", "Service", serviceName+" draait niet: Start-Service "+serviceName)
	}
	if cfg, err := s.Config(); err == nil {
		if cfg.StartType == mgr.StartAutomatic {
			add("start", "ok", "Starten", "automatisch bij het opstarten"+map[bool]string{true: " (vertraagd)", false: ""}[cfg.DelayedAutoStart])
		} else {
			add("start", "warn", "Starten", "start niet automatisch: Set-Service "+serviceName+" -StartupType Automatic")
		}
	}
	if ra, err := s.RecoveryActions(); err == nil && len(ra) > 0 {
		add("recovery", "ok", "Herstel", fmt.Sprintf("Windows start de service opnieuw na een fout (%d herstelacties)", len(ra)))
	} else {
		add("recovery", "warn", "Herstel", "geen herstelacties: installeer de agent opnieuw")
	}
	return out
}

// printService: het deel van "status" over de service, uit daemon.json
func printService() {
	m := readDaemonSnap()
	if m == nil {
		return
	}
	since := num(m, "started")
	stale := ""
	if m["stale"] == true {
		stale = " · ⚠ geen nieuwe stand (draait de service nog?)"
	}
	fmt.Printf("\nService:      %v · pid %d · %d MB · draait sinds %s (%s)%s\n", m["kind"], num(m, "pid"), num(m, "mem_mb"),
		time.Unix(since, 0).Format("2 Jan 15:04"), strings.TrimSuffix(ago(since), " geleden"), stale)
	r, p := subMap(m, "rounds"), subMap(m, "poll")
	fmt.Println("Workers")
	st := "✔"
	if ok, _ := r["ok"].(bool); !ok && num(r, "n") > 0 {
		st = "✘"
	}
	fmt.Printf("  %s rondes         %d gedaan (%d mislukt) · laatste %s, %d ms\n", st, num(r, "n"), num(r, "fails"), ago(num(r, "last")), num(r, "ms"))
	fmt.Printf("  ✔ snel vragen    elke %d s · laatste %s · %v · %d keer meteen een ronde\n", num(p, "every"), ago(num(p, "last")), p["state"], num(p, "kicks"))
	printConns(m)
}
