package main

// 0.38.0: de reserve-RzSense pas na een aantal mislukte rapporten achter elkaar, zoals de bash-agent (1.124.0). RzSense
// geeft het aantal mee (reserve_after, standaard 3); RESERVE_AFTER in de instellingen van de agent wint. Tot dan blijven de
// metingen bewaard. Een zelf ingesteld MONITOR_URL_RESERVE wint van het adres dat RzSense geeft (gewoon gecontroleerd: een
// geldig certificaat). Wat de agent van de reserve weet, gaat mee in het rapport (rsv) voor de Agent Manager.

import (
	"fmt"
	"strings"
)

// reserveAfter: na hoeveel mislukte rapporten de reserve (1-10)
func reserveAfter(c *Config) int {
	for _, v := range []string{c.extra["RESERVE_AFTER"], readState("reserve.after")} {
		if n := atoiDef(strings.TrimSpace(v), 0); n >= 1 && n <= 10 {
			return n
		}
	}
	return 3
}

// reserveTurn: een mislukt rapport tellen (alleen bij een rapport); true = nu de reserve proberen
func reserveTurn(c *Config, action string) bool {
	n := atoiDef(strings.TrimSpace(readState("reserve.fails")), 0)
	if action == "agent" {
		n++
		writeState("reserve.fails", fmt.Sprint(n))
	}
	if n >= reserveAfter(c) {
		return true
	}
	if action == "agent" {
		logf("RzSense niet bereikbaar (%d van de %d mislukte rapporten); de metingen blijven bewaard", n, reserveAfter(c))
	}
	return false
}

// reserveDone: na een gelukt rapport. Via de hoofdserver of het reserve-adres opnieuw tellen; via de reserve blijft de
// teller staan (de volgende keer na een poging bij de hoofdserver meteen weer de reserve).
func reserveDone(action string) {
	if action != "agent" {
		return
	}
	via := lastVia
	if via == "" {
		via = "primary"
	}
	if via != "reserve" {
		dropState("reserve.fails")
	}
	writeState("reserve.last", via)
	// 0.45.0: aangenomen door de reserve = de reserve is de actieve node; door de hoofdserver = de hoofdserver weer
	if via == "reserve" && readState("node.active") != "reserve" {
		writeState("node.active", "reserve")
		logf("De reserve-RzSense is nu de actieve node: alles gaat daarheen tot hij teruggeeft")
	} else if via != "reserve" && readState("node.active") != "" {
		dropState("node.active")
		logf("De hoofdserver is weer de actieve node")
	}
}

// setReserveAfter: wat RzSense meegeeft (alleen 1-10)
func setReserveAfter(n int) {
	if n >= 1 && n <= 10 && readState("reserve.after") != fmt.Sprint(n) {
		writeState("reserve.after", fmt.Sprint(n))
	}
}

// reserveInfo: voor het rapport (nil = geen reserve bekend)
func reserveInfo(c *Config) map[string]any {
	u, _ := reserveURL(c)
	if u == "" {
		return nil
	}
	own := 0
	if urlRe.MatchString(c.extra["MONITOR_URL_RESERVE"]) {
		own = 1
	}
	return map[string]any{"url": u, "after": reserveAfter(c), "fails": atoiDef(strings.TrimSpace(readState("reserve.fails")), 0),
		"last": strings.TrimSpace(readState("reserve.last")), "own": own, "node": activeNode()}
}

// activeNode: welke node nu het werk doet ("primary" of "reserve"), voor het rapport (0.45.0)
func activeNode() string {
	if readState("node.active") == "reserve" {
		return "reserve"
	}
	return "primary"
}
