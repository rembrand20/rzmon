# ---------------------------------------------------------------- Instellingen uit RzSense en de tik
# Wat in RzSense is ingesteld: welke services bewaakt worden (service-checks), extra tests (URL/poort),
# de eigen poorten of sockets van een service, de logzoekopdrachten, de intervallen per check en de tik.
# De lijst wordt elke 10 minuten bij RzSense opgehaald, en meteen als RzSense meldt dat er iets veranderd is
# (tests_rev in het antwoord). Commando's van RzSense worden alleen uitgevoerd bij commando-checks, als RzSense
# ze voor deze server toestaat en COMMANDS (hierboven) dat niet blokkeert; zie "Commando-checks" verderop.
# Agent 1.119.0: levensteken van de bewaker (zie 16-bewaker.sh): alleen versleuteld met de eigen sleutel, dan meteen klaar
if [ "${ALIVE-}" = 1 ]; then
    [ -n "$kid" ] || exit 0
    a_file=$(mktemp "${TMPDIR:-/tmp}/rzmon-alive.XXXXXX") || exit 0
    printf '{"alive":1,"agent_version":"%s","hostname":"%s","last_ok":%s,"last_run":%s,"run":%s,"err":"%s","act":"%s","load":"%s"}' \
        "$AGENT_VERSION" "$(json_escape "$(hostname)")" "${g_ok:-0}" "${g_last:-0}" "${g_run:-0}" "$(json_escape "${g_err-}" | head -c 200)" \
        "$(json_escape "${g_act-}" | head -c 120)" "$(cut -d' ' -f1-3 /proc/loadavg 2>/dev/null | tr -dc '0-9. ')" >"$a_file"
    if seal "$a_file" "$a_file.enc"; then
        curl -fsS -m 15 -X POST "${tls[@]}" -H "Content-Type: application/json" -H "X-Agent-Beat: 1" "${auth[@]}" --data-binary "@$a_file.enc" \
            "${MONITOR_URL%/}/api.php?action=agent" >/dev/null 2>&1 \
            || { [ -n "$MONITOR_URL_FALLBACK" ] && seal "$a_file" "$a_file.enc" && spec_tls "$MONITOR_URL_FALLBACK" "$(url_spec "$MONITOR_URL_FALLBACK")" \
                && curl -fsS -m 15 -X POST "${s_tls[@]}" -H "Content-Type: application/json" -H "X-Agent-Beat: 1" -H "X-Agent-Fallback: 1" "${auth[@]}" \
                    --data-binary "@$a_file.enc" "$MONITOR_URL_FALLBACK/api.php?action=agent" >/dev/null 2>&1; }
    fi
    rm -f "$a_file" "$a_file.enc"
    exit 0
fi
if [ "$TEST" = 1 ] || [ ! -r "$t_cache" ] || [ -e "$t_dir/tests.stale" ] || [ $(( $(date +%s) - $(stat -c %Y "$t_cache") )) -ge 600 ]; then
    get_auth agent_tests
    t_k=("${tls[@]}" "${ga[@]}"); t_n=$get_n
    # Alleen een complete lijst bewaren (met de vaste regel "0 <tab> tick"). Geeft RzSense iets anders terug,
    # bijvoorbeeld tijdens een update, dan blijft de vorige lijst staan: anders zou de agent denken dat het
    # IDS uit staat en de blokkades opheffen.
    # Met een sleutel moet de lijst versleuteld terugkomen; anders is hij niet te vertrouwen
    t_list=$(curl -fsS "${t_k[@]}" -m 10 "${MONITOR_URL%/}/api.php?action=agent_tests" 2>/dev/null)
    # Agent 1.114.0: relay waar RzSense ophaalt: de lijst komt bij een volgende keer; tot dan de vorige, en snel opnieuw vragen
    t_pull=0
    if [[ "$t_list" == '{"rzpull":1'* ]]; then
        if t_list=$(pull_open "$t_list" "$t_n"); then t_pull=1; else t_list=""; touch "$t_dir/tests.stale" 2>/dev/null; fi
    fi
    if [ -n "$t_list" ] \
        && { if [ "$t_pull" = 1 ]; then :; elif [[ "$t_list" == '{"rzenc":'* ]]; then t_list=$(unseal "$t_list" "$t_n"); else [ -z "$t_n" ]; fi; } \
        && grep -q $'^0\ttick\t[0-9]' <<<"$t_list"; then
        (umask 077; printf '%s\n' "$t_list" >"$t_cache") 2>/dev/null && rm -f "$t_dir/tests.stale"
    fi
fi
# Tik: hoe vaak er een rapport uitgaat (regel "0 <tab> tick <tab> seconden", per server in RzSense in te stellen;
# anders INTERVAL). De timer start de agent vaker (elke 30 s); is de tik nog niet om, dan meteen stoppen.
tick=$(awk -F'\t' '$1 == "0" && $2 == "tick" { print $3; exit }' "$t_cache" 2>/dev/null)
[[ "$tick" =~ ^[0-9]+$ ]] && [ "$tick" -ge 30 ] || tick=${INTERVAL:-60}
[[ "$tick" =~ ^[0-9]+$ ]] || tick=60
if [ "$TEST" != 1 ] && [ "${RZ_FORCE-}" != 1 ] && [ -f "$t_dir/last.run" ] && [ $(( $(date +%s) - $(stat -c %Y "$t_dir/last.run") )) -lt $(( tick - 10 )) ]; then
    exit 0
fi
# Nooit twee runs tegelijk (timer en realtime-watcher): even wachten op een run die al bezig is
# Agent 1.68.0: de test wacht ook even (anders zitten twee runs aan dezelfde tijdelijke bestanden), maar gaat altijd door
if [ "$TEST" = 1 ] && command -v flock >/dev/null 2>&1; then
    exec 9>"$t_dir/run.lock"
    flock -w 25 9 2>/dev/null || true
elif [ "$TEST" != 1 ] && command -v flock >/dev/null 2>&1; then
    exec 9>"$t_dir/run.lock"
    # BusyBox-flock (Alpine, de Home Assistant-add-on) kent -w niet: dan zonder wachten proberen.
    # Lukt het allebei niet, dan loopt er al een run en slaan we deze keer over.
    if ! flock -w 25 9 2>/dev/null && ! flock -n 9 2>/dev/null; then
        exit 0
    fi
