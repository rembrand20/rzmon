//go:build linux

package main

// 0.37.0: met de hand bijwerken ("sudo rzsense update") en de eigen dienst goed zetten.
//
// Het automatische bijwerken (in een proefronde of een echt rapport, als RzSense een nieuwere versie meldt) blijft de
// gewone weg. Met de hand gaat het via dezelfde controles: de handtekening van de ontwikkelaar moet kloppen (de publieke
// sleutel zit in de agent zelf), de versie moet echt nieuwer zijn en het nieuwe bestand moet hier draaien. De versie
// komt uit het ondertekende bestand zelf, dus RzSense hoeft daar niets voor te weten. REMOTE_UPDATE=0 geldt hier niet:
// dat zet alleen het bijwerken vanuit RzSense uit, en dit start je zelf als root.
//
// De dienst: oudere installaties schreven rzsense-shadow.service met ProtectSystem=strict. Dan mag podman zijn opslag
// niet gebruiken. Met podman op de server krijgt de dienst dezelfde afscherming als die van de bash-agent (zoals
// install-rzsense.sh hem nu schrijft). Automatisch alleen als bijwerken vanuit RzSense aan staat.

import (
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"time"
)

func unitPath() string {
	if p := os.Getenv("RZSENSE_TEST_UNIT"); p != "" {
		return p
	}
	return "/etc/systemd/system/rzsense-shadow.service"
}

// unitHardened: de dienst zoals hij met podman hoort; ok = er verandert iets
func unitHardened(s string, podman bool) (string, bool) {
	if !podman || !strings.Contains(s, "Description=RzSense Go-agent") || !strings.Contains(s, "\nProtectSystem=strict\n") {
		return s, false
	}
	lines := strings.Split(s, "\n")
	for i, l := range lines {
		switch {
		case l == "NoNewPrivileges=yes":
			lines[i] = "NoNewPrivileges=no"
		case l == "ProtectSystem=strict":
			lines[i] = "ProtectSystem=full"
		case l == "ProtectHome=read-only":
			lines[i] = "ProtectHome=no"
		case strings.HasPrefix(l, "ReadWritePaths="):
			lines[i] = "ReadWritePaths=/usr/local/bin -/etc/containers"
		}
	}
	return strings.Join(lines, "\n"), true
}

// unitPve: op een Proxmox-host (0.45.3) moet /run beschrijfbaar zijn. pvesm zet daar een slot
// (/run/pve-storage-lvm-status.lock, en LVM in /run/lock/lvm); met ProtectSystem=strict lukt dat niet en meldt Proxmox
// local-lvm als "niet actief", wat in RzSense een storing gaf die er niet was. ok = er verandert iets.
func unitPve(s string, pve bool) (string, bool) {
	if !pve || !strings.Contains(s, "Description=RzSense Go-agent") || !strings.Contains(s, "\nProtectSystem=strict\n") {
		return s, false
	}
	lines := strings.Split(s, "\n")
	for i, l := range lines {
		if !strings.HasPrefix(l, "ReadWritePaths=") {
			continue
		}
		for _, f := range strings.Fields(strings.TrimPrefix(l, "ReadWritePaths=")) {
			if strings.TrimPrefix(f, "-") == "/run" {
				return s, false
			}
		}
		lines[i] = l + " /run"
		return strings.Join(lines, "\n"), true
	}
	return s, false
}

// isPve: draait dit op een Proxmox-host?
func isPve() bool { return haveCmd("pvesh") || haveCmd("pvesm") }

// refreshUnit: de diensten goed zetten als dat nodig is (de proefdienst en de daemon). changed = er is iets aangepast.
func refreshUnit() (changed bool, err error) {
	for _, p := range []string{unitPath(), daemonUnitPath()} {
		c, err := refreshUnitAt(p)
		if err != nil {
			return changed, err
		}
		if c && p == daemonUnitPath() && os.Getenv("RZSENSE_TEST_UNIT") == "" {
			_, _ = run(30*time.Second, "systemctl", "try-restart", "--no-block", daemonName) // de nieuwe afscherming geldt pas na herstarten
		}
		changed = changed || c
	}
	return changed, nil
}

