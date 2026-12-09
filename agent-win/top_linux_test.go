//go:build linux

package main

import (
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"testing"
	"time"
)

func fakeStat(pid, comm string, ppid int, ticks int, rssPages int) string {
	f := make([]string, 22)
	for i := range f {
		f[i] = "0"
	}
	f[0] = "S"
	f[1] = strconv.Itoa(ppid)
	f[11] = strconv.Itoa(ticks) // utime
	f[21] = strconv.Itoa(rssPages)
	return pid + " (" + comm + ") " + strings.Join(f, " ")
}

func TestTopGroups(t *testing.T) {
	dir := t.TempDir()
	write := func(pid, stat string) {
		_ = os.MkdirAll(filepath.Join(dir, pid), 0o755)
		_ = os.WriteFile(filepath.Join(dir, pid, "stat"), []byte(stat), 0o644)
	}
	write("10", fakeStat("10", "php-fpm8.2", 1, 150, 1000))
	write("11", fakeStat("11", "php-fpm8.2", 10, 120, 1000))
	write("12", fakeStat("12", "mariadbd", 1, 500, 50000))
	write("13", fakeStat("13", "kworker/0:1", 2, 900, 0)) // kernelthread: telt niet
	write("14", fakeStat("14", "new (proc)", 1, 3, 10))   // nieuw in de meting, naam met spatie en haakje
	t1 := map[int]uint64{10: 100, 11: 120, 12: 300, 13: 0}
	cpu, mem := pickTop(topGroups(t1, dir))
	if len(cpu) != 3 || cpu[0].name != "mariadbd" || cpu[0].ticks != 200 || cpu[1].name != "php-fpm8.2" || cpu[1].ticks != 50 || cpu[1].n != 2 || cpu[1].cpuPid != 10 {
		t.Fatalf("cpu: %+v %+v", cpu[0], cpu)
	}
	if cpu[2].name != "new (proc)" || cpu[2].ticks != 3 {
		t.Fatalf("nieuw proces: %+v", cpu[2])
	}
	if mem[0].name != "mariadbd" || len(mem) != 3 {
		t.Fatalf("mem: %+v", mem)
	}
}

func TestCgroupOwner(t *testing.T) {
	cases := map[string][2]string{
		"0::/system.slice/mariadb.service\n":                                                      {"mariadb.service", ""},
		"0::/system.slice/docker-0123456789abcdef0123.scope\n":                                    {"", "0123456789ab"},
		"0::/user.slice/user-1000.slice/user@1000.service/user.slice/libpod-abcdefabcdef99.scope": {"", "abcdefabcdef"},
		"12:cpu:/docker/fedcba9876543210aa\n":                                                     {"", "fedcba987654"},
		"0::/user.slice/user-1000.slice/session-3.scope":                                          {"", ""},
	}
	for in, want := range cases {
		u, c := cgroupOwner(in)
		if u != want[0] || c != want[1] {
			t.Errorf("%q: %q %q", in, u, c)
		}
	}
}

func TestScanDiskAndGrowth(t *testing.T) {
	dir := t.TempDir()
	mk := func(rel string, n int) {
		p := filepath.Join(dir, rel)
		_ = os.MkdirAll(filepath.Dir(p), 0o755)
		_ = os.WriteFile(p, make([]byte, n), 0o644)
	}
	mk("var/log/journal/x/a.journal", 30000)
	mk("var/log/syslog", 5000)
	mk("home/u/b.iso", 20000)
	mk("top.bin", 100)
	d, partial := scanDisk(dir, time.Now().Add(time.Minute))
	if partial || d.N != 4 || d.Sum != 55100 {
		t.Fatalf("scan: %+v %v", d, partial)
	}
	if len(d.Files) != 4 || d.Dirs[0].Path != dir+"/var/log/journal" || d.Dirs[0].Size != 30000 {
		t.Fatalf("dirs/files: %+v %+v", d.Dirs, d.Files)
	}
	if d.Top[0].Path != dir+"/var" || d.Top[0].Size != 35000 {
		t.Fatalf("top: %+v", d.Top)
	}
	g := growth([]sizePath{{10000, dir + "/var/log/journal"}, {5000, dir + "/var/log"}}, d.All)
	if len(g) != 1 || g[0].Size != 20000 || g[0].Path != dir+"/var/log/journal" {
		t.Fatalf("groei: %+v", g)
	}
}
