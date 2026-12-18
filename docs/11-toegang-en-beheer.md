# Toegang en beheer

Dit hoofdstuk gaat over wie er in RzSense mag, en hoe je RzSense zelf veilig en in de lucht houdt. Je leest hoe inloggen
werkt (ook zonder wachtwoord op je eigen netwerk), hoe je apparaten, gebruikers, rollen en 2FA beheert, hoe RzSense van
buiten onzichtbaar wordt en hoe je het alleen via https beheert. Daarna: de beveiligde verbinding met de agents,
blokkades, back-up en herstel, een Standby-RzSense, de REST API, de statuspagina en een beveiligingschecklist.

## Inloggen zonder wachtwoord op je LAN

Thuis wil je niet steeds een wachtwoord typen. RzSense kan je op je eigen netwerk zonder wachtwoord binnenlaten. Van
buiten blijft de login altijd nodig.

**Zo zet je het aan** (*Instellingen → Toegang tot RzSense → Inloggen*):

1. Kijk bovenaan bij **Jouw IP-adres** of je huidige IP-adres binnen je lokale netwerken valt.
2. Pas de lijst **Lokale netwerken** aan. Standaard staan alle privé-ranges erin. Strakker is alleen je eigen subnet:
   ```
   192.168.1.0/24
   ```
3. Zet **Geen login nodig op het lokale netwerk** aan. Dat wordt meteen opgeslagen.

**Welke rechten heb je dan?**

- Standaard kom je op je LAN binnen als **Alleen lezen**: je ziet alles, maar kunt niets veranderen. Rechtsboven staat
  **Lokaal netwerk**.
- Met **Inloggen** rechtsboven log je in met je eigen account en krijg je de rechten van dat account. *Verder zonder
  inloggen* brengt je terug naar alleen lezen.
- Zet een beheerder **Op het lokale netwerk als beheerder inloggen** aan, dan ben je op je LAN zonder wachtwoord meteen
  beheerder.
- Heb je op dit apparaat *Onthoud mij* aan, dan kom je binnen met je eigen account.

**Goed om te weten**

- Van buiten krijg je gewoon het inlogscherm, met 2FA als die aan staat.
- Ga je met een open sessie van wifi naar 4G, dan word je bij het volgende verzoek uitgelogd.
- De REST API vraagt altijd een API-sleutel, ook op je LAN.
- Test na het aanzetten via 4G op je telefoon dat je een inlogscherm krijgt.

## Onthoud mij en uitloggen

### Onthoud mij op dit apparaat

Zet bij het inloggen **Onthoud mij op dit apparaat** aan. Dan blijf je op dat apparaat ingelogd, ook na het sluiten van
de browser of een herstart, zonder wachtwoord of 2FA-code.

- Gebruik je het apparaat **30 dagen** niet, dan wordt het vergeten. Elk gebruik begint de 30 dagen opnieuw.
- Het apparaat krijgt een geheime sleutel in een beveiligde cookie. Wis je de cookies of gebruik je een privévenster, dan
  log je opnieuw in.
- RzSense bewaart alleen een hash van die sleutel en vervangt hem hooguit één keer per dag. Duikt er daarna nog een oude
  sleutel op (bijvoorbeeld een gekopieerde cookie), dan wordt het apparaat vergeten en krijg je een melding.
- Van buiten je netwerk werkt *Onthoud mij* alleen als het apparaat **met 2FA** is onthouden. Tip: zet het op je
  telefoon aan, met 2FA.
- Je houdt de rechten van je account. Wijzigt een beheerder je rol, dan geldt die meteen.
- Een apparaat wordt vanzelf vergeten als je erop uitlogt, als je je wachtwoord wijzigt (alle andere apparaten) en als
  een beheerder je wachtwoord reset.
- Kom je toch op het inlogscherm, dan staat erboven waarom (bijvoorbeeld: buiten je netwerk zonder 2FA, te lang niet
  gebruikt, of vergeten).

### Uitloggen na een tijd zonder activiteit

*Instellingen → Toegang tot RzSense → Inloggen → Uitloggen*: kies **30 minuten, 2 uur** (standaard), **8 uur** of **1
dag**.

- Zolang RzSense open en zichtbaar is, blijf je ingelogd.
- Ligt je telefoon in je zak of staat het tabblad op de achtergrond, dan telt de tijd.
- Met *Onthoud mij* log je daarna vanzelf weer in.

### Ingelogde apparaten

RzSense houdt elke ingelogde sessie bij. Per sessie zie je het apparaat (bijvoorbeeld *Safari op iPhone*), het IP-adres
(binnen of buiten je netwerk), hoe er is ingelogd (wachtwoord, wachtwoord + 2FA, onthouden apparaat of LAN zonder
wachtwoord), sinds wanneer en wanneer het laatst actief was. Onthouden apparaten zonder open sessie staan er ook bij,
als *onthouden, nu niet actief*.

- **Je eigen sessies:** *Mijn account → Ingelogde apparaten*. Per apparaat **Uitloggen** (of **Vergeten**), of **Alle
  andere apparaten uitloggen**. Je huidige sessie sluit je met *Uitloggen* in het accountmenu.
- **Alle sessies** (beheerders): *Instellingen → Toegang tot RzSense → Gebruikers → Ingelogde apparaten*. Filter per
  gebruiker, log één sessie of alles van een gebruiker uit, of gebruik de noodknop **Iedereen uitloggen behalve mij**
  (met je wachtwoord).

Uitloggen werkt meteen: bij de volgende klik, of uiterlijk binnen 20 seconden. Een onthouden apparaat wordt daarbij ook
vergeten, anders zou het meteen weer inloggen. Een LAN-sessie logt opnieuw in zolang *Geen login nodig op het lokale
netwerk* aan staat. Handig bij een verloren telefoon. Uitloggen van andermans sessies komt in het logboek.

## Gebruikers, rollen en 2FA

Onder *Instellingen → Toegang tot RzSense → Gebruikers* beheer je wie er mag inloggen, en met welke rol.

| Mag… | Beheerder | Gebruiker | Alleen lezen |
|---|:-:|:-:|:-:|
| Dashboard, checks, grafieken, meldingen en containers bekijken | ja | ja | ja |
| Eigen wachtwoord en eigen 2FA | ja | ja | ja |
| Storing bevestigen, nu checken, onderhoud, poortscan | ja | ja | nee |
| Rapport naar je eigen e-mailadres sturen | ja | ja | nee |
| Beheerportal bekijken: Status en functies, Advies, Rapporten, Logboek | ja | alleen bekijken | nee |
| Ontvangers per rapport instellen | ja | nee | nee |
| Servers en checks inrichten, agents, instellingen, gebruikers, API-sleutels | ja | nee | nee |

- Je kiest de rol bij het aanmaken; wijzigen gaat met de keuzelijst bij de gebruiker.
- Je eigen rol kun je niet wijzigen, en er blijft altijd minstens één beheerder.
- Knoppen die niet mogen, verdwijnen. De server controleert de rechten ook zelf, dus ook via de API kan niemand meer
  dan zijn rol toestaat.

### Gebruikers en 2FA beheren

- **Gebruiker toevoegen:** vul een naam en wachtwoord in. Zet *Direct tweestapsverificatie instellen* aan als je meteen
  2FA wilt.
- **2FA instellen:** klik bij de gebruiker op **2FA instellen** en scan de QR-code met een authenticator-app (Google of
  Microsoft Authenticator, Authy, Bitwarden, 1Password …). Lukt scannen niet, typ dan de sleutel eronder over. 2FA staat
  pas aan als je een juiste code invult, dus je sluit jezelf niet per ongeluk buiten.
- **Inloggen met 2FA:** na het wachtwoord vraagt RzSense de 6-cijferige code. Een code werkt één keer. Na 5 foute codes
  of 5 minuten begin je opnieuw met je wachtwoord.
- **2FA resetten** (nieuwe of verloren telefoon): de gebruiker logt dan weer in met alleen het wachtwoord, tot 2FA
  opnieuw is ingesteld.
- **🔑** stelt een nieuw wachtwoord in, **🗑** verwijdert een gebruiker. Jezelf en de laatste gebruiker kun je niet
  verwijderen.

Wachtwoorden worden opgeslagen met Argon2id (of bcrypt als PHP geen Argon2id heeft).

### Bevestigen bij acties

Bij ingrijpende acties (herstellen, installeren, isoleren, blokkeren, bijwerken, terugzetten, verwijderen) vraagt
RzSense om je wachtwoord. Op *Instellingen → Toegang tot RzSense → Gebruikers → Bevestigen bij acties* zet je per rol
aan dat een bevestigingsknop genoeg is: die houd je **even ingedrukt** (muis, vinger, of spatie/Enter). Laat je eerder
los, dan gebeurt er niets.

- Standaard aan voor beheerders, uit voor gebruikers. *Alleen lezen* heeft geen knoppen voor acties.
- De knop werkt alleen als je je wachtwoord de laatste **60 minuten** hebt ingevuld (bij het inloggen, ook met een
  passkey, of bij een eerdere bevestiging). Het aantal minuten stel je zelf in (1–1440).
- **Altijd met je wachtwoord:** passkeys, sleutels, back-ups en certificaten downloaden, het databasewachtwoord en
  -gegevens, en iedereen uitloggen.
- Op je LAN zonder inloggen typ je in plaats van een wachtwoord het woord dat RzSense noemt (bijvoorbeeld `HERSTELLEN`).

## Wachtwoord vergeten

Op het inlogscherm staat **Wachtwoord vergeten?**.

1. Vul je gebruikersnaam of e-mailadres in. Je krijgt altijd dezelfde melding, of het account nu bestaat of niet.
2. Heeft het account een e-mailadres, dan krijg je een mail met een link. Die werkt **één keer** en **30 minuten**.
3. Kies via de link een nieuw wachtwoord. Heeft het account 2FA, dan is ook de code uit de app nodig: alleen toegang tot
   iemands mailbox is dus niet genoeg.
4. Daarna worden alle andere sessies en onthouden apparaten van dat account uitgelogd, en krijg je een bevestigingsmail.

**Wat ervoor nodig is**

- een e-mailadres bij het account (beheerders vullen het in bij *Gebruikers*; iedereen kan zijn eigen adres instellen);
- een SMTP-server (*Instellingen → Meldingen en rapporten → Kanalen*, e-mail; e-mailmeldingen hoeven niet aan te staan);
- de **Basis-URL**, want daarmee wordt de link gemaakt.

Ontbreekt er iets, dan staat dat in rood bij *Gebruikers*, en toont het inlogscherm *Vraag een beheerder*.

Per account gaan hooguit 3 links per uur weg, en per IP-adres hooguit 10 aanvragen per uur. Elke aanvraag staat in het
logboek (*Gebruikers → Logboek bekijken*).

**Buitengesloten?** Op de server (Debian/Ubuntu: `www-data` in plaats van `apache`):

```bash
sudo -u apache php /var/www/rzmon/install/install.php --reset-password admin   # nieuw wachtwoord
sudo -u apache php /var/www/rzmon/install/install.php --reset-2fa admin        # 2FA uitzetten (telefoon kwijt)
```

Codes blijven *onjuist*? Controleer of de klok van je telefoon en van de server goed staat (`timedatectl`).

## Achter een reverse proxy

Gebruik je SWAG, Nginx Proxy Manager, Traefik, Caddy, Cloudflare Tunnel of de Home Assistant-add-on *NGINX SSL proxy*,
dan komt elk verzoek binnen met het IP-adres van de proxy. Vertel RzSense welke proxy hij mag vertrouwen.

**Zo doe je het** (*Instellingen → Toegang tot RzSense → Inloggen → Geavanceerd: reverse proxy*):

1. Vul het IP-adres van de proxy in bij **Reverse proxy IP's**.
2. RzSense haalt dan het echte bezoekers-IP uit `X-Forwarded-For`, en ziet via `X-Forwarded-Proto` dat je via https
   kwam.
3. Test via 4G op je telefoon: je moet een inlogscherm krijgen.

**Goed om te weten**

- Zet het proxy-IP **nooit** bij *Lokale netwerken*. Anders komt iedereen die via de proxy binnenkomt, dus ook van
  internet, zonder wachtwoord binnen.
- Sommige routers geven bij port-forwarding alle bezoekers het IP-adres van de router. Test daarom altijd via 4G.
- Komen er proxy-kopteksten van een adres dat niet op de lijst staat, dan behandelt RzSense die bezoekers als **extern**:
  nooit zonder wachtwoord, 2FA verplicht als dat aan staat, en het proxy-adres wordt niet automatisch geblokkeerd. Je
  krijgt één keer per dag een melding, en *Status* toont het tot je het adres toevoegt.

## Certificaten (SSL/TLS)

Alles met certificaten staat bij *Instellingen → Toegang tot RzSense*, in drie onderdelen van het zijmenu:
**Certificaten (SSL/TLS)** (het overzicht), **Https** en **Let's Encrypt**.

**Overzicht.** Bovenaan staan twee kaarten, één per taak. Elke kaart laat zien welk certificaat er nu echt in gebruik is,
tot wanneer, en wat vernieuwen doet:

- **🚪 Agents en nooddeur** (poort 443, https op het IP-adres van RzSense). Hiermee controleren de agents dat ze echt met
  RzSense praten; het is ook het certificaat van de nooddeur. Je browser vertrouwt het meestal niet, en dat hoeft ook
  niet. Hier staat één van deze drie:
  - **🔧 Zelfgemaakt certificaat van RzSense** (zelf ondertekend, 2 jaar geldig). **Vernieuwen** (via **🔎 Details**)
    maakt een nieuw zelfgemaakt certificaat; agents met een vastgezette vingerafdruk gaan vanzelf mee;
  - **🏛️ RzPKI-certificaat**, als RzSense zijn certificaat bij RzPKI haalt (zie *RzPKI* hieronder). RzSense vernieuwt
    het zelf na twee derde van de looptijd; de kaart laat zien wanneer. **🔄 Vernieuwen bij RzPKI** vraagt meteen een
    nieuw aan bij RzPKI. Het zelfgemaakte certificaat komt er dan niet aan te pas. Lukt vernieuwen niet (RzPKI niet
    bereikbaar, of de aanvraag wordt niet goedgekeurd), dan gaat RzSense **7 dagen voor het einde** terug naar het
    zelfgemaakte certificaat, met een melding, zodat geen agent op een verlopen certificaat stuit. Zodra RzPKI weer een
    certificaat geeft, gebruikt RzSense dat weer;
  - **📄 Eigen toegevoegd certificaat**: dat vernieuw je door een nieuw toe te voegen en het te koppelen.
- **🌐 Beheerpagina** (je beheeradres): het certificaat voor je browser, zoals Let's Encrypt.
- **🔑 Clientcertificaten van de agents** (alleen als mTLS aan staat, zie *RzPKI*): hoeveel agents een eigen
  certificaat van RzPKI hebben, hoeveel als goed gemeten zijn en wanneer het eerste verloopt.

Op elke kaart staat **Gebruikt door**: welke agents dat certificaat echt gebruiken (klik om de namen te zien). Agents
via het IP-adres gebruiken het certificaat op poort 443; agents via je beheeradres of je proxy (zoals SWAG) zien een
publiek certificaat. Onder de kaarten staan de agents die geen certificaat van RzSense gebruiken: via http (de berichten
zijn wel versleuteld met de eigen sleutel van de agent) of via een relay (die heeft een eigen certificaat).

Op de kaart van poort 443 staat ook:

- **Controle**: of de agents het certificaat met de root van RzPKI controleren, of de vingerafdruk vastzetten;
- **🔧 Zelfgemaakt**: als er een ander certificaat in gebruik is, staat hier dat het zelfgemaakte certificaat *niet in
  gebruik* is. RzSense maakt het opnieuw als terugval of als je het kiest;
