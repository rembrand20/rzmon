//go:build linux

package main

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestStandalone(t *testing.T) {
	dir := t.TempDir()
	t.Setenv("RZSENSE_DATA", filepath.Join(dir, "data"))
	t.Setenv("RZSENSE_OWN_CONF", filepath.Join(dir, "etc", "agent.conf"))
	t.Setenv("RZSENSE_BASH_CONF", "")
	if standalone() {
		t.Fatal("zonder eigen instellingen hoort de agent niet zelfstandig te zijn")
	}
	if err := writeOwnConf(ownConfPath(), map[string]string{"MONITOR_URL": "https://rz.voorbeeld", "PIN": "sha256//abc=", "REMOTE_UPDATE": "1", "EXTRA": "met spatie"}); err != nil {
		t.Fatal(err)
	}
	if !standalone() || bashConfPath() != ownConfPath() || bashKeyDirs(nil)[0] != ownKeyDir() || bashCachePath() != dataDir() || !modeActive() {
		t.Fatalf("eigen modus: %v %s %v %s", standalone(), bashConfPath(), bashKeyDirs(nil), bashCachePath())
	}
	if st, _ := os.Stat(ownConfPath()); st.Mode().Perm() != 0o600 {
		t.Fatalf("rechten %o", st.Mode().Perm())
	}
	// Een eigen regel blijft staan; alleen de gegeven namen veranderen
	f, _ := os.OpenFile(ownConfPath(), os.O_APPEND|os.O_WRONLY, 0)
	_, _ = f.WriteString("# eigen opmerking\nLOG_DIRS=/var/log/app\n")
	f.Close()
	if err := writeOwnConf(ownConfPath(), map[string]string{"MONITOR_URL": "https://nieuw.voorbeeld"}); err != nil {
		t.Fatal(err)
	}
	conf, _ := readShellConf(ownConfPath())
	b, _ := os.ReadFile(ownConfPath())
	if conf["MONITOR_URL"] != "https://nieuw.voorbeeld" || conf["LOG_DIRS"] != "/var/log/app" || conf["EXTRA"] != "met spatie" || !strings.Contains(string(b), "# eigen opmerking") {
		t.Fatalf("instellingen: %v\n%s", conf, b)
	}
	// Sleutel: in de eigen map, en de instellingen lezen hem
	if writeOwnKey("onzin") == nil {
		t.Fatal("een ongeldige sleutel hoort geweigerd te worden")
	}
	key := strings.Repeat("ab", 32)
	if err := writeOwnKey(key); err != nil {
		t.Fatal(err)
	}
	c, err := loadBashConfig()
	if err != nil || c.Key != key || c.URL != "https://nieuw.voorbeeld" || c.extra["key_dir"] != ownKeyDir() {
		t.Fatalf("laden: %v %+v", err, c)
	}
	// Terugvallen kan niet: er is geen bash-agent
	backToBash("test", true)
	if !modeActive() || !strings.Contains(readState("takeover.last"), "geen bash-agent") {
		t.Fatalf("terugval zonder bash-agent: %s", readState("takeover.last"))
	}
}
