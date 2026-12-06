#!/usr/bin/env bash
# Re-apply SkyScale media/NAT fixes that MikoPBX wipes on container recreate.
# - Strict RTP off
# - external_media/signaling = PUBLIC_IP on UDP/TCP transports
# - media_use_received_transport=yes, rtp_keepalive, alaw/ulaw only
# - ice_support=no on endpoints (private ICE candidates break RTP)
# - direct_media=no on endpoint templates (media stays anchored on the PBX)
# - jitter_buffer on endpoints (only Asterisk >= 15) — smooths choppy provider audio
# Safety: backs up pjsip.conf/rtp.conf; rolls pjsip.conf back if reload fails.
# Safe to run live (reload only, never kill Asterisk).
set -euo pipefail
CONTAINER="${MIKO_CONTAINER:-mikopbx}"
PUBLIC_IP="${SKYscale_PUBLIC_IP:-${PUBLIC_IP:-45.8.146.21}}"

if ! docker ps --format '{{.Names}}' | grep -qx "$CONTAINER"; then
  echo "Container $CONTAINER is not running" >&2
  exit 1
fi

# --- Safety: back up configs before any change (used for rollback below) ---
TS="$(date +%Y%m%d%H%M%S)"
docker exec "$CONTAINER" sh -c \
  "cp -f /etc/asterisk/pjsip.conf /etc/asterisk/pjsip.conf.bak-$TS && \
   cp -f /etc/asterisk/rtp.conf /etc/asterisk/rtp.conf.bak-$TS" || true

# --- jitter_buffer is supported only on Asterisk >= 15 (res_pjsip) ---
AST_MAJOR="$(docker exec "$CONTAINER" asterisk -rx 'core show version' 2>/dev/null \
  | sed -n 's/^Asterisk \([0-9][0-9]*\).*/\1/p' | head -1 || true)"
JB_SUPPORT=0
if [ -n "${AST_MAJOR:-}" ] && [ "$AST_MAJOR" -ge 15 ] 2>/dev/null; then
  JB_SUPPORT=1
fi
echo "Asterisk major: ${AST_MAJOR:-unknown} ; jitter_buffer: ${JB_SUPPORT}"

docker exec -i "$CONTAINER" python3 - "$PUBLIC_IP" "$JB_SUPPORT" <<'PY'
import re, sys
from pathlib import Path

public_ip = sys.argv[1]
# jitter_buffer is toggled by the caller based on the Asterisk version.
jb_support = len(sys.argv) > 2 and sys.argv[2] == "1"

# --- rtp.conf ---
rtp = Path("/etc/asterisk/rtp.conf")
rtp.write_text(
    "[general]\n"
    "rtpstart=10000\n"
    "rtpend=10800\n"
    "strictrtp=no\n"
    "icesupport=yes\n"
    "dtlsenable=yes\n"
    "dtlscertfile=/etc/asterisk/ssl/asterisk.crt\n"
    "dtlsprivatekey=/etc/asterisk/ssl/asterisk.key\n"
    "dtlssetup=actpass\n"
    "dtlsverify=no\n"
)

# --- pjsip.conf ---
p = Path("/etc/asterisk/pjsip.conf")
t = p.read_text()


def upsert(sec: str, key: str, value: str) -> str:
    """Idempotently set key=value inside a PJSIP section body."""
    if re.search(rf"^{key}\s*=", sec, flags=re.M):
        return re.sub(rf"^{key}\s*=.*$", f"{key}={value}", sec, flags=re.M)
    return sec + f"{key}={value}\n"


def fix_endpoint_template(section: str, text: str) -> str:
    marker = f"[{section}](!)"
    parts = text.split(marker)
    if len(parts) < 2:
        return text
    idx = parts[1].find("\n[")
    sec, after = parts[1][:idx], parts[1][idx:]
    sec = re.sub(
        r"disallow = all\n(?:allow = .+\n)+",
        "disallow = all\nallow = alaw\nallow = ulaw\n",
        sec,
        count=1,
    )
    if "media_use_received_transport" not in sec:
        sec = sec.replace(
            "type = endpoint\n",
            "type = endpoint\nmedia_use_received_transport=yes\n",
            1,
        )
    else:
        sec = re.sub(
            r"media_use_received_transport\s*=\s*\S+",
            "media_use_received_transport=yes",
            sec,
        )
    if re.search(r"rtp_keepalive\s*=", sec):
        sec = re.sub(r"rtp_keepalive\s*=\s*\d+", "rtp_keepalive=30", sec)
    else:
        sec += "rtp_keepalive=30\n"
    if re.search(r"rtp_timeout\s*=", sec):
        sec = re.sub(r"rtp_timeout\s*=\s*\d+", "rtp_timeout=120", sec)
    sec = re.sub(r"ice_support\s*=\s*\S+", "ice_support = no", sec)
    # Anchor media on the PBX — never send RTP directly between endpoints.
    sec = upsert(sec, "direct_media", "no")
    # Jitter buffer smooths jittery RTP from the provider leg (choppy client audio).
    # Guarded by version: not supported on Asterisk < 15.
    if jb_support:
        sec = upsert(sec, "jitter_buffer", "yes")
        sec = upsert(sec, "jitter_buffer_max", "200")
    return parts[0] + marker + sec + after