- **Standby**: of de Standby een kopie van dit certificaat gebruikt of een eigen certificaat heeft.

Is RzPKI gekoppeld, dan staat onder de kaarten de **🏛️ root van RzPKI** (naam, geldig tot, begin van de vingerafdruk).
Daarmee controleren de agents RzSense en controleert de webserver de clientcertificaten. RzSense heeft alleen het
openbare deel.

Daaronder staan **Alle certificaten op deze server**, met waarvoor ze gebruikt worden, tot wanneer ze geldig zijn en hoeveel
dagen nog:

- **Let's Encrypt** voor je domein, met **🗑 Verwijderen**. De beheerpagina gaat dan terug naar het eigen certificaat
  van RzSense. Het certificaat wordt alleen weggehaald, niet ingetrokken; opnieuw aanvragen kan altijd;
- je **eigen certificaten**, met **🗑 Verwijderen** zolang ze nergens aan gekoppeld zijn.
- **🧹 Ongebruikte opruimen** (onder de lijst, alleen als er zijn) haalt in één keer alle eigen certificaten weg die
  nergens aan gekoppeld zijn; je ziet eerst welke. Met de hulpdienst gaat dat één per minuut. Certificaten die RzSense
  zelf bij RzPKI aanvroeg en niet meer gebruikt, ruimt hij vanzelf op.

Onder de tabel staat welke **sleuteluitwisseling** https op deze server gebruikt. RzSense test dat één keer per dag zelf,
met twee verbindingen: één die alleen post-quantum aanbiedt en één die alleen het klassieke X25519 aanbiedt.

- **🛡️ Post-quantum**: de browser of agent kiest X25519MLKEM768 als hij dat kent. Dat is een hybride: ML-KEM (bestand
  tegen quantumcomputers) samen met X25519, dus minstens zo sterk als vroeger. Verkeer dat iemand nu opslaat, kan hij
  later ook met een quantumcomputer niet ontsleutelen. Kent de browser of agent het niet, dan wordt het gewoon X25519.
- **🔑 Klassiek**: nog geen post-quantum. Daarvoor is OpenSSL 3.5 of nieuwer nodig: de container (Debian 13) en Rocky
  Linux 10 hebben dat; Rocky 9 nog niet.

De certificaten zelf blijven ECDSA (P-256): post-quantum certificaten bestaan nog niet bij Let's Encrypt en browsers
kennen ze nog niet. Voor verkeer dat nu wordt opgeslagen, telt alleen de sleuteluitwisseling. De berichten van de agents
zijn daarnaast nog eens versleuteld met een eigen sleutel per agent (AES-256 met HMAC-SHA256); die laag is al bestand
tegen quantumcomputers.

**Eigen certificaat toevoegen.** Met **＋ Eigen certificaat toevoegen**, als:

- **PEM**: plak (of kies) je certificaat met de tussencertificaten, en de sleutel. Is de sleutel versleuteld, vul dan
  het wachtwoord in;
- **PFX / P12**: kies het bestand en vul het wachtwoord in.

RzSense controleert of de sleutel bij het certificaat hoort, of het niet verlopen is, welke namen erin staan en of er
een keten bij zit. Een CA-certificaat of een RSA-sleutel korter dan 2048 bits wordt geweigerd. De sleutel komt nooit in
de database en nooit terug in de browser. Op een gewone installatie zet de hulpdienst (als root) de bestanden in
`/etc/pki/rzsense/custom`; in de container staan ze in het datavolume. Je bevestigt met je wachtwoord.

**Koppelingen.**