fi
touch "$t_dir/last.run" 2>/dev/null
run_t0=$(now_ms)
# Agent 1.69.0: duurt deze run langer dan de tik (een trage check, een druk systeem), dan elke tik een kleine hartslag
# "ik ben bezig" naar RzSense. Zo is de agent niet "stil" terwijl hij gewoon werkt; zijn gegevens blijven tot het rapport komt.
beat_pid=""
if [ "$TEST" != 1 ] && [ "${RZ_NO_BEAT-}" != 1 ]; then
    (
        b_since=$(date +%s)
        sleep "$tick"
        while kill -0 "$$" 2>/dev/null; do
            b_file=$(mktemp "${TMPDIR:-/tmp}/rzmon-beat.XXXXXX") || exit 0
            printf '{"beat":1,"agent_version":"%s","hostname":"%s","busy_since":%s}' "$AGENT_VERSION" "$(json_escape "$(hostname)")" "$b_since" >"$b_file"
            b_send=$b_file
            if [ -n "$enc_key" ] && seal "$b_file" "$b_file.enc"; then b_send="$b_file.enc"; fi
            curl -fsS -m 10 -X POST "${tls[@]}" -H "Content-Type: application/json" -H "X-Agent-Beat: 1" "${auth[@]}" --data-binary "@$b_send" \
                "${MONITOR_URL%/}/api.php?action=agent" >/dev/null 2>&1
            rm -f "$b_file" "$b_file.enc"
            sleep "$tick"
        done
    ) 9>&- </dev/null >/dev/null 2>&1 &   # 1.73.0: zonder de run-vergrendeling (fd 9), anders houdt zijn sleep die vast
    beat_pid=$!
fi
# Agent 1.69.0: hoe lang elk onderdeel duurde (gaat mee naar RzSense: Agent Manager toont wat traag is)
lap_t=$run_t0; lap_name=""; laps=""
lap() { local t; t=$(now_ms); [ -n "$lap_name" ] && laps+="\"$lap_name\":$(( t - lap_t )),"; lap_name=$1; lap_t=$t; }
# Agent 1.113.0: podman of docker die niet antwoordt (bijvoorbeeld 's nachts een image-update die de opslag op slot zet) liet
# elk containercommando zijn volle tijdslimiet wachten. Met tientallen commando's duurde één ronde dan een half uur, en
# omdat de volgende ronde pas start als deze klaar is, kwam er al die tijd geen rapport ("agent stil"). Nu: één korte
# meting per ronde; antwoordt hij niet, of loopt er één commando af, dan deze ronde geen containeronderdelen meer. De rest
# (CPU, RAM, disks, services, het rapport) gaat gewoon door, en RzSense hoort waarom (ctr_busy).
ctr_busy=""
ctr_ok() {  # ctr_ok <podman|docker>: antwoordt hij deze ronde?
    local e=$1 v="ctr_seen_$1"
    case " $ctr_busy " in *" $e "*) return 1 ;; esac
    [ "${!v-}" = 1 ] && return 0
    command -v "$e" >/dev/null 2>&1 || return 1
    if timeout -k 3 8 "$e" ps -q >/dev/null 2>&1; then printf -v "$v" 1; return 0; fi
    ctr_busy="${ctr_busy:+$ctr_busy }$e"
    echo "$e antwoordt niet binnen 8 s: deze ronde geen containeronderdelen" >&2
    return 1
}
ctrx() {  # ctrx <seconden> <podman|docker> <argumenten…>: met tijdslimiet; loopt hij af, dan de rest van de ronde overslaan
    local t=$1 e=$2 rc
    shift 2
    ctr_ok "$e" || return 125
    timeout -k 5 "$t" "$e" "$@"
    rc=$?
    if [ "$rc" = 124 ] || [ "$rc" = 137 ]; then
        case " $ctr_busy " in *" $e "*) ;; *) ctr_busy="${ctr_busy:+$ctr_busy }$e"; echo "$e liep af na $t s: de rest van de ronde geen containeronderdelen" >&2 ;; esac
    fi
    return "$rc"
}
# Agent 1.67.0: PID van deze run, zodat de endpoint-bewaking wat de agent start als "van de agent" herkent (de laatste 8)
[ "$TEST" != 1 ] && { tail -n 7 "$t_dir/own.pids" 2>/dev/null; echo "$$"; } >"$t_dir/own.pids.tmp" 2>/dev/null && mv -f "$t_dir/own.pids.tmp" "$t_dir/own.pids" 2>/dev/null

