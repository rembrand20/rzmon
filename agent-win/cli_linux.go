//go:build linux

package main

// Het commando "rzsense" op Linux (0.8.0). Eén commando voor wat je op een server wilt weten of doen:
//
//	rzsense status     hoe de agent ervoor staat
//	rzsense test       kan deze server RzSense bereiken, en vertrouwt RzSense hem?
//	rzsense doctor     alles nalopen en zeggen wat er mis is en hoe je het oplost
//	rzsense collect    laten zien wat de Go-agent meet (zonder te versturen)
//	rzsense shadow     één proefronde: meten en naar RzSense sturen om te vergelijken met de bash-agent
//	rzsense version
//
// In deze versie is de Go-agent een proef naast de bash-agent: hij leest diens instellingen en sleutel, verandert niets
// en neemt niets over. De bash-agent blijft het werk doen.

import (
	"encoding/json"
	"fmt"
	"io"
	"net"
	"net/url"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"time"
)

// cliLinux: op Linux handelt dit alle opdrachten af (geeft altijd true)
func cliLinux(args []string) bool {
	if isHbCall(args) { // 0.55.0: gestart als rzmon-hb (scripts en cronjobs, ook zonder root)
		os.Exit(cmdHb(args[1:]))
	}
	if os.Getenv("RZSENSE_DATA") == "" {
		os.Setenv("RZSENSE_DATA", "/var/lib/rzsense")
	}
	_ = os.MkdirAll(dataDir(), 0o700)
	cmd := ""
	if len(args) > 1 {
		cmd = args[1]
	}
	rest := []string{}
	if len(args) > 2 {
		rest = args[2:]
	}
	has := func(flag string) bool {
		for _, a := range rest {
			if a == flag {
				return true
			}
		}
		return false
	}
	switch cmd {
	case "version", "--version", "-v":
		fmt.Println("rzsense " + Version)
	case "hb": // 0.55.0: rzsense hb NAAM [ok|start|fail] [bericht] [--value GETAL], hetzelfde als rzmon-hb
		os.Exit(cmdHb(rest))
	case "collect":
		b, _ := json.MarshalIndent(coreCollect(2*time.Second), "", "  ")
		fmt.Println(string(b))
	case "status":
		os.Exit(cmdStatus())
	case "test": // 0.41.0: alles op een rij (verbinding, hash en handtekening, testlijst, rechten, systemd); --quick: alleen herkennen
		if has("--quick") {
			os.Exit(cmdTest())
		}
		os.Exit(cmdTestFull(has("--json")))
	case "connect": // 0.41.0: de verbinding live testen, per adres
		os.Exit(cmdConnect(has("--json")))
	case "doctor":
		os.Exit(cmdDoctor(has("--json")))
	case "watch": // 0.30.0: de dienst voor Realtime en de endpoint-sensoren (door de agent zelf gestart)
		os.Exit(cmdWatch())
	case "run": // een ronde nu (de watcher start die bij een gebeurtenis); alleen als de Go-agent het werk doet
		if !modeActive() {
			os.Exit(0)
		}
		os.Exit(cmdRun(has("--quiet")))
	case "poll-test": // voor de tests: één keer snel vragen bij RzSense (go, why of de fout)
		c, err := loadBashConfig()
		if err != nil {
			fmt.Println("fout", err)
			os.Exit(1)
		}
		goNow, why, err := pollOnce(c, "linux")
		if err != nil {
			fmt.Println("fout", err)
			os.Exit(1)
		}
		fmt.Println(goNow, why)
	case "caps": // 0.40.0: wat deze versie kan (voor install-rzsense.sh); 0.43.0: zelfstandig koppelen
		fmt.Println("daemon notify worker poll queue pair standalone setup") // 0.48.0: setup
	case "rzself": // 0.44.0: RzSense in een container bijwerken (door de agent zelf gestart, buiten de afscherming)
		if !isRoot() {
			os.Exit(1)
		}
		rzsenseSelfCheck()
		os.Exit(0)
	case "rzself-job": // 0.44.0: de update van de RzSense-container zelf (door de agent gestart, los van de ronde)
		if !isRoot() {
			os.Exit(1)
		}
		os.Exit(rzsenseSelfJob(rest))
	case "cleanup-bash": // 0.43.0: de bash-agent opruimen (op verzoek van RzSense of met de hand, als root)
		os.Exit(cmdCleanupBash())
	case "pair": // 0.43.0: deze server zelfstandig koppelen (nieuwe server, zonder bash-agent)
		os.Exit(cmdPair(os.Args[2:]))
	case "daemon": // 0.39.0: de dienst rzsense.service: elke minuut een ronde (--probe: kan deze versie dat?)
		if has("--probe") {
			os.Exit(0)
		}
		os.Exit(cmdDaemon())
	case "shadow":
		// 0.39.0: niet twee rondes tegelijk (timer en daemon bij het overstappen, of een ronde met de hand)
		release, ok := roundLock()
		if !ok {
			os.Exit(0)
		}
		defer release()
		// 0.13.0: dezelfde timer voor beide: doet de Go-agent het werk, dan is dit de echte ronde
		if modeActive() {
			os.Exit(cmdRun(has("--quiet")))
		}
		os.Exit(cmdShadow(has("--quiet")))
	case "auth-parse": // voor de tests: regels op stdin → wat er naar RzSense zou gaan (zoals rzmon-agent.sh --auth-parse)
		in, _ := io.ReadAll(os.Stdin)
		b, _ := json.Marshal(map[string]any{"auth": authParse(string(in))})
		fmt.Println(string(b))
	case "cmd-run": // gestart door de agent zelf: één commando-check op de achtergrond meten
		if len(os.Args) < 3 || !reDigits.MatchString(os.Args[2]) {
			os.Exit(2)
		}
		os.Exit(cmdRunOne(os.Args[2]))
	case "log-test": // voor de tests: log-allowed <pad…> | check | scan | browse | ship
		conf, _ := agentConf()
		if conf == nil {
			conf = map[string]string{}
		}
		tests := readText(filepath.Join(bashCachePath(), "tests.cache"))
		var v any
		switch {
		case len(os.Args) < 3:
			os.Exit(2)
		case os.Args[2] == "allowed":
			rules := loadLogRules(conf, tests)
			for _, p := range os.Args[3:] {
				fmt.Printf("%d %d %d\t%s\n", map[bool]int{true: 1}[rules.allowed(p)], map[bool]int{true: 1}[logSecret(p)], map[bool]int{true: 1}[logLike(p)], p)
			}
			return true
		case os.Args[2] == "check":
			v = collectLogChecksLinux()
		case os.Args[2] == "scan":
			v = logScanLinux(true)
		case os.Args[2] == "browse":
			v = logBrowseLinux()
		case os.Args[2] == "ship":
			if c, err := loadBashConfig(); err == nil {
				shipLogsLinux(c)
			}
			return true
		}
		b, _ := json.Marshal(v)
		fmt.Println(string(b))
	case "heal-test": // voor de tests: run | report | sent | cmd <id> <naam>
		switch {
		case len(os.Args) < 3:
			os.Exit(2)
		case os.Args[2] == "run":
			runHealLinux()
		case os.Args[2] == "sent":
			healSent(true)
		case os.Args[2] == "cmd" && len(os.Args) >= 5:
			runHealCommands([][]any{{float64(atoiDef(os.Args[3], -1)), os.Args[4]}})
		default:
			res, cmds := healReport()
			b, _ := json.Marshal(map[string]any{"heal": res, "heal_cmds": cmds})
			fmt.Println(string(b))
		}
	case "wd-test": // voor de tests: de waakhond na een ronde: ok [cron_age] | fail [reden]
		if len(os.Args) < 3 {
			os.Exit(2)
		}
		if os.Args[2] == "ok" {
			var age *int
			if len(os.Args) > 3 {
				a := atoiDef(os.Args[3], 0)
				age = &a
			}
			watchdogStep(true, "", age, nil, false)
		} else {
			why := ""
			if len(os.Args) > 3 {
				why = os.Args[3]
			}
			watchdogStep(false, why, nil, nil, false)
		}
	case "db-test": // voor de tests: sql (de query's) of check (de databasechecks uit de testlijst)
		if len(os.Args) > 2 && os.Args[2] == "sql" {
			fmt.Printf("%s\x00%s\x00%s\x00", dbMySQL, dbMySize, dbPgSQL)
			return true
		}
		b, _ := json.Marshal(collectDbLinux())
		fmt.Println(string(b))
	case "extra-test": // voor de tests: certs | selftest | exprobe | diag
		var v any
		switch {
		case len(os.Args) < 3:
			os.Exit(2)
		case os.Args[2] == "wifi" && len(os.Args) > 3: // iw-uitvoer op stdin
			in, _ := io.ReadAll(os.Stdin)
			v = parseWifi(os.Args[3], string(in))
		case os.Args[2] == "certs":
			v = collectCertFoundLinux()
		case os.Args[2] == "selftest":
			if c, err := loadBashConfig(); err == nil {
				v = collectSelftestLinux(c)
			}
		case os.Args[2] == "exprobe":
			v = collectExprobeLinux()
		case os.Args[2] == "diag":
			v = collectDiagLinux()
		}
		b, _ := json.Marshal(v)
		fmt.Println(string(b))
	case "ids-obs": // voor de tests: wat de Go-agent voor het IDS waarneemt
		b, _ := json.Marshal(map[string]any{"files": idsFileHashes(""), "users": idsUsers(readText("/etc/passwd")), "groups": idsGroups(readText("/etc/group")),
			"modules": idsModules(readText("/proc/modules")), "procs": idsSuspectProcs()})
		fmt.Println(string(b))
	case "ids-obs2": // voor de tests: de rest van het waarnemen (webshells, verbindingen, hardening, pakketten, bestanden bewaken)
		obs := map[string]any{}
		idsObserveMore(obs, readText(filepath.Join(bashCachePath(), "tests.cache")))
		obs["hard"] = idsHardening()
		if c := fimParse(readText(filepath.Join(bashCachePath(), "tests.cache"))); c != nil {
			old, _ := fimStateRead(os.Getenv("RZSENSE_TEST_FIMOLD"))
			obs["fim_state"] = fimStateText(fimHash(fimList(c), old))
		}
		if len(os.Args) >= 4 && os.Args[2] == "suid" {
			obs["suid"] = idsSuidScan(os.Args[3])
		}
		b, _ := json.Marshal(obs)
		fmt.Println(string(b))
	case "ids-pkgdiff": // voor de tests: de uitvoer van rpm -Va of debsums -c (op stdin) lezen
		in, _ := io.ReadAll(os.Stdin)
		b, _ := json.Marshal(idsPkgDiffFrom(string(in), len(os.Args) >= 3 && os.Args[2] == "rpm"))
		fmt.Println(string(b))
	case "ids-act": // voor de tests: het ingrijpende deel van het IDS (met namaak-nft, -usermod en -pkill)
		c, err := loadBashConfig()
		if err != nil || len(os.Args) < 3 {
			os.Exit(2)
		}
		tests := readText(filepath.Join(bashCachePath(), "tests.cache"))
		conf, _ := agentConf()
		var v any
		switch os.Args[2] {
		case "fw":
			r := fwApply(tests, c, conf)
			m := map[string]any{"fw": r.fw, "decoy": r.decoy}
			if r.decoyErr != "" {
				m["decoy_err"] = r.decoyErr
			}
			if len(os.Args) >= 4 && os.Args[3] == "sent" {
				decoySent(r)
			}
			v = m
		case "iso":
			m := map[string]any{}
			if iso := isoApply(tests, c); iso != nil {
				m["iso"] = iso
			}
			if l := userLocks(tests); len(l) > 0 {
				m["userlock"] = l
			}
			v = m
		case "kill":
			v = killWanted(tests)
		case "dry":
			m := map[string]any{}
			idsDryRun(m, c)
			v = m
		case "fim":
			fc := fimParse(tests)
			if fc == nil || len(os.Args) < 4 {
				os.Exit(2)
			}
			r := fimDelta(fc, os.Args[3])
			if len(os.Args) >= 5 && os.Args[4] == "commit" {
				r.commit()
			}
			v = r.json
		case "log":
			v = actReport()
		}
		b, _ := json.Marshal(v)
		fmt.Println(string(b))
	case "ransom-test": // voor de tests: het onderdeel "ransom" zoals het in het rapport komt ("obs" = zoals in de proef)
		var v any
		if len(os.Args) >= 3 && os.Args[2] == "obs" {
			v = ransomObserve()
		} else {
			v = collectRansomLinux()
		}
		b, _ := json.Marshal(v)
		fmt.Println(string(b))
	case "proxy-test": // de reverse proxy beschermen (ook zo gestart door de agent zelf, buiten de afscherming); "obs" = zoals in de proef
		var v any
		if len(os.Args) >= 3 && os.Args[2] == "obs" {
			v = proxyObserve()
		} else {
			v = collectProxyLinux()
		}
		b, _ := json.Marshal(v)
		fmt.Println(string(b))
	case "waf-test": // de WAF op de reverse proxy (ook zo gestart door de agent zelf, buiten de afscherming)
		b, _ := json.Marshal(collectWafLinux())
		fmt.Println(string(b))
	case "av-test": // uploads scannen met ClamAV (ook zo gestart door de agent zelf, buiten de afscherming)
		b, _ := json.Marshal(collectAvLinux())
		fmt.Println(string(b))
	case "nids-test": // Suricata op het proxynetwerk (ook zo gestart door de agent zelf, buiten de afscherming)
		b, _ := json.Marshal(collectNidsLinux())
		fmt.Println(string(b))
	case "sudo-test": // tijdelijk sudo (ook zo gestart door de agent zelf, buiten de afscherming van zijn dienst)
		b, _ := json.Marshal(collectSudoLinux())
		fmt.Println(string(b))
	case "apps-test": // voor de tests: Programma's en sporen zoeken zoals ze in het rapport komen
		apps, ioc := collectAppsLinux()
		b, _ := json.Marshal(map[string]any{"apps": apps, "ioc": ioc})
		fmt.Println(string(b))
	case "edr-parse": // voor de tests: de parsers van de endpoint-sensoren (zoals rzmon-agent.sh --edr-parse)
		if len(os.Args) < 3 {
			os.Exit(2)
		}
		os.Exit(edrParseCLI(os.Args[2]))
	case "ids-scan": // de trage controle op de achtergrond (door de agent zelf gestart)
		if len(os.Args) < 3 {
			os.Exit(2)
		}
		os.Exit(idsScanRun(os.Args[2]))
	case "ctr-check": // voor de tests: containers en heartbeats zoals ze in het rapport komen
		p, busy := collectContainersLinux(nil)
		b, _ := json.Marshal(map[string]any{"podman": p, "busy": busy, "hb": collectHeartbeatsLinux()})
		fmt.Println(string(b))
	case "cmd-check": // voor de tests: de commando-checks uit de testlijst meten, zoals in het rapport
		b, _ := json.Marshal(collectCmdLinux())
		fmt.Println(string(b))
	case "path-check": // voor de tests: één pad meten (doel, tussenliggende adressen of -)
		if len(os.Args) < 4 {
			os.Exit(2)
		}
		b, _ := json.Marshal(measurePath(os.Args[2], os.Args[3], isRoot(), ""))
		fmt.Println(string(b))
	case "software-check": // voor de tests: de softwarelijst zoals die naar RzSense gaat
		sw, _, ok := buildSoftware()
		b, _ := json.Marshal(sw)
		fmt.Println(string(b))
		if !ok {
			os.Exit(1)
		}
	case "patch-check": // voor de tests: wat er klaarstaat, zoals het in het rapport komt
		p, ok := availableUpdates(has("--cache"))
		b, _ := json.Marshal(p)
		fmt.Println(string(b))
		if !ok {
			os.Exit(1)
		}
	case "pkg-upgrade": // gestart door de agent zelf (in een eigen systemd-eenheid) als RzSense om updates vraagt
		os.Exit(cmdPkgUpgrade(os.Args[2:]))
	case "back":
		os.Exit(cmdBack())
	case "update": // 0.37.0: met de hand bijwerken (het automatische bijwerken blijft de gewone weg)
		os.Exit(cmdUpdate(has("--check")))
	case "unit-refresh": // door de agent zelf gestart (buiten de afscherming): de dienst goed zetten (podman, daemon)
		os.Exit(cmdUnitRefresh())
	case "setup": // 0.48.0: naast de bash-agent inrichten (proefdienst, bewakertje, daemon); de bash-agent start dit zelf
		os.Exit(cmdSetup())
	default:
		fmt.Println(`rzsense ` + Version + ` – de agent van RzSense (proef naast de bash-agent)

  rzsense status     hoe de agent ervoor staat
  rzsense test       alles op een rij: verbinding, hash en handtekening, testlijst, rechten, systemd (--quick: kort)
  rzsense connect    de verbinding live per adres: DNS, TCP, TLS, certificaat, vingerafdruk, versleuteling, klok
  rzsense doctor     alles nalopen: wat is er mis en hoe los je het op
  rzsense collect    laten zien wat de Go-agent meet (zonder te versturen)
  rzsense shadow     één ronde: een proefronde, of het echte rapport als de Go-agent het werk doet
  rzsense daemon     de dienst (rzsense.service): elke minuut een ronde
  rzsense setup      naast de bash-agent inrichten: proefdienst, bewakertje en daemon (doet de bash-agent zelf)
  rzsense pair       zelfstandig koppelen: --url https://rzsense.voorbeeld --code KOPPELCODE [--pin sha256//…]
  rzsense cleanup-bash  de bash-agent opruimen (na het overnemen): reservekopie, instellingen en sleutel overnemen, weghalen
  rzsense unit-refresh  de dienst goed zetten: van de timer naar de daemon, en de afscherming voor podman
  rzsense back       terug naar de bash-agent (als de Go-agent het werk had overgenomen)
  rzsense update     nu bijwerken naar de nieuwste versie uit RzSense (--check: alleen kijken)
                     (bijwerken gaat ook vanzelf; dit is voor als je niet wilt wachten)
  rzsense version

Als proef leest de Go-agent alleen mee. Het werk overnemen doet hij alleen als je dat in RzSense vraagt.`)
		if cmd != "" && cmd != "help" && cmd != "--help" && cmd != "-h" {
			os.Exit(2)
		}
	}
	return true
}

