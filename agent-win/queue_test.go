package main

import (
	"encoding/json"
	"os"
	"strings"
	"testing"
	"time"
)

func TestQueue(t *testing.T) {
	t.Setenv("RZSENSE_DATA", t.TempDir())
	rep := map[string]any{"cpu": map[string]any{"pct": 12.5, "load": []float64{1}}, "mem": map[string]any{"total": 100, "avail": 40},
		"disks": []map[string]any{{"mount": "/", "total": 10, "avail": 5}}, "ports": []int{22}}
	item := queueItem(rep, time.Unix(1700000000, 0))
	var got map[string]any
	if json.Unmarshal(item, &got) != nil || got["t"].(float64) != 1700000000 || got["cpu"].(float64) != 12.5 || got["mem"] == nil || got["disks"] == nil || got["ports"] != nil {
		t.Fatalf("item: %s", item)
	}
	if b, n := queueTake(); n != 0 || len(b) != 0 {
		t.Fatal("lege wachtrij hoort niets te geven")
	}
	for i := 0; i < 130; i++ {
		queueAdd(queueItem(rep, time.Unix(int64(1700000000+i*60), 0)))
	}
	b, n := queueTake()
	if n != queueSend || len(b) != queueSend || !strings.Contains(string(b[0]), `"t":1700000000`) {
		t.Fatalf("take: %d %d %s", n, len(b), b[0])
	}
	queueDrop(n)
	if queueLen() != 10 {
		t.Fatalf("na versturen horen er 10 over te zijn, niet %d", queueLen())
	}
	// Rommel in het bestand telt niet mee; nooit meer dan queueMax
	f, _ := os.OpenFile(queuePath(), os.O_APPEND|os.O_WRONLY, 0o600)
	_, _ = f.WriteString("rommel\n{\"x\":1}\n")
	f.Close()
	if queueLen() != 10 {
		t.Fatalf("rommel telt mee: %d", queueLen())
	}
	for i := 0; i < queueMax+50; i++ {
		queueAdd([]byte(`{"t":1,"cpu":1}`))
	}
	if queueLen() != queueMax {
		t.Fatalf("hooguit %d, nu %d", queueMax, queueLen())
	}
	queueDrop(queueMax)
	if _, err := os.Stat(queuePath()); err == nil {
		t.Fatal("lege wachtrij hoort weg te zijn")
	}
	// Hoe vaak vragen: standaard 15 s, 0 = uit, grenzen 5-600
	if pollEvery() != 15*time.Second {
		t.Fatalf("standaard: %s", pollEvery())
	}
	for _, c := range []struct {
		n    int
		want time.Duration
	}{{0, 0}, {2, 5 * time.Second}, {30, 30 * time.Second}, {9999, 600 * time.Second}} {
		n := c.n
		setPollEvery(&n)
		if pollEvery() != c.want {
			t.Fatalf("%d: %s", c.n, pollEvery())
		}
	}
	setPollEvery(nil)
	if pollEvery() != 15*time.Second {
		t.Fatal("zonder antwoord hoort het weer de standaard te zijn")
	}
}
