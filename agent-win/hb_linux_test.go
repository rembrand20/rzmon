//go:build linux

package main

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
)

// 0.55.0: rzmon-hb in de Go-agent schrijft precies wat de agent meestuurt
func TestHbWriteAndCollect(t *testing.T) {
	d := t.TempDir()
	conf := filepath.Join(d, "conf")
	spool := filepath.Join(d, "spool")
	if err := os.WriteFile(conf, []byte("HB_DIR="+spool+"\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	t.Setenv("RZSENSE_BASH_CONF", conf)
	if rc := cmdHb([]string{"gluetun-rotate", "success", `nieuw "IP"`, "<ok>", "--value", "3.5"}); rc != 0 {
		t.Fatalf("rc %d", rc)
	}
	if rc := cmdHb([]string{"slecht naam"}); rc != 2 {
		t.Fatalf("ongeldige naam: rc %d", rc)
	}
	if rc := cmdHb([]string{"x", "ok", "--value", "veel"}); rc != 0 {
		t.Fatalf("ongeldige waarde wordt genegeerd: rc %d", rc)
	}
	got := collectHeartbeatsLinux()
	if len(got) != 2 {
		t.Fatalf("verwacht 2 regels, kreeg %d", len(got))
	}
	all := string(got[0]) + string(got[1])
	for _, want := range []string{`"n":"gluetun-rotate","s":"ok"`, `,"v":3.5,`, `"m":"nieuw \"IP\" <ok>"`, `"n":"x","s":"ok"`} {
		if !strings.Contains(all, want) {
			t.Errorf("%s ontbreekt in %s", want, all)
		}
	}
	if strings.Contains(string(got[1]), `"v"`) && strings.Contains(string(got[1]), `"n":"x"`) {
		t.Errorf("ongeldige --value meegestuurd: %s", got[1])
	}
	if !isHbCall([]string{"/usr/local/bin/rzmon-hb", "a"}) || isHbCall([]string{"/usr/local/bin/rzsense", "hb"}) {
		t.Error("isHbCall herkent de link niet goed")
	}
}

// 0.55.0: een kapotte rzmon-hb (het script van de bash-agent is weg) gaat naar rzsense wijzen; iets eigens blijft
func TestHbRelink(t *testing.T) {
	if os.Geteuid() != 0 {
		t.Skip("alleen als root")
	}
	root := t.TempDir()
	t.Setenv("RZSENSE_TEST_ROOTFS", root)
	t.Setenv("RZSENSE_OWN_CONF", filepath.Join(root, "bestaat-niet"))
	bin := filepath.Join(root, "usr/local/bin")
	if err := os.MkdirAll(bin, 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(bin, "rzsense"), []byte("x"), 0o755); err != nil {
		t.Fatal(err)
	}
	link := filepath.Join(bin, "rzmon-hb")
	_ = os.Symlink("/usr/local/bin/rzmon-agent.sh", link) // wijst nergens heen
	if m := hbRelink("/usr/local/bin/rzsense"); m == "" {
		t.Fatal("kapotte link niet hersteld")
	}
	if tg, _ := os.Readlink(link); tg != "/usr/local/bin/rzsense" {
		t.Fatalf("link wijst naar %q", tg)
	}
	if m := hbRelink("/usr/local/bin/rzsense"); m != "" {
		t.Fatalf("tweede keer niets te doen, kreeg %q", m)
	}
	// een eigen bestand blijft staan
	_ = os.Remove(link)
	_ = os.WriteFile(link, []byte("#!/bin/sh\n"), 0o755)
	if m := hbRelink("/usr/local/bin/rzsense"); m != "" {
		t.Fatalf("eigen bestand aangepast: %q", m)
	}
	// een werkende link naar de bash-agent blijft staan zolang die er is
	_ = os.Remove(link)
	sh := filepath.Join(root, "agent", "rzmon-agent.sh")
	_ = os.MkdirAll(filepath.Dir(sh), 0o755)
	_ = os.WriteFile(sh, []byte("#!/bin/sh\n"), 0o755)
	_ = os.Symlink(sh, link)
	if m := hbRelink("/usr/local/bin/rzsense"); m != "" {
		t.Fatalf("werkende bash-agent: link aangepast: %q", m)
	}
}
