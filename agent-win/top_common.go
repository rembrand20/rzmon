//go:build linux || windows

package main

import "sort"

// Wie gebruikt de CPU en het geheugen? Per programmanaam opgeteld (Linux: top_linux.go, Windows: top_windows.go).
// ticks = honderdsten van een seconde CPU-tijd in de meting, rss in kB.
type topGroup struct {
	name             string
	n                int
	ticks, rss       int64 // ticks in de meting, rss in kB
	cpuPid, memPid   int
	cpuBest, memBest int64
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
