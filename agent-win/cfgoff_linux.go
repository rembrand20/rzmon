package main

import (
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
)

// offKeys: instellingen die op de server "nooit" kunnen zeggen (een grens die RzSense niet kan opheffen). Dezelfde
// sleutels als cfg_off in de bash-agent; RzSense laat ze zien en wacht niet op iets wat de agent toch niet doet.
var offKeys = []string{"IDS_BLOCK", "HEAL", "WATCHDOG", "GUARD", "REALTIME", "AUTH_EVENTS", "REMOTE_UPDATE", "EDR", "SURICATA",
	"LOG_SHIP", "SUDO_JIT", "PROXY_GUARD", "RZSENSE_SELFUPDATE", "CLEANUP"}

// confOff: de lijst "off" voor RzSense uit de instellingen van de agent
func confOff(conf map[string]string) []string {
	off := []string{}
	for _, k := range offKeys {
		if conf[k] == "0" {
			off = append(off, strings.ToLower(k))
		}
	}
	switch conf["COMMANDS"] {
	case "0", "off", "no", "nee":
		off = append(off, "commands")
	case "nobody":
		off = append(off, "commands_root")
	}
	if v, set := conf["LOG_DIRS_MAX"]; set && strings.TrimSpace(v) == "" {
		off = append(off, "log_dirs_max")
	}
	return off
}

// cfgReport: het onderdeel "cfg" van het rapport (welk bestand, de rechten, en wat hier uit staat)
func cfgReport() map[string]any {
	path := bashConfPath()
	conf, _ := readShellConf(path)
	if conf == nil {
		conf = map[string]string{}
	}
	perm := ""
	if st, err := os.Stat(path); err == nil {
		perm = fmt.Sprintf("%o", st.Mode().Perm())
	}
	return map[string]any{"conf": path, "perm": perm, "off": confOff(conf), "set": localPortalKeys(conf), "sched": "systemd"}
}

// 0.47.0: instellingen vanuit RzSense (Agent Manager → ⚙️ Instellingen voor deze server). Alleen deze gewone
// instellingen; de grenzen (IDS_BLOCK, COMMANDS, HEAL, LOG_DIRS_MAX …) komen nooit uit RzSense. Wat in het bestand op
// de server staat, wint altijd. De regels komen alleen in een versleuteld antwoord, en worden hier opnieuw gecontroleerd.
var portalKeys = map[string]string{"CERTS": "certs", "CERT_DIRS": "paths", "CERT_INTERVAL": "interval", "PODMAN": "onoff", "DOCKER": "onoff",
	"PODMAN_USERS": "users", "SERVICE_DEEP": "onoff", "AUTH_LOGS": "logpaths", "AUTH_SOURCE": "source"}

var (
	portalPathRe = regexp.MustCompile(`^/[A-Za-z0-9._@+/-]{1,200}$`)
	portalHostRe = regexp.MustCompile(`^[A-Za-z0-9.-]{1,253}:\d{1,5}$`)
	portalUserRe = regexp.MustCompile(`^[a-z_][a-z0-9_.-]{0,31}$`)
)

// portalValue: de waarde uit RzSense controleren en omzetten naar wat de agent verwacht; ok=false = negeren
func portalValue(key, v string) (string, bool) {
	kind, known := portalKeys[key]
	words := strings.Fields(v)
	if !known || len(words) == 0 {
		return "", false
	}
	path := func(p string) bool {
		return portalPathRe.MatchString(p) && !strings.Contains(p, "..") && !strings.Contains(p, "//")
	}
	all := func(max int, ok func(string) bool) bool {
		if len(words) > max {
			return false
		}
		for _, w := range words {
			if !ok(w) {
				return false
			}
		}
		return true
	}
	v = strings.Join(words, " ")
	switch kind {
	case "onoff":
		return v, v == "0" || v == "1"
	case "interval":
		n := atoiDef(v, 0)
		return v, n >= 300 && n <= 86400
	case "source":
		if v == "auto" {
			return "", true
		}
		return v, v == "file"
	case "paths":
		return v, all(20, path)
	case "logpaths":
		return v, all(10, func(p string) bool { return path(p) && strings.HasPrefix(p, "/var/log/") })
	case "certs":
		return v, all(50, func(p string) bool {
			if path(p) {
				return true
			}
			if !portalHostRe.MatchString(p) {
				return false
			}
			port := atoiDef(p[strings.LastIndex(p, ":")+1:], 0)
			return port > 0 && port <= 65535
		})
	case "users":
		if v == "auto" {
			return v, true
		}
		if v == "none" {
			return "", true
		}
		return v, all(20, func(u string) bool { return portalUserRe.MatchString(u) })
	}
	return "", false
}

// portalConf: de instellingen uit RzSense in de lijst van RzSense (tests.cache)
func portalConf(tests string) map[string]string {
	out := map[string]string{}
	for _, l := range strings.Split(tests, "\n") {
		f := strings.SplitN(l, "\t", 4)
		if len(f) == 4 && f[0] == "0" && f[1] == "conf" {
			if v, ok := portalValue(f[2], f[3]); ok {
				out[f[2]] = v
			}
		}
	}
	return out
}

// mergePortal: wat uit RzSense komt, alleen voor sleutels die niet in het bestand op de server staan
func mergePortal(conf, portal map[string]string) map[string]string {
	if conf == nil {
		conf = map[string]string{}
	}
	for k, v := range portal {
		if _, set := conf[k]; !set {
			conf[k] = v
		}
	}
	return conf
}

// agentConf: de instellingen van de agent (het bestand op de server), aangevuld met wat RzSense voor deze server instelt
func agentConf() (map[string]string, error) {
	conf, err := readShellConf(bashConfPath())
	return mergePortal(conf, portalConf(readText(filepath.Join(bashCachePath(), "tests.cache")))), err
}

// localPortalKeys: welke instellingen uit RzSense in het bestand op de server staan (die winnen; RzSense laat dat zien)
func localPortalKeys(conf map[string]string) []string {
	out := []string{}
	for k := range portalKeys {
		if _, set := conf[k]; set {
			out = append(out, k)
		}
	}
	sort.Strings(out)
	return out
}
