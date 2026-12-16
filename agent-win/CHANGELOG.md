# Changelog Go-agent (Windows en Linux)

Wijzigingen aan de RzSense-agent in Go, per versie. Nieuwste bovenaan. Dezelfde code bouwt `rzsense-agent.exe` voor
Windows en, vanaf 0.8.0, het commando `rzsense` voor Linux (als proef naast de bash-agent).
De Go-agent heeft een eigen versienummer (`agent-win/VERSION`), los van RzSense en van de bash-agent voor Linux.
Bijwerken: `tools/bump-version.sh agentwin patch|minor|major` (zie [CLAUDE.md](../CLAUDE.md)).

## 0.56.0 – 2026-12-16
- **De reden van een weigering staat erbij (RzSense 1.430.0).** Weigert RzSense of de Standby een rapport (HTTP 403), dan zegt de Go-agent in zijn log waarom, en of het de Standby was: *de Standby weigerde: nieuw IP-adres …*. 

## 0.55.0 – 2026-12-15
- **Linux: `rzmon-hb` werkt weer na het opruimen van de bash-agent.** `/usr/local/bin/rzmon-hb` was een link naar het script van de bash-agent; toen dat bij het opruimen verdween, gaf elk script dat zich meldde *No such file or directory* en kwamen er geen heartbeats meer binnen. De Go-agent handelt `rzmon-hb` nu zelf af (ook `rzsense hb NAAM ok`), precies zoals de bash-agent, ook zonder root. Bij het opruimen gaat de link naar `rzsense`, en een al kapotte link herstelt de Go-agent zodra hij start (na deze update dus vanzelf).

## 0.54.2 – 2026-12-14
- **Linux: een RzSense-container op deze server wordt weer bijgewerkt** (bv. de Standby), net als door de bash-agent. Na het overnemen van de bash-agent sloeg de Go-agent die stap over, waardoor de Standby op zijn oude versie bleef staan.

## 0.54.1 – 2026-12-13
- **Linux: de controle van het adres gaat weer mee in het rapport** (`url_pin`, `url_fb_pin`), net als bij de bash-agent en de Windows-agent. Zonder dit toonde RzSense bij 🔐 Certificaat een oude vingerafdruk en ⏳ "krijgt het nieuwe", terwijl de agent het huidige certificaat al had. Ook de controle van het reserve-adres wordt nu bijgehouden.

## 0.54.0 – 2026-12-11
- **RzPKI**, net als de bash-agent 1.132.0: het certificaat van RzSense controleren met de root van RzPKI (op naam of IP-adres, met de vingerafdruk als terugval als RzSense die meegeeft), en een eigen clientcertificaat (mTLS): de sleutel maakt de agent zelf en die verlaat de server nooit.

## 0.53.0 – 2026-12-11
- **Linux: mailwachtrij** van Postfix en Axigen, net als de bash-agent 1.131.0: het aantal mails, uitgesteld (Postfix) en de leeftijd van de oudste. Nooit de inhoud of adressen.

## 0.52.0 – 2026-12-09
- **Windows: wie veroorzaakt het?** De 5 programma's met de meeste CPU (in dezelfde 2 seconden als de CPU-meting) en het meeste werkgeheugen, met de Windows-dienst(en) in dat proces en het pad van het programma.
- **Windows: wat vult de schijf?** Boven de drempel van een diskcheck, of met *Nu zoeken*, zoekt de agent per schijf (`C:`, `D:` …) de grootste bestanden en mappen, hooguit een minuut. Gekoppelde mappen volgt hij niet.
- **Linux: opruimen en Nu zoeken**, net als de bash-agent 1.130.0 (alleen als de Go-agent het werk doet). `CLEANUP=0` zet opruimen op de server uit.
- **Linux: de machine-id (gehasht)** gaat mee, zodat RzSense de agent op zijn eigen server herkent.

## 0.51.0 – 2026-12-09
- **Linux: wie veroorzaakt het?** Net als de bash-agent 1.129.0 gaan per programma de CPU (in dezelfde 2 seconden als de CPU-meting) en het geheugen mee: de 5 grootste van elk, met de dienst of container, de gebruiker en de opdrachtregel. Op een server met ZFS stuurt hij ook de grootte van de ZFS-cache mee.
- **Linux: wat vult de disk?** Boven de drempel van een diskcheck zoekt de agent de 5 grootste bestanden, de mappen met de meeste ruimte en wat groeide. Dat doet hij hooguit elke 6 uur en hooguit 60 seconden, en alleen als de Go-agent het werk doet (in de proef zoekt de bash-agent al). Het zoeken gaat in de langzame baan, dus niet als de server druk is.

## 0.50.1 – 2026-12-08
- **Linux: niet meer terug naar de bash-agent als RzSense zelf weg is.** Duurde een ronde door time-outs zo lang dat hij afgebroken werd, dan werd `last_ok` niet bijgewerkt en zette het bewakertje (`rzsense-fallback`) na 10 minuten de bash-agent terug. Nu werkt de Go-agent `last_ok` bij zodra blijkt dat RzSense weg is, nog vóór de ronde klaar is (hooguit 6 uur vanaf het begin van de storing, `down.since`).
- Ook "geen route naar de host/het netwerk" en een afgebroken antwoord tellen als "RzSense weg", en weigert daarna ook het reserve-adres, dan ligt het nog steeds niet aan de Go-agent.

## 0.50.0 – 2026-12-08
- **Linux: voorrang, rustig aan als de server druk is.** Een ronde heeft nu een snelle baan (metingen, checks, IDS, endpoint-sensoren: altijd) en een langzame baan (welke updates er klaarstaan, de softwarelijst, certificaten en logbestanden zoeken). De langzame baan draait met de laagste voorrang voor CPU en schijf (`nice 19`, `ionice -c3`, en `IOSchedulingClass=idle` voor de pakketbeheerder) en wacht als de server druk is: de load boven het aantal cores, of meer dan 40% CPU-druk (`/proc/pressure/cpu`). Hooguit 30 minuten; daarna gaat het toch door. Wat er wachtte, gaat met het rapport mee (`calm`). Uit: `RZSENSE_CALM=0`.
- **Linux: schijf bijna vol** (minder dan 5% of 256 MB vrij): de wachtrijen voor logs en endpoint-sensoren worden tien keer kleiner.
- **Linux: minder verkeer.** De lijst met wat er draait gaat alleen mee als hij veranderde, en anders elk kwartier (alleen als de Go-agent het werk doet).

## 0.49.0 – 2026-12-08
- **Linux: grenzen voor de daemon, standaard aan.** De daemon zet op zijn eigen dienst hooguit 50% van één core (`CPUQuota`) en 384 MB geheugen (`MemoryHigh` op tweederde, `MemoryMax`), met `systemctl set-property --runtime` (niets op schijf). RzSense kan de waarden voor alle servers veranderen; `RZSENSE_CPU_QUOTA` en `RZSENSE_MEM_MAX` in het instellingenbestand op de server winnen altijd (0 = geen grens). `rzsense status` toont ze bij *Grenzen* en het rapport stuurt ze mee.
- **Zuiniger met geheugen** (Linux en Windows): een zachte grens voor Go van 96 MB (tenzij `GOMEMLIMIT` gezet is). Op Linux start de daemon nu boven 256 MB opnieuw (was 512 MB).
- **Linux: de watcher** (Realtime en endpoint-sensoren) draait met `Nice=10`.

