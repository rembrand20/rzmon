# Changelog

Alle wijzigingen aan RzSense (tot 1.213.1: RzMon), per versie. Nieuwste bovenaan.
Versienummers volgen [Semantic Versioning](https://semver.org/lang/nl/):
`MAJOR.MINOR.PATCH`. MINOR gaat omhoog bij nieuwe functies, PATCH bij reparaties,
en MAJOR bij wijzigingen waarvoor je zelf iets moet aanpassen.

Het versienummer staat in [`VERSION`](VERSION). Verhogen gaat met `tools/bump-version.sh` (zie [CLAUDE.md](CLAUDE.md)).

## ✨ Highlights (de laatste 5 versies)
- **1.432.0**: **Een rustigere grafiek bij een check**: elk probleem is één vlak met één stip, en een klik laat zien wanneer het begon, hoe lang het duurde en wat de hoogste waarde was.
- **1.431.0**: **Een Standby buiten je netwerk**: geef het publieke adres (of de DDNS-naam) van je netwerk op, zodat je agents bij de Standby terechtkunnen, en relays sturen nu ook door naar de Standby.
- **1.430.0**: **Waarom de Standby een agent weigerde** staat nu op de Active en in het log van de agent zelf.
- **1.429.0**: **Velden slaan zichzelf op** met een ✔ erachter (wachtwoorden en tokens niet), en verwijzingen naar een andere pagina zijn knopjes in plaats van linkjes.
- **1.428.0**: **Nieuwe lay-out Cyber** (de standaard): kaarten met een verlopende rand, ringen voor servers, checks, aanvallen en kwetsbaarheden, en een draaiende wereldbol die laat zien waar aanvallen vandaan komen; nieuwe accounts starten in Schemer (Dusk).

## 1.432.2 – 2026-12-18
### Opgelost
- **De Standby kende de publieke adressen van je netwerk soms niet**, en weigerde dan na een overname je agents (*Onbevoegde verbinding … nieuw IP-adres*). Die adressen gingen alleen mee met de kleine kopie; maakte de Active geen kopieën, dan kwamen ze nooit aan. Ze gaan nu bij elk contact (elke minuut) mee.
- **De Active maakte soms geen kopieën meer voor de Standby** ("nog niet"). Het maken van de kopie zat in het tweede deel van de cronronde; liep dat steeds uit, dan werd ook de kopie elke minuut overgeslagen. De kopie heeft nu een eigen beurt, vóór dat deel. Lukt het toch niet, dan zegt de kaart op de Active waarom: de Standby is niet langs geweest, de vorige kopie is nog bezig, of de cron komt er niet aan toe.
- **De melding over een geweigerde agent op de Standby gaf de verkeerde raad.** Er stond "toestaan kan bij Instellingen → Agents → Standaard voor alle agents"; op de Standby helpen de *Publieke adressen van je netwerk* op de Active. Dat staat er nu.
- **"Werk eerst … agent(s) bij (1.111.0 of nieuwer)" telde ook de Go-agent en de Windows-agent als te oud.** Die hebben een eigen versienummer en tellen nu goed mee.
- **De Go-agent op Linux kreeg het adres van de Standby niet van RzSense.** Hij kende alleen het adres dat de bash-agent eerder kreeg; een nieuw adres van de Standby kwam niet aan. Nu wel (Go-agent 0.38.0 of nieuwer).
- **Bij de publieke adressen staat erbij als een naam op de Active een adres in je eigen netwerk geeft** (eigen DNS, bv. `192.168.2.204`). De Standby zoekt de naam zelf op en krijgt het publieke adres.

## 1.432.1 – 2026-12-18
### Opgelost
- **Een oude foutmelding bleef op de Standby staan.** Had de Standby het werk overgenomen, dan bleef de laatste fout (bv. *HTTP 502*) rood op de kaart staan, ook als de Active al weer antwoordde. Die verdwijnt nu zodra het contact weer lukt.
- **Een fout in het contact met de Active staat er nu met tijd en uitleg**, in plaats van alleen een code. Bijvoorbeeld *HTTP 502: de reverse proxy vóór de Active bereikt RzSense niet …* (laatst 13:09). Ook voor 503, 504 en een time-out. Dezelfde uitleg staat in het gesprekslog en in de melding *Active reageert niet*.
- **Een kleine kopie die te oud is, valt nu op.** Is de kleine kopie op de Standby ouder dan een uur (er hoort er elke 15 minuten een te komen), dan staat hij rood op de kaart, met de reden: de Standby moet eerst bijgewerkt worden, er is geen contact met de Active, terugzetten mislukte, of de Active maakt er geen nieuwe.

## 1.432.0 – 2026-12-18
### Nieuw
- **De grafiek van 24 uur in de popup van een check is rustiger en beter leesbaar.**
  - **Eén probleem is één vlak** (oranje of rood) achter de lijn, met **één stip op de hoogste waarde**. Gaat de status binnen 15 minuten weer mis, dan telt dat als hetzelfde probleem, in plaats van een stip bij elke wissel.
  - Een **statusstrook** onder de grafiek laat in één oogopslag zien wanneer het goed, warning of critical was.
  - **Gaten zonder metingen** zijn een stippellijn met *geen metingen 06:30–10:55*, in plaats van een lange rechte lijn.
  - Waarden op de y-as, elk 3 uur een tijd, en de drempels met hun waarde erbij. De stippen blijven rond, ook op een telefoon.
- **Beweeg over de grafiek** voor de tijd, de waarde en de status. Binnen een probleem zie je ook sinds wanneer.
- **Klik op een vlak, een stip of een knopje** onder de grafiek: je ziet wanneer het probleem precies begon, wanneer het opgelost was en hoe lang het duurde, de hoogste waarde, en hoe vaak het heen en weer ging. Het begin komt uit de losse metingen, niet uit de samengevatte punten van de grafiek.

## 1.431.0 – 2026-12-16
### Nieuw
- **Een Standby buiten je netwerk laat je eigen agents toe.** Staat de Standby elders (bv. bij een hoster), dan komen je agents daar binnen via het publieke adres van je netwerk, niet via hun eigen adres. Op de Active stel je bij **Instellingen → Systeem → Standby-RzSense** onder *Publieke adressen van je netwerk* dat adres in: een IP-adres, een netwerk (bv. `203.0.113.0/29`) of een DDNS-naam (bv. `thuis.example.nl`), die de Standby elke 5 minuten opnieuw opzoekt. Alleen de Standby gebruikt de lijst; de Active blijft het eigen adres van elke agent eisen. De sleutel van de agent blijft altijd nodig.
- **De Standby laat zien wat hij toelaat**, en of er een proxy voor staat. Staat er een reverse proxy voor de Standby, stel die dan op de Standby in bij **Instellingen → Toegang tot RzSense → Inloggen** (*Reverse proxy IP's*), anders ziet de Standby het adres van de proxy in plaats van dat van je netwerk.
- **Relays sturen door naar de Standby.** Een relay kent nu ook het adres van de Standby. Antwoordt de Active ruim een minuut niet (of zegt hij dat de Standby het werk heeft), dan levert de relay de rapporten af bij de Standby, en zodra de Active terug is weer bij de Active. Weigert RzSense een rapport, dan geeft de relay de reden door aan de agent. Agent 1.134.0 nodig op de relay.
- Nieuwe agent 1.134.0.

## 1.430.0 – 2026-12-16
### Nieuw
- **Waarom de Standby een agent weigerde, zie je nu op de Active.** Als de Active terug is, stuurt de Standby ook de geweigerde agentrapporten van tijdens de overname terug (met de reden). Ze staan in de Agent Manager met *Standby:* ervoor; rijen die de Active zelf al had, komen niet dubbel.
- **De agent schrijft de reden van een weigering erbij.** RzSense stuurt bij een geweigerd rapport (HTTP 403) de reden en of het de Standby was mee. De agent zet die in zijn log en in de regel *Geen contact met RzSense van … tot …* in het Logboek, in plaats van alleen "de reden staat in RzSense". Agent 1.133.0 of Go-agent 0.56.0 nodig.
- Nieuwe agent 1.133.0 en Go-agent 0.56.0.

## 1.429.1 – 2026-12-16
### Opgelost
- Het **✔** van een veld dat zichzelf opslaat staat nu **achter** het veld in plaats van eronder.

## 1.429.0 – 2026-12-16
### Nieuw
- **Velden slaan zichzelf op**: verlaat je een veld, zet je een vinkje of kies je iets, dan bewaart RzSense het meteen, met een **✔** erachter (of **✘** met de reden als het niet lukt). Dat geldt onder meer voor *Standby → Adres voor de agents*, *Server en PHP*, de statuspagina, ransomware en programma's per server, het onderhoudsvenster, NIS2, het beveiligingskanaal, de schermlink, de agent-instellingen en de poorten bij *Van buitenaf*. De losse *Opslaan*-knoppen daar zijn weg.
- Een *Opslaan*-knop blijft in vensters waarin je iets nieuws maakt of kunt annuleren, en bij wachtwoorden, tokens en sleutels (SNMP, RzPKI, de databaseverbinding, en het token van het beveiligingskanaal met een eigen knop **💾 Token opslaan**). *Processen stoppen* vraagt eerst je bevestiging en wordt pas daarna opgeslagen.
- **Knopjes in plaats van linkjes**: verwijzingen naar een andere pagina (zoals **Gebruikers →** op de kaart *Standby*) en acties als *Filters wissen*, *verwijderen*, *heropenen* of *blokkeren* zijn nu kleine knopjes, door het hele pakket. Links naar andere websites en verwijzingen midden in een zin blijven gewone links.

## 1.428.1 – 2026-12-15
### Opgelost
- **`rzmon-hb`: No such file or directory** op servers waar de bash-agent is opgeruimd. De link `/usr/local/bin/rzmon-hb` wees naar het script van de bash-agent, dat bij het opruimen weg was; heartbeats van je eigen scripts en cronjobs kwamen daardoor niet meer binnen. De nieuwe Go-agent doet `rzmon-hb` zelf en herstelt de link vanzelf.
- Nieuwe Go-agent 0.55.0.

## 1.428.0 – 2026-12-14
### Nieuw
- **⬡ Lay-out Cyber**, naast L1nes en Bloxzz (accountmenu of *Mijn account → Weergave*). Cyber werkt zoals Bloxzz (kaarten, indeling per pagina, TV-modus) met een eigen stijl: elke kaart heeft een rand die van paars via blauw naar rood verloopt, en in de zijbalk licht het onderdeel waar je bent op.
- Bovenaan het dashboard van Cyber staan twee nieuwe kaarten: **Status in ringen** (servers, checks, aanvalspogingen en kwetsbaarheden als ringen, klikbaar) en **Dreigingen & wereldbol**: de incidenten en blokkades, een **draaiende wereldbol** met een kloppende stip op elk land waar aanvallen vandaan komen, en die landen met hun aandeel. De bol staat stil bij *Beweging: Stil* of *minder beweging* op je apparaat, en pauzeert als het tabblad niet in beeld is.
- **Cyber is de standaard** voor wie nog nooit een lay-out koos, en **Schemer (Dusk)** voor wie nog nooit iets koos bij *Licht/donker*. Licht en Donker werken gewoon, ook met Cyber. Een eerdere keuze (ook *Auto*, L1nes of Bloxzz) blijft staan.

## 1.427.2 – 2026-12-14
### Opgelost
- **De Standby werkte zich niet meer bij** ("De Standby kan zich niet zelf bijwerken … draait als container"). Een RzSense-container wordt bijgewerkt door de agent op dezelfde server. Na de overstap van de bash-agent naar de Go-agent deed de Go-agent op Linux dat niet meer, waardoor de Standby op zijn oude versie bleef. De nieuwe Go-agent doet het weer elke ronde.
- De melding op de Standby zegt nu waarom het niet lukt: de agent op die server heeft zich sinds een bepaald moment niet meer gemeld (werk de agent bij), of de container draait zonder quadlet of compose.
- Nieuwe Go-agent 0.54.2.

## 1.427.1 – 2026-12-13
### Opgelost
- **🔐 Certificaat: agents bleven op ⏳ "krijgt het nieuwe bij zijn volgende rapport" staan**, terwijl ze het huidige certificaat al hadden en gewoon verbonden waren. De Go-agent op Linux meldde niet hoe hij RzSense controleert; RzSense bleef dan tonen wat de bash-agent vóór de overstap meldde (een oude vingerafdruk). Die oude melding wordt nu genegeerd, en de nieuwe Go-agent meldt het zelf.
- De kolom **Laatst gekregen** heet nu **Vingerafdruk gekregen**: het is het moment waarop de agent voor het laatst een nieuwe vingerafdruk kreeg, niet zijn laatste rapport.
- Nieuwe Go-agent 0.54.1.

## 1.427.0 – 2026-12-13
### Nieuw
- **Certificaten (SSL/TLS): wie gebruikt welk certificaat.** Op elke kaart staat nu **Gebruikt door**: welke agents dat certificaat echt gebruiken (via het IP-adres op poort 443, of via je beheeradres of proxy met een publiek certificaat). Agents via http of een relay staan apart, met wat dat betekent.
- Op de kaart van poort 443 staat ook of de agents het certificaat met de root van RzPKI controleren of de vingerafdruk vastzetten, dat het **zelfgemaakte certificaat niet in gebruik** is (en wanneer RzSense het opnieuw maakt), en of de **Standby** een kopie gebruikt of een eigen certificaat heeft.
- Nieuwe kaart **🔑 Clientcertificaten van de agents** (mTLS): hoeveel agents er een hebben, hoeveel als goed gemeten zijn en wanneer het eerste verloopt. Daaronder staat de **root van RzPKI** met waarvoor die gebruikt wordt.

## 1.426.0 – 2026-12-13
### Nieuw
- **Certificaten (SSL/TLS): één kaart per taak.** Bovenaan staan nu twee kaarten: **🚪 Agents en nooddeur** (poort 443) en **🌐 Beheerpagina**. Elke kaart laat zien welk certificaat er nu echt staat (🔧 zelfgemaakt, 🏛️ RzPKI of 📄 eigen), tot wanneer het geldig is en wat vernieuwen doet. Het RzPKI-certificaat stond er eerst twee keer, één keer als "Eigen certificaat"; dat is weg. Het zelfgemaakte certificaat heet nu ook zo.
- **Vernieuwen bij RzPKI.** Is het RzPKI-certificaat in gebruik, dan vraagt **Vernieuwen** meteen een nieuw certificaat aan bij RzPKI. Vroeger maakte die knop een zelfgemaakt certificaat en ging RzPKI eruit; daardoor vielen de agents terug op de vingerafdruk. Terug naar het zelfgemaakte certificaat kan nog steeds, bij Koppelingen → Agents en nooddeur, met een duidelijke waarschuwing.
- **Terugval 7 dagen voor het einde.** Lukt vernieuwen bij RzPKI niet (RzPKI niet bereikbaar, of de aanvraag wordt niet goedgekeurd), dan gaat RzSense 7 dagen voor het einde terug naar zijn zelfgemaakte certificaat, met een melding. Zo stuit geen agent op een verlopen certificaat. Zodra RzPKI weer een certificaat geeft, gebruikt RzSense dat weer. De waarschuwingen vooraf (30, 14 en 7 dagen) zeggen nu ook dat RzSense zelf vernieuwt.

## 1.425.3 – 2026-12-13
### Opgelost
- **RzPKI mTLS: Apache vroeg soms niet meer om een clientcertificaat**, terwijl de RzPKI-kaart zei dat het wel zo was. De agents bleven dan op mTLS "geen" staan. RzSense kijkt nu elke 10 minuten of de instelling echt nog in de webserver staat, en zet hem terug als hij weg is.
- In de kolom mTLS staat nu hoe oud een meting is, als hij al een tijd niet meer is bijgewerkt.

## 1.425.2 – 2026-12-13
### Opgelost
- **RzPKI: na een certificaatwissel bleef de status te lang oud.** Ging het certificaat voor de agents terug naar het eigen certificaat van RzSense, dan stuurde RzSense de agents nog tot een uur naar de root van RzPKI. Ze vielen dan terug op de vingerafdruk ("terugval op vingerafdruk" in de RzPKI-kaart). RzSense kijkt nu na elke wissel meteen opnieuw, en anders elke 5 minuten.

## 1.425.1 – 2026-12-13
### Opgelost
- **Agents konden niet meer verbinden na 1.425.0** als mTLS aan stond (Meten of Controleren). De intrekkingslijst (CRL) van RzPKI ging naar nginx/Apache, maar die lijst heeft een ander adres (Issuing Distribution Point) dan het adres in de certificaten. De webserver vond daardoor geen geldige CRL en weigerde elke agent met een clientcertificaat (fout 400). De CRL gaat niet meer naar de webserver; binnen een minuut na de update zet RzSense de webserver terug en verbinden de agents weer. RzSense controleert ingetrokken clientcertificaten nu zelf: in de kolom mTLS staat dan *ingetrokken*, en bij Controleren wordt zo'n agent geweigerd.

## 1.425.0 – 2026-12-13
### Nieuw
- **Ongebruikte certificaten intrekken in RzPKI.** Bij *Instellingen → Toegang tot RzSense → Certificaten (SSL/TLS) → RzPKI* staat de schakelaar **Ongebruikte certificaten intrekken in RzPKI** (standaard uit). RzSense trekt dan alleen in wat hij zelf aanvroeg:
  - het **servercertificaat** 24 uur nadat het nergens meer gebruikt wordt (niet zolang de agents of de Standby het nog gebruiken);
  - het vorige **clientcertificaat** van een agent, zodra die het nieuwe gebruikt;
  - de clientcertificaten van een **verwijderde server**.

  Al verlopen certificaten laat hij met rust. Op de kaart zie je wat wacht en wat ingetrokken is. Hiervoor is **RzPKI met de nieuwe API** nodig: zet in RzPKI bij *API-tokens* voor de token van RzSense **Mag eigen certificaten intrekken** aan.
- **mTLS met de intrekkingslijst (CRL).** Staat het clientcertificaat per agent aan, dan haalt RzSense elk half uur de CRL's van RzPKI op, controleert ze en zet ze in de webserver. Een ingetrokken clientcertificaat wordt dan geweigerd, ook als het nog niet verlopen is. Is de CRL bijna verlopen en niet te vernieuwen, dan werkt de webserver even zonder (een verlopen CRL zou alle agents weigeren); dat zie je op de kaart.

## 1.424.1 – 2026-12-12
### Opgelost
- **Bovenbalk op de telefoon.** Met de updatepijl, het meldingenlampje en de Active/Standby-chip schoof alles over elkaar: de pijl lag over het logo en de chip onder het zoekicoon. Op een smal scherm blijft het logo nu op zijn plaats en toont de chip alleen de logootjes **A** en **S** (de namen staan in de tooltip en op het dashboard); op een heel smal scherm wordt alles iets kleiner.
- **RzPKI: hoe controleert een agent RzSense?** In de tabel met agents stond *vingerafdruk* bij elke agent die niet op de root zit, ook als hij via een adres met een publiek certificaat rapporteert (bv. een externe server via je domein met Let's Encrypt). Nu zie je de echte manier: *✔ publiek certificaat*, *vingerafdruk (via relay)*, *⚠️ http, zonder TLS*, *⚠️ onbekend certificaat* of *vingerafdruk*; met de muis erop staat de uitleg.

## 1.424.0 – 2026-12-12
### Nieuw
- **Ongebruikte certificaten in één keer opruimen.** Bij *Instellingen → Toegang tot RzSense → Certificaten (SSL/TLS)* staat **🧹 Ongebruikte opruimen**: je ziet welke certificaten nergens aan gekoppeld zijn en haalt ze met één bevestiging weg (met de hulpdienst één per minuut). Certificaten die RzSense zelf bij RzPKI aanvroeg en niet meer gebruikt, ruimt hij voortaan allemaal vanzelf op, niet alleen het vorige.
### Opgelost
- **RzPKI en een relay.** Een relay kreeg de controle met de root van RzPKI, maar zijn doorstuurprogramma kent alleen de vingerafdruk; daardoor kon hij het verkeer van de agents achter hem niet meer doorsturen. Een relay houdt nu de vingerafdruk (in de tabel bij RzPKI: *vingerafdruk (relay)*); bij zijn volgende rapport herstelt dat vanzelf.

## 1.423.2 – 2026-12-12
### Opgelost
- **RzPKI: elke paar minuten een nieuw servercertificaat en een melding "Eigen certificaat in gebruik voor de agents".** Had RzSense een IPv6-adres, dan stond dat in het certificaat voluit (`fddb:…:0:0:0:1`) en bij RzSense verkort (`fddb:…::1`); RzSense dacht dan dat er een naam ontbrak en vroeg steeds opnieuw aan. Nu tellen beide schrijfwijzen als dezelfde naam. Om andere namen vraagt RzSense bovendien hooguit één keer per dag een nieuw certificaat aan; de overbodige certificaten van RzPKI ruimt RzSense vanzelf op.

## 1.423.1 – 2026-12-12
### Opgelost
- **RzPKI: "Het certificaat dat de agents zien is (nog) niet van RzPKI" bleef tot een uur staan** nadat het servercertificaat al gekoppeld was. RzSense kijkt nu binnen 5 minuten opnieuw, en meteen bij **Verbinding testen**; daarna krijgen de agents de root bij hun volgende rapport.

## 1.423.0 – 2026-12-12
### Nieuw
- **Inloggen op het lokale netwerk vanuit de terminal.** `--web lan-beheerder aan|uit` en `--web lan-zonder-login aan|uit` zetten dezelfde schakelaars als *Instellingen → Toegang tot RzSense → Inloggen*, bijvoorbeeld `docker exec rzsense php install/install.php --web lan-beheerder uit`. Geeft `--web` een ⚠ omdat je thuis zonder inloggen of als beheerder binnenkomt, dan staat het commando om het uit te zetten er nu direct onder.

## 1.422.0 – 2026-12-12
### Nieuw
- **Rootcertificaat van RzPKI uploaden.** Bij *Instellingen → Toegang tot RzSense → Certificaten (SSL/TLS) → RzPKI* staat de knop **📤 Rootcertificaat uploaden**: kies het bestand (`.crt`, `.pem`, `.cer` of `.der`; ook een bundel met de hele keten, dan haalt RzSense de root eruit). Je ziet de naam en de vingerafdruk; na **Klopt, activeren** is de root meteen actief. Staan de agents nog niet op controleren met de root, dan kun je dat in hetzelfde venster aanzetten. Plakken kan nog steeds.

## 1.421.0 – 2026-12-11
### Nieuw
- **Certificaten van je eigen RzPKI voor de agents.** *Instellingen → Toegang tot RzSense → Certificaten (SSL/TLS) → RzPKI*: vul het adres van [RzPKI](https://github.com/rembrand20/RzPKI) en een API-token in (het liefst met *automatisch goedkeuren*), en plak de root. RzSense laat de vingerafdruk van de root zien; die bevestig je zelf (RzSense haalt de root nooit ongecontroleerd op). De token is een geheim: nooit naar de browser of de export. Met **Verbinding testen** zie je of de token werkt en of RzPKI dezelfde root gebruikt.
- **Servercertificaat via RzPKI.** RzSense vraagt bij RzPKI een certificaat aan voor zijn eigen namen én IP-adressen (de agents blijven RzSense op het IP-adres bereiken), zet het neer als eigen certificaat en koppelt het aan de agents: eerst krijgen alle agents de nieuwe vingerafdruk, dan wisselt RzSense. Vernieuwen gaat vanzelf na twee derde van de looptijd; het oude certificaat wordt opgeruimd. Wacht een aanvraag op goedkeuring in RzPKI, dan kijkt RzSense elke paar minuten.
- **Agents controleren RzSense met de root.** De agents krijgen de root van RzPKI (versleuteld) en controleren het certificaat van RzSense daarmee, in plaats van alleen de vingerafdruk. Met **Terugval op de vingerafdruk** werkt een agent nog als de controle met de root misgaat; dan krijg je een melding. In de Agent Manager staat 🏛️ bij een adres dat met de root gecontroleerd wordt.
- **Clientcertificaat per agent (mTLS).** Elke agent maakt zelf een sleutel (die verlaat de server nooit) en een aanvraag; RzSense vraagt het certificaat aan bij RzPKI en geeft het terug. De webserver vraagt op de poort van het eigen certificaat (en in de container op de nooddeur) om een clientcertificaat. **Meten** laat per agent zien of hij het juiste certificaat gebruikt; **Controleren** weigert een agent zonder dat certificaat, maar pas nadat hij het heeft (zo sluit je niemand buiten). Een certificaat hoort bij één server: een verwijderde server kan er nergens meer mee binnen. Onderaan de kaart RzPKI staat per agent hoe het ervoor staat. Agent 1.132.0 nodig (of de Go-agent 0.54.0); op een gewone installatie past de hulpdienst Apache aan (of `sudo php install/install.php --renew-cert --pki-web`).
- Nieuwe agent 1.132.0 en Go-agent 0.54.0.

## 1.420.0 – 2026-12-11
### Nieuw
- **Een bevestigde storing maakt de server niet meer rood.** Heeft een server alleen bevestigde storingen, dan is hij groen met het label **✔ 1 bevestigd**; de check zelf blijft rood of oranje met *✔ bevestigd*. Een nieuwe, onbevestigde storing maakt de server meteen weer rood of oranje.
- **Ook in de totalen:** de toestand op het dashboard (*Alles in orde*, score), de schermmodus, de REST API (`status`, met `counts.acknowledged`) en Home Assistant via MQTT (status en *Probleem* van de server en het totaal, met de attributen `acknowledged`, `open_warning` en `open_critical`) tellen een bevestigde storing als OK. Let op als je een automatisering hebt op *RzSense alles OK* of *Probleem*: die gaat nu niet meer af op bevestigde storingen.
- **Statuslampje en tabblad:** onder het logo en in het tabblad van je browser zie je het totaal, wat open is en wat bevestigd is, bijvoorbeeld *3 problemen · 2 open · ✔ 1*. De kleur volgt alleen de open problemen.
- **Erger = bevestiging vervalt:** gaat een bevestigde check bijvoorbeeld van WARNING naar CRITICAL, dan vervalt de bevestiging en krijg je weer een melding. Valt alleen de agent even stil en komt dezelfde storing terug, dan blijft de bevestiging staan.

## 1.419.0 – 2026-12-11
### Nieuw
- **Check Mailwachtrij (Postfix, Axigen).** *＋ Check → Mailwachtrij*: hoeveel mails er in de wachtrij staan (standaard warning vanaf 20, critical vanaf 100) en hoe oud de oudste mail is (standaard warning na 30 minuten, critical na 4 uur; zelf aan te passen of leeg te laten). In het bericht ook hoeveel mails Postfix uitgesteld heeft. Kies Postfix, Axigen of leeg voor alle mailservers samen. Met grafiek van het aantal. Agent 1.131.0 nodig (of de Go-agent 0.53.0); voor Axigen moet de agent als root draaien.
- **Nog niet bewaakt** stelt een mailwachtrij-check voor zodra de agent Postfix of Axigen ziet.
- Nieuwe agent 1.131.0 en Go-agent 0.53.0.

## 1.418.0 – 2026-12-11
### Nieuw
- **Details van een melding, nieuwe opbouw** (pagina *Meldingen*, klik op een melding). Bovenaan de toestand met de gemeten waarde groot, de drempels en kort wanneer, hoe lang en hoe vaak deze week. Daaronder kaarten: *Het uur eromheen* over de hele breedte, *Bericht*, *Eerdere keren* en *Bezorging* naast elkaar. De knoppen blijven onderaan in beeld.
- **De grafiek *Het uur eromheen*** toont de drempels met hun waarde, het moment van melding en herstel, en bij aanwijzen de waarde en tijd. Daaronder gemiddeld, hoogste, laagste en nu als kaartjes.
- **Eerdere keren** als balk van 7 dagen met de dagen eronder; een storing is zo breed als hij duurde, in de kleur van zijn niveau.
### Opgelost
- **De tijden onder de grafiek waren uitgerekt** (de tekst stond in de geschaalde grafiek) en bij een brede weergave stond alles in één smalle kolom met veel lege ruimte.
- **Het bericht stond twee keer** (bovenaan en onder *Bericht*) als er niets meer te lezen was.
- **Op een telefoon werd de kop van het venster platgedrukt.**

## 1.417.0 – 2026-12-10
### Nieuw
- **Stil tijdens onderhoud.** Zet je een server in onderhoud (of alles), dan krijg je geen push meer voor wat er op die server zelf gebeurt: sudo, processen, bestanden, logregels en logins vanuit je eigen netwerken. Ze staan gewoon bij IDS, Logs en Meldingen. Wél meteen een push bij iets van een IP-adres van buiten, ransomware en alles wat *mogelijk gelukt* is.
- **Na het onderhoud één samenvatting** (alleen als er iets stil is gehouden), via dezelfde pushdiensten als de IDS-meldingen. Tijdens het onderhoud staat op de IDS-pagina onder *Nu aandacht nodig* hoeveel meldingen er zonder push bleven.

## 1.416.0 – 2026-12-10
### Nieuw
- **Toegang per server, ook bij terugzetten.** Zet je een back-up terug op een server met een eigen inrichting, dan blijven het beheeradres, *Beheer alleen via https*, certificaten en Let's Encrypt, de lokale netwerken en proxy's en de Standby-koppeling staan. Voor een verhuizing zet je in het venster **Toch de toegang uit de back-up overnemen** aan (terminal: `--restore <zip> --met-toegang`); een nieuwe, lege server krijgt alles. Eerder maakte een teruggezette back-up van de Active van een Standby een tweede Active, die naar de Active doorstuurde en zijn eigen certificaat kwijt was.
- **Standby: wat van de Active komt.** De gebruikers, blokkeren na mislukte pogingen, automatisch uitloggen, de schakelaars van *Beheer van buiten* en *2FA verplicht van buiten* volgen de Active; op de Standby staan die velden grijs. Het beheeradres, certificaten, https, Let's Encrypt, de lokale netwerken en proxy's en de apparaten die je op de Standby zelf toestaat, blijven van de Standby.
- **`--web` zegt wie er in mag** (interne netwerken, wat iemand van buiten ziet, 2FA van buiten), en **`--web intern <ip>`** zet een IP-adres bij de interne netwerken (met `-` ervoor: weghalen).
### Opgelost
- **Https → Nooddeur toonde in de container het certificaat van poort 443** in plaats van 8443. Zat daar een ander programma (bijvoorbeeld de webmail van een mailserver), dan stond dat certificaat bij de nooddeur.
- **Https → Beheeradres:** wijst de naam naar het IP-adres van de server zelf (een VPS of een Standby), dan geen advies meer over een DNS-rewrite in AdGuard naar SWAG.

## 1.415.1 – 2026-12-10
### Opgelost
- **`--web`: een https-poort die door een ander programma bezet is** (bijvoorbeeld Axigen op 9443) stond als ✔ *luistert*. Nu staat er *bezet door een ander programma (niet RzSense)*, met het advies een andere poort te kiezen met `--web poort`.

## 1.415.0 – 2026-12-10
### Nieuw
- **Bereikbaarheid in de terminal: `--web`.** Laat zien op welke poorten RzSense luistert (web, nooddeur, https met certificaat), welk certificaat er is en tot wanneer, waarom https eventueel uit staat, en waarheen RzSense doorstuurt. Op een Standby zegt het als het beheeradres naar de hoofdserver wijst; daardoor kom je via http steeds op de hoofdserver uit. In de container: `docker exec rzsense php install/install.php --web`.
  - `--web poort 9444` (of `standaard`) kiest de https-poort en zet https met het certificaat meteen weer aan, ook als dat bij het opstarten niet gebeurde.
  - `--web adres https://…` stelt het beheeradres van deze server in; `--web adres leeg` haalt het weg, zodat RzSense niet meer doorstuurt.

## 1.414.0 – 2026-12-09
### Nieuw
- **De ochtendsamenvatting zegt wat het IDS doorliet**, met dezelfde regel als bovenaan de pagina IDS: "IDS: 37 meldingen in 24 uur, niets doorgelaten", of "IDS: 3 van 37 meldingen doorgelaten, waarvan 1 mogelijk gelukt". Een extra pushmelding is er niet: elke IDS-melding in Pushover noemt zijn status al.

## 1.413.0 – 2026-12-09
### Nieuw
- **Wat ging er doorheen?** Bovenaan de pagina IDS staat wat er de laatste 24 uur gebeurde. Is alles tegengehouden, dan staat er bijvoorbeeld "✅ 37 meldingen, niets doorgelaten", met hoeveel er tegengehouden werden. Ging er wel iets doorheen, dan zie je hoeveel, de belangrijkste drie (klik voor details) en één advies. Rood als een aanval misschien gelukt is of ingrijpen mislukte.

## 1.412.0 – 2026-12-09
### Nieuw
- **Wat vult de disk?** Open een diskcheck: op een server met de agent zie je de grootste bestanden, de mappen met de meeste ruimte, wat gegroeid is en het advies.
  - **🔍 Nu zoeken** laat de agent meteen zoeken, ook als de disk onder de drempel zit.
  - **🧹 Opruimen** (beheerders, Linux): vaste acties die passen bij wat de agent vond: de journal inkorten tot 500 MB, losse Docker- of Podman-images en de build-cache, of de pakketcache. Containers, volumes en images met een naam blijven staan. Je bevestigt met je wachtwoord; de agent meldt hoeveel ruimte vrijkwam en het staat in het actielogboek (*Opruimen*). `CLEANUP=0` op de server zet het daar altijd uit.
- **Windows: wie of wat veroorzaakt het?** De Windows-agent stuurt nu ook de grootste CPU- en geheugengebruikers (met de Windows-dienst erin) en wat een schijf vult. Het advies kent Windows: Defender, Windows Update, WinSxS, het wisselbestand, `hiberfil.sys`, de prullenbak, IIS en SQL Server.
- **De RzSense-server zelf** (lokaal) krijgt de oorzaak in CPU-, RAM- en diskmeldingen als er op dezelfde machine een agent draait.
- **Disk groeit hard** kijkt nu ook naar GB per uur (standaard 5 GB, voor grote disks) en zet in de melding wat er groeit: RzSense laat de agent eerst zoeken (hooguit 5 minuten).
- Nieuwe agent 1.130.0 en Go-agent 0.52.0 (opruimen, Nu zoeken; voor Windows Go-agent 0.52.0 nodig).

## 1.411.0 – 2026-12-09
### Nieuw
- **Wie of wat veroorzaakt het?** Is een CPU-, RAM- of diskcheck op een server met de agent te hoog, dan staat in de melding ook de oorzaak, met advies:
  - **CPU**: de grootste gebruiker achter de eerste regel ("meeste CPU: mariadbd 183%"), daaronder de top 5. Per programma de CPU, het geheugen, de dienst of container, de gebruiker, een PID en de opdrachtregel.
  - **RAM**: de grootste gebruikers van het geheugen, en hoeveel de ZFS-cache vasthoudt (op TrueNAS en Proxmox vaak de reden van "bijna vol").
  - **Disk**: de 5 grootste bestanden, de mappen met de meeste ruimte en wat het snelst groeit.
  - **Advies** past bij wat er gevonden werd, bijvoorbeeld de journal opruimen, `docker system prune`, de cache van MariaDB of `pm.max_children` van PHP. RzSense voert het nooit zelf uit.
  - **Gebundelde meldingen** tonen de oorzaak en het advies onder de regel van de check.
  - **Wachtwoorden en tokens** in een opdrachtregel lakt RzSense weg voordat het iets bewaart.
- Nieuwe agent 1.129.0 en Go-agent 0.51.0 (die meten dit; agent 1.129.0 nodig).

## 1.410.1 – 2026-12-09
### Opgelost
- **De proef van de Go-agent bleef op RL04 hangen op 0,2% gelijk.** Het enige verschil was het eigen certificaat van RzSense op `localhost:443`: de Go-agent zei "vertrouwd", de bash-agent "niet vertrouwd". Dat certificaat ondertekent zichzelf en staat zelf in de vertrouwde certificaten van het systeem. Go (en een browser) accepteert dat; openssl niet, omdat het certificaat geen certificaten mag ondertekenen. De Go-agent volgt het systeem, dus dat telt nu niet meer als verschil. Bij "niet vertrouwd" staat voortaan ook de reden.
- **Het percentage van de proef gaat over de laatste 120 rondes**, niet meer over de hele proef. Eerst haalde een server na een opgelost verschil de 98% nooit meer, tenzij je met de hand opnieuw liet tellen. Lopende proeven beginnen opnieuw te tellen (een uur).

## 1.410.0 – 2026-12-08
### Nieuw
- **Checks tegelijk.** De checks van een ronde draaien nu met meerdere processen tegelijk (standaard 4; *Instellingen → Systeem → Resources → Checks tegelijk*, 1 = één voor één zoals vroeger). Een check wacht meestal op het netwerk, dus een ronde wordt veel korter. De volgorde blijft kloppen: per niveau van *Afhankelijkheden* (routers en switches eerst) en per server de ping eerst. Meldingen worden nog steeds gebundeld.
- **Zware baan.** Back-up, *Van buitenaf*, de snelheidstests, datalekken, kwetsbaarheden, end-of-life en de netwerkscan draaien in een eigen proces met een lagere voorrang, en houden de checks, meldingen en incidenten niet meer op.
- **Resources** laat de traagste checks zien (met een tip als er een langer dan 10 seconden duurt), hoeveel processen de checks uitvoeren en hoe lang elk onderdeel van de zware baan duurt.

### Opgelost
- Eén check met een fout hield de rest van de ronde niet meer tegen.
- **Elke nacht automatisch opschonen** (*Systeem → Database en server*) liet zich niet aan- of uitzetten: de schakelaar stond buiten het formulier van de instellingen. Nu wordt hij gevuld en meteen opgeslagen, net als *Checks tegelijk*.

## 1.409.1 – 2026-12-08
### Opgelost
- **Wisselen tussen de bash-agent en de Go-agent heette "Agent bijgewerkt van 1.128.0 naar 0.48.0".** RzSense las de vorige soort agent pas nadat hij de nieuwe al had opgeslagen. Nu komt er weer de juiste melding ("De Go-agent doet nu het werk" of "De bash-agent doet het werk weer"), en begint de bedenktijd opnieuw na een terugval.
- **Een storing van RzSense zelf zette servers terug op de bash-agent** (Go-agent 0.50.1 nodig). Als RzSense of de weg ernaartoe een tijd weg was, duurde een ronde van de Go-agent door de time-outs zo lang dat het bewakertje dacht dat de Go-agent hing; na 10 minuten zette het de bash-agent terug, die RzSense net zo min bereikte. Nu meldt de Go-agent meteen dat alleen RzSense weg is (hooguit 6 uur).
- **Geen bericht per server als RzSense zelf geen rapporten kreeg.** Kreeg RzSense een tijd van geen enkele agent een rapport (minstens 3 agents), dan komt er één bericht "Agents verbinden weer" met de tijd, in plaats van "Agent verbonden" voor elke server.
- **Geen "nu ONBEKEND: de agent is stil" en "weer OK" meer per info-check** (zoals Uptime, certificaten en Netwerksnelheid) als de agent stil is of de check in onderhoud staat; de stilte wordt al bij één check van de server gemeld.
- **Wifi-kwaliteit zonder clients gaf een critical** ("25,4% herhaald verzonden · geen clients"). Zonder clients zendt een access point alleen beacons en broadcasts, en die worden vaak herhaald zonder dat er iets mis is. Nu telt de kwaliteit pas met clients en vanaf 500 pakketten.
- **"Ongebruikelijk hoog" voor wifi pas bij een flink verschil**: verkeer minstens 25 Mbit/s en clients minstens 8 boven het normaal (eerst al bij "4,2 Mbit/s, normaal 0,1").
- **De ochtendsamenvatting kwam soms twee keer** ("2× in 2 min"): twee rondes van de planner die elkaar overlapten, stuurden hem allebei. Nu wint er één.
- **Standby-RzSense nieuwer dan de Active**: er stond "de Standby nog 1.409.0" alsof de Standby achterliep. Nu staat er dat de Active bijgewerkt moet worden, en komt de melding "Standby-RzSense is niet bijgewerkt" alleen als de Standby echt ouder is.
- Nieuwe Go-agent 0.50.1.

## 1.409.0 – 2026-12-08
### Nieuw
- **Voorrang in de Go-agent: rustig aan als de server druk is** (Go-agent 0.50.0 nodig). Werk dat niet elke minuut hoeft (kijken welke updates er klaarstaan, de softwarelijst, certificaten en logbestanden zoeken) draait met de laagste voorrang en wacht als de server druk is, hooguit 30 minuten. De metingen, checks, het IDS en de endpoint-sensoren gaan altijd door. In de *Agent Manager* staat dan **🐢 Rustig aan** met de reden en wat er wacht; op *Instellingen → Systeem → Resources* een 🐢 bij die server en een regel in het advies.
- **Schijf bijna vol op een server**: de Go-agent houdt zijn wachtrijen tien keer kleiner, en je krijgt een waarschuwing in de Agent Manager en op *Resources*.
- **Minder verkeer**: de lijst met wat er draait gaat alleen mee als hij veranderde (anders elk kwartier); RzSense houdt de vorige lijst.
- Nieuwe Go-agent 0.50.0.

## 1.408.0 – 2026-12-08
### Nieuw
- **Resources** onder *Instellingen → Systeem*: in één overzicht hoeveel CPU, geheugen en schijf RzSense zelf en de agents gebruiken, met advies bovenaan. Je ziet de RzSense-server (CPU, geheugen, schijf, PHP-OPcache voor de webserver en de planner), hoe lang de cron-ronde en het verwerken van agentrapporten duren en welke onderdelen het zwaarst zijn, de database (grootte, groei, vrije ruimte) en per agent het geheugen van de Go-agent, de duur van een ronde en de grenzen. Ook als tegel in het groepsoverzicht.
- **Grenzen voor de Go-agent, standaard aan** (Go-agent 0.49.0 nodig): hooguit 50% van één core en 384 MB geheugen per server. Aan te passen onder *Instellingen → Agents → Standaardinstellingen* (0 = geen grens); per server winnen `RZSENSE_CPU_QUOTA` en `RZSENSE_MEM_MAX` in het instellingenbestand op die server.
- **Elke nacht de database opschonen** (standaard aan, *Systeem → Database en server*): rond 3:00 geeft RzSense de vrije ruimte in grote tabellen terug aan de schijf, hooguit drie tabellen en vijf minuten per nacht. Niet op de Standby.
- **Container zuiniger**: het aantal PHP-processen tegelijk hangt nu af van het geheugen (één per 256 MB, 3 tot 12; vastzetten met `RZMON_FPM_CHILDREN`), en de planner draait met opcache, zodat de code niet elke minuut opnieuw vertaald wordt.
- Nieuwe Go-agent 0.49.0.

## 1.407.0 – 2026-12-07
### Nieuw
- **Daemon of bash-agent in één oogopslag**: in de *Agent Manager* staat naast de statuschip (*Running*, *Waiting* …) een tweede chip die zegt welke agent het werk doet: **Daemon** (de Go-agent met workers), **Go-agent** (zonder daemon, met een timer), **Bash-agent**, of **Bash + Go-proef** (de Go-agent draait als proef mee). Bij de Home Assistant-add-on staat er *· HA* achter.

## 1.406.0 – 2026-12-07
### Nieuw
- **Automatisch overstappen op de Go-agent** (agent 1.128.0 en Go-agent 0.48.0 nodig). Onder *Instellingen → Agents → Standaardinstellingen* staat de nieuwe schakelaar **Automatisch overstappen op de Go-agent**; die staat meteen aan. Elke Linux-server die nog op de bash-agent draait, stapt dan vanzelf over:
  1. de bash-agent installeert de Go-agent (alleen als de handtekening van de ontwikkelaar klopt) en die draait eerst als proef mee;
  2. na een goede proef (60 rondes, 98% gelijk, en niets op de server wat de Go-agent nog niet kan) neemt de Go-agent het werk over, zonder klik;
  3. na **5 dagen** zonder terugval wordt de bash-agent opgeruimd (eerst een reservekopie). Daarna loopt alles via de daemon van de Go-agent.
- Bij elke stap krijg je een melding (proef gestart, overgenomen, bash-agent opgeruimd), en ook als installeren niet lukt of op een server niet kan.
- Per server op de bash-agent blijven kan in de *Agent Manager* (**Deze server op de bash-agent houden**), of op de server zelf met `GO_AUTO=0` in `/etc/default/rzmon-agent`. De Home Assistant-add-on, relays en TrueNAS blijven op de bash-agent.
- De bedenktijd voordat de bash-agent opgeruimd mag worden is nu 5 dagen (was 7).
- Nieuwe agent 1.128.0 en Go-agent 0.48.0.

## 1.405.1 – 2026-12-07
### Opgelost
- Nieuwe agent 1.127.1 en Go-agent 0.47.1: de controle van diensten zorgt niet meer elke minuut voor waarschuwingen *Aborted connection … unauthenticated* in het log van MariaDB/MySQL. Een TCP-check in RzSense op poort 3306 geeft die regel wel; gebruik daarvoor liever de check **MariaDB/MySQL** (die logt in en ziet ook de verbindingen en trage query's).

## 1.405.0 – 2026-12-05
### Nieuw
- **Tegels met de stand van elk onderdeel.** In het overzicht van een groep in de Instellingen (bijvoorbeeld *Instellingen → Meldingen*) staat op elke tegel nu in één regel hoe het onderdeel ervoor staat: "3 kanalen aan", "automatisch · laatste 2 uur geleden", "8 IP-adressen geblokkeerd", "1 gebruiker · 1 met 2FA", "Standby meldde zich 1 min geleden" enzovoort. Een groen bolletje betekent aan, een leeg bolletje uit; een onderdeel dat uit staat is wat grijzer. De oranje en rode punten die aandacht vragen staan er nog steeds onder.
- **Gesprekslog van de hartslag korter.** Op *Instellingen → Systeem → Standby-RzSense* staan in het gesprekslog nu alleen de laatste 4 regels open; de rest van het laatste uur zit ingeklapt onder *Nog … van het laatste uur*. Wat je open- of dichtklapt blijft zo als de kaart zich elke 20 seconden bijwerkt.

## 1.404.0 – 2026-12-05
### Nieuw
- **De hartslag als hartmonitor.** Op *Instellingen → Systeem → Standby-RzSense* is de strook van het laatste uur vervangen door een lijn zoals op een hartmonitor: een piek per minuut dat de Active antwoordt (hoe hoger, hoe trager), plat en rood als er geen antwoord komt. Komt er een nieuwe hartslag binnen terwijl je kijkt, dan schuift de lijn op en tekent de nieuwe piek zich.
- **Een aftelring.** Naast de lijn telt een ring af: tot de volgende controle (groen), tot de overname als de Active niet antwoordt (oranje, met of een agent hem ook mist), of tot het teruggeven na een overname (blauw). Op de Active telt hij af tot de Standby zich weer meldt.
- **Gesprekslog.** Elke vraag van de Standby met het antwoord en de responstijd, de agents die aanklopten, de waarschuwing en de overname, van het laatste uur.
- Staat *minder beweging* aan in je systeem, dan beweegt er niets.

## 1.403.0 – 2026-12-05
### Nieuw
- **💓 De hartslag tussen Active en Standby is te zien.** Op *Instellingen → Systeem → Standby-RzSense* staat op beide servers een kaart met de hartslag van het laatste uur (per minuut) en de laatste 24 uur (per kwartier), met de responstijd en waarom een poging mislukte.
  - **Waar de beslissing staat.** Op de Standby zie je de stappen naar overnemen: is de Active bereikbaar, hoe lang al niet (met een balk tot de overnametijd), en bereikt een agent de Active ook niet. Na een overname zie je hoe lang de Active al weer antwoordt.
  - **Agents die aanklopten.** De Standby laat zien welke agents de Active niet bereikten en bij hem aanklopten.
  - **Vroege waarschuwing.** Antwoordt de Active 2 minuten niet, dan krijg je meteen een melding en kleurt de chip bovenaan oranje, ook als er (nog) niets wordt overgenomen. Antwoordt hij weer, dan krijg je ook een bericht.
- Bij het externe adres van de Standby zegt RzSense het als dat hetzelfde is als het gewone adres (dan doet het niets extra).

### Opgelost
- **De Standby meldt zich nu echt elke minuut.** Het contact zat in dezelfde ronde als het ophalen van kopieën en kwam daardoor 's nachts soms maar eens per 11 minuten. Nu heeft de hartslag een eigen ronde, met een korte time-out.
- De uitleg op een actieve Standby zei dat hij na *twee* minuten teruggeeft; dat is tien minuten.

## 1.402.0 – 2026-12-05
### Nieuw
- **De beheerportal (Instellingen) is opnieuw ingedeeld.** Elk onderdeel heeft weer een eigen pagina.
  - **Eén box per regel.** Elke kaart staat over de hele breedte, onder elkaar, en de pagina gaat mee met de breedte van het venster. Velden worden daarbij niet onleesbaar breed.
  - **Geen tabbladen meer.** Een onderdeel met meer delen (zoals *Kanalen* en *Escalatie*, of *Status* en *Functies*) toont alle delen onder elkaar, elk met een kopje. Bovenaan staan knoppen om naar een deel te springen. Ze blijven staan als je scrolt en laten zien welk deel je leest.
  - **Overzicht per groep.** Klik in het menu op de naam van een groep (bijvoorbeeld *Monitoring*) en je ziet een tegel per onderdeel, met wat het doet en of er iets aandacht vraagt.
  - **Vorige en volgende.** Onderaan elke pagina ga je naar het onderdeel ervoor of erna in dezelfde groep.
  - Oude adressen en bladwijzers (ook van een vroeger tabblad, zoals `#settings/escalate`) springen naar het goede deel.

## 1.401.0 – 2026-12-05
### Nieuw
- **Instellingen van de agent per server in RzSense.** In de Agent Manager staat nu **⚙️ Instellingen voor deze server**. Daar stel je in welke certificaten de agent uitleest (en waar hij ze zoekt, en hoe vaak), of hij Podman en Docker bekijkt (en voor welke gebruikers), de diepere service-controle, en uit welk logbestand hij logins leest. Je hoeft daarvoor niet meer op de server in te loggen.
  - **De grenzen blijven op de server.** `IDS_BLOCK`, `COMMANDS`, `HEAL`, `LOG_DIRS_MAX`, `REMOTE_UPDATE` en dergelijke kun je hier niet instellen. Zo kan niemand ze via RzSense ruimer zetten.
  - **Op de server wint.** Staat een regel in het instellingenbestand op de server, dan geldt die. RzSense laat dat zien met 🔒.
  - **Veilig.** De waarden gaan alleen versleuteld naar de agent, en de agent controleert ze zelf nog eens.
  - Dit werkt met de Go-agent op Linux. De bash-agent (TrueNAS, Home Assistant) gebruikt alleen zijn eigen instellingenbestand.
- Nieuwe Go-agent 0.47.0 (nodig voor de instellingen vanuit RzSense).

## 1.400.0 – 2026-12-05
### Nieuw
- **Wat op een server zelf uit staat, zie je nu in RzSense.** Je kunt op een server een grens zetten die RzSense niet kan opheffen, zoals `IDS_BLOCK=0` (nooit blokkeren of processen stoppen), `HEAL=0`, `COMMANDS=0` of een lege `LOG_DIRS_MAX`. Tot nu toe merkte RzSense dat niet. De agent geeft die grenzen nu door. Je ziet ze in de verbindingscontrole van de agent (**Agents** → een server) als **🔒 Op deze server uit**.
- **De IDS wacht niet meer op iets wat de agent toch niet doet.** Staat op een server `IDS_BLOCK=0`, dan stond er bij een melding "⏳ Wordt gestopt", en dat bleef zo. Nu staat er "🔒 niet gestopt: op deze server uitgezet (IDS_BLOCK=0)", en de eindstatus is *Alleen gemeld*. Een proces stoppen vanuit Live zegt het ook meteen. Bij `HEAL=0` houdt RzSense een melding niet meer vast voor een herstel dat nooit komt.
- De verbindingscontrole werkt nu ook voor de Go-agent: zijn instellingenbestand en de rechten daarvan. "Agent ongewijzigd" en "Reservekopie" horen bij het bash-script en vallen daar weg (de Go-agent is een ondertekend programma).
- Nieuwe agent 1.127.0 en Go-agent 0.46.0 (nodig om de grenzen door te geven).

## 1.399.2 – 2026-12-05
### Opgelost
- **De proef van een vaste zoekactie telt nu zoals de echte melding** (*Logs → Vaste zoekacties*):
  - bij *geen treffers* met dezelfde speling (een kwart van het venster);
  - dubbele regels (journal én */var/log/messages*) en losse opdrachten van systemd-run (*run-u123.service*) tellen niet mee, en de proef zegt hoeveel dat er waren;
  - is de zoekactie internetruis, dan staat erbij dat die meldingen niet naar je telefoon gaan, maar op de pagina *Meldingen* en in de ochtendsamenvatting.

  Eerder kon de proef meldingen laten zien die er echt niet kwamen.

## 1.399.1 – 2026-12-05
### Opgelost
- **IDS: *Reverse shell* bij verkeer naar de Standby.** Een bash-proces op de Active dat de nooddeur van de Standby bereikte (bv. `bash → 192.168.2.x:8443`), zag de IDS als reverse shell, en hij wilde het stoppen. Verkeer naar RzSense zelf herkende hij alleen aan de adressen uit de URL's van de Standby, en die kunnen een naam of proxy zijn. Nu telt ook het adres waarmee de Standby zich echt bij de Active meldt.
- Nieuwe agent 1.126.2 en Go-agent 0.45.4: de daemon van de Go-agent (`rzsense.service`) en de RzSense-container (via quadlet ook `rzsense.service`) tellen voor de IDS als RzSense zelf.

## 1.399.0 – 2026-12-05
### Nieuw
- **Minder meldingen, zonder dat er iets wegvalt.** Wat hieronder niet meer als melding komt, staat nog steeds op de pagina *Meldingen* of bij *IDS*.
  - **Eén bericht per flap-periode.** Een check die flapt, gaf vier berichten: *FLAPPEND*, *HERSTELD*, *CRITICAL* en *STABIEL*. Nu komen alleen *FLAPPEND* en *STABIEL* (met de status waarop hij uitkomt). De eerste *CRITICAL* tijdens het flappen komt wel meteen door. Begint hij binnen een uur weer te flappen, dan hoort dat bij dezelfde periode.
  - **Internetruis alleen in de ochtendsamenvatting.** Logmeldingen over pogingen van buiten die al tegengehouden worden (wachtwoorden raden, onbekende gebruikers bij SSH of mail, bans van fail2ban) komen niet meer als melding. De ochtendsamenvatting telt ze per zoekactie. Een geslaagde login na veel mislukte pogingen meldt de IDS gewoon. Critical-zoekacties, *sudo* en *geen treffers* tellen nooit als ruis. Uit te zetten met *Instellingen → Functies: Internetruis in de ochtendsamenvatting*.
  - **Updatevenster.** Tijdens het bijwerken van een agent en 10 minuten daarna (hooguit 30 minuten) wachten meldingen van die server. Het gaat dan om:
    - de checks (behalve *onbereikbaar*);
    - IDS-meldingen over de agent zelf (zijn bestanden, het nieuwe programma, een keten daarvan);
    - logregels over RzSense of de agent.

    Na een update van RzSense zelf wachten 10 minuten lang alleen meldingen *onbekend*. Uitstellen is niet weggooien: is er na het venster nog iets mis, dan komt de melding alsnog.

### Opgelost
- **Dubbele meldingen**:
  - dezelfde login (SSH of RDP) uit twee rapporten in dezelfde seconde staat er nog maar één keer;
  - één actie die meerdere processen start (openssl, grep, timeout …) geeft één IDS-melding per regel en server per 10 minuten, niet één per proces;
  - *Ongewoon veel verkeer* kwam drie keer als de dagtelling opnieuw liep (bijvoorbeeld bij de wissel naar de Standby).
- **De IDS zag het opstarten van de RzSense-container als webshell** en wilde het stoppen. Dat gebeurt op een server met een agent waar de Standby als container draait. De opdrachten van het opstartscript (niet als root) en de TLS-test van RzSense herkent hij nu als RzSense zelf.

## 1.398.1 – 2026-12-05
### Opgelost
- **De webinterface bleef hangen op *Verbinden met RzSense*** op een groot scherm of met Chrome uitgezoomd. Sinds 1.396.2 tekende het openingsscherm niet als het venster breder of hoger was dan 2400 pixels, en dan werkte ook de noodrem (na 15 seconden toch verdwijnen) niet. De grens volgt nu het venster, de noodrem werkt altijd, en het scherm verdwijnt ook als het script van de animatie niet laadt (na 20 seconden, zonder JavaScript).
- **Standby en Active namen 's nachts om de beurt rapporten aan.** Nam de Standby het werk over, dan weigerde de Active maar 3 minuten na elk contact met de Standby rapporten. Een actieve Standby kwam maar eens per ongeveer 11 minuten aan dat contact toe (zijn ronde met checks duurt langer als hij je netwerk niet bereikt). Daardoor namen beide nodes om de beurt rapporten aan, en duurde teruggeven bijna twee uur na een storing van een paar minuten. Nu:
  - weigert de Active rapporten zolang de Standby actief is, tot die zegt dat hij weer stand-by is (of een kwartier niets van zich laat horen);
  - heeft een actieve Standby elke minuut contact met de Active, met een eigen ronde die niet op de checks wacht;
  - gaat het werk terug als de Active 10 minuten aan één stuk bereikbaar is (in tijd, niet in aantal keren contact).

## 1.398.0 – 2026-12-05
### Nieuw
- **Minder ruis in de meldingen.** Na een analyse van een dag aan meldingen geven deze dingen geen valse melding meer:
  - **De IDS herkent RzSense zelf.** Een agent-update met een bestand dat deze RzSense uitlevert (de Go-agent, zijn handtekening of de bash-agent) is geen inbraak in */usr/local/bin*. Een ander bestand onder die naam blijft een melding. Een verbinding naar RzSense zelf (ook naar de Standby en het reserve-adres) is geen verdacht netwerkverkeer.
  - **Diensten die systemd start zijn geen webshell.** Op Proxmox draaien *spiceproxy* en *pveproxy* als www-data. Dat gaf *Webshell* in de EDR; nu niet meer.
  - **Na het overnemen door de Go-agent** geeft een service-check op *rzmon-watch*, *rzmon-agent* of *rzmon-agent-guard* geen storing meer: de Go-agent doet dat werk en die diensten staan bewust uit.
  - **Logregels:**
    - dezelfde regel uit twee bronnen (journal én */var/log/messages*) telt één keer;
    - *Dienst crasht* telt geen losse opdrachten van systemd-run mee (*run-u123.service*, bijvoorbeeld de controle op een herstart);
    - *Geen treffers* krijgt een speling van een kwart van het venster (10 tot 60 minuten), zodat een cron die elk uur draait niet precies op de rand een melding geeft.
  - **Afwijkingen:**
    - geen *Ongebruikelijk hoog: 0* meer als het normaal precies 0 is en de waarde afgerond ook 0;
    - geen afwijkingen op ja/nee-checks (alleen 0 en 1, zoals *Herstart nodig*).
  - **RAM met een slimme drempel** waarschuwt pas vanaf 80% en is pas vanaf 90% critical, ook als het hoger is dan normaal. 68% RAM is geen probleem.
  - **CPU van een container** telt nu als deel van de hele machine: 110% (ruim één core) op een server met 4 cores is 27,6%, geen critical.
- Nieuwe Go-agent 0.45.3.

## 1.397.1 – 2026-12-05
### Opgelost
- **Standby: "Onbekende versie" bij een versie die net uit is.** RzSense haalt de lijst met versies maar eens per dag op. Volgde de Standby de Active naar een versie die na die keer uitkwam, dan weigerde hij met *De reserve kan zichzelf niet bijwerken naar …: Onbekende versie*. Nu kijkt RzSense bij een onbekende versie eerst opnieuw (hooguit eens per 5 minuten) en werkt de Standby zichzelf meteen bij.

## 1.397.0 – 2026-12-04
### Nieuw
- **mDS (de pagina voor je telefoon) in de moderne opmaak.** mDS ziet er nu net zo uit als het dashboard: een kop met de datum en een *live*-chip, vier cijfers in een strook (open problemen, servers online, geblokkeerd vandaag, beschikbaarheid), en kaarten met rijen met een statusvorm en een pijltje: *Nu aandacht nodig* (de snelle knoppen Bevestig, Onderhoud, Stil en Check klein onder elke melding), *Beveiliging* en *Netwerk* met een gekleurde icoontegel en het getal rechts, en *Servers en apparaten* per soort. De bladen van onderaf (server, check) zijn rustiger: geen gloed meer, gewone kopjes en cijfers in de letter van de app. Alles werkt zoals het werkte.

## 1.396.2 – 2026-12-04
### Opgelost
- **Instellingen liep vast op een telefoon** (Safari: *Er heeft zich herhaaldelijk een probleem voorgedaan*). De hartslag bij *Laden…* tekent op een klein canvas; de opmaak daarvan was in 1.332.2 per ongeluk als ongebruikt weggehaald. Op een scherm met een hoge pixeldichtheid (zoals een iPhone) werd dat canvas daardoor elke frame twee keer zo groot, tot de browser crashte. Dat gebeurde vooral op pagina's waar veel tegelijk laadt, zoals *Instellingen → Systeem*. De opmaak is terug, en een canvas zonder vaste maat wordt niet meer getekend.

## 1.396.1 – 2026-12-04
### Opgelost
- **Instellingen: hooguit twee boxen naast elkaar.** Ook op een heel breed scherm staan er nooit meer dan twee boxen naast elkaar, en twee boxen op een rij zijn even hoog. Op een smal scherm staat er één. Past de inhoud van een box niet in een halve breedte (een tabel, een lijst of te brede tekst), dan meet RzSense dat en zet hem over de hele breedte. Een box die alleen op zijn rij overblijft, neemt ook de hele breedte.

## 1.396.0 – 2026-12-04
### Nieuw
- **Instellingen in boxen: één pagina per groep.** Kies je in de beheerportal *Monitoring*, *Agents*, *IDS en EDR* of een andere groep, dan staat alles van die groep op één pagina, elk deel in een eigen afgeronde box, twee naast elkaar als er ruimte is. Boxen met een tabel of lijst nemen de hele breedte, en een onderdeel met meer boxen krijgt een kopje. Een klik op een onderdeel in het zijmenu springt naar zijn box, en tijdens het scrollen licht het onderdeel op dat je in beeld hebt. De tabbladen binnen een onderdeel zijn daarmee niet meer nodig. Aan je instellingen en aan het opslaan verandert niets; oude links naar een onderdeel komen bij zijn box uit.

## 1.395.0 – 2026-12-04
### Nieuw
- **Instellingen toont altijd alles.** De keuze *Eenvoudig* / *Uitgebreid* rechtsboven in de beheerportal is weg: je ziet voortaan altijd alle instellingen en alle onderdelen in het zijmenu. Er verandert niets aan je instellingen.
- **Het Logboek staat in de beheerportal**, onder *Instellingen → Systeem → Logboek*, en niet meer in het hoofdmenu. Links naar het oude Logboek (in meldingen, de ochtendsamenvatting en bladwijzers) gaan vanzelf naar de nieuwe plek. Gewone gebruikers kunnen het Logboek daar nog steeds bekijken.

## 1.394.3 – 2026-12-04
### Opgelost
- **De valse meldingen over RzSense zelf verdwijnen.** Bij deze update haalt RzSense de incidenten weg die over RzSense zelf gingen: *Sigma: Webshell Remote Command Execution · sed* (de opstart van de RzSense-container) en *Verborgen programma gestart · .rzsense-new* (de Go-agent die zichzelf bijwerkt). Het waren geen aanvallen. Een nog wachtende opdracht om zo'n proces te stoppen vervalt. Echte incidenten blijven staan.

## 1.394.2 – 2026-12-04
### Opgelost
- **Valse meldingen over RzSense zelf op de pagina Aanvallen.** Draait RzSense in een container, dan zag de agent op die server de opstart van RzSense als *Sigma: Webshell Remote Command Execution* (een programma van de webgebruiker), en wilde RzSense dat proces zelfs stoppen. De container start nu zonder zulke hulpprogramma's, en de agent herkent RzSense in zijn eigen container: geen melding, en nooit stoppen.
- **Geen melding "Verborgen programma gestart · .rzsense-new" meer** als de Go-agent zichzelf bijwerkt. Zijn proefdraai van de nieuwe versie heeft geen verborgen naam meer, en die van oudere Go-agents telt niet als verborgen programma.
- Nieuwe agent 1.126.1 en Go-agent 0.45.2.

## 1.394.1 – 2026-12-04
### Opgelost
- **De Go-agent haalde de RzSense-container weg.** Installeerde je de Go-agent (proef) op de server waar RzSense zelf als container draait (bv. je Standby), dan stopte en verdween de container: allebei heten ze `rzsense.service`, en het bestand van de Go-agent in `/etc/systemd/system` ging vóór de container van quadlet. Je gegevens blijven gewoon staan.
  - Het installatiescript en de Go-agent zetten nu nooit meer een eigen `rzsense.service` neer als die naam van iets anders is; de Go-agent draait daar met zijn timer (`rzsense-shadow.timer`).
  - *Weghalen* (`--remove`) stopt alleen nog de eigen dienst van de Go-agent, nooit de container.
  - Nieuwe Go-agent 0.45.1.
  - **Is het je overkomen?** Op die server: `sudo systemctl disable --now rzsense.service`, `sudo rm -f /etc/systemd/system/rzsense.service`, `sudo systemctl daemon-reload` en `sudo systemctl start rzsense`.
- **Go-agent niet meer op TrueNAS SCALE.** Het installatiecommando van de Go-agent (proef) zei op TrueNAS "De bash-agent is hier niet geïnstalleerd", terwijl die er gewoon is (op TrueNAS staat hij op een pool, niet in `/etc/default`). De Go-agent wordt op TrueNAS nog niet ondersteund: TrueNAS zet `/usr` en `/etc` bij elke update terug, dus hij zou daarna weg zijn.
  - Het installatiescript herkent TrueNAS nu en stopt met een duidelijke melding; er verandert niets aan de server.
  - In de *Agent Manager* staat bij een TrueNAS-server geen commando meer voor de proef, alleen uitleg (en het commando om een proef weg te halen, als die er toch staat).
  - *Overnemen* kan op TrueNAS niet: het staat bij wat de Go-agent nog tegenhoudt, ook op *Overzetten naar de Go-agent*.

## 1.394.0 – 2026-12-04
### Nieuw
- **Toegestane apparaten ook op de Standby.** Gebruik je *Onzichtbaar van buiten*, dan mogen de apparaten die van buiten op de Active mogen, nu ook op de Standby, ook als de Active plat ligt.
  - De lijst toegestane apparaten komt met de kopie mee (alleen de vingerafdruk van de sleutel, nooit de sleutel zelf). Een apparaat dat je op de Active intrekt, verdwijnt ook van de Standby; een apparaat dat je op de Standby zelf toestaat, blijft daar staan.
  - Met een gekoppelde Standby geldt het apparaat-cookie voor het domein dat beide delen (bv. `rzmon.jouwdomein.nl` en `standby.jouwdomein.nl` → `jouwdomein.nl`), zodat je browser het ook naar de Standby stuurt. Elk apparaat krijgt dat vanzelf bij het volgende bezoek aan de Active (via https).
  - *Onthoud mij* en passkeys gaan niet mee: op de Standby log je in met je wachtwoord en 2FA.
- **Active en Standby.** Overal in RzSense en in de handleiding heten de hoofdserver en de reserve nu **Active** en **Standby** (ook *Active node* en *Passive node*). De namen volgen het werk: de server die het werk doet heet Active. Neemt de Standby het over, dan heet die vanaf dan Active en de andere Standby; welke server het is, zie je aan het adres. Het menu heet nu *Instellingen → Systeem → Standby-RzSense*. *Reservekopie* (back-up), *reserve-adres* en *reserve-relay* van een agent en "e-mail als reserve" bij meldingen blijven zo heten: dat is iets anders.
- **Logootjes met naam en een nieuwe kaart.** De logootjes blijven (groen met A = Active, paars met S = Standby), maar staan nu met hun naam erbij, in de zijbalk en op het dashboard. Onder de naam van de server waarop je kijkt staat een streepje.
  - Het blokje op het dashboard is een moderne kaart *Active en Standby*: per server het adres, *Deze* en wanneer hij het laatst gezien is; ertussen hoe oud de laatste kopie is, en eronder de cijfers in tegels (kopieën, versie, agents, overstappen).
- **Https en Let's Encrypt als eigen onderdelen in het zijmenu**, onder *Instellingen → Toegang tot RzSense*, naast *Certificaten (SSL/TLS)*. Die tabbladen zijn er niet meer.

### Goed om te weten
- Het gedeelde cookie werkt alleen als de Active en de Standby een naam onder hetzelfde domein hebben (geen IP-adres). Het gaat dan ook naar je andere subdomeinen; wie het daar onderschept, komt alleen langs de apparaat-controle: wachtwoord en 2FA blijven nodig.
- Werk **eerst de Active** bij en open die één keer per apparaat (dat zet het nieuwe cookie), daarna de Standby.

## 1.393.2 – 2026-12-04
### Opgelost
- **Let's Encrypt via DNS (CNAME, met de hand of met een NS-record) mislukte altijd met *"Unable to find manual-auth-hook command '/usr/local/bin/php' in the PATH"*.** RzSense zette het pad naar PHP in de opdracht voor certbot tussen aanhalingstekens; certbot controleert vooraf of dat programma bestaat en nam de aanhalingstekens daarbij letterlijk mee. Het pad staat nu zonder aanhalingstekens in de opdracht. Een test bewaakt dat voortaan.
- Lukt het certbot toch niet om de hook te starten, dan zegt de kaart dat in gewone taal (*"certbot kan de hook van RzSense niet starten"*), in plaats van te verwijzen naar acme-dns.

## 1.393.1 – 2026-12-04
### Opgelost
- **Let's Encrypt via een CNAME werkte niet op de reserve.** *Aanmelden bij acme-dns* werd daar geweigerd met *"Alleen-lezen: dit is de reserve"*, waardoor de reserve nooit een eigen certificaat via de CNAME kon aanvragen. Aanmelden mag nu op de reserve, net als de rest van Let's Encrypt. Een test controleert voortaan dat elke Let's Encrypt-actie op de reserve mag.
- **Duidelijkere melding als poort 80 bij een ander programma uitkomt** (zoals een mailserver met webmail): in plaats van de laatste regel van certbot zegt RzSense nu dat je een manier via DNS moet kiezen.

## 1.393.0 – 2026-12-04
### Nieuw
- **Active node en passive node:** het venster *Adres van RzSense* (Agent Manager, en *Alle agents naar een ander adres*) heeft nu de velden **Active node** (de hoofdserver) en **Passive node** (de reserve-RzSense, voor alle agents). De tweede route naar de hoofdserver (het vroegere reserve-adres) staat onder *Geavanceerd*.
- **Altijd maar één active node:** een agent levert alleen af bij de passive node als die het werk heeft overgenomen; tot dan bewaart hij zijn metingen. Daarna gaat alles naar de passive node, zonder eerst de hoofdserver te proberen. Zolang de passive node actief is, neemt de hoofdserver zelf niets aan en verstuurt hij geen meldingen. Zo kunnen de gegevens nooit over twee servers verdeeld raken.
- **Terug na 10 minuten:** is de hoofdserver tien minuten achter elkaar bereikbaar (was twee), dan geeft de passive node het werk terug, laat dat meteen aan de hoofdserver weten en stuurt de agents terug. De geschiedenis van die periode gaat zoals altijd mee terug.
- **Overnemen na … minuten zelf instellen:** op *Instellingen → Systeem → Reserve-RzSense*, bij *Adres voor de agents* (1 tot 30 minuten, standaard 5).
- **Post-quantum voorbereid:** agent-updates kunnen naast ed25519 een tweede handtekening krijgen met ML-DSA-65 (geheim `AGENT_SIGN_KEY_PQ` in GitHub). De Agent Manager toont het als een update ook post-quantum is gecontroleerd.
- **A/S-logo's in de bovenbalk:** in plaats van het lange label staan er twee kleine RzSense-logo's, voor de hoofdserver en de reserve: groen met een **A** voor de active node, paars met een **S** voor de standby node. Wisselt het werk, dan wisselen letter en kleur mee. Ook in het blokje op het dashboard.
- Nieuwe agent 1.126.0 en Go-agent 0.45.0 (alleen afleveren bij de active node). Oudere agents werken zoals voorheen.

## 1.392.0 – 2026-12-04
### Nieuw
- **Servers buiten je lokale netwerk gebruiken het externe adres:** staat het IP-adres van een server niet bij *Lokale netwerken*, dan gebruiken de installatiecommando's het **externe adres** van RzSense (de Externe URL, anders het beheeradres) in plaats van het lokale adres.
- **Schakelaar 🏠 Intern / 🌐 Extern** in *Koppelcode maken* (Agent Manager), de proef met de Go-agent en de relay-installatie. RzSense kiest zelf (op het IP-adres van de server, of voor een nieuwe server: waar jij RzSense opent) en laat zien waarom; je kunt de andere kant kiezen.
- **Advies met knop voor bestaande agents:** staat een server buiten je netwerk en gebruikt hij nog niet het externe adres, dan zie je in de Agent Manager bij *Adres van RzSense* de knop **Overzetten naar het externe adres**. De agent test het nieuwe adres eerst; het oude blijft het reserve-adres.
- **Extern adres van de reserve-RzSense:** bij *Adres voor de agents* vul je ook een extern adres in; agents buiten je netwerk krijgen dat adres van de reserve.

## 1.391.0 – 2026-12-03
### Nieuw
- **Post-quantum https:** de container gebruikt nu Debian 13 met OpenSSL 3.5. https kiest **X25519MLKEM768** (ML-KEM samen met X25519) als de browser of agent dat aanbiedt; kent de browser of agent het niet, dan wordt het gewoon X25519 (of P-256 met TLS 1.2), zoals vroeger. Verkeer dat iemand nu opslaat, kan hij later ook met een quantumcomputer niet ontsleutelen. Getest: nieuwe client → X25519MLKEM768, oude client → X25519, TLS 1.2 → P-256.
- **Welke sleuteluitwisseling?** Onder het overzicht op *Instellingen → Toegang tot RzSense → Certificaten (SSL/TLS)* staat of https op deze server post-quantum of klassiek is. RzSense test dat één keer per dag zelf. Op een gewone installatie hangt het af van OpenSSL op de server (Rocky 10: post-quantum; Rocky 9: klassiek).
- De Go-agent biedt X25519MLKEM768 al aan (en valt terug op X25519); de bash-agent gebruikt wat curl en OpenSSL op de server kunnen. Er is geen nieuwe agent nodig.
- Container: nginx 1.26 (Debian 13) en PHP 8.3 op Debian 13. Bijwerken gaat zoals altijd met een nieuwe image; je instellingen en het datavolume blijven.

## 1.390.0 – 2026-12-03
### Nieuw
- **Let's Encrypt via een CNAME (acme-dns).** Voor wie poort 80 niet vrij heeft en bij wie het DNS-beheer geen NS-record op een subdomein toelaat, zoals STRATO. Kies bij *Instellingen → Toegang tot RzSense → Certificaten (SSL/TLS) → Let's Encrypt* de manier **Via DNS met een CNAME**, klik op **Aanmelden bij acme-dns** en laat `_acme-challenge.<domein>` met een CNAME naar de naam wijzen die je krijgt. Daarna gaan aanvragen en vernieuwen vanzelf; poort 80 en 53 zijn niet nodig.
  - Standaard de gratis openbare server `auth.acme-dns.io`; een eigen acme-dns-server kan ook. Die kan alleen TXT-records op die ene naam zetten, niets anders aan je domein.
  - Het wachtwoord bij acme-dns bewaart RzSense als geheim: nooit zichtbaar, niet in het wijzigingslogboek en niet in een export.
  - De voorcontrole en de proefaanvraag kijken eerst of de CNAME goed staat.
- **Let's Encrypt met de hand (TXT-record).** De manier **Via DNS met de hand**: RzSense toont bij de aanvraag de naam en de code van het TXT-record om te kopiëren, en kijkt elke 15 seconden via de openbare DNS of hij er staat (hooguit 40 minuten). Vernieuwen gaat dan niet vanzelf: RzSense stuurt 30 dagen voordat het certificaat verloopt een melding (eens per week).
- Het stappenplan toont per manier precies welke records je zet en hoe je ze bij je DNS-beheer invult (bv. bij STRATO `_acme-challenge.reserve`, zonder je domein erachter).

### Goed om te weten
- **Gewone installatie:** de hulpdienst mag voor Let's Encrypt nu tot een uur doen, voor de manier *met de hand*. Werk RzSense bij met de knop (of voer `install-rocky.sh` opnieuw uit) om dat mee te nemen.

## 1.389.2 – 2026-12-02
### Opgelost
- **Reserve: eigen certificaat en https instellen.** Stond op de reserve het beheeradres van de hoofdserver (bijvoorbeeld na het terugzetten van een back-up van de hoofdserver), dan stuurde de reserve elke wijziging door naar de hoofdserver ("RzSense is alleen via https te beheren: open …") en kon je Let's Encrypt en https op de reserve niet instellen. De reserve negeert dat adres nu, en bij de volgende kopie verdwijnt het (met *Beheer alleen via https* en *Inloggen via http weigeren*). Een eigen adres van de reserve blijft gewoon staan. Op de kaart *Let's Encrypt* zie je een waarschuwing zolang het zo is.

## 1.389.1 – 2026-12-02
### Opgelost
- **Let's Encrypt in de container: https-poort zelf kiezen.** Is 9443 al bezet (bijvoorbeeld door een mailserver als Axigen), vul dan op *Instellingen → Toegang tot RzSense → Certificaten (SSL/TLS) → Let's Encrypt* een andere **Https-poort van RzSense op deze server** in. RzSense controleert eerst of de poort vrij is, zet de webserver meteen om (zonder herstart) en kijkt of hij er daarna echt op luistert; anders blijft alles zoals het was. Het stappenplan toont de commando's met de nieuwe poort.
- **Container start ook als de https-poort bezet is.** Was de poort voor Let's Encrypt of een eigen certificaat bij het opstarten al in gebruik, dan startte de webserver niet. Nu start RzSense gewoon, zonder https op die poort, met een regel in het log van de container.

## 1.389.0 – 2026-12-02
### Nieuw
- **Let's Encrypt via DNS.** Staat er op hetzelfde IP-adres al iets op poort 80 en 443, zoals een mailserver met webmail, dan kan RzSense het certificaat nu via de DNS aanvragen. Kies bij *Instellingen → Toegang tot RzSense → Certificaten (SSL/TLS) → Let's Encrypt* de optie *Via DNS*. Je hebt geen API van je DNS-provider nodig.
- **Hoe het werkt:** één keer een NS-record dat `_acme-challenge.<domein>` aan de server geeft. Bij een aanvraag of vernieuwing start RzSense een klein DNS-servertje dat alleen op die ene naam de controlecode van Let's Encrypt geeft (op elke andere vraag weigert het), en het stopt na een minuut weer. Vernieuwen gaat vanzelf.
- **De proefaanvraag test eerst zelf** of een DNS-vraag van buiten bij RzSense aankomt (via de openbare DNS), en zegt anders precies wat er mist: het NS-record, het A-record van de DNS-server of poort 53. Foutmeldingen van Let's Encrypt over de DNS staan in gewone taal op de kaart.
- **Https op een eigen poort**: het veld *Poort voor https van buiten* (bv. 9443 als 443 al bezet is). Het stappenplan en *Als beheeradres gebruiken* nemen die poort mee.
- Het stappenplan toont via DNS de drie records en de firewall-commando's, ingevuld met jouw domein, IP-adres en poorten.

### Goed om te weten
- **Container:** de nieuwe image luistert voor het DNS-servertje op poort **8053** (`RZMON_DNS_PORT`), zonder root. Laat de firewall van de host 53 (UDP en TCP) daarheen sturen; de commando's staan op de kaart.
- **Gewone installatie:** ook daar op poort 8053, via de hulpdienst; de firewall stuurt 53 door.
- Een certificaat dat via poort 80 is aangevraagd, blijft zo vernieuwd worden. Kies je een andere manier, dan vraagt *Aanvragen en koppelen* het certificaat opnieuw aan.

## 1.388.1 – 2026-12-02
### Opgelost
- De uitleg bij *Eigen certificaat toevoegen* noemde de kop van een PEM-sleutel letterlijk; de controle op geheimen in de repo zag dat als een echte sleutel. De tekst zegt nu "begint met BEGIN PRIVATE KEY".

## 1.388.0 – 2026-12-02
### Nieuw
- **Certificaten (SSL/TLS) op één pagina:** *Instellingen → Toegang tot RzSense → Certificaten (SSL/TLS)*, met de tabbladen *Overzicht*, *Https* en *Let's Encrypt* (die stonden bij *Beheer van buiten*).
  - **Overzicht** van elk certificaat dat RzSense gebruikt: waarvoor, geldig tot, en hoeveel dagen nog.
  - **Eigen certificaat toevoegen** als PEM (certificaat, keten en sleutel; ook een versleutelde sleutel met wachtwoord) of als PFX/P12 met wachtwoord. RzSense controleert of de sleutel erbij hoort, of het niet verlopen is, welke namen erin staan en of er een keten bij zit. De sleutel komt nooit in de database en nooit terug in de browser; op een gewone installatie zet de hulpdienst (als root) hem neer.
  - **Koppelen:** de *beheerpagina* aan Let's Encrypt, een eigen certificaat of geen domeincertificaat; de *agents en de nooddeur* aan het eigen certificaat van RzSense of een eigen certificaat. Voor de agents in twee stappen (eerst de nieuwe vingerafdruk, dan wisselen), zodat geen agent het certificaat weigert. Keurt de webserver iets af, dan blijft alles zoals het was.
  - **Verwijderen:** een eigen certificaat dat nergens aan gekoppeld is, en Let's Encrypt (alleen weghalen, niet intrekken). Het eigen certificaat van RzSense is de nooddeur: vernieuwen kan, verwijderen niet.
  - **Waarschuwing** 30, 14, 7 en 1 dag voordat een eigen certificaat verloopt (RzSense kan het niet zelf vernieuwen).

## 1.387.0 – 2026-12-02
### Nieuw
- **Datalekken: e-mailadressen ook gratis controleren via XposedOrNot.** E-mailadressen controleren bij Have I Been Pwned kost een betaalde sleutel. Nu kan het ook bij [XposedOrNot](https://xposedornot.com): gratis en zonder sleutel. Zet bij *Instellingen → Web en buitenkant → Datalekken* de schakelaar **XposedOrNot** aan (standaard uit: zonder je keuze gaat er geen adres naar een extra partij). Met én zonder HIBP-sleutel: staan ze allebei aan, dan komen de lekken in één lijst, en een lek dat beide kennen staat er één keer in. Wachtwoorden blijven via de gratis Pwned Passwords van HIBP gaan; het domein controleren kan alleen via HIBP.

## 1.386.0 – 2026-12-02
### Nieuw
- **Meldingen en rapporten opnieuw ingedeeld:** vier onderdelen in plaats van zes.
  - **Kanalen**, met een tabblad **Escalatie**: escaleren (was een deel van *Wanneer melden*) en het beveiligingskanaal.
  - **Wat krijg ik waar**: welke melding via welk kanaal gaat, met de tabbladen *Storingen* (de regels per status en de taal), *Systeem* (was *Systeemmeldingen*) en *IDS* (was *IDS-pushmeldingen*).
  - **Minder meldingen**: *Bevestigen*, *Bundelen* (was een deel van *Wanneer melden*) en *Stille uren*.
  - **Rapporten**, zoals het was.
- **Bevestigen en melden na N op één plek.** *Status bevestigen* en *Melden na … mislukte checks* stonden op twee plekken en telden samen op. Nu staan ze samen onder *Minder meldingen → Bevestigen*, met de som eronder: *"Samen: je krijgt pas een melding na 4 mislukte controles achter elkaar (3 om de status te bevestigen, dan 2 om te melden)"*. Het blijven twee getallen: de ruiscontrole stelt *melden na N* per check bij, en bevestigen kun je per soort check instellen.
- **Alarmgedrag** (waarschuwen voordat een disk vol is, trends, UPS) staat nu bij *Monitoring → Vooruitkijken*: het is vooruitkijken, geen melding.
- Oude links en bladwijzers komen vanzelf op de nieuwe plek uit; de verwijzingen in de interface en de handleiding zijn bijgewerkt.

## 1.385.0 – 2026-12-02
### Nieuw
- **De reserve-RzSense volgt de versie van de hoofdserver.** Draait de hoofdserver een andere versie (nieuwer, of terug naar een oudere), dan werkt de reserve zich bij naar precies díe versie, hoe de hoofdserver ook bijgewerkt is. Niet tegelijk: de reserve wacht tot de hoofdserver een tijd goed draait (standaard 30 minuten; ook meteen, 2 uur of 1 dag). Gaat de nieuwe versie op de hoofdserver mis, dan heb je zo nog de reserve op de oude. Instellen bij *Instellingen → Systeem → Bijwerken* op de hoofdserver: **Reserve-node ook bijwerken** (standaard aan) en hoe lang wachten.
- **Elke manier van installeren:** met git (install-rocky.sh) werkt de reserve zichzelf bij via de hulpdienst; in een container doet de **agent op die server** het (bash-agent 1.125.0 of Go-agent 0.44.0, zie hieronder); zonder hulpdienst of agent staat het commando erbij.
- **Ook de hoofdserver in een container** werkt zich nu bij met de gewone knop *Nu bijwerken* als er een agent op die server draait (quadlet of compose). Zonder agent blijven de commando's staan.
- **Op de kaart Reserve-RzSense** zie je hoe de reserve bijgewerkt wordt en wat hij doet (wachten tot hoe laat, bezig, of waarom het niet lukt). Lukt het een uur na de wachttijd nog niet, dan krijg je een melding van de hoofdserver. Zolang de reserve keurig volgt, geen waarschuwing voor de andere versie.
- **Nieuwe agents:** bash-agent 1.125.0 en Go-agent 0.44.0 (bijwerken van RzSense in een container). Nodig voor de reserve of de hoofdserver in een container; voor de rest niet.

## 1.384.0 – 2026-12-02
### Nieuw
- **IDS: Dag afhandelen.** In de kop van elke dag (vandaag en eerdere dagen) staat *✔ Dag afhandelen (n)*: alle open incidenten van die dag in één keer.
- **IDS: Alles afhandelen.** Bovenaan de lijst *✔ Alles afhandelen (n)*: alles wat openstaat. Staat er een filter aan (zoeken, server, soort), dan heet hij *Gefilterde afhandelen* en sluit hij alleen wat je ziet. Je krijgt eerst een vraag, en daarna kun je het 9 seconden ongedaan maken met een tik op de melding.
- **Het hoofdmenu in de stijl van de instellingen:** per pagina een icoontegel in de kleur van de groep (Overzicht, Monitoring, Beveiliging, Netwerk, Analyse), een gevulde tegel voor de pagina waar je bent, en subpagina's met een lijn en een gekleurde streep.

### Opgelost
- **Instellingen op een breed scherm:** een kaart stond soms alleen op de linkerhelft met een leeg vak ernaast (bijvoorbeeld *Wanneer melden*). Nu vult de volgende kaart dat vak, en een kaart die alleen staat krijgt de hele breedte.

## 1.383.0 – 2026-12-02
### Nieuw
- **Ruiscontrole: minder onterechte meldingen.** Elke nacht (vanaf 4:30) bekijkt RzSense de meldingen van de laatste 7 dagen: hoe vaak, hoe lang, vanzelf weer goed, en steeds rond hetzelfde tijdstip? Per lawaaimaker de kleinste ingreep die werkt. Dit bouwt op *Zelf instellen*, *Slimme drempels* en *Slimme voorstellen*; er komt niets dubbel.
  - **Ruis dempen is ruimer:** 80% van de storingen binnen 15 minuten vanzelf weer goed is genoeg (was: elke storing binnen 5 minuten). *Melden na N* wordt zo gekozen dat je nooit langer wacht dan die grens.
  - **Steeds rond hetzelfde tijdstip een te hoge meetwaarde** (warnings: CPU, RAM, ping-tijd …): de check gaat naar *slim met vangnet*, die per uur van de week leert wat normaal is.
  - **Steeds rond hetzelfde tijdstip onbereikbaar of kapot** (critical, bv. tijdens een back-up of herstart): een stil venster voor alleen die check. Is het daarna nog mis, dan komt de melding alsnog.
  - **Net boven een vaste drempel:** de warning iets hoger, hooguit 10% per week en altijd onder critical. Critical blijft komen.
  - **Meldingen zonder check** (systeem, info, logbewaking, IDS, beveiliging): dezelfde melding binnen 15 minuten telt als één. Komt hij in een week vaak terug, dan wordt de pauze langer (tot 6 uur). Op de pagina Meldingen staat hij wel, met *gedempt*.
- **Proefweek:** de eerste week stelt RzSense alleen voor (bij Advies en op het tabblad Voorstellen); daarna past RzSense het zelf aan, met een ℹ️-melding en een regel in het Logboek. Terugzetten of negeren = RzSense stelt die check niet meer zelf in. Een stil venster van de ruiscontrole is nu ook terug te zetten in het Logboek.
- **Ruis deze week:** een nieuw eerste tabblad bij *Instellingen → Monitoring → Slimme drempels en advies*, met de totalen en de grootste lawaaimakers, en wat RzSense deed of voorstelt. Ook de ochtendsamenvatting noemt de ruis van de week.
- **Zelf instellen:** een nieuwe schakelaar *Drempelwaarden*, en twee getallen: wanneer een storing kort is (standaard 15 minuten) en de pauze voor dezelfde melding zonder check (standaard 15 minuten, 0 = uit).

## 1.382.0 – 2026-12-02
### Nieuw
- **Instellingen in een nieuw jasje.** Het menu heeft vier delen met elk een eigen kleur: *Algemeen*, *Bewaken*, *Beveiligen* en *Beheer*. Elke groep heeft een gekleurde icoontegel en een pijltje dat draait als je hem openklapt; het onderdeel waar je bent heeft een gekleurde streep, en de titel van de pagina dezelfde icoontegel.
- **Nieuwe indeling: wat bij elkaar hoort, staat samen.**
  - *Commando-checks* staat nu bij **Monitoring** (was Agents).
  - *Datalekken* staat nu bij **Web en buitenkant** (was Toegang tot RzSense).
  - Nieuwe groep **Koppelingen**: *Home Assistant (MQTT)* (was Agents), *AI-advies* en *REST API* (waren Systeem).
  - Nieuwe groep **Weergave en delen**: *Weergave* en *Statuspagina en schermlink* (waren Systeem).
  - **IDS en EDR** op volgorde: eerst het IDS (algemeen, beschermingen, per server, netwerk, DNS, dreigingsinformatie), dan de bescherming op de servers zelf (EDR, ransomware, programma's).
  - **Systeem** houdt alleen het beheer van RzSense zelf: bijwerken, back-up, reserve, database, prestaties, achtergrondtaken en exporteren.
  Oude links en bladwijzers blijven werken; de verwijzingen in meldingen en de handleiding zijn bijgewerkt.
- **Telefoon:** in plaats van een keuzelijst een knop met de groep en het onderdeel waar je bent. Tik erop en het hele menu opent als paneel; het vergrootglas ernaast zoekt meteen een instelling.

## 1.381.4 – 2026-12-02
### Opgelost
- **Telefoon: de tabbalk onderaan stond niet vast, maar schoof mee met de pagina.** Met de versie-, status- en reservechip naast het logo werd de bovenbalk breder dan het scherm; de telefoon maakte de hele pagina dan breder en de tabbalk (en de knop *+ Server*) viel half buiten beeld. De pagina wordt nu nooit breder dan het scherm, en op een smal scherm staat bij chips alleen het schildje van het logo.

## 1.381.3 – 2026-12-02
### Opgelost
- **Server met de Go-agent: functies zeiden "agent 1.97.0 nodig" en kregen hun instellingen niet.** De Go-agent heeft een eigen versienummer (0.x); RzSense vergeleek dat met de nummers van de bash-agent. Op de pagina Reverse proxy stond dan *Agent 1.97.0 / 1.98.0 of nieuwer nodig*, en de Go-agent kreeg sommige instellingen niet (toegestane apparaten en virtual patching op de proxy, de WAF, Suricata, ransomware, programma's, tijdelijk sudo, scannen van buitenaf). Doet de Go-agent het werk, dan telt hij daarvoor nu als de nieuwste agent.
- **"public key does not match pinned public key" bij een installatie- of koppelcommando.** Het commando kreeg de vingerafdruk van het eigen certificaat van RzSense, ook als het adres in het commando een geldig certificaat heeft (bv. Let's Encrypt via de reverse proxy). Nu per adres: een geldig certificaat → gewone controle; het eigen certificaat → die vingerafdruk. Geldt voor Linux (bash en Go-daemon), de proef met de Go-agent, Windows, de uitrolcode en de relay.
- Een kopie voor de reserve kon in een zeldzaam geval (drie kopieën in dezelfde seconde) meteen weer opgeruimd worden.

## 1.381.2 – 2026-12-02
### Opgelost
- **Een passieve node verstuurt geen meldingen meer**, via geen enkel kanaal: een reserve in stand-by, en een hoofdserver die het werk met de hand heeft overgedragen. De planner deed dat al niet, maar wat op de node zelf gebeurde (inloggen, een blokkade, een toegangsaanvraag, een bezoek via een onbekende proxy, het certificaat van de reserve) ging toch naar je kanalen. Zulke meldingen staan nu alleen op de pagina Meldingen, met de reden. *Hoofdserver is terug* komt wel; testberichten, *wachtwoord vergeten* en de noodlink werken ook. Een actieve reserve meldt gewoon alles.

## 1.381.1 – 2026-12-02
### Opgelost
- **Meldingen over RzSense zelf en log-checks volgen nu de kanalen per status** (Instellingen → Meldingen → per status). Eerst gingen ze naar álle ingeschakelde kanalen: een warning zoals *Reserve-RzSense loopt achter*, *Van buitenaf: er staat iets nieuws open*, een probleem met het certificaat of een treffer van een log-check kwam dan ook per e-mail en via Pushover, ook als die voor Warning uit stonden.

## 1.381.0 – 2026-12-01
### Nieuw
- **Nieuwe Linux-servers meteen met de Go-agent (daemon):** bij *Installeren of koppelen → Linux-server* is het commando met de koppelcode nu standaard de Go-agent, zelfstandig, met eigen instellingen en sleutel. De bash-agent blijft beschikbaar als *Klassieke agent (bash)*.
- **Overzetten naar de Go-agent** (Servers → Servers en agents): per server hoe ver het is (nog bash, proef, klaar om over te nemen, de Go-agent doet het werk, volledig over, blijft bash).
- **Bash-agent opruimen:** heeft de Go-agent 7 dagen het werk gedaan zonder terug te vallen, dan ruimt hij met één klik (en je bevestiging) de bash-agent op, na een reservekopie. Daarna: *Volledig verbonden met de daemon sinds …*.
- **Statuschip** bovenaan de Agent Manager, zoals bij de containers: *Running*, *Waiting*, *Stopped* of *Not connected*.
- Nieuwe Go-agent 0.43.0.

## 1.380.0 – 2026-12-01
### Nieuw
- **Inzicht in de Windows-agent**, zoals bij de Go-agent op Linux: in de Agent Manager de tegel **🧠 Service** en de uitklaprij **Service en verbinding** (workers, verbindingen, TLS, versleuteling, de hash van `rzsense-agent.exe` naast het ondertekende bestand) met **🔎 Nu testen**. Op de server `rzsense-agent.exe status`, `connect` en `test` (zie *Windows-agent → Op de server zelf*).
- Nieuwe Go-agent 0.42.0.

## 1.379.0 – 2026-12-01
### Nieuw
- **Inzicht in de Go-agent (daemon):** in de Agent Manager de tegel **🧠 Daemon** en de uitklaprij **Daemon en verbinding**: de workers (rondes, snel vragen, watcher), de verbindingen met RzSense (open, keep-alive, verzoeken en fouten, TLS, vastgezette vingerafdruk, versleuteling met de eigen sleutel), de **integriteit** (RzSense legt de hash van het bestand op de server naast het ondertekende bestand dat hij aanbiedt) en de laatste **verbindingstest**. Met **🔎 Nu testen** test de agent binnen ongeveer 15 seconden.
- Op de server: `sudo rzsense status`, `sudo rzsense connect` en `sudo rzsense test` (zie *Linux-agent → Inzicht in de daemon*).
- Nieuwe Go-agent 0.41.0.

## 1.378.0 – 2026-12-01
### Nieuw
- **De Go-agent als worker** (Go-agent 0.40.0): één verbinding met RzSense die open blijft, rondes in de daemon zelf met foutopvang en de systemd-watchdog, en een **wachtrij** voor metingen als RzSense even niet bereikbaar is (Windows en Linux).
- **Snel vragen:** de Go-agent vraagt elke 15 seconden met een klein, versleuteld verzoek of er iets klaarstaat (een nieuwe check, bijwerken, herstellen). Zo ja, dan stuurt hij meteen een rapport: een wijziging staat binnen seconden op de server in plaats van bij de volgende minuut. Het vragen telt niet als rapport.
- Nieuwe Go-agent 0.40.0.

## 1.377.0 – 2026-12-01
### Nieuw
- **De stand van de agent in een modern jasje** (bovenaan de Agent Manager): een kopregel met een gekleurde stip (online of niet), wanneer het laatste rapport kwam en vanaf welk adres, en de knop *Opnieuw installeren* of *Bijwerken* rechts. Daaronder tegels met de versie, de laatste run, Realtime, de verbinding en de stiltes van de laatste 7 dagen (op Windows ook de Windows-versie en Windows Update). De details (verbindingscontrole, duur per onderdeel, stiltes met hun reden) zijn uitklaprijen. Ook op een telefoon en in donker.

## 1.376.0 – 2026-12-01
### Nieuw
- **De Go-agent voor Linux draait als daemon** (`rzsense.service`): één dienst die blijft draaien en elke minuut zelf een ronde start, net zoals de Windows-agent een service is. Servers met de Go-agent stappen bij de volgende automatische update vanzelf over van de timer naar de daemon; nieuwe installaties krijgen meteen de daemon. Zie *Linux-agent → De daemon*.
- Nieuwe Go-agent 0.39.0.

## 1.375.0 – 2026-12-01
### Nieuw
- **Eén certificaat voor de hoofdserver en de reserve.** De hoofdserver zet de namen en IP-adressen van de reserve in zijn eigen certificaat en geeft certificaat en sleutel versleuteld mee naar de reserve, die ze in zijn webserver zet (Apache via de hulpdienst, of nginx in de container). Agents vertrouwen de reserve dan meteen op https met zijn IP-adres, **zonder reverse proxy**. Standaard aan; op de reserve uit te zetten (*Instellingen → Systeem → Reserve-RzSense → Certificaat*). Let's Encrypt voor een eigen naam kan op de reserve daarnaast gewoon.
- *Adres voor de agents* leeg = automatisch: het adres dat de reserve meldt als agents dat kunnen controleren, anders https op het IP-adres van de reserve met het gedeelde certificaat.

### Opgelost
- **Container:** RzSense zocht zijn eigen certificaat op poort 443 in plaats van op de nooddeur (8443), en kon nginx na *Vernieuwen* niet herladen (geen systemd). Agents kunnen het certificaat van een container nu vastzetten, en vernieuwen werkt.
- **Container:** bij het opstarten maakt de container niet meer zelf een nieuw certificaat als agents het vastzetten; dat gaat via *Vernieuwen* (eerst klaarzetten, dan wisselen).

## 1.374.0 – 2026-12-01
### Nieuw
- **De Agent Manager is opnieuw ingedeeld.** Bovenaan de stand van de agent en een strook *Aandacht* (alleen als er iets is), daaronder de onderdelen als tegels in vier groepen: *Monitoren*, *Beveiliging*, *Beheer* en *Verbinding en onderhoud*. Elke tegel zegt in één regel hoe het staat; klik voor een venster met alle instellingen. Wat op een server niet bestaat, staat er niet meer; wat uit staat, vind je onder *＋ Onderdeel aanzetten*. *Installeren of koppelen* is een knop bovenaan.

### Opgelost
- **Rommel als "0s 1s 0s …" in de knop Agent Manager** (en op andere plekken) als de browser de pagina vertaalde. RzSense vraagt de browser nu om niet te vertalen: het heeft zelf Nederlands en Engels (accountmenu rechtsboven → *Taal*).

## 1.373.0 – 2026-12-01
### Nieuw
- **Met de hand overdragen aan de reserve en teruggeven**, bijvoorbeeld voor gepland onderhoud (*Instellingen → Systeem → Reserve-RzSense*). **Overdragen aan de reserve** op de hoofdserver: die stopt met checks en meldingen, de reserve neemt meteen over en houdt het werk tot je op **Teruggeven** klikt (op de hoofdserver of de reserve). Op de reserve neemt **Nu overnemen** meteen over, ook als de hoofdserver weg is (zonder de gewone 5 minuten). Bij het teruggeven komt de geschiedenis mee, zoals na een storing.

## 1.372.0 – 2026-12-01
### Nieuw
- **Agents gaan pas na een aantal mislukte rapporten naar de reserve-RzSense** (agent 1.124.0 en Go-agent 0.38.0 nodig). Je stelt het aantal in bij *Instellingen → Systeem → Reserve-RzSense → Adres voor de agents* (1 tot 10, standaard 3). Tot dan bewaren de agents hun metingen. Per server kun je het overschrijven (`RESERVE_AFTER=`) en een eigen adres zetten (`MONITOR_URL_RESERVE=`).
- **De passieve node in de Agent Manager.** Bij *Verbinding* staat per agent 🛟 met het adres van de reserve, na hoeveel mislukte rapporten hij overstapt, hoeveel het er nu zijn, en of het laatste rapport via de reserve ging.

### Nieuwe agent
- Nieuwe agent 1.124.0 en nieuwe Go-agent 0.38.0 (Windows en Linux).

## 1.371.0 – 2026-12-01
### Nieuw
- **De reserve-RzSense is alleen-lezen.** Alles komt van de hoofdserver; servers, checks en instellingen wijzig je op de reserve niet meer (RzSense weigert het, en in *Instellingen* zijn die kaarten grijs). Wel op de reserve: https en Let's Encrypt, het beheeradres, toegang van buiten, back-ups, updates, storingen bevestigen en onderhoud. Heeft de reserve het werk overgenomen, dan kun je ook IDS-incidenten afhandelen en IP's blokkeren.
- **E-mail en meldkanalen op de reserve: volgen de hoofdserver, of een eigen instelling** (*Instellingen → Systeem → Reserve-RzSense*, op de reserve).
- **Wie mag op de reserve inloggen, stel je per account in** (🛟 bij *Gebruikers*, op de hoofdserver; standaard uit). Wie de koppelcode maakt, krijgt het vanzelf; zonder beheerder met het vinkje waarschuwt de hoofdserver. Inloggen zonder account op het lokale netwerk werkt op de reserve niet. Noodgeval: `install.php --reserve-login <gebruiker>` op de reserve.

### Opgelost
- **De instellingen van Let's Encrypt werden op de reserve overschreven** met die van de hoofdserver. Ze zijn nu van de reserve zelf, net als https.

## 1.370.0 – 2026-12-01
### Nieuw
- **Hoofdserver en reserve in één oogopslag, op beide servers.** Een chip in de bovenbalk (🟢 *Hoofd actief · reserve klaar*, 🟠 *Reserve actief* of 🔴 *Reserve loopt achter*) en een blokje bovenaan het dashboard: welke server actief is, wanneer de andere het laatst gezien is, de laatste kopieën, of de versies gelijk zijn en hoeveel agents de reserve kennen.
- **Melding als de reserve achterloopt.** Krijgt de reserve een uur geen kopie, dan meldt de hoofdserver *Reserve-RzSense loopt achter*, en *loopt weer bij* als het weer goed is.

## 1.369.6 – 2026-11-30
### Opgelost
- **WAF: bij "wacht op SWAG" stond niet wat je moest doen** (agent 1.123.12 nodig voor de precieze lijst). Op *Reverse proxy → WAF* staan nu de regels die je één keer bij SWAG zet, zoals al in de beheerportal. De agent kijkt bovendien welke van de vier regels SWAG al heeft: je ziet alleen wat er nog ontbreekt, of, als ze er alle vier staan, dat je de SWAG-container nog opnieuw moet aanmaken.

### Nieuwe agent
- Nieuwe agent 1.123.12 en nieuwe Go-agent 0.37.3 (Windows en Linux). Voor Windows verandert er niets in de werking.

## 1.369.5 – 2026-11-30
### Opgelost
- **De WAF startte niet als de centrale dienst van CrowdSec je installatie weigerde** ("authenticate watcher … Forbidden"; agent 1.123.11 nodig). Met *delen met de community* aan meldt CrowdSec zich aan bij die dienst, en weigert die, dan start CrowdSec helemaal niet. De agent laat CrowdSec zich nu eerst één keer opnieuw aanmelden. Weigert de dienst weer, dan draait de WAF verder zonder delen; dat staat dan bij de WAF (*Reverse proxy → WAF*) en in het logboek. Delen uit en weer aan zetten probeert het opnieuw.

### Nieuwe agent
- Nieuwe agent 1.123.11 en nieuwe Go-agent 0.37.2 (Windows en Linux). Voor Windows verandert er niets in de werking.

## 1.369.4 – 2026-11-30
### Opgelost
- **De WAF startte niet ("unable to compile filter IpInRange(req.ClientIP, …)")** (agent 1.123.10 nodig). De regel die je eigen netwerk nooit tegenhoudt, gebruikte een veld dat CrowdSec in die regels niet kent. CrowdSec kon de instellingen daardoor niet laden en de WAF bleef uit. Na het bijwerken van de agent schrijft hij de regel opnieuw en start de WAF weer. Je eigen netwerk wordt nog steeds herkend aan het IP-adres van de bezoeker.
- **Overnemen door de Go-agent weigerde een nieuwere Go-agent dan de gebouwde.** Sinds 1.369.1 geldt als nieuwste Go-agent de versie die echt gebouwd klaarstaat; een agent die daar al voorbij was, gold als "nog niet bijgewerkt". Nieuwer is nu ook goed.

### Nieuwe agent
- Nieuwe agent 1.123.10 en nieuwe Go-agent 0.37.1 (Windows en Linux). Voor Windows verandert er niets in de werking.

## 1.369.3 – 2026-11-30
### Opgelost
- **De proef met de Go-agent kwam niet aan 98%, door het meetmoment.** De bash-agent en de Go-agent meten een paar seconden na elkaar. Daartussen start of stopt er een proces, komt er een blokkade in de firewall bij of herstart een container. Een verschil telt nu pas als dezelfde meting ook de vorige keer verschilde. Was het maar één keer anders, dan staat er ≈ en telt de ronde als gelijk. Een echte fout komt elke ronde terug en telt dus nog steeds.
- **Proef: de grootte van een schijf die meegroeit** (zoals ZFS, btrfs of een netwerkschijf) mag een halve procent verschillen, want die beweegt mee met wat er vrij is.
- **Proef: de korte hulpprogramma's van de agents zelf** (zoals `ps` en `timeout`) tellen niet meer mee in de lijst met processen.
- **Proef: de CPU-belasting** telt niet als de bash-agent tijdens de meting bezig was (net als het CPU-gebruik).

## 1.369.2 – 2026-11-28
### Opgelost
- **De Windows-agent bleef op ⬆️ staan en stond bij "Nu aandacht nodig", ook als hij de nieuwste was.** Het overzicht van de agents vergeleek elke agent met het nummer van de bash-agent ("versie 0.37.0 (nieuwste 1.123.9)"). De Windows-agent, en de Go-agent op een server waar hij het werk overnam, worden nu vergeleken met de nieuwste Go-agent. De tegel *Nieuwste versie* toont beide nummers.

## 1.369.1 – 2026-11-28
### Opgelost
- **De Windows-agent bleef "niet bijgewerkt" staan (⬆️), ook na het bijwerken.** RzSense noemde als nieuwste agent het nummer uit de code. De agents zelf bouwt en ondertekent GitHub pas een paar minuten later, in een aparte stap. Werkte je RzSense in die minuten bij, dan kreeg je de agents van de vorige versie. De Windows-agent installeerde die, bleef dus op het oude nummer staan en probeerde het elke 6 uur opnieuw. De Go-agent op Linux weigerde zo'n bestand. Nu geldt als nieuwste de agent die echt gebouwd klaarstaat.
- **Een nieuwe versie van RzSense komt pas als zijn agents klaar zijn.** RzSense wacht met aanbieden (en met automatisch bijwerken) tot GitHub de agents van die versie heeft gebouwd en ondertekend. Dat is meestal 5 tot 10 minuten. Onder *Instellingen → Systeem → Bijwerken* zie je dan ⏳ met de reden. Ook de container-image wacht daar nu op; die bevatte steeds de agents van de vorige versie.

## 1.369.0 – 2026-11-28
### Nieuw
- **De Go-agent op Linux met de hand bijwerken: `sudo rzsense update`** (Go-agent 0.37.0). Bijwerken gaat vanzelf bij de volgende ronde, maar met dit commando kan het meteen, met dezelfde controles van de handtekening. Met `--check` kijk je alleen of er een nieuwere versie is.
- **De dienst van de Go-agent zet zichzelf goed voor podman.** Was hij geïnstalleerd met een te strenge afscherming, dan past hij die na het bijwerken zelf aan (zoals bij de bash-agent). Opnieuw installeren hoeft dus niet.

### Nieuwe agent
- Nieuwe Go-agent 0.37.0 (Windows en Linux). Voor Windows verandert er niets in de werking.

## 1.368.5 – 2026-11-28
### Opgelost
- **De proef met de Go-agent telde niet op servers met podman** (Go-agent 0.36.5 nodig). De Go-agent zag daar geen enkele container, omdat zijn dienst de opslag van podman niet mocht gebruiken. Elke vergelijking van *containers: lijst* was daardoor anders. Wil je de dienst dezelfde afscherming geven als die van de bash-agent, zodat ook de andere onderdelen met containers goed werken, voer dan het installatiescript van de Go-agent nog eens uit; nodig voor de proef is dat niet.
- **Proef: poort 9090 (Cockpit) gaf steeds een verschil bij *poorten: processen*.** Bij een dienst die systemd via een socket start, houden systemd en de dienst dezelfde poort vast. De bash-agent noemde `systemd` en de Go-agent `cockpit-tls`; dat telt nu als gelijk.

### Nieuwe agent
- Nieuwe Go-agent 0.36.5 (Windows en Linux). Voor Windows verandert er niets in de werking.

## 1.368.4 – 2026-11-28
### Opgelost
- **Valse melding "Docker-socket voor iedereen schrijfbaar" bij IDS → hardening** (agent 1.123.9 nodig). Op servers waar `/var/run/docker.sock` een snelkoppeling is (bijvoorbeeld podman met podman-docker) keek de agent naar de rechten van de snelkoppeling in plaats van de socket zelf. Daardoor gaf de proef met de Go-agent bovendien elke ronde een verschil bij *IDS (proef): hardening*, zodat hij op zo'n server nooit telde.

### Nieuwe agent
- Nieuwe agent 1.123.9.

## 1.368.3 – 2026-11-28
### Opgelost
- **Programma's zag op Linux-servers met systemd vrijwel niets** (agent 1.123.8 nodig). De agent telde alleen programma's in zijn eigen afgeschermde omgeving, en dat waren bijna alleen zijn eigen processen. Na het bijwerken meldt hij één keer alle programma's die draaien; heb je *Programma's* aan, verwacht dan na de leerperiode een paar nieuwe programma's om te beoordelen. Dezelfde fout zat in de Go-agent en gaf in de proef steeds een verschil bij *draaiende programma's*.

### Nieuwe agent
- Nieuwe agent 1.123.8 en nieuwe Go-agent 0.36.4 (Windows en Linux). Voor Windows verandert er niets in de werking.

## 1.368.2 – 2026-11-28
### Opgelost
- De test voor ransomware in GitHub Actions faalde na 1.368.1: hij vond het logboek van de agent niet meer door een andere volgorde in de code. De werking van de agent was in orde.

### Nieuwe agent
- Nieuwe agent 1.123.7.

## 1.368.1 – 2026-11-28
### Opgelost
- **Tijdelijk sudo en een account vergrendelen (IDS) werkten niet op Linux-servers met systemd** (agent 1.123.6 nodig). De dienst van de agent mocht niet in `/etc` schrijven, dus het sudo-bestand en het vergrendelen van het account kwamen er niet. Een mislukte aanvraag voor tijdelijk sudo werd bovendien niet gemeld; nu wel, met de reden. Werk de agents bij (*Servers → Bijwerken*).

### Nieuwe agent
- Nieuwe agent 1.123.6.

## 1.368.0 – 2026-11-28
### Nieuw
- **Servers toevoegen en beheren gebeurt op de pagina *Servers*.** Daar staan nu de knop **＋ Server toevoegen** en het tabblad **Alle checks** (waren op *Monitoring*). *Monitoring* is voor kijken en reageren; *Servers* voor inrichten.
- **Op de kaart van elke agent-server**: **✎ Bewerken**, **＋ Check** en **💡 … nieuw gevonden** (wat de agent ziet maar nog niet bewaakt wordt), naast de *Agent Manager*.
- **Nieuwe groep *Zonder agent*** op *Servers*: servers die RzSense van buitenaf bewaakt (ping, poorten, webpagina's, SNMP), met de soort, het adres, het aantal checks en **✎ Bewerken** en **＋ Check**.
- Op *Monitoring* blijft een klein knopje **＋ Server**; dat opent de pagina *Servers* met het formulier. In de balk onder een server staat **⚙️ Op Servers** in plaats van *✎ Bewerken* en *💡 nieuw gevonden*. *＋ Check* blijft er ook staan.
- Een oud adres (`#dashboard/allchecks`, ook in een bladwijzer) gaat vanzelf naar *Servers → Alle checks*.
- Het label *Rustig* op de pagina *Aanvallen* (en de andere toestanden) heeft nu uitleg als je erop staat: het gaat over open incidenten, niet over het aantal aanvallen.

### Opgelost
- Twee tests van de WAF hadden een vaste datum en faalden vanaf 28 november; ze rekenen nu vanaf vandaag.

## 1.367.4 – 2026-11-28
### Opgelost
- **Losse tijden in de knop *Agent Manager*** (een rij als `1s 0s 1s 0s`) bij het vertalen van de pagina door Chrome of Edge. De vertaalfunctie raakt in de war van tekst die elke seconde verandert (*… s geleden*) en laat stukjes daarvan op andere plekken achter. Alle tellers die doorlopen worden nu niet meer door de browser vertaald; de vorige versie deed dat alleen voor de teller *volgende over*. RzSense heeft zelf een Engelse interface (de taalkeuze bij de instellingen), zodat de vertaalfunctie van de browser niet nodig is.

## 1.367.3 – 2026-11-28
### Opgelost
- **Proef met de Go-agent: 0% gelijk door het CPU-gebruik.** Op een server met één kern mat de Go-agent het werk van de bash-agent mee (100% tegenover een paar procent), en elke ronde telde daardoor als ongelijk. Was de bash-agent bezig tijdens de meting, dan telt *cpu: gebruik* niet meer als verschil; in de tabel staat het erbij. Druk daarna op *Opnieuw beginnen te tellen*.

- **Losse tekens in de knop *Agent Manager*** (een rij als `0s 0s 0s`). Dat komt van de vertaalfunctie van de browser: die raakt in de war van de teller *volgende over … s*, die elke seconde ververst. De teller is nu gemarkeerd als *niet vertalen*. RzSense heeft zelf Engels (de taalkeuze bij de instellingen); zet daarvoor de vertaling van de browser uit.

### Nieuwe agent
- Nieuwe Go-agent 0.36.3 (Windows en Linux). Voor Windows verandert er niets in de werking.

## 1.367.2 – 2026-11-28
### Opgelost
- **Proef met de Go-agent: *via http, maar deze server mag alleen via https verbinden*.** Op een server waar in de instellingen van de agent nog een http-adres staat en RzSense de bash-agent later een https-adres gaf, gebruikte de Go-agent het oude adres en werd hij geweigerd. Hij gebruikt nu hetzelfde adres als de bash-agent. Draai het installatiecommando uit het blok *Go-agent* opnieuw.

### Nieuwe agent
- Nieuwe Go-agent 0.36.2 (Windows en Linux). Voor Windows verandert er niets in de werking.

## 1.367.1 – 2026-11-27
### Opgelost
- **Overnemen op een server met veel bewaakte bestanden kon de eerste ronde te lang maken.** De Go-agent begon met een lege stand en maakte van elk bewaakt bestand opnieuw een vingerafdruk. Hij neemt nu de stand van de bash-agent over, en begrenst het werk per ronde.
- Bij het overnemen wordt de firewalltabel van het IDS niet meer opnieuw geladen (de tellers per adres blijven staan).

### Nieuwe agent
- Nieuwe Go-agent 0.36.1 (Windows en Linux). Voor Windows verandert er niets in de werking.

## 1.367.0 – 2026-11-27
### Nieuw
- **De Go-agent scant uploads (ClamAV) en beheert Suricata op het proxynetwerk.** Daarmee doet hij alles wat de bash-agent op een reverse proxy doet: het beleid, de WAF, antivirus en Suricata. Geen van die onderdelen houdt het overnemen nog tegen.

### Nieuwe agent
- Nieuwe Go-agent 0.36.0 (Windows en Linux). Voor Windows verandert er niets in de werking.

### Goed om te weten
- Dit houdt overnemen nu alleen nog tegen: Home Assistant-checks (die horen bij de add-on), de relay (die draait in zijn eigen container en blijft de bash-agent) en vaker dan elke minuut rapporteren.
- De containers voor de WAF, ClamAV en Suricata worden bij het overnemen niet opnieuw aangemaakt: de Go-agent gebruikt dezelfde mappen en ziet dat ze er al staan.

## 1.366.0 – 2026-11-27
### Nieuw
- **De Go-agent beheert de WAF op de reverse proxy.** Dezelfde container, bestanden en zelftest als de bash-agent. De WAF houdt het overnemen niet meer tegen.

### Opgelost
- **WAF: de OWASP-regelset werd in de stand *alleen zeker* niet geladen** (agent 1.123.5 nodig). In de configuratie voor CrowdSec stond de lijst met regels die alleen melden dubbel op één regel, zodat CrowdSec een regel met een naam kreeg die niet bestaat. In de stand *detecteren* stond er daardoor een onzinregel tussen. Na het bijwerken van de agent herstart de WAF één keer.

### Nieuwe agent
- Nieuwe agent 1.123.5 en nieuwe Go-agent 0.35.0 (Windows en Linux). Voor Windows verandert er niets in de werking.

### Goed om te weten
- Dit houdt overnemen nog tegen: antivirus (ClamAV) en Suricata op de reverse proxy, en Home Assistant-checks. De relay blijft de bash-agent.
- Gebruik je de WAF, kijk dan na het bijwerken van de agent op de pagina van de reverse proxy of de zelftest goed is.

## 1.365.0 – 2026-11-27
### Nieuw
- **De Go-agent beschermt de reverse proxy.** SWAG en Nginx Proxy Manager, met hetzelfde beleid en dezelfde voorzichtigheid als de bash-agent (eerst testen, dan herladen, en terugzetten als een site daarna niet meer antwoordt). *Reverse proxy beschermen* houdt het overnemen niet meer tegen.
- **In de proef** komt er een regel *Reverse proxy (proef): het beleid dat de Go-agent zou schrijven* bij. Die is gelijk als de Go-agent byte voor byte dezelfde nginx-bestanden zou schrijven als er nu staan.

### Nieuwe agent
- Nieuwe Go-agent 0.34.0 (Windows en Linux). Voor Windows verandert er niets in de werking.

### Goed om te weten
- Dit houdt overnemen nog tegen: de WAF, antivirus (ClamAV) en Suricata op de reverse proxy, en Home Assistant-checks. De relay blijft de bash-agent.
- Bij het overnemen op een reverse proxy wordt het beleid niet opnieuw doorgevoerd: de Go-agent ziet dat het er al staat.

## 1.364.0 – 2026-11-27
### Nieuw
- **De Go-agent leest de logs van webdiensten.** SWAG, Nginx Proxy Manager, Home Assistant en Vaultwarden: hetzelfde als de bash-agent. Logs van webdiensten houden het overnemen niet meer tegen.

### Opgelost
- **Mislukte logins bij Vaultwarden werden niet geteld** (agent 1.123.4 nodig). In de log van Vaultwarden staat een punt achter het adres; RzSense kreeg het adres met die punt en sloeg het over. Brute force op Vaultwarden via de log viel daardoor niet op.

### Nieuwe agent
- Nieuwe agent 1.123.4 en nieuwe Go-agent 0.33.0 (Windows en Linux). Voor Windows verandert er niets in de werking.

### Goed om te weten
- Dit houdt overnemen nog tegen: de reverse proxy beschermen (met WAF, antivirus en Suricata) en Home Assistant-checks. De relay blijft de bash-agent.

## 1.363.0 – 2026-11-27
### Nieuw
- **De Go-agent doet Programma's, jagen op sporen en tijdelijk sudo.** Die drie houden het overnemen niet meer tegen.
- **In de proef** komt er een regel *Programma's (proef): draaiende programma's* bij: het aantal programma's dat beide agents zien draaien.
- De proefronde en de ronde van de Go-agent mogen nu 5 minuten duren (was 90 seconden). Dat geldt na het opnieuw draaien van het installatiecommando uit het blok *Go-agent*.

### Nieuwe agent
- Nieuwe Go-agent 0.32.0 (Windows en Linux). Voor Windows verandert er niets in de werking.

### Goed om te weten
- Dit houdt overnemen nog tegen: logs van webdiensten (alleen waar zo'n log gevonden is), de reverse proxy met WAF en antivirus, en Home Assistant-checks. De relay blijft de bash-agent: die draait in zijn eigen container, zonder systemd.
- Lokaasbestanden, tijdelijk sudo en een account vergrendelen doet de Go-agent buiten de afscherming van zijn dienst, omdat hij binnen die afscherming niet in `/etc` of in je eigen mappen mag schrijven.

## 1.362.0 – 2026-11-27
### Nieuw
- **De Go-agent herkent ransomware.** Lokaasbestanden, wijzigingen tellen, extensies, losgeldbriefjes, versleutelde tekst, een snapshot en het schrijvende proces stoppen: hetzelfde als de bash-agent. Ransomware-detectie houdt het overnemen niet meer tegen.
- **In de proef** komen er twee regels bij in het blok *Go-agent*: *Ransomware (proef): bewaakte mappen* en *mappen om uit te kiezen*. De Go-agent plaatst in de proef geen lokaasbestanden.

### Nieuwe agent
- Nieuwe Go-agent 0.31.0 (Windows en Linux). Voor Windows verandert er niets in de werking.

### Goed om te weten
- Met deze versie kan een server met IDS, EDR, Realtime en ransomware-detectie overnemen, zodra de proef lang genoeg gelijk is.
- Dit houdt overnemen nog tegen: logs van webdiensten (alleen waar zo'n log gevonden is), Programma's, tijdelijk sudo, de reverse proxy met WAF en antivirus, de relay en Home Assistant-checks.

## 1.361.0 – 2026-11-27
### Nieuw
- **De Go-agent doet Realtime en de endpoint-sensoren (EDR).** Hij heeft een eigen watcher die bij een login, een dienst die stopt of een gewijzigd bewaakt bestand meteen een ronde start, en dezelfde sensoren als de bash-agent (auditd, netwerk, bestanden, containers, Suricata). Realtime en EDR houden het overnemen daarom niet meer tegen.
- **In de proef** komt er een regel *EDR (proef): sensoren* bij in het blok *Go-agent*: of auditd met de regels, inotify, containers en YARA er voor beide agents hetzelfde uitzien. De Go-agent start in de proef geen sensoren.

### Nieuwe agent
- Nieuwe Go-agent 0.30.0 (Windows en Linux). Voor Windows verandert er niets in de werking.

### Goed om te weten
- Dit houdt overnemen nog tegen: ransomware-detectie, logs van webdiensten (alleen waar zo'n log gevonden is), Programma's, tijdelijk sudo, de reverse proxy met WAF en antivirus, de relay en Home Assistant-checks.
- De watcher van de Go-agent is een tijdelijke systemd-dienst. Na een herstart van de server start de eerstvolgende ronde hem weer; tot die tijd (hooguit een minuut) is er geen Realtime.
- Een verbinding zonder bekend programma meldt de Go-agent met het juiste adres. De bash-agent schoof de velden daar één plaats op.

## 1.360.0 – 2026-11-27
### Nieuw
- **De Go-agent kan het IDS helemaal overnemen.** Hij zet dezelfde firewalltabel als de bash-agent (blokkades, bekende aanvallers, lokaas-poort), stopt een proces, isoleert de server, vergrendelt een account en bewaakt bestanden. Het IDS houdt het overnemen daarom niet meer tegen.
- **In de proef blijft het een dry-run.** Nieuwe regels in het blok *Go-agent*: *IDS (proef): firewall (wat de Go-agent zou zetten)* en *IDS (proef): isoleren (wat de Go-agent open zou laten)*. De Go-agent zet dan zelf niets; RzSense vergelijkt zijn lijst met wat de bash-agent zette.
- Overnemen blijft vastzitten aan een goede proef: 60 rondes, 98% gelijk, met alle regels van het IDS erbij.

### Opgelost
- **Proef, hardening: bestanden die iedereen mag wijzigen gaven een verschil.** Er gaan hooguit vijf voorbeelden mee, en welke vijf verschilt per agent. RzSense vergelijkt nu alleen óf ze er zijn.

### Nieuwe agent
- Nieuwe Go-agent 0.29.0 (Windows en Linux). Voor Windows verandert er niets in de werking.

### Goed om te weten
- Dit houdt overnemen nog tegen: Realtime, endpoint-sensoren (EDR), ransomware-detectie, logs van webdiensten (alleen waar zo'n log gevonden is), Programma's, tijdelijk sudo, de reverse proxy met WAF en antivirus, de relay en Home Assistant-checks.
- Na het overnemen bouwt de Go-agent de firewalltabel één keer opnieuw op. De inhoud is dezelfde; alleen de tellers per adres beginnen opnieuw.

## 1.359.0 – 2026-11-27
### Nieuw
- **IDS in de Go-agent, tweede stap van de dry-run.** De Go-agent neemt nu alles waar wat het IDS nodig heeft, en RzSense legt het naast de bash-agent. Nieuwe regels in het blok *Go-agent*: *IDS (proef): webshells*, *verdachte verbindingen*, *uitgaande verbindingen*, *hardening*, *SUID-bestanden*, *pakketcontrole*, *mappen om te bewaken* en *bestanden bewaken*.
- Bij *bestanden bewaken* vergelijkt RzSense het aantal bewaakte bestanden en een steekproef van hooguit 300 bestanden met wat het zelf van de bash-agent bewaart.
- **Er wordt nog steeds niets geblokkeerd, vergrendeld of gestopt door de Go-agent**, en het IDS houdt het overnemen nog tegen.

### Opgelost
- **Hardening: extra beheerders (UID 0) werden nooit gemeld** (agent 1.123.3 nodig). De controle stond in RzSense, maar de bash-agent stuurde de meting niet mee.

### Nieuwe agent
- Nieuwe agent 1.123.3 en nieuwe Go-agent 0.28.0 (Windows en Linux). Voor Windows verandert er niets in de werking.

### Goed om te weten
- SUID-bestanden en de pakketcontrole verschijnen pas in de proef nadat de Go-agent ze op de achtergrond heeft gemeten: SUID binnen een uur, de pakketcontrole binnen een dag.
- Processen en verbindingen komen en gaan tussen de twee metingen. Daar mag één verschil zijn; bij uitgaande verbindingen de helft.

## 1.358.0 – 2026-11-27
### Nieuw
- **Let's Encrypt-certificaat, aangevraagd door RzSense zelf.** Is RzSense van buiten bereikbaar zonder reverse proxy, dan vraag je bij *Instellingen → Toegang tot RzSense → Beheer van buiten → 🔒 Let's Encrypt-certificaat* een gratis, geldig certificaat aan voor je domein. RzSense koppelt het aan de webserver en vernieuwt het vanzelf (certbot, vanaf 30 dagen voor het verloopt). Werkt bij de gewone installatie (`install-rocky.sh`, Apache, via de hulpdienst als root) en in de container (als `www-data`, zonder root).
- **Voorcontrole en proefaanvraag.** De voorcontrole kijkt in de openbare DNS of je domein naar het publieke IP-adres van je internetlijn wijst, en waarschuwt voor een AAAA-record (IPv6). De proefaanvraag gaat naar de testserver van Let's Encrypt, zodat je hun limieten niet raakt.
- **Stappenplan: wat, hoe en waar.** Op de kaart staat per installatie wat je bij je domeinprovider, in je router en in de firewall van de server moet doen, ingevuld met jouw domein, LAN-IP, publieke IP en poorten, met de commando's om te kopiëren.
- **Veilig koppelen.** Vóór de aanvraag test RzSense of de webserver de controlebestanden geeft; vóór het koppelen test het de nieuwe instelling (`apachectl configtest` of `nginx -t`) en zet het de vorige terug als de webserver die afkeurt. Foutmeldingen van Let's Encrypt staan in gewone taal op de kaart, met de oplossing.
- **De agents en de nooddeur merken er niets van.** Het certificaat geldt alleen voor de domeinnaam (eigen virtuele host). Op het IP-adres blijft het eigen certificaat van RzSense, dus agents met een vastgezet certificaat hoef je niet aan te passen.
- In de terminal: `sudo php install/install.php --acme test|issue <domein> [e-mail]`, `--acme renew [--force]`, `--acme status` en `--acme remove`.

### Goed om te weten
- **Gewone installatie:** werk RzSense bij met de knop (of voer `install-rocky.sh` opnieuw uit). Dan krijgt Apache de map voor de controlebestanden (`/.well-known/acme-challenge/`) en krijgt de hulpdienst de nieuwe taak `rzmon-acme`. certbot installeert RzSense zelf als het nodig is (uit EPEL). De virtuele host voor het domein staat in `/etc/httpd/conf.d/zz-rzmon-letsencrypt.conf` en wordt bij elke update opnieuw gemaakt uit `rzmon.conf`.
- **Container:** de nieuwe image bevat certbot en een extra https-poort, **9443** (`RZMON_TLS_PORT`). Laat de firewall van de host 80 doorsturen naar 8080 en 443 naar 9443 (de commando's staan op de kaart). Het certificaat staat in het datavolume.
- Heb je een reverse proxy zoals SWAG, laat die het certificaat dan gewoon regelen; daar verandert niets.

## 1.357.2 – 2026-11-27
### Opgelost
- **De proef met de Go-agent telde niet door en verdween steeds uit beeld.** Bij elk rapport van de bash-agent ruimde RzSense de stand van de proef mee op. De teller kwam daardoor nooit verder dan één ronde, en na *Opnieuw beginnen te tellen* stond er meestal *Op deze server loopt nog geen proef*, terwijl de rondes gewoon aankwamen. De stand blijft nu staan. Hiervoor is geen nieuwe agent nodig.
- Daardoor kon overnemen (60 rondes nodig) op geen enkele server beschikbaar komen; dat kan nu wel.

## 1.357.1 – 2026-11-27
### Opgelost
- **`sudo rzsense status` gaf *command not found* op Rocky, RHEL en Alma.** Daar zoekt sudo niet in `/usr/local/bin`. Het installatiecommando van de Go-agent zet nu ook een verwijzing in `/usr/bin` (en haalt die bij verwijderen weer weg). Draai het installatiecommando opnieuw; tot die tijd werkt `/usr/local/bin/rzsense status`.
- Een test van de IDS-proef hing af van hoe het systeem `sleep` levert; de werking verandert niet.

## 1.357.0 – 2026-11-27
### Nieuw
- **IDS in de Go-agent, eerste stap: een dry-run.** Op een server waar het IDS aan staat en de proef loopt, neemt de Go-agent hetzelfde waar als de bash-agent, en RzSense legt de twee naast elkaar. In het blok *Go-agent* komen de regels *IDS (proef): gevoelige bestanden*, *gebruikers*, *groepen met rechten*, *kernelmodules*, *verdachte processen* en *diensten die automatisch starten*.
- **Er wordt niets geblokkeerd, vergrendeld of gestopt door de Go-agent.** Het IDS blijft het werk van de bash-agent, en het IDS houdt het overnemen nog steeds tegen.

### Opgelost
- **Proef met de Go-agent kwam op een trage server niet meer aan.** Na *Opnieuw beginnen te tellen* bleef er *Op deze server loopt nog geen proef* staan: de Go-agent wachtte te lang op de bash-agent en de ronde werd afgebroken. Hij wacht nu hooguit 15 seconden (Go-agent 0.27.0; hij werkt zichzelf bij als er nog af en toe een ronde aankomt, anders het installatiecommando opnieuw draaien).

### Nieuwe agent
- Nieuwe Go-agent 0.27.0 (Windows en Linux). Voor Windows verandert er niets in de werking.

### Goed om te weten
- Voor deze vergelijking bewaart RzSense, alleen zolang de proef loopt, wat de bash-agent waarnam: van bestanden alleen de SHA-256, nooit de inhoud.
- Nog niet in de dry-run: verdachte verbindingen, webshells, SUID-bestanden, de pakketcontrole, hardening en bestanden bewaken. Die volgen, daarna pas het ingrijpen.

## 1.356.2 – 2026-11-27
### Opgelost
Uit de tweede proefronde op een echte server:
- **Proef met de Go-agent: *dienst …: details* verschilde op "sinds" met een paar seconden.** De bash-agent bewaart die details een tijd; is de klok na het opstarten gelijkgezet, dan scheelt het begin van een dienst een paar seconden. Dat telt niet meer (15 seconden marge).
- **Een dienst die opnieuw gestart is sinds de bewaarde meting van de bash-agent** (ander hoofdproces, later begin) telt niet meer als verschil.
- Het proces bij een poort en het CPU-gebruik: opgelost in Go-agent 0.26.0 (zie de changelog van de Go-agent).

### Nieuwe agent
- Nieuwe Go-agent 0.26.0 (Windows en Linux). Voor Windows verandert er niets in de werking.

## 1.356.1 – 2026-11-27
### Opgelost
- Een automatische test van logs verzamelen kon falen als twee pakketjes in dezelfde seconde gemaakt werden: hun volgorde is dan willekeurig. Geen wijziging in de werking.

## 1.356.0 – 2026-11-27
### Nieuw
- **De Go-agent stuurt nu ook de wifi-meting mee**, zoekt certificaatbestanden (*Opnieuw zoeken* bij een SSL-check), beantwoordt **🧪 Test** uit de Agent Manager, kan het **meetpunt van buitenaf** zijn en levert de **diagnose voor AI-advies**.

### Opgelost
- **Overnemen door de Go-agent: 🧪 Test, het meetpunt van buitenaf en een AI-diagnose stonden onder een verkeerde naam in de lijst van wat mag.** Een klik op 🧪 Test zou een server waar de Go-agent het werk doet daardoor terug hebben gezet naar de bash-agent. Niemand had dit kunnen raken: op geen enkele server deed de Go-agent al het werk.

### Nieuwe agent
- Nieuwe Go-agent 0.25.0 (Windows en Linux). Voor Windows verandert er niets in de werking.

### Goed om te weten
- Daarmee stuurt de Go-agent alles mee wat de bash-agent meestuurt, **behalve het beveiligingsblok**: Realtime, IDS (met blokkeren, isoleren en lokaas), endpoint-sensoren, ransomware-detectie, programma's, jagen op sporen, tijdelijk sudo, en wat bij de reverse proxy hoort (WAF, antivirus, Suricata). Staat daarvan iets aan voor een server, dan blijft de bash-agent daar het werk doen.
- De relay en de Home Assistant-add-on blijven bij de bash-agent.

## 1.355.0 – 2026-11-27
### Nieuw
- **De Go-agent doet nu ook databasechecks, WireGuard en netwerkverkeer.** Checks op een database, een VPN-peer en netwerkverkeer houden het overnemen niet meer tegen.
- **In de proef vergeleken:** het blok *Go-agent* krijgt de regel *WireGuard: peers*.

### Nieuwe agent
- Nieuwe Go-agent 0.24.0 (Windows en Linux). Voor Windows verandert er niets in de werking.

### Goed om te weten
- Databasechecks worden **niet** in de proef vergeleken: de Go-agent voert ze pas uit als hij het werk doet, zodat de database niet twee keer per minuut bevraagd wordt.
- De wifi-meting van een server (signaal en snelheid, voor *Netwerk → Snelheid*) stuurt de Go-agent nog niet mee.
- Wat overnemen nu nog tegenhoudt: Realtime, IDS, endpoint-sensoren en ransomware-detectie, en de Home Assistant-checks (die horen bij de add-on).

## 1.354.0 – 2026-11-27
### Nieuw
- **De Go-agent leest nu ook Proxmox VE en TrueNAS SCALE uit.** Checks van die soorten houden het overnemen niet meer tegen.
- **In de proef vergeleken:** het blok *Go-agent* krijgt de regels *Proxmox: guests*, *Proxmox-guest …*, *Proxmox: opslag* en *TrueNAS* (versie en apps).

### Opgelost
- Een automatische test van de waakhond kon op een minuutgrens net anders afronden dan de bash-agent en dan onterecht falen.
- Een automatische test eiste dat ook een tweede proefronde, een paar seconden later, precies gelijk was; op een drukke testmachine is dat niet altijd zo. De eerste ronde blijft streng gecontroleerd.

### Nieuwe agent
- Nieuwe Go-agent 0.23.0 (Windows en Linux). Voor Windows verandert er niets in de werking.

### Goed om te weten
- Op TrueNAS installeert de Go-agent nooit iets en werkt hij niets bij, ook zichzelf niet buiten zijn eigen bestand. Of de Go-agent op TrueNAS geïnstalleerd kan worden, is niet getest.
- Wat overnemen nu nog tegenhoudt: Realtime, IDS, endpoint-sensoren, ransomware-detectie, en checks op databases, VPN en netwerkverkeer.

## 1.353.0 – 2026-11-27
### Nieuw
- **De Go-agent heeft nu ook de waakhond** (🐕 in de Agent Manager): een bericht via Pushover of ntfy als RzSense een tijd onbereikbaar is of als de checks stilstaan. De waakhond houdt het overnemen niet meer tegen.
- **De Go-agent wacht tijdens een update van RzSense**, net als de bash-agent: geen alarm en geen terugval op de bash-agent zolang de aangekondigde update loopt.

### Nieuwe agent
- Nieuwe Go-agent 0.22.0 (Windows en Linux). Voor Windows verandert er niets in de werking.

### Goed om te weten
- De waakhond is getest tegen een nagebootste berichtendienst, niet tegen de echte Pushover of ntfy.
- Anders dan de bash-agent bewaart de Go-agent tijdens een update geen metingen in een wachtrij: van die paar minuten ontbreken dan de meetpunten van CPU, geheugen en schijven.
- Wat overnemen nu nog tegenhoudt: Realtime, IDS, endpoint-sensoren, ransomware-detectie, Proxmox en TrueNAS, en checks op databases, VPN en netwerkverkeer.

## 1.352.0 – 2026-11-27
### Nieuw
- **De Go-agent kan nu ook zelf herstellen** (✎ → 🩹 *Zelf herstellen* bij een check): een dienst herstarten, een container starten, of een eigen herstelcommando van de server uitvoeren. Dat houdt het overnemen niet meer tegen.
- De grenzen zijn dezelfde als bij de bash-agent: hooguit één poging per 10 minuten en 3 per dag per check, en `HEAL=0` op de server zet het uit.

### Nieuwe agent
- Nieuwe Go-agent 0.21.0 (Windows en Linux). Voor Windows verandert er niets in de werking.

### Goed om te weten
- Zelf herstellen wordt **niet** in de proef vergeleken: de Go-agent herstart pas iets als hij het werk doet.
- De **waakhond** (een melding via Pushover of ntfy als RzSense onbereikbaar is) doet de Go-agent nog niet; staat die voor een server aan, dan houdt het overnemen tegen.
- Wat overnemen verder nog tegenhoudt: Realtime, IDS, endpoint-sensoren, ransomware-detectie, Proxmox en TrueNAS, en checks op databases, VPN en netwerkverkeer.

## 1.351.0 – 2026-11-27
### Nieuw
- **De Go-agent leest nu ook containers (Podman en Docker) en stuurt heartbeats door.** Checks op een container, op Podman en heartbeat-checks houden het overnemen niet meer tegen.
- **In de proef vergeleken:** het blok *Go-agent* krijgt de regels *containers: lijst* en *container …* (status, health, image, pod, herstarts), eens per 10 minuten.

### Nieuwe agent
- Nieuwe Go-agent 0.20.0 (Windows en Linux). Voor Windows verandert er niets in de werking.

### Goed om te weten
- **Zelf herstellen** (een container of dienst laten herstarten) doet de Go-agent nog niet. Staat dat voor een check aan, dan houdt het overnemen tegen.
- Wat overnemen verder nog tegenhoudt: Realtime, IDS, endpoint-sensoren, ransomware-detectie, Proxmox en TrueNAS, en checks op databases, VPN en netwerkverkeer.

## 1.350.0 – 2026-11-27
### Nieuw
- **De Go-agent kan nu ook logs:** log-checks, logs verzamelen (*Logs*), logs vinden en een map doorbladeren in de Agent Manager. Die onderdelen houden het overnemen niet meer tegen.
- De veiligheidsregels zijn dezelfde als bij de bash-agent: alleen bestanden binnen `LOG_DIRS`, of logs in een map uit RzSense binnen `LOG_DIRS_MAX`; nooit sleutels, wachtwoorden of instellingen.

### Opgelost
- **Bash-agent: een logbestand dat een symlink is, werd verkeerd gelezen** (agent 1.123.2). De agent nam de grootte van de link in plaats van die van het bestand. Dat kwam aan het licht bij het vergelijken met de Go-agent.

### Nieuwe agent
- Nieuwe bash-agent 1.123.2 en nieuwe Go-agent 0.19.0 (Windows en Linux). Voor Windows verandert er niets in de werking.

### Goed om te weten
- Logs worden **niet** in de proef vergeleken: de Go-agent leest ze pas als hij het werk doet (anders zou elke regel twee keer tellen). Ze zijn getest door dezelfde bestanden door de bash-code en door de Go-agent te laten lezen.
- Wat overnemen nu nog tegenhoudt: Realtime, IDS, endpoint-sensoren, ransomware-detectie, containers, Proxmox en TrueNAS, en checks op heartbeats, databases, VPN en netwerkverkeer.

## 1.349.0 – 2026-11-27
### Nieuw
- **De Go-agent voert nu ook commando-checks uit**, op dezelfde manier als de bash-agent: kale omgeving, time-out, standaard als `nobody`. Commando-checks houden het overnemen daarom niet meer tegen.
- De instellingen blijven gelden: commando-checks moeten in RzSense aan staan (*Instellingen → 🖥️ Commando-checks*), en `COMMANDS=0` op de server zelf blokkeert ze altijd.

### Nieuwe agent
- Nieuwe Go-agent 0.18.0 (Windows en Linux). Voor Windows verandert er niets in de werking.

### Goed om te weten
- Commando-checks worden **niet** in de proef vergeleken: de Go-agent voert ze pas uit als hij het werk doet. Ze zijn getest door dezelfde commando's door de bash-code en door de Go-agent te laten uitvoeren.
- Wat overnemen nu nog tegenhoudt: Realtime, IDS, endpoint-sensoren, ransomware-detectie, logs verzamelen of doorzoeken, containers, Proxmox en TrueNAS, en checks op logs, heartbeats, databases, VPN en netwerkverkeer.

## 1.348.0 – 2026-11-27
### Nieuw
- **De Go-agent meet nu ook schijfgezondheid (SMART), UPS en pad-checks**, met de doorvoertest (iperf3). Checks van die soorten houden het overnemen niet meer tegen.
- **In de proef vergeleken:** het blok *Go-agent* krijgt de regels *schijf …: gezondheid*, *UPS …* en *pad-check #…*. Bij een pad-check telt het pad zelf (netwerkkaart, adres, gateway, snelheid, bereikbaar of niet); de vertraging per hop verschilt per meting en telt niet.

### Nieuwe agent
- Nieuwe Go-agent 0.17.0 (Windows en Linux). Voor Windows verandert er niets in de werking.

### Goed om te weten
- Wat overnemen nu nog tegenhoudt: Realtime, IDS, endpoint-sensoren, ransomware-detectie, logs verzamelen of doorzoeken, containers, Proxmox en TrueNAS, en checks op commando's, logs, heartbeats, databases, VPN en netwerkverkeer.

## 1.347.0 – 2026-11-27
### Nieuw
- **De Go-agent stuurt nu ook de softwarelijst en de klok.** *Kwetsbaarheden* en de check *Tijd* houden het overnemen daarom niet meer tegen.
- **In de proef vergeleken:** het blok *Go-agent* krijgt de regels *klok*, *software: pakketten*, *software: systeem* en *software: bereikbaar via het netwerk*. De softwareregels verschijnen als Kwetsbaarheden of End-of-life aan staat, kort nadat de lijst opnieuw gemaakt is (eens per dag, of na een update).

### Nieuwe agent
- Nieuwe Go-agent 0.16.0 (Windows en Linux). Voor Windows verandert er niets in de werking.

### Goed om te weten
- Wat overnemen nu nog tegenhoudt: Realtime, IDS, endpoint-sensoren, ransomware-detectie, logs verzamelen of doorzoeken, containers, Proxmox en TrueNAS, en checks op commando's, paden, schijfgezondheid (SMART), UPS, heartbeats, databases, VPN en netwerkverkeer.

## 1.346.1 – 2026-11-27
### Opgelost
- De automatische test van Updates in de Go-agent faalde op GitHub (die draait niet als root). Geen wijziging in de werking.

### Nieuwe agent
- Nieuwe Go-agent 0.15.1 (alleen voor de tests).

## 1.346.0 – 2026-11-27
### Nieuw
- **De Go-agent kan nu ook Updates.** Hij meldt welke updates er klaarstaan (met beveiliging en *herstart nodig*) en installeert ze als je daar in *Updates* om vraagt, met dezelfde voortgang als bij de bash-agent. Updates houdt het overnemen daarom niet meer tegen.
- **In de proef vergeleken:** het blok *Go-agent* krijgt een regel *updates*. Die verschijnt eens per uur, vlak nadat de bash-agent gekeken heeft.

### Nieuwe agent
- Nieuwe Go-agent 0.15.0 (Windows en Linux). Voor Windows verandert er niets in de werking.

### Goed om te weten
- Op een standaardinstallatie houdt nu niets het overnemen meer tegen, behalve wat je zelf gebruikt: IDS, endpoint-sensoren, Kwetsbaarheden, Realtime, containers, en checks op logs, commando's, paden, schijfgezondheid en de klok.
- Het installeren van updates door de Go-agent is getest met een nagebootste pakketbeheerder; de lijst met klaarstaande updates wordt in de proef tegen de bash-agent gelegd. Laat de proef daarom eerst een paar uur lopen.

## 1.345.2 – 2026-11-27
### Opgelost
Uit de eerste proefronde op een echte server (Rocky/RHEL met systemd):
- **Proef met de Go-agent: certificaten leken te verschillen terwijl ze gelijk waren.** De bash-agent kapt een naam met een komma af (`Starfield Technologies\`) en schrijft letters met accenten als `\C5\91`; de Go-agent heeft de hele naam. Dat telt niet meer als verschil.
- Meldt een server 100 of meer certificaten (RzSense bewaart er hooguit 100), dan telt wat de Go-agent meer leest niet als verschil.
- **Bij *dienst …: details* staat nu welk onderdeel verschilt**, met beide waarden. Eerst zag je twee gelijke regels met ≠.
- De lijst *diensten om uit te kiezen* mag een paar namen verschillen: tijdelijke diensten met een nummer komen en gaan.
- In de lijst met wat overnemen tegenhoudt stonden `knet` en `outblock` als losse onderdelen; die horen bij het IDS.

## 1.345.1 – 2026-11-27
### Opgelost
- **Overnemen door de Go-agent: logs van webdiensten hielden het met het IDS aan op elke server tegen**, ook op servers zonder SWAG, Home Assistant of Vaultwarden. Dat telt nu alleen nog op een server waar de bash-agent zo'n log echt gevonden heeft.
- Ter verduidelijking van 1.345.0: zonder IDS houdt op een standaardinstallatie alleen **Updates** het overnemen nog tegen.

## 1.345.0 – 2026-11-27
### Nieuw
- **De Go-agent leest nu ook logins, sudo en su.** Dat stond standaard aan en hield het overnemen daarom op bijna elke server tegen. Vanaf Go-agent 0.14.0 is het geen blokkade meer: logins komen bij *Meldingen* en *Toegang* binnen zoals van de bash-agent.
- Bij het overnemen en teruggaan gaat er geen login verloren en komt er geen dubbel: beide agents gebruiken dezelfde bladwijzer in het log.

### Nieuwe agent
- Nieuwe Go-agent 0.14.0 (Windows en Linux). Voor Windows verandert er niets in de werking.

### Goed om te weten
- Wat overnemen op een standaardinstallatie nu nog tegenhoudt: **Updates** en **logs van webdiensten** (allebei standaard aan), en IDS, endpoint-sensoren en Kwetsbaarheden als je die gebruikt. Die volgen.
- Voer op een server waar de proef al loopt het installatiecommando nog **één keer** opnieuw uit.

## 1.344.0 – 2026-11-27
### Nieuw
- **Overnemen per server: de Go-agent doet het werk.** In de Agent Manager, in het blok *Go-agent*, staat nu de knop **Overnemen**. De Go-agent stuurt dan het echte rapport en de bash-agent wordt uitgezet (niet weggehaald).
- **Alleen als het veilig kan.** RzSense staat het pas toe na 60 proefrondes waarvan minstens 98% gelijk was, en alleen als de server niets gebruikt wat de Go-agent nog niet meet. Het blok zegt precies wat het nog tegenhoudt.
- **Vanzelf terug naar de bash-agent** als het rapporteren niet lukt (binnen 10 minuten), als je later iets aanzet wat de Go-agent nog niet kan, of met de knop *Terug naar de bash-agent*. Er valt dus geen bewaking stil.
- In het logboek en bij de meldingen staat wanneer de Go-agent het overnam en wanneer de bash-agent terugkwam.

### Nieuwe agent
- Nieuwe Go-agent 0.13.0 (Windows en Linux). Voor Windows verandert er niets in de werking.

### Goed om te weten
- De Go-agent meet nu: CPU, geheugen, schijven, opstarttijd, poorten, diensten (met details en extra tests), certificaten en processen. **Dit kan hij nog niet**, en houdt overnemen dus tegen zolang het voor de server aan staat: logins, sudo en su; Updates; logs van webdiensten; IDS en endpoint-sensoren; Kwetsbaarheden; Realtime; containers (Podman), Proxmox en TrueNAS; log- en commando-checks; zelf herstellen; de relay. Logins, Updates en logs van webdiensten staan standaard aan, dus op de meeste servers kan overnemen pas als de Go-agent die ook kent. Dat zijn de volgende stappen.
- Zolang de Go-agent het werk doet, komt er van die server geen netwerkverkeer per netwerkkaart en geen klokafwijking binnen, en werken 🧪 Test en *Opnieuw zoeken* naar certificaten niet.
- Voer op een server waar de proef al loopt het installatiecommando nog **één keer** opnieuw uit (voor het bewakertje van de terugval).

## 1.343.0 – 2026-11-27
### Nieuw
- **De proef met de Go-agent werkt zichzelf bij.** Tot nu toe moest je bij elke nieuwe Go-agent het installatiecommando opnieuw uitvoeren. Vanaf Go-agent 0.12.0 haalt de agent een nieuwere versie zelf op bij RzSense.
- **Veilig:** de agent vervangt zichzelf alleen als de handtekening van de ontwikkelaar klopt, de versie echt nieuwer is en het nieuwe bestand op de server kan draaien. Een overgenomen RzSense kan zo geen eigen code op je servers zetten. Lukt iets niet, dan blijft de oude versie draaien en staat de reden in het blok *Go-agent (proef)*.
- Staat *bijwerken vanuit RzSense* voor de agent uit (`REMOTE_UPDATE=0`), dan werkt ook de Go-agent zichzelf niet bij.

### Nieuwe agent
- Nieuwe Go-agent 0.12.0 (Windows en Linux). Voor Windows verandert er niets in de werking.

### Goed om te weten
- Voer op een server waar de proef al loopt het installatiecommando nog **één keer** opnieuw uit. Daarna hoeft dat niet meer.

## 1.342.0 – 2026-11-27
### Nieuw
- **Proef met de Go-agent: details per dienst, extra tests en de dienstenlijst.** De Go-agent (0.11.0) doet nu ook de diepere controle van een dienst: de poorten van zijn processen, een test die bij de dienst past (webserver, database, SSH, mail, DNS, tijd) en de fouten in het log. Daarnaast de extra tests die je bij een service-check instelde (URL of poort) en de lijst met diensten om uit te kiezen.
- **Wanneer het gelijk is:** of de dienst draait, het hoofdproces, de poorten, wat dicht is, en de soort en uitkomst van de test moeten kloppen. De responstijd in de tekst telt niet, en een dienst die net start of stopt tussen de twee metingen ook niet.
- Een eigen testscript bij een dienst voert de Go-agent in de proef niet uit; dat veld telt niet mee.

### Nieuwe agent
- Nieuwe Go-agent 0.11.0 (Windows en Linux). Voor Windows verandert er niets in de werking.

## 1.341.0 – 2026-11-27
### Nieuw
- **Proef met de Go-agent: certificaten en processen erbij.** De Go-agent (0.10.0) leest nu ook de certificaten uit (bestanden en `host:poort`) en meet de proces-checks en de lijst met processen. RzSense legt ze naast die van de bash-agent.
- **Certificaten** gelden als gelijk bij dezelfde naam, uitgever, vervaldatum en keten. *Vertrouwd* en *fout* tellen als ja of nee: de tekst komt bij de bash-agent van openssl en is dus altijd anders.
- **Proces-checks** gelden als gelijk bij hetzelfde aantal en dezelfde PID's, met een marge voor CPU en geheugen. De **lijst met processen** mag een paar namen verschillen, omdat processen komen en gaan tussen de twee metingen.

### Nieuwe agent
- Nieuwe Go-agent 0.10.0 (Windows en Linux). Voor Windows verandert er niets in de werking.

### Goed om te weten
- Voer op een server waar de proef al loopt het installatiecommando uit de Agent Manager opnieuw uit; het blok meldt dat er een nieuwere Go-agent is.

## 1.340.0 – 2026-11-27
### Nieuw
- **Proef met de Go-agent: poorten en diensten erbij.** De Go-agent (0.9.0) meet nu ook de luisterende poorten (poort, adres, proces) en de status van de diensten waar je een check op hebt. RzSense legt ze naast die van de bash-agent: dezelfde poorten en adressen, hetzelfde proces per poort, dezelfde diensten en per dienst dezelfde status.
- Bij een verschil zie je meteen wat er verschilt, bijvoorbeeld *alleen hier: 443 \** of *dienst cloudflared: failed tegenover active*.
- Draait er op de server een oudere Go-agent dan RzSense heeft, dan staat dat in het blok, met het verzoek het installatiecommando opnieuw uit te voeren.

### Nieuwe agent
- Nieuwe Go-agent 0.9.0 (Windows en Linux). Voor Windows verandert er niets in de werking.

### Goed om te weten
- De proef werkt zichzelf niet bij. Voer op een server waar hij al loopt het installatiecommando uit de Agent Manager opnieuw uit; een server met 0.8.0 wordt tot die tijd alleen op de kernmetingen vergeleken.

## 1.339.0 – 2026-11-27
### Nieuw
- **Eén agent in Go, ook voor Linux: de eerste stap.** De code van de Windows-agent bouwt nu ook het commando **`rzsense`** voor Linux (amd64, arm64, armv7): één bestand zonder afhankelijkheden, gebouwd en ondertekend door GitHub. In deze versie is het een **proef naast de bash-agent**: de bash-agent doet het werk, de Go-agent leest alleen mee.
- **Proef per server.** In de Agent Manager van een Linux-server staat het blok **🧪 Go-agent (proef)** met het commando om de proef te starten of weg te halen. De Go-agent meet elke minuut hostnaam, opstarttijd, CPU, geheugen en schijven en stuurt dat naar RzSense. RzSense legt het naast wat de bash-agent net meldde en laat zien hoe vaak de twee gelijk zijn en waar ze verschillen.
- **Er wordt niets overgenomen.** Een proefronde wordt apart bewaard en verandert niets aan de gegevens, de sleutel of het contactmoment van de server. De Go-agent leest de instellingen en de sleutel van de bash-agent, maar schrijft er niets bij. Weghalen kan met één commando; daarna is de server zoals hij was.
- **Eén commando op de server:** `rzsense status`, `rzsense test` en `rzsense doctor`. *Doctor* loopt alles na (instellingen, adres, sleutel, DNS, verbinding, of RzSense de server herkent, de planning van de bash-agent) en zegt bij elk probleem in gewone taal hoe je het oplost.
- Het bestand wordt alleen geïnstalleerd als de **handtekening van de ontwikkelaar** klopt, en een proefronde wordt alleen aangenomen als hij versleuteld is met de eigen sleutel van de server.

### Nieuwe agent
- Nieuwe Go-agent 0.8.0 (Windows en Linux). Voor Windows verandert er niets in de werking.

### Goed om te weten
- Het bestand voor Linux bouwt GitHub ná deze update (workflow *Windows-agent bouwen*). Tot RzSense die versie binnen heeft, zegt het blok dat de Go-agent er nog niet is.

## 1.338.0 – 2026-11-26
### Nieuw
- **Dezelfde opbouw op elke pagina.** Onder de titel van elke hoofdpagina staat nu één zin over hoe het ervoor staat: op *Meldingen* hoeveel er nieuw zijn, op *IDS* en *Incidenten* hoeveel incidenten open staan, op *Kwetsbaarheden* hoeveel er kritiek zijn of misbruikt worden, op *Netwerk* hoeveel nieuwe apparaten nog niet beoordeeld zijn en op *Servers* het aantal servers. *Monitoring* had dit al. Rood of oranje betekent dat er iets te doen is.
- **Telefoon en tablet:** kleine knoppen en koppelingen (kruimelpad, *Meer info*, de regels van het Logboek, de labels in Logs) hebben een groter aanraakvlak, zonder dat de pagina anders oogt. Op *Monitoring* staat **＋ Server** rechtsonder, onder je duim.

### Nagemeten
- Op telefoonformaat (390 pixels breed) zijn 30 pagina's nagelopen: geen enkele valt buiten het scherm, en de tabellen staan als kaartjes onder elkaar. Dat was al zo; daarom is deze stap kleiner dan in het voorstel stond.

## 1.337.0 – 2026-11-26
### Nieuw
- **Schermmodus.** Op *Monitoring* staat de knop **Schermmodus**: schermvullend, zonder menu, het scherm blijft aan, en de pagina wisselt elke 30 seconden tussen Monitoring, Netwerk en IDS. Bij een nieuwe storing springt hij terug naar Monitoring. Esc zet hem uit. Met het adres `#dashboard?scherm=1` start RzSense er meteen in.
- **Schermlink.** Een aparte pagina voor een scherm aan de muur, **zonder inloggen**: de stand bovenaan, en om de beurt Monitoring (elke server als tegel), Netwerk en IDS, elke 15 seconden bijgewerkt. Instellen bij *Instellingen › Systeem › Statuspagina en schermlink*.
- De schermlink werkt zoals de Statuspagina: **standaard uit**, een eigen geheime link, **Nieuwe link** maakt de oude meteen ongeldig, en de pagina is alleen lezen. Omdat er servernamen op staan, werkt de link standaard **alleen vanaf je eigen netwerk**; van buiten of met een verkeerde sleutel krijg je een gewone 404.
- Je kiest hoe vaak het scherm wisselt (of niet) en welke schermen meedoen.

### Gewijzigd
- *Statuspagina* in de beheerportal heet nu *Statuspagina en schermlink* en staat ook in Eenvoudig.

## 1.336.0 – 2026-11-26
### Nieuw
- **Beheerportal: Eenvoudig of Uitgebreid.** Rechtsboven in *Instellingen* staat een schakelaar. **Eenvoudig** (de standaard) toont per kaart alleen de instellingen die de meeste mensen nodig hebben, en in de zijbalk 38 van de 58 onderdelen. **Uitgebreid** toont alles, zoals het was. De keuze geldt per account.
- Onderaan een kaart staat hoeveel instellingen er in Uitgebreid nog zijn, met **Toon alles**; in de zijbalk per groep **＋ … meer in Uitgebreid**.
- **Er verandert niets aan je instellingen:** een instelling die je in Eenvoudig niet ziet, houdt zijn waarde, ook als je opslaat. Zoek je een verborgen instelling, dan schakelt RzSense vanzelf naar Uitgebreid; links naar een verborgen onderdeel blijven werken.

### Gewijzigd
- Wie de beheerportal al gebruikte, ziet hem na deze update in Eenvoudig. Mis je iets, kies dan rechtsboven **Uitgebreid**; dat blijft daarna zo.

## 1.335.0 – 2026-11-26
### Nieuw
- **Vraag het RzSense.** In de zoekbalk (Ctrl+K) kun je met AI-advies aan een vraag stellen in gewone taal, zoals *waarom is de NAS traag?*. Het antwoord komt in de balk zelf, met de feiten uit je eigen gegevens waar het op gebaseerd is. Zonder AI-sleutel blijft het een gewone zoekfunctie.
- **Wat er naar een cloudmodel gaat:** servernamen, IP-adressen, domeinnamen en e-mailadressen gaan als labels (*server-1*, *ip-2*), wachtwoorden en sleutels worden weggehaald, en het antwoord krijgt de echte namen terug. Dat gebeurt bij een vraag altijd. Het model geeft alleen tekst; RzSense voert er nooit iets mee uit. Een vraag telt mee voor de daglimiet en het maandbudget.
- **Ochtendsamenvatting.** Elke ochtend (standaard 07:30) één alinea over hoe het ervoor staat: bereikbare servers, open problemen, geblokkeerde aanvallers, trends, netwerksnelheid en advies. Hij staat die dag bovenaan het dashboard en gaat als melding uit (*Systeemmeldingen › RzSense › Ochtendsamenvatting*). Tijdens stille uren wacht de melding tot die voorbij zijn. De tekst komt uit je eigen gegevens, zonder AI.
- Instellen: *Instellingen › Meldingen en rapporten › Rapporten*, kaart **☀️ Ochtendsamenvatting** (aan of uit, en het tijdstip).
- Het dashboard (L1nes) heeft bovenaan een **zoek- en vraagbalk**.
- Een hele zin in de zoekbalk, zoals *waarom is nas traag?*, vindt nu ook zonder AI de server die erin genoemd wordt.

### Opgelost
- **AI-advies: een IP-adres aan het eind van een zin werd niet gemaskeerd.** Stond er in de gegevens voor een cloudmodel bijvoorbeeld *verbinding met 198.51.100.66.*, dan hield de punt erachter het maskeren tegen en ging het adres ongemaskeerd mee. Dat is verholpen voor alle AI-functies.

## 1.334.0 – 2026-11-26
### Nieuw
- **Zelf instellen.** Wat RzSense zelf aanpast staat nu op één plek: de kaart **RzSense stelt zelf in** bovenaan *Instellingen › Monitoring › Slimme drempels en advies*. Eén hoofdschakelaar met drie soorten eronder: **Drempels** (was *Zelf omzetten*), **Melden na N** en het nieuwe **Ruis dempen**. De schakelaars slaan meteen op.
- **Ruis dempen** (standaard aan): een check die in 7 dagen 5 keer of vaker meldde en elke keer binnen 5 minuten vanzelf herstelde, meldt voortaan pas na een paar mislukte metingen. De eerste 7 dagen is het een **proefweek**: je ziet alleen voorstellen bij *Advies* op het dashboard; daarna past RzSense ze zelf toe.
- **Terugdraaien = zelf instellen.** Draai je in het Logboek een aanpassing van RzSense terug, dan stelt RzSense die check niet meer zelf in. Hij staat dan in de kaart onder **Hier stel jij zelf in**, met de knop **🧠 Weer slim**.
- **Grenzen:** hooguit één aanpassing per check per week; RzSense zet nooit een check uit en verschuift nooit een bestaand vangnet.
- In het **Logboek** staan de aanpassingen van RzSense bij de bron *RzSense* (filter *Bron*), niet meer bij de beheerder.

### Gewijzigd
- De schakelaars *Zelf omzetten* (bij Slimme drempels) en *Melden na N zelf instellen* (bij Slimme voorstellen) zijn verhuisd naar de nieuwe kaart. Wat je had ingesteld blijft zo.

## 1.333.0 – 2026-11-26
### Nieuw
- **Advies op één plek.** Het dashboard heeft een blok **Advies** (in Bloxzz een eigen kaart) dat alles bij elkaar zet wat RzSense je aanraadt, de belangrijkste bovenaan. Het bundelt zeven bronnen: wat RzSense zelf aanpaste, Aan de slag, de statuscontroles van de beheerportal, slimme voorstellen, trends, voorstellen voor de reverse proxy en *Analyse en advies*.
- Bij elk advies staan knoppen: **Bekijken** of **Instellen** (naar de plek waar je het regelt), **Toepassen** en **Negeren** voor een slim voorstel, en **Later** (7 dagen verbergen). **Alles bekijken** opent de hele lijst per bron, met onderaan **Weer tonen** voor wat je verborgen hebt.
- De pagina's waar de adviezen vandaan komen zijn niet veranderd: wat je daar afhandelt, verdwijnt ook uit het blok.

### Intern
- De statuscontroles van *Instellingen › Status en functies* staan in een eigen klasse (`SetHealth`), zodat het dashboard ze ook kan tonen.

## 1.332.2 – 2026-11-26
### Opgelost
- **Opruimen, deel 3 (je merkt er niets van):** 360 CSS-regels van onderdelen die niet meer bestaan zijn weg (ruim 30 kB, onder meer van de oude lay-outs). Gecontroleerd met 250 paren schermafbeeldingen: elke pagina twee keer met precies dezelfde inhoud, één keer met de oude en één keer met de nieuwe CSS, in beide lay-outs, licht en donker en op de telefoon. Geen pagina is veranderd.
- In 1.332.1 stond dat deze CSS al weg was. Dat klopte niet: het opruimen was door een fout in het hulpscript niet uitgevoerd. Hierboven is het echt gedaan.

## 1.332.1 – 2026-11-26
### Opgelost
- **Opruimen, deel 2 (je merkt er niets van):** het lezen en schrijven van de gegevens van een server stond in twintig bestanden steeds opnieuw uitgeschreven en zit nu op één plek. Drie identieke lijntjes (sparklines) delen één berekening, met dezelfde uitkomst als voorheen.

## 1.332.0 – 2026-11-26
### Nieuw
- **Twee lay-outs: L1nes en Bloxzz.** *L1nes* is de standaard: het rustige dashboard met de servers als rijen (heette *Default*). *Bloxzz* is de lay-out met tegels, versleepbare kaarten en het live dashboard (heette *CC*, het Command center). *Compact* en de oude *L1nes* zijn weg; had je een van die twee gekozen, dan heb je nu vanzelf L1nes. Alle thema's werken met beide lay-outs.
### Opgelost
- Opruimen: met de twee oude lay-outs is ook het klassieke dashboard en de compacte weergave uit de code (ruim 250 regels). Minder varianten betekent dat elke pagina op minder manieren hoeft te kloppen.

## 1.331.1 – 2026-11-26
### Opgelost
- **Opruimen (je merkt er niets van):** 7 functies en 7 API-acties die nergens meer gebruikt werden zijn weg, net als 533 vertalingen van teksten die niet meer bestaan. Dit is de eerste stap van het simpeler maken van RzSense.

## 1.331.0 – 2026-11-26
### Nieuw
- **Netwerk → Van buitenaf.** Wat er van je netwerk open staat op internet (goedkeuren met *Hoort zo*, wat Shodan ziet, wat weer dicht ging, *Nu bekijken*) staat nu als tabblad bij Netwerk, voor beheerders. In de portal (*Web en buitenkant → Van buitenaf*) staan alleen nog de bronnen, de doelen, hoe vaak en de melding.
### Opgelost
- In het IDS-menu *Meer* heette de link naar de beschermingen nog *Bescherming* (de oude naam van de groep); nu *Beschermingen*.
- Nieuwe agent 1.123.1: de WAF startte niet, en herkende je eigen netwerk niet (zie de changelog van de agent).

## 1.330.0 – 2026-11-26
### Nieuw
- **Nieuwe indeling, zonder dubbele onderdelen.** Alles staat nu op één logische plek. Oude adressen en links in meldingen sturen vanzelf door.
  - **Hoofdmenu:** *Alle checks* is een tabblad op **Monitoring** (was in de beheerportal). *Netwerkpaden* staat bij **Netwerk → Paden**, naast Netwerksnelheid. De aanvallen staan alleen nog bij **IDS → Aanvallen** (niet meer ook bij Incidenten). **Datalekken** staat bij **IDS**, naast Toegang (was bij Kwetsbaarheden). **Compliance** heeft een tabblad **Instellingen** met de NIS2-instellingen. In Analyse heet *Back-ups* nu **Back-ups van servers**.
  - **Beheerportal:** de groep Bescherming (17 onderdelen) is verdeeld over **IDS en EDR**, **Web en buitenkant** en **Kwetsbaarheden en updates**. Er is een nieuwe groep **Netwerk** (Netwerkscan, Internetcheck, UniFi, AdGuard Home, SNMP). *Agents en koppelingen* heet nu **Agents**. **Status en functies** staat als losse ingang bovenaan; *Achtergrondtaken* staat bij Systeem; de instellingen voor Datalekken bij Toegang tot RzSense. Het losse onderdeel *Jagen op sporen* is weg; de schakelaar staat bij IDS algemeen.

## 1.329.0 – 2026-11-26
### Nieuw
- **iw vanzelf installeren:** heeft een Linux-apparaat met de agent een wifi-kaart maar geen `iw`, dan laat RzSense de agent `iw` installeren (via apt of dnf, met voortgang en een melding achteraf, zoals iperf3 bij de doorvoertest). Daarna verschijnt de wifi van dat apparaat bij *Netwerk → Netwerksnelheid*. Dat gebeurt alleen als *commando's als root* aan staan voor dat apparaat, niet op TrueNAS of Home Assistant, en hooguit eens per 12 uur. Lukt het niet, dan staat onder de wifi waarom en hoe je het zelf installeert.
- Nieuwe agent 1.123.0 (nodig om een wifi-kaart zonder iw te melden).

## 1.328.0 – 2026-11-26
### Nieuw
- **Netwerk → Netwerksnelheid.** Eén overzicht hoe snel je netwerk en je internetlijn zijn, als keten van de bron naar het doel (in de stijl van een traceroute). Per schakel zie je de vertraging, de linksnelheid (bijvoorbeeld *1 Gbit*), wat er echt gemeten is, fouten op de poort, waar het getal vandaan komt en het verloop van 7 of 30 dagen. Eén zin noemt de **smalste schakel**; is dat je internetlijn en haal je je abonnement, dan staat erbij dat het niet aan je eigen netwerk ligt. Bovenaan vier tegels: internet download en upload (in procent van je abonnement), ping en de doorvoer in je netwerk.
- **Routes.** Standaard RzSense → Internet. Beheerders maken bij *Routes beheren* routes van RzSense of een server met de agent naar internet, een server of een adres, met een doorvoertest (iperf3) naar een server. Vanaf een agent maakt RzSense daarvoor een pad-check die alleen informeert. **▶ Nu meten** meet meteen, met een snelheidstest bij internet.
- **SNMP vult de snelheden aan:** RzSense zoekt in de MAC-tabel van je switches op welke poort de bron zit (zo komt een switch in de keten die je in een traceroute niet ziet) en leest de snelheid en fouten van die poort, de poort richting de router en de WAN-poort van de router. Een poort die op een lagere snelheid draait dan eerder, wordt oranje.
- **Wifi per access point:** laptops en pc's met de agent melden hun eigen wifi (band, kanaal, signaal, verbindingssnelheid), gegroepeerd per access point, met *zwak signaal* waar dat zo is. Met UniFi (voorbereid) alle access points, of ze bekabeld of via mesh hangen, en alle wifi-apparaten.
- **Melding (optioneel):** per route aan te zetten: één melding als een link terugvalt, het doel onbereikbaar is of de smalste schakel onder je grens zakt, en één als het weer goed is (systeemmelding *Netwerksnelheid*).
- **Dashboard:** de tegel *Netwerksnelheid* met internet ↓/↑ en de ping.
- Nieuwe agent 1.122.0 en Windows-agent 0.7.0 (nodig voor de wifi van een apparaat; de rest werkt met de huidige agents).

## 1.327.0 – 2026-11-26
### Nieuw
- **Toegang aanvragen van buiten.** Een onbekend apparaat kreeg van buiten de pagina *Geen toegang* van de reverse proxy en kwam nooit bij RzSense: er verscheen geen wachtend apparaat en geen melding, alleen de noodlink hielp. Nu staat op die pagina de knop **Toegang aanvragen**. De aanvrager vult verplicht een naam in; IP-adres, land, hostnaam, browser, besturingssysteem, taal, tijdzone en scherm gaan mee. Je krijgt een **e-mail** (zonder e-mail: **Pushover**) en ziet de aanvraag bij *Instellingen → Toegang tot RzSense → Beheer van buiten → Wachtende apparaten*. Aanvragen kan alleen uit de landen die je bij het IDS als normaal instelde, hooguit 3 keer per uur per IP. De noodlink blijft zoals hij was.
- **Toestaan voor een bestaande of een nieuwe gebruiker.** Bij *Toestaan* zie je alle gegevens van de aanvraag en kies je een bestaande gebruiker of maak je meteen een nieuwe aan, met een tijdelijk wachtwoord. Die gebruiker kiest bij de eerste keer inloggen een eigen wachtwoord. Na het toestaan gaat de pagina van de aanvrager vanzelf door naar het inlogscherm. *Weigeren* zet het apparaat definitief van de lijst.
- **Nieuwe agent 1.121.0** (nodig voor de knop op de pagina *Geen toegang*). Met een oudere agent werkt de aanvraagpagina al wel direct: `https://jouw-adres/access.php`.

## 1.326.1 – 2026-11-26
### Opgelost
- **Meldingen: het venster van een melding bleef leeg** (alleen de titel). De stijl om het losse meldingenpaneel in het midden te zetten (1.325.0) gold ook voor de melding in het detailpaneel en maakte die onzichtbaar. Nu geldt hij alleen nog voor het losse paneel.

## 1.326.0 – 2026-11-26
### Nieuw
- **Pop-ups: één scrollbalk, kop en knoppen vast.** In elk venster scrolt alleen het middenstuk, met één dunne scrollbalk in de kleuren van het thema. De titel, ✕, ← → en de knoppen onderaan blijven staan. Het venster zelf scrolt nooit meer mee (dat gaf soms twee scrollbalken naast elkaar).
- **Vensters in het midden zo breed als de pagina.** Het detailpaneel en een site bij *Reverse proxy* staan nu precies boven de inhoud van de pagina, even breed, met de zijbalk links nog zichtbaar.

## 1.325.2 – 2026-11-26
### Opgelost
- **IDS opent nu op *Aanvallen*** in plaats van *Live* (of het tabblad van de vorige keer). Een link naar een tabblad, zoals `#ids/live`, blijft werken; wie *Aanvallen* niet mag zien, krijgt *Live*.

## 1.325.1 – 2026-11-26
### Opgelost
- **Bijwerken: *Op de achtergrond* deed niets.** Het venster ging dicht, maar kwam binnen een paar seconden terug, omdat RzSense het bij elke controle weer opende. Nu blijft het dicht (ook als je het met ✕ of Esc sluit) en volgt RzSense de update stil verder. Is hij klaar, dan staat bovenaan **↻ Herladen** en krijg je een melding om de nieuwe versie te laden; mislukt hij, dan opent het venster wel met de reden. Via de knop bovenaan open je het venster weer.

## 1.325.0 – 2026-11-26
### Nieuw
- **Vensters in het midden.** Het detailpaneel (een check, server, incident of melding) en een site bij *Reverse proxy* openen nu in het midden over de pagina, met een donkere achtergrond, in plaats van als paneel rechts. De knoppen blijven onderaan zichtbaar; sluiten met Esc, ✕ of naast het venster klikken; vorige en volgende werken zoals altijd.
  - Liever rechts? *Mijn account → Weergave → Vensters → Rechts* geeft het zijpaneel van vroeger terug (ook naast de lijst op een heel breed scherm).
  - Op een telefoon of tablet blijft het zoals het was.
### Opgelost
- De **rondleiding** voor gewone gebruikers (1.323.0) kwam bij elke keer inloggen terug: de server bewaarde *rondleiding gezien* niet. Dat doet hij nu.

## 1.324.1 – 2026-11-26
### Opgelost
- Nieuwe agent 1.120.1: de WAF bleef eindeloos op *de WAF start nog (regels laden)* staan als de zelftest niet lukte. Na 10 minuten staat er nu een fout met de reden (HTTP-code of verbindingsfout, en de foutregel uit het log van CrowdSec).

## 1.324.0 – 2026-11-26
### Nieuw
- **ClamAV: mappen per app.** Op *Reverse proxy → Malware-scan* staan de mappen van je containers nu per app, met waar elke map in de app zit (*in de app: /data*). Mappen die op uploads lijken, krijgen het label *uploads?*, en die apps staan meteen open. Elke map heeft een eigen knop **＋ Toevoegen**, die hem bij de site van die app zet. Vervangt de keuzelijst *Voorstel uit je apps…*. Nieuwe agent 1.120.0 nodig voor *in de app*.

## 1.323.2 – 2026-11-26
### Opgelost
- Nieuwe agent 1.119.2: de WAF kon met podman het netwerk `rzsense` niet aanmaken (*read-only file system*), omdat de agent-service `/etc/containers` niet mocht schrijven. Dat mag nu; de agent krijgt het bij de update.

## 1.323.1 – 2026-11-26
### Opgelost
- **Ingeklapte zijbalk: het menu met subpagina's verdween** als je er met de muis naartoe ging (bijvoorbeeld bij IDS). Het blijft nu even staan, zodat je het haalt, en er komt geen los tooltipje meer overheen.
- **Ingeklapte zijbalk: rode tellers** vielen deels buiten de zijbalk (bij pagina's met subpagina's, zoals IDS). Ze staan nu op het icoon. Het statuslampje bovenaan toont ook het aantal problemen, niet alleen een stip.

## 1.323.0 – 2026-11-25
### Nieuw
- **Aan de slag: een wizard voor een nieuwe installatie.** Een beheerder krijgt bij de eerste keer inloggen (nog geen servers en nog geen meldkanaal) een wizard in zes stappen: profiel (thuis, homelab of bedrijf), eerste server (met live *"RL03 meldt zich!"*), meldingen (e-mail eerst), RzSense beveiligen (HTTPS, 2FA, back-up, bijgewerkt), aanraders voor je profiel, en klaar.
  - De wizard geeft **alleen advies**: elke knop opent de pagina waar je het zelf aanzet. Ga je naar zo'n pagina, dan staat rechtsonder **Aan de slag · Verder** om terug te gaan.
  - Terug te vinden in het accountmenu onder **🧭 Aan de slag**.
- **Checklist bovenaan *Instellingen → Status en functies*.** Het blok *Aan de slag* met wat er al klaar is en wat nog openstaat. Een vinkje komt pas als het echt werkt (zoals een verstuurde proefmail), en het blok verdwijnt vanzelf als alles klaar is.
- **Rondleiding voor gewone gebruikers.** Bij de eerste keer inloggen een korte rondleiding langs het Dashboard, Monitoring, Meldingen en het accountmenu; daarna via **💡 Rondleiding** in het accountmenu.

## 1.322.4 – 2026-11-25
### Opgelost
- **Linkjes naar een andere pagina deden niets** op een deel van de pagina's, zoals *Toegestane apparaten →* op *Reverse proxy*. Ze werkten alleen waar de pagina er zelf naar luisterde. Nu werken ze overal, en RzSense volgt ook het adres als je *Terug* gebruikt of een link met `#…` plakt.

## 1.322.3 – 2026-11-25
### Opgelost
- Nieuwe agent 1.119.1: kan de agent het netwerk `rzsense` voor de WAF niet aanmaken, dan staat nu de echte reden bij *Reverse proxy → WAF* (in plaats van alleen *network not found*), met de opdracht om het zelf te proberen.

## 1.322.2 – 2026-11-25
### Opgelost
- **Webcheck bleef op "Nog niet gecontroleerd" staan** bij sites met een naam als `frigate.*` (SWAG) als er geen domein bekend was, bijvoorbeeld omdat RzSense op een IP-adres draait. De dagelijkse check sloeg zo'n site stilletjes over.
  - RzSense neemt nu het domein over van een andere site van dezelfde proxy met een volledige naam.
  - Lukt dat ook niet, dan zegt het zijpaneel van de site waarom, en waar je het domein invult (*Instellingen → Bescherming → Reverse proxy en WAF → Domein voor namen als naam.\**).

## 1.322.1 – 2026-11-25
### Opgelost
- Het accountmenu was te smal: bij *Licht/donker* viel de laatste knop (*dagritme*, in het Engels *daily rhythm*) buiten het menu. Past een keuze niet naast zijn naam, dan staat hij nu op de regel eronder.

## 1.322.0 – 2026-11-25
### Nieuw
- **Lay-out Default (vervangt Blox).** Een rustige lay-out: weinig kleur, dunne randen, geen schaduw. Kies hem bij *Mijn account → Weergave → Lay-out* of in het accountmenu. Wie Blox had, heeft nu vanzelf Default; je instellingen blijven zoals ze waren.
  - **Dashboard:** één zin hoe het ervoor staat (*Bijna alles draait. 3 dingen vragen aandacht.*), vier cijfers in één strook (servers online, open problemen, geblokkeerd vandaag, beschikbaarheid), *Aandacht nodig* en de servers als rijen met CPU en geheugen.
  - **Monitoring:** de servers als rustige rijen in één kader, in plaats van een tegel per server.
  - **Zijbalk:** het onderdeel waar je bent krijgt een licht vlakje, zonder gekleurde streep. Inklappen tot iconen kan zoals altijd.
  - Werkt met elk thema (Standaard, @S, Liquid Glass, Neo) en met licht, donker en Schemer.
  - Het dashboard in Default wordt live bijgewerkt zonder opnieuw op te bouwen: geen flits meer bij elke ronde.

## 1.321.0 – 2026-11-24
### Nieuw
- **Shelly's bewaken: stroom en oververhitting.** Een nieuw checktype **Shelly** en het overzicht *Monitoring → Shelly's*. RzSense leest elke Shelly rechtstreeks uit (Gen 1 tot en met Gen 4, Plus, Pro, Mini, EM en 3EM; zonder cloud, Home Assistant of MQTT) en schakelt nooit iets. Zie [Servers en checks](docs/04-servers-en-checks.md#shellys).
  - **Oververhitting:** de temperatuur van de Shelly zelf is de waarde van de check (standaard warning 70 °C, critical 80 °C); meldt de Shelly zelf oververhitting, dan altijd critical.
  - **Afwijkingen van het normale verbruik:** RzSense leert per Shelly wat normaal is voor elk uur van de week en meldt onverwacht 0 W (vriezer of pomp die stil valt), aan terwijl het normaal uit is, of veel meer dan normaal.
  - Verder: een vermogensgrens, het relais dat aan moet staan, en de fouten die de Shelly zelf meldt.
  - **Overzicht:** verbruik nu en vandaag, afwijkingen, de warmste Shelly, en per Shelly de grafieken van vandaag (verbruik met de normale band, temperatuur met de grenzen).
  - **Zoeken op het netwerk:** RzSense vindt de Shelly's die de netwerkscan kent en voegt ze in één keer toe.

## 1.320.1 – 2026-11-24
### Nieuw
- **Nieuwe documentatie.** De handleiding staat nu in leesbare hoofdstukken in `docs/` (installatie, de interface, meldingen, servers en checks, Linux-agent, Windows-agent, Home Assistant, beveiliging, kwetsbaarheden en updates, netwerk, toegang en beheer), zonder versienummers en verouderde stappen. De README is kort en wijst de weg; de installatiehandleiding (`docs/01-installatie.md`) beschrijft het script, de container en handmatig installeren op Rocky/RHEL/Alma en Debian/Ubuntu. `HANDLEIDING.md` verwijst nu naar de hoofdstukken; `INSTALL-ROCKY-LINUX-10.md` is opgegaan in de installatiehandleiding.
### Opgelost
- Uitleg bij *Updatebeleid* noemde nog een snapshot vooraf; dat doet RzSense niet (meer). Een paar teksten verwezen nog naar *Meldingen → Systeeminfo*; dat is nu *Meldingen en rapporten → Systeemmeldingen*.

## 1.320.0 – 2026-11-24
### Nieuw
- **🚨 Beveiligingskanaal** (*Instellingen → Meldingen en rapporten → Beveiligingskanaal*, standaard uit). Een apart kanaal voor wat nú je aandacht nodig heeft: een isolatie die op jouw keuze wacht, ransomware of malware, een webshell of verdacht proces, een login of nieuwe beheerder van buiten, een aanval die niet tegengehouden is (en desgewenst een lek dat je echt draait). Afgehandelde aanvallen van buiten komen er nooit door.
  - **Harder binnen:** Pushover als noodmelding (herhaalt elke minuut tot je bevestigt), Web Push die blijft staan, ntfy op urgent, e-mail als vangnet, en nieuw: de **Home Assistant-app als kritieke melding**, die door Niet storen en het stille knopje heen gaat.
  - **Tot iemand bevestigt:** Web Push en Home Assistant komen elke 5 minuten terug, hooguit een uur. **Ik kijk ernaar** bovenaan de pagina IDS (of bevestigen in de Pushover-app) stopt het overal. De knop in de melding opent alleen RzSense.
  - Gaat door stille uren heen; optioneel 's nachts alleen isolatie, ransomware en malware.
  - De pagina zegt hoe vaak het kanaal de afgelopen 30 dagen afgegaan zou zijn met jouw keuze. Met een proefmelding test je alles.

## 1.319.0 – 2026-11-24
### Nieuw
- **"Agent stil" zegt waarom** (nieuwe agent 1.119.0). De bewaker op de server stuurt, zolang het rapport uitblijft, elke minuut een levensteken. Bij "agent stil" staat dan bijvoorbeeld: *de server leeft · er loopt al 12 min een ronde (meestal traag: containers 95 s, suricata 41 s) · bewaker: ronde hing, gestopt*. Zonder levensteken is de server zelf of het netwerk weg.
- De bewaker grijpt na 6 minuten in (was 15) en kijkt elke minuut (was elke 5 minuten).
- Nieuwe agent 1.119.0.
### Opgelost
- **Suricata op het proxynetwerk werd elke ronde herstart** (de regels werden steeds opnieuw opgehaald). Daardoor duurden de rondes minuten en viel de agent soms stil.
- `sudo rzmon-agent-setup` werkt nu ook op Rocky/RHEL.

## 1.318.1 – 2026-11-24
### Opgelost
- **Logs**: de regel stond in een smalle kolom van een paar woorden breed (sinds het detailpaneel, 1.304.0, rekende de tabel nog op een uitklapknop). Tijd en regel staan nu naast elkaar en de regel gebruikt de hele breedte; op de telefoon staat de tijd erboven.

## 1.318.0 – 2026-11-24
### Nieuw
- **Windows-agent: reserve-RzSense en overstappen naar een ander adres** (nieuwe Windows-agent 0.6.0 nodig), net als de Linux-agent. Zie HANDLEIDING 8.16.
  - Is RzSense via het gewone adres en het reserve-adres niet bereikbaar, dan rapporteert de Windows-agent aan de **reserve-RzSense** (alleen versleuteld met zijn eigen sleutel).
  - **Adres van RzSense** in de Agent Manager werkt nu ook voor Windows-servers: de agent test het nieuwe adres eerst en stapt alleen over als het antwoord klopt.
  - Twee vingerafdrukken per adres (het huidige en een klaargezet nieuw certificaat), zodat een nieuw certificaat van RzSense geen onderbreking geeft.
### Opgelost
- De Windows-agent werd voor de versleuteling met Linux-nummers vergeleken (0.x tegen 1.x): hij kreeg daardoor geen vernieuwde sleutel en geen vingerafdrukken per adres. Nu wel, ook voor oudere Windows-agents.

## 1.317.0 – 2026-11-24
### Nieuw
- **Uitrollen naar veel Windows-servers: uitrolcode en MSI** (nieuwe Windows-agent 0.5.0 nodig). Zie HANDLEIDING 8.16.
  - Een **uitrolcode** geldt voor veel servers: tot een datum (hooguit 90 dagen), voor hooguit zoveel servers, en desgewenst alleen vanaf je eigen netwerken. Een server die zich aanmeldt, wordt in RzSense aangemaakt met zijn computernaam (en eventueel een groep) en krijgt zijn eigen sleutel. Een bestaande servernaam wordt nooit overgenomen; intrekken kan altijd.
  - **MSI** voor groepsbeleid of een beheerprogramma (Intune, SCCM, PDQ …): `msiexec /i rzsense-agent.msi /qn URL=… ENROLL=…`. Een bestaande installatie wordt alleen bijgewerkt. Gebouwd en ondertekend door GitHub Actions.
  - In de Agent Manager → *Installeren* → *⊞ Windows Server* → **Uitrolcode en MSI**.
  - RzSense bewaart alleen een sleutel die uit de code is afgeleid, niet de code zelf. Elke aanmelding staat in het logboek en geeft een melding.

## 1.316.0 – 2026-11-24
### Nieuw
- **Windows-agent fase 4: updates en kwetsbaarheden** (nieuwe Windows-agent 0.4.0 nodig). Zie HANDLEIDING 8.16.
  - **Windows-updates installeren vanuit RzSense**: Windows-servers staan nu bij **Updates**, met de klaarstaande updates (KB-nummers) en de beveiligingsupdates. Installeren met de hand, in het onderhoudsvenster of elke dag om een tijd; alleen beveiligingsupdates (standaard) of alles. Nooit een herstart: die doe je zelf.
  - **Kwetsbaarheden op Windows**: elke ontbrekende beveiligingsupdate met de CVE's die hij oplost, met de ernst van Microsoft, CVSS, EPSS en KEV zoals bij Linux. Na installeren staan ze bij *opgelost*.

## 1.315.0 – 2026-11-24
### Nieuw
- **Windows-agent fase 3: IDS en EDR op Windows** (nieuwe Windows-agent 0.3.0 nodig). Zie HANDLEIDING 8.16.
  - **Beveiligingsgebeurtenissen** worden IDS-incidenten: nieuwe service of geplande taak, nieuwe of aangezette gebruiker, lid van een groep (een beheerdersgroep = critical), logboek gewist, malware gevonden door Microsoft Defender, Defender uitgezet, verdacht PowerShell-script, en een webserver of database die een shell start (met Sysmon of procesaudit).
  - **Microsoft Defender**: melding als de realtime-bescherming uit staat of de definities ouder zijn dan 7 dagen.
  - **Brute force op RDP en via het netwerk (SMB)**, net als op SSH, met automatisch blokkeren in de modus *blokkeren*.
  - **Blokkeren en isoleren** via de Windows Firewall, in eigen regelgroepen (*RzSense* en *RzSense-isolatie*); RzSense zelf blijft altijd bereikbaar.
  - **Webaanvallen in de IIS-logs** (aanvalspaden, scanners, veel 404 of 401/403), net als bij nginx op Linux.
  - **Windows-logbestanden op de pagina Logs**: IIS, Windows Firewall, SMTP en DNS, in de Agent Manager onder *📄 Windows-logbestanden*.
  - Op de server: `rzsense-agent.exe sysmon <Sysmon64.exe>` installeert Sysmon met een passende instelling, `rzsense-agent.exe audit` zet procesaudit en PowerShell-logging aan.

## 1.314.0 – 2026-11-24
### Nieuw
- **Windows-agent fase 2: logs, logins, certificaten en Windows Update** (Windows-agent 0.2.0 nodig; nieuwe Windows-agent 0.2.0). Zie HANDLEIDING 8.16.
  - **Windows-logboeken op de pagina Logs**: System, Application, Security, Sysmon, Defender, PowerShell en meer, te kiezen in de Agent Manager onder *⊞ Windows-logboeken*.
  - **Log-checks** op een Windows-logboek (doel bv. `System`).
  - **Logins**: gelukte console- en RDP-logins en mislukte logins (ook via het netwerk) op de pagina Meldingen, net als SSH op Linux.
  - **Certificaten** uit de certificaatopslag van Windows voor een SSL-check (`cert:LocalMachine\My\…`).
  - **Windows Update**: de Agent Manager toont hoeveel updates er klaarstaan, en welke.

## 1.313.1 – 2026-11-24
### Opgelost
- De test van de Windows-agent op een echte Windows-machine (GitHub Actions) liep vast op de regeleinden: Git zette de Go-code daar om naar Windows-regeleinden. De code houdt nu overal dezelfde regeleinden; aan RzSense en de agent zelf verandert niets.

## 1.313.0 – 2026-11-24
### Nieuw
- **Windows-agent (fase 1: monitoring).** Windows Server 2019, 2022 en 2025 (64-bit) geven nu ook hun gegevens aan RzSense, met een eigen agent (`rzsense-agent.exe`, Windows-agent 0.1.0) die als service *RzSense Agent* draait. Zie HANDLEIDING 8.16.
  - Installeren met twee regels in PowerShell (als beheerder) bij *Agent Manager → Installeren of opnieuw koppelen → ⊞ Windows Server*, met een koppelcode.
  - Hetzelfde rapport als de Linux-agent, versleuteld en ondertekend op dezelfde manier: CPU, geheugen, schijven (`C:` …), services, processen, open poorten, opstarttijd en de Windows-versie. Checks, dashboard en meldingen werken zoals bij Linux.
  - De check *Herstart* waarschuwt als Windows op een herstart wacht.
  - Bijwerken vanuit RzSense, alleen met een `.exe` met een geldige handtekening. De Windows-agent heeft een eigen versienummer; de Agent Manager vergelijkt hem daarmee.
  - Service-checks kennen nu ook namen met een `$` (bv. `MSSQL$SQLEXPRESS`).

## 1.312.2 – 2026-11-24
### Opgelost
- **php-sodium werd niet geïnstalleerd** op Rocky Linux 9 en 10, waardoor *Status → Ondertekende agent* bleef zeggen dat RzSense de handtekening niet kan controleren. Het pakket staat daar in **EPEL**, niet in de pakketbronnen van Rocky zelf. `install-rocky.sh` zet EPEL daarvoor nu aan (niet gewenst: `--no-epel`) en meldt aan het eind of sodium er is.
- Na één mislukte poging probeerde een snelle update vanuit RzSense de extra pakketten nooit meer; dat gebeurt nu weer tot ze er zijn.
- Met de hand: `sudo dnf -y install epel-release && sudo dnf -y install php-sodium && sudo systemctl restart php-fpm`.

## 1.312.1 – 2026-11-22
### Opgelost
- **Het menu onderaan op een telefoon schoof mee met de pagina** (Safari op iPhone): het bleef dan midden in beeld hangen. Het menu staat op een telefoon nu los van de bovenbalk en blijft altijd onderaan.

## 1.312.0 – 2026-11-21
### Nieuw
- **Rustige nieuwe indeling van de instellingen**, eerst bij *Meldingen en rapporten* (Kanalen, Wanneer melden, IDS-pushmeldingen, Systeemmeldingen, Rapporten). De andere onderdelen volgen. Zie HANDLEIDING (Weergave).
  - Elke kaart heeft een kop met een klein label, de titel met aan/uit, en de hoofdschakelaar rechts.
  - De uitleg staat als notitie, de velden staan naast elkaar, en *Geavanceerd* en de actieknop staan in een vaste voetregel.
  - Bij *Kanalen* staat bovenaan een overzicht van alle kanalen met aan/uit.
  - Werkt in elk thema en in licht, Schemer en donker. Wat je instelt en hoe het opslaat, blijft hetzelfde.

## 1.311.0 – 2026-11-21
### Nieuw
- **Aanvallen live.** Een band boven Dashboard, IDS en Netwerk met wat de IDS de laatste 15 minuten zag. Elke stip is een echte gebeurtenis. Zie HANDLEIDING (Weergave).
  - **Rood, van buiten:** van internet naar het IDS-schild. Geblokkeerd: hij spat uiteen op het schild. Anders loopt hij door naar de server.
  - **Rood, naar buiten:** een server die zelf een verdachte verbinding maakt.
  - **Oranje:** binnen het netwerk, van een eigen server of het LAN naar een andere server.
  - Rechts de laatste vier; klik voor de details. Volgt *Beweging* (bij Stil alleen de lijst). Verbergen met ✕, terugzetten bij *Mijn account → Weergave*.

## 1.310.0 – 2026-11-21
### Nieuw
- **Beweging in heel RzSense.** Eén schuif *Stil · Rustig · Vol* bij *Mijn account → Weergave*. Zie HANDLEIDING (Weergave).
  - Vervangt de schakelaar *Live animaties* en de schuif voor de Attack Flow. Had je *Live animaties* uit, dan staat Beweging op Stil.
  - **Statuswissel:** een server of check pulseert één keer in de kleur van zijn nieuwe status. Zolang een server critical is, gaat er een rustige ping om zijn stip. Bij herstel tekent zich een groen vinkje.
  - **Knoppen:** een zachte golf bij een klik, en een groen vinkje op de hoek als het gelukt is.
  - **Pagina's:** bij het openen tellen de getallen in de tegels op, komen de blokken kort na elkaar binnen en tekenen grafieken zich. Een nieuwe melding schuift bovenaan binnen.
- **Ingedrukt houden om te bevestigen.** Waar je eerst het vinkje *Ik weet het zeker* aanzette (isoleren, blokkeren …), houd je nu de knop even ingedrukt. Ook met spatie of Enter. Waar je wachtwoord nodig is, blijft dat zo.

### Opgelost
- De puls bij een statuswissel van een check was onzichtbaar: een andere animatie had dezelfde naam.

## 1.309.0 – 2026-11-21
### Nieuw
- **Dagritme** (vervangt *Licht + Schemer*). Bij *Licht/donker*: overdag licht, 's avonds Schemer en 's nachts donker. Zie HANDLEIDING (Weergave).
  - Standaard licht vanaf 07:00, Schemer vanaf 19:00 en donker vanaf 23:00.
  - Je stelt de tijden per apparaat in bij *Mijn account → Weergave*. Laat je *Donker vanaf* leeg, dan blijft het 's nachts Schemer.
  - Had je *Licht + Schemer* gekozen, dan staat het nu op Dagritme en wordt het vanaf 23:00 donker; maak *Donker vanaf* leeg als je dat niet wilt.

## 1.308.0 – 2026-11-21
### Nieuw
- **Kleurenschema Schemer.** *Licht/donker* heeft nu *Auto · Licht · Schemer · Donker · Licht + Schemer*. Zie HANDLEIDING (Weergave).
  - **Schemer:** licht, maar warm en gedempt: geen fel wit, minder blauw licht en zachtere statuskleuren. Fijn voor je ogen in de schemer of het donker.
  - **Licht + Schemer:** overdag licht, 's avonds vanzelf Schemer. De tijden (standaard 19:00–07:00) stel je per apparaat in bij *Mijn account → Weergave*.
  - Werkt met elk thema (Standaard, @S, Liquid Glass, Neo). Je keuze geldt voor je account, op elk apparaat.

## 1.307.0 – 2026-11-21
### Nieuw
- **Web Push ook apart bij de IDS-pushmeldingen en de rapporten.** Zie HANDLEIDING 6.1d.
  - **IDS-pushmeldingen:** kies *Via* Pushover / ntfy en/of Web Push, voor aanvallen en de dagsamenvatting.
  - **Rapporten:** per rapport een schakelaar voor Pushover / ntfy en een voor Web Push, naast e-mail.
  - Na de update verandert er niets: alles staat zoals het stond.

## 1.306.0 – 2026-11-21
### Nieuw
- **Het detailpaneel, deel 2: nu op elke pagina.** Een klik opent de details in het paneel rechts, met ← →, een kruimelpad en een link met `?open=…`. Zie HANDLEIDING 2 (Monitoring → Het detailpaneel).
  - **Containers:** status, exitcode, image, geheugen en schijf, met *Check maken* en *Naar de server*.
  - **IDS → Live:** wat de treffer betekent, wat je kunt doen, en de knoppen (incident, proces stoppen, dit is normaal).
  - **Kwetsbaarheden:** per server de lekken en *Bijwerken*, in plaats van een kaart die openklapt.
  - **Analyse:** een advies met waarom, wat te doen en de knoppen.
  - **Compliance:** een maatregel met bewijs, notitie en *Opslaan*.
  - **Updates:** een klik op een server toont de pakketten, met knoppen om te installeren.
  - **Logboek:** een regel met alle details en *Terugzetten*.
  - **Meldingen:** het eigen zijpaneel is nu het algemene paneel, met dezelfde inhoud en knoppen.

## 1.305.0 – 2026-11-21
### Nieuw
- **Agent stil: één melding, met de reden.** Zie HANDLEIDING 8.14b (Agent stil, Nachtlogboek, Bewaker).
  - Eén check van de server (bij voorkeur CPU) meldt *Agent stil*. De andere checks worden *onbekend*, zonder eigen melding. Geen muur van criticals meer.
  - De melding zegt wat RzSense weet: werden rapporten geweigerd (hoe vaak, sinds wanneer, waarom, bv. een nieuw IP-adres), of kwam er gewoon niets binnen (netwerk, reverse proxy of de agent zelf).
- **Nieuwe agent 1.118.0** met de **bewaker** (herstelt een vastgelopen of gestopte agent zelf, hooguit 3 keer per uur) en het **nachtlogboek** (na herstel: van wanneer tot wanneer geen contact, en waarom).

## 1.304.0 – 2026-11-21
### Nieuw
- **Eén manier om iets te openen: het detailpaneel.** Een klik op een item opent de details in een paneel rechts in plaats van openklappen in de lijst. Zie HANDLEIDING 2 (Monitoring → Het detailpaneel).
  - **Monitoring:** een server opent zijn knoppen en checks in het paneel, ook via *Nu aandacht nodig*. Een check daarin opent in hetzelfde paneel, met een kruimelpad terug.
  - **Ook in het paneel:** checks, Incidenten, IDS-incidenten, apparaten (Netwerk) en logregels.
  - **Logs:** een regel toont alle velden, de regels eromheen en *Alle regels van dit patroon*. Een veld links opent een klein venster met de waarden, in plaats van openklappen.
  - **Overal hetzelfde:** ← → naar het vorige of volgende item, het open item gemarkeerd, Esc sluit, en een link met `?open=…` opent het paneel meteen. Op een breed scherm staat het paneel naast de lijst.
  - **Dagen bij Meldingen en IDS:** vandaag open, de rest ingeklapt.
  - Volgt in de volgende versie: IDS Live, Kwetsbaarheden, Analyse, Compliance, Updates, Logboek en Containers.

## 1.303.0 – 2026-11-20
### Nieuw
- **📖 Hoe werken meldingen?** Een knop bij *Wanneer melden* met een overzicht. Zie HANDLEIDING 6.1d.
  - Bovenaan wat er met jouw instellingen per status waarheen gaat.
  - Daaronder wanneer elke soort melding verstuurd wordt en wat stille uren doen, hoe elk kanaal werkt, en wanneer er niets verstuurd wordt.
- **Nieuwe agent 1.117.1.**

### Opgelost
- **ClamAV bleef uit na een herstart van de server** (exit 143). De agent start hem nu weer, en ruimt een dubbele `rzsense-clamav` in de andere container-engine op. Zie HANDLEIDING 8.12h.
- Is `docker` op een server eigenlijk Podman, dan stonden de containers er twee keer (ook als `docker/…`). Dat is opgelost.

## 1.302.0 – 2026-11-20
### Nieuw
- **Web Push is een eigen kanaal.** Zie HANDLEIDING 6.1d.
  - Bij *Wanneer melden* (en bij de systeemmeldingen en de eigen meldregels van een check) staat nu een kolom **Web Push** naast **Pushover / ntfy**. Zo kies je per status wat waarheen gaat, bijvoorbeeld warning alleen via Web Push en critical via allebei.
  - **Reserve:** staat Web Push aangevinkt maar uit, is er geen apparaat, of komt het niet aan, dan gaat de melding via Pushover of ntfy (in te stellen bij Web Push, standaard aan). Onder de tabel staat een waarschuwing als Web Push aangevinkt is maar uit staat.
  - Discord, Slack en Teams volgen nu *een van de twee*.
  - Na de update verandert er niets: de kolom Web Push neemt de vinkjes van Push over.

### Gewijzigd
- De keuze *Wat gaat hierheen* bij Pushover, ntfy en Web Push (1.301.0) is weg: dat doe je nu in de tabel *Wanneer melden*. Had je daar iets ingesteld, zet het dan in de tabel. De keuze per Web Push-apparaat blijft.

## 1.301.0 – 2026-11-20
### Nieuw
- **Push: per dienst en per apparaat kiezen wat er aankomt.** Zie HANDLEIDING 6.1d.
  - Bij Pushover, ntfy en Web Push kies je *Wat gaat hierheen*: alles, alleen critical (en het herstel daarvan), of alleen als reserve als de andere pushdiensten het niet afleverden.
  - Per Web Push-apparaat kies je *alles*, *alleen critical* of *alleen IDS-aanvallen*.
  - Bijvoorbeeld alles naar Web Push en alleen critical naar Pushover. De standaard blijft *alles*: er verandert niets tot je het zelf instelt.

## 1.300.0 – 2026-11-20
### Nieuw
- **Van buitenaf: een meetpunt naar keuze** (agent 1.117.0 nodig op die server). Zie HANDLEIDING 8.12i.
  - Kies welke server met een agent van buiten meet, bijvoorbeeld een VPS of een Raspberry Pi bij familie. Die ziet wat een aanvaller ziet, en niet wat je eigen router terugkaatst.
  - De open poorten staan in de lijst met als bron *meetpunt*. Een nieuwe onverwachte poort geeft dezelfde melding als bij de andere bronnen.
- **Nieuwe agent 1.117.0** met het meetpunt.

## 1.299.1 – 2026-11-20
### Nieuw
- **Nieuwe agent 1.116.0:** een nette pagina als de reverse proxy iemand weigert (Nederlands en Engels, met de reden), in plaats van de kale 403 van nginx. Zie HANDLEIDING 8.12h.
- **RzSense Relay ook voor arm64** (bv. een Raspberry Pi 4 of 5): de container-image wordt nu voor amd64 en arm64 gebouwd.

## 1.299.0 – 2026-11-20
### Nieuw
- **Webcheck per site (A tot F)** op de pagina Reverse proxy. Zie HANDLEIDING 8.12h.
  - RzSense vraagt elke site één keer per dag zelf op: https en het certificaat, doorsturen van http, HSTS, Content-Security-Policy, frames, nosniff, Referrer-Policy, Permissions-Policy, en of de site zijn softwareversie verraadt.
  - Het cijfer staat in de sitelijst. In het zijpaneel zie je wat goed is en wat beter kan, met *Opnieuw controleren*.
  - Er gaat niets naar een externe dienst. Bij namen als `app.*` (SWAG) vul je het domein in bij Instellingen → Reverse proxy.

## 1.298.0 – 2026-11-20
### Nieuw
- **Meer uit een breed scherm** (paginabreedte *Breed* of *Volledig*). Zie HANDLEIDING, Monitoring → Paginabreedte.
  - **Instellingen:** twee kaarten naast elkaar als er plaats is (bv. de kanalen). Invoervelden worden niet eindeloos breed.
  - **Incidenten:** vanaf 1920 pixels breed staan de lijst en de details naast elkaar. Een incident opent als paneel rechts, de lijst blijft bruikbaar, en je klikt zo door naar het volgende incident.

## 1.297.0 – 2026-11-20
### Nieuw
- **Logs: Patronen en Statistiek.** Onder de tijdlijn staan nu drie tabbladen. Zie HANDLEIDING 8.8b.
  - **Patronen:** regels die alleen in getallen, adressen of namen verschillen, staan samen. Sorteer op *Zeldzaamst* om te zien wat bijna nooit gebeurt. Met één klik zie je de regels van een patroon (`patroon=…`), of maak je er een melding van.
  - **Statistiek:** het aantal regels per waarde van een veld (server, programma, ip, status …), met percentages. Klik op een waarde om erop te zoeken.
- **OR in de zoekopdracht:** `sshd OR sudo` vindt regels die op één van de delen passen.

### Opgelost
- In Logs heette het aantal logregels in het Engels "Rules"; dat is nu "Log lines".

## 1.296.0 – 2026-11-20
### Nieuw
- **Reverse proxy in een nieuwe, rustiger opbouw.** Zie HANDLEIDING 8.12h.
  - Tabbladen: *Overzicht*, *Sites*, *WAF*, *Paden dicht*, *Malware-scan* en *Netwerk-IDS*, in plaats van alles onder elkaar.
  - **Overzicht:** de score van de proxy, hoeveel sites afgeschermd zijn, en welke sites aandacht vragen, met *Advies toepassen* en *Bekijken*.
  - **Sites:** een rustige lijst met zoeken en filters (aandacht, afgeschermd, open, uit).
  - **Zijpaneel per site:** de score met wat hem omlaag haalt, het AI-voorstel, wie erbij mag (met uitleg per keuze), toegestane apparaten, verkeer, WAF en aan/uit. Een wijziging wordt meteen bewaard.

## 1.295.0 – 2026-11-20
### Nieuw
- **Updates zijn geen aanval meer.** Nieuwe agent 1.115.0 (aangeraden, niet verplicht). Een dnf-update leek op *Programma binnengehaald en daarna contact naar buiten*: dracut kopieert bij een nieuwe kernel programma's naar `/var/tmp/dracut.…`, en dnf maakt nieuwe verbindingen naar de mirrors. Daardoor isoleerde RzSense de server. Zie HANDLEIDING 8.12 (Afwijkingen en ketens).
  - De tijdelijke mappen van dracut, rpm, dnf en apt tellen nooit als nieuw bestand.
  - De programma's en verbindingen van het pakketbeheer, en wat het start, tellen tijdens een update en een kwartier erna niet als afwijking (instelbaar).
  - Vanaf agent 1.115.0 telt ook "dnf draait nu" als update, dus ook het downloaden.
- **Isoleren bij een keten: eerst vragen** (de nieuwe standaard), meteen, of alleen melden.
  - Bij *eerst vragen* krijg je een melding, en staat bovenaan RzSense een balk met **Nu isoleren**, **Hoort zo** en een afteller. Zonder keuze binnen 10 minuten (instelbaar) isoleert RzSense alsnog, of meldt het alleen.
  - Tijdens **onderhoud** van een server isoleert RzSense nooit automatisch; tijdens een update vraagt het altijd eerst.
  - Een reverse shell, cryptominer of ransomware isoleert nog steeds meteen.

## 1.294.0 – 2026-11-20
### Nieuw
- **Paginabreedte** (*Mijn account → Weergave*): *Begrensd* (zoals altijd, de standaard), *Breed* (tot 1920 pixels) of *Volledig* (de hele breedte). Zie HANDLEIDING, Monitoring (HTML5) → Paginabreedte.
  - Op een breed scherm komen er meer serverkaarten per rij en staan kaarten naast elkaar; tekst en formulieren houden een leesbare breedte.
  - De keuze geldt per apparaat (deze browser). Je account onthoudt de laatste keuze als begin voor een nieuw apparaat.
### Opgelost
- **Dashboard (Klassiek): de onderste kaarten stonden scheef.** *Resourcegebruik*, *Recente incidenten*, *Netwerk* en *Aanvallen* stonden niet netjes naast elkaar: een smalle kaart links met veel lege ruimte ernaast. Een opmaakregel van de lay-out *L1nes* (Monitoring) gold per ongeluk ook voor deze rijen.
- De grafiek *Resourcegebruik* wordt op een breed scherm niet meer eindeloos hoog.

## 1.293.0 – 2026-11-20
### Nieuw
- **Logs zoeken in een nieuwe opbouw**, in het thema van RzSense. Zie HANDLEIDING 8.8b.
  - Bovenaan de zoekbalk met de periode, daaronder het aantal regels en de niveaus, dan de tijdlijn over de hele breedte. Links de velden, rechts de regels.
  - **Velden:** RzSense haalt ze uit de regels tijdens het zoeken: programma en pid (syslog), IP-adres, gebruiker, methode, pad en status (HTTP), en elk paar `sleutel=waarde`. Per veld zie je hoeveel verschillende waarden het heeft, en met een klik de top 5. Klik op een waarde om erop te zoeken, of op − om hem uit te sluiten.
  - **Zoeken op een veld:** `programma=sshd`, `-gebruiker=root`, `ip=203.0.113.*`. Werkt ook in vaste zoekacties.
  - **Regels met hun velden eronder**, aanklikbaar. Met › klap je een regel open: alle velden in een tabel en de context.
  - **Tijdlijn:** sleep over de balken om een stuk te kiezen. De tijdlijn blijft de hele periode tonen; met *Inzoomen op selectie* wordt de selectie de periode, met *Uitzoomen* een twee keer zo lange periode.
  - **Pagina's** (25 tot 250 per pagina, tot 5000 treffers) in plaats van *Meer laden*.

## 1.292.0 – 2026-11-20
### Nieuw
- **RzSense haalt op bij de relay (bijvoorbeeld een DMZ).** Nieuwe agent 1.114.0; die versie is ook nodig op de agents achter zo'n relay. Zie HANDLEIDING 8.15.
  - In de DMZ praten de agents alleen met de relay, en de relay belt nooit zelf naar RzSense. RzSense haalt elke 15 seconden (instelbaar: 5 tot 300) op wat de agents afleverden, verwerkt het zoals altijd, en legt de antwoorden terug: instellingen, opdrachten en sleutels.
  - Instellingen en meldingen blijven in RzSense; alleen komen antwoorden één ronde later aan. Een opdracht zoals isoleren duurt zo hooguit één ophaalronde plus één tik van de agent.
  - **Instellen:** *Netwerken en relays → ＋ Relay toevoegen → RzSense haalt op*, met het ophaaladres (standaard poort 8445). Achteraf aan te passen met *⇣ Ophalen*.
  - **Installeren zonder verbinding:** de relay kan RzSense niet bereiken.
    - Losse agent: download de **bundel** (agent, doorstuurprogramma, startscript, installatiescript, met handtekeningen), kopieer hem naar de relay en installeer met `--src . --pull-key … --pair …`. Bijwerken gaat met een nieuwe bundel en `--update`.
    - Container: neem de image mee (`podman save` / `podman load`) en zet `RELAY_PULL_KEY` en `PAIR_CODE` in de instellingen.
  - **Veilig:**
    - Elk verzoek van RzSense aan de relay en elk antwoord is ondertekend met een eigen sleutel per relay, met tijd en nonce; het antwoord hoort bij het verzoek.
    - Het certificaat van de relay wordt vastgezet. Een vernieuwd certificaat neemt RzSense alleen over met een geldige handtekening.
    - De rapporten blijven versleuteld van agent tot RzSense: de relay kan ze niet lezen.
    - Zonder de sleutel geeft het ophaalpunt niets.
  - **Wachtrij op de relay:** hooguit 24 uur en 200 MB (`RELAY_Q_HOURS`, `RELAY_Q_MB`).
    - Haalde RzSense een tijd niet op, dan verwerkt RzSense van elke agent het nieuwste rapport volledig. Van de oudere rapporten neemt RzSense alleen de metingen (CPU, RAM, disks) over, op hun eigen tijd.
    - Werkt het ophalen niet, dan meldt RzSense de relay als *agent stil*, en worden de meldingen van de agents erachter onderdrukt, net als bij een relay die wegvalt.
  - De relay levert de agent, het installatiescript en hun handtekeningen zelf uit aan de agents in zijn netwerk. Agents installeren en bijwerken via de relay werkt dus ook.

## 1.291.0 – 2026-11-20
### Nieuw
- **Nieuwe agent 1.113.0: geen nachtelijke "agent stil" meer door podman of docker.** Antwoordt podman/docker niet (bv. 's nachts tijdens een image-update), dan slaat de agent de containeronderdelen die ronde over en blijft hij rapporteren. Een ronde die toch blijft hangen, stopt na 10 minuten. Zie HANDLEIDING 4.6.
- **Waarom was de agent stil?** Agent Manager → een agent → *🌙 Stiltes (7 dagen)*: elke stilte met de reden, uit het eerste rapport erna. Bijvoorbeeld welke ronde lang duurde en welk onderdeel het langst, podman/docker die niet antwoordde, of metingen die nagestuurd werden omdat RzSense onbereikbaar was. Ook staat er wanneer podman/docker niet antwoordde.
- **Mijn account → Van buiten: je sleutel voor de reverse proxy.** Staat RzSense achter een proxy die alleen thuis en toegestane apparaten doorlaat, dan zie je nu:
  - of deze browser zijn sleutel heeft (of een tijdelijke van de noodlink), met de knop **🔑 Sleutel opnieuw zetten** als hij weg is;
  - per proxy of die de laatste sleutels al heeft, of dat zijn agent niet rapporteert (dan komen nieuwe sleutels pas later aan).
- **iPhone en iPad:** uitleg dat Safari en de app op je beginscherm twee aparte apparaten zijn, elk met een eigen sleutel. Zet ze allebei thuis op de lijst. Dat is de meest voorkomende reden voor een 403 onderweg.

## 1.290.1 – 2026-11-19
### Opgelost
- **De onderdelen van Analyse in de zijbalk (Trends, Aanvallen, Blootstelling …) deden niets.**
  - Laadde de pagina langer dan 4 seconden, wat bij veel gegevens gebeurt, dan gaf de zijbalk het op.
  - Lukte het laden van de adviezen niet, dan stonden er geen tabbladen, en werkte ook geen enkele knop.
  - Nu kiest de zijbalk de analyse zelf, ook als de pagina nog laadt. Bij een fout blijven de tabbladen staan, met de fout erboven.

## 1.290.0 – 2026-11-19
### Nieuw
- **Van buitenaf (aanvalsoppervlak):** wat staat er van je netwerk open op internet? *Instellingen → Bescherming → Van buitenaf*. Zie HANDLEIDING 8.12i.
  - **Doelen:** automatisch je publieke IP en de domeinen van je reverse proxy (aan of uit), plus wat je zelf toevoegt. Alleen openbare adressen.
  - **Bronnen**, elk aan of uit: **Shodan InternetDB** (gratis; alleen je publieke IP-adressen gaan daarheen) en **vanuit RzSense zelf** (de 89 bekendste poorten of je eigen lijst).
  - **Overzicht:** open poorten met dienst, bron en sinds wanneer; risicovolle diensten in rood; wat Shodan aan software en kwetsbaarheden ziet. Met **✔ Hoort zo** keur je goed wat zo hoort.
  - **Meldingen:** de eerste scan is de beginstand. Daarna krijg je een melding bij elke nieuwe, onverwachte poort; een risicovolle dienst (SSH, RDP, databases, Home Assistant, Proxmox …) is critical. Ook nieuwe kwetsbaarheden die Shodan ziet, worden gemeld.
  - **Hoe vaak** is instelbaar, van elk uur tot elke week (standaard elke 24 uur), en met *Nu bekijken* doe je het meteen.
  - Een meetpunt buiten je netwerk (agent op een VPS of andere locatie) volgt in een volgende versie.

## 1.289.0 – 2026-11-18
### Nieuw
- **Checks via de relay** (agent 1.112.0 nodig op de relay). Zet bij een netwerk *📡 Checks via de relay* aan: de relay voert dan zelf de ping-, TCP- en HTTP-checks uit van de servers in dat netwerk, ook van apparaten zonder agent (printer, NAS, switch). Zie HANDLEIDING 8.15.
  - RzSense gebruikt de uitkomst van de relay, met dezelfde drempels en teksten als anders, plus *via relay …*.
  - De relay doet ze elke ronde, naast elkaar, elk met een eigen tijdslimiet, hooguit 64 per relay. Een oude uitkomst (relay stil) telt als *onbekend*.
  - Veilig: alleen adressen en URL's zonder opties, spaties of tabs, nooit via een shell. RzSense neemt alleen uitkomsten aan van checks die die relay echt moest doen.
- Nieuwe agent 1.112.0.

## 1.288.2 – 2026-11-18
### Opgelost
- **Foutmelding in de browser op het tabblad Kwetsbaarheden.** Kwam er een live update binnen terwijl je op dat tabblad stond, dan laadde RzSense de kwetsbaarheden opnieuw, ook als de kwetsbaarhedenscan uit stond (het tabblad is er dan alleen voor *Verouderd* of *Datalekken*). Dat gaf een fout in de pagina. Dat was de wisselvallige fout in de automatische browsertest.
- De automatische browsertest draait nu met de cron erbij, zoals in een echte installatie. Zo komen fouten bij live updates eerder boven.

## 1.288.1 – 2026-11-18
### Opgelost
- De automatische browsertest laat bij een fout in de pagina nu ook zien waar die zit (de eerste regels van de stacktrace). Voor jou verandert er niets.

## 1.288.0 – 2026-11-18
### Nieuw
- **Geschiedenis van een overname terug naar de hoofdserver** (stap 3 van 3). Zie HANDLEIDING hoofdstuk 13, *Overnemen en teruggeven*.
  - Na het teruggeven pakt de reserve de metingen, statuswisselingen, meldingen en de EDR- en SSH-gebeurtenissen van die periode in. De 10 minuten ervoor gaan mee, met de metingen die agents vasthielden. Het gaat in gecomprimeerde delen van hooguit 32 MB onverpakt, ruim onder de 50 MB.
  - Hij stuurt één deel per minuut, versleuteld en ondertekend. Mislukt er een, dan probeert hij het de minuut erna opnieuw; mist de hoofdserver een deel, dan stuurt hij alleen dat opnieuw.
  - De hoofdserver leest rustig in: hooguit 30 seconden per minuut, in porties van 500 rijen, zonder dubbele rijen. Daarna rekent hij de uren opnieuw uit voor de grafieken en meldt hij *✅ Geschiedenis van de reserve is terug*.
  - Is alles terug, dan zet de reserve weer volledige kopieën terug. De voortgang staat op beide pagina's.

## 1.287.0 – 2026-11-18
### Nieuw
- **Reserve-RzSense neemt het werk over** (stap 2 van 3; agent 1.111.0 nodig). Zie HANDLEIDING hoofdstuk 13, *Overnemen en teruggeven*.
  - De hoofdserver geeft zijn agents het adres van de reserve mee, versleuteld. Op de pagina kies je zelf een adres (bv. via SWAG) en zie je hoeveel agents het al kennen.
  - Een agent die de hoofdserver en zijn gewone reserve-adres niet bereikt, probeert de reserve.
  - De reserve **neemt over** als de hoofdserver voor hem zelf al 5 minuten weg is én er een echt, versleuteld rapport van een bekende agent binnenkomt. Ziet hij de hoofdserver nog, dan zegt hij "later" en houdt de agent zijn metingen vast. Zo werken er nooit twee tegelijk.
  - **Meldingen** via je eigen kanalen: *🛟 Reserve-RzSense heeft het werk overgenomen* en *✅ Hoofdserver is terug*.
  - **Teruggeven** gaat vanzelf: bereikt de reserve de hoofdserver twee minuten achter elkaar, dan gaat hij terug naar stand-by en gaan de agents terug.
  - Een actieve reserve verandert niets aan de agents: geen nieuwe sleutels, adressen, vingerafdrukken of updates.
  - De periode van een overname staat op beide pagina's. Tot de geschiedenis daarvan terug is bij de hoofdserver (volgende versie), zet de reserve geen volledige kopie terug.
- Nieuwe agent 1.111.0 (kent het adres van de reserve).

## 1.286.1 – 2026-11-18
### Opgelost
- De automatische tests van de reserve-RzSense gebruiken nu een eigen tijdelijke map, zoals de andere back-uptests. In GitHub Actions was de standaardmap niet schrijfbaar. Voor jou verandert er niets.

## 1.286.0 – 2026-11-18
### Nieuw
- **Reserve-RzSense** (stap 1 van 3): een tweede RzSense, bijvoorbeeld een container op een andere machine, houdt een kopie bij van je hoofdserver. *Instellingen → Systeem → Reserve-RzSense*; zie HANDLEIDING hoofdstuk 13.
  - **Koppelen** met een koppelcode van de hoofdserver: 20 tekens, 1 uur geldig, werkt één keer, met je wachtwoord.
  - De **reserve haalt** elke minuut de status op (meteen de controle of de hoofdserver bereikbaar is), elke 15 minuten een kleine kopie (servers, checks, agentsleutels, instellingen, gebruikers) en elke nacht een volledige met de geschiedenis. Rustig, in stukken van 16 MB, gecontroleerd met SHA-256.
  - De reserve houdt zijn **eigen** sessies, passkeys, onthouden apparaten en de instellingen voor zijn eigen adres, proxy, https, toegang, back-ups en updates.
  - Een reserve in stand-by **doet verder niets** (geen checks, meldingen of rapporten) en laat bovenaan zien dat hij de reserve is. Een oudere reserve zet geen kopie van een nieuwere hoofdserver terug.
  - **Veilig:** elk verzoek ondertekend en elk antwoord versleuteld met een gedeelde sleutel (bovenop https), elk verzoek maar één keer geldig. Een verkeerde sleutel krijgt een gewone 404. De sleutel staat niet in de export van instellingen en niet in het wijzigingslogboek.
  - De bescherming van de reverse proxy (*alleen vanaf mijn netwerk*) laat de reserve door.
  - Automatisch overnemen (met een melding) en de geschiedenis terugsturen komen in de volgende versies.

## 1.285.1 – 2026-11-18
### Opgelost
- De automatische codecontrole (PHPStan) staat nu op **niveau 6**. Op dat niveau moet de code ook beschrijven wat er in een lijst zit (bijvoorbeeld "een lijst met getallen"). De 1792 bestaande plekken staan in de baseline en werken we in stukjes weg; nieuwe code moet het meteen goed doen. Voor jou verandert er niets.

## 1.285.0 – 2026-11-18
### Nieuw
- **Web Push**: meldingen rechtstreeks op je telefoon, tablet of computer, zonder Pushover of ntfy. Zie HANDLEIDING 6.1d.
  - **Aanmelden** doet elke gebruiker zelf: *👤 Mijn account → Meldingen op dit apparaat*. Op een iPhone of iPad (iOS 16.4+) zet je RzSense eerst op het beginscherm en meld je je daar aan.
  - Hoort bij het kanaal **📲 Push** (naast Pushover en ntfy), dus meldregels, stille uren en prioriteit gelden ook hier. Bij een storing staat er een knop **✔ Bevestigen** onder de melding; *stil* geeft een melding zonder geluid, *emergency* een melding die blijft staan.
  - Beheerders zien alle apparaten bij *Instellingen → Kanalen → Web Push*, met test, verwijderen en een hoofdschakelaar. *Meldketen testen* test Web Push (en Discord/Slack/Teams) nu ook.
  - **Veilig:** versleuteld van RzSense tot je apparaat (RFC 8291) en ondertekend met een eigen sleutel (VAPID). RzSense stuurt alleen naar de pushdiensten van Google, Apple, Mozilla en Microsoft, met een gecontroleerd certificaat. Er gaat geen e-mailadres of domein van jou mee. De geheime sleutel en de adressen van de apparaten gaan nooit naar de browser.
  - Een afgemeld of verlopen apparaat haalt RzSense vanzelf van de lijst.
  - **Nodig:** RzSense via https met een echt certificaat (bijvoorbeeld via SWAG).

## 1.284.3 – 2026-11-18
### Opgelost
- De automatische codecontrole (PHPStan) staat nu op **niveau 5**, zonder uitzonderingen. De 8 meldingen op dat niveau zijn opgelost: overbodige `array_values()` en filters die geen echte ja/nee teruggaven. Voor jou verandert er niets.

## 1.284.2 – 2026-11-18
### Opgelost
- **Code opgeschoond** met de automatische controle (PHPStan, niveau 4). De 38 oude meldingen zijn weg en de lijst met uitzonderingen (baseline) is leeg, dus elke nieuwe melding maakt de controle voortaan rood. Het ging om overbodige controles en standaardwaarden voor velden die er altijd zijn. Op een paar plekken is code zonder verwijzingen (`&`) herschreven: de landenlijst (DB-IP), de MITRE-dekking, voorstellen voor uitzonderingen en de AdGuard-domeinen per client. Voor jou verandert er niets.

## 1.284.1 – 2026-11-18
### Opgelost
- De automatische codecontrole (PHPStan) keurde 1.284.0 af door een ontbrekende beschrijving in de code. Voor jou verandert er niets.

## 1.284.0 – 2026-11-18
### Nieuw
- **Discord, Slack en Microsoft Teams** als meldkanaal (*Instellingen → Meldingen en rapporten → Kanalen*). Zie HANDLEIDING 6.1c.
  - Elk bericht heeft een kleur per status, de server, de tijd en een knop: *Bevestigen* bij een storing, anders *Open RzSense*. Discord krijgt een embed, Slack blocks en Teams een Adaptive Card (Workflows-webhook).
  - Een chatkanaal volgt de keuze voor push in de meldregels, dus stille uren, melden na N keer, bundelen en escaleren gelden ook hier. Per kanaal kies je daarbovenop: *warning en critical* of *alleen critical*, en of herstel, info/systeemmeldingen en IDS-meldingen mee moeten.
  - Met **💬 Testbericht** per kanaal, ook voordat je opslaat.
  - Bij elke melding zie je een 💬 als hij naar een chatkanaal ging, of rood als dat mislukte.
  - **Veilig:** de webhook-URL is geheim en gaat nooit naar de browser. RzSense stuurt alleen naar de adressen van de dienst zelf (https, gecontroleerd certificaat, geen doorverwijzingen). In Discord werken `@everyone` en `@rollen` uit een melding nooit.

## 1.283.0 – 2026-11-18
### Nieuw
- **RzSense Relay als losse agent** (`rzmon-agent-relay`): naast de container nu ook rechtstreeks op een Linux-server met systemd en Python 3.7+ (Rocky, Alma, Debian, Ubuntu, Proxmox). Zie [relay/README.md](relay/README.md).
  - **Installeren** met één commando uit RzSense (nieuw tabblad *🐧 Losse agent* bij *📦 Installeren*). Het installatiescript is ondertekend en wordt eerst gecontroleerd (SHA-256).
  - **Veilig:** de dienst draait als gebruiker `rzrelay` (niet root), afgeschermd door systemd, met alleen `CAP_NET_RAW`. Hij staat los van een gewone agent op dezelfde server, met eigen sleutel en eigen mappen. De firewall (firewalld/ufw) gaat alleen open voor zijn poort.
  - **Bij de server getoond:** draait er ook een gewone agent op die machine, dan staat de relay in de Agent Manager van die server (nieuwe kaart *🛰️ Relay op deze server*, ook om hem daar te installeren), niet als eigen regel in de lijsten.
  - **Bijwerken** met de knop of automatisch, net als je gewone agents. De relay zet alleen een verzoek neer; een kleine root-dienst installeert, en alleen met een geldige handtekening van de ontwikkelaar.
  - Beheer op de server: `sudo rzmon-agent-relay-setup --status | --update | --uninstall`.
- Netwerken en relays: bij elke relay staat of het een **📦 container** of een **🐧 losse agent** is (en op welke server), met **⬆ Bijwerken** als er een nieuwe versie is.
- Nieuwe agent 1.110.0 (nodig voor de losse relay-agent; de container krijgt hem met een nieuwe image).

### Opgelost
- **Een relay gaf geen melding als hij wegviel.** *Agent stil* komt van de checks van een server, en een relay had er geen. Elke relay krijgt nu vanzelf een check *Relay*, ook de relays van 1.282.

## 1.282.1 – 2026-11-18
### Opgelost
- De image van de **RzSense Relay** bouwde niet: de pakketbron werd vóór het installeren van de certificaten op https gezet. Apt controleert de pakketten zelf met handtekeningen. De relay-image (`ghcr.io/rembrand20/rzsense-relay:1.109.0` en `latest`) komt nu wel online.

## 1.282.0 – 2026-11-18
### Nieuw
- **Netwerken en relays** (Beheer → Agents en koppelingen → Netwerken en relays): servers in een netwerk **zonder verbinding met RzSense** rapporteren via een **relay**: agent op server → relay → RzSense, en het antwoord dezelfde weg terug. Zie [relay/README.md](relay/README.md) en hoofdstuk 8.15 van de handleiding.
  - **RzSense Relay** is een container (`ghcr.io/rembrand20/rzsense-relay`) met de agent erin en een klein https-programma op poort 8444. Installeren met Podman (quadlet), Docker of compose; het commando met de koppelcode staat in RzSense. De relay bereikt RzSense via internet (SWAG), een VPN of een eigen route.
  - **Veilig**: de rapporten blijven versleuteld van de agent tot RzSense, en de relay kan ze niet lezen. Hij stuurt alleen agentverkeer door, en alleen uit de netwerken die via hem gaan. Het echte IP-adres van de agent geeft hij ondertekend door, dus het IP-slot blijft werken. De agents zetten het certificaat van de relay vast.
  - **Netwerken**: adresreeksen met een relay en een reserve-relay. Servers vallen er vanzelf in op hun IP-adres, of je zet ze er zelf in. **Adressen toepassen** laat de agents overstappen; elke agent test de relay eerst, en zijn rechtstreekse adres wordt het reserve-adres.
  - **Nieuwe servers** koppel je meteen via de relay: Agent Manager → Installeren → *Verbinden via*.
  - **Valt een relay weg**, dan krijg je één melding bij de relay ("meldingen van N agents erachter worden onderdrukt"), niet een melding per agent.
- Nieuwe agent 1.109.0 (alleen nodig in de relay-container; andere agents vanaf 1.53.0 werken al via een relay).
- Elke nieuwe agent bouwt ook een nieuwe relay-image, en die wordt getest: agent → relay → RzSense, in containers.

## 1.281.3 – 2026-11-17
### Opgelost
- **Updates: "wacht op het eerste rapport" en automatisch bijwerken deed niets.** De agent stuurt eens per uur (Home Assistant: elk kwartier) mee welke updates er klaarstaan, maar dat rapport werd bij het volgende gewone agentrapport, een minuut later, weer opgeruimd. Daardoor zag RzSense nooit updates en sloeg het automatisch bijwerken elke keer over. Het rapport blijft nu staan; binnen een uur na het bijwerken van RzSense staat de kolom *Klaar* goed.
- **Updates: "Laatst" klopte niet.** De tijd werd ook gezet als er niets gebeurde omdat het rapport ontbrak. Zonder rapport telt het niet meer als gedaan, en probeert RzSense het later in het tijdvak opnieuw.
- Zelf herstellen: het geheugen van al verwerkte herstelacties werd ook te vroeg opgeruimd.

## 1.281.2 – 2026-11-17
### Opgelost
- Het bouwen van de container-image van 1.281.1 stopte bij de nieuwe controle van PHP-FPM (gebruiker van de pool ontbrak). Gebruik `1.281.2` of nieuwer (`latest`).

## 1.281.1 – 2026-11-17
### Opgelost
- **Container startte niet:** PHP-FPM weigerde te starten door een standaardinstelling uit de PHP-image. Die wordt nu weggehaald en de instelling wordt al bij het bouwen gecontroleerd. Gebruik `1.281.2` of nieuwer (`latest`).

## 1.281.0 – 2026-11-17
### Nieuw
- **RzSense als container** (Podman of Docker), **naast** de gewone serverinstallatie, die blijft bestaan. Zie [container/README.md](container/README.md).
  - Twee containers: **RzSense** (`ghcr.io/rembrand20/rzsense`) en een eigen **MariaDB 11.4**, die je los bijwerkt. Voor Rocky Linux staan er quadlets klaar (starten mee met systemd), en er is ook een `compose.yaml`.
  - Host-netwerk: ping, SNMP, mtr, ARP-ontdekking en LLDP werken zoals altijd. Web op poort **8080** voor je reverse proxy (SWAG), de **nooddeur** op **8443** met een eigen certificaat dat vanzelf wordt vernieuwd.
  - Veilig opgezet: geen root, alleen-lezen bestandssysteem behalve het datavolume en `/tmp`, alleen `NET_RAW` voor ping.
  - Bij de eerste start maakt RzSense zelf `config.php`, de database en de eerste beheerder. Bij een nieuwe versie maakt hij eerst een snelle back-up en werkt dan de database bij.
  - **Bijwerken:** RzSense meldt in de app dat er een nieuwe versie is en toont bij *Bijwerken* de `podman pull`-commando's. Er wordt nooit vanzelf bijgewerkt.
  - Elke nieuwe versie wordt automatisch als image gebouwd en getest (amd64; arm64 volgt later).
- Nieuwe pagina `healthz.php` voor de gezondheidscontrole van de container (alleen "ok" of "fout").

## 1.280.1 – 2026-11-17
### Opgelost
- Twee kleine meldingen van de automatische codecontrole (PHPStan) bij de back-upmap uit 1.280.0; voor jou verandert er niets.

## 1.280.0 – 2026-11-17
### Nieuw
- **Back-upmap zelf kiezen** (Instellingen → Systeem → Back-up → 📁 Back-upmap → Wijzigen), bijvoorbeeld een map op je NAS via NFS.
  - *Testen* laat zien op welke schijf de map ligt, hoeveel er vrij is en of RzSense er kan schrijven; systeemmappen en de webmap worden geweigerd.
  - De hulpdienst maakt de map aan, zet de rechten en SELinux goed (bij NFS: `httpd_use_nfs`), zet hem in `config.php` en verhuist de bestaande back-ups mee.
  - **Netwerkschijf weg?** Dan maakt RzSense geen back-up en meldt hij het, in plaats van ongemerkt naar de systeemschijf te schrijven.
- **Ruimte maken vóór een back-up:** bij te weinig ruimte gaan eerst de oudste automatische, update- en herstelback-ups weg (de nieuwste van elke soort blijft). Lukt het dan nog niet, dan een duidelijke melding met hoeveel er vrij en nodig is.

### Opgelost
- **Back-ups werden niet meer opgeruimd.** Een volledige back-up voor een update werd als *handmatig* opgeslagen en dus nooit opgeruimd; nu heet hij *voor update* (de laatste 5 blijven). En opruimen gebeurde alleen ná een gelukte back-up, dus een volle schijf bleef vol. Nu wordt er ook vóór elke back-up en dagelijks opgeruimd. Oude *handmatige* back-ups van eerdere updates verwijder je één keer zelf.
- Grootte van back-ups en vrije ruimte in GB als het meer dan 1 GB is.

## 1.279.0 – 2026-11-17
### Nieuw
- **Toegestane apparaten: zien hoe er is ingelogd.** De tabel heeft een kolom *Inloggen*: 🗝️ Passkey, 🔐 2FA of 🔑 alleen wachtwoord (oranje), met wanneer. Het telt de laatste echte login op dat apparaat; automatisch binnenkomen met *Onthoud mij* telt niet mee. Apparaten die nog niet zijn ingelogd sinds deze versie tonen *–*.

## 1.278.1 – 2026-11-17
### Nieuw
- **Een geïsoleerde server wordt altijd gemeld, via alle kanalen.** Pushover (met hoge prioriteit), e-mail, de Home Assistant-webhook en de pagina Meldingen, ook tijdens stille uren. Ook het opheffen gaat via alle kanalen. Voorheen ging deze melding standaard alleen naar de pagina Meldingen.
- **Rode zijbalk bij isolatie.** Zolang er een server geïsoleerd is, is de zijbalk rood omrand (op een telefoon de balk onderaan).
- **🚨 Aanvallen weer op de IDS-pagina**, als eerste tabblad en als subpagina in de zijbalk. Het is dezelfde lijst als Incidenten → Aanvallen; de teller is dezelfde als op het icoon IDS (actie nodig).
- **🛡 Bescherming** staat in *Meer ▾* op de IDS-pagina (een link naar de instellingen).

### Opgelost
- Op een telefoon vielen de tabbladen van de IDS-pagina onder de grote isolatiebalk weg. De balk is daar nu één regel met *Details*; zo blijven de tabbladen in beeld.

## 1.278.0 – 2026-11-17
### Nieuw
- **🔕 Altijd stil.** In de keuzelijst *Stille uren* staat nu ook *🔕 altijd stil: geen meldingen*: bij een check, een server, een eigen groep en een soort apparaat, en bij *meerdere checks bewerken*.
  - Geen Pushover, e-mail of webhook, ook niet bij critical, en achteraf geen *Na de stille uren*-samenvatting.
  - De check draait gewoon door: status, de pagina Meldingen, dashboard, Incidenten en MQTT blijven werken.
  - Een fijnere keuze gaat voor: een check op *nooit stil* meldt ook op een server die *altijd stil* is.
  - **🔕 stil** staat bij de check en de server, met in de tooltip waar het vandaan komt; de pagina Stille uren heeft een lijst *Altijd stil*.
- **🔀 Flappen zie je overal terug.** Een check die flapt, heeft **🔀** in elke weergave: de lijst, Blox, het Command center, *Nu aandacht nodig* en mDS op je telefoon. Na het flappen blijft er nog 24 uur een vaag **🔀 flapte (5×)** staan, met in de tooltip van wanneer tot wanneer en hoe vaak hij wisselde.

## 1.277.2 – 2026-11-16
### Opgelost
- **Instellingen opende de pagina Servers.** Instellingen onthoudt het laatst geopende onderdeel. Was dat *Agents* (sinds 1.276.0 de pagina Servers), dan stuurde de knop Instellingen je steeds naar Servers. Nu opent Instellingen dan het overzicht, en een onderdeel dat een eigen pagina is geworden wordt niet meer onthouden.

## 1.277.1 – 2026-11-16
### Opgelost
- **Minder icoontjes onderaan op een telefoon.** In de balk onderaan staan weer alleen *mDS*, *Meldingen*, *Monitoring*, *IDS* en *Meer*. De nieuwe pagina's (Servers, Updates, Logboek, Compliance) en de rest staan in *Meer*. Eén vaste lijst bepaalt dit, zodat een nieuwe pagina er nooit per ongeluk bij komt.

## 1.277.0 – 2026-11-16
### Nieuw
- **Subpagina's in de zijbalk.** Pagina's met tabbladen staan in de zijbalk met hun subpagina's eronder: *Monitoring* (Checks, Containers, Netwerkpaden, Beschikbaarheid), *Incidenten* (Alles, Storingen, Aanvallen, Kwetsbaarheden), *IDS* (Blokkades, Live, Aanvalskaart, Toegang, Programma's, Jagen, Overzicht, Afwijkingen, MITRE), *Kwetsbaarheden*, *Netwerk*, *Logs* en *Analyse*.
  - Alleen de pagina waar je bent klapt open; met het pijltje ▸ klap je een andere open zonder erheen te gaan.
  - De tellers staan bij de subpagina (bv. *Blokkades 8*, *Afwijkingen 6*).
  - Op een breed scherm zijn de tabbladen bovenaan de pagina dan verborgen; het kruimelpad (Start › IDS › Live) laat zien waar je bent.
  - Ingeklapte zijbalk (alleen iconen): beweeg over een icoon voor een menu met de subpagina's; de tabbladen bovenaan blijven dan ook staan.
  - Op een telefoon blijven de tabbladen bovenaan de pagina, zoals eerst.
  - Adressen, oude links en Ctrl+K werken zoals voorheen.

## 1.276.0 – 2026-11-16
### Nieuw
- **RzSense opnieuw ingedeeld: dagelijks werk in het hoofdmenu, instellen in de beheerportal.**
  - **Hoofdmenu** in vijf groepen: *Overzicht* (Dashboard, Meldingen), *Monitoring* (Monitoring, **Servers**), *Beveiliging* (Incidenten, IDS, Kwetsbaarheden, **Updates**, Reverse proxy), *Netwerk* en *Analyse* (Analyse, Logs, **Logboek**, **Compliance**).
  - **Servers** (nieuw): de Agent Manager staat nu in het hoofdmenu in plaats van in de beheerportal.
  - **Updates** (nieuw): wat er per server klaarstaat en installeren, op één eigen pagina (was Kwetsbaarheden → Updates). Het beleid (vensters, snapshot) staat bij Instellingen → Bescherming → Updatebeleid.
  - **Logboek** en **Compliance** (NIS2 met hardening) zijn eigen pagina's; aanzetten en invullen van NIS2 blijft in de portal.
  - **Eén inbox voor incidenten**: op *Incidenten* kies je de soort (Alles, Storingen, **Aanvallen**, Kwetsbaarheden). *Aanvallen* is de volledige IDS-lijst met blokkeren, uitzonderingen en bundels; het tabblad Incidenten op de IDS-pagina is weg (behalve voor alleen-lezen-accounts).
  - **IDS** met minder tabbladen: *Overzicht*, *Afwijkingen* en *MITRE* staan samen onder **Analyse**; *Bescherming* (alle schakelaars) staat nu in de beheerportal.
  - **Beheerportal** in zeven groepen: Overzicht, Monitoring, **Meldingen en rapporten** (met Stille uren als tabblad, de nieuwe pagina IDS-pushmeldingen en Rapporten), **Toegang tot RzSense**, **Bescherming** (alles van het IDS, met *DNS, Suricata en YARA* los van dreigingsinformatie, reverse proxy, kwetsbaarheden en datalekken, updatebeleid, e-mailbeveiliging, netwerkscan, NIS2), **Agents en koppelingen** en **Systeem** (nu ook AI-advies, REST API en Statuspagina).
- **Een `?` bij elk veld, ook bij schakelaars.** Beweeg je muis erover voor een korte uitleg van één zin; klik of tik voor de volledige uitleg met eenheid, bereik en aanbevolen waarde. Ruim 200 instellingen kregen een eigen uitleg; een veld zonder uitleg kan niet meer (`tools/check-fieldhelp.php`, ook in CI).
- Alle verwijzingen in de teksten en de handleiding wijzen naar de nieuwe plekken. **Oude adressen blijven werken**, ook links in meldingen en e-mails (bv. `#settings/agents` → Servers, `#ids/inc` → Incidenten → Aanvallen, `#vulns/patch` → Updates). Instellingen zijn niet veranderd.

### Opgelost
- IDS → Analyse → Afwijkingen toonde letterlijk *{d} dagen* in plaats van het aantal leerdagen.

## 1.275.0 – 2026-11-15
### Nieuw
- **IDS-pushmeldingen alleen als je iets moet doen** (Beheerportal → IDS → *Pushmeldingen van het IDS*). Scanners van internet (log4j, Kubernetes en andere bekende lekken) die al automatisch geblokkeerd zijn, gaven elk een pushmelding; daar hoefde je niets mee. Nu, in de nieuwe standaardstand *Alleen als ik iets moet doen*:
  - een aanval van buiten die al **geblokkeerd of tegengehouden** is, geeft **geen** pushmelding meer; hij staat gewoon bij IDS;
  - wél meteen een melding als hij **niet** geblokkeerd kon worden, als de app een gewoon antwoord gaf (misschien gelukt), of als het lek past bij software die je **echt draait** (Kwetsbaarheden);
  - iets op een **server zelf** (webshell, verdacht proces, bestand, login van buiten, malware) blijft altijd meteen komen;
  - dezelfde aanvaller binnen 10 minuten: één melding.
  - Andere standen: *Alles pushen* (zoals eerst) of *Alleen de dagelijkse samenvatting*.
- **Dagelijkse samenvatting van het IDS**, standaard om 20:00 en zonder geluid: hoeveel aanvallen van buiten er waren, hoeveel automatisch geblokkeerd, of er iets is doorgekomen, de meest geziene aanvallen en hoeveel andere meldingen op je servers nog open staan. Op een dag zonder meldingen komt er niets. Staat de WAF al twee weken op *detecteren*, dan staat er een tip bij om hem op *alleen zeker* te zetten.

## 1.274.0 – 2026-11-15
### Nieuw
- **Toegestane apparaten per site langs de reverse proxy** (Reverse proxy → kolom *Toegestane apparaten*). Met de schakelaar aan komen je toegestane apparaten van RzSense (Mijn account → Toegestane apparaten) ook bij die site van buiten, zelfs als hij *alleen vanaf mijn netwerk* mag, en zonder rate limit. Handig voor beheerprogramma's als Portainer of AdGuard onderweg. De WAF, dichtgezette paden, de IDS-blokkades en het inloggen bij de app zelf blijven gewoon werken.
  - Standaard **uit**; bij de site van RzSense zelf altijd aan. De standaard voor nieuwe sites stel je in bij Beheerportal → Beveiliging → Reverse proxy.
  - De sleutel geldt dan voor het hele domein van RzSense (bv. alle sites onder `voorbeeld.nl`). Een apparaat krijgt hem als het RzSense opent; een app met eigen cookies (zoals de Home Assistant-app) moet RzSense daarvoor één keer zelf openen.
  - Alleen de sleutels van toegestane apparaten tellen, niet die van een noodlink. Intrekken sluit ook deze sites.
- Nieuwe agent 1.108.0 (nodig op de proxyserver).

## 1.273.0 – 2026-11-15
### Opgelost
- **Home Assistant (en andere apps) laden weer achter de reverse proxy.** De rate limit van de proxy telde elk bestandje mee; een dashboard van Home Assistant haalt er tientallen tegelijk op, dus van buiten kreeg je `429` op een deel ervan en in de app *Error while loading page*. Vaste bestanden (scripts, opmaak, afbeeldingen, iconen, lettertypes, `/frontend_latest/`, `/static/`) tellen nu niet meer mee. Hiervoor is **agent 1.107.0** op de proxyserver nodig.

### Nieuw
- **Rate limit *ruim (apps)*** (Reverse proxy → per site): 50 verzoeken per seconde met pieken tot 300, voor apps met een mobiele app of synchronisatie. Inlogpaden van die site houden de normale limiet. Een nieuwe site met Home Assistant, Nextcloud, Jellyfin, Plex, Immich, Vaultwarden, Syncthing en dergelijke krijgt deze stand vanzelf; het AI-advies zet zo'n app nooit op *streng*. Bestaande instellingen blijven zoals ze zijn; een agent ouder dan 1.107.0 krijgt *normaal*.
- Nieuwe agent 1.107.0.

## 1.272.0 – 2026-11-15
### Opgelost
- **Inloggen van buiten met een toegestaan apparaat werkt weer achter de reverse proxy.** Sinds 1.254.0 zette de proxy de site van RzSense standaard op *alleen vanaf mijn netwerk*, en weigerde die alles van buiten (403), vóórdat RzSense je apparaatsleutel kon bekijken. Nu volgt de proxy de manier van inloggen van buiten die RzSense al had:
  - elk **toegestaan apparaat** (Instellingen → Beheer via https → Toegestane apparaten) krijgt naast zijn apparaatsleutel een eigen **proxy-tag**; de proxy laat precies die tags door. Daarachter controleert RzSense zelf de sleutel, het land, het inloggen en de 2FA;
  - **intrekken** van een apparaat haalt ook zijn tag weg (binnen een minuut dicht op de proxy);
  - de **noodlink** (`?nood=gebruiker` en de link `?door=…`) mag langs de proxy; een gebruikte noodlink geeft een tijdelijke tag (15 minuten). Tot de proxy die heeft, toont RzSense een korte wachtpagina die zichzelf ververst;
  - een apparaat dat je al eerder toestond, moet RzSense **één keer thuis** openen (of via de noodlink) om zijn tag te krijgen.
- **Weg: `/rz-open/`** (1.270.0, inloggen met wachtwoord + 2FA om je adres een paar uur toe te laten), met de instelling en de lijst op de pagina Reverse proxy. Dat was een tweede manier om van buiten binnen te komen naast de toegestane apparaten.
- De **waarschuwing** (RzSense van buiten gebruikt, maar de proxy laat het alleen vanaf je netwerk toe) wijst nu naar de toegestane apparaten: te oude agent, nog geen toegestaan apparaat, of apparaten die hun tag nog moeten ophalen.
- **Nieuwe agent 1.106.0** (nodig op de proxyserver).

## 1.271.0 – 2026-11-15
### Opgelost
- **RzSense van buiten, achter de reverse proxy**: sinds 1.254.0 zet de proxy de site van RzSense standaard op *alleen vanaf mijn netwerk*. Daardoor kreeg je onderweg ook *403 Forbidden* bij **bevestigen vanuit een Pushover-melding**, de **statuspagina met geheime link** en **heartbeats van buiten**, terwijl die elk al een eigen geheim token hebben. Die paden laat de proxy nu altijd door (precies die paden, plus de opmaak van de bevestigpagina); de rest van RzSense blijft van buiten dicht. **Agent 1.105.0 nodig** op de proxyserver.
### Nieuw
- **Waarschuwing als je jezelf buitensluit**: staat RzSense op de proxy alleen open voor je eigen netwerk, terwijl je het de laatste 60 dagen van buiten gebruikte (inloggen of een open sessie vanaf een adres buiten je netwerk), dan zie je dat op de pagina *Reverse proxy* en bij *Hoe staat het ervoor*, met de oplossing: *Tijdelijk toegang van buiten* (/rz-open/) aanzetten, of de site op *Adminpaden alleen mijn netwerk* zetten. Is /rz-open/ al bruikbaar, dan staat er alleen uitleg.
- **Nieuwe agent 1.105.0**.
- Tests: de agenttest controleert dat bevestigen en de opmaak van buiten bereikbaar zijn en dat een ander pad (of `../`) dicht blijft; de PHP-tests controleren de regels naar de agent en de waarschuwing.

## 1.270.1 – 2026-11-15
### Opgelost
- **Controle bij elke wijziging sneller en betrouwbaarder**: shellcheck controleerde de hele agent (~7000 regels) in één keer; dat kostte zoveel geheugen dat de controle op GitHub geregeld bleef hangen. Nu gaat het per module en per script, naast elkaar (`tools/shellcheck.sh`, ~6 seconden). Geen verschil in wat RzSense of de agent doet.

## 1.270.0 – 2026-11-15
### Nieuw
- **🔓 Tijdelijk toegang van buiten**: de reverse proxy zet de site van RzSense standaard op *alleen vanaf mijn netwerk*, dus op je telefoon via 5G kreeg je *403 Forbidden*. Nu kun je dan naar **`/rz-open/`** op het adres van RzSense:
  - inloggen met je **wachtwoord én de code uit je authenticator-app** (2FA is verplicht; een account zonder 2FA kan het niet);
  - daarna telt je huidige adres een paar uur als *mijn netwerk*, voor al je sites (standaard 8 uur, instelbaar van 1 tot 72). De proxy neemt het binnen een minuut over;
  - je krijgt bij elk toegelaten adres een melding. Op de pagina *Reverse proxy* staat bij **🔓 Tijdelijk toegang van buiten** wie er open staat, met **Intrekken**;
  - na te veel foute pogingen wordt het adres geblokkeerd (dezelfde regels als bij gewoon inloggen), een 2FA-code werkt maar één keer, en per gebruiker kan het hooguit 10 keer per dag.
  - Aan/uit en de duur staan bij *Instellingen → Beveiliging → Reverse proxy*. Al het andere op de site van RzSense blijft van buiten dicht.
- **Nieuwe agent 1.104.0** (op de proxyserver nodig voor `/rz-open/`).

## 1.269.0 – 2026-11-15
### Nieuw
- **Nieuwe agent 1.103.0**: de statistieken bovenaan de pagina *Reverse proxy* werken nu ook met de gewone `access.log` van SWAG of nginx (zonder verdeling per site). Met het extra logbestand `rzsense.log` zie je ook de sites. **Agent 1.103.0 nodig** voor tellingen uit de gewone access-log; met `rzsense.log` was 1.102.0 al genoeg.
- **Waarom er geen tellingen zijn**: in plaats van één algemene melding staat er per proxyserver wat er ontbreekt: het IDS of het proxylog staat uit, de agent is te oud (met de versie die nodig is), de agent stuurt nog niets, het logbestand is niet gevonden of niet leesbaar (met het pad), of dat alleen de eerste ronde nog moet komen. Leest de agent de gewone access-log, dan staat er een tip voor `rzsense.log` erbij.

## 1.268.0 – 2026-11-15
### Nieuw
- **🛤️ Route van de aanval** in het venster van elk IDS-incident met een IP-adres: een strip met stations en per station wat er met dít IP gebeurde, in kleur (groen gestopt, oranje deels, rood gelukt of verdacht, grijs niet bereikt of geen gegevens). Klik op een station voor de details. Bovenaan staat waar de aanval stopte, of waar je moet opletten.
  - **Webaanval**: 🧱 Firewall (al geblokkeerd, op een lijst, eigen netwerk) → 🔀 Proxy-regels (403/429/444) → 🛡️ WAF → 👁 Suricata → 📦 App (gewoon antwoord = mogelijk gelukt) → 🖥️ Server erna.
  - **Inloggen (SSH)**: Firewall → 🔑 Inloggen (alleen mislukte pogingen of gelukt) → Server erna.
  - **Uitgaand**: Server → 🌍 Bestemming (bekend slecht adres, ongewoon land) → Server erna.
  - **Server erna** kijkt een uur na de aanval op dezelfde server, en bij een webaanval ook op de server van de dienst achter de proxy, naar een webshell, reverse shell, nieuwe programma's, nieuwe gebruikers, malware en ransomware.
  - Vervangt bij webaanvallen het blok *Pad van de aanval* (de sites en diensten staan nu bij het station App).

## 1.267.1 – 2026-11-15
### Opgelost
- WAF per regel: een overbodige controle weggehaald (gevonden door de codecontrole); geen verschil in wat RzSense doet.

## 1.267.0 – 2026-11-15
### Nieuw
- **🔀 Reverse proxy en IDS zonder dubbel werk**: elke pagina heeft één taak. *Reverse proxy* gaat over je sites (instellingen, score, statistieken, afstellen); wat er gebeurde en wat je moet doen staat alleen bij *IDS*.
  - **IDS → Overzicht**: *Aanvallen per site* is vervangen door één regel **🌐 Webverkeer** (verzoeken, % tegengehouden, aanvallers) met de knop *Per site, pad en land →* naar de pagina Reverse proxy.
  - **WAF**: in plaats van een lijst met losse meldingen een tabel **Afstellen per regel** (regel, site, aantal keer, tegengehouden, IP's, laatst; 14 dagen) met **⚙️ Overslaan op deze site** voor vals alarm, en de knop **Webaanvallen bij IDS →**.
  - **ClamAV**: de vondsten handel je af in het IDS-incident *Malware gevonden*; daar staan nu het bestand, de status en **Terugzetten** / **Definitief weghalen**. Op de proxypagina staan de uploadmappen, de scan en *N vondsten → IDS*.
  - **Duidelijke namen**: de WAF-standen heten *Verzoek tegenhouden (alleen zeker / streng)*, de knop bij IDS *⛔ IP blokkeren (firewall)*, met uitleg over het verschil.
  - **IP's in de proxystatistieken** zijn klikbaar en openen de tijdlijn van dat IP.
  - De IDS-chip *📜 Webdiensten* bevat nu ook webaanvallen met een payload en aanvallen op een bekend lek.

## 1.266.0 – 2026-11-15
### Nieuw
- **🧭 IDS-pagina overzichtelijker**:
  - Bovenaan **één statusregel**: 🟢 *Rustig*, 🟠 *Aandacht*, 🔴 *Actie nodig* of ⏸ *IDS staat uit*, met de tellers en de knop **⛔ IP blokkeren** (die stond er eerst twee keer).
  - **Vijf vaste tabbladen** op één regel: *Incidenten · Blokkades · Live · Aanvalskaart · Overzicht*. De rest (*Toegang, Programma's, Jagen, Afwijkingen, MITRE, Bescherming*) staat onder **Meer ▾**; de tellers daarvan staan opgeteld achter *Meer*, en kies je er een, dan staat zijn naam op de knop.
  - De pagina opent op **Incidenten**: eerst *Nu aandacht nodig*, dan **serverchips** (per server met open incidenten één chip met 🔴/🟠-aantallen; klik om alleen die server te zien), dan de lijst.
  - De kerncijfers, de grote serverkaarten, *Aanvallen per dag* en *Aanvallen per site* staan op het nieuwe tabblad **📊 Overzicht**.
  - Op de telefoon staan de zes knoppen in een raster van 3 × 2 en klapt *Meer* uit over de volle breedte.
### Opgelost
- IDS: de tellerbalk bovenaan stond een stuk te laag en kon op de telefoon de tabbladen bedekken.

## 1.265.1 – 2026-11-15
### Opgelost
- Suricata blokkeren vanaf ernst: een overbodige controle weggehaald (gevonden door de codecontrole); geen verschil in wat RzSense doet.

## 1.265.0 – 2026-11-15
### Nieuw
- **🏷️ Status van een melding in één oogopslag**: vooraan elke beveiligingsmelding één label met wat er gebeurde: ⛔ *Geblokkeerd* (tot …), 🛡️ *Tegengehouden*, ⏳ *Wordt gestopt*, 🧱 *Geïsoleerd*, ⚠️ *Doorgelaten – mogelijk gelukt* (de app gaf een gewoon antwoord op een aanval), 👁 *Alleen gemeld*, 🎓 *Leren*, ✅ *Toegestaan*, ↩ *Gedeblokkeerd*, ⌛ *Blokkade verlopen* of ✘ *Mislukt*, met een gekleurde rand links.
  - In de IDS-lijst, het venster van een melding (*Status*), de pagina *Incidenten*, *Recente incidenten* op het dashboard en als eerste regel in Pushover.
  - In een bundel heeft elke regel zijn eigen status (nooit "geblokkeerd" voor een ander IP); verschilt de bundel, dan staat dat erachter.
  - **Chips per status met aantallen** onder de filterbalk: klik om alleen die meldingen te zien.
  - Knop **⛔ Blokkeren** op de regel bij *Alleen gemeld*, *Mogelijk gelukt*, *Leren* en een verlopen blokkade (ook bij een bundel van één IP).
- **Suricata: blokkeren vanaf ernst 1 of 2** (*Instellingen → IDS*): standaard alleen ernst 1 (zoals tot nu toe). Op 2 blokkeert RzSense ook bij ernst 2, maar alleen bij slechte reputatie (CINS, DShield …), scans en aanvallen, en alleen een aanvaller van buiten.

## 1.264.1 – 2026-11-15
### Opgelost
- Statistieken van de reverse proxy: een overbodige controle weggehaald (gevonden door de codecontrole); geen verschil in wat je ziet.

## 1.264.0 – 2026-11-14
### Nieuw
- **📊 Wat er gebeurde op je reverse proxy** (bovenaan de pagina *Reverse proxy*): over 24 uur, 7 of 30 dagen, voor alle sites of één site.
  - **Tegels**: verzoeken, doorgelaten %, tegengehouden (aantal en %), unieke bezoekers, aanvallers (en hoeveel geblokkeerd) en de WAF, elk met het verschil met de periode ervoor.
  - **Tegengehouden door**: per reden het aantal en percentage (WAF, dichtgezette paden, alleen eigen netwerk, slechte bots, rate limit, onbekende hostnaam, overig).
  - **Statuscodes** in procenten, een **grafiek** per uur of dag, en de meest aangevallen **paden**, **sites**, **landen** en **IP's**.
  - Inklapbaar; de gekozen periode wordt onthouden. Ook op een telefoon (tegels twee per rij, compacte tabellen).
- **Nieuwe agent 1.102.0** (telt het verkeer in het proxylog). **Agent 1.102.0 nodig** op de proxyserver; zonder die update toont het blok alleen wat RzSense al wist (WAF, aanvallers).
### Opgelost
- De test van 1.263.3 (agent-acties en het doorsturen naar https) las een stuk tekst als PHP-variabele; hij controleert nu echt wat hij moet controleren.

## 1.263.8 – 2026-11-14
### Opgelost
- **Nieuwe agent 1.101.8**: Suricata op het proxynetwerk gaf veel "truncated packet"-meldingen en zag grote pakketten maar half; offloading op de netwerkbrug staat nu uit zolang Suricata draait.

## 1.263.7 – 2026-11-14
### Opgelost
- **Nieuwe agent 1.101.7**: Suricata op het proxynetwerk start nu ook als een gekoppeld restant van de container in Podman vastzit (opruimen met force, anders een andere containernaam).

## 1.263.6 – 2026-11-14
### Opgelost
- **Op een telefoon sprong de pagina terug tijdens het scrollen en bij live-updates**: de kaartjesweergave van 1.261.0 zette bij elke live-update en bij elke `resize` alle kaartjes even terug naar een brede tabel om te meten. Een iPhone geeft zo'n `resize` tijdens het scrollen (de adresbalk verschijnt en verdwijnt); daardoor werd de pagina even korter en sprong de scrollpositie omhoog (in een test 18.000 px), en klikte je naast wat je wilde. Nu blijft een tabel die kaartjes is gewoon kaartjes, wordt alleen een gewone tabel gemeten, en alles opnieuw alleen als de breedte echt verandert (draaien). Een nieuwe brede tabel is ook meteen kaartjes, zonder eerst even breed te flitsen.

## 1.263.5 – 2026-11-14
### Opgelost
- **Nieuwe agent 1.101.6**: Suricata op het proxynetwerk kon niet starten als er een restant van de container in Podman achterbleef ("container name is already in use"); de agent ruimt dat nu zelf op.

## 1.263.4 – 2026-11-14
### Opgelost
- **Nieuwe agent 1.101.5**: Suricata op het proxynetwerk stopte meteen na het starten (exit 1, de containercheck gaf WARNING). Nu start hij gewoon.

## 1.263.3 – 2026-11-14
### Opgelost
- **Agents kunnen weer bijwerken als RzSense alleen via https werkt**: de handtekening van de agent (`agent_script_sig`, `agent_install_sig`) stond niet op de lijst van agent-verzoeken die niet naar het beheeradres worden doorgestuurd. Een agent die RzSense via een ander adres bereikt (bv. de naam via je reverse proxy) kreeg dan een 302 in plaats van de handtekening en weigerde de update ("Geen handtekening bij RzSense"). Een test controleert nu dat elke agent-actie uitgezonderd is.

## 1.263.2 – 2026-11-14
### Opgelost
- **Bijwerken naar een gekozen versie neemt de handtekening van de agent mee**: de handtekening komt in een aparte commit vlak na de versie. Koos je een bepaalde versie, dan kreeg je de handtekening van de vorige agent en weigerden je servers de update. Nu neemt RzSense die commit mee.
- **Nieuwe agent 1.101.4**: bij "Geen handtekening" staat erbij waarom (HTTP-code).

## 1.263.1 – 2026-11-14
### Opgelost
- **Nieuwe agent 1.101.3**: Suricata op het proxynetwerk bleef uit als de container eenmaal gestopt was ("de container draait niet"). De agent start hem nu opnieuw (hooguit elke 10 minuten) en toont waarom hij stopte, met de laatste logregels.

## 1.263.0 – 2026-11-14
### Nieuw
- **🌍 Agent-servers op internet komen langs de reverse proxy**: staat de site van RzSense op je proxy op *alleen vanaf het LAN* (standaard voor RzSense), dan kreeg een agent op internet (bv. een VPS) `403 Forbidden` en kon hij niet rapporteren of bijwerken. De openbare adressen van je eigen agent-servers tellen nu mee als eigen netwerk op de proxy, net als de whitelist (*Instellingen → Beveiliging → Reverse proxy*). De proxy-agent neemt dat binnen een minuut over.
- **Nieuwe agent 1.101.2**: de verbindingstest legt een `403` van de reverse proxy uit.

## 1.262.0 – 2026-11-14
### Nieuw
- **🛡️ Eigen agent-servers worden nooit automatisch geblokkeerd**: staat een server met de agent op internet (bv. een VPS), dan kon het IDS zijn IP blokkeren door een blocklist, mislukte logins of de Docker-blokkade op je proxy. De agent kwam dan niet meer bij RzSense en je zag de server niet meer. RzSense behandelt de openbare adressen van je agent-servers (het adres van de server, het IP waarmee de agent rapporteert en de toegestane agent-IP's) nu net als je LAN en RzSense zelf: nooit automatisch blokkeren, niet in de blocklists naar de firewall, en een eerdere automatische blokkade vervalt vanzelf. Met de hand blokkeren kan nog wel.

## 1.261.1 – 2026-11-14
### Opgelost
- **Nieuwe agent 1.101.1**: de verbindingstest (`rzmon-agent-setup --test`) legt uit wat je moet doen als het adres van RzSense naar je publieke IP wijst en je router geen NAT-loopback doet, en geeft geen dubbele "Fout op regel 409" meer bij een mislukte test.

## 1.261.0 – 2026-11-14
### Nieuw
- **📱 Alle pagina's mobielvriendelijk**: op een telefoon (smaller dan 700 px) wordt elke tabel die niet past vanzelf een stapel kaartjes: elke rij een kaartje, elke cel een regel met de kolomnaam ervoor. Knoppen in de kop van een tabel (zoals *Alles invullen*) blijven boven de kaartjes staan. Een tabel die wel past blijft een tabel; op een computer verandert er niets.
- **KPI-tegels twee per rij** op een telefoon (de hoofdtegel over de hele breedte), in plaats van een strook om zijwaarts te vegen.
- **Knoppen onderin vensters** blijven op een telefoon in beeld (vastgezet onderaan, twee per rij).
### Opgelost
- De tabel *Advies voor alle velden* (*Instellingen → Beveiliging → Reverse proxy*) en andere brede tabellen en filterchips duwden de pagina op een telefoon breder dan het scherm.

## 1.260.0 – 2026-11-14
### Nieuw
- **👀 Suricata op het netwerk tussen proxy en apps** (*Instellingen → Beveiliging → Reverse proxy*): Suricata kijkt mee op het onversleutelde verkeer tussen je reverse proxy en je apps, en herkent aanvallen op je apps en malware of cryptominers in je apps die naar buiten bellen. Instelbaar: aan/uit, regelprofiel (web, gebalanceerd, alles), vanaf welke ernst een melding een IDS-incident wordt, en de netwerkinterface (auto = de netwerkbrug van je proxy). De agent controleert eerst het geheugen en werkt de regels elke dag bij. **Agent 1.101.0 nodig.**
- **Advies voor élk veld van de reverse proxy**: *Advies invullen* geeft nu ook advies voor Suricata (met AI of standaard, rekening houdend met het geheugen naast ClamAV), en voor de extra netwerken en de netwerkinterface (die vult RzSense zelf in; die gegevens gaan niet naar de AI).
- **Nieuwe agent 1.101.0** (Suricata op het proxynetwerk).


## 1.259.0 – 2026-11-14
### Nieuw
- **✨ Advies voor alle velden van de reverse proxy** (*Instellingen → Beveiliging → Reverse proxy*): met **Advies invullen** stelt RzSense voor elk veld de beste waarde voor, met een reden. Met AI-advies aan kiest de AI (alleen uit de vaste keuzes, en RzSense controleert alles); zonder AI vult RzSense de standaardwaarden in, op basis van je sites, het vrije geheugen en wat de WAF zag. Je ziet huidige waarde → advies en neemt het per veld of in één keer over; daarna pas je alles gewoon zelf aan. Uploadmappen die bij een site horen voeg je meteen toe, en met AI-advies per site aan maakt de AI ook het advies per site. Bij een nog niet ingestelde proxy staat het standaardadvies er meteen.

### Opgelost
- Twee kleine meldingen van de code-controle (PHPStan) bij de score per site en virtual patching.


## 1.258.0 – 2026-11-14
### Nieuw
- **🩹 Paden dichtzetten (virtual patching)** op de pagina *Reverse proxy*: zet een pad met een bekend lek tijdelijk dicht voor iedereen buiten je netwerk (7, 30, 90 dagen of zonder einde), per site of voor alle sites. Voorstellen uit wat de WAF zag (misbruik van een bekend lek) en paden die nooit open horen te staan (`/.env`, `/.git`, `/vendor/phpunit` …), plus bekende paden per app (bv. `/xmlrpc.php` bij WordPress). Weer open en verlengen met één klik. **Agent 1.100.0 nodig.**
- **Score per site** (A–D, 0–100) met per onderdeel wat er ontbreekt: wie mag erbij, rate limit, bots, WAF, bekende lekken en uploads scannen. Bovenaan het gemiddelde van de server en de laagste site.
- **Nieuwe agent 1.100.0** (virtual patching).


## 1.257.3 – 2026-11-14
### Opgelost
- **Nieuwe agent 1.99.3**: ClamAV mist op servers met BusyBox ook direct na het aanzetten geen bestand meer.

## 1.257.2 – 2026-11-14
### Opgelost
- **Nieuwe agent 1.99.2**: ClamAV mist op servers met BusyBox (bv. Alpine) geen bestanden meer die in dezelfde seconde als de vorige ronde binnenkwamen.

## 1.257.1 – 2026-11-14
### Opgelost
- **Nieuwe agent 1.99.1**: ClamAV scant nu ook nieuwe bestanden op servers met BusyBox (bv. Alpine).

## 1.257.0 – 2026-11-14
### Nieuw
- **🦠 Uploads scannen op malware met ClamAV** (*Instellingen → Beveiliging → Reverse proxy* en de pagina *Reverse proxy*): ClamAV op de reverse proxy scant elke minuut de nieuwe en gewijzigde bestanden in de uploadmappen van je apps (bv. de datamap van Nextcloud), en op verzoek alles.
  - **Melden** en **Verplaatsen** elk met een eigen schakelaar: een vondst wordt een IDS-incident (*malware*), en/of het bestand gaat meteen naar een afgeschermde quarantaine. Vanuit RzSense zet je het terug of haal je het definitief weg.
  - Uploadmappen kies je per site; de agent stelt ze voor uit de mappen van je apps. Alleen binnen het plafond op de server (`AV_DIRS_MAX`), nooit systeemmappen.
  - De agent start ClamAV alleen als er genoeg geheugen vrij is (± 1,4 GB) en ClamAV ziet je mappen alleen-lezen.
  - **Agent 1.99.0 nodig.**
- **Nieuwe agent 1.99.0** (ClamAV op de reverse proxy).


## 1.256.0 – 2026-11-14
### Nieuw
- **🤖 AI-advies voor de reverse proxy** (*Instellingen → Beveiliging → Reverse proxy* en de pagina *Reverse proxy*): de AI bekijkt je sites en wat de WAF zag, en stelt per site het beleid voor (wie mag erbij, adminpaden, rate limit, bots, WAF per site), met een reden.
  - **Slider** *Zelf beheren* ↔ *Automatisch*. Zelf beheren: de voorstellen staan onder elke site, met wat er verandert, en jij kiest **Toepassen** of **Negeren** (of alles tegelijk). Automatisch: RzSense past het meteen toe, maar nooit bij sites die je zelf hebt ingesteld.
  - Een site die de AI instelde, heeft het label **🤖 AI**; ↺ zet hem terug, en zelf aanpassen maakt hem weer van jou.
  - **Veilig**: de AI ziet geen domeinnamen (alleen een code en het eerste deel van de naam, bv. *nextcloud*) en mag alleen kiezen uit vaste lijsten; RzSense controleert elke waarde zoals je eigen invoer. De AI voert nooit iets uit.
  - Vanzelf vragen als er een site bij komt, en hooguit wekelijks als de WAF iets nieuws zag. Kosten, daglimiet en maandbudget zijn die van *AI-advies*. Werkt met elke aanbieder, ook Ollama.


## 1.255.0 – 2026-11-14
### Nieuw
- **🧱 WAF op de reverse proxy** (*Instellingen → Beveiliging → Reverse proxy → WAF* en de pagina *Reverse proxy*): een web application firewall (CrowdSec AppSec) bekijkt elk verzoek naar je apps op SQL-injectie, misbruik van bekende lekken, scanners en meer.
  - **Slider**: *Detecteren* (alleen melden, hier begin je) → *Blokkeren, alleen zeker* (alleen bekende lekken, vrijwel nooit vals alarm) → *Blokkeren, streng* (ook de brede OWASP-regels).
  - Per site zie je wat de WAF de laatste 14 dagen zag, wat hij tegenhield en wat hij **zou tegenhouden** bij elke stand, zodat je weet wat er verandert vóór je de slider verschuift.
  - Per site *Standaard*, *Alleen melden* of *Uit*; een melding die normaal is, maak je met **Dit is normaal** een uitzondering.
  - Je eigen netwerk wordt nooit tegengehouden. Elke melding wordt een IDS-incident (*webaanval*).
  - Delen met de CrowdSec-community is een aparte schakelaar (standaard uit).
  - De agent start de container zelf en test elke ronde met een nep-aanval of de WAF doet wat de slider zegt. Eén keer zelf doen: vier regels bij SWAG zetten (staan in de beheerportal). Werkt nu met **SWAG**. **Agent 1.98.0 nodig.**
- **Nieuwe agent 1.98.0** (WAF op de reverse proxy).


## 1.254.0 – 2026-11-14
### Nieuw
- **🔀 Reverse proxy beschermen** (nieuwe pagina *Reverse proxy* en *Instellingen → Beveiliging → Reverse proxy*): de apps achter je SWAG of Nginx Proxy Manager beschermen, per site aan en uit:
  - **adminpagina's alleen vanaf je eigen netwerk**: per pad (bv. `/admin` van Vaultwarden) of de hele site (beheerprogramma's zoals Portainer of de Axigen webadmin); van buiten 403;
  - **rate limit** (normaal of streng) tegen te veel verzoeken;
  - **bekende aanvalstools en scanners weren** (sqlmap, nikto, nuclei …).
  
  Per server kies je in de beheerportal welke de reverse proxy is; alleen die agent doet iets. Bekende apps krijgen meteen een passende standaard, die je per site aanpast. De agent schrijft alleen in eigen bestanden, test met `nginx -t`, kijkt na het herladen of je sites nog antwoorden en zet anders de vorige versie terug. Met de hoofdschakelaar staat alles in één keer uit. Je eigen netwerk en de whitelist worden nooit tegengehouden. **Agent 1.97.0 nodig.**
- **Nieuwe agent 1.97.0** (reverse proxy beschermen).

## 1.253.0 – 2026-11-13
### Nieuw
- **✉️ Axigen in de bibliotheek met vaste zoekacties** (Logs → 🔔 Vaste zoekacties → 📚 Kies uit de bibliotheek): tien kant-en-klare meldingen voor de Axigen-mailserver: iemand raadt wachtwoorden (SMTP, IMAP, POP3, webmail), misbruik als relay, uitgaande mail blijft hangen, je server staat op een blocklist, veel mail onbestelbaar, virussen gevonden, Axigen start of stopt, licentie verloopt, schijf of wachtrij vol, en *Axigen schrijft niets meer*. Ze zoeken alleen in de Axigen-logs (`bron:axigen`), dus voeg eerst de logmap `/var/opt/axigen/log` toe bij de server.

## 1.252.1 – 2026-11-13
### Opgelost
- **Nieuwe agent 1.96.1**: een gewijzigde instelling op de server (bijvoorbeeld `LOG_DIRS_MAX` voor logmappen) geldt nu meteen, ook als de realtime-watcher aan staat. Eerst bleef een map dan *geweigerd: buiten het plafond* tot je `rzmon-watch` herstartte.

## 1.252.0 – 2026-11-13
### Nieuw
- **⏳ Voortgang overal**: elke knop die iets laat doen (opslaan, testen, scannen, bijwerken) laat zien dat hij bezig is, met een balkje in de knop en de tijd. De browser onthoudt per actie hoe lang het meestal duurt en toont dat erbij; duurt het veel langer, dan zie je een ⚠. Een dubbele klik kan niet meer. Bovenaan de pagina staat een dun balkje zolang er iets loopt.
- **Netwerkscan en poortscan met echte voortgang**: de knop wordt **⏹ Stoppen** en is zelf de voortgangsbalk (*stap 4/5 · 18/120*). Eronder staan de stappen (pingen, apparaten verwerken, namen zoeken, poorten scannen, bewaren), het adres waar hij nu is, en hoe lang het nog ongeveer duurt.
  - **Stoppen** bewaart wat al klaar is.
  - De **netwerkscan loopt door als je de pagina verlaat**; kom je terug, dan zie je hem weer. Ook een geplande scan zie je zo.
- **Meerdere checks tegelijk toevoegen** (SNMP, commando-checks, voorstellen): de knop telt *7 van 25* en kan stoppen.
- **Wat de agent doet**: bij Updates en Kwetsbaarheden overal dezelfde stappen, *aangevraagd → opgepakt → bezig (x%) → klaar*. De Updates-pagina vernieuwt zichzelf zolang een server bijwerkt, en een klik op de stappen toont de details.

## 1.251.0 – 2026-11-13
### Nieuw
- **📂 Logmappen per server** (*Agent Manager → Logs → Logmappen voor deze server*): kies per server in welke mappen de agent naar logs zoekt, bijvoorbeeld `/opt/mijnapp/logs`. Je hoeft niet meer op de server in te loggen om `LOG_DIRS` aan te passen.
  - **Bladeren…**: kijk via de agent wat er in een map staat (submappen met het aantal logs, bestanden met grootte en datum, en of de agent ze zou lezen) en voeg de map met één klik toe. Zolang de agent nog moet antwoorden, zie je een voortgangsbalk met de wachttijd.
  - Per map zie je of hij **actief** is, nog **wacht op de agent**, of **geweigerd** is met de reden (bestaat niet, buiten het plafond, map met geheimen).
  - **Veilig**: RzSense kan alleen mappen kiezen binnen het plafond `LOG_DIRS_MAX` dat óp de server staat, en daarin leest de agent alleen bestanden die op een log lijken, nooit sleutels, wachtwoorden of instellingen. De agent stuurt bij het bladeren alleen namen, nooit de inhoud.
  - Agent 1.96.0 nodig. Een oudere agent krijgt een melding om bij te werken.
- **Nieuwe agent 1.96.0** (logmappen uit RzSense en bladeren).

## 1.250.0 – 2026-11-13
### Nieuw
- **📚 Bibliotheek met vaste zoekacties** (Logs → 🔔 Vaste zoekacties → *Kies uit de bibliotheek*): 25 kant-en-klare logmeldingen in zeven groepen:
  - **inloggen en toegang**: SSH-wachtwoorden raden, root logt in, onbekende gebruikers, verkeerd sudo-wachtwoord, nieuwe gebruiker, gebruiker krijgt sudo;
  - **systeem**: geheugen op, schijffouten, alleen-lezen, kernel loopt vast, dienst crasht, segfault;
  - **webserver**: veel 5xx, backend niet bereikbaar, scans;
  - **database**, **mail** en **beveiliging**;
  - **moet juist wél gebeuren**: cron, de server stuurt geen logs meer, back-up gelukt (met je eigen tekst).
  
  Per sjabloon zie je waarom het belangrijk is, of het **bij je servers past** (je verzamelt de bijbehorende logs, of alleen via de journal) en een **proef**: hoe vaak het de laatste 24 uur gemeld had. Vink aan wat je wilt, pas eventueel de drempel en de ernst aan, en voeg ze in één keer toe. *Alles wat past aanvinken* doet dat in één klik. Elke zoekactie meldt per server apart, met herstel.
- **`bron:` zoekt ook in het pad en de soort** van een logbron: `bron:nginx` vindt nu ook een bron die je "Webserver" noemde maar `/var/log/nginx/*` leest, en `bron:journal` vindt de journal.

## 1.249.1 – 2026-11-12
### Opgelost
- **Code-controle (PHPStan)**: het software-overzicht van Kwetsbaarheden is anders opgebouwd, zodat de automatische controle het goed kan lezen. Voor jou verandert er niets.

## 1.249.0 – 2026-11-12
### Nieuw
- **⬆ Alles bijwerken** (Kwetsbaarheden en 📦 Software): werkt in één keer alle servers bij waarvoor een oplossing is. Eén venster met per server wat er gebeurt, of waarom het via de agent niet kan (bijvoorbeeld een te oude agent), één bevestiging, en daarna per server de uitkomst met **Voortgang**. Lukt het bij een server niet, dan krijg je het commando om het zelf te doen.
- **Per CVE**: in het venster van een CVE staat **⬆ Alle N kwetsbare servers bijwerken**.
- **Per programma** (📦 Software): **⬆ openssl bijwerken op alle N servers**.
- **Per server een duidelijke knop**: bij elke server staat nu **⬆ Bijwerken** (in het CVE-venster en in 📦 Software), in plaats van alleen een pijltje.

## 1.248.0 – 2026-11-12
### Nieuw
- **Zoeken bij Kwetsbaarheden**: bovenaan één zoekvak voor **servers, CVE's en software**. Tijdens het typen verschijnt een lijstje in drie groepen, met per regel hoeveel open CVE's er zijn. Typ je een CVE-nummer en druk je op Enter, dan opent die CVE meteen.
- **Waar staat een CVE?** In het venster van een CVE staan nu al je servers in vijf groepen: 🔴 **kwetsbaar** (met de versie waarnaar je bijwerkt, 🌐 als het pakket op het netwerk luistert, en ⬆ Bijwerken), ✅ **niet kwetsbaar** (het pakket staat erop in een veilige versie, met de datum waarop het opgelost werd), ⚪ **niet van toepassing** (het pakket staat er niet op), ❔ **onbekend** (geen softwarelijst, nog niet gescand of de scan mislukte) en 🟦 **geaccepteerd**. Ook een CVE die nergens voorkomt kun je zo opzoeken.
- **Tabblad 📦 Software**: elk programma over al je servers. Per **besturingssysteem** zie je de versies, op welke servers ze staan, de open CVE's per versie en **veilig vanaf**: de versie waarin alle open CVE's van dat programma opgelost zijn. Versies worden per besturingssysteem vergeleken, omdat Debian, Ubuntu en Rocky reparaties in hun eigen versienummer zetten. Standaard alleen programma's met open CVE's; met **Alle software** zie je alles. Filters: 🌐 bereikbaar, ⚠️ actief misbruikt en ↕ versies lopen uiteen. Met ⬆ werk je een server meteen bij.
- **⤓ CSV voor Excel**: alle open kwetsbaarheden (één regel per server, pakket en CVE, met ernst, CVSS, actief misbruikt, kans op misbruik, bereikbaar, opgelost in en risico), het software-overzicht en per CVE de lijst met servers. Met puntkomma's en UTF-8, zodat Excel het meteen goed opent; cellen die met `=`, `+`, `-` of `@` beginnen worden nooit een formule.

## 1.247.5 – 2026-11-12
### Opgelost
Alle checktypes nagelopen in het checkformulier (nieuw, bewerken en opslaan, op servers met en zonder agent):
- **Keuzelijsten weg bij checks (services, processen, certificaten …)**: de ⓘ-veldhulp (1.241.0) nam ook de uitlegregel onder *Type* over, die het formulier bij elk type opnieuw invult. Daardoor liep het formulier bij elke wissel van type vast, nog vóór de lijsten met services, processen, certificaten en containers. De uitleg per type staat er nu weer, en de lijsten verschijnen weer.
- **Databasecheck kon niet bewerkt worden**: een bestaande database-check (MariaDB/MySQL/PostgreSQL) opende niet meer.
- **Na *Database → in een container* naar een ander type**: er bleef een verborgen verplicht veld staan, waardoor opslaan niets deed.
- **Check *Verkeer* kon niet opgeslagen worden**: het type ontbrak in de database, en het doel was verplicht terwijl leeg (= het adres van de server) mag.

## 1.247.4 – 2026-11-12
### Opgelost
- **E-mailbeveiliging: ↻ Nu checken zoekt echt opnieuw op**: de check onthoudt de DNS-uitkomst 3 uur. *Nu checken* liet daardoor de oude uitkomst zien, ook als je net een record had toegevoegd (bv. TLS-RPT). Nu zoekt *Nu checken* alles opnieuw op (hooguit eens per minuut). Ook het opslaan van de check begint opnieuw.

## 1.247.3 – 2026-11-12
### Opgelost
- **E-mailbeveiliging: *Data too long for column 'options'***: werd de DKIM-sleutel gevonden (bijvoorbeeld na het invullen van de selector), dan paste de opgeslagen uitkomst niet meer in de database en bleef de check *onbekend*. De ruimte voor instellingen van een check is nu groter, en van de DKIM-sleutel onthoudt RzSense alleen nog de lengte.

## 1.247.2 – 2026-11-12
### Opgelost
- **E-mailbeveiliging toonde de score in dagen**: in het venster van de check stond *Huidige waarde 86 dagen*. Dat is de score; die staat er nu als **86/100**.

## 1.247.1 – 2026-11-12
### Opgelost
- **E-mailbeveiliging bleef *onbekend* bij een servernaam**: vulde je de naam van de mailserver in (bv. `mail.voorbeeld.nl`) in plaats van het domein, dan zocht RzSense de e-mailrecords op die servernaam. Die heeft meestal alleen een IP-adres, dus volgde *Kon … niet opzoeken in DNS*. RzSense controleert nu het domein erboven (bv. `voorbeeld.nl`) en zegt dat in het bericht. Staat *STARTTLS* aan, dan wordt de mailserver die je invulde zelf getest in plaats van de eerste MX.

## 1.247.0 – 2026-11-12
### Nieuw
- **Rechten op de server** (Agent Manager): een nieuwe groep met alles wat op een server als root kan gebeuren, bij elkaar:
  - **Commando-checks**: stond eerst onder *Beveiliging*. De regel zegt meteen hoe het staat (*uit*, *als nobody* of *als root*); bij **als root** staat er een waarschuwing. Een eigen keuze voor de server krijgt *eigen* met **↺ Terug naar algemeen**.
  - **Tijdelijk sudo**: stond eerst onder *Bescherming*.
- **Uitleg** bij de groep en bij beide onderdelen (*Meer info*): wat ze doen, hoe ze werken, het verschil (bij commando-checks voert de agent een commando uit RzSense uit; bij tijdelijk sudo voert RzSense niets uit en krijgt een persoon even sudo), wat verder als root draait (zelf herstellen, updates installeren, diagnose voor AI-advies, zonder eigen commando's) en hoe je het op de server zelf altijd uitzet (`COMMANDS=0`, `SUDO_JIT=0`, `HEAL=0`).

## 1.246.0 – 2026-11-12
### Nieuw
- **Agent Manager overzichtelijker**: de kaarten zijn vervangen door een **lijst in groepen** (Verbinding en agent, Bescherming, Updates, Meldingen, Logs, SNMP). Elke regel heeft een icoon, de naam en in één zin hoe het nu staat. Klik op een regel om hem open te klappen en in te stellen; er is steeds één tegelijk open. Alle schakelaars en knoppen zijn dezelfde gebleven.
- **Eigen instelling zichtbaar**: wijkt deze server af van de algemene instelling (interval, versleuteling, vastzetten, IP-slot, https, SNMP), dan staat er *eigen* achter de regel, met **↺ Terug naar algemeen**.
- **Aandacht eerst**: een onderdeel dat aandacht vraagt (geen eigen sleutel, logbron met een fout, ransomware-alarm, onbekende programma's, beveiligingsupdates of herstart nodig, actief tijdelijk sudo) krijgt een oranje stip en staat bovenaan zijn groep.
- **Alleen wat past**: onderdelen die niet bij de server passen (SNMP zonder SNMP, ransomware en sudo op Home Assistant, agentonderdelen bij een apparaat zonder agent) staan onder **Meer tonen**.
- **Samengevoegd**: *Onderhoud* en *Installeren of opnieuw koppelen* zijn één onderdeel: **Koppelen en installeren**. De **Verbindingscontrole** is standaard ingeklapt (het aantal aandachtspunten blijft zichtbaar), omdat de punten nu ook in de lijst terugkomen.

## 1.245.2 – 2026-11-12
### Opgelost
- **Thema @S overal**: het **Command center** en onderdelen van IDS (Live, Aanvalskaart, isolatie, kopjes) hadden in @S nog de Neo-look: blauwe kaarten met een verloop en gekleurde randen, koppen in cyaan hoofdletters en gloed. In @S zijn ze nu effen (donkergrijs op zwart, of wit op lichtgrijs), met kopjes in gewone letters en zonder gloed of draaiende ring, in licht en donker. Neo, Standaard en Liquid Glass blijven zoals ze waren.

## 1.245.1 – 2026-11-12
### Opgelost
- **Accountmenu afgeknipt in het thema @S**: het menu (je naam linksonder) werd rechts afgesneden, zodat de keuzes voor lay-out, thema en licht/donker maar half te zien waren. Het menu is nu helemaal zichtbaar en iets breder, zodat de vier thema's op één regel passen.

## 1.245.0 – 2026-11-11
### Nieuw
- **Thema Neo**: de Command-center-look (diep blauw, cyaan accent, gloeiende bovenranden, techletter voor getallen) is terug als vierde thema, naast Standaard, @S en Liquid Glass. Te kiezen bij **Mijn account → Weergave → Thema** of in het accountmenu, met elke lay-out en in licht en donker.

## 1.244.0 – 2026-11-11
### Nieuw
- **Lay-out en thema los van elkaar**: de **lay-out** bepaalt hoe de pagina's zijn opgebouwd (Blox, L1nes, Compact of CC), het **thema** hoe ze eruitzien (**Standaard**, **@S** of **Liquid Glass**). Elke lay-out werkt met elk thema, en elk thema in licht, donker of automatisch.
  - Kiezen bij **Mijn account → Weergave** (Lay-out, Thema, Licht/donker) of in het **accountmenu**.
  - **Liquid Glass** is nu een thema in plaats van een schakelaar. Had je hem aan staan, dan is dat vanzelf je thema geworden. *Levendige kleuren* staat er alleen bij als Liquid Glass gekozen is.
  - **Licht/donker** kies je nu ook in Mijn account (eerder alleen in het accountmenu).

### Veranderd
- De lay-out **CC** bepaalt alleen nog de opbouw (raster van versleepbare kaarten). De eigen neon-look van CC (cyaan, techletter, gloeiende randen) is weg; het uiterlijk komt van het gekozen thema.

## 1.243.1 – 2026-11-11
### Opgelost
- **Thema @S overal**: ook het blok *Servers in isolatie* (rood getinte kaart zonder gloed, gewone letters, aftellen in het rood), de **RzSense-kern** (ronde meters zonder gloed en techletter) en het actieve item in het **beheermenu** van Instellingen en Mijn account (rustig grijs, zoals de zijbalk) volgen nu de Apple-stijl. In de standaardstijl verandert niets.

## 1.243.0 – 2026-11-11
### Nieuw
- **Thema @S**: een nieuwe stijl in de stijl van Apple. Rustig en licht: de systeemletter (SF op een Mac of iPhone), een grijze achtergrond met witte kaarten zonder randen, zachte schaduw en één accentkleur. Segmenten, schakelaars (groen als ze aan staan), velden, vensters en menu's zoals op macOS en iOS; de zijbalk wordt een doorschijnend paneel.
  - Kiezen bij **Mijn account → Weergave → Stijl** (*Standaard* of *@S*) of in het **accountmenu** (✦ Stijl). Per account, dus ook op je andere apparaten.
  - Licht, donker en automatisch blijven werken; de lay-outs (Blox, L1nes, Compact, CC) en Liquid Glass ook.

## 1.242.0 – 2026-11-11
### Nieuw
- **Uitleg overal**: elke kaart, elk tabblad en de belangrijkste vensters hebben nu een korte uitleg met **Meer info** (*Wat het doet*, *Zo stel je het in*, *Goed om te weten*).
  - **Instellingen**: Alarmgedrag, IDS: aanvallers en verkeer, IDS: servers, Slim: overige instellingen, RzSense bijwerken, Standaardinstellingen (agents), Opslag, Toegang, Server en PHP, Systeemcheck, Cron, Gebruik van de database, Prestaties en PHP-fouten.
  - **Mijn account**: Gegevens, Wachtwoord wijzigen, Tweestapsverificatie, Van buiten en passkeys, Ingelogde apparaten en Mijn laatste logins.
  - **Pagina's en tabbladen**: Monitoring, Meldingen, Incidenten, Analyse, Logs, Netwerk (Apparaten, Ontdekken, Overzicht), IDS (Incidenten, Toegang, Programma's, Jagen, Bescherming) en Kwetsbaarheden (Kwetsbaarheden, Updates, Datalekken).
  - **Vensters**: IP blokkeren, Op de whitelist zetten, Updates instellen voor meerdere servers, interval/melden/onderhoud voor meerdere checks, Programma blokkeren of toestaan en Tijdelijk sudo.

## 1.241.0 – 2026-11-11
### Nieuw
- **ⓘ bij de velden**: tik op ⓘ naast een veld en je ziet wat het doet, in welke eenheid, het bereik, wat 0 of leeg betekent en de **aanbevolen waarde**, met een knop **Gebruiken**. Werkt ook op een telefoon (tikken in plaats van met de muis erboven hangen).
  - Voor ruim 50 instellingen met getallen (alarmgedrag, AI, IDS, inlogbeveiliging, logs, internet, bewaren) en in vensters (heartbeat, commando-checks, databasecheck).
  - Naast grote getallen staat wat ze betekenen, bv. *1440 minuten ≈ 1 dag* of *730 dagen ≈ 2 jaar*.
  - Lange toelichtingen boven een veld en uitleg die alleen met de muis zichtbaar was, staan nu achter dezelfde ⓘ; de oude ⓘ (alleen met de muis) is vervangen.
- **Zelfde eenheid voor leerperiodes**: de basismeting van het IDS staat nu in **dagen**, net als de leerperiode van afwijkingen en onbekende programma's. Je instelling blijft gelijk (24 uur = 1 dag).

### Opgelost
- Test: de Analyse-adviezen worden niet meer uit een cache van een eerdere testrun gehaald.

## 1.240.0 – 2026-11-11
### Nieuw
- **Keuzelijsten uit je netwerk**: velden voor een adres bieden nu een lijst met wat RzSense al kent: de apparaten uit de netwerkscan en je servers (met hun naam). Zelf typen blijft gewoon kunnen.
  - **Server toevoegen → adres**, **check → doel** (bij ping en TCP) en **check → DNS-server** (ook je AdGuard Home).
  - **UniFi-controller** (`https://…`), **Ollama** (`http://…:11434`, ook *deze server*) en **AdGuard Home** (`http://…:3000`, als slim lijstveld met chipjes).

## 1.239.0 – 2026-11-11
### Nieuw
- **Slimme invulvelden**: lijsten met IP-adressen, accounts, e-mailadressen of domeinen kies je nu uit wat RzSense al weet, of je typt zelf. Na elke waarde komt er weer een leeg veld, en een ongeldige waarde wordt meteen rood.
  - **REST API → Alleen vanaf**: kies *🏠 Lokale netwerken (gekoppeld)*, een adres van de whitelist of je huidige IP. "Gekoppeld" betekent: pas je je netwerken aan bij *Toegang*, dan verandert dit vanzelf mee.
  - **IDS → Logins negeren**: dezelfde keuze, plus accounts van de whitelist en gebruikers.
  - **E-mail → Ontvanger(s)**, **ontvangers per rapport** en **Datalekken → e-mailadressen**: kiezen uit de e-mailadressen van gebruikers.
  - **Datalekken → domein** en **AdGuard → Nooit blokkeren**: kiezen uit je eigen domeinen (van de adressen van RzSense en de afzender).
  - **Whitelist → zelf invullen**: een keuzelijst per soort (gebruikers van RzSense, honeypot-namen, apparaten en servers).
  - **Blokkeren**: een waarschuwing als het adres in je eigen netwerk of op de whitelist staat.
- **AdGuard-blokkadelijst**: nooit blokkeren geldt nu voor alle adressen van RzSense (ook de externe URL en het beheeradres), niet alleen de basis-URL.
### Opgelost
- Ongeldige waarden worden bij het opslaan gemeld in plaats van stil opgeslagen of weggegooid: *Alleen vanaf* van de REST API, *Logins negeren*, het UniFi-adres, de AdGuard-adressen en de domeinlijsten van AdGuard.

## 1.238.1 – 2026-11-11
### Opgelost
- **Snapshot bij updates is weg** (op verzoek: hij werkte alleen met ZFS, snapper of btrfs en voegde nu niets toe). De schakelaar staat niet meer in de Agent Manager, bij *Meerdere servers instellen* en bij *Nu bijwerken*. Home Assistant maakt via de Supervisor nog wel zelf een back-up vooraf; de snapshot bij een ransomware-alarm blijft ook.
- Nieuwe agent 1.95.1.

## 1.238.0 – 2026-11-11
### Nieuw
- **Updates voor meerdere servers tegelijk instellen** (*Kwetsbaarheden → 🩹 Updates → ⚙️ Meerdere servers instellen…*): vink servers aan (of niets voor alle servers) en kies in één keer hoe ze bijwerken: *elke dag om een tijd, gespreid* (de eerste bv. om 03:00, daarna elke server 10, 20, 30 of 60 minuten later, zodat ze nooit allemaal tegelijk herstarten), *in het onderhoudsvenster van elke server* of *met de hand*, met alleen beveiligingsupdates of alles en een snapshot. Eerst een **voorbeeld** met per server de tijd. Home Assistant gaat als laatste en altijd met snapshot; de RzSense-server zelf en TrueNAS blijven met de hand. Elke wijziging staat in het Logboek en is terug te zetten.

## 1.237.0 – 2026-11-11
### Nieuw
Opgeruimd onder de motorkap (geen nieuwe knoppen):
- **"RzSense zelf"** is overal hetzelfde: het IDS, de netwerkscan en de DNS-controle gebruiken één lijst met de adressen van RzSense (basis-URL, de naam van de server, het adres van de webserver én nu ook de netwerkkaarten). Zo blokkeert het IDS RzSense nooit, ook niet via een tweede netwerkkaart. Wat een privé-adres is, staat op één plek.
- **"Al gemeld"** (trends, datalimiet van internet, AI-budget en tegoed, NIS2-termijnen) gaat op één manier en wordt opgeslagen vóór het versturen: geen dubbele meldingen meer als er halverwege iets misgaat.
- **Limieten** ("hooguit 10 keer per uur", nu bij *Verstuur naar mij*) op één manier, in één tabel.
- Nieuwe agent 1.95.0: zuiniger met `ss` en het opzoeken van pakketten.

## 1.236.0 – 2026-11-11
### Nieuw
Opgeruimd: wat op twee plekken stond, staat nu op één.
- **Beschermingen**: aan/uit en ⚙️ Drempels staan op de kaarten van *IDS → 🛡️ Bescherming* zelf; de aparte pagina *Instellingen → IDS → Beschermingen* is weg (oude links komen op IDS → Bescherming).
- **Regels**: alleen nog bij *Instellingen → IDS → Endpoint-bewaking → Regels en uitzonderingen* (met de treffers); het tabblad *IDS → 🔏 Regels* is weg. Eén tabblad minder in de IDS-balk.
- **Whitelist** staat op *IDS → ⛔ Blokkades*, onder de blokkades (was *Instellingen → IDS → Netwerk en aanvallers → Whitelist*).
- **Status en functies** zijn één pagina met twee tabbladen (*Instellingen → Overzicht*).
- **Updates** en **Programma's** in de beheerportal tonen alleen nog een samenvatting met een link naar de pagina waar je per server kijkt en instelt (de tabellen waren dubbel).
- **Bewaren**: hoe lang logs van je servers bewaard blijven, staat nu bij *Database → Opslag*, naast de andere bewaartermijnen.
- Op *IDS → Incidenten* staat een knop naar **Alle incidenten** (ook monitoring en kwetsbaarheden).

## 1.235.0 – 2026-11-11
### Nieuw
- **Eén Logboek** (*Instellingen → Systeem → Logboek*): het **Wijzigingslogboek** en het aparte actielogboek van beheerders staan nu in het Logboek. Je ziet alles op één plek: wat de agent, RzSense en beheerders deden, en elke wijziging aan instellingen, servers, checks en sjablonen. **↩ Terugzetten** staat op de regel zelf. Nieuwe onderdelen om op te filteren: *🛠️ RzSense-instellingen* en *🧑‍💼 Beheer* (API-sleutels, blokkades, apparaten, passkeys …). Eén bewaartermijn voor alles. Bij de update gaat het oude actielogboek mee; oude links naar het Wijzigingslogboek komen hier uit.
### Opgelost
- **Meldingen versturen gaat via één route** (push, e-mail, Home Assistant-webhook), in plaats van negen losse kopieën die uit elkaar liepen. Daardoor nu overal hetzelfde: *e-mail alleen als push mislukt*, het filter *Home Assistant: alleen critical en herstel*, de tijd en de link naar RzSense in de e-mail, en een **link naar RzSense in elke pushmelding** (ook bij systeem-, info- en logmeldingen).
- Isoleren en gebruikers vergrendelen kwamen twee keer in de logboeken.

## 1.234.2 – 2026-11-11
### Opgelost
Fouten die ontstonden doordat dezelfde code op meerdere plekken stond:
- **"Nu versturen" van het IDS-weekoverzicht en het maandrapport** gaat nu via *Rapporten*: met de eigen ontvangers, push en een regel in het logboek. De oude, niet meer gebruikte verstuurroutines zijn weg.
- **E-mail alleen als Pushover mislukt** (*Meldingen → Kanalen*) gold niet voor beveiligingsmeldingen (niet-geautoriseerde verbinding); nu wel.
- In de e-mail van een systeemmelding stond "Tijd:" altijd in het Nederlands.
- **Export/import** nam de IP-adressen van de oude RzSense mee; de nieuwe server zag verkeer van die adressen dan als "RzSense zelf". Welke instellingen geheim zijn, door RzSense zelf worden bijgehouden of bij deze installatie horen, staat nu op één plek.
- Bij logmeldingen komt alleen nog een echt IP-adres in de melding (zoals sinds 1.223.3 bij de rest).
- **E-mailadressen** worden overal op dezelfde manier gecontroleerd. *Ontvanger(s)* bij *Instellingen → E-mail* wordt nu bij opslaan gecontroleerd (een typfout bleek eerst pas bij de eerste melding).
- Het oude losse instellingsveld voor het maandrapport is weg; *Rapporten* is de enige plek.

## 1.234.1 – 2026-11-11
### Opgelost
- **IDS-tabbladen zonder schuifbalk** en in een logische volgorde: eerst waar je iets doet, van belangrijk naar minder belangrijk (*Incidenten · Blokkades · Programma's · Jagen · Regels*), dan wat je bekijkt (*Afwijkingen · Bescherming · Toegang · Live · Aanvalskaart · MITRE*), met een scheiding ertussen. Op een breed scherm staat alles op één regel; past dat niet, dan acties op de eerste en informatie op de tweede regel. Op de telefoon veeg je door de tabbladen (zonder balk, de rand vervaagt). Ook de andere tabbalken tonen geen schuifbalk meer.

## 1.234.0 – 2026-11-10
### Nieuw
- **NIS2-rapport automatisch versturen** (*Instellingen → Rapporten → 🇪🇺 NIS2-overzicht*): de tien maatregelen met wat RzSense ziet en je notities, de meldtermijnen van significante incidenten en de disclaimer, als HTML-mail (push: een korte samenvatting). Standaard **elk kwartaal**; met eigen ontvangers, bijvoorbeeld je directie of adviseur. Ook als onderdeel van het Maandoverzicht te kiezen. Staat het NIS2-overzicht uit, dan wordt het niet verstuurd.
- **Elk kwartaal** als keuze bij de rapporten (naast elke week en elke maand): in januari, april, juli en oktober op de gekozen dag, over het vorige kwartaal.

## 1.233.0 – 2026-11-10
### Nieuw
- **Ontvangers per rapport** (*Instellingen → Rapporten*): een beheerder geeft bij elk rapport eigen e-mailadressen op (komma ertussen, maximaal 20). Het automatische rapport en *Nu versturen* gaan dan naar die adressen; met **Ook naar de algemene ontvangers** ook naar de ontvangers bij *Instellingen → E-mail*. Leeg = de algemene ontvangers, zoals voorheen. Gebruikers zien de adressen niet.
- **Verstuur naar mij** (was *Naar mij*): beheerders en gebruikers sturen een rapport naar het adres bij *Mijn account*, hooguit 10 keer per uur per account.
- Elke verzending van een rapport (wie, welk rapport, naar welke adressen) staat in het logboek; een wijziging van de ontvangers in het wijzigingslogboek.

## 1.232.2 – 2026-11-10
### Opgelost
- **Links met het externe adres**: rapporten (de voettekst), meldingen (Pushover, ntfy, e-mail, webhooks), de bevestig-link, IDS- en beveiligingsmeldingen, logmeldingen, MQTT (*configuratie-URL* in Home Assistant), de link voor wachtwoordherstel en de noodlink gebruiken nu de **externe URL** (*Instellingen → Database en server → Server en PHP*). Is die leeg, dan het beheeradres (https), en anders de basis-URL zoals voorheen. Agents en de AdGuard-blokkadelijst (alleen in je eigen netwerk) blijven het lokale adres gebruiken.
- De link naar de AdGuard-blokkadelijst gebruikte de basis-URL niet (alleen het adres in de browser).

## 1.232.1 – 2026-11-10
### Opgelost
- Een controle in de code van de hardening-score opgeschoond (geen verandering in wat je ziet).

## 1.232.0 – 2026-11-10
### Nieuw
- **NIS2-overzicht** (*Instellingen → Overzicht → NIS2*): een hulpmiddel bij de zorgplicht uit de NIS2-richtlijn (Cyberbeveiligingswet).
  - De **tien maatregelen** uit artikel 21 (a–j), elk met wat RzSense er zelf van ziet (IDS, back-ups, kwetsbaarheden, updates, hardening, 2FA, https, logboek …) en een **eigen notitie** (beleid, afspraken met leveranciers, training). Een maatregel kun je ook zelf als geregeld markeren;
  - **meldplicht**: markeer een incident als *significant*; RzSense telt af naar de **vroegtijdige waarschuwing (24 uur)**, de **incidentmelding (72 uur)** en het **eindverslag (een maand)**, geeft een melding als een termijn dichtbij komt of verlopen is (*Systeemmeldingen → NIS2*), en je vinkt aan wat je verstuurd hebt;
  - een **NIS2-rapport** om af te drukken als PDF;
  - geen juridisch advies en geen certificering: het laat zien wat RzSense technisch ziet. Aan/uit bij *Overzicht → Functies*.
- **CIS-hardening** (**nieuwe agent 1.94.0**): de hardening-score per server heeft **25 extra controles** uit de CIS Benchmarks voor Linux (SSH, rechten, wachtwoordbeleid, kernel, audit, tijd, oude diensten …), met per punt uitleg, het commando om het te controleren en hoe je het dichtzet. In het venster staan de punten nu **per CIS-hoofdstuk**. Een tweede account met UID 0 erbij is een critical incident.
- Nieuwe agent 1.94.0.

## 1.231.0 – 2026-11-10
### Nieuw
- **Tijdelijk sudo** (**nieuwe agent 1.93.0**): geef een gebruiker op één server voor korte tijd sudo, in plaats van altijd.
  - In de **Agent Manager** (kaart 🔑 *Tijdelijk sudo*): gebruiker (met de gebruikers die eerder via SSH inlogden als voorstel), hoe lang (15 minuten tot 4 uur, standaard 30) en waarom. Bevestigen met je **wachtwoord** en, als je die hebt, je **2FA-code**;
  - de agent zet een eigen, door visudo gecontroleerd bestand in /etc/sudoers.d en haalt het vanzelf weer weg; **intrekken** kan altijd. Root kan niet;
  - overzicht van alle aanvragen bij **Instellingen → Beveiliging → Tijdelijk sudo** (daar ook aan/uit en de maximale duur). Alles in het logboek.
- **AdGuard-blokkadelijst**: RzSense maakt een filterlijst voor AdGuard Home met de malwaredomeinen uit de dreigingsinformatie (URLhaus, ThreatFox), je bewaakte domeinen en eigen domeinen, via een geheime URL (alleen vanaf het lokale netwerk). Met één knop toegevoegd aan je AdGuard. *Instellingen → IDS → Dreigingsinformatie → AdGuard-blokkadelijst* (standaard uit).
- **Nieuw geregistreerde domeinen**: vraagt een apparaat een domein op dat jonger is dan 30 dagen (via RDAP), dan krijg je een warning: phishing en malware gebruiken vaak gloednieuwe domeinen. Elk hoofddomein wordt één keer opgezocht. Standaard uit, omdat de domeinnaam dan naar de registry gaat (*Instellingen → IDS → Dreigingsinformatie*).
- Alle drie aan/uit bij *Overzicht → Functies*. Nieuwe agent 1.93.0.

## 1.230.0 – 2026-11-10
### Nieuw
- **Updates installeren (patchbeheer)** (**nieuwe agent 1.92.0**), voortgebouwd op *pakketten bijwerken*:
  - nieuw tabblad **Kwetsbaarheden → 🩹 Updates**: per server hoeveel updates en beveiligingsupdates er klaarstaan, of een herstart nodig is, de lijst, en met één klik **🛡 Beveiligingsupdates** of **⬆ Alles** installeren (met je bevestiging, en dezelfde voortgang als bij bijwerken);
  - per server in de **Agent Manager** (kaart 🩹 *Updates*): **wanneer** (met de hand, standaard; in het **vaste onderhoudsvenster** van die server; of **elke dag om een tijd**), **wat** (alleen beveiligingsupdates, standaard, of alles) en **eerst een snapshot** (standaard aan);
  - **Home Assistant** via de Supervisor: Core en add-ons, altijd met een back-up vooraf; het OS niet;
  - **nooit**: TrueNAS bijwerken met apt, automatisch bijwerken op de RzSense-server zelf, of herstarten;
  - aan/uit bij **Instellingen → Beveiliging → Updates** en *Overzicht → Functies*; alles (gevraagd, snapshot, uitkomst, overgeslagen) staat in het **logboek** van de server.
- Nieuwe agent 1.92.0.

## 1.229.1 – 2026-11-10
### Opgelost
- **Nieuwe agent 1.91.1**: blokkeren van programma's en jagen op vingerafdruk werken nu ook op servers met mawk (o.a. Debian).

## 1.229.0 – 2026-11-10
### Nieuw
- **Onbekende programma's** (**nieuwe agent 1.91.0**): RzSense houdt bij welke programma's er op je servers draaien, en laat het weten als er een onbekend programma bij komt.
  - Wat uit een pakket komt is goed. In de **leerperiode** (standaard 7 dagen na het eerste rapport van een server) geldt wat er draait als normaal; daarna geeft een programma zonder pakket een **warning-incident**, en de vingerafdruk gaat naar de dreigingsinformatie (bekende malware wordt critical). Een programma (zonder pakket) dat ineens een andere vingerafdruk heeft, valt ook op;
  - nieuw tabblad **IDS → 🧩 Programma's**: wat er draait per server, met filters; **toestaan** of **blokkeren** op vingerafdruk, pad of map, voor één server of alle servers, met een notitie. Toestaan sluit het incident;
  - een geblokkeerd programma dat draait = **critical incident**. Per server kun je de agent het laten **stoppen** (Agent Manager, kaart 🧩 *Programma's*; aanzetten vraagt je wachtwoord);
  - wachtwoorden in de opdrachtregel worden gemaskeerd voordat ze worden opgeslagen.
- **Jagen op sporen (IOC)**: nieuw tabblad **IDS → 🔎 Jagen**. Plak IP-adressen, domeinen, URL's, vingerafdrukken (sha256) of paden, bijvoorbeeld uit een waarschuwing van het NCSC (ook `1.2.3[.]4` en `hxxp://` werken).
  - RzSense zoekt ze in IDS-incidenten, SSH-logins en -pogingen, blokkades, inlogpogingen op RzSense, aanvallen op je websites, de endpoint-bewaking, de programma's per server en de logs, over de periode die je kiest;
  - met **ook op de servers** zoeken de agents (1.91.0) zelf naar de paden en vingerafdrukken; de uitkomst verschijnt bij de jacht, en een treffer is een critical incident;
  - **bewaken**: zet sporen op een lijst; elke 10 minuten vergelijkt RzSense wat er nieuw binnenkwam, een treffer is een critical incident;
  - eerdere jachten blijven 180 dagen bewaard.
- Beide aan/uit voor alles bij **Instellingen → IDS → Programma's** en **Jagen op sporen**, en bij *Overzicht → Functies*. Alles wat er gebeurt (gezien, toegestaan, geblokkeerd, gestopt, gezocht) staat in het **logboek** van de server.
- Nieuwe agent 1.91.0.

## 1.228.0 – 2026-11-10
### Nieuw
- **Ransomware herkennen** (**nieuwe agent 1.90.0**): RzSense ziet het als iemand bestanden in je shares aan het versleutelen is.
  - Per server in de **Agent Manager** (kaart 🧬 *Ransomware*): kies de mappen (de agent stelt je Samba-shares, NFS-exports, TrueNAS-shares en /home voor), en zet **lokaasbestanden**, **snapshot bij alarm** (standaard aan) en **processen stoppen** (standaard uit, met je wachtwoord) aan of uit;
  - de agent let op het lokaas, op heel veel wijzigingen tegelijk, op ransomware-extensies, losgeldbriefjes en versleutelde tekstbestanden; RzSense leert per map wat normaal is (7 dagen);
  - een sterk signaal wordt een **critical incident** met een pushbericht, met de snapshot en wat er gestopt werd; alleen heel veel wijzigingen (back-up?) een warning;
  - nieuwe pagina **Instellingen → IDS → Ransomware**: aan/uit voor alles, de ondergrens en een overzicht per server. Ook aan/uit bij *Overzicht → Functies*.

## 1.227.0 – 2026-11-10
### Nieuw
- **E-mailbeveiliging van je domein** (een keuze bij de **Domein-check**: *Wat controleren → ✉️ E-mailbeveiliging*): kan iemand mail versturen die van jouw domein lijkt te komen?
  - RzSense kijkt eens per 3 uur in DNS naar **SPF** (bestaat het, streng genoeg, niet meer dan 10 opzoekingen), **DMARC** (beleid, pct, rapporten), **DKIM** (de selectors die je opgeeft en de bekendste, met de sleutellengte), **MTA-STS** en **TLS-rapporten**, en optioneel of de mailserver **STARTTLS** doet;
  - per punt een oordeel, en in de popup het **DNS-record om te plakken** (📋 kopiëren). Geen SPF of DMARC = critical, DMARC op `p=none` of een korte DKIM-sleutel = warning;
  - een **domein zonder mail** (aanvinken, of geen MX) hoort `v=spf1 -all` en DMARC `p=reject` te hebben;
  - werkt DNS niet, dan wordt de check *onbekend* en niet *critical*.
- **End-of-life** (*🐞 Kwetsbaarheden → ⏳ Verouderd*): welk besturingssysteem en welke software geen updates meer krijgt, of binnenkort niet.
  - Uit de softwarelijst van de agents: Rocky, AlmaLinux, RHEL, Debian, Ubuntu, Alpine, Fedora, Proxmox VE …, en PHP, MariaDB, MySQL, PostgreSQL, nginx, Node.js, Python, Docker Engine, Redis en OpenSSL;
  - de einddatums komen eens per dag van **endoflife.date** (alleen productnamen gaan de deur uit);
  - besturingssysteem buiten ondersteuning = critical, binnen 90 dagen = warning; software uit de pakketbron van je distributie alleen ter info (die levert vaak nog beveiligingsupdates), met de **opvolger** erbij;
  - een ℹ️-melding 90 en 30 dagen vooraf en op de dag zelf (*Systeemmeldingen → End-of-life*), en een regel in het logboek van de server;
  - werkt ook als Kwetsbaarheden zelf uit staat.
- **Allebei aan en uit te zetten** in *Instellingen → Overzicht → Functies*, en op hun eigen pagina (*Beveiliging → E-mailbeveiliging*, *Beveiliging → Kwetsbaarheden → End-of-life*).

## 1.226.0 – 2026-11-10
### Nieuw
- **Logboek per server** (*Instellingen → Agents → Logboek*, en per server in de **Agent Manager**, kaart *Logboek*): alles wat er op een server gebeurde, per dag, met wie het deed (🧑 beheerder, 🤖 RzSense, 🖥️ agent) en of het lukte (✔/✘).
  - wat de **agent** zelf veranderde (firewall, EDR-regels; **nieuwe agent 1.89.0**);
  - wat **RzSense** deed: isoleren en opheffen, gebruikers vergrendelen, processen stoppen, zelf herstellen, pakketten bijwerken, onderdelen installeren, de agent bijwerken, met de uitkomst;
  - wat een **beheerder** aanpaste aan de server en zijn checks, met oud → nieuw. Instellingen in de Agent Manager (rapporteren, realtime, EDR, verbinding, commando-checks, logs, TrueNAS-firewall, token) staan nu ook in het **wijzigingslogboek** en zijn daar terug te zetten;
  - filteren op server, onderdeel, bron, periode en *alleen mislukt*, zoeken, en downloaden als **CSV**. Bewaren: standaard 1 jaar (instelbaar tot 10 jaar).
- **Functies aan en uit vanuit het overzicht** (*Instellingen → Overzicht → Functies*): bij functies met een gewone aan/uit-instelling (EDR, dreigingsinformatie, DNS-controle, Suricata, logs, …) een schakelaar in de kolom Status. Dit is ook de plek voor de nieuwe beschermingen die in de volgende versies komen.
- Wachtwoorden, tokens en sleutels komen nooit in het logboek.

## 1.225.1 – 2026-11-10
### Opgelost
- **Nieuwe agent 1.88.0**: de Home Assistant-add-on vraagt de statistieken per add-on (CPU, geheugen, netwerk) nog maar eens per 5 minuten op, met 4 tegelijk. Dat haalt het grootste deel van de regels `/addons/…/stats access` uit het Supervisor-log. Zelf aan te passen in de add-on (*Statistieken per add-on (minuten)*, 0 = uit); of een add-on draait, blijft elke minuut zichtbaar.

## 1.225.0 – 2026-11-10
### Nieuw
- **De code is opgesplitst in overzichtelijke onderdelen** (voor wie aan RzSense werkt; voor jou als gebruiker verandert er niets):
  - de interface (`app.js`, bijna 20.000 regels) staat nu in 12 modules in `public/assets/src/`, en wordt met `tools/build-js.sh` weer één bestand. De browser laadt dus nog steeds één bestand;
  - de API (`api.php`, 6.000 regels) is verdeeld over `src/api/`: hulpfuncties, de agents, inloggen, en de acties per onderwerp (monitoring, agents, sjablonen, toegang, EDR, account, IDS, systeem). `api.php` zelf doet nog alleen inloggen, rechten en CSRF;
  - CI controleert dat het gebouwde `app.js` klopt met de modules, en dat er geen twee functies of variabelen met dezelfde naam zijn (zo'n dubbele naam overschreef eerder ongemerkt een andere functie);
  - vensters ruimen hun eigen afhandelingen en controles op (sinds 1.224.4): een vaste werkwijze, beschreven in `CLAUDE.md`, zodat de fout met dubbele klikken niet terugkomt.

## 1.224.4 – 2026-11-10
### Opgelost
- **Klikken in vensters deden het soms dubbel, of voor een andere server**: open je de Agent Manager, het TrueNAS-overzicht of de beveiliging van een server een paar keer, dan stapelden de klikafhandelingen zich op. Eén klik op "Nieuw token" of "Bewaken" ging dan twee keer, of ook voor een server die je eerder had geopend. Nu ruimt elk nieuw venster de afhandelingen en de lopende controles van het vorige op.
- **Gegevens van een vorig venster** (koppelcode, EDR-status, testresultaat) komen niet meer in een ander venster terecht; na "Opnieuw testen" lopen de oude en de nieuwe test niet meer door elkaar.
- **Geen oudere gegevens over nieuwere**: kwam een trager antwoord van de server later binnen dan een nieuwer, dan liet het overzicht soms weer de oude stand zien (bv. een bevestigde check weer onbevestigd).
- **Aanvalskaart**: een filter dat je wijzigt terwijl de kaart nog laadt, gaat niet meer verloren.
- **RzSense-kern op de telefoon**: de meters bleven leeg (dubbele namen in de tekening); nu gevuld.
- **Zoeken op Monitoring** rekent pas na 200 ms stil typen opnieuw, niet bij elke toets.
- Toegankelijkheid: de tabbladen vertellen schermlezers welk tabblad actief is, het venster heeft een naam, en het sluitkruisje en de knoppen met alleen een pictogram (✎, 🗑) hebben een label.
- Schoonheidsfoutjes: namen met `&` of `<` stonden als `&amp;` in sommige venstertitels; "1 problemen" heet nu "1 probleem"; twee teksten bij de kanalen van een melding werden niet vertaald; vier ongebruikte functies weg; netjes commentaar bij de juiste functies.
- **CI controleert meer**: ook shellcheck en de JavaScript-syntax, vaste versies van Fedora (42) en Alpine (3.22) bij het testen van de agent, alleen-lezen-rechten voor de workflows, en de browser voor de tests uit de cache.
- **Nieuwe agent 1.87.1**: de Home Assistant-add-on draait nu op Alpine 3.22 (3.20 krijgt geen beveiligingsupdates meer).

## 1.224.3 – 2026-11-10
### Opgelost
- **Sneller en minder sloten bij veel metingen**: de tabellen met metingen en statuswissels krijgen een index op tijd, en oude rijen gaan in stukjes van 20.000 weg. Eerder liep RzSense elk uur de hele tabel door en zette die zolang op slot, zodat binnenkomende metingen moesten wachten. (Bij een grote database kan het bijwerken naar deze versie daarom even duren.)
- **Geen dubbel werk meer tussen cron en de agents**: een check die net door een agentrapport is beoordeeld, slaat cron nu over. Eerder kon dezelfde check twee keer verwerkt worden met verouderde tellers, met dubbele meetpunten of een tweede melding als gevolg.
- **Bijwerken van de database**: loopt het bijwerken al ergens anders (langer dan 30 seconden), dan begint een ander proces er niet tegelijk ook aan. Tijdstippen en tellers die cron intussen bijwerkt, worden daarna niet meer teruggezet.
- **Open IDS-incidenten blijven bewaard**: het opruimen gooide na de bewaartermijn ook incidenten weg die nog open stonden (en het gekoppelde incident ging dan ten onrechte op "afgehandeld"). Nu alleen afgehandelde, en gerekend vanaf de laatste keer gezien.
- **Fouten in cron zichtbaar**: een fout in een stap van cron staat nu bij *Instellingen → Prestaties en fouten* (eerder alleen op het scherm, en de crontab gooit dat weg). Elke opruimstap draait apart: één fout slaat de rest niet meer over. Ook het opruimen van de logs meldt een fout. Zo kwam meteen een oude fout boven: het opruimen van verlopen sessies faalde altijd in cron; dat is nu opgelost.
- **Het tweede deel van cron** (back-up, internet, dreigingsinformatie, kwetsbaarheden, analyse, incidenten) loopt niet meer twee keer tegelijk als een ronde langer dan een minuut duurt.
- **Ingehaalde metingen van een agent** (na een storing) komen nu ook in de uurgemiddelden, dus in de grafieken van een maand of langer.
- **Zomer- en wintertijd**: kent MariaDB de tijdzones (`mysql_tzinfo_to_sql /usr/share/zoneinfo | mysql mysql`), dan gebruikt RzSense nu de tijdzone zelf, zodat tijden rond de overgang niet meer een uur verschuiven.
- **SNMP**: start een switch opnieuw (32-bits tellers), dan geeft dat geen onmogelijk hoge snelheid en geen valse CRIT meer.
- Kleiner: transacties bij het bijwerken van blocklists, dreigingslijsten en de fabrikantenlijst worden bij een fout netjes teruggedraaid; de incidenten-synchronisatie doet veel minder query's; bewaren = 1 dag maakt de dagtotalen van gisteren niet meer kapot; het logboek van acties wordt na 2 jaar opgeruimd; ingehaalde metingen gebruiken dezelfde drempels als de check.

## 1.224.2 – 2026-11-10
### Opgelost
- **Nieuwe agent 1.87.0** (zie de changelog van de agent): bijwerken alleen met een geldige handtekening (ook het installatiescript, en nooit terug naar een oudere versie), geen sleutels of tokens meer zichtbaar in de proceslijst, een begrensde EDR-wachtrij, geen kapotte rapporten meer door tabs of kleurcodes in logregels, docker/podman met een tijdslimiet, en geen vaste bestandsnamen in `/tmp`. **Let op**: op servers met OpenSSL ouder dan 3.0 (bv. RHEL/Rocky 8) werkt de agent daarna alleen nog vanzelf bij met `UPDATE_OLD_OPENSSL=1` in `/etc/default/rzmon-agent`.
- De workflow die de agent ondertekent faalt nu echt als het pushen van de handtekeningen niet lukt (eerder kon hij groen worden zonder handtekeningen).

## 1.224.1 – 2026-11-10
### Opgelost (beveiliging)
- **Setup tijdens een databasestoring**: was de database even niet bereikbaar, dan stond de installatiepagina weer open, en kon iemand op je netwerk (of van buiten, achter een lokale reverse proxy) een eigen database in `config.php` zetten. Nu kan setup dan niets veranderen, behalve bij een nieuwe installatie (config.php jonger dan 2 uur) of vanaf de server zelf.
- **"Alleen van het lokale netwerk" achter een reverse proxy**: een verzoek via een proxy (X-Forwarded-For) telt alleen als lokaal als die proxy bij de vertrouwde proxy's staat. Dat geldt voor setup en voor heartbeats die alleen vanaf het LAN mogen.
- **Niets meer veranderen met een gewone link**: acties die iets wijzigen kunnen alleen nog met een POST en het CSRF-token; GET mag alleen voor een vaste lijst leesacties en downloads, en nooit vanaf een andere website. Daarvoor kon een kwaadaardige website bv. je meldregels aanpassen of je andere apparaten uitloggen (bij "onthoud mij" of automatisch inloggen op het LAN).
- **Noodlink**: de link wijst altijd naar het ingestelde beheeradres van RzSense, niet meer naar de hostnaam uit het verzoek (die kon de aanvrager zelf kiezen). Zonder beheeradres wordt er geen noodlink verstuurd.
- **E-mailadres en 2FA alleen met je wachtwoord**: het e-mailadres voor "wachtwoord vergeten" wijzigen, 2FA instellen en 2FA uitzetten vragen nu je wachtwoord (thuis: het woord). Het oude e-mailadres krijgt bericht als het verandert.
- **Heartbeat-adres** is in het venster van een check alleen nog zichtbaar voor beheerders (net als in de lijst).
- Kleinere verbeteringen: IPv4 in IPv6-schrijfwijze (`::ffff:a9fe:a9fe`) wordt nu overal herkend (o.a. de bescherming tegen metadata-adressen); inloggen duurt even lang voor een bestaande en een onbekende gebruikersnaam; in de CSV-export van logs kan een regel geen formule meer worden in een spreadsheet.

## 1.224.0 – 2026-11-10
### Nieuw
- **Analyse → Trends** (het eerste tabblad onder de adviezen): wat er over de laatste 90 dagen **langzaam verandert**, in vijf groepen:
  - **Hardware veroudert**: de looptijd van je UPS-accu bij dezelfde belasting (met een vervangdatum), de lading, SSD-slijtage, vervangen sectoren en de schijftemperatuur;
  - **Langzaam trager**: responstijden van HTTP-, TCP-, ping- en DNS-checks, en de internetsnelheid en -vertraging uit de snelheidstest;
  - **Capaciteit**: disks, geheugen (een geheugenlek), de database en de logs van RzSense zelf;
  - **Betrouwbaarheid**: storingen en wisselingen per week, de duur van een controleronde;
  - **Beveiliging en onderhoud**: aanvallen en mislukte logins per week, openstaande kwetsbaarheden en de hardening-score.
- Per trend een kaartje met de lijn, de trendlijn en de verwachting, de verandering per maand, een zin in gewone taal met wat je eraan doet, en **wanneer een grens geraakt wordt** (vol, versleten, te traag, onder 10 minuten looptijd). Bovenaan **Wat beweegt er**: de drie belangrijkste, en tellers voor *verkeerde kant op*, *verbeteren* en *stabiel*. Wat niet beweegt staat klein onderaan per groep.
- **Slim, geen ruis**: RzSense gebruikt een robuuste lijn (Theil-Sen), zodat nachtelijke back-ups, rustige weekenden en losse uitschieters niet meetellen. Iets heet pas een trend als de verandering groot genoeg is (per soort, bv. 10% trager of 1 °C per maand) én consequent.
- **Melding** (*Systeemmeldingen → Trend*) als een trend binnen 30 dagen een grens raakt, hooguit één keer per 14 dagen per trend. In te stellen bij *Instellingen → Alarmgedrag* (ook de kortste UPS-looptijd die nog goed is).
- **Maandrapport**: een blok *Wat beweegt er* met de drie belangrijkste trends.
- RzSense bewaart daarvoor elke dag een paar extra waarden (UPS-looptijd en -belasting, SSD-slijtage, grootte van database en logs, duur van een ronde, hardening-score). Trends van die waarden zie je na 14 dagen; de rest staat er meteen.

## 1.223.3 – 2026-11-10
### Opgelost
- **"Blokkeren" bij een melding met iets wat geen IP-adres is** (bv. een poortnummer als `2049`): de knop verschijnt nu alleen bij een echt IP-adres, en het venster weigert andere waarden. Daarvoor kon je per ongeluk een willekeurig IPv6-netwerk (`2049::/64`) blokkeren. Meldingen bewaren voortaan ook alleen een echt IP-adres.

## 1.223.2 – 2026-11-10
### Opgelost
- **Koppelingen: UniFi en AdGuard Home elk op een eigen pagina** (*Instellingen → Koppelingen → UniFi* en *→ AdGuard Home*), met per pagina een eigen testknop en uitleg in gewone taal: wat de koppeling doet, waar je het terugziet (Netwerk, verkeer, DPI, internetlijn, netwerkpaden; bij AdGuard ook Analyse en de DNS-controle van het IDS), wat weren doet, en per onderdeel (adres, site, account, API-sleutel, meerdere AdGuards, certificaat) hoe je het invult. De instellingen zelf zijn niet veranderd; oude links naar de gezamenlijke pagina gaan naar UniFi.

## 1.223.1 – 2026-11-10
### Opgelost
- **AI → Testen gaf "Ongeldig antwoord van server"** (vooral met Ollama): de test kon langer duren dan de webserver of reverse proxy toestaat (vaak 60 seconden). Die brak het verzoek dan af met een foutpagina in plaats van een antwoord. De test wacht nu hooguit 45 seconden en zegt dan in gewone taal wat er aan de hand is (bij Ollama: de eerste vraag laadt het model en duurt soms lang). Ook andere fouten tijdens de test komen nu als leesbare melding terug.
- **"Ongeldig antwoord van server" overal duidelijker**: krijgt RzSense een foutpagina terug, dan staat erbij of het verzoek te lang duurde (HTTP 502/503/504) of dat er een fout op de server was (HTTP 500, met de plek waar je de PHP-fouten ziet).

## 1.223.0 – 2026-11-10
### Nieuw
- **Slimme oordelen bij IDS-incidenten** (*lijkt echt* / *verdacht* / *lijkt onschuldig*), veel zuiniger met de AI:
  - **Per soort, niet per incident**: een incident krijgt een vingerafdruk (soort, regel en titel zonder IP-adressen, pid's en andere getallen). Hetzelfde soort incident op een andere server of een andere dag kost geen nieuwe AI-vraag.
  - **Eerst zonder AI**: jouw eigen keuze (👤), dan regels (⚙️: honeypot, reverse shell, webshell, inbraak, bekende aanvaller of whitelist volgens de dreigingsinformatie), dan een eerder oordeel over dezelfde soort (♻️). Alleen wat dan nog onzeker is, gaat naar de AI (🤖).
  - **Jouw keuze telt het zwaarst en leert mee**: *Dit is normaal* = voortaan onschuldig, *Nee, ik ken dit niet* = voortaan echt, en in het incidentvenster pas je het oordeel met één klik aan. Dat geldt meteen ook voor de andere open incidenten van die soort, en de AI overschrijft het nooit.
  - **Het oordeel blijft bij het incident** (niet meer maar 7 dagen), met de bron als icoon; in de tooltip staat de reden. Een AI-oordeel geldt 30 dagen voor die soort, het jouwe blijft.
  - **Plafond**: hooguit 20 AI-vragen per dag voor oordelen (instelbaar bij *Instellingen → AI*; 0 = alleen regels en eerdere oordelen), hooguit 3 per minuut, critical eerst. Daar staat ook een teller: AI-vragen, hergebruikt, via regels en van jou.
  - Oordelen die de AI al gaf, staan na de update bij de incidenten en worden onthouden.

## 1.222.2 – 2026-11-10
### Opgelost
- **Geheimen in commando's worden weggelakt** (endpoint-bewaking): headers zoals `X-Agent-Token`, `X-Agent-Key`, `Authorization`, `Cookie` en `X-Api-Key`, en `-u gebruiker:wachtwoord` of `--password=…`. Dat gebeurt vóór iets wordt bewaard, getoond, gemeld of naar de AI gaat. Ook de AI-filter lakt ze nu weg. Wat al bewaard was (gebeurtenissen, incidenten, AI-verzoeken), is bij de update opgeschoond.
- **De agent zelf is geen incident meer**: zijn `curl` naar RzSense (met het kenmerk van de eigen sleutel van die server, of zijn token) herkent RzSense nu als eigen proces, ook als de agent dat zelf niet doorhad (zoals op Proxmox). Open incidenten daarover zijn bij de update afgehandeld. Een nagemaakt commando met een ander kenmerk telt niet als eigen proces.

## 1.222.1 – 2026-11-10
### Opgelost
- **Tokens en wachtwoorden in adressen uit de weblogs worden weggelakt** (`?token=***`) vóór ze in een incident, een melding (Pushover, e-mail) of *Aanvallen per site* komen. Wat al bewaard was (incidenten, blokkades, meldingen, aanvallen per site), wordt bij de update schoongemaakt. Nieuwe agent 1.86.1: die lakt ze al weg vóór iets de server verlaat.
- **Extra logbestand zonder gebruikersnaam en verwijzer**: de twee regels voor `nginx.conf` (*Instellingen → IDS → Netwerk en aanvallers*) schrijven die niet meer op; RzSense heeft ze niet nodig. Had je de regels van 1.222.0 al gezet, vervang ze dan (de nieuwe staan er ingeklapt bij) en herstart SWAG.

## 1.222.0 – 2026-11-10
### Nieuw
- **Het hele pad van een webaanval** (*agent 1.86.0 nodig*). Nieuwe agent 1.86.0.
  - In een incident *Web: …* staat een extra blok **🛤️ Pad van de aanval**: **aanvaller → reverse proxy (bv. SWAG op RL01) → website → dienst erachter** (de container of een van je servers). Alle informatie die er al stond, blijft gewoon staan.
  - Met een **oordeel in gewone taal**: *Niet gelukt* (de proxy weigerde zelf), *Waarschijnlijk niet gelukt* (alleen foutcodes), of ⚠️ *Let op* als een verzoek een gewoon antwoord (2xx/3xx) kreeg.
  - **IDS → Overzicht: Aanvallen per site** (24 uur): per site de dienst erachter, het aantal verdachte verzoeken en IP's, wat het meest gevraagd werd, en het resultaat. Scans op je kale IP-adres staan apart.
  - **Instellingen → IDS → Netwerk en aanvallers**: per server welke proxy gevonden is (SWAG, Nginx Proxy Manager of nginx), welke log gelezen wordt en of de site erin staat. Voor SWAG en nginx staat de **uitleg om het extra logbestand aan te zetten** erbij (twee regels in `nginx.conf`, met een knop Kopiëren). Je bestaande log blijft zoals hij is, dus fail2ban blijft gewoon werken.
  - **Nginx Proxy Manager** werkt nu ook (met de site en de dienst, zonder iets in te stellen).
  - Zonder het extra logbestand (of met een oudere agent) zie je alleen *aanvaller → proxy*, met een tip hoe je het hele pad zichtbaar maakt.

## 1.221.3 – 2026-11-10
### Opgelost
- **"Web:" in plaats van "SWAG:"** bij het IDS: de aanvallen komen uit de **nginx-log van je reverse proxy** (SWAG, Nginx Proxy Manager of een gewone nginx), niet uit SWAG zelf. Incidenten en blokkades heten nu bijvoorbeeld *Web: aanvalspad /.env vanaf …* en *Web: scanner sqlmap*; de instelling heet *Reverse proxy / webserver (nginx-log)*. Bestaande incidenten en blokkades worden bij de update omgezet. Er verandert niets aan wat er herkend wordt, en alle instellingen blijven zoals ze waren.

## 1.221.2 – 2026-11-08
### Opgelost
- **Icoon bij bladwijzers en op het beginscherm** (Chrome, Android): een bladwijzer of snelkoppeling kreeg soms een leeg wereldbolletje of een grijze letter in plaats van het RzSense-logo.
  - De iconen staan nu in de hoofdmap (`/icon-192.png`, `/icon-512.png` …) in plaats van onder `/assets/icons/`, zodat een proxyregel die `/assets/` afschermt (zoals in de handleiding bij *Onzichtbaar van buiten*) ze niet meer tegenhoudt.
  - Chrome haalt het manifest nu mét je cookies op (`crossorigin="use-credentials"`); zonder cookies weigerde zo'n proxy het manifest.
  - Er is een `favicon.ico` voor bladwijzers en een groot icoon (192 px) voor snelkoppelingen; het manifest heeft een `id` en een SVG-icoon.
  - De iconen hebben het versienummer in hun adres, zodat Chrome een oud (leeg) icoon niet blijft gebruiken. De statuspagina heeft nu ook een icoon.
  - **Bestaande bladwijzer of snelkoppeling**: open RzSense één keer (Chrome werkt het icoon dan bij), of verwijder hem en voeg hem opnieuw toe. Op Android: snelkoppeling verwijderen en via ⋮ → *Toevoegen aan startscherm* opnieuw maken.

## 1.221.1 – 2026-11-08
### Opgelost
- **'Unknown column' na een update** (bijv. `logscan_req`, `logs_interval`): agents die net tijdens een update een rapport stuurden, kwamen al bij de nieuwe code terwijl de database nog niet was bijgewerkt. Nu werkt elk verzoek aan de API de database eerst bij (één proces tegelijk, met een slot), en het updatescript doet dat direct na het overschakelen.
- **Deadlock bij agentrapporten** (`Deadlock found … Anomaly.php`): als twee rapporten tegelijk binnenkwamen, brak MariaDB er soms één af en ging dat rapport verloren. Dat rapport wordt nu tot 3 keer opnieuw verwerkt (zonder iets dubbel te tellen), en een melding wordt daarbij niet twee keer gepusht.

## 1.221.0 – 2026-11-08
### Nieuw
- **Bijwerken veel sneller** (bij jou duurde een update bijna 3 minuten; nu naar verwachting zo'n 15–30 seconden):
  - **snelle back-up**: bij een update alleen instellingen, servers, checks, gebruikers en configuratie, zonder de grote geschiedenis, logs en gedownloade lijsten (die blijven bij herstellen gewoon staan). Verandert de nieuwe versie de opbouw van de database, dan maakt RzSense vanzelf een **volledige** back-up. Van de back-ups *voor update* blijven de laatste 5 staan;
  - eerst **ophalen**, dan de back-up, dan pas overschakelen: zo weet RzSense vóór de back-up wat er verandert;
  - **pakketten** (dnf) worden overgeslagen als de pakketlijst niet veranderd is en alles er nog staat;
  - **SELinux**: instellingen die al aan staan worden niet opnieuw (traag) vastgezet;
  - **php-fpm** wordt herladen in plaats van herstart (lopende verzoeken gaan door);
  - de **hulpdienst** wordt alleen opnieuw geïnstalleerd als er iets aan veranderd is, en er is geen extra testrun van alle checks;
  - na afloop staat in het venster en het logboek **hoe lang elke stap duurde** (*Controleren 0 s · Ophalen 2 s · Back-up 4 s · Installeren 9 s*), en het logboek eindigt met een korte samenvatting in plaats van de installatietekst.
- **Let op**: de update náár 1.221.0 gebruikt nog de oude, trage manier (die draait op de vorige versie). Vanaf de update daarna gaat het snel.

## 1.220.1 – 2026-11-08
### Opgelost
- **Logs: geen laadanimatie**: de pagina haalde eerst de lijst met bronnen op en begon pas daarna te zoeken, waardoor de laadanimatie al stopte voordat de regels er waren. Nu starten beide tegelijk: tijdens het zoeken loopt de animatie (met *Bronnen ✓ · Logregels …*), en de regels komen daarna binnen met dezelfde animatie als de andere pagina's, ook als het zoeken langer duurt.

## 1.220.0 – 2026-11-08
### Nieuw
- **mDS (telefoon): servers en apparaten per soort**: bovenaan knoppen *Alle · Servers · Netwerk · Opslag · Smart home* (met aantallen en een rood stipje bij een probleem), en de lijst in groepen met *✔ alles in orde* of *2 problemen*.
- **mDS: netwerk bij servers**: onder CPU, RAM en Disk een regel **Net** met het verkeer nu (↓ en ↑ in Mb/s); in het venster ook het verkeer van vandaag. Uit de verkeersmeting van de agent of de switch (het apparaat met hetzelfde IP-adres onder *Netwerk*).
- **mDS: ping bij apparaten zonder CPU/RAM/Disk** (switches, access points, printers): de pingtijd met staafjes van de laatste metingen, en *geen antwoord* in rood als hij niet reageert. In het venster de ping groot (nu, gemiddeld en hoogste over 24 uur), per uur en het pakketverlies.
- **IDS-pagina sneller**:
  - het **vorige beeld staat er meteen** (ook na herladen, in dit tabblad), met een dunne lopende lijn zolang hij bijwerkt; de allereerste keer grijze blokken in plaats van een lege pagina;
  - **Toegang** (logins) wordt op de achtergrond geladen en houdt de incidenten niet meer op;
  - van **afgehandelde incidenten ouder dan 2 dagen** alleen het begin van de omschrijving (het venster haalt de rest op): bij duizenden incidenten zo'n 3× minder gegevens;
  - **hardening, aanvallers van 24 uur en de telling per dag** worden een minuut bewaard;
  - **meten**: elk onderdeel staat bij *Instellingen → Prestaties en fouten* (*ids:incidenten*, *ids:hardening* …), en met de muis op de tijd rechtsboven zie je hoe lang het laden duurde.

### Opgelost
- **mDS: het venster van een server of check was doorzichtig** met glass aan, en de tabbalk viel eroverheen. Nu is het dicht en ligt het boven de tabbalk.

## 1.219.1 – 2026-11-08
### Opgelost
- **Afwijkingen: de leerperiode** liep na de overgang naar winter- of zomertijd een uur te lang of te kort, omdat 14 dagen als 14 × 24 uur werd geteld. Nu telt RzSense in kalenderdagen, zodat de leerperiode precies op dezelfde kloktijd eindigt (ook op de pagina *Afwijkingen*).

## 1.219.0 – 2026-11-08
### Nieuw
- **De RzSense-kern op Monitoring**: in plaats van de meters van "de zwaarste server" zie je nu hoe het gaat met **de server waar RzSense zelf op draait**:
  - een draaiende kern met het schild en één oordeel (*Gezond*, *Aandacht* of *Probleem*), de naam van de server en hoe lang hij aan staat;
  - **vier ronde meters** in de stijl van het logo: **CPU** (met load en cores), **RAM**, **Disk** (waar de database staat, met *vol over ~X dagen*) en **Cron** (hoe lang de laatste ronde duurde); oranje of rood als er iets is;
  - **klik op de kern** voor een paneel met het oordeel in één zin, CPU, geheugen, disk, database (grootte, groei, grootste tabellen), cron-ronde en PHP-fouten, en knoppen naar *Database en server* en *Prestaties en fouten*;
  - draait er een agent op dezelfde server, dan komen CPU en geheugen van de agent; anders meet RzSense ze zelf (in een container bij benadering, met ≈);
  - na het scrollen blijft een compacte versie bovenaan staan; op een telefoon staat hij onder de tellers, met de vier meters op één rij.
- **IDS → Live begrijpelijk gemaakt**:
  - **bovenaan een oordeel** (*Alles rustig* of *2 dingen vragen aandacht*), hoeveel er op hoeveel servers gezien is, en een staafje per uur van de laatste 24 uur (rood/oranje = met een treffer);
  - **de soorten met woorden en aantallen** (Processen, Verbindingen, Bestanden, Accounts en systeem, Containers); klik om alleen die soort te zien;
  - **Aandacht · Alles · Toegestaan** in plaats van vinkjes; standaard alleen wat aandacht vraagt;
  - **elke regel in gewone taal** (*root startte het programma bash*, *python3 maakte verbinding met …*), met een gekleurde streep, de soort, de server en een legenda;
  - **herhalingen samengevoegd** (*cron startte backup.sh* **48×**), ingedeeld in *Vandaag* / *Gisteren* en met een streep **nieuw sinds je laatste bezoek**;
  - **klik op een treffer** voor *Wat betekent dit?* (de uitleg van de regel), *Wat kun je doen?*, de knoppen **Bekijk incident**, **Proces stoppen**, **Dit is normaal** en **AI-advies**, en de technische details inklapbaar;
  - **Proces stoppen** kan alleen voor een proces dat de agent zelf meldde (pid en starttijd, hooguit een dag oud) en nooit voor iets van RzSense of de agent; de agent controleert eerst dat het nog hetzelfde proces is;
  - op een telefoon zijn het kaartjes.

## 1.218.1 – 2026-11-07
### Opgelost
- **De tellerbalk bovenaan** (Monitoring, Meldingen, IDS, Kwetsbaarheden) viel deels achter de achtergrond: hij stak buiten de ronde rand uit, de eerste teller was links afgesneden en bij scrollen schenen de kaarten erdoorheen. Nu staat hij binnen het kader met eigen ronde hoeken, en wordt hij bijna dicht met een schaduw zodra hij bovenaan blijft hangen.
- **Op een telefoon** is het één regel die je opzij schuift (met een vervaging rechts als er meer is), en zijn tellers op 0 alleen een klein grijs icoon.

## 1.218.0 – 2026-11-07
### Nieuw
- **Meldingskaart vernieuwd** (het paneel dat opent als je op een melding klikt):
  - **De kop klopt met wat er gebeurde**: vanzelf hersteld = groen *Hersteld na 1 min* met daarnaast *was Critical*.
  - **Eén leesbare regel bovenaan**: de waarde groot (bv. **CPU 79,6%**), de drempels en bij load hoeveel dat is van de cores (*load 6,72 op 4 cores (168%)*). Het bericht zonder technische voorvoegsels en zonder dubbele *(flapt: …)*; het volledige bericht staat inklapbaar eronder.
  - **Advies als een check flapt**: 3 of meer korte storingen (hooguit 10 min) → *Deze check slaat vaak kort aan*, met één knop voor *Pas melden na 3 metingen* of een *Slimme drempel*.
  - **De grafiek** toont de drempels als lijnen, de storing als gekleurd vlak, en *gemiddeld · hoogste · nu*.
  - **Eerdere keren**: een strookje met elke storing van de laatste 7 dagen, korte datums (*vandaag 14:53*) en elke regel klikbaar.
  - **Bezorging in woorden**: *Push ✓ · Home Assistant ✓*, of *stille uren: niet verstuurd*.
  - **Meer acties**: ook *Stil 1 uur* na herstel, *Melden na…* en 🤖 AI-advies (als dat aan staat).
  - **Op een telefoon een blad van onderaf** met een greepje: omlaag vegen sluit het; de knoppen staan onderaan binnen bereik.

## 1.217.1 – 2026-11-07
### Opgelost
- **Meldingspaneel**: op een computer altijd van glas (ook zonder Liquid Glass); op een telefoon of tablet helemaal dicht en over de volle breedte, zodat niets van de pagina erachter doorschijnt.

## 1.217.0 – 2026-11-07
### Nieuw
- **IDS-incidenten veel sneller**:
  - **Afhandelen reageert meteen**: de regel verdwijnt direct en het afhandelen gaat op de achtergrond, zonder dat de hele pagina opnieuw laadt (voorheen elke klik tot 5000 incidenten en 1,7 MB opnieuw ophalen). Lukt het niet, dan komt alles terug met een melding. Ook vanuit het incidentvenster.
  - **Een bundel in één keer**: *Alles afhandelen (48)* is één aanvraag in plaats van één per incident.
  - **Minder ophalen**: de pagina laadt de open incidenten en de laatste 2 dagen; ouder met *Ouder laden*. De grafiek en de staafjes per server komen uit tellingen (14 dagen), en *wat RzSense deed* wordt alleen voor open en recente incidenten uitgerekend.
  - **Minder tekenen**: een dichte dag wordt pas opgebouwd als je hem openklapt, en een dag toont eerst 60 regels met *Meer tonen* voor de rest.
  - Een nieuwe index in de database, zodat open incidenten snel gevonden worden (gaat vanzelf bij het bijwerken).
- **Meerdere incidenten kiezen**: vink regels aan (op de computer verschijnt het vakje als je over de regel gaat) en handel ze in één keer af, of markeer ze als normaal, via de balk bovenaan.
- **Alles van deze server afhandelen**: een knop op de kaart van een server met open incidenten.
- **Komt vaak terug**: bovenaan de open incidenten een voorstel voor wat steeds terugkomt (zelfde melding op dezelfde server, 10× of vaker), met *Dit is normaal* of *Afhandelen*. Dan meldt het IDS het voortaan niet meer.

## 1.216.0 – 2026-11-07
### Nieuw
- **Zijbalk vernieuwd**:
  - onder het logo een **levend statuslampje**: rood met het aantal open problemen bij critical, oranje bij alleen warnings, groen met *Alles in orde*; klik erop voor Monitoring;
  - de slogan staat alleen nog op de inlogpagina, het versienummer in het accountmenu (met *wat is er nieuw?*);
  - de actieve knop heeft een dun cyaan streepje en een lichte achtergrond; de tellers staan rechts in de rij;
  - account, zoeken en inklappen staan onderaan op één rij;
  - ingeklapt: de tellers blijven op de iconen en een tooltip toont de naam en het aantal;
  - op een telefoon een opgeruimde kop (lampje met aantal) en *Monitor* in de onderbalk.
- **Paginakop**: bovenaan elke pagina een altijd klikbaar pad (bv. *Start › Monitoring › Containers* of *Start › Instellingen › Meldingen › Kanalen*), een grote titel en op Monitoring een korte samenvatting (*26 checks · 8 servers · 18 open*) met rechts het live-lampje. Filters die aan staan, staan er als wegklikbare labels naast. Ook op een telefoon.
- **Liquid Glass is rustiger**: de achtergrond in één kleurfamilie (blauw) en zachter, het glas versterkt de kleuren niet meer, de zijbalk is neutraal rookglas en de glans is matter. Wil je het oude, kleurrijke glas terug, zet dan bij je account *Levendige kleuren* aan.
- Kaarten met een probleem hebben een dun lijntje bovenaan in plaats van een volle rode rand; de subtabbladen van Monitoring hebben lijn-iconen in plaats van emoji.

## 1.215.0 – 2026-11-07
### Nieuw
- **Bewegende achtergrond op de inlogpagina** (HUD-raster): een lichtgevend raster schuift onder een gloeiende horizon naar je toe, een scanbalk zwaait over het scherm, stofdeeltjes stijgen op, en in de hoeken staan HUD-hoeken met een draaiende meter en een equalizer. Ook op *Wachtwoord vergeten*, *Nieuw wachtwoord* en de pagina om een storing te bevestigen.
- Rechtsboven staat of de verbinding versleuteld is (**HTTPS · ENCRYPTED**, of in oranje **HTTP · NOT ENCRYPTED**); verder toont de achtergrond niets over je servers.
- **Op een telefoon**: een kleiner raster, de horizon lager, alleen de hoeken met korte tekst, en het inlogvak als glas, zodat de beweging zichtbaar blijft. Op licht is alles blauw op een lichte achtergrond.
- Alleen CSS, geen script of plaatjes. Wie *minder beweging* heeft aangezet, krijgt een stilstaande achtergrond.

## 1.214.0 – 2026-11-07
### Nieuw
- **Nieuwe naam: Rz//Sense AI** (kort RzSense), met de slogan *Watching your servers, so you don't have to.* Een nieuw logo: een donkere tegel met een schild en "Rz", en signaalbogen uit de rechterbovenhoek. De tegel is in het lichte en het donkere thema hetzelfde; de letters zijn op licht donkerder, zodat alles goed leesbaar blijft. Op de inlogpagina gaan de bogen zacht aan en uit (niet bij "minder beweging").
- Nieuw favicon, app-icoon (beginscherm), HA-add-on-icoon en Pushover-icoon. Het lettertype van het logo (Orbitron, OFL) staat in RzSense zelf; er gaat niets naar Google.
- Overal in de interface, de meldingen, de rapporten en de handleiding heet het nu RzSense. **De technische naam blijft `rzmon`** (map, database, service, `/etc/default/rzmon-agent`, add-on, links): je hoeft niets aan te passen. Oude back-ups blijven terug te zetten en oudere agents werken door.
- **Een dunne, ronde rand om de hele inhoud**, naast de zijbalk; de glass-achtergrond blijft er omheen zichtbaar.
- **Monitoring heet ook zo**: het eerste subtabblad heet nu **Monitoring** (was Checks), de kruimelbalk toont dan alleen *Monitoring*, en in het webadres staat `#monitoring` (oude links met `#dashboard` werken nog).
- **De pagina Logs komt binnen met een animatie**, net als de andere pagina's: de kaarten, de staafjes van de tijdlijn en de eerste regels na elkaar.
- Nieuwe agent 1.85.0 (de naam RzSense in zijn meldingen en het installatiescript).

## 1.213.1 – 2026-11-07
### Opgelost
- **Blocklists: "niet op te halen: Tor"**: check.torproject.org weigert sommige netwerken of is traag, en dan mislukte de Tor-lijst elke dag. Nu probeert RzMon daarna de FireHOL-lijst `tor_exits` (elk uur bijgewerkt, op dezelfde plek als FireHOL level 1) en dan.me.uk. Een foutpagina telt niet meer als lijst. Lukt het bij geen enkele bron, dan staat de reden erbij (bv. `HTTP 403` of een time-out). Ook voor de Tor-lijst van de dreigingsinformatie.

## 1.213.0 – 2026-11-07
### Nieuw
- **🔍 Logs vinden op de server** (agent 1.84.0 nodig): in de Agent Manager, kaart **Logs**, staat wat de agent op de server vond. Vier tabbladen: **logmappen** (bestanden en mappen in `LOG_DIRS`, met grootte en laatste wijziging), **containers** (Docker en Podman), **services** (wat de afgelopen 24 uur in de journal schreef) en **Home Assistant** (Core, Supervisor, add-ons). Vink aan wat je wilt en klik op **＋ toevoegen**; je hoeft geen paden meer te typen.
- Een map met meer bestanden wordt één bron (`map/*.log`); openklappen om losse bestanden te kiezen. Gedraaide en binaire bestanden worden overgeslagen.
- **Aanbevolen** logs (auth.log, syslog, fail2ban, webservers, Vaultwarden, sshd) staan bovenaan en zijn al aangevinkt; er gaat niets vanzelf aan. Labels **✓ verzameld** en **nieuw**, en stille of gestopte logs grijs onderaan.
- De agent zoekt één keer per dag vanzelf, en meteen met **🔄 Opnieuw zoeken**. Hij stuurt alleen namen, groottes en tijden, nooit de inhoud, en kijkt alleen binnen `LOG_DIRS`.
- Nieuwe agent 1.84.0.

## 1.212.1 – 2026-11-07
### Opgelost
- Vaste zoekacties: met MariaDB 11 telde een binnenkomend logpakket niet mee (de tijd van de laatste treffer gaf een databasefout), waardoor er geen melding kwam bij te veel treffers.

## 1.212.0 – 2026-11-07
### Nieuw
- **🔔 Vaste zoekacties op de logs**: bewaar een zoekopdracht als melding met **🔔 Bewaren als melding** op de pagina Logs. Melden bij **te veel treffers** (minstens N in 1 minuut tot 24 uur) of bij **geen treffers** (bijvoorbeeld een back-up die niet gelukt is), per server apart of alle servers samen, als info, warning of critical.
- **Rustperiode** tussen twee meldingen, en **herstel**: de melding gaat vanzelf dicht (met een herstelmelding) zodra het een heel venster rustig is, of zodra er weer een treffer is.
- Een **proef op de laatste 24 uur** in het venster: hoe vaak deze zoekactie gemeld had, met een grafiek, de drempel en de tijden, zodat je de drempel goed kiest.
- Tabblad **Vaste zoekacties** op de pagina Logs: aan/uit, de voorwaarde, een grafiekje van 24 uur, de status per server, laatst gemeld, en 🔎 Zoeken, ✎ en 🗑.
- De melding is een **storing op de pagina Meldingen**, net als bij een check (Nu open, duur, gezien, hersteld), via Pushover, e-mail en Home Assistant. Stille uren gelden ook. In het zijpaneel staan de laatste regels en **📜 In Logs bekijken**.
- RzMon telt bij binnenkomst alleen de nieuwe regels, en alleen voor de zoekacties bij die server en bron. Een zoekactie die te traag is (een zware regex) gaat uit, met een melding.

## 1.211.1 – 2026-11-07
### Opgelost
- PHPStan: een dubbele controle bij de pagina Logs en een te strak type bij het zoeken (geen verandering voor de gebruiker).

## 1.211.0 – 2026-11-07
### Nieuw
- **📜 Pagina Logs**: zoeken in de logs van al je servers (in de zijbalk onder *Analyse en netwerk*, voor beheerders en gebruikers). Zoeken op woorden, `"exacte zin"`, `-uitsluiten`, `server:`, `bron:`, `niveau:` en `/regex/`, over een periode van 15 minuten tot alles, met filters per niveau, server en bron.
- Een **grafiek** van de treffers per minuut, uur of 6 uur (error, warning, info); klik op een balk voor alleen dat tijdvak.
- **Treffers** nieuwste eerst met het woord gemarkeerd; klik op een regel voor de 3 regels ervoor en erna, en wat andere bronnen van die server in dezelfde minuut logden. Meer laden, en **CSV** (tot 5000 regels).
- Een knop **📜 Logs** bij elke server met de agent (Monitoring, Agent Manager, Ctrl+K) opent de zoekpagina met die server al ingevuld.
- Tabblad **Binnenkomst** op de pagina Logs: de opslag en per server wat er vandaag binnenkwam (ook voor gebruikers).
- Snel, ook met veel logs: alleen de gecomprimeerde blokken in de periode en bij de server en bron worden uitgepakt (in de test 12.000 regels in 0,01 s).

## 1.210.1 – 2026-11-07
### Opgelost
- Een overbodige controle in het ontvangen van logs weggehaald (de codecontrole PHPStan keurde hem af); de werking is hetzelfde.

## 1.210.0 – 2026-11-07
### Nieuw
- **📜 Logs verzamelen** (agent 1.83.0 nodig): kies per server in de **Agent Manager** (kaart *Logs*) welke logs hij stuurt: bestanden of mappen (met `*`), de journal of één service, een Docker/Podman-container, of de logs van Home Assistant. Met een niveau (alles, info, warning of alleen errors) en voorstellen voor nginx, apache2, syslog, auth.log, fail2ban, TrueNAS en Home Assistant. Per bron zie je hoeveel er vandaag binnenkwam, de status en de laatste regels.
- De agent leest alleen de **nieuwe regels** (ook na logrotatie; een nieuwe bron begint aan het einde) en stuurt ze elke **5 minuten** als één pakketje, **gecomprimeerd en versleuteld**, los van het gewone rapport. Pas als RzMon het heeft opgeslagen, gaat het pakketje weg; zonder verbinding bewaart de agent ze (tot 50 MB). De logbestanden op de server blijven staan.
- Alleen bestanden binnen `LOG_DIRS` op de server zelf; onversleuteld wordt geweigerd.
- RzMon **maskeert** wachtwoorden, tokens, API-sleutels en e-mailadressen (en eigen patronen), herkent het niveau en de tijd, en bewaart de regels **gecomprimeerd** in een tabel per dag (ongeveer 7 à 8 keer kleiner dan de logs zelf).
- **Instellingen → Monitoring → Logs**: aan/uit, elke hoeveel minuten (ook per server), bewaren (14 dagen), maximaal in totaal (5 GB) en per server per dag (200 MB), maskeren, en het overzicht van opslag en binnenkomst. Bij de daglimiet of het maximum een systeemmelding.
- Zoeken in de logs en meldingen bij een vaste zoekactie volgen in een volgende versie.
- Nieuwe agent 1.83.0.

## 1.209.1 – 2026-11-07
### Opgelost
- **Zijbalk in het glasthema** was wel doorschijnend maar niet van glas: de vervaging ontbrak. Nu wordt wat erachter ligt vervaagd, zoals bij de kaarten. Het accountmenu en de tabbalk in de zijbalk blijven op hun plek (de vervaging zit op een aparte laag achter de zijbalk).

## 1.209.0 – 2026-11-07
### Nieuw
- **Meldingen: bekeken storingen uit Nu open.** Klik je op een open warning of critical, dan gaat hij uit het blok *Nu open* naar de dag waarop hij begon. Daar staat hij nog open, met zijn kleur en 👁, maar zonder golf. Wordt hij erger (warning → critical), dan komt hij terug in *Nu open*. Dat geldt voor iedereen, net als het stoppen van de golf. De chip *Nog open* telt nog steeds alle open storingen.

## 1.208.2 – 2026-11-07
### Opgelost
- **Zijpaneel van een melding in het glasthema**: op een computer weer van glas (doorschijnend met vervaging, zoals de vensters); alleen op een telefoon of tablet (touchscreen of smal scherm) is het dicht, zodat de teksten niet door elkaar lopen.

## 1.208.1 – 2026-11-07
### Opgelost
- **Zijpaneel van een melding was doorschijnend** in het glasthema: op een telefoon liepen de teksten van het paneel en de lijst erachter door elkaar. Het paneel is nu dicht (in het glasthema met een heel klein beetje glas), en houdt rekening met de inkeping en de balk onderaan een iPhone.

## 1.208.0 – 2026-11-07
### Nieuw
- **Meldingen: de golf stopt als iemand kijkt.** Klik je op een open storing, dan stopt de golf voor iedereen; de kleur en *nog open* blijven, met een 👁 (wie en wanneer staat erbij, ook in het zijpaneel). Wordt de storing erger (warning → critical), dan golft hij weer. Gebruikers met de rol *alleen lezen* stoppen de golf alleen voor zichzelf.

## 1.207.0 – 2026-11-07
### Nieuw
- **Meldingen: één regel per storing.** Een warning of critical van een check en de meldingen erna tot het herstel staan nu op één regel, met *van → ✓ hersteld om*, een balkje en hoe lang het duurde. Het bericht staat los van de drempel (als label), en herhalingen staan samen als *3× in 20 min*.
- **Nu open** bovenaan de pagina: wat nog niet hersteld is, de ergste eerst, met hoe lang al. Daaronder de dagen, met per dag de aantallen per soort en de totale storingsduur.
- **Kleur zoals op Monitoring**: critical rood, warning oranje, onbekend grijs, hersteld groen, info van een check donkerblauw, systeeminfo lichtblauw, beveiliging paars. De kleur is links sterk en loopt naar rechts uit; een storing die nog open staat, krijgt een golf van links naar rechts. Naast de kleur staat een vorm (⬣ ▲ ? ✓ ⓘ ⛨), zodat je het ook zonder kleur ziet. Systeeminfo staat kleiner en rustiger.
- **Zijpaneel met details**: klik op een regel voor alle berichten, een grafiek van het uur eromheen, eerdere keren, de bezorging per kanaal en de knoppen *Bevestigen*, *Stil 1 uur* en *Naar de check*. Met ↑/↓ blader je, Esc sluit.
- **Systeeminfo apart**: een eigen teller en chip *Systeeminfo* (RzMon of een agent bijgewerkt, ingelogd), los van *Info* van een check. De chip *Zonder info* heet nu *Zonder systeeminfo*; nieuw is de chip *Nog open*.
- Op een telefoon staan tijd en status boven, met de bron en het bericht eronder.

## 1.206.2 – 2026-11-06
### Opgelost
- **Logboek in het update-venster klapte meteen weer dicht**: het venster wordt elke paar seconden opnieuw opgebouwd voor de voortgang, en vergat dan dat je het logboek had opengeklapt. Nu blijft het open (of dicht) zoals jij het zette, en blijft ook je plek in het logboek staan als je omhoog scrolt. Geldt ook voor *Pakketten bijwerken* bij Kwetsbaarheden.

## 1.206.1 – 2026-11-06
### Opgelost
- **Update-venster zei te vroeg "Bijgewerkt"**: had de hulpdienst het verzoek net opgepakt maar nog niets geschreven, of kwam het verzoek nooit aan, dan las RzMon de stand van de *vorige* update ("klaar 1.203.0 → 1.205.0"). Het venster herlaadde dan de pagina zonder dat er iets bijgewerkt was. Nu staat er *Wachten op de hulpdienst…*, en na 2 minuten zonder antwoord zegt het venster dat de hulpdienst niet reageert (met het commando om dat te controleren). Opnieuw proberen kan dan meteen.
- Een update die niet kon starten, staat nu als fout in het venster in plaats van stil te verdwijnen.
- Tijdens een update kon RzMon in één verzoek even al zijn andere instellingen als leeg zien (bij het lezen van de aankondiging aan de agents).

## 1.206.0 – 2026-11-06
### Nieuw
- **🔐 Bevestigen bij acties per rol** (*Instellingen → Beveiliging → Gebruikers*): met een schakelaar per rol (beheerder, gebruiker, alleen lezen) is bij acties als herstellen, installeren, isoleren, blokkeren, bijwerken, terugzetten en verwijderen een vinkje **Ik weet het zeker** genoeg in plaats van je wachtwoord. Standaard aan voor beheerders; gebruikers vullen hun eigen wachtwoord in.
- Het vinkje geldt zolang je je wachtwoord de laatste **60 minuten** hebt ingevuld (bij het inloggen of een eerdere bevestiging); het aantal minuten stel je zelf in. Daarna vraagt RzMon het één keer opnieuw.
- Passkeys, sleutels, back-ups en certificaten downloaden, het databasewachtwoord en iedereen uitloggen vragen altijd je wachtwoord.

## 1.205.0 – 2026-11-06
### Nieuw
- **⏸ Agents wachten tijdens een update van RzMon** (agent 1.82.0 nodig): bij *Bijwerken* waarschuwt RzMon eerst de agents (*Agents waarschuwen (3 van 5)* in het update-venster; hooguit 75 s). Lukt een rapport tijdens de update niet, dan zet de agent zijn meting in de wachtrij zonder alarm, en na de vrijgave stuurt hij alles na (0–24 s willekeurig, niet allemaal tegelijk). Geen *agent stil* tijdens de update.
- Na afloop een **systeeminfo** bij Meldingen: duur, hoeveel agents wachtten en hoeveel metingen ze nastuurden. Mislukt de update of komt een agent niet terug, dan ook via je meldkanalen.
- **Te lang?** Na de ingestelde tijd (standaard **5 minuten**, *Instellingen → RzMon bijwerken*, 5–60) geeft de waakhond alsnog alarm: *⚠️ RzMon onbereikbaar tijdens update*.
- Alleen uit een versleuteld antwoord van RzMon zelf, dus niet na te doen. Het update-venster noemt agents die te oud of onversleuteld zijn om te wachten.
- Werkt vanaf de update ná deze versie (de update naar 1.205.0 zelf draait nog op de oude manier).
- Nieuwe agent 1.82.0.

## 1.204.0 – 2026-11-06
### Nieuw
- **🔄 Update-venster vernieuwd**: een kop met je versie en de nieuwe als chips, *Wat is er nieuw* als korte kaartjes, en de back-up en versiekeuze in één blok. Tijdens het bijwerken een **voortgangsring** met verstreken tijd en een **tijdlijn** van de stappen (met de duur per stap); de herstart van RzMon als oranje regel en het logboek als terminal. **Klaar** toont hoe lang het duurde, of er een back-up is en hoe lang RzMon niet bereikbaar was; **Mislukt** zegt welke stap misging, of er iets veranderd is, en heeft **↻ Opnieuw proberen**.
- **Pakketten bijwerken** (Kwetsbaarheden) in dezelfde opmaak.
- De update-knop bovenaan pulseert zacht zolang er een update klaarstaat.

## 1.203.0 – 2026-11-06
### Nieuw
- **Zijbalk vanzelf inklappen**: sleep je de zijbalk smaller dan 180 px, dan vervagen de namen (*Loslaten = icoontjes*); onder 150 px loslaten klapt hem in tot icoontjes. Ingeklapt kun je hem weer openslepen. In een smal venster (1101–1280 px) staat hij vanzelf op icoontjes, zonder dat je eigen keuze verandert.

## 1.202.0 – 2026-11-06
### Nieuw
- **⏱️ Laadteller per pagina**: duurt het openen van een pagina of tabblad (zoals IDS) langer dan 0,4 s, dan zie je een balkje bovenaan, een teller in het kruimelpad en een draaiertje in het menu. Na 1,5 s komt de pols-animatie over de pagina, met per onderdeel ✓ of …; na 8 s *Dit duurt langer dan normaal (meestal X s)* met **↻ Opnieuw**. Verversen op de achtergrond toont nooit een teller.
- **Zijbalk als één geheel met de pagina**: een zwevend paneel met afgeronde hoeken, kopjes (*Overzicht*, *Beveiliging*, *Analyse en netwerk*) en een blauwe streep bij het actieve item; met Liquid Glass wordt het glas. Inklappen, slepen en het beheermenu blijven hetzelfde.

## 1.201.0 – 2026-11-06
### Nieuw
- **✨ Liquid Glass** (Mijn account → Weergave, per account): kaarten, menu's, de tabbalk en vensters als doorschijnend glas met blur, een lichte rand en een glans die je muis volgt, met een traag bewegend licht in de kleuren van RzMon erachter. De indeling, de statuskleuren en licht/donker blijven hetzelfde. Op een telefoon wordt de tabbalk een zwevende glazen balk; het actieve tabblad krijgt een lichtstreep.
- **💓 Laadanimatie** (Mijn account → Weergave, standaard aan):
  - bij het openen *de pols van je netwerk*: je eigen servers lichten een voor een op in hun statuskleur, met een radar, pakketjes naar het midden en een hartslag; daarna verdwijnt het scherm vanzelf (het houdt het laden niet op);
  - overal waar je moet wachten: een hartslag bij *Laden…* en een radarboog bij *Bezig…*.
- Met *minder beweging* staat alles stil; zonder blur in de browser zie je het gewone uiterlijk.

## 1.200.0 – 2026-11-06
### Nieuw
- **🗄️ Databases van binnen bewaken** (agent 1.81.0 nodig voor meten via de agent): de MariaDB-check is nu een volwaardige **databasecheck voor MariaDB/MySQL én PostgreSQL**.
  - **Meten via de agent** (aanbevolen): de agent leest de database lokaal uit, op de server of in een Docker/Podman-container. De database hoeft niet open op het netwerk, en zonder gebruiker is er geen wachtwoord nodig (root via de socket, of `postgres`). Of zoals vroeger: **RzMon maakt verbinding** via het netwerk (PostgreSQL ook, met `pdo_pgsql`).
  - **Overzicht** (één echte check met de ergste van alles): geen verbinding = CRITICAL; 90%/98% van de verbindingen in gebruik, een replica die stilstaat of achterloopt (Galera: cluster niet *Primary*), een query die te lang loopt, verbindingen die "idle in transaction" blijven hangen, transaction ID wraparound (PostgreSQL, 50%/75%) en mislukte WAL-archivering = WARNING of CRITICAL. Een herstart van de database geeft een ℹ️-melding.
  - **Losse waarden** met eigen drempels, grafiek en melding: verbindingen (%), actieve query's, query's per seconde, trage query's, cache-hit, replicatie-achterstand, grootte (alle databases of één), langste query, deadlocks, tijdelijke tabellen op schijf (MariaDB/MySQL), wraparound en idle in transaction (PostgreSQL).
  - Checks op dezelfde database delen **één meting**; de agent meet per verbinding één keer.
  - **Popup** met versie, uptime, verbindingen, query's per seconde, cache-hit, replicatie, grootte per database en de lopende query's (met gebruiker, database en de query zelf).
  - **💡 Nog niet bewaakt** stelt een databasecheck voor bij een draaiende `mariadb`/`mysql`/`postgresql`-service en bij containers met een MariaDB-, MySQL- of PostgreSQL-image (ook Immich, Nextcloud, …), via de agent en zonder wachtwoord.
- Bestaande MariaDB-checks blijven werken zoals ze waren (RzMon maakt verbinding, overzicht).
- Nieuwe agent 1.81.0.

## 1.199.0 – 2026-11-06
### Nieuw
- **Kruimelpad** boven elke pagina: *🏠 › Monitoring › Netwerkpaden*, *🏠 › Instellingen › Monitoring › Advies › Slimme drempels*. Elk stuk is klikbaar, en filters die aan staan staan erachter als knopje (*CRITICAL ✕*, *2 filters ✕*) om ze met één klik weg te halen. Niet op de telefoon.
- **CPU · RAM · Disk in de tellerbalk van Monitoring**: per soort de hoogste waarde van je servers met de server erbij (en bij disk *vol over 14 d*), in de kleur van de drempels van die check. Wijs aan voor de top 3, klik om de servers daarop te sorteren. Volgt je filters.
- Sorteren op **Hoogste CPU**, **Hoogste RAM** en **Volste disk** in de keuzelijst van Monitoring.

## 1.198.0 – 2026-11-06
### Nieuw
- **Servers op de Home Assistant-kaart**: onderaan de netwerkkaart nu ook een blok **Servers**, met per server een bolletje, CPU, RAM en disk als balkje (oranje vanaf 75%, rood vanaf 90%) en wat er speelt (*2 problemen*, *agent stil 12 min*, *onderhoud*). De ergste staan bovenaan; tik op een server en RzMon opent hem op Monitoring.
- De servers tellen mee in het oordeel bovenaan (bijvoorbeeld *NAS: 2 problemen* of *WebServer01: agent stil*). Problemen met een pad of de internetlijn staan er maar één keer.
- Aan en uit met de schakelaar **Servers** (`show_servers`, standaard aan); met **Max. servers** (`max_servers`, standaard 8) bepaal je hoeveel er staan, de rest als *+3 meer*.
- `GET /v1.php/network?servers=1` geeft de servers ook (recht *Status lezen*).
- Werk de bron in Home Assistant niet bij: de kaart wordt binnen 5 minuten vanzelf de nieuwe (of ververs de pagina met Ctrl+F5).

## 1.197.0 – 2026-11-06
### Nieuw
- **🏠 Netwerkkaart voor Home Assistant** (`custom:rzmon-network-card`): het netwerk in het kort op je HA-dashboard, in dezelfde stijl als mDS:
  - **één oordeel** bovenaan (*Alles in orde*, *Let op* of *Storing*) met de redenen eronder;
  - tegels voor **Internet** (↓ ↑, vertraging en hoeveel van je abonnement), **Deze maand** (verbruik, limiet en verwachting), **Apparaten** (online, nieuw) en **IDS** (open incidenten, kritiek, geblokkeerd vandaag);
  - de **netwerkpaden** met bolletje, ms en verlies, en de **top 3 verkeer vandaag**;
  - tik op een tegel en RzMon opent op die plek; volgt het thema van Home Assistant (licht en donker) en de taal (Nederlands of Engels); in te stellen met de visuele editor.
- De kaart haalt alles rechtstreeks bij RzMon op met een API-sleutel. Nieuw endpoint **`GET /v1.php/network`** (recht *Status lezen*; de IDS-tellers alleen met *IDS lezen*). Bron voor HA: `https://<rzmon>/ha-card.php`.
- Bij **Instellingen → Koppelingen → API-sleutels** staat een blok *Home Assistant-kaart* met de bron-URL en de YAML; een nieuwe sleutel toont de YAML meteen mét de sleutel.
- Nieuwe directe links: `#net/map`, `#net/list`, `#net/disc` en `#dashboard/paths` (ook `/avail` en `/cont`).

## 1.196.0 – 2026-11-06
### Nieuw
- **Rustiger tabbalk op een telefoon**: nog maar vijf knoppen, **mDS**, **Checks**, **Meldingen**, **IDS** en **Meer**. Onder **Meer** (een blad van onderaf, met grote tegels) staan Dashboard, Incidenten, Kwetsbaarheden, Analyse, Netwerk en Instellingen, elk met zijn eigen teller. De teller op **Meer** telt die samen op (rood als er iets kritiek is). Sta je op een pagina uit Meer, dan licht Meer op.
- Op een computer verandert niets: daar blijven alle tabs zichtbaar.

## 1.195.0 – 2026-11-06
### Nieuw
- **👆 mDS volledig met de vinger te bedienen.** Alleen de mDS-pagina; de andere pagina's blijven zoals ze zijn.
  - **Bladen van onderaf**: tik op een probleem of server en er schuift een blad omhoog met alle details en grote knoppen (bevestigen, nu checken, onderhoud 1 uur, stil 1 uur; bij een server onderhoud of stil voor de hele server). Sluiten met vegen naar beneden of een tik ernaast.
  - **Trekken om te verversen** bovenaan de pagina.
  - **Alle problemen** klappen in de pagina open (*alle 18 ▾*), in plaats van naar Monitoring te springen.
  - Elke knop is minstens 44 px hoog, geen dubbeltik-zoom, duidelijke feedback bij het tikken en een korte trilling na een actie (als je telefoon dat kan).

## 1.194.1 – 2026-11-06
### Opgelost
- Melding van de codecontrole (PHPStan) in de nieuwe mDS (1.194.0); voor de gebruiker verandert er niets.

## 1.194.0 – 2026-11-06
### Nieuw
- **⚡ mDS (Mobile device summary)**: een eigen pagina voor je telefoon, alleen daar zichtbaar, vooraan in de tabbalk en op een telefoon altijd de startpagina. Kort maar krachtig:
  - **één oordeel** bovenaan (*Alles in orde* of *3 problemen*, hoeveel kritiek), met servers en checks die OK zijn en de beschikbaarheid van 24 uur;
  - **Nu aandacht nodig**: de top 5, met per probleem **✔ Bevestig**, **🔧 onderhoud 1 uur**, **🌙 stil 1 uur** en **↻ nu checken**; tik op de regel voor de check;
  - **Beveiliging**: open incidenten, geblokkeerd vandaag, logins vandaag, kritieke CVE's en datalekken;
  - **Netwerk**: internet (↓ ↑ en vertraging), het verbruik deze maand (met je limiet), nieuwe apparaten en de top 3 verkeer vandaag;
  - **Servers**: elke server met een bolletje, CPU, RAM en disk als balkje, en een melding als een agent stil is.
- Op een computer verandert niets; een link naar `#mds` opent daar gewoon het dashboard.

## 1.193.2 – 2026-11-06
### Opgelost
- **Netwerkpaden kleurden rood terwijl ze OK waren** (opengeklapte server, CC). De pad-rij nam de kleur van de server over; had die ergens anders een critical, dan werden het woord *OK*, het bolletje en het icoon rood. De rij heeft nu zijn eigen kleur: groen bij OK, oranje bij warning, rood bij critical.

## 1.193.1 – 2026-11-06
### Opgelost
- Melding van de codecontrole (PHPStan) in de nieuwe regel *van meting tot melding* (1.193.0); voor de gebruiker verandert er niets.

## 1.193.0 – 2026-11-06
### Nieuw
- **⏳ Van meting tot melding in de popup.** Bovenaan de popup van een check staat nu waar hij staat: de **ruwe meting** → **bevestigen** (bv. ●○○ 1/3) → **melden na N** → de **meldregel** → *melding over ±40 s*, *gemeld om 14:32*, of waarom er geen melding komt (onderhoud, bevestigd, meldregel nooit). In de opengeklapte server (CC) staat een knipperend ⏳ bij checks die nog bevestigen.
- **Status bevestigen per soort check.** In *Status bevestigen* staat een tabel met per soort check (disk, SSL, TCP …) een eigen waarde voor mislukt (✘) en goed (✔). Volgorde: de check zelf → de soort → de algemene waarde.
- **Sneller bevestigen** (standaard aan): twijfelt een ping, TCP, HTTP of SNMP nog, dan controleert RzMon hem elke 20 seconden opnieuw, ook zonder slim interval. Een echte storing is dan met 3 bevestigingen na ±40 seconden bevestigd in plaats van na 2–3 minuten; een hapering van minder dan ±40 seconden blijft stil.
- **✨ Advies toepassen**: één knop die het advies instelt (critical direct, warning na 10 minuten, onbekend na 15 minuten, herstel direct; melden na 1; disk, SSL, domein, heartbeat, pad, SMART en uptime meteen geldig). Je ziet eerst wat er verandert; herhalen en kanalen blijven, en terugdraaien kan in het wijzigingslogboek.

## 1.192.0 – 2026-11-06
### Nieuw
- **🛣️ iperf3 wordt vanzelf geïnstalleerd als de doorvoertest het nodig heeft.** Staat bij een pad-check de doorvoertest aan en mist iperf3, dan installeert de agent het (apt of dnf, als root, met voortgang en een ℹ️-melding achteraf):
  - op de server die de doorvoertest doet;
  - op de ontvanger die je zelf bij de check koos;
  - kies je de ontvanger niet zelf en heeft nog geen enkele server iperf3, dan op de server die RzMon als ontvanger zou kiezen (hetzelfde netwerk eerst).
  - Niet bij Home Assistant, TrueNAS (nooit apt) of als commando's als root uit staan; niet als er al een installatie of update loopt; hooguit eens per 12 uur per server. In de popup van de pad-check staat dat iperf3 geïnstalleerd wordt; de doorvoertest volgt daarna vanzelf.
  - Werkt met de agent die je al hebt (1.66.0 of nieuwer); een nieuwe agent is niet nodig.

## 1.191.2 – 2026-11-06
### Opgelost
- **Nieuwe checks (zoals een pad-check) bleven lang op onbekend staan.** Een nieuwe check is eerst onbekend omdat er nog geen meting is. Met *status bevestigen* (herstel na N controles) telde de eerste echte meting als "terug naar OK", zodat de check nog N rondes op onbekend bleef; bij een pad-check van 5 minuten al gauw een kwartier. Een check die nog nooit echt gemeten had, krijgt zijn eerste echte uitkomst nu meteen. Daarna werkt bevestigen gewoon zoals je het instelde.
- Wacht een check op bevestiging om weer OK te worden, dan staat dat er nu bij: *⏳ in orde, nog niet bevestigd (1/3)*. Eerder leek hij zonder reden te blijven hangen.

## 1.191.1 – 2026-11-06
### Opgelost
- **De popup van een check knipperde** bij elke live-verversing: het pad en de grafiek werden eerst leeggemaakt ("laden…") en daarna opnieuw opgebouwd, waardoor de pagina versprong. Nu blijft alles staan en verandert alleen wat echt anders is, zoals een nieuwe vertraging of een andere kleur.
- **Een nieuwe pad-check bleef een paar minuten op onbekend staan** ("Wacht op de eerste meting"), ook als het pad er al was. Komt er een nieuwe meting binnen, dan beoordeelt RzMon de check nu meteen; niet twee keer in hetzelfde rapport, zodat *status bevestigen* goed blijft tellen.

## 1.191.0 – 2026-11-06
### Nieuw
- **🛣️ Netwerkpad in de opengeklapte server (lay-out CC).** De servertegel blijft clean: het pad staat er niet meer in. Klap je een server open, dan staat het pad als eigen sectie **Netwerkpad** tussen *Vraagt aandacht* en *In orde*, in dezelfde opmaak als een check: status, doel, het lichtspoor, de vertraging, hops en verlies, en de laatste 24 uur.
  - Een pad met een probleem blijft in die sectie (met een oranje of rode rand) en staat niet dubbel in *Vraagt aandacht*; in de ring en de teller van de tegel telt het wel mee.
  - **Klik op het pad** en je gaat naar **Monitoring → Netwerkpaden**, waar dat pad in beeld schuift en even oplicht.

## 1.190.0 – 2026-11-06
### Nieuw
- **🛣️ Het pad als lichtspoor.** In de servertegel, de lijst met checks en Monitoring → Netwerkpaden is het pad nu een lichtspoor dat altijd past, ook bij 20 of 30 hops en in een smalle tegel:
  - de punten die ertoe doen zijn een gloeiend bolletje met een label: **GW** (je router), **SW** (switch), **VM**, **VIA** (tussenliggend apparaat), **ISP** (eerste hop van je provider) en het **DOEL**;
  - hops die niet antwoorden (meestal routers van je provider) zijn kleine streepjes;
  - een stuk dat hapert kleurt oranje of rood, en dat bolletje pulseert;
  - er loopt een zachte lichtpuls van bron naar doel (uit bij *minder beweging*);
  - onder het spoor: het aantal hops, hoeveel er stil zijn, en het verlies;
  - in donker een subtiel raster en gloed.
- Labels die te dicht op elkaar staan vallen weg; in een heel smalle plek worden de bolletjes kleiner.
### Opgelost
- De padstrook in de servertegel liep bij veel hops uit de tegel, waardoor de vertraging wegviel.

## 1.189.2 – 2026-11-06
### Opgelost
- **Pad-checks bleven op onbekend staan.** De agent meet het pad maar elke paar minuten, en stuurt tussendoor een rapport zonder nieuwe meting. RzMon ruimde na zo'n rapport de laatste meting op, zodat de check meestal *Wacht op de eerste meting* zag en op onbekend bleef (ook al kwamen er wel metingen binnen). De laatste meting, de doorvoertest en de hoogste linksnelheden blijven nu staan; komt er te lang geen nieuwe meting, dan meldt de check dat zoals voorheen. Ook de uitkomst van de agent-test (🧪 Test) blijft nu staan tot je hem bekijkt.

## 1.189.1 – 2026-11-06
### Opgelost
- **Zijbalk in Instellingen en Mijn account:** op een lager scherm liep het menu onder *Inklappen*, zoeken en je account door, zodat alles door elkaar stond. Het menu scrollt nu binnen de zijbalk; de knoppen onderaan blijven staan, het zoekveld blijft bovenaan en het gekozen onderdeel schuift vanzelf in beeld.

## 1.189.0 – 2026-11-05
### Nieuw
- **🌙 Stille uren met een naam.** Stille uren zijn nu **profielen** die je een naam en een icoon geeft, bv. *Nacht*, *Kantoortijden* of *Vakantie*. Je vindt ze bij **Instellingen → Meldingen → Stille uren**.
  - **★ Algemeen:** één profiel geldt voor alles zonder eigen keuze.
  - **Overschrijven:** een **eigen groep**, een **soort apparaat** (bv. camera's), een **server** of een **check** kan een eigen profiel krijgen, of *nooit stil*. Het fijnste wint: check → server → eigen groep → soort apparaat → algemeen. Een eigen groep gaat voor de soort.
  - **Critical komt wel door:** per profiel aan te zetten; warning en onbekend blijven dan stil, een critical wekt je toch.
  - **Periode:** een profiel kan alleen gelden van een begin- tot een einddatum (bv. je vakantie), de hele dag of met tijden.
  - **🌙 Nu stil:** bij een server of check zet je meldingen meteen stil voor 1 uur, 8 uur, tot morgen 07:00 of tot een tijdstip naar keuze; dat gaat voor alles. Een server die nu stil is, neemt zijn checks mee.
  - Bij elke check zie je welk profiel geldt en waarom (🌙 met de naam en de bron).
- **Na de update verandert er niets:** je oude stille uren worden het profiel *Standaard* (en algemeen als ze aan stonden); checks met eigen vensters krijgen een profiel *Eigen: server – check*.

## 1.188.0 – 2026-11-05
### Nieuw
- **📊 Verkeer per apparaat, ook zonder UniFi.** Naast UniFi kent RzMon nu twee bronnen voor het verkeer:
  - **SNMP op je switches:** van een switch met SNMP (soort switch, router, access point of firewall) leest RzMon elke 5 minuten welke MAC-adressen op welke poort zitten, en de bytetellers van die poorten. Een poort met precies één apparaat erop telt voor dat apparaat; een uplink (meer apparaten) telt niet mee.
  - **De agent op je servers** (**agent 1.80.0 nodig**): de agent stuurt de tellers van zijn echte netwerkkaarten mee. RzMon koppelt die aan het apparaat in de netwerkscan met het adres van de server.
  - **Voorrang:** ziet UniFi een apparaat, dan gaat UniFi voor; daarna SNMP, daarna de agent. Wisselt de bron, dan telt pas de volgende meting, zodat er geen sprong in het verkeer komt.
  - Bij het verkeer staat nu welke bron het leverde (UniFi, SNMP of agent).
- Nieuwe agent 1.80.0 (zie de [changelog van de agent](agent/CHANGELOG.md)).
### Opgelost
- Meldingen van de codecontrole (PHPStan) in het verkeer van de internetlijn (1.187.0); voor de gebruiker verandert er niets.

## 1.187.0 – 2026-11-05
### Nieuw
- **🌐 Internetlijn deze maand** (*Netwerk → Overzicht*): het verkeer van je internetlijn per dag, uit je UniFi-gateway (lukt dat niet, dan de som van alle apparaten), met wat je aan het eind van de maand waarschijnlijk gebruikt hebt.
  - **Datalimiet** (*Instellingen → Beveiliging → Netwerkscan*): vul je limiet in GB per maand in. Je ziet een balk met hoeveel je gebruikt hebt, en een waarschuwing als je er deze maand waarschijnlijk overheen gaat. Bij 80% en 100% komt er een ℹ️-melding (*Systeemmeldingen → Datalimiet internet*).
- **🧩 Diensten per apparaat** (venster van een apparaat): welke soort verkeer een apparaat doet, zoals streaming, updates, sociale media of VPN, met de verdeling in procenten. Uit UniFi; daarvoor moet *Traffic Identification* (DPI) aan staan.
- **Check Verkeer (UniFi)**: een nieuw checktype. Je kiest het apparaat (MAC- of IP-adres; leeg = het adres van de server) en wat je meet: de snelheid nu, de upload nu, het verkeer vandaag of de upload vandaag. Warning en critical gaan af als het meer is dan je drempel, met *status bevestigen* en *melden na N* zoals bij elke check.
- **📊 Rapport Netwerkverkeer** (*Instellingen → Rapporten*, ook in het Maandoverzicht): het verkeer van je internetlijn en de top 10 apparaten, met hoeveel het veranderde ten opzichte van de periode ervoor.
- **Ongewoon verkeer als melding**: *📈 Ongewoon veel verkeer* en *🌙 Verkeer 's nachts* (van 1.186.0) komen nu ook als ℹ️-melding (*Systeemmeldingen → Ongewoon netwerkverkeer*), standaard alleen op de meldingenpagina.

## 1.186.0 – 2026-11-05
### Nieuw
- **📊 Verkeer per apparaat** (uit UniFi): RzMon leest elke 5 minuten de tellers van UniFi en houdt per apparaat bij hoeveel het downloadt en uploadt, per uur (30 dagen) en per dag (een jaar).
  - **Netwerk → Overzicht → Verkeer vandaag**: het totaal van vandaag (met de vergelijking met gisteren tot hetzelfde uur) en een **top 10** van de laatste 24 uur, met download en upload naast elkaar. Op de netwerkkaart staat onder elk apparaat hoeveel het deed; een zware gebruiker (meer dan 1 GB) krijgt een blauwe ring.
  - **Netwerk → Apparaten**: kolom **Verkeer 24 u** met een minigrafiek per uur; klik op de kolomkop om op verkeer te sorteren.
  - **Venster van een apparaat**: download en upload per uur (7 dagen) en per dag (30 dagen), de snelheid van nu, wat normaal is per dag, en een waarschuwing als het vandaag veel meer is.
  - **Netwerk → Ontdekken → Aanwezigheid en verkeer**: dezelfde blokjes per uur, maar hoe donkerder, hoe meer verkeer.
  - **Ongewoon verkeer** in *Veranderingen*: na 7 dagen leren **📈 Ongewoon veel verkeer** (op een dag 5× zoveel upload of download als normaal, minstens 300 MB) en **🌙 Verkeer 's nachts** (minstens 50 MB tussen 0 en 6 uur bij een apparaat dat 's nachts normaal stil is). Zo valt een camera of slim apparaat op dat ineens data verstuurt.
- Aan of uit bij *Instellingen → Beveiliging → Netwerkscan* (standaard aan). Nodig: UniFi met een lokaal account; met alleen een API-sleutel geeft UniFi geen tellers. Telt jouw controller download en upload andersom, zet dan *Download en upload omdraaien* aan.

## 1.185.0 – 2026-11-05
### Nieuw
- **⏳ Status bevestigen**: een check gaat pas naar warning of critical na een aantal mislukte controles **achter elkaar**. Eén keer een time-out maakt een check zo niet meteen rood.
  - Algemeen in te stellen bij *Instellingen → Meldingen → Wanneer melden → Status bevestigen*, en per check te overschrijven (✎ → *Status bevestigen*).
  - **Leeg = meteen**, zoals altijd. Na de update verandert er dus niets tot je iets invult.
  - Twee velden: *Warning of critical pas na … mislukte controles* en *Weer OK pas na … goede controles* (ook leeg = meteen; handig bij een check die steeds even terugvalt).
  - Warning, critical en onbekend tellen samen. Is de check tussendoor één keer goed, dan begint de telling opnieuw.
  - Zolang de nieuwe status nog niet bevestigd is, blijft de check zoals hij was, met het label **⏳ CRITICAL 2/3** en het bericht van de laatste controle.
  - *Melden na … mislukte checks* telt pas vanaf het moment dat de status bevestigd is: met 3 bij bevestigen en 2 bij melden komt de melding na 4 mislukte controles.
  - Een nieuwe check krijgt bij de eerste controle meteen zijn status. Grafieken en de geschiedenis tonen gewoon elke meting.

## 1.184.0 – 2026-11-05
### Nieuw
- **🗺️ Netwerk → Overzicht**: een kaart van je netwerk, als eerste tabblad van Netwerk (RzMon onthoudt welk tabblad je laatst open had):
  - **Wat zit er op je netwerk**: een teller per soort (📷 4 camera's, 📱 2 telefoons, 💡 smart home …) met hoeveel er online zijn. Klik op een soort, dan licht die soort op de kaart op;
  - **Per netwerk**: per gescand netwerk (bv. `192.168.2.0/24`) hoeveel apparaten er online zijn;
  - **De kaart**: Internet → je router → je switches en access points → de apparaten die eraan hangen. Elk apparaat is een bolletje met een icoon: groen = online, grijs = 24 uur niet gezien, een blauwe stip = nieuw, een rode stip = riskante poort, een groene ring = staat in RzMon. Klik op een apparaat voor alle details;
  - welk apparaat aan welk access point (met de wifi-netwerken) of welke switch hangt, komt uit **UniFi**. Zonder UniFi staat alles onder je router, met een tip om UniFi te koppelen.
### Opgelost
- Een melding van de codecontrole (PHPStan) in Netwerk → Ontdekken van 1.183.0; voor de gebruiker verandert er niets.

## 1.183.0 – 2026-11-05
### Nieuw
- **🌐 Netwerk heeft nu twee tabbladen**: **📋 Apparaten** (de lijst van altijd) en **🔍 Ontdekken**. Het oranje getal bij Ontdekken telt de apparaten die je nog niet beoordeelde.
- **🔍 Netwerk → Ontdekken** laat zien wat er op je netwerk verandert, en wat je ermee kunt:
  - **🆕 Nieuw en onbekend**: apparaten die je nog niet beoordeelde, met een staafje per dag (laatste 30 dagen) en de knoppen **✔ Bekend** en **🙈 Negeren**;
  - **🔄 Veranderingen** (laatste 30 dagen, te filteren): een nieuw apparaat, een ander IP-adres, een nieuwe poort die open gaat (⚠️ als hij riskant is), een poort die dicht gaat, een apparaat dat al 3 dagen weg is, en weer terug;
  - **🌐 Praat met nieuwe domeinen** (met AdGuard Home): RzMon leert 7 dagen met welke domeinen een apparaat praat, en meldt daarna een nieuw hoofddomein. Handig om te zien of een camera of slim apparaat ineens naar een onbekende server belt;
  - **💡 Voorstellen**: apparaten die nog niet in RzMon staan en die je waarschijnlijk wilt bewaken (router, switch, NAS, printer, camera, smart home …). Per apparaat staan de checks die passen bij de open poorten: ping, web (http/https), SSH, SMB, RTSP voor camera's, IPP voor printers, MQTT, Home Assistant … Met **＋ In RzMon met deze checks** staat het apparaat met één klik in RzMon, met de soort al goed. **✎ Zelf instellen** opent het gewone formulier;
  - **🕒 Aanwezigheid**: per apparaat een blokje per uur over de laatste 7 dagen, met hoeveel procent van de tijd het online was en 🌙 als het ook 's nachts online is. Te filteren op soort.
- **📋 Apparaten groeperen**: per soort, per fabrikant of per verbinding (wifi-netwerk of bedraad, uit UniFi). RzMon onthoudt je keuze.
- In de functietabel (*Instellingen → Overzicht → Functies*) staan Ontdekken en groeperen erbij. De netwerkscan toont daar nu ook of hij aan staat.

## 1.182.0 – 2026-11-05
### Nieuw
- **📋 Instellingen → Overzicht → Functies**: alle functies van RzMon in één tabel (nu 122). Per functie zie je:
  - het onderdeel en de versie waarin hij kwam;
  - wat hij doet;
  - de status van nu: ✅ **aan**, ⚪ **uit**, ⚠️ **niet ingesteld** (er ontbreekt nog iets, zoals een sleutel of server) of ✔ **altijd** (geen schakelaar);
  - een knop naar de plek waar je hem instelt of bekijkt.

  Je kunt zoeken, filteren op onderdeel en status, en op een teller klikken. Gebruikers zien de tabel ook (alleen bekijken).
- **FEATURES.md** begint nu met dezelfde tabel. Die komt uit `src/Features.php` en wordt gemaakt met `php tools/features-table.php`; een test controleert dat hij klopt.

## 1.181.0 – 2026-11-05
### Nieuw
- **🛡️ Instellingen → IDS → Beschermingen**: elke bescherming van het IDS zet je nu hier aan of uit. Ook de drempels (**⚙️ Drempels**) stel je hier in. Een bescherming die altijd aan staat, toont *altijd aan*. Staat het IDS uit of in de modus Leren, dan zie je dat bovenaan.
- **IDS → Bescherming** is nu een overzicht:
  - per kaart staat of de bescherming **aan** of **uit** staat, wat hij doet en wat hij de laatste 7 dagen deed;
  - met **⚙️ Instellen** ga je naar de juiste regel in de beheerportal, die even oplicht;
  - de schakelaars op deze pagina zijn weg.
- **👤 Rol gebruiker: een deel van de beheerportal bekijken.** Gebruikers zien in *Instellingen* alleen:
  - *Overzicht → Status*;
  - *Monitoring → Advies*;
  - *Rapporten*: een voorbeeld bekijken en met **Naar mij** een rapport naar hun eigen e-mailadres sturen;
  - *Systeem → Wijzigingslogboek*.

  Alles staat er op **👁 Alleen bekijken**: de velden staan uit en de knoppen om iets te wijzigen, toe te passen of terug te draaien zijn weg. De rol *alleen lezen* ziet niets van de beheerportal. De server controleert dit ook zelf.
- **🎨 Instellingen → Systeem → Weergave**: de standaard weergave voor accounts die zelf nog niets kozen (moderne of compacte IDS-weergave, beweging in de Attack Flow en het Command center).
- Opties die verspreid stonden, zijn nu alleen voor beheerders. De knoppen op de pagina *Analyse en advies* om iets in te stellen of te blokkeren (bijwerken, IDS aanzetten, IP blokkeren …) zie je alleen als beheerder.

## 1.180.1 – 2026-11-05
### Opgelost
- Een melding van de codecontrole (PHPStan) in het rapport Kwetsbaarheden van 1.180.0 opgelost; voor de gebruiker verandert er niets.

## 1.180.0 – 2026-11-05
### Nieuw
- **📬 Instellingen → Rapporten**: alle overzichten die RzMon verstuurt op één plek, alleen in de beheerportal. Per rapport stel je in:
  - aan of uit;
  - hoe vaak (elke week of elke maand);
  - de dag en de tijd;
  - de kanalen: 📧 e-mail en/of 📱 push.

  En per rapport zijn er drie knoppen:
  - **Nu versturen**: meteen via de kanalen van het rapport;
  - **Voorbeeld**: laat zien hoe het eruitziet;
  - **Naar mij**: stuurt het naar het e-mailadres van je eigen account.
- **De rapporten**:
  - het **IDS-weekoverzicht** en het **AI-weekoverzicht**, nu met een eigen tijd en eigen kanalen;
  - het **Maandrapport**, met een eigen dag en tijd, en ook als push;
  - nieuw: **Kwetsbaarheden** (open per ernst, actief misbruikt, de top 5 van *Eén update, veel opgelost*, veel aandacht);
  - nieuw: **Beschikbaarheid** (per server, storingen en de langste);
  - nieuw: **Back-ups** (gemaakt, bewaard, ruimte, de laatste, problemen);
  - nieuw: **Datalekken** (nieuw en nog niet afgehandeld).
- **📦 Maandoverzicht (alles in één)**: één bericht per maand met de onderdelen die je aanvinkt.
- **HTML-mail**: een rapport komt als nette HTML-mail, met een platte versie erbij voor mailprogramma's zonder HTML. Een push krijgt een korte samenvatting.
- **Niet meer verspreid**: het weekoverzicht bij IDS en AI-advies en de schakelaar *Maandrapport* op Analyse staan nu bij Rapporten; op de oude plekken staat een link. Wat je had ingesteld, is overgenomen.

## 1.179.2 – 2026-11-05
### Opgelost
- **"Failed to fetch" bij het openen van een check** (bv. vanuit *Nu aandacht nodig* op Monitoring): viel de verbinding weg, bijvoorbeeld omdat de webserver of de reverse proxy een oude verbinding net had gesloten, dan gaf RzMon meteen een fout. Nu probeert RzMon een leesverzoek vanzelf nog twee keer; lukt het dan nog niet, dan staat er een duidelijke melding. Iets wijzigen wordt nooit vanzelf herhaald.

## 1.179.1 – 2026-11-05
### Opgelost
- Een melding van de codecontrole (PHPStan) in de rugbaarheid van 1.179.0 opgelost; voor de gebruiker verandert er niets.

## 1.179.0 – 2026-11-05
### Nieuw
- **🔥 Rugbaarheid per CVE** (0–100): hoeveel aandacht een kwetsbaarheid op je servers krijgt en of hij al misbruikt wordt. RzMon telt één keer per dag (actief misbruikt of high/critical: twee keer):
  - **Exploits** (tot 60): actief misbruikt (CISA KEV), het oordeel van CISA (SSVC: misbruik, automatiseerbaar, impact), een exploit op Exploit-DB, een Nuclei-template en openbare PoC's op GitHub.
  - **Praat** (tot 40): Hacker News (7 dagen en totaal) en Mastodon (7 dagen).
  - Daarbij tot 10 punten voor de kans op misbruik (EPSS).
  - Naar buiten gaat alleen het CVE-nummer, nooit de naam van je server of pakket.
- **Popup van een kwetsbaarheid**: een meter met de rugbaarheid, de stijging in 7 dagen, het verloop, alle bronnen met links en de knop **↻ Nu bijwerken**.
- **🤖 Raakt dit jou echt?** (met AI-advies aan): de AI kijkt naar je servers (staat het pakket open naar het netwerk, is er misbruik, is er een oplossing) en geeft een oordeel: **eerst doen**, **kan wachten** of **niet van toepassing**, met wat je moet doen en wat je kunt doen als bijwerken nu niet kan. Het oordeel staat daarna ook als 🤖 bij de CVE in de lijst. Alleen tekst: RzMon voert niets uit.
- **🎯 Eén update, veel opgelost**: bovenaan *Kwetsbaarheden* de updates die het meeste risico wegnemen (hoeveel kwetsbaarheden, op hoeveel servers, actief misbruikt, veel aandacht), met **⬆ Bijwerken** per server.
- **Filter 🔥 Veel aandacht** en een 🔥 met de score bij de CVE. *Hoog risico* heeft nu ⚡.
- **ℹ️ Melding** *veel aandacht*: een CVE op je servers passeert de grens (standaard 60) of stijgt snel. Per server, hooguit eens per 14 dagen. Aan of uit bij *Instellingen → Meldingen → Info*.
- **Instellingen → Kwetsbaarheden → Rugbaarheid en exploits**: aan/uit, de grens, een **GitHub-token** (optioneel, zonder rechten: meer zoekvragen per minuut), de **Mastodon-instantie** en een **Mastodon-token** (optioneel), en Exploit-DB en Nuclei aan of uit. De tokens gaan nooit naar de browser.

## 1.178.0 – 2026-11-05
### Nieuw
- **Agent Manager opnieuw ingedeeld** in de stijl van de nieuwe pagina's. Bovenaan staat hoe de agent ervoor staat (sleutel, versleuteld, https, EDR, waakhond, SNMP) met de knoppen **🧪 Test** en **＋ Aanbevolen checks**. Daaronder staan zes kaarten waarin bij elkaar staat wat bij elkaar hoort:
  - **Rapporteren:** het interval en Realtime.
  - **Beveiliging:** endpoint-bewaking en commando-checks.
  - **Meldingen:** de waakhond en de info bij agent-updates.
  - **Verbinding:** versleuteling, certificaat vastzetten, IP-slot, alleen https en het adres van RzMon.
  - **SNMP.**
  - **Onderhoud:** opnieuw koppelen en een nieuw token.
- **Schakelaars in plaats van keuzelijsten**: elke aan/uit-keuze is een schakelaar. Bij instellingen met een algemene waarde betekent de schakelaar *eigen keuze*: uit = de algemene instelling (die staat ernaast), aan = een keuze voor deze server.
- **🧪 Test** (agent 1.79.0 voor het tweede deel) in een eigen popup met de uitslag:
  - **Vanuit RzMon, meteen:** laatste rapport, de verbindingscontrole, geweigerde rapporten, de duur van een ronde en een echte SNMP-vraag als SNMP aan staat.
  - **Op de server, bij de volgende ronde van de agent:** planning, instellingenbestand, DNS, het adres en het reserve-adres, de klok (ook tegenover RzMon), vrije ruimte, de wachtrij en fouten in het log.
- **Algemene SNMP-instelling** (*Instellingen → Koppelingen → SNMP*): één versie, poort, community of v3-gebruiker voor al je apparaten. Per apparaat zet je **Eigen instellingen** aan als het anders moet. Je ziet welke apparaten welke instelling gebruiken, en met **🔍 Alles testen** test je ze in één keer. De community en de wachtwoorden gaan nooit naar de browser.
- **Schakelaars in de formulieren**: in het serverformulier (📡 SNMP en 📁 Bestanden bewaken) en het checkformulier (🔔 Meldingen en 🌙 Stille uren) zijn de uitklaplijsten vervangen door een schakelaar. Aan = de velden verschijnen en gelden, uit = de algemene instellingen.
- Nieuwe agent 1.79.0 (zelftest).

## 1.177.2 – 2026-11-05
### Opgelost
- **Dashboard (Command center)**: in de servertegels vielen de woorden CPU, RAM en Disk onder de metertjes buiten de kaart. Ze staan nu netjes in de tegel.

## 1.177.1 – 2026-11-05
### Opgelost
- Codecontrole (PHPStan) gaf een melding over de nieuwe pad-check. Voor jou verandert er niets.

## 1.177.0 – 2026-11-05
### Nieuw
- **Nieuwe check: Pad (traceroute)** (agent 1.78.0 nodig). Kies bij een server met de agent het doel (IP-adres of hostnaam) en eventueel de **tussenliggende apparaten** (bv. de IP-adressen van je switches). Elke 5 minuten meet de agent:
  - per hop de vertraging (gemiddeld, beste, slechtste), jitter en verlies (`mtr`, anders `traceroute`);
  - een ping naar de opgegeven switches, die zet RzMon op de juiste plek in het pad;
  - de snelheid van de netwerkkaart, of de server virtueel draait (met de Proxmox-host als laag) en, met `lldpd`, de switch en poort.
- **UniFi**: met je bestaande UniFi-koppeling (lokaal account) ziet RzMon op welke switchpoort de server zit, met welke snelheid, en de **uplink** van die switch (snelheid en fouten). Zakt een linksnelheid (bv. 1 Gbit → 100 Mbit), dan wordt de check WARNING.
- **Doorvoer (iperf3)**: elk uur (of eens per dag, of alleen met de knop) meet de bron 3 seconden de echte doorvoer naar een andere server met de agent en iperf3 in hetzelfde netwerk (of die je kiest). Die server start daarvoor kort een ontvanger die na één meting stopt. Per server uit te zetten met **Mag doorvoertest ontvangen** (standaard aan).
- **Melden**: te veel vertraging of verlies naar het doel (warning/critical), een tussenliggend apparaat dat niet reageert (CRITICAL), een gezakte linksnelheid, doorvoer onder een grens (WARNING). Verlies bij een tussenhop van je provider telt niet mee als de hops erna niets verliezen. Een gewijzigd pad kan als ℹ️ info.
- **Popup**: het pad van links naar rechts (bron → virtueel → switch → apparaten → router → internet → doel) met bewegende lijnen, vertraging en snelheid; per hop een tabel met 24 uur; de doorvoer per meting met de knop **Doorvoer nu testen**; en **Wat er veranderde**. Op een telefoon loopt het pad van boven naar beneden.
- **Monitoring → Netwerkpaden**: nieuw tabblad met kerncijfers, een **netwerkkaart** van alle paden samen, de tabel met paden (met bolletjes per hop) en de **switchpoorten uit UniFi**, de langzaamste eerst.
- **In het kort bij de server**: in de servertegel (CC) een strookje *Pad → doel* met bolletjes per hop, de vertraging en de doorvoer; in de lijst met checks dezelfde bolletjes en wat er speelt.
- Nieuwe agent 1.78.0 (pad-check en doorvoertest).

## 1.176.0 – 2026-11-05
### Nieuw
- **Monitoring → Containers**: een nieuw tabblad naast *Checks* en *Beschikbaarheid*, met alle containers van alle servers (Podman en Docker) in één overzicht:
  - bovenaan een ring met hoeveel er draaien, het aantal Failed, Stopped en Paused, het CPU- en geheugengebruik samen, en de schijf (images, volumes, containers) met wat er op te ruimen is;
  - zoeken, filteren op status, groeperen per server, per stack of als één lijst, en kiezen tussen Podman en Docker;
  - per container: naam, status, image, hoe lang hij draait, CPU, geheugen (met de limiet), schijf, herstarts, de laatste 24 uur en of hij **bewaakt** wordt (anders de knop *＋ Check*);
  - klik op een container voor de details: laatste status, exitcode en wat die betekent (137 = geheugen op), starttijd, netwerk, processen, en de knoppen *Check openen* en *AI-advies*;
  - op een telefoon worden de rijen kaartjes; er is nooit een schuifbalk naar links of rechts.
- **Containerstatus als label**: bij container-checks staat overal **Running** (groen), **Failed** (rood), **Stopped** (grijs) of **Paused** (oranje), in de rijen, tegels, de popup en *Nu aandacht nodig*.
- **Nieuwe popup van een check** (alle lay-outs):
  - groot statusblok met hoe lang het al duurt en een meter met de warning- en critical-grens;
  - grafiek van de laatste 24 uur met de drempels, de geleerde band en de statuswissels;
  - beschikbaarheid over 24 uur, 7 en 30 dagen als ringen, storingen, gemiddelde hersteltijd, langste storing, en **hoe vaak gecheckt** (24 uur, 7 dagen en alles wat bewaard is, met hoeveel mislukt);
  - details per soort: container (image, exitcode, herstarts, geheugen …), disk (groei per dag, wanneer vol), certificaat en domein (dagen geldig);
  - melden: hoe ver *melden na N* is, wanneer en via welke kanalen het laatst gemeld is, escalatie, en wie bevestigde met de notitie;
  - samenhang: andere problemen op dezelfde server (klik om te openen) en de server waar hij van afhangt;
  - het laatste AI-advies in één zin met het oordeel, de instellingen in het kort (met de laatste wijziging) en de statuswijzigingen als tijdlijn met *＋ eerdere tonen*.
- **Nu aandacht nodig in de lay-out CC**: één compacte lijst met vaste kolommen (status, server, check, melding, duur, 24 uur, acties), filters op Critical, Warning en Onbekend, een balk met de verdeling, gebundelde oorzaken als ingesprongen regels, icoonknoppen (✓ bevestigen, AI, openen) en *Bevestigd* ingeklapt onderaan. Animaties volgen je instelling *Beweging*.
### Gewijzigd
- Een container die **netjes gestopt** is (exitcode 0) is nu **WARNING** (Stopped) in plaats van CRITICAL. Met een foutcode gestopt, vastgelopen of ongezond blijft **CRITICAL** (Failed). Geen nieuwe agent nodig.

## 1.175.0 – 2026-11-05
### Nieuw
- **Monitoring in de lay-out CC** opnieuw vormgegeven (alleen de stijl CC; je thema blijft hetzelfde, licht en donker):
  - de aparte sectie *Servers met problemen* is weg: alle servers staan in **één raster per groep**, de servers die aandacht vragen eerst;
  - elke tegel heeft een **ring** (hoeveel checks in orde zijn), een **pulsje** bij de naam, chips met de samenvatting en de soort, **twee lijntjes** van de belangrijkste checks en de **laatste 24 uur**;
  - **klik op een tegel** en hij klapt open over de **volle breedte** van het raster, met een **veeranimatie zoals op een Mac** (de tegel groeit uit zijn eigen plek, de andere tegels schuiven soepel opzij, de inhoud komt er één voor één in); sluiten (✕) krimpt hem terug naar zijn plek;
  - geopend zie je bovenaan **meters** (CPU, RAM, schijf, beschikbaar 24 uur), daaronder de knoppen, dan **Vraagt aandacht** (rijen met icoon per soort check, waarde, melding, 24 uur en ✔ Bevestig) en **In orde** als kleine tegels: de eerste 8, de rest met *＋ andere checks tonen*;
  - **geen schuifbalk** naar links of rechts meer, ook niet op een telefoon: het paneel past zich aan de breedte aan;
  - de animaties volgen je instelling **Beweging** (*Stil* = geen animaties, *Rustig* = zonder scan en pulsjes) en *minder beweging* van je apparaat.
### Opgelost
- **TrueNAS: schijftemperatuur** gaf op nieuwere TrueNAS-versies (bv. 27) *TrueNAS gaf hier geen antwoord op (midclt)*. RzMon gebruikt dan de temperaturen uit de **SMART-gegevens** die de agent al meestuurt (smartctl). Geen nieuwe agent nodig.

## 1.174.1 – 2026-11-05
### Opgelost
- Codecontrole (PHPStan) gaf een melding over de nieuwe TrueNAS-code. Voor jou verandert er niets.

## 1.174.0 – 2026-11-05
Nieuwe agent 1.77.0 (nodig voor het uitlezen van TrueNAS en het blokkeren door het IDS op TrueNAS).
### Nieuw
- **🗄️ TrueNAS SCALE uitlezen** (agent 1.77.0): de agent vraagt TrueNAS zelf, zonder API-sleutel.
  - Nieuw checktype **TrueNAS**, te bewaken:
    - **meldingen** van TrueNAS (WARNING of ERROR/CRITICAL);
    - **taken** (replicatie, snapshots, cloud sync, rsync): mislukt = CRITICAL;
    - **apps** (vastgelopen = CRITICAL, of één app die niet draait);
    - een **TrueNAS-update** die klaarstaat;
    - de **schijftemperatuur**.
  - Bij de server een knop **🗄️ TrueNAS**: een overzicht van meldingen, taken, apps, temperaturen en de update, met per onderdeel een knop om er een check van te maken.
- **TrueNAS: IDS mag blokkeren.** In het venster *🛡️ Hardening* van een TrueNAS-server staat de schakelaar *IDS mag hier blokkeren* (standaard uit, aanzetten met je wachtwoord). Dan blokkeert het IDS aanvallers en werkt de honeypot-poort, in plaats van alleen te detecteren.
- **Agents-overzicht: TrueNAS apart.** TrueNAS-servers staan in een eigen groep **🗄️ TrueNAS**, los van de andere agents.
### Opgelost
- **Kwetsbaarheden op TrueNAS SCALE** gaven *"Deze distributie wordt nog niet ondersteund"*. TrueNAS is Debian eronder: RzMon leest nu uit het pakket `base-files` welke Debian (bv. 13 bij TrueNAS 27) en scant met de Debian-adviezen.
  - Bijwerken met apt kan TrueNAS kapotmaken. Daarom zit er bij TrueNAS geen *Bijwerken*-knop en geen apt-commando: je werkt bij met een TrueNAS-update (System → Update).

## 1.173.1 – 2026-11-05
### Opgelost
- Codecontrole (PHPStan) gaf drie meldingen over de nieuwe code van 1.173.0. Voor jou verandert er niets.

## 1.173.0 – 2026-11-05
### Nieuw
- **AI-advies: 💶 verbruik en tegoed** (Instellingen → AI-advies). De aanbieders tonen je tegoed niet via de API, dus RzMon telt zelf mee:
  - tokens en geschatte kosten onder elk advies, vandaag, deze maand en per dag (30 dagen);
  - een prijs per model die je zelf invult (later invullen rekent deze maand alsnog uit);
  - **tegoed bijhouden** per aanbieder (opgewaardeerd bedrag en sinds wanneer), met een melding bij 20% over;
  - een **maandbudget** in euro, met een melding bij 80%; is het op, dan stopt de cloud tot volgende maand of gaat het naar Ollama;
  - **tegoed op**: meldt een aanbieder dat het tegoed op is, dan zie je dat rood met een knop *Opwaarderen ↗* en krijg je één melding.
- **AI-advies: ✨ extra's**, elk met een eigen schakelaar:
  - **🧠 geheugen**: 👍, 👎 en *dit loste het op* bij een advies; bij dezelfde storing gaat dat mee naar de AI;
  - **♻️ niet twee keer betalen**: dezelfde storing binnen 6 uur (instelbaar) krijgt het bestaande advies;
  - **🏠 terugvallen op Ollama** als de cloud onbereikbaar is, het tegoed op, of de daglimiet of het budget bereikt;
  - **🔔 samenvatting in de melding** bij automatisch advies (de waarschijnlijke oorzaak in één zin);
  - **📅 weekoverzicht** in gewone taal, op een dag die je kiest;
  - **🏷️ oordeel bij IDS-incidenten** (*lijkt onschuldig*, *verdacht*, *lijkt echt*; standaard uit): alleen een label, de AI handelt nooit iets af;
  - **📝 verslag** van een opgelost incident, op verzoek.
- Nieuwe meldingen bij **Meldingen → ℹ️ Systeeminfo → AI-advies**: samenvatting van een advies, weekoverzicht, en tegoed of budget (bijna) op.

## 1.172.1 – 2026-11-05
### Opgelost
- Codecontrole (PHPStan) kende de nieuwe optie *live* van de Attack Flow nog niet. Voor jou verandert er niets.

## 1.172.0 – 2026-11-05
### Nieuw
- **Live Attack Flow toont altijd tien aanvallers.** Bovenaan wie de laatste 15 minuten aanvalt (live). De overige plekken vult RzMon met de grootste aanvallen van de laatste 24 uur.
  - Bij 5 live aanvallen zie je nog 5 uit de top 10, bij 2 live nog 8. Is het rustig, dan zie je de top 10 in plaats van een lege stroom.
  - De aangevulde aanvallers zijn gedimd (met *top 10 · laatst …*), zodat live altijd opvalt. Meer dan 10 live: de 10 grootste, de rest als *+ n kleinere aanvallers*.
- **Banner *Server in isolatie*.** Zodra een server geïsoleerd is, staat er bovenaan de IDS-pagina over de hele breedte een rode banner in de stijl van de Attack Flow.
  - Per server: de reden (incident, EDR-regel of aanvalsketen), door wie, sinds wanneer, of de agent het al toepast en een afteller tot het vervalt.
  - Met **🔓 Opheffen** direct in de banner (alleen beheerders).
  - Op het Dashboard en Monitoring een smallere versie met *Bekijk*.

### Gewijzigd
- **Isolatie opheffen vraagt nu je wachtwoord** (op het LAN: `OPHEFFEN`), net als isoleren zelf: opheffen haalt de bescherming weg.

## 1.171.4 – 2026-11-05
### Opgelost
- **Monitoring opent altijd op *Alle***. Eerst onthield RzMon de laatst gekozen filterchip (bijvoorbeeld *🌐 Netwerk*). Opende je de pagina later, dan zag je alleen die groep, en ook de tellers en kerncijfers golden alleen voor die groep, terwijl er elders criticals waren.
  - Een filterchip geldt nu alleen zolang je op de pagina blijft.
  - Kom je terug van een andere pagina of herlaad je, dan staat hij weer op *Alle*. Het statusfilter (tikken op een teller) gaat ook terug.

## 1.171.3 – 2026-11-05
### Opgelost
- **AI-advies met een redeneermodel** (zoals OpenAI o3 en o4, GPT-5, Gemini 2.5, Grok 4, of DeepSeek-R1 en Qwen3 in Ollama) gaf *"Leeg antwoord van het model"*.
  - Die modellen denken eerst na, en dat telde mee voor *Langste antwoord*. Nu krijgen ze daar ruimte voor; de extra tokens kosten alleen iets als ze echt gebruikt worden.
  - Bij OpenAI staat het denkwerk op *laag*.
  - Gebeurt het toch, dan zegt RzMon wat er aan de hand is.
- **⟳ Modellen ophalen**: modellen zonder datum (die de aanbieder zelf bijwerkt) staan bovenaan, en RzMon stelt een zuinig, gangbaar model voor, zoals een mini-, flash- of haiku-model. Uitgefaseerde modellen met een datum staan onderaan.

## 1.171.2 – 2026-11-05
### Opgelost
- **IDS → Nu aandacht nodig**: de knop 🤖 staat nu in de rij met de knoppen (vóór *Afhandelen*), ook op de telefoon. Eerst stond hij los onder de titel; gebruikers zonder beheerrechten zien hem ook.

## 1.171.1 – 2026-11-04
### Opgelost
- **AI-advies: meer knoppen 🤖**: ook in de lay-out CC bij elk serverblok (in de tegel en in elke checkregel met een probleem), en in de lijsten op de pagina's **IDS** (bij *Nu aandacht nodig* en elk open incident) en **Incidenten** (elk open incident). Eerst stonden ze daar alleen in het venster dat je opent.

## 1.171.0 – 2026-11-04
### Nieuw
- **🤖 AI-advies** (Instellingen → Koppelingen → AI-advies): uitleg en een oplossing bij een storing.
  - **Aanbieders**: Claude, ChatGPT, Gemini, Grok of Ollama (lokaal of een eigen server). Met ⟳ *Modellen ophalen* en 🧪 *Testen*; API-sleutels gaan nooit naar de browser.
  - **Knoppen** 🤖 bij checks met een probleem (in de regel en het checkvenster), gebundelde storingen in *Nu aandacht nodig*, incidenten en IDS-incidenten.
  - Het venster toont het advies in vier delen (wat, oorzaak, oplossing in stappen met commando's om te kopiëren, controleren), met 🔄 *Opnieuw vragen*.
  - **Context**: check, server, statuswissels, metingen, andere problemen op de server, wijzigingen en pogingen van zelf herstellen. Wachtwoorden en tokens gaan er altijd uit.
  - **Op verzoek of automatisch**: automatisch is één advies per storing zodra die CRITICAL wordt (per server bij 3 of meer problemen), in een eigen proces zodat de checks niet wachten.
  - **Cloud**: een daglimiet (standaard 50) en maskeren van servernamen, IP- en e-mailadressen (in het antwoord weer de echte namen).
  - **Diep zoeken** (eigen schakelaar, met je wachtwoord): bij een CRITICAL voert de agent een vaste lijst commando's uit die alleen lezen; zonder agent kijkt RzMon zelf (DNS, poorten, HTTP).
  - **📝 Alleen tekst ↔ ▶ Uitvoeren** (standaard alleen tekst; aanzetten met je wachtwoord): een advies mag een bestaande herstelactie voorstellen, die een beheerder uitvoert na bevestiging, via zelf herstellen, in het logboek.
  - **Staat AI uit**, dan is er nergens iets van te zien en gaat er niets de deur uit.
  - Beheerders en gebruikers mogen vragen; alleen-lezen-accounts lezen een advies dat er al is.
- **Agent 1.76.0 nodig** voor diep zoeken. Nieuwe agent 1.76.0.

## 1.170.0 – 2026-11-04
### Nieuw
- **Check Domein (verloopdatum)**: wanneer je domein verloopt, via RDAP (de opvolger van WHOIS), met registrar en status. Standaard warning bij 30 en critical bij 14 dagen.
  - Registries zonder verloopdatum (zoals .nl): RzMon let erop dat het domein geregistreerd en actief blijft.
  - Niet gevonden of *pending delete*, *redemption* of *quarantaine* = CRITICAL.
  - Hooguit twee keer per dag opgevraagd; lukt dat even niet, dan blijven de laatste gegevens staan.
- **Check MQTT-broker**: RzMon logt in (gebruiker, wachtwoord, TLS), stuurt een testbericht en ontvangt het zelf weer (de rondgang in ms). Daarnaast kun je een topic bekijken, bijvoorbeeld `zigbee2mqtt/bridge/state` moet `online` bevatten.
- **Check VPN**:
  - **Gluetun**: via de control server (eventueel met API-sleutel): draait de VPN, welk publiek IP, land en provider. Gaat het verkeer via je eigen IP, dan is dat een **lek** = CRITICAL.
  - **WireGuard**: via de agent, de laatste handshake per peer (de oudste telt), met verkeer en endpoint. WireGuard-interfaces worden voorgesteld bij *💡 Nog niet bewaakt*.
- Wachtwoorden en API-sleutels van deze checks gaan nooit naar de browser (••••).
- **Agent 1.75.0 nodig** voor WireGuard. Nieuwe agent 1.75.0.

### Opgelost
- Drempels van meerdere UPS-checks tegelijk aanpassen: "lager is slechter" werd niet herkend.

## 1.169.0 – 2026-11-04
### Nieuw
- **Monitoring → 📶 Beschikbaarheid**: een tweede tabblad naast *📋 Checks*, ingedeeld per **soort apparaat** of per **eigen groep**.
  - Per groep: wat er **nu online** is, het **percentage** over 24 uur, 7, 30 of 90 dagen, een lijntje met het verloop, **storingen**, downtime en de langste storing.
  - **🎯 Doel (SLA)** van 95 % tot 99,99 %: per groep ✔ gehaald met hoeveel tijd er nog over is, of ✘ met hoeveel te veel.
  - **▸ per server**: een tabel met de toestand nu, de percentages over 24 uur, 7 en 30 dagen, een blokje per uur of dag, storingen en downtime. Klik op een server en je springt naar zijn checks.
  - **📉 Minst betrouwbaar** (top 5) en **⏱️ Laatste storingen** (begin, einde, duur, *nog bezig*).
- **Eigen groep per server**: nieuw veld *Groep* bij ✎ Server bewerken (bv. *Thuis*, *Kantoor*, *Klant A*), met de bestaande groepen als voorstel.

## 1.168.1 – 2026-11-04
### Opgelost
- **Lay-outkeuze op één plek**: Blox, L1nes, Compact en CC kies je alleen nog in het **accountmenu** (je naam onderaan de zijbalk) en bij *Mijn account → Weergave*. De knoppen in de werkbalk van Monitoring en van het Command center zijn weg.

## 1.168.0 – 2026-11-04
### Nieuw
- **Monitoring: drie groepen**: *Met open problemen* (hetzelfde als *Nu aandacht nodig*), **✔ Bevestigd** (alle problemen al bevestigd: niets te doen) en *Alles in orde*. In elke lay-out.
- **Bevestigd herkenbaar**: een server met alleen bevestigde problemen heeft een gestippelde rand, geen rode gloed en de regel *✔ alles bevestigd · …*; de kop per soort apparaat telt open en bevestigd apart.
- **config.php opslaan via de hulpdienst**: lukt opslaan bij *Database en server* niet omdat de map vergrendeld is, dan slaat de hulpdienst (root) het op.
  - De webpagina stuurt alleen de gewijzigde waarden, geen code. De hulpdienst neemt alleen vaste velden over (tijdzone, adressen, pad naar ping, PHP, database), controleert ze opnieuw, test een nieuwe database eerst, maakt een reservekopie (de laatste 10 in `/var/lib/rzmon/backups`) en houdt eigenaar en rechten gelijk.
  - Lukt het niet of draait de hulpdienst niet, dan krijg je zoals eerder de inhoud om zelf te plaatsen, met uitleg hoe je de hulpdienst installeert.
  - Nieuwe systemd-dienst `rzmon-config.path`: komt mee bij bijwerken via de knop (Rocky/RHEL/AlmaLinux); anders één keer `sudo bash install/install-helper.sh`.

## 1.167.0 – 2026-11-04
### Nieuw
- **Zijbalk zelf breder of smaller**: sleep de rechterrand (180–380 pixels), dubbelklik zet hem terug; met het toetsenbord ← en →. Onthouden voor je account.
- **Beheermenu in de zijbalk**: in **Instellingen** en **Mijn account** wordt de zijbalk het menu van die pagina, met bovenaan **← Terug naar RzMon** (terug naar waar je was).
  - Instellingen: het zoekveld en alle onderdelen staan in de zijbalk, dus de pagina zelf is breder.
  - Mijn account: de onderdelen van je account; klik en je springt ernaartoe.
  - Ingeklapte zijbalk of een smaller scherm: zoals eerder.

## 1.166.0 – 2026-11-04
### Nieuw
- **IDS-pagina: wat het IDS deed** (in alle lay-outs, onder *Aanvallen per dag*):
  - drie getallen: **geblokkeerd in de laatste 24 uur**, **open waarschuwingen** en **critical**;
  - **meest actieve aanvallers (24 uur)**: per IP-adres de pogingen en treffers, met land, bekende aanvaller (☠️) en de server die het vaakst werd aangevallen; je eigen netwerk telt niet mee; klik op een adres voor de tijdlijn.
- **Grafiek Aanvallen per dag duidelijker**: een as met getallen, en de grote groep *Overig* opgesplitst in *Bekende kwade adressen en malware* en *Afwijkingen en ketens*; Suricata, EDR en webaanvallen met een CVE vallen nu in hun eigen groep.

## 1.165.0 – 2026-11-04
### Nieuw
- **IDS-pagina duidelijker**, per lay-out:
  - **L1nes**: alle servers in één tabel met vaste kolommen (modus, open, critical, geblokkeerd, incidenten 7 dagen, hardening, bewaakt).
  - **Blox en CC**: bovenaan *Wat nu aandacht vraagt* in gewone zinnen met een knop (Bekijk, Dichtzetten); servers met open incidenten als kaart met een label onder elk getal; rustige servers als chips die je openklikt voor de details.
  - Compact blijft zoals het was.
- Overal staat bij de score nu **Hardening**, en de **modus** per server (Blokkeren, Leren, Alleen melden, basismeting, geen rapport) als chip. Wat al in de modus staat, wordt in *Bewaakt* niet nog eens herhaald.

## 1.164.0 – 2026-11-04
### Nieuw
- **Servers op Monitoring in de lay-out CC**: elke server is nu een compact blok (naam, adres, soort, tellers, samenvatting, laatste 24 uur), zonder de losse checktegels.
  - **Klik op een blok** en het groeit met een vloeiende animatie naar de volle breedte: de server wordt een tabelrij, met daaronder de knoppen van de server en alle checks als lijst, iets ingesprongen en rechts gelijk met de server.
  - Per check: status, waarde, verloop, melding, 24 uur, ✔ Bevestig en ✎; klik op een check voor het checkvenster.
  - Je opent en sluit elke server zelf; meerdere tegelijk open kan. Niet onthouden: na een andere pagina of herladen is alles weer dicht.
  - Alleen in CC; Blox, L1nes en Compact blijven zoals ze waren.

## 1.163.1 – 2026-11-04
### Opgelost
- **Accountmenu in de lay-out CC** werd afgeknipt bij de rand van de zijbalk (met een schuifbalk eronder). Het menu staat nu helemaal in beeld, en is iets breder zodat *Lay-out* met Blox, L1nes, Compact en CC op één regel past (ook in de andere lay-outs).
- **Lay-out CC zonder zichtbaar raster** op de achtergrond; de zachte gloed blijft.

## 1.163.0 – 2026-11-04
### Nieuw
- **Meer info op alle pagina's en in de vensters**: ook de uitleg in de Agent Manager (installeren, TrueNAS, Proxmox, Home Assistant), het server- en checkformulier, IDS (Regels, MITRE, Afwijkingen, Blokkades, isoleren en vergrendelen), de aanvalskaart, Kwetsbaarheden, Netwerk, *Onzichtbaar van buiten* en de ingelogde apparaten is nu één korte regel met **Meer info**. Ruim 40 teksten herschreven, Nederlands en Engels.
- Altijd dicht tot je hem opent; een venster opent altijd met alles dicht.

## 1.162.0 – 2026-11-04
### Nieuw
- **Persoonlijke keuzes bij Mijn account**:
  - **Moderne weergave van de pagina IDS** en **Beweging in de live Attack Flow** stel je nu zelf in bij *Mijn account → Weergave*. Eerst stond dat bij de IDS-instellingen en gold het voor iedereen. Wat de beheerder had ingesteld, is je standaard.
  - De **grootte** (Small/Large), de **sortering** (Monitoring, Meldingen, Toegang) en de **periode** op het Dashboard en bij Analyse worden nu voor je account onthouden, dus ook op je andere apparaten. De grootte kies je apart voor je telefoon en je computer. Wat je in deze browser al had gekozen, blijft staan.
- **Beheer bij de instellingen**:
  - **Regels en uitzonderingen**: regels aan of uit zetten en de uitzonderingen staan nu bij *Instellingen → IDS → Endpoint-bewaking → Regels en uitzonderingen*. Op *IDS → Regels* zie je de regels en hun treffers, met een knop **⚙️ Regels en uitzonderingen beheren**.
  - **Whitelist**: de lijst staat nu bij *Instellingen → IDS → Netwerk en aanvallers → Whitelist*. Op *IDS → Blokkades* staan nog steeds alle blokkades met deblokkeren en ✅ Whitelist per regel, plus hoeveel er op de whitelist staan.

## 1.161.0 – 2026-11-04
### Nieuw
- **Uitleg als één regel met Meer info** (*More info* in het Engels): in de Instellingen en bij Mijn account staat elke uitleg nu als één korte regel. Klik op **Meer info** en de volledige uitleg klapt open, met waar het kan *Wat het is*, *Wat het doet* en *Goed om te weten* op een eigen regel.
  - Altijd dicht tot je hem zelf opent; ga je naar een andere pagina of een ander onderdeel, dan is alles weer dicht.
- **Alle uitleg herschreven** (bijna 90 teksten, Nederlands en Engels): duidelijker, in gewone woorden, met vaktermen uitgelegd en verouderde verwijzingen bijgewerkt.
- De pagina's en vensters (Dashboard, Monitoring, IDS, Agent Manager …) volgen in de volgende versie.

## 1.160.0 – 2026-11-04
### Nieuw
- **Lay-out CC, ronde 3**: ook de **Instellingen**, **Mijn account** en de **Agent Manager** bestaan in CC uit kaarten die je versleept, smaller of breder maakt en verbergt (✎ Indeling).
  - In de Instellingen heeft **elk onderdeel een eigen indeling** (bv. Pushover en ntfy naast elkaar bij *Kanalen*); de zijbalk blijft staan en opslaan werkt zoals altijd.
  - In de Agent Manager zet je *Functies* en *Verbinding* naast of onder elkaar (geldt voor alle servers).
  - Alle instellingen en knoppen blijven waar ze waren; alleen de lay-out verandert.

## 1.159.0 – 2026-11-04
### Nieuw
- **Lay-out CC, ronde 2**: ook **IDS, Incidenten, Kwetsbaarheden, Netwerk en Analyse** bestaan in CC uit kaarten die je versleept, smaller of breder maakt en verbergt (✎ Indeling), met **● Live** en **▣ TV-modus** rechtsboven. Alles wat er stond, blijft staan.
- Nieuwe kaarten in CC:
  - **IDS**: *Aanvallen per dag* staat altijd open;
  - **Incidenten**: *Geopend en opgelost* (30 dagen) en *Nog bezig, per bron*;
  - **Kwetsbaarheden**: *Per ernst* en *Servers met de meeste kwetsbaarheden*;
  - **Netwerk**: *Apparaten* (online, nieuw, riskant, in RzMon, bekend, genegeerd).

## 1.158.0 – 2026-11-04
### Nieuw
- **Lay-out CC** ◈: een vierde lay-out naast Blox, L1nes en Compact.
  - **Per account** (was per apparaat): kies hem bovenaan het dashboard, bij Monitoring, in het accountmenu of bij *Mijn account → Weergave*.
  - Met Blox, L1nes of Compact zie je het **klassieke dashboard**, met CC het **Command center** (de losse keuze *Klassiek / Command center* is daarmee vervallen).
  - In CC krijgen **alle pagina's** de futuristische stijl van het Command center, in licht en donker. Alle informatie blijft staan; alleen de vorm verandert.
  - **Kaarten indelen** op Monitoring en Meldingen (✎ Indeling): slepen, breedte (¼ tot de hele breedte), verbergen, ↺ Standaard. Onthouden per pagina en per account. De andere pagina's volgen in de volgende versies.
  - **Meldingen** in CC: grafieken *Meldingen per uur* (24 uur, per status) en *Per kanaal*.
  - **● Live**, **✎ Indeling** en **▣ TV-modus** rechtsboven op die pagina's.
- Wie het Command center als dashboard gebruikte, krijgt vanzelf de lay-out CC.

## 1.157.4 – 2026-11-04
### Opgelost
- **MQTT** gaf *"SQLSTATE[22001]: Data too long for column 'value'"*: met veel servers en checks werd de lijst met MQTT-topics groter dan 64 KB en paste hij niet meer in de instellingen. Daardoor werd ook elke minuut alle discovery opnieuw naar Home Assistant gestuurd. Instellingen mogen nu tot 16 MB zijn (de database wordt vanzelf bijgewerkt bij de update; bestaande instellingen blijven gelijk), en een databasefout bij MQTT staat voortaan netjes als fout bij *Achtergrondtaken*.

## 1.157.3 – 2026-11-03
### Opgelost
- Het live-lampje op het **Dashboard** staat nu rechtsboven op de pagina, op een eigen regel boven de knoppen (op het Command center viel het eerst tussen de knoppen).

## 1.157.2 – 2026-11-03
### Opgelost
- Het **Dashboard** (Klassiek en Command center) heeft nu hetzelfde live-lampje als Monitoring: *● Live · laatste check … geleden*, grijs als de live-verbinding wegvalt. Het oude label LIVE van het Command center is daarmee vervangen.

## 1.157.1 – 2026-11-03
### Opgelost
- Interne opruiming van de snelheidstest (de codecontrole in GitHub keurde hem af); de werking is gelijk.

## 1.157.0 – 2026-11-03
### Nieuw
- **Check Internet** (*Instellingen → Monitoring → Internet*, met één klik toe te voegen): je internetlijn, gemeten vanaf de server van RzMon.
  - **Ping** naar 1.1.1.1 en 8.8.8.8 met jitter en verlies, plus je **router**: de melding zegt of het probleem binnen of buiten zit.
  - **Responstijd** van google.com en cloudflare.com (DNS, verbinden, TLS, eerste antwoord).
  - **Download en upload** uit een **snelheidstest** via speed.cloudflare.com, op vaste tijden (standaard 4× per dag: 03:30, 09:30, 13:30, 17:30), vergeleken met je **abonnement** (standaard 1000/1000 Mbit/s; warning onder 70%, critical onder 40%). Alles in te stellen, met een lijn van 30 dagen en **⚡ Nu testen**. Een test kost hooguit ongeveer 500 MB.
  - Ping en responstijd leren mee met de slimme drempels. De snelheidstest staat bij *Achtergrondtaken*.
- **Monitoring live**:
  - per server de **3 belangrijkste checks** (eerst wat stuk is, dan CPU, RAM, disk, internet, responstijd …) met waarde, **lijntje van 24 uur** en balkje, op de kaarten (Blox Large) en in de rijen (L1nes);
  - een **balkje met de status per uur** over 24 uur, per server en in *Nu aandacht nodig*;
  - **Nu aandacht nodig gebundeld op oorzaak**: een onbereikbare server of een stille agent (of 4+ problemen op één server) is één regel, uit te klappen;
  - **kerncijfers met lijntje en trend** (▲/▼ ten opzichte van 24 uur geleden, beschikbaarheid ten opzichte van 7 dagen);
  - een derde lay-out **▪ Compact**: een blokje per check, voor veel checks of een TV-scherm. De lay-out kies je nu ook op de pagina zelf;
  - **● Live** met de laatste check, en een zachte **rode gloed** bij een onbevestigde critical. Gloed en animaties zet je uit bij *Mijn account → Weergave*.
- De database krijgt de tabel `inet_speed` en het checktype `internet`; dat gebeurt vanzelf bij de update.

### Opgelost
- Het checkformulier bood bij containers (CPU of RAM), DNS, NTP en MySQL nog geen slimme drempels aan, terwijl RzMon ze sinds 1.156.0 wel leert.

## 1.156.0 – 2026-11-03
### Nieuw
- **Slimme drempels** leren nu ook bij **containers** (een check op alleen CPU of alleen RAM), **DNS** (antwoordtijd), **NTP** (afwijking van de klok) en **MySQL/MariaDB** (verbindingstijd).
- **Zelf omzetten naar slim met vangnet** (standaard aan, *Instellingen → Monitoring → Advies*): na 7 dagen leren zet RzMon een handmatige check zelf op *slim met vangnet* als dat minstens 2 dagen minder warnings had gegeven. Eén keer per check, met een ℹ️-melding (*Systeemmeldingen → Drempels zelf aangepast*) en een regel in het wijzigingslogboek. Zet je het terug, dan blijft de check handmatig.
- **Melden na N zelf instellen** (standaard aan): een voorstel voor *melden na N* voert RzMon meteen uit, met de reden in een ℹ️-melding (*Systeemmeldingen → Melden na N zelf aangepast*) en een regel in het wijzigingslogboek om terug te gaan naar de vorige waarde.
- De database krijgt de kolom `check_smart.auto_at`; dat gebeurt vanzelf bij de update. Bestaande instellingen veranderen niet.

## 1.155.1 – 2026-11-03
### Opgelost
- Achter de schermen: een kleine opmerking van de codecontrole (PHPStan) bij de nieuwe analyses. Voor jou verandert er niets.

## 1.155.0 – 2026-11-03
### Nieuw
- **Analyse en advies** (*📊 Analyse*): de pagina draait nu om advies om je netwerk veiliger te maken. RzMon combineert de gegevens van agents, CVE-scan, IDS, netwerkscan, checks en instellingen tot adviezen, steeds met het bewijs uit je eigen gegevens.
  - **Slimme analyses**, onder andere:
    - een **kwetsbare dienst** (open poort → programma → pakket en versie → CVE met opgelost-in → aanvallen van buiten → afhankelijke servers);
    - een **belangrijke of nieuwe CVE** (actief misbruikt, kritiek met kans op misbruik);
    - **updates die achterlopen** of een herstart nodig hebben, en **besturingssystemen zonder ondersteuning**;
    - **hardening** met het bewijs uit de aanvallen, en **diensten die van buiten bereikbaar** zijn;
    - **verdachte logins** (ander land, wachtwoord, vlak na brute force);
    - het **IDS** (leren, gedeelde blokkades, terugkomende aanvallers);
    - **nieuwe open poorten**, **apparaten die naar buiten bellen**, **riskante poorten** en **verouderde software op apparaten zonder agent**;
    - **niet bewaakte diensten**, **agents**, **beheerders zonder tweestapsverificatie**, **herstel** (back-ups, disks, ruis) en een **trend** van de aanvallen.
  - **Veiligheidsscore** per onderdeel (toegang, blootstelling, kwetsbaarheden, detectie, netwerk, herstel), met het verloop (elke nacht bewaard).
  - Elk advies met **risico, moeite en winst**, de **commando's** voor die server, en voor beheerders een **knop om het te regelen** (bijwerken via de agent, blokkeren, IDS op blokkeren, gedeelde blokkades, blokkeerduur), altijd met bevestiging.
  - **Status**: *Ik heb het gedaan*, *Later (7 dagen)* of *Niet van toepassing*. RzMon ziet zelf wanneer iets is opgelost (*Opgelost in de laatste 30 dagen*).
  - **Analyses** als tabbladen: **Aanvallen** (wanneer, welke gebruikersnamen en of ze bestaan, werken de blokkades, poorten onder vuur), **Blootstelling** (aanvalsoppervlak per server), en de bestaande onderdelen betrouwbaarheid, capaciteit, netwerk, back-ups en ruis.
- **Melding bij een kritiek advies** (*Meldingen → Systeemmeldingen → Kritiek advies*): alleen voor een kwetsbaarheid die actief misbruikt wordt (CISA KEV), of met CVSS ≥ 9 en een kans op misbruik van 50% of meer, met een update, op een server van jou. Eén keer per advies.
- De **netwerkscan** leest de eerste regel die SSH, FTP en mail over zichzelf sturen (alleen lezen), zodat RzMon ook bij apparaten zonder agent verouderde software ziet.
- De database krijgt de tabellen `insight_state`, `insight_score` en `insight_seen`; dat gebeurt vanzelf bij de update.

## 1.154.0 – 2026-11-03
### Nieuw
- **Command center**: een tweede dashboard naast het klassieke. Kies het rechtsboven op het dashboard (*Klassiek · Command center*) of in het accountmenu; de keuze geldt voor jouw account.
  - **Beveiliging in één oogopslag**: SSH-logins (met nieuwe IP-adressen), mislukte SSH-logins, SSH- en IDS-blokkades, hoeveel er is tegengehouden, sudo en su, webaanvallen en verdacht uitgaand verkeer, met het verschil met gisteren of de periode ervoor. Elk getal opent de lijst.
  - **De toppers**: top SSH-blokkade, top IDS-blokkade, de grootste aanvaller, de meest aangevallen server en het top land, met *Overal blokkeren* of *Blokkeren* waar dat nog kan.
  - **Monitoring**: actieve checks, hoe vaak ze liepen en fout gingen, het percentage gelukt en de meldingen, met een grafiek, de check die het vaakst liep, de vijf die het vaakst fout gingen en de vijf met de meeste meldingen.
  - Verder: **sinds je laatste bezoek**, **Nu doen**, een kleine **Live Attack Flow**, **wie er inlogt** (SSH, console, sudo, su), de servers met ringen voor CPU, RAM en disk, en de grafieken van het klassieke dashboard. Nieuwe periode *Vandaag*.
  - **Zelf in te delen**: kaarten verslepen of verbergen (*✎ Indeling*), per account bewaard.
  - **TV-modus** (*▣ TV-modus*): schermvullend zonder menu, grotere letters; uit met de knop rechtsonder of Esc. Per apparaat onthouden.
- De **Live Attack Flow** en het Command center **kleuren mee met je thema**: in het lichte thema licht met diepere kleuren, in het donkere thema donker met neon.

## 1.153.1 – 2026-11-03
### Opgelost
- Achter de schermen: de codecontrole (PHPStan) kende de nieuwe periodes van 15 minuten en een uur nog niet. Voor jou verandert er niets.

## 1.153.0 – 2026-11-03
### Nieuw
- **Live Attack Flow** (*IDS → Aanvalskaart*, vervangt de Attack Flow van 1.152.0): weer in de stijl van *Stromen*, maar met beweging. Links de aanvallers, rechts je servers, met vloeiende lijnen ertussen en op elke lijn de dienst, de poort en het aantal pogingen.
  - **Deeltjes** lopen over de lijnen zolang er wordt aangevallen; hoe sneller, hoe meer pogingen per minuut. Een **groen schild** laat zien waar het IDS het verkeer tegenhoudt, een **rode ring** om een server dat hij op dit moment geraakt wordt, en een nieuwe aanval tekent zich in.
  - Bovenaan: de **grootste aanvaller nu** (pogingen per minuut, dienst, gebruikersnamen, en wat het IDS deed: waar geblokkeerd, hoeveel tegengehouden en waar nog niet, met *Overal blokkeren*), **Nu bezig** en de **IDS-acties van het laatste uur**.
  - Onderaan: **Live gebeurtenissen** als lopende band (stil met de muis erop) en de **Top 10 aanvallen** in een eenvoudige tabel met trend en IDS-status.
  - Nieuwe periodes **Nu (15 min)** en **1 uur**. De kaart wordt bijgewerkt elke 10 seconden (nu, 1 uur), 20 seconden (24 uur) of minuut (7 of 30 dagen), en alleen als hij in beeld is.
  - De **tijdlijn** met *Afspelen* staat nu in een eigen venster (knop *🕒 Tijdlijn*).
- **Instelling voor de beweging** (*Instellingen → IDS → Algemeen*): een schuif *Stil · Rustig · Vol*. *Rustig* is trager en zonder flitsen, *Stil* zonder beweging (voor een scherm dat de hele dag aanstaat). *Minder beweging* op je apparaat geeft altijd *Stil*.

## 1.152.0 – 2026-11-03
### Nieuw
- **Attack Flow** (*IDS → Aanvalskaart*, in plaats van *Stromen*): per rij aanvaller → doelwit → dienst → afloop (*Geblokkeerd 07:53*, *Ingelogd*, *Niet geblokkeerd*, *Niet bevestigd*).
  - **Waargenomen en afgeleid uit elkaar**: een doorgetrokken lijn is verkeer dat echt is gezien, met erbij door wie (auth.log, de log van een webdienst, Suricata, de firewall, de agent). Een stippellijn is een verband dat RzMon uit meldingen afleidt. Zo staat een vermoeden nooit als bewezen verkeer op de kaart. Met *Afgeleide verbanden tonen* uit zie je alleen bewezen verkeer.
  - **Interne aanvalspaden**: een server van jou die zelf bron wordt, staat links als *interne aanvaller*, met een paarse stippellijn naar de aanval op die server.
  - **Samenvoegen per IP**, **live** bijwerken (elke 30 seconden) en een **tijdlijn** met *Afspelen* en *Stap*: zie hoe een aanval zich ontwikkelde, tot en met de blokkade.
  - *Herkomst*, *Laatste aanvallen* en de wereldkaart blijven.
- **Nieuwe popup per IP**: *In het kort* in gewone taal, labels (ernst, waar geblokkeerd, waargenomen of afgeleid, samengevoegde meldingen) en vier tabbladen: *Overzicht* (pogingen per minuut met de blokkade, waarom dit een aanval is, laatste gebeurtenissen, waar het IP wel en nog niet geblokkeerd is, de meldingen), *Gebeurtenissen* (elke poging, login, bewijs en actie met bronpoort, poort en bron, te filteren), *Tijdlijn van het IP* en *Over het IP-adres*.
  - Het korte verhaal staat ook bovenaan het venster van **elk IDS-incident** met een IP-adres.
- **SSH-sessies** (*IDS → Toegang → SSH → ✔ Gelukt (sessies)*): elke geslaagde SSH-login met begin, duur (of *nog bezig*), methode, bronpoort en hoe vaak er eerst mislukt werd. *❌ Mislukt* toont alleen de mislukte SSH-pogingen.
- **Nieuwe agent 1.74.0** (nodig voor de losse SSH-pogingen en de sessieduur): stuurt elke mislukte SSH-poging (tijd, IP, gebruiker, bronpoort), bij een login de bronpoort, en het einde van een sessie. Oudere agents blijven werken; dan zie je de pogingen opgeteld per rapport.
- De database krijgt de tabel `ssh_events` (30 dagen bewaard); dat gebeurt vanzelf bij de update.

## 1.151.2 – 2026-11-03
### Opgelost
- **IDS-incident openen** gaf rechtsonder "Incident niet gevonden". Er waren twee vensters met dezelfde naam in de code: dat van een IDS-incident en dat van een zaak op het tabblad *Incidenten* (1.142.0). Het laatste overschreef het eerste, dus een klik op een IDS-incident zocht in de verkeerde lijst. Nu heeft elk zijn eigen venster. Dit gold ook voor *Naar incident* in de aanvalskaart en de stappen in het venster *Waarom / Trigger / Actie*.
- De versiecontrole (ook in GitHub Actions) controleert voortaan dat er geen twee functies met dezelfde naam in de interface staan.

## 1.151.1 – 2026-11-03
### Opgelost
- **Compressie en cache van de webserver**: het grootste bestand van de interface, `app.js` (bijna 1 MB), werd niet verkleind verstuurd. Rocky Linux 10 noemt JavaScript `text/javascript`, en de Apache-instellingen van RzMon noemden alleen `application/javascript`. Nu gaat het met gzip: van 943 kB naar 280 kB, zo'n 70% minder.
  - `install-rocky.sh` zet dit voortaan in `/etc/httpd/conf.d/rzmon.conf`; dat gebeurt vanzelf bij de update. Ook de wereldkaart (`.json`) wordt verkleind, en alle bestanden van de interface krijgen `Cache-Control: immutable` (de browser vraagt ze pas na een update van RzMon opnieuw op).
  - De kant-en-klare stukjes voor Apache en nginx op *Systeem → Prestaties en fouten* zijn bijgewerkt.
  - De controle op die pagina kijkt nu eerst naar wat de browser echt binnenkreeg. Achter een proxy (bv. SWAG) gaf de oude controle soms ten onrechte "geen compressie".

## 1.151.0 – 2026-11-03
### Nieuw
- **Gezondheid opgedeeld over Systeem**: alles wat op *Overzicht → Gezondheid* stond, staat nu waar het hoort.
  - *Systeem → Database en server* heeft twee tabbladen. **Database**: opslag en bewaartermijnen, de databaseverbinding, het databasewachtwoord en het nieuwe blok **Gebruik van de database** (grootte, groei, wanneer de disk vol is, de tabellen en *Database optimaliseren*). **Server**: *Server en PHP*, de **systeemcheck** (PHP, extensies, rechten, PHP-omgeving) en de **cron-regel**.
  - Nieuwe pagina **Systeem → Prestaties en fouten**: snelheid (OPcache, compressie, de traagste verzoeken, agentrapporten en cron-onderdelen), de duur van een cron-ronde, de traagste checks en de **PHP-fouten** van de laatste 24 uur.
  - *Gezondheid* is weg uit *Overzicht*; een oude link of bladwijzer brengt je vanzelf naar *Database en server → Server*.
- Een aandachtspunt over de database (geheugen of groei) krijgt zijn bolletje nu bij *Gebruik van de database*.

## 1.150.0 – 2026-11-03
### Nieuw
- **Zijbalk inklappen**: onderaan de zijbalk staat **« Inklappen**. Daarna zie je alleen de iconen (met de tellers, zoals bij IDS en Incidenten); wijs een icoon aan voor de naam. **» Uitklappen** maakt hem weer breed. RzMon onthoudt je keuze per gebruiker, op elk apparaat. Op een tablet en telefoon verandert er niets.
### Opgelost
- **Accountmenu** (je naam onderaan de zijbalk): het menu was breder dan de zijbalk en werd afgekapt, met een schuifbalk eronder; *Thema* en *Taal* vielen half weg. Het menu zweeft nu boven de pagina en past altijd helemaal, ook met de zijbalk ingeklapt.

## 1.149.3 – 2026-11-03
### Opgelost
- **Status → Versleuteling van de agents** gaf ten onrechte "staat uit of er is nog geen sleutel" na *Alle agents opruimen*. Dat wist de oude algemene sleutel juist bewust, omdat alle agents dan hun eigen sleutel hebben. Nu is het groen (*alle agents versleuteld met hun eigen sleutel*); alleen als er nog agents zonder eigen sleutel zijn, krijg je een waarschuwing.

## 1.149.2 – 2026-11-03
### Opgelost
- **Aanvalskaart**: de filterbalk (periode, server, land, soort, richting en de schakelaar **Stromen | Wereldkaart**) was samengedrukt tot een dun streepje, omdat hij dezelfde naam had als de balkjes bij *Herkomst*. Hij staat er weer gewoon.
- **Aanvalskaart**: was het tabblad *Aanvalskaart* al gekozen toen je de pagina opende, dan bleven de lijnen tussen bron en doelwit leeg. Ze worden nu getekend zodra de kaart zichtbaar is (en opnieuw als het venster smaller of breder wordt).

## 1.149.1 – 2026-11-03
### Opgelost
- Achter de schermen: de code van de aanvalskaart is herschreven zodat de automatische codecontrole (PHPStan) hem goed leest. Voor jou verandert er niets.

## 1.149.0 – 2026-11-03
### Nieuw
- **🗺️ Aanvalskaart** (*IDS → Aanvalskaart*): in één oogopslag waar een aanval vandaan komt, welke server of welk apparaat wordt aangevallen, via welke dienst of poort, en of het IP-adres geblokkeerd is.
  - **Stromen**: bronnen links, doelwitten rechts (met een icoon per soort apparaat), en lijnen met dienst en poort ertussen. Rood is kritiek, oranje een waarschuwing, en de dikte staat voor het aantal pogingen. De bolletjes bewegen in de richting van het verkeer; uitgaand verkeer (een apparaat van jou dat naar buiten belt) is paars en loopt de andere kant op.
  - **Wereldkaart**: landen gekleurd naar het aantal pogingen, met bogen naar je eigen netwerk. De kaart zit in RzMon zelf (Natural Earth, publiek domein); er gaat niets naar een kaartdienst.
  - **Filters** op periode, server, land, soort aanval en richting, en tegels met aanvallen, bronnen, doelwitten en hoeveel er geblokkeerd zijn.
  - **Popup** bij een klik op een bron of lijn: bron → dienst → doelwit, de feiten, wat er over het IP bekend is en de tijdlijn, met *Overal blokkeren* en *Naar incident*.
- **Dashboard**: een kaartje *Aanvallen (24 uur)* met de wereldkaart en een link naar de aanvalskaart.
- Incidenten krijgen een **poort, protocol, dienst en richting** (in of uit). Bij oudere incidenten leidt RzMon ze af uit wat er al in staat. De database wordt vanzelf bijgewerkt.

## 1.148.0 – 2026-11-03
### Nieuw
- **Instellingen zonder gele balken**: lange uitleg staat weer gewoon als grijze tekst op de witte kaart, helemaal leesbaar, in plaats van ingeklapt in een oranje ⓘ-blok.
- **Aandacht nodig** bovenaan een pagina is nu een echte **oranje balk** (rood als er iets moet gebeuren). Klik op een punt en je gaat naar de kaart waar het over gaat.
- **Bolletje bij de titel**: een kaart met een aandachtspunt krijgt een 🟠/🔴 bolletje achter de titel (bijvoorbeeld *Beveiligde verbinding met de agents*), zodat je meteen ziet wáár het probleem zit.

## 1.147.2 – 2026-11-03
### Opgelost
- **Instellingen → Overzicht → Status** gaf "Invalid response from server" als de PHP-extensie **sodium** ontbreekt (standaard op Rocky Linux). RzMon kon de handtekening van de agent dan niet controleren en liep vast. Nu toont Status een waarschuwing met de oplossing; de agents controleren de handtekening zelf gewoon.
- `install-rocky.sh` installeert `php-sodium` voortaan mee, ook bij een update. Met de hand: `sudo dnf -y install php-sodium && sudo systemctl restart php-fpm`.
- De installatiecontrole toont nu ook of de extensies **sodium** en **zlib** er zijn. Zonder zlib vraagt RzMon de agents niet meer om gecomprimeerde rapporten.

## 1.147.1 – 2026-11-03
### Opgelost
- De agenttest in GitHub Actions controleert de compressie nu ook op kale systemen, waar een rapport kleiner is dan 2 kB.
- **Nieuwe agent 1.73.1** (alleen een instelling voor die test).

## 1.147.0 – 2026-11-03
### Nieuw
- **Gecomprimeerde rapporten** van agents (agent 1.73.0 nodig): RzMon pakt ze uit (ook versleuteld) en laat agents weten dat het kan. Hooguit 64 MB uitgepakt; een kapot of te groot ("zip-bom") rapport wordt geweigerd.
- **De agent bestaat nu uit modules** in `agent/src/` (bijvoorbeeld `25-versleuteling.sh`, `90-versturen.sh`), samengevoegd tot één bestand met `tools/build-agent.sh`. Servers krijgen nog steeds één ondertekend bestand. De versiecontrole (ook in GitHub Actions) controleert dat het samengevoegde bestand klopt.
- **Nieuwe agent 1.73.0**, met twee reparaties: achtergrondprocessen hielden de vergrendeling vast (waardoor een run soms werd overgeslagen), en foutmeldingen van de agent verdwenen sinds 1.68.0 naar het niets.

## 1.146.0 – 2026-11-03
### Nieuw
- **Aanvalspad en impact** per server: klik op het risicogetal op het dashboard (of *🎯 Aanvalspad* in een incident) voor de open poorten met pakket en ergste kwetsbaarheid, de open incidenten en de servers die ervan afhangen.
- **Doelen en "na de actie"** op Analyse: melding binnen 5 minuten na een storing (doel 95%), agents rapporteren (doel 99,5%), hoe vaak zelf herstellen lukt, hoeveel automatische blokkades vroegtijdig zijn opgeheven, en slimme drempels die méér warnings gaven.
- **Rapport als PDF**: de eerste pagina is nu *In één oogopslag*: score, tijd tot melding (MTTD) en tot opgelost (MTTR), de doelen met ✔/✘ en de 5 grootste risico's.
- Nieuwe luisterpoorten als afwijking bestonden al (IDS → Afwijkingen, *Luistert op een nieuwe poort*); daar is niets aan veranderd.

## 1.145.0 – 2026-11-03
### Nieuw
- **Licentie: GPL-3.0** (`LICENSE`). Je mag RzMon gebruiken, aanpassen en verspreiden; wie een aangepaste versie verspreidt, moet de broncode daarvan ook vrijgeven.
- **`SECURITY.md`**: hoe je een lek privé meldt, welke versies reparaties krijgen, een threat model op één pagina, en de publieke signing-sleutel met vingerafdruk en hoe je een agent zelf controleert.
- **Highlights** bovenaan deze changelog: de laatste vijf versies in één zin per versie.
- **Strengere controle in GitHub Actions**: PHPStan op niveau 4 (wat er al was in `phpstan-baseline.neon`, alleen nieuwe meldingen maken CI rood) en tests voor de versleutelde verbinding met de agents (replay, gewijzigde inhoud, verkeerde sleutel, te oud, sleutelwissel, ondertekende GET, koppelcode).

## 1.144.0 – 2026-11-03
### Nieuw
- **Dashboard opnieuw ingedeeld**: bovenaan één zin hoe het ervoor staat, dan **Nu doen** (open incidenten en aandachtspunten samen, op urgentie), dan de **servers die aandacht vragen**, en daarna de rest compact.
- **Eén urgentie** (0–100) voor Incidenten en Nu doen: ernst, hoe lang al, bereikbaar van buiten, servers die ervan afhangen en beveiliging, met de redenen erbij.
- **Risico per server** (0–100): open incidenten, bereikbare kwetsbaarheden, hardening, agent (stil of onversleuteld) en afwijkingen. Op het dashboard, in de REST API (`risk` bij `/hosts`) en als MQTT-sensor *Risico*.
- **Incidenten samenvoegen**: IDS-meldingen op dezelfde server met hetzelfde IP (binnen 6 uur), of een aanvalsketen, worden één incident met stappen, bijvoorbeeld brute force → login → proces. In het incident ook het **pad** (internet → poort → server → afhankelijke servers) en, bij een actief misbruikte kwetsbaarheid, op welke poort het pakket luistert.

## 1.143.0 – 2026-11-03
### Nieuw
- **Beveiligingsheaders**: elke pagina krijgt een Content-Security-Policy (alleen de eigen scripts van RzMon, met een nonce), *nosniff*, een zuinige Referrer-Policy en geen toegang tot camera, microfoon of locatie. Insluiten in Home Assistant blijft werken; beperken kan met `frame_ancestors` in `config.php`, uitzetten (noodknop) met `'csp' => false`.
- **Wachtwoorden met Argon2id**. Bestaande wachtwoorden blijven werken en worden bij je volgende login ongemerkt omgezet; je hoeft niets te doen.
- **GitHub Actions**: nieuwe workflow *Beveiliging* met PHPStan, een controle op geheimen in de repo (`tools/check-secrets.sh`) en een controle op inline scripts zonder nonce.

### Opgelost
- Eén knop in het venster *Beveiliging van een server* (negeren) gebruikte een inline script; nu gewoon via de pagina zelf.

## 1.142.0 – 2026-11-03
### Nieuw
- **Incidenten**: een nieuw tabblad met één lijst uit monitoring (een check die minstens 5 minuten critical is), IDS (critical) en kwetsbaarheden (actief misbruikt). Per incident een status (open, in behandeling, opgelost), een eigenaar, notities en een tijdlijn. Herstelt de bron, dan gaat het incident vanzelf naar opgelost.
- **Rapport als PDF**: op *Analyse* opent **📄 Rapport (PDF)** een afdrukbaar rapport over de gekozen periode; bewaar het met *Opslaan als PDF*.

### Opgelost
- Een test liep rond 04:00 UTC vast op een dubbele rij (alleen de testsuite).

## 1.141.0 – 2026-11-03
### Nieuw
- **Kwetsbaarheden: risicoscore** van 0 tot 100 per pakket: CVSS, actief misbruikt (KEV), kans op misbruik (EPSS) en of het pakket op het netwerk luistert. De lijst staat op risico, met een filter *🔥 Hoog risico* (70 of meer).
- **Risico accepteren tot een datum**: 30, 90, 180 dagen, 1 jaar of voor altijd, met een verplichte reden. Daarna telt de kwetsbaarheid vanzelf weer mee. In het venster van de CVE zie je wie hem accepteerde en tot wanneer, met **Opheffen**. Bestaande acceptaties blijven voor altijd gelden.
- **Gecontroleerd na bijwerken**: na bijwerken via de agent laat de volgende scan zien hoeveel kwetsbaarheden echt opgelost zijn, en welke bijgewerkte pakketten nog iets open hebben. Bovenaan staat *Opgelost (30 dagen)*.
- **SBOM-export** per server (*⤓ SBOM*): de softwarelijst met kwetsbaarheden als CycloneDX 1.5, voor andere scanners of Dependency-Track.

## 1.140.0 – 2026-11-02
### Nieuw
- **ntfy** als meldkanaal: gratis pushmeldingen via [ntfy.sh](https://ntfy.sh) of je eigen ntfy-server, naast of in plaats van Pushover (*Instellingen → Meldingen → Kanalen → ntfy*). Met server, onderwerp en eventueel een toegangstoken of gebruiker:wachtwoord, en een testknop. Bij een storing zit er een knop ✔ Bevestigen onder het bericht.
- In de meldregels heet het kanaal nu **📲 Push**: dat is Pushover en/of ntfy, wat aan staat. Je bestaande keuzes blijven gelden.
- De **waakhond** meldt ook via ntfy (agent 1.72.0 nodig).
- **Nieuwe agent 1.72.0**.

## 1.139.0 – 2026-11-02
### Nieuw
- **Ondertekende agent-updates**: elke nieuwe agent wordt in GitHub ondertekend (workflow *Agent ondertekenen*, met het geheim `AGENT_SIGN_KEY`). Agents vanaf 1.71.0 installeren een update alleen als de handtekening klopt, ook als RzMon zelf zou zijn overgenomen.
- RzMon levert de handtekeningen uit (`agent_script_sig`, `agent_install_sig`), laat bij *Status → Agents* zien of de agent ondertekend is, en in de Agent Manager of de laatste update gecontroleerd is.
- **Nieuwe agent 1.71.0**.

## 1.138.0 – 2026-11-02
### Nieuw
- **Nieuwe checks**:
  - **DNS**: geeft een naam antwoord (A, AAAA, MX, TXT, CNAME, NS), eventueel via een eigen DNS-server, met de waarde die je verwacht.
  - **Tijd (NTP)**: de klok van een server met de agent, of een NTP-server (bv. je router) die RzMon zelf vraagt; afwijking in ms.
  - **Schijfgezondheid (SMART)**: gezondheidstest, temperatuur, slijtage van SSD's en NVMe, vervangen en twijfelachtige sectoren.
  - **UPS (NUT)**: op de batterij, bijna leeg, lading, resterende tijd en belasting.
  - **MariaDB / MySQL**: verbinden en inloggen, verbindingen in gebruik, trage query's; het wachtwoord gaat nooit naar de browser.
  - Klok, schijfgezondheid en UPS: agent 1.70.0 nodig.
- **HTTP-check uitgebreid**: methode (GET, POST, HEAD, PUT) met body, een tekst die in het antwoord moet staan, of een JSON-veld met een waarde (bv. `status` = `ok`).
- **Nog niet bewaakt** stelt schijven, UPS'en en de klok voor zodra de agent ze meldt.
- **Nieuwe agent 1.70.0**.

### Veiligheid
- Een HTTP-check vraagt alleen `http://` en `https://` op, en nooit link-local adressen zoals de metadata-dienst van clouds (`169.254.169.254`), ook niet na een doorverwijzing. Doorverwijzingen worden nu stap voor stap gecontroleerd.

## 1.137.0 – 2026-11-02
### Nieuw
- **Nieuwe agent 1.69.0**: sneller en niet meer onterecht "stil" (agent 1.69.0 nodig):
  - een **hartslag** tijdens een lange run telt als contact (in de Agent Manager: *⏳ bezig sinds …*);
  - **ingehaalde metingen** uit de wachtrij van de agent komen op hun echte tijd in de grafieken, zonder dubbele punten;
  - commando-checks draaien op de achtergrond.
- **Agent Manager**: hoe lang de laatste run duurde en welke onderdelen het traagst waren, en wat de agent op die server kan (podman, docker, zpool, smartctl …).
- **Docker**: containers van Docker verschijnen naast die van Podman, met dezelfde checks. *Container (Podman)* heet nu *Container (Podman/Docker)*.

## 1.136.0 – 2026-11-02
### Nieuw
- **Bewaartermijnen in te stellen** (*Instellingen → Systeem → Database en server → Opslag*): elke meting (standaard 30 dagen), daarna **uurgemiddelden** (180 dagen) en **daggegevens** (2 jaar, was vast ruim een jaar). Een meting gaat pas weg als zijn uur is samengevat; lager zetten ruimt meteen op.
- **Grafieken van 90 en 180 dagen** in het venster van een check, uit de uurgemiddelden.
- **Groei van de database**: hoe groot hij is en hoeveel er per dag bijkomt; bij ongewone groei een oranje punt bij *Status*.
- In het venster van een check: **hoe lang de laatste uitvoering duurde**.

## 1.135.0 – 2026-11-02
### Nieuw
- **Zijbalk**: op een breed scherm staat het menu links, met onderaan Instellingen, zoeken en je account. Smaller blijven de tabbladen bovenaan, op de telefoon de balk onderaan.
- **Mooiere thema's**: donker is nu diep marineblauw (controlekamer), licht iets meer contrast. Je keuze (auto, licht of donker) wordt **per gebruiker** bewaard en geldt op elk apparaat.
- **Dashboard**: tegels voor **Hosts**, **Meldingen**, **Kritieke CVE** en **Agents** (hoeveel er rapporteren, stil zijn of oud), een grafiek **resourcegebruik over 24 uur** (CPU en RAM) en **recente incidenten**.
- **Onbekend is nooit groen**: een server zonder gegevens krijgt op het Dashboard een grijs ringetje.

## 1.134.0 – 2026-10-31
### Nieuw
- **Nieuw Dashboard: zo staat het ervoor** 🧭: de startpagina met alles samen. Een totaalscore; tegels voor Monitoring, Beveiliging (IDS), Kwetsbaarheden en Netwerk; *Nu aandacht nodig* uit alle onderdelen; een netwerkkaart (internet → router en switches → per soort apparaat, elk met zijn status); servers met CPU, RAM en disk; grafieken van beschikbaarheid, IDS-gebeurtenissen en CVE's per ernst; netwerk (apparaten, DNS-blokkades, wifi) en de laatste gebeurtenissen. Over 7, 30 of 90 dagen, in licht en donker, ook op de telefoon.
- Het vorige dashboard heet nu **Monitoring** (op de telefoon *Checks*); het adres `#dashboard` blijft werken.

## 1.133.1 – 2026-10-31
### Opgelost
- **Nieuwe agent 1.68.0**: installeren met een koppelcode gaf soms *Rapport mislukt: invalid or expired pairing code* door twee runs tegelijk; zie de changelog van de agent.

## 1.133.0 – 2026-10-30
### Nieuw
- **Handmatige back-ups opruimen** (*Instellingen → 💾 Back-up → Handmatige bewaren*): zoveel back-ups die je met *Nu back-up maken* maakte blijven staan, de oudere gaan weg. Opruimen gebeurt meteen bij opslaan en na elke nieuwe back-up; je ziet hoeveel er zijn weggehaald. Standaard **0 = alles bewaren**, dus na de update verdwijnt er niets. Geüploade back-ups blijven tot je ze zelf verwijdert.
- **Aandacht nodig** bovenaan een onderdeel van de instellingen met een 🟠/🔴 bolletje: elk punt met wat er mis is en, waar dat kan, de knop of de opdracht om het op te lossen. Is het opgelost, dan verdwijnt het blok vanzelf.

### Opgelost
- Lager zetten van *Bewaren* (automatische back-ups) ruimt nu meteen op, niet pas bij de volgende back-up.

## 1.132.0 – 2026-10-30
### Nieuw
- **Uitzonderingen voor IDS en endpoint-bewaking** (*🛡️ IDS → 🔏 Regels → 🛡️ Uitzonderingen*): wat in een bepaalde situatie normaal is. Geen melding, niet ingrijpen en niet meetellen voor afwijkingen; wel een groene regel *✔ toegestaan · uitzondering: naam* in Live.
  - Per server, per **groep** (soort apparaat) of overal; voor één regel of alle; met voorwaarden: programma, ouderproces, gebruiker, opdracht, pad (met `*` en `**`), IP-adres of netwerk, poort, container en tekst. Geldig altijd of 1/7/30 dagen, met een reden en een teller (hoe vaak raak, wanneer laatst).
  - **Sets met één knop**: *Systeemonderhoud* (pakketbeheer, dracut, privé-tijdmappen, run-parts, logrotatie), *Containers*, *Plex* en *Back-up naar de cloud*, met per regel hoe vaak hij de laatste 30 dagen raak zou zijn.
  - **Voorstellen uit je meldingen**: wat de laatste 30 dagen vaak terugkwam, met het aantal en de servers; aanvinken en in één keer toevoegen.
  - **Exporteren en importeren** als JSON.
  - Nooit uit te zonderen: malware (YARA), `/dev/shm`, lokaas, bekende kwade adressen, aanvallen op je webserver en ketens. Aanmaken vraagt je wachtwoord en komt in het logboek.
- **Nieuwe agent 1.67.0**: herkent RzMon en zichzelf betrouwbaarder (zie hieronder).

### Opgelost
- **RzMon zag zichzelf als aanvaller**: op de RzMon-server gaven het opzoeken van DNS-namen, de netwerkscan (`xargs … ping`) en de cron een *webshell*-melding (op RL04 tienduizenden keren), en op alle servers gaven het rapport van de agent (`curl`), zijn hardening-check en het zoeken naar bestanden Sigma-meldingen. RzMon zet nu een geheim kenmerk in alles wat het zelf start; RzMon en de agent (1.67.0) herkennen dat, en ook de cron van RzMon en wat een run van de agent start. Het kenmerk wordt nergens bewaard of getoond.

## 1.131.3 – 2026-10-29
### Opgelost
- **Onterecht "versie 1.66.1 (nieuwste undefined)" met ⬆ Bijwerken** bij alle agents in *Nu aandacht nodig*: het Agents-overzicht werd soms opgebouwd voordat de rest van de pagina het nieuwste agentnummer kende, en dan leek elke agent verouderd. Het overzicht krijgt dat nummer nu zelf mee.

## 1.131.2 – 2026-10-29
### Opgelost
- **Waarom staat er een stip?** De oranje en rode stippen in de zijbalk van de instellingen zeiden alleen *Aandachtspunt*. Ga je er nu met de muis op staan, dan zie je welke punten het zijn (bijvoorbeeld *🟠 Alleen agents met een eigen sleutel: … zet dit aan*). Alles staat ook bij *Overzicht → Status*.

## 1.131.1 – 2026-10-29
### Opgelost
- **Agents-overzicht loopt live mee**: de kaarten (versie, verbinding, contact) werden maar één keer geladen. Na een update bleef bijvoorbeeld *v1.66.0 ⬆* staan terwijl de Agent Manager al 1.66.1 liet zien. Ze worden nu hooguit elke 30 seconden bijgewerkt.
- **"https via proxy" alleen als het echt via de proxy gaat**: draait je reverse proxy (bijvoorbeeld SWAG) op dezelfde server als een agent, dan kwam die agent rechtstreeks binnen vanaf het IP van de proxy en noemde RzMon dat "via proxy". Nu telt alleen een verzoek dat de proxy echt heeft doorgestuurd (met `X-Forwarded-…`); anders staat er gewoon *https*.

## 1.131.0 – 2026-10-29
### Nieuw
- **Geheugen van de database** bij *Instellingen → Overzicht → Status*: past de database niet in het geheugen van MariaDB (standaard maar 128 MB), dan staat er een ⚠️ met de regel voor `/etc/my.cnf.d/rzmon.cnf` (ongeveer 40% van het geheugen van de server). RzMon past de instellingen van MariaDB niet zelf aan.

### Opgelost
- **Agentrapporten veel sneller**: de endpoint-bewaking (EDR) schreef elke gebeurtenis twee keer apart weg, en elke keer wachtte de database tot de schijf het bevestigde. Bij honderden gebeurtenissen per rapport duurde een rapport zo gemiddeld 7 seconden en soms meer dan een minuut. Nu gaat alles van één rapport in één keer.
- **Checks sneller**: wat er na een meting wordt opgeslagen (resultaat, status, afwijking) gaat ook in één keer. De **diskvoorspelling** rekende bij elke beoordeling een week aan metingen door (ongeveer 10.000 per disk); de trend wordt nu hooguit eens per half uur opnieuw berekend. Hoeveel dagen het nog duurt tot de disk vol is, volgt wel elke meting.

## 1.130.1 – 2026-10-29
### Opgelost
- *✗ Geen antwoord van de update na 10 minuten* bleef in de Agent Manager staan, ook als de agent daarna met de hand was bijgewerkt en al de nieuwste versie draaide. Zodra de agent op de nieuwste versie rapporteert, staat er nu *✔ bijgewerkt naar …*.

## 1.130.0 – 2026-10-29
### Nieuw
- **Installatiecommando met https als agents alleen via https mogen**: staat *Agents alleen via https* aan (voor alle servers of voor deze server) en begint de Basis-URL met `http://`, dan gebruikt het commando in de Agent Manager (ook TrueNAS en de Home Assistant-add-on) hetzelfde adres met `https://`. De agent komt zo meteen op https te staan; met de hand aanpassen hoeft niet meer. Onder het commando staat waarom (🔒). Staat het voor één server uit, dan blijft het commando voor die server http.

### Opgelost
- **Vingerafdruk ook als je RzMon via http opent**: RzMon bepaalde de vingerafdruk van zijn eigen certificaat alleen als je browser via https verbonden was. Via http kwam er geen `--pin` in het commando, en een agent op https liep dan vast op het eigen (self-signed) certificaat. RzMon kijkt nu ook zelf op poort 443 en zet de vingerafdruk in het commando.

## 1.129.0 – 2026-10-29
### Nieuw
- **Nieuwe agent 1.66.1** (zie de [changelog van de agent](agent/CHANGELOG.md)): `rzmon-agent-setup --update` werkt weer met het eigen (self-signed) certificaat van RzMon (ook na `--cleanup`), de agent wacht 50 seconden op RzMon in plaats van 20, en stuurt de softwarelijst niet meer elke minuut opnieuw als er geen antwoord kwam.
- **Hoe lang een agentrapport duurt, per onderdeel**: bij *Instellingen → Overzicht → Gezondheid → Snelheid* staat nu *Onderdelen van een agentrapport* (ontvangen, meetwaarden, logins, IDS, weblogs, EDR, ketens, checks, software). Duurt een onderdeel ergens langer dan 5 seconden, dan staat het blok open. Zo zie je waarom een agent *geen antwoord binnen … seconden* meldt.

## 1.128.0 – 2026-10-29
### Nieuw
- **Externe URL** bij *Instellingen → Database en server → Server en PHP*: het adres waarop RzMon van buiten bereikbaar is (bijv. `https://status.voorbeeld.nl`). Leeg = niet gebruikt; je bestaande Basis-URL blijft zoals hij is.
- **Geheime link van de statuspagina: Lokaal of Extern.** Met de schakelaar *🏠 Lokaal | 🌐 Extern* naast *Geheime link* kies je welk adres in de link staat: de Basis-URL (binnen) of de externe URL (buiten). De sleutel blijft dezelfde, dus beide links werken tegelijk. Zonder externe URL staat *Extern* grijs, met een link naar Server en PHP.

### Opgelost
- Met *Alleen https* aan werd de statuspagina op een ander adres dan het beheeradres doorgestuurd naar het beheeradres. Op de externe URL opent hij nu gewoon; de rest van RzMon blijft alleen via het beheeradres bereikbaar.

## 1.127.1 – 2026-10-29
### Opgelost
- **Geen melding meer bij een kernel-update**: *Nieuw programma in een tijdelijke map* ging af als `dracut` een nieuwe initramfs bouwde (bijv. `/var/tmp/dracut.CbpkW9/initramfs/usr/bin/ps`). De werkmap van dracut (`/tmp` of `/var/tmp`, `dracut.` + 6 tekens) wordt nu overgeslagen. Een programma in een andere map, of met een naam die er alleen op lijkt, geeft nog steeds een melding, en YARA en de regel voor verborgen mappen kijken ook in de werkmap van dracut.

## 1.127.0 – 2026-10-29
### Nieuw
- **Bevestigen met je wachtwoord in een eigen venster** bij installeren (EDR-onderdelen), een server isoleren en een gebruiker vergrendelen: een strak venster met titel, uitleg, een wachtwoordveld met 👁 om het even te tonen, en *Annuleren* / *Bevestigen*. Gevaarlijke acties hebben een rode knop.

### Opgelost
- Bij deze bevestigingen stond je wachtwoord **leesbaar** in de pop-up van de browser. Het veld is nu verborgen (puntjes) en de browser kan het als wachtwoord herkennen. Op je LAN zonder account typ je zoals voorheen het woord (bijv. INSTALLEREN).

## 1.126.0 – 2026-10-29
### Nieuw
- **Vensters iets breder**: gewone vensters 680 px (was 560), brede vensters 980 px (was 900). Op de telefoon blijven ze schermbreed.
- **Toelichting achter de titel van een veld** in de hele interface: *Critical vanaf (ms)*, *Basismeting (uren) eerst alleen vastleggen wat normaal is*, in plaats van op een eigen regel tussen titel en veld. Eenheden staan tussen haakjes. Lange toelichtingen blijven een ⓘ.

## 1.125.0 – 2026-10-29
### Nieuw
- **Eigen pakketnamen bij installeren** (**agent 1.66.0 nodig**): in de Agent Manager staat bij een ontbrekend onderdeel van de endpoint-bewaking, onder *Commando*, een veld met de pakketten. Pas ze aan (bv. `audit audispd-plugins`) en klik op **Met deze pakketten installeren**. Het voorbeeld van wat de agent uitvoert loopt mee terwijl je typt. Alleen gewone pakketnamen (hooguit 10). Je bevestigt met je wachtwoord en het komt in het logboek.
- Nieuwe agent 1.66.0.

## 1.124.0 – 2026-10-29
### Nieuw
- **Commando bij installeren** (Agent Manager → *Endpoint-bewaking*): onder elk ontbrekend onderdeel staat een klein uitklapmenu **Commando**. Daarin zie je precies wat de agent uitvoert (als root, bv. `dnf -y install audit` en `systemctl enable --now auditd`) en het commando om het zelf op de server te doen, met een kopieerknop.

## 1.123.0 – 2026-10-29
### Nieuw
- **De melding *ontbreekt: auditd · installeren?* per server uitzetten**: klik erop en kies **Niet meer tonen** (of **Installeren…**). Dat geldt per server en per onderdeel: mist er later iets anders, dan zie je dat wel. **Weer tonen** staat in de Agent Manager, bij *Functies*.

## 1.122.0 – 2026-10-29
### Nieuw
- **Niets meer dubbel** (deel 3 van 3):
  - **Status**: de 5 losse punten over agents zijn één regel **Agents**, en de punten over https één regel **Beheer via https**. Eronder staan alleen wat aandacht nodig heeft en de knoppen (bv. *Alles opruimen*).
  - **IDS-onderdelen aan of uit alleen nog op *IDS → Bescherming***. De drempels van een onderdeel stel je in met **⚙️** op de kaart, bijvoorbeeld brute force, honeypot, afwijkingen, ketens, blokkeerscore, webdiensten, uitgaand verkeer en landen.
  - Op de IDS-pagina's bij *Instellingen* staan de algemene instellingen, met een verwijzing naar Bescherming. De dubbele schakelaars en lege kopjes zijn weg. Er verandert niets aan wat aan of uit staat.

## 1.121.0 – 2026-10-29
### Nieuw
- **Agents in de stijl van het dashboard** (deel 2 van 3), bij *Instellingen → Agents → Overzicht*:
  - tegels voor online, nieuwste versie, eigen sleutel en versleuteld, en verbinding in orde;
  - **⚠️ Nu aandacht nodig**: per agent wat niet goed is, met **Bijwerken**, **Agent Manager** en **Alles opruimen**;
  - een **kaart per agent** met status, versie, laatste contact en badges (sleutel, versleuteld, https, ritme, realtime, IP-adres).
- **Agents → Standaardinstellingen**: wat voor alle agents geldt (bijwerken, ritme, offline, certificaatmappen, versleuteling en beveiligde verbinding) op één pagina.
- **Agent Manager als pagina** over bijna het hele scherm: status bovenaan, **Functies** en **Verbinding** naast elkaar, **Installeren of opnieuw koppelen** ingeklapt. Geen tabbladen en niets dat zijwaarts schuift, ook niet op de telefoon.

### Opgelost
- De instellingen per agent (versleuteling, certificaat vastzetten, IP-slot, alleen https) stonden zowel in de agenttabel als in de Agent Manager; nu alleen in de Agent Manager.
- De brede agenttabel (12 kolommen) schoof op kleinere schermen zijwaarts.

## 1.120.0 – 2026-10-29
### Nieuw
- **Beheerportal in een nieuw jasje** (deel 1 van 3): overzichtelijker en zakelijker.
  - **Nieuwe indeling** in 8 groepen met **lijn-iconen** (zoals de bovenbalk): Overzicht, Monitoring, Meldingen, **IDS** (nu een eigen groep), Beveiliging (met Toegang erin), Agents, Koppelingen en Systeem.
  - **Samengevoegd** wat bij elkaar hoort:
    - **Advies** met tabbladen voor *Slimme drempels*, *Voorstellen* en *Opschonen*;
    - **Wanneer melden** (meldregels, stille uren en alarmgedrag);
    - **Database en server**;
    - **Gezondheid** (de systeemcheck en de snelheid, nu onder Overzicht).
  - **Eén titel per pagina** met één korte zin eronder; de kaarttitel die hetzelfde zei is weg.
  - **Lange uitleg in een oranje ⓘ-blok** (de kleur van *AI* in het logo), ingeklapt tot één regel; klik voor de hele tekst. Blokken die direct na elkaar staan worden één blok.
  - **Schakelaars als rijen**: de tekst links, de schakelaar rechts.
  - **Titels zonder emoji**; kopjes binnen een pagina klein en rustig.
- Oude links (zoals `#settings/smart` of `#settings/server`) gaan vanzelf naar de nieuwe plek; teksten in RzMon verwijzen naar de nieuwe namen.

### Opgelost
- Op de telefoon schoven sommige instellingenpagina's zijwaarts (door een verborgen uitlegballon).

## 1.119.0 – 2026-10-29
### Nieuw
- **🚀 Snelheid** bij *Instellingen → Systeem → Systeemcheck*. Je ziet:
  - of OPcache aan staat;
  - of je webserver comprimeert en de bestanden laat bewaren in de browser (zo niet: een stukje config voor Apache en nginx);
  - de traagste verzoeken en agent-rapporten, en hoe lang elk onderdeel van een cron-ronde duurt (laatste 24 uur);
  - de tabellen met hun ongebruikte ruimte.
- Knop **🧹 Database optimaliseren**.
- Schakelaar **Snelheid meten** (standaard aan).
- **Meldingen** laadt standaard de laatste 7 dagen en de **IDS** de laatste 14 (open incidenten altijd allemaal). Ouder laden kan met de knop onderaan; zoeken haalt vanzelf alles op.
- Nieuwe installaties (`install-rocky.sh`): Apache comprimeert en de browser bewaart de bestanden van de interface 30 dagen.

### Opgelost
- **RzMon werd steeds trager**, ook bij weinig servers:
  - Elk verzoek las alle code van RzMon in (1,5 MB). Nu alleen wat nodig is: zonder OPcache ~35 ms → ~1 ms per verzoek.
  - Live bijwerken haalde elke paar seconden alles opnieuw op zodra de IDS iets nieuws zag, ook de meldingen en de IDS-pagina. Nu wordt alleen herladen wat veranderde.
  - Een trage pagina hield de sessie vast, zodat alle andere verzoeken van je browser moesten wachten. Leesverzoeken geven de sessie nu meteen vrij.
  - De beschikbaarheid (7 en 30 dagen) werd elke 2 minuten uit alle metingen berekend. Nu komt die uit de dagtotalen; in de test ging dat van ~420 ms naar ~13 ms. *7 dagen* telt nu per hele dag.

## 1.118.0 – 2026-10-28
### Nieuw
- **Bolletjes bij incidenten** (*IDS → Incidenten*): een bundel heeft een **blauw bolletje** (*7×*), een incident dat vaker gezien is een **paars bolletje** (*3×*) in plaats van de grijze *(3×)*. Met de muis erover zie je meer: bij een bundel de server, hoeveel open en van hoe laat tot hoe laat; bij een herhaling wanneer het eerst en laatst gezien is.
- Klik op het blauwe bolletje om de bundel open te klappen (zoals voorheen), en op de titel voor het incidentvenster.

### Opgelost
- De nummers onderin het incidentvenster lopen nu alleen door de incidenten van de regel waarop je klikte. Eerder kwamen er ook incidenten van dezelfde soort uit andere regels van die dag bij (bijvoorbeeld al afgehandelde).
- De knop **▶ Doorlopen** is weg: klik op de titel.

## 1.117.0 – 2026-10-28
### Nieuw
- **De pagina IDS in de stijl van het dashboard** (boven alle tabbladen):
  - een **score-tegel met ring**: de gemiddelde hardening-score, met 🔴 *Actie nodig*, 🟠 *Aandacht* of 🟢 *Rustig*; de modus (Leren/Blokkeren) staat nu als pil in de tellerbalk;
  - **⚠️ Nu aandacht nodig**: open critical-incidenten en aanvalsketens met **Afhandelen** en **⛔ IP blokkeren**; maximaal 5, de rest uitklappen. Niets dringends? Dan één regel;
  - **serverkaarten** voor servers met open incidenten: aantallen, hardening, blokkades en een staafje per dag over 7 dagen; de andere servers compact onder *✔ Rustig*;
  - **📊 Aanvallen per dag**: 14 dagen gestapeld per soort, uitklapbaar (standaard dicht);
  - de werkbalk van *Incidenten* op één regel.
- Schakelaar **Moderne weergave** bij *Instellingen → Beveiliging → IDS: detectie* (standaard aan); uit = de compacte weergave van voorheen.

## 1.116.0 – 2026-10-28
### Nieuw
- **Gebundelde incidenten doorlopen** (*IDS → Incidenten*): onderin het incidentvenster staan nummers (‹ 1 2 3 … 8 ›) voor alle incidenten van dezelfde soort, server en dag, met per nummer • open of ✔ afgehandeld en *3 van 8 · ✔ 2 afgehandeld · 6 open*. Bladeren kan ook met ← →.
- Na **Afhandelen**, **Dit is normaal** of **Heropenen** gaat het venster vanzelf door naar het volgende open incident van de bundel; is alles klaar, dan sluit het.
- **▶ Doorlopen** in de lijst opent een bundel meteen bij het eerste incident.
- Herhalingen binnen één incident: kies met **Gebeurtenis 1 2 3 …** welke gebeurtenis je ziet (nieuwste voorop).
- Bij een afgehandeld incident staat ook wanneer het werd afgehandeld.

## 1.115.0 – 2026-10-28
### Nieuw
- **🛡️ IDS → Bescherming**: alles wat het IDS doet, als kaarten per groep. Per kaart wat het ziet (met de drempel), de ernst, de actie (alleen melden, IP blokkeren, proces stoppen, server isoleren, vanzelf afhandelen), een schakelaar, hoe vaak het de laatste 7 dagen raak was (met *Toon incidenten*) en een aandachtspunt als het ergens niet werkt. Bovenaan de modus Leren of Blokkeren.
- **Waarom / Trigger / Actie bij elk incident**: waarom het een melding is (de regel en de drempel), wat het deed afgaan, en wat RzMon deed met de stand van nu (geblokkeerd tot, gestopt ✔, geïsoleerd, gedeblokkeerd door, verlopen). In de modus Leren staat erbij wat RzMon in Blokkeren zou doen. Ook in Pushover, en als label achter de titel in de lijst. Oude incidenten krijgen een eenvoudige versie.

## 1.114.0 – 2026-10-28
### Nieuw
- **✔ RzMon zelf is altijd toegestaan** (**agent 1.65.0 nodig**): wat de agent doet (en alles wat hij start), wat RzMon op zijn eigen server doet (webinterface, API en cron) en het verkeer met RzMon (rapporten, checks, netwerkscan) houdt het IDS nooit meer tegen: geen proces stoppen, niet blokkeren of isoleren, geen incident, en het telt niet mee voor afwijkingen, ketens of dreigingsinformatie.
- **Wel gelogd, in het groen** op *🛡️ IDS → 🛰️ Live*: per rapport één samengevatte regel (*✔ toegestaan · agent: 38 proces(sen)*, klik voor de lijst), en apart als een regel geraakt zou zijn (*zou … raken, maar is RzMon zelf*) of bij iets bijzonders (installeren, herstellen, bijwerken). Met de schakelaar *Toegestaan tonen*.
- Suricata, de DNS-controle en de weblogs herkennen de adressen van RzMon: een netwerkscan van RzMon wordt een groene regel in plaats van een incident.
- Nieuwe agent 1.65.0.

### Opgelost
- Een programma van een gewone gebruiker dat zich "rzmon-agent" noemde, werd door de endpoint-bewaking overgeslagen. Nu telt alleen de echte agent als RzMon.
- RzMon kon zijn eigen opzoeking van een DNS-naam (PHP die een shell start) aanzien voor een webshell.

## 1.113.0 – 2026-10-28
### Nieuw
- **🧭 DNS-controle via AdGuard** (IDS 2.0, deel 4): RzMon leest elke minuut de query-log van AdGuard Home en meldt per apparaat (ook zonder agent: tv, camera's, IoT) domeinen van malware en botnets (URLhaus, ThreatFox), wat AdGuard Safe Browsing tegenhield, antwoorden die naar een bekende aanvaller wijzen, mogelijke DNS-tunnels en verzonnen domeinen. Is het apparaat een server, dan telt het mee voor de ketens.
- **Suricata** (**agent 1.64.0 nodig**): de agent stuurt nieuwe alerts uit `eve.json` mee; ernst 1 is critical (en de aanvaller van buiten wordt geblokkeerd), ernst 2 warning, ernst 3 een signaal. Met de stap van een aanval (MITRE) erbij.
- **YARA** (**agent 1.64.0 nodig**): RzMon stuurt zijn eigen YARA-regels versleuteld naar de agents. Staat `yara` op een server, dan wordt elk nieuw bestand in tijdelijke mappen en elk nieuw script in webmappen gecontroleerd op webshells, cryptominers, reverse shells, IoT-botnets, Kinsing en rootkits. YARA installeren kan via de Agent Manager (optioneel).
- Instellingen in *IDS → Dreigingsinformatie → 🧭 Netwerk*.
- Nieuwe agent 1.64.0.

## 1.112.0 – 2026-10-28
### Nieuw
- **🌐 Dreigingsinformatie** (IDS 2.0, deel 3, *Instellingen → IDS → Dreigingsinformatie*): RzMon zoekt de IP-adressen en bestanden uit je incidenten op bij **AbuseIPDB** (met een veld voor je eigen API-sleutel en een knop *Sleutel testen*), **GreyNoise**, **Shodan InternetDB**, **CIRCL hashlookup**, **abuse.ch** (Feodo Tracker, URLhaus, en met een gratis Auth-Key ook MalwareBazaar en ThreatFox) en de lijst met **Tor-uitgangen**. Op de achtergrond, met een cache en een limiet per dag; er gaat alleen het IP-adres of de hash naar buiten.
- **Oordeel** per IP (bekende aanvaller, verdacht, scanner, onschuldig, Tor) bij het incident, en alle details bij het IP-adres in het incidentvenster, met links.
- **RzMon handelt ernaar**: een bekende aanvaller blokkeren (modus Blokkeren), een login vanaf een bekende aanvaller critical maken, een webaanval van een onschuldige scanner vanzelf afhandelen, een verbinding met een botnet-server meteen critical (en het proces stoppen), bekende malware critical. Elk los aan of uit.
- **Aanval op een lek dat de server echt heeft**: een webaanval met een CVE die volgens *🐞 Kwetsbaarheden* op die server openstaat, is critical, met het pakket en de versie die het oplost.
- **Melden bij AbuseIPDB** (standaard uit): wie RzMon automatisch blokkeert, hooguit één keer per dag per IP.
- abuse.ch Feodo Tracker (botnet-servers) hoort nu bij de bekende aanvallers die de agents vooraf blokkeren; Tor-uitgangen kun je daar ook bij zetten.

## 1.111.0 – 2026-10-28
### Nieuw
- **🧬 Afwijkingen** (IDS 2.0, deel 2): RzMon leert per server 14 dagen wat normaal is (welke programma's, wie ze start, gebruikers, verbindingen, luisterpoorten, landen, container-images en hoeveel er per uur gebeurt) en meldt daarna wat die server nog nooit deed. Elke afwijking krijgt een score; vanaf 40 wordt het een incident (warning), lager staat het alleen op de pagina. Per server *Leren afronden* of *Opnieuw leren*.
- **🔗 Ketens en combinaties**: RzMon kijkt na elk rapport of de meldingen van het laatste uur samen een aanval vormen: *webaanval gevolgd door code op de webserver*, *inloggen gevolgd door rechten of een achterdeur*, *programma binnengehaald en daarna contact naar buiten*, *meerdere stappen van een aanval*, *veel afwijkingen tegelijk* en *mogelijk verder het netwerk in* (een login vanaf een eigen server waar net een aanval was). Een keten is critical (Pushover), met alle stappen in volgorde. In de modus Blokkeren blokkeert RzMon de aanvaller en isoleert hij de server bij een webshell of malware.
- **🛡️ IDS → 🧬 Afwijkingen**: de leerstatus per server, de ketens en de afwijkingen op één pagina.
- **🛡️ IDS → 🧭 MITRE**: alles van de laatste 7, 30 of 90 dagen in de matrix van MITRE ATT&CK (versie 20), per stap van een aanval; klik op een techniek voor de meldingen. Ook te zien: welke technieken de regels herkennen.
- Instellingen in *IDS → Endpoint-bewaking → 🧬 Afwijkingen en ketens*.
- Payload-inspectie herkent nu ook WordPress File Manager (CVE-2020-25213).

### Opgelost
- *Ja, dit was ik* bij een endpoint-incident: RzMon stopte het proces daarna toch nog (alleen de melding bleef weg).

## 1.110.0 – 2026-10-28
### Nieuw
- **🛰️ Endpoint-bewaking** (IDS 2.0, deel 1; **agent 1.63.0 nodig**): de agent kijkt op het moment zelf mee naar nieuwe processen, gevoelige paden (passwd, sudoers, cron, systemd, SSH-sleutels, kernelmodules), verbindingen en luisterpoorten, nieuwe bestanden in `/tmp`, `/dev/shm` en de webmappen, en containers. RzMon toetst alles aan **eigen regels met uitleg** (webshell, reverse shell, `curl | sh`, cryptominer, programma's uit `/dev/shm` …) en aan **121 Linux-regels van SigmaHQ**. Een treffer wordt een IDS-incident met het bewijs erbij.
- **Zelf ingrijpen** (in de modus ⛔ Blokkeren, elk los aan/uit): **proces stoppen**, **IP blokkeren** of de **server isoleren** (24 uur). Het staat altijd in het incident, en een critical gaat naar Pushover. In de modus Leren wordt het alleen gemeld.
- **Per server aan/uit** in de Agent Manager (standaard aan), algemeen in *Instellingen → IDS → Endpoint-bewaking*.
- **Ontbrekende onderdelen onder de servernaam**: mist een server `auditd` of `inotify-tools`, dan zie je dat op het Dashboard en in de Agent Manager, met **installeren via de agent** (met bevestiging en je wachtwoord) of het commando om het zelf te doen.
- **Payload-inspectie van webverzoeken** (SWAG): RzMon decodeert verdachte verzoeken en herkent SQL-injectie, XSS, command injection, path traversal, Log4Shell, SSRF, SSTI en meer, bekende exploits met hun **CVE** en scanners zoals sqlmap. Eén incident per IP, met het verdachte stuk gemarkeerd; in de modus Blokkeren wordt het IP geblokkeerd.
- **Inspectie in het incidentvenster**: het programma, de opdracht, de ouder, de gebruiker, de verbinding of het bestand, de verzoeken, MITRE ATT&CK-technieken (klikbaar) en wat RzMon deed.
- **🛡️ IDS → 🛰️ Live**: alles wat de agents de laatste 3 dagen zagen, live bijgewerkt, met *Alleen treffers* en een filter per server. **🔏 Regels**: alle regels met uitleg en treffers, per regel aan of uit.
- Nieuwe agent 1.63.0.

## 1.109.0 – 2026-10-28
### Nieuw
- **⚡ Echt live**: RzMon bouwt het scherm niet meer elke keer opnieuw op, maar past alleen aan wat veranderde. Wat je openklapte (een server, een dag bij Meldingen, *Verbindingscontrole* in de Agent Manager), een menu, wat je typt en je scrollpositie blijven staan. Op Dashboard, Meldingen, IDS, Kwetsbaarheden en Netwerk.
- **Nieuwe meetwaarden meteen zichtbaar**: een waarde die verandert, licht even op en telt naar de nieuwe waarde; een check die van status wisselt, kleurt even mee; *"Laatste check … geleden"* telt door.
- **Meldinkje bij een nieuw probleem** rechtsonder (als er echt een melding uitging); klik erop en de check opent.
- **Het venster van een check werkt live bij** zolang het open is.

### Opgelost
- De Agent Manager klapte *Verbindingscontrole* na een paar seconden weer dicht.

## 1.108.2 – 2026-10-28
### Opgelost
- **Slim interval en melden na N**: met slim interval checkt RzMon bij een probleem elke 20 seconden, waardoor *melden na N* veel sneller bereikt werd (melden na 6 = 2 minuten in plaats van 6). Nu telt het ook in tijd: een check op *melden na 3* met een interval van 1 minuut meldt pas na 2 minuten, net als zonder slim interval. Een korte hapering blijft dus stil. De tabel bij *Slimme drempels* telt op dezelfde manier.

## 1.108.1 – 2026-10-28
### Opgelost
- **Slimme drempels, voorstel voor bestaande checks**: een dag met een warning telt nu net als een echte melding, pas als er zoveel metingen achter elkaar te hoog waren als de check vraagt (*melden na N*). Eerder telde één losse piek al, waardoor bv. een camera "8 van 8 dagen" kreeg. De cijfers worden vannacht opnieuw berekend.

### Nieuw
- **Duidelijkere uitleg** bij dat voorstel: kolommen *Dagen met warning – nu* en *– met slim*, een kolom **Waarom** in gewone woorden (bv. *✔ 6 dag(en) minder met een warning* of *geen winst*), en grijs voor checks waar slim niets oplevert.
- **Grillige checks**: piekt een check bijna elke dag even (zoals de webinterface van een camera), dan staat dat erbij, met in de popup van de check een tip: *melden na 3*, of een ping-check voor de bereikbaarheid.

## 1.108.0 – 2026-10-27
### Nieuw
- **Nieuw logo**: RzMon met een klein oranje **AI** erachter, in de bovenbalk, op het inlogscherm en in `brand/`.
- **💡 Slimme voorstellen** (*Instellingen → Checks → Slimme voorstellen*): elke nacht bekijkt RzMon de geschiedenis en stelt voor wat beter kan. Er verandert niets tot jij op **Toepassen** klikt; een genegeerd voorstel komt niet terug. Alles staat in het wijzigingslogboek, ook in 📊 Analyse.
  - **Melden na N**: een check die vaak kort hapert en vanzelf herstelt, krijgt een voorstel voor *melden na 2 tot 6 mislukte checks*; een check die lang wacht terwijl storingen altijd lang duren, een voorstel om meteen te melden.
  - **Vast onderhoudsvenster**: gaat iets steeds op hetzelfde moment kort mis (de back-up om 2:00, de herstart op zondag), dan een voorstel voor een vast venster, voor de server of één check.
  - **Afhankelijkheden**: volgens UniFi, of omdat een server steeds tegelijk uitvalt met een router of switch.
- **🗓️ Vaste onderhoudsvensters**: elke dag of op één weekdag een vaste tijd zonder meldingen, voor een server of één check. Zelf toe te voegen op dezelfde pagina.
- **⏫ Escaleren** (standaard uit, *Meldregels en stille uren*): een storing die niemand bevestigt, na een tijd nog een keer melden, een stap hoger (warning na 30 min als critical, critical na 15 min als noodmelding). Instelbaar, en niet tijdens de stille uren.
- **⏱️ Slim interval** (standaard uit): bij een probleem checkt RzMon een ping-, TCP-, HTTP- of SNMP-check elke 20 seconden; is alles een uur goed, dan mag het interval tot 2× zo lang. Beide instelbaar.
- **📈 Afwijkingen zonder drempels**: bij checks met een getal maar zonder drempels (verkeer, clients, processen, logregels, commando's) leert RzMon wat normaal is per uur, en meldt een flinke afwijking als ℹ️ (standaard alleen op de meldingenpagina).
- **💾 Disk groeit hard**: een ℹ️ als een disk in een uur 5 procentpunt (instelbaar) of meer groeit, ook ver onder de drempel.
- **🕵️ Oorzaak erbij**: in de eerste melding van een storing staat wat er vlak ervoor op die server gebeurde (update, herstart, wijziging in RzMon).
- **📥 Heartbeats leren hun ritme**: een warning als een heartbeat later is dan hij normaal binnenkomt, of als de meegestuurde waarde veel kleiner of groter is dan normaal.
- Alles apart aan en uit te zetten; een update verandert geen bestaande instellingen.

## 1.107.0 – 2026-10-27
### Nieuw
- **🧠 Slimme drempels**: RzMon leert per check wat normaal is, per uur van de week (maandag 3:00 is anders dan dinsdag 14:00), en zet daar de drempels op. Per check te kiezen: ✋ *Handmatig*, 🧠 *Slim* of 🧠🛡️ *Slim met vangnet* (vanaf een harde grens altijd critical).
  - Werkt bij ping, TCP, HTTP, CPU, RAM en SNMP (CPU, geheugen, interface, load, temperatuur, UPS, UniFi). Disks houden vaste drempels met de voorspelling.
  - Na 7 dagen gegevens; daarna elke nacht bijgesteld, hooguit 10% per nacht. Elke aanpassing staat in het wijzigingslogboek, terug te draaien.
  - Stijgt de normaalwaarde sluipend (een lek?), dan een ℹ️-melding, en dan schuiven de drempels niet mee omhoog.
  - In de popup van een check: wat nu normaal is, een weekgrafiekje en hoeveel dagen met een warning het met vaste en met slimme drempels was; in de grafiek de normale band.
  - **Nieuwe checks** krijgen de standaard uit *Instellingen → Checks → Slimme drempels* (standaard slim met vangnet). **Bestaande checks blijven handmatig**: daar staat een voorstel om ze om te zetten, ook in 📊 Analyse.
  - Gevoeligheid (rustig, normaal, scherp) voor alles en per check; ook voor meerdere checks tegelijk.
- **🔗 Storingen bundelen over servers heen**: gaan er binnen het bundelvenster meerdere servers mis, dan één bericht met de waarschijnlijke oorzaak (dezelfde server erboven, hetzelfde access point of dezelfde switch via UniFi, alle agents tegelijk stil, hetzelfde Proxmox-cluster). Uit te zetten bij *Alarmgedrag*.
- **🩹 Zelf herstellen** (agent 1.62.0 nodig): per check een service of container laten herstarten, of een eigen herstelcommando dat alleen óp de server staat. RzMon meldt pas als het niet helpt.
- **🐕 Waakhond** (agent 1.62.0 nodig): per agent aan te zetten in de Agent Manager. De agent stuurt zelf een Pushover-bericht als RzMon onbereikbaar is of de checks stilstaan.
- **⚡ Live bijwerken**: wijzigingen (storingen, meldingen, bevestigen, onderhoud) staan binnen een paar seconden op je scherm, zonder de pagina telkens helemaal te laden. Een groen bolletje bij *Laatste check* laat zien dat het werkt.
- **⌨️ Zoeken en doen (Ctrl+K)**: servers, checks, tabbladen, instellingen en IP-adressen, en met een woord als *onderhoud*, *nu*, *bevestig*, *grafiek*, *bewerk* of *blokkeer* meteen de actie. Op de telefoon met de 🔍-knop.
- **🟢 Statuspagina**: een eenvoudige pagina voor huisgenoten of klanten via een geheime link (ook van buiten), met de onderdelen die je kiest, een balk per dag over 90 dagen en een eigen mededeling. *Instellingen → Koppelingen → Statuspagina*.
- **🧪 Automatische tests** in GitHub: de agent op Debian, Ubuntu, Rocky, Fedora en Alpine (elk met zijn eigen awk), PHP-tests met een echte database en een rondje in de browser.
- *Nieuwe agent 1.62.0.*

### Opgelost
- **Installeren op MariaDB 11.7 of nieuwer** mislukte (*SQL syntax … near 'VARCHAR(200) NULL'*): de kolom `vector` is daar een gereserveerd woord. Gevonden door de nieuwe automatische tests.

## 1.106.2 – 2026-10-27
### Opgelost
- **📊 Analyse: de grafiekjes in de kerncijfers** staken onder de tegel uit en stonden naar rechts verschoven. Ze staan nu netjes onderaan in de tegel, op één lijn.
- Een grafiek met dagen zonder gegevens (bijvoorbeeld vóór de eerste meting) tekende een schuin vlak vanaf links; die dagen blijven nu leeg.

## 1.106.1 – 2026-10-27
### Opgelost
- **Nieuwe agent 1.61.1**: een proces met een backslash in zijn opdrachtregel maakte het rapport deels onleesbaar (*proc_list · Syntax error*), vooral op Debian en Proxmox. Werk de agent bij via de Agent Manager.

## 1.106.0 – 2026-10-27
### Nieuw
- **📊 Analyse**: een nieuw tabblad dat laat zien hoe het over langere tijd gaat, alleen voor beheerders en gebruikers (niet voor *alleen lezen*). Kies een periode (24 uur tot 365 dagen, of eigen datums); elk cijfer wordt vergeleken met de periode ervoor.
  - **Kerncijfers**: beschikbaarheid, storingen, gemiddelde hersteltijd, meldingen, IDS-incidenten en een score.
  - **🎯 Wat nu aanpakken**: concrete punten, de belangrijkste eerst (disks die vollopen, guests zonder back-up, flappende checks, riskante poorten, kwetsbaarheden met een update …), met een klik naar de plek waar je het oplost.
  - **Betrouwbaarheid, capaciteit, beveiliging, netwerk** (ook UniFi en AdGuard Home), **back-ups** en **meldingen en ruis**, met grafieken.
- RzMon houdt elk uur **dagtotalen** bij en bewaart die een jaar, ook als de losse meetwaarden al zijn opgeruimd. De eerste keer rekent RzMon terug wat er nog is.
- **Maandrapport per e-mail** op de 1e van de maand, zelf aan en uit te zetten (standaard uit), met **Nu versturen**.

## 1.105.2 – 2026-10-27
### Opgelost
- **SNMP: "Failure in sendto (Operation not permitted)"** krijgt nu uitleg: een firewallregel op de RzMon-server zelf houdt het pakket tegen, nog vóór het netwerk. Is er een server geïsoleerd, dan staat erbij welke (misschien de RzMon-server zelf), anders hoe je de regels bekijkt (`sudo nft list ruleset`).
- **De RzMon-server zelf isoleren kan niet meer**: dat legt alle checks stil (ping, SNMP en poorten naar netwerken buiten je *Lokale netwerken*).

## 1.105.1 – 2026-10-27
### Opgelost
- **UniFi: "gebruikersnaam of wachtwoord klopt niet" bij een zelf gehoste Network-app**, terwijl ze wel klopten. RzMon probeerde eerst het inlogadres van UniFi OS; een zelf gehoste controller antwoordt daar met *LoginRequired*, en RzMon stopte dan al. Nu probeert RzMon beide, en gebruikt bij de zelf gehoste controller ook de juiste CSRF-sleutel (nodig om te weren).
- Lukt inloggen niet, dan staat het antwoord van de controller erbij, en een account dat om een tweede stap (2FA of e-mailcode) vraagt, krijgt een eigen melding.

## 1.105.0 – 2026-10-27
### Nieuw
- **🖥️ Proxmox VE** (agent 1.61.0 nodig; *Nieuwe agent 1.61.0*). De agent op een Proxmox-host leest Proxmox zelf uit, en RzMon heeft er een nieuw checktype voor:
  - **Overzicht van de node**: een guest die automatisch moet starten maar uit staat, opslag die niet beschikbaar is, een ongezonde ZFS-pool, geen quorum (CRITICAL); een gepauzeerde of vergrendelde guest of een mislukte back-uptaak (WARNING).
  - **Eén guest**: draait hij, RAM-gebruik, en of de guest agent antwoordt.
  - **Back-ups**: de nieuwste back-up per guest (standaard 2 dagen warning, 7 dagen critical, per guest aan te passen), nooit een back-up, en guests die in **geen enkele back-uptaak** zitten.
  - **Opslag** en **ZFS-pools**: vulling, beschikbaarheid, gezondheid en de laatste scrub.
  - **🖥️ Proxmox** bij de server: alle guests met status, gebruik en laatste back-up, ＋ Check per guest, opslag, ZFS en de back-uptaken.
  - **Losse nodes als cluster**: geef ze dezelfde clusternaam en het overzicht toont ze samen.
  - **＋ Aanbevolen checks** herkent Proxmox, en de Agent Manager heeft een tabblad **🖥️ Proxmox VE**.

## 1.104.0 – 2026-10-27
### Nieuw
- **📡 UniFi en AdGuard Home voor de netwerkscan** (*Instellingen → Koppelingen → UniFi en AdGuard Home*, met **🧪 Verbinding testen**).
  - **UniFi** (Network-app, ook 9 en 10; UniFi OS of zelf gehost): naam, wifi-netwerk, access point en bedraad of niet, ook van apparaten die niet op ping antwoorden. Met een lokaal account, of alleen lezen met een API-sleutel.
  - **AdGuard Home** (meerdere instanties): namen van clients, en in het venster van een apparaat **met welke domeinen het praat** (query-log, met wat er geblokkeerd werd).
- **⛔ Een apparaat weren** (tabblad Netwerk, beheerders, met je wachtwoord): van het wifi (UniFi), geen DNS meer (alle AdGuard-instanties) en geen toegang tot RzMon en je servers; 1 dag, 7 dagen of tot je het weer toelaat. **✅ Weer toelaten** draait alles terug, en na de gekozen tijd gebeurt dat vanzelf. RzMon zelf, je router, de controller, de AdGuard-servers, servers in RzMon, de whitelist en je eigen apparaat kun je niet weren. Nieuw filter *⛔ Geweerd*.
- De RzMon-server staat in de lijst als *RzMon-server (deze server)*.

### Opgelost
- Een willekeurig (privé) MAC-adres krijgt geen fabrikant meer: zo'n adres hoort bij geen enkele fabrikant.

## 1.103.0 – 2026-10-27
### Nieuw
- **🔎 Netwerkscan en het tabblad Netwerk.** RzMon zoekt welke apparaten er op je lokale netwerken zitten (*Toegang → Lokale netwerken*, alleen privé-netwerken tot /22). Aanzetten bij *Instellingen → Beveiliging → Netwerkscan* (standaard uit).
  - Elk uur een snelle ronde (ping en ARP-tabel), standaard 4× per dag een diepere scan: open poorten, NetBIOS-naam, UPnP (merk en model), mDNS (met `avahi-browse`) en de titel van de webpagina. De fabrikant komt uit het MAC-adres (lijst van Wireshark, maandelijks bijgewerkt).
  - Per apparaat: soort (gok, zelf aan te passen), naam, IP, MAC, fabrikant, open poorten en wanneer gezien; willekeurige (privé) MAC-adressen worden herkend.
  - **＋ RzMon** opent *Server toevoegen* met naam, adres en soort al ingevuld; verder **bekend**, **negeren**, een eigen naam en een notitie.
  - **Riskante poorten** (Telnet, FTP, VNC, RDP, Docker zonder TLS, Redis …) in rood, met uitleg.
  - ℹ️-melding **Nieuw apparaat op je netwerk** (standaard alleen op de meldingenpagina, in te stellen bij *Systeeminfo*); de eerste scan is de basismeting.
  - Een teller op het tabblad, een punt bij *Hoe staat het ervoor?*, en de scan bij *Verbindingen en taken*.

## 1.102.0 – 2026-10-27
### Nieuw
- **⏳ Wachtende apparaten** (*Instellingen → Van buiten → Onzichtbaar van buiten*). Staat de webinterface van buiten alleen open voor toegestane apparaten, dan komt een browser die geweigerd wordt nu op een lijst in de beheerportal. Daar kun je hem **toestaan** voor één gebruiker, **negeren** of het IP **blokkeren**.
  - De bezoeker krijgt dezelfde 404 als altijd, met een wachtende sleutel in een cookie. Sta je hem toe, dan krijgt hij bij zijn volgende bezoek het inlogscherm (alleen voor die gebruiker, met 2FA). Een ander apparaat vanaf hetzelfde IP blijft een 404 krijgen.
  - Alleen browsers uit je normale landen; scanners en bots komen er niet op. Hooguit 3 nieuwe per IP per uur; een wachtend apparaat vervalt na 7 dagen.
  - Een ℹ️-melding *Geweigerd apparaat van buiten* (standaard alleen op de meldingenpagina), een punt bij *Hoe staat het ervoor?* en een bolletje in de zijbalk.
  - Aan of uit met *Geweigerde apparaten bijhouden* (standaard aan).

## 1.101.1 – 2026-10-27
### Opgelost
- **Onterechte critical-meldingen voor services als `ssh`, `cron`, `nginx` of `podman`** na 1.100.0. RzMon maakte van de oude regel `SERVICES` in `/etc/default/rzmon-agent` service-checks, ook voor namen die op die server niet bestaan (op Rocky heten ze `sshd` en `crond`) of niet als vaste service draaien (`podman`). Vóór 1.100.0 gaven die nooit een melding.
  - Een service uit `SERVICES` wordt nu alleen een check als hij op de server draait.
  - De checks die al zo gemaakt waren en niet draaien, haalt de update één keer weg. Ze staan in het **wijzigingslogboek** (*draaide niet; uit SERVICES*) en zijn daar terug te zetten. Checks die je zelf maakte, blijven ongemoeid.

## 1.101.0 – 2026-10-27
### Nieuw
- **Klik op een IDS-incident** voor een venster met:
  - **💡 Wat is dit** en **⚖️ Hoe erg is het**, in gewone taal en ingevuld met de gegevens van het incident (gebruiker, IP-adres, pad, poort, proces);
  - **❓ Was jij dit?**: *Ja, dit was ik / bekend* handelt het af en meldt het voortaan niet meer; *Nee* toont meteen de noodstappen;
  - **🛠️ Wat te doen**, met commando's om te kopiëren (waarden uit het incident staan altijd tussen aanhalingstekens, zodat kopiëren nooit iets anders uitvoert);
  - **🛡️ Voorkomen** en **🚨 Noodstappen**;
  - alle acties: afhandelen, dit is normaal, IP blokkeren, op de whitelist, tijdlijn van het IP, gebruiker vergrendelen, server isoleren, beveiliging van de server en de Agent Manager.
- **🌐 IP-gegevens in het venster**:
  - omgekeerde DNS, en of die naam ook terugwijst naar het IP (anders is de naam niet te vertrouwen);
  - eigenaar en netwerk via RDAP (de opvolger van whois), met het adres om misbruik te melden;
  - land, en of het een hosting- of cloudbedrijf is (vandaar komen vooral scanners);
  - of het op een lijst van aanvallers staat;
  - een eigen server in RzMon, whitelist of blokkades, en hoe vaak het eerder gezien is.

  Opzoeken gebeurt los van het venster (dat opent meteen), met korte time-outs (DNS 2 s, register 5 s) en wordt 7 dagen bewaard. Een mislukte opzoeking wordt na een uur opnieuw geprobeerd.
- **Hardening-score**: klik op de score (zoals nu), en elk punt klapt open met wat het is, waarom het belangrijk is, hoe je het controleert, hoe je het oplost (commando's per systeem) en waar je op moet letten. Punten die niet goed zijn, staan meteen open.

## 1.100.0 – 2026-10-27
**Nieuwe agent 1.60.0** (agent 1.60.0 nodig voor `--status`, het melden van overbodige instellingen en de controle of het script ongewijzigd is).

### Nieuw
- **🔐 Verbindingscontrole per agent**, in de Agent Manager, de agenttabel (kolom 🔐) en *Hoe staat het ervoor?*. RzMon controleert:
  - eigen sleutel;
  - versleuteld;
  - via https;
  - certificaat gecontroleerd;
  - IP-slot;
  - versie;
  - sleutel vernieuwd;
  - geen oud token meer;
  - instellingen op de server opgeruimd;
  - agent-script ongewijzigd (dezelfde SHA-256 als de agent van RzMon);
  - reservekopie.

  De uitkomst gaat ook terug naar de server, voor `rzmon-agent-setup --status`.
- **🧹 Opruimen**:
  - **per agent** in de Agent Manager: het oude token wissen, en de agent installeert zichzelf opnieuw met een reservekopie en opgeruimde instellingen;
  - **alle agents tegelijk**: *Instellingen → Agents → Beveiligde verbinding → Alle agents opruimen*, of de knop in *Hoe staat het ervoor?*. Hebben alle agents een eigen sleutel, dan wordt ook de oude algemene sleutel gewist en gaat *alleen agents met een eigen sleutel* aan.
- **Alleen agents met een eigen sleutel**: nieuwe instelling. Een agent die zich met alleen een token meldt, wordt geweigerd; koppelen met een koppelcode blijft altijd kunnen. Aanzetten kan alleen als alle agents een eigen sleutel hebben.
- **Tokens weg**: zodra een agent een eigen sleutel heeft (koppelen of eerste versleutelde rapport) wist RzMon zijn token; een token over de lijn kan dan niet meer.
- **SERVICES wordt een service-check**: services uit de verouderde regel `SERVICES` op de server worden service-checks in RzMon (in het wijzigingslogboek); daarna haalt het opruimen de regel weg.
- **⚠️ Melding als een agent niet veilig verbindt**: zonder eigen sleutel, onversleuteld, het script gewijzigd, of het certificaat van RzMon niet gecontroleerd. ✅ als het weer goed is. Kanalen: *Instellingen → ℹ️ Systeeminfo → Agent verbindt niet veilig*.
- **🌐 Naar https** in de Agent Manager voor een agent die nog via http verbindt (de agent test het nieuwe adres eerst).

### Opgelost
- Bijwerken vanuit RzMon (en `rzmon-agent-setup --update`) mislukte bij agents die met een koppelcode waren gekoppeld (agent 1.60.0).


## 1.99.2 – 2026-10-27
**Nieuwe agent 1.59.2.**

### Opgelost
- **Agent bleef stil met "RzMon weigert dit rapport" (HTTP 400)**: is een rapport onleesbaar, dan leest RzMon het nu per onderdeel (disks, services, processen, certificaten …) en laat alleen het kapotte onderdeel weg. De agent meldt zich dus gewoon, ook met een oudere agent. In de *Agent Manager* staat dan ⚠️ welk onderdeel het was, met het stukje tekst waar het misging.
- Agent 1.59.2: de proceslijst is altijd geldige JSON, ook met een landinstelling met decimale komma.

## 1.99.1 – 2026-10-27
**Nieuwe agent 1.59.1.**

### Opgelost
- **Agent 1.59.0 meldde zich niet meer** (vooral op Proxmox/Debian): stond er in een opdrachtregel van een proces een teken als é op de verkeerde plek, dan was het rapport ongeldige UTF-8 en weigerde RzMon het helemaal. RzMon leest zo'n rapport nu gewoon (alleen dat ene teken wordt vervangen), dus een agent 1.59.0 werkt meteen weer; agent 1.59.1 verstuurt alleen nog geldige UTF-8.
- **"Agent stil sinds …"** toont de tijd nu als `dd-mm-jjjj uu:mm:ss`.

## 1.99.0 – 2026-10-27
### Nieuw
- **Contact met de agent**: in de agenttabel (*Instellingen → Agents*, kolom **Contact**), in de *Agent Manager* en op de serverkaart zie je wanneer de agent zich het laatst meldde (tijd en "… geleden") en wanneer het volgende contact komt ("over 37 s"), live aftellend. Komt hij niet op tijd: 🟠 "… te laat"; na de offline-tijd 🔴 "offline sinds …". Met realtime aan: "of eerder bij een gebeurtenis ⚡".
- **Echte ritme**: RzMon onthoudt de laatste 20 contacten per agent en toont het ritme dat de agent werkelijk aanhoudt. Komt hij duidelijk minder vaak dan ingesteld (bv. elke minuut via cron terwijl er 30 s staat), dan staat er ⚠️ "werkelijk elke … (ingesteld …)". Werkt met elke agentversie.
- **Sorteren op contact**: klik op de kolomkop *Contact ⇅* om de agents die het langst niets van zich lieten horen bovenaan te zetten (je browser onthoudt de keuze). 

## 1.98.0 – 2026-10-27
**Nieuwe agent 1.59.0** (agent 1.59.0 nodig voor het zoeken naar certificaatbestanden, certificaten op de server zelf en proces-checks op agent-servers).

### Nieuw
- **Certificaatbestanden kiezen**: bij een SSL-check op een agent-server staat een lijst met de certificaatbestanden die de agent op de server vond, met naam (CN), uitgever en vervaldatum. Klik er een aan om hem te bewaken. Met **🔄 Opnieuw zoeken** zoekt de agent meteen opnieuw (anders eens per dag). Extra mappen: Instellingen → Agents → *Ook zoeken naar certificaten in*.
- **Zelf invullen**: een pad (`/etc/ssl/mijn.crt`) of `localhost:443` werkt ook. Een bestand en `localhost` leest de agent op de server zelf; bij *Certificaat lezen* kies je anders zelf: automatisch, vanaf RzMon of op de server zelf.
- **Hele keten**: verloopt een tussencertificaat eerder dan het certificaat zelf, dan telt die datum ("let op: … in de keten verloopt eerder").
- **Nieuwe certificaatcheck telt alleen de vervaldatum**: *Certificaat controleren* staat bij een nieuwe SSL-check standaard uit, zodat self-signed en eigen CA's ook gewoon werken. Bestaande checks blijven zoals ze zijn.
- **Proces-check**: nieuw checktype *Proces*, net als een service. Op naam of op een patroon in de opdrachtregel (regex), eventueel alleen van één gebruiker. Draait het niet: CRITICAL. Optioneel een minimum en maximum aantal (WARNING) en drempels voor CPU (%) en RAM (MB). Is het proces herstart, dan komt er een ℹ️ info-melding. Op agent-servers kies je hem uit de lijst van wat er draait; op de server van RzMon zelf werkt hij zonder agent.
- **Voorstellen** (🔎 Wat wordt nog niet bewaakt): ook gevonden certificaatbestanden en TLS-poorten op de server (443, 8443, 993, 8883 …), als certificaatcheck via de agent. 

## 1.97.0 – 2026-10-26
### Nieuw
- **📜 Wijzigingslogboek** (*Instellingen → Systeem*): wie veranderde wat en wanneer, met de oude en de nieuwe waarde. Het gaat om instellingen, servers, checks (ook bij meerdere tegelijk) en sjablonen.
  - **↩ Terugzetten** per wijziging. Een verwijderde check of server komt terug met hetzelfde id (zonder meethistorie).
  - Wachtwoorden en sleutels staan er nooit leesbaar in.
  - Bewaren: 30 dagen, 90 dagen (standaard), 1 jaar of 3 jaar.
- **📦 Exporteren en importeren** (*Instellingen → Systeem*): servers, checks, sjablonen en eventueel instellingen als één JSON-bestand, zonder geheimen. Importeren voegt alleen toe (bestaande servers, sjablonen en checks blijven), met eerst een voorbeeld en je wachtwoord.
- **🧪 Meldketen testen** (*Meldingen → Kanalen*): één testmelding door alle kanalen die aan staan, met per kanaal ✓ of ✕ en de fout.


## 1.96.0 – 2026-10-26
### Nieuw
- **🧹 Opschoonadvies** (*Instellingen → 🧩 Checks*): checks die al dagen onbekend zijn, ruismakers (de meeste meldingen), checks die steeds wisselen, al lang in warning staan, net onder de drempel zitten of al lang uit staan. Elk met een voorstel en een knop: *melden na 3*, uitzetten, verwijderen, of *niet meer tonen*.
- **Gezondheid van RzMon** in *Systeemcheck*:
  - de grootte van de database, met de grootste tabellen, de groei per dag en wanneer de disk vol is;
  - hoe lang een cron-ronde duurt, en of hij uitloopt;
  - de traagste checks;
  - PHP-fouten van de laatste 24 uur. RzMon houdt die nu zelf bij, samengevat per soort, 7 dagen.


## 1.95.0 – 2026-10-26
### Nieuw
- **💡 Nog niet bewaakt:** wat de agent ziet maar nog geen check heeft, staat bij de server als *💡 N nieuw gevonden*. Het gaat om disks, services die draaien en automatisch starten, containers, certificaten en poorten die van buiten bereikbaar zijn. Vink aan en voeg toe, of negeer het, dan komt het niet meer terug.
- **🧪 Nu proberen** in het checkformulier: zie meteen wat de check zou zeggen (status, waarde, bericht) voordat je opslaat. Er wordt niets bewaard of gemeld.


## 1.94.0 – 2026-10-26
### Nieuw
- **📋 Sjablonen** (*Instellingen → 🧩 Checks → Sjablonen*):
  - Een sjabloon is een set checks die je zelf maakt, met hetzelfde formulier als bij een server, of maakt van een bestaande server.
  - Koppelen bij het sjabloon of bij *✎ Server bewerken*. Een server kan meerdere sjablonen hebben, en een bestaande check van dezelfde soort wordt overgenomen.
  - `{adres}` en `{naam}` worden per server ingevuld.
  - Pas je het sjabloon aan, dan gaan alle gekoppelde servers mee, behalve checks die je op een server zelf hebt aangepast. Die zet je terug met *↩ Terug naar het sjabloon*.
  - Drie startsjablonen om aan te passen: *Linux-server (agent)*, *Website* en *Netwerkapparaat*.
- **☑️ Alle checks** (*Instellingen → 🧩 Checks → Alle checks*): alle checks in één lijst, met zoeken en filters per server en type.
  - Vink er meerdere aan en pas ze tegelijk aan: interval, drempels (bij hetzelfde type), melden, onderhoud, aan of uit.
  - Kopieer ze naar andere servers, of verwijder ze (met je wachtwoord).


## 1.93.0 – 2026-10-26
### Nieuw
- **Kwetsbaarheden en Datalekken: altijd dicht, en RzMon onthoudt wat jij open had.** Per account (ook op je telefoon), ook met *Alles openen / sluiten*. *Slim openen* telt op deze pagina's niet meer mee. Met zoeken of een filter gaan de blokken met treffers tijdelijk open; daarna staat alles weer zoals jij het had.


## 1.92.2 – 2026-10-26
### Opgelost
- **Elke minuut een nieuwe sessie "LAN, zonder wachtwoord"** bij *Ingelogde apparaten* (met "Inloggen zonder wachtwoord op het LAN" aan). Een controle die RzMon opvraagt zonder cookies te bewaren (de diepere controle van httpd/nginx door de agent op de RzMon-server, of een HTTP-check op RzMon zelf) gaf elke keer een nieuwe sessie. Een LAN-sessie komt nu pas in de lijst als dezelfde browser terugkomt; de oude losse sessies ruimt RzMon vanzelf op.

## 1.92.1 – 2026-10-26
### Opgelost
- **Bijwerken stopte soms met "PHP-extensie mbstring ontbreekt"** terwijl mbstring er gewoon is. De controle in het installatiescript (`php -m | grep -q`) kon door de manier van uitlezen af en toe mislukken; het script vraagt het nu rechtstreeks aan PHP. Bleef je update daardoor op 1.92.0 met een foutmelding staan? Werk dan bij naar deze versie: het installatiescript loopt dan alsnog helemaal door.

## 1.92.0 – 2026-10-26
### Nieuw
- **Instellingen opnieuw ingedeeld**: alles staat één keer, op de plek waar het hoort. Je instellingen veranderen niet en oude links blijven werken.
  - **✅ Overzicht**: Hoe staat het ervoor? · Verbindingen en taken.
  - **🔔 Meldingen**: Kanalen · Meldregels en stille uren · Alarmgedrag · Systeeminfo.
  - **🛡️ Beveiliging**: de IDS in drie pagina's (*detectie*, *aanvallers en verkeer*, *servers*) · Kwetsbaarheden · Datalekken.
  - **🔐 Toegang**: Inloggen · **Van buiten** (https, onzichtbaar van buiten, apparaten en passkeys op één pagina) · Gebruikers.
  - **🖥️ Agents**: één tabel met alle agents (versie, ritme, realtime, sleutel, IP, verbinding, laatste rapport en ⚙️ Agent Manager) · Beveiligde verbinding · Commando-checks.
  - **🔗 Koppelingen**: MQTT · REST API en API-sleutels.
  - **🛠️ Systeem**: RzMon bijwerken · Back-up · Database en opslag · Server en PHP · Systeemcheck.
- **De setup zit nu in de beheerportal**: Systeemcheck (met de cron-regel), Database en opslag (verbinding testen en opslaan met je wachtwoord, tabellen bijwerken, databasewachtwoord, bewaartermijnen) en Server en PHP (tijdzone, basis-URL, ping, PHP-waarden). `setup.php` is er alleen nog voor de installatie en stuurt je daarna door.
- **Blokkades en whitelist** staan in het tabblad **IDS → ⛔ Blokkades** (niet meer dubbel in de instellingen).
- **Verbindingen en taken**: *Binnenkomend* is nu één regel per soort, met een link naar de volledige lijst.
- *Agent offline na …* staat bij Agents; de bewaartermijnen staan bij Database en opslag.


## 1.91.0 – 2026-10-26
### Nieuw
- **📡 Verbindingen en taken** (*Instellingen → Systeem*):
  - **Binnenkomend:** agents (ritme, realtime, laatste rapport), browsers van de laatste 24 uur, API-sleutels en heartbeats.
  - **Achtergrondtaken:** cron, nieuwe versie zoeken, blocklists, GeoIP, datalekken, kwetsbaarheden, certificaat, MQTT en back-up, met wanneer ze laatst gelukt zijn, de volgende keer en een eventuele fout.
- **⚠️ Achtergrondtaak lukt niet:** lukt een taak te lang niet, dan één melding via je gewone kanalen en een ✅ als het weer lukt. Kanalen en aan/uit bij *Meldingen → ℹ️ Systeeminfo*. Ook als aandachtspunt in *Hoe staat het ervoor?*.
- Het interval van een check is minimaal **1 minuut**: de checks draaien één keer per minuut, dus 30 seconden deed in de praktijk hetzelfde. Een bestaande check met 30 s blijft zoals hij is.
- Handleiding: het schema bij *Hoe werkt het?* bijgewerkt, met een tabel *Wat gebeurt wanneer?*.

## 1.90.1 – 2026-10-26
### Nieuw
- **Interval van een check in minuten en uren** in plaats van seconden. Het formulier heeft een keuzelijst van 30 seconden tot 24 uur. Een bestaande check met een andere waarde (bv. 90 s) houdt die, als *1,5 minuten (huidig)*. Ook het info-venster van een check toont het zo.

## 1.90.0 – 2026-10-26
### Nieuw
- **RzMon bijwerken: een versie kiezen** (*🔁 Andere versie…*). Je kiest uit alle versies van de changelog, ook oudere (terugzetten, met je wachtwoord). Niets kiezen is de nieuwste.
  - Bij een andere versie dan de nieuwste pauzeert automatisch bijwerken, tot je weer naar de nieuwste gaat.
  - Werkt vanaf de update naar deze versie: de hulpdienst wordt daarbij bijgewerkt.
- Checktypes zonder icoontjes; *Herstart* heet nu **Uptime**.

## 1.89.0 – 2026-10-26
### Nieuw
- **📜 Logs van webdiensten** (IDS, **agent 1.58.0 nodig**), aan/uit per bron:
  - **SWAG**: bekend aanvalspad (`/.env`, `/.git/`, `wp-login.php` … met een foutcode) en scanners meteen; veel 404, veel 401/403 en verzoeken zonder hostnaam (444) boven een grens.
  - **Home Assistant** en **Vaultwarden**: mislukte logins boven een grens.
  - De agent zoekt de logs zelf (container, gangbare mappen, Supervisor). Je kunt elk pad zelf invullen; per server zie je wat gevonden is.
  - Elk scenario apart aan of uit, met aanpasbare aantallen en tijd.
  - In de modus blokkeren optioneel blokkeren op al je servers (standaard uit). Je eigen netwerk en de whitelist nooit; deblokkeren bij *Blokkades en whitelist*.
  - Een ⚠️ als Home Assistant achter SWAG alleen interne adressen ziet (`use_x_forwarded_for`).
- Nieuwe agent 1.58.0.

### Opgelost
- **Blokkades golden niet voor Docker-containers.** Verkeer naar een container (bv. SWAG) ging langs de blokkade heen. Agent 1.58.0 blokkeert vóór Docker (prerouting).

## 1.88.0 – 2026-10-26
### Nieuw
- **🧰 Hardening-score** per server (IDS, **agent 1.57.0 nodig**). Punten: SSH (wachtwoord, root, lege wachtwoorden), firewall, automatische updates, open databases, Docker-socket, accounts zonder wachtwoord, sudo zonder wachtwoord, `/tmp` noexec en SELinux.
  - Per punt advies en *negeren*.
  - Een incident als een punt slechter wordt.
- **🧱 Server isoleren**: alleen RzMon, je LAN en jouw IP kunnen er nog bij; in, uit en containers dicht. 1 uur tot 3 dagen, met wachtwoord. Vervalt vanzelf, ook als RzMon onbereikbaar is. Met een ℹ️-melding.
- **🔒 Gebruiker vergrendelen** op een server (en zijn processen stoppen), en weer vrijgeven.
- **🔎 Tijdlijn per IP**: klik op een IP-adres (Meldingen, IDS, Blokkades) voor alles wat RzMon ervan weet, over al je servers, met *Op de whitelist*.
- Nieuwe agent 1.57.0.

## 1.87.0 – 2026-10-26
### Nieuw
- **🕸️ Webshell** (IDS, **agent 1.56.0 nodig**): een webserver (nginx, apache, php-fpm …) die een shell of `curl`/`wget`/`python` start, is critical. In de modus blokkeren kan de agent dat proces meteen stoppen (schakelaar, standaard uit). Met **✅ Vrijgeven** wordt het voortaan niet meer gemeld of gestopt.
- **Nieuwe automatisch startende dienst of timer** (systemd): warning, tijdens pakketupdates stil.
- **🌐 Uitgaande verbindingen**:
  - Naar een **bekende aanvaller**: critical.
  - Naar een land buiten je normale landen: warning, per programma; tijdens de basismeting aangeleerd.
  - In de modus blokkeren optioneel uitgaand geblokkeerd, ook vanuit containers.
  - **✅ Vrijgeven** zet het IP op de whitelist.
- Alles aan of uit bij *Instellingen → 🛡️ IDS*. Melden staat standaard aan, stoppen en blokkeren uit.
- Filters op de IDS-pagina: *🌐 Uitgaand* en *🕸️ Webshell en diensten*.
- Nieuwe agent 1.56.0.

## 1.86.0 – 2026-10-26
### Nieuw
- **🕶️ Onzichtbaar van buiten** (*Instellingen → 🔐 Beveiliging → Onzichtbaar van buiten*), met schakelaars:
  - **Niet herkenbaar** (standaard aan): van buiten geen naam of versie meer (ping), het agent-script alleen voor bekende agents of met de downloadsleutel uit de installatiecommando's, en geweigerd of onbekend (agent, REST API, heartbeat, ack-link, geblokkeerd IP) krijgt een gewone **404** zoals nginx die geeft. De reden staat in Meldingen. Ook staat het versienummer niet meer op het inlogscherm.
  - **Webinterface alleen op toegestane apparaten** (standaard uit): van buiten zie je zonder toegestaan apparaat niet eens een inlogscherm, alleen een 404. Agents, heartbeats, ack-links en de REST API werken gewoon.
  - **Alleen vanuit je normale landen** (de landen bij IDS → Bekende aanvallers en land).
  - **Noodlink**: sleutel kwijt onderweg? Een vast adres (`/?nood=jouwnaam`) stuurt een link naar je e-mail (en Pushover voor een beheerder), één keer te gebruiken en 15 minuten geldig.
- **📱 Toegestane apparaten**, per gebruiker. Je zet een apparaat thuis op de lijst bij *Mijn account → Van buiten en passkeys* (met je wachtwoord). Het krijgt een eigen sleutel (cookie, 1 jaar) en geldt alleen voor jouw account. Beheerders zien, hernoemen en trekken alles in.
- **🗝️ Passkeys**: inloggen met Face ID, vingerafdruk of een beveiligingssleutel, in plaats van wachtwoord en 2FA (die blijven de reserve). Een passkey werkt alleen voor het echte domein, dus een nep-site kan er niets mee. Alleen via https met een domeinnaam. Per account en per apparaat te verwijderen.
- Systeeminfo-meldingen (zelfde kanalen als de rest): *📱 apparaat toegestaan of ingetrokken*, *🔑 passkey aangemaakt of verwijderd*, *🚪 noodlink aangevraagd of gebruikt* (standaard ook naar Pushover).
- Nieuwe agent 1.55.1 (installatiescript met downloadsleutel).

## 1.85.1 – 2026-10-26
### Opgelost
- **Na een nacht toch uitgelogd, ondanks *Onthoud mij*.** De sleutel van een onthouden apparaat werd bij elke automatische login vervangen. Miste de telefoon het antwoord met de nieuwe sleutel (browser 's nachts in slaap, even geen verbinding), dan zag RzMon later de oude sleutel aan voor een gestolen cookie en vergat het apparaat.
  - De sleutel wordt nu hooguit één keer per dag vervangen.
  - De vorige blijft geldig tot de nieuwe echt is aangekomen.
  - Een echt hergebruikte oude sleutel geeft nu een ⚠️-melding.

### Nieuw
- Het inlogscherm zegt waarom een onthouden apparaat niet vanzelf binnenkwam. Bijvoorbeeld: onthouden zonder 2FA terwijl je buiten je netwerk bent, langer dan 30 dagen niet gebruikt, of vergeten.

## 1.85.0 – 2026-10-25
### Nieuw
- **⏱️ Uitloggen na … zonder activiteit** (*Instellingen → Toegang en inlogbeveiliging*): 30 minuten, **2 uur** (standaard), 8 uur of 1 dag. Tot nu toe was dat vast 24 minuten (de standaard van PHP), waardoor je telefoon na een tijdje in je zak uitgelogd was.
- Sessies staan nu in de database. De opruimtaak van het systeem gooit ze dus niet meer na 24 minuten weg.
- Na deze update moet je één keer opnieuw inloggen. Met *Onthoud mij* gaat dat vanzelf.

## 1.84.2 – 2026-10-25
### Opgelost
- **"Ongeldig CSRF token" na een tijdje niets doen** (bv. de telefoon in je zak). De sessie was dan verlopen en via *Onthoud mij* vanzelf vernieuwd, maar de pagina hield het oude token. Opslaan of bevestigen gaf daardoor die fout. De pagina neemt het nieuwe token nu automatisch over en probeert het één keer opnieuw.

## 1.84.1 – 2026-10-25
### Nieuw
- **Lokaas heet nu 🍯 Honeypot**, in het Nederlands en het Engels: honeypot-gebruikers, honeypot-poort, *Geen honeypot-naam* op de whitelist. Je instellingen blijven gewoon staan.

### Opgelost
- **De reden van een blokkade staat in jouw taal.** RzMon bewaart de reden in het Nederlands, dus in het Engels zag je bijvoorbeeld *Lokaas-gebruiker: admin*. Nu zie je *Honeypot user: admin*, ook bij blokkades van voor deze update. Dat geldt voor IDS → Blokkades en voor *Blokkades en whitelist*.

## 1.84.0 – 2026-10-25
### Nieuw
- **Meldingen: chip *Zonder info*.** Toont alles behalve de ℹ️-systeeminfo (ingelogd, agent verbonden, bijgewerkt …). Storingen, herstel, beveiliging en bevestigingen blijven staan. De tegels bovenaan tellen de info dan ook niet mee.
- De gekozen chip op de pagina Meldingen wordt nu **per gebruiker** onthouden (eerder alleen in die browser).

## 1.83.0 – 2026-10-25
### Nieuw
- **⛔ Blokkades en whitelist** (*Instellingen → 🔐 Beveiliging*). Eén overzicht van alles wat geblokkeerd is: IP-adressen in RzMon, vergrendelde accounts en de IDS-blokkades per server (🌐 als een automatische blokkade op al je servers geldt).
  - Per regel zie je het land, de reden (bij lokaas ook de naam), sinds, tot en door wie.
  - Er zijn twee tabbladen: *Nu geblokkeerd* en *Eerder*. *Eerder* toont opgeheven en verlopen blokkades, zo lang als de meldingen bewaard worden.
  - Je kunt filteren op soort en zoeken.
- **🔓 Deblokkeren** per regel, meteen.
- **✅ Op de whitelist**: je kiest 1, 7 of 30 dagen of altijd, bevestigt met je wachtwoord, en het komt in het auditlog. De blokkade wordt meteen opgeheven. Er zijn drie soorten:
  - **IP-adres of netwerk**: nooit blokkeren, in RzMon én door het IDS op al je servers (ook niet via de lijsten met bekende aanvallers).
  - **Account**: nooit vergrendelen na mislukte logins; het IP van de aanvaller wordt wel geblokkeerd.
  - **Naam is geen lokaas**: valt af van de lokaas-namen, op alle servers.
- Links naar het overzicht bij *IDS → Blokkades* en bij een vergrendeld account onder *Gebruikers*.
- De lijst *Nooit blokkeren* van het IDS wordt bij de update overgenomen in de whitelist. Daar beheer je hem voortaan.

## 1.82.0 – 2026-10-25
### Nieuw
- **☠️ IDS: bekende aanvallers.** Dagelijks Spamhaus DROP (IPv4 en IPv6) en FireHOL level 1 ophalen. In de modus blokkeren zetten de agents ze vooraf in hun firewall (**agent 1.55.0 nodig**). In de modus leren krijgen logins en incidenten van zo'n adres het label ☠️. Je eigen netwerk staat er nooit in.
- **🌍 Land per IP-adres** (DB-IP Lite, maandelijks, op de RzMon-server zelf): een vlag bij logins, mislukte pogingen, incidenten, blokkades en in het weekoverzicht. Een **SSH-login van buiten vanuit een land dat niet bij *Normale landen* staat** (standaard NL) is critical; vanaf een bekende aanvaller ook.
- **🔓 Open poort met een actief misbruikte kwetsbaarheid** (KEV): een critical-incident in de IDS, met de update die het oplost.
- *Instellingen → 🛡️ IDS → Bekende aanvallers en land*, met de stand en *Nu bijwerken*.
- Nieuwe agent 1.55.0.

## 1.81.0 – 2026-10-25
### Nieuw
- **🪤 IDS-lokaas** (agent 1.54.0 nodig):
  - **Lokaas-gebruikers** (standaard `admin test guest user oracle ubuntu pi ftp support postgres`, aan te vullen): één mislukte SSH-login met zo'n naam is genoeg om het IP meteen te blokkeren. Namen die op een server echt bestaan, gelden daar niet.
  - **Lokaas-poort** (standaard TCP 2323): elke verbinding is een scanner. Er luistert niets; de agent zet een regel in zijn eigen firewalltabel. Ook in de modus leren (dan alleen melden).
  - Van buiten: incident en meteen blokkeren. Vanaf je eigen netwerk: 🔴 critical met Pushover (waarschijnlijk een besmet apparaat).
- **Automatische blokkades op alle servers** (standaard aan): een aanvaller die op één server automatisch geblokkeerd wordt, is meteen op al je servers geblokkeerd.
- **Meer achterdeuren bewaakt** (agent 1.54.0): `/etc/pam.d/*` (critical), `/etc/hosts`, `/etc/resolv.conf`, `/etc/environment`, `at`-jobs, `.bashrc`/`.profile` van root en systemd-gebruikersunits. Bij het eerste rapport stil vastgelegd.
- **Groepen** (agent 1.54.0): wordt iemand lid van `wheel`, `sudo`, `docker`, `root`, `adm` of `lxd`, dan is dat een 🔴 critical-incident (*rehman toegevoegd aan de groep docker*).
- **📬 Wekelijks IDS-overzicht**: standaard maandag 08:00 per e-mail (of Pushover). Geblokkeerde aanvallen, mislukte logins en top-IP's, lokaas, SSH-logins van buiten en open incidenten. Met *Nu versturen*.
- Nieuwe agent 1.54.0.

## 1.80.2 – 2026-10-25
### Opgelost
- **Menu ⋯ viel van de pagina af** als de werkbalk op een smaller scherm doorloopt naar een tweede regel (de knop staat dan helemaal links). Het menu klapt nu naar rechts uit als er links geen ruimte is; dat geldt voor de ⋯-menu's op elke pagina.

## 1.80.1 – 2026-10-25
### Opgelost
- **Hoe staat het ervoor? → Tweestapsverificatie** telt beheerders die **alleen lokaal** mogen inloggen (🏠, bv. een noodaccount zonder 2FA) niet meer als aandachtspunt: van buiten kan niemand met zo'n account inloggen. Ze staan er nog wel bij als *alleen lokaal, zonder 2FA*.

## 1.80.0 – 2026-10-25
### Nieuw
- **IDS: geslaagde logins op je servers.**
  - **SSH-login van buiten** je netwerk: een nieuw incident 🔑 *SSH-login van buiten* (warning) met een ⚠️-melding. Hij blijft open tot je *Gezien* of *Dit is normaal* kiest. Dezelfde gebruiker vanaf hetzelfde IP binnen 24 uur telt op.
  - **SSH- en console-logins van binnen**: een ℹ️ systeeminfo-bericht, per kanaal aan of uit bij *Meldingen → Systeeminfo → Login op een server* (standaard alleen op de meldingenpagina).
  - Geen dubbele meldingen: geeft een login al *Root-login*, *nieuw IP* of *Inlog na brute force*, dan komt er niets bij. De lijst *Negeren* geldt ook.
  - Login-incidenten vanaf je eigen netwerk (*nieuw IP*, *Root-login*) sluiten na 24 uur vanzelf; die van buiten blijven open.

## 1.79.1 – 2026-10-25
### Opgelost
- **Beveiliging → Nooddeur stond rood** (*niet vertrouwd of de naam klopt niet*) terwijl alles in orde was. Op de nooddeur staat het eigen certificaat van RzMon, en dat is niet door een bekende uitgever ondertekend; dat is normaal. Het blok is nu groen met 🔏 *self-signed*, zoals in het certificaatvenster, en alleen oranje of rood als het certificaat bijna verloopt, verlopen is of niet bereikbaar. Dat gold ook voor het standaardcertificaat dat Rocky Linux bij Apache aanmaakt (uitgever *Unspecified*).

## 1.79.0 – 2026-10-25
### Nieuw
- **📱 Ingelogde apparaten**: RzMon houdt nu elke ingelogde sessie bij, niet alleen *Onthoud mij*: ook inloggen met wachtwoord of 2FA en automatisch via je LAN. Per sessie het apparaat, het IP-adres (🏠 binnen of 🌍 buiten je netwerk), hoe er is ingelogd, sinds wanneer en laatst actief.
  - **Mijn account → Ingelogde apparaten**: je eigen sessies, met **Uitloggen** per apparaat en **Alle andere apparaten uitloggen** (dit apparaat blijft).
  - **Instellingen → Gebruikers → Ingelogde apparaten** (beheerders): alle sessies van alle gebruikers, te filteren per gebruiker, met **Uitloggen**, **Alles van deze gebruiker uitloggen** en de noodknop **Iedereen uitloggen behalve mij** (met je wachtwoord).
  - Uitloggen werkt bij de volgende klik op dat apparaat; een onthouden apparaat wordt daarbij ook vergeten. Uitloggen van andermans sessies komt in het logboek.
  - Een wachtwoordwijziging logt ook alle andere sessies van dat account uit.

## 1.78.0 – 2026-10-25
### Nieuw
- **🔒 Agents lokaal via https, zonder proxy** (agent 1.53.0 nodig): agents in je netwerk kunnen rechtstreeks naar `https://<IP van RzMon>` met het eigen certificaat van RzMon, dat ze **vastzetten**. RzMon kijkt per adres welk certificaat er staat en geeft de agent per adres door hoe hij het controleert (📌 vastzetten of 🔒 gewone controle). Zo werken een rechtstreeks adres en je proxy-adres (DNS-rewrite) samen als gewoon adres en reserve-adres.
- **Nieuw adresvenster** (*🌐 Alle agents naar een ander adres* en per agent in de Agent Manager): kies uit de IP-adressen, namen (DNS, hostnaam, certificaat) en het beheeradres van RzMon, of vul zelf een IP-adres of naam in en test het. Je ziet per adres wat er op staat. http of https naar keuze, en het reserve-adres kun je uitzetten of los aanpassen.
- **Certificaat vernieuwen in twee stappen**: zetten agents het eigen certificaat vast, dan zet RzMon het nieuwe eerst klaar. De agents krijgen de nieuwe vingerafdruk erbij, en pas als ze die allemaal hebben (uiterlijk na 7 dagen) wisselt RzMon. Met **Nu wisselen** en **Annuleren** in het certificaatvenster; in de terminal `--renew-cert --activate` en `--now`.
- **Reserve-adres: één melding**: pas na 5 minuten, en één samengevatte melding voor alle agents (*⚠️ 12 agents via hun reserve-adres*), en één ✅ als ze terug zijn. Een korte onderbreking van je proxy geeft geen meldingen meer.
- **Hoe staat het ervoor?**: nieuwe punten *Proxy → RzMon via http* (met de regels voor SWAG om te kopiëren), *Inloggen via http* (knop **Weigeren**), *Tip: overal hetzelfde adres* (DNS-rewrite) en *Agents alleen via https* (knop **Aanzetten** zodra alle agents via https komen).
- **Vandaag staat altijd open** op Meldingen, IDS-incidenten en Logins; de andere dagen zijn dicht. Klap je vandaag dicht en komt er iets nieuws bij, dan gaat hij weer open. Is er vandaag nog niets, dan staat er een lege balk *Vandaag · geen meldingen 👌*.
- Nieuwe agent 1.53.0.

## 1.77.0 – 2026-10-25
### Nieuw
- **📥 Heartbeat-checks** (passieve checks): een script, cronjob of apparaat meldt zich zelf bij RzMon, bv. na een back-up. Blijft de melding uit, dan hoor je het.
  - **Schema**: *elke … minuten/uren/dagen*, *elke dag om …*, *elke week op …* of een eigen **cron-schema** (bv. `30 2 * * 1-5`), met een **speling**. Te laat = WARNING, na twee keer de speling CRITICAL.
  - **Start, ok en fail**: *fail* is altijd CRITICAL (met de reden erbij). Met *start* meet RzMon hoe lang het duurt; loopt het veel langer dan normaal (vanzelf 2× het gemiddelde, of een eigen maximum), dan krijg je *hangt het?*.
  - **Waarde meesturen** (bv. de grootte van de back-up in GB) met eigen drempels.
  - **Twee manieren om te melden**: op een server met de agent het commando `rzmon-hb backup-db ok` (versleuteld via de agent, **agent 1.52.0 nodig**), of overal elders een **geheime URL** (`curl …/hb.php/<code>`). De URL werkt standaard alleen vanaf je lokale netwerk; per check zet je *ook van buiten* aan. Ook voor Home Assistant (`rest_command`), Synology, Proxmox en andere apparaten zonder agent.
  - In het checkformulier staan de kant-en-klare commando's en de URL om te kopiëren. Voorbeelden voor Proxmox Backup, rsync/restic/borg, Synology Hyper Backup, een MariaDB-dump, certbot en Home Assistant staan in de handleiding.
- Nieuwe agent 1.52.0.

## 1.76.2 – 2026-10-25
### Opgelost
- **MQTT, sensor *Algehele status***: in het Engels weigerde Home Assistant de waarde (*Ignoring invalid option received on topic 'rzmon/health', got 'All good'*), omdat de lijst met toegestane waarden altijd Nederlands was. Die lijst volgt nu de taal van de meldingen, net als de waarde zelf; de sensor krijgt weer een waarde en de foutmelding verdwijnt uit het log van Home Assistant. Tip voor automatiseringen: het attribuut `state` (`ok`, `attention`, `outage`) hangt niet van de taal af.

## 1.76.1 – 2026-10-24
### Opgelost
- Geen dubbel *Alles in orde* meer op het dashboard: zonder open problemen verdwijnt de balk onder de tegels. Zijn er bevestigde problemen, dan staat er een klein regeltje *✔ Geen open problemen · 2 bevestigd* met **bekijken** (toont de problemen).

## 1.76.0 – 2026-10-24
### Nieuw
- **📷 Camera** als soort apparaat, met een eigen groep **📷 Camera's** op het dashboard (chip, blok bij *Alle*, en tellers en tegels als je die groep kiest).
  - **Vanzelf herkend** via SNMP (Axis, Hikvision, Dahua, Hanwha, of *camera*/*NVR* in de beschrijving) en aan de **naam** (*cam*, *camera*, *IPCam*, *CCTV*, *deurbel*); zelf te wijzigen bij *✎ Bewerken → Soort apparaat*.
  - **＋ Aanbevolen checks** bij een camera: ping, RTSP (poort 554) voor de videostroom, en de webpagina (poort 80/443, standaard uit).

## 1.75.0 – 2026-10-24
### Nieuw
- **Soort apparaat**: elke server is nu een 🖥️ server, 🌐 router, 🔀 switch, 📶 access point, 🧱 firewall, 🗄️ NAS, 🔋 UPS, 🏠 smart home, 🖨️ printer of 📦 overig.
  - **Vanzelf herkend**: agent = server, HA-add-on = smart home; via SNMP aan het apparaat zelf (UniFi, Synology, QNAP, TrueNAS, UPS-MIB, APC, printers, MikroTik, Cisco, Netgear, TP-Link, pfSense, OPNsense, Fortinet, Linux, Proxmox …). Zelf te kiezen bij *✎ Bewerken → Soort apparaat*.
- **Dashboard per groep**: de chips bovenaan zijn nu *Alle · Problemen · Onderhoud · 🖥️ Servers · 🌐 Netwerk · 🗄️ Opslag · 🔋 Stroom · 🏠 Smart home · 📦 Overig*, met een rood bolletje bij open problemen. De keuze wordt per gebruiker onthouden.
  - Bij *Alle* staat er een **blok per groep** (met problemen en alles in orde).
  - Met één groep gekozen tellen ook de **tellers, tegels en *Nu aandacht nodig*** alleen die groep.
  - Op de kaarten staat het icoon van de soort apparaat.
- *⚲ Filters*: nieuw onderdeel **Soort apparaat** (Dashboard, Meldingen, IDS); het oude *Soort server* heet nu **Bewaking** (agent, remote, Home Assistant, lokaal). De chips *Agent / Home Assistant / Remote / Lokaal* zijn daarin opgegaan.

## 1.74.0 – 2026-10-24
### Nieuw
- **UniFi access points via SNMP** (UBNT-UniFi-MIB): bij *📡 SNMP-checks* staat bij een UniFi-AP nu de groep **UniFi** met:
  - **UniFi AP**: CRITICAL als het AP *isolated* is (geen bekabelde verbinding meer); toont model, firmware en uplink, en geeft een **ℹ️-melding bij nieuwe firmware**;
  - **clients per band** (2,4 / 5 / 6 GHz) en **per SSID**, elk uitgesplitst (zonder drempels);
  - **kanaalbezetting per band** (⚠️ 60 %, 🔴 80 %), met het eigen verkeer en het kanaal;
  - **SSID uitgezonden**: nergens = CRITICAL, op een band uit = WARNING;
  - **verkeer per SSID** (download en upload) en **kwaliteit per SSID** (herhaald verzonden pakketten met CCQ, ⚠️ 15 %, 🔴 30 %); standaard niet aangevinkt.
- Een bestaande check *UniFi clients* blijft werken (het totaal), en kan nu ook per band (`band:5g`) of per SSID (`ssid:naam`).

## 1.73.1 – 2026-10-24
### Opgelost
- Het **icoon op het beginscherm** van je telefoon (en de iconen in het manifest) gaf "Not Found" bij een installatie met Apache: Apache gebruikt het adres `/icons/` zelf. De iconen staan nu in `assets/icons/`, en het icoon voor iPhone ook in de hoofdmap (`/apple-touch-icon.png`). Voeg RzMon daarna opnieuw toe aan je beginscherm.

## 1.73.0 – 2026-10-24
### Nieuw
- **Eigen logo en icoon**: het woordmerk *RzMon* met een oranje z, en als icoon een oranje schild met de z op een donkere tegel.
  - In de bovenbalk, op het inlogscherm, bij de setup en op de bevestigpagina (in plaats van 📡); in het donkere thema worden de letters wit.
  - Als icoon in het **tabblad** van de browser, en op het **beginscherm** van je telefoon als je RzMon daar vastzet (iPhone en Android).
  - Voor **Pushover**: `brand/pushover-icon-72.png`, in te stellen als icoon van je applicatie op pushover.net.
  - De **HA-add-on** heeft hetzelfde icoon en logo in de add-on winkel, en het logo staat bovenaan de README.

## 1.72.1 – 2026-10-24
### Opgelost
- **Overstap via internet herkennen** (agent 1.51.1 nodig): mislukt een overstap naar een ander adres omdat de agent via je **publieke IP** binnenkomt (de naam wijst op die server niet naar je reverse proxy, bv. omdat de DNS-rewrite in AdGuard daar niet werkt), dan staat dat er nu bij: *⚠️ via internet (…): wijst de naam hier naar je proxy?*
- **✔ Toestaan** waarschuwt als een agent die tot nu toe uit je eigen netwerk kwam, ineens van een publiek adres komt; meestal moet je dan de DNS op die server oplossen in plaats van het adres toe te staan.
- Een **✘ van een mislukte overstap** verdwijnt nu vanzelf (*✔ Gebruikt nu …*) zodra de agent toch via dat adres rapporteert, bv. omdat je het op de server zelf hebt ingesteld.
- Nieuwe agent 1.51.1.

## 1.72.0 – 2026-10-24
### Nieuw
- **🌍 Agents via https** (agent 1.51.0 nodig), in *Instellingen → Agents → Beveiligde verbinding*:
  - **Adres van RzMon wijzigen vanuit RzMon**: **🌐 Alle agents naar een ander adres…**, of per agent (🌐 in de tabel, of *Agent Manager → Adres van RzMon*). De agent krijgt het adres versleuteld, **test het eerst** (verbinding, certificaat en zijn eigen sleutel) en stapt pas dan over; anders blijft het oude adres, met de reden.
  - **Reserve-adres**: is het gewone adres (bv. via de reverse proxy) niet bereikbaar, dan rapporteert de agent via het reserve-adres (bv. het LAN-adres). Eén ⚠️-melding *Agent via reserve-adres*, en ✅ zodra het weer via het gewone adres gaat.
  - Kolom **Verbinding**: https via proxy, https, http of via het reserve-adres, met de adressen en de uitkomst van de laatste overstap. Ook in de Agent Manager.
  - **🔒 Agents alleen via https** (algemeen, en per agent *aan/uit*): een agent via gewone http wordt geweigerd; via het reserve-adres mag het, met een ⚠️. Aanzetten kan pas als geen agent meer via http komt.
  - *Hoe staat het ervoor?* toont *Agents via https*.
- Nieuwe agent 1.51.0 (adres vanuit RzMon, reserve-adres, `--fallback` bij het installeren, *Reserve-adres* in de HA-add-on).

## 1.71.0 – 2026-10-24
### Nieuw
- **⚲ Filters op elke pagina**: Dashboard, Meldingen, IDS (Incidenten, Toegang, Blokkades), Kwetsbaarheden en Datalekken.
  - Een paneel met een keuzelijst **per onderdeel** (server, status, soort, check, kanaal, IP-adres, ernst, pakket, CVE, lek, soort gegevens …), met hoe vaak elke waarde voorkomt en een zoekveld bij lange lijsten. **Meerdere waarden** per onderdeel; onderdelen werken samen.
  - **Periode** bij Meldingen en IDS: vandaag, 24 uur, 7 dagen, 30 dagen of van – tot.
  - Actieve filters als **chips** onder de werkbalk (✕ haalt er één weg, *Alles wissen* allemaal).
  - **Per gebruiker bewaard**, ook na herladen; **💾 Opslaan als…** met een naam, met ⭐ terug te halen.
  - De filters staan in het **adres** (`#alerts?server=NAS,Pi&status=crit`, `#ids/acc?result=fail`, `#vulns/leak?status=open`), om als bladwijzer of link te delen.
  - De losse keuzelijst *Alle servers* bij Meldingen en Toegang is opgegaan in *Filters → Server*.
- **Bij openen alles dicht**: servers, dagen, gebundelde regels en adressen staan dicht; wat je openklapt, blijft open tot je herlaadt. Zoeken of filteren klapt de treffers vanzelf open. In *Mijn account → Weergave* kies je **Alles dicht** (standaard) of **Slim openen** (zoals het was), per gebruiker. Ook bij Kwetsbaarheden en Datalekken staat nu *Alles openen / sluiten* in het menu ⋯.

## 1.70.0 – 2026-10-24
### Nieuw
- **🔐 Certificaat voor de agents** (*Instellingen → Agents → Beveiligde verbinding → 🔐 Certificaat bekijken*):
  - in een venster: het adres van de agents (http, het eigen certificaat van RzMon, of dat van je reverse proxy), het eigen certificaat van RzMon op poort 443 (uitgever, namen, geldigheid, vingerafdruk), de vingerafdruk die de agents vastzetten, en **per agent** of hij het huidige certificaat al kent;
  - **⬇ downloaden** als `.crt` (met je wachtwoord), om in je browser of besturingssysteem te vertrouwen;
  - **🔄 vernieuwen** (met je wachtwoord): een nieuwe sleutel, **2 jaar** geldig, met automatisch de hostnaam, alle IP-adressen, het beheeradres en de Basis-URL, plus **eigen extra namen**. Via de nieuwe hulpdienst `rzmon-cert.path` (als root), met een reservekopie en terugzetten als de webserver het niet accepteert. Agents met een vastgezet certificaat gaan vanzelf mee. In de terminal: `sudo php install/install.php --renew-cert`;
  - **dagelijkse controle** van dit certificaat: ℹ️ 14 dagen voordat het verloopt, ⚠️ als het verlopen is (dit gebeurt nu ook zonder beheeradres).
- `install-helper.sh` installeert de hulpdienst voor *Certificaat vernieuwen*; bij een update met de knop *RzMon bijwerken* gebeurt dat vanzelf.

## 1.69.0 – 2026-10-24
### Nieuw
- **🔓 Datalekken via Have I Been Pwned** (*Instellingen → Beveiliging → Datalekken*), met een hoofdschakelaar. Na de update staat hij **uit**.
  - **Wachtwoorden** (gratis): het wachtwoord gaat nooit de deur uit, alleen de eerste 5 tekens van de hash (met opvulling). Bij het instellen van een gelekt wachtwoord een **waarschuwing**; wie **inlogt met een gelekt wachtwoord, moet eerst een nieuw kiezen** (daar wordt een gelekt wachtwoord geweigerd). Drempel instelbaar (standaard: elke treffer). Is HIBP niet bereikbaar, dan gaat alles gewoon door.
  - **E-mailadressen** (API-sleutel, met 🧪 testknop): de adressen van gebruikers, een eigen lijst en een bij HIBP geverifieerd **domein**, dagelijks en gespreid binnen je abonnement. **⚠️ warning** bij een nieuw lek met wachtwoorden; **ℹ️ info** bij een nieuw lek zonder wachtwoorden en bij de eerste controle van een adres (één samenvatting).
  - Tabblad **Datalekken** bij *Kwetsbaarheden* (beheerders): tellers, tegels, zoeken en filters, per adres de lekken met datum, gegevenssoorten en uitleg; **✔ Afgehandeld** (blijft grijs zichtbaar) en **🔍 Nu controleren**.
  - MQTT: `sensor.rzmon_datalekken` en `binary_sensor.rzmon_gelekt_wachtwoord`. *Hoe staat het ervoor?*: *Gelekte wachtwoorden* en *Gelekte e-mailadressen*.
- **Per account bij Gebruikers:**
  - **🔓/🔕 datalek-controle**: nieuwe accounts aan, bestaande accounts uit;
  - **🏠 alleen lokaal**: alleen inloggen vanaf je interne netwerken, bijvoorbeeld voor een noodaccount zonder 2FA. Van buiten geweigerd (ook onthouden apparaten en open sessies), met een ℹ️-melding in een eigen rij bij *Systeeminfo* (*🏠 Inlogpoging van buiten op een lokaal account*), zodat je daar Pushover voor kunt aanzetten. Er blijft altijd minstens één beheerder die ook van buiten mag inloggen.

## 1.68.0 – 2026-10-23
### Nieuw
- **🔒 Beheer via https** (*Instellingen → Beveiliging → Beheer via https*): de webinterface altijd via https, zodat niemand op het netwerk je wachtwoord, je sessie of de pagina zelf (bv. een installatiecommando) kan zien of veranderen.
  - **Beheeradres** via je reverse proxy (bv. `https://rzmon.jouwdomein.nl` via SWAG met Let's Encrypt), met een stappenplan en een kant-en-klaar voorbeeld voor SWAG en de DNS-rewrite in AdGuard Home.
  - **Certificaatkaart**: uitgever, namen, geldigheid, dagen nog geldig, vingerafdruk en of het vertrouwd is, voor het beheeradres en de nooddeur; plus of de naam intern wijst (DNS-rewrite). **Elke dag** gecontroleerd: **ℹ️ info 14 dagen** voor het verloopt (*Systeeminfo → 🔐 Certificaat verloopt binnenkort*), **⚠️** als het verlopen of ongeldig is, ✅ als het weer goed is.
  - **Beheer alleen via https**: http gaat naar het beheeradres, met **HSTS** (de eerste 7 dagen 1 dag, daarna zonder problemen vanzelf 1 jaar). Aanzetten kan alleen als je al via het beheeradres binnen bent en het certificaat klopt. Agents, hun downloads en de REST API blijven via http werken.
  - **Nooddeur**: `https://<IP van RzMon>/` (self-signed) werkt vanaf je interne netwerken altijd, ook met een verlopen certificaat. Buitengesloten: `php install/install.php --https-off`.
  - **Rode balk** op de inlogpagina via http, en **Inloggen via http weigeren**.
  - **2FA verplicht van buiten je interne netwerken**: zonder 2FA van buiten geweigerd; een onthouden apparaat geldt van buiten alleen als het met 2FA is onthouden; *wachtwoord vergeten* van buiten alleen met 2FA. API-sleutels blijven werken.
  - Uitzetten vraagt je wachtwoord. *Hoe staat het ervoor?* toont *Beheer via https*, *Certificaat*, *Lokale DNS-rewrite*, *Reverse proxy* en *2FA van buiten*.
- **Reverse proxy veiliger**: RzMon herkent https via `X-Forwarded-Proto` (en de naam via `X-Forwarded-Host`), maar alleen van een adres bij *Reverse proxy IP's*; de sessiecookie krijgt dan `Secure`. Komen er proxy-kopteksten van een **onbekend adres**, dan gelden die bezoekers als **extern** (nooit inloggen zonder wachtwoord, 2FA verplicht als dat aan staat) en krijg je één keer per dag een ⚠️-melding.

## 1.67.0 – 2026-10-23
### Nieuw
- **Meldingen, IDS en Kwetsbaarheden in het nieuwe jasje**, net als het dashboard: tellers onder de header (blijven staan bij scrollen, klikbaar als filter), kerncijfers als tegels, een werkbalk met zoeken en filterchips, en compacte rijen.
  - **Meldingen**: tellers van vandaag (Critical · Warning · Onbekend · Hersteld · Info · Beveiliging), tegels (vandaag met een lijntje per uur en de vergelijking met gisteren, nu open, **niet verzonden 24 u** met de reden, drukste server, laatste melding), zoeken en een filter per server. *Niet verzonden* is een **rood ✕ op het kanaal-icoon** met de reden als tooltip, niet meer in de tekst. **Herhalingen gebundeld** (*Ingelogd: admin · 5×*, uit te klappen).
  - **IDS**: tellers (open incidenten, geblokkeerd, logins en mislukte logins 24 u), tegels (modus, servers bewaakt, open incidenten, nu geblokkeerd, mislukte logins met een lijntje), servers als compacte regels, tabbladen in de stijl van de bovenbalk, chips per soort (*Poorten · Bestanden · Processen · Logins*), **gelijke incidenten gebundeld** met *✔ Afhandelen (3)* in één keer. **Toegang** in de stijl van Meldingen.
  - **Kwetsbaarheden**: tellers per ernst en actief misbruikt, **één melding bovenaan** bij dezelfde scanfout op meerdere servers, tegels (servers gescand, kwetsbare pakketten, met oplossing, actief misbruikt, volgende scan), chips met aantallen, en kaarten met een balkje per ernst.
  - Overal ook op de telefoon (tellers als chips, tegels opzij te schuiven) en in licht en donker.

## 1.66.0 – 2026-10-23
### Nieuw
- **Vernieuwd dashboard**, overzichtelijker en moderner:
  - **Tellers direct onder de header** (OK, Warning, Critical, Onbekend, Onderhoud) met grote cijfers in hun kleur; ze blijven staan als je scrolt en filteren nog steeds.
  - **Kerncijfers als tegels**: de toestand met de score als ring, servers bereikbaar, checks OK, open problemen (met het langst openstaande) en de beschikbaarheid over 24 uur met een lijntje. Op de telefoon schuif je ze opzij.
  - **⚠️ Nu aandacht nodig**: alle open problemen in één lijst, critical eerst, met ✔ *Bevestig* en 🔧 per regel; 6 zichtbaar (op de telefoon 3), de rest uit te klappen.
  - **Werkbalk**: zoeken, filterchips met aantallen (*Alle · Problemen · Onderhoud · Agent · Home Assistant · Remote · Lokaal*), sorteren (*Ergste eerst* of *Op naam*), een menu ⋯ met *Onderhoud*, *Alles nu checken* en *Alles openen*, en *＋ Server*. Het schakelaartje *Alleen problemen* is de chip *Problemen* geworden.
  - **Servers met problemen** als kaart, met een icoon voor het soort server en **mini-grafiekjes van CPU, RAM en disk over 24 uur**; **servers waar alles OK is compact** eronder (*✔ Alles in orde*).
  - Blox en L1nes (Small en Large) blijven, te kiezen onder *Mijn account → Weergave*.
### Opgelost
- De teller op het tabblad Meldingen viel over het belletje heen.

## 1.65.2 – 2026-10-23
### Opgelost
- **TrueNAS: agent bijwerken mislukte met "Fout op regel 351"**. Het installatiescript maakte de map van de agent op de pool ook bij een update opnieuw aan (`mkdir`) en zette de rechten op 700. Op sommige datasets lukt dat niet. Een map die al bestaat wordt nu niet meer aangemaakt, en lukken de rechten niet (ACL's), dan is dat alleen een waarschuwing. Kan de map echt niet gemaakt worden, dan staat de reden in de melding.
- Een fout in het installatiescript noemt nu ook het **commando** dat misging (bij bijwerken vanuit RzMon was alleen het regelnummer te zien).

## 1.65.1 – 2026-10-23
### Opgelost
- **E-mail aanzetten gaf "Vul de SMTP-server en een ontvanger in, of zet e-mail uit"**, ook als die al ingevuld waren, en daarna bleef alles in die kaart op *✘ niet opgeslagen* staan. Sinds het meteen opslaan (1.61.0) gaat alleen het gewijzigde veld naar de server, en die controleerde alleen dat ene verzoek. Nu kijkt hij voor de rest naar de opgeslagen waarden. Hetzelfde gold voor de Home Assistant-webhook en MQTT.

## 1.65.0 – 2026-10-23
### Nieuw
- **📌 Certificaat vastzetten** en **🌐 alleen vanaf het bekende IP-adres** zijn nu ook **per agent** in te stellen: *algemene instelling*, *aan* of *uit*. In de Agent Manager en in de tabel bij *Instellingen → Agents → Beveiligde verbinding* (kolom 📌 · 🌐). Uitzetten waar het nu geldt vraagt om je wachtwoord.

## 1.64.0 – 2026-10-23
### Nieuw
- **🔐 Beveiligde verbinding met de agents** (Instellingen → Agents → *Beveiligde verbinding*; **Nieuwe agent 1.50.0**):
  - **Eigen sleutel per agent**: geen token meer over de lijn, elk verzoek versleuteld of ondertekend. Wordt één server gehackt, dan geldt dat alleen voor die server. Agents die al versleutelden, stappen vanzelf over; een verzoek met alleen het token wordt dan geweigerd (⚠️).
  - **Koppelcode** (Agent Manager → 🔗 *Koppelcode maken*): eenmalig en 15 minuten geldig. Het installatiecommando controleert eerst het installatiescript en de agent (SHA-256). Het venster meldt *✔ Gekoppeld*. Ook voor de Home Assistant-add-on (`pair_code`).
  - **Sleutels vernieuwen**: vanzelf elke 30 dagen (of 7, 90, alleen met de hand), zonder onderbreking; 🔄 per server.
  - **📌 Certificaat van RzMon vastzetten** bij een eigen (self-signed) certificaat: de agents accepteren alleen dat certificaat; bij een nieuw certificaat controleren ze het met hun sleutel. Aan en uit te zetten.
  - **🌐 Alleen vanaf het bekende IP-adres**: een agent van een ander adres wordt geweigerd, met een ⚠️-melding en Pushover; met **✔ Toestaan** laat je hem weer toe. Aan en uit te zetten.
  - Uitzetten van vastzetten of het IP-slot vraagt om je wachtwoord.
  - *Hoe staat het ervoor?* toont agents zonder eigen sleutel en agents die op toestemming wachten.
- Agents werken zichzelf **automatisch** alleen nog bij via een versleutelde verbinding; onversleuteld alleen met de knop.
- Een sleutel gaat nooit meer leesbaar over de lijn: agents zonder sleutel koppel je met een koppelcode (de algemene sleutel voor agents 1.49.x geef je zo nodig mee met `--key`).

## 1.63.0 – 2026-10-23
### Nieuw
- **Nieuwe tabbladen**: Dashboard, Meldingen, IDS en Kwetsbaarheden in één afgeronde balk midden in de bovenbalk, met eigen lijn-iconen en een vlak dat naar het actieve tabblad schuift. De bovenbalk blijft staan als je scrolt.
- **Op de telefoon een tabbalk onderaan het scherm**, zoals in de Home Assistant-app: icoon met kort label, niets valt meer weg.
- De tellers zijn bolletjes op het icoon, in de kleur van het ergste probleem, en pulseren kort als het aantal omhooggaat.

## 1.62.0 – 2026-10-23
### Nieuw
- **✅ Hoe staat het ervoor?** (stap 3 van de vernieuwing van de instellingen): het eerste onderdeel van Instellingen, met een score en een lijst aandachtspunten: meldkanaal, automatische back-up, 2FA voor beheerders, inlogbeveiliging, nieuwe RzMon-versie, verouderde of onversleutelde agents, HTTPS, kwetsbaarheden en IDS. Klik op een punt en je staat bij de instelling. Een groep met een aandachtspunt krijgt een oranje of rood bolletje in de zijbalk.
- **🔍 Zoek een instelling**: zoekt in de onderdelen en in alle velden; met Enter spring je naar het veld, dat even oplicht.
- Lange uitleg is ingekort (*ⓘ meer uitleg*), lange toelichtingen bij een veld zijn een **ⓘ** met tooltip.
- Zelden gebruikte opties staan ingeklapt onder **▸ Geavanceerd** (Pushover, Alarmgedrag, E-mail, MQTT, Toegang).

## 1.61.0 – 2026-10-23
### Nieuw
- **Instellingen worden meteen opgeslagen** (stap 2 van de vernieuwing): schakelaars en keuzelijsten direct, tekstvelden zodra je ze verlaat of op Enter drukt. Naast het veld staat kort **✔ opgeslagen**, bij de titel *✔ alles opgeslagen*; klopt een waarde niet, dan **✘ niet opgeslagen** met de reden. Alleen wat je veranderde gaat naar de server. Ook bij *Toegang en inlogbeveiliging*, de stille uren en je e-mailadres op *Mijn account*.
- De knoppen *💾 Instellingen opslaan* en *Toegang opslaan* zijn weg. Gevoelige acties vragen nog steeds om je wachtwoord.

## 1.60.0 – 2026-10-23
### Nieuw
- **Accountmenu rechtsboven** (op de plek van de uitlogknop): *👤 Mijn account*, *⚙️ Instellingen* (beheerders), het thema (auto, licht, donker), de taal (NL of EN) en *Uitloggen*. Via het lokale netwerk zonder account: *🏠 Lokaal netwerk* met *Inloggen met je account*.
- **Mijn account** (alleen als je met een account bent ingelogd): e-mailadres, taal, wachtwoord wijzigen, **tweestapsverificatie van je eigen account**, onthouden apparaten, **je laatste 10 logins** (ook mislukte) en de weergave op dit apparaat (Blox of L1nes, Small of Large). Gebruikers en *alleen lezen* zien alleen deze pagina.
- **Instellingen met een zijbalk** (stap 1 van de vernieuwing): onderdelen in de groepen Meldingen, Monitoring, Beveiliging, Agents en Systeem, één tegelijk in beeld, met een eigen adres (bv. `#settings/backup`). Op de telefoon een keuzelijst. *Setup* staat onder Systeem. Het tabblad *Instellingen* in de bovenbalk is weg; Instellingen zit in het accountmenu.
- De instellingen volgen niet meer Blox/L1nes; die keuze geldt nog voor het dashboard en de meldingen.

## 1.59.0 – 2026-10-23
### Nieuw
- **ℹ️ Systeeminfo per melding** (*Instellingen → Meldingen → ℹ️ Systeeminfo*): voor elke melding van RzMon zelf kies je **Pushover**, **e-mail**, **Home Assistant** en de **meldingenpagina**, en of Pushover **stil** of **met geluid** komt. Dat zijn: RzMon bijgewerkt; agent bijgewerkt, agent bijwerken mislukt, agent verbonden; ingelogd, mislukte login; account geblokkeerd en gedeblokkeerd, IP geblokkeerd en blokkade opgeheven; nieuwe kwetsbaarheden, pakketten bijgewerkt of mislukt; en ⚠️ niet-geautoriseerde verbinding. Met 🧪 stuur je per melding een voorbeeld.
- Tijdens stille uren gaat systeeminfo niet naar buiten, maar wel op de meldingenpagina. ⚠️ *Niet-geautoriseerde verbinding* gaat ook tijdens stille uren, en kan nu ook naar e-mail of Home Assistant.
- Na de update werkt alles zoals voorheen: de keuzes zijn overgenomen uit de rij Info. Die rij heet nu **Info (checks)** en geldt alleen nog voor checks.

## 1.58.2 – 2026-10-23
### Nieuw
- Ook het **opheffen** van een blokkade staat als ℹ️-melding in *Meldingen*: *🔓 Account gedeblokkeerd* en *✅ Blokkade opgeheven*, met wie het deed (ook via de terminal met `--unlock` of `--unblock-all`) of dat de ingestelde tijd voorbij was. Verlopen blokkades worden nu binnen een minuut opgeruimd (en verdwijnen uit de lijst ⛔ *Blokkades*).

## 1.58.1 – 2026-10-23
### Nieuw
- Elke blokkade staat nu ook als **ℹ️-melding** in *Meldingen*: *🔒 Account geblokkeerd* (inlogbeveiliging) en *⛔ IP geblokkeerd* (door de inlogbeveiliging of met de hand), met de reden, door wie en tot wanneer. De ⚠️-melding met Pushover blijft zoals hij was.

## 1.58.0 – 2026-10-23
### Nieuw
- **🔐 Inlogbeveiliging** (*Instellingen → Toegang*, standaard aan): na **3** mislukte pogingen (ook een verkeerde 2FA-code) binnen **10** minuten wordt het **account** geblokkeerd en het **IP-adres**, als dat niet uit je lokale netwerken komt. Aantal, tijd en wat er geblokkeerd wordt stel je zelf in.
  - Pogingen tellen apart per account (vanaf elk IP) en per IP-adres.
  - Een geblokkeerd account kan vanaf je **lokale netwerk** nog inloggen, zodat niemand van buiten je kan buitensluiten. Van buiten zie je de melding *account geblokkeerd* alleen bij het juiste wachtwoord.
  - De blokkade gaat na **60 minuten** vanzelf weg (in te stellen; 0 = tot een beheerder deblokkeert). Deblokkeren: bij *Gebruikers* (🔓 Deblokkeren) en bij ⛔ *Blokkades*, of op de server met `sudo php install/install.php --unlock <gebruiker>`.
  - ⚠️-melding met Pushover bij elke blokkade.
- ⛔ *Blokkades* toont automatische blokkades (*auto*) en tot wanneer ze gelden.

## 1.57.4 – 2026-10-23
### Opgelost
- **Het venster van pakketten bijwerken (Kwetsbaarheden) werd na een paar seconden vervangen door dat van de RzMon-update.** Beide vensters hebben dezelfde opmaak, en de controle van de RzMon-update (die het venster bij een hangende verbinding opnieuw opvraagt) zag het venster van Kwetsbaarheden voor het zijne aan. Nu kijkt die alleen naar het eigen venster.

## 1.57.3 – 2026-10-23
### Opgelost
- **Opengeklapte onderdelen gingen steeds weer dicht.** De pagina's Meldingen, IDS en Kwetsbaarheden worden elke 20 seconden ververst; daarbij klapte alles weer in, zoals *Uitvoer* (het logboek) bij een server, een andere dag bij Meldingen of een uitgeklapt bericht. Nu blijft open wat je openzette, en blijft de pagina op dezelfde plek staan.
- Nieuwe agent 1.49.1: pakketten bijwerken via de agent mislukte op servers met systemd met *_: line 34: : command not found*. Werk de agents bij (*Instellingen → ⬆ Agents bijwerken*) en probeer het opnieuw.

## 1.57.2 – 2026-10-23
### Opgelost
- **Kwetsbaarheden: na het invoeren van je wachtwoord verscheen soms geen voortgang.** Het venster ging eerst dicht en het voortgangsvenster opende pas daarna; lukte die eerste vraag om de stand niet (even geen verbinding, telefoon), dan bleef het leeg. Nu blijft het venster open en wisselt het meteen naar de voortgang (*Wachten op de agent*, met de pakketten); de stand wordt daarna steeds opnieuw opgevraagd, ook na een mislukte vraag.

## 1.57.1 – 2026-10-23
### Opgelost
- Op de pagina Meldingen stond bij een melding die nergens heen gestuurd is (kanaal of meldregel uit) het icoontje ✉️✕. Dat leek op een mislukte e-mail, ook als e-mail uit staat. Dat is nu 🔕 (*niet verstuurd, alleen op deze pagina*). RzMon probeerde nooit een mail te sturen als e-mail uit staat.

## 1.57.0 – 2026-10-23
### Nieuw
- **🔐 Versleutelde agents** (*Instellingen → Toegang → Versleuteling van de agents*). Met **🎲 Sleutel genereren** maak je één sleutel; agents vanaf **1.49.0** krijgen hem bij hun volgende rapport en versturen daarna alles versleuteld (AES-256 met een handtekening): het rapport, de voortgang van pakketten bijwerken en het ophalen van hun instellingen. Het antwoord van RzMon komt ook versleuteld terug. Oude of opnieuw afgespeelde berichten en een verkeerde sleutel worden geweigerd. Kies *Uit*, *Aan* (standaard; oude agents werken nog) of *Verplicht*, en per server een eigen keuze in de Agent Manager. Een nieuwe sleutel: de vorige blijft nog 24 uur geldig. Het installatiecommando in de Agent Manager geeft de sleutel mee (`--key`). **Nieuwe agent 1.49.0** nodig om te versleutelen.
- **⛔ Blokkades** op IP-adres of netwerk (`203.0.113.0/24`, ook IPv6) voor **heel RzMon**: webpagina, inloggen, REST API en agents. Op de kaart *Blokkades*, of met één klik (*⛔ blokkeren*) bij een melding. Jezelf en de RzMon-server kun je niet blokkeren; buitengesloten: `sudo php install/install.php --unblock-all`.
- **⚠️ Niet-geautoriseerde verbinding** in *Meldingen* en **altijd naar Pushover** (ook tijdens stille uren): een agent met een fout token of een verkeerde sleutel, een verkeerde of verlopen API-sleutel, of 3 mislukte logins binnen 10 minuten. Eén melding per IP per uur, daarna een teller.
- **ℹ️ Logins in RzMon** (wie, vanaf welk IP, welk apparaat, met of zonder 2FA) en mislukte pogingen, en **ℹ️ Agent verbonden** (eerste keer, weer verbonden, ander IP). Altijd op de pagina Meldingen; de andere kanalen volgen de rij *Info*.
- Nieuwe agent 1.49.0.

## 1.56.1 – 2026-10-23
### Opgelost
- **Het update-venster kon blijven hangen op *Installeren*.** Tijdens het installeren worden PHP en Apache herstart; een vraag om de voortgang die op dat moment liep, kon dan eeuwig blijven wachten, waarna het venster niets meer ververste. Nu wacht elke vraag hooguit 10 seconden, en komt er 20 seconden niets binnen (of kom je terug in de app op je telefoon), dan vraagt het venster opnieuw.
- **Een afgebroken update bleef altijd "bezig".** Het update-script geeft nu elke 10 seconden een teken van leven, en stopt het onverwacht, dan meldt het dat zelf. Blijft het teken van leven uit (90 seconden, of 20 minuten bij een update die nog met het oude script loopt), dan zegt het venster dat de update niet meer reageert, met het logboek en wat je op de server kunt controleren. Daarna kun je opnieuw bijwerken.
- Het teken van leven werkt vanaf de update ná deze, omdat het update-script zelf tijdens deze update wordt vernieuwd. De rest werkt meteen.

## 1.56.0 – 2026-10-23
### Nieuw
- **Voortgang bij bijwerken op de pagina 🐞 Kwetsbaarheden.** Na *⬆ Bijwerken* blijft het venster open met een voortgangsbalk, de stappen (*Wachten op de agent → Pakketlijst ophalen → Downloaden → Installeren → Klaar*), waar de server nu mee bezig is (bv. *Installeren: openssl*) en de laatste regels van apt of dnf. Met *Op de achtergrond* sluit je het; bij de server staat dan *⏳ Bezig met bijwerken 45%* om het weer te openen. **Agent 1.48.0 nodig** voor het percentage; met een oudere agent zie je een bewegende balk.
- Na het bijwerken scant RzMon de server meteen opnieuw zodra de nieuwe softwarelijst binnen is; het venster laat zien wanneer dat klaar is.
- ℹ️ Info-melding als pakketten bijwerken klaar is of mislukt (volgt de rij *Info* bij 🔔 Meldingen).
- Nieuwe agent 1.48.0.

### Opgelost
- *Instellingen → 🐞 Kwetsbaarheden* staat in L1nes nu in de groep *📈 Monitoring*, onder 🛡️ IDS (stond bovenaan), met een samenvatting achter de titel.

## 1.55.0 – 2026-10-23
### Nieuw
- **Tellers op de tabbladen Dashboard en Meldingen**, net als bij 🛡️ IDS. *Dashboard*: het aantal nieuwe problemen sinds je laatste bezoek (checks die warning, critical of onbekend werden en dat nog zijn), in de kleur van het ergste. *Meldingen*: het aantal nieuwe meldingen sinds je die pagina voor het laatst opende (zonder info en bevestigingen). Open je het tabblad, dan gaat de teller naar 0. Dit wordt per gebruiker onthouden, dus ook op je telefoon. Het totaal staat ook in de titel van het browsertabblad, bv. *(3) RzMon*.
- **Blox in Small en Large**, net als L1nes (*Instellingen → Weergave*). *Small*: compacte tegels met naam, status en de checks met problemen, zodat er meer servers in beeld passen; meldingen op één regel. *Large*: zoals altijd. Blox en L1nes onthouden elk hun eigen keuze; Blox blijft standaard op Large.
- **Bijwerken in een venster met voortgangsbalk.** *Nu bijwerken* of het label **⬆** bovenin opent een venster met de vraag of je wilt bijwerken (met wat er nieuw is en *Eerst een back-up maken*). Daarna zie je een voortgangsbalk met percentage, de stappen, waar de installatie nu mee bezig is en de laatste regels van het logboek. Herstart RzMon even, dan wacht het venster; na herladen gaat het vanzelf weer open. Klaar: de pagina laadt de nieuwe versie.
- De hulpdienst geeft bij *Installeren* nu ook het onderdeel door (bv. *Database (4/9)*). Dat zie je vanaf de volgende update, omdat de hulpdienst zelf tijdens deze update wordt vernieuwd.

## 1.54.2 – 2026-10-23
### Opgelost
- **Kwetsbaarheden: scannen mislukte bij servers met veel kwetsbaarheden** (meer dan 500, bijvoorbeeld Debian of Proxmox) met *SQLSTATE[HY093]: Invalid parameter number*. Dat kwam door het opslaan in de database, niet door OSV.dev; toch stond er *OSV.dev niet bereikbaar*. Beide zijn opgelost: andere fouten heten nu *Scannen mislukt*.
- Een server waarvan de scan mislukte, wordt nu elk uur opnieuw geprobeerd in plaats van pas bij de dagelijkse scan. Na de update komt het dus vanzelf goed; met *🔍 Nu scannen* meteen.
- Op de telefoon stond het pijltje ▸ bij een server op een eigen regel.

## 1.54.1 – 2026-10-23
### Opgelost
- De schakelaar **Kwetsbaarheden aan** (*Instellingen → 🐞 Kwetsbaarheden*) deed niets zolang je niet ook op *💾 Instellingen opslaan* klikte. Nu werkt hij direct, net als de schakelaar van het IDS: je ziet *Kwetsbaarheden aangezet*, en na een tel staat het tabblad 🐞 Kwetsbaarheden in de bovenbalk (of is het weg bij uitzetten).

## 1.54.0 – 2026-10-23
### Nieuw
- **🐞 Kwetsbaarheden**: een nieuwe pagina met de software per server en de bekende kwetsbaarheden (CVE's) daarbij. Standaard **uit**; aanzetten bij *Instellingen → 🐞 Kwetsbaarheden*. Zichtbaar voor beheerders en gebruikers.
  - RzMon zoekt de kwetsbaarheden op bij OSV.dev, met de adviezen van de distributie zelf (Debian, Ubuntu, Rocky Linux, AlmaLinux en Alpine; RHEL en CentOS via AlmaLinux). Alleen pakketnamen, versies en de distributie gaan naar OSV.dev.
  - Per server: pakket, geïnstalleerde versie, *opgelost in*, de CVE's per ernst, **🌐 bereikbaar**, **⚠️ actief misbruikt** (CISA) en **↻ herstart nodig**. Met tellers, zoeken, filters en de hele softwarelijst.
  - Klik op een CVE voor de omschrijving, de CVSS-score met uitleg, de kans op misbruik (EPSS), de adviezen, en per server het commando om bij te werken.
  - **Bijwerken via de agent** per pakket of alle beveiligingsupdates tegelijk (beheerders, met je wachtwoord, als commando's als root aan staan voor die server). Anders krijg je het commando om zelf uit te voeren.
  - **Risico accepteren** met een reden, ℹ️ info bij een nieuwe critical of actief misbruikte kwetsbaarheid, de REST API (`/v1.php/vulnerabilities`, nieuw recht *Kwetsbaarheden lezen*) en MQTT-sensoren per server.
  - Nodig: uitgaand HTTPS naar `api.osv.dev`, `www.cisa.gov`, `api.first.org` en `services.nvd.nist.gov`.
- Nieuwe agent 1.47.0: stuurt de softwarelijst mee en kan pakketten bijwerken. Agent 1.47.0 nodig voor *Kwetsbaarheden* op agent-servers.

## 1.53.1 – 2026-10-22
### Opgelost
- Checkformulier: met **ℹ️ Alleen info-meldingen** aan zie je bij *🔔 Meldingen* alleen nog de rij **ℹ️ Info** (*Eigen info-kanalen voor deze check*); warning, critical, onbekend, hersteld en anti-flapping zijn dan verborgen. Zet je het uit, dan komt alles terug, met de instellingen die je eerder had.

## 1.53.0 – 2026-10-22
### Nieuw
- **Info-checks:** in het checkformulier staat de schakelaar **ℹ️ Alleen info-meldingen**. Zo'n check telt nooit als storing. Bij een statuswissel komt er één info-melding (*"nu WARNING: …"*, *"weer OK: …"*) in plaats van warning, critical of hersteld; *melden na … mislukte checks* geldt ook hier. Op het dashboard heeft hij een blauwe stip met de echte status (*ℹ️ CRITICAL*); de server blijft groen en de check telt niet mee in de gezondheid, de tellers en *⚠️ Problemen*. MQTT en de REST API geven `"info": true`.
- **📋 Meldingenpagina** als kanaal in de rij **ℹ️ Info** (algemeen en per check): of info-meldingen op de pagina Meldingen komen. Staat standaard aan, dus er verandert niets.
- Info staat na de update nog steeds uit: zet de rij Info op *Direct* om info-meldingen te ontvangen.

## 1.52.0 – 2026-10-22
### Nieuw
- **ℹ️ Info-meldingen** voor gebeurtenissen die geen storing zijn. In *Instellingen → 🔔 Meldingen* staat een nieuwe rij **ℹ️ Info** (nooit of direct, met de kanalen Pushover, e-mail en Home Assistant). Per check anders in te stellen (✎ → 🔔 Meldingen → *Eigen meldregels*). Na de update staat info **uit**, dus er verandert niets tot je het zelf aanzet.
  - **Server herstart:** nieuwe check **🔄 Herstart** (＋ Check, groep Systeem) voor de RzMon-server en agent-servers; ook de checks *HA OS herstart* (geplande herstart) en SNMP *Uptime* geven info bij een herstart.
  - **SSL-certificaat vernieuwd:** bij een certificaat-check.
  - **Agent bijgewerkt** (of mislukt): per server uit te zetten in de Agent Manager (*Info bij agent-updates*).
  - **RzMon bijgewerkt.**
  - Info gaat direct en via Pushover stil (prioriteit -1). Tijdens stille uren en onderhoud wordt hij niet verstuurd en komt hij niet in de samenvatting achteraf.
  - Op de pagina **Meldingen** staat elke info-melding altijd, in het blauw met ℹ️, met een filter *Alles · Zonder info · ℹ️ Info*. Home Assistant krijgt `"event": "info"`.
- Nieuwe agent 1.46.0: stuurt zijn opstarttijd mee (nodig voor de check *Herstart* op agent-servers). Werk je agents bij met de knop in *Instellingen → ⬆ Agents bijwerken*.

### Opgelost
- **Anti-flapping hield geen rekening met "melden na … mislukte checks achter elkaar".** Een check die vaak wisselde, gaf meteen een melding *FLAPPEND* en per status een melding, ook als hij maar één keer mislukte. Nu flapt hij stil tot het ingestelde aantal gehaald is. Daardoor leek het of bestaande checks de instelling oversloegen en nieuwe niet.

## 1.51.1 – 2026-10-22
### Opgelost
- Teksten die de agent zelf meestuurt, staan nu ook in het Engels als *Taal van meldingen en checkberichten* op English staat. Het gaat om de diepere servicecontrole (bijvoorbeeld *database antwoordt (ping)*), sockets, de extra test en de eigen test, en om fouten bij log-, commando-, Podman-, certificaat- en Home Assistant-checks en bij het bijwerken van een agent. RzMon vertaalt ze zelf: je hoeft de agent niet bij te werken.

## 1.51.0 – 2026-10-22
### Nieuw
- **⚠️ Problemen bovenaan per server.** Checks in warning, critical of onbekend staan op het dashboard bovenaan de server in de groep *⚠️ Problemen*, met een kopje per status (🔴 Critical, 🟠 Warning, ⚪ Onbekend) en onderaan *✔ Bevestigd*. Ze staan niet ook nog in hun gewone groep; zodra een check weer OK is, gaat hij daar vanzelf naar terug. Werkt in Blox en L1nes, ook bij servers met weinig checks.
- Checks in onderhoud blijven in hun gewone groep.
- De groep *Problemen* is in te klappen; komt er een nieuw probleem bij, dan gaat hij vanzelf weer open.

## 1.50.0 – 2026-10-22
### Nieuw
- **Engelse interface (deel 2): nu helemaal vertaald.** Ook de instellingen, IDS, alle vensters (check, server, Agent Manager, SNMP, poortscan, back-up …), foutmeldingen, de setup-pagina en de bevestig-pagina uit Pushover.
- **Taal van meldingen en checkberichten** (*Instellingen → 🔔 Meldingen*): Nederlands of English. Geldt voor Pushover, e-mail, Home Assistant en MQTT, de berichten van checks, IDS- en toegangsregels en de antwoorden van de REST API. Na de update staat dit op Nederlands, dus er verandert niets tot je het zelf aanpast.
- Mails voor *wachtwoord vergeten* gaan in de taal van het account.
- Op het lokale netwerk (zonder wachtwoord) typ je ter bevestiging het woord in je eigen taal, bijvoorbeeld *BLOCK* of *BLOKKEREN*; beide worden geaccepteerd.
- Wat al bewaard is (oude meldingen, het logboek), blijft in de taal van toen.

### Opgelost
- De inlogcode (tweestapsverificatie) en de link voor een nieuw wachtwoord herkenden "opnieuw inloggen" en "link verlopen" aan de tekst van de foutmelding; dat werkt nu ook in het Engels.

## 1.49.0 – 2026-10-22
### Nieuw
- **Engelse interface (deel 1).** Bovenaan *Instellingen* staat een schuifje **EN ◯ NL**. De keuze hoort bij je account en gaat mee naar elk apparaat. Bestaande accounts blijven Nederlands; nieuwe accounts en de inlogpagina volgen de taal van de browser.
- Vertaald: inloggen en wachtwoord vergeten, de bovenbalk, het dashboard (gezondheidsbalk, servers, checks) en het tabblad *Meldingen*. Datums en getallen volgen de taal. De rest (instellingen, IDS, vensters, checkberichten en meldingen) volgt in een volgende versie.
- **Setup** staat niet meer in de bovenbalk, maar als knop **⚙️ Setup** op de pagina *Instellingen*, en alleen voor beheerders.

### Opgelost
- Opende je RzMon direct op *Instellingen* (bijvoorbeeld na herladen), dan gaf de pagina een fout en bleven de API-sleutels leeg.
- "1 dagen geleden" is nu "1 dag geleden".


## 1.48.0 – 2026-10-22
### Nieuw
- **Melden na N mislukte checks.** Onder *Instellingen → 🔔 Meldingen* stel je in hoe vaak een check achter elkaar mag mislukken voordat er een melding uitgaat. Per check kun je een eigen aantal kiezen (✎ → 🔔 Meldingen); leeg = de algemene instelling.
- Het telt per status (warning en critical apart, onbekend telt mee) en werkt samen met *direct* / *na X minuten*: beide moeten kloppen. De herstelmelding verandert niet.
- Op het dashboard staat **⏳ 2/3** bij een check die nog niet gemeld is.
- Na de update staat het aantal op 1, dus alles werkt zoals voorheen tot je het zelf aanpast.
- De REST API geeft per check `status_streak` en `notify_fails`.


## 1.47.0 – 2026-10-22
### Nieuw
- **📡 SNMP.** Per server zet je bij ✎ Bewerken SNMP aan (v2c met community, of v3 met gebruiker, SHA/SHA-256 en AES). RzMon leest het apparaat dan zelf uit, ook zonder agent: switches, UniFi, TP-Link, MikroTik, Synology, een UPS, printers of Proxmox.
- **🔍 Test SNMP** in het serverformulier toont meteen de naam, de fabrikant en de uptime, of wat er mis is.
- **📡 SNMP-checks:** RzMon doorzoekt het apparaat en toont wat er te bewaken valt, om aan te vinken: uptime (herstart), CPU, geheugen, load, temperatuur, elke interface (up/down, verkeer, bezetting), elke schijf of elk volume, UPS (status, lading, looptijd, belasting, accutemperatuur; UPS-MIB en APC), Synology (systeem en ventilatoren, volumes degraded/crashed, schijfgezondheid), printervoorraden en UniFi-clients.
- **Eigen OID:** elke numerieke OID als getal met drempels (met omrekening en "lager is slechter"), als teller (waarde per seconde) of als tekst om te vergelijken.
- Community en wachtwoorden gaan nooit terug naar de browser.
- `install-rocky.sh` installeert `php-snmp` en `net-snmp-utils` (voor `snmpwalk`). Bij een update gebeurt dat ook; met de hand: `sudo dnf -y install php-snmp net-snmp-utils && sudo systemctl restart php-fpm`.


## 1.46.1 – 2026-10-22
### Opgelost
- Nieuwe agent **1.45.2**: de Home Assistant-add-on (en een agent op Alpine Linux) stuurde sinds agent 1.43.0 geen rapporten meer, waardoor Home Assistant in RzMon op *onbereikbaar (agent stil)* stond. Werk de add-on bij in de add-on winkel; Linux-servers werk je bij met ⬆ zoals altijd.

## 1.46.0 – 2026-10-22
### Nieuw
- **Eigen versienummer voor de agent.** RzMon en de agent (met de Home Assistant-add-on) worden apart genummerd. Verandert er alleen iets in RzMon, dan zijn je agents niet meer "verouderd" en hoef je ze niet bij te werken. De agent staat nu op 1.45.1, met een eigen [changelog](agent/CHANGELOG.md). In de *Agent Manager* staat "Agent-versie 1.45.1 ✔ nieuwste" in plaats van een vergelijking met RzMon.
- **Een update verandert je instellingen niet.** Het bijwerken van de database voegt alleen nieuwe instellingen toe. Een bestaande instelling, zoals IDS aan en de modus, wordt nooit meer veranderd; zou een update dat toch doen, dan zet RzMon de oude waarde direct terug. `config.php` bleef al staan.

### Opgelost
- Bij een herinstallatie met het installatiecommando werd `/etc/default/rzmon-agent` opnieuw geschreven (andere volgorde, commentaar weg). Nu blijft het bestand zoals het is; alleen wat je zelf meegeeft, zoals `--token`, wordt aangepast (agent 1.45.1).
- Gaf RzMon tijdens een update even een onvolledig antwoord, dan kon de agent denken dat het IDS uit stond en de blokkades op de server opheffen. De agent bewaart nu alleen een volledige lijst en houdt anders de vorige (agent 1.45.1).

## 1.45.0 – 2026-10-22
### Nieuw
- **Rechten per API-sleutel:** bij het maken kies je wat de sleutel mag: 📖 status lezen, 🛡️ IDS lezen, ⛔ IDS blokkeren en ✔ checks bedienen. Een sleutel met ⛔ vraagt om bevestiging met je wachtwoord.
- **Alleen vanaf:** een sleutel kan beperkt worden tot bepaalde IP-adressen of netwerken.
- **Geldigheid:** een nieuwe sleutel is 6, 12 of 24 maanden geldig (standaard 12). Met ✎ verleng je hem, en pas je rechten en adressen aan.
- **IDS in de API:** `GET /ids`, `/ids/incidents`, `/ids/blocks` en `/ids/access`, en `POST /ids/block` en `/ids/unblock`. Zo kan bijvoorbeeld fail2ban zijn bans aan RzMon doorgeven (voorbeeld in de handleiding, §11). Je LAN, RzMon zelf en *Nooit blokkeren* weigert de API altijd; staat het IDS op *leren*, dan wordt de blokkade alleen vastgelegd.
- **Checks bedienen via de API:** storing bevestigen of de bevestiging intrekken, onderhoud voor een check of een hele server, en een check nu uitvoeren.
- Maken, aanpassen en intrekken van sleutels, en alles wat een sleutel verandert, komt in het logboek.
- Bestaande sleutels houden alleen *Status lezen* en hebben geen vervaldatum; met ✎ geef je ze andere rechten.

## 1.44.0 – 2026-10-22
### Nieuw
- **EPEL automatisch:** heeft de realtime-watcher `inotify-tools` nodig en ontbreekt het, dan kijkt de agent-setup op Rocky, Alma, RHEL en Oracle Linux of EPEL er is. Zo niet, dan installeert hij het eerst (Rocky/Alma: `epel-release`; RHEL: het officiële pakket van het Fedora-project; Oracle: `oracle-epel-release`). Dat gebeurt bij elke installatie en elke update. CRB wordt niet aangezet.
- Lukt het niet (geen internet), dan gaat de installatie gewoon door.
- **Melding in RzMon:** ontbreekt EPEL of `inotify-tools`, dan staat er in de *Agent Manager* een waarschuwing met de oplossing (⬆ Opnieuw installeren, of het commando voor op de server). Op de IDS-pagina staat bij de server *EPEL ontbreekt*.
- Geen EPEL willen: `--no-epel` bij de setup (wordt bewaard als `EPEL=0`).

## 1.43.0 – 2026-10-22
### Nieuw
- **⚡ Realtime-watcher**, per server aan te zetten in de *Agent Manager* (standaard uit). Logins, mislukte pogingen, sudo, su, services die stoppen of crashen, en nieuwe of gewijzigde bestanden onder een 🔴-pad van *Bestanden bewaken* staan binnen een paar seconden in RzMon, in plaats van bij de volgende tik.
- De nieuwe dienst `rzmon-watch` volgt het systemlog (of het logbestand zonder journald) en, met inotify-tools, de bestanden. Bij een gebeurtenis start hij meteen een gewone agent-run (hooguit één per 10 s), zodat alle bestaande logica (IDS, brute force, meldingen) gewoon werkt.
- De status staat in de Agent Manager (*⚡ Realtime actief · systemlog ✔ · bestanden ✔*) en op de IDS-pagina.
- De setup maakt de dienst aan en installeert inotify-tools. Op Rocky/RHEL staat dat in EPEL; lukt het niet, dan werkt realtime voor logins en services nog steeds.
- `REALTIME=0` zet het op een server altijd uit. Niet via cron of op TrueNAS.
- **Home Assistant-add-on:** met realtime aan kijkt de add-on elke 5 s of er iets verandert aan de add-ons, Core of de boot-tijd, en rapporteert dan meteen.
- Twee agent-runs lopen nooit meer tegelijk (de tweede wacht even).
- Agent 1.43.0 nodig (bijwerken met ⬆; de dienst wordt bij het bijwerken aangemaakt).

## 1.42.0 – 2026-10-22
### Nieuw
Home Assistant: wat er op OS-niveau en met de containers gebeurt (add-on 1.42.0).
- **Onverwachte herstart van HA OS:** CRITICAL met een melding (een uur lang), bij stroomuitval, een crash of een handmatige herstart. Een herstart door een OS-update staat er alleen bij.
- **Levensduur van de SD-kaart of eMMC:** slijtage in % met drempels (75/90 %), als de hardware dat meldt.
- **Mislukte OS-update:** CRITICAL als HA OS is teruggevallen op de vorige versie (A/B-bootslots).
- **USB-apparaten:** kies je Zigbee- of Z-Wave-stick (of Bluetooth-adapter) uit een lijst; weg = CRITICAL.
- **Containers:** Core, Supervisor, de plugins en elke add-on met CPU en RAM, in hetzelfde overzicht (📦 Containers) en met dezelfde checks als Podman. Gecrasht = CRITICAL, herstart door de watchdog = WARNING.
- **Plugins** (DNS, Audio, CLI, Multicast, Observer) als service `plugin:<naam>`; hun updates staan bij `updates`.
- **Logbestanden** van HA OS, Core, de Supervisor en add-ons doorzoeken (`ha:host`, `ha:core`, `ha:supervisor`, `ha:addon:<slug>`), met voorinstellingen voor te lage voeding, diskfouten en fouten.
- **＋ Aanbevolen checks** voor Home Assistant in de Agent Manager.
- De add-on krijgt de Supervisor-rol **manager** (alleen om te lezen). Home Assistant vraagt daar bij het bijwerken naar.
- Getest met een nagebootste Supervisor, nog niet op een echte Home Assistant.

### Opgelost
- Containeroverzicht: geen "NaN%" meer bij een gestopte container.

## 1.41.0 – 2026-10-22
### Nieuw
- **⏱ Hoe vaak een agent rapporteert, stel je nu in RzMon in:** 30 s, 60 s, 2 min of 5 min. De standaard (60 s) staat onder *Instellingen → ⬆ Agents bijwerken*; per server kies je het in de *Agent Manager*. De agent neemt het binnen een minuut over.
- De systemd-timer start de agent voortaan elke 30 s; is de tik nog niet om, dan stopt hij meteen. Bij cron en op TrueNAS is één minuut het minimum. De Home Assistant-add-on volgt de tik ook (de optie `interval` is alleen nog voor oudere RzMon-versies).
- **Interval per check ook in de agent:** de diepere controle van een service, de extra test (URL/poort) en logbestanden doorzoeken gebeuren alleen als de check aan de beurt is. Tussendoor gaat het vorige resultaat mee; bij logbestanden gaat er niets verloren.
- **Meteen beoordeeld:** agent-checks worden beoordeeld zodra het rapport binnen is, niet pas bij de volgende cron-minuut. Met een tik van 30 s komt een melding dus sneller.
- *Agent offline* volgt de tik: een agent geldt pas als stil na minstens 3 gemiste tikken.
- Agent 1.41.0 nodig voor de tik van 30 s (bijwerken met ⬆ Bijwerken); oudere agents blijven gewoon werken.

## 1.40.0 – 2026-10-21
### Nieuw
- **📁 Bestanden bewaken (IDS).** Onder *Instellingen → 🛡️ IDS* geef je paden op met een ernst (🟠 warning of 🔴 critical), bv. `/usr/local/bin`, `/etc/nginx` of `/var/www/**/*.php`. Per server voeg je er paden aan toe via *✎ Bewerken*.
- De agent houdt per bestand de SHA-256-hash, grootte, rechten en eigenaar bij (nooit de inhoud). Hij meldt nieuwe, gewijzigde en verwijderde bestanden, en gewijzigde rechten. Komt er SUID of SGID bij, dan is het altijd 🔴.
- Elke minuut een snelle controle; een volledige hash alleen bij een verschil, en dagelijks van alles op de achtergrond.
- Meer dan 10 wijzigingen onder één pad tegelijk (bv. een website-update) worden één incident met de lijst.
- Op de pagina IDS: **✔ Wijziging goedkeuren** / **✔ Alles goedkeuren** en **🚫 Niet meer bewaken**. Bij de server staat hoeveel bestanden er bewaakt worden.
- **＋ Aanbevolen**: RzMon stelt paden voor die de agent op je servers heeft gevonden.
- Uitsluiten van bijvoorbeeld `*.log` en `cache/`. Grenzen: 20 paden (algemeen en per server), 10.000 bestanden per server; bestanden boven 100 MB alleen op grootte en tijd.
- Agent 1.40.0 nodig; werkt op Linux en TrueNAS SCALE, niet in de Home Assistant-add-on.

### Opgelost
- Handleiding en overzicht: blokkeren bij herhaling is **7 dagen** (als het IP de afgelopen 30 dagen al eens geblokkeerd was), niet permanent. Permanent blokkeren gaat met de hand.

## 1.39.0 – 2026-10-21
### Nieuw
- **Checks onder een server in groepen**, in Blox en L1nes: eerst **📊 Systeem** (CPU, RAM, disks), dan **🌐 Bereikbaarheid**, **⚙️ Services**, **📦 Containers**, **🖥️ Commando's**, **📜 Logbestanden**, **🔒 Certificaten** en **🏠 Home Assistant**.
- Elk groepskopje toont het aantal checks en wat aandacht vraagt (🔴 🟠 ⚪, of ✅). Klik erop om de groep in of uit te klappen; dat wordt per server en per apparaat onthouden.
- Binnen een groep staan problemen bovenaan, daarna op naam. Bij Systeem eerst CPU, dan RAM, dan de disks op volgorde van mount.
- Servers met minder dan 5 checks krijgen geen kopjes, wel dezelfde volgorde.

## 1.38.0 – 2026-10-21
### Nieuw
- **Logins, sudo en su verhuizen naar de pagina 🛡️ IDS**, tabblad **🔑 Toegang**. De pagina Meldingen toont alleen nog storingen. Bestaande regels verhuizen bij de update automatisch mee.
- De pagina IDS heeft nu drie tabbladen: **⚠️ Incidenten**, **🔑 Toegang** en **⛔ Blokkades**, met tellers. Het laatste tabblad wordt per apparaat onthouden.
- **Toegang:** per dag, met filters (*SSH, Console, sudo, su, ❌ Mislukt*), een keuzelijst per server en sorteren op elke kolom. Per regel **🙈 Negeer** (gebruiker en/of IP-adres voortaan niet meer tonen) en **⛔ Blokkeer** (IP-adres).
- Knop **⛔ IP blokkeren** bovenaan de pagina IDS, om zelf een IP-adres te blokkeren.
- *Logins en sudo* staat in de instellingen nu onder **🛡️ IDS → 🔑 Toegang** (was *Alarmgedrag*), samen met de lijst *Negeren*. Het werkt ook als het IDS uit staat.
- De agent hoeft niet bijgewerkt te worden.

## 1.37.0 – 2026-10-21
### Nieuw
- **Popup per check:** klik op een check op het dashboard (Blox en L1nes) of op een melding. Je ziet de status en het bericht, de instellingen, de beschikbaarheid over 24 uur en 7 dagen, en de **laatste 5 statuswijzigingen**: van/naar, hoe lang, het bericht dat de wijziging veroorzaakte, en of er gemeld is (wanneer, via welke kanalen) of waarom niet. Met knoppen voor bevestigen, onderhoud, nu checken, grafiek en bewerken.
- Statuswijzigingen worden vanaf nu bewaard, ook als er geen melding uitging, net zo lang als de meldingen.
- **Sorteren op de pagina Meldingen:** klik in L1nes op een kolomkop (Tijd, Status, Server, Check, Bericht, Kanalen): oplopend ▲, aflopend ▼, en de derde klik zet *nieuwste eerst* terug. In Blox een keuzelijst *Sorteren op*. Er wordt binnen elke dag gesorteerd; de keuze wordt per apparaat onthouden.

### Opgelost
- Knoppen onderin een venster lopen op een smal scherm door naar een tweede regel in plaats van buiten beeld te vallen.

## 1.36.0 – 2026-10-21
### Nieuw
- **⇄ Omgekeerde status per check.** In het checkformulier kies je *Status als de check slaagt* (OK, warning of critical) en, bij omgekeerd, *Status als de check mislukt* (standaard OK). Zo krijg je een melding als iets reageert dat juist níet mag draaien of bereikbaar mag zijn, bijvoorbeeld SSH, telnet of een oude server.
- Kan bij ping, TCP-poort, HTTP(S), service, container, Podman, commando en Home Assistant. Een waarschuwing telt als "slaagt"; onbekend blijft onbekend.
- Op het dashboard staat een **⇄** achter de naam van een omgekeerde check, en de melding begint met *⇄ Reageert (dat mag niet)* of *⇄ Reageert niet, zoals bedoeld*.
- Omgekeerde ping-, poort- en HTTP-checks tellen niet mee voor *Bereikbaar*, de gezondheidsbalk en afhankelijke servers.
- Bestaande checks blijven gewoon normaal. De agent hoeft niet bijgewerkt te worden.

## 1.35.1 – 2026-10-21
### Opgelost
- Pagina IDS: bij een Home Assistant-add-on stond *nog geen IDS-rapport*, terwijl er daar nooit een komt. Nu staat er *niet beschikbaar in de Home Assistant-add-on*, en die server staat niet meer in de keuzelijst bij *IP blokkeren*.

## 1.35.0 – 2026-10-21
### Nieuw
- **🛡️ IDS (inbraakdetectie)**, een nieuwe pagina. De agents letten op:
  - nieuwe of gewijzigde gevoelige bestanden (sudoers, `authorized_keys`, passwd/shadow, crontabs, sshd-config, systemd-services …);
  - nieuwe gebruikers, een tweede root-account, nieuwe luisterende poorten, SUID-programma's en kernelmodules, en gewijzigde programmabestanden van pakketten;
  - programma's die vanuit `/tmp` of zonder bestand draaien, mogelijke reverse shells en verbindingen naar bekende malware-poorten;
  - brute force op SSH, een geslaagde inlog na brute force, root-logins en logins vanaf een nieuw IP-adres.
- **Instellingen → 🛡️ IDS**: aan/uit (standaard **uit**) en **leren / blokkeren**. Leren meldt alleen; blokkeren blokkeert ook echt. Overschakelen naar blokkeren vraagt je wachtwoord en komt in het logboek.
- Per server eerst een **basismeting** (standaard 24 uur); daarna alleen afwijkingen. Met **Dit is normaal** komt een melding niet meer terug.
- **Critical** gaat ook naar Pushover, ook tijdens stille uren; een rood bolletje op het tabblad IDS telt de open critical incidenten.
- **Blokkeren** op de aangevallen server, in een eigen nftables-tabel van de agent: automatisch bij brute force (24 uur, bij herhaling binnen 7 dagen permanent) of met **⛔ Blokkeer IP**. **🔓 Deblokkeren** op de pagina IDS. Je LAN, RzMon zelf en een eigen lijst worden nooit automatisch geblokkeerd.
- Op een server blokkeren altijd uitzetten met `IDS_BLOCK=0`. TrueNAS SCALE: alleen detecteren.
- Agent 1.35.0 of nieuwer nodig.

## 1.34.0 – 2026-10-21
### Nieuw
- **Voorinstellingen voor commando-checks**: 21 kant-en-klare checks in drie groepen. De groep die bij de server past, staat bovenaan.
  - **TrueNAS/ZFS:** pools gezond, pools onder 80% vol, scrub zonder fouten, TrueNAS-meldingen, apps.
  - **Proxmox:** quorum, opslag onder 85%, laatste back-uptaak, Ceph, updates.
  - **Linux:** mislukte services, herstart nodig, (beveiligings)updates, NTP, inodes, temperatuur, RAID, SMART, Docker.
- Bij elke voorinstelling staat of hij **root** nodig heeft; het formulier waarschuwt als commando's op die server alleen als nobody mogen.
- **＋ Aanbevolen checks** in de Agent Manager: RzMon herkent TrueNAS, Proxmox of Linux (en Debian- of RHEL-familie) en stelt een set checks voor met vinkjes. Bestaande checks worden overgeslagen.
- De voorinstellingen voor TrueNAS en Proxmox zijn nog niet op een echt systeem getest.

## 1.33.0 – 2026-10-21
### Nieuw
- **🔑 Logins en sudo op de pagina Meldingen** (via de agent): SSH- en console-logins, `sudo` (met het commando, als wie en in welke map) en `su`. Ook mislukte pogingen (fout wachtwoord, *niet in sudoers*, mislukte SSH-logins); die worden per server en IP-adres per uur opgeteld. Per regel staat wie, wat en op welke server.
- **Filterknoppen** op de pagina Meldingen: *Alles · ⚠️ Storingen · 🔑 Toegang*, en tellers 🔑 en ❌ in de dagkop.
- **Instellingen → Alarmgedrag:** aan/uit (standaard aan) en een lijst met gebruikers en IP-adressen om te negeren. Op een server zelf: `AUTH_EVENTS=0`.
- Wachtwoorden in sudo-commando's (bv. `mysql -p…`, `password=…`) worden al op de server gemaskeerd. Er gaat geen Pushover-, mail- of HA-bericht uit.

## 1.32.0 – 2026-10-21
### Nieuw
- **Meldingen per dag:** de pagina *Meldingen* groepeert alles per dag ("Vandaag", "Gisteren", "maandag 19 oktober"…), met tellers per dag (🔴 critical, 🟠 warning, ⚪ onbekend, ✅ hersteld, ✔ bevestigd). Vandaag staat open, de rest is dicht; **⊞ Alles openen** klapt alles in één keer open. Werkt in Blox en L1nes.
- De pagina toont nu **alle** meldingen van de bewaartermijn, in plaats van alleen de laatste 50.
- **Instelling *Meldingen bewaren (dagen)*** (*Instellingen → Alarmgedrag*). Zolang je die niet aanpast, blijft het zoals het was: 3× de historie (standaard 90 dagen).

## 1.31.1 – 2026-10-21
### Nieuw
- **[FEATURES.md](FEATURES.md)**: een overzicht van alle features van RzMon, de agent, TrueNAS en de Home Assistant-add-on, met verwijzingen naar de handleiding. Gelinkt vanuit de README.

## 1.31.0 – 2026-10-21
### Nieuw
- **Commando-check** (*＋ Check → Commando*): de agent voert een commando uit en RzMon vergelijkt de uitvoer met het antwoord dat je verwacht (*is gelijk aan*, *bevat*, *regex* of *exitcode 0*). Klopt het niet, dan critical of warning (naar keuze); met time-out. Op het dashboard zie je wat er terugkwam. Bijvoorbeeld `zpool status -x` → `all pools are healthy`.
- **Veilig aanzetten:** standaard voeren agents geen commando's uit. Aanzetten onder *Instellingen → ⬆ Agents bijwerken* (als `nobody` of als root), en per server anders in de Agent Manager. Ruimer maken vraagt om je wachtwoord; wijzigingen staan in een **logboek**. Op de server zelf blokkeert `COMMANDS=0` (of `COMMANDS=nobody`) het altijd.
- **TrueNAS SCALE met één commando:** nieuw tabblad *🗄️ TrueNAS SCALE* in de Agent Manager. De installer zet de agent op je pool, maakt de cronjob via de TrueNAS-API aan (uitvoer verborgen) en stuurt een testrapport. Een handmatige installatie wordt overgenomen. **Bijwerken met de knop** werkt nu ook op TrueNAS.

### Opgelost
- Opnieuw installeren van de agent bewaart nu eigen regels in de instellingen (bv. `COMMANDS`, `LOG_DIRS`, `REMOTE_UPDATE`).

## 1.30.0 – 2026-10-21
### Nieuw
- **De lay-out (Blox/L1nes, Small/Large) geldt nu ook voor Instellingen en Meldingen.**
  - **Instellingen in L1nes:** elk onderdeel als rij over de volle breedte, in groepen (*Meldingen*, *Monitoring*, *Systeem*, *Toegang*), met achter de titel een korte samenvatting van hoe het staat. Klik om te openen; open rijen worden onthouden. Small = standaard dicht, Large = standaard open, plus **⊞ Alles openen**.
  - De knop **💾 Instellingen opslaan** blijft in L1nes onderin in beeld, met *● niet opgeslagen wijzigingen*.
  - **Meldingen in L1nes:** een tabel met één regel per melding (tijd, status, server, check, bericht, kanalen). Small kort het bericht in (klik voor alles), Large toont het helemaal.
  - In Blox blijft alles zoals het was.

## 1.29.0 – 2026-10-21
### Nieuw
- **RzMon bijwerken vanuit de webinterface** (*Instellingen → ⬆ RzMon bijwerken*):
  - RzMon kijkt één keer per dag op GitHub of er een nieuwe versie is (of direct met **🔍 Nu controleren**), en laat zien **wat er nieuw is**;
  - bovenin staat voor beheerders een label **⬆ 1.x.y** als er een update is;
  - **⬆ Nu bijwerken**: de hulpdienst op de server maakt eventueel eerst een back-up, haalt de nieuwe versie op en voert het installatiescript uit, net als het commando met `install-rocky.sh`. Je ziet de voortgang stap voor stap; daarna laadt de pagina de nieuwe versie;
  - schakelaar **Eerst een back-up maken** (standaard aan), ook voor automatisch bijwerken;
  - **Automatisch bijwerken**: elke dag op een tijdstip naar keuze (standaard 04:00), als er een nieuwe versie is.
- Werkt bij installaties met `install-rocky.sh` (Rocky/RHEL/AlmaLinux 10). **Eenmalig**: voer na deze update het installatiecommando nog één keer uit; dat zet de hulpdienst voor bijwerken klaar.
- Veilig: de webpagina zet alleen een verzoek klaar. De hulpdienst voert altijd dezelfde vaste stappen uit en weigert als de RzMon-map ontgrendeld is of bestanden niet van root zijn.

## 1.28.0 – 2026-10-21
### Nieuw
- **🌙 Stille uren** (*Instellingen → 🔔 Meldingen*): periodes waarin geen meldingen uitgaan, ook geen critical.
  - Eén of meer vensters met een tijd *van* en *tot* en de dagen, bijvoorbeeld door de week 23:00–07:00 en in het weekend 00:00–10:00. Over middernacht mag.
  - Na afloop komt er **één bericht** met alle problemen die dan nog open zijn, van alle servers samen (*"🌅 Na de stille uren: 2 problemen open"*). Wat 's nachts vanzelf herstelde, wordt niet gemeld.
  - **Per check**: algemeen, eigen vensters, of *nooit stil* (altijd melden). Zichtbaar als 🌙 of 🌙✕ op het dashboard.
  - In de gezondheidsbalk staat **🌙 Stil tot …** zolang de stille uren lopen; ook in MQTT en de REST API (`health.quiet_until`).

### Opgelost
- Gezondheidsbalk: "probleemen" is nu "problemen", en onbereikbare servers lezen beter (*onbereikbaar: WebServer01 (agent stil)*).

## 1.27.1 – 2026-10-20
### Opgelost
- **Agent op TrueNAS SCALE stuurde geen rapporten.** De agent gaf het rapport als lange tekst aan `curl` mee; op TrueNAS werd `curl` dan stil afgebroken. Het rapport gaat nu via een tijdelijk bestand, op alle systemen.
- Mislukt het versturen zonder antwoord, dan zegt de verbindingstest dat nu duidelijk, met de exitcode en de grootte van het rapport, in plaats van *"HTTP )"*.

### Nieuw
- Handleiding §8.9: de agent op **TrueNAS** installeren.

## 1.27.0 – 2026-10-20
### Nieuw
- **Gezondheidsbalk** bovenaan het dashboard, in plaats van de losse tellers:
  - de algehele status: **🟢 Alles in orde**, **🟠 Aandacht nodig** (alleen warnings, of problemen die bevestigd zijn of in onderhoud staan) of **🔴 Storing** (een onbevestigde critical of een onbereikbare server);
  - een **score van 0–100%**: een critical telt zwaarder dan een warning, een onbereikbare server het zwaarst;
  - **klikbare tellers** (● OK ● W ● C ● ? 🔧): klik en je ziet alleen die checks. Klik op de status zelf voor *Alleen problemen*;
  - een inforegel met servers bereikbaar, checks OK, open problemen en het **langst openstaande probleem**, de beschikbaarheid over 24 uur, en flappende checks en onderhoud. Klik op een servernaam en RzMon springt ernaartoe.
- **Home Assistant (MQTT):** nieuwe sensoren *Algehele status* en *Gezondheid* (%) op het RzMon-apparaat.
- **REST API:** `/v1.php/status` geeft nu ook `health` met de toestand, de score en de tellers.

## 1.26.0 – 2026-10-20
### Nieuw
- **Anti-flapping** (*Instellingen → 🔔 Meldingen*, standaard aan). Wisselt een check **4× binnen 30 minuten** van status, dan:
  - komt er één melding *"🔀 FLAPPEND: … staat te flappen"*;
  - daarna per status (warning, critical, onbekend, hersteld) **hooguit één melding**; verdere wisselingen en herinneringen blijven stil;
  - is de status **15 minuten** niet veranderd, dan volgt één melding *"STABIEL"* met de status van dat moment, en werkt alles weer normaal.
- De drie getallen zijn algemeen in te stellen en per check te overschrijven (eigen meldregels).
- Op het dashboard staat **🔀 flapt** bij een check die flapt.

## 1.25.0 – 2026-10-20
### Nieuw
- **Meer controle over meldingen** (*Instellingen → 🔔 Meldingen*). Per status (warning, critical, onbekend, hersteld) stel je in:
  - **wanneer:** nooit, direct, of pas na X minuten onafgebroken in die status. Hersteld: pas als het X minuten goed blijft; gaat het in die tijd weer mis, dan blijft het één storing;
  - **herhalen:** elke Y minuten;
  - **kanalen:** Pushover, e-mail en/of Home Assistant.
- **Schakelaar "Melden bij ONBEKEND".**
- **Per check te overschrijven:** in het checkformulier onder *🔔 Meldingen*. Checks met eigen regels hebben een 🔔 op het dashboard.
- **Bundelen per server:** gaan op één server binnen 120 seconden (instelbaar, 0 = uit) meerdere checks mis of herstellen ze, dan komt er één bericht met alles erin. Ook herinneringen worden gebundeld. Home Assistant krijgt wel een bericht per check.

### Gewijzigd
- "Alarm na N fouten", "Ook melden bij WARNING", "Herhaal melding" en "Melden bij herstel" zijn vervangen door de tabel. Je oude instellingen zijn omgezet, zodat er niets verandert.
- De webhook-keuze "alleen critical en herstel" is nu de kolom *Home Assistant* in de tabel.

## 1.24.0 – 2026-10-20
### Nieuw
- **Home Assistant-checks** via de add-on (**＋ Check → Home Assistant**):
  - **Laatste back-up:** dagen sinds de laatste geslaagde automatische back-up (standaard warning 2, critical 7). Ook WARNING als de laatste poging mislukt is. Het bericht noemt ook de volgende geplande back-up. Gebruikt de back-upsensoren van HA 2025.2+; er zijn geen extra rechten nodig.
  - **Integraties:** het aantal integraties dat niet geladen is (fout bij instellen, opnieuw proberen, uitladen mislukt), met de namen in het bericht.
  - **Systeemstatus:** de reparaties van de Supervisor. *Niet gezond* = CRITICAL; *niet ondersteund* of een melding (bv. weinig vrije ruimte) = WARNING.
- **Servicekiezer voor Home Assistant:** bij *＋ Check → Service* kies je Core, Supervisor, add-ons en Updates uit een lijst, met hun status.
- Werk de **add-on** bij via de add-on winkel.

## 1.23.0 – 2026-10-20
### Nieuw
- **Eén check per container.** De status (draait, healthcheck, herstarts) wordt altijd bewaakt; vink daarnaast CPU, RAM en/of disk aan, elk met eigen drempels.
  - Op het dashboard staat per container **één rij**, bijvoorbeeld *adguardhome draait (gezond) · CPU 2% · RAM 1,6 GB (43,8%) · disk 25,6 kB*.
  - Gaat iets over een drempel, dan staat dat vooraan, bijvoorbeeld *⚠ RAM 87% (warning vanaf 85%)*.
  - Eén melding per container, met de slechtste status van de onderdelen.
- **Containers-venster (📦):** per container één knop: **＋ Bewaken**, of **✓ status, CPU, RAM ✎** om aan te passen. "＋ Alle containers bewaken" voegt voor elke container de status toe.
- **Grafiek (📈):** bij een container staat per bewaakte meting een eigen grafiek onder elkaar, elk met zijn drempels.

### Gewijzigd
- Bestaande losse container-checks (status, CPU, RAM en disk apart) worden bij de update **automatisch per container samengevoegd**. De drempels, de geschiedenis van alle metingen, onderhoud en meldingen gaan mee. Een eigen naam blijft behouden.

## 1.22.0 – 2026-10-20
### Nieuw
- **Wachtwoord vergeten** op het loginscherm.
  - Vul je gebruikersnaam of e-mailadres in. Je krijgt een mail met een link die **30 minuten** geldig is en **één keer** werkt.
  - Heeft het account tweestapsverificatie, dan is bij het herstellen ook de code uit de app nodig.
  - Daarna worden alle onthouden apparaten en open sessies van dat account uitgelogd, en volgt een bevestigingsmail.
  - De melding is altijd hetzelfde, zodat niemand kan uitzoeken welke accounts er bestaan.
  - Hooguit 3 links per account en 10 aanvragen per IP-adres per uur. In de database staat alleen een hash van de link.
- **E-mailadres per gebruiker** (*Instellingen → Gebruikers*: ✉, of bij het aanmaken). Iedereen kan zijn eigen adres instellen.
- **Logboek** van herstelaanvragen voor beheerders (*Gebruikers → Logboek bekijken*). Bij *Gebruikers* staat ook of "wachtwoord vergeten" werkt (SMTP en Basis-URL).
- Nieuw commando: `install.php --reset-password <gebruiker>`.

### Gewijzigd
- Wijzig je je wachtwoord, of zet een beheerder een nieuw wachtwoord, dan worden de **andere open sessies** van dat account uitgelogd.

## 1.21.2 – 2026-10-20
### Gewijzigd
- De knop **Agent installeren** heet nu **Agent Manager**: daar installeer, test en werk je de agent bij. Ook de teksten in de agent en de handleiding zijn aangepast.

## 1.21.1 – 2026-10-20
### Opgelost
- **Podman 5:** bij de meeste containers stonden CPU en RAM op "–"; alleen de eerste container had cijfers.
  - Oorzaak: podman 5 heeft de velden `NetInput` en `NetOutput` weggehaald, en podman stopte daarna met de rest.
  - De agent gebruikt nu `NetIO`, dat in podman 4 én 5 bestaat.
  - Werk de agents bij met **⬆ Bijwerken**.

## 1.21.0 – 2026-10-20
### Nieuw
- **L1nes: ook de checks als rijen.** Klap je een server uit, dan staan zijn checks als rijen eronder, net als de servers. Ze volgen de keuze Small/Large:
  - **Small:** één regel per check met naam, type, waarde (balk met warning- en critical-streepjes voor percentages), bericht en tijd.
  - **Large:** kolomkoppen en de minigrafiek van 24 uur per check.
- De checks staan op volgorde van **problemen bovenaan**: kritiek, waarschuwing, onbekend, OK, onderhoud, uit.
- De knoppen per check verschijnen pas als je met de muis over de rij gaat. Op een telefoon of tablet staan ze er altijd.
- Blox is niet veranderd.

## 1.20.4 – 2026-10-20
### Opgelost
- Agent-servers toonden alle checks van de agent als ONBEKEND ("Agent meldt geen CPU-gegevens", "geen mount /"), terwijl de agent wel rapporteerde.
  - Oorzaak: de servicelijst uit 1.20.0 nam ook systemd-namen met een backslash mee, zoals `systemd-fsck@dev-disk-by\x2duuid-…`. Die maakten het rapport onleesbaar.
  - De agent slaat zulke namen nu over.
  - RzMon herstelt rapporten van agents 1.20.0–1.20.3 zelf. Bijwerken kan dus gewoon met de knop.
- Een onleesbaar rapport wist niet langer alle gegevens van een server. RzMon weigert het en zet de reden in het logboek van *Agent installeren*.

## 1.20.3 – 2026-10-20
### Opgelost
- Podman: een gebruiker zonder containers gaf toch een fout, bijvoorbeeld "rehman: podman reageert niet". Dat gebeurde als die gebruiker podman ooit had gestart. De agent kijkt nu alleen naar gebruikers die echt containers hebben.

## 1.20.2 – 2026-10-20
### Opgelost
- Containers-venster: de knoppen onder *Bewaken* vielen rechts buiten beeld. Ze staan nu netjes 2×2 in de cel.
- Podman-fout van een gebruiker (rootless) toont nu de echte oorzaak in plaats van alleen "podman reageert niet".
  - Is podman ná de agent geïnstalleerd, dan is de home-map alleen-lezen voor de agent. De melding zegt dan: los op met `sudo rzmon-agent-setup --update`.
  - Duurt het te lang, dan staat er "geen antwoord binnen 60 s".

## 1.20.1 – 2026-10-20
### Opgelost
- Bijwerken met `install-rocky.sh` stopte bij stap 5 met "Your local changes … would be overwritten by merge". Het script zet zelf de bestandsrechten, en git zag dat als een wijziging. Git negeert bestandsrechten nu in de RzMon-map.

## 1.20.0 – 2026-10-20
### Nieuw
- **Services kies je in RzMon.** Bij *＋ Check → Service* op een agent-server staat een lijst van de services op die server (die aan staan bij het opstarten, of draaien), met hun status. Typ om te zoeken en klik om te kiezen.
- De agent **bewaakt vanzelf** elke service waarvoor een check bestaat, inclusief de diepere controle. Een nieuwe check is binnen ongeveer 2 minuten actief: RzMon geeft bij elk rapport een kenmerk van de instellingen mee, en bij een wijziging haalt de agent ze meteen opnieuw op.
- Het installatiescript vraagt niet meer naar services.
- De agent vraagt alleen de status van services op. RzMon kan op de server niets starten of stoppen.

### Gewijzigd
- `SERVICES` in `/etc/default/rzmon-agent` en `--services` zijn **verouderd**. Een bestaande lijst blijft werken: die services worden óók gemeld.
- De melding "Agent meldt service X niet" legt nu uit wat je moet doen: de agent bijwerken, of even wachten.

### Let op
- Werk je agents bij met **⬆ Bijwerken** (of één keer `sudo rzmon-agent-setup --update` voor agents van vóór 1.19.0). Pas daarna verschijnt de lijst met services.

## 1.19.0 – 2026-10-20
### Nieuw
- **Agents bijwerken vanuit RzMon.** De eerste installatie gaat nog steeds met het commando op de server; daarna kan het zo:
  - per server met **⬆ Bijwerken** in het venster *Agent installeren*;
  - allemaal tegelijk onder *Instellingen → ⬆ Agents bijwerken*;
  - of **automatisch**, met een schakelaar op dezelfde kaart (standaard uit, hooguit één poging per 6 uur).
- Hoe het werkt: de agent krijgt de opdracht bij zijn volgende rapport en haalt de nieuwe versie op bij je eigen RzMon. Hij controleert eerst:
  - het SHA-256-controlegetal;
  - of het een geldig script is;
  - of het de juiste versie is.
  Pas dan installeert hij. Zijn instellingen blijven staan. Onder systemd loopt de update als aparte taak (`systemd-run`).
- RzMon toont per server de uitkomst: "bijgewerkt van … naar …", of waarom het niet lukte. Bijvoorbeeld een oude agent, `REMOTE_UPDATE=0`, of een Home Assistant-add-on (die werk je bij via de add-on winkel).
- `REMOTE_UPDATE=0` in `/etc/default/rzmon-agent` sluit een server uit; die werk je dan alleen met de hand bij.

### Let op
- Agents van vóór 1.19.0 kennen de knop nog niet: werk ze **één keer** bij met `sudo rzmon-agent-setup --update`.

## 1.18.0 – 2026-10-20
### Nieuw
- **Back-up en herstel** onder *Instellingen → 💾 Back-up* (alleen beheerders).
  - Automatisch elke dag, week of maand, op een tijd die je kiest (standaard 03:15). Je stelt in hoeveel automatische back-ups bewaard blijven (standaard 7).
  - Eén zip met de database, `config.php` en `info.txt`. Met een zip-wachtwoord worden database en config versleuteld met **AES-256**.
  - Schakelaar *Meethistorie meenemen*: uit maakt de zip veel kleiner.
  - **Nu back-up maken**, **downloaden** (na bevestigen met je wachtwoord, daarna 10 minuten vrij), **uploaden** (in stukjes, tot 2 GB), **terugzetten** en verwijderen.
  - Terugzetten maakt eerst een veiligheidsback-up en is alles of niets: mislukt het halverwege, dan wordt de oude toestand teruggezet. Gewijzigde of afgebroken back-ups worden geweigerd.
  - Een mislukte automatische back-up geeft een melding via Pushover, e-mail en Home Assistant. RzMon probeert het elk uur opnieuw en meldt het als het weer lukt.
- In de terminal: `install.php --backup`, `--list-backups` en `--restore <zip>`. Met `--with-config` (of op een nieuwe server zonder `config.php`) worden ook `config.php`, de database en de databasegebruiker teruggezet.
- `install-helper.sh` maakt de back-upmap `/var/lib/rzmon/backups` aan, ook zonder systemd. `install-rocky.sh` installeert nu ook `php-zip`.

### Opgelost
- De instellingenpagina bleef leeg als je RzMon direct op `#settings` opende (bijvoorbeeld na herladen).

## 1.17.0 – 2026-10-20
### Nieuw
- **Databasewachtwoord vernieuwen:** knop onder *Instellingen → Database* (alleen beheerders).
  - RzMon maakt een nieuw wachtwoord van 32 tekens, zet het in MariaDB én in `config.php`, en test meteen of alles nog werkt. Lukt dat niet, dan wordt alles teruggezet.
  - Het nieuwe wachtwoord wordt **één keer** getoond, met een kopieerknop. `/root/rzmon-install.txt` wordt ook bijgewerkt.
  - Bevestigen met je eigen wachtwoord. Ben je op het LAN automatisch beheerder, dan typ je `VERNIEUWEN`.
- **Hulpdienst** (`install/install-helper.sh`): omdat de RzMon-map vergrendeld is, doet een kleine systemd-dienst het wisselen als root. Hij doet niets anders. `install-rocky.sh` installeert hem automatisch.
  - Is de hulpdienst er (nog) niet, dan toont de knop een venster met de commando's om te kopiëren: de hulpdienst installeren, of het wachtwoord meteen in de terminal vernieuwen.
- Nieuw commando: `sudo php install/install.php --rotate-db-password`.

### Opgelost
- Een gewijzigde `config.php` wordt nu meteen gelezen, ook als PHP's opcache bestanden niet opnieuw controleert.

## 1.16.0 – 2026-10-20
### Nieuw
- **Logbestanden doorzoeken via de agent:** nieuw checktype *Logbestand (zoeken)*. Je stelt in RzMon in welke bron en waarnaar gezocht wordt.
  - Bronnen: een logbestand, het systemlog (`journal`), het log van één service (`journal:sshd`) of kernelmeldingen (`kernel`).
  - RzMon telt de treffers in de laatste periode (standaard **15 minuten**, in te stellen onder *Instellingen → Alarmgedrag*), met drempels voor warning en critical.
  - Het bericht toont de **IP-adressen** die het vaakst voorkomen en de laatste regel. In de grafiek (📈) staan de **laatste 5 gevonden regels**.
- **Voorinstellingen:**
  - beveiliging: mislukte SSH-logins, mislukte sudo/su, firewall-blokkades, Fail2ban-bans, mislukte mail-logins;
  - hardware en systeem: diskfouten, hardwarefouten (CPU/geheugen/PCIe/temperatuur), SMART, geheugen vol (OOM), gecrashte programma's, mislukte services;
  - webserver en database: webserver 5xx, 404-scans en foutlog, databasefouten;
  - of zelf instellen.
- De agent leest alleen de **nieuwe regels**, onthoudt waar hij gebleven was, kan omgaan met logrotatie en telt half geschreven regels pas als ze af zijn.
- **Veilig:** de agent leest alleen logbestanden binnen `LOG_DIRS` (standaard `/var/log`), ook niet via een link naar een bestand daarbuiten. Hij stuurt alleen gevonden regels (maximaal 5, ingekort), nooit hele bestanden.

## 1.15.0 – 2026-10-20
### Nieuw
- **Onthoud mij op dit apparaat:** met de schakelaar op het inlogscherm blijf je op dat apparaat ingelogd, ook na het sluiten van de browser, zonder wachtwoord en zonder 2FA.
  - Het apparaat wordt vergeten na **30 dagen** niet gebruiken; elk gebruik telt opnieuw.
  - De sleutel is gekoppeld aan de browser op dat apparaat. In de database staat alleen een hash.
  - De sleutel wordt bij elk gebruik vervangen; een oude, mogelijk gestolen sleutel maakt het apparaat ongeldig.
- **Onthouden apparaten** (📱 bij elke gebruiker): je ziet per apparaat de naam (bv. "Safari op iPhone"), wanneer het laatst gebruikt is en vanaf welk IP. Je kunt per apparaat of alles in één keer **vergeten**, en een vergeten apparaat wordt ook direct uitgelogd. Beheerders kunnen dit voor iedereen.
- Onthouden apparaten worden ook vergeten bij uitloggen, bij een wachtwoordwijziging (behalve het apparaat waarop je het wijzigt) en als een beheerder je wachtwoord reset.
- Op het lokale netwerk gaat een onthouden apparaat vóór "alleen lezen": je komt binnen met je eigen account.
### Opgelost
- Een toelichting naast een schakelaar werd soms als tweede schakelaar getoond (bv. bij *Certificaat controleren*).

## 1.14.0 – 2026-10-20
### Nieuw
- **Drie rollen per account** (*Instellingen → Gebruikers*):
  - 🔑 **Beheerder**: alles;
  - 👤 **Gebruiker**: storingen afhandelen (bevestigen, nu checken, onderhoud, poortscan), maar niets inrichten;
  - 👁 **Alleen lezen**: kijken.
  De rol kies je bij het aanmaken, en wijzigen kan met de keuzelijst bij elke gebruiker. Knoppen die niet mogen, verdwijnen, en de server controleert de rechten ook zelf (API, Setup). Agent-tokens zien alleen beheerders.
- **Inloggen op het lokale netwerk:** zonder wachtwoord kom je binnen als **alleen lezen**. Met **Inloggen** rechtsboven krijg je de rechten van je eigen account. Onder *Toegang* zet een beheerder desgewenst **"Op het lokale netwerk als beheerder inloggen"** aan. Van buitenaf is altijd een gebruikersnaam en wachtwoord nodig.
- Beveiligingen: er blijft altijd minimaal één beheerder, en je kunt je eigen rol niet wijzigen.
### Let op
- Bestaande accounts worden **beheerder**. Stond *Geen login nodig op het lokale netwerk* aan, dan kom je daar na de update binnen als **alleen lezen**, tot je onder *Toegang* "als beheerder inloggen" aanzet of rechtsboven inlogt.

## 1.13.0 – 2026-10-20
### Nieuw
- **Automatisch onderhoud na herhaalde meldingen:** blijft een check fout en zijn er 3 meldingen verstuurd, dan gaat **die check** automatisch in onderhoud. Je krijgt daar één melding over (🔧 ONDERHOUD), daarna is het stil.
  - De andere checks van de server blijven gewoon melden.
  - Het onderhoud stopt vanzelf zodra de check weer OK is, met een herstelmelding ("Automatisch onderhoud beëindigd"). Handmatig beëindigen kan ook (🔧).
  - Aan/uit en het aantal meldingen stel je in onder *Instellingen → Alarmgedrag*; standaard aan, na 3.
  - Alleen meldingen die echt zijn aangekomen tellen mee.
- Dashboard: "🔧 auto, tot opgelost" bij zo'n check. REST API: `maintenance_auto`. Webhook: event `maintenance`.

## 1.12.0 – 2026-10-20
### Nieuw
- **Eigen poorten en sockets per service:** bij een service-check (diepere controle) kun je zelf de poort(en) of socket(s) van de service opgeven, bijvoorbeeld `8080`, `127.0.0.1:9000` of `/run/php-fpm/www.sock`. Handig als de agent ze zelf niet vindt (container, socket, andere procesnaam).
  - Jouw poorten worden altijd getest, naast wat de agent zelf vindt, en de test van de dienst (HTTP, SSH, Redis…) gebruikt jouw poort.
  - Bij een socket kijkt de agent of hij bestaat en verbindingen aanneemt.
  - Werkt niet → CRITICAL.
- `rzmon-agent-setup --test` laat ook de sockets zien.

## 1.11.0 – 2026-10-20
### Nieuw
- **Diepere controle van services via de agent:** een service-check kijkt nu niet alleen of de service "active" is, maar ook of hij echt werkt:
  - draait het hoofdproces echt (niet alleen "active");
  - **luistert hij op zijn poorten** en nemen die verbindingen aan (getest op de server zelf);
  - **antwoordt hij**: een test die bij de dienst past, voor web (nginx, httpd, apache, caddy…: HTTP-antwoord), MariaDB/MySQL (ping), PostgreSQL (`pg_isready`), Redis (`PING`), SSH (begroeting), Postfix/Exim (SMTP 220), Dovecot (IMAP), DNS (named, unbound, Pi-hole, dnsmasq…: DNS-vraag) en chrony/timesyncd (tijd gesynchroniseerd);
  - **herstarts**: vanaf 3 automatische herstarts per uur een WARNING (crash-lus);
  - **fouten in het log** van het laatste kwartier: WARNING, met de laatste foutregel.
  Je bestaande service-checks doen dit vanzelf (nadat de agent is bijgewerkt). Per check kun je het uitzetten met *Diepere controle*.
- **Extra test per service-check:** "deze URL moet antwoorden (en deze tekst bevatten)" of "deze poort moet antwoorden". Je stelt die in bij de check in RzMon; de agent voert hem uit op de server zelf, dus `localhost` werkt ook.
- **Eigen test-scripts** op de server: `/etc/rzmon-agent/tests/<service>`, met exitcode 0 = OK, 1 = WARNING, 2 = CRITICAL (zoals Nagios-plugins). Alleen scripts van root die niet door anderen te wijzigen zijn, worden uitgevoerd. RzMon zelf kan nooit commando's op je servers laten uitvoeren.
- `rzmon-agent-setup --test` toont per service de poorten en het resultaat van de test.

## 1.10.0 – 2026-10-20
### Nieuw
- **Twee lay-outs voor het dashboard**, te kiezen onder *Instellingen → Weergave*:
  - **Blox**: de bekende tegels per server (standaard);
  - **L1nes**: elke server als balk over de volle breedte, onder elkaar als een tabel. Kies **Small** (één compacte regel: naam, adres, status en tellers) of **Large** (kolommen met status en probleem-checks, CPU, RAM, disk, bereikbaarheid en laatste check).
- Klikken, uitklappen, zoeken, *Alleen problemen* en *Alles openen* werken in beide lay-outs hetzelfde.
- De keuze geldt per apparaat en blijft bewaard, dus je kunt op je telefoon iets anders kiezen dan op je pc. Op een smal scherm vallen kolommen weg, zodat je niet opzij hoeft te scrollen.

## 1.9.0 – 2026-10-20
### Nieuw
- **Podman-bewaking via de agent:** staat podman op een server, dan meldt de agent vanzelf de algehele status, en per container:
  - status, health en herstarts;
  - CPU en geheugen (ook de limiet);
  - netwerk, disk-I/O en aantal processen;
  - diskgebruik (schrijflaag + volumes).
  Pods en de opslag van images en volumes worden ook gemeld. Containers van root en, automatisch, rootless containers van gewone gebruikers (`gebruiker/naam`). Zonder podman verandert er niets. Uitzetten kan met `PODMAN=0`.
- **Nieuwe checktypes:**
  - *Podman (algemeen)*: WARNING bij gestopte containers met een foutcode, ongezonde of gepauzeerde containers, en pods die niet in orde zijn.
  - *Container (Podman)*: meet de **status** (CRITICAL bij gestopt of ongezond; WARNING bij gepauzeerd of na een automatische herstart in het afgelopen kwartier), **CPU**, **RAM** of **disk**, elk met eigen drempels.
- **📦 Containers** bij een server: een overzicht van alle containers met status, CPU, RAM en disk. Met één klik voeg je per container een check toe (Status, CPU, RAM of Disk), of status-checks voor alle containers tegelijk.
- MQTT, webhook en REST API gebruiken de juiste eenheid per container-meting (%, MB).
### Gewijzigd
- Op servers met podman zet `rzmon-agent-setup` in de systemd-service `NoNewPrivileges` en `ProtectHome` uit. Dat is nodig om rootless containers van gebruikers uit te lezen. Wordt toegepast bij `--update`.

## 1.8.0 – 2026-10-20
### Nieuw
- **Certificaten via de agent:** de agent leest vervaldatums uit en stuurt ze naar RzMon. Dat kan op twee manieren:
  - van **certificaatbestanden**, zoals standaard alle Let's Encrypt-certificaten in `/etc/letsencrypt/live/*/cert.pem`;
  - van **host:poort**, ook voor diensten die alleen lokaal luisteren en voor servers op internet, gezien vanaf die server.
  Instellen gaat met `CERTS` in `/etc/default/rzmon-agent`, of met `sudo rzmon-agent-setup --certs "…"`. Bij het installeren stelt het script zelf voor wat het vindt. Certificaten worden elk uur opnieuw uitgelezen.
- **Kiezen in RzMon:** bij een check *SSL-certificaat* op een agent-server kies je uit de certificaten die de agent meldt. Zo'n check krijgt dezelfde dagen-drempels en meldingen, met "via agent" in het bericht.
- **Home Assistant-add-on:** nieuwe optie `certs`, standaard `/ssl/fullchain.pem` (van de Let's Encrypt- of DuckDNS-add-on). Adressen zoals `mijndomein.duckdns.org:443` mogen ook.
- **Poortscan:** bij poorten waarop meestal TLS draait (443, 8443, 8006, 993…) staat **＋ Cert**, dat met één klik een certificaatcheck toevoegt. Bij adressen in je eigen netwerk staat de certificaatcontrole dan uit, i.v.m. self-signed certificaten.
- `rzmon-agent-setup --test` laat per certificaat zien hoeveel dagen het nog geldig is, of wat er mis is.

## 1.7.0 – 2026-10-20
### Nieuw
- **Gebruikers en tweestapsverificatie (2FA):** onder *Instellingen → Gebruikers* maak je accounts aan, met of zonder 2FA. Je kunt 2FA instellen met een QR-code voor elke authenticator-app, 2FA resetten, wachtwoorden opnieuw instellen en gebruikers verwijderen. Bij inloggen met 2FA volgt na het wachtwoord een 6-cijferige code. Een code werkt maar één keer, en na 5 foute codes begin je opnieuw. Telefoon kwijt? `php install/install.php --reset-2fa <naam>` zet 2FA uit.
- **E-mailmeldingen:** SMTP met STARTTLS, SSL/TLS of zonder versleuteling, en met inloggen. Je kiest *altijd* (naast Pushover) of *alleen als Pushover uit staat of mislukt*. De mail bevat ook de bevestig-link. Er is een testknop, en in het meldingenlog staat 📧.
- **MQTT discovery voor Home Assistant:** elke server verschijnt in Home Assistant als apparaat. Je krijgt sensoren voor de status en de meetwaarde van elke check, een probleem-sensor per server, en een overzicht van RzMon zelf. Server, poort, TLS, gebruikersnaam en wachtwoord stel je in onder Instellingen. Verwijderde checks verdwijnen ook uit HA. Stopt RzMon, dan worden de sensoren na 10 minuten *niet beschikbaar*.
- **Checktype SSL-certificaat:** laat zien hoeveel dagen een certificaat nog geldig is, met eigen drempels (standaard warning onder 21 dagen, critical onder 7). Werkt op elke TLS-poort. Per check kun je kiezen of het certificaat gecontroleerd wordt; uitzetten is handig bij self-signed certificaten, zoals van Proxmox of een NAS. Die keuze geldt nu ook voor HTTP(S)-checks.
- **Beschikbaarheid per server** over 24 uur, 7 dagen en 30 dagen, op de tegel en in de REST API (`uptime`).
- **Minigrafieken** van de laatste 24 uur bij elke check. Klik erop voor de grote grafiek, die nu ook minimum, gemiddelde en maximum toont.
- **Diskvoorspelling:** RzMon berekent hoe snel een disk volloopt ("vol over ~12 dagen") en geeft een WARNING als dat binnen 7 dagen is. Dat aantal dagen stel je in.
### Opgelost
- De agent-log wordt nu elk uur opgeruimd, en niet alleen als er een agent geweigerd wordt.
- Opruimen van oude meetgegevens gebeurt nu ook als de cron-run van precies :00 is overgeslagen.

## 1.6.0 – 2026-10-19
### Nieuw
- **Versienummers:** `VERSION` en deze changelog. De versie staat in de menubalk, op de login- en setup-pagina, in de REST API (`/v1.php/status`, `api.php?action=ping`) en in de agent.
- **Agentversie per server:** RzMon laat zien welke agentversie elke server draait, en markeert verouderde agents met ⬆, met het commando om bij te werken.
- **Database bijwerken gaat automatisch:** na een update werkt RzMon de tabellen zelf bij, bij het openen van het dashboard of bij de eerstvolgende cron-run. *Setup → Tabellen bijwerken* is niet meer nodig.
- `rzmon-agent.sh --version` en `rzmon-agent-setup --version`.
- `install-rocky.sh` meldt bij een update van welke naar welke versie er is bijgewerkt.
- `tools/bump-version.sh` en `tools/check-version.sh`, plus een GitHub-controle die alle versienummers gelijk houdt.

## 1.5.0 – 2026-10-19
### Nieuw
- **Verbindingstest voor de agent:** `sudo rzmon-agent-setup --test` controleert stap voor stap de planning, het adres, DNS, het netwerk, of daar RzMon draait, het token en een proefrapport.
- **Live agentstatus** in *Agent installeren*: laatste rapport en IP, en geweigerde pogingen met reden.
### Opgelost
- Met de hand gestart las de agent zijn instellingen niet in.
- Het installatiescript sloeg cron over als `/etc/cron.d` al bestond zonder cron-dienst.

## 1.4.0 – 2026-10-19
### Nieuw
- **Agent installeren met één commando** (`agent/install-agent.sh`). RzMon biedt het script zelf aan. Het gebruikt een systemd-timer of cron, stelt services voor en heeft `--update` en `--uninstall`.
- **Dashboard met server-tegels:** algehele status per server; klik klapt uit naar de checks.

## 1.3.0 – 2026-10-19
### Nieuw
- **Storingen bevestigen:** in het dashboard, via een link in Pushover, of in de Pushover-app (Emergency). Daarna komen er geen meldingen meer tot herstel.

## 1.2.1 – 2026-10-19
### Opgelost
- `install-rocky.sh --repo ~/rzmon`: installeren vanaf een lokale clone, bijvoorbeeld van een privé-repository.

## 1.2.0 – 2026-10-19
### Nieuw
- **Onderhoudsmodus:** voor alles, per server of per check.
- **Afhankelijkheden:** één melding als een router of switch onbereikbaar is, in plaats van één per server erachter.
- **Home Assistant-webhook** als extra meldkanaal.

## 1.1.0 – 2026-10-19
### Nieuw
- **Rocky Linux 10:** installatiehandleiding en `install/install-rocky.sh`.
### Opgelost
- REST API achter Apache met PHP-FPM gaf altijd 401 (`CGIPassAuth`).
- REST API achter Nginx gaf bij `/v1.php/checks/3` de status terug.
- Na de database-setup zonder beheerder kwam je op een loginscherm zonder uitweg.
- Cron kon blijven crashen door een lockbestand van root.

## 1.0.0 – 2026-10-19
Eerste versie:
- **Checks:** ping, TCP, HTTP(S) met SSL-controle, diskruimte, services, CPU en RAM.
- **Meldingen** via Pushover.
- **Interface:** dashboard, grafieken, meldingenlog, setup-pagina en een REST API met API-sleutels.
- **Toegang en extra's:** login zonder wachtwoord op je LAN, poortscan.
- **Agents:** Linux-agent en Home Assistant-add-on.
