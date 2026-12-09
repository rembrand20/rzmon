//go:build windows

package main

// Wie veroorzaakt het? (0.52.0, net als Linux): per programma de CPU over dezelfde 2 seconden als de CPU-meting (% van
// één core) en het werkgeheugen (working set), de 5 grootste van elk, met een voorbeeld-PID, de Windows-dienst(en) in
// dat proces en het pad van het programma. Daarnaast "wat vult de disk" per schijf (C:, D: …) als RzSense erom vraagt.

import (
	"encoding/json"
	"io/fs"
	"path/filepath"
	"strings"
	"unsafe"

	"golang.org/x/sys/windows"
)

var procMemInfo = kernel32.NewProc("K32GetProcessMemoryInfo")

type procMemCounters struct {
	Cb                                                 uint32
	PageFaultCount                                     uint32
	PeakWorkingSetSize, WorkingSetSize                 uintptr
	QuotaPeakPagedPoolUsage, QuotaPagedPoolUsage       uintptr
	QuotaPeakNonPagedPoolUsage, QuotaNonPagedPoolUsage uintptr
	PagefileUsage, PeakPagefileUsage                   uintptr
}

type winProc struct {
	name      string
	cpu, rssK int64 // cpu in 100 ns, werkgeheugen in kB
}

// procTimesWin: per proces de CPU-tijd (100 ns) en het werkgeheugen nu
func procTimesWin() map[uint32]winProc {
	out := map[uint32]winProc{}
	for _, p := range processes() {
		if p.pid <= 4 || p.name == "" {
			continue // System Idle Process en System
		}
		h, err := windows.OpenProcess(windows.PROCESS_QUERY_LIMITED_INFORMATION, false, p.pid)
		if err != nil {
			continue
		}
		var c, e, k, u windows.Filetime
		w := winProc{name: p.name}
		if windows.GetProcessTimes(h, &c, &e, &k, &u) == nil {
			w.cpu = int64(ft(k) + ft(u))
		}
		m := procMemCounters{Cb: uint32(unsafe.Sizeof(procMemCounters{}))}
		if r, _, _ := procMemInfo.Call(uintptr(h), uintptr(unsafe.Pointer(&m)), uintptr(m.Cb)); r != 0 {
			w.rssK = int64(m.WorkingSetSize / 1024)
		}
		_ = windows.CloseHandle(h)
		out[p.pid] = w
	}
	return out
}

// winTopGroups: per programmanaam (zonder .exe) opgeteld; een nieuw proces telt met alles wat het deed
func winTopGroups(t1, t2 map[uint32]winProc) []*topGroup {
	by := map[string]*topGroup{}
	for pid, p := range t2 {
		d := p.cpu
		if was, ok := t1[pid]; ok && was.name == p.name {
			d = p.cpu - was.cpu
		}
		if d < 0 {
			d = 0
		}
		ticks := d / 100000 // 100 ns → honderdsten van een seconde
		n := strings.TrimSuffix(strings.TrimSuffix(p.name, ".exe"), ".EXE")
		g := by[n]
		if g == nil {
			g = &topGroup{name: n}
			by[n] = g
		}
		g.n++
		g.ticks += ticks
		g.rss += p.rssK
		if ticks > g.cpuBest || g.cpuPid == 0 {
			g.cpuBest, g.cpuPid = ticks, int(pid)
		}
		if p.rssK > g.memBest || g.memPid == 0 {
			g.memBest, g.memPid = p.rssK, int(pid)
		}
	}
	out := make([]*topGroup, 0, len(by))
	for _, g := range by {
		out = append(out, g)
	}
	return out
}

