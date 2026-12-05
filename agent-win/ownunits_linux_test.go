package main

import "testing"

// 0.45.4: de eigen diensten van de agent en RzSense, ook rzsense.service (de daemon, en via quadlet de container)
func TestOwnUnits(t *testing.T) {
	for _, cg := range []string{
		"0::/system.slice/rzsense.service",
		"0::/system.slice/rzsense.service/libpod-payload-abc/init.scope",
		"0::/system.slice/rzsense-watch.service",
		"0::/system.slice/rzmon-agent.service",
	} {
		if !ownUnitsRe.MatchString(cg) {
			t.Errorf("%s: niet herkend als eigen dienst", cg)
		}
	}
	for _, cg := range []string{"0::/system.slice/nginx.service", "0::/system.slice/myrzsense.service", "0::/user.slice/user-1000.slice/session-3.scope"} {
		if ownUnitsRe.MatchString(cg) {
			t.Errorf("%s: ten onrechte als eigen dienst herkend", cg)
		}
	}
}