// ---------------------------------------------------------------- doctor

type finding struct {
	Key    string `json:"k"`
	State  string `json:"st"` // ok, warn, bad
	Title  string `json:"t"`
	Detail string `json:"d"`
	Fix    string `json:"fix,omitempty"`
}

func bashAgentVersion() string {
	for _, p := range []string{"/usr/local/bin/rzmon-agent.sh"} {
		out, err := exec.Command(p, "--version").Output()
		if err == nil {
			f := strings.Fields(strings.TrimSpace(string(out)))
			if len(f) > 0 {
				return f[len(f)-1]
			}
		}
	}
	return ""
}

func systemctlActive(unit string) (active, known bool) {
	if _, err := exec.LookPath("systemctl"); err != nil {
		return false, false
	}
	out, _ := exec.Command("systemctl", "is-active", unit).Output()
	return strings.TrimSpace(string(out)) == "active", true
}

// explain: een foutmelding van de verbinding in gewone taal, met wat je eraan doet
func explain(err error) (detail, fix string) {
	s := err.Error()
	switch {
	case err == errPin || strings.Contains(s, "vingerafdruk"):
		return "het certificaat van RzSense is anders dan het certificaat dat deze server kent",
			"Is het certificaat van RzSense vernieuwd? Koppel de agent opnieuw met een koppelcode (RzSense → Agent Manager → 🔗 Koppelcode)."
	case strings.Contains(s, "certificate") || strings.Contains(s, "x509"):
		return "het certificaat van RzSense wordt niet vertrouwd: " + s,
			"Gebruikt RzSense een eigen certificaat? Koppel de agent opnieuw met een koppelcode; dan zet de agent de vingerafdruk vast."
	case strings.Contains(s, "HTTP 403"):
		return "RzSense weigert deze server: " + s,
			"Kijk in RzSense bij Meldingen (⚠️ Niet-geautoriseerd) voor de reden. Meestal helpt opnieuw koppelen met een koppelcode."
	case strings.Contains(s, "HTTP 404"):
		return "op dit adres antwoordt geen RzSense (404)",
			"Klopt MONITOR_URL in " + bashConfPath() + "? Staat RzSense op 'onzichtbaar van buiten', dan moet deze server bekend zijn."
	case strings.Contains(s, "no such host"):
		return "de naam van RzSense is niet te vinden (DNS)", "Controleer de DNS van deze server, of gebruik een IP-adres in MONITOR_URL."
	case strings.Contains(s, "connection refused"):
		return "RzSense weigert de verbinding (er luistert niets op die poort)", "Draait RzSense, en klopt de poort in MONITOR_URL?"
	case strings.Contains(s, "timeout") || strings.Contains(s, "deadline"):
		return "geen antwoord van RzSense binnen de tijd", "Houdt een firewall het verkeer tegen? Probeer: curl -I <adres van RzSense>"
	}
	return s, ""
}

