#!/usr/bin/env bash
# Agenttest automatisch overstappen op de Go-agent (agent 1.128.0): zonder regel van RzSense gebeurt er niets; GO_AUTO=0 op
# shellcheck disable=SC2034  # de variabelen zijn voor de module die hieronder wordt ingelezen
# de server wint; hooguit eens per 6 uur een poging; een bestand met een verkeerde handtekening wordt nooit gebruikt, en een
# Go-agent die zichzelf nog niet kan inrichten ook niet. Het neerzetten zelf (in /usr/local/bin) test dit niet.
# Gebruik: bash tests/agent-goauto.sh
set -u
cd "$(dirname "$0")/.." || exit 1
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
lap() { :; }
json_escape() { printf '%s' "$1" | sed 's/\\/\\\\/g; s/"/\\"/g'; }
id() { echo 0; }
uname() { echo x86_64; }
command -v systemctl >/dev/null 2>&1 || systemctl() { :; }
mkdir -p "$work/sysd"
export GA_SYSD="$work/sysd"
SIG=1
sig_check() { return "$SIG"; }
CAPS="daemon worker"
curl() {  # curl … -o <bestand> <url>: een nep-Go-agent en een handtekening
    local out="" a
    while [ $# -gt 0 ]; do
        a=$1; shift
        if [ "$a" = -o ]; then out=$1; shift; fi
    done
    # shellcheck disable=SC2016  # $1 hoort in het nep-script
    case "$out" in
        *.sig) echo c2lnbmF0dXVy >"$out" ;;
        *) printf '#!/bin/sh\ncase "$1" in version) echo "rzsense 0.48.0" ;; caps) echo "%s" ;; esac\n' "$CAPS" >"$out" ;;
    esac
}
# shellcheck disable=SC2034  # gebruikt door de module
TEST=0 HA_MODE=0
t_dir="$work"; t_cache="$work/cache"; MONITOR_URL=https://rz.test; tls=()
goauto_json=""
run() {
    goauto_json=""
    rm -f "$work/goauto/try"
    # shellcheck source=/dev/null
    . agent/src/82-go-overstappen.sh
}
bad=""
: >"$t_cache"
run
[ -z "$goauto_json" ] || bad+="zonder regel toch iets gedaan | "
printf '0\tgoauto\t1\n' >"$t_cache"
GO_AUTO=0; run
[[ "$goauto_json" == *'"st":"skip"'*GO_AUTO=0* ]] || bad+="GO_AUTO=0 niet gevolgd: $goauto_json | "
GO_AUTO=1; run
[[ "$goauto_json" == *'"st":"fail"'*handtekening* ]] || bad+="verkeerde handtekening niet geweigerd: $goauto_json | "
[ ! -e "$work/goauto/setup.job" ] || bad+="met een verkeerde handtekening toch een installatietaak | "
goauto_json=""
# shellcheck source=/dev/null
. agent/src/82-go-overstappen.sh
[ -z "$goauto_json" ] || bad+="binnen 6 uur nog een poging | "
SIG=0; run
[[ "$goauto_json" == *'"st":"fail"'*inrichten* ]] || bad+="een Go-agent zonder setup toch gebruikt: $goauto_json | "
[ ! -e "$work/goauto/setup.job" ] || bad+="zonder setup toch een installatietaak | "
if [ -z "$bad" ]; then
    echo "✔ automatisch overstappen: alleen op verzoek, GO_AUTO=0 wint, eens per 6 uur, alleen met kloppende handtekening en een Go-agent die zichzelf inricht"
else
    echo "✘ automatisch overstappen: $bad"
    exit 1
fi
