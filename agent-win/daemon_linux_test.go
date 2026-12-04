//go:build linux

package main

import (
	"context"
	"os"
	"path/filepath"
	"strings"
	"sync/atomic"
	"testing"
	"time"
)

func TestNextRound(t *testing.T) {
	base := time.Date(2026, 12, 1, 10, 0, 0, 0, time.UTC)
	off := 7 * time.Second
	if got := nextRound(base, time.Minute, off); !got.Equal(base.Add(off)) {
		t.Fatalf("begin van de minuut: %v", got)
	}
	if got := nextRound(base.Add(7*time.Second), time.Minute, off); !got.Equal(base.Add(time.Minute + off)) {
		t.Fatalf("precies op de plek: hoort de volgende minuut te zijn, kreeg %v", got)
	}
	if got := nextRound(base.Add(30*time.Second), time.Minute, off); !got.Equal(base.Add(time.Minute + off)) {
		t.Fatalf("halverwege: %v", got)
	}
	for _, h := range []string{"", "a", "cloudflared", "rl03.example.lan"} {
		if o := daemonOffset(h); o < 0 || o >= 20*time.Second || o != daemonOffset(h) {
			t.Fatalf("plek in de minuut voor %q: %v", h, o)
		}
	}
}

func TestDaemonLoop(t *testing.T) {
	// Elke 100 ms een ronde; na 3 rondes "nieuwe versie": de lus stopt met die reden
	var n atomic.Int32
	why := daemonLoop(context.Background(), 100*time.Millisecond, 0, nil, nil, func(context.Context) { n.Add(1) }, func() string {
		if n.Load() >= 3 {
			return "nieuwe versie"
		}
		return ""
	})
	if why != "nieuwe versie" || n.Load() != 3 {
		t.Fatalf("reden %q na %d rondes", why, n.Load())
	}
	// Een ronde die langer duurt dan de periode: de volgende wordt overgeslagen, nooit twee tegelijk
	var busy, max, rounds atomic.Int32
	ctx, cancel := context.WithTimeout(context.Background(), 700*time.Millisecond)
	defer cancel()
	daemonLoop(ctx, 50*time.Millisecond, 0, nil, nil, func(context.Context) {
		if b := busy.Add(1); b > max.Load() {
			max.Store(b)
		}
		rounds.Add(1)
		time.Sleep(180 * time.Millisecond)
		busy.Add(-1)
	}, func() string { return "" })
	if max.Load() != 1 || rounds.Load() < 2 || rounds.Load() > 5 {
		t.Fatalf("tegelijk %d, rondes %d", max.Load(), rounds.Load())
	}
	// Stoppen (SIGTERM): een lopende ronde mag eerst afmaken
	var finished atomic.Bool
	ctx2, cancel2 := context.WithCancel(context.Background())
	go func() { time.Sleep(130 * time.Millisecond); cancel2() }()
	daemonLoop(ctx2, 100*time.Millisecond, 0, nil, nil, func(context.Context) { time.Sleep(150 * time.Millisecond); finished.Store(true) }, func() string { return "" })
	// 0.40.0: kick (er staat iets klaar bij RzSense): meteen een ronde, niet pas bij de volgende periode
	kick := make(chan struct{}, 1)
	var kicked atomic.Int32
	ctx3, cancel3 := context.WithTimeout(context.Background(), 900*time.Millisecond)
	defer cancel3()
	go func() { time.Sleep(100 * time.Millisecond); kick <- struct{}{} }()
	t0 := time.Now()
	var first atomic.Int64
	daemonLoop(ctx3, time.Hour, 0, kick, nil, func(context.Context) {
		if kicked.Add(1) == 1 {
			first.Store(int64(time.Since(t0)))
		}
	}, func() string { return "" })
	if kicked.Load() != 1 || time.Duration(first.Load()) > 500*time.Millisecond {
		t.Fatalf("kick: %d rondes, eerste na %s", kicked.Load(), time.Duration(first.Load()))
	}
	if !finished.Load() {
		t.Fatal("bij stoppen hoort de lopende ronde af te maken")
	}
}

