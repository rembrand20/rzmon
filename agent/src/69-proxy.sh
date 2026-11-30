# ---------------------------------------------------------------- Reverse proxy beschermen (agent 1.97.0, RzSense 1.254.0)
lap proxy
# Alleen op een server die in RzSense de rol "reverse proxy" heeft (regel "0 <tab> proxy <tab> on|off"). De agent herkent
# de proxy (SWAG of Nginx Proxy Manager, in Podman of Docker), leest de sites uit en voert het beleid per site door:
#   0 <tab> proxylan <tab> netwerken                 je LAN (adminpagina's mogen alleen daarvandaan)
#   0 <tab> proxysite <tab> site <tab> off|paths|site <tab> /pad,/pad|- <tab> off|normal|strict|app <tab> 0|1 (slechte bots)
#   0 <tab> proxyblock <tab> site|* <tab> /pad,/pad   (agent 1.100.0: virtual patching, paden met een bekend lek tijdelijk
#                                                      dicht voor iedereen buiten je netwerk; * = alle sites)
# Veilig doorvoeren:
#  - alleen eigen bestanden (rzsense-http.conf en de map rzsense/), plus één gemarkeerde regel (# rzsense-hook) in de
#    proxy die naar het eigen bestand verwijst (SWAG: ssl.conf, die in elke HTTPS-site zit; NPM: custom/http.conf en
#    custom/server_proxy.conf). Een kopie van alles wat verandert gaat eerst naar de cachemap;
#  - eerst "nginx -t" in de container; pas als dat goed is herladen; daarna kijken of de sites nog antwoorden. Antwoordt een
#    site die eerst werkte daarna niet meer (5xx of geen verbinding), dan gaat de vorige versie terug;
#  - "off" (of de rol uit in RzSense) haalt alles weer weg. Uit op de server: PROXY_GUARD=0 in /etc/default/rzmon-agent.
# Instelbaar in /etc/default/rzmon-agent: PROXY_CTR (welke container), PROXY_HTTPS_PORT (standaard 443), PROXY_CPATH (de
# configmap zoals de container hem ziet; standaard /config/nginx bij SWAG en /data bij NPM).
# Andere proxy's (Traefik, Caddy) worden herkend en gemeld als "nog niet ondersteund".
proxy_json=""
if [ "$HA_MODE" = 0 ] && [ "$(id -u)" = 0 ] && [ "${PROXY_GUARD:-1}" != 0 ] && [ -r "${t_cache-}" ] && grep -q $'^0\tproxy\t' "$t_cache"; then
    px_mode=$(awk -F'\t' '$1 == "0" && $2 == "proxy" { print $3; exit }' "$t_cache")
    px_kind=none; px_eng=""; px_ctr=""; px_root=""; px_cpath=""; px_state=pending; px_msg=""; px_sites=""; px_hook=0
    px_port=443; [[ "${PROXY_HTTPS_PORT-}" =~ ^[0-9]{1,5}$ ]] && px_port=$PROXY_HTTPS_PORT   # waar de sites op deze server antwoorden (controle na het herladen)
    px_find() {  # px_find <image-patroon> → "engine naam" van de eerste draaiende container (eerst podman, dan docker)
        local e out
        for e in podman docker; do
            command -v "$e" >/dev/null 2>&1 || continue
            out=$(ctrx 15 "$e" ps --format '{{.Names}} {{.Image}}' 2>/dev/null | awk -v p="$1" 'tolower($2) ~ p { print $1; exit }')
            [ -n "$out" ] && { echo "$e $out"; return 0; }
        done
        return 1
    }
    px_mount() {  # px_mount <engine> <container> <pad in de container> → map op de host
        ctrx 15 "$1" inspect -f '{{range .Mounts}}{{.Destination}} {{.Source}}{{"\n"}}{{end}}' "$2" 2>/dev/null | awk -v d="$3" '$1 == d { print $2; exit }'
    }
    px_env() {  # px_env <engine> <container> <naam> → waarde van een omgevingsvariabele van de container
        ctrx 15 "$1" inspect -f '{{range .Config.Env}}{{println .}}{{end}}' "$2" 2>/dev/null | sed -n "s/^$3=//p" | head -n 1
    }
    # 1. Welke proxy? (PROXY_CTR in /etc/default/rzmon-agent wijst er zelf een aan)
    if [ -n "${PROXY_CTR-}" ] && [[ "$PROXY_CTR" =~ ^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$ ]]; then
        for e in podman docker; do command -v "$e" >/dev/null 2>&1 && ctrx 15 "$e" inspect "$PROXY_CTR" >/dev/null 2>&1 && { px_eng=$e; px_ctr=$PROXY_CTR; break; }; done
        if [ -n "$px_ctr" ]; then
            if [ -n "$(px_mount "$px_eng" "$px_ctr" /config)" ]; then px_kind=swag; else px_kind=npm; fi
        fi
    elif r=$(px_find 'swag|letsencrypt'); then px_kind=swag; px_eng=${r%% *}; px_ctr=${r#* }
    elif r=$(px_find 'nginx-proxy-manager|jc21/'); then px_kind=npm; px_eng=${r%% *}; px_ctr=${r#* }
    elif r=$(px_find 'traefik'); then px_kind=traefik; px_eng=${r%% *}; px_ctr=${r#* }
    elif r=$(px_find 'caddy'); then px_kind=caddy; px_eng=${r%% *}; px_ctr=${r#* }
    fi
    case "$px_kind" in
        swag) m=$(px_mount "$px_eng" "$px_ctr" /config); [ -n "$m" ] && px_root="$m/nginx"; px_cpath="${PROXY_CPATH:-/config/nginx}" ;;
        npm) m=$(px_mount "$px_eng" "$px_ctr" /data); [ -n "$m" ] && px_root="$m"; px_cpath="${PROXY_CPATH:-/data}" ;;
    esac
    if [ "$px_kind" = none ]; then
        px_state=unsupported; px_msg="geen reverse proxy gevonden (SWAG of Nginx Proxy Manager in Podman of Docker)"
    elif [ "$px_kind" = traefik ] || [ "$px_kind" = caddy ]; then
        px_state=unsupported; px_msg="$px_kind wordt herkend maar nog niet ondersteund"
    elif [ -z "$px_root" ] || [ ! -d "$px_root" ]; then
        px_state=error; px_msg="de configmap van $px_ctr is niet gevonden op deze server"
    fi
    # 2. Sites uitlezen: naam (server_name), alle namen, de app erachter en het bestand
    if [ -n "$px_root" ] && [ -d "$px_root" ]; then
        px_url=""; [ "$px_kind" = swag ] && px_url=$(px_env "$px_eng" "$px_ctr" URL | tr -dc 'A-Za-z0-9.-' | tr 'A-Z' 'a-z')
        if [ "$px_kind" = swag ]; then px_glob=("$px_root"/proxy-confs/*.conf "$px_root"/site-confs/*.conf)
        else px_glob=("$px_root"/nginx/proxy_host/*.conf); fi
        px_n=0; declare -A px_alias=()
        for f in "${px_glob[@]}"; do
            [ -f "$f" ] || continue
            case "${f##*/}" in *.sample|rzsense-*) continue ;; esac
            names=$(sed -n 's/^[[:space:]]*server_name[[:space:]]\+\([^;]*\);.*/\1/p' "$f" | tr ' ' '\n' | tr 'A-Z' 'a-z' \
                | grep -E '^(\*\.)?[a-z0-9-]+(\.[a-z0-9-]+)*(\.\*)?$' | sort -u | head -n 10)
            [ -n "$names" ] || continue
            if [ "$px_kind" = swag ]; then
                up=$(sed -n 's/^[[:space:]]*set[[:space:]]\+\$upstream_app[[:space:]]\+\([^;]*\);.*/\1/p' "$f" | head -n 1)
                up+=":$(sed -n 's/^[[:space:]]*set[[:space:]]\+\$upstream_port[[:space:]]\+\([^;]*\);.*/\1/p' "$f" | head -n 1)"
            else
                up=$(sed -n 's/^[[:space:]]*set[[:space:]]\+\$server[[:space:]]\+"\?\([^";]*\)"\?;.*/\1/p' "$f" | head -n 1)
                up+=":$(sed -n 's/^[[:space:]]*set[[:space:]]\+\$port[[:space:]]\+\([^;]*\);.*/\1/p' "$f" | head -n 1)"
            fi
            [ "$up" = ":" ] && up=""
            first=$(head -n 1 <<<"$names")
            px_alias[$first]=$(tr '\n' ' ' <<<"$names")
            px_sites+="{\"name\":\"$(json_escape "$first")\",\"names\":[$(awk '{ printf "%s\"%s\"", (n++ ? "," : ""), $0 }' <<<"$names")],\"up\":\"$(json_escape "${up:0:100}")\",\"file\":\"$(json_escape "${f##*/}")\"},"
            px_n=$((px_n + 1)); [ "$px_n" -ge 200 ] && break
        done
    fi
    # Bestanden van RzSense en de haakjes in de proxy
    if [ "$px_kind" = swag ]; then
        px_http="$px_root/site-confs/rzsense-http.conf"; px_srv="$px_root/rzsense/server.conf"
        px_hooks=("$px_root/ssl.conf:server")
    else
        px_http="$px_root/rzsense/http.conf"; px_srv="$px_root/rzsense/server.conf"
        px_hooks=("$px_root/nginx/custom/http.conf:http" "$px_root/nginx/custom/server_proxy.conf:server")
    fi
    px_hook_line() {  # px_hook_line http|server → de include-regel (pad zoals de container het ziet)
        if [ "$px_kind" = swag ]; then echo "include $px_cpath/rzsense/server.conf; # rzsense-hook"
        elif [ "$1" = http ]; then echo "include $px_cpath/rzsense/http.conf; # rzsense-hook"
        else echo "include $px_cpath/rzsense/server.conf; # rzsense-hook"; fi
    }
    px_hooked() { local h; for h in "${px_hooks[@]}"; do grep -q '# rzsense-hook' "${h%%:*}" 2>/dev/null || return 1; done; return 0; }
    px_hooked && px_hook=1
    px_exec() { ctrx 30 "$px_eng" exec "$px_ctr" "$@"; }
    px_codes() {  # per site met een vaste naam (of naam.* met URL): HTTP-code via 127.0.0.1:443 → "naam code" per regel
        local n h code
        while IFS= read -r n; do
            h=$n
            if [[ "$h" == *'.*' ]]; then [ -n "$px_url" ] || continue; h="${h%.\*}.$px_url"; fi
            [[ "$h" == '*.'* ]] && continue
            code=$(curl -sk --noproxy '*' -o /dev/null -w '%{http_code}' --max-time 5 --resolve "$h:$px_port:127.0.0.1" "https://$h:$px_port/" 2>/dev/null)
            echo "$n ${code:-000}"
        done < <(grep -o '"name":"[^"]*"' <<<"$px_sites" | cut -d'"' -f4 | head -n 15)
    }
    px_backup() {  # kopie van alles wat verandert (bestaat het niet, dan een leeg merkteken)
        local b="$t_dir/proxy.bak" f h
        rm -rf "$b"; mkdir -p "$b"; chmod 700 "$b"
        for f in "$px_http" "$px_srv" "${px_hooks[@]%%:*}"; do
            h="$b/$(printf '%s' "$f" | md5sum | cut -c1-16)"
            if [ -f "$f" ]; then cp -p -- "$f" "$h"; else : >"$h.absent"; fi
            printf '%s\n' "$f" >>"$b/list"
        done
    }
    px_restore() {
        local b="$t_dir/proxy.bak" f h
        [ -s "$b/list" ] || return 1
        while IFS= read -r f; do
            h="$b/$(printf '%s' "$f" | md5sum | cut -c1-16)"
            if [ -f "$h.absent" ]; then rm -f -- "$f"; elif [ -f "$h" ]; then cat "$h" >"$f"; fi   # cat: eigenaar en rechten blijven
        done <"$b/list"
    }
    px_write() {  # px_write <bestand> <inhoud>: schrijven zonder de eigenaar van een bestaand bestand te veranderen
        mkdir -p "$(dirname "$1")"
        if [ -f "$1" ]; then printf '%s' "$2" >"$1"; else (umask 022; printf '%s' "$2" >"$1"); fi
    }
    px_unhook() {  # de gemarkeerde regels weghalen (de rest van het bestand blijft precies zoals het was)
        local h f
        for h in "${px_hooks[@]}"; do
            f=${h%%:*}
            [ -f "$f" ] && grep -q '# rzsense-hook' "$f" && px_write "$f" "$(grep -v '# rzsense-hook' "$f")"$'\n'
        done
    }
    px_test_reload() {  # 0 = goed en herladen; anders de fout in px_msg
        local out
        if ! out=$(px_exec nginx -t 2>&1); then px_msg="nginx -t: $(tail -n 3 <<<"$out" | tr '\n' ' ' | cut -c1-300)"; return 1; fi
        if ! out=$(px_exec nginx -s reload 2>&1); then px_msg="herladen mislukt: $(tail -n 2 <<<"$out" | tr '\n' ' ' | cut -c1-200)"; return 1; fi
        sleep 2
        return 0
    }
    px_apply_hash=$(awk -F'\t' '$1 == "0" && ($2 == "proxylan" || $2 == "proxysite" || $2 == "proxyblock" || $2 == "proxytags" || $2 == "proxypass" || $2 == "proxytrust" || $2 == "proxydev")' "$t_cache" | sha1sum | cut -c1-12)
    px_applied=$(cat "$t_dir/proxy.applied" 2>/dev/null)
    # Agent 1.116.0: versie van de nginx-sjablonen (2 = eigen 403-pagina). Een nieuwere versie voert het beleid één keer opnieuw door.
    # Agent 1.121.0: 3 = knop "Toegang aanvragen" op de 403-pagina van de site van RzSense
    px_tpl=3
    px_tpl_ok=0; [ "$(cat "$t_dir/proxy.tpl" 2>/dev/null)" = "$px_tpl" ] && px_tpl_ok=1
    # 3a. Uit: alles weghalen
    if [ "$px_state" = pending ] && [ "$px_mode" != on ]; then
        if [ "$px_hook" = 1 ] || [ -f "$px_http" ] || [ -f "$px_srv" ]; then
            px_backup; px_unhook; rm -f -- "$px_http" "$px_srv"; rmdir "$px_root/rzsense" 2>/dev/null
            if px_test_reload; then
                px_hook=0; px_state=off; px_msg="bescherming weggehaald"; rm -f "$t_dir/proxy.applied"
                act_log proxy 1 "Reverse proxy: bescherming uit" "$px_kind $px_ctr"
            else
                px_restore; px_exec nginx -s reload >/dev/null 2>&1; px_state=error
                act_log proxy 0 "Reverse proxy: uitzetten mislukt" "$px_msg"
            fi
        else
            px_state=off; px_msg=""
        fi
    # 3b. Aan: doorvoeren als het beleid veranderde of iets ontbreekt (een mislukte versie niet elke minuut opnieuw)
    elif [ "$px_state" = pending ]; then
        px_failed=$(cat "$t_dir/proxy.failed" 2>/dev/null)
        if [ "$px_applied" = "$px_apply_hash" ] && [ "$px_tpl_ok" = 1 ] && [ "$px_hook" = 1 ] && [ -f "$px_http" ] && [ -f "$px_srv" ]; then
            px_state=ok; px_msg="doorgevoerd"
        elif [ "${px_failed%% *}" = "$px_apply_hash" ] && [ $(( $(date +%s) - ${px_failed##* } )) -lt 3600 ]; then
            px_state=error; px_msg=$(cat "$t_dir/proxy.failmsg" 2>/dev/null)
        else
            # Beleid opbouwen (alles wat binnenkomt opnieuw controleren)
            # Agent 1.107.0: vaste bestanden (scripts, opmaak, afbeeldingen, lettertypes; /frontend_latest/ en /static/) tellen niet
            # mee voor de rate limit: een dashboard van Home Assistant haalt er tientallen tegelijk op. Stand "app" = ruim (50/s,
            # pieken tot 300), maar inlogpaden van zo'n site blijven onder de normale limiet (wachtwoorden raden blijft afgeremd).
            px_geo=""; px_hosts=""; px_adm=""; px_open=""; px_tag=""; px_nood=""; px_rzs=""; px_trust=""; px_dev=""; px_bots=""; px_rate=""; px_blk=""; px_id=0; declare -A px_seen=(); declare -A px_sid=()
            for n in $(awk -F'\t' '$1 == "0" && $2 == "proxylan" { print $3; exit }' "$t_cache"); do
                [[ "$n" =~ ^[0-9a-fA-F:.]+(/[0-9]{1,3})?$ ]] && px_geo+="    $n 1;"$'\n'
            done
            while IFS=$'\t' read -r _ _ s_name s_mode s_paths s_rate s_bots; do
                [[ "$s_name" =~ ^(\*\.)?[a-z0-9-]+(\.[a-z0-9-]+)*(\.\*)?$ ]] || continue
                [[ "$s_mode" =~ ^(off|paths|site)$ ]] && [[ "$s_rate" =~ ^(off|normal|strict|app)$ ]] && [[ "$s_bots" =~ ^[01]$ ]] || continue
                px_id=$((px_id + 1)); sid="s$px_id"; px_sid[$s_name]=$sid
                # Alle namen van de site (server_name), elke naam maar één keer (anders weigert nginx de map)
                for a in ${px_alias[$s_name]:-$s_name}; do
                    [ -n "${px_seen[$a]-}" ] && continue; px_seen[$a]=1
                    px_hosts+="    $a $sid;"$'\n'
                done
                if [ "$s_mode" = site ]; then
                    px_adm+="    \"~^$sid:\" 1;"$'\n'
                elif [ "$s_mode" = paths ] && [ "$s_paths" != - ]; then
                    IFS=',' read -r -a s_list <<<"$s_paths"
                    for p in "${s_list[@]}"; do
                        [[ "$p" =~ ^/[A-Za-z0-9._~/-]{0,100}$ ]] && [[ "$p" != *..* ]] || continue
                        px_adm+="    \"~*^$sid:$(sed 's/[.~]/\\&/g' <<<"${p%/}")(/|\$)\" 1;"$'\n'
                    done
                fi
                [ "$s_bots" = 1 ] && px_bots+="    $sid 1;"$'\n'
                [ "$s_rate" != off ] && px_rate+="    $sid $s_rate;"$'\n'
            done < <(awk -F'\t' '$1 == "0" && $2 == "proxysite"' "$t_cache" | head -n 200)
            # Agent 1.106.0: de toegestane apparaten van RzSense (een eigen tag per apparaat, cookie "pxt") en de noodlink van RzSense
            # (?nood=gebruiker en ?door=sleutel op de hoofdpagina) komen langs, ook als de site alleen vanaf mijn netwerk mag.
            # RzSense controleert daarachter zelf de apparaatsleutel, het inloggen en de noodlink.
            while IFS=$'\t' read -r _ _ o_site o_tags; do
                [ -n "${px_sid[$o_site]-}" ] || continue
                o_sid=${px_sid[$o_site]}
                IFS=',' read -r -a o_list <<<"$o_tags"
                for g in "${o_list[@]}"; do
                    [[ "$g" =~ ^[0-9a-f]{32}$ ]] && px_tag+="    \"$o_sid:$g\" 1;"$'\n'
                done
                px_nood+="    \"~^$o_sid:/(index\\.php)?:[A-Za-z0-9._@-]{1,64}:\$\" 1;"$'\n'
                px_rzs+="    $o_sid 1;"$'\n'   # agent 1.121.0: de site van RzSense (voor de knop op de 403-pagina)
                px_nood+="    \"~^$o_sid:/(index\\.php)?::[0-9a-f]{48}\$\" 1;"$'\n'
            done < <(awk -F'\t' '$1 == "0" && $2 == "proxytags"' "$t_cache" | head -n 10)
            # Agent 1.108.0: sites waar de toegestane apparaten van RzSense (hun tag, cookie "pxt") van buiten bij mogen, ook als de
            # site alleen vanaf mijn netwerk mag, en zonder rate limit. De WAF, de IDS-blokkades en het inloggen bij de app blijven.
            for g in $(awk -F'\t' '$1 == "0" && $2 == "proxytrust" { gsub(",", " ", $3); print $3; exit }' "$t_cache"); do
                [[ "$g" =~ ^[0-9a-f]{32}$ ]] && px_trust+="    $g 1;"$'\n'
            done
            while IFS=$'\t' read -r _ _ d_site; do
                [ -n "${px_sid[$d_site]-}" ] && px_dev+="    ${px_sid[$d_site]} 1;"$'\n'
            done < <(awk -F'\t' '$1 == "0" && $2 == "proxydev"' "$t_cache" | head -n 200)
            # Agent 1.105.0: paden van RzSense met een eigen token (bevestigen, statuspagina, heartbeats) altijd door.
            # Precies dat pad (op "/" eindigend: alles eronder); hoofdletters tellen, zodat /ACK.php niet langs kan.
            while IFS=$'\t' read -r _ _ o_site o_paths; do
                [ -n "${px_sid[$o_site]-}" ] || continue
                IFS=',' read -r -a o_list <<<"$o_paths"
                for p in "${o_list[@]}"; do
                    [[ "$p" =~ ^/[A-Za-z0-9._~/-]{1,100}$ ]] && [[ "$p" != *..* ]] || continue
                    if [[ "$p" == */ ]]; then px_open+="    \"~^${px_sid[$o_site]}:$(sed 's/[.~]/\\&/g' <<<"$p")\" 0;"$'\n'
                    else px_open+="    \"~^${px_sid[$o_site]}:$(sed 's/[.~]/\\&/g' <<<"$p")\$\" 0;"$'\n'; fi
                done
            done < <(awk -F'\t' '$1 == "0" && $2 == "proxypass"' "$t_cache" | head -n 10)
            # Virtual patching: paden met een bekend lek dicht (prefix, hoofdletters maken niet uit), voor één site of alle
            while IFS=$'\t' read -r _ _ b_site b_paths; do
                if [ "$b_site" = '*' ]; then b_pre='[^:]*'
                elif [ -n "${px_sid[$b_site]-}" ]; then b_pre=${px_sid[$b_site]}
                else continue; fi
                IFS=',' read -r -a b_list <<<"$b_paths"
                for p in "${b_list[@]}"; do
                    [[ "$p" =~ ^/[A-Za-z0-9._~/-]{1,120}$ ]] && [[ "$p" != *..* ]] || continue
                    px_blk+="    \"~*^$b_pre:$(sed 's/[.~]/\\&/g' <<<"$p")\" 1;"$'\n'
                done
            done < <(awk -F'\t' '$1 == "0" && $2 == "proxyblock"' "$t_cache" | head -n 300)
            px_conf_http="# RzSense: reverse proxy beschermen. Beheerd door de RzSense-agent; wijzigingen hier worden overschreven.
geo \$rzs_lan {
    default 0;
    127.0.0.1 1;
    ::1 1;
${px_geo}}
map \$host \$rzs_site {
    hostnames;
    default \"\";
${px_hosts}}
map \"\$rzs_site:\$uri\" \$rzs_adm {
    default 0;
${px_open}${px_adm}}
map \"\$rzs_site:\$uri\" \$rzs_blk {
    default 0;
${px_blk}}
map \"\$rzs_blk:\$rzs_lan\" \$rzs_deny_blk {
    default 0;
    \"1:0\" 1;
}
map \"\$rzs_site:\$cookie_pxt\" \$rzs_tag {
    default 0;
${px_tag}}
map \"\$rzs_site:\$uri:\$arg_nood:\$arg_door\" \$rzs_nood {
    default 0;
${px_nood}}
map \$cookie_pxt \$rzs_trust {
    default 0;
${px_trust}}
map \$rzs_site \$rzs_dev_on {
    default 0;
${px_dev}}
map \"\$rzs_dev_on:\$rzs_trust\" \$rzs_devok {
    default 0;
    \"1:1\" 1;
}
map \"\$rzs_lan:\$rzs_devok\" \$rzs_free {
    default 1;
    \"0:0\" 0;
}
map \"\$rzs_adm:\$rzs_lan:\$rzs_tag:\$rzs_nood:\$rzs_devok\" \$rzs_deny_adm {
    default 0;
    \"1:0:0:0:0\" 1;
}
map \$rzs_site \$rzs_is_rz {
    default 0;
${px_rzs}}
map \"\$rzs_is_rz:\$rzs_deny_adm\" \$rzs_req {
    default \"\";
    \"1:1\" '<p><a class=b href=/access.php>Toegang aanvragen <span>/ Request access</span></a></p>';
}
map \$http_user_agent \$rzs_badbot {
    default 0;
    \"~*(sqlmap|nikto|nuclei|zgrab|masscan|nmap scripting|dirbuster|gobuster|feroxbuster|wpscan|acunetix|netsparker|havij|zmeu|jorgee|fimap|w3af|openvas|nessus)\" 1;
}
map \$rzs_site \$rzs_bots_on {
    default 0;
${px_bots}}
map \"\$rzs_badbot:\$rzs_bots_on:\$rzs_lan\" \$rzs_deny_bot {
    default 0;
    \"1:1:0\" 1;
}
map \$rzs_site \$rzs_rate {
    default \"\";
${px_rate}}
map \$uri \$rzs_static {
    default 0;
    \"~*\\.(js|mjs|css|map|woff2?|ttf|otf|eot|svg|png|jpe?g|gif|webp|avif|ico)\$\" 1;
    \"~^/(frontend_latest|frontend_es5|static|hacsfiles)/\" 1;
}
map \$uri \$rzs_login {
    default 0;
    \"~*(^|/)(auth|login|signin|sign_in|sso|oauth2?|identity|token|wp-login\\.php)(/|\$|\\.)\" 1;
}
map \"\$rzs_rate:\$rzs_free:\$rzs_static:\$rzs_login\" \$rzs_key_n {
    default \"\";
    \"~^normal:0:0:\" \$binary_remote_addr;
    \"app:0:0:1\" \$binary_remote_addr;
}
map \"\$rzs_rate:\$rzs_free:\$rzs_static:\$rzs_login\" \$rzs_key_s {
    default \"\";
    \"~^strict:0:0:\" \$binary_remote_addr;
}
map \"\$rzs_rate:\$rzs_free:\$rzs_static:\$rzs_login\" \$rzs_key_a {
    default \"\";
    \"app:0:0:0\" \$binary_remote_addr;
}
limit_req_zone \$rzs_key_n zone=rzs_normal:10m rate=20r/s;
limit_req_zone \$rzs_key_s zone=rzs_strict:10m rate=5r/s;
limit_req_zone \$rzs_key_a zone=rzs_app:10m rate=50r/s;
map \"\$rzs_deny_adm\$rzs_deny_blk\$rzs_deny_bot\" \$rzs_why {
    default \"Je hebt geen toegang tot deze pagina.<br><span>You do not have access to this page.</span>\";
    \"~^1\" \"Deze pagina is alleen bereikbaar vanaf het eigen netwerk of een toegestaan apparaat.<br><span>This page can only be reached from the home network or an allowed device.</span>\";
    \"~^01\" \"Je adres is tijdelijk geblokkeerd na verdachte verzoeken.<br><span>Your address is temporarily blocked after suspicious requests.</span>\";
    \"~^001\" \"Automatische scanners zijn hier niet welkom.<br><span>Automated scanners are not welcome here.</span>\";
}
"
            px_conf_srv="# RzSense: reverse proxy beschermen (per site). Beheerd door de RzSense-agent.
