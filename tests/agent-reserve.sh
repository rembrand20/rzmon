#!/usr/bin/env bash
# Agenttest reserve-RzSense (agent 1.124.0): de agent gaat pas na een aantal mislukte rapporten achter elkaar naar de
# reserve (RzSense geeft het aantal, RESERVE_AFTER wint), en meldt wat hij van de reserve weet. Een zelf ingesteld
# MONITOR_URL_RESERVE wint van het adres van RzSense. Gebruik: bash tests/agent-reserve.sh
set -u
cd "$(dirname "$0")/.." || exit 1
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
mkdir -p "$work/t" "$work/k"
fn() { awk -v n="$1" '$0 ~ "^" n "\\(\\) \\{" {f=1} f{print} f&&/^\}/{exit}' agent/rzmon-agent.sh; }
bad=""
# Het stuk uit 90-versturen dat het aantal en het rapportveld bepaalt, en het stuk uit 25-versleuteling met het adres
sed -n '/^# Agent 1.124.0: de reserve-RzSense pas na een aantal mislukte rapporten/,/^\(pki_json=""\|payload=\)/p' agent/rzmon-agent.sh | sed '$d' >"$work/turn.sh"
# shellcheck disable=SC2016
sed -n '/^rsv_conf=\${MONITOR_URL_RESERVE-}/,/^elif \[ -r "\$k_dir\/reserve" \]/p' agent/rzmon-agent.sh >"$work/url.sh"
grep -q 'rsv_turn()' "$work/turn.sh" && grep -q 'rsv_conf=' "$work/url.sh" || { echo "✘ reserve: de stukken uit de agent niet gevonden"; exit 1; }
run() {  # run <RESERVE_AFTER of leeg> <MONITOR_URL_RESERVE of leeg>: één ronde; zet ok=0 (naar de reserve) of 1
    (
        t_dir="$work/t"; k_dir="$work/k"
        # shellcheck disable=SC1090
        source <(fn json_escape)
        # shellcheck disable=SC2034  # gebruikt in de stukken uit de agent
        [ -n "$1" ] && RESERVE_AFTER=$1
        # shellcheck disable=SC2034
        [ -n "$2" ] && MONITOR_URL_RESERVE=$2
        # shellcheck disable=SC1090
        source "$work/url.sh"
        # shellcheck disable=SC1090
        source "$work/turn.sh"
        # shellcheck disable=SC2154  # rsv_json komt uit turn.sh
        if rsv_turn 2>/dev/null; then echo "reserve $rsv_json"; else echo "wacht $rsv_json"; fi
    ) 2>>"$work/err"
}
printf 'https://reserve.voorbeeld.nl -\n' >"$work/k/reserve"
# Standaard 3: twee keer wachten, de derde keer naar de reserve
r1=$(run "" ""); r2=$(run "" ""); r3=$(run "" "")
[[ "$r1" == wacht* && "$r2" == wacht* && "$r3" == reserve* ]] || bad+="standaard 3 klopt niet: $r1 / $r2 / $r3 | "
[ "$(cat "$work/t/reserve.fails")" = 3 ] || bad+="de teller staat niet op 3 | "
# RzSense zegt 1: dan meteen; RESERVE_AFTER=5 in de instellingen wint
rm -f "$work/t/reserve.fails"; echo 1 >"$work/t/reserve.after"
[[ "$(run "" "")" == reserve* ]] || bad+="RzSense zegt 1: hoort meteen te gaan | "
rm -f "$work/t/reserve.fails"
[[ "$(run 5 "")" == wacht* ]] || bad+="RESERVE_AFTER=5 hoort te winnen van RzSense | "
# Wat er in het rapport komt (het rapport van deze ronde ziet de teller van vóór deze ronde)
echo reserve >"$work/t/reserve.last"
rj=$(run 5 "" | sed 's/^[a-z]* //')
python3 -I -c 'import json,sys; d=json.loads(sys.argv[1]); assert d["url"]=="https://reserve.voorbeeld.nl" and d["after"]==5 and d["last"]=="reserve" and d["own"]==0, d' "$rj" \
    || bad+="rapportveld klopt niet: $rj | "
# Zelf ingesteld adres wint van het adres van RzSense
rj=$(run "" "https://eigen.voorbeeld.nl" | sed 's/^[a-z]* //')
python3 -I -c 'import json,sys; d=json.loads(sys.argv[1]); assert d["url"]=="https://eigen.voorbeeld.nl" and d["own"]==1, d' "$rj" || bad+="eigen adres wint niet: $rj | "
# Gelukt via de hoofdserver: de teller weg (het stuk na het versturen)
sed -n '/^# Agent 1.124.0: gelukt via de hoofdserver of het reserve-adres/,/^fi$/p' agent/rzmon-agent.sh >"$work/done.sh"
( t_dir="$work/t"; rc=0; fb_used=0
  # shellcheck disable=SC1090,SC1091
  source "$work/done.sh" )
[ ! -e "$work/t/reserve.fails" ] && [ "$(cat "$work/t/reserve.last")" = primary ] || bad+="na een gelukt rapport via de hoofdserver hoort de teller weg te zijn | "
[ ! -s "$work/err" ] || bad+="foutmeldingen van de agent: $(head -c 300 "$work/err") | "
if [ -n "$bad" ]; then echo "✘ reserve: ${bad% | }"; exit 1; fi
echo "✔ reserve: pas na 3 mislukte rapporten naar de reserve (RzSense geeft het aantal, RESERVE_AFTER wint), het rapportveld, een eigen adres wint, en opnieuw tellen na een gelukt rapport"