# ---------------------------------------------------------------- Disk
lap disk
disks=""
hostname=$(hostname)
# Agent 1.110.0: machine-id, gehasht (niet de id zelf): zo hoort een losse relay-agent bij de server waar hij op draait
mid=""
[ -r /etc/machine-id ] && mid=$(head -c 64 /etc/machine-id | tr -dc '0-9a-f' | sha256sum | cut -c1-32)
if [ "$HA_MODE" = 1 ]; then
    # In de add-on-container is df onbruikbaar (bind mounts); de Supervisor kent de data-partitie (GB)
    host_info=$(sv /host/info)
    if [ -n "$host_info" ]; then
        hostname=$(jq -r '.data.hostname // empty' <<<"$host_info")
        disks=$(jq -r '.data | select(.disk_total != null and .disk_total > 0)
            | "{\"mount\":\"/data\",\"total\":\(.disk_total * 1073741824 | floor),\"avail\":\(.disk_free * 1073741824 | floor)},"' <<<"$host_info")
    fi
else
    while read -r _fs total _used avail _pct mount; do
        [ -z "$mount" ] && continue
        disks+="{\"mount\":\"$(json_escape "$mount")\",\"total\":$total,\"avail\":$avail},"
    done < <(df -P -B1 -x tmpfs -x devtmpfs -x squashfs -x overlay -x efivarfs 2>/dev/null | tail -n +2)
fi

# ---------------------------------------------------------------- Wat vult de disk? (agent 1.129.0)
# RzSense vraagt per disk-check "0 <tab> diskscan <tab> drempel (%) <tab> mount [<tab> verzoek]". Zit die disk op of boven de drempel,
# dan zoekt de agent wat hem vult: de 5 grootste bestanden, de mappen (tot 3 niveaus diep) met de meeste ruimte, de
# verdeling direct onder de mount en wat sinds de vorige keer het meest groeide. Hooguit elke 6 uur (eerder als de disk
# 2 procentpunt voller werd), met de laagste voorrang (nice, ionice) en hooguit 60 seconden; daarna wat er tot dan
# gevonden was ("partial"). Alleen namen en groottes, nooit de inhoud. Netwerkschijven (NFS, SMB, FUSE) niet.
diskscan_json=""
ds_dir="$t_dir/diskscan"
if [ "$HA_MODE" = 0 ] && [ "$TEST" != 1 ] && [ -r "${t_cache-}" ] && grep -q $'^0\tdiskscan\t' "$t_cache" && mkdir -p "$ds_dir" 2>/dev/null; then
    ds_nice=(nice -n 19); command -v ionice >/dev/null 2>&1 && ds_nice+=(ionice -c 3)
    while IFS=$'\t' read -r ds_id ds_type ds_pct ds_mount ds_req; do
        [[ "${ds_req-}" =~ ^[0-9]+$ ]] || ds_req=0   # 1.130.0: verzoek van RzSense (Nu zoeken, of de disk groeit hard): meteen zoeken
        [ "$ds_id" = 0 ] && [ "$ds_type" = diskscan ] && [[ "$ds_pct" =~ ^[0-9]+$ ]] && [[ "$ds_mount" == /* ]] && [ -d "$ds_mount" ] || continue
        case "$(stat -f -c %T "$ds_mount" 2>/dev/null)" in nfs*|cifs|smb*|fuse*|9p|ceph|glusterfs|sshfs) continue ;; esac
        read -r ds_tot ds_av < <(df -P -B1 -- "$ds_mount" 2>/dev/null | awk 'NR == 2 { print $2, $4 }')
        [[ "${ds_tot-}" =~ ^[0-9]+$ ]] && [ "$ds_tot" -gt 0 ] && [[ "${ds_av-}" =~ ^[0-9]+$ ]] || continue
        ds_used=$(( (ds_tot - ds_av) * 100 / ds_tot ))
        [ "$ds_used" -ge "$ds_pct" ] || continue
        ds_key=$(printf '%s' "$ds_mount" | md5sum | cut -c1-12); ds_file="$ds_dir/$ds_key.json"
        ds_last=0; ds_lused=0
        [ -s "$ds_dir/$ds_key.meta" ] && read -r ds_last ds_lused <"$ds_dir/$ds_key.meta"
        [[ "$ds_last" =~ ^[0-9]+$ ]] || ds_last=0
        [[ "$ds_lused" =~ ^[0-9]+$ ]] || ds_lused=0
        if [ ! -s "$ds_file" ] || [ $(( $(date +%s) - ds_last )) -ge 21600 ] || [ "$ds_used" -ge $(( ds_lused + 2 )) ] || [ "$ds_req" -gt "$ds_last" ]; then
            ds_t0=$(date +%s)
            ds_rows=$(cd / && timeout -k 5 60 "${ds_nice[@]}" find "$ds_mount" -xdev -type f -printf '%s\t%h\t%p\n' 2>/dev/null </dev/null | LC_ALL=C awk -F'\t' -v root="${ds_mount%/}" '
                function san(s) { gsub(/[^ -~]|["\\]/, "?", s); return s }
                { s = $1 + 0; p = substr($0, length($1) + length($2) + 3); tot += s; nf++
                  # de 5 grootste bestanden
                  if (nb < 5) { bs[++nb] = s; bp[nb] = p }
                  else { lo = 1; for (i = 2; i <= 5; i++) if (bs[i] < bs[lo]) lo = i; if (s > bs[lo]) { bs[lo] = s; bp[lo] = p } }
                  # de map tot 3 niveaus onder de mount, en het eerste niveau
                  rel = substr($2, length(root) + 1); n = split(rel, q, "/"); k = root; k1 = ""
                  for (i = 2; i <= n && i <= 4; i++) { k = k "/" q[i]; if (i == 2) k1 = k }
                  d3[k == "" ? "/" : k] += s; d1[k1 == "" ? (root == "" ? "/" : root) : k1] += s }
                END { for (i = 1; i <= nb; i++) printf "F\t%.0f\t%s\n", bs[i], san(bp[i])
                      for (j = 1; j <= 50; j++) { b = ""; for (k in d3) if (!(k in u3) && (b == "" || d3[k] > d3[b])) b = k
                          if (b == "") break; u3[b] = 1; printf "D\t%.0f\t%s\n", d3[b], san(b) }
                      for (j = 1; j <= 8; j++) { b = ""; for (k in d1) if (!(k in u1) && (b == "" || d1[k] > d1[b])) b = k
                          if (b == "") break; u1[b] = 1; printf "T\t%.0f\t%s\n", d1[b], san(b) }
                      printf "N\t%.0f\t%d\n", tot, nf }')
            ds_secs=$(( $(date +%s) - ds_t0 ))
            ds_files=""; ds_dirs=""; ds_top=""; ds_grow=""; ds_n=0; ds_sum=0; ds_i=0
            while IFS=$'\t' read -r ds_k ds_s ds_p; do
                [[ "${ds_s-}" =~ ^[0-9]+$ ]] || continue
                case "$ds_k" in
                    F) ds_files+="[$ds_s,\"$ds_p\"]," ;;
                    D) ds_i=$((ds_i + 1)); [ "$ds_i" -le 5 ] && ds_dirs+="[$ds_s,\"$ds_p\"],"
                       ds_was=$(awk -F'\t' -v p="$ds_p" '$2 == p { print $1; exit }' "$ds_dir/$ds_key.dirs" 2>/dev/null)
                       [[ "${ds_was-}" =~ ^[0-9]+$ ]] && [ "$ds_s" -gt "$ds_was" ] && ds_grow+="$(( ds_s - ds_was ))"$'\t'"$ds_p"$'\n' ;;
                    T) ds_top+="[$ds_s,\"$ds_p\"]," ;;
                    N) ds_sum=$ds_s; ds_n=$ds_p ;;
                esac
            done <<<"$ds_rows"
            [ "$ds_i" -gt 0 ] && printf '%s\n' "$ds_rows" | awk -F'\t' '$1 == "D" { print $2 "\t" $3 }' >"$ds_dir/$ds_key.dirs" 2>/dev/null
            ds_grow=$(printf '%s' "$ds_grow" | sort -t $'\t' -k1,1nr | head -n 3 | awk -F'\t' 'NF == 2 { printf "[%s,\"%s\"],", $1, $2 }')
            printf '{"mount":"%s","at":%s,"secs":%s,"partial":%s,"used":%s,"n":%s,"sum":%s,"since":%s,"files":[%s],"dirs":[%s],"top":[%s],"grow":[%s]}' \
                "$(json_escape "$ds_mount")" "$ds_t0" "$ds_secs" "$( [ "$ds_secs" -ge 59 ] && echo 1 || echo 0)" "$ds_used" "${ds_n:-0}" "${ds_sum:-0}" \
                "$( [ "$ds_last" -gt 0 ] && echo "$ds_last" || echo null)" "${ds_files%,}" "${ds_dirs%,}" "${ds_top%,}" "${ds_grow%,}" >"$ds_file" 2>/dev/null
            printf '%s %s\n' "$ds_t0" "$ds_used" >"$ds_dir/$ds_key.meta" 2>/dev/null
        fi
        [ -s "$ds_file" ] && diskscan_json+="$(head -c 8000 "$ds_file"),"
    done <"$t_cache"
    [ -n "$diskscan_json" ] && diskscan_json="[${diskscan_json%,}]"
fi

# ---------------------------------------------------------------- Opruimen op verzoek (agent 1.130.0)
# RzSense vraagt (alleen in een versleuteld antwoord, na je wachtwoord) "0 <tab> dclean <tab> id <tab> actie <tab> mount".
# Alleen deze vaste acties, nooit een pad of commando van RzSense; de mount dient alleen om de vrijgekomen ruimte te meten.
# Elk verzoek één keer (het id staat in done). CLEANUP=0 in /etc/default/rzmon-agent: nooit (dan "niet toegestaan").
dclean_json=""
if [ "$HA_MODE" = 0 ] && [ "$TEST" != 1 ] && [ "$(id -u)" = 0 ] && [ -r "${t_cache-}" ] && mkdir -p "$ds_dir" 2>/dev/null \
   && IFS=$'\t' read -r _ _ dc_id dc_act dc_mount < <(grep -m1 $'^0\tdclean\t' "$t_cache") \
   && [[ "${dc_id-}" =~ ^[0-9]{1,16}$ ]] && [ "$dc_id" != "$(cat "$ds_dir/dclean.done" 2>/dev/null)" ]; then
    printf '%s\n' "$dc_id" >"$ds_dir/dclean.done" 2>/dev/null
    [[ "${dc_mount-}" == /* ]] && [ -d "$dc_mount" ] || dc_mount=/
    dc_free() { df -P -B1 -- "$dc_mount" 2>/dev/null | awk 'NR == 2 { print $4 }'; }
    dc_ok=0; dc_msg=""; dc_before=$(dc_free)
    if [ "$CLEANUP" = 0 ]; then
        dc_ok=2; dc_msg="CLEANUP=0"
    else
        case "$dc_act" in
            journal) command -v journalctl >/dev/null 2>&1 && dc_msg=$(timeout 120 journalctl --vacuum-size=500M 2>&1 | tail -n 1) && dc_ok=1 ;;
            docker) ctr_ok docker && dc_msg=$(ctrx 300 docker image prune -f 2>&1 | tail -n 1) && ctrx 300 docker builder prune -f >/dev/null 2>&1; [ -n "$dc_msg" ] && dc_ok=1 ;;
            podman) ctr_ok podman && dc_msg=$(ctrx 300 podman image prune -f 2>&1 | tail -n 1) && dc_ok=1 ;;
            pkgcache) if command -v apt-get >/dev/null 2>&1; then timeout 120 apt-get clean >/dev/null 2>&1 && dc_ok=1
                      elif command -v dnf >/dev/null 2>&1; then timeout 120 dnf clean packages >/dev/null 2>&1 && dc_ok=1
                      elif command -v yum >/dev/null 2>&1; then timeout 120 yum clean packages >/dev/null 2>&1 && dc_ok=1; fi ;;
            *) dc_msg="?" ;;
        esac
    fi
    dc_after=$(dc_free); dc_freed=0
    [[ "${dc_before-}" =~ ^[0-9]+$ ]] && [[ "${dc_after-}" =~ ^[0-9]+$ ]] && [ "$dc_after" -gt "$dc_before" ] && dc_freed=$(( dc_after - dc_before ))
    dclean_json=$(printf '{"id":%s,"action":"%s","ok":%s,"freed":%s,"msg":"%s"}' "$dc_id" "$(json_escape "${dc_act:0:20}")" "$dc_ok" "$dc_freed" \
        "$(json_escape "$(printf '%s' "$dc_msg" | LC_ALL=C tr -cd ' -~' | head -c 200)")")
    printf '%s' "$dclean_json" >"$ds_dir/dclean.json" 2>/dev/null
fi
# Het resultaat nog een paar rondes meesturen (een rapport kan verloren gaan); RzSense verwerkt elk id één keer
[ -z "$dclean_json" ] && [ -s "$ds_dir/dclean.json" ] && [ $(( $(date +%s) - $(stat -c %Y "$ds_dir/dclean.json" 2>/dev/null || echo 0) )) -lt 900 ] \
    && dclean_json=$(head -c 600 "$ds_dir/dclean.json")

# ---------------------------------------------------------------- Podman: voorbereiding
lap containers_prep
# Contexten: "root" (of de huidige gebruiker) plus gebruikers met rootless containers
podman_ctx=()
if [ "$PODMAN" != 0 ] && [ "$HA_MODE" = 0 ] && command -v podman >/dev/null 2>&1; then
    me=$(id -un)
    podman_ctx=("$( [ "$(id -u)" = 0 ] && echo root || echo "$me")")
    if [ "$(id -u)" = 0 ] && [ -n "$PODMAN_USERS" ]; then
        if [ "$PODMAN_USERS" = auto ]; then
            while IFS=: read -r u _ uid _ _ home _; do
                # Alleen gebruikers die echt containers hebben (een lege podman-map telt niet):
                # elke container heeft een map <driver>-containers/<id>/userdata (overlay, vfs, btrfs…)
                [ "$uid" -ge 1000 ] && [ "$uid" -lt 65534 ] \
                    && compgen -G "$home/.local/share/containers/storage/*-containers/*/userdata" >/dev/null && podman_ctx+=("$u")
            done < <(getent passwd 2>/dev/null)
        else
            for u in $PODMAN_USERS; do id -u "$u" >/dev/null 2>&1 && podman_ctx+=("$u"); done
        fi
    fi
fi
# Agent 1.69.0: Docker als extra context "docker" (alleen als de Docker-daemon draait)
# Agent 1.118.0: niet als "docker" eigenlijk Podman is (pakket podman-docker): dan stond elke container er twee keer
docker_is_podman() { timeout 5 docker --version 2>/dev/null | grep -qi podman; }
if [ "$DOCKER" != 0 ] && [ "$HA_MODE" = 0 ] && command -v docker >/dev/null 2>&1 && ctr_ok docker && ! docker_is_podman && timeout 5 docker info >/dev/null 2>&1; then
    podman_ctx+=(docker)
fi
pm() {  # pm <context> <podman-argumenten…>: podman als root, of als die gebruiker (rootless); context docker = docker
    local ctx=$1 uid
    shift
    if [ "$ctx" = docker ]; then
        ctrx 60 docker "$@"
    elif [ "$ctx" = root ] || [ "$ctx" = "$(id -un)" ]; then
        ctrx 60 podman "$@"
    else
        uid=$(id -u "$ctx")
        (cd / && if [ -d "/run/user/$uid" ]; then export XDG_RUNTIME_DIR="/run/user/$uid"; else unset XDG_RUNTIME_DIR; fi
         timeout 60 runuser -u "$ctx" -- podman "$@")
    fi
}
# Ruwe tellers per draaiende container; twee metingen → actueel CPU-gebruik (zoals podman stats).
# Netwerk via {{.NetIO}} ("27.2MB / 25.1MB"): podman 5 heeft NetInput/NetOutput weggehaald, en een
# onbekend veld laat podman na de eerste container stoppen (dan kregen alleen die cijfers).
# Docker meet CPU zelf (in %): die waarde gaat als twee "metingen" (0 en pct·10⁶ op 10⁸) door dezelfde berekening.
# Geheugen staat bij Docker in MiB/GiB, netwerk en disk in kB/MB: hier alles naar bytes.
docker_bytes='function db(s,  n, u) { if (!match(s, /^[0-9.]+[a-zA-Z]*/)) return 0; s = substr(s, 1, RLENGTH); n = s + 0; u = s; sub(/^[0-9.]+/, "", u); u = tolower(u)
    return n * (u == "kib" ? 1024 : u == "mib" ? 1048576 : u == "gib" ? 1073741824 : u == "tib" ? 1099511627776 : u == "kb" ? 1e3 : u == "mb" ? 1e6 : u == "gb" ? 1e9 : u == "tb" ? 1e12 : 1) }'
podman_stats() {  # podman_stats [a|b]
    local ctx
    for ctx in "${podman_ctx[@]}"; do
        if [ "$ctx" = docker ]; then
            if [ "${1:-b}" = a ]; then
                pm docker ps -q --no-trunc 2>/dev/null | sed 's/^/S|docker|/; s/$/|0|0|0|0|0B \/ 0B|0|0|0/'
            else
                pm docker stats --no-stream --no-trunc --format '{{.ID}}|{{.CPUPerc}}|{{.MemUsage}}|{{.NetIO}}|{{.BlockIO}}|{{.PIDs}}' 2>/dev/null |
                    awk -F'|' "$docker_bytes"'{ c = $2; sub(/%/, "", c); split($3, m, " / "); split($5, b, " / ")
                        printf "S|docker|%s|%.0f|100000000|%.0f|%.0f|%s|%.0f|%.0f|%s\n", $1, c * 1e6, db(m[1]), db(m[2]), $4, db(b[1]), db(b[2]), $6 }'
            fi
            continue
        fi
        pm "$ctx" stats --no-stream --no-trunc --format '{{.ContainerStats.ContainerID}}|{{.ContainerStats.CPUNano}}|{{.ContainerStats.SystemNano}}|{{.ContainerStats.MemUsage}}|{{.ContainerStats.MemLimit}}|{{.NetIO}}|{{.ContainerStats.BlockInput}}|{{.ContainerStats.BlockOutput}}|{{.ContainerStats.PIDs}}' 2>/dev/null \
            | sed "s/^/S|$ctx|/"
    done
}
pod_stats_a=""
[ ${#podman_ctx[@]} -gt 0 ] && pod_stats_a=$(podman_stats a)

# ---------------------------------------------------------------- CPU
lap cpu
# CPU-gebruik over 2 seconden uit /proc/stat (idle = idle + iowait)
# Agent 1.129.0: in dezelfde 2 seconden ook per proces (wie veroorzaakt het?), zie "Grootste gebruikers" hieronder
top_s1=""
[ "$HA_MODE" = 0 ] && [ "${RZ_NO_TOP-}" != 1 ] && top_s1=$(cat /proc/[0-9]*/stat 2>/dev/null)
read -r _ u1 n1 s1 i1 w1 q1 sq1 st1 _ < /proc/stat
sleep 2
read -r _ u2 n2 s2 i2 w2 q2 sq2 st2 _ < /proc/stat
top_s2=""
[ -n "$top_s1" ] && top_s2=$(cat /proc/[0-9]*/stat 2>/dev/null)
t1=$((u1+n1+s1+i1+w1+q1+sq1+${st1:-0})); t2=$((u2+n2+s2+i2+w2+q2+sq2+${st2:-0}))
idle=$(( (i2+w2) - (i1+w1) )); total=$(( t2 - t1 ))
cpu_pct=$(awk -v i="$idle" -v t="$total" 'BEGIN { printf "%.1f", (t > 0 ? (1 - i / t) * 100 : 0) }')
read -r l1 l5 l15 _ < /proc/loadavg
cores=$(grep -c '^cpu[0-9]' /proc/stat)

# ---------------------------------------------------------------- RAM
lap ram
# Geheugen uit /proc/meminfo (kB -> bytes)
mem=$(awk '/^(MemTotal|MemAvailable|SwapTotal|SwapFree):/ { v[$1] = $2 * 1024 }
    END { printf "{\"total\":%.0f,\"avail\":%.0f,\"swap_total\":%.0f,\"swap_free\":%.0f}",
          v["MemTotal:"], v["MemAvailable:"], v["SwapTotal:"], v["SwapFree:"] }' /proc/meminfo)

# ---------------------------------------------------------------- Grootste gebruikers (agent 1.129.0)
lap top
# Wie gebruikt de CPU en het geheugen: per programmanaam (12 php-fpm-processen tellen samen) de CPU over dezelfde
# 2 seconden als de CPU-meting hierboven (% van één core) en het geheugen (RSS). De 5 grootste van elk, met een
# voorbeeld-PID, de systemd-dienst of container waar hij bij hoort, de gebruiker en het begin van de opdrachtregel.
# RzSense zet dit in de melding als de CPU- of RAM-check te hoog is. Kernelthreads tellen niet mee.
top_json=""
if [ -n "$top_s2" ]; then
    top_rows=$({ printf '%s\n' "$top_s1"; echo '@@'; printf '%s\n' "$top_s2"; } | LC_ALL=C awk -v pg="$(( $(getconf PAGESIZE 2>/dev/null || echo 4096) / 1024 ))" '
        $0 == "@@" { two = 1; next }
        { a = index($0, "("); if (!a || !match($0, /\)[^)]*$/)) next
          pid = substr($0, 1, a - 2) + 0; comm = substr($0, a + 1, RSTART - a - 1)
          split(substr($0, RSTART + 2), f, " ")     # f[1] status, f[2] ppid … f[12] utime, f[13] stime, f[22] rss
          t = f[12] + f[13]
          if (!two) { t1[pid] = t; next }
          if (pid == 2 || f[2] == 2) next
          d = (pid in t1) ? t - t1[pid] : t; if (d < 0) d = 0     # nieuw in deze 2 s: alles wat hij al deed
          r = f[22] * pg; gsub(/[^ -~]|["\\]/, "?", comm)
          n[comm]++; c[comm] += d; m[comm] += r
          if (!(comm in pc) || d > bd[comm]) { pc[comm] = pid; bd[comm] = d }
          if (!(comm in pm) || r > br[comm]) { pm[comm] = pid; br[comm] = r } }
        END { for (k = 1; k <= 5; k++) {           # de 5 grootste op CPU (minstens 1%) en op geheugen
                bc = ""; bm = ""
                for (g in n) { if (!(g in sc) && c[g] >= 2 && (bc == "" || c[g] > c[bc])) bc = g
                               if (!(g in sm) && (bm == "" || m[g] > m[bm])) bm = g }
                if (bc != "") sc[bc] = 1
                if (bm != "") sm[bm] = 1 }
              for (g in n) if ((g in sc) || (g in sm)) printf "%s\t%d\t%d\t%.1f\t%d\n", g, n[g], ((g in sc) ? pc[g] : pm[g]), c[g] / 2, m[g] }')
    while IFS=$'\t' read -r tp_n tp_k tp_pid tp_cpu tp_rss; do
        [[ "$tp_pid" =~ ^[0-9]+$ ]] || continue
        tp_args=$(tr '\0' ' ' <"/proc/$tp_pid/cmdline" 2>/dev/null | LC_ALL=C tr -cd '\40-\176' | head -c 160)
        tp_user=$(stat -c %U "/proc/$tp_pid" 2>/dev/null)
        # Systemd-dienst of container uit de cgroup: …/mariadb.service, …/docker-<id>.scope, …/libpod-<id>.scope
        tp_cg=$(tail -n 1 "/proc/$tp_pid/cgroup" 2>/dev/null); tp_cg=${tp_cg##*:}; tp_unit=""; tp_ctr=""
        if [[ "$tp_cg" =~ (docker|libpod)-([0-9a-f]{12})[0-9a-f]*\.scope ]]; then tp_ctr=${BASH_REMATCH[2]}
        elif [[ "$tp_cg" =~ /docker/([0-9a-f]{12})[0-9a-f]* ]]; then tp_ctr=${BASH_REMATCH[1]}
        elif [[ "$tp_cg" =~ ([A-Za-z0-9@._:-]+\.service) ]]; then tp_unit=${BASH_REMATCH[1]}
        fi
        # De naam van de container (anders alleen het begin van zijn id)
        if [ -n "$tp_ctr" ]; then
            for tp_e in docker podman; do
                tp_nm=$(ctrx 5 "$tp_e" inspect --format '{{.Name}}' "$tp_ctr" 2>/dev/null | head -n 1 | tr -cd 'A-Za-z0-9_.-')
                [ -n "$tp_nm" ] && { tp_ctr=$tp_nm; break; }
            done
        fi
        top_json+="{\"n\":\"$(json_escape "$tp_n")\",\"k\":$tp_k,\"pid\":$tp_pid,\"cpu\":$tp_cpu,\"rss\":$tp_rss,\"user\":\"$(json_escape "$tp_user")\",\"unit\":\"$(json_escape "$tp_unit")\",\"ctr\":\"$(json_escape "$tp_ctr")\",\"args\":\"$(json_escape "$tp_args")\"},"
    done <<<"$top_rows"
    top_json="[${top_json%,}]"
fi
# ZFS houdt een groot deel van het geheugen vast als cache (ARC); Linux telt dat niet als "beschikbaar". RzSense noemt het
# in de RAM-melding, want dan is "bijna vol" meestal geen probleem.
zfs_arc=$(awk '$1 == "size" { print $3; exit }' /proc/spl/kstat/zfs/arcstats 2>/dev/null)
[[ "$zfs_arc" =~ ^[0-9]+$ ]] || zfs_arc=""
unset top_s1 top_s2 top_rows

# ---------------------------------------------------------------- Poorten
lap ports
# Luisterende TCP-poorten (procesnamen alleen zichtbaar als root, niet in de HA-add-on)
ports=""
if command -v ss >/dev/null 2>&1; then
    ports=$(ss_listen t | awk '{
        local = $4; port = local; sub(/.*:/, "", port); addr = local; sub(/:[^:]*$/, "", addr)
        gsub(/[\[\]"]/, "", addr); proc = ""
        if (match($0, /users:\(\("[^"]+"/)) { proc = substr($0, RSTART + 9, RLENGTH - 10) }
        key = port "|" addr
        if (port ~ /^[0-9]+$/ && !(key in seen)) {
            seen[key] = 1
            printf "{\"port\":%s,\"addr\":\"%s\",\"proc\":\"%s\"},", port, addr, proc
        }
    }')
fi

# Wat in RzSense is ingesteld (zie "Instellingen uit RzSense" bovenaan): hier alleen de regels voor services.
declare -A manual_ports=()
declare -A ival_by_id=()   # interval per check (s), voor zware onderdelen: diepere controle, extra tests, logs
rz_services=""
[ -r "${t_cache-}" ] && while IFS=$'\t' read -r t_id t_type t_target t_expect; do
    [ "$t_type" = ival ] && [[ "$t_id" =~ ^[0-9]+$ ]] && [[ "$t_target" =~ ^[0-9]+$ ]] && ival_by_id[$t_id]=$t_target
    [ "$HA_MODE" = 0 ] || continue
    [ "$t_type" = ports ] && manual_ports["$t_target"]+=" $t_expect"
    [ "$t_type" = svc ] && [[ "$t_target" =~ ^[A-Za-z0-9@._:-]+$ ]] && rz_services+=" $t_target"
done <"$t_cache"
# Interval per service (via de check-id van de service-check; bij meer checks op dezelfde service: de kortste)
declare -A ival_by_svc=()
[ -r "${t_cache-}" ] && while IFS=$'\t' read -r t_id t_type t_target _; do
    [ "$t_type" = svc ] && [ -n "${ival_by_id[$t_id]-}" ] || continue
    [ -z "${ival_by_svc[$t_target]-}" ] || [ "${ival_by_id[$t_id]}" -lt "${ival_by_svc[$t_target]}" ] && ival_by_svc[$t_target]=${ival_by_id[$t_id]}
done <"$t_cache"
due_cached() {  # due_cached <bestand> <interval>: 0 = vorige uitkomst is nog vers genoeg (niet opnieuw doen)
    [ -n "$2" ] && [ -s "$1" ] && [ $(( $(date +%s) - $(stat -c %Y "$1") )) -lt $(( $2 - 5 )) ]
}
# Te bewaken services: die met een service-check in RzSense, plus (verouderd) SERVICES uit de instellingen
svc_all=$(printf '%s\n' $SERVICES $rz_services | awk 'NF && !seen[$0]++' | tr '\n' ' ')

# ---------------------------------------------------------------- Zelf herstellen (agent 1.62.0)
lap heal
# Per check in RzSense aan te zetten (✎ → 🩹 Zelf herstellen). Een service of container die niet draait, herstart de
# agent hier, vóór het rapport: lukt dat, dan blijft de check in RzSense OK en komt er een ℹ️-melding; lukt het niet, dan
# gaat de gewone melding uit. Een eigen herstelcommando (HEAL_DIR) start de agent alleen op verzoek van RzSense, in een
# versleuteld antwoord, als die check misgaat (zie "Versturen"). Hooguit één poging per 10 minuten en 3 per dag per check.
heal_dir="$t_dir/heal"
heal_ok() {  # heal_ok <check-id>: mag er nu een poging?
    local f="$heal_dir/$1.tries" now n last
    now=$(date +%s)
    [ -r "$f" ] || return 0
    n=$(awk -v t=$(( now - 86400 )) '$1 > t' "$f" | wc -l)
    last=$(tail -n 1 "$f")
    [ "$n" -lt 3 ] && [ $(( now - ${last:-0} )) -ge 600 ]
}
heal_log() {  # heal_log <check-id> <ok: 0/1> <bericht>: poging onthouden, en de uitkomst gaat mee met het volgende rapport
    mkdir -p "$heal_dir" 2>/dev/null || return 0
    date +%s >>"$heal_dir/$1.tries"
    tail -n 5 "$heal_dir/$1.tries" >"$heal_dir/$1.tmp" 2>/dev/null && mv -f "$heal_dir/$1.tmp" "$heal_dir/$1.tries"
    printf '{"id":%s,"ok":%s,"t":%s,"m":"%s"}\n' "$1" "$2" "$(date +%s)" "$(json_escape "$(printf '%s' "$3" | tr '\n\t' '  ' | cut -c1-200)")" >>"$heal_dir/done"
}
# Agent 1.123.6: een vaste schrijfactie buiten de afscherming van de eigen dienst. De service draait met ProtectSystem=full,
# waardoor /etc alleen-lezen is: tijdelijk sudo (/etc/sudoers.d) en een account vergrendelen (usermod: /etc/shadow) lukten
# daardoor niet onder systemd. Alleen die commando's lopen via een tijdelijke systemd-eenheid; de rest van de ronde blijft
# afgeschermd. Zonder systemd (cron, TrueNAS) of als /etc gewoon schrijfbaar is: rechtstreeks.
# OUTSIDE_PROBE is er alleen voor de tests (een map die niet schrijfbaar is).
outside() {  # outside <commando> <argumenten…>
    if [ -n "${INVOCATION_ID-}" ] && command -v systemd-run >/dev/null 2>&1 && [ ! -w "${OUTSIDE_PROBE:-/etc}" ]; then
        systemd-run --quiet --collect --wait --pipe "$@" </dev/null
    else
        "$@"
    fi
}
# Agent 1.89.0: logboek van wat de agent zelf op deze server verandert (firewall, EDR-regels, en later ransomware, updates,
# sudo …). Elke regel krijgt een eigen kenmerk; hij gaat mee met het volgende rapport en blijft bewaard tot RzSense hem heeft
# (hooguit 2000 regels; daarboven de oudste weg). RzSense toont hem in de Agent Manager (Logboek).
act_n=0
act_log() {  # act_log <onderdeel> <ok: 1 gelukt, 0 mislukt, 2 info> <actie> [detail]
    act_n=$(( act_n + 1 ))
    printf '{"id":"%s","t":%s,"m":"%s","ok":%s,"a":"%s","d":"%s"}\n' "$(date +%s)-$$-$act_n-$RANDOM" "$(date +%s)" "$(printf '%s' "$1" | tr -dc 'a-z')" \
        "$(printf '%s' "$2" | tr -dc '012' | cut -c1)" "$(json_escape "$(printf '%s' "$3" | tr '\n\t' '  ' | cut -c1-80)")" \
        "$(json_escape "$(printf '%s' "${4-}" | tr '\n\t' '  ' | cut -c1-900)")" >>"$t_dir/act.log" 2>/dev/null
    if [ "$(wc -l <"$t_dir/act.log" 2>/dev/null || echo 0)" -gt 2000 ]; then
        tail -n 2000 "$t_dir/act.log" >"$t_dir/act.log.tmp" 2>/dev/null && mv -f "$t_dir/act.log.tmp" "$t_dir/act.log"
    fi
}
heal_cmd_ok() {  # heal_cmd_ok <pad>: alleen uitvoerbaar, van root en niet door anderen te wijzigen
    [ -f "$1" ] && [ ! -L "$1" ] && [ -x "$1" ] && [ "$(stat -c '%u' "$1")" = 0 ] && ! find "$1" -perm /022 | grep -q .
}
if [ "$HA_MODE" = 0 ] && [ "$HEAL" != 0 ] && [ "$TEST" != 1 ] && [ "$(id -u)" = 0 ] && [ -r "${t_cache-}" ]; then
    while IFS=$'\t' read -r h_id h_type h_kind h_target; do
        [ "$h_type" = heal ] && [[ "$h_id" =~ ^[0-9]+$ ]] || continue
        if [ "$h_kind" = svc ] && [[ "$h_target" =~ ^[A-Za-z0-9@._:-]+$ ]] && command -v systemctl >/dev/null 2>&1; then
            h_st=$(systemctl is-active "$h_target" 2>/dev/null)
            [ "$h_st" = failed ] || [ "$h_st" = inactive ] || continue
            heal_ok "$h_id" || continue
            timeout 60 systemctl restart "$h_target" >/dev/null 2>&1 && sleep 5
            h_st2=$(systemctl is-active "$h_target" 2>/dev/null)
            if [ "$h_st2" = active ]; then heal_log "$h_id" 1 "service $h_target was $h_st, herstart gelukt"
            else heal_log "$h_id" 0 "service $h_target was $h_st, herstart mislukt (nu ${h_st2:-onbekend})"; fi
        elif [ "$h_kind" = ctr ] && [[ "$h_target" =~ ^([a-z_][a-z0-9_.-]*)/([A-Za-z0-9][A-Za-z0-9_.-]*)$ ]] && [ ${#podman_ctx[@]} -gt 0 ]; then
            h_ctx=${BASH_REMATCH[1]}; h_name=${BASH_REMATCH[2]}
            [ "$h_ctx" = root ] || id -u "$h_ctx" >/dev/null 2>&1 || continue
            h_st=$(pm "$h_ctx" inspect --format '{{.State.Status}}' "$h_name" 2>/dev/null | head -n 1)
            case "$h_st" in exited|stopped|created|dead) ;; *) continue ;; esac
            heal_ok "$h_id" || continue
            pm "$h_ctx" start "$h_name" >/dev/null 2>&1 && sleep 5
            h_st2=$(pm "$h_ctx" inspect --format '{{.State.Status}}' "$h_name" 2>/dev/null | head -n 1)
            if [ "$h_st2" = running ]; then heal_log "$h_id" 1 "container $h_name was $h_st, gestart"
            else heal_log "$h_id" 0 "container $h_name was $h_st, starten mislukt (nu ${h_st2:-onbekend})"; fi
        fi
    done <"$t_cache"
fi

# ---------------------------------------------------------------- Services
lap services
services=""
if [ "$HA_MODE" = 1 ]; then
    core_state=failed
    sv /core/api/ >/dev/null && core_state=active
    services+="\"homeassistant\":\"$core_state\","

    sup_info=$(sv /supervisor/info)
    [ -z "$sup_info" ] && sup_info='{}'
    sup_state=$(jq -r 'if .data.healthy == false then "unhealthy" else "active" end' <<<"$sup_info" 2>/dev/null)
    services+="\"supervisor\":\"${sup_state:-unknown}\","

    addons=$(sv /addons)
    if [ -n "$addons" ]; then
        services+=$(jq -r '.data.addons[]
            | "\(("addon:" + .slug) | tojson):\((if .state == "started" then "active" else (.state // "unknown") end) | tojson),"' \
            <<<"$addons" | tr -d '\n')
    fi

    # Plugins van de Supervisor (DNS, Audio, CLI, Multicast, Observer): draaien ze (statistieken beschikbaar)
    # en is er een update. De statistieken worden hieronder ook voor de containers gebruikt.
    declare -A pl_stats=()
    plugin_upd=""
    for p in dns audio cli multicast observer; do
        p_info=$(sv "/$p/info") || continue
        pl_stats[$p]=$(sv "/$p/stats" | jq -c '.data // empty' 2>/dev/null)
        services+="\"plugin:$p\":\"$([ -n "${pl_stats[$p]}" ] && echo active || echo failed)\","
        jq -e '.data.update_available == true' <<<"$p_info" >/dev/null 2>&1 && plugin_upd+=" Plugin-$p"
    done

    # Beschikbare updates (Core, Supervisor, OS, plugins en add-ons) → WARNING in RzSense
    updates=$( {
        sv /core/info | jq -r 'select(.data.update_available) | "Core \(.data.version_latest)"'
        jq -r 'select(.data.update_available) | "Supervisor"' <<<"$sup_info"
        sv /os/info | jq -r 'select(.data.update_available) | "OS \(.data.version_latest)"'
        [ -n "$addons" ] && jq -r '.data.addons[] | select(.update_available) | .name' <<<"$addons"
        for p in $plugin_upd; do echo "$p"; done
    } 2>/dev/null | paste -sd, - | sed 's/,/, /g')
    if [ -n "$updates" ]; then
        services+="\"updates\":\"$(json_escape "update-available: $updates")\","
    else
        services+="\"updates\":\"active\","
    fi
else
    for s in $svc_all; do
        state=$(systemctl is-active "$s" 2>/dev/null)
        services+="\"$(json_escape "$s")\":\"$(json_escape "${state:-unknown}")\","
    done
fi

# Overzicht van de services op deze server (aan bij het opstarten, of draaiend), om in RzSense uit te kiezen.
# Formaat: [naam, status, enabled]
svc_list=""
if [ "$HA_MODE" = 0 ] && command -v systemctl >/dev/null 2>&1; then
    svc_list=$({ systemctl list-unit-files --type=service --no-legend --no-pager 2>/dev/null | awk '{ print "F", $1, $2 }'
                 systemctl list-units --type=service --all --no-legend --no-pager --plain 2>/dev/null | awk '{ print "U", $1, $3 }'; } |
        awk '$2 ~ /\.service$/ && $2 !~ /@\.service$/ { n = $2; sub(/\.service$/, "", n)
                 if (n !~ /^[A-Za-z0-9@._:-]+$/) next   # bv. systemd-fsck@dev-disk-by\x2duuid…: backslash breekt de JSON
                 if ($1 == "F") en[n] = $3; else st[n] = $3; names[n] = 1 }
             END { for (n in names) if (en[n] == "enabled" || st[n] == "active" || (st[n] == "failed" && en[n] != "disabled"))
                       printf "[\"%s\",\"%s\",%d],", n, (n in st ? st[n] : "inactive"), en[n] == "enabled" }' 2>/dev/null)
fi
# Home Assistant: Core, Supervisor, add-ons en updates als lijst om uit te kiezen
if [ "$HA_MODE" = 1 ] && [ -n "$services" ]; then
    svc_list=$(jq -r 'to_entries[] | "[\(.key | tojson),\((if .value == "active" then "active" elif (.value | test("update-available")) then "update" else .value end) | tojson),1],"' \
        <<<"{${services%,}}" 2>/dev/null | tr -d '\n')
fi

