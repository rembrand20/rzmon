# Changelog van de agent

De agent (op Linux-servers en in de Home Assistant-add-on) heeft een eigen versienummer, los van RzMon. Gaat er alleen in RzMon iets veranderen, dan hoef je de agents niet bij te werken.
Deze lijst staat ook in de add-on: Home Assistant toont hem bij een update. Wat er in RzMon zelf verandert, staat in de [CHANGELOG van RzMon](https://github.com/rembrand20/rzmon/blob/main/CHANGELOG.md).

Tot en met 1.45.0 liep het nummer gelijk met RzMon. Wat er tot dan aan de agent op Linux-servers veranderde, staat in de changelog van RzMon; hieronder staat tot dan alleen wat de add-on betreft.

## 1.134.0 – 2026-12-16
- **De relay kent de Standby (RzSense 1.431.0).** Draait deze agent een relay, dan krijgt de relay ook het adres van de Standby. De relay gaat daarheen als de Active ruim een minuut niet antwoordt of zegt dat de Standby het werk heeft, en terug zodra de Active het weer doet. Weigert RzSense een rapport, dan krijgt de agent achter de relay de reden mee.

## 1.133.0 – 2026-12-16
- **De reden van een weigering staat erbij (RzSense 1.430.0).** Weigert RzSense of de Standby een rapport (HTTP 403), dan schrijft de agent de reden in zijn log, bv. *De Standby weigert dit rapport: nieuw IP-adres …*. Die reden komt ook in de regel *Geen contact met RzSense van … tot …* in het Logboek van RzSense. Met een oudere RzSense blijft het zoals het was.

## 1.132.0 – 2026-12-11
- **RzPKI (RzSense 1.421.0).** Krijgt de agent de root van RzPKI, dan controleert hij het certificaat van RzSense daarmee (`curl --cacert`) in plaats van alleen met de vingerafdruk. Gaf RzSense een terugval mee, dan gebruikt de agent bij een fout de vingerafdruk en meldt hij dat. `rzmon-agent --status` laat zien hoe het certificaat gecontroleerd wordt.
- **Clientcertificaat (mTLS).** Vraagt RzSense erom, dan maakt de agent zelf een sleutel (EC P-256; die verlaat de server nooit) en een aanvraag. Het certificaat dat terugkomt, wordt alleen gebruikt als het bij die sleutel hoort. Alles staat in de sleutelmap van de agent (`client.key`, `client.crt`, `pki-ca.pem`).

## 1.131.0 – 2026-12-11
- **Mailwachtrij.** Draait er Postfix of Axigen op de server, dan stuurt de agent mee hoeveel mails er in de wachtrij staan, hoeveel daarvan uitgesteld zijn (Postfix) en hoe oud de oudste is. Alleen tellen: nooit de inhoud of adressen. Voor Axigen moet de agent als root draaien (de wachtrijmap `/var/opt/axigen/queue` is alleen voor root leesbaar).

## 1.130.0 – 2026-12-09
- **Opruimen op verzoek.** Met de knop *Opruimen* bij een diskcheck in RzSense (na je wachtwoord) doet de agent één vaste actie: de journal inkorten tot 500 MB, losse Docker- of Podman-images en de build-cache weghalen, of de pakketcache legen. RzSense stuurt alleen de naam van de actie, nooit een pad of commando. De agent meldt hoeveel ruimte vrijkwam. `CLEANUP=0` in `/etc/default/rzmon-agent` zet het op die server altijd uit.
- **Nu zoeken.** Vraagt RzSense erom (de knop *Nu zoeken*, of de disk groeit hard), dan zoekt de agent meteen wat de disk vult, ook onder de drempel.

## 1.129.0 – 2026-12-09
- **Wie gebruikt de CPU en het geheugen?** In dezelfde 2 seconden als de CPU-meting meet de agent per programma de CPU en het geheugen. De 5 grootste gaan mee naar RzSense, met de dienst of container, de gebruiker en het begin van de opdrachtregel. Op een server met ZFS stuurt hij ook de grootte van de ZFS-cache mee. RzSense zet dit in de melding als de CPU- of RAM-check te hoog is.
- **Wat vult de disk?** Zit een disk op of boven de drempel van zijn check in RzSense, dan zoekt de agent de 5 grootste bestanden, de mappen met de meeste ruimte en wat sinds de vorige keer groeide:
  - hooguit elke 6 uur, eerder als de disk 2 procentpunt voller werd;
  - met de laagste voorrang (`nice`, `ionice`) en hooguit 60 seconden;
  - niet op netwerkschijven;
  - alleen namen en groottes, nooit de inhoud.

## 1.128.0 – 2026-12-07
- **Zelf overstappen op de Go-agent.** Vraagt RzSense het (*Automatisch overstappen op de Go-agent*), dan haalt de agent de Go-agent (`rzsense`) op bij je eigen RzSense, controleert de handtekening van de ontwikkelaar (dezelfde sleutel als bij zijn eigen updates) en zet hem neer als proef naast zichzelf. Het inrichten (proefdienst, bewakertje voor de terugval, daemon) doet de Go-agent zelf met `rzsense setup`, in een eigen systemd-eenheid. Lukt het niet, dan blijft alles zoals het was en probeert de agent het na 6 uur opnieuw. Niet op de Home Assistant-add-on, een relay of TrueNAS, en niet zonder systemd. Op een server zelf uitzetten: `GO_AUTO=0` in `/etc/default/rzmon-agent` (dat wint altijd).

## 1.127.1 – 2026-12-07
- **Geen ruis meer in het log van MariaDB/MySQL.** De diepere controle van diensten opende elke minuut een verbinding met de poort van de database en sloot die meteen weer. MariaDB schreef dat steeds als waarschuwing in zijn log (*Aborted connection … user: 'unauthenticated' … closed normally without authentication*). Bij MariaDB en MySQL test de agent de poorten nu niet meer met een kale verbinding: dat de poort luistert, weet hij al van het systeem, en of de database antwoordt, zegt `mariadb-admin ping` via de socket. Staat dat programma er niet op, dan leest de agent de begroeting hooguit eens per kwartier.

## 1.127.0 – 2026-12-05
- **De agent geeft door wat je op de server zelf uitzet.** Instellingen als `IDS_BLOCK=0`, `HEAL=0`, `COMMANDS=0` of `COMMANDS=nobody`, `WATCHDOG=0` en een lege `LOG_DIRS_MAX` gaan nu mee in het rapport (alleen welke, niet de rest van het bestand). RzSense laat ze zien als **🔒 Op deze server uit** en wacht niet meer op iets wat de agent toch niet doet. Het blijven grenzen: RzSense kan ze niet veranderen.

## 1.126.2 – 2026-12-05
- **De Go-agent en de RzSense-container tellen als RzSense zelf.** De IDS van de agent herkende eigen processen aan een dienst met een naam als `rzmon-agent.service`, maar niet aan `rzsense.service`. Zo heet de daemon van de Go-agent, en via quadlet ook de container van RzSense. Hun processen en verbindingen zag de IDS dus als vreemd, en de agent kon ze stoppen. Nu niet meer.

## 1.126.1 – 2026-12-04
- **RzSense in zijn eigen container wordt nooit gestopt.** Vraagt RzSense om een proces te stoppen dat bij de container van RzSense zelf hoort (een eigen omgeving met daarin de bestanden van RzSense), dan doet de agent dat niet.

## 1.126.0 – 2026-12-04
- **Alleen afleveren bij de actieve node.** Heeft de passive node (reserve-RzSense) het werk overgenomen, dan gaan de rapporten en logs daarheen, zonder eerst de hoofdserver te proberen. Zegt de passive node dat hij weer stand-by is, dan gaat de agent terug naar de hoofdserver. Neemt geen van beide aan, dan bewaart de agent zijn metingen. Zo levert hij nooit af bij een node die het werk niet doet. In de Agent Manager zie je welke node actief is.
- **Post-quantum voorbereid:** naast de handtekening van de ontwikkelaar (ed25519) kan een update een tweede handtekening krijgen met ML-DSA-65. Staat de publieke sleutel in de agent en kent OpenSSL op de server ML-DSA (3.5 of nieuwer), dan moet ook die kloppen. Anders telt alleen ed25519, zoals nu.

## 1.125.0 – 2026-12-02
- **RzSense in een container bijwerken.** Draait RzSense op deze server als container (podman of docker, via quadlet of compose), dan is de agent de hulpdienst voor bijwerken: RzSense zet in zijn datavolume een verzoek neer, de agent haalt de image van die versie op en start de container opnieuw. Zo werkt ook een reserve-RzSense in een container zich vanzelf bij. Alleen de image van RzSense (`ghcr.io/rembrand20/rzsense`) en alleen een versienummer: geen vrije commando's. In het volume schrijft de agent nooit door een link heen. Uit: `RZSENSE_SELFUPDATE=0` in `/etc/default/rzmon-agent`.

## 1.124.0 – 2026-12-01
- **Pas na een aantal mislukte rapporten naar de reserve-RzSense.** De agent probeerde de reserve bij elke mislukte poging meteen. Nu pas na een aantal mislukte rapporten achter elkaar (RzSense geeft het aantal mee, standaard 3); tot dan bewaart hij zijn metingen en stuurt hij ze later mee. Gelukt via de hoofdserver, dan begint het tellen opnieuw.
- **Zelf instellen op de server:** `RESERVE_AFTER=1..10` (het aantal) en `MONITOR_URL_RESERVE=` (een eigen adres voor de reserve) in `/etc/default/rzmon-agent`; die winnen van RzSense.
- **De agent meldt wat hij van de reserve weet** (adres, aantal, hoeveel er nu mislukt zijn, en of het laatste rapport via de reserve ging). RzSense toont het in de Agent Manager.

## 1.123.12 – 2026-11-30
- **WAF: de agent kijkt welke regels SWAG nog mist.** Staat de WAF op "wacht op SWAG", dan kijkt de agent welke van de vier regels (de mod, de sleutel en de twee adressen van CrowdSec) SWAG al heeft. Alleen de namen gaan naar RzSense, nooit de waarden.

## 1.123.11 – 2026-11-30
- **De WAF startte niet als de centrale dienst van CrowdSec je installatie weigerde ("authenticate watcher … Forbidden").** Met *delen met de community* aan meldt CrowdSec zich aan bij die dienst; weigert die, dan start CrowdSec helemaal niet, en de WAF dus ook niet. De agent laat CrowdSec zich nu eerst één keer opnieuw aanmelden (de container wordt opnieuw aangemaakt). Weigert de dienst weer, dan draait de WAF verder zonder delen, en dat zie je bij de WAF in RzSense en in het logboek. Zet je delen uit en weer aan, dan probeert de agent het opnieuw.

## 1.123.10 – 2026-11-30
- **De WAF startte niet: "unable to compile filter IpInRange(req.ClientIP, …)".** De regel "je eigen netwerk nooit tegenhouden" gebruikte sinds agent 1.123.1 een veld dat in deze regels van CrowdSec niet bestaat (`req.ClientIP`). CrowdSec kon de instellingen daardoor niet laden en de WAF bleef uit. De regel gebruikt weer `req.RemoteAddr`: daarin zet CrowdSec het IP-adres van de bezoeker (niet dat van SWAG).

## 1.123.9 – 2026-11-28
- **Valse melding "Docker-socket voor iedereen schrijfbaar" (IDS, hardening).** Is `/var/run/docker.sock` een snelkoppeling, zoals bij podman-docker, dan las de agent de rechten van de snelkoppeling zelf (die staan altijd open) in plaats van die van de socket. Hij kijkt nu naar de socket waar de snelkoppeling naar wijst.

## 1.123.8 – 2026-11-28
- **Programma's zag op servers met systemd vrijwel niets.** Om containers over te slaan telt de agent alleen programma's in dezelfde omgeving, maar hij vergeleek met zijn eigen omgeving. De dienst draait met een eigen `/tmp` (`PrivateTmp`) en heeft daardoor een eigen omgeving, dus hij zag bijna alleen zijn eigen processen. Hij vergelijkt nu met de omgeving van de server zelf. Na het bijwerken meldt hij één keer alle programma's die draaien.

## 1.123.7 – 2026-11-28
- Interne volgorde in de agent aangepast, zodat de ransomwaretest het logboek weer vindt. Voor de werking verandert er niets ten opzichte van 1.123.6.

## 1.123.6 – 2026-11-28
- **Tijdelijk sudo en een account vergrendelen werkten niet op servers met systemd.** De dienst van de agent draait afgeschermd (`ProtectSystem=full`), en dan is `/etc` alleen-lezen. Het bestand in `/etc/sudoers.d` kon daardoor niet geschreven worden, en `usermod` kon `/etc/shadow` niet aanpassen. Alleen die schrijfacties lopen nu via een tijdelijke systemd-eenheid; de rest van de ronde blijft afgeschermd. Met cron of op TrueNAS veranderde er niets: daar werkte het al.
- **Een mislukte aanvraag voor tijdelijk sudo bleef stil.** Kon de agent het bestand niet maken, dan ging hij gewoon door zonder melding. Nu meldt hij het aan RzSense en in het logboek, met de reden.

## 1.123.5 – 2026-11-27
- **WAF: de OWASP-regelset stond verkeerd in de configuratie van CrowdSec.** De lijst met regels die alleen melden stond dubbel op één regel (`- crowdsecurity/crs  - crowdsecurity/crs`). CrowdSec kreeg daardoor een regel met een naam die niet bestaat: in de stand *alleen zeker* werd de OWASP-regelset niet geladen, in de stand *detecteren* stond er een onzinregel tussen. De lijst staat nu goed; de WAF herstart één keer om de nieuwe configuratie te laden.

## 1.123.4 – 2026-11-27
- **Mislukte logins bij Vaultwarden werden niet geteld.** Vaultwarden zet een punt achter het adres in zijn log (`IP: 1.2.3.4. Username: …`). De agent stuurde die punt mee, en RzSense herkende het adres dan niet. De punt gaat er nu af.

## 1.123.3 – 2026-11-27
- **Hardening: de controle op extra beheerders (UID 0) kwam nooit aan.** De agent las hem wel uit, maar liet hem bij het versturen weg door een fout in het filter op de naam. Heeft een server naast `root` nog een account met UID 0, dan zie je dat nu bij **🛡️ Hardening**.

## 1.123.2 – 2026-11-27
- **Een logbestand dat een symlink is, werd verkeerd gelezen.** De agent nam de grootte van de link in plaats van die van het bestand: de eerste keer begon hij midden in een regel, en daarna las hij het bestand steeds opnieuw vanaf het begin. Dat gold voor log-checks, logs verzamelen, het auth-log (`AUTH_SOURCE=file`), de logs van webdiensten en het log van Suricata. Nu volgt hij de link. Zo'n bestand wordt na deze update één keer opnieuw vanaf het begin gelezen.

## 1.123.1 – 2026-11-26
- **WAF startte niet ("de WAF antwoordt na … minuten nog niet").** CrowdSec stopte steeds bij het laden van de AppSec-instellingen van RzSense. De agent laat CrowdSec die nu rechtstreeks uit een eigen bestand laden (`appsec_config_path`), in plaats van ze via de hub op naam op te zoeken; de container wordt daarvoor één keer opnieuw aangemaakt.
- **WAF: je eigen netwerk werd niet herkend.** De regel "eigen netwerk nooit tegenhouden" keek naar het adres van SWAG in plaats van dat van de bezoeker. Nu naar het echte IP-adres van de bezoeker.
- **WAF: de echte reden als CrowdSec niet start.** Stopt de container steeds, dan zie je meteen de volledige reden uit het log (zonder de lange aanloop), met een tip, in plaats van een afgekapte regel na 10 minuten.

## 1.123.0 – 2026-11-26
- **Wifi zonder iw:** heeft de server een wifi-kaart maar geen `iw`, dan meldt de agent dat. RzSense 1.329.0 laat de agent `iw` dan zelf installeren (via apt of dnf, zoals iperf3), zodat de wifi bij *Netwerk → Netwerksnelheid* verschijnt. `iw` staat nu ook in de lijst met hulpmiddelen die de agent meldt.

## 1.122.0 – 2026-11-26
- **Wifi:** heeft de server een verbonden wifi-kaart en staat `iw` erop, dan meldt de agent zijn wifi: wifi-netwerk, access point, band, kanaal, kanaalbreedte, Wi-Fi-standaard, signaal en verbindingssnelheid. RzSense 1.328.0 toont dat bij *Netwerk → Netwerksnelheid*.

## 1.121.0 – 2026-11-26
- **Reverse proxy: knop "Toegang aanvragen".** Op de pagina *Geen toegang* van de site van RzSense staat nu een knop waarmee een onbekend apparaat toegang vraagt (RzSense 1.327.0). Op je andere sites staat de knop er niet. Het beleid wordt één keer opnieuw doorgevoerd.

## 1.120.1 – 2026-11-26
- **WAF bleef op "de WAF start nog (regels laden)" staan.** Gaf de zelftest van de WAF geen 200 of 403 (bijvoorbeeld 401 of geen verbinding), dan bleef de agent eindeloos "starten" melden. Na 10 minuten zonder geldig antwoord meldt hij nu een fout met de reden: de HTTP-code (401 = sleutel geweigerd, 404 = AppSec niet geladen) of de verbindingsfout, en de laatste foutregel uit het log van de container.

## 1.120.0 – 2026-11-26
- **ClamAV: waar een map in de app zit.** Bij de voorgestelde uploadmappen stuurt de agent nu ook de plek in de container mee (bv. `/data` of `/config`), zodat RzSense ze per app kan tonen.

## 1.119.2 – 2026-11-26
- **WAF: het netwerk `rzsense` kon niet aangemaakt worden met podman** (*read-only file system*). De agent-service maakt `/etc` alleen-lezen (`ProtectSystem=full`), en podman bewaart zijn netwerken in `/etc/containers/networks`. Waar podman staat, mag de agent nu in `/etc/containers` schrijven (`ReadWritePaths`). Bestaande agents krijgen dat bij de update; tot dan noemt de foutmelding `sudo rzmon-agent-setup --update`.

## 1.119.1 – 2026-11-25
- **WAF: de echte fout als het netwerk niet aangemaakt kan worden.** Lukte `podman network create rzsense` (of `docker`) niet, dan gooide de agent de fout weg en startte hij de WAF toch, met alleen *network not found* als gevolg. Nu staat de echte reden bij de WAF, met de opdracht om het zelf te proberen, en start hij de container pas als het netwerk er is.

## 1.119.0 – 2026-11-24
- **Levensteken bij "agent stil":** de bewaker (`rzmon-agent-guard`) draait nu elke minuut. Blijft het rapport langer dan 3 minuten uit, dan stuurt hij een klein levensteken naar RzSense (alleen versleuteld met de eigen sleutel): de server leeft, of er een ronde loopt en hoe lang, de laatste fout, wat de bewaker deed en de belasting. Het telt niet als rapport.
- **Bewaker grijpt eerder in:** na 6 minuten zonder rapport (was 15; `GUARD_MIN`).
- **Opgelost: Suricata (proxynetwerk) werd steeds herstart.** De regels werden elke ronde opnieuw opgehaald, omdat `suricata-update` het regelbestand niet herschrijft als er niets veranderd is (het bleef dus "ouder dan een dag"). Elke herstart maakte de ronde minuten langer, en soms kwam er daardoor te lang geen rapport ("agent stil"). Nu één keer per dag, en alleen herstarten als de regels echt veranderden.
- **Opgelost: `sudo rzmon-agent-setup` werkte niet op Rocky/RHEL** ("command not found": `/usr/local/sbin` zit daar niet in het pad van sudo). Nu ook een koppeling in `/usr/sbin`.

## 1.118.0 – 2026-11-21
- **🩺 Bewaker:** een eigen systemd-timer (`rzmon-agent-guard`, elke 5 minuten), los van de gewone ronde. Rapporteert de agent 15 minuten niet (`GUARD_MIN`):
  - een ronde die al meer dan 10 minuten loopt: stoppen;
  - de timer staat stil: weer starten;
  - al 5 minuten geen ronde: er een starten;
  - lopen de rondes wel maar komt het rapport niet aan: niet herstarten (dat helpt dan niet), alleen een notitie met de reden in het logboek.
  - Hooguit 3 ingrepen per uur; elke ingreep in het logboek van RzSense. `GUARD=0` zet hem uit. Komt mee bij `--update` en de update vanuit RzSense.
- **Nachtlogboek:** lukt het versturen een tijd niet, dan zet de agent na herstel één regel in het logboek: van wanneer tot wanneer, hoeveel pogingen en de reden (bv. geen verbinding, of RzSense weigerde het rapport).

## 1.117.1 – 2026-11-20
- **ClamAV start weer als hij gestopt is** (RzSense 1.303.0): na een herstart van de server bleef `rzsense-clamav` uit (exit 143), omdat Podman een container met `unless-stopped` niet vanzelf start. De agent start hem nu opnieuw, hooguit elke 10 minuten en alleen met genoeg vrij geheugen; lukt het niet, dan staan de reden en de laatste logregels erbij. Zo deed hij het al voor Suricata.
- **Geen dubbele ClamAV meer:** ClamAV blijft in de engine waarin hij gemaakt is. Een tweede `rzsense-clamav` in de andere engine (echte Docker naast Podman) haalt de agent weg.
- **Containers niet meer twee keer:** is `docker` eigenlijk Podman (pakket `podman-docker`), dan telt de agent de containers niet nog eens als Docker-containers.

## 1.117.0 – 2026-11-20
- **Meetpunt van buitenaf** (RzSense 1.300.0): kies je deze server in RzSense als meetpunt (Instellingen → Bescherming → Van buitenaf), dan probeert hij de adressen en poorten die RzSense meegeeft met een gewone TCP-verbinding (bash, 64 tegelijk, 2 seconden per poort) en stuurt hij de open poorten terug. Geen extra programma's, nooit privé-adressen, hooguit 50 seconden per rapport. Op andere servers doet de agent niets nieuws.

## 1.116.0 – 2026-11-20
- **Een nette pagina bij geweigerde toegang** (RzSense 1.299.1): wie op de reverse proxy wordt tegengehouden, ziet nu een korte pagina in het Nederlands en Engels met de reden (alleen vanaf het eigen netwerk, adres geblokkeerd, of scanner), in plaats van de kale 403 van nginx. Er komt geen extra bestand bij: de pagina staat in de nginx-instellingen van RzSense. De agent voert het beleid daarvoor één keer opnieuw door, met de gewone controle (`nginx -t`, en terugzetten als een site daarna niet meer antwoordt).

## 1.115.0 – 2026-11-20
- **Updates herkennen** (RzSense 1.295.0): de agent geeft nu ook door of dnf, yum, rpm, apt of dpkg op dit moment draait, en kijkt ook naar `dnf.log`, het downloaden (`dnf.librepo.log`), `yum.log` en `apt/term.log`. Zo weet RzSense dat er een update bezig is, ook al tijdens het downloaden van de mirrors, en ziet het die niet aan voor een aanval.

## 1.114.0 – 2026-11-20
- **Via een relay waar RzSense ophaalt** (RzSense 1.292.0, bijvoorbeeld in een DMZ). Zo'n relay bewaart het rapport en geeft het antwoord van RzSense pas bij een volgend rapport mee.
  - De agent onthoudt daarom de kenmerken (nonces) van zijn laatste 40 verzoeken, hooguit een dag. Hij neemt een antwoord alleen aan als het bij een daarvan hoort en met zijn eigen sleutel ondertekend is, en maar één keer.
  - "In de wachtrij" telt als verstuurd: geen foutmelding en geen meting in de eigen wachtrij.
  - Koppelen werkt ook zo: het antwoord met de sleutel komt bij de volgende poging.
  - De testlijst komt ook een ronde later; tot dan blijft de vorige gelden.
  - Logpakketjes staan bij de relay zodra die ze heeft.
- **De agent van zo'n relay** levert zijn eigen rapporten af bij zijn eigen relay (127.0.0.1), en controleert daarbij altijd het certificaat van die relay.
- De hartslag ("ik ben nog bezig") heeft een eigen kenmerk, zodat de relay hem niet voor een rapport aanziet.

## 1.113.0 – 2026-11-20
- **De agent blijft rapporteren als podman of docker niet antwoordt.** Dat gebeurt bijvoorbeeld 's nachts, als een image-update (podman-auto-update) de opslag op slot zet.
  - Voorheen wachtte elk containercommando zijn volle tijdslimiet. Op een reverse proxy (SWAG, WAF, ClamAV, Suricata) zijn dat er tientallen, dus één ronde duurde dan een half uur. In die tijd kwam er geen rapport, en RzSense meldde "agent stil".
  - Nu kijkt de agent eerst kort (8 s) of podman of docker antwoordt. Doet hij dat niet, of loopt er één commando af, dan slaat de agent de containeronderdelen die ronde over. CPU, geheugen, schijven, services en het rapport gaan gewoon door.
  - RzSense krijgt te horen welke engine niet antwoordde, en toont dat bij de agent.
- **Vangnet:** een ronde die toch blijft hangen, stopt na 10 minuten (`TimeoutStartSec` in de systemd-unit); de volgende ronde start dan gewoon. Bestaande installaties krijgen dit bij `--update` (of de update vanuit RzSense).

## 1.112.0 – 2026-11-18
- **Checks via de relay** (RzSense 1.289.0): een relay voert nu zelf de ping-, TCP- en HTTP-checks uit voor de servers en apparaten in zijn netwerk, als dat in RzSense aan staat bij het netwerk. Dat werkt ook voor apparaten zonder agent, zoals een printer, NAS of switch.
  - De checks lopen elke ronde naast elkaar, elk met een eigen tijdslimiet (ping 10 s, TCP 5 s, HTTP 15 s), hooguit 64.
  - De uitkomst gaat mee in het rapport.
  - Alleen adressen en URL's zonder opties of spaties; nooit via een shell.
  - Mislukt een ping omdat ping ontbreekt, dan zegt de relay dat erbij.

## 1.111.0 – 2026-11-18
- **Reserve-RzSense** (RzSense 1.287.0): RzSense geeft de agent het adres van de reserve mee. Bereikt de agent zijn RzSense niet, ook niet via het reserve-adres, dan probeert hij de reserve. Dat gaat alleen versleuteld met zijn eigen sleutel.
  - Is de reserve nog stand-by (hij ziet de hoofdserver nog), dan zegt hij "later" en houdt de agent zijn metingen vast, zoals altijd als RzSense even weg is.
  - Neemt de reserve het werk over, dan komen de metingen daar binnen, ook de bewaarde.
  - Elk rapport probeert eerst weer het gewone adres, dus de agent gaat vanzelf terug als de hoofdserver terug is.
  - Van de reserve neemt de agent nooit een sleutel, vingerafdruk of nieuw adres over.
- `rzmon-agent-setup --status` toont "🛟 de reserve-RzSense" als een rapport via de reserve ging.

## 1.110.0 – 2026-11-18
- **Losse relay-agent** (`rzmon-agent-relay`, RzSense 1.283.0): de relay draait nu ook zonder container, als eigen agent op een Linux-server met systemd. Hij draait als gebruiker `rzrelay`, niet als root, naast een gewone agent. Hij meldt dat hij een losse agent is, zodat RzSense hem bij de juiste server zet.
- **Bijwerken van de losse relay-agent** met de knop in RzSense of automatisch: de agent zet alleen een verzoek neer, en een kleine root-dienst haalt de nieuwe versie op en installeert alleen als de handtekening van de ontwikkelaar klopt.
- De agent stuurt een **gehashte machine-id** mee (niet de id zelf), zodat RzSense een losse relay-agent bij de server op dezelfde machine kan zetten.

## 1.109.0 – 2026-11-18
- **RzSense Relay**: de agent kan in de nieuwe relay-container draaien (RzSense 1.282.0). Daar geeft hij het doorstuurprogramma door uit welke netwerken het verkeer mag aannemen, naar welk adres van RzSense (met de controle van het certificaat), en een sleutel om het IP-adres van de agents mee te ondertekenen (afgeleid van de eigen sleutel). Hij meldt de vingerafdruk van het certificaat van de relay, de poort, de adressen en hoe druk de relay het heeft. In de container werkt de agent zichzelf niet bij: dat gaat met een nieuwe image.
- Gewone agents hoeven niets: een agent vanaf 1.53.0 kan al via een relay rapporteren.

## 1.108.0 – 2026-11-15
- **Toegestane apparaten van RzSense per site**: zet je in RzSense bij een site *Toegestane apparaten* aan, dan laat de proxy je toegestane apparaten (hun eigen tag) daar van buiten door, ook als de site alleen vanaf je eigen netwerk mag, en zonder rate limit. Dichtgezette paden (virtual patching), de WAF, de IDS-blokkades en het inloggen bij de app blijven gewoon gelden. Alleen de tags van apparaten tellen, niet die van een noodlink.

## 1.107.0 – 2026-11-15
- **Vaste bestanden tellen niet meer mee voor de rate limit van de reverse proxy**: scripts, opmaak, afbeeldingen, iconen en lettertypes (en alles onder `/frontend_latest/` en `/static/`) worden niet meer afgeremd. Een dashboard van Home Assistant haalt er in één keer tientallen op; van buiten kreeg je dan `429` en in de app *Error while loading page*.
- **Nieuwe stand voor de rate limit: *ruim (apps)***: 50 verzoeken per seconde per adres met pieken tot 300, voor apps met een mobiele app (Home Assistant, Nextcloud, Jellyfin …). Inlogpaden van zo'n site (`/auth/…`, `/login` …) blijven onder de normale limiet, zodat wachtwoorden raden afgeremd blijft.

## 1.106.0 – 2026-11-15
- **Toegestane apparaten van RzSense komen weer langs de reverse proxy**: staat de site van RzSense op *alleen vanaf mijn netwerk*, dan laat de proxy nu precies de toegestane apparaten door (een eigen tag per apparaat, die RzSense meegeeft), plus de noodlink (`?nood=` en `?door=` op de hoofdpagina). Daarachter controleert RzSense zelf de apparaatsleutel en het inloggen. Het pad `/rz-open/` (1.104.0) is weg.

## 1.105.0 – 2026-11-15
- **Bevestigen, statuspagina en heartbeats van buiten werken weer**: staat de site van RzSense op de reverse proxy *alleen vanaf mijn netwerk*, dan laat de agent nu ook deze paden altijd door: bevestigen vanuit een Pushover-melding, de statuspagina met geheime link en heartbeats van buiten (elk met een eigen geheim token), plus de opmaak van de bevestigpagina. Alleen precies die paden; al het andere blijft van buiten dicht.

## 1.104.0 – 2026-11-15
- **Tijdelijk toegang van buiten**: staat de site van RzSense op de reverse proxy *alleen vanaf mijn netwerk*, dan laat de agent daar één pad altijd door: `/rz-open/`. Daar log je in met wachtwoord + 2FA om je adres een paar uur toe te laten. Al het andere op die site blijft van buiten dicht (403).

## 1.103.0 – 2026-11-15
- **Tellingen voor de pagina Reverse proxy ook met de gewone access-log**: tot nu toe telde de agent alleen met het extra logbestand `rzsense.log` (SWAG) of de logs van Nginx Proxy Manager. Nu telt hij ook met de gewone `access.log`: verzoeken per statuscode, aangevallen paden en unieke bezoekers. Zonder `rzsense.log` staat alles onder één regel zonder site.

## 1.102.0 – 2026-11-14
- **Statistieken voor de pagina Reverse proxy**: de agent telt in het proxylog (SWAG `rzsense.log`, of de logs per site van Nginx Proxy Manager) per site het aantal verzoeken per statuscode (2xx, 3xx, 403, 404, 429, 444, 5xx en de rest) en hoeveel 403's naar slechte bots gingen, de aangevallen paden **zonder querystring**, en het aantal nieuwe unieke bezoekers van vandaag (een lijstje IP's van vandaag blijft op de server zelf). Er gaan alleen tellingen naar RzSense, geen logregels.

