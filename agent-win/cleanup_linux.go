//go:build linux

package main

// 0.43.0: de bash-agent opruimen (fase 4). Alleen op verzoek van RzSense (jouw klik in de Agent Manager, na een
// bedenktijd van 5 dagen (RzSense 1.406.0; was 7) waarin de Go-agent het werk deed zonder terug te vallen), of met de hand:
// "sudo rzsense cleanup-bash". Buiten de afscherming van de dienst (een tijdelijke systemd-eenheid), want het schrijft
// in /etc en /usr/local.
//
//  1. Eerst een reservekopie van alles wat weggaat of verandert: /var/lib/rzsense/bash-backup-<tijd>.tar.gz (30 dagen
//     bewaard; alleen root).
//  2. Dan overnemen: de instellingen van /etc/default/rzmon-agent naar /etc/rzsense/agent.conf, en de sleutel met de
//     adressen en vingerafdrukken (agent.key, url, url.pins, reserve …) naar /var/lib/rzsense/keys. Vanaf dan is de
//     Go-agent zelfstandig (standalone_linux.go).
//  3. Dan weghalen: de timers en diensten van de bash-agent (rzmon-agent, rzmon-agent-guard, rzmon-watch), de cronjob,
//     het script, rzmon-agent-setup, de oude instellingen en sleutelmap, en het bewakertje van de Go-agent
//     (rzsense-fallback): er is geen bash-agent meer om op terug te vallen.
//
// Blijft staan: /var/cache/rzmon-agent (de stand die de Go-agent ook gebruikt: logins, updates, IDS) en rzmon-hb met zijn
// wachtrij (/var/spool/rzmon-agent), want die gebruiken je eigen scripts. 0.55.0: rzmon-hb was een link naar het script
// van de bash-agent; hij wijst nu naar rzsense, dat rzmon-hb zelf afhandelt (hb_linux.go).
//
// Gaat er iets mis vóór stap 3, dan verandert er niets aan de bash-agent: de eigen instellingen gaan weer weg.

import (
	"archive/tar"
	"compress/gzip"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"strings"
	"time"
)

// De bestanden van de bash-agent (zoals install-agent.sh ze neerzet)
var bashFiles = []string{
	"/usr/local/bin/rzmon-agent.sh", "/usr/local/sbin/rzmon-agent-setup", "/usr/sbin/rzmon-agent-setup",
	"/etc/systemd/system/rzmon-agent.service", "/etc/systemd/system/rzmon-agent.timer", "/etc/systemd/system/rzmon-watch.service",
	"/etc/systemd/system/rzmon-agent-guard.service", "/etc/systemd/system/rzmon-agent-guard.timer", "/etc/cron.d/rzmon-agent",
}

var bashUnits = []string{"rzmon-agent.timer", "rzmon-agent.service", "rzmon-agent-guard.timer", "rzmon-agent-guard.service", "rzmon-watch.service"}

var fallbackFiles = []string{"/etc/systemd/system/rzsense-fallback.service", "/etc/systemd/system/rzsense-fallback.timer", "/usr/local/sbin/rzsense-fallback"}

// cleanupRoot: voor de tests een andere wortel (alle vaste paden komen daaronder)
func cleanupRoot(p string) string {
	if r := os.Getenv("RZSENSE_TEST_ROOTFS"); r != "" {
		return filepath.Join(r, p)
	}
	return p
}

