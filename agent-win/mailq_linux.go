package main

import (
	"encoding/json"
	"io/fs"
	"os"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"time"
)

// 0.53.0: de mailwachtrij van Postfix (postqueue) en Axigen (de bestanden S* in de wachtrijmap), zoals de bash-agent.
// Alleen tellen en de leeftijd van de oudste mail; nooit inhoud of adressen.

const axigenQueueDir = "/var/opt/axigen/queue"

var postqueueReq = regexp.MustCompile(` in ([0-9]+) Request`)

// parsePostqueueJSON: uitvoer van "postqueue -j" (één JSON-object per regel)
func parsePostqueueJSON(out string, now int64) map[string]any {
	n, deferred := 0, 0
	var oldest any
	var first int64 = -1
	for _, l := range strings.Split(out, "\n") {
		l = strings.TrimSpace(l)
		if l == "" {
			continue
		}
		var m struct {
			Queue   string `json:"queue_name"`
			Arrival int64  `json:"arrival_time"`
		}
		if json.Unmarshal([]byte(l), &m) != nil || m.Queue == "" {
			continue
		}
		n++
		if m.Queue == "deferred" {
			deferred++
		}
		if m.Arrival > 0 && (first < 0 || m.Arrival < first) {
			first = m.Arrival
		}
	}
	if first >= 0 {
		oldest = max(int64(0), now-first)
	}
	return map[string]any{"name": "postfix", "n": n, "deferred": deferred, "oldest": oldest}
}

// parsePostqueueP: de laatste regel van "postqueue -p" (oudere Postfix zonder -j): alleen het aantal
func parsePostqueueP(out string) map[string]any {
	lines := strings.Split(strings.TrimRight(out, "\n"), "\n")
	last := lines[len(lines)-1]
	switch {
	case strings.Contains(last, "is empty"):
		return map[string]any{"name": "postfix", "n": 0, "deferred": nil, "oldest": nil}
	case strings.Contains(last, "Request"):
		n := 0
		if m := postqueueReq.FindStringSubmatch(last); m != nil {
			n, _ = strconv.Atoi(m[1])
		}
		return map[string]any{"name": "postfix", "n": n, "deferred": nil, "oldest": nil}
	}
	return map[string]any{"name": "postfix", "n": nil, "err": "noread"}
}

// axigenQueue: de bestanden die met S beginnen (één per mail), hooguit drie mappen diep; geen toegang = err
func axigenQueue(dir string, now int64) map[string]any {
	n := 0
	var first int64 = -1
	root := strings.Count(filepath.Clean(dir), string(os.PathSeparator))
	err := filepath.WalkDir(dir, func(p string, d fs.DirEntry, err error) error {
		if err != nil {
			return err
		}
		depth := strings.Count(filepath.Clean(p), string(os.PathSeparator)) - root
		if d.IsDir() {
			if depth >= 3 {
				return filepath.SkipDir
			}
			return nil
		}
		if !d.Type().IsRegular() || !strings.HasPrefix(d.Name(), "S") {
			return nil
		}
		n++
		if fi, e := d.Info(); e == nil {
			if t := fi.ModTime().Unix(); first < 0 || t < first {
				first = t
			}
		}
		return nil
	})
	if err != nil {
		return map[string]any{"name": "axigen", "n": nil, "err": "noaccess"}
	}
	var oldest any
	if first >= 0 {
		oldest = max(int64(0), now-first)
	}
	return map[string]any{"name": "axigen", "n": n, "deferred": nil, "oldest": oldest}
}

// collectMailqLinux: de wachtrijen die er zijn, of nil
func collectMailqLinux() any {
	now := time.Now().Unix()
	var list []map[string]any
	if haveCmd("postqueue") {
		if out, code := run(10*time.Second, "postqueue", "-j"); code == 0 {
			list = append(list, parsePostqueueJSON(out, now))
		} else if out, code := run(10*time.Second, "postqueue", "-p"); code == 0 {
			list = append(list, parsePostqueueP(out))
		} else {
			list = append(list, map[string]any{"name": "postfix", "n": nil, "err": "noread"})
		}
	}
	if st, err := os.Stat(axigenQueueDir); err == nil && st.IsDir() {
		list = append(list, axigenQueue(axigenQueueDir, now))
	}
	if len(list) == 0 {
		return nil
	}
	return list
}
