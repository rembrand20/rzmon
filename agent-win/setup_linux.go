//go:build linux

package main

// 0.48.0: "rzsense setup": de Go-agent richt zichzelf in naast de bash-agent, zoals install-rzsense.sh dat doet (de
// proefdienst, het bewakertje voor de terugval en de daemon). RzSense 1.406.0: automatisch overstappen. De bash-agent
// haalt het bestand op, controleert de handtekening van de ontwikkelaar, zet het neer als /usr/local/bin/rzsense en start
// dan (buiten zijn eigen afscherming, met systemd-run) "rzsense setup". Daarna loopt alles zoals na het installatiescript:
// eerst een proef, dan overnemen, en na de bedenktijd de bash-agent opruimen.

import (
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"time"
)

const (
	setupBin         = "/usr/local/bin/rzsense"
	setupLink        = "/usr/bin/rzsense" // sudo zoekt op RHEL, Rocky en Alma niet in /usr/local/bin
	setupFallbackBin = "/usr/local/sbin/rzsense-fallback"
	setupCron        = "/etc/cron.d/rzsense-shadow"
)

// setupRoot: voor de tests een andere map dan / (dan wordt systemctl niet aangeroepen)
func setupRoot() string { return os.Getenv("RZSENSE_TEST_SETUP_ROOT") }

func setupPath(p string) string { return filepath.Join(setupRoot(), p) }

// setupShadowUnit: rzsense-shadow.service met dezelfde afscherming als install-rzsense.sh
func setupShadowUnit(bin, data, kdir string, podman, pve bool) string {
	hardening := "NoNewPrivileges=no\nProtectSystem=full\nProtectHome=no\nReadWritePaths=/usr/local/bin -/etc/containers"
	if !podman {
		run := ""
		if pve {
			run = " /run"
		}
		hardening = "NoNewPrivileges=yes\nProtectSystem=strict\nProtectHome=read-only\nReadWritePaths=" + data + " /usr/local/bin " + kdir + " -/var/cache/rzmon-agent" + run
	}
	return `[Unit]
Description=RzSense Go-agent: proefronde naast de bash-agent
After=network-online.target

[Service]
Type=oneshot
ExecStart=` + bin + ` shadow --quiet
Nice=10
TimeoutStartSec=5min
PrivateTmp=yes
` + hardening + "\n"
}

// Het bewakertje (een shellscript, los van de Go-agent), precies als in install-rzsense.sh
const setupFallbackScript = `#!/bin/sh
# RzSense: terugval van de Go-agent op de bash-agent (zie install-rzsense.sh)
D=${RZSENSE_DATA:-/var/lib/rzsense}
[ "$(cat "$D/mode" 2>/dev/null)" = active ] || exit 0
last=$(cat "$D/last_ok" 2>/dev/null | tr -dc '0-9')
now=$(date +%s)
[ -n "$last" ] && [ $((now - last)) -lt 600 ] && exit 0
systemctl enable --now rzmon-agent.timer >/dev/null 2>&1
systemctl enable --now rzmon-agent-guard.timer >/dev/null 2>&1
echo shadow >"$D/mode"
echo "$now" >"$D/takeover.hold"
echo "$(date '+%Y-%m-%d %H:%M:%S') terug naar de bash-agent: 10 minuten geen rapport van de Go-agent (bewakertje)" >"$D/takeover.last"
`

const setupFallbackService = `[Unit]
Description=RzSense Go-agent: terugval op de bash-agent

[Service]
Type=oneshot
ExecStart=` + setupFallbackBin + `
`

const setupFallbackTimer = `[Unit]
Description=RzSense Go-agent: elke 2 minuten kijken of de Go-agent nog rapporteert

[Timer]
OnBootSec=3min
OnUnitActiveSec=2min

[Install]
WantedBy=timers.target
`

const setupShadowTimer = `[Unit]
Description=RzSense Go-agent: elke minuut een proefronde

[Timer]
OnCalendar=minutely
RandomizedDelaySec=20
Persistent=false

[Install]
WantedBy=timers.target
`

// writeAtomic: een nieuw bestand naast het oude, dan hernoemen
func writeAtomic(p string, body string, mode os.FileMode) error {
	if err := os.MkdirAll(filepath.Dir(p), 0o755); err != nil {
		return err
	}
	tmp := p + ".rzsense-new"
	if err := os.WriteFile(tmp, []byte(body), mode); err != nil {
		return err
	}
	if err := os.Rename(tmp, p); err != nil {
		_ = os.Remove(tmp)
		return err
	}
	return nil
}