// cleanupBash: de bash-agent opruimen. Geeft een korte uitkomst, of een fout (dan is er niets weggehaald).
func cleanupBash() (string, error) {
	if standalone() {
		return "de bash-agent was al opgeruimd", nil
	}
	if !modeActive() {
		return "", fmt.Errorf("de Go-agent doet het werk niet: opruimen kan pas na het overnemen")
	}
	c, err := loadBashConfig()
	if err != nil || c.Key == "" {
		return "", fmt.Errorf("instellingen of sleutel van de bash-agent niet te lezen: %v", err)
	}
	confPath := bashConfPath()
	keyDir := c.extra["key_dir"]
	// 1. Reservekopie
	stamp := time.Now().Format("20060102-150405")
	backup := filepath.Join(dataDir(), "bash-backup-"+stamp+".tar.gz")
	files := []string{confPath}
	for _, f := range append(append([]string{}, bashFiles...), fallbackFiles...) {
		files = append(files, cleanupRoot(f))
	}
	if keyDir != "" {
		if ents, err := os.ReadDir(keyDir); err == nil {
			for _, e := range ents {
				if e.Type().IsRegular() {
					files = append(files, filepath.Join(keyDir, e.Name()))
				}
			}
		}
	}
	if err := writeBackup(backup, files); err != nil {
		return "", fmt.Errorf("reservekopie mislukt (er is niets veranderd): %w", err)
	}
	// 2. Overnemen: eigen instellingen en sleutelmap
	conf, err := readShellConf(confPath)
	if err != nil {
		return "", fmt.Errorf("instellingen niet te lezen: %w", err)
	}
	ownDir := ownKeyDir()
	if err := os.MkdirAll(ownDir, 0o700); err != nil {
		return "", err
	}
	if keyDir != "" {
		ents, _ := os.ReadDir(keyDir)
		for _, e := range ents {
			if !e.Type().IsRegular() {
				continue
			}
			b, err := os.ReadFile(filepath.Join(keyDir, e.Name()))
			if err != nil {
				return "", fmt.Errorf("%s niet te lezen: %w", e.Name(), err)
			}
			if err := os.WriteFile(filepath.Join(ownDir, e.Name()), b, 0o600); err != nil {
				return "", fmt.Errorf("%s niet over te nemen: %w", e.Name(), err)
			}
		}
	}
	set := map[string]string{}
	for k, v := range conf {
		if k == "AGENT_DIR" || k == "TOKEN" || k == "ENC_KEY" { // de oude manier van koppelen en de bash-map: niet meer nodig
			continue
		}
		set[k] = v
	}
	own := ownConfPath()
	if err := writeOwnConf(own, set); err != nil {
		return "", fmt.Errorf("eigen instellingen niet te schrijven: %w", err)
	}
	// Klopt het? De eigen instellingen moeten dezelfde sleutel en hetzelfde adres opleveren
	c2, err := loadBashConfig()
	if err != nil || c2.Key != c.Key || c2.URL != c.URL {
		_ = os.Remove(own)
		return "", fmt.Errorf("de overgenomen instellingen kloppen niet (er is niets weggehaald)")
	}
	// 3. Weghalen
	for _, u := range append(bashUnits, "rzsense-fallback.timer", "rzsense-fallback.service") {
		_ = systemctlDo("disable", "--now", u)
	}
	var gone []string
	for _, f := range append(append([]string{}, bashFiles...), fallbackFiles...) {
		if err := os.Remove(cleanupRoot(f)); err == nil {
			gone = append(gone, f)
		}
	}
	if err := os.Remove(confPath); err == nil {
		gone = append(gone, confPath)
	}
	if keyDir != "" && keyDir != ownDir {
		_ = os.RemoveAll(keyDir) // de kopie staat in de eigen sleutelmap en in de reservekopie
		gone = append(gone, keyDir)
	}
	_ = systemctlDo("daemon-reload")
	relinked := hbRelink(setupBin) // 0.55.0: rzmon-hb wees naar het script dat net weg is
	writeState("mode", "active")
	dropState("bash.watch")
	msg := fmt.Sprintf("bash-agent opgeruimd: %d bestanden weg, instellingen in %s, reservekopie %s", len(gone), own, backup)
	if relinked != "" {
		msg += "; " + relinked
	}
	writeState("cleanup.last", time.Now().Format("2006-01-02 15:04:05")+" ✔ "+msg)
	return msg, nil
}

// writeBackup: de bestanden die er zijn in een tar.gz (alleen root)
func writeBackup(path string, files []string) error {
	if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
		return err
	}
	f, err := os.OpenFile(path, os.O_CREATE|os.O_WRONLY|os.O_TRUNC, 0o600)
	if err != nil {
		return err
	}
	zw := gzip.NewWriter(f)
	tw := tar.NewWriter(zw)
	n := 0
	for _, p := range files {
		st, err := os.Lstat(p)
		if err != nil || !st.Mode().IsRegular() {
			continue
		}
		hdr, err := tar.FileInfoHeader(st, "")
		if err != nil {
			continue
		}
		hdr.Name = strings.TrimPrefix(p, "/")
		if err := tw.WriteHeader(hdr); err != nil {
			f.Close()
			return err
		}
		src, err := os.Open(p)
		if err != nil {
			f.Close()
			return err
		}
		_, err = io.Copy(tw, src)
		src.Close()
		if err != nil {
			f.Close()
			return err
		}
		n++
	}
	if err := tw.Close(); err != nil {
		f.Close()
		return err
	}
	if err := zw.Close(); err != nil {
		f.Close()
		return err
	}
	if n == 0 {
		f.Close()
		_ = os.Remove(path)
		return fmt.Errorf("geen bestanden gevonden om te bewaren")
	}
	return f.Close()
}

// pruneBackups: reservekopieën ouder dan 30 dagen weg
func pruneBackups() {
	ents, _ := os.ReadDir(dataDir())
	for _, e := range ents {
		if !strings.HasPrefix(e.Name(), "bash-backup-") || !strings.HasSuffix(e.Name(), ".tar.gz") {
			continue
		}
		if info, err := e.Info(); err == nil && time.Since(info.ModTime()) > 30*24*time.Hour {
			_ = os.Remove(filepath.Join(dataDir(), e.Name()))
		}
	}
}

// cleanupAuto: in een ronde, op verzoek van RzSense. Buiten de afscherming via een tijdelijke systemd-eenheid.
func cleanupAuto() {
	stamp := time.Now().Format("2006-01-02 15:04:05")
	if sandboxed() {
		out, ok := outsideSelf(5*time.Minute, "cleanup-bash")
		if !ok {
			writeState("cleanup.last", stamp+" ✘ opruimen mislukt: "+cutRunes(oneLine(out), 300))
		}
		return
	}
	if _, err := cleanupBash(); err != nil {
		writeState("cleanup.last", stamp+" ✘ opruimen mislukt: "+err.Error())
	}
}

// cmdCleanupBash: "rzsense cleanup-bash" (met de hand als root, of door de agent zelf buiten de afscherming)
func cmdCleanupBash() int {
	msg, err := cleanupBash()
	if err != nil {
		writeState("cleanup.last", time.Now().Format("2006-01-02 15:04:05")+" ✘ opruimen mislukt: "+err.Error())
		fmt.Fprintln(os.Stderr, "✘ Opruimen mislukt:", err)
		return 1
	}
	fmt.Println("✔", msg)
	return 0
}