func diagnose() []finding {
	var out []finding
	add := func(k, st, t, d, fix string) { out = append(out, finding{k, st, t, d, fix}) }
	if os.Geteuid() != 0 {
		add("root", "warn", "Rechten", "niet gestart als root: de sleutel van de agent is dan niet te lezen", "Start met sudo: sudo rzsense doctor")
	}
	c, err := loadBashConfig()
	if err != nil {
		add("conf", "bad", "Instellingen", err.Error(), "Is de agent geïnstalleerd? Het installatiecommando staat in RzSense → Agent Manager.")
		return out
	}
	add("conf", "ok", "Instellingen", bashConfPath(), "")
	u, perr := url.Parse(c.URL)
	switch {
	case c.URL == "" || perr != nil || u.Host == "":
		add("url", "bad", "Adres van RzSense", "MONITOR_URL ontbreekt of klopt niet", "Zet MONITOR_URL in "+bashConfPath()+", bijvoorbeeld https://rzsense.voorbeeld")
		return out
	case u.Scheme != "https":
		add("url", "warn", "Adres van RzSense", c.URL+" (via http: de verbinding is alleen versleuteld door de sleutel van de agent)", "Gebruik een https-adres als RzSense dat heeft.")
	default:
		add("url", "ok", "Adres van RzSense", c.URL, "")
	}
	if c.Key == "" {
		add("key", "bad", "Eigen sleutel", "deze server heeft geen eigen sleutel (agent.key)", "Koppel de agent met een koppelcode: RzSense → Agent Manager → 🔗 Koppelcode.")
	} else {
		add("key", "ok", "Eigen sleutel", "aanwezig (kenmerk "+keyID(c.Key)+")", "")
	}
	host := u.Hostname()
	port := u.Port()
	if port == "" {
		port = map[bool]string{true: "443", false: "80"}[u.Scheme == "https"]
	}
	if net.ParseIP(host) == nil {
		if addrs, err := net.LookupHost(host); err != nil || len(addrs) == 0 {
			add("dns", "bad", "Naam opzoeken (DNS)", host+" is niet te vinden", "Controleer de DNS van deze server (cat /etc/resolv.conf), of gebruik een IP-adres in MONITOR_URL.")
			return out
		} else {
			add("dns", "ok", "Naam opzoeken (DNS)", host+" → "+addrs[0], "")
		}
	}
	t0 := time.Now()
	conn, err := net.DialTimeout("tcp", net.JoinHostPort(host, port), 6*time.Second)
	if err != nil {
		d, fix := explain(err)
		add("reach", "bad", "Verbinding", d, fix)
		return out
	}
	conn.Close()
	add("reach", "ok", "Verbinding", fmt.Sprintf("%s:%s bereikbaar in %d ms", host, port, time.Since(t0).Milliseconds()), "")
	if c.Key != "" {
		if name, ip, err := checkAgent(c); err != nil {
			d, fix := explain(err)
			add("trust", "bad", "RzSense herkent deze server", d, fix)
		} else {
			add("trust", "ok", "RzSense herkent deze server", fmt.Sprintf("als %q, vanaf %s; het antwoord is versleuteld met de eigen sleutel", name, ip), "")
		}
	}
	if v := bashAgentVersion(); v != "" {
		add("bash", "ok", "Bash-agent", "versie "+v, "")
	} else {
		add("bash", "warn", "Bash-agent", "/usr/local/bin/rzmon-agent.sh niet gevonden of niet te starten", "Installeer de agent opnieuw met het commando uit RzSense → Agent Manager.")
	}
	if active, known := systemctlActive("rzmon-agent.timer"); known {
		if active {
			add("timer", "ok", "Planning van de bash-agent", "rzmon-agent.timer loopt", "")
		} else if _, err := os.Stat("/etc/cron.d/rzmon-agent"); err == nil {
			add("timer", "ok", "Planning van de bash-agent", "via cron (/etc/cron.d/rzmon-agent)", "")
		} else {
			add("timer", "bad", "Planning van de bash-agent", "rzmon-agent.timer loopt niet", "Start hem: sudo systemctl enable --now rzmon-agent.timer")
		}
	}
	return out
}

