# ---------------------------------------------------------------- RzSense-container bijwerken (agent 1.125.0)
# Draait RzSense op deze server als container (podman of docker), dan is de agent de hulpdienst voor bijwerken: RzSense zet
# in zijn datavolume update.request neer (met een versienummer), de agent haalt de image van die versie op en start de
# container opnieuw (quadlet of compose). Zo werkt ook een reserve-RzSense in een container zich vanzelf bij.
# Veilig: alleen de image van RzSense (ghcr.io/rembrand20/rzsense) en alleen een versienummer uit het verzoek; geen vrije
# commando's. In het volume (dat de container kan beschrijven) nooit door een link heen schrijven: altijd een nieuw
# tijdelijk bestand en dat hernoemen. Elke ronde zet de agent update.agent neer, zodat RzSense weet dat het kan.
# Uit: RZSENSE_SELFUPDATE=0 in /etc/default/rzmon-agent.
lap rzself
rzs_job_dir="${CACHE_DIRECTORY:-/var/cache/rzmon-agent}"
rzs_put() {  # rzs_put <map> <naam> <inhoud>: veilig in het volume schrijven (nieuw bestand, dan hernoemen)
    local tmp
    tmp=$(mktemp "$1/.rzagent.XXXXXX" 2>/dev/null) || return 1
    if printf '%s\n' "$3" >"$tmp" && chmod 0644 "$tmp" && mv -f "$tmp" "$1/$2"; then return 0; fi
    rm -f "$tmp"
    return 1
}
if [ "$(id -u)" = 0 ] && [ "${RZSENSE_SELFUPDATE:-1}" = 1 ] && [ "$HA_MODE" != 1 ] && [ "${RELAY_MODE-}" != 1 ] && [ "$TEST" != 1 ]; then
    for rzs_rt in podman docker; do
        command -v "$rzs_rt" >/dev/null 2>&1 || continue
        rzs_info=$(timeout 8 "$rzs_rt" inspect rzsense --format '{{.Config.Image}}|{{range .Mounts}}{{if eq .Destination "/var/lib/rzmon"}}{{.Source}}{{end}}{{end}}|{{index .Config.Labels "PODMAN_SYSTEMD_UNIT"}}|{{index .Config.Labels "com.docker.compose.project.working_dir"}}' 2>/dev/null) || continue
        IFS='|' read -r rzs_img rzs_src rzs_unit rzs_wdir <<<"$rzs_info"
        # Alleen de image van RzSense, met een gewone tag
        [[ "$rzs_img" =~ ^ghcr\.io/rembrand20/rzsense(:[A-Za-z0-9._-]{1,64})?$ ]] || break
        rzs_repo=${rzs_img%%:*}
        rzs_tag=latest
        [[ "$rzs_img" == *:* ]] && rzs_tag=${rzs_img##*:}
        if [[ "$rzs_src" != /* ]] || [ ! -d "$rzs_src" ] || [ -L "$rzs_src" ]; then break; fi
        rzs_how=none
        if [[ "$rzs_unit" =~ ^[A-Za-z0-9@._-]{1,80}\.service$ ]]; then
            rzs_how=quadlet
        elif [[ "$rzs_wdir" == /* ]] && [ -d "$rzs_wdir" ]; then
            rzs_how=compose
        fi
        rzs_put "$rzs_src" update.agent "{\"agent\":\"bash $AGENT_VERSION\",\"how\":\"$rzs_how\",\"rt\":\"$rzs_rt\",\"image\":\"$rzs_img\",\"at\":$(date +%s)}"
        # Een verzoek? Alleen een gewoon bestand (geen link), en alleen het versienummer eruit
        if [ -f "$rzs_src/update.request" ] && [ ! -L "$rzs_src/update.request" ]; then
            rzs_ver=$(head -c 2000 "$rzs_src/update.request" | sed -n 's/.*"version":[[:space:]]*"\([0-9]\{1,4\}\.[0-9]\{1,4\}\.[0-9]\{1,4\}\)".*/\1/p' | head -n 1)
            rm -f "$rzs_src/update.request"
            rzs_now=$(date +%s)
            rzs_st() {  # rzs_st <state> <stap> <tekst> <procent>
                rzs_put "$rzs_src" update.status "{\"state\":\"$1\",\"step\":\"$2\",\"message\":\"$3\",\"pct\":${4:-null},\"detail\":\"\",\"from\":\"\",\"to\":\"$rzs_ver\",\"started\":$rzs_now,\"at\":$(date +%s),\"hb\":10}"
            }
            if [ -z "$rzs_ver" ]; then
                rzs_st error check "Geen versienummer in het verzoek" 0
            elif [ "$rzs_how" = none ]; then
                rzs_st error check "De container draait niet via quadlet of compose: werk hem met de hand bij ($rzs_rt pull $rzs_repo:$rzs_ver)" 0
            elif [ -e "$rzs_job_dir/rzself.lock" ] && [ $(( rzs_now - $(stat -c %Y "$rzs_job_dir/rzself.lock" 2>/dev/null || echo 0) )) -lt 1800 ]; then
                :   # er loopt al een update
            else
                mkdir -p "$rzs_job_dir" && : >"$rzs_job_dir/rzself.lock"
                rzs_st running check "De agent werkt RzSense bij naar $rzs_ver" 5
                # De taak: alleen gecontroleerde waarden erin (printf %q)
                {
                    printf '#!/bin/bash\n'
                    printf 'RT=%q REPO=%q TAG=%q VER=%q SRC=%q HOW=%q UNIT=%q WDIR=%q LOCK=%q STARTED=%q\n' \
                        "$rzs_rt" "$rzs_repo" "$rzs_tag" "$rzs_ver" "$rzs_src" "$rzs_how" "$rzs_unit" "$rzs_wdir" "$rzs_job_dir/rzself.lock" "$rzs_now"
                    cat <<'JOB'
LOG="${LOCK%.lock}.log"
FROM=$(timeout 10 "$RT" exec rzsense cat /opt/rzsense/VERSION 2>/dev/null | tr -dc '0-9.')
put() {
    local tmp
    tmp=$(mktemp "$SRC/.rzagent.XXXXXX" 2>/dev/null) || return 1
    printf '%s\n' "$2" >"$tmp" && chmod 0644 "$tmp" && mv -f "$tmp" "$SRC/$1" || rm -f "$tmp"
}
st() {  # st <state> <stap> <tekst> <procent>
    put update.status "{\"state\":\"$1\",\"step\":\"$2\",\"message\":\"$3\",\"pct\":${4:-null},\"detail\":\"\",\"from\":\"$FROM\",\"to\":\"$VER\",\"started\":$STARTED,\"at\":$(date +%s),\"hb\":10}"
}
( while sleep 10; do touch -ch "$SRC/update.status" 2>/dev/null; done ) &
HB=$!
trap 'kill "$HB" 2>/dev/null; rm -f "$LOCK"' EXIT
: >"$LOG"
st running download "Image $VER ophalen" 20
if ! timeout 900 "$RT" pull "$REPO:$VER" >>"$LOG" 2>&1; then
    st error download "Ophalen van $REPO:$VER mislukt; er is niets veranderd" 20
    exit 1
fi
st running install "Container opnieuw starten met $VER" 70
# De container start de image met zijn eigen tag (meestal latest): die wijst nu naar deze versie
if [ "$TAG" != "$VER" ]; then
    "$RT" tag "$REPO:$VER" "$REPO:$TAG" >>"$LOG" 2>&1 || { st error install "De nieuwe image kon geen tag $TAG krijgen; er is niets veranderd" 70; exit 1; }
fi
if [ "$HOW" = quadlet ]; then
    systemctl restart "$UNIT" >>"$LOG" 2>&1
elif [ "$RT" = podman ]; then
    (cd "$WDIR" && { podman compose up -d rzsense || podman-compose up -d rzsense; }) >>"$LOG" 2>&1
else
    (cd "$WDIR" && { docker compose up -d rzsense || docker-compose up -d rzsense; }) >>"$LOG" 2>&1
fi
# Wachten tot de nieuwe container draait met de nieuwe versie (hooguit 5 minuten)
for _ in $(seq 1 60); do
    sleep 5
    now=$(timeout 10 "$RT" exec rzsense cat /opt/rzsense/VERSION 2>/dev/null | tr -dc '0-9.')
    if [ "$now" = "$VER" ]; then
        st ok klaar "Bijgewerkt naar $VER (door de agent)" 100
        exit 0
    fi
done
st error install "De container draait na 5 minuten nog niet met $VER (zie $LOG op de server)" 90
exit 1
JOB
                } >"$rzs_job_dir/rzself.job"
                chmod 0700 "$rzs_job_dir/rzself.job"
                bg_launch "$rzs_job_dir/rzself.job" rzmon-rzself
            fi
        fi
        break
    done
fi