func TestDaemonUnitFrom(t *testing.T) {
	shadow := "[Unit]\nDescription=RzSense Go-agent: proefronde naast de bash-agent\n\n[Service]\nType=oneshot\nExecStart=/usr/local/bin/rzsense shadow --quiet\nNice=10\nTimeoutStartSec=5min\nPrivateTmp=yes\nNoNewPrivileges=no\nProtectSystem=full\nProtectHome=no\nReadWritePaths=/usr/local/bin -/etc/containers\n"
	u := daemonUnitFrom(shadow, "/usr/local/bin/rzsense")
	for _, want := range []string{"Description=RzSense Go-agent (daemon): elke minuut een ronde", "Type=notify", "WatchdogSec=120", "NotifyAccess=main", "ExecStart=/usr/local/bin/rzsense daemon", "Restart=always",
		"ProtectSystem=full", "ProtectHome=no", "NoNewPrivileges=no", "ReadWritePaths=/usr/local/bin -/etc/containers", "PrivateTmp=yes", "WantedBy=multi-user.target"} {
		if !strings.Contains(u, want+"\n") {
			t.Fatalf("%q ontbreekt in:\n%s", want, u)
		}
	}
	if strings.Contains(u, "oneshot") || strings.Contains(u, "TimeoutStartSec") {
		t.Fatalf("hoort geen oneshot meer te zijn:\n%s", u)
	}
	// Onbekende dienst: de strenge afscherming
	if u := daemonUnitFrom("", "/x"); !strings.Contains(u, "ProtectSystem=strict\n") || !strings.Contains(u, "NoNewPrivileges=yes\n") {
		t.Fatalf("zonder proefdienst hoort de strenge afscherming:\n%s", u)
	}
	// 0.40.0: een daemon-dienst van 0.39.0 krijgt de watchdog; een nieuwe niet nog eens
	old := strings.Replace(u, "Type=notify\nNotifyAccess=main\nWatchdogSec=120\n", "Type=simple\n", 1)
	if s, ok := unitNotify(old); !ok || !strings.Contains(s, "\nType=notify\nNotifyAccess=main\nWatchdogSec=120\n") {
		t.Fatalf("watchdog erbij: %v\n%s", ok, s)
	}
	if _, ok := unitNotify(u); ok {
		t.Fatal("een dienst met watchdog hoort niet nog eens aangepast te worden")
	}
	// De afscherming voor podman geldt ook voor de daemon
	strict := daemonUnitFrom("", "/x")
	if s, ok := unitHardened(strict, true); !ok || !strings.Contains(s, "ProtectSystem=full\n") {
		t.Fatalf("podman-afscherming op de daemon: %v\n%s", ok, s)
	}
}

