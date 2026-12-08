//go:build linux

package main

import (
	"fmt"
	"testing"
	"time"
)

// 0.51.0: is RzSense weg, dan houdt de Go-agent het bewakertje meteen tevreden (hooguit 6 uur), maar alleen als hij het werk doet
func TestKeepAliveWhileDown(t *testing.T) {
	t.Setenv("RZSENSE_DATA", t.TempDir())
	writeState("mode", "shadow")
	keepAliveWhileDown()
	if readState("last_ok") != "" {
		t.Fatal("proef: last_ok toch gezet")
	}
	writeState("mode", "active")
	keepAliveWhileDown()
	if readState("last_ok") == "" || readState("down.since") == "" {
		t.Fatal("actief: last_ok of down.since niet gezet")
	}
	old := time.Now().Add(-7 * time.Hour).Unix()
	writeState("down.since", fmt.Sprint(old))
	writeState("last_ok", fmt.Sprint(old))
	keepAliveWhileDown()
	if readState("last_ok") != fmt.Sprint(old) {
		t.Fatal("na 6 uur: last_ok toch bijgewerkt")
	}
}
