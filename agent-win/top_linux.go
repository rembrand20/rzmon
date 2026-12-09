//go:build linux

package main

// Wie veroorzaakt het? (0.51.0, net als de bash-agent 1.129.0)
//   - top: per programmanaam de CPU over dezelfde 2 seconden als de CPU-meting (% van één core) en het geheugen (RSS),
//     de 5 grootste van elk, met een voorbeeld-PID, de systemd-dienst of container, de gebruiker en de opdrachtregel;
//   - zfs_arc: hoeveel geheugen de ZFS-cache vasthoudt;
//   - diskscan: zit een disk op of boven de drempel die RzSense opgaf ("0 <tab> diskscan <tab> drempel <tab> mount"), dan
//     de 5 grootste bestanden, de mappen (tot 3 niveaus diep) met de meeste ruimte, de verdeling direct onder de mount en
//     wat sinds de vorige keer het meest groeide. Hooguit elke 6 uur (eerder als de disk 2 procentpunt voller werd) en
//     hooguit 60 seconden. Alleen namen en groottes, nooit de inhoud.

import (
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"io/fs"
	"os"
	"os/user"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"syscall"
	"time"

	"golang.org/x/sys/unix"
)

// procTicks: de CPU-tijd (ticks) van elk proces nu
func procTicks() map[int]uint64 {
	out := map[int]uint64{}
	dirs, _ := os.ReadDir("/proc")
	for _, d := range dirs {
		pid, err := strconv.Atoi(d.Name())
		if err != nil {
			continue
		}
		if _, _, t, _, _, ok := parseProcStat(readText("/proc/" + d.Name() + "/stat")); ok {
			out[pid] = t
		}
	}
	return out
}

var (
	reCtrScope = regexp.MustCompile(`(?:docker|libpod)-([0-9a-f]{12})[0-9a-f]*\.scope`)
	reCtrPath  = regexp.MustCompile(`/docker/([0-9a-f]{12})[0-9a-f]*`)
	reUnit     = regexp.MustCompile(`([A-Za-z0-9@._:-]+\.service)`)
	reCtrName  = regexp.MustCompile(`[^A-Za-z0-9_.-]`)
)

// topGroups: per naam opgeteld; t1 = de ticks bij het begin van de meting (een nieuw proces telt met alles wat het deed)
func topGroups(t1 map[int]uint64, procDir string) []*topGroup {
	page := int64(os.Getpagesize()) / 1024
	by := map[string]*topGroup{}
	dirs, _ := os.ReadDir(procDir)
	for _, d := range dirs {
		pid, err := strconv.Atoi(d.Name())
		if err != nil {
			continue
		}
		comm, ppid, t, _, rssPages, ok := parseProcStat(readText(filepath.Join(procDir, d.Name(), "stat")))
		if !ok || pid == 2 || ppid == 2 {
			continue
		}
		var dt int64
		if prev, seen := t1[pid]; seen {
			if t > prev {
				dt = int64(t - prev)
			}
		} else {
			dt = int64(t)
		}
		comm = asciiOnly(comm)
		g := by[comm]
		if g == nil {
			g = &topGroup{name: comm, cpuPid: pid, memPid: pid, cpuBest: -1, memBest: -1}
			by[comm] = g
		}
		r := rssPages * page
		g.n++
		g.ticks += dt
		g.rss += r
		if dt > g.cpuBest {
			g.cpuPid, g.cpuBest = pid, dt
		}
		if r > g.memBest {
			g.memPid, g.memBest = pid, r
		}
	}
	all := make([]*topGroup, 0, len(by))
	for _, g := range by {
		all = append(all, g)
	}
	return all
}

func asciiOnly(s string) string {
	b := []byte(s)
	for i, c := range b {
		if c < 0x20 || c > 0x7e || c == '"' || c == '\\' {
			b[i] = '?'
		}
	}
	return string(b)
}

// cgroupOwner: de systemd-dienst of de container (id) waar een proces bij hoort
func cgroupOwner(cg string) (unit, ctr string) {
	ls := strings.Split(strings.TrimSpace(cg), "\n")
	last := ls[len(ls)-1]
	if i := strings.LastIndexByte(last, ':'); i >= 0 {
		last = last[i+1:]
	}
	if m := reCtrScope.FindStringSubmatch(last); m != nil {
		return "", m[1]
	}
	if m := reCtrPath.FindStringSubmatch(last); m != nil {
		return "", m[1]
	}
	if m := reUnit.FindStringSubmatch(last); m != nil {
		return m[1], ""
	}
	return "", ""
}

