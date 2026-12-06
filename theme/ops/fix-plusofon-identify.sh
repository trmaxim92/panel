#!/usr/bin/env bash
# Keep a single Plusofon IP-identify when Support+Sales share SBC IPs.
# Overlapping identify match= makes Asterisk drop inbound as "No matching endpoint".
# Prefer the SIPConf.php patch (skyscaleClaimedIdentifyIps). This script is a
# non-destructive runtime check only — never kill Asterisk.
set -euo pipefail
CONTAINER="${MIKO_CONTAINER:-mikopbx}"

if ! docker ps --format '{{.Names}}' | grep -qx "$CONTAINER"; then
  echo "Container $CONTAINER is not running" >&2
  exit 1
fi

docker exec "$CONTAINER" asterisk -rx "core show version" >/dev/null 2>&1 || exit 0

ids="$(docker exec "$CONTAINER" asterisk -rx "pjsip show identifies" 2>/dev/null || true)"
echo "$ids"
if echo "$ids" | grep -q "SIP-TRUNK-SALES1419"; then
  echo "WARN: Sales identify still loaded — SIPConf.php duplicate-IP patch missing or not applied" >&2
  exit 2
fi
echo "OK: single Plusofon identify"
