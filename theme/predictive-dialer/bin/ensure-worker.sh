#!/bin/sh
# Predictive Dialer: keep the worker alive across container restarts.
# Installed in root's crontab every 2 minutes by deploy-overlay.sh.
# Runs as www to keep campaign.db writable for the admin UI.
#
# Usage: ensure-worker.sh [--check]
#   --check  print the decision instead of starting anything (safe on live PBX)

set -eu

MOD_DIR=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
CONF="$MOD_DIR/conf.json"
PIDFILE="$MOD_DIR/data/worker.pid"
LOG="$MOD_DIR/data/worker.log"
MAX_LOG=5242880   # 5 MB
KEEP_LOG=1048576  # keep the tail in worker.log.1

CHECK=0
[ "${1:-}" = "--check" ] && CHECK=1
report() { [ "$CHECK" -eq 1 ] && echo "$1"; return 0; }

# The panel's Stop button turns autostart off until the next explicit Start.
if [ -f "$CONF" ] && grep -q '"worker_autostart"[[:space:]]*:[[:space:]]*false' "$CONF"; then
  report "disabled by panel"
  exit 0
fi

# Rotation: copytruncate. The worker appends with O_APPEND and keeps writing.
if [ -f "$LOG" ] && [ "$(wc -c < "$LOG")" -gt "$MAX_LOG" ]; then
  if [ "$CHECK" -eq 1 ]; then
    report "would rotate worker.log"
  else
    tail -c "$KEEP_LOG" "$LOG" > "$LOG.1" || true
    : > "$LOG"
  fi
fi

if [ -f "$PIDFILE" ]; then
  pid=$(cat "$PIDFILE" 2>/dev/null || true)
  if [ -n "$pid" ] && kill -0 "$pid" 2>/dev/null; then
    report "running pid=$pid"
    exit 0
  fi
  rm -f "$PIDFILE"
fi

# Nothing to dial: do not resurrect an idle worker, the panel starts it on demand.
has_running=$(/usr/bin/php -r '
  try {
    $p = new PDO("sqlite:" . $argv[1]);
    echo (int)$p->query("SELECT COUNT(*) FROM campaigns WHERE status = \"running\"")->fetchColumn();
  } catch (Throwable $e) {
    echo 0;
  }
' "$MOD_DIR/data/campaign.db" 2>/dev/null || echo 0)
[ "$has_running" -gt 0 ] || { report "no running campaigns"; exit 0; }

if [ "$CHECK" -eq 1 ]; then
  report "would start worker"
  exit 0
fi

mkdir -p "$MOD_DIR/data"
chown www:www "$MOD_DIR/data" 2>/dev/null || true

if command -v runuser >/dev/null 2>&1; then
  runuser -u www -- /usr/bin/php "$MOD_DIR/bin/cli.php" run >>"$LOG" 2>&1 &
else
  su -s /bin/sh www -c "exec /usr/bin/php '$MOD_DIR/bin/cli.php' run" >>"$LOG" 2>&1 &
fi
echo "$(date '+%F %T') ensure-worker: started" >> "$LOG"