## 1.101.8 – 2026-11-14
- **Suricata (proxynetwerk) ziet hele pakketten**: de kernel plakte op de netwerkbrug van de proxy pakketten samen (offloading, GRO/TSO) tot blokken van ~13 KB; Suricata kapte die af ("truncated packet") en kon ze niet goed onderzoeken. De agent start Suricata nu met `capture.disable-offloading`: offloading staat uit zolang Suricata draait en gaat daarna vanzelf terug. Een bestaande container maakt de agent één keer opnieuw aan.

## 1.101.7 – 2026-11-14
- **Suricata (proxynetwerk) start ook als de containernaam vastzit in Podman**: is een restant van `rzsense-suricata` nog gekoppeld (mount), dan weigerde Podman het weg te halen ("is mounted and cannot be removed", "replacing mount point … file exists"). De agent haalt het nu weg met `--force`, maakt de vastgelopen koppeling los en probeert het opnieuw. Lukt dat niet, dan start hij Suricata onder een andere naam (`rzsense-suricata-2`) en onthoudt die; de oude naam is na een herstart van de server weer vrij.

## 1.101.6 – 2026-11-14
- **Opgelost: Suricata (proxynetwerk) "container name already in use"**: bleef er van een eerder, afgebroken aanmaken een restant van `rzsense-suricata` in de opslag van Podman achter, dan kon de agent de container niet opnieuw aanmaken (`podman rm -f` ziet zo'n restant niet). De agent ruimt het nu op met `podman rm --storage` en probeert het één keer opnieuw.

## 1.101.5 – 2026-11-14
- **Opgelost: Suricata (proxynetwerk) stopte meteen (exit 1)**: het startscript van het Suricata-image wil eigenaar worden van alles in `/etc/suricata`, maar de agent koppelde `disable.conf` alleen-lezen; daardoor stopte de container telkens direct (`chown: … Read-only file system`). Het bestand is nu schrijfbaar gekoppeld; een bestaande container maakt de agent één keer opnieuw aan.

## 1.101.4 – 2026-11-14
- **"Geen handtekening" zegt nu waarom**: kan `rzmon-agent-setup --update` de handtekening niet ophalen, dan staat erbij of RzSense er geen heeft (HTTP 404: werk RzSense bij) of dat iets ertussen hem tegenhoudt (HTTP 403/429: waarschijnlijk je reverse proxy).

## 1.101.3 – 2026-11-14
- **Suricata (proxynetwerk) start weer vanzelf**: was de container gestopt (fout bij het starten, of na een herstart van de server: Podman start `--restart unless-stopped` niet vanzelf zonder `podman-restart.service`), dan bleef hij uit en zag je alleen "de container draait niet". Nu toont de agent de status, de exitcode en de laatste logregels van Suricata, en start hij de container hooguit elke 10 minuten opnieuw.

## 1.101.2 – 2026-11-14
- **Verbindingstest bij een 403 van de reverse proxy**: krijgt de agent `403 Forbidden` van nginx (SWAG/NPM), dan legt de test uit dat je proxy deze server niet toelaat (bv. RzSense alleen vanaf je LAN), en wat je eraan doet: RzSense 1.263.0 laat je agent-servers vanzelf door, of zet het IP op de whitelist.

## 1.101.1 – 2026-11-14
- **Verbindingstest duidelijker** (`rzmon-agent-setup --test`): wijst het adres van RzSense naar een publiek IP-adres en is de poort niet bereikbaar, dan legt de test uit dat je router dat verkeer van binnen vaak niet terugstuurt (geen NAT-loopback), met twee oplossingen: de naam in je eigen netwerk naar het LAN-adres laten wijzen (DNS-rewrite in AdGuard/Pi-hole of `/etc/hosts`), of het LAN-adres als reserve instellen met `--fallback`. De firewall-tip noemt nu `https` als je via https verbindt.
- **Opgelost:** een mislukte verbindingstest gaf twee keer "Fout op regel 409 …" erachter, alsof het script zelf kapot was. Nu stopt de test gewoon met de uitleg.

## 1.101.0 – 2026-11-14
- **Suricata op het proxynetwerk** (alleen op de server met de rol *reverse proxy*, als het in RzSense aan staat): de agent kijkt of er genoeg geheugen is en start een eigen Suricata-container (`rzsense-suricata`, `--network host`, alleen meekijken) op de netwerkbrug(gen) van je proxycontainer, of op de interfaces uit RzSense. Het regelprofiel (web, gebalanceerd, alles) zet hij via `suricata-update`; de regels werkt hij elke dag op de achtergrond bij. De meldingen gaan naar RzSense zoals die van een gewone Suricata; `eve.json` houdt hij klein. Uit = de container weg. Op de server: `NIDS_DIR`, `NIDS_IMAGE`, `NIDS_MIN_MB` en `NIDS_EVE_MB`.

## 1.100.0 – 2026-11-14
- **Paden dichtzetten op de reverse proxy (virtual patching)**: de agent zet de paden die je in RzSense dichtzet (per site of voor alle sites) op 403 voor iedereen buiten je eigen netwerk, in zijn eigen nginx-bestand en met dezelfde test en terugzet-stap als de rest. Een pad is een begin (ook alles daaronder), hoofdletters maken niet uit; ongeldige paden (met `..`) slaat hij over.

## 1.99.3 – 2026-11-14
- **ClamAV op servers met BusyBox**: ook het allereerste beginpunt (direct na het aanzetten) ligt nu 2 seconden terug, zodat een bestand dat in dezelfde seconde binnenkwam niet gemist wordt.

## 1.99.2 – 2026-11-14
- **ClamAV miste soms een bestand op servers met BusyBox** (bv. Alpine): BusyBox vergelijkt tijden per hele seconde, dus een bestand uit dezelfde seconde als het beginpunt van de ronde werd overgeslagen. Het beginpunt ligt nu 2 seconden terug; een bestand twee keer scannen is onschuldig.

## 1.99.1 – 2026-11-14
- **ClamAV vond geen nieuwe bestanden op servers met BusyBox** (bv. Alpine): de maximale bestandsgrootte stond in MB, wat BusyBox-`find` niet kent. Nu in kB, wat overal werkt.

## 1.99.0 – 2026-11-14
- **ClamAV op de reverse proxy** (alleen op de server met de rol *reverse proxy*, als ClamAV in RzSense aan staat): de agent kijkt of er genoeg geheugen vrij is en start dan ClamAV als eigen container (`rzsense-clamav`), die de gekozen uploadmappen alleen-lezen ziet. Elke ronde scant hij de nieuwe en gewijzigde bestanden; op verzoek alles, op de achtergrond. Een besmet bestand gaat (als *Verplaatsen* aan staat) naar een quarantaine die alleen root kan lezen, met de oude plek, eigenaar en rechten erbij; terugzetten en definitief weghalen gaan op verzoek uit RzSense. Mappen alleen binnen `AV_DIRS_MAX`, nooit systeemmappen; hij stelt mappen voor uit de volumes van je andere containers. Uit = de container weg, de quarantaine blijft. Op de server: `AV_DIR`, `AV_IMAGE`, `AV_MIN_MB`, `AV_MAX_MB` en `AV_DIRS_MAX`.

## 1.98.0 – 2026-11-14
- **WAF op de reverse proxy** (alleen op de server met de rol *reverse proxy*, als de WAF in RzSense aan staat): de agent start een eigen CrowdSec-container (`rzsense-crowdsec`) in het netwerk `rzsense`, hangt SWAG daaraan en maakt de sleutel voor de koppeling (alleen leesbaar voor root). Hij schrijft de regels volgens de slider in RzSense (detecteren, blokkeren alleen zeker, blokkeren streng), per site *alleen melden* of *uit*, en de uitzonderingen; je eigen netwerk wordt nooit tegengehouden. Elke ronde test hij met een nep-aanval of de WAF doet wat de slider zegt, kijkt hij of SWAG gekoppeld is en stuurt hij de nieuwe meldingen mee. Uit = de container weg. Op de server: `WAF_DIR` en `WAF_IMAGE`.

## 1.97.0 – 2026-11-14
- **Reverse proxy beschermen** (alleen op een server die in RzSense de rol *reverse proxy* heeft): de agent herkent SWAG of Nginx Proxy Manager in Podman of Docker, leest de sites uit en voert per site het beleid uit RzSense door: adminpaden of de hele site alleen vanaf je eigen netwerk, een rate limit en bekende aanvalstools weren. Hij schrijft alleen in eigen bestanden plus één gemarkeerde regel (`# rzsense-hook`), test met `nginx -t` vóór het herladen, kijkt daarna of de sites nog antwoorden en zet anders de vorige versie terug. Uit = alles weer weg. Op de server: `PROXY_GUARD=0` (nooit), `PROXY_CTR`, `PROXY_HTTPS_PORT` en `PROXY_CPATH`.

## 1.96.1 – 2026-11-13
- **Gewijzigde instellingen gelden meteen, ook met de realtime-watcher**: een agent-ronde die `rzmon-watch` start, leest `/etc/default/rzmon-agent` nu opnieuw. Eerst gebruikte zo'n ronde de instellingen van het moment dat de watcher startte, waardoor bijvoorbeeld een nieuwe `LOG_DIRS_MAX` pas gold na `systemctl restart rzmon-watch`.

## 1.96.0 – 2026-11-13
- **Logmappen per server vanuit RzSense** (*Agent Manager → Logs → Logmappen voor deze server*): de agent zoekt ook in de mappen die je daar kiest, maar alleen binnen het plafond op de server, `LOG_DIRS_MAX` (standaard `/var/log /opt /srv /home /var/lib/docker /data`). In die mappen leest hij alleen bestanden die op een log lijken (.log, .out, .err, .txt of "log" in de naam), en nooit sleutels, wachtwoorden, .env-bestanden, instellingen of verborgen bestanden; een snelkoppeling naar buiten wordt geweigerd. Een geweigerde map meldt hij met de reden. `LOG_DIRS_MAX=""` = RzSense mag geen mappen toevoegen. Wat in `LOG_DIRS` staat, leest hij zoals altijd.
- **Map doorbladeren**: op verzoek van RzSense stuurt de agent wat er in één map staat (submappen met het aantal logs, bestanden met grootte en tijd, en of hij ze zou lezen). Alleen namen, nooit de inhoud, en alleen binnen `LOG_DIRS` en `LOG_DIRS_MAX`.

## 1.95.1 – 2026-11-11
- **Geen snapshot meer** voor het installeren van updates (ZFS, snapper, btrfs). Stuurt een oudere RzSense nog "snapshot" mee, dan wordt dat genegeerd. De snapshot bij een ransomware-alarm blijft.

## 1.95.0 – 2026-11-11
- **Zuiniger**: de luisterende poorten worden nog één keer per ronde gelezen (eerst tot negen keer `ss`) en door alle onderdelen gedeeld (poorten, services, hardening, EDR, bereikbare pakketten).
- **Bij welk pakket hoort een programma** wordt op één manier opgezocht, in één keer voor alle programma's (rpm, dpkg met /usr-merge, apk en pacman). De lijst "bereikbaar via het netwerk" deed dat eerst per programma en kende alleen dpkg en rpm.

## 1.94.0 – 2026-11-10
- **CIS-hardening**: de agent leest elk uur 25 extra instellingen uit voor de hardening-score, uit de CIS Benchmarks voor Linux: SSH (pogingen per verbinding, X11, stille sessies, tijd om in te loggen), rechten van /etc/shadow, /etc/passwd, /etc/crontab en grub.cfg, wachtwoordbeleid (verlopen, minimale lengte, slot na mislukte pogingen), umask, een tweede account met UID 0, kernelinstellingen (ASLR, ICMP-redirects, SYN-cookies, rp_filter, dmesg, ptrace, core dumps), auditd, tijdsynchronisatie, systeembestanden die iedereen kan wijzigen, oude onversleutelde diensten (FTP, telnet, TFTP, rsh) en /dev/shm met noexec. Alleen uitlezen: de agent verandert niets.

## 1.93.0 – 2026-11-10
- **Tijdelijk sudo** (gevraagd in RzSense: *Agent Manager → Tijdelijk sudo*): de agent zet een eigen bestand `/etc/sudoers.d/rzsense-jit-<gebruiker>` neer, eerst als verborgen bestand door `visudo` gecontroleerd en daarna de hele sudo-configuratie nog eens. Een systemd-timer haalt het op tijd weg, ook als de agent stopt; de agent haalt het zelf weg als de tijd voorbij is of het is ingetrokken.
  - Alleen de eigen `rzsense-jit`-bestanden worden ooit aangeraakt, nooit `/etc/sudoers` of andere bestanden; nooit voor root of een onbekende gebruiker. Een mislukte aanvraag wordt niet elke minuut opnieuw geprobeerd.
  - Alles in het logboek. Uitzetten op de server: `SUDO_JIT=0`.

## 1.92.0 – 2026-11-10
- **Updates (patchbeheer)**, aan per server in RzSense:
  - eens per uur welke updates er klaarstaan en welke daarvan **beveiligingsupdates** zijn (dnf `check-update --security`, of apt: wat uit een security-bron komt; de apt-lijsten worden hooguit eens per 6 uur ververst), en of een **herstart** nodig is;
  - **installeren** kan nu ook als *alle beveiligingsupdates* of *alle updates* (zonder lijst met namen), eventueel met eerst een **snapshot** van / (ZFS, snapper of btrfs). Op TrueNAS weigert de agent dat altijd, en hij herstart nooit;
  - **Home Assistant (add-on)**: wat er voor Core en de add-ons klaarstaat, en bijwerken via de **Supervisor**, altijd met een back-up vooraf. Het OS niet (dat herstart het hele systeem).
- Alles in het logboek van de server.

## 1.91.1 – 2026-11-10
- **Opgelost:** op servers met mawk (o.a. Debian) kwamen de geblokkeerde programma's en de vingerafdrukken om naar te jagen niet aan, waardoor blokkeren en jagen op vingerafdruk niets deden.

## 1.91.0 – 2026-11-10
- **Onbekende programma's** (aan per server in RzSense: *Agent Manager → Programma's*):
  - de agent meldt elk programma dat draait één keer, met een **vingerafdruk** (sha256) en het **pakket** waar het bij hoort (rpm, dpkg, apk, pacman; snap, flatpak en nix apart). Alleen wat nieuw of veranderd is krijgt een nieuwe vingerafdruk, dus het kost na de eerste ronde bijna niets;
  - programma's in containers tellen niet mee (die hebben hun eigen bewaking);
  - een programma dat je in RzSense **blokkeerde** wordt gestopt zodra het draait, als je *Geblokkeerde programma's stoppen* aanzette (alleen dat proces, op PID; systeemprocessen nooit). Uitzetten op de server: `APPCTL=0`.