## 0.48.0 – 2026-12-07
- **Linux: `rzsense setup`.** De Go-agent richt zichzelf in naast de bash-agent, precies zoals het installatiescript: de proefdienst met dezelfde afscherming (ook voor podman en Proxmox), het bewakertje dat terugvalt op de bash-agent, en dan de daemon (met workers en de systemd-watchdog; kan dat niet, dan de timer). De bash-agent 1.128.0 start dit zelf als RzSense automatisch laat overstappen. `rzsense caps` meldt nu ook `setup`.
- De bedenktijd voor het opruimen van de bash-agent is in RzSense 5 dagen (was 7).

## 0.47.1 – 2026-12-07
- **Geen ruis meer in het log van MariaDB/MySQL.** De diepere controle van diensten opende elke minuut een verbinding met de poort van de database en sloot die meteen weer. MariaDB schreef dat steeds als waarschuwing in zijn log (*Aborted connection … user: 'unauthenticated' … closed normally without authentication*). Bij MariaDB en MySQL test de agent de poorten nu niet meer met een kale verbinding: dat de poort luistert, weet hij al van het systeem, en of de database antwoordt, zegt `mariadb-admin ping` via de socket. Staat dat programma er niet op, dan leest de agent de begroeting hooguit eens per kwartier.

## 0.47.0 – 2026-12-05
- **Linux: instellingen vanuit RzSense.** Certificaten (`CERTS`, `CERT_DIRS`, `CERT_INTERVAL`), containers (`PODMAN`, `DOCKER`, `PODMAN_USERS`), `SERVICE_DEEP` en het logbestand voor logins (`AUTH_LOGS`, `AUTH_SOURCE`) kun je nu per server instellen in de Agent Manager. De agent krijgt ze alleen versleuteld en controleert ze zelf nog eens: paden zonder `..`, `AUTH_LOGS` alleen onder `/var/log`. Staat een regel in het instellingenbestand op de server, dan wint die. De grenzen (`IDS_BLOCK`, `COMMANDS`, `HEAL`, `LOG_DIRS_MAX` …) komen nooit uit RzSense.

## 0.46.0 – 2026-12-05
- **Linux: de agent geeft door wat je op de server zelf uitzet** (`IDS_BLOCK=0`, `HEAL=0`, `COMMANDS=0` …), net als de bash-agent 1.127.0. Ook het instellingenbestand en de rechten daarvan gaan mee, zodat de verbindingscontrole in RzSense werkt. 

## 0.45.4 – 2026-12-05
- **De daemon zelf telt als RzSense (Linux).** De IDS van de Go-agent herkende eigen processen aan `rzmon-…service` en `rzsense-…service`, maar niet aan `rzsense.service`: de daemon zelf, en via quadlet ook de RzSense-container. Wat die starten of openen, zag de IDS als vreemd. Nu niet meer.

## 0.45.3 – 2026-12-05
- **Proxmox: de opslag werkt weer met de Go-agent.** Op een Proxmox-server mag de dienst van de Go-agent nu ook in `/run` schrijven. Daar zet Proxmox het slot voor LVM; zonder dat gaf de check *Proxmox storage* een storing (*lock … read-only file system*). Een bestaande dienst wordt vanzelf goed gezet.
- **Niet meer elk uur heen en weer naar de bash-agent.** Is RzSense zelf even niet bereikbaar (503, 502/504, time-out of verbinding geweigerd), dan valt de Go-agent niet meer na 5 rapporten terug op de bash-agent, want die kan er dan ook niet bij. Zo ging het 's nachts: overnemen, vijf keer mislukt, terug, een uur later weer overnemen. De Go-agent blijft het werk doen en bewaart zijn metingen. Pas na 6 uur zonder RzSense valt hij toch terug. Een fout van de Go-agent zelf (bijvoorbeeld TLS) geeft zoals altijd na 5 keer de terugval.
- **Bijwerken zonder verborgen bestand:** de versietest heet nu `rzsense.check` (was `.rzsense-check`), zodat de EDR geen *Verborgen programma gestart* meer meldt.

## 0.45.2 – 2026-12-04
- **RzSense in zijn eigen container is geen aanval.** De agent herkent de processen van de RzSense-container (een eigen omgeving met daarin de bestanden van RzSense): die worden gelogd als RzSense zelf, geven geen melding en worden nooit gestopt.
- **Bijwerken zonder verborgen bestand:** de nieuwe versie wordt eerst getest als `rzsense.new` (was `.rzsense-new`), zodat de EDR geen *Verborgen programma gestart* meer meldt.

## 0.45.1 – 2026-12-04
- **Nooit meer over de RzSense-container heen (Linux).** De container van RzSense heet via quadlet ook `rzsense.service`. Stapte de Go-agent over van zijn timer naar de daemon, dan schreef hij `/etc/systemd/system/rzsense.service`; die gaat vóór de dienst van quadlet, dus de container werd gestopt en weggehaald. Is `rzsense.service` van iets anders (een `rzsense.container` van quadlet, of een dienst die niet van de Go-agent is), dan blijft de Go-agent nu op zijn timer, en zeggen `rzsense status` en `rzsense doctor` dat ook.

## 0.45.0 – 2026-12-04
- **Alleen afleveren bij de actieve node** (zoals de Linux-agent 1.126.0): heeft de passive node (reserve-RzSense) het werk overgenomen, dan gaat alles daarheen tot die zegt dat hij weer stand-by is; dan terug naar de hoofdserver. Neemt geen van beide aan, dan blijven de metingen bewaard.

## 0.44.0 – 2026-12-02
- **RzSense in een container bijwerken (Linux).** Net als de bash-agent 1.125.0: draait RzSense op deze server als container (podman of docker, via quadlet of compose), dan haalt de Go-agent op verzoek van RzSense de image van die versie op en start de container opnieuw. Alleen de image van RzSense en alleen een versienummer; nooit door een link heen schrijven. Binnen de afscherming van de dienst gebeurt het met een tijdelijke systemd-taak. Uit: `RZSENSE_SELFUPDATE=0`.

## 0.43.0 – 2026-12-01
- **Zelfstandig** (Linux): met eigen instellingen (`/etc/rzsense/agent.conf`) en een eigen sleutel (`/var/lib/rzsense/keys`) gebruikt de Go-agent geen bestanden van de bash-agent meer en doet hij altijd zelf het werk; er is dan geen terugval naar bash (de daemon herstart zichzelf).
- **`rzsense pair`**: een nieuwe server zelfstandig koppelen met een koppelcode (het installatiescript doet dat met `--url … --pair …`).
- **`rzsense cleanup-bash`** en op verzoek van RzSense (*Bash-agent opruimen*): reservekopie, de instellingen en sleutel van de bash-agent overnemen en controleren, en de bash-agent weghalen (script, setup, timers, diensten, cronjob, het bewakertje). `/var/cache/rzmon-agent` en `rzmon-hb` blijven. Reservekopieën gaan na 30 dagen weg.
- **"Ik stop":** stopt de daemon of de Windows-service netjes, dan laat hij dat RzSense weten (in de Agent Manager: *Stopped*).
- De Go-agent meldt RzSense of hij zelfstandig is en hoe het opruimen ging.

