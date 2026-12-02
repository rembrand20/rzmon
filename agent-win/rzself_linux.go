package main

// 0.44.0: RzSense in een container bijwerken, met dezelfde regels als de bash-agent (agent/src/81-rzsense-bijwerken.sh).
// Draait RzSense op deze server als container (podman of docker), dan is de agent de hulpdienst: RzSense zet in zijn
// datavolume update.request neer (met een versienummer), de agent haalt de image van die versie op en start de container
// opnieuw (quadlet of compose). Zo werkt ook een reserve-RzSense in een container zich vanzelf bij.
// Veilig: alleen de image van RzSense en alleen een versienummer uit het verzoek; geen vrije commando's. In het volume
// (dat de container kan beschrijven) nooit door een link heen schrijven: een nieuw tijdelijk bestand, dan hernoemen.
// Uit: RZSENSE_SELFUPDATE=0 in de instellingen van de agent.

import (
	"context"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"time"
)

var (
	rzsImgRe  = regexp.MustCompile(`^ghcr\.io/rembrand20/rzsense(:[A-Za-z0-9._-]{1,64})?$`)
	rzsVerRe  = regexp.MustCompile(`"version"\s*:\s*"(\d{1,4}\.\d{1,4}\.\d{1,4})"`)
	rzsUnitRe = regexp.MustCompile(`^[A-Za-z0-9@._-]{1,80}\.service$`)
	rzsVerOK  = regexp.MustCompile(`^\d{1,4}\.\d{1,4}\.\d{1,4}$`)
)

const rzsFormat = `{{.Config.Image}}|{{range .Mounts}}{{if eq .Destination "/var/lib/rzmon"}}{{.Source}}{{end}}{{end}}|{{index .Config.Labels "PODMAN_SYSTEMD_UNIT"}}|{{index .Config.Labels "com.docker.compose.project.working_dir"}}`

// rzsTarget: de RzSense-container op deze server
type rzsTarget struct {
	rt, repo, tag, src, how, unit, wdir, img string
}

// rzsFind: de RzSense-container zoeken (podman, dan docker). nil = geen (of niet de image van RzSense).
func rzsFind() *rzsTarget {
	for _, rt := range []string{"podman", "docker"} {
		if !haveCmd(rt) {
			continue
		}
		ctx, cancel := context.WithTimeout(context.Background(), 8*time.Second)
		out, err := exec.CommandContext(ctx, rt, "inspect", "rzsense", "--format", rzsFormat).Output()
		cancel()
		if err != nil {
			continue
		}
		p := strings.SplitN(strings.TrimSpace(string(out)), "|", 4)
		for len(p) < 4 {
			p = append(p, "")
		}
		if !rzsImgRe.MatchString(p[0]) {
			return nil
		}
		t := &rzsTarget{rt: rt, img: p[0], repo: strings.SplitN(p[0], ":", 2)[0], tag: "latest", src: p[1], how: "none"}
		if i := strings.LastIndex(p[0], ":"); i > 0 {
			t.tag = p[0][i+1:]
		}
		if st, err := os.Lstat(t.src); !filepath.IsAbs(t.src) || err != nil || !st.IsDir() {
			return nil
		}
		if rzsUnitRe.MatchString(p[2]) {
			t.how, t.unit = "quadlet", p[2]
		} else if st, err := os.Stat(p[3]); filepath.IsAbs(p[3]) && err == nil && st.IsDir() {
			t.how, t.wdir = "compose", p[3]
		}
		return t
	}
	return nil
}

// rzsPut: veilig in het volume schrijven: een nieuw bestand (nooit een bestaande link volgen), dan hernoemen
func rzsPut(dir, name, content string) error {
	f, err := os.CreateTemp(dir, ".rzagent.")
	if err != nil {
		return err
	}
	tmp := f.Name()
	if _, err = f.WriteString(content + "\n"); err == nil {
		err = f.Chmod(0o644)
	}
	if cerr := f.Close(); err == nil {
		err = cerr
	}
	if err == nil {
		err = os.Rename(tmp, filepath.Join(dir, name))
	}
	if err != nil {
		os.Remove(tmp)
	}
	return err
}

