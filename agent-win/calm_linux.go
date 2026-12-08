//go:build linux

package main

// 0.50.0 (RzSense 1.409.0): voorrang in de Go-agent. Een ronde heeft twee banen:
//   - de snelle baan: de metingen, checks, containers, het IDS, de endpoint-sensoren en wat RzSense vraagt; die draait
//     altijd;
//   - de langzame baan: werk dat niet elke minuut hoeft en dat de server merkt (welke updates er klaarstaan, de
//     softwarelijst, certificaten zoeken, logbestanden zoeken). Dat draait één voor één, met de laagste voorrang voor
//     CPU en schijf, en wacht als de server druk is.
// Druk = de load (1 minuut) boven het aantal cores, of de kernel meldt dat processen meer dan 40% van de tijd op CPU
// wachten (/proc/pressure/cpu). Uitstellen duurt hooguit 30 minuten; daarna gaat het werk toch door, zodat niets
// verouderd raakt. Wat er uitgesteld werd, gaat met het rapport mee ("calm"), zodat RzSense het laat zien.
// Is de schijf bijna vol (minder dan 5% of 256 MB vrij waar de agent zijn gegevens bewaart), dan houdt de agent zijn
// wachtrijen (logs, endpoint-sensoren) tien keer kleiner.

import (
	"crypto/sha1"
	"encoding/hex"
	"encoding/json"
	"os"
	"path/filepath"
	"runtime"
	"sort"
	"strconv"
	"strings"
	"sync"
	"time"

	"golang.org/x/sys/unix"
)

const (
	calmMaxDefer = 30 * time.Minute
	calmPSI      = 40.0
)

var calm struct {
	mu      sync.Mutex
	busy    bool
	forced  bool // al langer dan calmMaxDefer druk: het werk gaat toch door
	load    float64
	psi     float64
	cores   int
	skipped map[string]bool
	why     string
}

// calmRoot: voor de tests een andere map dan /proc
func calmRoot() string {
	if r := os.Getenv("RZSENSE_TEST_PROC"); r != "" {
		return r
	}
	return "/proc"
}

// calmLoad: de load van de laatste minuut en de CPU-druk (some avg10, -1 = onbekend)
func calmLoad() (load, psi float64) {
	f := strings.Fields(readText(filepath.Join(calmRoot(), "loadavg")))
	if len(f) > 0 {
		load, _ = strconv.ParseFloat(f[0], 64)
	}
	psi = -1
	for _, l := range strings.Split(readText(filepath.Join(calmRoot(), "pressure", "cpu")), "\n") {
		if strings.HasPrefix(l, "some ") {
			for _, kv := range strings.Fields(l) {
				if v, ok := strings.CutPrefix(kv, "avg10="); ok {
					psi, _ = strconv.ParseFloat(v, 64)
				}
			}
		}
	}
	return load, psi
}

// calmBusy: is de server nu druk?
func calmBusy(load, psi float64, cores int) (bool, string) {
	if cores < 1 {
		cores = 1
	}
	switch {
	case load > float64(cores) && load > 1:
		return true, "load " + strconv.FormatFloat(load, 'f', 2, 64) + " op " + strconv.Itoa(cores) + " core(s)"
	case psi >= calmPSI:
		return true, "processen wachten " + strconv.FormatFloat(psi, 'f', 0, 64) + "% van de tijd op de CPU"
	}
	return false, ""
}

// calmStart: aan het begin van een ronde: is de server druk, en hoe lang al?
func calmStart() {
	load, psi := calmLoad()
	cores := runtime.NumCPU()
	busy, why := calmBusy(load, psi, cores)
	if os.Getenv("RZSENSE_CALM") == "0" {
		busy, why = false, ""
	} else if conf, _ := agentConf(); conf["RZSENSE_CALM"] == "0" {
		busy, why = false, ""
	}
	forced := false
	now := time.Now().Unix()
	since := int64(atoiDef(readState("calm.since"), 0))
	if busy {
		if since == 0 || since > now {
			since = now
			writeState("calm.since", strconv.FormatInt(now, 10))
		}
		forced = now-since >= int64(calmMaxDefer.Seconds())
	} else if since != 0 {
		dropState("calm.since")
	}
	calm.mu.Lock()
	calm.busy, calm.forced, calm.load, calm.psi, calm.cores, calm.why = busy, forced, load, psi, cores, why
	calm.skipped = map[string]bool{}
	calm.mu.Unlock()
}

