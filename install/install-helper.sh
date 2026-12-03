#!/usr/bin/env bash
# RzSense-hulpdienst installeren (root). Maakt ook de back-upmap /var/lib/rzmon/backups.
#
# Laat de knop "Databasewachtwoord vernieuwen" in RzSense werken terwijl de RzSense-map vergrendeld
# is (de webserver mag config.php dan niet wijzigen). De webpagina zet een verzoek in
# /var/lib/rzmon; een systemd-path-unit start dan als root:
#     php install/install.php --rotate-db-password --helper
# De hulpdienst doet niets anders: hij voert geen commando's van de webpagina uit.
#
# Ook de knop "Certificaat vernieuwen" (cert.request → install.php --renew-cert --helper).
# En de knoppen bij Let's Encrypt (acme.request → install.php --acme --helper): certbot en Apache, alleen vaste opdrachten.
# En instellingen in config.php opslaan als de map vergrendeld is (config.request → install.php --apply-config --helper,
# 1.168.0): alleen vaste velden (tijdzone, adressen, PHP, database), alles opnieuw gecontroleerd, met een reservekopie.
# Op Rocky/RHEL/AlmaLinux met een git-installatie (install-rocky.sh) ook de knop "RzSense bijwerken":
# bij /var/lib/rzmon/update.request start /usr/local/sbin/rzmon-update (kopie van install/rzmon-update.sh).
#
#   sudo bash install/install-helper.sh              # installeren (webgroep automatisch)
#   sudo bash install/install-helper.sh --group apache
#   sudo bash install/install-helper.sh --uninstall
set -euo pipefail

DIR=$(cd "$(dirname "$0")/.." && pwd)
HELPER_DIR=/var/lib/rzmon
UNIT=/etc/systemd/system/rzmon-helper
UPD_UNIT=/etc/systemd/system/rzmon-update
UPD_BIN=/usr/local/sbin/rzmon-update
CERT_UNIT=/etc/systemd/system/rzmon-cert
CFG_UNIT=/etc/systemd/system/rzmon-config
ACME_UNIT=/etc/systemd/system/rzmon-acme
GROUP=""
MODE=install

die() { printf '✘ %s\n' "$*" >&2; exit 1; }
ok()  { printf '  ✔ %s\n' "$*"; }

while [ $# -gt 0 ]; do
    case "$1" in
        --group) GROUP="${2:?}"; shift ;;
        --uninstall) MODE=uninstall ;;
        -h|--help) sed -n '2,12p' "$0"; exit 0 ;;
        *) die "Onbekende optie: $1" ;;
    esac
    shift
done

[ "$(id -u)" -eq 0 ] || die "Voer dit uit als root (met sudo)."
HAS_SYSTEMD=0
command -v systemctl >/dev/null 2>&1 && [ -d /run/systemd/system ] && HAS_SYSTEMD=1

if [ "$MODE" = uninstall ]; then
    if [ "$HAS_SYSTEMD" -eq 1 ]; then
        systemctl disable --now rzmon-helper.path >/dev/null 2>&1 || true
        systemctl disable --now rzmon-update.path >/dev/null 2>&1 || true
        systemctl disable --now rzmon-cert.path >/dev/null 2>&1 || true
        systemctl disable --now rzmon-config.path >/dev/null 2>&1 || true
        systemctl disable --now rzmon-acme.path >/dev/null 2>&1 || true
    fi
    rm -f "$UNIT.path" "$UNIT.service" "$HELPER_DIR/helper.installed" "$HELPER_DIR/rotate.request" "$HELPER_DIR/rotate.result" \
        "$UPD_UNIT.path" "$UPD_UNIT.service" "$UPD_BIN" "$HELPER_DIR/update.installed" "$HELPER_DIR/update.request" \
        "$CERT_UNIT.path" "$CERT_UNIT.service" "$HELPER_DIR/cert.installed" "$HELPER_DIR/cert.request" "$HELPER_DIR/cert.result" \
        "$CFG_UNIT.path" "$CFG_UNIT.service" "$HELPER_DIR/config.installed" "$HELPER_DIR/config.request" "$HELPER_DIR/config.result" \
        "$ACME_UNIT.path" "$ACME_UNIT.service" "$HELPER_DIR/acme.installed" "$HELPER_DIR/acme.request"
    [ "$HAS_SYSTEMD" -eq 1 ] && systemctl daemon-reload
    ok "Hulpdienst verwijderd (back-ups in $HELPER_DIR/backups blijven staan)"
    exit 0