func rzsStatus(dir, state, step, msg string, pct int, from, to string, started int64) {
	_ = rzsPut(dir, "update.status", fmt.Sprintf(`{"state":%q,"step":%q,"message":%q,"pct":%d,"detail":"","from":%q,"to":%q,"started":%d,"at":%d,"hb":10}`,
		state, step, msg, pct, from, to, started, time.Now().Unix()))
}

// rzsenseSelf: elke ronde. Binnen de afscherming van de dienst (volumes alleen-lezen) gebeurt het buiten die afscherming.
func rzsenseSelf() {
	if !isRoot() || selfUpdateOff() {
		return
	}
	if sandboxed() {
		_, _ = outsideSelf(30*time.Second, "rzself")
		return
	}
	rzsenseSelfCheck()
}

func selfUpdateOff() bool {
	conf, _ := readShellConf(bashConfPath())
	if v, ok := conf["RZSENSE_SELFUPDATE"]; ok && v == "0" {
		return true
	}
	own, _ := readShellConf(ownConfPath())
	return own["RZSENSE_SELFUPDATE"] == "0"
}

// rzsenseSelfCheck: update.agent neerzetten, en een verzoek oppakken (de taak zelf draait los, via systemd-run)
func rzsenseSelfCheck() {
	t := rzsFind()
	if t == nil {
		return
	}
	_ = rzsPut(t.src, "update.agent", fmt.Sprintf(`{"agent":"go %s","how":%q,"rt":%q,"image":%q,"at":%d}`, Version, t.how, t.rt, t.img, time.Now().Unix()))
	req := filepath.Join(t.src, "update.request")
	st, err := os.Lstat(req)
	if err != nil || !st.Mode().IsRegular() {
		return
	}
	b := make([]byte, 2000)
	f, err := os.Open(req)
	n := 0
	if err == nil {
		n, _ = f.Read(b)
		f.Close()
	}
	os.Remove(req)
	ver := ""
	if m := rzsVerRe.FindSubmatch(b[:n]); m != nil {
		ver = string(m[1])
	}
	now := time.Now().Unix()
	switch {
	case ver == "":
		rzsStatus(t.src, "error", "check", "Geen versienummer in het verzoek", 0, "", "", now)
		return
	case t.how == "none":
		rzsStatus(t.src, "error", "check", fmt.Sprintf("De container draait niet via quadlet of compose: werk hem met de hand bij (%s pull %s:%s)", t.rt, t.repo, ver), 0, "", ver, now)
		return
	}
	lock := filepath.Join(dataDir(), "rzself.lock")
	if st, err := os.Stat(lock); err == nil && time.Since(st.ModTime()) < 30*time.Minute {
		return // er loopt al een update
	}
	_ = os.WriteFile(lock, nil, 0o600)
	rzsStatus(t.src, "running", "check", "De agent werkt RzSense bij naar "+ver, 5, "", ver, now)
	rzsLaunch([]string{"rzself-job", t.rt, t.repo, t.tag, ver, t.src, t.how, t.unit, t.wdir, strconv.FormatInt(now, 10)})
}

// rzsLaunch: de taak los starten (systemd-run, anders een eigen proces); in de tests vervangen
var rzsLaunch = func(args []string) {
	self, err := os.Executable()
	if err != nil {
		return
	}
	if haveCmd("systemd-run") {
		_, _ = run(20*time.Second, "systemd-run", append([]string{"--quiet", "--collect", fmt.Sprintf("--unit=rzsense-rzself-%d", time.Now().Unix()), "--setenv=RZSENSE_DATA=" + dataDir(), self}, args...)...)
		return
	}
	_ = exec.Command(self, args...).Start()
}

