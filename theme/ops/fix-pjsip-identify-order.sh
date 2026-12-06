#!/usr/bin/env bash
# Prefer IP identify for provider trunks (Plusofon etc.), then username.
# Default Miko order username,ip causes InvalidAccountID on inbound INVITE
# when From/Auth user is the trunk login.
set -euo pipefail
CONTAINER="${MIKO_CONTAINER:-mikopbx}"
ORDER='endpoint_identifier_order=ip,username,anonymous'
OLD='endpoint_identifier_order=username,ip,anonymous'

if ! docker ps --format '{{.Names}}' | grep -qx "$CONTAINER"; then
  echo "Container $CONTAINER is not running" >&2
  exit 1
fi

for f in \
  /usr/www/src/Core/Asterisk/Configs/SIPConf.php \
  /offload/rootfs/usr/www/src/Core/Asterisk/Configs/SIPConf.php \
  /etc/asterisk/pjsip.conf
do
  docker exec "$CONTAINER" sh -c "test -f '$f' && sed -i 's/${OLD}/${ORDER}/g' '$f' || true"
done

docker exec "$CONTAINER" asterisk -rx "module reload res_pjsip.so" >/dev/null 2>&1 || true
docker exec "$CONTAINER" grep -n endpoint_identifier_order /etc/asterisk/pjsip.conf || true
echo "OK: PJSIP identify order -> ip,username,anonymous"
