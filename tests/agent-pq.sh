#!/usr/bin/env bash
# Agenttest post-quantum handtekening (agent 1.126.0): pq_check controleert een ML-DSA-65-handtekening met de publieke
# sleutel in de agent. Klopt = 0, niet kloppend of aangepast = 1, zonder sleutel of met een OpenSSL zonder ML-DSA = 2
# (dan telt alleen ed25519). Met OpenSSL 3.5+ (Debian 13, Alpine 3.22) wordt echt ondertekend; anders alleen het
# overslaan getest. Gebruik: bash tests/agent-pq.sh
set -u
cd "$(dirname "$0")/.." || exit 1
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
fn() { awk -v n="$1" '$0 ~ "^" n "\\(\\) \\{" {f=1} f{print} f&&/^\}/{exit}' agent/rzmon-agent.sh; }
fn pq_check >"$work/pq.sh"
if ! grep -q 'ML-DSA-65' "$work/pq.sh"; then
    echo "✘ post-quantum: pq_check niet gevonden in de agent"; exit 1
fi
if ! grep -q '^AGENT_SIGN_PUB_PQ=' agent/rzmon-agent.sh; then
    echo "✘ post-quantum: AGENT_SIGN_PUB_PQ ontbreekt in de agent"; exit 1
fi
check() {  # check <publieke sleutel> <bestand> <handtekening>: de uitkomst van pq_check
    (
        # shellcheck disable=SC2034  # gebruikt door pq_check
        AGENT_SIGN_PUB_PQ=$1
        # shellcheck disable=SC1091
        source "$work/pq.sh"
        pq_check "$2" "$3"; echo $?
    )
}
bad=""
printf 'echo rzsense-agent\n' >"$work/agent.new"
echo "bm9n" >"$work/leeg.sig"
[ "$(check "" "$work/agent.new" "$work/leeg.sig")" = 2 ] || bad+="zonder publieke sleutel hoort het niet te controleren (2) | "
if openssl list -signature-algorithms 2>/dev/null | grep -qi 'ML-DSA-65'; then
    openssl genpkey -algorithm ML-DSA-65 -out "$work/key.pem" 2>/dev/null || bad+="ML-DSA-65-sleutel maken mislukt | "
    pub=$(openssl pkey -in "$work/key.pem" -pubout 2>/dev/null | grep -v -- '-----' | tr -d '\n')
    openssl pkeyutl -sign -inkey "$work/key.pem" -rawin -in "$work/agent.new" -out "$work/sig.bin" 2>/dev/null
    base64 -w0 "$work/sig.bin" >"$work/agent.sig.pq" 2>/dev/null || base64 "$work/sig.bin" | tr -d '\n' >"$work/agent.sig.pq"
    [ "$(check "$pub" "$work/agent.new" "$work/agent.sig.pq")" = 0 ] || bad+="een goede handtekening hoort te kloppen (0) | "
    printf 'echo iets anders\n' >"$work/ander.new"
    [ "$(check "$pub" "$work/ander.new" "$work/agent.sig.pq")" = 1 ] || bad+="een aangepast bestand hoort geweigerd te worden (1) | "
    [ "$(check "$pub" "$work/agent.new" "$work/leeg.sig")" = 1 ] || bad+="een verkeerde handtekening hoort geweigerd te worden (1) | "
    openssl genpkey -algorithm ML-DSA-65 -out "$work/ander.pem" 2>/dev/null
    pub2=$(openssl pkey -in "$work/ander.pem" -pubout 2>/dev/null | grep -v -- '-----' | tr -d '\n')
    [ "$(check "$pub2" "$work/agent.new" "$work/agent.sig.pq")" = 1 ] || bad+="een handtekening met een andere sleutel hoort geweigerd te worden (1) | "
    what="ML-DSA-65 echt gecontroleerd ($(openssl version | cut -d' ' -f1-2))"
else
    [ "$(check "MCowBQYDK2VwAyEA" "$work/agent.new" "$work/leeg.sig")" = 2 ] || bad+="OpenSSL zonder ML-DSA hoort niet te controleren (2) | "
    what="OpenSSL zonder ML-DSA: alleen ed25519 ($(openssl version 2>/dev/null | cut -d' ' -f1-2))"
fi
if [ -n "$bad" ]; then echo "✘ post-quantum: ${bad% | }"; exit 1; fi
echo "✔ post-quantum: $what"