// setupCheck: kan de Go-agent hier naast de bash-agent ingericht worden? Een lege tekst = ja.
func setupCheck(conf map[string]string, kdir string) string {
	switch {
	case setupRoot() == "" && !isRoot():
		return "niet als root gestart"
	case isTrueNAS():
		return "TrueNAS SCALE wordt nog niet ondersteund (/usr en /etc komen bij elke update terug)"
	case setupRoot() == "" && (!haveCmd("systemctl") || !dirExists("/run/systemd/system")):
		return "deze server gebruikt geen systemd"
	case goArch() == "":
		return "geen Go-agent voor deze processor"
	case conf == nil:
		return "de instellingen van de bash-agent (/etc/default/rzmon-agent) zijn niet te lezen"
	case kdir == "":
		return "de bash-agent heeft nog geen eigen sleutel (koppel hem eerst met een koppelcode)"
	}
	return ""
}

func dirExists(p string) bool {
	st, err := os.Stat(p)
	return err == nil && st.IsDir()
}

// setupKeyDir: de sleutelmap van de bash-agent (waar agent.key staat)
func setupKeyDir(conf map[string]string) string {
	for _, d := range bashKeyDirs(conf) {
		if st, err := os.Stat(filepath.Join(setupRoot(), d, "agent.key")); err == nil && st.Size() > 0 {
			return d
		}
	}
	return ""
}

func systemctl(args ...string) (string, int) {
	if setupRoot() != "" {
		return "", 0
	}
	return stdoutOf(30*time.Second, "systemctl", args...)
}

// cmdSetup: "rzsense setup" (door de bash-agent gestart, of met de hand). Schrijft de uitkomst ook in setup.last.
func cmdSetup() int {
	msg, err := doSetup()
	stamp := time.Now().Format("2006-01-02 15:04:05")
	if err != nil {
		writeState("setup.last", stamp+" ✘ "+err.Error())
		fmt.Fprintln(os.Stderr, "✘", err)
		return 1
	}
	writeState("setup.last", stamp+" ✔ "+msg)
	fmt.Println("✔", msg)
	return 0
}

func doSetup() (string, error) {
	conf, cerr := readShellConf(setupPath(bashConfPath()))
	if cerr != nil {
		conf = nil
	}
	kdir := ""
	if conf != nil {
		kdir = setupKeyDir(conf)
	}
	if why := setupCheck(conf, kdir); why != "" {
		return "", fmt.Errorf("%s", why)
	}
	data := dataDir()
	if err := os.MkdirAll(setupPath(data), 0o700); err != nil {
		return "", fmt.Errorf("kan %s niet maken: %w", data, err)
	}
	if setupRoot() == "" {
		if _, err := os.Lstat(setupLink); os.IsNotExist(err) {
			_ = os.Symlink(setupBin, setupLink)
		}
	}
	_ = os.Remove(setupPath(setupCron))
	unit := setupShadowUnit(setupBin, data, kdir, haveCmd("podman"), isPve())
	if err := writeAtomic(setupPath(unitPath()), unit, 0o644); err != nil {
		return "", fmt.Errorf("de proefdienst neerzetten: %w", err)
	}
	if err := writeAtomic(setupPath(setupFallbackBin), setupFallbackScript, 0o755); err != nil {
		return "", fmt.Errorf("het bewakertje neerzetten: %w", err)
	}
	fb := "/etc/systemd/system/rzsense-fallback"
	if err := writeAtomic(setupPath(fb+".service"), setupFallbackService, 0o644); err != nil {
		return "", err
	}
	if err := writeAtomic(setupPath(fb+".timer"), setupFallbackTimer, 0o644); err != nil {
		return "", err
	}
	_, _ = systemctl("daemon-reload")
	if out, rc := systemctl("enable", "--now", "rzsense-fallback.timer"); rc != 0 {
		return "", fmt.Errorf("het bewakertje start niet: %s", strings.TrimSpace(out))
	}
	if setupRoot() != "" {
		return "ingericht (test)", nil
	}
	// Liefst de daemon (met workers en de watchdog); kan dat niet, dan de timer
	if _, err := os.Stat(daemonUnitPath()); err == nil && ownDaemonUnit() {
		_, _ = systemctl("restart", daemonName)
		return "ingericht; de daemon " + daemonName + " draait", nil
	}
	if moved, err := toDaemon(); err == nil && moved {
		return "ingericht; de daemon " + daemonName + " draait (elke minuut een ronde, als proef naast de bash-agent)", nil
	}
	if err := writeAtomic(strings.TrimSuffix(unitPath(), ".service")+".timer", setupShadowTimer, 0o644); err != nil {
		return "", err
	}
	_, _ = systemctl("daemon-reload")
	if out, rc := systemctl("enable", "--now", shadowTimer); rc != 0 {
		return "", fmt.Errorf("de timer start niet: %s", strings.TrimSpace(out))
	}
	return "ingericht; " + shadowTimer + " loopt (de daemon kon hier niet)", nil
}
