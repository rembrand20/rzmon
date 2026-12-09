//go:build linux || windows

package main

// Wat vult de disk? (0.51.0 Linux, 0.52.0 ook Windows): de 5 grootste bestanden, de mappen (tot 3 niveaus diep) met de
// meeste ruimte, de verdeling direct onder de mount en wat sinds de vorige keer het meest groeide. Hooguit 60 seconden.
// Alleen namen en groottes, nooit de inhoud.

import (
	"crypto/md5"
	"encoding/hex"
	"encoding/json"
	"io/fs"
	"os"
	"path"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"time"
)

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

// scanDisk: één doorloop van de mount (niet naar andere bestandssystemen: sameFS), hooguit tot deadline. De paden
// met "/" (ook op Windows: C:/Windows/Temp), alleen ASCII.
func scanDisk(mount string, deadline time.Time) (d diskScan, partial bool) {
	root := strings.TrimRight(filepath.ToSlash(mount), "/")
	sameFS := sameFSFunc(mount)
	if len(mount) == 2 && mount[1] == ':' {
		mount += `\` // Windows: "C:" is de huidige map op C:, "C:\" de hele schijf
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
				if fi, err := e.Info(); err == nil && !sameFS(fi) {
					return filepath.SkipDir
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
		p = asciiOnly(filepath.ToSlash(p))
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
		rel := strings.TrimPrefix(path.Dir(p), root)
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

// diskScanCached: de zoektocht naar wat mount vult, uit de eigen map (dir) of opnieuw: hooguit elke 6 uur, eerder als de disk
// 2 procentpunt voller werd of RzSense erom vroeg (req, Nu zoeken). Zonder zware baan vrij: wat er al was.
func diskScanCached(mount string, used int, req int64, dir string) []byte {
	sum := md5.Sum([]byte(mount))
	key := hex.EncodeToString(sum[:])[:12]
	_ = os.MkdirAll(dir, 0o700)
	file, meta, dirsFile := filepath.Join(dir, key+".json"), filepath.Join(dir, key+".meta"), filepath.Join(dir, key+".dirs")
	var last int64
	lused := 0
	if m := strings.Fields(fileText(meta)); len(m) == 2 {
		last, _ = strconv.ParseInt(m[0], 10, 64)
		lused, _ = strconv.Atoi(m[1])
	}
	cached, _ := os.ReadFile(file)
	if len(cached) == 0 || time.Now().Unix()-last >= 21600 || used >= lused+2 || req > last {
		if req <= last && !heavyOK("diskscan") && len(cached) > 0 {
			return cached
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
		for _, ln := range strings.Split(fileText(dirsFile), "\n") {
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
	return cached
}

func fileText(p string) string {
	b, _ := os.ReadFile(p)
	return string(b)
}