- **Beheerpagina** (je domein, het beheeradres): *Automatisch* (Let's Encrypt als die er is), *Let's Encrypt*, een
  eigen certificaat, of *Geen domeincertificaat* (alleen het eigen certificaat van RzSense). Een eigen certificaat moet
  op de domeinnaam van het beheeradres passen (een wildcard mag). De webserver krijgt het certificaat en wordt opnieuw
  geladen; keurt hij het af, dan blijft alles zoals het was.
- **Agents en nooddeur**: het zelfgemaakte certificaat van RzSense, of een eigen certificaat (ook dat van RzPKI). Dat gaat in twee stappen, net als
  vernieuwen: eerst krijgen alle agents de nieuwe vingerafdruk, pas als ze die hebben (of na 7 dagen) wisselt RzSense.
  Zonder agents met een vastgezet certificaat wisselt RzSense meteen. Kies je weer het zelfgemaakte certificaat van
  RzSense, dan maakt RzSense een nieuw (2 jaar geldig). Was het RzPKI-certificaat in gebruik, dan controleren de agents
  RzSense daarna weer met de vingerafdruk in plaats van de root; bij de volgende vernieuwing door RzPKI koppelt RzSense
  het RzPKI-certificaat weer, tenzij je het servercertificaat via RzPKI uitzet.

**Verlopen.** RzSense kan een eigen certificaat niet zelf vernieuwen. Je krijgt 30, 14, 7 en 1 dag voordat het verloopt
een melding: een warning als het in gebruik is, anders een info-melding.

Op een **Standby** zijn de eigen certificaten en de koppelingen van de Standby zelf; ze komen niet mee met de kopie van
de Active.

Zonder hulpdienst kan koppelen alleen in de terminal: `sudo php /var/www/rzmon/install/install.php --renew-cert
--apply-certs`.

### RzPKI: certificaten van je eigen PKI

Heb je [RzPKI](https://github.com/rembrand20/RzPKI), dan kan RzSense de certificaten voor de verbinding met de agents
daar halen. Dat staat op de kaart **RzPKI**, onder het overzicht bij *Instellingen → Toegang tot RzSense → Certificaten
(SSL/TLS)*.

**Koppelen.**

1. Maak in RzPKI een **API-token** (*Tokens*). Met *automatisch goedkeuren* gaan aanvragen vanzelf; zonder wachten ze in
   RzPKI tot iemand ze goedkeurt (RzSense kijkt elke paar minuten).
2. Vul het **adres van RzPKI** in (`https://…`, zoals je het in de browser opent) en de token. De token wordt als geheim
   bewaard: hij gaat nooit naar de browser of de export van de instellingen.
3. Plak het **rootcertificaat van RzPKI** en klik op **Opslaan**. RzSense laat de naam en de SHA-256-vingerafdruk zien:
   vergelijk die met RzPKI en bevestig alleen als hij klopt. RzSense haalt de root nooit zelf ongecontroleerd op; alle
   verbindingen met RzPKI controleren het certificaat met deze root.
   Liever een bestand? Klik op **📤 Rootcertificaat uploaden** en kies het bestand uit RzPKI: `.crt`, `.pem`, `.cer` of
   `.der`, of een bundel met de hele keten (RzSense haalt de root eruit). Je ziet dezelfde naam en vingerafdruk; na
   **Klopt, activeren** is de root meteen actief. Staat *Agents controleren RzSense met de root* nog uit, dan kun je dat in
   hetzelfde venster aanzetten.
4. **Verbinding testen** laat zien als wie de token werkt, of hij zelf goedkeurt, en of RzPKI dezelfde root gebruikt.

De sjablonen staan standaard op *web* (servercertificaat) en *client* (clientcertificaat); pas ze aan als je in RzPKI
andere namen gebruikt.

**Servercertificaat via RzPKI.** RzSense maakt zelf een sleutel en vraagt een certificaat aan voor zijn hostnaam, het
beheeradres, de Basis-URL en al zijn **IP-adressen** (de agents bereiken RzSense op het IP-adres). Het komt in het
overzicht als *RzPKI …* en wordt aan de agents gekoppeld zoals een eigen certificaat: eerst krijgen alle agents de
nieuwe vingerafdruk, dan wisselt RzSense. Na twee derde van de looptijd vraagt RzSense vanzelf een nieuw aan; het oude
wordt opgeruimd zodra het nergens meer aan gekoppeld is. **Servercertificaat nu aanvragen** doet het meteen. De sleutel
verlaat de server nooit.

**Agents controleren RzSense met de root.** Staat dit aan en is het certificaat dat de agents zien van RzPKI, dan krijgen
de agents de root (versleuteld) en controleren ze het certificaat van RzSense daarmee, op naam of IP-adres. In de Agent
Manager staat dan 🏛️ bij het adres. Met **Terugval op de vingerafdruk** werkt een agent nog met de vingerafdruk als de
controle met de root misgaat; je krijgt dan een melding en onderaan de kaart staat *terugval op vingerafdruk*. Zet de
terugval pas uit als alle agents een tijdje ✔ *root* laten zien.

**Relay.** Een relay blijft RzSense controleren met de vingerafdruk (in de tabel: *vingerafdruk (relay)*): zijn
doorstuurprogramma kent alleen die controle. De agents achter de relay controleren de relay met zijn eigen vingerafdruk,
zoals altijd. Wisselt RzSense van certificaat, dan krijgt de relay eerst de nieuwe vingerafdruk, net als de andere agents.

**Niet elke agent komt op de root.** De root geldt alleen voor het eigen certificaat van RzSense. In de tabel zie je per
agent hoe hij RzSense controleert (met de muis erop staat de uitleg):

- ✔ *root*: met de root van RzPKI;
- ✔ *publiek certificaat*: de agent rapporteert via een adres met een publiek vertrouwd certificaat, bijvoorbeeld een
  externe server die via je domein en de reverse proxy (Let's Encrypt) binnenkomt. Hij controleert dat zoals een browser;
  de root is daar niet nodig en wordt ook niet gegeven. Zet je zo'n agent liever op de root, laat hem dan rapporteren via
  een adres waar RzSense zelf het certificaat geeft (bijvoorbeeld via een VPN naar het IP-adres van RzSense);
- *vingerafdruk (via relay)*: de agent rapporteert via een relay;
- *vingerafdruk*: het eigen certificaat, nog niet (of niet meer) met de root;
- ⚠️ *http, zonder TLS*, *onbekend certificaat* of *adres niet bereikbaar*: kijk welk adres de agent gebruikt
  (`MONITOR_URL` in `/etc/default/rzmon-agent`).

**Clientcertificaat per agent (mTLS).** Elke agent maakt zelf een sleutel (die verlaat de server nooit) en een aanvraag.
RzSense controleert de aanvraag (de naam `rzsense-agent-<nummer>` en de sleutel), vraagt het certificaat aan bij RzPKI en
geeft het bij het volgende rapport terug. De agent gebruikt het alleen als het bij zijn sleutel hoort. Na twee derde van
de looptijd gaat het opnieuw. Kies:

- **Uit**: geen clientcertificaten;
- **Meten**: aanvragen, uitdelen en per agent laten zien of hij het juiste certificaat gebruikt, zonder te weigeren;
- **Controleren**: een agent zonder het juiste certificaat wordt geweigerd (met de reden bij Meldingen). Dat gebeurt pas
  nadat de agent zijn certificaat heeft, zodat je niemand buitensluit.

De webserver vraagt dan om een clientcertificaat op de poort van het eigen certificaat (443, in de container de
nooddeur). Op een gewone installatie past de hulpdienst Apache aan, met een test vooraf; zonder hulpdienst:
`sudo php /var/www/rzmon/install/install.php --renew-cert --pki-web`. Elke 10 minuten kijkt RzSense of de webserver
nog echt om het certificaat vraagt; is de instelling verdwenen, dan zet hij hem terug. Verbindingen via je reverse proxy (het
beheeradres) of via een relay komen niet met een clientcertificaat binnen; daar geldt de controle niet. Een certificaat
hoort bij één server: na het verwijderen van een server werkt het nergens meer (en met **Ongebruikte certificaten
intrekken in RzPKI** trekt RzSense het daar ook in, zie hieronder).

**De intrekkingslijst (CRL).** Bij mTLS haalt RzSense elk half uur de CRL's van RzPKI op (die van het tussencertificaat
en die van de root) en controleert of ze echt van jouw RzPKI komen. Meldt een agent zich met een clientcertificaat dat
op die lijst staat, dan ziet je dat in de kolom mTLS als *ingetrokken*; bij **Controleren** weigert RzSense de agent.
RzSense controleert dit zelf; de webserver (nginx of Apache) krijgt de CRL niet. De CRL van RzPKI heeft namelijk een
ander adres dan het adres dat in de certificaten staat, en dan weigert de webserver elk clientcertificaat. Kan RzSense
de CRL een tijd niet ophalen, dan blijft de laatste goede lijst gelden (intrekken is blijvend). Onderaan de kaart staat
hoeveel certificaten ingetrokken zijn en wanneer de lijst voor het laatst is bijgewerkt.

**Ongebruikte certificaten intrekken in RzPKI.** Met deze schakelaar (standaard uit) trekt RzSense certificaten in die
hij **zelf** bij RzPKI aanvroeg en niet meer gebruikt:

- het **servercertificaat**, 24 uur nadat het hier verwijderd is (nergens meer gekoppeld), en alleen als de agents en
  de Standby het niet meer gebruiken (reden *Vervangen*);
- het vorige **clientcertificaat** van een agent, zodra de agent laat zien dat hij het nieuwe gebruikt (reden
  *Vervangen*);
- de clientcertificaten van een **verwijderde server** (reden *Niet meer in gebruik*).

Al verlopen certificaten trekt RzSense niet in: dat maakt de CRL alleen langer. Hij doet er één per minuut; lukt het
niet, dan probeert hij het een uur later opnieuw. Onderaan de kaart, bij **🚫 Intrekken**, zie je wat nog wacht (en
waarom) en wat het laatst is ingetrokken.

Zet hiervoor in RzPKI bij **API-tokens** voor de token van RzSense **Mag eigen certificaten intrekken** aan. Zo'n token
kan alleen certificaten intrekken die met hetzelfde account zijn aangevraagd, en alleen met de reden *Vervangen* of
*Niet meer in gebruik*; *Sleutel gecompromitteerd* en andermans certificaten blijven handwerk in RzPKI. Staat het recht
uit, dan zie je op de kaart de melding van RzPKI en wacht RzSense een uur.

Onderaan de kaart staat per agent hoe het certificaat van RzSense gecontroleerd wordt, tot wanneer zijn clientcertificaat
geldig is en wat mTLS zag. Is een meting al een tijd niet bijgewerkt, dan staat eronder hoe oud hij is (de agent
rapporteert dan niet via de poort van het eigen certificaat). Staat er *agent te oud*, werk die agent dan bij.

## Beheer via https

Open je RzSense via `http://`, dan kan iemand op je netwerk je wachtwoord en je sessie zien, of de pagina onderweg
veranderen (bijvoorbeeld een installatiecommando). Met een **beheeradres** via je reverse proxy gaat de webinterface
altijd via https. Agents en de REST API merken er niets van: hun berichten zijn al versleuteld of hebben een API-sleutel.

Je vindt alles op *Instellingen → Toegang tot RzSense → Https*. Bovenaan zie je hoe je nu verbonden bent:
http of https, via je vertrouwde proxy of niet, van binnen of van buiten.

### Opzetten met SWAG en een DNS-rewrite

1. **SWAG:** maak `nginx/proxy-confs/rzmon.subdomain.conf` (het voorbeeld staat op de kaart onder *Zo zet je het op*) en
   herstart SWAG. SWAG vraagt het Let's Encrypt-certificaat zelf aan en vernieuwt het.
2. **Vertrouwde proxy:** zet het LAN-IP van SWAG bij *Reverse proxy IP's* (zie hierboven).
3. **DNS-rewrite** in AdGuard Home (*Filters → DNS-herschrijvingen*): `rzmon.jouwdomein.nl` → het LAN-IP van SWAG. Dan
   gebruik je thuis en onderweg hetzelfde adres met hetzelfde geldige certificaat. Gebruikt de RzSense-server zelf ook
   AdGuard als DNS, dan kan RzSense het certificaat controleren (anders: een regel in `/etc/hosts` van de RzSense-server).
4. Open RzSense via `https://rzmon.jouwdomein.nl`, vul dat in als **Beheeradres** en klik op **Nu controleren**.

### Zonder reverse proxy: Let's Encrypt door RzSense zelf

Heb je geen reverse proxy, dan kan RzSense zelf een gratis certificaat van Let's Encrypt aanvragen, koppelen en
vernieuwen. Dat staat op *Instellingen → Toegang tot RzSense → Let's Encrypt*. Het werkt bij de gewone installatie (`install-rocky.sh`, Apache) en in de container.
Heb je wel een reverse proxy (zoals SWAG), laat die het certificaat dan regelen.

**Wat je nodig hebt, en waar je het regelt:**

1. **Bij je domeinprovider** (TransIP, Cloudflare, Versio …): een **A-record** voor bijvoorbeeld
   `rzsense.jouwdomein.nl` naar het publieke IP-adres van je internetlijn. Bij Cloudflare zet je de proxy uit (grijze
   wolk, *DNS only*). Een **AAAA-record** (IPv6) alleen als poort 80 en 443 ook via IPv6 bij RzSense uitkomen; anders
   weghalen, want Let's Encrypt probeert IPv6 eerst.
2. **In je router** (*port forwarding*, *poorten doorsturen* of *NAT*): stuur **TCP 80** en **TCP 443** door naar het
   LAN-IP van RzSense, naar dezelfde poorten. Poort 80 is nodig: daar controleert Let's Encrypt bij elke aanvraag en
   vernieuwing dat het domein echt bij jouw server hoort.
3. **Op de server**:
   - **Gewone installatie:** http en https staan al open in de firewall (`install-rocky.sh` doet dat). Het aanvragen en
     koppelen doet de **hulpdienst** als root; die installeert `install-rocky.sh` ook. Ontbreekt hij, dan:
     `sudo bash /var/www/rzmon/install/install-helper.sh`. certbot installeert RzSense zelf als het nog niet op de
     server staat (uit EPEL).
   - **Container:** de container draait zonder root en kan daarom niet zelf op poort 80 en 443 luisteren. Laat de
     firewall van de host ze doorsturen naar de poorten van de container: 80 naar `RZMON_WEB_PORT` (standaard 8080) en
     443 naar de https-poort van RzSense (standaard 9443):
     ```bash
     sudo firewall-cmd --permanent --add-forward-port=port=80:proto=tcp:toport=8080
     sudo firewall-cmd --permanent --add-forward-port=port=443:proto=tcp:toport=9443
     sudo firewall-cmd --reload
     ```
     De nooddeur (8443) blijft zoals hij is.

     **Is 9443 al in gebruik** (bijvoorbeeld door een mailserver als Axigen)? Vul op de kaart bij **Https-poort van
     RzSense op deze server** een andere poort in (1024 tot en met 65535) en klik op **Poort opslaan**. RzSense
     controleert eerst of de poort vrij is, zet de webserver om en kijkt of hij er daarna echt op luistert; lukt dat
     niet, dan blijft alles zoals het was. Het stappenplan toont daarna de commando's met de nieuwe poort. Is de poort
     bij het opstarten van de container bezet, dan start RzSense zonder https op die poort (de rest werkt gewoon) en
     zie je dat in het log van de container. Zonder keuze op de kaart geldt `RZMON_TLS_PORT` uit
     `/etc/rzsense/rzsense.env`.
4. **Thuis** (aangeraden): een **DNS-rewrite** in AdGuard Home (*Filters → DNS-herschrijvingen*):
   `rzsense.jouwdomein.nl` → het LAN-IP van RzSense. Dan gebruik je thuis hetzelfde adres met hetzelfde certificaat,
   ook als je router geen *NAT-loopback* kent, en kan RzSense zijn eigen certificaat controleren.

De kaart heeft een **stappenplan** met precies deze stappen, ingevuld met jouw domein, LAN-IP, publieke IP en poorten,
en de commando's om te kopiëren.

**Aanvragen:**

1. Vul het **domein** in (standaard het beheeradres) en eventueel een **e-mailadres**. Vink aan dat je akkoord gaat met
   de voorwaarden van Let's Encrypt.
2. **Voorcontrole**: RzSense kijkt in de openbare DNS (zoals Let's Encrypt die ziet) of het domein naar het publieke
   IP-adres van je internetlijn wijst, en of er een IPv6-adres is.
3. **Proefaanvraag**: een echte aanvraag bij de testserver van Let's Encrypt. Daarmee weet je zeker dat poort 80 goed
   doorgestuurd wordt, zonder hun limieten te raken (vijf mislukte pogingen per uur).
4. **Aanvragen en koppelen**: het echte certificaat. De voortgang en het logboek zie je op de kaart.
5. Klik daarna op **Als beheeradres gebruiken**, open RzSense via `https://rzsense.jouwdomein.nl` en zet bij *Beheer via
   https* **Beheer alleen via https** en **2FA verplicht** aan. Overweeg ook *Onzichtbaar van buiten*.

**Zo werkt het:**

- RzSense vraagt het certificaat aan met **certbot**, met de *webroot*-methode: certbot zet een controlebestand neer en
  de webserver geeft het op `http://<domein>/.well-known/acme-challenge/`. Certbot verandert zelf niets aan de webserver.
- Vóór de aanvraag test RzSense zelf of de webserver die controlebestanden geeft. Vóór het koppelen test het de nieuwe
  instelling (`apachectl configtest` of `nginx -t`); keurt de webserver die af, dan zet RzSense de vorige terug.
- **Gewone installatie:** een eigen virtuele host op de domeinnaam, in `/etc/httpd/conf.d/zz-rzmon-letsencrypt.conf`,
  met dezelfde regels als `rzmon.conf`. `install-rocky.sh` maakt hem bij elke update opnieuw, zodat hij gelijk blijft.
  Het certificaat staat in `/etc/letsencrypt/live/<domein>/`.
- **Container:** https met het certificaat op de https-poort van RzSense (standaard 9443, in te stellen op de kaart). Het certificaat staat in het datavolume
  (`/var/lib/rzmon/letsencrypt`), dus een nieuwe image of een herstart verandert er niets aan.
- **Vernieuwen gaat vanzelf:** RzSense vraagt certbot elke nacht om te vernieuwen; certbot doet dat vanaf 30 dagen
  voor het verloopt (een certificaat is 90 dagen geldig). Daarna herlaadt RzSense de webserver. Lukt vernieuwen niet,
  dan zie je dat op de kaart en krijg je een melding, ruim voordat het certificaat verloopt. **Nu vernieuwen** kan
  altijd.
- **De agents en de nooddeur merken er niets van.** Op het IP-adres blijft het eigen certificaat van RzSense, ook voor
  agents die zonder domeinnaam verbinden: de virtuele host voor het domein geldt alleen voor wie de domeinnaam
  gebruikt. Agents met een vastgezet certificaat hoef je dus niet aan te passen.
- **Loskoppelen** (met je wachtwoord) haalt de virtuele host weg en verwijdert het certificaat. Via het domein krijg
  je dan weer het eigen certificaat van RzSense.

**In de terminal** (gewone installatie, als root):

```bash
sudo php /var/www/rzmon/install/install.php --acme test rzsense.jouwdomein.nl      # proefaanvraag
sudo php /var/www/rzmon/install/install.php --acme issue rzsense.jouwdomein.nl     # aanvragen en koppelen (e-mailadres erachter mag)
sudo php /var/www/rzmon/install/install.php --acme renew --force                   # nu vernieuwen
sudo php /var/www/rzmon/install/install.php --acme status
sudo php /var/www/rzmon/install/install.php --acme remove                          # loskoppelen
```

**Bereikbaarheid controleren in de terminal.** `--web` laat zien op welke poorten RzSense luistert (web, nooddeur en
https met certificaat), welk certificaat er is, waarom https eventueel uit staat, en waarheen RzSense doorstuurt:

```bash
docker exec rzsense php install/install.php --web                         # container (of: podman exec)
docker exec rzsense php install/install.php --web poort 9444              # https-poort kiezen en meteen aanzetten (of: standaard)
docker exec rzsense php install/install.php --web adres https://rzsense.jouwdomein.nl:9444   # beheeradres van deze server
docker exec rzsense php install/install.php --web adres leeg              # geen beheeradres: niet meer doorsturen
docker exec rzsense php install/install.php --web intern 203.0.113.7      # dit IP-adres als intern netwerk toelaten (-203.0.113.7: weghalen)
docker exec rzsense php install/install.php --web lan-beheerder uit       # vanuit je lokale netwerken niet meer meteen beheerder
docker exec rzsense php install/install.php --web lan-zonder-login uit    # vanuit je lokale netwerken ook gewoon inloggen
sudo php /var/www/rzmon/install/install.php --web                         # gewone installatie
```

`--web` laat ook zien wie er in mag: de interne netwerken, wat iemand van buiten ziet (*Beheer van buiten*) en of 2FA
van buiten verplicht is. Met `--web intern` kom je bijvoorbeeld vanaf thuis op een Standby die in een ander netwerk staat;
haal het IP-adres daarna weer weg. Staat *zonder inloggen* of *als beheerder* vanuit je lokale netwerken aan, dan geldt dat
ook voor dat IP-adres.

`--web lan-beheerder aan|uit` en `--web lan-zonder-login aan|uit` zetten dezelfde schakelaars als *Instellingen → Toegang
tot RzSense → Inloggen* (*Op het lokale netwerk als beheerder inloggen* en *Geen login nodig op het lokale netwerk*). Ze
gelden per server: op een Standby zet je ze daar apart. Zonder lokale netwerken kan *zonder inloggen* niet aan.

Staat *Beheer alleen via https* aan, dan stuurt RzSense http (en https van buiten je interne netwerken) door naar het
beheeradres. Staat op een Standby per ongeluk het beheeradres van de hoofdserver (bijvoorbeeld een andere naam voor
hetzelfde IP-adres), dan kom je zo steeds op de hoofdserver uit. `--web` meldt dat; zet dan met `--web adres` het eigen
adres van de Standby, of maak het leeg. `--web poort` is alleen voor de container: bij een gewone installatie gebruikt
Apache poort 443.

**Gaat het mis?** De kaart vertaalt de foutmelding van Let's Encrypt in gewone taal, met wat je kunt doen:

| Melding | Oorzaak en oplossing |
|---|---|
| *Let's Encrypt kan poort 80 niet bereiken* | Poort 80 staat niet door in je router, of de firewall van de server houdt hem tegen. |
| *Let's Encrypt kwam ergens anders uit dan bij RzSense* | Poort 80 gaat naar een ander apparaat, of een AAAA-record wijst naar iets anders. |
| *Staat niet (goed) in de openbare DNS* | Het A-record ontbreekt of wijst naar een ander adres. Een nieuw record kan tot een uur duren. |
| *Te veel aanvragen* | De limiet van Let's Encrypt. Wacht een uur en gebruik intussen de proefaanvraag. |
| *De hulpdienst reageert niet* | Op de server: `systemctl status rzmon-acme.path`, of installeer de hulpdienst opnieuw. |

#### Via DNS, als poort 80 al in gebruik is

Draait er op hetzelfde IP-adres al iets op poort 80 en 443, bijvoorbeeld een mailserver met webmail, dan kan Let's Encrypt
niet via poort 80 controleren. Kies dan bij **Hoe bewijst RzSense dat het domein van jou is?** de optie **Via DNS**. Je
hebt geen API van je DNS-provider nodig: RzSense beantwoordt de vraag van Let's Encrypt zelf.

**Eén keer instellen:**

1. **Bij je DNS-beheer** drie records, bijvoorbeeld voor `standby.jouwdomein.nl`:

   | Soort | Naam | Wijst naar |
   |---|---|---|
   | A | `standby.jouwdomein.nl` | het publieke IP-adres van de server |
   | A | `acme.jouwdomein.nl` | hetzelfde IP-adres |
   | NS | `_acme-challenge.standby.jouwdomein.nl` | `acme.jouwdomein.nl` |

   Het NS-record geeft alleen die ene naam aan RzSense; de rest van je domein blijft bij je eigen DNS. Zet geen
   TXT-record op `_acme-challenge.…`. Een nieuw NS-record kan tot een uur duren.
2. **Op de server**: de firewall stuurt DNS (poort 53, UDP en TCP) door naar het DNS-servertje van RzSense op poort
   8053, en laat https binnen. In de container op een eigen poort, omdat 443 al bezet is:
   ```bash
   sudo firewall-cmd --permanent --add-forward-port=port=53:proto=udp:toport=8053
   sudo firewall-cmd --permanent --add-forward-port=port=53:proto=tcp:toport=8053
   sudo firewall-cmd --permanent --add-port=9443/tcp
   sudo firewall-cmd --reload
   ```
   Heeft je hostingpartij een eigen firewall in hun controlepaneel, zet daar dan ook UDP en TCP 53 en TCP 9443 open.
   Is 9443 al bezet (bijvoorbeeld door Axigen), kies dan eerst op de kaart een andere **Https-poort van RzSense op
   deze server** en gebruik die poort hier en in de volgende stappen.
3. Vul op de kaart het **domein**, de **naam van de DNS-server** (standaard `acme.` met je domein) en de **poort voor
   https van buiten** in (9443). Het stappenplan op de kaart toont dezelfde records en commando's, ingevuld met jouw
   namen en adressen.
4. **Voorcontrole**, dan **Proefaanvraag**, dan **Aanvragen en koppelen**. Daarna open je RzSense via
   `https://standby.jouwdomein.nl:9443` en zet je dat als beheeradres.

**Zo werkt het:** bij een aanvraag of vernieuwing start RzSense een klein DNS-servertje dat alleen op
`_acme-challenge.<domein>` antwoordt, met de controlecode van Let's Encrypt; op elke andere vraag weigert het. Na een
minuut stopt het weer. De proefaanvraag test eerst zelf, via de openbare DNS, of een vraag van buiten bij RzSense
aankomt. Vernieuwen gaat vanzelf, op dezelfde manier: laat poort 53 dus open staan.

| Melding | Oorzaak en oplossing |
|---|---|
| *De DNS-vraag komt niet bij RzSense aan* | Het NS-record ontbreekt of is nog niet bekend, het A-record van de DNS-server klopt niet, of poort 53 is dicht. |
| *Het NS-record ontbreekt* | Let's Encrypt kent `_acme-challenge.<domein>` niet: maak het NS-record (of wacht een uur). |
| *Geen antwoord van het DNS-servertje* | Poort 53 (UDP en TCP) staat niet open of gaat niet naar 8053. |
| *Ander TXT-record dan RzSense gaf* | Het NS-record wijst naar een andere server, of er staat ook een gewoon TXT-record op die naam. |

#### Via een CNAME of met de hand, als je DNS-beheer geen NS-record op een subdomein kan

Sommige DNS-beheerders, zoals STRATO, laten alleen voor het hele domein een NS-record toe, niet voor één subdomein.
**Wijzig daar nooit de nameservers van je hele domein**: dan werkt je website en je mail niet meer. Kies in plaats
daarvan een van deze twee manieren.

**Via DNS met een CNAME** (aangeraden: daarna gaat alles vanzelf):

1. Kies **Via DNS met een CNAME** en klik op **Aanmelden bij acme-dns** (één keer). RzSense meldt zich aan bij de gratis
   openbare server `auth.acme-dns.io` (of bij je eigen acme-dns-server, als je dat adres invult) en toont de naam waar
   de CNAME naar moet wijzen, bijvoorbeeld `8f3e1c2ab9d04e7f.auth.acme-dns.io`.
2. **Bij je DNS-beheer** een CNAME-record:

   | Soort | Naam | Wijst naar |
   |---|---|---|
   | CNAME | `_acme-challenge.standby` | de naam uit stap 1 |

   Bij de meeste DNS-beheerders (zoals STRATO) vul je de naam in zonder je domein erachter; voluit is het
   `_acme-challenge.standby.jouwdomein.nl`. Zet geen TXT-record op dezelfde naam.
3. **Op de server** alleen https binnenlaten (poort 80 en 53 zijn niet nodig), bijvoorbeeld op 9443 in de container.
4. **Voorcontrole** (kijkt of de CNAME goed staat), dan **Proefaanvraag**, dan **Aanvragen en koppelen**.

De acme-dns-server kan alleen TXT-records op die ene naam zetten, niets anders aan je domein. RzSense bewaart het
wachtwoord bij acme-dns als geheim. Valt de openbare server een keer weg, dan mislukt het vernieuwen; RzSense meldt dat
ruim voordat het certificaat verloopt, en je kunt dan overstappen op *met de hand*. *Opnieuw aanmelden* geeft een nieuwe
naam: pas dan ook de CNAME aan.

**Via DNS met de hand** (geen andere partij nodig, wel onderhoud):

1. Kies **Via DNS met de hand** en klik op **Proefaanvraag**.
2. RzSense toont de **naam** en de **code** van een TXT-record, om te kopiëren. Zet dat record bij je DNS-beheer
   (staat er een CNAME op dezelfde naam, haal die dan eerst weg). RzSense kijkt elke 15 seconden via de openbare DNS
   of hij er staat, hooguit 40 minuten, en gaat dan zelf verder.
3. Gelukt? Klik op **Aanvragen en koppelen** en zet de nieuwe code die RzSense dan toont.

Een certificaat van Let's Encrypt is 90 dagen geldig. Met de hand vernieuwt RzSense het niet zelf: 30 dagen voordat
het verloopt krijg je een melding (eens per week). Klik dan op **Nu vernieuwen** en zet de nieuwe code.

| Melding | Oorzaak en oplossing |
|---|---|
| *De CNAME wijst niet naar …* | De CNAME ontbreekt, heeft een andere naam of wijst ergens anders heen. Een nieuw record kan tot een uur duren. |
| *De code kon niet bij acme-dns worden gezet* | De acme-dns-server is niet bereikbaar. Probeer het later, meld je opnieuw aan of kies *met de hand*. |
| *Het TXT-record verscheen niet op tijd* | Met de hand: het record stond er niet binnen 40 minuten, of met een andere naam of code. |

Draait je proxy op een andere machine en stuurt hij het verkeer via http door, dan gaat het laatste stuk onversleuteld
over je netwerk. *Status* waarschuwt daarvoor en toont de regels voor SWAG om te kopiëren:

```nginx
set $upstream_app 192.168.1.10;
set $upstream_port 443;
set $upstream_proto https;
proxy_pass $upstream_proto://$upstream_app:$upstream_port;
```

### Het certificaat

De kaart toont van het beheeradres en van de nooddeur de uitgever, namen, geldigheid, vingerafdruk en of het vertrouwd
is. Je ziet ook of de naam vanaf de RzSense-server intern wijst (de DNS-rewrite werkt) of naar je publieke IP.

RzSense controleert het certificaat elke dag:

- een **info**-melding **14 dagen** voordat het verloopt. SWAG (of RzSense zelf, met Let's Encrypt hierboven) vernieuwt
  normaal rond 30 dagen van tevoren, dus deze melding betekent: vernieuwen lukt niet. Kijk in de log van SWAG, of op de
  kaart *Let's Encrypt-certificaat*;
- een **warning** als het verlopen of ongeldig is (verkeerde naam, niet vertrouwd, geen verbinding), en een melding als
  het weer in orde is.

### Afdwingen

| Schakelaar | Wat het doet |
|---|---|
| **Beheer alleen via https** | Elke pagina via http gaat naar het beheeradres (ook `http://LAN-IP` en links uit meldingen), met HSTS: de browser probeert http daarna niet eens meer. De eerste 7 dagen geldt HSTS 1 dag, daarna vanzelf 1 jaar (zonder `includeSubDomains`). Aanzetten kan alleen terwijl je via het beheeradres binnen bent en het certificaat in orde is. Uitzetten (met je wachtwoord) laat de browser HSTS weer vergeten. |
| **Inloggen via http weigeren** | Via http weigert RzSense het wachtwoord, de 2FA-code en een nieuw wachtwoord. De inlogpagina toont dan een rode balk met de link naar https. Aanzetten kan alleen als je zelf via https binnen bent. |
| **2FA verplicht van buiten** | Van buiten je lokale netwerken is altijd een 2FA-code nodig. Een account zonder 2FA wordt van buiten geweigerd. Een onthouden apparaat werkt van buiten alleen als het met 2FA is onthouden. *Wachtwoord vergeten* kan van buiten alleen met 2FA, en je eigen 2FA uitzetten kan van buiten niet. Op de kaart staat wie nog geen 2FA heeft. |

Agents (`api.php`) en de REST API (`v1.php`) blijven via http werken.

### De nooddeur

`https://<IP-adres van RzSense>/` gebruikt het eigen certificaat van RzSense (het installatiescript zet dat op poort
443). Kies in je browser *toch doorgaan*. De nooddeur werkt alleen vanaf je lokale netwerken; van buiten word je naar het
beheeradres gestuurd. HSTS geldt niet voor een IP-adres, dus ook met een verlopen certificaat op het beheeradres kom je
zo altijd binnen.

**Buitengesloten?** Op de server:

```bash
sudo -u apache php /var/www/rzmon/install/install.php --https-off   # Debian/Ubuntu: www-data
```

Dat zet *Beheer alleen via https* en *Inloggen via http weigeren* uit.

## Onzichtbaar van buiten

Van buiten je eigen netwerk (alles wat niet bij *Lokale netwerken* staat) hoeft een vreemde niet te zien dat hier
RzSense draait. Thuis verandert er niets. Je vindt het op *Instellingen → Toegang tot RzSense → Beheer van buiten →
Onzichtbaar van buiten*.

| Schakelaar | Standaard | Wat het doet |
|---|---|---|
| **Niet herkenbaar** van buiten | aan | Geen naam of versie (ook niet op het inlogscherm). Het agent-script en installatiescript krijg je van buiten alleen met de downloadsleutel (die staat vanzelf in de installatiecommando's) of als bekende agent. Wie geweigerd wordt, krijgt een gewone **404**: een agent met een fout token, de REST API zonder geldige sleutel, een onbekende heartbeat- of ack-link, een geblokkeerd IP. De reden zie je in *Meldingen*. |
| Webinterface van buiten alleen op **toegestane apparaten** | uit | Zonder toegestaan apparaat krijg je van buiten ook geen inlogscherm, alleen een 404. Agents, heartbeats, ack-links en de REST API blijven werken. **Zet eerst je eigen apparaten op de lijst.** |
| Alleen vanuit je **normale landen** | aan | Ook een toegestaan apparaat komt alleen binnen vanuit de landen die je bij het IDS als normaal instelde (*Instellingen → IDS en EDR → Netwerk en weblogs*). Zonder landgegevens geldt dit niet. |
| **Noodlink** | aan | Een link naar je e-mail als je apparaatsleutel kwijt is (zie hieronder). |
| **Passkeys** | aan | Inloggen met Face ID, vingerafdruk of beveiligingssleutel. |
| **Geweigerde apparaten** bijhouden | aan | Apparaten die van buiten geweigerd worden, kun je op afstand toestaan (zie hieronder). |

Uitzetten van *Niet herkenbaar* en *toegestane apparaten* vraagt een bevestiging.

### Een apparaat toestaan

1. Ga thuis, op het apparaat zelf, naar *Mijn account → Van buiten en passkeys*.
2. Klik **Dit apparaat ook van buiten toestaan** en bevestig met je wachtwoord.

Het apparaat krijgt een eigen sleutel als cookie (1 jaar) die **alleen voor jouw account** geldt: met de telefoon van een
collega kun je van buiten niet als jezelf inloggen. Wis je de browsergegevens, dan doe je het opnieuw. Beheerders zien op
de kaart alle toegestane apparaten en passkeys van iedereen (laatst gezien, IP, land, en hoe er laatst is ingelogd:
passkey, 2FA of alleen wachtwoord) en kunnen ze hernoemen en intrekken. Zie je bij een apparaat van buiten *alleen
wachtwoord*, zet dan 2FA aan of maak een passkey.

### Toegang aanvragen (achter de reverse proxy)

Staat RzSense achter de reverse proxy die de agent instelt, dan krijgt een onbekend apparaat van buiten de pagina
**Geen toegang** met de knop **Toegang aanvragen**. Daar vult de aanvrager verplicht een naam in (bijvoorbeeld *Sanne,
laptop thuis*). Met de aanvraag gaan mee: IP-adres, land, hostnaam, browser en besturingssysteem, taal, tijdzone,
schermgrootte en of het een aanraakscherm is.

- Je krijgt een **e-mail** met een link naar de lijst. Is e-mail niet ingesteld, dan komt de melding via **Pushover**.
  De aanvraag staat ook bij *Meldingen*.
- Een aanvraag kan alleen uit de landen die je bij het IDS als normaal instelde (*Instellingen → IDS en EDR → Netwerk
  en weblogs*). Uit een ander land ziet de aanvrager *Vanaf deze plek kun je geen toegang aanvragen*.
- Per IP-adres hooguit 3 aanvragen per uur. Een geweigerd apparaat kan niet opnieuw aanvragen.
- De pagina van de aanvrager wacht. Zodra je het apparaat toestaat, gaat hij vanzelf door naar het inlogscherm.

De knop staat alleen op de pagina van de site van RzSense, niet op die van je andere sites. De pagina zelf werkt ook
direct: `https://jouw-adres/access.php`.

### Wachtende apparaten

Aanvragen via de knop komen op de lijst **Wachtende apparaten** (*Instellingen → Toegang tot RzSense → Beheer van
buiten*), met het label *zelf aangevraagd*. Zonder reverse proxy komt een browser uit je normale landen die van buiten
een 404 krijgt er ook op, met het label *geweigerd (404)* en een info-melding *Geweigerd apparaat van buiten*. Je ziet
per apparaat de naam, de gegevens van het apparaat, IP-adres, land, hostnaam en wanneer.

Per apparaat kies je:

- **Toestaan:** je ziet alle gegevens en die van het IP-adres. Kies dan:
  - **Een bestaande gebruiker**, of
  - **Een nieuwe gebruiker aanmaken**: gebruikersnaam (voorgesteld uit de naam), rol, e-mailadres (optioneel) en een
    tijdelijk wachtwoord dat al is ingevuld. Geef dat wachtwoord aan de gebruiker; bij de eerste keer inloggen kiest
    die een eigen wachtwoord.

  Geef het apparaat een naam en bevestig. Bij het volgende bezoek krijgt dat apparaat het inlogscherm, alleen voor die
  gebruiker en met 2FA als die aan staat.
- **Weigeren:** niet meer tonen, geen meldingen meer, en het apparaat kan niet opnieuw aanvragen.
- **IP blokkeren.**

Scanners, bots en `curl` komen niet op de lijst. Per IP komen er hooguit 3 nieuwe per uur bij, hooguit 100 wachten er
tegelijk, en een wachtend apparaat vervalt na 7 dagen.

### Passkeys

Maak een passkey bij *Mijn account → Passkey aanmaken* (met je wachtwoord). Daarna log je in met **Inloggen met een
passkey**: Face ID, vingerafdruk of pincode, zonder wachtwoord en 2FA-code. Wachtwoord met 2FA blijft de reserve.

- De geheime sleutel blijft op je apparaat; RzSense bewaart alleen de openbare sleutel.
- Een passkey werkt alleen op het echte domein. Op een nep-site biedt je telefoon hem niet eens aan.
- Werkt alleen via **https met een domeinnaam**, niet via een IP-adres.
- Een passkey die je maakt op een toegestaan apparaat hoort bij dat apparaat: trek je het apparaat in, dan verdwijnt de
  passkey ook.

### Noodlink

Sleutel kwijt of een nieuwe telefoon, terwijl je onderweg bent:

1. Open `https://jouw-adres/?nood=jouwgebruikersnaam` (het adres staat ook bij *Mijn account*; bewaar het).
2. Je ziet een 404, maar er gaat een link naar je e-mailadres (en naar Pushover als je beheerder bent).
3. De link werkt **één keer** en **15 minuten**. Log in (met 2FA) en sta het apparaat opnieuw toe.

Hooguit 3 aanvragen per uur. Elke aanvraag en elk gebruik geeft een melding, dus je ziet het als iemand anders het
probeert.

### Goed om te weten

De vaste bestanden van de webinterface (`/assets/…`) levert de webserver zelf. Wil je ook die van buiten afschermen,
zet dan in SWAG een `location /assets/` die alleen werkt met de cookie `rzmon_device`.

## Inlogbeveiliging en blokkades

### Blokkeren na mislukte logins

*Instellingen → Toegang tot RzSense → Inloggen → Inlogbeveiliging* (standaard aan):

- Na **3** mislukte pogingen binnen **10** minuten wordt het **account** en/of het **IP-adres** geblokkeerd, elk met
  een eigen schakelaar. Een verkeerde 2FA-code telt ook.
- Pogingen tellen apart: 3 fouten op één account (vanaf welk IP dan ook) blokkeren dat account; 3 fouten vanaf één IP
  (op welke accounts dan ook) blokkeren dat IP. Een onbekende gebruikersnaam blokkeert alleen het IP.
- Een IP-adres uit je lokale netwerken wordt nooit geblokkeerd.
- Een geblokkeerd account kan vanaf je **lokale netwerk** gewoon inloggen. Zo kan niemand van buiten je buitensluiten
  door je gebruikersnaam fout te raden. Van buiten ziet alleen wie het juiste wachtwoord typt dat het account geblokkeerd
  is; bij een fout wachtwoord blijft het *Onjuiste gebruikersnaam of wachtwoord*.
- **Blokkade opheffen na 60 minuten**; **0** = tot een beheerder deblokkeert.
- Bij een blokkade krijg je een warning via Pushover, en zowel blokkeren als opheffen komen in *Meldingen*.

### De blokkadelijst

Op *IDS → Blokkades* staat alles wat geblokkeerd is in één lijst: IP-adressen in RzSense, vergrendelde accounts en de
IDS-blokkades per server. Per regel zie je wat, waar, het land, de reden, sinds en tot wanneer en door wie. Het tabblad
*Eerder* toont wat opgeheven of verlopen is.

- Een IP-adres of netwerk dat je hier blokkeert (ook IPv6, bijvoorbeeld `203.0.113.0/24`) komt nergens meer in RzSense:
  niet de webpagina, niet het inloggen, niet de REST API en geen agents. Je kunt ook blokkeren met ⛔ bij een melding.
- Jezelf (je huidige IP) en de RzSense-server kun je niet blokkeren.
- Dit is iets anders dan een IDS-blokkade: die gebeurt op de aangevallen server zelf. Zie [Beveiliging](08-beveiliging.md).
- **Deblokkeren** werkt meteen. Een vergrendeld account deblokkeer je ook bij *Gebruikers*.

### De whitelist

Onder de blokkades staat de **whitelist**: wat nooit geblokkeerd mag worden. Toevoegen heft een blokkade meteen op. Je
bevestigt met je wachtwoord en kiest hoe lang het geldt: **1 dag, 7 dagen, 30 dagen of altijd**.

- **IP-adres of netwerk** (hooguit een /16, bij IPv6 een /32): wordt nergens geblokkeerd, niet in RzSense en niet door
  het IDS op welke server dan ook. Meldingen krijg je nog wel.
- **Account:** wordt nooit vergrendeld na mislukte logins. Het IP-adres van wie het probeert wordt wél geblokkeerd.
- **Geen honeypot-naam:** de naam telt niet meer als honeypot-naam, bijvoorbeeld als *admin* bij jou een echte gebruiker
  is.

Voorbeeld: een collega in een hotel tikt drie keer zijn wachtwoord fout. Zijn account en het hotel-IP zijn geblokkeerd.
Je klikt bij het account op **Deblokkeren** en bij het IP op **Whitelist → 1 dag**.

**Buitengesloten?** Op de server:

```bash
sudo php /var/www/rzmon/install/install.php --unlock <gebruiker>   # account deblokkeren
sudo php /var/www/rzmon/install/install.php --unblock-all          # alle IP-blokkades opheffen
```

### Beveiligingsmeldingen

- **Niet-geautoriseerde verbinding** (warning, altijd naar Pushover, ook tijdens stille uren): een agent met een fout
  token, sleutel of handtekening, een oud of herhaald bericht, een verkeerde, verlopen of niet toegestane API-sleutel, en
  te veel mislukte logins. Per IP en soort één melding per uur, daarna loopt een teller op. Met **⛔ blokkeren** zet je
  het IP meteen op de blokkadelijst.
- **Info:** elke geslaagde login (wie, IP, apparaat, hoe), mislukte pogingen, en agents die (opnieuw) verbinden.

Waar elke melding heen gaat, kies je bij *Instellingen → Meldingen en rapporten → Wat krijg ik waar → Systeem*. Zie
[Meldingen](03-meldingen.md).

## Beveiligde verbinding met de agents

Elke agent heeft een **eigen sleutel**. Daarmee versleutelt en ondertekent hij alles (AES-256 met HMAC-SHA256), en RzSense
antwoordt ook versleuteld. Er gaat geen token en nooit een leesbare sleutel over de lijn. Wordt één server gehackt, dan
geldt dat alleen voor die server: maak een nieuwe koppelcode en de oude sleutel vervalt meteen.

De instellingen staan op *Instellingen → Agents → Standaard voor alle agents*, kaart **Beveiligde
verbinding met de agents** (alleen beheerders). Per server stel je het anders in bij de Agent Manager (pagina
*Servers*).

| Instelling | Uitleg |
|---|---|
| **Sleutels van de agents vernieuwen** | Standaard elke 30 dagen (of 7, 90, alleen met de hand). Gaat vanzelf en zonder onderbreking; de vorige sleutel blijft nog 24 uur geldig. |
| **Certificaat van RzSense vastzetten** (standaard aan) | Draait RzSense met een eigen (self-signed) certificaat, dan accepteert de agent alleen dát certificaat. Bij een nieuw certificaat controleert de agent het antwoord met zijn sleutel en neemt hij dan pas de nieuwe vingerafdruk over. Niet nodig met een geldig certificaat of via http. Agents hebben curl 7.44 of nieuwer nodig. |
| **Agents alleen vanaf hun bekende IP-adres** (standaard aan) | RzSense onthoudt het eerste IP-adres van elke agent. Komt hij van een ander adres, dan wordt hij geweigerd met een melding, en verschijnt er een knop **Toestaan** (tot 5 adressen per server, bijvoorbeeld IPv4 en IPv6). Met **↺** vergeet je de adressen. |
| **Agents alleen via https** | Een agent via gewone http wordt geweigerd; via het reserve-adres mag http wel, met een waarschuwing. Aanzetten kan pas als geen agent meer via http komt. |
| **Alleen agents met een eigen sleutel** | Een agent met alleen een token wordt geweigerd. Koppelen met een koppelcode kan altijd. |

Uitzetten van vastzetten of het IP-slot vraagt om je wachtwoord.

- **Koppelen:** in de Agent Manager → **Koppelcode maken**. De code werkt één keer en 15 minuten. Zie
  [Linux-agent](05-linux-agent.md).
- **Alle agents opruimen…** wist oude tokens en de algemene sleutel, en laat de agents opnieuw installeren met een
  reservekopie.
- De **Algemene sleutel** (onder *Geavanceerd*) is alleen nog voor heel oude agents (1.49.x). Heb je die niet meer, ruim
  hem dan op.

### Active, Standby en een tweede route

Agents kunnen RzSense via https bereiken: via je reverse proxy met een geldig certificaat, of rechtstreeks via
`https://<IP van RzSense>` met het vastgezette eigen certificaat (zonder proxy en zonder iets in de trust store van de
server).

1. Klik op **Alle agents naar een ander adres…** (of per agent bij *Adres van RzSense → Wijzigen* in de Agent Manager).
2. Kies bij **Active** het adres van de Active uit de lijst (IP-adressen, DNS-namen, je beheeradres), of vul
   zelf iets in en klik **Testen**. Onder elk adres zie je wat er staat: het eigen certificaat van RzSense, een geldig
   certificaat, http, een onbekend certificaat (dan weigert RzSense) of *niet bereikbaar*.
3. Onder **Geavanceerd: tweede route naar de Active** kies je eventueel een tweede weg naar dezelfde Active.
4. Is er een Standby-RzSense gekoppeld, dan staat er ook **Standby**: het adres van de Standby. Dat geldt voor
   alle agents (hetzelfde veld als *Adres voor de agents* bij de Standby; leeg = automatisch).
5. De agent krijgt het adres versleuteld en **test het eerst**. Lukt het niet, dan blijft het oude adres en zie je de
   reden. In de kolom **Verbinding** staat daarna *Overgestapt naar …*.

**Advies:** rechtstreeks `https://<IP van RzSense>` bij Active, en je beheeradres (via de DNS-rewrite naar je
proxy) als tweede route. Dan hangen de agents niet af van je proxy en AdGuard. Agents buiten je netwerk (zoals een VPS) laat
je op het externe adres. Komen alle agents via https binnen, dan stelt *Status* voor om **Agents alleen via https** aan
te zetten.

Is de Active via het gewone adres niet bereikbaar (geen verbinding, time-out, certificaatfout, 502/503/504), dan
stuurt de agent zijn rapport via de tweede route. RzSense meldt dat pas na 5 minuten, in één melding voor alle agents samen. Een korte
onderbreking geeft dus geen meldingen.

Mislukt de overstap met *nieuw IP-adres* (je publieke IP)? Dan wijst de naam op die server niet naar je proxy en gaat
het verkeer via je router naar buiten en weer binnen. Los het op in de DNS van die server, niet met *Toestaan*:

- **AdGuard Home:** staat de server bij *Clientinstellingen* zonder globale instelling, zet dan *Domeinen blokkeren
  d.m.v. filters en host-bestanden* aan, en wis de DNS-cache.
- **Linux:** `getent hosts <naam>` moet het LAN-IP van de proxy geven; kijk anders in `/etc/resolv.conf` en `/etc/hosts`.
- **Home Assistant:** `nslookup <naam>` in de Terminal-add-on; eventueel `ha dns options --fallback=false` en
  `ha dns restart`.

Klik daarna op **↺** bij de server en doe de overstap opnieuw.

### Servers buiten je lokale netwerk (intern of extern)

RzSense weet of een server binnen of buiten je netwerk staat: valt het IP-adres waarmee de agent rapporteert niet in
*Lokale netwerken* (*Instellingen → Toegang tot RzSense → Inloggen*), dan staat hij **buiten**. Zo'n server kan je
lokale adres (bv. `https://192.168.2.207`) niet bereiken en hoort het **externe adres** te gebruiken: de **Externe URL**
(*Instellingen → Systeem → Database en server → Server*), en is die leeg, je beheeradres.

- **Installeren:** in de installatievensters (*Koppelcode maken* in de Agent Manager, de proef met de Go-agent en een
  relay) staat een schakelaar **🏠 Intern / 🌐 Extern**. De commando's gebruiken het adres van de gekozen kant. RzSense
  kiest zelf: met een bekend IP-adres van de server (waarmee de agent rapporteerde, of het adres dat je bij de server
  invulde) telt dat; voor een nieuwe server telt waar jij RzSense nu opent. Naast de schakelaar staat waarom, en
  *zelf gekozen* als je de andere kant koos. Is er geen extern adres, dan zie je een waarschuwing.
- **Bestaande agents:** staat een server buiten je netwerk en gebruikt hij nog niet het externe adres, dan zie je in de
  Agent Manager bij *Adres van RzSense* een advies met de knop **🌐 Overzetten naar het externe adres**. De agent test het
  nieuwe adres eerst; het huidige adres blijft zijn reserve-adres. RzSense zet nooit zelf over.
- **Standby-RzSense:** vul bij *Adres voor de agents* ook het **Extern adres (voor agents buiten je lokale netwerk)** in.
  Agents buiten je netwerk krijgen dan dat adres van de Standby, de andere het gewone.

### Het certificaat voor de agents

Met **Certificaat bekijken** op dezelfde kaart zie je welk certificaat de agents gebruiken, de vingerafdruk die ze
vastzetten, en per agent of hij het huidige certificaat al kent.

- **Downloaden (.crt)** (met je wachtwoord): zet het in je browser of systeem als vertrouwd. Dan geeft ook de nooddeur
  geen waarschuwing meer.
- **Vernieuwen** (met je wachtwoord): een nieuw certificaat met een nieuwe sleutel, 2 jaar geldig, met de hostnaam, alle
  IP-adressen, het beheeradres en de Basis-URL (extra namen vul je zelf aan). Het oude blijft als reservekopie staan; gaat
  er iets mis, dan wordt het teruggezet.
- Zijn er agents die het certificaat vastzetten, dan gaat vernieuwen **in twee stappen**: RzSense zet het nieuwe eerst
  klaar en geeft de agents de nieuwe vingerafdruk. Zodra ze die allemaal hebben (uiterlijk na 7 dagen) gaat RzSense het
  nieuwe gebruiken. Met **Nu wisselen** of *Meteen wisselen* sla je het wachten over. Geen enkele agent weigert zo het
  certificaat, en je hoeft niets opnieuw te koppelen.

RzSense controleert dit certificaat ook elke dag (info 14 dagen voor het verloopt, warning als het verlopen is). Wil je
een certificaat van je eigen PKI, zie *RzPKI: certificaten van je eigen PKI* hierboven.

Het vernieuwen doet de hulpdienst als root. Zonder hulpdienst, in de terminal:

```bash
sudo php /var/www/rzmon/install/install.php --renew-cert             # klaarzetten (met vastgezette agents)
sudo php /var/www/rzmon/install/install.php --renew-cert --activate  # het klaargezette gaan gebruiken
sudo php /var/www/rzmon/install/install.php --renew-cert --now       # meteen een nieuw certificaat
```

In de **container** staat het eigen certificaat op de nooddeur (`RZMON_DOOR_PORT`, standaard 8443); vernieuwen gaat daar
met dezelfde knop, zonder hulpdienst. Bij het opstarten maakt de container alleen zelf een nieuw certificaat als het
ontbreekt, of binnen 30 dagen verloopt en geen agent het vastzet. Met een Standby zie *Eén certificaat voor beide*.

Dit werkt met de virtuele host van het installatiescript (`/etc/httpd/conf.d/rzmon.conf`). Bij een andere opstelling
zet je de paden in `config.php`: `'ssl_cert' => '/pad/naar/cert.crt', 'ssl_key' => '/pad/naar/cert.key'`.

## Back-up en herstel

Belangrijk zijn alleen de **database** en **`config.php`**. RzSense maakt daar zelf back-ups van op *Instellingen →
Systeem → Back-up* (alleen beheerders).

### Instellen

| Instelling | Uitleg |
|---|---|
| **Automatisch** | Uit (standaard), elke dag, elke week (op een dag die je kiest) of elke maand (de 1e). |
| **Om** | Standaard 03:15. Stond de server toen uit, dan volgt de back-up zodra cron weer draait. |
| **Bewaren** | Zoveel automatische back-ups blijven staan, standaard 7. |
| **Handmatige bewaren** | Zoveel back-ups die je met *Nu back-up maken* maakte blijven staan; **0 = alles bewaren** (standaard). |
| **Meethistorie meenemen** | Met de meetresultaten achter de grafieken (standaard aan). Uit geeft een veel kleinere zip. |
| **Zip-wachtwoord** | Versleutelt `database.sql` en `config.php` met AES-256 (minstens 8 tekens). Zonder wachtwoord krijg je een waarschuwing. |

> Bewaar het zip-wachtwoord goed, bijvoorbeeld in je wachtwoordmanager. Zonder is de back-up onbruikbaar. Een
> versleutelde zip open je met 7-Zip; de ingebouwde zip van Windows en macOS kan geen AES.

Mislukt een automatische back-up (schijf vol, map niet schrijfbaar …), dan krijg je één melding. RzSense probeert het
elk uur opnieuw en meldt het als het weer lukt.

### Wat zit er in de zip?

- `database.sql`: alle tabellen (servers, checks, instellingen, gebruikers, API-sleutels, meldingen en eventueel de
  meethistorie);
- `config.php`: met het databasewachtwoord;
- `info.txt`: versie, datum, server en het aantal rijen per tabel (niet versleuteld, geen geheimen).

RzSense heeft daarvoor alleen de PHP-extensie **zip** nodig (`php-zip`), geen `mysqldump`.

### De back-upmap

Standaard staan de back-ups in `/var/lib/rzmon/backups`, buiten de webmap. Bovenaan de kaart zie je de map, wat voor
schijf het is (netwerk, eigen schijf of systeemschijf) en hoeveel er vrij is. Met **Wijzigen** kies je een andere map:

1. Vul de map in en klik **Testen**: je ziet de schijf, de vrije ruimte en of RzSense er kan schrijven. Systeemmappen en
   mappen direct onder `/` worden geweigerd.
2. **Opslaan** gaat via de hulpdienst: die maakt de map, zet de rechten en SELinux goed en past `config.php` aan. Met
   **Bestaande back-ups meeverhuizen** gaan je huidige back-ups mee.

Een **NFS- of SMB-share** koppel je eerst zelf op de server, bijvoorbeeld in `/etc/fstab`:

```
nas.thuis:/mnt/tank/backup  /mnt/nas  nfs4  defaults,_netdev,nofail  0 0
```

Kies daarna een map in de share, zoals `/mnt/nas/rzsense`. RzSense controleert vóór elke back-up of de share gekoppeld
is. Is de NAS weg, dan maakt hij geen back-up (en schrijft hij dus niet ongemerkt naar de systeemschijf) en krijg je een
melding. Met **root_squash** (gebruikelijk op TrueNAS en Synology) maak je de map op de NAS zelf aan en geef je de
webservergebruiker (`apache`) schrijfrechten.

Zonder hulpdienst kan het ook met de hand in `config.php`: `'backup_dir' => '/mnt/nas/rzsense'` (en bij een
netwerkschijf `'backup_mount' => '/mnt/nas'`).

### Opruimen en ruimte

- RzSense ruimt op vóór elke back-up en elke dag.
- Van de veiligheidsback-ups (vóór herstel) blijven de laatste 3, van de back-ups vóór een update de laatste 5.
  Geüploade en handmatige back-ups worden nooit vanzelf weggehaald (behalve via *Handmatige bewaren*).
- Is er te weinig ruimte, dan haalt RzSense eerst de oudste automatische, update- en herstelback-ups weg. Is er dan nog
  te weinig, dan stopt de back-up met een duidelijke melding.

> Bewaar af en toe een kopie buiten de server: download een zip en zet hem op je NAS of in de cloud. Een back-up op
> dezelfde schijf helpt niet als die schijf stukgaat.

### Knoppen

- **Nu back-up maken:** meteen een back-up, met de opgeslagen instellingen.
- **Downloaden:** de zip bevat `config.php`, dus je bevestigt eerst met je wachtwoord (op je LAN zonder inloggen typ je
  `DOWNLOADEN`). Daarna kun je 10 minuten downloaden zonder opnieuw te bevestigen.
- **Zip uploaden:** een zip van je computer terugzetten, ook van een andere server. Tot 2 GB; de upload-limiet van PHP
  maakt niet uit.
- **↺ Terugzetten** en **🗑 Verwijderen**.

### Terugzetten

1. Klik op **↺** bij de back-up en bevestig met je wachtwoord (op je LAN zonder inloggen: `HERSTELLEN`). Heeft de zip een
   ander wachtwoord dan het ingestelde, vul dat dan in.
2. RzSense maakt eerst een **veiligheidsback-up** van de huidige toestand (*voor herstel* in de lijst).
3. Daarna wordt de database teruggezet. Mislukt dat halverwege, dan zet RzSense de veiligheidsback-up terug: alles of
   niets.

**Goed om te weten**

- Het back-upschema en het zip-wachtwoord blijven zoals ze nu zijn.
- **De toegang van deze server blijft staan** als die al ingericht is: het beheeradres, *Beheer alleen via https*,
  certificaten en Let's Encrypt, de lokale netwerken en proxy's, en de Standby-koppeling. Zo wordt een Standby nooit per
  ongeluk een kopie van de Active die naar het adres van de Active doorstuurt. Gaat RzSense naar een nieuwe machine
  (verhuizen), zet dan **Toch de toegang uit de back-up overnemen** aan. Op een nieuwe, lege server gaat alles vanzelf
  mee. In de terminal: `install.php --restore <zip> --met-toegang`.
- Gebruikers en wachtwoorden worden die uit de back-up; misschien moet je opnieuw inloggen.
- Een back-up van een oudere versie kan gewoon; de tabellen worden daarna bijgewerkt.
- Een gewijzigde of afgebroken `database.sql` wordt geweigerd.
- `config.php` wordt via de webpagina niet teruggezet; op dezelfde server is dat ook niet nodig.

### In de terminal en naar een nieuwe server

```bash
sudo php /var/www/rzmon/install/install.php --backup                 # back-up maken (--zonder-historie kan ook)
sudo php /var/www/rzmon/install/install.php --list-backups           # lijst
sudo php /var/www/rzmon/install/install.php --restore /pad/naar/rzmon-backup-….zip
```

**Naar een nieuwe server** (bijvoorbeeld na een crash):

1. Installeer RzSense (zie [Installatie](01-installatie.md)), of zet alleen de bestanden en MariaDB klaar.
2. Zet de zip op de server en voer uit:
   ```bash
   sudo php /var/www/rzmon/install/install.php --restore /root/rzmon-backup-….zip --with-config
   ```
   Je wordt om het zip-wachtwoord gevraagd (of geef `--password=…` mee).
3. RzSense zet `config.php` terug, maakt de database en de databasegebruiker aan met het wachtwoord uit de back-up, en
   zet de database terug. Staat er nog geen `config.php` op de server, dan gebeurt dit ook zonder `--with-config`.

Uit veiligheid wordt een `config.php` met programmacode erin niet teruggezet, alleen gewone instellingen.

## Standby-RzSense

Een Standby is een tweede RzSense, het liefst op een andere machine (bijvoorbeeld als container), die een kopie bijhoudt
van je Active. Valt de Active weg, dan neemt de Standby het werk vanzelf over, en geeft het daarna weer terug.

### Koppelen

1. Installeer RzSense een tweede keer, bijvoorbeeld als container (zie [Installatie](01-installatie.md)), en log in.
2. Op de **Active**: *Instellingen → Systeem → Standby-RzSense* → **Koppelcode maken** (met je wachtwoord). De code
   werkt één keer en 1 uur.
3. Op de **Standby**, op dezelfde pagina: vul het adres van de Active in (bijvoorbeeld je beheeradres) en de code,
   en klik **Koppelen als Standby**.
4. Binnen een paar minuten komt de eerste volledige kopie binnen. Daarna log je op de Standby in met je account van de
   Active.

### In één oogopslag

Zodra een Standby gekoppeld is, zie je op **beide** RzSense-servers hoe het ervoor staat:

- **Chip in de bovenbalk** (op elke pagina): 🟢 *Active actief · Standby klaar*, 🟠 *Standby actief* (de Standby doet
  het werk) of 🔴 *Standby loopt achter*. Op een telefoon is het alleen een gekleurd rondje. Klik erop voor het dashboard.
- **Blokje op het dashboard** (*Active en Standby*): beide servers met welke actief is en wanneer de andere het
  laatst gezien is, de laatste kopie en de laatste volledige kopie, of de versies gelijk zijn, hoeveel agents de Standby
  kennen, en wat er aandacht nodig heeft.
- **Let op** (oranje): 10 minuten geen contact tussen de twee, of een andere versie (behalve als de Standby keurig volgt,
  zie hieronder). **Loopt achter** (rood): een uur geen kopie. Dan krijg je ook een melding *Standby-RzSense loopt
  achter*, en *loopt weer bij* als het weer goed is.

### De Standby werkt zich vanzelf bij

Werk je de Active bij (met de knop, automatisch 's nachts of met een nieuwe image), dan werkt de Standby zich bij
naar **precies dezelfde versie**. Ook terug naar een oudere versie volgt hij.

- **Niet tegelijk.** De Standby wacht tot de Active een tijd goed draait op de nieuwe versie, standaard
  **30 minuten**. Gaat de nieuwe versie op de Active mis, dan heb je zo nog de Standby op de oude. Tot die tijd
  houdt de Standby zijn laatste kopie.
- **Instellen** op de Active bij *Instellingen → Systeem → Bijwerken*: **Standby-node ook bijwerken** (standaard
  aan) en **Wachten**: meteen, na 30 minuten, na 2 uur of na 1 dag.
- **Elke manier van installeren:**
  - met git (install-rocky.sh): de Standby werkt zichzelf bij via de hulpdienst, net als met de knop;
  - in een container: de **agent op de server van de Standby** doet het (zie
    [Een container bijwerken](01-installatie.md#een-container-bijwerken)). Zet daarvoor een agent op die server en koppel
    hem aan de Active;
  - zonder hulpdienst of agent: de Standby zegt dat hij het niet zelf kan, met het commando erbij.
- Op de kaart **Standby-RzSense** zie je bij *Bijwerken* hoe de Standby bijgewerkt wordt en wat hij doet: wachten tot
  hoe laat, bezig, of waarom het niet lukt. Lukt het een uur na de wachttijd nog niet, dan krijg je een melding
  *Standby-RzSense is niet bijgewerkt* (van de Active; de Standby zelf meldt niets).

### Hoe het bijhouden werkt

- De Standby vraagt elke minuut aan de Active hoe het gaat. De Active hoeft de Standby dus niet te kunnen
  bereiken.
- **Elke 15 minuten** komt er een kleine kopie: servers, checks, agentsleutels, instellingen (ook de meldkanalen) en
  gebruikers. **Elke nacht om 3 uur** een volledige kopie, met de geschiedenis.
- De Standby haalt de kopieën rustig op en controleert elke kopie voordat hij hem terugzet.
- Is de **kleine kopie ouder dan een uur**, dan staat hij op de Standby rood, met de reden. Meestal is dat een van deze:
  - de Standby heeft een oudere versie dan de Active: hij haalt pas weer kopieën op als hij bijgewerkt is;
  - er is geen contact met de Active (de fout staat eronder);
  - het terugzetten mislukte;
  - de Active maakt geen nieuwe kleine kopie (kijk op de Active bij de kaart *Standby-RzSense*).
- Maakt de **Active** al een tijd geen kleine kopie, dan zegt zijn kaart waarom: de Standby is langer dan een dag niet
  langs geweest, de vorige kopie is nog bezig, of de cron komt er niet aan toe. Kijk in dat laatste geval bij
  *Instellingen → Systeem → Prestaties en fouten → Duur van een ronde*, of probeer **Nu een kleine kopie maken**. Een
  kopie die mislukt, staat als rode fout op de kaart.
- Lukt het contact met de Active niet, dan staat de fout op de kaart met de tijd en wat hij betekent. **HTTP 502**
  betekent bijvoorbeeld dat de reverse proxy vóór de Active wel bereikbaar is, maar RzSense erachter niet. Vaak is de
  container van RzSense dan herstart en heeft hij een nieuw intern adres: herstart de proxy (bv. SWAG). **HTTP 504**:
  de proxy wachtte te lang op RzSense (de Active is overbelast of hangt).
- Van de Standby zelf blijven: sessies, onthouden apparaten en passkeys, en de instellingen voor zijn eigen adres,
  proxy, https, Let's Encrypt, toegang van buiten, back-ups en updates.
- Een Standby in stand-by doet verder niets: geen checks, meldingen of rapporten. Bovenaan staat *Dit is de Standby van
  …*.
- **Een Standby verstuurt nooit een melding**, via geen enkel kanaal: een Standby in stand-by, en ook een
  Active die het werk met de hand heeft overgedragen. Dat geldt ook voor wat er op die node zelf gebeurt (iemand
  logt in, een blokkade, een toegangsaanvraag, het certificaat). Zulke meldingen staan wel op zijn pagina Meldingen, met
  *Standby: de Active verstuurt de meldingen*. De melding *Active is terug* bij het teruggeven komt wel.
  Wat je zelf met een knop doet (een testbericht 🧪, *wachtwoord vergeten*, de noodlink), werkt ook op een Standby.
  Zodra de Standby het werk overneemt, verstuurt hij alles via alle kanalen.

### Een Standby buiten je netwerk

Staat de Standby ergens anders (bijvoorbeeld bij een hoster of in een ander netwerk), dan komen je agents daar binnen
via het **publieke adres van je eigen netwerk**, niet via hun eigen adres. Het IP-slot van de agents zou ze dan weigeren.
Geef daarom op welke adressen van jou zijn:

1. Op de **Active**: *Instellingen → Systeem → Standby-RzSense* → **Publieke adressen van je netwerk**.
2. Zet er één per regel in:
   - een **IP-adres**, bijvoorbeeld `203.0.113.10`;
   - een **netwerk**, bijvoorbeeld `203.0.113.0/29` (als je provider je een reeks geeft);
   - een **DDNS-naam**, bijvoorbeeld `thuis.example.nl`. Wisselt je IP-adres, dan gaat de naam vanzelf mee: de Standby
     zoekt hem elke 5 minuten opnieuw op. Achter elke naam zie je naar welk adres hij nu wijst.
   Staat je beheeradres nog niet in de lijst, dan kun je het met één klik toevoegen. Het veld slaat zichzelf op.
3. De lijst gaat bij elk contact (elke minuut) naar de Standby. Op de Standby zie je op de kaart wat hij toelaat.
   Geeft een naam op de Active een adres in je eigen netwerk (bijvoorbeeld `192.168.2.204`, omdat je eigen DNS dat
   zo regelt), dan staat dat erbij: de Standby zoekt de naam zelf op en krijgt meestal het publieke adres. Zet je
   publieke IP-adres er voor de zekerheid ook bij.
4. Weigert de Standby toch een agent, dan staat in de melding *Onbevoegde verbinding* dat je het adres hier kunt
   toevoegen. Klik op de Standby niet op *Toestaan*: dat zet het publieke adres vast bij die ene server.

Goed om te weten:

- **Alleen de Standby** gebruikt de lijst. De Active blijft van elke agent zijn eigen adres eisen.
- Het geldt alleen voor agents die al gekoppeld zijn: een agent blijft zijn eigen sleutel nodig hebben. Een onbekende
  agent komt er niet mee binnen.
- **Agents achter een relay** hebben dit niet nodig: de relay geeft hun eigen adres ondertekend door, en stuurt zelf
  door naar de Standby als de Active weg is (zie [Netwerken en relays](05-linux-agent.md#netwerken-en-relays)).
- **Staat er een reverse proxy vóór de Standby**, stel die dan op de **Standby** in bij *Instellingen → Toegang tot RzSense → Inloggen → Geavanceerd: reverse proxy* (**Reverse proxy IP's**) als
  vertrouwde proxy. Anders ziet de Standby het adres van de proxy in plaats van dat van je netwerk.
- Weigert de Standby toch een agent, dan zie je de reden op de Active in de Agent Manager (met *Standby:* ervoor) en in
  het log van de agent.

### De Standby is alleen-lezen

Alles staat ingesteld vanuit de Active. Op de Standby kun je servers, checks en instellingen niet wijzigen: RzSense
weigert dat met *Alleen-lezen: dit is de Standby*, en in *Instellingen* zijn die kaarten grijs. Wél op de Standby:

- **de eigen instellingen**: het beheeradres, certificaten, https en Let's Encrypt, de lokale netwerken en proxy's
  (*Inloggen*), de apparaten die je op de Standby zelf toestaat, back-ups, updates en de kaart *Standby-RzSense* zelf.
  Deze blijven ook staan als er een back-up van de Active wordt teruggezet;
- wat **van de Active komt**, ook binnen die kaarten: de gebruikers, blokkeren na mislukte pogingen en automatisch
  uitloggen (*Inloggen*), de schakelaars van *Beheer van buiten*, en *2FA verplicht van buiten* (*Https*). Die velden
  staan op de Standby grijs;
  staat op de Standby het beheeradres van de Active (bijvoorbeeld na het terugzetten van een back-up van de
  Active), dan negeert de Standby dat adres en verdwijnt het bij de volgende kopie. Geef de Standby een eigen
  adres, bijvoorbeeld `https://standby.jouwdomein.nl`;
- **e-mail en meldkanalen**, als je bij *Instellingen → Systeem → Standby-RzSense* (op de Standby) **Eigen instelling op
  de Standby** aanzet. Dan stel je ze op de Standby in en worden ze niet overschreven. Uit: ze volgen de Active;
- **storingen bevestigen en onderhoud**, en je eigen sessies, apparaten en passkeys;
- als de Standby **het werk heeft overgenomen**, ook bedienen: IDS-incidenten afhandelen en IP's blokkeren. Wat je dan
  doet, gaat bij het teruggeven mee naar de Active.

### Toegestane apparaten op de Standby

Gebruik je *Onzichtbaar van buiten* met toegestane apparaten, dan mogen **dezelfde apparaten ook op de Standby**. De
lijst toegestane apparaten komt met de kopie mee (alleen de vingerafdruk van de sleutel, nooit de sleutel zelf), en
een apparaat dat je op de Active intrekt, verdwijnt ook van de Standby. Een apparaat dat je op de Standby zelf
toestaat, blijft daar staan.

Daarvoor moet je browser het apparaat-cookie ook naar de Standby sturen. Met een gekoppelde Standby zet RzSense dat
cookie daarom voor het domein dat beide delen: bij `rzmon.jouwdomein.nl` en `standby.jouwdomein.nl` is dat
`jouwdomein.nl`. Een apparaat krijgt dat nieuwe cookie vanzelf bij zijn volgende bezoek aan de Active (via https);
daarna komt het ook op de Standby binnen, ook als de Active plat ligt.

Goed om te weten:

- Dit werkt alleen als beide een naam onder hetzelfde domein hebben, niet met een IP-adres.
- Het cookie gaat dan ook naar je andere subdomeinen (zoals `ha.jouwdomein.nl`). Wie het daar zou onderscheppen, komt
  alleen langs de apparaat-controle: wachtwoord en 2FA blijven altijd nodig.
- *Onthoud mij* en passkeys gaan niet mee: op de Standby log je met je wachtwoord en 2FA in.

### Wie mag op de Standby inloggen

Standaard niemand. Op de **Active** zet je bij *Instellingen → Toegang tot RzSense → Gebruikers* per account **🛟** aan (*Mag
inloggen op de Standby*); dat komt mee met de kopie. Wie de koppelcode maakt, krijgt het vinkje vanzelf. Heeft geen
enkele beheerder het, dan waarschuwt de kaart *Standby-RzSense* op de Active.

- Inloggen zonder account op je lokale netwerk werkt op de Standby niet.
- **Noodgeval** (de Active is weg en niemand heeft het vinkje): op de Standby-server zelf
  `sudo -u apache php /var/www/rzmon/install/install.php --Standby-login <gebruiker>` (bij een container: in de container).
  Dat blijft staan bij een kopie; met `--off` erachter haal je het weer weg. Op de kaart *Standby-RzSense* staat het bij
  *Noodtoegang*.
- Heeft de Standby een oudere versie dan de Active, dan zet hij niets terug tot hij is bijgewerkt.

### Overnemen en teruggeven

#### De hartslag

Op de pagina *Instellingen → Systeem → Standby-RzSense* staat op beide servers de kaart **💓 Hartslag**. De Standby
vraagt de Active **elke minuut** of hij er nog is, los van het ophalen van kopieën (dat kan minuten duren). Op de Standby
zie je zijn eigen pogingen, op de Active wat er binnenkomt.

- **De hartmonitor (laatste uur):** een lijn zoals op een hartmonitor, met een piek per minuut dat de Active antwoordde.
  Hoe hoger de piek, hoe trager het antwoord (de stippellijn is 100 ms). Komt er geen antwoord, dan loopt de lijn plat
  en rood. Komt er een nieuwe hartslag binnen terwijl je kijkt, dan schuift de lijn op, tekent de nieuwe piek zich en
  klopt het hartje. Op de Active is elke piek een minuut dat de Standby zich meldde.
- **De ring ernaast** telt af. Normaal: groen, tot de volgende controle. Antwoordt de Active niet: oranje, hoe lang al
  en hoe lang nog tot de overnametijd, en of een agent de Active ook mist. Na een overname: blauw, hoe lang de Active al
  aan één stuk antwoordt tot het teruggeven. Op de Active telt de ring af tot de Standby zich weer meldt, en kleurt hij
  oranje als de Standby te laat is.
- **Laatste 24 uur, per kwartier:** groen = antwoord, oranje = soms gemist, rood = geen antwoord (op de Active: niets
  ontvangen), grijs = geen gegevens. Wijs een blokje aan voor de details. Daaronder het aantal minuten met antwoord, de
  gemiddelde en traagste responstijd, en wanneer hij het laatst gemist werd en waarom.
- **Gesprekslog (laatste 60 minuten):** elke vraag met het antwoord (*Standby → Active: ben je er? ✔ ja · 42 ms* of
  *✕ geen antwoord*), de agents die aanklopten, de waarschuwing en de overname. De laatste 4 regels staan open; de rest
  van het uur klap je uit met *Nog … van het laatste uur*. Het hele log klap je in als je het niet nodig hebt.
- **De stappen naar overnemen** (op de Standby): *Active bereikbaar?*, *Lang genoeg onbereikbaar?* (met een balk tot de
  overnametijd), *Bereikt een agent de Active ook niet?* en *Overnemen*. Na een overname zie je hoe lang de Active al aan
  één stuk antwoordt, tot het teruggeven.
- **Agents die hier aanklopten**: agents die de Active niet bereikten en hun rapport naar de Standby stuurden. Was de
  hartslag toen groen, dan zit het probleem tussen die agent en de Active, niet bij de Active zelf.
- **Vroege waarschuwing:** antwoordt de Active **2 minuten** niet, dan krijg je meteen *Active reageert niet* en kleurt
  de chip bovenaan oranje, ook als er (nog) niets wordt overgenomen. Antwoordt hij weer, dan krijg je *Active reageert
  weer*. De Active waarschuwt als de Standby zich 5 minuten niet meldt.
- De kaart werkt zichzelf elke 20 seconden bij; de ring telt per seconde. Staat bij je systeem *minder beweging* aan,
  dan beweegt er niets. De hartslag wordt 25 uur bewaard, op elke server apart.


- **Adres voor de agents:** de Active geeft zijn agents het adres van de Standby versleuteld mee. Laat je het veld
  leeg, dan kiest RzSense zelf: het adres dat de Standby meldt als agents dat kunnen controleren, en anders https op het
  IP-adres van de Standby met het gedeelde certificaat (zie hieronder). Bij *Adres voor de agents* kies je ook zelf een
  ander. Op de pagina zie je hoeveel agents de Standby al kennen. Hiervoor is agent 1.111.0 of nieuwer nodig, of de
  Go-agent 0.38.0 (Linux) of 0.6.0 (Windows).
- **Extern adres (voor agents buiten je lokale netwerk):** het adres van de Standby voor agents waarvan het IP-adres
  niet bij *Lokale netwerken* staat (zie *Servers buiten je lokale netwerk*). Leeg = alle agents krijgen hetzelfde adres.
  Is het hetzelfde als *Adres voor de agents*, dan doet het niets extra; RzSense zegt dat dan. Tip: zet bij *Adres voor
  de agents* het lokale adres van de Standby (bijvoorbeeld `https://192.168.1.11:9444`) en hier het adres van buiten.
  Dan vinden de agents in je netwerk de Standby ook als internet of de DNS van buiten weg is, en juist dan heb je hem
  nodig.
- Een agent probeert de Standby alleen als hij de Active én zijn tweede route niet bereikt, en pas na een
  aantal **mislukte rapporten achter elkaar** (bij *Adres voor de agents*: *Overstappen na … mislukte rapporten*, 1 tot
  10, standaard 3). Tot dan bewaart de agent zijn metingen en stuurt hij ze later mee.
- **Altijd maar één Active.** De Standby neemt pas iets aan als hij het werk heeft overgenomen; in stand-by zegt hij
  "nog niet" en bewaart de agent zijn metingen. Heeft de Standby overgenomen, dan gaan de rapporten en logs daarheen,
  zonder eerst de Active te proberen. Zolang de Standby actief is, neemt de Active zelf niets aan en verstuurt
  hij geen meldingen, ook als hij weer bereikbaar is. Zegt de Standby dat hij weer stand-by is, dan is dat voor de agent
  het seintje om terug te gaan. Per server kun je het aantal overschrijven met `RESERVE_AFTER=` in de instellingen van de agent, en een
  eigen adres zetten met `MONITOR_URL_RESERVE=`.
- In de **Agent Manager** staat bij *Verbinding* per agent de **Standby**: 🛟 met het adres van de Standby, na
  hoeveel mislukte rapporten hij overstapt, hoeveel het er nu zijn, en of het laatste rapport via de Standby ging. Zie je
  geen 🛟, dan kent de agent de Standby nog niet. Doet de Standby het werk, dan staat er *de Standby is nu de
  Active*.
- De Standby **neemt over** als hij de Active zelf al een aantal minuten niet bereikt (bij *Adres voor de agents*:
  *Overnemen na … minuten zonder Active*, 1 tot 30, standaard 5) én er een echt rapport van een
  bekende agent binnenkomt. Zo werken er nooit twee tegelijk. Je krijgt de melding *Standby-RzSense heeft het werk
  overgenomen* en bovenaan staat een oranje balk.
- Een actieve Standby verandert niets aan de agents: geen nieuwe sleutels, adressen of updates.
- Bereikt de Standby de Active **tien minuten achter elkaar**, dan gaat hij terug naar stand-by (*Active is
  terug*), laat dat meteen aan de Active weten en stuurt de agents terug. Een actieve Standby probeert de Active elke
  minuut, ook als zijn checks langer duren.
- Zolang de Standby het werk doet, **neemt de Active geen rapporten aan**. Pas als de Standby zegt dat hij weer stand-by
  is, of een kwartier niets van zich laat horen, doet de Active het werk weer.
- **In de zijbalk** (op een telefoon in de bovenbalk) staan twee logootjes met hun naam: groen met een **A** is
  **Active**, de server die het werk doet; paars met een **S** is **Standby**. De namen volgen het werk: neemt de
  Standby het over, dan heet die server vanaf dat moment Active en de andere Standby. Welke server het is, zie je aan
  het adres. Een streepje onder de naam = de server waar je nu op kijkt. Een gekleurde rand betekent dat er iets
  aandacht nodig heeft (zie de tooltip).
- **Op het dashboard** staat de kaart *Active en Standby*: per server het logootje, de naam, *Deze* bij de server waar
  je op kijkt, het adres en wanneer hij het laatst gezien is; ertussen hoe oud de laatste kopie is, en eronder de
  laatste en volledige kopie, de versies, hoeveel agents de Standby kennen en na hoeveel mislukte rapporten ze
  overstappen.
- De **geschiedenis van die periode** (metingen, statuswisselingen, meldingen, EDR- en SSH-gebeurtenissen en geweigerde
  agentrapporten) gaat daarna
  vanzelf terug naar de Active, in delen van één per minuut. Dubbele rijen ontstaan niet. Bij een lange periode kan
  dat een uur of twee duren; op beide pagina's zie je de voortgang. Aan het eind krijg je *Geschiedenis van de Standby is
  terug*.
- **Weigerde de Standby een agent** (bijvoorbeeld *nieuw IP-adres* omdat de agent de Standby via een extern adres
  bereikt), dan zie je de reden op de Active in de Agent Manager met *Standby:* ervoor, en in het log van de agent zelf
  (*De Standby weigert dit rapport: …*). Ook de regel *Geen contact met RzSense van … tot …* in het Logboek noemt dan
  de reden. Gebruik bij **Adres voor de agents** het lokale adres van de Standby, dan komen je agents met hun eigen
  IP-adres binnen.

### Eén certificaat voor beide (zonder reverse proxy)

Agents controleren het eigen certificaat van RzSense aan de vingerafdruk van de sleutel. Daarom gebruiken de Active
en de Standby standaard **hetzelfde eigen certificaat**:

- De Active zet de namen en IP-adressen van de Standby erbij in zijn eigen certificaat (*Certificaat voor de
  agents*). Ontbreken ze, dan maakt hij vanzelf een nieuw certificaat, in twee stappen als er agents met een vastgezet
  certificaat zijn, zodat er geen enkele agent buiten de deur komt te staan.
- Certificaat en sleutel gaan versleuteld mee naar de Standby, die ze in zijn webserver zet: Apache op een gewone
  installatie (via de hulpdienst), of nginx op de nooddeur in de container. Wordt het certificaat op de Active
  vernieuwd, dan volgt de Standby vanzelf.
- Zo vertrouwen de agents de Standby meteen op `https://<IP-adres van de Standby>` (in de container met de poort van de
  nooddeur, standaard `:8443`), **zonder reverse proxy** en zonder Let's Encrypt.
- Op de kaart *Standby-RzSense* staat bij **Certificaat** hoe het ervoor staat, op beide servers. Kan RzSense het niet
  zelf doen (geen hulpdienst), dan staat daar het commando voor de terminal: `--renew-cert --share` op de Active,
  `--renew-cert --shared` op de Standby.
- Liever een eigen certificaat op de Standby? Zet op de **Standby** *Het certificaat van de Active gebruiken* uit;
  hij maakt dan weer een eigen. Agents krijgen het adres van de Standby dan alleen als het een geldig certificaat heeft.
- **Let's Encrypt** voor een eigen naam kan op de Standby daarnaast gewoon (*Toegang tot RzSense → Let's Encrypt*): dat
  certificaat is voor die naam, het gedeelde blijft voor het IP-adres.
- De sleutel staat zo op twee machines. Dat voegt weinig toe: de Standby heeft al een volledige kopie van de database,
  met de sleutels van alle agents. Je browser blijft het eigen certificaat een waarschuwing geven; voor het beheer via
  een naam is Let's Encrypt de nette weg.

### Met de hand overdragen (gepland onderhoud)

Wil je de Active bijwerken, herstarten of verhuizen, dan draag je het werk vooraf over:

1. Op de **Active**: *Instellingen → Systeem → Standby-RzSense* → **🛟 Overdragen aan de Standby** (bevestig met
   *OVERNEMEN*). De Active stopt met checks en meldingen en weigert de rapporten van de agents; die gaan na hun
   ingestelde aantal pogingen naar de Standby.
2. De Standby ziet dat bij zijn volgende contact (binnen een minuut) en **neemt meteen over**, zonder de gewone 5 minuten
   te wachten. Hij houdt het werk, ook als de Active tussendoor even weg is of terugkomt.
3. Klaar? Klik op **↩ Teruggeven**, op de Active of op de Standby. De Standby geeft het werk binnen een paar minuten
   terug, met de geschiedenis van die periode, zoals na een storing.

Op de **Standby** staat ook **🛟 Nu overnemen**. Is de Active bereikbaar, dan doet dat hetzelfde als hierboven. Is
hij weg, dan neemt de Standby meteen over in plaats van na 5 minuten. Teruggeven vanaf de Standby kan pas als de
Active weer bereikbaar is.

### Veiligheid

- Na het koppelen delen de twee een sleutel die alleen zij kennen. Elk verzoek is ondertekend en elk antwoord
  versleuteld, bovenop https. Een verzoek telt één keer en is 5 minuten geldig.
- Een verkeerde code of sleutel krijgt een gewone 404.
- De sleutel staat niet in de export van instellingen en niet in het logboek.
- Gebruik je de bescherming van je reverse proxy met *alleen vanaf mijn netwerk*, dan komt de Standby er na het eerste
  contact vanzelf bij. Komt hij van buiten je netwerk, koppel hem dan eerst vanuit je netwerk.
- **Ontkoppelen** kan aan beide kanten. Op de Active gaan dan ook de kopieën weg.

## De REST API

Met de REST API lezen andere systemen RzSense uit en bedienen ze het: Home Assistant, Grafana, fail2ban of je eigen
scripts. Alles gaat met een API-sleutel, ook op je LAN.

### Een sleutel maken

1. Ga naar *Instellingen → Koppelingen → REST API*.
2. Vul een naam in (bijvoorbeeld *Home Assistant*) en kies de rechten:

   | Recht | Mag |
   |---|---|
   | **Status lezen** | Servers, checks, meetwaarden en meldingen uitlezen. Standaard aangevinkt. |
   | **IDS lezen** | Incidenten, blokkades en logins (ssh, sudo, su) van het IDS uitlezen. |
   | **Kwetsbaarheden lezen** | De kwetsbaarheden (CVE's) per server uitlezen. |
   | **IDS blokkeren** | IP-adressen blokkeren en deblokkeren op je servers. Vraagt bij het maken om je wachtwoord. |
   | **Checks bedienen** | Storingen bevestigen, onderhoud aan- en uitzetten, een check nu uitvoeren. |

3. Kies eventueel **Alleen vanaf**: IP-adressen of netwerken, gescheiden door spaties (bijvoorbeeld
   `192.168.1.20 10.0.0.0/24`), of je lokale netwerken. Vanaf een ander adres weigert de API de sleutel. Aanbevolen voor
   een sleutel die mag blokkeren.
4. Kies hoe lang hij geldig is: **6, 12** (standaard) of **24 maanden**.
5. Klik **Sleutel maken**. De sleutel (`rzm_…`) wordt **één keer** getoond; kopieer hem meteen. Er staan testcommando's
   bij voor de gekozen rechten.

Per sleutel zie je de rechten, tot wanneer hij geldig is en wanneer hij laatst gebruikt is. Binnen 30 dagen voor het
einde wordt hij oranje. Met **✎** pas je rechten en *Alleen vanaf* aan of verleng je hem (de sleutel blijft dezelfde);
met **🗑** trek je hem in. Maken, aanpassen, intrekken en wat een sleutel doet komen in het logboek, met als gebruiker
`API: <naam>`.

### Gebruik

```bash
curl -H "Authorization: Bearer rzm_xxxxxxxx" https://rzmon.jouwdomein.nl/v1.php/status
```

In plaats van de `Authorization`-header kan ook `X-API-Key: rzm_…`, of `?key=rzm_…` in de URL. Die laatste is minder
veilig: hij belandt in logbestanden.

| Endpoint | Resultaat |
|---|---|
| `GET /v1.php/status` | Totaalstatus, gezondheid (`health`), tellers, problemen en status per server |
| `GET /v1.php/hosts` | Alle servers met checks, met `uptime` (% bereikbaar over 24 uur, 7 en 30 dagen) |
| `GET /v1.php/hosts/{id}` | Eén server |
| `GET /v1.php/checks` | Alle checks. Filters: `?status=2`, `?type=disk`, `?host_id=1` |
| `GET /v1.php/checks/{id}` | Eén check, met waarde, eenheid, drempels en bericht |
| `GET /v1.php/checks/{id}/history?hours=24` | Meetwaarden (hooguit 720 uur) |
| `GET /v1.php/alerts?limit=50` | Laatste meldingen (hooguit 500) |

- **Status:** `0` OK, `1` WARNING, `2` CRITICAL, `3` UNKNOWN. Checks in onderhoud tellen niet mee voor de totaalstatus.
  Een bevestigde storing telt voor de status van de server en de totaalstatus als OK; de check zelf houdt zijn status.
  `counts.acknowledged` geeft het aantal bevestigde storingen.
- Checks en servers hebben ook velden voor onderhoud (`in_maintenance`, `maintenance_until`), bevestiging
  (`acknowledged`, `acknowledged_by`, `ack_comment`), `problem_since` en `suppressed_by` (de onbereikbare server
  erboven).
- `health` in `/status` geeft onder meer `state` (`ok`, `attention` of `outage`), een `score` (0–100), de onbereikbare
  servers met de reden, open problemen en de beschikbaarheid over 24 uur.
- Tijden zijn in ISO 8601. Het id van een check vind je via `/v1.php/checks`.
- Heeft de sleutel het recht niet, dan krijg je HTTP 403 met het ontbrekende recht. Een verlopen sleutel geeft 401 met
  de datum. Van buiten geeft een geweigerde sleutel een gewone 404 als *Niet herkenbaar* aan staat.

### IDS en kwetsbaarheden lezen

| Endpoint | Recht | Resultaat |
|---|---|---|
| `GET /v1.php/ids` | IDS lezen | IDS aan/uit, modus, open incidenten per ernst, actieve blokkades, servers |
| `GET /v1.php/ids/incidents` | IDS lezen | Incidenten, nieuwste eerst. Filters: `?status=open` (of `done`), `?severity=2`, `?host_id=1`, `?limit=100` (max 500) |
| `GET /v1.php/ids/blocks` | IDS lezen | Actieve blokkades; `?all=1` ook opgeheven en verlopen |
| `GET /v1.php/ids/access` | IDS lezen | Logins, sudo en su. Filters: `?host_id=1`, `?type=ssh`, `?failed=1`, `?limit=100` |
| `GET /v1.php/vulnerabilities` | Kwetsbaarheden lezen | Per server het aantal critical, high, medium, low en actief misbruikt |
| `GET /v1.php/vulnerabilities/{id}` | Kwetsbaarheden lezen | De kwetsbaarheden van één server; `?all=1` ook geaccepteerde |

### IP's blokkeren

Met het recht *IDS blokkeren* stuur je JSON met `POST`:

```bash
# blokkeren op server web01, 24 uur (hours 0 = permanent, max 8760)
curl -H "Authorization: Bearer rzm_xxx" -H "Content-Type: application/json" \
  -d '{"host":"web01","ip":"203.0.113.7","hours":24,"reason":"fail2ban sshd"}' \
  https://rzmon.jouwdomein.nl/v1.php/ids/block

# opheffen: met het id uit het antwoord, of met server + IP
curl -H "Authorization: Bearer rzm_xxx" -d '{"host":"web01","ip":"203.0.113.7"}' \
  https://rzmon.jouwdomein.nl/v1.php/ids/unblock
```

- De server geef je met `host` (naam, hoofdletters maken niet uit) of `host_id`.
- Het antwoord bevat `id`, `active` en `until`. Staat het IDS op *leren* (of uit), dan wordt de blokkade vastgelegd maar
  is `active` `false`; hij wordt actief zodra het IDS op *blokkeren* staat.
- Is het IP op die server al geblokkeerd, dan krijg je `"already": true` met de bestaande blokkade.
- Je lokale netwerken, het adres van RzSense zelf en de whitelist weigert de API altijd (HTTP 422).

**Voorbeeld: fail2ban meldt zijn bans aan RzSense.** Maak `/etc/fail2ban/action.d/rzmon.conf`:

```ini
[Definition]
actionban   = curl -fsS -m 10 -H "Authorization: Bearer <rzmon_key>" -d '{"host":"<rzmon_host>","ip":"<ip>","hours":24,"reason":"fail2ban <name>"}' <rzmon_url>/v1.php/ids/block
actionunban = curl -fsS -m 10 -H "Authorization: Bearer <rzmon_key>" -d '{"host":"<rzmon_host>","ip":"<ip>"}' <rzmon_url>/v1.php/ids/unblock

[Init]
rzmon_url  = https://rzmon.jouwdomein.nl
rzmon_key  = rzm_xxx
rzmon_host = web01
```

Zet in je jail `action = %(action_)s` en `rzmon` onder elkaar. Gebruik voor fail2ban een eigen sleutel met alleen *IDS
blokkeren* en *Alleen vanaf* het IP-adres van die server.

### Checks bedienen

Met het recht *Checks bedienen*:

| Endpoint | Doet |
|---|---|
| `POST /v1.php/checks/{id}/ack` | Storing bevestigen, met optioneel `{"comment": "…"}` |
| `POST /v1.php/checks/{id}/unack` | Bevestiging intrekken |
| `POST /v1.php/checks/{id}/maintenance` | Onderhoud: `{"minutes": 60, "reason": "…"}` of `{"until": "2026-11-01T08:00"}`; `minutes` 0 = onderhoud beëindigen (max 90 dagen) |
| `POST /v1.php/hosts/{id}/maintenance` | Hetzelfde, voor een hele server |
| `POST /v1.php/checks/{id}/run` | De check nu uitvoeren; geeft de nieuwe status terug |

Sensoren, knoppen en de netwerkkaart in Home Assistant staan in [Home Assistant](07-home-assistant.md).

### Problemen

| Probleem | Oplossing |
|---|---|
| 401 met een geldige sleutel (Apache met PHP-FPM) | Zet `CGIPassAuth On` in de virtuele host, of gebruik de header `X-API-Key: rzm_…`. Zie [Installatie](01-installatie.md). |
| `/v1.php/status` geeft 404 (nginx zonder PATH_INFO) | Gebruik `location ~ \.php(/|$)` in nginx, of `/v1.php?r=status`. |

## Statuspagina

Een eenvoudige pagina voor huisgenoten of klanten, zonder inloggen. Je stelt hem in op *Instellingen → Weergave en delen →
Statuspagina en schermlink*.

1. Maak **onderdelen** ("Internet", "NAS", "Plex" …), elk met de checks die erbij horen. Het ergste van die checks
   telt; checks in onderhoud tonen *Onderhoud*.
2. Geef de pagina een **titel** en eventueel een **mededeling** ("Zaterdag onderhoud aan de NAS").
3. Kopieer de **geheime link** (`/status.php?k=…`). Met **Lokaal | Extern** kies je of de link de Basis-URL gebruikt of
   de **Externe URL** (in te vullen bij *Instellingen → Systeem → Database en server → Server*). De sleutel is in beide
   gevallen dezelfde.

**Goed om te weten**

- Per onderdeel staat een balk per dag over de laatste 90 dagen. De pagina ververst elke minuut, in licht en donker,
  ook op de telefoon.
- Er staan geen IP-adressen, servernamen of foutteksten op.
- Een verkeerde link geeft een gewone 404. Met **Nieuwe link** werkt de oude meteen niet meer.
- Wil je hem van buiten openen, zet dan `/status.php` door in je reverse proxy. Staat *Beheer alleen via https* aan, dan
  stuurt RzSense de statuspagina op het externe adres niet door naar het beheeradres.

## Resources: CPU, geheugen en schijf

Onder **Instellingen → Systeem → Resources** zie je in één overzicht hoeveel RzSense zelf en de agents gebruiken:

- **Advies bovenaan**, van belangrijk naar goed om te weten: bijvoorbeeld een cron-ronde die te lang duurt, ruimte in de
  database die vrij kan, of een Go-agent die veel geheugen gebruikt.
- **RzSense-server**: CPU, geheugen en schijf, of PHP-OPcache aan staat (voor de webserver en voor de planner), hoeveel
  geheugen een PHP-proces mag en hoeveel PHP-processen er tegelijk mogen.
- **Cron-ronde** en **agentrapporten verwerken**: hoe lang ze duren en welke onderdelen het zwaarst zijn (laatste 24 uur).
- **Database**: de grootte, de groei per dag en de vrije ruimte in tabellen.
- **Agents**: per server welke agent het werk doet, hoeveel geheugen de Go-agent gebruikt, hoe lang een ronde duurt en
  welke grenzen er gelden.

**Checks tegelijk.** Een check wacht meestal op het netwerk (een ping, een webpagina, SNMP, soms een time-out). Daarom
voert RzSense de checks van een ronde met meerdere processen tegelijk uit: standaard **4**, in te stellen bij **Checks
tegelijk** op deze pagina (1 = één voor één). De volgorde blijft kloppen: eerst de servers zonder server erboven, dan
wat daarachter hangt (volgens *Afhankelijkheden*), en per server de ping eerst. Meldingen worden nog steeds gebundeld.
Onder de cron-ronde staan de **traagste checks**; duurt er een langer dan 10 seconden, dan geeft het advies een tip.

**Zware baan.** Werk dat lang kan duren en niet elke minuut op tijd hoeft, draait in een eigen proces naast de
cron-ronde: de back-up, *Van buitenaf*, de snelheidstests, datalekken, kwetsbaarheden, end-of-life en de netwerkscan.
Loopt dat nog, dan slaat de volgende minuut het over; de checks, meldingen en incidenten gaan gewoon door. Hoe lang elk
onderdeel duurt, zie je onder **Zware baan**.

**Elke nacht opschonen.** Na het opruimen van oude meetwaarden houdt de database de ruimte vaak vast. Staat **Elke nacht
automatisch opschonen** aan (*Systeem → Database en server*, standaard aan), dan geeft RzSense die ruimte rond 3:00
terug aan de schijf: alleen tabellen met minstens 64 MB vrij én een vijfde van de tabel, hooguit drie per nacht en
hooguit vijf minuten. De Standby doet dit niet.

**Grenzen voor de Go-agent.** Onder *Instellingen → Agents → Standaardinstellingen* staat hoeveel de Go-agent op een
server mag gebruiken: standaard **50% van één core** en **384 MB** geheugen (0 = geen grens). Zie
[De Linux-agent](05-linux-agent.md#grenzen-cpu-en-geheugen).

**In een container** rekent RzSense zelf uit hoeveel PHP-processen er tegelijk mogen: één per 256 MB geheugen, tussen
3 en 12. Zelf vastzetten kan met `RZMON_FPM_CHILDREN`. De planner draait met opcache (een cache in `/tmp`), zodat de code
niet elke minuut opnieuw vertaald wordt. Bij een gewone installatie geeft de pagina het advies om dat zelf aan te zetten.

## Databasewachtwoord vernieuwen

Op *Instellingen → Systeem → Database en server → Database* staat **Databasewachtwoord vernieuwen** (alleen
beheerders).

1. Klik op de knop en bevestig met je wachtwoord (op je LAN zonder inloggen typ je `VERNIEUWEN`).
2. RzSense maakt een nieuw wachtwoord van 32 tekens, zet het in MariaDB en in `config.php`, en test de verbinding.
   Mislukt er iets, dan wordt alles teruggezet.
3. Het nieuwe wachtwoord wordt één keer getoond. Het staat ook in `/root/rzmon-install.txt`.

Dashboard, cron, agents en de API werken gewoon door. Maak daarna een nieuwe back-up: oude back-ups bevatten nog het oude
wachtwoord.

### De hulpdienst

De webserver mag `config.php` niet zelf wijzigen (de map is na de setup vergrendeld). Daarom doet een kleine
systemd-dienst dat als root: voor het databasewachtwoord, het opslaan van *Database en server*, de back-upmap en het
certificaat. De webpagina zet alleen een verzoek klaar; de dienst controleert alles opnieuw en voert geen commando's uit
die van de webpagina komen. Bij `config.php` maakt hij eerst een reservekopie (de laatste 10).

Het installatiescript installeert de hulpdienst. Ontbreekt hij, dan:

```bash
sudo bash /var/www/rzmon/install/install-helper.sh            # installeren
sudo bash /var/www/rzmon/install/install-helper.sh --uninstall # verwijderen
```

Zonder hulpdienst kan het databasewachtwoord ook in de terminal:

```bash
sudo php /var/www/rzmon/install/install.php --rotate-db-password
```

Reageert de hulpdienst niet, kijk dan met `systemctl status rzmon-helper.path rzmon-helper.service` en
`journalctl -u rzmon-helper.service`.

## Wat RzSense zelf doet om veilig te zijn

- Wachtwoorden met Argon2id; inlogpogingen worden afgeremd en geblokkeerd.
- Elke pagina krijgt een Content-Security-Policy: alleen de eigen scripts van RzSense mogen draaien. Daarnaast
  *nosniff*, een zuinige *Referrer-Policy* en geen toegang tot camera, microfoon of locatie.
- CSRF-bescherming en sessiecookies met `HttpOnly` en `SameSite` (en `Secure` via https).
- API-sleutels, *Onthoud mij*-sleutels en herstellinks worden alleen als hash bewaard.
- Agent en installatiescript zijn ondertekend; een agent installeert alleen een update met een geldige handtekening. Zie
  `SECURITY.md`.

**Insluiten in Home Assistant** (paneel of webpagina-kaart) werkt. Wil je dat alleen je eigen sites RzSense mogen
insluiten, zet dan in `config.php`: `'frame_ancestors' => "'self' https://ha.voorbeeld.nl",`. Werkt er na een update
iets niet meer en vermoed je de Content-Security-Policy, dan kun je hem tijdelijk uitzetten met `'csp' => false,` in
`config.php`. Meld het dan.

## Beveiligingschecklist

- [ ] De document root is `public/`. `http://<server>/config.php` geeft een **404**.
- [ ] De schrijfrechten op `/var/www/rzmon` zijn na de setup teruggezet (`sudo chown root /var/www/rzmon`).
- [ ] Elke beheerder heeft een sterk wachtwoord en 2FA (of een passkey).
- [ ] Bereikbaar van buiten? Dan alleen via https of een VPN. Met een reverse proxy: *Beheer alleen via https*,
      *Inloggen via http weigeren* en *2FA verplicht van buiten* aan.
- [ ] *Niet herkenbaar* staat aan; overweeg *alleen toegestane apparaten*.
- [ ] *Geen login op het lokale netwerk* aan? Dan via 4G getest dat je een inlogscherm krijgt, en het proxy-IP staat
      niet bij *Lokale netwerken*.
- [ ] De inlogbeveiliging staat aan en je lokale netwerken kloppen (van daaruit kun je altijd nog inloggen).
- [ ] Ongebruikte API-sleutels zijn ingetrokken; sleutels die mogen blokkeren hebben *Alleen vanaf*.
- [ ] Alle agents hebben een eigen sleutel; daarna *Alleen agents met een eigen sleutel* en eventueel *Agents alleen via
      https* aan.
- [ ] *Controle op datalekken* staat aan, en er is een noodaccount op *alleen lokaal*. Zie
      [Beveiliging](08-beveiliging.md).
- [ ] Automatische back-ups met een zip-wachtwoord, en af en toe een kopie buiten de server.
- [ ] De MariaDB-gebruiker `rzmon` mag alleen inloggen vanaf `localhost`.
- [ ] `display_errors` staat uit.