fi

# Groep van de webserver: die van config.php, anders de bekende namen
if [ -z "$GROUP" ]; then
    GROUP=$(stat -c %G "$DIR/config.php" 2>/dev/null || true)
    if [ -z "$GROUP" ] || [ "$GROUP" = root ]; then
        for g in apache www-data nginx http; do getent group "$g" >/dev/null && { GROUP=$g; break; }; done
    fi
fi
getent group "$GROUP" >/dev/null || die "Webservergroep niet gevonden; geef hem op met --group"
PHP=$(command -v php) || die "php niet gevonden"

# Map voor verzoek en resultaat, en voor de back-ups: root en de webserver, niemand anders
install -d -m 0770 -o root -g "$GROUP" "$HELPER_DIR" "$HELPER_DIR/backups"
# Back-ups die root eerder maakte: ook leesbaar voor de webserver
find "$HELPER_DIR/backups" -maxdepth 1 -name 'rzmon-backup-*.zip' -exec chgrp "$GROUP" {} + -exec chmod 0640 {} +
if command -v getenforce >/dev/null 2>&1 && [ "$(getenforce)" != Disabled ]; then
    # SELinux: de webserver mag in deze map schrijven
    if command -v semanage >/dev/null 2>&1; then
        semanage fcontext -a -t httpd_var_lib_t "$HELPER_DIR(/.*)?" 2>/dev/null \
            || semanage fcontext -m -t httpd_var_lib_t "$HELPER_DIR(/.*)?" 2>/dev/null || true
        restorecon -R "$HELPER_DIR"
    else
        chcon -R -t httpd_var_lib_t "$HELPER_DIR"
    fi
fi
ok "$HELPER_DIR en $HELPER_DIR/backups (root:$GROUP, 0770)"

if [ "$HAS_SYSTEMD" -eq 0 ]; then
    printf '  ! Geen systemd: de hulpdienst voor de knop "Databasewachtwoord vernieuwen" is overgeslagen.\n'
    printf '    Vernieuwen kan wel in de terminal: sudo php %s/install/install.php --rotate-db-password\n' "$DIR"
    exit 0
fi

cat >"$UNIT.path" <<EOF
[Unit]
Description=RzSense-hulpdienst: wacht op een verzoek uit de webinterface

[Path]
PathExists=$HELPER_DIR/rotate.request

[Install]
WantedBy=multi-user.target
EOF
cat >"$UNIT.service" <<EOF
[Unit]
Description=RzSense-hulpdienst: databasewachtwoord vernieuwen

[Service]
Type=oneshot
ExecStart=$PHP $DIR/install/install.php --rotate-db-password --helper
EOF
systemctl daemon-reload
systemctl enable --now rzmon-helper.path >/dev/null
echo "$DIR" >"$HELPER_DIR/helper.installed"
chmod 0644 "$HELPER_DIR/helper.installed"
ok "systemd: rzmon-helper.path (actief) + rzmon-helper.service"

# Eigen certificaat van RzSense vernieuwen (knop bij Instellingen → Agents → Beveiligde verbinding → 🔐 Certificaat)
cat >"$CERT_UNIT.path" <<CERT_EOF
[Unit]
Description=RzSense-hulpdienst: wacht op "certificaat vernieuwen" uit de webinterface

[Path]
PathExists=$HELPER_DIR/cert.request

[Install]
WantedBy=multi-user.target
CERT_EOF
cat >"$CERT_UNIT.service" <<CERT_EOF
[Unit]
Description=RzSense-hulpdienst: eigen certificaat vernieuwen

[Service]
Type=oneshot
ExecStart=$PHP $DIR/install/install.php --renew-cert --helper
CERT_EOF
systemctl daemon-reload
systemctl enable --now rzmon-cert.path >/dev/null
echo "$DIR" >"$HELPER_DIR/cert.installed"
chmod 0644 "$HELPER_DIR/cert.installed"
ok "systemd: rzmon-cert.path (actief): knop \"Certificaat vernieuwen\""

