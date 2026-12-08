//go:build linux

package main

import (
	"os"
	"path/filepath"
	"strconv"
	"testing"
	"time"
)

// 0.50.0: de langzame baan wacht als de server druk is, hooguit 30 minuten; lijsten alleen bij een verandering
func TestCalm(t *testing.T) {
	dir := t.TempDir()
	proc := filepath.Join(dir, "proc")
	_ = os.MkdirAll(filepath.Join(proc, "pressure"), 0o755)
	t.Setenv("RZSENSE_DATA", dir)
	t.Setenv("RZSENSE_TEST_PROC", proc)
	if b, _ := calmBusy(0.5, -1, 1); b {
		t.Fatal("rustig: toch druk")
	}
	if b, why := calmBusy(3.2, -1, 2); !b || why == "" {
		t.Fatal("load boven de cores: niet druk")
	}
	if b, _ := calmBusy(0.9, 55, 4); !b {
		t.Fatal("CPU-druk 55%: niet druk")
	}
	if b, _ := calmBusy(1.5, 10, 4); b {
		t.Fatal("load onder de cores: toch druk")
	}
	_ = os.WriteFile(filepath.Join(proc, "loadavg"), []byte("9.50 4.00 2.00 3/400 1234\n"), 0o644)
	_ = os.WriteFile(filepath.Join(proc, "pressure", "cpu"), []byte("some avg10=12.00 avg60=8.00 avg300=4.00 total=1\nfull avg10=0.00 avg60=0.00 avg300=0.00 total=0\n"), 0o644)
	if l, p := calmLoad(); l != 9.5 || p != 12 {
		t.Fatalf("load en druk gelezen: %v %v", l, p)
	}
	calmStart()
	if heavyOK("updates") || heavyOK("softwarelijst") {
		t.Fatal("druk: de langzame baan ging toch door")
	}
	r := calmReport()
	if r == nil || r["busy"] != true || len(r["skipped"].([]string)) != 2 {
		t.Fatalf("rapport: %v", r)
	}
	// al 31 minuten druk: dan gaat het werk toch door
	writeState("calm.since", strconv.FormatInt(time.Now().Add(-31*time.Minute).Unix(), 10))
	calmStart()
	if !heavyOK("updates") {
		t.Fatal("na 30 minuten uitstel ging het werk nog steeds niet door")
	}
	// weer rustig: het uitstel begint opnieuw
	_ = os.WriteFile(filepath.Join(proc, "loadavg"), []byte("0.10 0.20 0.30 1/400 1234\n"), 0o644)
	calmStart()
	if !heavyOK("updates") || readState("calm.since") != "" {
		t.Fatal("rustig: toch uitgesteld, of de teller bleef staan")
	}
	// met RZSENSE_CALM=0 nooit uitstellen
	_ = os.WriteFile(filepath.Join(proc, "loadavg"), []byte("9.50 4.00 2.00 3/400 1234\n"), 0o644)
	t.Setenv("RZSENSE_CALM", "0")
	calmStart()
	if !heavyOK("updates") {
		t.Fatal("RZSENSE_CALM=0: toch uitgesteld")
	}
}

func TestSendIfChanged(t *testing.T) {
	t.Setenv("RZSENSE_DATA", t.TempDir())
	a := [][]any{{"sshd", 1, "root", "/usr/sbin/sshd"}}
	if sendIfChanged("proclist", a, time.Hour) == nil {
		t.Fatal("de eerste keer niet meegestuurd")
	}
	if sendIfChanged("proclist", a, time.Hour) != nil {
		t.Fatal("ongewijzigd toch meegestuurd")
	}
	b := [][]any{{"sshd", 2, "root", "/usr/sbin/sshd"}}
	if sendIfChanged("proclist", b, time.Hour) == nil {
		t.Fatal("veranderd maar niet meegestuurd")
	}
	writeState("delta.proclist", readState("delta.proclist")[:16]+" 1")
	if sendIfChanged("proclist", b, time.Hour) == nil {
		t.Fatal("na de tijd niet opnieuw meegestuurd")
	}
}