func cmdDoctor(asJSON bool) int {
	f := diagnose()
	if asJSON {
		b, _ := json.MarshalIndent(f, "", "  ")
		fmt.Println(string(b))
	}
	bad := 0
	for _, x := range f {
		mark := map[string]string{"ok": "✔", "warn": "!", "bad": "✘"}[x.State]
		if !asJSON {
			fmt.Printf("%s %s: %s\n", mark, x.Title, x.Detail)
			if x.Fix != "" {
				fmt.Printf("    → %s\n", x.Fix)
			}
		}
		if x.State == "bad" {
			bad++
		}
	}
	if !asJSON {
		if bad == 0 {
			fmt.Println("\nAlles in orde.")
		} else {
			fmt.Printf("\n%d punt(en) om op te lossen; begin bij de eerste ✘.\n", bad)
		}
	}
	if bad > 0 {
		return 1
	}
	return 0
}

// cpuDisturbed: draait er nu een ronde van de bash-agent, of een trage controle van de Go-agent zelf (SUID, pakketcontrole,
// opnieuw hashen)?
func cpuDisturbed() bool {
	if out, _ := run(3*time.Second, "systemctl", "is-active", "rzmon-agent.service"); strings.TrimSpace(out) == "activating" {
		return true
	}
	ents, _ := os.ReadDir("/proc")
	for _, e := range ents {
		if !digitsRe.MatchString(e.Name()) || e.Name() == fmt.Sprint(os.Getpid()) {
			continue
		}
		cmd := strings.ReplaceAll(readText("/proc/"+e.Name()+"/cmdline"), "\x00", " ")
		// een ronde van de bash-agent (ook een die zijn watcher startte), niet de watcher zelf: die draait altijd
		if strings.Contains(cmd, "rzsense ids-scan") || (strings.Contains(cmd, "rzmon-agent") && !strings.Contains(cmd, "--watch")) {
			return true
		}
	}
	return false
}

