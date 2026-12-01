//go:build linux

package main

import (
	"archive/tar"
	"compress/gzip"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestCleanupBash(t *testing.T) {
	d := t.TempDir()
	root := filepath.Join(d, "root")
	mk := func(p, s string) {
		_ = os.MkdirAll(filepath.Dir(p), 0o755)
		if err := os.WriteFile(p, []byte(s), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	for _, f := range append(append([]string{}, bashFiles...), fallbackFiles...) {
		mk(filepath.Join(root, f), "oud: "+f)
	}
	mk(filepath.Join(root, "/usr/local/bin/rzmon-hb"), "blijft")
	key := strings.Repeat("cd", 32)
	mk(filepath.Join(d, "bashconf"), "MONITOR_URL=\"https://rz.voorbeeld\"\nTOKEN=oud\nLOG_DIRS=\"/var/log/app\"\nAGENT_DIR=/opt/x\n")
	mk(filepath.Join(d, "keys", "agent.key"), key+"\n")
	mk(filepath.Join(d, "keys", "url.pins"), "https://rz.voorbeeld sha256//abc=\n")
	t.Setenv("RZSENSE_TEST_ROOTFS", root)
	t.Setenv("RZSENSE_BASH_CONF", filepath.Join(d, "bashconf"))
	t.Setenv("RZSENSE_BASH_KEYS", filepath.Join(d, "keys"))
	t.Setenv("RZSENSE_OWN_CONF", filepath.Join(d, "etc", "agent.conf"))
	t.Setenv("RZSENSE_DATA", filepath.Join(d, "data"))
	// Nog in de proef: niet opruimen
	if _, err := cleanupBash(); err == nil {
		t.Fatal("in de proef hoort opruimen geweigerd te worden")
	}
	_ = os.MkdirAll(dataDir(), 0o700)
	writeState("mode", "active")
	msg, err := cleanupBash()
	if err != nil {
		t.Fatal(err)
	}
	// Weg: de bestanden van de bash-agent, het bewakertje, de oude instellingen en sleutelmap
	for _, f := range append(append([]string{}, bashFiles...), fallbackFiles...) {
		if _, err := os.Stat(filepath.Join(root, f)); err == nil {
			t.Fatalf("%s hoort weg te zijn", f)
		}
	}
	if _, err := os.Stat(filepath.Join(d, "bashconf")); err == nil {
		t.Fatal("de oude instellingen horen weg te zijn")
	}
	if _, err := os.Stat(filepath.Join(d, "keys")); err == nil {
		t.Fatal("de oude sleutelmap hoort weg te zijn")
	}
	// Blijft: rzmon-hb
	if _, err := os.Stat(filepath.Join(root, "/usr/local/bin/rzmon-hb")); err != nil {
		t.Fatal("rzmon-hb hoort te blijven")
	}
	// Overgenomen: instellingen (zonder token en AGENT_DIR) en de sleutelmap
	conf, _ := readShellConf(ownConfPath())
	if conf["MONITOR_URL"] != "https://rz.voorbeeld" || conf["LOG_DIRS"] != "/var/log/app" || conf["TOKEN"] != "" || conf["AGENT_DIR"] != "" {
		t.Fatalf("eigen instellingen: %v", conf)
	}
	if b, _ := os.ReadFile(filepath.Join(ownKeyDir(), "url.pins")); !strings.Contains(string(b), "sha256//abc=") {
		t.Fatal("url.pins hoort overgenomen te zijn")
	}
	// Zelfstandig: de eigen bestanden geven dezelfde sleutel en hetzelfde adres
	t.Setenv("RZSENSE_BASH_CONF", "")
	t.Setenv("RZSENSE_BASH_KEYS", "")
	c, err := loadBashConfig()
	if err != nil || !standalone() || c.Key != key || c.URL != "https://rz.voorbeeld" || c.Pin != "sha256//abc=" {
		t.Fatalf("zelfstandig laden: %v %+v", err, c)
	}
	// De reservekopie bevat de oude bestanden
	bk, _ := filepath.Glob(filepath.Join(dataDir(), "bash-backup-*.tar.gz"))
	if len(bk) != 1 || !strings.Contains(msg, bk[0]) {
		t.Fatalf("reservekopie: %v / %s", bk, msg)
	}
	f, _ := os.Open(bk[0])
	defer f.Close()
	zr, err := gzip.NewReader(f)
	if err != nil {
		t.Fatal(err)
	}
	tr := tar.NewReader(zr)
	n, sawKey := 0, false
	for {
		h, err := tr.Next()
		if err != nil {
			break
		}
		n++
		if strings.HasSuffix(h.Name, "keys/agent.key") {
			sawKey = true
		}
	}
	if n < len(bashFiles) || !sawKey {
		t.Fatalf("reservekopie heeft %d bestanden, sleutel: %v", n, sawKey)
	}
	// Een tweede keer: niets meer te doen
	if m, err := cleanupBash(); err != nil || !strings.Contains(m, "al opgeruimd") {
		t.Fatalf("tweede keer: %v %s", err, m)
	}
}