- **Jagen op sporen**: vraagt RzSense het, dan zoekt de agent één keer of bepaalde paden bestaan en of een draaiend programma of een bestand in /tmp, /var/tmp, /dev/shm, /usr/local, /opt, /root, /home, /srv of /var/www een bepaalde vingerafdruk heeft. Hooguit 2 minuten, met lage voorrang.
- Alles in het logboek van de server.

## 1.90.0 – 2026-11-10
- **Ransomware herkennen** (aan per server in RzSense: *Agent Manager → Ransomware*, met de mappen die je kiest):
  - **lokaasbestanden** in elke map (vooraan en achteraan): gewijzigd, hernoemd of weg = meteen alarm;
  - per ronde hoeveel bestanden er veranderden of hernoemd werden (met lage voorrang, hooguit 15 s per map), **ransomware-extensies**, **losgeldbriefjes** en tekstbestanden die ineens **versleuteld** zijn;
  - bij een sterk signaal, als je dat aanzette: meteen een **snapshot** (ZFS, ook op TrueNAS, of btrfs alleen-lezen) en/of de schrijvende processen **stoppen** (bij Samba de sessie van die pc, en dat IP in de firewall-blokkade);
  - stelt de mappen voor (Samba-shares, NFS-exports, TrueNAS-shares, /home), en ruimt zijn lokaasbestanden op als je een map uitzet (alleen als ze nog ongewijzigd zijn);
  - alles in het logboek van de server. Uitzetten op de server: `RANSOM=0`.