// ---------------------------------------------------------------- status en test

func cmdStatus() int {
	if modeActive() {
		fmt.Printf("rzsense %s (Go-agent, doet het werk)\n", Version)
	} else {
		fmt.Printf("rzsense %s (Go-agent, proef naast de bash-agent)\n", Version)
	}
	if note := readState("takeover.last"); note != "" {
		fmt.Println("  Overnemen:   ", note)
	}
	if v := bashAgentVersion(); v != "" {
		fmt.Printf("  Bash-agent:   %s (%s)\n", v, map[bool]string{true: "staat uit, blijft geïnstalleerd", false: "doet het werk"}[modeActive()])
	} else {
		fmt.Println("  Bash-agent:   niet gevonden")
	}
	c, err := loadBashConfig()
	if err != nil {
		fmt.Println("  Instellingen:", err)
		return 1
	}
	fmt.Printf("  Instellingen: %s\n  Adres:        %s\n  Reserve:      %s\n  Vastgezet:    %v\n  Eigen sleutel: %v\n",
		bashConfPath(), dash(c.URL), dash(c.URLFallback), c.Pin != "", c.Key != "")
	// 0.9.0: ook zonder systemd (cron) goed melden; 0.39.0: de daemon
	work := "proefrondes naast de bash-agent"
	if modeActive() {
		work = "de Go-agent doet het werk"
	}
	if s, ok := schedText(); ok {
		fmt.Printf("  Draait:       %s – %s\n", s, work)
	} else {
		fmt.Println("  Draait:       niet (" + s + ")")
	}
	if d := readState("daemon.last"); d != "" {
		fmt.Println("  Laatste ronde:", d)
	}
	if k := readState("daemon.kind"); k != "" {
		fmt.Println("  Daemon:       ", k)
	}
	if p := readState("poll.last"); p != "" && modeActive() {
		fmt.Printf("  Snel vragen:   elke %s · %s\n", pollEvery(), p)
	}
	if n := queueLen(); n > 0 {
		fmt.Printf("  Wachtrij:      %d meting(en) die nog naar RzSense moeten\n", n)
	}
	printWorkers() // 0.41.0: workers en verbindingen (uit daemon.json)
	if last := readState("shadow.last"); last != "" {
		fmt.Println("  Laatste proefronde:", last)
	}
	if upd := readState("update.last"); upd != "" {
		fmt.Println("  Bijwerken:    ", upd)
	}
	if u := readState("unit.last"); u != "" {
		fmt.Println("  Dienst:       ", u)
	}
	return 0
}