if (\$rzs_deny_adm) { return 403; }
if (\$rzs_deny_blk) { return 403; }
if (\$rzs_deny_bot) { return 403; }
error_page 403 @rzs403;
location @rzs403 {
    default_type text/html;
    add_header Cache-Control \"no-store\" always;
    add_header X-Content-Type-Options \"nosniff\" always;
    return 403 '<!doctype html><html lang=\"nl\"><head><meta charset=\"utf-8\"><meta name=\"viewport\" content=\"width=device-width,initial-scale=1\"><meta name=\"robots\" content=\"noindex\"><title>403 Forbidden</title><style>body{font:16px/1.5 system-ui,sans-serif;margin:0;min-height:100vh;display:grid;place-items:center;background:#f4f6fa;color:#1f2633}main{max-width:32rem;margin:1rem;padding:2rem;background:#fff;border-radius:16px;box-shadow:0 8px 30px rgba(0,0,0,.08)}h1{font-size:1.3rem;margin:0 0 .6rem}span{color:#5b6475}p.k{font-size:.85rem;color:#5b6475;margin-top:1.4rem}a.b{display:inline-block;margin-top:.4rem;padding:.65rem 1.1rem;border-radius:10px;background:#2f6fed;color:#fff;font-weight:600;text-decoration:none}a.b span{color:#dbe6ff}@media(prefers-color-scheme:dark){body{background:#12151c;color:#e6e9ef}main{background:#1b2029}span,p.k{color:#9aa3b2}}</style></head><body><main><h1>&#128274; Geen toegang <span>/ Access denied</span></h1><p>\$rzs_why</p>\$rzs_req<p class=\"k\">403 Forbidden &middot; \$host &middot; \$remote_addr &middot; \$time_iso8601</p></main></body></html>';
}
limit_req zone=rzs_normal burst=40 nodelay;
limit_req zone=rzs_strict burst=20 nodelay;
limit_req zone=rzs_app burst=300 nodelay;
limit_req_status 429;
"
            px_before=$(px_codes)
            px_backup
            px_write "$px_http" "$px_conf_http"
            px_write "$px_srv" "$px_conf_srv"
            for h in "${px_hooks[@]}"; do
                f=${h%%:*}
                grep -q '# rzsense-hook' "$f" 2>/dev/null && continue
                if [ -f "$f" ]; then px_write "$f" "$(cat "$f")"$'\n'"$(px_hook_line "${h##*:}")"$'\n'
                else px_write "$f" "$(px_hook_line "${h##*:}")"$'\n'; fi
            done
            if px_test_reload; then
                # Antwoordt een site die eerst werkte nu niet meer? Dan terug.
                px_after=$(px_codes); px_broken=""
                while read -r n c; do
                    [ -n "$n" ] || continue
                    a=$(awk -v n="$n" '$1 == n { print $2; exit }' <<<"$px_after")
                    if [[ "$c" =~ ^[1-4] ]] && [[ ! "${a:-000}" =~ ^[1-4] ]]; then px_broken+="$n ($c → ${a:-000}) "; fi
                done <<<"$px_before"
                if [ -n "$px_broken" ]; then
                    px_restore; px_exec nginx -s reload >/dev/null 2>&1
                    px_state=error; px_msg="teruggezet: deze sites antwoordden daarna niet meer: $px_broken"
                else
                    px_state=ok; px_msg="doorgevoerd ($px_id sites)"; px_hook=1
                    echo "$px_apply_hash" >"$t_dir/proxy.applied"; echo "$px_tpl" >"$t_dir/proxy.tpl"; rm -f "$t_dir/proxy.failed" "$t_dir/proxy.failmsg"
                    act_log proxy 1 "Reverse proxy: beleid doorgevoerd" "$px_kind $px_ctr, $px_id sites"
                fi
            else
                px_restore; px_state=error
            fi
            if [ "$px_state" = error ]; then
                echo "$px_apply_hash $(date +%s)" >"$t_dir/proxy.failed"; printf '%s' "$px_msg" >"$t_dir/proxy.failmsg"
                act_log proxy 0 "Reverse proxy: doorvoeren mislukt" "$px_msg"
                px_hooked && px_hook=1 || px_hook=0
            fi
        fi
    fi
    proxy_json="{\"kind\":\"$px_kind\",\"engine\":\"$px_eng\",\"ctr\":\"$(json_escape "$px_ctr")\",\"conf\":\"$(json_escape "$px_root")\",\"hook\":$px_hook,\"state\":\"$px_state\",\"msg\":\"$(json_escape "$px_msg")\",\"applied\":\"$(cat "$t_dir/proxy.applied" 2>/dev/null | tr -dc 'a-f0-9')\",\"sites\":[${px_sites%,}]}"
fi

# ---------------------------------------------------------------- WAF op de reverse proxy (agent 1.98.0, RzSense 1.255.0)
# CrowdSec AppSec met de OWASP Core Rule Set, als eigen container (rzsense-crowdsec) op een eigen netwerk (rzsense) waar ook
# SWAG aan hangt. SWAG vraagt via de mod swag-crowdsec bij elk verzoek of het mag. Regels uit RzSense:
#   0 <tab> waf <tab> on|off <tab> detect|sure|strict <tab> 0|1 (delen met de CrowdSec-community)
#   0 <tab> wafsite <tab> site <tab> detect|off
#   0 <tab> wafex <tab> site <tab> regel (CRS-id of naam)
# De agent schrijft alleen eigen bestanden in /var/lib/rzsense-crowdsec (de container leest ze), maakt de sleutel voor SWAG
# (in de configmap van SWAG, rzsense-waf/crowdsec.key, alleen voor root), en test na elke wijziging of de WAF doet wat de
# slider zegt (een nep-aanval vanaf 203.0.113.10 naar de WAF zelf). Uit: de container weg; je SWAG blijft gewoon werken.
waf_json=""
if [ "$HA_MODE" = 0 ] && [ "$(id -u)" = 0 ] && [ "${PROXY_GUARD:-1}" != 0 ] && [ -r "${t_cache-}" ] && grep -q $'^0\twaf\t' "$t_cache"; then
    IFS=$'\t' read -r wf_on wf_mode wf_share < <(awk -F'\t' '$1 == "0" && $2 == "waf" { print $3 "\t" $4 "\t" $5; exit }' "$t_cache")
    [[ "$wf_mode" =~ ^(detect|sure|strict)$ ]] || wf_mode=detect
    wf_ctr=rzsense-crowdsec; wf_net=rzsense; wf_dir="${WAF_DIR:-/var/lib/rzsense-crowdsec}"
    wf_img="${WAF_IMAGE:-docker.io/crowdsecurity/crowdsec:v1.6.4}"
    wf_state=error; wf_msg=""; wf_test=skip; wf_testmsg=""; wf_bouncer=none; wf_running=0; wf_alerts=""; wf_seen=0; wf_need=""   # agent 1.123.12
    wf_eng=${px_eng-}
    if [ -z "$wf_eng" ]; then
        for e in podman docker; do command -v "$e" >/dev/null 2>&1 && ctrx 15 "$e" inspect "$wf_ctr" >/dev/null 2>&1 && { wf_eng=$e; break; }; done
    fi
    wfx() { ctrx "${WFX_T:-60}" "$wf_eng" "$@"; }
    wf_exists() { [ -n "$wf_eng" ] && wfx inspect "$wf_ctr" >/dev/null 2>&1; }
    if [ "$wf_on" != on ]; then
        if wf_exists; then
            wfx rm -f "$wf_ctr" >/dev/null 2>&1
            act_log proxy 1 "WAF uit" "container $wf_ctr weggehaald"
        fi
        rm -f "$wf_dir/env.hash" "$wf_dir/conf.hash"
        wf_state=off
    elif [ "${px_kind-}" != swag ] || [ -z "${px_eng-}" ] || [ -z "${px_root-}" ]; then
        wf_state=unsupported; wf_msg="de WAF werkt nu alleen met SWAG (gevonden: ${px_kind:-geen proxy})"
    else
        mkdir -p "$wf_dir/acquis.d" "$wf_dir/data" "$px_root/rzsense-waf"; chmod 700 "$wf_dir" "$px_root/rzsense-waf"
        # 1. Sleutel voor SWAG (de bouncer), alleen voor root leesbaar
        wf_keyf="$px_root/rzsense-waf/crowdsec.key"
        if [ ! -s "$wf_keyf" ]; then
            (umask 077; head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n' >"$wf_keyf")
            act_log proxy 1 "WAF: sleutel voor SWAG gemaakt" "$px_root/rzsense-waf/crowdsec.key"
        fi
        wf_key=$(tr -dc 'a-f0-9' <"$wf_keyf" | head -c 64)
        # 2. Configuratie (alles opnieuw opgebouwd uit de regels, met controle van wat binnenkomt)
        wf_lan=""
        for n in $(awk -F'\t' '$1 == "0" && $2 == "proxylan" { print $3; exit }' "$t_cache") 127.0.0.1/32; do
            [[ "$n" =~ ^[0-9a-fA-F:.]+(/[0-9]{1,3})?$ ]] || continue
            [[ "$n" == */* ]] || n="$n/32"
            # agent 1.123.10: req is in een on_match-regel het gewone HTTP-verzoek; CrowdSec zet daarin RemoteAddr op het IP van de
            # bezoeker (uit de kop die de bouncer van SWAG meestuurt, zonder poort). req.ClientIP bestaat daar niet: met die
            # naam kon CrowdSec de regel niet compileren en startte de WAF niet.
            wf_lan+="${wf_lan:+ || }IpInRange(req.RemoteAddr, \"$n\")"
        done
        wf_re() {  # sitenaam (naam, *.domein of app.*) → regex op de Host, met dubbele backslashes voor YAML
            local s=$1 pre='^' suf='$' r
            if [[ "$s" == '*.'* ]]; then s=${s:2}; pre='\.'; fi
            if [[ "$s" == *'.*' ]]; then s=${s%.\*}; suf='\.'; fi
            s=$(sed 's/\./\\./g' <<<"$s")
            if [ "$pre" = '^' ]; then r="^$s$suf"; else r="$pre$s$suf"; fi
            printf '%s' "${r//\\/\\\\}"
        }
        wf_off=""; wf_det=""; wf_ex=""
        while IFS=$'\t' read -r _ _ s m; do
            [[ "$s" =~ ^(\*\.)?[a-z0-9-]+(\.[a-z0-9-]+)*(\.\*)?$ ]] || continue
            case "$m" in off) wf_off+="${wf_off:+|}$(wf_re "$s")" ;; detect) wf_det+="${wf_det:+|}$(wf_re "$s")" ;; esac
        done < <(awk -F'\t' '$1 == "0" && $2 == "wafsite"' "$t_cache" | head -n 200)
        while IFS=$'\t' read -r _ _ s r; do
            [[ "$s" =~ ^(\*\.)?[a-z0-9-]+(\.[a-z0-9-]+)*(\.\*)?$ ]] || continue
            if [[ "$r" =~ ^[0-9]{3,7}$ ]]; then a="RemoveInBandRuleByID($r)"$'\n'"      - RemoveOutBandRuleByID($r)"
            elif [[ "$r" =~ ^[a-z0-9_-]{1,40}/[A-Za-z0-9._-]{1,80}$ ]]; then a="RemoveInBandRuleByName(\"$r\")"$'\n'"      - RemoveOutBandRuleByName(\"$r\")"
            else continue; fi
            wf_ex+="  - filter: req.Host matches \"$(wf_re "$s")\""$'\n'"    apply:"$'\n'"      - $a"$'\n'
        done < <(awk -F'\t' '$1 == "0" && $2 == "wafex"' "$t_cache" | head -n 200)
        case "$wf_mode" in
            detect) wf_in="  - crowdsecurity/base-config"; wf_out="  - crowdsecurity/vpatch-*"$'\n'"  - crowdsecurity/crs" ;;
            sure) wf_in="  - crowdsecurity/base-config"$'\n'"  - crowdsecurity/vpatch-*"; wf_out="  - crowdsecurity/crs" ;;
            strict) wf_in="  - crowdsecurity/base-config"$'\n'"  - crowdsecurity/vpatch-*"$'\n'"  - crowdsecurity/crs"; wf_out="" ;;
        esac
        # Agent 1.123.5: de lijst stond dubbel op één regel ("- crowdsecurity/crs  - crowdsecurity/crs"): CrowdSec kreeg zo
        # een regel met een naam die niet bestaat. Leeg = "[]", anders elke regel op een eigen regel.
        wf_oob=" []"; [ -n "$wf_out" ] && wf_oob=$'\n'"$wf_out"
        wf_conf="# RzSense: beheerd door de RzSense-agent (slider: $wf_mode). Wijzigingen hier worden overschreven.
name: rzsense/appsec
default_remediation: ban
inband_rules:
$wf_in
outofband_rules:$wf_oob
${wf_ex:+pre_eval:$'\n'$wf_ex}on_match:
  - filter: $wf_lan
    apply:
      - SetRemediation(\"allow\")
      - CancelAlert()
      - CancelEvent()
${wf_off:+  - filter: req.Host matches \"($wf_off)\"
    apply:
      - SetRemediation(\"allow\")
      - CancelAlert()
      - CancelEvent()
}${wf_det:+  - filter: IsInBand && req.Host matches \"($wf_det)\"
    apply:
      - SetRemediation(\"allow\")
}"
        wf_acq="# RzSense: beheerd door de RzSense-agent
source: appsec
listen_addr: 0.0.0.0:7422
appsec_config_path: /etc/crowdsec/rzsense/appsec.yaml
name: rzsense-appsec
labels:
  type: appsec
"
        wf_wl="# RzSense: je eigen netwerk en RzSense nooit blokkeren
name: rzsense/whitelist
description: \"RzSense: eigen netwerk\"
whitelist:
  reason: \"RzSense: eigen netwerk\"
  cidr:
$(for n in $(awk -F'\t' '$1 == "0" && $2 == "proxylan" { print $3; exit }' "$t_cache") 127.0.0.1/32; do [[ "$n" =~ ^[0-9a-fA-F:.]+(/[0-9]{1,3})?$ ]] || continue; [[ "$n" == */* ]] || n="$n/32"; echo "    - \"$n\""; done)
"
        wf_write() { if [ -f "$1" ]; then printf '%s' "$2" >"$1"; else (umask 077; printf '%s' "$2" >"$1"); fi; }   # zelfde bestand (de container heeft het vast)
        wf_write "$wf_dir/rzsense.yaml" "$wf_conf"; wf_write "$wf_dir/acquis.d/rzsense-appsec.yaml" "$wf_acq"; wf_write "$wf_dir/whitelist.yaml" "$wf_wl"
        wf_chash=$(cat "$wf_dir/rzsense.yaml" "$wf_dir/acquis.d/rzsense-appsec.yaml" "$wf_dir/whitelist.yaml" | sha1sum | cut -c1-12)
        # Agent 1.124.0: "p2" = de appsec-config staat op een eigen pad (appsec_config_path): de container één keer opnieuw aanmaken
        # Agent 1.123.11: weigerde de centrale API van CrowdSec deze installatie ook na opnieuw aanmelden (capi.off), dan
        # zonder delen. Zet je delen uit, dan vervalt dat, zodat delen weer aanzetten het opnieuw probeert.
        wf_eshare=$wf_share
        if [ "$wf_share" = 1 ]; then [ -e "$wf_dir/capi.off" ] && wf_eshare=0
        else rm -f "$wf_dir/capi.retry" "$wf_dir/capi.off"; fi
        wf_ehash=$(printf '%s|%s|%s|p2' "$wf_img" "$wf_eshare" "$wf_key" | sha1sum | cut -c1-12)
        # 3. Netwerk: rzsense, en SWAG eraan (ook opnieuw als SWAG opnieuw is aangemaakt)
        # Agent 1.119.1: mislukt het aanmaken, dan de echte fout tonen en de container niet starten (anders alleen "network not found")
        wf_netok=1
        if ! wfx network inspect "$wf_net" >/dev/null 2>&1; then
            if out=$(wfx network create "$wf_net" 2>&1); then act_log proxy 1 "WAF: netwerk $wf_net aangemaakt" ""
            else
                wf_netok=0
                if grep -qi 'read-only file system' <<<"$out" && [ -n "${INVOCATION_ID-}" ]; then
                    # Agent 1.119.2: de agent-service mag /etc/containers niet schrijven (geïnstalleerd vóór 1.119.2)
                    wf_msg="netwerk $wf_net aanmaken mislukt: /etc/containers is alleen-lezen voor de agent · los op met: sudo rzmon-agent-setup --update (of eenmalig: sudo $wf_eng network create $wf_net)"
                else
                    wf_msg="netwerk $wf_net aanmaken mislukt: $(tail -n 2 <<<"$out" | tr '\n' ' ' | cut -c1-200) · probeer: sudo $wf_eng network create $wf_net"
                fi
            fi
        fi
        if [ "$wf_netok" = 1 ] && ! wfx inspect -f '{{json .NetworkSettings.Networks}}' "$px_ctr" 2>/dev/null | grep -q "\"$wf_net\""; then
            if wfx network connect "$wf_net" "$px_ctr" >/dev/null 2>&1; then act_log proxy 1 "WAF: $px_ctr aan het netwerk $wf_net gehangen" ""
            else wf_msg="kon $px_ctr niet aan het netwerk $wf_net hangen"; fi
        fi
        # 4. Container: (opnieuw) aanmaken als hij er niet is of de omgeving veranderde; herstarten als alleen de regels veranderden
        if [ "$wf_netok" = 0 ]; then
            :   # zonder netwerk heeft starten geen zin; de fout staat al in wf_msg
        elif ! wf_exists || [ "$(cat "$wf_dir/env.hash" 2>/dev/null)" != "$wf_ehash" ]; then
            wfx rm -f "$wf_ctr" >/dev/null 2>&1
            wf_env=(-e "COLLECTIONS=crowdsecurity/appsec-virtual-patching crowdsecurity/appsec-generic-rules crowdsecurity/appsec-crs" -e "BOUNCER_KEY_swag=$wf_key")
            [ "$wf_eshare" = 1 ] || wf_env+=(-e "DISABLE_ONLINE_API=true")
            if out=$(WFX_T=600 wfx run -d --name "$wf_ctr" --network "$wf_net" --restart unless-stopped "${wf_env[@]}" \
                -v "$wf_dir/acquis.d:/etc/crowdsec/acquis.d:Z" -v "$wf_dir/rzsense.yaml:/etc/crowdsec/rzsense/appsec.yaml:Z" \
                -v "$wf_dir/whitelist.yaml:/etc/crowdsec/parsers/s02-enrich/rzsense-whitelist.yaml:Z" -v "$wf_dir/data:/var/lib/crowdsec/data:Z" "$wf_img" 2>&1); then
                echo "$wf_ehash" >"$wf_dir/env.hash"; echo "$wf_chash" >"$wf_dir/conf.hash"
                act_log proxy 1 "WAF: CrowdSec gestart" "$wf_img, slider $wf_mode"
                rm -f "$wf_dir/starting.since"   # nieuwe container: de 10 minuten beginnen opnieuw
            else
                wf_msg="starten mislukt: $(tail -n 2 <<<"$out" | tr '\n' ' ' | cut -c1-200)"
            fi
        elif [ "$(cat "$wf_dir/conf.hash" 2>/dev/null)" != "$wf_chash" ]; then
            if wfx restart "$wf_ctr" >/dev/null 2>&1; then
                echo "$wf_chash" >"$wf_dir/conf.hash"; act_log proxy 1 "WAF: regels doorgevoerd" "slider $wf_mode"
            else wf_msg="herstarten mislukt"; fi
        fi
        # Agent 1.124.0: de laatste fout uit het log van de container, zonder de lange aanloop van CrowdSec, met een tip
        wf_reason() {
            local r
            r=$(wfx logs --tail 300 "$wf_ctr" 2>&1 | grep -iE 'level=(error|fatal)|appsec.*(error|fail)|cannot|unable' | tail -n 1 \
                | sed -e 's/^time="[^"]*" //' -e 's/^level=[a-z]* //' -e 's/^msg="//' -e 's/"$//' -e 's/^crowdsec init: //' -e 's/^while loading acquisition config: //' \
                    -e 's/^while configuring datasource of type appsec from [^ ]* (position: [0-9]*): //' -e 's/^failed to configure datasource appsec: //' | cut -c1-300)
            case "$r" in
                *"no appsec-rules found"*) r+=" (de regels van CrowdSec zijn niet geïnstalleerd: kon de container de CrowdSec-hub bereiken?)" ;;
                *"no appsec-config found"*|*"unable to load appsec"*) r+=" (de configuratie van RzSense werd niet geladen)" ;;
                *"address already in use"*) r+=" (poort 7422 is al in gebruik)" ;;
            esac
            printf '%s' "$r"
        }
        # Agent 1.123.11: weigert de centrale API van CrowdSec deze installatie ("authenticate watcher … Forbidden"), dan start
        # CrowdSec niet, en de WAF dus ook niet. Eerst één keer opnieuw laten aanmelden (de container opnieuw aanmaken; dat
        # gebeurt de volgende ronde); weigert hij dan weer, dan verder zonder delen.
        wf_capi() {
            [ "$wf_eshare" = 1 ] || return 1
            wfx logs --tail 300 "$wf_ctr" 2>&1 | grep -q 'authenticate watcher.*Forbidden' || return 1
            wfx rm -f "$wf_ctr" >/dev/null 2>&1
            rm -f "$wf_dir/starting.since"
            wf_state=starting
            if [ ! -e "$wf_dir/capi.retry" ]; then
                date +%s >"$wf_dir/capi.retry"
                act_log proxy 2 "WAF: CrowdSec meldt zich opnieuw aan" "de centrale API van CrowdSec weigerde deze installatie (Forbidden)"
                wf_msg="de centrale API van CrowdSec weigerde deze installatie: CrowdSec meldt zich opnieuw aan"
            else
                date +%s >"$wf_dir/capi.off"
                act_log proxy 2 "WAF: verder zonder delen" "de centrale API van CrowdSec weigerde deze installatie ook na opnieuw aanmelden (Forbidden)"
                wf_msg="de centrale API van CrowdSec weigert deze installatie: de WAF start opnieuw, zonder te delen"
            fi
        }
        # 5. Draait hij, antwoordt de WAF, is SWAG gekoppeld, en doet hij wat de slider zegt?
        [ "$(wfx inspect -f '{{.State.Running}}' "$wf_ctr" 2>/dev/null)" = true ] && wf_running=1
        wf_ask() {  # wf_ask <uri> → 200 (mag), 403 (tegengehouden) of 000 (geen antwoord)
            local o
            o=$(wfx exec "$wf_ctr" wget -q -S -O /dev/null --header "X-Crowdsec-Appsec-Ip: 203.0.113.10" --header "X-Crowdsec-Appsec-Uri: $1" \
                --header "X-Crowdsec-Appsec-Host: rzsense-selftest.invalid" --header "X-Crowdsec-Appsec-Verb: GET" \
                --header "X-Crowdsec-Appsec-Api-Key: $wf_key" http://127.0.0.1:7422/ 2>&1)
            printf '%s' "$o" >"$wf_dir/ask.last" 2>/dev/null   # agent 1.120.1: voor de reden als hij blijft "starten"
            if grep -q ' 200' <<<"$o"; then echo 200; elif grep -q ' 403' <<<"$o"; then echo 403; else echo 000; fi
        }
        if [ "$wf_running" = 1 ]; then
            wf_ok=$(wf_ask /)
            if [ "$wf_ok" = 000 ] && wf_capi; then
                :   # de volgende ronde opnieuw aangemaakt
            elif [ "$wf_ok" = 000 ]; then
                # Agent 1.120.1: niet eindeloos "starten". Na 10 minuten zonder antwoord: een fout, met de reden (HTTP-code of
                # verbindingsfout van de zelftest, en de laatste foutregel uit het log van de container).
                [ -s "$wf_dir/starting.since" ] || date +%s >"$wf_dir/starting.since"
                wf_since=$(cat "$wf_dir/starting.since" 2>/dev/null); [[ "$wf_since" =~ ^[0-9]+$ ]] || wf_since=$(date +%s)
                wf_min=$(( ($(date +%s) - wf_since) / 60 ))
                if [ "$wf_min" -ge 10 ]; then
                    wf_raw=$(cat "$wf_dir/ask.last" 2>/dev/null)
                    wf_code=$(grep -o 'HTTP/[0-9.]* [0-9][0-9][0-9]' <<<"$wf_raw" | tail -n 1 | awk '{print $2}')
                    if [ -n "$wf_code" ]; then
                        wf_why="AppSec gaf HTTP $wf_code"
                        [ "$wf_code" = 401 ] && wf_why+=" (de sleutel van de bouncer wordt geweigerd)"
                        [ "$wf_code" = 404 ] && wf_why+=" (de AppSec-component is niet geladen)"
                    else
                        wf_why="geen antwoord op poort 7422: $(grep -v '^[[:space:]]*$' <<<"$wf_raw" | tail -n 1 | cut -c1-120)"
                    fi
                    wf_log=$(wf_reason)
                    wf_state=error
                    wf_msg="de WAF antwoordt na $wf_min minuten nog niet: $wf_why${wf_log:+ · log: $wf_log}"
                else
                    wf_state=starting; wf_msg=${wf_msg:-"de WAF start nog (regels laden)"}
                fi
            else
                rm -f "$wf_dir/starting.since"
                # Zelftest: alleen zeker = een bekend lek (CVE-2017-9841); streng = SQL-injectie; detecteren = SQL-injectie mag door
                case "$wf_mode" in
                    sure) wf_u='/vendor/phpunit/phpunit/src/Util/PHP/eval-stdin.php'; wf_want=403 ;;
                    strict) wf_u='/?id=1%27%20OR%20%271%27%3D%271'; wf_want=403 ;;
                    *) wf_u='/?id=1%27%20OR%20%271%27%3D%271'; wf_want=200 ;;
                esac
                wf_got=$(wf_ask "$wf_u")
                if [ "$wf_got" = "$wf_want" ] && [ "$wf_ok" = 200 ]; then wf_test=ok; wf_testmsg="nep-aanval: $wf_got zoals verwacht"
                else wf_test=fail; wf_testmsg="nep-aanval gaf $wf_got, verwacht $wf_want (gewoon verzoek: $wf_ok)"; fi
                # SWAG gekoppeld? (de bouncer haalt elke paar seconden de lijst op)
                wf_bl=$(wfx exec "$wf_ctr" cscli bouncers list -o json 2>/dev/null)
                if grep -q '"name": *"swag"' <<<"$wf_bl"; then
                    wf_lp=$(tr -d '\n' <<<"$wf_bl" | grep -o '"name": *"swag"[^}]*' | grep -o '"last_pull": *"[^"]*"' | cut -d'"' -f4)
                    if [ -n "$wf_lp" ] && [ "${wf_lp:0:4}" != 0001 ]; then wf_bouncer=active; else wf_bouncer=waiting; fi
                fi
                [ "$wf_eshare" = 1 ] && rm -f "$wf_dir/capi.retry"   # agent 1.123.11: delen werkt (weer)
                # Agent 1.123.12: nog niet gekoppeld? Welke van de vier regels heeft SWAG nog niet (alleen de namen, nooit waarden)
                if [ "$wf_bouncer" != active ]; then
                    wf_senv=$(wfx inspect -f '{{range .Config.Env}}{{println .}}{{end}}' "$px_ctr" 2>/dev/null)
                    if [ -n "$wf_senv" ]; then
                        wf_seen=1
                        grep -q '^DOCKER_MODS=.*swag-crowdsec' <<<"$wf_senv" || wf_need+="DOCKER_MODS,"
                        grep -qE '^(FILE__CROWDSEC_API_KEY|CROWDSEC_API_KEY)=.' <<<"$wf_senv" || wf_need+="FILE__CROWDSEC_API_KEY,"
                        grep -qxE "CROWDSEC_LAPI_URL=http://$wf_ctr:8080/?" <<<"$wf_senv" || wf_need+="CROWDSEC_LAPI_URL,"
                        grep -qxE "CROWDSEC_APPSEC_URL=http://$wf_ctr:7422/?" <<<"$wf_senv" || wf_need+="CROWDSEC_APPSEC_URL,"
                        wf_need=${wf_need%,}
                    fi
                fi
                if [ "$wf_bouncer" = active ]; then wf_state=ok; wf_msg=${wf_msg:-"actief, slider $wf_mode"}
                else wf_state=waiting; wf_msg=${wf_msg:-"draait; zet de koppeling aan in SWAG (zie RzSense)"}; fi
                # Nieuwe meldingen (RzSense slaat elke melding één keer op)
                wf_alerts=$(wfx exec "$wf_ctr" cscli alerts list -o json -l 100 --since 20m 2>/dev/null | head -c 300000 | base64 | tr -d '\n')
            fi
        elif wf_capi; then
            :   # agent 1.123.11: de volgende ronde opnieuw aangemaakt
        else
            # Agent 1.124.0: stopt hij steeds (CrowdSec start niet), dan meteen de reden uit het log
            wf_log=$(wf_reason)
            wf_msg=${wf_msg:-"de container draait niet${wf_log:+: $wf_log}"}
        fi
    fi
    [ "${wf_share-}" = 1 ] && [ "${wf_eshare-1}" = 0 ] && wf_msg+="${wf_msg:+ · }zonder delen: de centrale API van CrowdSec weigerde deze installatie (zet delen uit en weer aan om het opnieuw te proberen)"   # agent 1.123.11
    waf_json="{\"state\":\"$wf_state\",\"running\":$wf_running,\"bouncer\":\"$wf_bouncer\",\"net\":\"$wf_net\",\"image\":\"$(json_escape "$wf_img")\",\"mode\":\"$wf_mode\",\"test\":\"$wf_test\",\"test_msg\":\"$(json_escape "$wf_testmsg")\",\"msg\":\"$(json_escape "$wf_msg")\",\"alerts\":\"$wf_alerts\",\"swag_seen\":${wf_seen:-0},\"swag_need\":\"${wf_need-}\"}"
