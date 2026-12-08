#!/bin/bash
# RzSense in een container (1.281.0): voorbereiden, dan php-fpm, nginx en de planner (elke minuut cron/run.php).
# Stopt een van de drie, dan stopt de container (en start Podman/systemd hem opnieuw).
set -euo pipefail

APP="${RZMON_APP:-/opt/rzsense}"           # vast in de image; instelbaar om te testen
DATA="${RZMON_DATA:-/var/lib/rzmon}"
FPM="${RZMON_FPM:-php-fpm}"
export TZ="${TZ:-Europe/Amsterdam}"
WEB_PORT="${RZMON_WEB_PORT:-8080}"
DOOR_PORT="${RZMON_DOOR_PORT:-8443}"
TLS_PORT="${RZMON_TLS_PORT:-9443}"   # 1.358.0: https met Let's Encrypt (alleen als er een certificaat is)
case "$WEB_PORT$DOOR_PORT$TLS_PORT" in *[!0-9]*) echo "[rzsense] RZMON_WEB_PORT, RZMON_DOOR_PORT en RZMON_TLS_PORT moeten getallen zijn" >&2; exit 1 ;; esac

# 1. voorbereiden (config.php, database, eerste beheerder, back-up bij een nieuwe versie, certificaat nooddeur)
php "$APP/container/init.php"

# Wachtwoorden niet doorgeven aan php-fpm, nginx of de planner
unset RZMON_DB_PASS RZMON_ADMIN_PASS RZMON_DB_PASS_FILE RZMON_ADMIN_PASS_FILE

# 2. nginx-configuratie met de gekozen poorten
sed -e "s/@WEB_PORT@/$WEB_PORT/g" -e "s/@DOOR_PORT@/$DOOR_PORT/g" -e "s#@DATA@#$DATA#g" "$APP/container/nginx.conf.in" > /tmp/rzsense-nginx.conf
sed -e "s#@APP@#$APP#g" -e "s#@DATA@#$DATA#g" "$APP/container/site.conf" > /tmp/rzsense-site.conf
# Geen IPv6 op deze host? Dan alleen IPv4 (anders weigert nginx te starten)
if [ ! -e /proc/net/if_inet6 ]; then sed -i '/listen \[::\]/d' /tmp/rzsense-nginx.conf; fi
# 1.391.0: post-quantum (X25519MLKEM768) alleen als OpenSSL het kent; anders de regel weghalen, zodat nginx gewoon start
if ! openssl list -kem-algorithms 2>/dev/null | grep -qi 'ML-KEM-768'; then
    sed -i '/# rz-pq$/d' /tmp/rzsense-nginx.conf
    echo "[rzsense] OpenSSL kent geen ML-KEM: https zonder post-quantum sleuteluitwisseling" >&2
fi

# 1.408.0: hoeveel php-fpm-processen tegelijk: één per 256 MB geheugen (van de container, anders van de machine), 3 tot 12.
# Zelf vastzetten kan met RZMON_FPM_CHILDREN (een getal).
if ! [[ "${RZMON_FPM_CHILDREN:-}" =~ ^[0-9]+$ ]] || [ "${RZMON_FPM_CHILDREN}" -lt 1 ]; then
    mem_mb=0
    if read -r cg </sys/fs/cgroup/memory.max 2>/dev/null && [[ "$cg" =~ ^[0-9]+$ ]]; then mem_mb=$((cg / 1048576)); fi
    if [ "$mem_mb" -le 0 ]; then
        while read -r k v _; do [ "$k" = MemTotal: ] && mem_mb=$((v / 1024)) && break; done </proc/meminfo
    fi
    RZMON_FPM_CHILDREN=$((mem_mb / 256))
    [ "$RZMON_FPM_CHILDREN" -lt 3 ] && RZMON_FPM_CHILDREN=3
    [ "$RZMON_FPM_CHILDREN" -gt 12 ] && RZMON_FPM_CHILDREN=12
fi
export RZMON_FPM_CHILDREN

pids=()
stop() {
    for p in "${pids[@]}"; do kill -TERM "$p" 2>/dev/null || true; done
    wait || true
}
trap stop TERM INT

# shellcheck disable=SC2086  # RZMON_FPM_ARGS bewust gesplitst (alleen om te testen)
"$FPM" -F ${RZMON_FPM_ARGS:-} &
pids+=($!)
nginx -e /dev/stderr -c /tmp/rzsense-nginx.conf -g 'daemon off;' &
pids+=($!)

# 3. de planner: elke minuut, op de hele minuut (cron/run.php houdt zelf bij of een vorige ronde nog loopt)
# 1.408.0: met opcache (een cache op schijf in /tmp): de planner hoeft de code niet elke minuut opnieuw te vertalen.
# Ook voor de processen die hij zelf start (AI, relays); de tijdstempels worden gecontroleerd, dus nooit verouderde code.
mkdir -p /tmp/rzsense-opcache
export PHP_INI_SCAN_DIR="${PHP_INI_SCAN_DIR:-/usr/local/etc/php/conf.d}:$APP/container/cli"
(
    while :; do
        sleep $((60 - $(date +%s) % 60))
        php "$APP/cron/run.php" >/dev/null 2>&1 &
    done
) &
pids+=($!)

le=""
# 1.389.1: de poort kan op de kaart gekozen zijn; die staat in het nginx-blok
if [ -f /tmp/rzsense-le.conf ]; then
    # 1.394.2: met bash zelf, zonder sed (een programma dat de webgebruiker start, ziet de EDR als mogelijke webshell)
    p=""
    while read -r k v _; do
        if [ "$k" = listen ] && [[ "$v" =~ ^[0-9]+$ ]]; then p=$v; break; fi
    done </tmp/rzsense-le.conf
    le=", https met certificaat op poort ${p:-$TLS_PORT}"
fi
echo "[rzsense] klaar: web op poort $WEB_PORT, nooddeur (https) op poort $DOOR_PORT$le"
# Stopt één onderdeel, dan alles stoppen (de container start dan opnieuw)
wait -n
echo "[rzsense] een onderdeel is gestopt; de container stopt" >&2
stop
exit 1
