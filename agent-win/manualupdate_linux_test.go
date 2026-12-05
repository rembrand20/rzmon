//go:build linux

package main

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
)

const oldUnit = `[Unit]
Description=RzSense Go-agent: proefronde naast de bash-agent
After=network-online.target

[Service]
Type=oneshot
ExecStart=/usr/local/bin/rzsense shadow --quiet
Nice=10
TimeoutStartSec=5min
NoNewPrivileges=yes
ProtectSystem=strict
ProtectHome=read-only
PrivateTmp=yes
ReadWritePaths=/var/lib/rzsense /usr/local/bin /var/lib/rzmon-agent -/var/cache/rzmon-agent
`

func TestUnitHardened(t *testing.T) {
	if _, ok := unitHardened(oldUnit, false); ok {
		t.Fatal("zonder podman hoort de dienst te blijven zoals hij is")
	}
	got, ok := unitHardened(oldUnit, true)
	if !ok {
		t.Fatal("met podman hoort de dienst aangepast te worden")
	}
	for _, want := range []string{"\nNoNewPrivileges=no\n", "\nProtectSystem=full\n", "\nProtectHome=no\n", "\nPrivateTmp=yes\n",
		"\nReadWritePaths=/usr/local/bin -/etc/containers\n", "\nExecStart=/usr/local/bin/rzsense shadow --quiet\n"} {
		if !strings.Contains(got, want) {
			t.Errorf("mist %q in:\n%s", want, got)
		}
	}
	if strings.Contains(got, "strict") || strings.Contains(got, "read-only") {
		t.Errorf("de strenge regels horen weg te zijn:\n%s", got)
	}
	if _, ok := unitHardened(got, true); ok {
		t.Error("een al aangepaste dienst hoort niet nog eens te veranderen")
	}
	if _, ok := unitHardened(strings.Replace(oldUnit, "RzSense Go-agent", "iets anders", 1), true); ok {
		t.Error("een andere dienst hoort ongemoeid te blijven")
	}
}

// 0.45.3: op Proxmox mag de dienst in /run schrijven (het slot van pvesm), anders lijkt local-lvm niet actief
func TestUnitPve(t *testing.T) {
	if _, ok := unitPve(oldUnit, false); ok {
		t.Fatal("zonder Proxmox hoort de dienst te blijven zoals hij is")
	}
	got, ok := unitPve(oldUnit, true)
	if !ok || !strings.Contains(got, "\nReadWritePaths=/var/lib/rzsense /usr/local/bin /var/lib/rzmon-agent -/var/cache/rzmon-agent /run\n") {
		t.Fatalf("met Proxmox hoort /run erbij: %v\n%s", ok, got)
	}
	if _, ok := unitPve(got, true); ok {
		t.Error("een al aangepaste dienst hoort niet nog eens te veranderen")
	}
	if full, _ := unitHardened(oldUnit, true); full != oldUnit {
		if _, ok := unitPve(full, true); ok {
			t.Error("met ProtectSystem=full is /run al beschrijfbaar")
		}
	}
	if u := daemonUnitFrom("", "/x"); true {
		if s, ok := unitPve(u, true); !ok || !strings.Contains(s, " /run\n") {
			t.Fatalf("ook de daemon: %v\n%s", ok, s)
		}
	}
}

func TestRefreshUnitFile(t *testing.T) {
	if !haveCmd("podman") {
		dir := t.TempDir()
		fake := filepath.Join(dir, "podman")
		if err := os.WriteFile(fake, []byte("#!/bin/sh\nexit 0\n"), 0o755); err != nil {
			t.Fatal(err)
		}
		t.Setenv("PATH", dir+":"+os.Getenv("PATH"))
	}
	p := filepath.Join(t.TempDir(), "rzsense-shadow.service")
	t.Setenv("RZSENSE_TEST_UNIT", p)
	if changed, err := refreshUnit(); changed || err != nil {
		t.Fatalf("zonder dienst hoort er niets te gebeuren: %v %v", changed, err)
	}
	if err := os.WriteFile(p, []byte(oldUnit), 0o644); err != nil {
		t.Fatal(err)
	}
	if changed, err := refreshUnit(); !changed || err != nil {
		t.Fatalf("de dienst hoort aangepast te worden: %v %v", changed, err)
	}
	b, _ := os.ReadFile(p)
	if !strings.Contains(string(b), "\nProtectSystem=full\n") {
		t.Fatalf("niet aangepast:\n%s", b)
	}
	if changed, _ := refreshUnit(); changed {
		t.Fatal("een tweede keer hoort er niets te veranderen")
	}
}