// heavyOK: mag dit werk uit de langzame baan nu? Zo niet, dan onthouden (voor het rapport) en volgende ronde opnieuw.
func heavyOK(name string) bool {
	calm.mu.Lock()
	defer calm.mu.Unlock()
	if !calm.busy || calm.forced {
		return true
	}
	if calm.skipped == nil {
		calm.skipped = map[string]bool{}
	}
	calm.skipped[name] = true
	return false
}

// calmReport: het onderdeel "calm" van het rapport (alleen als er iets te melden is)
func calmReport() map[string]any {
	calm.mu.Lock()
	defer calm.mu.Unlock()
	low := diskLow()
	if !calm.busy && !low {
		return nil
	}
	sk := make([]string, 0, len(calm.skipped))
	for k := range calm.skipped {
		sk = append(sk, k)
	}
	sort.Strings(sk)
	out := map[string]any{"busy": calm.busy, "why": calm.why, "load": calm.load, "cores": calm.cores, "skipped": sk,
		"forced": calm.forced, "disk_low": low}
	if calm.psi >= 0 {
		out["psi"] = calm.psi
	}
	if s := int64(atoiDef(readState("calm.since"), 0)); s > 0 {
		out["since"] = s
	}
	return out
}

// runIdle: een commando uit de langzame baan met de laagste voorrang voor CPU en schijf
func runIdle(timeout time.Duration, name string, args ...string) (string, int) {
	argv := append([]string{name}, args...)
	if haveCmd("ionice") {
		argv = append([]string{"ionice", "-c3"}, argv...)
	}
	if haveCmd("nice") {
		argv = append([]string{"nice", "-n", "19"}, argv...)
	}
	return run(timeout, argv[0], argv[1:]...)
}

var diskLowCache struct {
	mu  sync.Mutex
	at  time.Time
	low bool
}

// diskLow: is de schijf waar de agent zijn gegevens bewaart bijna vol? (hooguit eens per minuut gemeten)
func diskLow() bool {
	diskLowCache.mu.Lock()
	defer diskLowCache.mu.Unlock()
	if time.Since(diskLowCache.at) < time.Minute {
		return diskLowCache.low
	}
	diskLowCache.at = time.Now()
	var st unix.Statfs_t
	if err := unix.Statfs(dataDir(), &st); err != nil || st.Blocks == 0 {
		diskLowCache.low = false
		return false
	}
	free := st.Bavail * uint64(st.Bsize)
	total := st.Blocks * uint64(st.Bsize)
	diskLowCache.low = free < 256<<20 || free*20 < total
	return diskLowCache.low
}

// spoolCap: hoe groot een wachtrij mag worden: normaal, of tien keer kleiner als de schijf bijna vol is
func spoolCap(normal int64) int64 {
	if diskLow() {
		return normal / 10
	}
	return normal
}

// sendIfChanged: een lijst alleen meesturen als hij veranderde sinds de vorige keer, of als dat langer dan "every"
// geleden is (dan ook als een rapport onderweg verloren ging). nil = niet meesturen; RzSense houdt dan de vorige.
func sendIfChanged(name string, v any, every time.Duration) any {
	b, err := json.Marshal(v)
	if err != nil {
		return v
	}
	sum := sha1.Sum(b)
	h := hex.EncodeToString(sum[:8])
	prev := strings.Fields(readState("delta." + name))
	now := time.Now().Unix()
	if len(prev) == 2 && prev[0] == h && now-int64(atoiDef(prev[1], 0)) < int64(every.Seconds()) {
		return nil
	}
	writeState("delta."+name, h+" "+strconv.FormatInt(now, 10))
	return v
}