t = fix_endpoint_template("endpoint-base", t)
t = fix_endpoint_template("provider-endpoint-base", t)
t = re.sub(
    r"allow = opus,g722,alaw,ulaw,g729,gsm,h265,h264,vp9,vp8",
    "allow = alaw,ulaw",
    t,
)
t = re.sub(r"allow = alaw,ulaw,gsm", "allow = alaw,ulaw", t)

for sec in ("transport-udp", "transport-tcp"):
    start = t.find(f"[{sec}]")
    if start < 0:
        continue
    end = t.find("\n[", start + 1)
    block = t[start:end]
    if "external_media_address" not in block:
        block = block.replace(
            "bind=0.0.0.0:5060\n",
            "bind=0.0.0.0:5060\n"
            f"external_media_address={public_ip}\n"
            f"external_signaling_address={public_ip}\n",
            1,
        )
    else:
        block = re.sub(
            r"external_media_address\s*=\s*\S+",
            f"external_media_address={public_ip}",
            block,
        )
        block = re.sub(
            r"external_signaling_address\s*=\s*\S+",
            f"external_signaling_address={public_ip}",
            block,
        )
    t = t[:start] + block + t[end:]

# Prefer auto/UDP for extension 200 (MicroSIP)
t = t.replace("[200](endpoint-tcp)\ntransport = transport-tcp\n", "[200](endpoint-auto)\n")
t = t.replace("[200](endpoint-tcp)\n", "[200](endpoint-auto)\n")

p.write_text(t)
print(f"media/NAT patched public_ip={public_ip}")
PY

# Never "module reload res_pjsip.so" — it can leave CLI/modules half-dead.
# Transport external_* is not fully reloadable; soft reload + note restart if needed.
docker exec "$CONTAINER" asterisk -rx 'module reload res_rtp_asterisk.so' >/dev/null 2>&1 || true

# Validate reload; roll pjsip.conf back if the new options failed to parse.
RELOAD_OUT="$(docker exec "$CONTAINER" asterisk -rx 'pjsip reload' 2>&1 || true)"
sleep 2
EP_COUNT="$(docker exec "$CONTAINER" asterisk -rx 'pjsip show endpoints' 2>/dev/null | grep -c 'Endpoint:' || true)"
if echo "$RELOAD_OUT" | grep -qiE 'error|fail|unable'; then
  echo "WARN: pjsip reload reported errors — rolling back to pjsip.conf.bak-$TS" >&2
  docker exec "$CONTAINER" sh -c "cp -f /etc/asterisk/pjsip.conf.bak-$TS /etc/asterisk/pjsip.conf" || true
  docker exec "$CONTAINER" asterisk -rx 'pjsip reload' >/dev/null 2>&1 || true
  echo "ROLLBACK done; media config left as before" >&2
  exit 1
fi

echo "==== media verify ===="
docker exec "$CONTAINER" asterisk -rx 'rtp show settings' | head -12
docker exec "$CONTAINER" asterisk -rx 'pjsip show endpoint 200' \
  | grep -E 'allow |media_use|rtp_symmetric|rtp_keepalive|direct_media|jitter|rewrite|force_rport' || true
docker exec "$CONTAINER" asterisk -rx 'pjsip show endpoint SIP-TRUNK-SUPPORT6510' \
  | grep -E 'allow |media_use|rtp_keepalive|rtp_timeout|direct_media|jitter' || true
echo "Endpoints loaded: ${EP_COUNT:-0}"
echo "Backup: /etc/asterisk/pjsip.conf.bak-$TS (rollback: copy back + 'pjsip reload')"
echo "OK: media/NAT (if external_* missing in transports after recreate: restart asterisk once)"
