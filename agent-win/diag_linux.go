//go:build linux

package main

// 0.41.0: inzicht in de worker. De daemon schrijft elke 20 seconden daemon.json in zijn datamap (alleen voor root): welke
// workers er lopen, de verbindingen met RzSense, de laatste TLS-handdruk en de laatste controle van de versleuteling.
// "rzsense status" leest dat; "rzsense connect" test de verbinding live per adres; "rzsense test" loopt alles na
// (verbinding, hash en handtekening van het eigen bestand, testlijst, rechten, systemd). De kern gaat mee in het rapport
// (onderdeel "daemon"), voor het overzicht in de Agent Manager. Geen extra poort of socket: niets van buiten bereikbaar.

import (
	"crypto/sha1"
	"encoding/hex"
	"fmt"
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"time"
)

// ---------------------------------------------------------------- de stand van de daemon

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
		"limits": limitsReport(), // 0.49.0
		"exe":    selfSHA(),
		"arch":   goArch(),
		"remote": readState("update.last"),
	}
}

func writeDaemonSnap() { writeSnap(daemonSnap()) }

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

// describeErr: een fout van de verbinding in gewone taal, met wat je eraan doet
func describeErr(err error) string {
	d, fix := explain(err)
	return strings.TrimSpace(d + " " + fix)
}

// loadAgentConfig: de instellingen van de agent (op Linux die van de bash-agent)
func loadAgentConfig() (*Config, error) { return loadBashConfig() }

// ---------------------------------------------------------------- rzsense test

// platformTests: wat per platform verschilt (Linux): testlijst, rechten op instellingen en sleutel, systemd
func platformTests(c *Config) []probeLine {
	var out []probeLine
	add := func(k, ok, label, detail string) { out = append(out, probeLine{k, ok, label, detail}) }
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
	if active, known := daemonActive(); known {
		if foreignDaemon() {
			// 0.45.1: rzsense.service is van iets anders (bv. de RzSense-container): de Go-agent draait met zijn timer
			if s, ok := schedText(); ok {
				add("systemd", "ok", "Daemon", daemonName+" is van een andere dienst (bv. de RzSense-container); de Go-agent draait met "+s)
			} else {
				add("systemd", "bad", "Daemon", daemonName+" is van een andere dienst (bv. de RzSense-container) en de timer van de Go-agent draait niet: sudo systemctl enable --now "+shadowTimer)
			}
		} else if active {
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
	return out
}

// sigAction: waar RzSense de handtekening van dit bestand aanbiedt
func sigAction() string { return "agent_go_sig&arch=" + goArch() }

// hints: de commando's voor meer details en om bij te werken
const connectHint, updateHint = "sudo rzsense connect", "sudo rzsense update --check"

// keyFile: het bestand met de eigen sleutel (zoals loadBashConfig het vindt)
func keyFile() string {
	conf, _ := agentConf()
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

// ---------------------------------------------------------------- rzsense status: de workers en verbindingen

// printWorkers: het deel van "rzsense status" over de daemon, uit daemon.json
func printWorkers() {
	m := readDaemonSnap()
	if m == nil {
		return
	}
	since := num(m, "started")
	fmt.Printf("\nDaemon:       %s · pid %d · %d MB · draait sinds %s (%s)%s\n", m["kind"], num(m, "pid"), num(m, "mem_mb"),
		time.Unix(since, 0).Format("2 Jan 15:04"), strings.TrimSuffix(ago(since), " geleden"), map[bool]string{true: " · ⚠ geen nieuwe stand (draait hij nog?)", false: ""}[m["stale"] == true])
	if l := subMap(m, "limits"); len(l) > 0 { // 0.49.0
		gr := func(n int64, unit string) string {
			if n <= 0 {
				return "geen"
			}
			return fmt.Sprintf("%d%s", n, unit)
		}
		ok := "✔"
		if b, _ := l["ok"].(bool); !b {
			ok = "✘ " + fmt.Sprint(l["err"])
		}
		fmt.Printf("Grenzen:      CPU %s van één core · geheugen %s · opnieuw starten boven %d MB (%s) %s\n",
			gr(num(l, "cpu"), "%"), gr(num(l, "mem"), " MB"), num(l, "restart_mb"), l["src"], ok)
	}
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
	printConns(m)
}
