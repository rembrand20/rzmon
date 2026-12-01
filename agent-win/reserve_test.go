package main

import "testing"

func TestReserveAfterAndTurn(t *testing.T) {
	t.Setenv("RZSENSE_DATA", t.TempDir())
	c := &Config{URL: "https://hoofd.voorbeeld.nl", extra: map[string]string{}}
	if reserveAfter(c) != 3 {
		t.Fatal("standaard hoort 3 te zijn")
	}
	setReserveAfter(2)
	setReserveAfter(99) // ongeldig: blijft 2
	if reserveAfter(c) != 2 {
		t.Fatalf("van RzSense hoort 2 te gelden, kreeg %d", reserveAfter(c))
	}
	c.extra["RESERVE_AFTER"] = "4"
	if reserveAfter(c) != 4 {
		t.Fatal("RESERVE_AFTER in de instellingen hoort te winnen")
	}
	delete(c.extra, "RESERVE_AFTER")
	// twee mislukte rapporten: de eerste nog niet, de tweede wel naar de reserve
	if reserveTurn(c, "agent") {
		t.Fatal("na 1 mislukt rapport hoort de agent nog te wachten")
	}
	if reserveTurn(c, "agent_logs") {
		t.Fatal("een ander verzoek telt niet mee")
	}
	if !reserveTurn(c, "agent") {
		t.Fatal("na 2 mislukte rapporten hoort de agent naar de reserve te gaan")
	}
	// gelukt via de reserve: de teller blijft staan; gelukt via de hoofdserver: opnieuw tellen
	lastVia = "reserve"
	reserveDone("agent")
	if readState("reserve.fails") != "2" || readState("reserve.last") != "reserve" {
		t.Fatalf("via de reserve: teller %q, laatst %q", readState("reserve.fails"), readState("reserve.last"))
	}
	lastVia = ""
	reserveDone("agent")
	if readState("reserve.fails") != "" || readState("reserve.last") != "primary" {
		t.Fatalf("via de hoofdserver hoort de teller weg te zijn: %q, laatst %q", readState("reserve.fails"), readState("reserve.last"))
	}
}

func TestReserveURLOverride(t *testing.T) {
	t.Setenv("RZSENSE_DATA", t.TempDir())
	c := &Config{URL: "https://hoofd.voorbeeld.nl", extra: map[string]string{}}
	setReserve("https://reserve.voorbeeld.nl", "-")
	if u, _ := reserveURL(c); u != "https://reserve.voorbeeld.nl" {
		t.Fatalf("het adres van RzSense: %q", u)
	}
	c.extra["MONITOR_URL_RESERVE"] = "https://eigen-reserve.voorbeeld.nl/"
	if u, pin := reserveURL(c); u != "https://eigen-reserve.voorbeeld.nl" || pin != "" {
		t.Fatalf("zelf ingesteld hoort te winnen (gewoon gecontroleerd): %q %q", u, pin)
	}
	ri := reserveInfo(c)
	if ri == nil || ri["own"] != 1 || ri["after"] != 3 {
		t.Fatalf("rapport: %v", ri)
	}
	c.extra["MONITOR_URL_RESERVE"] = c.URL // hetzelfde als de hoofdserver telt niet
	if u, _ := reserveURL(c); u != "https://reserve.voorbeeld.nl" {
		t.Fatalf("een eigen adres gelijk aan de hoofdserver hoort genegeerd te worden: %q", u)
	}
}
