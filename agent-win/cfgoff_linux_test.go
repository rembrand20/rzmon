package main

import (
	"reflect"
	"testing"
)

func TestConfOff(t *testing.T) {
	cases := []struct {
		conf map[string]string
		want []string
	}{
		{map[string]string{}, []string{}},
		{map[string]string{"IDS_BLOCK": "0", "HEAL": "1", "COMMANDS": "nobody"}, []string{"ids_block", "commands_root"}},
		{map[string]string{"COMMANDS": "nee", "LOG_DIRS_MAX": " "}, []string{"commands", "log_dirs_max"}},
		{map[string]string{"LOG_DIRS_MAX": "/var/log", "REMOTE_UPDATE": "1"}, []string{}},
	}
	for _, c := range cases {
		if got := confOff(c.conf); !reflect.DeepEqual(got, c.want) {
			t.Errorf("confOff(%v) = %v, wil %v", c.conf, got, c.want)
		}
	}
}

func TestPortalConf(t *testing.T) {
	tests := "0\ttick\t60\n" +
		"0\tconf\tCERTS\t/etc/ssl/a.pem example.org:443\n" +
		"0\tconf\tPODMAN_USERS\tnone\n" +
		"0\tconf\tAUTH_LOGS\t/etc/shadow\n" + // buiten /var/log: negeren
		"0\tconf\tIDS_BLOCK\t1\n" + // een grens: komt nooit uit RzSense
		"0\tconf\tCERT_INTERVAL\t60\n" + // te vaak: negeren
		"0\tconf\tCERT_DIRS\t/opt/../etc\n" +
		"0\tconf\tAUTH_SOURCE\tauto\n" +
		"0\tconf\tDOCKER\t0\n"
	got := portalConf(tests)
	want := map[string]string{"CERTS": "/etc/ssl/a.pem example.org:443", "PODMAN_USERS": "", "AUTH_SOURCE": "", "DOCKER": "0"}
	if !reflect.DeepEqual(got, want) {
		t.Fatalf("portalConf = %v, wil %v", got, want)
	}
	// wat op de server staat, wint
	m := mergePortal(map[string]string{"DOCKER": "1", "IDS_BLOCK": "0"}, got)
	if m["DOCKER"] != "1" || m["IDS_BLOCK"] != "0" || m["CERTS"] == "" {
		t.Fatalf("mergePortal = %v", m)
	}
	if k := localPortalKeys(map[string]string{"DOCKER": "1", "HEAL": "0", "CERTS": ""}); !reflect.DeepEqual(k, []string{"CERTS", "DOCKER"}) {
		t.Fatalf("localPortalKeys = %v", k)
	}
}