# 1.168.0: config.php opslaan vanuit de webinterface (tijdzone, adressen, PHP, database) terwijl de map vergrendeld is
cat >"$CFG_UNIT.path" <<CFG_EOF
[Unit]
Description=RzSense-hulpdienst: wacht op "config.php opslaan" uit de webinterface

[Path]
PathExists=$HELPER_DIR/config.request

[Install]
WantedBy=multi-user.target
CFG_EOF
cat >"$CFG_UNIT.service" <<CFG_EOF
[Unit]
Description=RzSense-hulpdienst: config.php opslaan

[Service]
Type=oneshot
ExecStart=$PHP $DIR/install/install.php --apply-config --helper
CFG_EOF
systemctl daemon-reload
systemctl enable --now rzmon-config.path >/dev/null
echo "$DIR" >"$HELPER_DIR/config.installed"
chmod 0644 "$HELPER_DIR/config.installed"
ok "systemd: rzmon-config.path (actief): instellingen in config.php opslaan"

# Let's Encrypt aanvragen, vernieuwen en koppelen (Instellingen → Toegang tot RzSense → Certificaten (SSL/TLS) → Let's Encrypt)
# Map voor de controlebestanden van Let's Encrypt (Apache geeft hem op /.well-known/acme-challenge/)
install -d -m 0755 -o root -g root "$HELPER_DIR/acme"
cat >"$ACME_UNIT.path" <<ACME_EOF
[Unit]
Description=RzSense-hulpdienst: wacht op een Let's Encrypt-opdracht uit de webinterface

[Path]
PathExists=$HELPER_DIR/acme.request

[Install]
WantedBy=multi-user.target
ACME_EOF
cat >"$ACME_UNIT.service" <<ACME_EOF
[Unit]
Description=RzSense-hulpdienst: Let's Encrypt-certificaat aanvragen of vernieuwen
After=network-online.target

[Service]
Type=oneshot
TimeoutStartSec=3600
ExecStart=$PHP $DIR/install/install.php --acme --helper
ACME_EOF
systemctl daemon-reload
systemctl enable --now rzmon-acme.path >/dev/null
echo "$DIR" >"$HELPER_DIR/acme.installed"
chmod 0644 "$HELPER_DIR/acme.installed"
ok "systemd: rzmon-acme.path (actief): Let's Encrypt-certificaat"

# RzSense bijwerken vanuit de webinterface: alleen bij een git-installatie met install-rocky.sh
os_id=$(. /etc/os-release 2>/dev/null; echo "${ID:-}")
if [ -d "$DIR/.git" ] && [ -f "$DIR/install/rzmon-update.sh" ] && [[ "$os_id" =~ ^(rocky|rhel|almalinux)$ ]]; then
    # Een eigen kopie buiten de RzSense-map: die kan de webserver niet aanpassen
    install -m 0755 -o root -g root "$DIR/install/rzmon-update.sh" "$UPD_BIN"
    cat >"$UPD_UNIT.path" <<UNIT_EOF
[Unit]
Description=RzSense-hulpdienst: wacht op "RzSense bijwerken" uit de webinterface

[Path]
PathExists=$HELPER_DIR/update.request

[Install]
WantedBy=multi-user.target
UNIT_EOF
    cat >"$UPD_UNIT.service" <<UNIT_EOF
[Unit]
Description=RzSense bijwerken (vanuit de webinterface)
After=network-online.target

[Service]
Type=oneshot
ExecStart=$UPD_BIN $DIR
UNIT_EOF
    systemctl daemon-reload
    systemctl enable --now rzmon-update.path >/dev/null
    echo "$DIR" >"$HELPER_DIR/update.installed"
    chmod 0644 "$HELPER_DIR/update.installed"
    ok "systemd: rzmon-update.path (actief): knop \"RzSense bijwerken\""
else
    rm -f "$HELPER_DIR/update.installed"
fi
echo
echo "  De knop Instellingen → Database → \"Databasewachtwoord vernieuwen\" werkt nu,"
echo "  en back-ups komen in $HELPER_DIR/backups."
