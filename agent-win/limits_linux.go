//go:build linux

package main

// 0.49.0 (RzSense 1.408.0): grenzen voor de daemon, standaard aan. De Go-agent mag de server die hij bewaakt nooit
// zwaar belasten:
//   - CPU: hooguit een deel van één core (CPUQuota, standaard 50%);
//   - geheugen: MemoryHigh (systemd remt) en MemoryMax (harde grens), standaard 256 en 384 MB;
//   - binnen het proces: een zachte grens voor Go (GOMEMLIMIT 96 MB) en opnieuw starten boven 256 MB.
// De waarden komen van RzSense (Instellingen → Agents → Standaardinstellingen, regel "0 <tab> limits <tab> cpu <tab> mb");
// RZSENSE_CPU_QUOTA en RZSENSE_MEM_MAX in het instellingenbestand op de server winnen altijd (0 = geen grens).
// Zware taken (pakketbeheerder, IDS-scan, antivirus) draaien al in eigen systemd-eenheden en vallen hier niet onder.
// De grenzen gaan met "systemctl set-property --runtime" op de lopende dienst: niets op schijf, na een herstart van de
// server zet de daemon ze opnieuw.

import (
	"fmt"
	"os"
	"runtime/debug"
	"strconv"
	"strings"
	"sync"
	"time"
)

const (
	limitCPUDefault = 50  // procent van één core
	limitMemDefault = 384 // MB (MemoryMax); MemoryHigh is tweederde daarvan
	goSoftMem       = 96 << 20
)

// memLimit: gebruikt de daemon zelf meer, dan na de ronde opnieuw starten (een lek mag nooit de server raken; was 512 MB)
const memLimit = 256 << 20

type limitSet struct {
	CPU int    // procent van één core, 0 = geen grens
	Mem int    // MB, 0 = geen grens
	Src string // "rzsense", "lokaal" of "standaard"
}

var limitState struct {
	mu      sync.Mutex
	want    limitSet
	applied string // de waarden die systemd heeft gekregen ("" = nog niet)
	err     string
	at      time.Time
}

// wantLimits: wat er moet gelden. Het bestand op de server wint, dan RzSense, dan de standaard.
func wantLimits(conf map[string]string, tests string) limitSet {
	l := limitSet{CPU: limitCPUDefault, Mem: limitMemDefault, Src: "standaard"}
	for _, line := range strings.Split(tests, "\n") {
		f := strings.Split(strings.TrimRight(line, "\r"), "\t")
		if len(f) >= 4 && f[0] == "0" && f[1] == "limits" {
			if c, err := strconv.Atoi(f[2]); err == nil && c >= 0 && c <= 400 {
				l.CPU, l.Src = c, "rzsense"
			}
			if m, err := strconv.Atoi(f[3]); err == nil && (m == 0 || (m >= 128 && m <= 8192)) {
				l.Mem, l.Src = m, "rzsense"
			}
		}
	}
	if v, ok := conf["RZSENSE_CPU_QUOTA"]; ok {
		if c, err := strconv.Atoi(strings.TrimSuffix(strings.TrimSpace(v), "%")); err == nil && c >= 0 && c <= 400 {
			l.CPU, l.Src = c, "lokaal"
		}
	}
	if v, ok := conf["RZSENSE_MEM_MAX"]; ok {
		if m, err := strconv.Atoi(strings.TrimSuffix(strings.ToUpper(strings.TrimSpace(v)), "M")); err == nil && (m == 0 || (m >= 128 && m <= 8192)) {
			l.Mem, l.Src = m, "lokaal"
		}
	}
	return l
}

// limitProps: de eigenschappen voor systemd ("" of infinity = de grens weer weg)
func limitProps(l limitSet) []string {
	cpu, high, max := "CPUQuota=", "MemoryHigh=infinity", "MemoryMax=infinity"
	if l.CPU > 0 {
		cpu = fmt.Sprintf("CPUQuota=%d%%", l.CPU)
	}
	if l.Mem > 0 {
		high, max = fmt.Sprintf("MemoryHigh=%dM", l.Mem*2/3), fmt.Sprintf("MemoryMax=%dM", l.Mem)
	}
	return []string{cpu, high, max}
}

// goMemSoft: de zachte grens voor Go zelf (de vuilnisman werkt harder in de buurt), tenzij GOMEMLIMIT al gezet is
func goMemSoft() {
	if os.Getenv("GOMEMLIMIT") == "" {
		debug.SetMemoryLimit(goSoftMem)
	}
}

// applyLimits: de grenzen op de lopende dienst zetten, alleen als ze veranderd zijn. Alleen in de daemon onder systemd.
func applyLimits() {
	if os.Getenv("INVOCATION_ID") == "" || !haveCmd("systemctl") {
		return
	}
	conf, _ := agentConf()
	l := wantLimits(conf, readText(bashCachePath()+"/tests.cache"))
	props := limitProps(l)
	key := strings.Join(props, " ")
	limitState.mu.Lock()
	limitState.want = l
	same := limitState.applied == key
	limitState.mu.Unlock()
	if same {
		return
	}
	out, rc := run(20*time.Second, "systemctl", append([]string{"set-property", "--runtime", daemonName}, props...)...)
	limitState.mu.Lock()
	defer limitState.mu.Unlock()
	limitState.at = time.Now()
	if rc != 0 {
		limitState.err = oneLine(out)
		if limitState.err == "" {
			limitState.err = fmt.Sprintf("systemctl set-property gaf code %d", rc)
		}
		limitState.applied = key // niet elke ronde opnieuw proberen; bij een andere waarde wel
		return
	}
	limitState.err, limitState.applied = "", key
}

// limitsReport: voor het rapport (daemon) en rzsense status
func limitsReport() map[string]any {
	limitState.mu.Lock()
	defer limitState.mu.Unlock()
	if limitState.applied == "" && limitState.err == "" {
		return nil
	}
	return map[string]any{"cpu": limitState.want.CPU, "mem": limitState.want.Mem, "src": limitState.want.Src,
		"ok": limitState.err == "", "err": limitState.err, "restart_mb": memLimit >> 20, "soft_mb": goSoftMem >> 20}
}
