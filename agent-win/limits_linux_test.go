//go:build linux

package main

import (
	"strings"
	"testing"
)

// 0.49.0: grenzen standaard aan; RzSense kan ze veranderen, het bestand op de server wint altijd; 0 = geen grens
func TestWantLimits(t *testing.T) {
	if l := wantLimits(nil, ""); l.CPU != 50 || l.Mem != 384 || l.Src != "standaard" {
		t.Fatalf("standaard: %+v", l)
	}
	tests := "0\ttick\t60\n0\tlimits\t30\t256\n"
	if l := wantLimits(nil, tests); l.CPU != 30 || l.Mem != 256 || l.Src != "rzsense" {
		t.Fatalf("van RzSense: %+v", l)
	}
	if l := wantLimits(map[string]string{"RZSENSE_CPU_QUOTA": "0", "RZSENSE_MEM_MAX": "512M"}, tests); l.CPU != 0 || l.Mem != 512 || l.Src != "lokaal" {
		t.Fatalf("lokaal wint: %+v", l)
	}
	if l := wantLimits(nil, "0\tlimits\t999\t5\n"); l.CPU != 50 || l.Mem != 384 {
		t.Fatalf("onzin van RzSense genegeerd: %+v", l)
	}
	if p := strings.Join(limitProps(limitSet{CPU: 50, Mem: 384}), " "); p != "CPUQuota=50% MemoryHigh=256M MemoryMax=384M" {
		t.Fatalf("eigenschappen: %s", p)
	}
	if p := strings.Join(limitProps(limitSet{}), " "); p != "CPUQuota= MemoryHigh=infinity MemoryMax=infinity" {
		t.Fatalf("zonder grenzen: %s", p)
	}
}