func cmdTest() int {
	c, err := loadBashConfig()
	if err != nil {
		fmt.Fprintln(os.Stderr, "✘", err)
		return 1
	}
	if c.Key == "" {
		fmt.Fprintln(os.Stderr, "✘ Deze server heeft geen eigen sleutel. Koppel de agent met een koppelcode (RzSense → Agent Manager → 🔗 Koppelcode).")
		return 1
	}
	t0 := time.Now()
	name, ip, err := checkAgent(c)
	if err != nil {
		d, fix := explain(err)
		fmt.Fprintln(os.Stderr, "✘ "+d)
		if fix != "" {
			fmt.Fprintln(os.Stderr, "    → "+fix)
		}
		return 1
	}
	fmt.Printf("✔ RzSense (%s) herkent deze server als %q, vanaf %s, in %d ms. Het antwoord is versleuteld met de eigen sleutel (🔒).\n",
		c.URL, name, ip, time.Since(t0).Milliseconds())
	return 0
}

// ---------------------------------------------------------------- proefronde

type shadowReply struct {
	Takeover bool      `json:"takeover"` // 0.13.0: RzSense vraagt de Go-agent het werk over te nemen
	Update   *struct { // 0.12.0: RzSense heeft een nieuwere Go-agent voor deze processor
		Version string `json:"version"`
		SHA     string `json:"sha256"`
	} `json:"update"`
	OK    bool   `json:"ok"`
	Error string `json:"error"`
	Same  int    `json:"same"`
	N     int    `json:"n"`
	Diffs []struct {
		K    string `json:"k"`
		Bash string `json:"bash"`
		Go   string `json:"go"`
	} `json:"diffs"`
}