func refreshUnitAt(p string) (changed bool, err error) {
	b, err := os.ReadFile(p)
	if err != nil {
		return false, nil // geen dienst (cron of geen systemd): niets te doen
	}
	s, ok := unitHardened(string(b), haveCmd("podman"))
	s, ok2 := unitNotify(s) // 0.40.0: de daemon met de systemd-watchdog
	s, ok3 := unitPve(s, isPve())
	if !ok && !ok2 && !ok3 {
		return false, nil
	}
	tmp := filepath.Join(filepath.Dir(p), "."+filepath.Base(p)+".new")
	if err := os.WriteFile(tmp, []byte(s), 0o644); err != nil {
		return false, err
	}
	if err := os.Rename(tmp, p); err != nil {
		_ = os.Remove(tmp)
		return false, err
	}
	if os.Getenv("RZSENSE_TEST_UNIT") == "" {
		_, _ = run(30*time.Second, "systemctl", "daemon-reload")
	}
	return true, nil
}

// unitRefreshAuto: in een ronde: alleen als er iets te doen is, en alleen als bijwerken vanuit RzSense aan staat.
// Afgeschermd (/etc alleen-lezen) via een tijdelijke systemd-eenheid.
func unitRefreshAuto() {
	if conf, _ := readShellConf(bashConfPath()); conf["REMOTE_UPDATE"] == "0" {
		return
	}
	need := daemonWanted() && underSystemd() // 0.39.0: van de timer naar de daemon
	for _, p := range []string{unitPath(), daemonUnitPath()} {
		if b, err := os.ReadFile(p); err == nil {
			if _, ok := unitHardened(string(b), haveCmd("podman")); ok {
				need = true
			}
			if _, ok := unitNotify(string(b)); ok {
				need = true
			}
			if _, ok := unitPve(string(b), isPve()); ok {
				need = true
			}
		}
	}
	if !need {
		return
	}
	stamp := time.Now().Format("2006-01-02 15:04:05")
	// Niet elke minuut opnieuw proberen als het niet lukt: eens per uur
	if last := int64(atoiDef(readState("unit.try"), 0)); time.Now().Unix()-last < 3600 {
		return
	}
	writeState("unit.try", fmt.Sprint(time.Now().Unix()))
	if sandboxed() {
		if _, ok := outsideSelf(90*time.Second, "unit-refresh"); !ok {
			writeState("unit.last", stamp+" ✘ de dienst kon niet aangepast worden")
		}
		return
	}
	_ = cmdUnitRefresh()
}

// cmdUnitRefresh: "rzsense unit-refresh" (door de agent zelf gestart, buiten de afscherming)
func cmdUnitRefresh() int {
	changed, err := refreshUnit()
	stamp := time.Now().Format("2006-01-02 15:04:05")
	if err != nil {
		writeState("unit.last", stamp+" ✘ de dienst kon niet aangepast worden voor podman: "+err.Error())
		return 1
	}
	if changed {
		writeState("unit.last", stamp+" ✔ de dienst heeft nu de juiste afscherming (podman of Proxmox)")
	}
	// 0.39.0: van de timer naar de daemon
	moved, err := toDaemon()
	if err != nil {
		writeState("unit.last", stamp+" ✘ overstappen naar de daemon niet gelukt (de timer blijft): "+err.Error())
		fmt.Fprintln(os.Stderr, "✘ Overstappen naar de daemon niet gelukt (de timer blijft):", err)
		return 1
	}
	if moved {
		writeState("unit.last", stamp+" ✔ overgestapt van de timer naar de daemon ("+daemonName+")")
		fmt.Println("✔ De Go-agent draait nu als daemon (" + daemonName + ")")
	}
	return 0
}

