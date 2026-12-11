package main

import (
	"os"
	"path/filepath"
	"testing"
	"time"
)

func TestParsePostqueueJSON(t *testing.T) {
	now := int64(1_000_000)
	out := `{"queue_name": "deferred", "queue_id": "A1", "arrival_time": 996000, "recipients": []}
{"queue_name": "active", "queue_id": "A2", "arrival_time": 999940}
`
	m := parsePostqueueJSON(out, now)
	if m["n"] != 2 || m["deferred"] != 1 || m["oldest"] != int64(4000) {
		t.Fatalf("postqueue -j: %v", m)
	}
	if e := parsePostqueueJSON("", now); e["n"] != 0 || e["oldest"] != nil {
		t.Fatalf("lege wachtrij: %v", e)
	}
}

func TestParsePostqueueP(t *testing.T) {
	if m := parsePostqueueP("Mail queue is empty\n"); m["n"] != 0 {
		t.Fatalf("leeg: %v", m)
	}
	if m := parsePostqueueP("ABC  123 Thu ...\n\n-- 5 Kbytes in 3 Requests.\n"); m["n"] != 3 {
		t.Fatalf("3 mails: %v", m)
	}
	if m := parsePostqueueP("postqueue: fatal: Queue report unavailable\n"); m["err"] != "noread" {
		t.Fatalf("fout: %v", m)
	}
}

func TestAxigenQueue(t *testing.T) {
	dir := t.TempDir()
	sub := filepath.Join(dir, "0F")
	if err := os.MkdirAll(sub, 0o700); err != nil {
		t.Fatal(err)
	}
	now := time.Now()
	for name, age := range map[string]time.Duration{"S12BE": 2 * time.Hour, "D12BE": 3 * time.Hour, "S12BF": time.Minute} {
		p := filepath.Join(sub, name)
		if err := os.WriteFile(p, []byte("x"), 0o600); err != nil {
			t.Fatal(err)
		}
		_ = os.Chtimes(p, now.Add(-age), now.Add(-age))
	}
	m := axigenQueue(dir, now.Unix())
	if m["n"] != 2 {
		t.Fatalf("alleen S-bestanden tellen: %v", m)
	}
	if o, ok := m["oldest"].(int64); !ok || o < 7100 || o > 7300 {
		t.Fatalf("oudste ongeveer 2 uur: %v", m["oldest"])
	}
	if m := axigenQueue(filepath.Join(dir, "bestaat-niet"), now.Unix()); m["err"] != "noaccess" {
		t.Fatalf("geen map: %v", m)
	}
}
