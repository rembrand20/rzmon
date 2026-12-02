package main

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
)

// fakeRT: een nagemaakte podman die de container "rzsense" beschrijft en elke aanroep in een logbestand zet.
// VERSION in de container: wat in $dir/ver staat.
func fakeRT(t *testing.T, img, src, unit, wdir string) (bin, log string) {
	t.Helper()
	bin = t.TempDir()
	log = filepath.Join(bin, "calls")
	ver := filepath.Join(bin, "ver")
	os.WriteFile(ver, []byte("1.0.0\n"), 0o644)
	script := `#!/bin/sh
echo "$*" >>` + log + `
case "$1" in
inspect) echo "` + img + `|` + src + `|` + unit + `|` + wdir + `" ;;
exec) read v <` + ver + `; echo "$v" ;;
pull) exit 0 ;;
tag) exit 0 ;;
esac
`
	os.WriteFile(filepath.Join(bin, "podman"), []byte(script), 0o755)
	// systemctl restart: de nieuwe versie "draait"
	os.WriteFile(filepath.Join(bin, "systemctl"), []byte("#!/bin/sh\necho \"systemctl $*\" >>"+log+"\necho 1.2.3 >"+ver+"\n"), 0o755)
	return bin, log
}

func TestRzselfFindAndRequest(t *testing.T) {
	vol := t.TempDir()
	bin, log := fakeRT(t, "ghcr.io/rembrand20/rzsense:latest", vol, "rzsense.service", "")
	t.Setenv("PATH", bin)
	t.Setenv("RZSENSE_DATA", t.TempDir())
	t.Setenv("RZSENSE_TEST_ROOT", "1")

	tg := rzsFind()
	if tg == nil || tg.how != "quadlet" || tg.unit != "rzsense.service" || tg.tag != "latest" || tg.repo != "ghcr.io/rembrand20/rzsense" {
		t.Fatalf("container niet goed herkend: %+v", tg)
	}
	var launched []string
	rzsLaunch = func(a []string) { launched = a }

	// Zonder verzoek: alleen update.agent
	rzsenseSelfCheck()
	b, err := os.ReadFile(filepath.Join(vol, "update.agent"))
	if err != nil || !strings.Contains(string(b), `"how":"quadlet"`) || launched != nil {
		t.Fatalf("update.agent: %s %v, gestart: %v", b, err, launched)
	}

	// Een link als update.agent: de link wordt vervangen, het doel blijft ongemoeid
	target := filepath.Join(t.TempDir(), "geheim")
	os.WriteFile(target, []byte("ongemoeid"), 0o600)
	os.Remove(filepath.Join(vol, "update.agent"))
	os.Symlink(target, filepath.Join(vol, "update.agent"))
	rzsenseSelfCheck()
	if g, _ := os.ReadFile(target); string(g) != "ongemoeid" {
		t.Fatalf("door een link heen geschreven: %q", g)
	}
	if st, _ := os.Lstat(filepath.Join(vol, "update.agent")); st.Mode()&os.ModeSymlink != 0 {
		t.Fatal("de link staat er nog")
	}

	// Een verzoek als link: niet gelezen, niets gestart
	os.Symlink(target, filepath.Join(vol, "update.request"))
	rzsenseSelfCheck()
	if launched != nil {
		t.Fatalf("een link als verzoek gestart: %v", launched)
	}
	os.Remove(filepath.Join(vol, "update.request"))

	// Een echt verzoek: alleen het versienummer gaat mee naar de taak
	os.WriteFile(filepath.Join(vol, "update.request"), []byte(`{"backup":true,"version":"1.2.3","by":"x; rm -rf /"}`), 0o644)
	rzsenseSelfCheck()
	if len(launched) != 10 || launched[0] != "rzself-job" || launched[4] != "1.2.3" || launched[6] != "quadlet" {
		t.Fatalf("taak: %v", launched)
	}
	if _, err := os.Stat(filepath.Join(vol, "update.request")); err == nil {
		t.Fatal("verzoek niet weggehaald")
	}

	// De taak zelf: ophalen, tag, systemctl restart, en "ok" in update.status
	if rc := rzsenseSelfJob(launched[1:]); rc != 0 {
		st, _ := os.ReadFile(filepath.Join(vol, "update.status"))
		t.Fatalf("taak rc %d, status %s", rc, st)
	}
	calls, _ := os.ReadFile(log)
	for _, want := range []string{"pull ghcr.io/rembrand20/rzsense:1.2.3", "tag ghcr.io/rembrand20/rzsense:1.2.3 ghcr.io/rembrand20/rzsense:latest", "systemctl restart rzsense.service"} {
		if !strings.Contains(string(calls), want) {
			t.Fatalf("ontbreekt: %q in\n%s", want, calls)
		}
	}
	st, _ := os.ReadFile(filepath.Join(vol, "update.status"))
	if !strings.Contains(string(st), `"state":"ok"`) || !strings.Contains(string(st), `"from":"1.0.0"`) {
		t.Fatalf("status: %s", st)
	}
}

func TestRzselfRefuses(t *testing.T) {
	vol := t.TempDir()
	// Een andere image: niets
	bin, _ := fakeRT(t, "docker.io/evil/image:latest", vol, "rzsense.service", "")
	t.Setenv("PATH", bin)
	if rzsFind() != nil {
		t.Fatal("een andere image werd herkend")
	}
	// De taak weigert alles wat niet klopt (ook als iemand hem met de hand start)
	for _, a := range [][]string{
		{"podman", "ghcr.io/rembrand20/rzsense", "latest", "1.2.3; reboot", vol, "quadlet", "rzsense.service", "", "1"},
		{"podman", "docker.io/evil/image", "latest", "1.2.3", vol, "quadlet", "rzsense.service", "", "1"},
		{"sh", "ghcr.io/rembrand20/rzsense", "latest", "1.2.3", vol, "quadlet", "rzsense.service", "", "1"},
		{"podman", "ghcr.io/rembrand20/rzsense", "latest", "1.2.3", vol, "quadlet", "x.service; reboot", "", "1"},
		{"podman", "ghcr.io/rembrand20/rzsense", "latest", "1.2.3", "relatief", "quadlet", "rzsense.service", "", "1"},
	} {
		if rc := rzsenseSelfJob(a); rc != 2 {
			t.Fatalf("niet geweigerd: %v (rc %d)", a, rc)
		}
	}
	// Zonder quadlet of compose: een duidelijke fout, niets gestart
	vol2 := t.TempDir()
	bin2, _ := fakeRT(t, "ghcr.io/rembrand20/rzsense:latest", vol2, "", "")
	t.Setenv("PATH", bin2)
	t.Setenv("RZSENSE_DATA", t.TempDir())
	t.Setenv("RZSENSE_TEST_ROOT", "1")
	var launched []string
	rzsLaunch = func(a []string) { launched = a }
	os.WriteFile(filepath.Join(vol2, "update.request"), []byte(`{"version":"1.2.3"}`), 0o644)
	rzsenseSelfCheck()
	st, _ := os.ReadFile(filepath.Join(vol2, "update.status"))
	if launched != nil || !strings.Contains(string(st), "quadlet of compose") {
		t.Fatalf("zonder quadlet: gestart %v, status %s", launched, st)
	}
}