func TestToDaemon(t *testing.T) {
	dir := t.TempDir()
	shadow := filepath.Join(dir, "rzsense-shadow.service")
	daemon := filepath.Join(dir, "rzsense.service")
	t.Setenv("RZSENSE_TEST_UNIT", shadow)
	t.Setenv("RZSENSE_TEST_DAEMON_UNIT", daemon)
	if daemonWanted() {
		t.Fatal("zonder proefdienst (cron) hoort er niets over te stappen")
	}
	if c, err := toDaemon(); c || err != nil {
		t.Fatalf("zonder proefdienst: %v %v", c, err)
	}
	if err := os.WriteFile(shadow, []byte("[Unit]\nDescription=RzSense Go-agent: proefronde naast de bash-agent\n[Service]\nType=oneshot\nNoNewPrivileges=yes\nProtectSystem=strict\nProtectHome=read-only\nReadWritePaths=/var/lib/rzsense /usr/local/bin\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	if !daemonWanted() {
		t.Fatal("met een proefdienst hoort de agent over te stappen")
	}
	if c, err := toDaemon(); !c || err != nil {
		t.Fatalf("overstappen: %v %v", c, err)
	}
	b, _ := os.ReadFile(daemon)
	if !strings.Contains(string(b), " daemon\n") || !strings.Contains(string(b), "ProtectSystem=strict\n") || daemonWanted() {
		t.Fatalf("daemon:\n%s", b)
	}
	if c, _ := toDaemon(); c {
		t.Fatal("een tweede keer hoort er niets te gebeuren")
	}
}

// 0.45.1: rzsense.service van iets anders (de RzSense-container via quadlet): nooit een eigen daemon eroverheen
func TestToDaemonForeign(t *testing.T) {
	dir := t.TempDir()
	shadow := filepath.Join(dir, "rzsense-shadow.service")
	daemon := filepath.Join(dir, "rzsense.service")
	t.Setenv("RZSENSE_TEST_UNIT", shadow)
	t.Setenv("RZSENSE_TEST_DAEMON_UNIT", daemon)
	if err := os.WriteFile(shadow, []byte("[Unit]\nDescription=RzSense Go-agent: proefronde naast de bash-agent\n[Service]\nType=oneshot\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	// quadlet: de dienst bestaat alleen in /run/systemd/generator
	t.Setenv("RZSENSE_TEST_FOREIGN", "1")
	if !foreignDaemon() || daemonWanted() {
		t.Fatal("een rzsense.service van de container hoort te tellen als niet van ons")
	}
	if c, err := toDaemon(); c || err != nil {
		t.Fatalf("over de container heen: %v %v", c, err)
	}
	if _, err := os.Stat(daemon); err == nil {
		t.Fatal("er hoort geen rzsense.service geschreven te zijn")
	}
	// een eigen bestand rzsense.service dat niet van de Go-agent is
	t.Setenv("RZSENSE_TEST_FOREIGN", "")
	if err := os.WriteFile(daemon, []byte("[Unit]\nDescription=RzSense\n[Service]\nExecStart=/usr/bin/podman run rzsense\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	if !foreignDaemon() || ownDaemonUnit() || daemonWanted() {
		t.Fatal("een rzsense.service van iets anders hoort niet van ons te zijn")
	}
	// de eigen daemon wel
	if err := os.WriteFile(daemon, []byte(daemonUnitFrom("", "/x")), 0o644); err != nil {
		t.Fatal(err)
	}
	if foreignDaemon() || !ownDaemonUnit() {
		t.Fatal("de eigen daemon hoort van ons te zijn")
	}
}

func TestRoundLock(t *testing.T) {
	t.Setenv("RZSENSE_DATA", t.TempDir())
	rel, ok := roundLock()
	if !ok {
		t.Fatal("eerste slot hoort te lukken")
	}
	// Een tweede proces kan hem niet krijgen; binnen hetzelfde proces geeft flock op een nieuw bestand-handvat ook "bezet"
	if _, ok2 := roundLock(); ok2 {
		t.Fatal("tweede slot hoort bezet te zijn")
	}
	rel()
	rel2, ok3 := roundLock()
	if !ok3 {
		t.Fatal("na vrijgeven hoort het weer te lukken")
	}
	rel2()
	var tb tailBuf
	_, _ = tb.Write([]byte(strings.Repeat("x", 5000) + "\nlaatste regel\n"))
	if len(tb.b) > 4096 || tb.last() != "laatste regel" {
		t.Fatalf("tailBuf: %d %q", len(tb.b), tb.last())
	}
}

func TestRunRoundChild(t *testing.T) {
	t.Setenv("RZSENSE_DATA", t.TempDir())
	dir := t.TempDir()
	good := filepath.Join(dir, "goed.sh")
	bad := filepath.Join(dir, "fout.sh")
	_ = os.WriteFile(good, []byte("#!/bin/sh\n[ \"$1 $2\" = 'shadow --quiet' ] || exit 3\necho klaar\n"), 0o755)
	_ = os.WriteFile(bad, []byte("#!/bin/sh\necho iets\necho 'geen verbinding met RzSense' >&2\nexit 1\n"), 0o755)
	runRoundChild(context.Background(), good)
	if s := readState("daemon.last"); !strings.Contains(s, "✔ ronde klaar") {
		t.Fatalf("gelukte ronde: %q", s)
	}
	runRoundChild(context.Background(), bad)
	if s := readState("daemon.last"); !strings.Contains(s, "✘ ronde") || !strings.Contains(s, "geen verbinding met RzSense") {
		t.Fatalf("mislukte ronde: %q", s)
	}
	// Stoppen tijdens een ronde: SIGTERM, en de ronde stopt
	slow := filepath.Join(dir, "traag.sh")
	_ = os.WriteFile(slow, []byte("#!/bin/sh\nsleep 30\n"), 0o755)
	ctx, cancel := context.WithCancel(context.Background())
	go func() { time.Sleep(200 * time.Millisecond); cancel() }()
	t0 := time.Now()
	runRoundChild(ctx, slow)
	if time.Since(t0) > 5*time.Second || !strings.Contains(readState("daemon.last"), "de dienst stopt") {
		t.Fatalf("stoppen: %s %q", time.Since(t0), readState("daemon.last"))
	}
}