// rzsenseSelfJob: de update zelf (los van de ronde): image ophalen, tag zetten, opnieuw starten, wachten op de versie
func rzsenseSelfJob(a []string) int {
	if len(a) != 9 {
		return 2
	}
	rt, repo, tag, ver, src, how, unit, wdir := a[0], a[1], a[2], a[3], a[4], a[5], a[6], a[7]
	started, _ := strconv.ParseInt(a[8], 10, 64)
	// Dezelfde controles als bij het oppakken: deze taak kan ook met de hand gestart worden
	if (rt != "podman" && rt != "docker") || !rzsImgRe.MatchString(repo+":"+tag) || !rzsVerOK.MatchString(ver) || !filepath.IsAbs(src) ||
		(how == "quadlet" && !rzsUnitRe.MatchString(unit)) || (how == "compose" && !filepath.IsAbs(wdir)) || (how != "quadlet" && how != "compose") {
		return 2
	}
	lock := filepath.Join(dataDir(), "rzself.lock")
	defer os.Remove(lock)
	logPath := filepath.Join(dataDir(), "rzself.log")
	lf, _ := os.Create(logPath)
	if lf != nil {
		defer lf.Close()
	}
	cmd := func(timeout time.Duration, dir, name string, args ...string) error {
		ctx, cancel := context.WithTimeout(context.Background(), timeout)
		defer cancel()
		c := exec.CommandContext(ctx, name, args...)
		c.Dir = dir
		if lf != nil {
			c.Stdout, c.Stderr = lf, lf
		}
		return c.Run()
	}
	version := func() string {
		ctx, cancel := context.WithTimeout(context.Background(), 10*time.Second)
		defer cancel()
		out, _ := exec.CommandContext(ctx, rt, "exec", "rzsense", "cat", "/opt/rzsense/VERSION").Output()
		return strings.TrimSpace(string(out))
	}
	from := version()
	stop := make(chan struct{})
	go func() { // teken van leven
		tk := time.NewTicker(10 * time.Second)
		defer tk.Stop()
		for {
			select {
			case <-stop:
				return
			case <-tk.C:
				now := time.Now()
				_ = os.Chtimes(filepath.Join(src, "update.status"), now, now)
			}
		}
	}()
	defer close(stop)
	st := func(state, step, msg string, pct int) { rzsStatus(src, state, step, msg, pct, from, ver, started) }
	st("running", "download", "Image "+ver+" ophalen", 20)
	if err := cmd(15*time.Minute, "/", rt, "pull", repo+":"+ver); err != nil {
		st("error", "download", "Ophalen van "+repo+":"+ver+" mislukt; er is niets veranderd", 20)
		return 1
	}
	st("running", "install", "Container opnieuw starten met "+ver, 70)
	if tag != ver {
		if err := cmd(time.Minute, "/", rt, "tag", repo+":"+ver, repo+":"+tag); err != nil {
			st("error", "install", "De nieuwe image kon geen tag "+tag+" krijgen; er is niets veranderd", 70)
			return 1
		}
	}
	switch {
	case how == "quadlet":
		_ = cmd(5*time.Minute, "/", "systemctl", "restart", unit)
	case rt == "podman":
		if cmd(10*time.Minute, wdir, "podman", "compose", "up", "-d", "rzsense") != nil {
			_ = cmd(10*time.Minute, wdir, "podman-compose", "up", "-d", "rzsense")
		}
	default:
		if cmd(10*time.Minute, wdir, "docker", "compose", "up", "-d", "rzsense") != nil {
			_ = cmd(10*time.Minute, wdir, "docker-compose", "up", "-d", "rzsense")
		}
	}
	for i := 0; i < 60; i++ {
		time.Sleep(5 * time.Second)
		if version() == ver {
			st("ok", "klaar", "Bijgewerkt naar "+ver+" (door de agent)", 100)
			return 0
		}
	}
	st("error", "install", "De container draait na 5 minuten nog niet met "+ver+" (zie "+logPath+" op de server)", 90)
	return 1
}