## 0.42.0 – 2026-12-01
- **Inzicht in de Windows-service**, zoals op Linux: `rzsense-agent.exe status` toont ook de service, zijn workers (rondes, snel vragen) en de verbindingen met RzSense; nieuw `rzsense-agent.exe connect` (de verbinding live per adres: DNS, TCP, TLS, certificaat, vingerafdruk, versleuteling, klok) en `rzsense-agent.exe test` (verbinding, herkenning, hash en handtekening, sleutel, service: draait, start automatisch, herstelacties). De service schrijft zijn stand elke 20 seconden in `daemon.json` in de datamap.
- De kern van die stand gaat mee in het rapport, en op verzoek van RzSense (*Nu testen*) de uitkomst van `connect` en `test`.
- Het gedeelde deel van Linux en Windows staat nu in één bestand (`diag.go`).

## 0.41.0 – 2026-12-01
- **Inzicht in de worker** (Linux): `rzsense status` laat de daemon zien, zijn workers (rondes, snel vragen, watcher, wat er op de achtergrond loopt) en de verbindingen met RzSense (open, keep-alive, verzoeken en fouten, TLS, vastgezette vingerafdruk, laatste gecontroleerde versleuteling). De daemon schrijft die stand elke 20 seconden in `daemon.json` (alleen voor root).
- **`rzsense connect`**: de verbinding live per adres (hoofdadres, tweede adres, reserve): DNS, TCP, TLS-versie en cipher, certificaat, vingerafdruk, versleuteling (eigen sleutel, ondertekend antwoord, nonce) en klokverschil.
- **`rzsense test`** loopt nu alles na: verbinding, herkenning, hash en handtekening van het eigen bestand, testlijst, rechten, systemd (daemon, watchdog, terugval). Het oude korte antwoord met `--quick`; `--json` bij beide.
- De kern van die stand gaat mee in het rapport, en op verzoek van RzSense (*Nu testen*) ook de uitkomst van `connect` en `test`.

## 0.40.0 – 2026-12-01
- **Linux: de daemon is een worker.** De rondes lopen in de daemon zelf (zoals de Windows-service), met foutopvang en een tijdslimiet per ronde; hangt er een, dan start systemd de daemon opnieuw. Tussen de rondes geeft hij zijn geheugen terug, boven 512 MB start hij opnieuw. `RZSENSE_ROUNDS=process` zet weer elke ronde in een apart proces.
- **De systemd-watchdog** (`Type=notify`, `WatchdogSec=120`): bestaande daemon-diensten krijgen die vanzelf (niet met `REMOTE_UPDATE=0`).
- **Eén verbinding met RzSense** die open blijft (keep-alive), Windows en Linux: niet bij elk verzoek een nieuwe TLS-handdruk.
- **Snel vragen** (Windows en Linux, als de Go-agent het werk doet): elke 15 seconden een klein, versleuteld verzoek of er iets klaarstaat (andere testlijst, bijwerken, herstellen); zo ja, meteen een rapport. RzSense bepaalt hoe vaak (0 = uit).
- **Wachtrij** (Windows en Linux): komt een rapport niet aan, dan gaan CPU, geheugen en schijven later mee, zoals bij de bash-agent (hooguit 2880 metingen).
- `rzsense status` laat ook zien hoe de daemon draait, het snelle vragen en de wachtrij; nieuw `rzsense caps`.

## 0.39.0 – 2026-12-01
- **Linux: de Go-agent draait als daemon** (`rzsense.service`) in plaats van een timer. De daemon blijft draaien en start elke minuut zelf een ronde, op een vaste plek in de minuut per server. Elke ronde is een apart proces (eigen procesgroep, tijdslimiet 5 minuten); loopt er nog een, dan wordt de volgende overgeslagen. Na bijwerken stopt de daemon na de ronde en start systemd hem met de nieuwe versie. Bestaande servers stappen bij de eerste ronde vanzelf over van `rzsense-shadow.timer` naar de daemon, met dezelfde afscherming (niet met `REMOTE_UPDATE=0`; dan `sudo rzsense unit-refresh`). Nieuw: `rzsense daemon`; `rzsense status` laat zien hoe hij draait en hoe de laatste ronde ging.
- Nooit twee rondes tegelijk (een slot in de datamap), ook niet tijdens het overstappen of bij een ronde met de hand.
- Windows: niets veranderd; daar was de agent al een service (*RzSense Agent*).

## 0.38.0 – 2026-12-01
- **Pas na een aantal mislukte rapporten naar de reserve-RzSense** (Windows en Linux), zoals de bash-agent: RzSense geeft het aantal mee (standaard 3), `RESERVE_AFTER` in de instellingen wint. `MONITOR_URL_RESERVE` zet een eigen adres.
- **De agent meldt wat hij van de reserve weet**, voor de Agent Manager.
- **Linux: na het overnemen kent de Go-agent de reserve-RzSense.** Hij gebruikt het adres dat de bash-agent van RzSense kreeg, en daarna wat RzSense hem zelf geeft.

## 0.37.3 – 2026-11-30
- **Linux, WAF: hetzelfde als in de bash-agent.** Bij "wacht op SWAG" kijkt de agent welke van de vier regels SWAG al heeft (alleen de namen).
- **Windows:** geen wijzigingen in de werking.

## 0.37.2 – 2026-11-30
- **Linux, WAF: hetzelfde als in de bash-agent.** Weigert de centrale dienst van CrowdSec de installatie (Forbidden), dan eerst één keer opnieuw aanmelden en daarna zonder delen.
- **Windows:** geen wijzigingen in de werking.

## 0.37.1 – 2026-11-30
- **Linux, WAF: dezelfde fout als in de bash-agent.** De regel voor je eigen netwerk gebruikte `req.ClientIP`, dat in deze regels van CrowdSec niet bestaat; CrowdSec kon de instellingen niet laden. Nu `req.RemoteAddr` (het IP-adres van de bezoeker).
- **Windows:** geen wijzigingen in de werking.

## 0.37.0 – 2026-11-28
- **Linux: met de hand bijwerken met `sudo rzsense update`.** Bijwerken gaat nog steeds vanzelf. Met dit commando hoef je niet op de volgende ronde te wachten. Het gebruikt dezelfde controles als het automatische bijwerken: alleen met een kloppende handtekening van de ontwikkelaar, alleen naar een nieuwere versie, en alleen als het nieuwe bestand hier draait. `sudo rzsense update --check` kijkt alleen of er een nieuwere versie is. `REMOTE_UPDATE=0` geldt hier niet: dat zet alleen het bijwerken vanuit RzSense uit.
- **Linux: de dienst krijgt vanzelf de juiste afscherming als er podman is.** Oudere installaties draaiden te streng afgeschermd (`ProtectSystem=strict`), waardoor de Go-agent bij containers, hun logboeken en de endpoint-sensoren niet goed kon. Na het bijwerken past de agent zijn eigen dienst één keer aan, zoals het installatiescript hem nu schrijft (dezelfde afscherming als de bash-agent). Dat gebeurt ook bij `sudo rzsense update`, maar niet als `REMOTE_UPDATE=0` staat. `rzsense status` toont het onder *Dienst*.
- **Windows:** geen wijzigingen in de werking.

## 0.36.5 – 2026-11-28
- **Linux: de Go-agent zag geen enkele container van podman.** Zijn dienst draait streng afgeschermd (`ProtectSystem=strict`), waardoor de opslag van podman alleen-lezen was en `podman ps` niets gaf. Mag hij die opslag niet schrijven, dan leest hij de containers nu uit via een tijdelijke systemd-eenheid (alleen lezen).
- **Linux, proef: een podman die niet antwoordt telt niet meer als "geen containers".** Dan slaat de proef de vergelijking over en probeert hij het na 2 minuten opnieuw.
- **Windows:** geen wijzigingen in de werking.