## 1.89.0 – 2026-11-10
- **Logboek: de agent meldt wat hij zelf op de server verandert.** Bijvoorbeeld de firewall (hoeveel IP's geblokkeerd, bekende aanvallers, de lokaas-poort) en de EDR-regels in auditd, ook als dat mislukt. RzSense toont het in de Agent Manager (kaart *Logboek*) en bij *Instellingen → Agents → Logboek*.
  - Elke regel heeft een eigen kenmerk en blijft op de server bewaard tot RzSense hem heeft (hooguit 2000 regels), dus ook als RzSense even onbereikbaar is gaat er niets verloren en komt niets dubbel binnen.
  - Een mislukte EDR-regel komt hooguit eens per uur in het logboek.

## 1.88.0 – 2026-11-10
- **Home Assistant-add-on: veel minder belasting van de Supervisor**: CPU, geheugen en netwerk van Core, Supervisor en elke add-on worden nu eens per 5 minuten opgehaald (was: elke minuut, één voor één), met 4 tegelijk. Daartussen toont RzSense de laatste cijfers. Dat scheelt zo'n 80% van de regels `/addons/…/stats access from …_rzmon_agent` in het Supervisor-log, en de add-on is elke minuut veel sneller klaar.
  - Zelf aan te passen in de add-on: *Configuratie → Statistieken per add-on (minuten)* (`stats_interval`): 1 = elke minuut, 0 = nooit.
  - Of een add-on draait of gestopt is, wordt nog altijd elke minuut gecontroleerd.

## 1.87.1 – 2026-11-10
- **Home Assistant-add-on op Alpine 3.22**: Alpine 3.20 krijgt sinds april 2026 geen beveiligingsupdates meer. De agent zelf is niet veranderd.

## 1.87.0 – 2026-11-10
- **Bijwerken alleen met een geldige handtekening**:
  - ook het installatiescript (`rzmon-agent-setup`) wordt pas vervangen als zijn handtekening klopt; daarvoor kon een overgenomen RzSense via dat script toch eigen code laten draaien;
  - bij `rzmon-agent-setup --update` zonder handtekening bij RzSense: niet bijgewerkt (tenzij `UPDATE_UNSIGNED=1`);
  - **Let op, OpenSSL ouder dan 3.0** (bv. RHEL/Rocky 8): die kan de handtekening niet controleren. Dan werkt de agent niet meer vanzelf bij, tenzij je `UPDATE_OLD_OPENSSL=1` in `/etc/default/rzmon-agent` zet. RzSense toont de reden bij de agent;
  - nooit terug naar een oudere versie, ook niet als die ondertekend is.
- **Geen sleutels en tokens meer in `ps`**: de HMAC-handtekeningen rekent de agent zelf uit via stdin, het token en de Pushover-/ntfy-gegevens gaan via een curl-configbestand dat alleen root kan lezen. Eerder kon iedere gebruiker op de server ze zien in de proceslijst. Bij een certificaatwissel stuurt de agent het token niet meer naar een niet-gecontroleerde server.
- **EDR-wachtrij begrensd**: was RzSense lang onbereikbaar, dan kon de wachtrij gigabytes groot worden. Nu hooguit 20.000 gebeurtenissen (de nieuwste; de rest telt als weggegooid), en bij een lange wachtrij stuurt de agent er meer per keer.
- **Logregels met tabs of kleurcodes** braken de JSON van het rapport, waardoor de diepe servicechecks een kwartier wegvielen. Stuurtekens gaan er nu uit, tabs en regeleindes worden netjes doorgegeven.
- **Reverse proxy zoeken**: docker en podman hebben nu een tijdslimiet (een hangende dockerd houdt de agent niet meer op), en als docker niets vindt kijkt de agent ook bij podman.
- **Niets meer kwijt**: de positie in de logbestanden van je reverse proxy en de uitkomsten van herstelacties (meer dan 50) blijven bewaard tot het rapport echt is aangekomen.
- **Geen vaste bestandsnamen in `/tmp`**: kan de agent zijn eigen map niet gebruiken, dan een map in je home of een nieuwe privé-map (nooit sleutels los in `/tmp`); ook het installatiescript en `--test` gebruiken nu `mktemp`. Heartbeat-bestanden zijn alleen nog leesbaar voor de eigenaar, en heel veel heartbeat-bestanden laten de agent niet meer vastlopen.
- Waakhond: een ongeldig ntfy-onderwerp geeft nu een melding in het logboek (eerder stond ntfy dan stil uit). Home Assistant-add-on: de koppelcode staat als wachtwoordveld.

## 1.86.1 – 2026-11-10
- **Tokens en wachtwoorden in adressen weggelakt** (logs van webdiensten): staat er in een pad of verwijzer iets als `?token=…`, `password=…`, `api_key=…`, `sig=…` of `*_token=…`, dan stuurt de agent alleen `token=***` naar RzSense. Zo'n geheim verlaat de server niet meer.

## 1.86.0 – 2026-11-10
- **Reverse proxy herkennen** (logs van webdiensten): de agent ziet nu of er **SWAG**, **Nginx Proxy Manager** of een gewone **nginx** draait, en stuurt dat mee.
- **Het hele pad van een webaanval**: staat er een extra logbestand `rzsense.log` naast de access-log (de regel staat in RzSense bij *Instellingen → IDS → Netwerk en aanvallers*), dan leest de agent dat. Daarin staan ook de **site** en de **dienst** erachter. Per aanvaller gaan de sites mee, hoeveel verzoeken een gewoon antwoord kregen, en welke container de dienst is.
- **Nginx Proxy Manager**: de logs per site (`proxy-host-*_access.log`) worden nu goed gelezen, meteen met de site en de dienst.
- Je bestaande access-log blijft zoals hij is, dus fail2ban in SWAG blijft gewoon werken.

## 1.85.0 – 2026-11-07
- RzMon heet nu **RzSense**: de agent, de verbindingstest, de statusweergave en het installatiescript gebruiken de nieuwe naam. De technische naam blijft `rzmon-agent` (service, `/etc/default/rzmon-agent`, add-on): je hoeft niets aan te passen.
- Bijwerken herkent het installatiescript en de agent met de oude én de nieuwe naam.
- De Home Assistant-add-on heet **RzSense Agent** en heeft het nieuwe icoon.

## 1.84.0 – 2026-11-07
- **Logs vinden** (RzMon 1.213.0): één keer per dag, of meteen als je in RzMon op *Opnieuw zoeken* klikt, kijkt de agent welke logs er op de server zijn: bestanden en mappen binnen `LOG_DIRS` (tot 3 diep, zonder gedraaide en binaire bestanden), Docker- en Podman-containers, systemd-services die de afgelopen 24 uur in de journal schreven, en in de add-on de Supervisor-logs en add-ons. Hij stuurt alleen namen, groottes en tijden mee, nooit de inhoud, en alleen als de lijst net gemaakt is. Uit met `LOG_SHIP=0`.

## 1.83.0 – 2026-11-07
- **Logs verzamelen** (RzMon 1.210.0): de agent leest de nieuwe regels van de bronnen die je in RzMon per server kiest (bestanden of mappen met `*` binnen `LOG_DIRS`, de journal of één service, een Docker/Podman-container, of in de add-on de logs van Home Assistant), filtert op het gekozen niveau, en stuurt ze elke paar minuten als één pakketje: gecomprimeerd (gzip) en versleuteld, los van het rapport. Per bestand onthoudt hij waar hij was, ook na logrotatie; een nieuwe bron begint aan het einde, een halve laatste regel komt de volgende keer. Pas als RzMon het pakketje bevestigt, gaat het weg; zonder verbinding blijven ze bewaard (samen hooguit 50 MB, daarboven de oudste eruit). Zonder sleutel wordt niets verstuurd. Bereikt een server de daglimiet in RzMon, dan pauzeert de agent tot middernacht. Uitzetten: `LOG_SHIP=0`. De logbestanden zelf blijven staan.

## 1.82.0 – 2026-11-06
- **Wachten tijdens een update van RzMon** (RzMon 1.205.0): zegt RzMon in een versleuteld antwoord dat hij zo wordt bijgewerkt, dan zet de agent metingen die niet aankomen in de wachtrij en geeft de waakhond geen alarm, tot RzMon weer antwoordt (de vrijgave) of de tijd die RzMon meegaf voorbij is (standaard 5 minuten, hooguit een uur). Na de vrijgave wacht hij 0–24 s en stuurt hij de wachtrij na, met hoe lang hij wachtte. Duurt het te lang: *⚠️ RzMon onbereikbaar tijdens update*. Tijdens het wachten werkt de agent zichzelf niet bij. `rzmon-agent --status` toont het. Alleen uit een versleuteld antwoord: een foutpagina of proxy kan de waakhond niet stilzetten.

## 1.81.0 – 2026-11-06
- **Databases** (RzMon 1.200.0): de agent leest MariaDB/MySQL en PostgreSQL op de server zelf uit, of in een Docker/Podman-container (`docker exec` / `podman exec`). Zonder gebruiker zonder wachtwoord: MariaDB/MySQL als root via de socket (in een container met het wachtwoord uit de container zelf), PostgreSQL als gebruiker `postgres`. Alleen lezen: status, verbindingen, lopende query's, replicatie en grootte (MariaDB/MySQL hooguit eens per half uur). Eén meting per verbinding, ook als er meerdere checks op staan. Een wachtwoord krijgt de agent alleen over een versleutelde verbinding, en het gaat via de omgeving naar de client, nooit op de opdrachtregel. Nodig op de server: de client (`mariadb`/`mysql` of `psql`), of de database in een container.

## 1.80.0 – 2026-11-05
- **Netwerkverkeer** (RzMon 1.188.0): de agent stuurt de bytetellers van de echte netwerkkaarten van de server mee (met een apparaat erachter, plus bond en wifi; de poorten van een bond tellen via de bond, niet dubbel). RzMon gebruikt die voor *Netwerk → Verkeer per apparaat* als UniFi deze server niet ziet. Alleen lezen uit `/sys/class/net`, geen extra programma's nodig.

## 1.79.0 – 2026-11-05
- **Zelftest** (RzMon 1.178.0): met **🧪 Test** in de Agent Manager test de agent zichzelf bij zijn volgende ronde: de planning (timer of cron), de rechten van het instellingenbestand, DNS, het adres en het reserve-adres van RzMon, de klok, de vrije ruimte, de wachtrij, fouten in zijn log van het laatste uur en de hulpprogramma's die hij nodig heeft. Alleen vaste controles die lezen, één keer per vraag.

## 1.78.0 – 2026-11-05
- **Pad-check** (RzMon 1.177.0): de agent meet het pad naar een doel: per hop verlies en vertraging (met `mtr`, anders `traceroute`), een ping naar de tussenliggende apparaten die je in RzMon opgeeft (switches zie je niet in een traceroute), de snelheid van de netwerkkaart, of de server virtueel draait, en met `lldpd` op welke switch en poort hij zit. Standaard elke 5 minuten.
- **Doorvoertest met iperf3**: op aanvraag van RzMon meet de agent 3 seconden de echte doorvoer naar een andere server; daar start de agent dan kort een iperf3-ontvanger die na één meting zelf stopt (hooguit 2 minuten). Alleen als `iperf3` is geïnstalleerd.
- Nieuw in de lijst met wat de agent kan: `mtr`, `traceroute`, `iperf3` en `lldpctl`.

## 1.77.0 – 2026-11-05
- **TrueNAS SCALE uitlezen** (RzMon 1.174.0): als root vraagt de agent TrueNAS zelf met `midclt`, zonder API-sleutel:
  - de meldingen van TrueNAS, de taken (replicatie, snapshots, cloud sync, rsync) en de apps, elke 5 minuten;
  - de schijftemperaturen, elk kwartier;
  - of er een TrueNAS-update klaarstaat, elke 6 uur.

  `TRUENAS=0` in de instellingen zet het uit.
- **TrueNAS: blokkeren door het IDS als keuze.** Op TrueNAS detecteerde het IDS alleen. Zet je in RzMon voor deze server *IDS mag hier blokkeren* aan, dan blokkeert de agent aanvallers en werkt de honeypot-poort, net als op andere servers (eigen firewalltabel, elke minuut teruggezet). Staat het uit, dan blijft het bij detecteren.

## 1.76.0 – 2026-11-04
- **Diagnose voor AI-advies** (RzMon 1.171.0): vraagt RzMon erom bij een storing, dan voert de agent eenmalig een **vaste lijst commando's uit die alleen lezen**, en stuurt de uitvoer mee.
  - Per soort: `systemctl status` en `journalctl -u` voor een service, status en logs voor een container, `df` en `du` voor een disk, de zwaarste processen en OOM-meldingen bij CPU en RAM, en wie er op een poort luistert.
  - Altijd: uptime en de laatste fouten in het journal en dmesg.
  - RzMon stuurt alleen de soort en het doel (naam, mount of poort), nooit een commando; de agent controleert het doel opnieuw.
  - Hooguit 20 seconden en 6 kB per onderdeel.
  - Staat in RzMon apart aan; `COMMANDS=0` blokkeert het altijd. Niet in de Home Assistant-add-on.

## 1.75.0 – 2026-11-04
- **WireGuard** (RzMon 1.170.0): draait de agent als root en staat `wg` op de server, dan stuurt hij per peer de laatste handshake, het verkeer en het endpoint mee (hooguit 64 peers; de sleutel alleen als korte, ingekorte naam). Daarmee bewaakt de nieuwe VPN-check in RzMon of je tunnels nog leven. Niet in de Home Assistant-add-on.

## 1.74.0 – 2026-11-03
- **SSH in detail** (RzMon 1.152.0): elke mislukte SSH-poging gaat los mee (tijd, IP, gebruiker, bronpoort; hooguit 200 per rapport), een geslaagde login met de bronpoort, en het einde van een sessie ("Disconnected from user …"). Daarmee toont RzMon de aanvalskaart, de tijdlijn en de duur van elke SSH-sessie. De opgetelde pogingen gaan ook nog mee, zoals altijd.
- Achter de schermen: het lezen van de logins staat in een eigen module (`agent/src/17-logins-lezen.sh`), met een testmodus `--auth-parse` voor GitHub Actions.

## 1.73.1 – 2026-11-03
- De grens voor comprimeren (standaard 2 kB) is in te stellen met `COMPRESS_MIN` (bytes). Voor de test in GitHub Actions; voor je servers verandert er niets.

## 1.73.0 – 2026-11-03
- **Gecomprimeerde rapporten** (RzMon 1.147.0): een rapport groter dan 2 kB gaat met gzip, vóór het versleutelen; meestal 50–85% kleiner. Alleen als RzMon laat weten dat hij het kan; weigert hij het, dan gaat het volgende weer gewoon. Uitzetten: `COMPRESS=0`.
- **Opgelost**: processen op de achtergrond (de hartslag, commando's, pakketupdates, zelf bijwerken) hielden de vergrendeling van de agent vast. De volgende run wachtte dan en sloeg zichzelf soms stil over; bij een lange pakketupdate zonder systemd (bv. de Home Assistant-add-on) kon de agent zo minuten "stil" lijken.
- **Opgelost**: sinds 1.68.0 verdwenen alle foutmeldingen van de agent (na het koppelen) naar het niets, ook in het logboek. Ze zijn weer te zien; een paar onschuldige meldingen over bestanden die nog niet bestaan, zijn nu stil.
- Achter de schermen: de agent bestaat nu uit modules (`agent/src`), samengevoegd tot hetzelfde ene bestand. Voor je servers verandert er niets.

## 1.72.0 – 2026-11-02
- **Waakhond via ntfy** (RzMon 1.140.0): staat ntfy aan in RzMon, dan stuurt de waakhond zijn bericht ook (of alleen) naar ntfy als RzMon onbereikbaar is of de checks stilstaan. De gegevens komen, net als bij Pushover, alleen versleuteld van RzMon.

## 1.71.0 – 2026-11-02
- **Ondertekende updates** (RzMon 1.139.0): in de agent staat de publieke sleutel van de ontwikkelaar. Bij bijwerken controleert de agent de handtekening van de nieuwe agent en het installatiescript (gemaakt in GitHub); klopt die niet of ontbreekt hij, dan wordt er niet bijgewerkt. Ook `rzmon-agent-setup` controleert hem. Met OpenSSL ouder dan 3.0 kan het niet; dan geldt alleen het controlegetal (en meldt de agent dat). `UPDATE_UNSIGNED=1` zet het uit (niet aangeraden).


## 1.70.0 – 2026-11-02
- **Klok**: gesynchroniseerd en hoeveel ms hij afwijkt (chrony of systemd-timesyncd), voor de check *Tijd (NTP)* (RzMon 1.138.0).
- **Schijfgezondheid**: met smartctl (smartmontools) per schijf de gezondheidstest, temperatuur, slijtage (SSD/NVMe) en vervangen of twijfelachtige sectoren; elk half uur, en schijven in slaapstand worden niet wakker gemaakt.
- **UPS**: via NUT (`upsc`) de status (op het net of op de batterij), lading, resterende tijd en belasting.


## 1.69.0 – 2026-11-02
- **Sneller en nooit meer onterecht "stil"** (RzMon 1.137.0):
  - **Commando-checks op de achtergrond**: is er al een vorig resultaat, dan gaat dat meteen mee en meet de agent opnieuw op de achtergrond. Een trage check houdt het rapport niet meer op (die mochten samen tot 40 seconden duren). De eerste keer meet hij nog direct.
  - **Hartslag tijdens een lange run**: duurt een run langer dan de tik, dan meldt de agent elke tik "ik ben bezig". RzMon telt dat als contact; zijn gegevens blijven staan tot het rapport komt. Een run die al een kwartier bezig is, telt niet meer.
  - **Wachtrij**: lukt versturen niet (RzMon of het netwerk even weg), dan bewaart de agent de metingen van CPU, RAM en disks (hooguit een dag) en stuurt ze met het volgende rapport mee. RzMon zet ze op hun echte tijd in de grafieken, zonder dubbele punten.
  - **Duur per onderdeel**: elk rapport vertelt hoe lang de run duurde en welk onderdeel het traagst was (te zien in de Agent Manager).
- **Docker**: containers van Docker net als die van Podman: dezelfde checks, compose-projecten als pods, opslag en volumes, en herstarten bij zelf herstellen. Alleen als de Docker-daemon draait; `DOCKER=0` in `/etc/default/rzmon-agent` zet het uit.
- **Wat de agent kan**: hij meldt welke hulpmiddelen er op de server zijn (podman, docker, zpool, smartctl, nft …), voor de Agent Manager.


## 1.68.0 – 2026-10-31
- **Installeren met een koppelcode gaf soms *Rapport mislukt: invalid or expired pairing code*** (terwijl de agent wél gekoppeld was). De timer startte in stap 4 al een run die met de eenmalige code koppelde, terwijl het testrapport van stap 5 dat tegelijk ook deed. Nu gaat de timer pas aan na het testrapport, en koppelt er altijd maar één run tegelijk: een tweede wacht en gebruikt de sleutel die de eerste kreeg.
- De verbindingstest (`--test`) wacht even op een run die al bezig is; geen `head: cannot open …/cmdstate/…` en `mv: cannot stat …/ids/….tmp` meer.
- Nieuwe installatie: lege regels en de gebruikte koppelcode gaan na het koppelen meteen uit `/etc/default/rzmon-agent`. RzMon meldt dan geen *overbodig: TOKEN, ENC_KEY, PAIR_CODE …* meer.

## 1.67.0 – 2026-10-30
- **Eigen processen betrouwbaarder herkend** (RzMon 1.132.0): wat RzMon zelf start, heeft een geheim kenmerk in de opdracht; de agent herkent dat, en alles wat eruit voortkomt, als RzMon. Ook de cron van RzMon (`crond → sh -c php …/cron/run.php`) en wat een run van de agent start, ook als die run al klaar is wanneer de gebeurtenis binnenkomt (de laatste 8 PID's staan in `own.pids`). Voorheen gaven het rapport van de agent, zijn hardening-check en het zoeken naar bestanden soms een Sigma-melding, en RzMon op zijn eigen server een webshell-melding.


## 1.66.1 – 2026-10-29
- **`rzmon-agent-setup --update` werkt weer met een eigen (self-signed) certificaat van RzMon.** Na `--cleanup` stond de vingerafdruk (`PIN`) niet meer in `/etc/default/rzmon-agent` (de agent bewaart hem zelf in `/var/lib/rzmon-agent`), en daarna stopte `--update` met *Certificaatprobleem … Voeg --insecure toe*. Het installatiescript gebruikt nu dezelfde vastgezette vingerafdruk als de agent. Dat was ook de reden dat *bijwerken vanuit RzMon* niet lukte.
- **Langer wachten op RzMon**: 50 seconden in plaats van 20. Was RzMon trager, dan gaf de agent het op en kreeg hij het antwoord (opdrachten, instellingen, de bevestiging van de softwarelijst) nooit, terwijl RzMon het rapport wel verwerkte.
- **Softwarelijst niet meer elke minuut opnieuw**: kwam er geen antwoord, dan stuurt de agent de volgende keer eerst alleen het controlegetal. Vaak heeft RzMon de lijst dan al; zo niet, dan vraagt RzMon hem opnieuw. Voorheen stuurde de agent elke minuut de hele lijst (honderden KB), wat RzMon nog trager maakte.
- `--test` toont bij certificaten weer de juiste geldigheid (*nog 628 dagen geldig*), in plaats van een negatief getal.
- Duidelijkere foutmelding als het certificaat niet bij de vingerafdruk past.

## 1.66.0 – 2026-10-29
- **Eigen pakketnamen bij installeren** (RzMon 1.125.0): kies je in de Agent Manager zelf de pakketten voor de endpoint-bewaking (bv. `audit audispd-plugins`), dan installeert de agent die met `dnf`/`apt` in plaats van alleen zijn vaste lijst. Alleen gewone pakketnamen (geen opties of paden), hooguit 10, en net als altijd te blokkeren met `COMMANDS=0`.

## 1.65.0 – 2026-10-28
- **Eigen processen herkennen** (RzMon 1.114.0): wat de agent start (systemd-groep `rzmon-*.service`, of als root vanuit de agent) en RzMon op zijn eigen server (PHP in de map van RzMon) gaan als "van RzMon" mee, samen met verbindingen met RzMon. RzMon logt dat als toegestaan en grijpt er nooit op in. Eigen processen tellen niet mee voor de grens van 200 per minuut.
- De agent stopt nooit een proces van zichzelf of van RzMon, ook niet op verzoek.
- Opgelost: een programma van een gewone gebruiker met de naam "rzmon-agent" werd overgeslagen; nu alleen de echte agent.

## 1.64.0 – 2026-10-28
- **YARA** (RzMon 1.113.0): staat `yara` op de server, dan controleert de watcher elk nieuw bestand in `/tmp`, `/var/tmp` en `/dev/shm` en elk nieuw script in de webmappen met de YARA-regels van RzMon (webshells, miners, reverse shells, botnets, rootkits). De regels komen versleuteld van RzMon; de agent vervangt ze alleen als `yara` ze kan lezen. YARA kan ook via RzMon geïnstalleerd worden.
- **Suricata**: nieuwe alerts uit `/var/log/suricata/eve.json` gaan mee met het rapport (hooguit 200 per keer; de positie wordt pas bewaard als het rapport aankwam). Ander pad: `SURICATA_EVE=…`; uit: `SURICATA=0`.

## 1.63.0 – 2026-10-28
- **🛰️ Endpoint-bewaking** (RzMon 1.110.0, per server aan of uit in de Agent Manager): de realtime-watcher kijkt op het moment zelf mee naar nieuwe processen en gevoelige paden (eigen `auditd`-regels, sleutels `rzmon_*`, alleen zolang het aan staat), verbindingen en luisterpoorten, nieuwe bestanden in `/tmp`, `/var/tmp`, `/dev/shm` en de webmappen (met `inotify-tools`: grootte, ELF, SHA-256, verdachte code) en containers (Docker en Podman). Alles gaat via een eigen wachtrij (hooguit 2 MB) met het volgende rapport naar RzMon; die gaat pas leeg als het rapport aankwam. Dubbele gebeurtenissen hooguit één keer per 10 minuten, hooguit 200 per minuut. `EDR=0` zet het op een server uit.
- **Proces stoppen**: alleen op een versleuteld verzoek van RzMon, in de modus Blokkeren en als root; de agent controleert eerst dat het nog hetzelfde proces is (pid en starttijd) en meldt het resultaat bij het volgende rapport.
- **Onderdelen installeren** op verzoek van RzMon (`audit`/`auditd`, `inotify-tools`, op Rocky/Alma eerst EPEL); daarna zet de agent `auditd` aan. Alleen als commando's als root aan staan.
- **Webverzoeken van SWAG**: verdachte verzoeken gaan volledig mee (IP, tijd, methode, pad, status, user-agent), met wachtwoorden en tokens weggelakt.
- De realtime-watcher (`rzmon-watch`) draait nu met `PrivateTmp=no`, zodat hij `/tmp` ziet. Gaat vanzelf bij het bijwerken (knop in de Agent Manager of `sudo rzmon-agent-setup --update`).

## 1.62.0 – 2026-10-27
- **🩹 Zelf herstellen** (RzMon 1.107.0, per check aan te zetten): een service of container die niet draait, herstart de agent zelf, vóór zijn rapport. Lukt dat, dan blijft de check OK en komt er een ℹ️-melding; lukt het niet, de gewone melding. Een eigen **herstelcommando** zet je op de server in `/etc/rzmon-agent/heal.d/` (uitvoerbaar, van root, niet door anderen te wijzigen); de agent voert het alleen uit op verzoek van RzMon, in een versleuteld antwoord, als die check misgaat. Hooguit één poging per 10 minuten en 3 per dag per check. `HEAL=0` zet het op een server helemaal uit.
- **🐕 Waakhond** (per agent aan te zetten in de Agent Manager): bereikt de agent RzMon een tijd niet (standaard 5 minuten), dan stuurt hij zelf een Pushover-bericht, en een herstelbericht als RzMon terug is. Bereikt hij ook Pushover niet, dan lag het aan zijn eigen netwerk; dat hoort RzMon achteraf. Draait RzMon wel maar staan de checks stil (cron), dan meldt hij dat ook. De Pushover-gegevens krijgt de agent alleen versleuteld. `WATCHDOG=0` zet het op een server uit.

## 1.61.1 – 2026-10-27
- **Opgelost: "Het laatste rapport was deels onleesbaar" (proc_list, Syntax error).** Een backslash in de opdrachtregel van een proces (bijvoorbeeld `grep -E 'sshd\[[0-9]+\]'`) kwam niet goed in het rapport, waardoor RzMon de proceslijst weggooide. Dat gebeurde met de awk van Debian, dus ook op Proxmox. Dezelfde reparatie geldt voor de SUID-lijst, de pakketwijzigingen en de logins.

## 1.61.0 – 2026-10-27
- **Proxmox VE:** op een Proxmox-host (als root) leest de agent ook Proxmox zelf uit met `pvesh`, zonder API-token en zonder `jq`:
  - guests (VM's en containers): status, CPU, RAM, disk, uptime, lock, sjabloon, automatisch starten en of de QEMU guest agent antwoordt;
  - opslag, ZFS-pools (gezondheid, vulling, laatste scrub) en de cluster;
  - de nieuwste back-up per guest (vzdump en Proxmox Backup Server), de back-uptaken en de laatste vzdump-taken.
  - Guests en opslag elke 2 minuten, back-ups en taken elk kwartier. Uitzetten met `PVE=0`. `--status` toont een regel *Proxmox VE*.
- Werkt ook met `mawk` (Debian/Proxmox).

## 1.60.0 – 2026-10-27
- **`rzmon-agent-setup --status`**: alles over deze agent in één overzicht:
  - versie en controlegetal van het script;
  - hoe hij gestart wordt (timer of cron, met de volgende start) en de realtime-watcher;
  - de instellingen (met wat er overbodig is) en de reservekopieën;
  - het adres van RzMon, of het nu bereikbaar is (met DNS-, verbind- en TLS-tijd), de TLS-versie, het certificaat van RzMon en of de vingerafdruk klopt;
  - de eigen sleutel (kenmerk, sinds wanneer) en hoe er versleuteld wordt;
  - het laatste rapport (tijd, duur, grootte, versleuteld, gewone of reserve-adres), wat RzMon ontving, het ritme en wanneer het volgende rapport komt;
  - de laatste 10 contacten, de fouten van de laatste 24 uur en wat RzMon laat bewaken;
  - de beveiligingscontrole van RzMon.
- **Bijwerken = schoon installeren**: `--update` (ook vanuit RzMon) maakt eerst een reservekopie van de huidige agent en instellingen in `/var/lib/rzmon-agent/backup` (de laatste 5). Daarna installeert hij de nieuwe agent met opgeruimde instellingen.
  - Weg gaan: `TOKEN`, `ENC_KEY` en `PAIR_CODE` (met een eigen sleutel niet meer nodig), `INTERVAL` (de tik komt uit RzMon), `PIN` (bewaard naast de sleutel), `INSECURE` (als het certificaat vastgezet is), lege regels, en `SERVICES` zodra RzMon voor elke service een check heeft.
  - Wat je zelf instelde, blijft staan: adres, certificaten, commando's en dergelijke.
- **`rzmon-agent-setup --cleanup`**: alleen de instellingen opruimen, met een reservekopie (terugzetten: `cp` van de kopie, het commando staat erbij).
- **De agent meldt zijn instellingen aan RzMon**: welke regels overbodig zijn (alleen de namen, nooit de waarden), de rechten van het bestand, de SHA-256 van het script (zo ziet RzMon of het script ongewijzigd is) en de reservekopieën.
- **`--pair`** blijft: daarmee vul je een nieuwe koppelcode in.
- **Opgelost**:
  - `--update` stopte bij een agent die met een koppelcode was gekoppeld ("Geef de koppelcode mee"), ook bij bijwerken vanuit RzMon.
  - Het testrapport na het installeren bleef leeg als de agent net had gerapporteerd.

## 1.59.2 – 2026-10-27
- **Opgelost: proceslijst kon het rapport nog steeds onleesbaar maken**: `ps` en `awk` draaien voor de processen nu met `LC_ALL=C`: altijd een punt als decimaalteken (niet `0,4` bij een Nederlandse of Duitse landinstelling) en alleen gewone tekens.

## 1.59.1 – 2026-10-27
- **Opgelost: agent meldt zich niet meer** (vooral Proxmox/Debian): de proceslijst knipte opdrachtregels af op 120 bytes; viel die knip midden in een teken als é, dan was het hele rapport ongeldige UTF-8 en weigerde RzMon het, elke keer weer. De agent verstuurt nu alleen geldige UTF-8 (`iconv`).

## 1.59.0 – 2026-10-27
- **Certificaatbestanden zoeken** (RzMon 1.98.0): eens per dag (of meteen als je in RzMon op 🔄 Opnieuw zoeken klikt) zoekt de agent naar `.crt`, `.pem`, `.cer` en `.cert` in de bekende mappen (`/etc/ssl`, `/etc/pki`, `/etc/letsencrypt`, `/etc/nginx`, `/opt`, `/srv` …) plus de mappen die je in RzMon of met `CERT_DIRS` opgeeft. De CA-lijsten van het systeem en CA-bundels worden overgeslagen.
- **Certificaten op de server zelf**: een bestand of `localhost:poort` uit een SSL-check leest de agent zelf uit, ook op poorten die alleen lokaal open staan.
- **Hele keten**: bij een bestand met meerdere certificaten of een server die een keten stuurt, meldt de agent ook welk certificaat in de keten het eerst verloopt.
- **Processen**: voor een proces-check telt de agent hoeveel processen er draaien (op naam of op een patroon in de opdrachtregel, eventueel van één gebruiker), met CPU, geheugen en starttijd. Plus een lijst van wat er draait, om in RzMon uit te kiezen.

## 1.58.0 – 2026-10-26
- **Logs van webdiensten** (RzMon 1.89.0): de nieuwe regels van SWAG (nginx access-log), Home Assistant (Core-log, via de Supervisor) en Vaultwarden (add-on, container of logbestand), per IP samengevat. De agent zoekt de logs zelf als RzMon geen pad geeft.
- **Blokkades ook vóór Docker**: een extra chain `pre` (prerouting) in de tabel `inet rzmon`, zodat geblokkeerde IP's ook containers (SWAG) niet meer bereiken.

## 1.57.0 – 2026-10-26
- **Hardening** (RzMon 1.88.0): elk uur de instellingen voor de score (sshd, firewall, automatische updates, open databases, Docker-socket, lege wachtwoorden, sudo NOPASSWD, /tmp, SELinux).
- **Isoleren**: eigen firewalltabel `inet rzmon_iso`. Alleen RzMon, de toegestane netwerken en de DNS-servers zijn nog bereikbaar. Vervalt vanzelf op de tijd, ook zonder RzMon.
- **Gebruiker vergrendelen of vrijgeven** als RzMon erom vraagt (`usermod -L/-U`, processen van die gebruiker stoppen; nooit root).

## 1.56.0 – 2026-10-26
- **Webshell** (RzMon 1.87.0): stuurt mee welke shells of netwerkprogramma's (`sh`, `curl`, `wget`, `nc`, `python` …) door een webserver zijn gestart of als webgebruiker draaien. PHP-mail via `sendmail` telt niet.
- **Proces stoppen** in de modus blokkeren, als RzMon erom vraagt: alleen als nummer én starttijd kloppen.
- Elke 10 minuten de lijst met ingeschakelde systemd-services en -timers.
- **Uitgaande verbindingen** naar adressen buiten je netwerk, per programma (hooguit 100).
- **Uitgaand blokkeren** naar bekende aanvallers (als RzMon het vraagt), ook voor containers: extra chains `output` en `out_fw` in de tabel `inet rzmon`.

## 1.55.1 – 2026-10-26
- Het installatiescript haalt de agent op met de **downloadsleutel** die RzMon erin zet (RzMon 1.86.0). Is RzMon van buiten *niet herkenbaar*, dan levert het het script en de agent alleen met die sleutel, of aan een server die al als agent bekend is. Bestaande agents hoeven niet bij te werken: hun bekende IP-adres is genoeg.

## 1.55.0 – 2026-10-25
- **Bekende aanvallers** (RzMon 1.82.0): in de modus blokkeren zet de agent de netwerken van Spamhaus DROP en FireHOL level 1 (zo'n 4.500) in een eigen set in zijn firewalltabel `inet rzmon`. Ze worden alleen opnieuw opgebouwd als de lijst verandert (dagelijks).

## 1.54.0 – 2026-10-25
- **IDS-lokaas-poort** (RzMon 1.81.0): de agent zet in zijn eigen firewalltabel (`inet rzmon`) een regel voor de lokaas-poort (standaard 2323). Een verbinding wordt stil weggegooid en het IP gemeld. Dat werkt ook in de modus leren; dan staat alleen die regel in de tabel. Is de poort op de server in gebruik, dan meldt de agent dat.
- **Meer achterdeuren bewaakt**: `/etc/pam.d/*`, `/etc/hosts`, `/etc/resolv.conf`, `/etc/environment`, `at`-jobs, de shell-bestanden van root en systemd-gebruikersunits.
- **Groepsleden** van `wheel`, `sudo`, `docker`, `root`, `adm` en `lxd` gaan mee, zodat RzMon ziet wie erbij komt.
- Blokkades van andere servers (*automatische blokkades op alle servers*) staan maar één keer in de tabel.

## 1.53.0 – 2026-10-25
- **Controle per adres** (RzMon 1.78.0): de agent onthoudt per adres van RzMon hoe hij het certificaat controleert: 📌 alleen het eigen certificaat van RzMon (vastgezet) of 🔒 gewone controle (bv. Let's Encrypt via je proxy). Daardoor kunnen het gewone adres en het reserve-adres elk een ander soort certificaat hebben, bv. `https://192.168.1.10` (eigen certificaat) en `https://rzmon.jouwdomein.nl` (via de proxy). Het staat in `url.pins` naast de sleutel.
- Bij een overstap naar een ander adres test de agent meteen met de juiste controle; zo kan hij ook rechtstreeks naar https op RzMon zelf.
- Een klaargezet nieuw certificaat van RzMon wordt vooraf geaccepteerd (twee vingerafdrukken), zodat het wisselen zonder onderbreking gaat.
- `--test` toont per adres hoe het gecontroleerd wordt.

## 1.52.0 – 2026-10-25
- Nieuw commando **`rzmon-hb`** voor heartbeat-checks (RzMon 1.77.0): `rzmon-hb NAAM [ok|start|fail] [bericht] [--value GETAL]`. Scripts en cronjobs melden zich zo bij RzMon; de melding gaat versleuteld mee met het volgende rapport van de agent, en blijft bewaard als RzMon even niet bereikbaar is. Het installatiescript zet `rzmon-hb` in `/usr/local/bin` (op TrueNAS: `rzmon-agent --hb NAAM ok`).
- In de Home Assistant-add-on is er geen `rzmon-hb`; gebruik daar de geheime URL van de check (zie de handleiding).

## 1.51.1 – 2026-10-24
- Bij een overstap naar een ander adres stuurt de agent mee met welk IP hij verbond. RzMon ziet daaraan of de server via internet gaat in plaats van via je eigen netwerk (bv. een DNS-rewrite die op die server niet werkt), en zegt dat erbij (RzMon 1.72.1).

## 1.51.0 – 2026-10-24
- **Ander adres van RzMon vanuit RzMon** (RzMon 1.72.0 nodig): RzMon kan de agent een nieuw adres geven, bijvoorbeeld `https://` via je reverse proxy. De agent **test het eerst** (verbinding, certificaat en een antwoord dat met zijn eigen sleutel klopt) en gebruikt het pas dan; anders blijft het oude adres. Het adres staat in de map met de sleutel (`url`); pas je `MONITOR_URL` zelf aan, dan geldt weer dat.
- **Reserve-adres**: `MONITOR_URL_FALLBACK` (of `--fallback` bij het installeren, en in de add-on *Reserve-adres*). Is het gewone adres niet bereikbaar (geen verbinding, certificaat, of de proxy geeft 502–504), dan gaat het rapport via het reserve-adres. RzMon meldt dat met een ⚠️.
- De agent stuurt zijn adres en reserve-adres mee, zodat RzMon per agent laat zien hoe hij verbindt.
- `rzmon-agent-setup --test` toont het adres dat RzMon heeft ingesteld en het reserve-adres.

## 1.50.0 – 2026-10-23
- **Eigen sleutel** (RzMon 1.64.0 nodig): de agent krijgt een eigen sleutel, vanzelf (als hij al versleutelde) of met een **koppelcode**. Daarna stuurt hij geen token meer mee en is elk verzoek versleuteld of ondertekend, ook het ophalen van zijn instellingen. De sleutel staat in `/var/lib/rzmon-agent` (add-on: `/data/rzmon-keys`, TrueNAS: de map van de agent), niet meer in de cache. Vernieuwt RzMon de sleutel, dan neemt de agent hem vanzelf over.
- **Koppelen**: `install-agent.sh --pair CODE` (of `PAIR_CODE=` in de instellingen, of `pair_code` in de add-on). Het eerste bericht is versleuteld met een sleutel uit de code; de agent krijgt zijn eigen sleutel versleuteld terug. Een code wordt maar één keer gebruikt.
- **Certificaat van RzMon vastzetten** bij een eigen (self-signed) certificaat: de agent accepteert alleen dat certificaat (`--pinnedpubkey`, curl 7.44+). De vingerafdruk komt uit het installatiecommando (`--pin`, of `pin` in de add-on) en daarna versleuteld van RzMon. Bij een nieuw certificaat controleert de agent het met zijn sleutel en neemt hij de nieuwe vingerafdruk over.
- **Strenger**: een onversleuteld antwoord op een versleuteld verzoek wordt genegeerd (geen update, geen nieuwe sleutel). De eigen sleutel gooit de agent nooit weg. Het logboek toont geen sleutels meer.
- **Installatiescript**: `--pair`, `--pin` en `--agent-sha` (de gedownloade agent wordt met SHA-256 gecontroleerd); een token is met een koppelcode niet meer nodig. `--uninstall` verwijdert ook de sleutel.
- **Verbindingstest** (`--test`): controleert de eigen sleutel (het antwoord van RzMon moet ermee ondertekend zijn) en het vastgezette certificaat.
- **Add-on**: nieuwe opties `pair_code` en `pin`; `token` is niet meer verplicht.

## 1.49.1 – 2026-10-23
- **Pakketten bijwerken (pagina 🐞 Kwetsbaarheden) mislukte meteen** met *_: line 34: : command not found* (agent 1.48.0 en 1.49.0, op servers met systemd). `systemd-run` vult zelf alles in wat op `${…}` lijkt in de opdrachtregel, en het bijwerk-script stond daar als tekst in; zo werd het dnf- of apt-commando leeg. Het script staat nu in een bestand (alleen leesbaar voor root) en `systemd-run` start alleen dat bestand.
- Hetzelfde voor de IDS-taken op de achtergrond (SUID-bestanden, pakketcontrole, bestanden opnieuw hashen).

## 1.49.0 – 2026-10-23
- **Versleuteld versturen** (RzMon 1.57.0 of nieuwer): met een sleutel gaan het rapport, de voortgang van pakketten bijwerken en het ophalen van de instellingen versleuteld naar RzMon (AES-256-CBC met een HMAC-SHA256-handtekening, via `openssl`), en de agent controleert de handtekening van het antwoord voordat hij er iets mee doet. Klopt die niet, dan negeert hij het antwoord.
- De sleutel komt van RzMon (bewaard in `enc.key`, alleen leesbaar voor root) of uit `ENC_KEY=` in `/etc/default/rzmon-agent`; nieuw installeren met `--key`. Een nieuwe sleutel in RzMon neemt de agent vanzelf over. Zet je versleutelen in RzMon uit voor deze server, dan stopt de agent ermee.
- Geweigerd met een verouderde sleutel (3 keer achter elkaar)? Dan gooit de agent die weg en haalt hij de juiste op.
- `rzmon-agent.sh --test` laat zien of er versleuteld verstuurd is (🔒).

## 1.48.0 – 2026-10-23
- **Voortgang bij pakketten bijwerken** (pagina 🐞 Kwetsbaarheden, RzMon 1.56.0 of nieuwer): terwijl apt of dnf draait, meldt de agent elke paar seconden aan RzMon in welke stap hij is (pakketlijst ophalen, downloaden, installeren, controleren), hoeveel procent, met welk pakket hij bezig is en de laatste regels van de uitvoer. Bij apt komt het percentage van apt zelf; bij dnf telt de agent de regels zoals *Upgrading 3/14*. De uitkomst komt meteen binnen, niet pas bij het volgende rapport.
- Adres en token voor die meldingen staan even in een bestand dat alleen root kan lezen (niet als argument, zodat ze niet in `ps` te zien zijn) en worden direct na het starten verwijderd.

## 1.47.0 – 2026-10-23
- Voor de nieuwe pagina **🐞 Kwetsbaarheden** in RzMon (1.54.0 of nieuwer) stuurt de agent zijn **softwarelijst** mee: de pakketten (dpkg of rpm) en de distributie. De hele lijst één keer per dag, of eerder als er pakketten veranderen; anders alleen een controlegetal. Alleen als *Kwetsbaarheden* in RzMon aan staat, wordt de lijst bewaard.
- Ook meegestuurd: welke pakketten op het netwerk luisteren (🌐 bereikbaar), en of een herstart nodig is (nieuwere kernel geïnstalleerd, of services met oude bestanden via `needs-restarting` of `needrestart`).
- Nieuwe opdracht uit RzMon: **pakketten bijwerken** (`dnf upgrade` of `apt-get install --only-upgrade`) van precies de meegestuurde pakketnamen, alleen als root en als commando's als root zijn toegestaan. Op de server zelf blokkeer je het met `COMMANDS=0` of `COMMANDS=nobody`. Er wordt niets herstart.
- Home Assistant-add-on: geen merkbare wijzigingen (stuurt geen softwarelijst).

## 1.46.0 – 2026-10-22
- De agent stuurt zijn **opstarttijd** mee. Daarmee ziet RzMon (1.52.0 of nieuwer) met de nieuwe check *🔄 Herstart* wanneer de server opnieuw is opgestart, en kan het een ℹ️ info-melding sturen.
- Home Assistant-add-on: stuurt ook de opstarttijd mee; verder geen merkbare wijzigingen.

## 1.45.2 – 2026-10-22
- **Home Assistant-add-on rapporteerde niet meer (sinds 1.43.0).** In de add-on is `flock` de BusyBox-versie, en die kent de optie om te wachten (`-w`) niet. Daardoor stopte de agent elke keer meteen zonder rapport, en stond Home Assistant in RzMon op *onbereikbaar (agent stil)*. Nu probeert de agent het dan zonder te wachten. Hetzelfde gold voor servers met Alpine Linux.
- Add-on: in het log staat *Verbonden met RzMon ✔* pas als er echt een rapport is aangekomen, niet meer ook als de agent zijn beurt overslaat.

## 1.45.1 – 2026-10-22
- Eerste versie met een eigen nummer, los van RzMon (RzMon 1.46.0).
- Bijwerken of opnieuw installeren verandert niets meer aan `/etc/default/rzmon-agent`. Geef je zelf een optie mee, zoals `--token`, dan wordt alleen die regel aangepast.
- De agent bewaart de instellingen van RzMon alleen als die volledig binnenkomen. Een onvolledig antwoord, bijvoorbeeld tijdens een update van RzMon, laat de vorige lijst staan, zodat IDS-blokkades niet ineens verdwijnen.
- `--test` vergelijkt de agent met de nieuwste agent, niet meer met de versie van RzMon.
- Home Assistant-add-on: geen merkbare wijzigingen.

## 1.45.0
- Geen wijzigingen aan de agent (RzMon: rechten per API-sleutel en IDS in de API).

## 1.44.0
- Geen wijzigingen voor de add-on (de agent meldt nu op servers of EPEL/inotify-tools ontbreekt).

## 1.43.0
- Realtime (aan/uit in RzMon, Agent Manager): de add-on kijkt elke 5 s of er iets verandert aan de add-ons, Core of de boot-tijd van HA OS, en rapporteert dan meteen.

## 1.42.0
- Nieuw: onverwachte herstart van HA OS, levensduur van de SD-kaart/eMMC, mislukte OS-update, USB-apparaten, containers (Core, Supervisor, plugins, add-ons) met CPU/RAM en herstarts, plugins, en logs van HA OS, Core, Supervisor en add-ons.
- De add-on heeft nu de Supervisor-rol `manager` (alleen lezen) en de pakketten `gawk` en `sed`.

## 1.41.0
- De add-on start de agent elke 30 s; hoe vaak hij echt rapporteert, stel je in RzMon in (Agent Manager → Rapporteren elke …). De optie `interval` geldt alleen nog voor oudere RzMon-versies.

## 1.40.0
- Nieuw in de agent: IDS, bestanden bewaken. In de add-on niet actief; voor de add-on verandert er niets.

## 1.39.0
- Geen wijzigingen aan de agent.

## 1.38.0
- Geen wijzigingen aan de agent.

## 1.37.0
- Geen wijzigingen aan de agent.

## 1.36.0
- Geen wijzigingen aan de agent.

## 1.35.1
- Geen wijzigingen aan de agent.

## 1.35.0
- Nieuw in de agent: IDS (inbraakdetectie en blokkeren). In de add-on niet actief; voor de add-on verandert er niets.

## 1.34.0
- Geen wijzigingen aan de agent.

## 1.33.0
- Nieuw in de agent: logins en sudo melden. In de add-on niet actief; voor de add-on verandert er niets.

## 1.32.0
- Geen wijzigingen aan de agent.

## 1.31.1
- Geen wijzigingen aan de agent.

## 1.31.0
- Nieuw in de agent: commando-checks en TrueNAS-ondersteuning. In de add-on zijn commando-checks niet actief; voor de add-on verandert er niets.

## 1.30.0
- Geen wijzigingen aan de agent.

## 1.29.0
- Geen wijzigingen aan de agent.

## 1.28.0
- Geen wijzigingen aan de agent.

## 1.27.1
- Het rapport gaat nu via een tijdelijk bestand naar RzMon in plaats van als lange tekst (oplossing voor TrueNAS; voor de add-on verandert er niets merkbaars).

## 1.27.0
- Geen wijzigingen aan de agent.

## 1.26.0
- Geen wijzigingen aan de agent.

## 1.25.0
- Geen wijzigingen aan de agent.

## 1.24.0
- Nieuw: laatste back-up (via de back-upsensoren van HA 2025.2+), integraties die niet geladen zijn, en de systeemstatus van de Supervisor. Voeg ze in RzMon toe met *＋ Check → Home Assistant*.
- Services (Core, Supervisor, add-ons, Updates) staan in RzMon nu in de servicekiezer.
- Geen extra rechten nodig; de add-on leest alleen.

## 1.23.0
- Geen wijzigingen aan de agent.

## 1.22.0
- Geen wijzigingen aan de agent.

## 1.21.2
- Tekst: verwijzingen naar "Agent installeren" heten nu "Agent Manager".

## 1.21.1
- Geen wijzigingen voor Home Assistant (podman geldt voor Linux-servers).

## 1.21.0
- Geen wijzigingen aan de agent.

## 1.20.4
- Geen wijzigingen voor Home Assistant.

## 1.20.3
- Geen wijzigingen voor Home Assistant.

## 1.20.2
- Geen wijzigingen voor Home Assistant.

## 1.20.1
- Geen wijzigingen aan de agent.

## 1.20.0
- Geen wijzigingen voor Home Assistant (services kiezen in RzMon geldt voor Linux-servers).

## 1.19.0
- De agent meldt aan RzMon dat hij een add-on is. Bijwerken gaat via de add-on winkel; RzMon toont dat nu bij de knop *Bijwerken*.

## 1.18.0
- Geen wijzigingen aan de agent.

## 1.17.0
- Geen wijzigingen aan de agent.

## 1.16.0
- Geen wijzigingen voor Home Assistant (logbestanden doorzoeken geldt voor Linux-servers).

## 1.15.0
- Geen wijzigingen aan de agent.

## 1.14.0
- Geen wijzigingen aan de agent.

## 1.13.0
- Geen wijzigingen aan de agent.

## 1.12.0
- Geen wijzigingen voor Home Assistant.

## 1.11.0
- Geen wijzigingen voor Home Assistant (de diepere service-controle geldt voor Linux-servers).

## 1.10.0
- Geen wijzigingen aan de agent; zelfde versienummer als RzMon 1.10.0.

## 1.9.0
- Geen wijzigingen voor Home Assistant (de nieuwe Podman-bewaking geldt alleen voor Linux-servers).

## 1.8.0
- Nieuwe optie `certs`: vervaldatum van certificaten in `/ssl` (standaard `/ssl/fullchain.pem`) en/of `host:poort` doorgeven aan RzMon.

## 1.7.0
- Geen wijzigingen aan de agent; zelfde versienummer als RzMon 1.7.0.

## 1.6.0
- De agent geeft zijn versie door aan RzMon; die is te zien op de servertegel.
- Verbindingstest (`--test`) en duidelijkere foutmeldingen.

## 1.0.0
- Eerste versie: CPU, RAM, data-partitie, luisterende poorten, Home Assistant Core, Supervisor, add-ons en updates.