// collectTopLinux: het onderdeel "top" van het rapport
func collectTopLinux(t1 map[int]uint64, secs float64) []map[string]any {
	if secs <= 0 {
		secs = 2
	}
	cpu, mem := pickTop(topGroups(t1, "/proc"))
	seen := map[string]bool{}
	out := []map[string]any{}
	add := func(g *topGroup, pid int) {
		if seen[g.name] {
			return
		}
		seen[g.name] = true
		base := "/proc/" + strconv.Itoa(pid)
		args := asciiOnly(strings.Join(strings.Fields(strings.ReplaceAll(readText(base+"/cmdline"), "\x00", " ")), " "))
		if len(args) > 160 {
			args = args[:160]
		}
		usr := ""
		if fi, err := os.Stat(base); err == nil {
			if st, ok := fi.Sys().(*syscall.Stat_t); ok {
				usr = strconv.Itoa(int(st.Uid))
				if u, err := user.LookupId(usr); err == nil {
					usr = u.Username
				}
			}
		}
		unit, ctr := cgroupOwner(readText(base + "/cgroup"))
		if ctr != "" {
			for _, e := range []string{"docker", "podman"} {
				if nm, rc := pxCtr(5, e, "inspect", "--format", "{{.Name}}", ctr); rc == 0 {
					if nm = reCtrName.ReplaceAllString(strings.TrimSpace(strings.SplitN(nm, "\n", 2)[0]), ""); nm != "" {
						ctr = nm
						break
					}
				}
			}
		}
		out = append(out, map[string]any{"n": g.name, "k": g.n, "pid": pid, "cpu": float64(int(float64(g.ticks)/secs*10+0.5)) / 10,
			"rss": g.rss, "user": usr, "unit": unit, "ctr": ctr, "args": args})
	}
	for _, g := range cpu {
		add(g, g.cpuPid)
	}
	for _, g := range mem {
		add(g, g.memPid)
	}
	return out
}

// machineIDHash: de machine-id, gehasht zoals de bash-agent (de eerste 64 tekens, alleen 0-9 en a-f, sha256, 32 tekens).
// Zo herkent RzSense de agent op zijn eigen server (en een losse relay-agent), zonder de id zelf te kennen.
func machineIDHash(raw string) string {
	if len(raw) > 64 {
		raw = raw[:64]
	}
	var b strings.Builder
	for _, c := range raw {
		if (c >= '0' && c <= '9') || (c >= 'a' && c <= 'f') {
			b.WriteRune(c)
		}
	}
	if b.Len() == 0 {
		return ""
	}
	sum := sha256.Sum256([]byte(b.String()))
	return hex.EncodeToString(sum[:])[:32]
}

// zfsArc: de grootte van de ZFS-cache in bytes, of 0
func zfsArc() int64 {
	for _, l := range strings.Split(readText("/proc/spl/kstat/zfs/arcstats"), "\n") {
		if f := strings.Fields(l); len(f) >= 3 && f[0] == "size" {
			n, _ := strconv.ParseInt(f[2], 10, 64)
			return n
		}
	}
	return 0
}

var skipFsTypes = map[int64]bool{0x6969: true, 0xff534d42: true, 0xfe534d42: true, 0x517b: true, 0x65735546: true, 0x01021997: true, 0x00c36400: true}

// sameFSFunc: blijft een map op hetzelfde bestandssysteem als de mount?
func sameFSFunc(mount string) func(fs.FileInfo) bool {
	var dev uint64
	if fi, err := os.Stat(mount); err == nil {
		if st, ok := fi.Sys().(*syscall.Stat_t); ok {
			dev = uint64(st.Dev)
		}
	}
	return func(fi fs.FileInfo) bool {
		st, ok := fi.Sys().(*syscall.Stat_t)
		return !ok || uint64(st.Dev) == dev
	}
}

// collectDiskScanLinux: het onderdeel "diskscan" van het rapport (nil als er niets te melden is)
func collectDiskScanLinux() []json.RawMessage {
	var out []json.RawMessage
	for _, l := range strings.Split(readText(filepath.Join(bashCachePath(), "tests.cache")), "\n") {
		f := strings.Split(l, "\t")
		if len(f) < 4 || f[0] != "0" || f[1] != "diskscan" || !strings.HasPrefix(f[3], "/") {
			continue
		}
		var req int64 // 0.52.0: verzoek van RzSense (Nu zoeken, of de disk groeit hard): meteen zoeken
		if len(f) >= 5 {
			req, _ = strconv.ParseInt(strings.TrimSpace(f[4]), 10, 64)
		}
		pct, err := strconv.Atoi(f[2])
		mount := f[3]
		if err != nil {
			continue
		}
		var st unix.Statfs_t
		if unix.Statfs(mount, &st) != nil || st.Blocks == 0 || skipFsTypes[int64(st.Type)] {
			continue
		}
		used := int((st.Blocks - st.Bavail) * 100 / st.Blocks)
		if used < pct && req == 0 {
			continue
		}
		cached := diskScanCached(mount, used, req, filepath.Join(dataDir(), "diskscan"))
		if len(cached) > 0 && len(cached) <= 8000 {
			out = append(out, json.RawMessage(cached))
		}
	}
	return out
}