## 0.36.4 – 2026-11-28
- **Linux, Programma's: dezelfde fout als in de bash-agent.** De Go-agent vergeleek met de omgeving van zijn eigen dienst (met een eigen `/tmp`) en zag daardoor vrijwel alleen zijn eigen processen. Hij vergelijkt nu met de omgeving van de server zelf.
- **Windows:** geen wijzigingen in de werking.

## 0.36.3 – 2026-11-28
- **Linux, proef: het CPU-gebruik gaf op een server met één kern steeds een verschil.** Liep er tijdens de twee seconden van de meting een ronde van de bash-agent (of een trage controle van de Go-agent zelf), dan mat de Go-agent dat werk mee en kwam hij op 100%. Hij meldt dat nu erbij, zodat RzSense het niet als verschil telt.
- **Windows:** geen wijzigingen in de werking.

## 0.36.2 – 2026-11-28
- **Linux: het adres dat RzSense de bash-agent gaf, gebruikt de Go-agent nu ook.** Staat in de instellingen nog een http-adres en gaf RzSense de bash-agent later een https-adres, dan bleef de Go-agent het oude http-adres gebruiken. RzSense weigerde hem dan (*via http, maar deze server mag alleen via https verbinden*). Hij leest het bewaarde adres nu mee (alleen lezen), met de vingerafdruk van het certificaat erbij.
- **Windows:** geen wijzigingen in de werking.

## 0.36.1 – 2026-11-27
- **Linux: een lichte eerste ronde na het overnemen.** De Go-agent neemt de stand van de bash-agent over: de vingerafdrukken van bewaakte bestanden en de vingerafdruk van de firewall en van het isoleren. Bewaakte bestanden worden daardoor niet opnieuw gehasht en de firewalltabel wordt niet opnieuw geladen.
- **Bestanden bewaken: een ronde blijft kort.** Nieuwe vingerafdrukken maken mag per ronde hooguit een minuut duren (in de proef 20 seconden). Wat dan nog niet klaar is, volgt de volgende ronde; een bestand dat al bekend was wordt intussen nooit als verdwenen gemeld.
- **Windows:** geen wijzigingen in de werking.

## 0.36.0 – 2026-11-27
- **Linux: uploads scannen met ClamAV**, zoals de bash-agent: alleen de mappen die mogen (binnen `AV_DIRS_MAX`, nooit systeemmappen), nieuwe en gewijzigde bestanden elke ronde, een volledige scan op verzoek, en de quarantaine (rechten 000, met de oude plek, eigenaar en rechten erbij). Terugzetten en definitief weghalen werken hetzelfde; de quarantaine is dezelfde map.
- **Linux: Suricata op het proxynetwerk**: de netwerkbrug van de proxy vinden, het regelprofiel, de regels dagelijks bijwerken (herstarten alleen als ze veranderden) en de meldingen doorgeven.
- Een volledige scan en het bijwerken van de regels lopen in een eigen systemd-eenheid, zodat ze doorlopen als de ronde klaar is.
- **Windows:** geen wijzigingen in de werking.

## 0.35.0 – 2026-11-27
- **Linux: de WAF op de reverse proxy** (CrowdSec AppSec met de OWASP Core Rule Set, in een eigen container), zoals de bash-agent: het netwerk `rzsense` met SWAG eraan, de sleutel voor SWAG, de regels per stand van de slider, per site *alleen melden* of *uit*, uitzonderingen, de zelftest met een nep-aanval, en de reden als de WAF niet start of niet antwoordt.
- Dezelfde bestanden en dezelfde opdrachten aan Podman of Docker als de bash-agent, in dezelfde map. Bij overnemen wordt de container daarom niet opnieuw aangemaakt.
- **Windows:** geen wijzigingen in de werking.

## 0.34.0 – 2026-11-27
- **Linux: de reverse proxy beschermen**, zoals de bash-agent: de proxy herkennen (SWAG of Nginx Proxy Manager, in Podman of Docker), de sites uitlezen en het beleid per site doorvoeren: adminpaden of een hele site alleen vanaf je eigen netwerk, slechte bots weren, een rate limit, toegestane apparaten, de noodlink en virtual patching.
- Even voorzichtig als de bash-agent: alleen eigen bestanden en één gemarkeerde regel in de proxy, eerst `nginx -t`, dan herladen, en terugzetten als een site die eerst werkte daarna niet meer antwoordt.
- De nginx-bestanden zijn letterlijk dezelfde als die van de bash-agent, en de stand delen de twee agents. Bij overnemen wordt er daarom niets opnieuw doorgevoerd en niets herladen.
- **In de proef** schrijft, test en herlaadt de Go-agent niets. Hij legt het beleid dat hij zou schrijven naast de bestanden die er staan.
- **Windows:** geen wijzigingen in de werking.

## 0.33.0 – 2026-11-27
- **Linux: logs van webdiensten.** De access-log van de reverse proxy (SWAG, met of zonder het extra logbestand van RzSense, en Nginx Proxy Manager), mislukte logins bij Home Assistant en bij Vaultwarden: alleen de nieuwe regels, per IP samengevat. Tokens en wachtwoorden in een adres worden weggelakt.
- De positie in elk logbestand deelt de Go-agent met de bash-agent, en hij bewaart hem pas als RzSense het rapport heeft. Bij overnemen gaat er geen regel verloren of dubbel mee.
- **Windows:** geen wijzigingen in de werking.

## 0.32.0 – 2026-11-27
- **Linux: Programma's.** Elke ronde de programma's die draaien (niet in containers); een nieuw of veranderd programma krijgt een vingerafdruk en het pakket waar het bij hoort. Staat de vingerafdruk op de blokkeerlijst en staat stoppen aan, dan stopt de agent dat programma.
- **Linux: jagen op sporen.** Eén keer per opdracht: bestaan de gezochte paden, en heeft een draaiend programma of een bestand op de gebruikelijke plekken een gezochte vingerafdruk?
- **Linux: tijdelijk sudo.** Een eigen bestand in `/etc/sudoers.d`, eerst door `visudo` gecontroleerd, met een timer die het op tijd weghaalt. Alleen de eigen `rzsense-jit`-bestanden worden aangeraakt; nooit voor `root`.
- **Schrijven buiten de afscherming.** De dienst van de Go-agent mag bijna nergens schrijven. Lokaasbestanden, tijdelijk sudo en het vergrendelen van een account voert hij daarom uit in een tijdelijke systemd-eenheid; de rest van de ronde blijft afgeschermd.
- **Windows:** geen wijzigingen in de werking.

## 0.31.0 – 2026-11-27
- **Linux: ransomware herkennen**, zoals de bash-agent: lokaasbestanden in de mappen die je kiest, tellen wat er sinds de vorige ronde veranderde, bekende ransomware-extensies, losgeldbriefjes en tekst die niet meer te comprimeren is. Bij een sterk signaal, als je dat aanzette: een snapshot (ZFS of btrfs) en de schrijvende processen stoppen.
- De stand van de lokaasbestanden deelt de Go-agent met de bash-agent. Overnemen of teruggaan geeft daardoor geen vals alarm en er komen geen dubbele lokaasbestanden.
- **In de proef** plaatst de Go-agent geen lokaas en verandert hij niets in je mappen; hij meldt alleen welke mappen hij zou bewaken.
- **Windows:** geen wijzigingen in de werking.

