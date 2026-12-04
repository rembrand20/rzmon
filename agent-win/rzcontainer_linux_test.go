package main

import (
	"os"
	"path/filepath"
	"testing"
)

// 0.45.2: RzSense in zijn eigen container herkennen (andere root, met de bestanden van RzSense), nooit de agent zelf
func TestRzContainerProc(t *testing.T) {
	proc := t.TempDir()
	mk := func(p string) {
		if err := os.MkdirAll(filepath.Join(proc, p), 0o755); err != nil {
			t.Fatal(err)
		}
	}
	touch := func(p string) {
		mk(filepath.Dir(p))
		if err := os.WriteFile(filepath.Join(proc, p), nil, 0o644); err != nil {
			t.Fatal(err)
		}
	}
	mk("self/root")
	touch("10/root/app/cron/run.php")
	touch("10/root/app/src/Edr.php")
	touch("11/root/app/cron/run.php") // alleen de cron: niet genoeg
	mk("12/root")
	if err := os.Symlink(filepath.Join(proc, "self/root"), filepath.Join(proc, "12/root/x")); err != nil {
		t.Fatal(err)
	}
	if !rzContainerProc(proc, "10", "/app") {
		t.Error("de container van RzSense hoort herkend te worden")
	}
	if rzContainerProc(proc, "11", "/app") {
		t.Error("zonder src/Edr.php is het niet RzSense")
	}
	if rzContainerProc(proc, "10", "") || rzContainerProc(proc, "", "/app") || rzContainerProc(proc, "99", "/app") {
		t.Error("zonder map, zonder pid of zonder proces hoort het nooit RzSense te zijn")
	}
	// dezelfde root als de agent: nooit (op de server zelf beslist de gewone herkenning)
	if err := os.Remove(filepath.Join(proc, "self/root")); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(filepath.Join(proc, "10/root"), filepath.Join(proc, "self/root")); err != nil {
		t.Fatal(err)
	}
	if rzContainerProc(proc, "10", "/app") {
		t.Error("een proces met dezelfde root als de agent is geen container")
	}
}