// ---- Opruimen op verzoek (0.52.0, net als de bash-agent 1.130.0) ----
// RzSense vraagt (alleen in een versleuteld antwoord, na het wachtwoord) "0 <tab> dclean <tab> id <tab> actie <tab> mount".
// Alleen deze vaste acties, nooit een pad of commando van RzSense; de mount dient alleen om de vrijgekomen ruimte te
// meten. Elk id één keer. CLEANUP=0 in /etc/default/rzmon-agent: nooit (ok = 2, "niet toegestaan").

var dcleanIDRe = regexp.MustCompile(`^[0-9]{1,16}$`)

// parseDclean: het opruimverzoek uit tests.cache (of ok = false)
func parseDclean(cache string) (id, action, mount string, ok bool) {
	for _, l := range strings.Split(cache, "\n") {
		f := strings.Split(strings.TrimRight(l, "\r"), "\t")
		if len(f) >= 5 && f[0] == "0" && f[1] == "dclean" && dcleanIDRe.MatchString(f[2]) {
			return f[2], f[3], f[4], true
		}
	}
	return "", "", "", false
}

// dcleanRun: de vaste opruimacties (een variabele, zodat de test hem kan vervangen)
var dcleanRun = func(action string) (msg string, ok bool) {
	switch action {
	case "journal":
		if !haveCmd("journalctl") {
			return "", false
		}
		_, rc := stdoutOf(120*time.Second, "journalctl", "--vacuum-size=500M")
		return "", rc == 0
	case "docker", "podman":
		out, rc := pxCtr(300, action, "image", "prune", "-f")
		if rc != 0 {
			return "", false
		}
		if action == "docker" {
			_, _ = pxCtr(300, "docker", "builder", "prune", "-f")
		}
		l := lines(out)
		if len(l) > 0 {
			msg = l[len(l)-1]
		}
		return msg, true
	case "pkgcache":
		for _, c := range [][]string{{"apt-get", "clean"}, {"dnf", "clean", "packages"}, {"yum", "clean", "packages"}} {
			if haveCmd(c[0]) {
				_, rc := stdoutOf(120*time.Second, c[0], c[1:]...)
				return "", rc == 0
			}
		}
	}
	return "?", false
}

func freeBytes(mount string) int64 {
	var st unix.Statfs_t
	if unix.Statfs(mount, &st) != nil {
		return -1
	}
	return int64(st.Bavail) * int64(st.Bsize)
}

// collectDiskCleanLinux: het verzoek uitvoeren (één keer per id) en het resultaat een kwartier meesturen
func collectDiskCleanLinux(conf map[string]string, cache, dir string) json.RawMessage {
	_ = os.MkdirAll(dir, 0o700)
	done, res := filepath.Join(dir, "dclean.done"), filepath.Join(dir, "dclean.json")
	id, action, mount, ok := parseDclean(cache)
	if ok && isRoot() && strings.TrimSpace(readText(done)) != id {
		_ = os.WriteFile(done, []byte(id+"\n"), 0o600)
		if !strings.HasPrefix(mount, "/") {
			mount = "/"
		}
		if st, err := os.Stat(mount); err != nil || !st.IsDir() {
			mount = "/"
		}
		before := freeBytes(mount)
		r := map[string]any{"action": cut(asciiOnly(action), 20), "ok": 0, "freed": 0, "msg": ""}
		r["id"], _ = strconv.ParseInt(id, 10, 64)
		if conf["CLEANUP"] == "0" {
			r["ok"], r["msg"] = 2, "CLEANUP=0"
		} else if msg, good := dcleanRun(action); good {
			r["ok"], r["msg"] = 1, cut(asciiOnly(msg), 200)
		} else {
			r["msg"] = cut(asciiOnly(msg), 200)
		}
		if after := freeBytes(mount); before >= 0 && after > before {
			r["freed"] = after - before
		}
		b, _ := json.Marshal(r)
		_ = os.WriteFile(res, b, 0o600)
		return b
	}
	if st, err := os.Stat(res); err == nil && time.Since(st.ModTime()) < 15*time.Minute {
		if b, err := os.ReadFile(res); err == nil && json.Valid(b) {
			return b
		}
	}
	return nil
}

func cut(s string, n int) string {
	if len(s) > n {
		return s[:n]
	}
	return s
}
