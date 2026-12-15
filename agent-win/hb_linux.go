//go:build linux

package main

// 0.55.0: rzmon-hb in de Go-agent. Scripts en cronjobs melden zich bij RzSense met
// "rzmon-hb NAAM [ok|start|fail] [bericht] [--value GETAL]" (of "rzsense hb …"). Precies zoals de bash-agent
// (agent/src/20-heartbeat.sh): één regel in de wachtrij (/var/spool/rzmon-agent, iedereen mag erin schrijven maar niet
// lezen); de agent stuurt hem met het volgende rapport mee (containers_linux.go). Werkt ook zonder root.
//
// /usr/local/bin/rzmon-hb was een link naar het script van de bash-agent. Na het opruimen van de bash-agent wees hij
// nergens meer heen ("No such file or directory"); hbRelink laat hem naar rzsense wijzen.

import (
	"bytes"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"time"
)

const hbLink = "/usr/local/bin/rzmon-hb"

var (
	hbNameRe = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$`)
	hbValRe  = regexp.MustCompile(`^-?[0-9]+(\.[0-9]+)?$`)
)

// isHbCall: gestart als rzmon-hb (de link)?
func isHbCall(args []string) bool {
	return len(args) > 0 && filepath.Base(args[0]) == "rzmon-hb"
}

// cmdHb: de argumenten na de naam van het commando. Geeft de exitcode (0 goed, 2 verkeerd gebruik, 1 niet te schrijven).
func cmdHb(args []string) int {
	name, kind, msg, val := "", "ok", "", ""
	if len(args) > 0 {
		name = args[0]
	}
	if len(args) > 1 {
		kind = args[1]
	}
	rest := []string{}
	if len(args) > 2 {
		rest = args[2:]
	}
	var words []string
	for i := 0; i < len(rest); i++ {
		if rest[i] == "--value" {
			if i+1 < len(rest) {
				val = rest[i+1]
				i++
			}
			continue
		}
		words = append(words, rest[i])
	}
	msg = strings.Join(words, " ")
	switch kind {
	case "success", "done":
		kind = "ok"
	case "failure", "failed", "error":
		kind = "fail"
	case "begin":
		kind = "start"
	}
	if !hbNameRe.MatchString(name) || (kind != "start" && kind != "ok" && kind != "fail") {
		fmt.Fprintln(os.Stderr, "Gebruik: rzmon-hb NAAM [ok|start|fail] [bericht] [--value GETAL]")
		fmt.Fprintln(os.Stderr, "  NAAM = de naam van de heartbeat-check in RzSense (letters, cijfers, punt, - of _), bv. backup-db")
		return 2
	}
	if val != "" && !hbValRe.MatchString(val) {
		fmt.Fprintln(os.Stderr, "rzmon-hb: --value moet een getal zijn (bv. 42 of 3.5); genegeerd")
		val = ""
	}
	if len(msg) > 300 { // zoals head -c 300; geen half teken achterlaten
		msg = strings.ToValidUTF8(msg[:300], "")
	}
	line, err := hbLine(name, kind, msg, val, time.Now().Unix())
	if err != nil {
		fmt.Fprintln(os.Stderr, "rzmon-hb:", err)
		return 1
	}
	conf, _ := agentConf() // zonder root vaak niet te lezen: dan de gewone map
	if conf == nil {
		conf = map[string]string{}
	}
	dir := hbDir(conf)
	if _, err := os.Stat(dir); err != nil && os.MkdirAll(dir, 0o755) == nil {
		_ = os.Chmod(dir, 0o1733)
	}
	f, err := os.CreateTemp(dir, "hb.")
	if err != nil {
		fmt.Fprintf(os.Stderr, "rzmon-hb: kan niet schrijven in %s (is de agent geïnstalleerd?)\n", dir)
		return 1
	}
	_, err = f.WriteString(line + "\n")
	if cerr := f.Close(); err == nil {
		err = cerr
	}
	if err != nil {
		_ = os.Remove(f.Name())
		fmt.Fprintf(os.Stderr, "rzmon-hb: kan niet schrijven in %s: %v\n", dir, err)
		return 1
	}
	_ = os.Chmod(f.Name(), 0o600) // alleen de eigenaar (en root, de agent)
	return 0
}

// hbLine: de regel precies in de vorm die de bash-agent schrijft (en die collectHeartbeatsLinux accepteert)
func hbLine(name, kind, msg, val string, t int64) (string, error) {
	var b bytes.Buffer
	enc := json.NewEncoder(&b)
	enc.SetEscapeHTML(false)
	if err := enc.Encode(msg); err != nil {
		return "", err
	}
	v := ""
	if val != "" {
		v = `,"v":` + val
	}
	line := fmt.Sprintf(`{"n":"%s","s":"%s","t":%d%s,"m":%s}`, name, kind, t, v, strings.TrimRight(b.String(), "\n"))
	if !hbLineRe.MatchString(line) {
		return "", fmt.Errorf("ongeldige regel")
	}
	return line, nil
}

// hbRelink: als root, zonder bash-agent (of met een kapotte link): /usr/local/bin/rzmon-hb wijst naar rzsense (self).
// Alleen een link die er al was en naar de bash-agent wees (of nergens meer heen); een eigen bestand blijft staan.
func hbRelink(self string) string {
	if os.Geteuid() != 0 || self == "" {
		return ""
	}
	link := cleanupRoot(hbLink)
	st, err := os.Lstat(link)
	if err != nil || st.Mode()&os.ModeSymlink == 0 {
		return ""
	}
	target, err := os.Readlink(link)
	if err != nil || target == self {
		return ""
	}
	if _, err := os.Stat(cleanupRoot(self)); err != nil {
		return "" // rzsense staat er (nog) niet
	}
	if _, err := os.Stat(link); err == nil && !(filepath.Base(target) == "rzmon-agent.sh" && standalone()) {
		return "" // werkt: de bash-agent is er nog, of het is iets eigens
	}
	tmp := link + ".rzsense-new"
	_ = os.Remove(tmp)
	if err := os.Symlink(self, tmp); err != nil {
		return ""
	}
	if err := os.Rename(tmp, link); err != nil {
		_ = os.Remove(tmp)
		return ""
	}
	return fmt.Sprintf("%s wijst nu naar %s (was %s)", hbLink, self, target)
}