// cmdShadow: één proefronde. Meten, naar RzSense sturen (actie agent_shadow), en laten zien wat RzSense ervan vond.
// RzSense bewaart dit apart: het raakt de gegevens van de bash-agent niet.
func cmdShadow(quiet bool) int {
	unitRefreshAuto() // 0.37.0: een oudere dienst (ProtectSystem=strict) goed zetten als er podman is
	c, err := loadBashConfig()
	if err != nil || c.Key == "" || c.URL == "" {
		msg := "geen eigen sleutel of adres gevonden; draai: sudo rzsense doctor"
		if err != nil {
			msg = err.Error()
		}
		writeState("shadow.last", time.Now().Format("2006-01-02 15:04:05")+" ✘ "+msg)
		fmt.Fprintln(os.Stderr, "✘", msg)
		return 1
	}
	// 0.26.0: niet meten terwijl de bash-agent zijn ronde draait. Op een server met één kern meten de twee anders elkaars
	// werk mee (het CPU-gebruik leek dan 100%), en de CPU-meting van de bash-agent zelf hoort niet hoger te worden door de proef.
	// 0.27.0: hooguit 15 seconden op de klok. Op een trage server kostte het wachten zelf zoveel tijd dat systemd de proefronde
	// na 90 seconden afbrak, en dan kwam er niets meer aan.
	for wait := time.Now().Add(15 * time.Second); time.Now().Before(wait); time.Sleep(time.Second) {
		if out, _ := run(3*time.Second, "systemctl", "is-active", "rzmon-agent.service"); strings.TrimSpace(out) != "activating" {
			break
		}
	}
	t0 := time.Now()
	busyBefore := cpuDisturbed()
	core := coreCollect(2 * time.Second)
	// 0.36.3: was de bash-agent (of een eigen controle op de achtergrond) bezig tijdens de twee seconden van de CPU-meting,
	// dan zegt het verschil niets: op een server met één kern meet de Go-agent dan het werk van de ander mee
	if busyBefore || cpuDisturbed() {
		core["cpu_disturbed"] = 1
	}
	if p := collectPatchLinux(false); p != nil { // 0.15.0: vlak nadat de bash-agent keek, uit de cache van de pakketbeheerder
		core["patch"] = p
	}
	// 0.20.0: containers, eens per 10 minuten (alleen lezen), zodat RzSense ze naast die van de bash-agent kan leggen
	if last := int64(atoiDef(readState("ctr.cmp"), 0)); time.Now().Unix()-last >= 600 {
		writeState("ctr.cmp", fmt.Sprint(time.Now().Unix()))
		if p, busy := collectContainersLinux(nil); p != nil && busy == "" { // 0.36.5: antwoordde podman niet, dan niets vergelijken
			core["podman"] = p
		} else if busy != "" {
			writeState("ctr.cmp", fmt.Sprint(time.Now().Unix()-480)) // over 2 minuten opnieuw proberen
		}
	}
	if obs := collectIdsObsLinux(); obs != nil { // 0.27.0: IDS als proef: alleen waarnemen, nergens ingrijpen
		idsDryRun(obs, c) // 0.29.0: wat de Go-agent zou blokkeren of open laten (er wordt niets uitgevoerd)
		core["ids_obs"] = obs
	}
	if px := proxyObserve(); px != nil { // 0.34.0: welk beleid de Go-agent op de reverse proxy zou schrijven (hij schrijft hier niets)
		core["proxy_obs"] = px
	}
	if rs := ransomObserve(); rs != nil { // 0.31.0: welke mappen de Go-agent zou bewaken (hij plaatst hier geen lokaas)
		core["ransom_obs"] = rs
	}
	if hasLinePrefix(readText(filepath.Join(bashCachePath(), "tests.cache")), "0\tapps\t") && isRoot() { // 0.32.0: hoeveel programma's er nu draaien
		core["apps_obs"] = map[string]any{"n": len(appsRunning())}
	}
	// 0.30.0: staan de endpoint-sensoren aan, dan de stand van de sensoren op deze server (de Go-agent verandert hier niets)
	if conf, _ := agentConf(); edrWanted(readText(filepath.Join(bashCachePath(), "tests.cache")), conf) {
		core["edr_obs"] = edrInfo(conf, false)
	}
	if paths, _ := collectPathLinux(false); paths != nil { // 0.17.0: pad-checks (zonder iperf3)
		core["path"] = paths
	}
	if sw := softwareForShadow(); sw != nil { // 0.16.0: de softwarelijst, kort nadat hij opnieuw gemaakt is
		core["packages"] = sw
	}
	rep := map[string]any{"agent_version": Version, "os": "linux", "arch": goArch(), "bash_version": bashAgentVersion(), "core": core,
		"took_ms": time.Since(t0).Milliseconds(), "doctor": diagnoseBrief(), "update_last": readState("update.last"), "ready": takeoverReady(c)}
	plain, _ := json.Marshal(rep)
	body, code, err := sealedCall(c, "agent_shadow", plain, nil, 30*time.Second)
	var r shadowReply
	if err == nil && code == 200 {
		err = json.Unmarshal(body, &r)
	}
	stamp := time.Now().Format("2006-01-02 15:04:05")
	if err != nil || code != 200 || !r.OK {
		msg := fmt.Sprintf("HTTP %d: %s", code, shortErr(body))
		if err != nil {
			d, _ := explain(err)
			msg = d
		}
		writeState("shadow.last", stamp+" ✘ "+msg)
		fmt.Fprintln(os.Stderr, "✘ Proefronde niet aangekomen:", msg)
		return 1
	}
	line := fmt.Sprintf("%s ✔ %d van %d metingen gelijk aan de bash-agent", stamp, r.Same, r.N)
	writeState("shadow.last", line)
	if r.Update != nil {
		selfUpdateLinux(c, r.Update.Version, r.Update.SHA) // de volgende ronde draait de nieuwe versie
	} else if r.Takeover {
		if err := takeOver(c); err != nil {
			writeState("takeover.last", stamp+" overnemen niet gelukt: "+err.Error())
			fmt.Fprintln(os.Stderr, "✘ Overnemen niet gelukt:", err)
		} else if !quiet {
			fmt.Println("✔ Overgenomen: de Go-agent doet nu het werk; de bash-agent staat uit (niet weg).")
		}
	}
	if !quiet {
		fmt.Println(line)
		for _, d := range r.Diffs {
			fmt.Printf("    ≠ %s: bash %s · go %s\n", d.K, d.Bash, d.Go)
		}
		if r.N == 0 {
			fmt.Println("    (RzSense heeft nog geen recent rapport van de bash-agent om mee te vergelijken)")
		}
	}
	return 0
}

// diagnoseBrief: alleen wat niet in orde is, voor in RzSense (zonder de netwerktests: die zijn met dit verzoek al bewezen)
func diagnoseBrief() []finding {
	out := []finding{}
	if v := bashAgentVersion(); v == "" {
		out = append(out, finding{"bash", "warn", "Bash-agent", "niet gevonden of niet te starten", ""})
	}
	if active, known := systemctlActive("rzmon-agent.timer"); known && !active {
		if _, err := os.Stat("/etc/cron.d/rzmon-agent"); err != nil {
			out = append(out, finding{"timer", "bad", "Planning van de bash-agent", "rzmon-agent.timer loopt niet", "sudo systemctl enable --now rzmon-agent.timer"})
		}
	}
	return out
}
