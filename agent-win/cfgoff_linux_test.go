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
