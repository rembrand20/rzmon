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
	"crypto/md5"
	"encoding/hex"
	"encoding/json"
	"io/fs"
	"os"
	"os/user"
	"path/filepath"
	"regexp"
	"sort"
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

type topGroup struct {
	name             string
	n                int
	ticks, rss       int64 // ticks in de meting, rss in kB
	cpuPid, memPid   int
	cpuBest, memBest int64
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

// pickTop: de 5 grootste op CPU (minstens 1%, dus 2 ticks in 2 seconden) en de 5 grootste op geheugen
func pickTop(all []*topGroup) (cpu, mem []*topGroup) {
	byName := func(a, b *topGroup) bool { return a.name < b.name }
	c := append([]*topGroup(nil), all...)
	sort.Slice(c, func(i, j int) bool {
		if c[i].ticks != c[j].ticks {
			return c[i].ticks > c[j].ticks
		}
		return byName(c[i], c[j])
	})
	for _, g := range c {
		if len(cpu) >= 5 || g.ticks < 2 {
			break
		}
		cpu = append(cpu, g)
	}
	m := append([]*topGroup(nil), all...)
	sort.Slice(m, func(i, j int) bool {
		if m[i].rss != m[j].rss {
			return m[i].rss > m[j].rss
		}
		return byName(m[i], m[j])
	})
	if len(m) > 5 {
		m = m[:5]
	}
	return cpu, m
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

// ---------------------------------------------------------------- Wat vult de disk?

type sizePath struct {
	Size int64
	Path string
}

func (s sizePath) MarshalJSON() ([]byte, error) { return json.Marshal([]any{s.Size, s.Path}) }

type diskScan struct {
	Mount   string     `json:"mount"`
	At      int64      `json:"at"`
	Secs    int64      `json:"secs"`
	Partial int        `json:"partial"`
	Used    int        `json:"used"`
	N       int64      `json:"n"`
	Sum     int64      `json:"sum"`
	Since   *int64     `json:"since"`
	Files   []sizePath `json:"files"`
	Dirs    []sizePath `json:"dirs"`
	Top     []sizePath `json:"top"`
	Grow    []sizePath `json:"grow"`
	All     []sizePath `json:"-"` // de 50 grootste mappen, om de groei de volgende keer te zien
}

var skipFsTypes = map[int64]bool{0x6969: true, 0xff534d42: true, 0xfe534d42: true, 0x517b: true, 0x65735546: true, 0x01021997: true, 0x00c36400: true}

// scanDisk: één doorloop van de mount (niet naar andere bestandssystemen), hooguit tot deadline
func scanDisk(mount string, deadline time.Time) (d diskScan, partial bool) {
	root := strings.TrimRight(mount, "/")
	var dev uint64
	if fi, err := os.Stat(mount); err == nil {
		if st, ok := fi.Sys().(*syscall.Stat_t); ok {
			dev = uint64(st.Dev)
		}
	}
	d3, d1 := map[string]int64{}, map[string]int64{}
	var files []sizePath
	n := 0
	_ = filepath.WalkDir(mount, func(p string, e fs.DirEntry, err error) error {
		if err != nil {
			return nil
		}
		if n++; n%2000 == 0 && time.Now().After(deadline) {
			partial = true
			return filepath.SkipAll
		}
		if e.IsDir() {
			if p != mount {
				if fi, err := e.Info(); err == nil {
					if st, ok := fi.Sys().(*syscall.Stat_t); ok && uint64(st.Dev) != dev {
						return filepath.SkipDir
					}
				}
			}
			return nil
		}
		if !e.Type().IsRegular() {
			return nil
		}
		fi, err := e.Info()
		if err != nil {
			return nil
		}
		s := fi.Size()
		d.Sum += s
		d.N++
		p = asciiOnly(p)
		if len(files) < 5 {
			files = append(files, sizePath{s, p})
		} else {
			lo := 0
			for i := 1; i < 5; i++ {
				if files[i].Size < files[lo].Size {
					lo = i
				}
			}
			if s > files[lo].Size {
				files[lo] = sizePath{s, p}
			}
		}
		rel := strings.TrimPrefix(filepath.Dir(p), root)
		parts := strings.Split(rel, "/")
		k, k1 := root, ""
		for i := 1; i < len(parts) && i <= 3; i++ {
			k += "/" + parts[i]
			if i == 1 {
				k1 = k
			}
		}
		if k == "" {
			k = "/"
		}
		if k1 == "" {
			k1 = root
			if k1 == "" {
				k1 = "/"
			}
		}
		d3[k] += s
		d1[k1] += s
		return nil
	})
	top := func(m map[string]int64, n int) []sizePath {
		out := make([]sizePath, 0, len(m))
		for k, v := range m {
			out = append(out, sizePath{v, k})
		}
		sort.Slice(out, func(i, j int) bool {
			if out[i].Size != out[j].Size {
				return out[i].Size > out[j].Size
			}
			return out[i].Path < out[j].Path
		})
		if len(out) > n {
			out = out[:n]
		}
		return out
	}
	d.Files = files
	d.All = top(d3, 50)
	d.Dirs = d.All
	if len(d.Dirs) > 5 {
		d.Dirs = d.Dirs[:5]
	}
	d.Top = top(d1, 8)
	return d, partial
}

// growth: wat sinds de vorige keer het meest groeide (de 3 grootste)
func growth(prev, now []sizePath) []sizePath {
	was := map[string]int64{}
	for _, p := range prev {
		was[p.Path] = p.Size
	}
	var g []sizePath
	for _, p := range now {
		if w, ok := was[p.Path]; ok && p.Size > w {
			g = append(g, sizePath{p.Size - w, p.Path})
		}
	}
	sort.Slice(g, func(i, j int) bool { return g[i].Size > g[j].Size })
	if len(g) > 3 {
		g = g[:3]
	}
	return g
}

// collectDiskScanLinux: het onderdeel "diskscan" van het rapport (nil als er niets te melden is)
func collectDiskScanLinux() []json.RawMessage {
	var out []json.RawMessage
	for _, l := range strings.Split(readText(filepath.Join(bashCachePath(), "tests.cache")), "\n") {
		f := strings.Split(l, "\t")
		if len(f) < 4 || f[0] != "0" || f[1] != "diskscan" || !strings.HasPrefix(f[3], "/") {
			continue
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
		if used < pct {
			continue
		}
		sum := md5.Sum([]byte(mount))
		key := hex.EncodeToString(sum[:])[:12]
		dir := filepath.Join(dataDir(), "diskscan")
		_ = os.MkdirAll(dir, 0o700)
		file, meta, dirsFile := filepath.Join(dir, key+".json"), filepath.Join(dir, key+".meta"), filepath.Join(dir, key+".dirs")
		var last int64
		lused := 0
		if m := strings.Fields(readText(meta)); len(m) == 2 {
			last, _ = strconv.ParseInt(m[0], 10, 64)
			lused, _ = strconv.Atoi(m[1])
		}
		cached, _ := os.ReadFile(file)
		if len(cached) == 0 || time.Now().Unix()-last >= 21600 || used >= lused+2 {
			if !heavyOK("diskscan") && len(cached) > 0 {
				out = append(out, json.RawMessage(cached))
				continue
			}
			t0 := time.Now()
			d, partial := scanDisk(mount, t0.Add(60*time.Second))
			d.Mount, d.At, d.Secs, d.Used = mount, t0.Unix(), int64(time.Since(t0).Seconds()), used
			if partial {
				d.Partial = 1
			}
			if last > 0 {
				d.Since = &last
			}
			var prev []sizePath
			for _, ln := range strings.Split(readText(dirsFile), "\n") {
				if a := strings.SplitN(ln, "\t", 2); len(a) == 2 {
					n, _ := strconv.ParseInt(a[0], 10, 64)
					prev = append(prev, sizePath{n, a[1]})
				}
			}
			d.Grow = growth(prev, d.All)
			for _, s := range []*[]sizePath{&d.Files, &d.Dirs, &d.Top, &d.Grow} {
				if *s == nil {
					*s = []sizePath{}
				}
			}
			if len(d.All) > 0 {
				var b strings.Builder
				for _, p := range d.All {
					b.WriteString(strconv.FormatInt(p.Size, 10) + "\t" + p.Path + "\n")
				}
				_ = os.WriteFile(dirsFile, []byte(b.String()), 0o600)
			}
			cached, _ = json.Marshal(d)
			_ = os.WriteFile(file, cached, 0o600)
			_ = os.WriteFile(meta, []byte(strconv.FormatInt(d.At, 10)+" "+strconv.Itoa(used)+"\n"), 0o600)
		}
		if len(cached) > 0 && len(cached) <= 8000 {
			out = append(out, json.RawMessage(cached))
		}
	}
	return out
}