fi

# ---------------------------------------------------------------- ClamAV op de reverse proxy (agent 1.99.0, RzSense 1.257.0)
# Uploads scannen: ClamAV als eigen container (rzsense-clamav) die de uploadmappen van je apps alleen-lezen ziet. Elke ronde
# scant de agent de bestanden die sinds de vorige ronde nieuw of gewijzigd zijn (en op verzoek alles). Regels uit RzSense:
#   0 <tab> av <tab> on|off <tab> melden 0|1 <tab> verplaatsen 0|1
#   0 <tab> avdir <tab> /pad           (alleen binnen AV_DIRS_MAX op deze server; nooit systeemmappen)
#   0 <tab> avfull <tab> id            (volledige scan, op de achtergrond)
#   0 <tab> avrestore|avdelete <tab> qid   (een bestand uit de quarantaine terugzetten of definitief weghalen)
# Verplaatsen = het besmette bestand naar /var/lib/rzsense-clamav/quarantine/<qid> (alleen root, rechten 000), met de
# oorspronkelijke plek, eigenaar en rechten erbij, zodat terugzetten altijd kan. Vooraf kijkt de agent of er genoeg
# geheugen vrij is (AV_MIN_MB, standaard 1400): ClamAV heeft ruim een gigabyte nodig.
av_json=""
if [ "$HA_MODE" = 0 ] && [ "$(id -u)" = 0 ] && [ "${PROXY_GUARD:-1}" != 0 ] && [ -r "${t_cache-}" ] && grep -q $'^0\tav\t' "$t_cache"; then
    IFS=$'\t' read -r av_on _ av_move < <(awk -F'\t' '$1 == "0" && $2 == "av" { print $3 "\t" $4 "\t" $5; exit }' "$t_cache")
    av_ctr=rzsense-clamav; av_dir="${AV_DIR:-/var/lib/rzsense-clamav}"; av_img="${AV_IMAGE:-docker.io/clamav/clamav:1.4}"
    av_max="${AV_DIRS_MAX-/srv /opt /data /home /mnt /var/lib/docker/volumes /var/lib/containers/storage/volumes}"
    av_state=error; av_msg=""; av_sigs=""; av_found=""; av_ops=""; av_dirs_j=""; av_sugg=""; av_q=""; av_full="none"; av_fullid=""; av_new=0
    av_mem=$(awk '/^MemAvailable:/ { print int($2 / 1024) }' /proc/meminfo 2>/dev/null); av_mem=${av_mem:-0}
    # Agent 1.118.0: de engine waarin ClamAV ooit gemaakt is, blijft die engine (anders kon hij in Podman én Docker
    # ontstaan als de proxy een ronde niet gevonden werd: twee keer ruim een gigabyte geheugen)
    av_eng=$(cat "$av_dir/engine" 2>/dev/null | tr -dc 'a-z')
    case "$av_eng" in podman|docker) command -v "$av_eng" >/dev/null 2>&1 || av_eng="" ;; *) av_eng="" ;; esac
    [ -n "$av_eng" ] || av_eng=${px_eng-}
    if [ -z "$av_eng" ]; then for e in podman docker; do command -v "$e" >/dev/null 2>&1 && { av_eng=$e; break; }; done; fi
    avx() { ctrx "${AVX_T:-120}" "$av_eng" "$@"; }
    av_exists() { [ -n "$av_eng" ] && avx inspect "$av_ctr" >/dev/null 2>&1; }
    [ -f "$av_dir/engine" ] || { [ -d "$av_dir" ] && av_exists && echo "$av_eng" >"$av_dir/engine"; }   # bestaande installatie: vastleggen
    # Een tweede rzsense-clamav in de andere engine (echte Docker naast Podman) is van ons en dubbel: weg ermee
    av_other=""; [ "$av_eng" = podman ] && av_other=docker; [ "$av_eng" = docker ] && av_other=podman
    if [ -n "$av_other" ] && command -v "$av_other" >/dev/null 2>&1 && ! { [ "$av_other" = docker ] && docker_is_podman; } && ! { [ "$av_eng" = docker ] && docker_is_podman; } \
        && ctrx 30 "$av_other" inspect "$av_ctr" >/dev/null 2>&1; then
        ctrx 60 "$av_other" rm -f "$av_ctr" >/dev/null 2>&1 && act_log proxy 1 "ClamAV: dubbele container weggehaald" "$av_ctr in $av_other (hij draait in $av_eng)"
    fi
    # Een map mag als hij bestaat, echt een map is, binnen het plafond ligt en geen systeemmap of eigen map van RzSense is
    av_ok_dir() {
        local d r m
        r=$(realpath -e -- "$1" 2>/dev/null) || { echo "bestaat niet"; return 1; }
        [ -d "$r" ] || { echo "geen map"; return 1; }
        case "$r/" in /|/etc/*|/usr/*|/bin/*|/sbin/*|/lib/*|/lib64/*|/boot/*|/proc/*|/sys/*|/dev/*|/run/*|/root/*|/var/lib/rzsense-*) echo "systeemmap"; return 1 ;; esac
        for m in $av_max; do
            m=${m%/}
            [ -n "$m" ] && { [ "$r" = "$m" ] || [[ "$r" == "$m/"* ]]; } && { echo "$r"; return 0; }
        done
        echo "buiten het plafond (AV_DIRS_MAX)"; return 1
    }
    if [ "$av_on" != on ]; then
        if av_exists; then avx rm -f "$av_ctr" >/dev/null 2>&1; act_log proxy 1 "ClamAV uit" "container $av_ctr weggehaald (de quarantaine blijft)"; fi
        rm -f "$av_dir/env.hash"
        av_state=off
    elif [ -z "$av_eng" ]; then
        av_state=unsupported; av_msg="geen Podman of Docker gevonden"
    else
        mkdir -p "$av_dir/db" "$av_dir/work" "$av_dir/quarantine"; chmod 700 "$av_dir" "$av_dir/quarantine"
        # 1. Mappen: alleen wat mag; de rest met de reden terug naar RzSense
        av_ok=()
        while IFS=$'\t' read -r _ _ p; do
            [ -n "$p" ] || continue
            if r=$(av_ok_dir "$p"); then av_ok+=("$r"); av_dirs_j+="${av_dirs_j:+,}{\"p\":\"$(json_escape "$p")\",\"ok\":1}"
            else av_dirs_j+="${av_dirs_j:+,}{\"p\":\"$(json_escape "$p")\",\"ok\":0,\"why\":\"$(json_escape "$r")\"}"; fi
        done < <(awk -F'\t' '$1 == "0" && $2 == "avdir"' "$t_cache" | head -n 30)
        mapfile -t av_ok < <(printf '%s\n' "${av_ok[@]}" | awk 'NF && !s[$0]++' | sort)
        # 2. Voorstellen: de mappen van de andere containers (volumes en bind-mounts) binnen het plafond
        while read -r c; do
            case "$c" in ''|rzsense-*|"${px_ctr-}") continue ;; esac
            # Agent 1.120.0: ook waar de map in de app zit (bv. /data of /config), zodat je ziet welke de uploads zijn
            while IFS=$'\t' read -r src dst; do
                [ -n "$src" ] && av_ok_dir "$src" >/dev/null && av_sugg+="${av_sugg:+,}{\"c\":\"$(json_escape "$c")\",\"p\":\"$(json_escape "$src")\",\"d\":\"$(json_escape "$dst")\"}"
            done < <(avx inspect -f '{{range .Mounts}}{{.Source}}{{"\t"}}{{.Destination}}{{"\n"}}{{end}}' "$c" 2>/dev/null | head -n 20)
        done < <(avx ps --format '{{.Names}}' 2>/dev/null | head -n 60)
        # 3. Container: (opnieuw) aanmaken als hij er niet is of de mappen veranderden; eerst genoeg geheugen?
        av_mounts=(); for d in "${av_ok[@]}"; do av_mounts+=(-v "$d:$d:ro"); done
        av_ehash=$(printf '%s|' "$av_img" "${av_ok[@]}" | sha1sum | cut -c1-12)
        if ! av_exists || [ "$(cat "$av_dir/env.hash" 2>/dev/null)" != "$av_ehash" ]; then
            if ! av_exists && [ "$av_mem" -lt "${AV_MIN_MB:-1400}" ]; then
                av_state=lowmem; av_msg="te weinig vrij geheugen: $av_mem MB, nodig ${AV_MIN_MB:-1400} MB"
            else
                avx rm -f "$av_ctr" >/dev/null 2>&1
                # Geen relabel (:Z) op de mappen van je apps: dat zou hun rechten veranderen; daarom label=disable
                if out=$(AVX_T=900 avx run -d --name "$av_ctr" --restart unless-stopped --security-opt label=disable \
                    -v "$av_dir/db:/var/lib/clamav" -v "$av_dir/work:/rzwork:ro" "${av_mounts[@]}" "$av_img" 2>&1); then
                    echo "$av_ehash" >"$av_dir/env.hash"; echo "$av_eng" >"$av_dir/engine"
                    act_log proxy 1 "ClamAV gestart" "$av_img, ${#av_ok[@]} mappen"
                else
                    av_msg="starten mislukt: $(tail -n 2 <<<"$out" | tr '\n' ' ' | cut -c1-200)"
                fi
            fi
        fi
        # 4. Bestand gevonden: melden en (als de schakelaar aan staat) naar de quarantaine
        av_hit() {  # av_hit <pad> <handtekening>
            local p=$1 sig=$2 r ok=0 d sha sz qid="" moved=0
            r=$(realpath -e -- "$p" 2>/dev/null) || return 0
            [ -f "$r" ] && [ ! -L "$p" ] || return 0
            for d in "${av_ok[@]}"; do [[ "$r" == "$d/"* ]] && ok=1; done
            [ "$ok" = 1 ] || return 0
            sha=$(sha256sum -- "$r" 2>/dev/null | cut -c1-64); sz=$(stat -c %s -- "$r" 2>/dev/null || echo 0)
            grep -qx "$sha" "$av_dir/allow.sha" 2>/dev/null && return 0   # teruggezet door de beheerder: niet opnieuw
            if [ "$av_move" = 1 ]; then
                qid="$(date +%Y%m%d%H%M%S)-$(head -c 4 /dev/urandom | od -An -tx1 | tr -d ' \n')"
                mkdir -m 700 "$av_dir/quarantine/$qid" &&
                    printf '%s\t%s\t%s\t%s\t%s\t%s\t%s\n' "$r" "$sig" "$sha" "$sz" "$(stat -c '%u:%g' -- "$r")" "$(stat -c '%a' -- "$r")" "$(date +%s)" >"$av_dir/quarantine/$qid/meta" &&
                    mv -- "$r" "$av_dir/quarantine/$qid/file" && chmod 000 "$av_dir/quarantine/$qid/file" && moved=1
                [ "$moved" = 1 ] || { rm -rf "${av_dir:?}/quarantine/$qid"; qid=""; }
            fi
            act_log proxy "$moved" "ClamAV: $sig" "$r$([ "$moved" = 1 ] && echo " → quarantaine $qid")"
            av_found+="${av_found:+,}{\"p\":\"$(json_escape "$r")\",\"sig\":\"$(json_escape "$sig")\",\"sha\":\"$sha\",\"size\":${sz:-0},\"qid\":\"$qid\",\"moved\":$moved}"
        }
        # Beginpunt 2 seconden terug: BusyBox (Alpine) vergelijkt tijden per hele seconde, zodat een bestand uit dezelfde
        # seconde anders gemist wordt. Een bestand twee keer scannen is onschuldig.
        av_stamp() { touch -t "$(date -d "@$(( $(date +%s) - 2 ))" +%Y%m%d%H%M.%S 2>/dev/null)" "$1" 2>/dev/null || touch "$1"; }
        av_parse() { while IFS= read -r l; do [[ "$l" == *': '*' FOUND' ]] || continue; l=${l% FOUND}; av_hit "${l%: *}" "${l##*: }"; done; }
        # 5. Klaar? Dan de nieuwe bestanden scannen (de eerste keer alleen een beginpunt: alles = volledige scan)
        if [ "$(avx inspect -f '{{.State.Running}}' "$av_ctr" 2>/dev/null)" = true ]; then
            if avx exec "$av_ctr" clamdscan --no-summary /etc/hostname >/dev/null 2>&1; then
                av_state=ok
                av_sigs=$(avx exec "$av_ctr" clamdscan --version 2>/dev/null | head -n 1 | cut -c1-80)
                if [ ! -f "$av_dir/last.stamp" ]; then
                    av_stamp "$av_dir/last.stamp"; av_msg=${av_msg:-"klaar; nieuwe bestanden worden vanaf nu gescand"}
                elif [ ${#av_ok[@]} -gt 0 ]; then
                    av_stamp "$av_dir/next.stamp"
                    find "${av_ok[@]}" -xdev -type f -newer "$av_dir/last.stamp" -size -"$(( ${AV_MAX_MB:-100} * 1024 ))"k ! -name '*'$'\n''*' 2>/dev/null | head -n 2001 >"$av_dir/work/list.txt"
                    av_new=$(wc -l <"$av_dir/work/list.txt")
                    if [ "$av_new" -gt 0 ]; then
                        out=$(AVX_T=600 avx exec "$av_ctr" clamdscan --no-summary --infected --file-list=/rzwork/list.txt 2>&1); rc=$?
                        av_parse <<<"$out"
                        [ "$rc" -le 1 ] || av_msg="scan gaf fout $rc: $(grep -v FOUND <<<"$out" | head -n 1 | cut -c1-150)"
                    fi
                    [ "$av_new" -gt 2000 ] && av_msg="meer dan 2000 nieuwe bestanden in één minuut: start een volledige scan"
                    mv -f "$av_dir/next.stamp" "$av_dir/last.stamp"
                    : >"$av_dir/work/list.txt"
                fi
                # Volledige scan op verzoek, op de achtergrond; de uitkomst verwerkt een volgende ronde
                av_fullid=$(awk -F'\t' '$1 == "0" && $2 == "avfull" { print $3; exit }' "$t_cache" | tr -dc '0-9a-z-' | cut -c1-40)
                if [ -f "$av_dir/full.rc" ] && [ ! -f "$av_dir/full.done" ]; then
                    av_parse <"$av_dir/full.out"; cp "$av_dir/full.id" "$av_dir/full.done"
                    act_log proxy 1 "ClamAV: volledige scan klaar" "$(grep -c ' FOUND$' "$av_dir/full.out") gevonden"
                fi
                if [ -n "$av_fullid" ] && [ "$(cat "$av_dir/full.id" 2>/dev/null)" != "$av_fullid" ] && [ ${#av_ok[@]} -gt 0 ]; then
                    rm -f "$av_dir/full.rc" "$av_dir/full.out" "$av_dir/full.done"; echo "$av_fullid" >"$av_dir/full.id"
                    nohup sh -c 'e=$0; c=$1; d=$2; shift 2; timeout 21600 "$e" exec "$c" clamdscan --no-summary --infected --multiscan "$@" >"$d/full.out" 2>&1; echo $? >"$d/full.rc"' \
                        "$av_eng" "$av_ctr" "$av_dir" "${av_ok[@]}" >/dev/null 2>&1 &
                    act_log proxy 1 "ClamAV: volledige scan gestart" "${#av_ok[@]} mappen"
                fi
                if [ -f "$av_dir/full.id" ]; then
                    if [ -f "$av_dir/full.done" ]; then av_full="done"; else av_full="running"; fi
                fi
            else
                av_state=starting; av_msg=${av_msg:-"ClamAV start nog (virusdefinities laden; de eerste keer een paar minuten)"}
            fi
        elif [ "$av_state" != lowmem ] && av_exists; then
            # Agent 1.118.0: gestopt (bv. na een herstart van de server: Podman start "unless-stopped" niet vanzelf zonder
            # podman-restart.service, of te weinig geheugen). Zoals bij Suricata: reden tonen en hooguit elke 10 minuten opnieuw starten.
            av_st=$(avx inspect -f '{{.State.Status}} {{.State.ExitCode}}' "$av_ctr" 2>/dev/null)
            av_log=$(avx logs --tail 4 "$av_ctr" 2>&1 | grep -v '^\s*$' | tail -n 2 | tr '\n' ' ' | cut -c1-220)
            if [ -z "$(find "$av_dir/start.at" -mmin -10 2>/dev/null)" ]; then
                touch "$av_dir/start.at"
                if [ "$av_mem" -lt "${AV_MIN_MB:-1400}" ]; then
                    av_state=lowmem; av_msg="gestopt en te weinig vrij geheugen om opnieuw te starten: $av_mem MB, nodig ${AV_MIN_MB:-1400} MB"
                elif avx start "$av_ctr" >/dev/null 2>&1 && sleep 3 && [ "$(avx inspect -f '{{.State.Running}}' "$av_ctr" 2>/dev/null)" = true ]; then
                    av_state=starting; av_msg="opnieuw gestart (was: ${av_st:-onbekend}); virusdefinities laden"
                    act_log proxy 1 "ClamAV opnieuw gestart" "was: ${av_st:-onbekend}"
                fi
            fi
            [ "$av_state" = starting ] || [ "$av_state" = lowmem ] || av_msg=${av_msg:-"de container draait niet (${av_st:-onbekend}${av_log:+: $av_log}); bekijk: $av_eng logs --tail 30 $av_ctr"}
        elif [ "$av_state" != lowmem ]; then
            av_msg=${av_msg:-"de container draait niet"}
        fi
        # 6. Quarantaine: terugzetten of definitief weghalen op verzoek, en de lijst meesturen
        while IFS=$'\t' read -r _ op qid; do
            [[ "$qid" =~ ^[0-9]{14}-[0-9a-f]{8}$ ]] || continue
            qd="$av_dir/quarantine/$qid"; ok=1; m=""
            if [ ! -d "$qd" ]; then m="niet (meer) in de quarantaine"
            elif [ "$op" = avdelete ]; then rm -rf -- "$qd"; m="definitief weggehaald"; act_log proxy 1 "ClamAV: uit de quarantaine weggehaald" "$qid"
            else
                IFS=$'\t' read -r op_p _ op_sha _ op_own op_mode _ <"$qd/meta"
                if [ -e "$op_p" ]; then ok=0; m="er staat al een bestand op $op_p"
                elif [ ! -d "$(dirname -- "$op_p")" ]; then ok=0; m="de map bestaat niet meer"
                elif mv -- "$qd/file" "$op_p" && chown "$op_own" -- "$op_p" && chmod "$op_mode" -- "$op_p"; then
                    echo "$op_sha" >>"$av_dir/allow.sha"; rm -rf -- "$qd"; m="teruggezet"; act_log proxy 1 "ClamAV: teruggezet" "$op_p"
                else ok=0; m="terugzetten mislukt"; fi
            fi
            av_ops+="${av_ops:+,}{\"qid\":\"$qid\",\"op\":\"${op#av}\",\"ok\":$ok,\"msg\":\"$(json_escape "$m")\"}"
        done < <(awk -F'\t' '$1 == "0" && ($2 == "avrestore" || $2 == "avdelete")' "$t_cache" | head -n 50)
        for qd in "$av_dir"/quarantine/*/; do
            [ -f "$qd/meta" ] || continue
            IFS=$'\t' read -r q_p q_sig q_sha q_sz _ _ q_at <"$qd/meta"
            av_q+="${av_q:+,}{\"qid\":\"$(basename "$qd")\",\"p\":\"$(json_escape "$q_p")\",\"sig\":\"$(json_escape "$q_sig")\",\"sha\":\"$q_sha\",\"size\":${q_sz:-0},\"at\":${q_at:-0}}"
        done
    fi
    av_json="{\"state\":\"$av_state\",\"msg\":\"$(json_escape "$av_msg")\",\"mem\":$av_mem,\"image\":\"$(json_escape "$av_img")\",\"sigs\":\"$(json_escape "$av_sigs")\",\"new\":$av_new,\"full\":\"$av_full\",\"full_id\":\"$(cat "$av_dir/full.id" 2>/dev/null | tr -dc '0-9a-z-')\",\"dirs\":[$av_dirs_j],\"suggest\":[$av_sugg],\"found\":[$av_found],\"quarantine\":[$av_q],\"ops\":[$av_ops]}"
fi

# ---------------------------------------------------------------- Suricata op het proxynetwerk (agent 1.101.0, RzSense 1.260.0)
# Tussen de reverse proxy en je apps loopt het verkeer onversleuteld over de netwerkbrug van Podman of Docker. Daar kijkt een
# eigen Suricata-container (rzsense-suricata, --network host, alleen meekijken) naar aanvallen en malware. Regels uit RzSense:
#   0 <tab> nids <tab> on|off <tab> web|balanced|full <tab> auto|interface,interface
# web = aanvallen op webapps; balanced = ook malware, command-and-control en cryptominers van je apps naar buiten; full = alle
# regels van Emerging Threats Open. De regels werkt de agent elke dag bij (suricata-update, op de achtergrond). De meldingen
# gaan naar RzSense zoals die van een gewone Suricata (IDS-incidenten). Vooraf kijkt hij of er genoeg geheugen vrij is
# (NIDS_MIN_MB, standaard 800). Uit: de container weg.
nids_json=""
if [ "$HA_MODE" = 0 ] && [ "$(id -u)" = 0 ] && [ "${PROXY_GUARD:-1}" != 0 ] && [ -r "${t_cache-}" ] && grep -q $'^0\tnids\t' "$t_cache"; then
    IFS=$'\t' read -r nd_on nd_prof nd_if < <(awk -F'\t' '$1 == "0" && $2 == "nids" { print $3 "\t" $4 "\t" $5; exit }' "$t_cache")
    [[ "$nd_prof" =~ ^(web|balanced|full)$ ]] || nd_prof=balanced
    # Agent 1.101.7: de naam kan uitwijken (rzsense-suricata-2 …) als de vaste naam vastzit in de opslag van Podman
    nd_dir="${NIDS_DIR:-/var/lib/rzsense-suricata}"; nd_ctr=$(cat "$nd_dir/ctr.name" 2>/dev/null); [[ "$nd_ctr" =~ ^rzsense-suricata(-[0-9]+)?$ ]] || nd_ctr=rzsense-suricata; nd_img="${NIDS_IMAGE:-docker.io/jasonish/suricata:7.0}"
    nd_state=error; nd_msg=""; nd_rules=0; nd_alerts=""; nd_found=(); nd_use=()
    nd_mem=$(awk '/^MemAvailable:/ { print int($2 / 1024) }' /proc/meminfo 2>/dev/null); nd_mem=${nd_mem:-0}
    nd_eng=${px_eng-}
    if [ -z "$nd_eng" ]; then for e in podman docker; do command -v "$e" >/dev/null 2>&1 && { nd_eng=$e; break; }; done; fi
    ndx() { ctrx "${NDX_T:-60}" "$nd_eng" "$@"; }
    nd_exists() { [ -n "$nd_eng" ] && ndx inspect "$nd_ctr" >/dev/null 2>&1; }
    if [ "$nd_on" != on ]; then
        if nd_exists; then ndx rm -f "$nd_ctr" >/dev/null 2>&1; act_log proxy 1 "Suricata (proxynetwerk) uit" "container $nd_ctr weggehaald"; fi
        rm -f "$nd_dir/env.hash"
        nd_state=off
    elif [ -z "$nd_eng" ] || [ -z "${px_ctr-}" ]; then
        nd_state=unsupported; nd_msg="geen reverse proxy in Podman of Docker gevonden"
    else
        # 1. Welke netwerkbruggen? (de netwerken van de proxycontainer, behalve dat van de WAF)
        for net in $(ndx inspect -f '{{range $k, $v := .NetworkSettings.Networks}}{{$k}} {{end}}' "$px_ctr" 2>/dev/null); do
            [ "$net" = rzsense ] && continue
            if [ "$nd_eng" = podman ]; then
                ifn=$(ndx network inspect -f '{{.NetworkInterface}}' "$net" 2>/dev/null | head -n 1)
                [ -n "$ifn" ] && [ "$ifn" != '<no value>' ] || ifn=$(ndx network inspect "$net" 2>/dev/null | grep -o '"network_interface": *"[^"]*"' | head -n 1 | cut -d'"' -f4)
            else
                ifn=$(ndx network inspect -f '{{index .Options "com.docker.network.bridge.name"}}' "$net" 2>/dev/null | head -n 1)
                if [ -z "$ifn" ] || [ "$ifn" = '<no value>' ]; then
                    if [ "$net" = bridge ]; then ifn=docker0; else ifn="br-$(ndx network inspect -f '{{.Id}}' "$net" 2>/dev/null | cut -c1-12)"; fi
                fi
            fi
            [[ "$ifn" =~ ^[A-Za-z0-9_.-]{1,15}$ ]] && [ -e "/sys/class/net/$ifn" ] && nd_found+=("$ifn")
        done
        if [ "$nd_if" = auto ] || [ -z "$nd_if" ]; then nd_use=("${nd_found[@]}")
        else
            IFS=',' read -r -a nd_req <<<"$nd_if"
            for ifn in "${nd_req[@]}"; do [[ "$ifn" =~ ^[A-Za-z0-9_.-]{1,15}$ ]] && [ -e "/sys/class/net/$ifn" ] && nd_use+=("$ifn"); done
        fi
        nd_use=("${nd_use[@]:0:4}")
        if [ ${#nd_use[@]} -eq 0 ]; then
            nd_msg="geen netwerkbrug gevonden (stel de interface in RzSense in)"
        else
            mkdir -p "$nd_dir/log" "$nd_dir/lib" "$nd_dir/etc"; chmod 700 "$nd_dir"
            # 2. Regelprofiel: welke groepen van Emerging Threats Open uit (suricata-update leest disable.conf)
            nd_keep="web_server web_specific_apps exploit sql attack_response shellcode scan current_events"
            [ "$nd_prof" != web ] && nd_keep+=" malware mobile_malware coinminer exploit_kit phishing dns worm dos user_agents"
            nd_dis=""
            if [ "$nd_prof" != full ]; then
                read -r -a nd_all <<<"activex adware_pup attack_response chat coinminer current_events dns dos exploit exploit_kit files ftp games hunting icmp icmp_info imap inappropriate info ja3 malware misc mobile_malware netbios p2p phishing policy pop3 rpc scada scan shellcode smb smtp snmp sql telnet tftp user_agents voip web_client web_server web_specific_apps worm"
                for g in "${nd_all[@]}"; do
                    [[ " $nd_keep " == *" $g "* ]] || nd_dis+="group:emerging-$g.rules"$'\n'
                done
            fi
            printf '# RzSense: beheerd door de RzSense-agent (profiel %s)\n%s' "$nd_prof" "$nd_dis" >"$nd_dir/etc/disable.conf"
            # Agent 1.101.5: "m2" = disable.conf schrijfbaar gekoppeld; 1.101.8: "m3" = offloading uit (het startscript van het image doet chown op
            # /etc/suricata en stopte met exit 1 bij :ro); een andere waarde maakt een bestaande container één keer opnieuw
            nd_ehash=$(printf '%s|' "$nd_img" m3 "${nd_use[@]}" | sha1sum | cut -c1-12)
            nd_rhash=$(sha1sum <"$nd_dir/etc/disable.conf" | cut -c1-12)
            # 3. Container: (opnieuw) als hij er niet is of de interfaces veranderden; eerst genoeg geheugen?
            if ! nd_exists || [ "$(cat "$nd_dir/env.hash" 2>/dev/null)" != "$nd_ehash" ]; then
                if ! nd_exists && [ "$nd_mem" -lt "${NIDS_MIN_MB:-800}" ]; then
                    nd_state=lowmem; nd_msg="te weinig vrij geheugen: $nd_mem MB, nodig ${NIDS_MIN_MB:-800} MB"
                else
                    ndx rm -f "$nd_ctr" >/dev/null 2>&1
                    nd_args=(); for ifn in "${nd_use[@]}"; do nd_args+=(-i "$ifn"); done
                    # Agent 1.101.8: offloading (GRO/TSO) op de brug uit zolang Suricata draait (Suricata zet het daarna terug);
                    # anders plakt de kernel pakketten samen tot ~13 KB, worden ze afgekapt ("truncated packet") en niet goed onderzocht
                    nd_args+=(--set capture.disable-offloading=true)
                    nd_run() { NDX_T=900 ndx run -d --name "$nd_ctr" --restart unless-stopped --network host --cap-add net_admin --cap-add net_raw --cap-add sys_nice \
                        -v "$nd_dir/log:/var/log/suricata:Z" -v "$nd_dir/lib:/var/lib/suricata:Z" -v "$nd_dir/etc/disable.conf:/etc/suricata/disable.conf:Z" \
                        "$nd_img" "${nd_args[@]}" 2>&1; }
                    out=$(nd_run); nd_rc=$?
                    # Agent 1.101.6: naam nog in gebruik door een restant in de opslag van Podman (afgebroken aanmaken);
                    # "rm -f" ziet dat niet, "rm --storage" wel. Opruimen en één keer opnieuw.
                    if [ "$nd_rc" != 0 ] && [ "$nd_eng" = podman ] && [[ "$out" == *"already in use"* ]]; then
                        # 1.101.7: ook als het restant nog gekoppeld is (mount): eerst --force, dan de vastgelopen koppeling
                        # (alleen een .../overlay/<id>/merged uit de foutmelding) los en nog eens
                        nd_rm=$(ndx rm -f "$nd_ctr" 2>&1; ndx rm --storage --force "$nd_ctr" 2>&1)
                        nd_mnt=$(grep -oE '/[A-Za-z0-9_./-]*/overlay/[0-9a-f]{64}/merged' <<<"$nd_rm" | head -n 1)
                        if [ -n "$nd_mnt" ] && [[ "$nd_mnt" != *..* ]]; then umount -l "$nd_mnt" 2>/dev/null; ndx rm --storage --force "$nd_ctr" >/dev/null 2>&1; fi
                        act_log proxy 1 "Suricata (proxynetwerk): achtergebleven container opgeruimd" "$nd_ctr"
                        out=$(nd_run); nd_rc=$?
                        if [ "$nd_rc" != 0 ] && [[ "$out" == *"already in use"* ]]; then
                            # Zit de naam nog steeds vast (pas weg na een herstart van de server): een andere naam gebruiken
                            nd_n=${nd_ctr##*-}; [[ "$nd_n" =~ ^[0-9]+$ ]] && nd_n=$((nd_n + 1)) || nd_n=2
                            nd_ctr="rzsense-suricata-$nd_n"; echo "$nd_ctr" >"$nd_dir/ctr.name"
                            act_log proxy 1 "Suricata (proxynetwerk): andere containernaam" "$nd_ctr (de vorige naam zit vast in Podman tot een herstart)"
                            ndx rm -f "$nd_ctr" >/dev/null 2>&1; out=$(nd_run); nd_rc=$?
                        fi
                    fi
                    if [ "$nd_rc" = 0 ]; then
                        echo "$nd_ehash" >"$nd_dir/env.hash"; rm -f "$nd_dir/rules.hash"
                        act_log proxy 1 "Suricata (proxynetwerk) gestart" "${nd_use[*]}, profiel $nd_prof"
                    else
                        nd_msg="starten mislukt: $(tail -n 2 <<<"$out" | tr '\n' ' ' | cut -c1-200)"
                    fi
                fi
            fi
            if [ "$(ndx inspect -f '{{.State.Running}}' "$nd_ctr" 2>/dev/null)" = true ]; then
                # 4. Regels bijwerken (nieuw profiel of ouder dan een dag), op de achtergrond; daarna herstarten om ze te laden
                nd_rf="$nd_dir/lib/rules/suricata.rules"
                # Agent 1.118.1: "ouder dan een dag" telt vanaf het laatste bijwerken (update.at), niet vanaf de datum van het
                # regelbestand: suricata-update herschrijft dat niet als er niets veranderd is. Daardoor werd elke ronde opnieuw
                # bijgewerkt en Suricata herstart (lange rondes, "agent stil"). Herstarten alleen als de regels echt veranderden.
                if [ -f "$nd_dir/update.rc" ]; then
                    if [ "$(cat "$nd_dir/update.rc")" = 0 ]; then
                        touch "$nd_dir/update.at"
                        nd_new=$(sha1sum <"$nd_rf" 2>/dev/null | cut -c1-40)
                        if [ -n "$nd_new" ] && [ "$nd_new" != "$(cat "$nd_dir/rules.sum" 2>/dev/null)" ]; then
                            echo "$nd_new" >"$nd_dir/rules.sum"
                            ndx restart "$nd_ctr" >/dev/null 2>&1 && act_log proxy 1 "Suricata (proxynetwerk): regels bijgewerkt" "profiel $nd_prof"
                        fi
                    else
                        nd_msg="regels bijwerken mislukt: $(tail -n 1 "$nd_dir/update.out" 2>/dev/null | cut -c1-150)"
                        touch "$nd_dir/update.at"   # niet elke ronde opnieuw proberen: over een dag weer (of bij een ander profiel)
                    fi
                    rm -f "$nd_dir/update.rc"
                elif [ ! -f "$nd_dir/update.run" ] && { [ ! -s "$nd_rf" ] && [ -z "$(find "$nd_dir/update.at" -mmin -60 2>/dev/null)" ] \
                    || [ "$(cat "$nd_dir/rules.hash" 2>/dev/null)" != "$nd_rhash" ] || [ -z "$(find "$nd_dir/update.at" -mmin -1440 2>/dev/null)" ]; }; then
                    echo "$nd_rhash" >"$nd_dir/rules.hash"; touch "$nd_dir/update.run"
                    nohup sh -c 'timeout 600 "$0" exec "$1" suricata-update --no-test --no-reload >"$2/update.out" 2>&1; echo $? >"$2/update.rc"; rm -f "$2/update.run"' \
                        "$nd_eng" "$nd_ctr" "$nd_dir" >/dev/null 2>&1 &
                fi
                nd_rules=$(grep -c '^alert' "$nd_rf" 2>/dev/null); nd_rules=${nd_rules:-0}
                if [ -f "$nd_dir/log/eve.json" ] || [ -f "$nd_dir/log/suricata.log" ]; then
                    nd_state=ok; [ "$nd_rules" -gt 0 ] || nd_msg=${nd_msg:-"regels worden opgehaald (de eerste keer een paar minuten)"}
                else nd_state=starting; nd_msg=${nd_msg:-"Suricata start nog"}; fi
                # 5. Nieuwe meldingen uit eve.json (zelfde verwerking als een gewone Suricata); groot bestand = leegmaken
                nd_eve="$nd_dir/log/eve.json"
                if [ -r "$nd_eve" ]; then
                    nd_size=$(stat -c %s "$nd_eve" 2>/dev/null || echo 0); nd_pos=$(cat "$nd_dir/eve.pos" 2>/dev/null); [[ "$nd_pos" =~ ^[0-9]+$ ]] || nd_pos=-1
                    [ "$nd_pos" -gt "$nd_size" ] && nd_pos=0
                    if [ "$nd_pos" -ge 0 ]; then
                        nd_alerts=$(tail -c +$(( nd_pos + 1 )) "$nd_eve" 2>/dev/null | head -c $(( nd_size - nd_pos )) | tail -n 50000 | edr_eve_awk)
                    fi
                    if [ "$nd_size" -gt $(( ${NIDS_EVE_MB:-64} * 1048576 )) ]; then : >"$nd_eve"; nd_size=0; fi
                    echo "$nd_size" >"$nd_dir/eve.pos"
                fi
            elif [ "$nd_state" != lowmem ] && nd_exists; then
                # Agent 1.101.3: gestopt (fout bij het starten, of na een herstart van de server: Podman start
                # "unless-stopped" niet vanzelf zonder podman-restart.service). Reden en laatste logregels tonen,
                # en hooguit elke 10 minuten opnieuw starten.
                nd_st=$(ndx inspect -f '{{.State.Status}} {{.State.ExitCode}}' "$nd_ctr" 2>/dev/null)
                nd_log=$(ndx logs --tail 4 "$nd_ctr" 2>&1 | grep -v '^\s*$' | tail -n 2 | tr '\n' ' ' | cut -c1-220)
                if [ -z "$(find "$nd_dir/start.at" -mmin -10 2>/dev/null)" ]; then
                    touch "$nd_dir/start.at"
                    if ndx start "$nd_ctr" >/dev/null 2>&1 && sleep 3 && [ "$(ndx inspect -f '{{.State.Running}}' "$nd_ctr" 2>/dev/null)" = true ]; then
                        nd_state=starting; nd_msg="opnieuw gestart"
                        act_log proxy 1 "Suricata (proxynetwerk) opnieuw gestart" "was: ${nd_st:-onbekend}"
                    fi
                fi
                [ "$nd_state" = starting ] || nd_msg=${nd_msg:-"de container draait niet (${nd_st:-onbekend}${nd_log:+: $nd_log}); bekijk: $nd_eng logs --tail 30 $nd_ctr"}
            elif [ "$nd_state" != lowmem ]; then
                nd_msg=${nd_msg:-"de container draait niet"}
            fi
        fi
    fi
    nd_j() { local x o=""; for x in "$@"; do o+="${o:+,}\"$(json_escape "$x")\""; done; printf '%s' "$o"; }
    nids_json="{\"state\":\"$nd_state\",\"msg\":\"$(json_escape "$nd_msg")\",\"mem\":$nd_mem,\"image\":\"$(json_escape "$nd_img")\",\"profile\":\"$nd_prof\",\"rules\":$nd_rules,\"ifaces\":[$(nd_j "${nd_use[@]}")],\"found\":[$(nd_j "${nd_found[@]}")],\"alerts\":[$nd_alerts]}"
fi