## 0.30.0 – 2026-11-27
- **Linux: Realtime.** Als de Go-agent het werk doet en Realtime voor de server aan staat, start hij een eigen watcher (`rzsense-watch`, een tijdelijke systemd-dienst die vanzelf terugkomt). Die volgt het systemlog (logins, sudo, su, en de diensten die RzSense bewaakt) en de 🔴-paden van *Bestanden bewaken*, en start bij een gebeurtenis meteen een ronde: hooguit één per 10 seconden.
- **Linux: endpoint-sensoren (EDR).** Dezelfde sensoren als de bash-agent: processen en bewaakte paden via auditd (de regels `rzmon_*` worden gezet en weer weggehaald), nieuwe verbindingen naar buiten en nieuwe luisterpoorten, nieuwe programma's in `/tmp` en webshells in webmappen (met YARA als dat er is), containers, en alerts van Suricata. De gebeurtenissen wachten in een rij tot RzSense ze heeft.
- Een proces dat RzSense meteen wil laten stoppen, stopt de Go-agent alleen met de juiste starttijd, en nooit iets van RzSense of de agent zelf.
- Bij het overnemen gaat de watcher van de bash-agent (`rzmon-watch`) uit; bij teruggaan komt hij terug.
- **In de proef** start de Go-agent geen watcher en zet hij geen auditd-regels. Hij meldt alleen wat er op de server is om mee te werken.
- **Windows:** geen wijzigingen in de werking.

## 0.29.0 – 2026-11-27
- **Linux: het IDS grijpt in, zoals bij de bash-agent.** Als de Go-agent het werk heeft overgenomen, zet hij de eigen firewalltabel (`inet rzmon`) met de blokkades uit RzSense, de netten van bekende aanvallers (ook uitgaand, als dat aan staat) en de lokaas-poort; stopt hij een proces als RzSense daarom vraagt (alleen met de juiste starttijd); isoleert hij de server (`inet rzmon_iso`, vervalt vanzelf op tijd) en vergrendelt hij een account of geeft het weer vrij.
- **In de proef voert hij daar niets van uit.** Hij berekent alleen welke lijst hij zou zetten en RzSense legt die naast wat de bash-agent zette. Er gaat dan niets naar de firewall.
- De Go-agent blokkeert nooit het adres van RzSense zelf, stopt nooit een proces van RzSense of de agent, en vergrendelt nooit `root`. `IDS_BLOCK=0` op de server en *alleen detecteren* op TrueNAS gelden ook hier.
- **Bestanden bewaken**: alleen wat veranderd is gaat naar RzSense, de stand wordt pas bewaard als het rapport is aangenomen, en één keer per dag wordt alles opnieuw gehasht.
- Wat de agent zelf op de server verandert (de firewall bijwerken), komt in het logboek van de Agent Manager.
- **Windows:** geen wijzigingen in de werking.

## 0.28.0 – 2026-11-27
- **Linux: IDS als proef, tweede stap: de rest van het waarnemen.** Op een server waar het IDS aan staat, leest de Go-agent in de proef nu ook: webshells (een shell of netwerkprogramma onder een webserver), verdachte verbindingen en waarheen de server naar buiten verbindt, de instellingen voor hardening, SUID-bestanden (elk uur), de pakketcontrole (dagelijks) en de bestanden die je laat bewaken (hash, grootte, rechten, eigenaar).
- SUID en de pakketcontrole lopen op de achtergrond met lage prioriteit, en starten niet zolang de bash-agent dezelfde controle draait.
- De Go-agent grijpt ook hier nergens in en verandert niets op de server. Zijn eigen stand staat in zijn eigen map; die van de bash-agent blijft onaangeroerd.
- **Windows:** geen wijzigingen in de werking.

## 0.27.0 – 2026-11-27
- **Linux: IDS als proef, eerste stap: alleen waarnemen.** Op een server waar het IDS aan staat, leest de Go-agent in de proef mee wat de bash-agent voor het IDS leest: de SHA-256 van gevoelige bestanden (inlog, sudo, SSH, cron, systemd-units, PAM; nooit de inhoud), gebruikers, leden van groepen met rechten, kernelmodules, verdachte processen en de diensten die automatisch starten.
- De Go-agent grijpt hierbij nergens in: geen firewall, geen gebruikers, geen processen. Het IDS zelf blijft bij de bash-agent.
- **Opgelost (Linux):** op een trage server (één kern) kon het wachten op de bash-agent zo lang duren dat de proefronde werd afgebroken en er niets meer bij RzSense aankwam (*Op deze server loopt nog geen proef*). De Go-agent wacht nu hooguit 15 seconden.
- **Windows:** geen wijzigingen in de werking.

## 0.26.0 – 2026-11-27
Uit de tweede proefronde op een echte server (Rocky/RHEL, één kern):
- **Linux: het proces bij een poort klopte niet bij een dienst die systemd via een socket start.** Bij cockpit op poort 9090 noemde de Go-agent `systemd`, de bash-agent `cockpit-tls`. `ss` noemt het proces met het hoogste pid als eerste; de Go-agent kiest nu hetzelfde.
- **Linux: de proef meet niet meer terwijl de bash-agent zijn ronde draait.** Op een server met één kern maten de twee agents elkaars werk mee: het CPU-gebruik leek 100%. De Go-agent wacht nu (hooguit 40 seconden) tot de bash-agent klaar is. Zo wordt ook de CPU-meting van de bash-agent zelf niet hoger door de proef.
- **Windows:** geen wijzigingen in de werking.

## 0.25.0 – 2026-11-27
- **Linux: wifi.** SSID, access point, band, kanaal, kanaalbreedte, signaal en verbindingssnelheid van de eigen wifi-kaart (`iw`), voor *Netwerk → Netwerksnelheid*.
- **Linux: certificaten zoeken.** Bestanden met een certificaat in `CERT_DIRS` en de mappen uit RzSense, om bij een SSL-check uit te kiezen; één keer per dag, of meteen bij *Opnieuw zoeken*. CA-lijsten, bundels, testmappen en sleutels worden overgeslagen.
- **Linux: 🧪 Test** uit de Agent Manager: de Go-agent test zichzelf (planning, instellingen, DNS, het adres van RzSense, de klok, vrije ruimte, fouten in zijn log). Alleen vaste controles die lezen.
- **Linux: meetpunt van buitenaf**: gewone TCP-verbindingen naar de openbare adressen en poorten die RzSense opgeeft, zonder gegevens te versturen; privé-adressen worden geweigerd.
- **Linux: diagnose voor AI-advies**: een vaste set commando's die alleen lezen. RzSense stuurt alleen de soort en het doel, nooit een commando; `COMMANDS=0` blokkeert het.
- **Windows:** geen wijzigingen in de werking.

## 0.24.0 – 2026-11-27
- **Linux: databasechecks** voor MariaDB/MySQL en PostgreSQL, lokaal of in een container: status, verbindingen, lopende query's, replicatie en grootte. Alleen lezen, nooit data, met letterlijk dezelfde query's als de bash-agent. Een wachtwoord komt alleen versleuteld van RzSense en gaat via de omgeving naar de client, nooit op de opdrachtregel.
- **Linux: WireGuard**: per peer de laatste handshake, het verkeer en het endpoint (alleen als root).
- **Linux: netwerkverkeer**: de bytes van de echte netwerkkaarten, voor *Netwerk → Verkeer*.
- In de proef vergelijkt RzSense de WireGuard-peers. Databasechecks voert de Go-agent pas uit als hij het werk doet.
- **Windows:** geen wijzigingen in de werking.

