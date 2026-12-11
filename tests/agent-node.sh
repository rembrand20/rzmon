#!/usr/bin/env bash
# Agenttest actieve node (agent 1.126.0, RzSense 1.393.0): heeft de reserve-RzSense het werk overgenomen, dan blijft de
# agent daar afleveren zonder eerst de hoofdserver te proberen. Zegt de reserve dat hij weer stand-by is (503), dan gaat
# de agent terug naar de hoofdserver. Weigert die nog (de reserve is voor hem actief), dan blijven de metingen bewaard.
# curl is hier een nepfunctie: per adres een vast antwoord. Gebruik: bash tests/agent-node.sh
# shellcheck disable=SC2034,SC2317  # variabelen en nepfuncties gebruikt het stuk uit de agent (send.sh)
set -u
cd "$(dirname "$0")/.." || exit 1
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
mkdir -p "$work/t" "$work/k"
fn() { awk -v n="$1" '$0 ~ "^" n "\\(\\) \\{" {f=1} f{print} f&&/^\}/{exit}' agent/rzmon-agent.sh; }
bad=""
sed -n '/^# Agent 1.124.0: de reserve-RzSense pas na een aantal mislukte rapporten/,/^\(pki_json=""\|payload=\)/p' agent/rzmon-agent.sh | sed '$d' >"$work/turn.sh"
# shellcheck disable=SC2016  # letterlijke regels uit de agent
sed -n '/^s_t0=\$(now_ms); fb_used=0; rc=1/,/^# Geweigerd met de algemene sleutel/p' agent/rzmon-agent.sh | sed '$d' >"$work/send.sh"
if ! grep -q 'node.active' "$work/send.sh" || ! grep -q 'rsv_turn()' "$work/turn.sh"; then
    echo "✘ actieve node: de stukken uit de agent niet gevonden"; exit 1
fi
# run <hoofdserver> <reserve> [node.active]: antwoord per adres "ok", "503" of "weg"; geeft "rc=… via=… node=… calls=…"
run() {
    rm -f "$work/t/node.active" "$work/t/reserve.fails" "$work/calls"
    [ -n "${3-}" ] && echo "$3" >"$work/t/node.active"
    echo 1 >"$work/t/reserve.after"
    (
        # shellcheck disable=SC2034  # gebruikt in de stukken uit de agent
        t_dir="$work/t"; k_dir="$work/k"; MONITOR_URL=https://hoofd.voorbeeld.nl; MONITOR_URL_FALLBACK=""
        # shellcheck disable=SC2034
        MONITOR_URL_RESERVE=https://reserve.voorbeeld.nl; reserve_spec=-; kid=abc; seal_n=n1; REPORT_WAIT=5; INSECURE=0; curl_pins=1
        # shellcheck disable=SC2034
        send_file=$work/p; body_file=$work/b; payload_file=$work/p; auth=(-H "X-Agent-Key: abc"); curl_opts=(-fsS -m 5 -X POST); tls_ca=(); tls_fb=()
        now_ms() { echo 0; }
        seal() { seal_n=n2; }
        url_spec() { :; }
        # shellcheck disable=SC1090
        source <(fn spec_tls)
        curl() {
            local u=${!#} a
            case "$u" in https://hoofd*) a=$H ;; https://reserve*) a=$R ;; *) a=weg ;; esac
            echo "${u%%/api.php*}" >>"$work/calls"
            case "$a" in
                ok) printf '{"rzenc":1}\n200'; return 0 ;;
                503) printf '\n503'; return 22 ;;
                *) printf '\n000'; return 7 ;;
            esac
        }
        H=$1; R=$2
        # shellcheck disable=SC1090
        source "$work/turn.sh"
        # shellcheck disable=SC1090
        source "$work/send.sh"
        # shellcheck disable=SC2154  # node_url komt uit send.sh
        echo "rc=$rc via=$fb_used node=$(cat "$work/t/node.active" 2>/dev/null || echo hoofd) logs=${node_url:-hoofd} calls=$(tr '\n' ' ' <"$work/calls" | sed 's#https://##g; s/\.voorbeeld\.nl//g; s/ $//')"
    ) 2>>"$work/err"
}
# 1. De hoofdserver is weg, de reserve nog stand-by (503): niets afgeleverd, geen wissel
r=$(run weg 503)
[[ "$r" == "rc=22 "*"node=hoofd"* ]] || bad+="reserve stand-by hoort niets aan te nemen: $r | "
# 2. De hoofdserver is weg, de reserve neemt aan: de reserve is nu de actieve node (ook voor de logs)
r=$(run weg ok)
[[ "$r" == "rc=0 via=2 node=reserve logs=https://reserve.voorbeeld.nl calls=hoofd reserve" ]] || bad+="overnemen klopt niet: $r | "
# 3. De reserve is actief: meteen daarheen, de hoofdserver niet eerst proberen (ook niet als die er weer is)
r=$(run ok ok reserve)
[[ "$r" == "rc=0 via=2 node=reserve logs=https://reserve.voorbeeld.nl calls=reserve" ]] || bad+="bij de actieve reserve blijven klopt niet: $r | "
# 4. De reserve zegt stand-by (teruggegeven): terug naar de hoofdserver, die neemt aan
r=$(run ok 503 reserve)
[[ "$r" == "rc=0 via=0 node=hoofd logs=hoofd calls=reserve hoofd" ]] || bad+="teruggaan klopt niet: $r | "
# 5. De reserve is even weg, de hoofdserver weigert nog (de reserve is voor hem actief): bewaren, bij de reserve blijven,
#    en de reserve niet nog een keer proberen
r=$(run 503 weg reserve)
[[ "$r" == "rc=22 via=0 node=reserve logs=hoofd calls=reserve hoofd" ]] || bad+="geen van beide neemt aan klopt niet: $r | "
grep -q 'nu de actieve node' "$work/err" && grep -q 'weer de actieve node' "$work/err" || bad+="de wissels staan niet in het logboek | "
if [ -n "$bad" ]; then echo "✘ actieve node: ${bad% | }"; exit 1; fi
echo "✔ actieve node: de reserve pas als hij heeft overgenomen, daarna alles naar de reserve, terug na zijn seintje (503), en bewaren als geen van beide aanneemt"
