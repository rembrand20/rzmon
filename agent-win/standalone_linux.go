//go:build linux

package main

// 0.43.0: de Go-agent op eigen benen (fase 1). Bestaat /etc/rzsense/agent.conf, dan gebruikt de Go-agent alleen zijn
// eigen bestanden: de instellingen daar, de sleutel en de vingerafdrukken in /var/lib/rzsense/keys, en de testlijst en
// bladwijzers in zijn eigen datamap. Hij doet dan altijd zelf het werk; er is geen bash-agent om op terug te vallen (de
// daemon herstart zichzelf via systemd en de watchdog).
//
// Zolang de bash-agent nog als terugval klaarstaat (na het overnemen, tijdens de bedenktijd), blijft de Go-agent de
// bestanden van de bash-agent gebruiken: dan krijgt die ook een nieuwe sleutel mee en werkt teruggaan altijd. Pas bij
// het opruimen van de bash-agent (fase 4) neemt de Go-agent ze over. Nieuwe servers koppelen meteen zelfstandig:
// "rzsense pair --url … --code …" (fase 2).

import (
	"flag"
	"fmt"
	"os"
	"path/filepath"
	"strings"
)

func ownConfPath() string {
	if p := os.Getenv("RZSENSE_OWN_CONF"); p != "" {
		return p
	}
	return "/etc/rzsense/agent.conf"
}

// standalone: heeft de Go-agent eigen instellingen (geen bash-agent meer nodig)?
func standalone() bool {
	if os.Getenv("RZSENSE_BASH_CONF") != "" && os.Getenv("RZSENSE_OWN_CONF") == "" {
		return false // tests met de bestanden van een "bash-agent"
	}
	_, err := os.Stat(ownConfPath())
	return err == nil
}

func ownKeyDir() string { return filepath.Join(dataDir(), "keys") }

// writeOwnConf: de eigen instellingen schrijven; bestaande regels blijven, alleen de gegeven namen veranderen
func writeOwnConf(path string, set map[string]string) error {
	var lines []string
	seen := map[string]bool{}
	if b, err := os.ReadFile(path); err == nil {
		for _, l := range strings.Split(strings.TrimRight(string(b), "\n"), "\n") {
			if m := confLineRe.FindStringSubmatch(l); m != nil {
				if v, ok := set[m[1]]; ok {
					l = m[1] + "=" + quoteConf(v)
					seen[m[1]] = true
				}
			}
			lines = append(lines, l)
		}
	} else {
		lines = []string{"# RzSense Go-agent: instellingen (alleen root). Na een wijziging: sudo systemctl restart rzsense.service"}
	}
	for _, k := range []string{"MONITOR_URL", "MONITOR_URL_FALLBACK", "PIN", "REMOTE_UPDATE"} {
		if v, ok := set[k]; ok && !seen[k] {
			lines = append(lines, k+"="+quoteConf(v))
			seen[k] = true
		}
	}
	for k, v := range set {
		if !seen[k] {
			lines = append(lines, k+"="+quoteConf(v))
		}
	}
	if err := os.MkdirAll(filepath.Dir(path), 0o755); err != nil {
		return err
	}
	tmp := path + ".tmp"
	if err := os.WriteFile(tmp, []byte(strings.Join(lines, "\n")+"\n"), 0o600); err != nil {
		return err
	}
	return os.Rename(tmp, path)
}

func quoteConf(v string) string {
	if v == "" || strings.ContainsAny(v, " #$`\"'\\") {
		return `"` + strings.NewReplacer(`\`, `\\`, `"`, `\"`, "$", `\$`, "`", "\\`").Replace(v) + `"`
	}
	return v
}

// writeOwnKey: de eigen sleutel in de eigen sleutelmap (alleen root)
func writeOwnKey(key string) error {
	if !hexKeyRe.MatchString(key) {
		return fmt.Errorf("ongeldige sleutel")
	}
	dir := ownKeyDir()
	if err := os.MkdirAll(dir, 0o700); err != nil {
		return err
	}
	tmp := filepath.Join(dir, ".agent.key.new")
	if err := os.WriteFile(tmp, []byte(key+"\n"), 0o600); err != nil {
		return err
	}
	return os.Rename(tmp, filepath.Join(dir, "agent.key"))
}

// cmdPair: "rzsense pair --url URL --code CODE [--pin sha256//…] [--fallback URL]": deze server zelfstandig koppelen
func cmdPair(args []string) int {
	fs := flag.NewFlagSet("pair", flag.ContinueOnError)
	u := fs.String("url", "", "adres van RzSense")
	code := fs.String("code", "", "koppelcode (of enroll:UITROLCODE)")
	pin := fs.String("pin", "", "vingerafdruk van het certificaat van RzSense (sha256//…)")
	fb := fs.String("fallback", "", "tweede adres van RzSense")
	if err := fs.Parse(args); err != nil {
		return 2
	}
	url := strings.TrimRight(*u, "/")
	if !urlRe.MatchString(url) || *code == "" {
		fmt.Fprintln(os.Stderr, "Gebruik: sudo rzsense pair --url https://rzsense.voorbeeld --code KOPPELCODE [--pin sha256//…]")
		return 2
	}
	if *pin != "" && !strings.HasPrefix(*pin, "sha256//") {
		fmt.Fprintln(os.Stderr, "✘ --pin moet beginnen met sha256//")
		return 2
	}
	c := &Config{URL: url, URLFallback: strings.TrimRight(*fb, "/"), Pin: *pin, extra: map[string]string{}}
	host, err := pairExchange(c, *code, "linux")
	if err != nil {
		fmt.Fprintln(os.Stderr, "✘ Koppelen mislukt:", err)
		return 1
	}
	if err := writeOwnKey(c.Key); err != nil {
		fmt.Fprintln(os.Stderr, "✘ Sleutel niet bewaard:", err)
		return 1
	}
	if err := writeOwnConf(ownConfPath(), map[string]string{"MONITOR_URL": c.URL, "MONITOR_URL_FALLBACK": c.URLFallback, "PIN": c.Pin, "REMOTE_UPDATE": "1"}); err != nil {
		fmt.Fprintln(os.Stderr, "✘ Instellingen niet bewaard:", err)
		return 1
	}
	writeState("mode", "active")
	dropState("tests.rev") // de eerste ronde haalt de testlijst
	fmt.Printf("✔ Gekoppeld als %q. Instellingen: %s, sleutel: %s\n", host, ownConfPath(), filepath.Join(ownKeyDir(), "agent.key"))
	return 0
}