// servicesByPid: welke diensten draaien in welk proces (svchost bundelt er vaak een paar)
func servicesByPid() map[uint32][]string {
	out := map[uint32][]string{}
	h, err := windows.OpenSCManager(nil, nil, windows.SC_MANAGER_ENUMERATE_SERVICE)
	if err != nil {
		return out
	}
	defer windows.CloseServiceHandle(h)
	var need, n, resume uint32
	_ = windows.EnumServicesStatusEx(h, windows.SC_ENUM_PROCESS_INFO, windows.SERVICE_WIN32, windows.SERVICE_ACTIVE, nil, 0, &need, &n, &resume, nil)
	if need == 0 || need > 4<<20 {
		return out
	}
	buf := make([]byte, need+4096)
	resume = 0
	if windows.EnumServicesStatusEx(h, windows.SC_ENUM_PROCESS_INFO, windows.SERVICE_WIN32, windows.SERVICE_ACTIVE, &buf[0], uint32(len(buf)), &need, &n, &resume, nil) != nil {
		return out
	}
	list := unsafe.Slice((*windows.ENUM_SERVICE_STATUS_PROCESS)(unsafe.Pointer(&buf[0])), n)
	for _, s := range list {
		if pid := s.ServiceStatusProcess.ProcessId; pid != 0 {
			out[pid] = append(out[pid], windows.UTF16PtrToString(s.ServiceName))
		}
	}
	return out
}

func exePath(pid int) string {
	h, err := windows.OpenProcess(windows.PROCESS_QUERY_LIMITED_INFORMATION, false, uint32(pid))
	if err != nil {
		return ""
	}
	defer windows.CloseHandle(h)
	buf := make([]uint16, 1024)
	size := uint32(len(buf))
	if windows.QueryFullProcessImageName(h, 0, &buf[0], &size) != nil {
		return ""
	}
	return windows.UTF16ToString(buf[:size])
}

// collectTopWindows: het onderdeel "top" van het rapport (dezelfde velden als Linux; unit = de dienst(en))
func collectTopWindows(t1, t2 map[uint32]winProc, secs float64) []map[string]any {
	if secs <= 0 {
		secs = 2
	}
	cpu, mem := pickTop(winTopGroups(t1, t2))
	svcs := servicesByPid()
	seen := map[string]bool{}
	out := []map[string]any{}
	add := func(g *topGroup, pid int) {
		if seen[g.name] {
			return
		}
		seen[g.name] = true
		unit := strings.Join(svcs[uint32(pid)], ",")
		if len(unit) > 120 {
			unit = unit[:120]
		}
		out = append(out, map[string]any{"n": cut(asciiOnly(g.name), 40), "k": g.n, "pid": pid, "cpu": float64(int(float64(g.ticks)/secs*10+0.5)) / 10,
			"rss": g.rss, "user": "", "unit": asciiOnly(unit), "ctr": "", "args": cut(asciiOnly(filepath.ToSlash(exePath(pid))), 160)})
	}
	for _, g := range cpu {
		add(g, g.cpuPid)
	}
	for _, g := range mem {
		add(g, g.memPid)
	}
	return out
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

func cut(s string, n int) string {
	if len(s) > n {
		return s[:n]
	}
	return s
}

// heavyOK: Windows heeft (nog) geen langzame baan; de zoektocht zelf is al begrensd (60 seconden, alleen op verzoek of boven de drempel)
func heavyOK(string) bool { return true }

// sameFSFunc: WalkDir volgt geen koppelingen (junctions, gekoppelde mappen), dus elke map hoort bij de schijf
func sameFSFunc(string) func(fs.FileInfo) bool { return func(fs.FileInfo) bool { return true } }

// collectDiskScanWindows: "wat vult de disk" voor de schijven die RzSense opgaf ("0 <tab> diskscan <tab> drempel <tab> C:")
func diskScanReport(want []diskWant) []json.RawMessage {
	var out []json.RawMessage
	for _, w := range want {
		if len(w.Mount) != 2 || w.Mount[1] != ':' {
			continue
		}
		root, _ := windows.UTF16PtrFromString(w.Mount + `\`)
		if windows.GetDriveType(root) != windows.DRIVE_FIXED {
			continue
		}
		var free, total, totalFree uint64
		if windows.GetDiskFreeSpaceEx(root, &free, &total, &totalFree) != nil || total == 0 {
			continue
		}
		used := int((total - free) * 100 / total)
		if used < w.Pct && w.Req == 0 {
			continue
		}
		if b := diskScanCached(w.Mount, used, w.Req, filepath.Join(dataDir(), "diskscan")); len(b) > 0 && len(b) <= 8000 {
			out = append(out, json.RawMessage(b))
		}
	}
	return out
}
