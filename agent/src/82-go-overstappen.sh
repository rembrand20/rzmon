# ---------------------------------------------------------------- Overstappen op de Go-agent (agent 1.128.0, RzSense 1.406.0)
lap goauto
# Vraagt RzSense het (regel "0 <tab> goauto <tab> 1": Instellingen → Agents → Automatisch overstappen op de Go-agent), dan
# installeert deze agent zelf de Go-agent (rzsense) ernaast, als proef. Veilig:
#  - het bestand komt van je eigen RzSense en wordt alleen gebruikt als de handtekening van de ontwikkelaar klopt
#    (dezelfde sleutel als bij het bijwerken van deze agent); daarna wordt het nog eens gestart om te zien of het hier draait;
#  - het neerzetten in /usr/local/bin en het inrichten ("rzsense setup": proefdienst, bewakertje, daemon) gaat met een vast
#    script in een eigen systemd-eenheid (deze agent zelf mag /usr en /etc niet beschrijven); dat script controleert de
#    SHA-256 van het gecontroleerde bestand nog eens;
#  - de bash-agent blijft het werk doen tot RzSense na een goede proef de Go-agent laat overnemen.
# Niet op de Home Assistant-add-on, een relay of TrueNAS; niet zonder systemd. Hooguit eens per 6 uur een poging.
# Uit op deze server: GO_AUTO=0 in /etc/default/rzmon-agent (dat wint altijd).
goauto_json=""
ga_line=""
[ -r "${t_cache-}" ] && ga_line=$(awk -F'\t' '$1 == "0" && $2 == "goauto" && $3 == "1" { print; exit }' "$t_cache")
ga_dir="$t_dir/goauto"
ga_report() {  # ga_report ok|fail|skip <tekst>
    goauto_json="{\"st\":\"$1\",\"msg\":\"$(json_escape "$2")\"}"
    printf '%s\t%s\n' "$1" "$2" >"$ga_dir/last" 2>/dev/null
}
if [ -n "$ga_line" ] && [ "$TEST" != 1 ] && [ "$HA_MODE" != 1 ] && [ "${RELAY_MODE-}" != 1 ]; then
    mkdir -p "$ga_dir" 2>/dev/null && chmod 700 "$ga_dir" 2>/dev/null
    if [ -f "$ga_dir/try" ] && [ $(( $(date +%s) - $(stat -c %Y "$ga_dir/try" 2>/dev/null || echo 0) )) -lt 21600 ]; then
        :   # de vorige poging is nog geen 6 uur oud
    elif [ -x /usr/local/bin/rzsense ] && [ -f /etc/systemd/system/rzsense-fallback.timer ]; then
        :   # staat er al: de proefrondes komen vanzelf
    else
        : >"$ga_dir/try"
        case "$(uname -m)" in
            x86_64|amd64) ga_arch=amd64 ;;
            aarch64|arm64) ga_arch=arm64 ;;
            armv7l|armv8l) ga_arch=armv7 ;;
            *) ga_arch="" ;;
        esac
        if [ "${GO_AUTO:-1}" = 0 ]; then
            ga_report skip "GO_AUTO=0 in /etc/default/rzmon-agent"
        elif [ "$(id -u)" != 0 ]; then
            ga_report skip "de agent draait niet als root"
        elif command -v midclt >/dev/null 2>&1 || grep -qi truenas /etc/version 2>/dev/null; then
            ga_report skip "TrueNAS SCALE wordt nog niet ondersteund"
        elif ! command -v systemctl >/dev/null 2>&1 || [ ! -d "${GA_SYSD:-/run/systemd/system}" ]; then   # GA_SYSD: alleen voor de test
            ga_report skip "geen systemd"
        elif [ -z "$ga_arch" ]; then
            ga_report skip "geen Go-agent voor deze processor ($(uname -m))"
        else
            ga_k=(-fsS -m 120 "${tls[@]}")
            rm -f "$ga_dir/rzsense" "$ga_dir/rzsense.sig"
            if ! curl "${ga_k[@]}" -o "$ga_dir/rzsense" "${MONITOR_URL%/}/api.php?action=agent_go_bin&arch=$ga_arch" 2>/dev/null \
                || ! curl "${ga_k[@]}" -o "$ga_dir/rzsense.sig" "${MONITOR_URL%/}/api.php?action=agent_go_sig&arch=$ga_arch" 2>/dev/null; then
                ga_report fail "downloaden bij RzSense mislukt (heeft RzSense het bestand voor $ga_arch al?)"
            else
                sig_check "$ga_dir/rzsense" "$ga_dir/rzsense.sig"; ga_s=$?
                if [ "$ga_s" = 2 ]; then
                    ga_report skip "OpenSSL op deze server is ouder dan 3.0 en kan de handtekening niet controleren"
                elif [ "$ga_s" != 0 ]; then
                    ga_report fail "de handtekening klopt niet: het bestand is niet van de ontwikkelaar"
                elif ! chmod 700 "$ga_dir/rzsense" || ! ga_ver=$("$ga_dir/rzsense" version 2>/dev/null); then
                    ga_report fail "het bestand draait hier niet (staat $ga_dir op noexec?)"
                elif ! "$ga_dir/rzsense" caps 2>/dev/null | grep -qw setup; then
                    ga_report fail "$ga_ver kan zichzelf nog niet inrichten; RzSense heeft een nieuwere Go-agent nodig"
                else
                    ga_sha=$(sha256sum "$ga_dir/rzsense" | cut -d' ' -f1)
                    # Een vast script: alleen dit gecontroleerde bestand neerzetten en de agent zichzelf laten inrichten
                    cat >"$ga_dir/setup.job" <<EOJ
#!/bin/bash
set -u
f='$ga_dir/rzsense'
[ "\$(sha256sum "\$f" | cut -d' ' -f1)" = '$ga_sha' ] || { echo "SHA-256 klopt niet meer"; exit 1; }
install -m 0755 -o root -g root "\$f" /usr/local/bin/rzsense.new && mv -f /usr/local/bin/rzsense.new /usr/local/bin/rzsense || exit 1
exec /usr/local/bin/rzsense setup
EOJ
                    chmod 700 "$ga_dir/setup.job"
                    if [ -n "${INVOCATION_ID-}" ] && command -v systemd-run >/dev/null 2>&1; then
                        timeout 180 systemd-run --quiet --collect --wait --pipe --unit="rzmon-goauto-$(date +%s)" /bin/bash "$ga_dir/setup.job" </dev/null >"$ga_dir/setup.out" 2>&1; ga_rc=$?
                    else
                        timeout 180 /bin/bash "$ga_dir/setup.job" </dev/null >"$ga_dir/setup.out" 2>&1; ga_rc=$?
                    fi
                    ga_out=$(tr -d '\r' <"$ga_dir/setup.out" | grep -v '^\s*$' | tail -1 | head -c 200)
                    if [ "$ga_rc" = 0 ]; then
                        ga_report ok "$ga_ver geïnstalleerd: ${ga_out#✔ }"
                    else
                        ga_report fail "inrichten mislukt: ${ga_out:-code $ga_rc}"
                    fi
                fi
            fi
            rm -f "$ga_dir/rzsense.sig"
        fi
    fi
fi