// fetchSigned: het bestand en de handtekening voor deze processor, met een kloppende handtekening
func fetchSigned(c *Config) ([]byte, string, error) {
	bin, err := call(c.URL, c.Pin, "GET", "agent_go_bin&arch="+goArch(), nil, nil, 120*time.Second)
	if err != nil || bin.Code != 200 {
		return nil, "", fmt.Errorf("downloaden: %s", errOrCode(err, bin))
	}
	sig, err := call(c.URL, c.Pin, "GET", "agent_go_sig&arch="+goArch(), nil, nil, 20*time.Second)
	if err != nil || sig.Code != 200 {
		return nil, "", fmt.Errorf("handtekening ophalen: %s", errOrCode(err, sig))
	}
	if err := verifyExe(bin.Body, string(sig.Body), ""); err != nil {
		return nil, "", err
	}
	return bin.Body, string(sig.Body), nil
}

// signedVersion: welke versie meldt het (al gecontroleerde) bestand? Even naast het huidige gezet en gestart.
func signedVersion(body []byte, dir string) (string, error) {
	tmp := filepath.Join(dir, "rzsense.check") // 0.45.3: geen verborgen naam (de EDR meldt verborgen programma's)
	if err := os.WriteFile(tmp, body, 0o755); err != nil {
		return "", fmt.Errorf("kan niet schrijven in %s: %w", dir, err)
	}
	defer os.Remove(tmp)
	out, err := exec.Command(tmp, "version").Output()
	v := strings.TrimPrefix(strings.TrimSpace(string(out)), "rzsense ")
	if err != nil || !verRe.MatchString(v) {
		return "", fmt.Errorf("het nieuwe bestand draait hier niet")
	}
	return v, nil
}

// cmdUpdate: "sudo rzsense update [--check]"
func cmdUpdate(check bool) int {
	if os.Geteuid() != 0 && os.Getenv("RZSENSE_TEST_UNIT") == "" {
		fmt.Fprintln(os.Stderr, "✘ Voer dit uit als root: sudo rzsense update")
		return 1
	}
	if goArch() == "" {
		fmt.Fprintln(os.Stderr, "✘ RzSense levert geen Go-agent voor deze processor")
		return 1
	}
	c, err := loadBashConfig()
	if err != nil {
		fmt.Fprintln(os.Stderr, "✘", err)
		return 1
	}
	self, err := os.Executable()
	if err == nil {
		if real, e := filepath.EvalSymlinks(self); e == nil {
			self = real
		}
	}
	if err != nil {
		fmt.Fprintln(os.Stderr, "✘", err)
		return 1
	}
	fmt.Println("Nieuwste Go-agent ophalen bij " + c.URL + " …")
	body, _, err := fetchSigned(c)
	var v string
	if err == nil {
		v, err = signedVersion(body, filepath.Dir(self))
	}
	if err != nil {
		fmt.Fprintln(os.Stderr, "✘ Bijwerken niet gelukt:", err)
		return 1
	}
	fmt.Printf("✔ Handtekening van de ontwikkelaar klopt (versie %s)\n", v)
	rc := 0
	switch {
	case !newerVersion(v, Version):
		fmt.Printf("✔ Deze server heeft al de nieuwste versie (%s)\n", Version)
	case check:
		fmt.Printf("ℹ Er is een nieuwere versie: %s (nu %s). Bijwerken: sudo rzsense update\n", v, Version)
	default:
		stamp := time.Now().Format("2006-01-02 15:04:05")
		if err := placeNew(body, v, self); err != nil {
			writeState("update.last", stamp+" ✘ bijwerken naar "+v+" (met de hand) mislukt: "+err.Error())
			fmt.Fprintln(os.Stderr, "✘ Bijwerken niet gelukt:", err)
			rc = 1
		} else {
			writeState("update.last", fmt.Sprintf("%s ✔ met de hand bijgewerkt van %s naar %s", stamp, Version, v))
			fmt.Printf("✔ Bijgewerkt van %s naar %s\n", Version, v)
		}
	}
	if check {
		if b, err := os.ReadFile(unitPath()); err == nil {
			if _, ok := unitHardened(string(b), haveCmd("podman")); ok {
				fmt.Println("ℹ De dienst krijgt bij bijwerken de afscherming voor podman (zoals de bash-agent)")
			}
		}
		return rc
	}
	if cmdUnitRefresh() != 0 { // podman en (0.39.0) de daemon
		rc = 1
	}
	return rc
}