## 0.23.0 – 2026-11-27
- **Linux: Proxmox VE.** Guests (VM's en containers), opslag, ZFS-pools, de cluster, back-ups per guest, de back-uptaken en of de guest agent antwoordt. Guests en opslag elke 2 minuten, back-ups en taken elk kwartier. `PVE=0` zet het uit.
- **Linux: TrueNAS SCALE.** Meldingen, replicatie-, snapshot-, cloudsync- en rsync-taken, apps, schijftemperaturen en of er een update is. `TRUENAS=0` zet het uit. De agent leest TrueNAS alleen uit.
- Alleen lezen, alleen als root, en alleen op een server waar `pvesh` of `midclt` staat. Zelfde inhoud als de bash-agent.
- In de proef leest de Go-agent mee, zodat RzSense de guests, de opslag en de apps kan vergelijken.
- **Windows:** geen wijzigingen in de werking.

## 0.22.0 – 2026-11-27
- **Linux: de waakhond.** Lukt het rapport een tijd niet (standaard 5 minuten), dan stuurt de agent zelf een bericht via Pushover en/of ntfy, één keer, en een herstelbericht als RzSense terug is. Draait RzSense wel maar staan de checks stil, dan meldt hij dat ook. Bereikt hij ook de berichtendienst niet, dan stuurt hij niets en krijgt RzSense achteraf een notitie.
- De agent praat alleen met Pushover en ntfy als de waakhond voor deze server aan staat, met de gegevens die versleuteld van RzSense komen, en controleert het certificaat altijd. `WATCHDOG=0` zet het op de server uit; `PUSHOVER_API` werkt zoals bij de bash-agent.
- **Linux: wachten tijdens een update van RzSense.** Kondigt RzSense een update aan, dan telt een mislukt rapport niet mee voor de terugval op de bash-agent en geeft de waakhond geen alarm tot de afgesproken tijd voorbij is. De agent werkt zichzelf in die tijd ook niet bij.
- De stand van de waakhond en van de update-wachtstand staat in dezelfde bestanden als bij de bash-agent: bij overnemen en teruggaan komt er geen tweede alarm.
- **Windows:** geen wijzigingen in de werking.

## 0.21.0 – 2026-11-27
- **Linux: zelf herstellen.** Een dienst die *failed* of *inactive* is, herstart de agent; een container die gestopt is, start hij. Per check aan te zetten in RzSense, vóór de metingen van die ronde, zodat een gelukte herstart meteen als *draait* meetelt.
- **Eigen herstelcommando's** voert de agent alleen uit op verzoek van RzSense, in een versleuteld antwoord, en alleen een bestand uit `HEAL_DIR` op de server zelf dat uitvoerbaar is, van root en niet door anderen te wijzigen. RzSense stuurt alleen de naam.
- Dezelfde grenzen als de bash-agent: hooguit één poging per 10 minuten en 3 per dag per check; `HEAL=0` zet het op de server uit. De telling staat in dezelfde map als bij de bash-agent, zodat de grens ook bij overnemen en teruggaan geldt.
- Alleen als de Go-agent het werk doet; in de proef herstart hij niets.
- **Windows:** geen wijzigingen in de werking.

## 0.20.0 – 2026-11-27
- **Linux: containers (Podman en Docker).** Per container de status, health, herstarts, CPU, geheugen, netwerk, schijf, grootte en volumes; verder de pods (bij Docker: compose-projecten) en de opslag. Ook rootless containers van andere gebruikers, zoals de bash-agent (`PODMAN_USERS`). Alleen lezen.
- Antwoordt podman of docker niet binnen 8 seconden, of loopt één commando af, dan slaat de agent de containeronderdelen die ronde over; de rest van het rapport gaat door.
- **Linux: heartbeats.** De regels die `rzmon-hb` in de wachtrij zet, gaan mee met het rapport en verdwijnen pas als RzSense ze heeft. `rzmon-hb` zelf blijft werken zoals het was.
- In de proef leest de Go-agent de containers eens per 10 minuten mee, zodat RzSense ze kan vergelijken. Heartbeats raakt hij in de proef niet aan.
- **Windows:** geen wijzigingen in de werking.

## 0.19.0 – 2026-11-27
- **Linux: log-checks.** De nieuwe regels van een logbestand of de journal doorzoeken op een patroon, met het aantal treffers, de laatste regels en de IP-adressen die het vaakst voorkomen.
- **Linux: logs verzamelen.** De nieuwe regels van de gekozen bronnen (bestanden, journal, een systemd-dienst, een container) gaan in pakketjes versleuteld naar RzSense, met een wachtrij als RzSense even niet bereikbaar is.
- **Linux: logs vinden en een map doorbladeren**, om in RzSense een bron te kiezen. Alleen namen, groottes en tijden, nooit de inhoud.
- **Dezelfde regels voor welke bestanden gelezen mogen worden:** alleen binnen `LOG_DIRS` van de server, of in een map uit RzSense die binnen `LOG_DIRS_MAX` valt, en daar alleen bestanden die op een log lijken en geen geheim kunnen zijn. Nooit de hele schijf. Bestanden worden alleen gelezen.
- De Go-agent gebruikt dezelfde bladwijzers en dezelfde wachtrij als de bash-agent: bij het overnemen en teruggaan gaat er geen regel verloren en telt er geen dubbel.
- Alleen als de Go-agent het werk doet; in de proef leest hij geen logs.
- **Windows:** geen wijzigingen in de werking.

## 0.18.0 – 2026-11-27
- **Linux: commando-checks.** De Go-agent voert de commando's van commando-checks uit zoals de bash-agent: in een kale omgeving, met een time-out, standaard als `nobody`. Uitvoer en exitcode gaan naar RzSense.
- De noodrem op de server blijft: `COMMANDS=0` in `/etc/default/rzmon-agent` blokkeert alles, `COMMANDS=nobody` staat nooit root toe.
- De eerste meting wacht de ronde af; daarna meet de agent op de achtergrond en gaat het vorige resultaat mee, zodat een traag commando het rapport niet ophoudt.
- Alleen als de Go-agent het werk doet. In de proef voert hij geen commando's uit (anders zou elk commando twee keer lopen).
- **Windows:** geen wijzigingen in de werking.

## 0.17.0 – 2026-11-27
- **Linux: schijfgezondheid (SMART).** Per schijf het model, of de zelftest goed is, de temperatuur, slijtage en slechte sectoren (smartctl), elk half uur. Een schijf in slaapstand wordt niet wakker gemaakt.
- **Linux: UPS** via NUT (`upsc`): status, lading, resterende tijd, belasting en model.
- **Linux: pad-checks.** Elke hop met verlies en vertraging (mtr, anders traceroute), een ping naar de tussenliggende apparaten, de netwerkkaart met zijn snelheid, of de server virtueel draait en (met lldpd) op welke switch en poort hij zit.
- **Doorvoer (iperf3)**, alleen als de Go-agent het werk doet: meten naar een apparaat, of kort een ontvanger starten die na één meting stopt.
- In de proef meet de Go-agent SMART, UPS en het pad mee (zonder iperf3); RzSense legt ze naast de bash-agent.
- **Windows:** geen wijzigingen in de werking.

## 0.16.0 – 2026-11-27
- **Linux: de softwarelijst voor Kwetsbaarheden.** De geïnstalleerde pakketten (dpkg of rpm) met de distributie, de draaiende en de nieuwste kernel, diensten die een herstart nodig hebben en de pakketten van programma's die op een poort luisteren. De hele lijst gaat één keer per dag mee of als de pakketdatabase verandert; anders alleen het controlegetal. Zelfde inhoud als de bash-agent.
- **Linux: de klok** (chrony of systemd-timesyncd): gesynchroniseerd en hoeveel ms hij afwijkt, voor de check *Tijd*.
- In de proef vergelijkt RzSense de klok elke ronde, en de softwarelijst kort nadat die opnieuw gemaakt is.
- **Windows:** geen wijzigingen in de werking.

## 0.15.1 – 2026-11-27
- Alleen voor de tests: de controle *draait als root* voor Updates is in de automatische tests na te bootsen. Geen wijziging in de werking.

## 0.15.0 – 2026-11-27
- **Linux: Updates.** De Go-agent kijkt eens per uur welke updates er klaarstaan, welke daarvan beveiligingsupdates zijn en of een herstart nodig is (dnf/yum of apt), met dezelfde uitkomst als de bash-agent.
- **Updates installeren op verzoek van RzSense** (alle updates, alleen beveiliging, of een lijst pakketten), met de voortgang en de uitkomst naar RzSense. Alleen het vaste commando van de pakketbeheerder; pakketnamen worden gecontroleerd. Nooit een herstart, nooit op TrueNAS, en niet met `COMMANDS=0`. Nieuwe pakketten installeren doet de Go-agent niet.
- In de proef kijkt de Go-agent alleen, vlak nadat de bash-agent keek en zonder zelf iets te verversen, zodat RzSense de twee lijsten kan vergelijken. Installeren doet hij alleen als hij het werk doet.
- De pakketbeheerder draait in een eigen tijdelijke systemd-eenheid, buiten de afscherming van de agent zelf.
- **Windows:** geen wijzigingen in de werking.

## 0.14.0 – 2026-11-27
- **Linux: logins, sudo en su.** Doet de Go-agent het werk, dan leest hij de nieuwe regels van het auth-log (journal, anders `/var/log/secure` of `/var/log/auth.log`) en stuurt hij gelukte logins, sudo, su, het einde van een SSH-sessie en de mislukte pogingen naar RzSense, precies zoals de bash-agent. Wachtwoorden in sudo-commando's worden op de server al gemaskeerd.
- De Go-agent houdt *waar was ik gebleven* bij in hetzelfde bestand als de bash-agent. Bij het overnemen en bij het teruggaan gaat er zo geen login verloren en komt er geen dubbel.
- `AUTH_EVENTS=0`, `AUTH_SOURCE=file` en `AUTH_LOGS` in de instellingen van de agent werken zoals bij de bash-agent.
- De timer mag daarvoor in `/var/cache/rzmon-agent` schrijven: voer het installatiecommando één keer opnieuw uit.
- **Windows:** geen wijzigingen in de werking.

## 0.13.0 – 2026-11-27
- **Linux: de Go-agent kan het werk van de bash-agent overnemen**, per server, als je dat in RzSense vraagt. Hij zet de timer van de bash-agent en zijn bewaker uit (niet weg), haalt zelf de testlijst op en stuurt het echte rapport. Pas als RzSense dat rapport aanneemt, geldt de overname; anders gaat alles terug zoals het was.
- **Terugval op de bash-agent, vanzelf:** na 5 mislukte rapporten achter elkaar, als RzSense het terugvraagt, of (door een los bewakertje, `rzsense-fallback.timer`) als er 10 minuten geen rapport is aangekomen, ook als het bestand van de Go-agent zelf stuk is. Na een terugval wacht de Go-agent een uur voor hij het opnieuw probeert.
- Nieuw commando `rzsense back`: met de hand terug naar de bash-agent. `rzsense status` zegt wie het werk doet en waarom er eventueel is teruggevallen.
- De bash-agent houdt zijn instellingen en sleutel. Een nieuwe sleutel of een nieuwe vingerafdruk van het certificaat van RzSense schrijft de Go-agent in de bestanden van de bash-agent, zodat teruggaan altijd werkt.
- Het installatiecommando zet nu ook het bewakertje neer. Voer het op een server waar de proef al loopt één keer opnieuw uit; zonder bewakertje neemt de Go-agent niet over.
- **Windows:** geen wijzigingen in de werking.

## 0.12.0 – 2026-11-27
- **Linux: de Go-agent werkt zichzelf bij.** Heeft RzSense een nieuwere versie, dan haalt de agent die op en vervangt hij zichzelf. Alleen als de handtekening van de ontwikkelaar klopt (de agent controleert dat zelf, zonder openssl), de SHA-256 overeenkomt, de versie echt nieuwer is en het nieuwe bestand op deze server kan draaien. Anders blijft de huidige versie staan en staat de reden in RzSense en in `rzsense status`.
- `REMOTE_UPDATE=0` in de instellingen van de agent zet dit uit, net als bij de bash-agent.
- De timer van de proef mag daarvoor in `/usr/local/bin` schrijven. Een proef die met een oudere versie is geïnstalleerd, heeft die ruimte nog niet: voer het installatiecommando één keer opnieuw uit.
- **Windows:** geen wijzigingen in de werking.

## 0.11.0 – 2026-11-27
- **Linux: details per dienst.** Voor elke dienst met een check: de status van systemd, het hoofdproces, herstarts, sinds wanneer hij draait, de poorten van zijn processen (getest op de server zelf), zelf opgegeven poorten en sockets, een test die bij de dienst past (webserver, database, Redis, SSH, mail, DNS, tijd) en de fouten in het log van het laatste kwartier.
- **Linux: extra tests** uit RzSense (een URL, met of zonder verwachte tekst, of een poort) en de **lijst met diensten** om uit te kiezen.
- Een eigen testscript (`SERVICE_TEST_DIR`) voert de Go-agent in de proef niet uit: dat doet de bash-agent al, en een tweede keer draaien kan iets op de server veranderen.
- **Windows:** geen wijzigingen in de werking.

## 0.10.0 – 2026-11-27
- **Linux: certificaten.** Per bron uit `CERTS` en uit de testlijst van de bash-agent: een PEM-bestand (ook met jokertekens) of `host:poort`. Dezelfde velden als de bash-agent: naam, uitgever (de organisatie, anders de naam), vervaldatum, of het vertrouwd wordt, en de hele keten met het certificaat dat het eerst verloopt. Zonder het programma `openssl`. De uitkomst wordt een uur bewaard (`CERT_INTERVAL`), net als bij de bash-agent.
- **Linux: processen.** Per proces-check het aantal, de PID's, CPU, geheugen en wanneer het oudste proces startte, en de lijst met wat er draait om uit te kiezen. Rechtstreeks uit `/proc`, met dezelfde regels als de bash-agent (geen kernelprocessen, niet de agent zelf; zoeken op naam, op het programma uit de opdrachtregel of op een patroon).
- **Linux:** de timer van de proef mag certificaten onder `/home` en `/root` lezen (alleen lezen), zoals de bash-agent.
- **Windows:** geen wijzigingen in de werking.

## 0.9.0 – 2026-11-27
- **Linux: luisterende poorten.** De Go-agent meldt de luisterende TCP-poorten met adres en proces, met dezelfde uitkomst als `ss -tlnp` in de bash-agent: `0.0.0.0`, `::` (alleen IPv6), `*` (IPv4 en IPv6 samen) en een adres aan een interface (`127.0.0.53%lo`). De gegevens komen rechtstreeks van de kernel; het programma `ss` is niet meer nodig.
- **Linux: diensten.** De status (`systemctl is-active`) van de diensten waar RzSense een check op heeft. De lijst komt uit de testlijst die de bash-agent al bewaart en uit `SERVICES`; de Go-agent leest die alleen.
- **Linux:** `rzsense status` meldt ook goed dat de proef loopt op een server zonder systemd (cronjob).
- **Windows:** geen wijzigingen in de werking.

## 0.8.0 – 2026-11-27
- **Linux: het commando `rzsense`** (proef naast de bash-agent). Dezelfde code als de Windows-agent bouwt nu ook voor Linux (amd64, arm64 en armv7): één bestand zonder afhankelijkheden, ondertekend met dezelfde sleutel.
  - `rzsense status`, `rzsense test` en `rzsense doctor` (loopt alles na en zegt in gewone taal wat er mis is en hoe je het oplost), `rzsense collect` en `rzsense shadow`.
  - **Proefronde (`shadow`):** meet hostnaam, opstarttijd, CPU, geheugen en schijven op dezelfde manier als de bash-agent, en stuurt dat versleuteld naar RzSense (1.339.0) om te vergelijken. De Go-agent leest de instellingen en de sleutel van de bash-agent alleen; hij verandert niets op de server en neemt niets over.
- **Windows:** geen wijzigingen in de werking.

## 0.7.0 – 2026-11-26
- **Wifi:** de agent meldt zijn eigen wifi-verbinding (wifi-netwerk, access point, band, kanaal, Wi-Fi-standaard, signaal en verbindingssnelheid, uit `netsh wlan show interfaces`, ook in een Nederlandse of Duitse Windows). RzSense 1.328.0 toont dat bij *Netwerk → Netwerksnelheid*.

## 0.6.0 – 2026-11-24
- **Reserve-RzSense**: RzSense geeft het adres door; zijn het gewone adres en het reserve-adres allebei niet bereikbaar, dan gaat het rapport (versleuteld met de eigen sleutel) daarheen. Een antwoord van de reserve verandert geen sleutel, adressen of opdrachten.
- **Overstappen naar een ander adres** als RzSense erom vraagt (Agent Manager → Adres van RzSense): eerst een ondertekende proef, alleen bij een kloppend antwoord overstappen; de uitkomst gaat mee met het volgende rapport.
- **Twee vingerafdrukken** per adres (`sha256//A;sha256//B`): het huidige en een klaargezet nieuw certificaat.
- Het rapport zegt per adres hoe het certificaat gecontroleerd wordt (`url_pin`, `url_fb_pin`).

## 0.5.0 – 2026-11-24
- **Aanmelden met een uitrolcode**: `rzsense-agent.exe install --url … --enroll CODE`. RzSense maakt de server dan zelf aan (naam = computernaam). Is de agent al gekoppeld, dan wordt de code niet gebruikt (alleen bijwerken).
- **MSI** (`rzsense-agent.msi`, gebouwd met WiX door GitHub Actions) met de eigenschappen `URL`, `ENROLL` en `PIN`, voor groepsbeleid of een beheerprogramma. De MSI stopt de service bij bijwerken en verwijdert hem bij verwijderen; de uitrolcode komt niet in de logboeken van Windows Installer.

## 0.4.0 – 2026-11-24
- **Fase 4: Windows-updates installeren** als RzSense erom vraagt (Updates: met de hand, in het onderhoudsvenster of elke dag): alleen beveiligings- en kritieke updates, of alles. Op de achtergrond via de Windows Update-API, met een vast, ingebouwd script; licenties worden geaccepteerd; nooit een herstart. De uitkomst gaat meteen naar RzSense (lukt dat niet, dan met het volgende rapport).
- De lijst met klaarstaande updates gaat nu ook naar **Updates** (KB-nummer, titel, beveiliging, soort), en per beveiligingsupdate de **CVE's** naar **Kwetsbaarheden**.
- Na installeren zoekt de agent meteen opnieuw naar updates.

## 0.3.0 – 2026-11-24
- **Fase 3: IDS en EDR.** Leest de belangrijke beveiligingsgebeurtenissen (System, Security, Microsoft Defender, PowerShell en Sysmon) en stuurt alleen wat ertoe doet: nieuwe services en geplande taken, nieuwe gebruikers en groepsleden, gewiste logboeken, malware, Defender uitgezet, verdachte PowerShell-scripts en een webserver of database die een shell start.
- **Microsoft Defender**: status van de realtime-bescherming en leeftijd van de definities (eens per 15 minuten).
- **Blokkeren** (modus *blokkeren* van het IDS) en **isoleren** via de Windows Firewall, in de regelgroepen *RzSense* en *RzSense-isolatie*. Bij isoleren blijven RzSense, loopback en de toegestane netwerken bereikbaar; kan de agent het adres van RzSense niet vinden, dan isoleert hij niet.
- **IIS-logs**: per IP een samenvatting (aantal, 404, 401/403, scanner, paden met een foutcode, nooit de querystring) voor de webaanvallen.
- **Logbestanden op Windows** (IIS, Windows Firewall, SMTP, DNS) naar de pagina Logs, per bestand een eigen plek.
- Nieuwe opdrachten: `sysmon <pad naar Sysmon64.exe>` (installeert Sysmon met een ingebouwde, rustige instelling; de agent downloadt Sysmon nooit zelf) en `audit` (procesaudit met opdrachtregel en PowerShell-scriptlogging).

## 0.2.0 – 2026-11-24
- **Fase 2: logs en logins.** Windows-logboeken (System, Application, Security, Sysmon, Defender, PowerShell …) naar de pagina **Logs**, met de tekst zoals Logboeken hem toont. Per logboek een bladwijzer: niets dubbel, en lukt versturen niet, dan de volgende keer vanaf dezelfde plek.
- **Log-checks** op een Windows-logboek (doel bv. `System`, zoekpatroon bv. `onverwacht beëindigd`).
- **Logins** uit het Beveiliging-logboek: gelukte console- en RDP-logins, en mislukte logins (ook via het netwerk, bv. SMB), per IP-adres opgeteld.
- **Certificaten**: via `host:poort`, en uit de certificaatopslag van de computer (Persoonlijk, Webhosting, Extern bureaublad), om bij een SSL-check uit te kiezen.
- **Windows Update**: hoeveel updates er klaarstaan (en hoeveel kritiek of belangrijk), op de achtergrond eens per 6 uur.

## 0.1.0 – 2026-11-24
- **Eerste versie (fase 1: monitoring)** voor Windows Server 2019, 2022 en 2025 (64-bit), als Windows-service *RzSense Agent* (LocalSystem).
- Installeren en koppelen in één opdracht: `rzsense-agent.exe install --url … --pair CODE`. Een eigen certificaat van RzSense wordt vastgezet (`--pin`), net als bij de Linux-agent.
- Versleuteld en ondertekend, precies zoals de Linux-agent (AES-256 en HMAC-SHA256); de eigen sleutel staat versleuteld met DPAPI.
- Meet elke minuut: CPU, geheugen en wisselbestand, vaste schijven (C:, D: …), opstarttijd, wachtende herstart, luisterende poorten met het proces, de status van bewaakte Windows-services, en proces-checks. De lijst met services en processen om uit te kiezen gaat mee.
- Bijwerken vanuit RzSense: alleen een .exe met een geldige ed25519-handtekening; Windows start de service daarna opnieuw.
- Reserve-adres (`--fallback`) als het gewone adres niet bereikbaar is.
