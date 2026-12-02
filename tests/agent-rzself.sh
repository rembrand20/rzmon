#!/usr/bin/env bash
# Agenttest RzSense-container bijwerken (agent 1.125.0): de agent vindt de container "rzsense" (nagemaakte podman), zet
# update.agent in het datavolume, pakt een verzoek op met alleen het versienummer, en de taak haalt de image op, zet de
# tag, herstart via quadlet en meldt "ok". Een link in het volume wordt nooit gevolgd, een andere image nooit herkend.
# Gebruik: bash tests/agent-rzself.sh
set -u
cd "$(dirname "$0")/.." || exit 1
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
mkdir -p "$work/bin" "$work/vol" "$work/cache"
echo 1.0.0 >"$work/ver"
img_file="$work/img"
echo "ghcr.io/rembrand20/rzsense:latest" >"$img_file"
cat >"$work/bin/podman" <<EOF
#!/bin/sh
echo "\$*" >>"$work/calls"
case "\$1" in
inspect) echo "\$(cat "$img_file")|$work/vol|rzsense.service|" ;;
exec) cat "$work/ver" ;;
esac
exit 0
EOF
cat >"$work/bin/systemctl" <<EOF
#!/bin/sh
echo "systemctl \$*" >>"$work/calls"
echo 1.2.3 >"$work/ver"
EOF
chmod +x "$work/bin/podman" "$work/bin/systemctl"
awk '/^# -+ RzSense-container bijwerken/{f=1} f&&/^# -+ /&&!/RzSense-container bijwerken/{exit} f{print}' agent/rzmon-agent.sh >"$work/mod.sh"
{
    echo "PATH='$work/bin':\$PATH; HA_MODE=0; TEST=0; AGENT_VERSION=9.9.9; CACHE_DIRECTORY='$work/cache'"
    echo 'lap() { :; }; id() { echo 0; }'
    echo "bg_launch() { echo \"\$1\" >'$work/launched'; }"
    echo ". '$work/mod.sh'"
} >"$work/run.sh"
bad=""
bash "$work/run.sh" 2>>"$work/err"
grep -q '"how":"quadlet"' "$work/vol/update.agent" 2>/dev/null || bad+="update.agent: $(cat "$work/vol/update.agent" 2>/dev/null) | "
[ ! -e "$work/launched" ] || bad+="zonder verzoek toch gestart | "
# Een link als update.agent: het doel blijft ongemoeid
echo ongemoeid >"$work/geheim"
rm -f "$work/vol/update.agent"; ln -s "$work/geheim" "$work/vol/update.agent"
bash "$work/run.sh" 2>>"$work/err"
[ "$(cat "$work/geheim")" = ongemoeid ] || bad+="door een link heen geschreven | "
[ ! -L "$work/vol/update.agent" ] || bad+="link staat er nog | "
# Een verzoek als link: niet gelezen, niets gestart
ln -s "$work/geheim" "$work/vol/update.request"
bash "$work/run.sh" 2>>"$work/err"
[ ! -e "$work/launched" ] || bad+="link als verzoek gestart | "
rm -f "$work/vol/update.request"
# Een echt verzoek: alleen het versienummer gaat mee
# shellcheck disable=SC2016  # bewust letterlijk: dit mag nooit uitgevoerd worden
printf '{"backup":true,"version":"1.2.3","by":"x$(reboot)"}' >"$work/vol/update.request"
bash "$work/run.sh" 2>>"$work/err"
job=$(cat "$work/launched" 2>/dev/null)
[ -n "$job" ] && [ ! -e "$work/vol/update.request" ] || bad+="verzoek niet opgepakt | "
grep -q 'reboot' "$job" 2>/dev/null && bad+="tekst uit het verzoek in de taak | "
PATH="$work/bin:$PATH" bash "$job" >>"$work/err" 2>&1 || bad+="taak mislukt: $(cat "$work/vol/update.status" 2>/dev/null) | "
for want in "pull ghcr.io/rembrand20/rzsense:1.2.3" "tag ghcr.io/rembrand20/rzsense:1.2.3 ghcr.io/rembrand20/rzsense:latest" "systemctl restart rzsense.service"; do
    grep -qF "$want" "$work/calls" || bad+="ontbreekt: $want | "
done
grep -q '"state":"ok"' "$work/vol/update.status" && grep -q '"from":"1.0.0"' "$work/vol/update.status" || bad+="status: $(cat "$work/vol/update.status") | "
# Een andere image: niets
echo "docker.io/kwaad/image:latest" >"$img_file"
rm -f "$work/vol/update.agent" "$work/launched"
printf '{"version":"1.2.4"}' >"$work/vol/update.request"
bash "$work/run.sh" 2>>"$work/err"
[ ! -e "$work/vol/update.agent" ] && [ ! -e "$work/launched" ] || bad+="andere image herkend | "
if [ -n "$bad" ]; then
    echo "✘ RzSense-container bijwerken: $bad"; cat "$work/err"; exit 1
fi
echo "✔ RzSense-container bijwerken: container herkend, verzoek met alleen een versienummer, ophalen, tag, herstart en ok; links en andere images genegeerd"
