//go:build linux

package main

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
)

// "rzsense setup" richt de Go-agent in zoals install-rzsense.sh: proefdienst met afscherming, het bewakertje en de timer.
func TestSetupWritesUnits(t *testing.T) {
	root := t.TempDir()
	t.Setenv("RZSENSE_TEST_SETUP_ROOT", root)
	t.Setenv("RZSENSE_TEST_ROOT", "1")
	t.Setenv("RZSENSE_DATA", "/var/lib/rzsense")
	// zonder instellingen van de bash-agent: niet inrichten
	if _, err := doSetup(); err == nil || !strings.Contains(err.Error(), "niet te lezen") {
		t.Fatalf("zonder bash-agent: %v", err)
	}
	os.MkdirAll(filepath.Join(root, "etc/default"), 0o755)
	os.WriteFile(filepath.Join(root, "etc/default/rzmon-agent"), []byte("MONITOR_URL=\"https://rz.test\"\nAGENT_DIR=\"/opt/rzmon\"\n"), 0o600)
	if _, err := doSetup(); err == nil || !strings.Contains(err.Error(), "sleutel") {
		t.Fatalf("zonder sleutel: %v", err)
	}
	os.MkdirAll(filepath.Join(root, "opt/rzmon/keys"), 0o700)
	os.WriteFile(filepath.Join(root, "opt/rzmon/keys/agent.key"), []byte("x"), 0o600)
	os.WriteFile(filepath.Join(root, "etc/cron.d/rzsense-shadow"), []byte("oud"), 0o644)
	if msg, err := doSetup(); err != nil || msg != "ingericht (test)" {
		t.Fatalf("inrichten: %q %v", msg, err)
	}
	unit, _ := os.ReadFile(filepath.Join(root, "etc/systemd/system/rzsense-shadow.service"))
	if !strings.Contains(string(unit), "ExecStart=/usr/local/bin/rzsense shadow --quiet") || (!haveCmd("podman") && !strings.Contains(string(unit), "/opt/rzmon/keys")) { // met Podman: ProtectSystem=full zonder sleutelmap
		t.Fatalf("proefdienst: %s", unit)
	}
	fb, err := os.Stat(filepath.Join(root, "usr/local/sbin/rzsense-fallback"))
	if err != nil || fb.Mode().Perm() != 0o755 {
		t.Fatalf("bewakertje: %v", err)
	}
	for _, f := range []string{"etc/systemd/system/rzsense-fallback.service", "etc/systemd/system/rzsense-fallback.timer"} {
		if _, err := os.Stat(filepath.Join(root, f)); err != nil {
			t.Fatalf("%s ontbreekt", f)
		}
	}
	if _, err := os.Stat(filepath.Join(root, "etc/cron.d/rzsense-shadow")); err == nil {
		t.Fatal("de oude cronjob blijft staan")
	}
}

func TestSetupShadowUnitHardening(t *testing.T) {
	strict := setupShadowUnit("/usr/local/bin/rzsense", "/var/lib/rzsense", "/var/lib/rzmon-agent", false, true)
	if !strings.Contains(strict, "ProtectSystem=strict") || !strings.Contains(strict, " /run\n") {
		t.Fatalf("strikt, met /run op Proxmox: %s", strict)
	}
	pod := setupShadowUnit("/usr/local/bin/rzsense", "/var/lib/rzsense", "/var/lib/rzmon-agent", true, false)
	if !strings.Contains(pod, "ProtectSystem=full") || !strings.Contains(pod, "-/etc/containers") {
		t.Fatalf("podman: %s", pod)
	}
}
