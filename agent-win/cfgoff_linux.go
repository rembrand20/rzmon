package main

import (
	"fmt"
	"os"
	"strings"
)

// offKeys: instellingen die op de server "nooit" kunnen zeggen (een grens die RzSense niet kan opheffen). Dezelfde
// sleutels als cfg_off in de bash-agent; RzSense laat ze zien en wacht niet op iets wat de agent toch niet doet.
var offKeys = []string{"IDS_BLOCK", "HEAL", "WATCHDOG", "GUARD", "REALTIME", "AUTH_EVENTS", "REMOTE_UPDATE", "EDR", "SURICATA",
	"LOG_SHIP", "SUDO_JIT", "PROXY_GUARD", "RZSENSE_SELFUPDATE"}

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
	return map[string]any{"conf": path, "perm": perm, "off": confOff(conf), "sched": "systemd"}
}
