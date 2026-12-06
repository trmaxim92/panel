#!/bin/sh
# Re-run the known-good recording through Local Whisper model=base
# and wait until a published transcript revision exists.
set -e
MOD=/storage/usbdisk1/mikopbx/custom_modules/ModuleCloudSpeechToText
PRIV=$MOD/db/private
DB=$MOD/db/module.db
CALL_ID=mikopbx-1790859014.0
REC=/storage/usbdisk1/mikopbx/astspool/monitor/2026/10/01/15/mikopbx-1790859014.0_6OOKnx.webm

cat > "$PRIV/skyscale-provider.json" <<'EOF'
{
  "provider_mode": "local_whisper",
  "sidecar_url": "http://127.0.0.1:8791",
  "whisper_model": "base",
  "whisper_language": "ru"
}
EOF
chown www:disk "$PRIV/skyscale-provider.json" 2>/dev/null || true
chmod 664 "$PRIV/skyscale-provider.json" 2>/dev/null || true

sh "$PRIV/whisper-sidecar/ensure-running.sh"
echo "== sidecar health =="
wget -q -O - http://127.0.0.1:8791/health; echo

echo "== previous text =="
sqlite3 -header -column "$DB" "SELECT completeness_status, substr(search_text,1,300) FROM m_CloudSTTCallTranscriptRevision WHERE call_transcript_id=1;"

echo "== sidecar base job =="
printf '{"path":"%s","language":"ru","model":"base"}' "$REC" > /tmp/e2e-base-job.json
RESP=$(wget -q -O - --header='Content-Type: application/json' --post-file=/tmp/e2e-base-job.json http://127.0.0.1:8791/jobs)
echo "submit=$RESP"
JOB=$(echo "$RESP" | sed -n 's/.*"id": *"\([^"]*\)".*/\1/p')
i=0
SIDECAR_TEXT=
while [ "$i" -lt 90 ]; do
  i=$((i+1))
  ST=$(wget -q -O - "http://127.0.0.1:8791/jobs/$JOB")
  STATUS=$(echo "$ST" | sed -n 's/.*"status": *"\([^"]*\)".*/\1/p')
  echo "sidecar t=$i status=$STATUS"
  if [ "$STATUS" = "completed" ]; then
    echo "$ST" | head -c 1200; echo
    SIDECAR_TEXT=$ST
    break
  fi
  if [ "$STATUS" = "failed" ]; then
    echo "SIDECAR_FAILED $ST"
    exit 1
  fi
  sleep 2
done
if [ -z "$SIDECAR_TEXT" ]; then
  echo "sidecar timed out"
  exit 1
fi

echo "== reset module job for $CALL_ID =="
sqlite3 "$DB" <<SQL
PRAGMA foreign_keys=OFF;
UPDATE m_CloudSTTJob SET active_attempt_id=NULL WHERE logical_call_id='$CALL_ID';
UPDATE m_CloudSTTCallTranscript SET current_revision_id=NULL WHERE logical_call_id='$CALL_ID';
DELETE FROM m_CloudSTTTranscriptEvent WHERE call_public_id IN (SELECT public_id FROM m_CloudSTTCallTranscript WHERE logical_call_id='$CALL_ID');
DELETE FROM m_CloudSTTPollExecution WHERE attempt_id IN (SELECT id FROM m_CloudSTTRemoteAttempt WHERE job_id IN (SELECT id FROM m_CloudSTTJob WHERE logical_call_id='$CALL_ID'));
DELETE FROM m_CloudSTTCallTranscriptPart WHERE job_id IN (SELECT id FROM m_CloudSTTJob WHERE logical_call_id='$CALL_ID');
DELETE FROM m_CloudSTTResult WHERE job_id IN (SELECT id FROM m_CloudSTTJob WHERE logical_call_id='$CALL_ID');
DELETE FROM m_CloudSTTCallTranscriptRevision WHERE call_transcript_id IN (SELECT id FROM m_CloudSTTCallTranscript WHERE logical_call_id='$CALL_ID');
DELETE FROM m_CloudSTTCallTranscript WHERE logical_call_id='$CALL_ID';
DELETE FROM m_CloudSTTRemoteAttempt WHERE job_id IN (SELECT id FROM m_CloudSTTJob WHERE logical_call_id='$CALL_ID');
DELETE FROM m_CloudSTTJob WHERE logical_call_id='$CALL_ID';
DELETE FROM m_CloudSTTDiscoverySkip;
PRAGMA foreign_keys=ON;
SQL

NOW=$(php -r 'echo (int)floor(microtime(true)*1000);')
sqlite3 "$DB" "UPDATE m_CloudSTTSetting SET
  activated=1, user_paused=0, internal_enabled=1, min_duration_sec=1,
  incoming_enabled=1, outgoing_enabled=1,
  activation_at_ms=COALESCE(NULLIF(activation_at_ms,0), $NOW-86400000),
  updated_at_ms=$NOW
WHERE singleton_key='default';"
sqlite3 "$DB" "UPDATE m_CloudSTTDiscoveryState SET
  cursor_endtime_ms=0, cursor_cdr_id=0, late_cursor_endtime_ms=0, late_cursor_cdr_id=0,
  last_scan_error_code=NULL, next_provider_check_at_ms=0,
  provider_reachability='reachable', provider_auth_state='valid', balance_state='known',
  balance_amount_decimal='999999', balance_currency='LOCAL', balance_checked_at_ms=$NOW,
  admission_primary_state='open', maintenance_mode=0, db_integrity_state='ok',
  anti_replay_anchor_state='ok', anti_replay_closure_pending_count=0
WHERE singleton_key='default';"

echo "== restart STT workers =="
pkill -f WorkerCloudSpeechToText 2>/dev/null || true
sleep 1
nohup php /usr/www/src/Core/Workers/Cron/WorkerSafeScriptsCore.php start >/tmp/safe-stt.log 2>&1 &
sleep 5
BIN=$MOD/bin
for w in WorkerCloudSpeechToTextDiscovery WorkerCloudSpeechToTextSubmit WorkerCloudSpeechToTextProcessor; do
  if ! ps | grep -v grep | grep -q "$w"; then
    echo "starting $w"
    nohup php "$BIN/$w.php" start >/tmp/$w.log 2>&1 &
  fi
done
sleep 3
ps | grep WorkerCloudSpeech | grep -v grep || true
echo "== worker logs =="
tail -n 5 /tmp/WorkerCloudSpeechToTextDiscovery.log 2>/dev/null || true
tail -n 5 /tmp/safe-stt.log 2>/dev/null || true

echo "== wait pipeline =="
i=0
while [ "$i" -lt 60 ]; do
  i=$((i+1))
  NOW2=$(php -r 'echo (int)floor(microtime(true)*1000);')
  sqlite3 "$DB" "UPDATE m_CloudSTTDiscoveryState SET balance_checked_at_ms=$NOW2 WHERE singleton_key='default';"
  sqlite3 "$DB" "UPDATE m_CloudSTTCallTranscript SET stable_after_ms=$NOW2-1000 WHERE logical_call_id='$CALL_ID' AND current_revision_id IS NULL;" 2>/dev/null || true
  echo "-- t=$i --"
  sqlite3 -header -column "$DB" "SELECT id,state,reason_code FROM m_CloudSTTJob WHERE logical_call_id='$CALL_ID';"
  sqlite3 -header -column "$DB" "SELECT completeness_status, current_revision_id, published_at_ms FROM m_CloudSTTCallTranscript WHERE logical_call_id='$CALL_ID';"
  P=$(sqlite3 "$DB" "SELECT COUNT(*) FROM m_CloudSTTCallTranscript WHERE logical_call_id='$CALL_ID' AND current_revision_id IS NOT NULL;")
  if [ "$P" -gt 0 ]; then
    echo "== published =="
    sqlite3 -header -column "$DB" "SELECT logical_call_id, public_id, completeness_status FROM m_CloudSTTCallTranscript WHERE logical_call_id='$CALL_ID';"
    sqlite3 -header -column "$DB" "SELECT revision, completeness_status, substr(search_text,1,400) AS text FROM m_CloudSTTCallTranscriptRevision WHERE call_transcript_id=(SELECT id FROM m_CloudSTTCallTranscript WHERE logical_call_id='$CALL_ID');"
    echo E2E_BASE_OK
    exit 0
  fi
  sleep 3
done

echo "pipeline timed out"
sqlite3 -header -column "$DB" "SELECT id,state,reason_code FROM m_CloudSTTJob ORDER BY id DESC LIMIT 8;"
tail -n 40 /storage/usbdisk1/mikopbx/log/ModuleCloudSpeechToText/module.log || true
exit 1
