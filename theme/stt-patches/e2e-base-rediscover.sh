#!/bin/sh
set -e
DB=/storage/usbdisk1/mikopbx/custom_modules/ModuleCloudSpeechToText/db/module.db
MOD=/storage/usbdisk1/mikopbx/custom_modules/ModuleCloudSpeechToText
NOW=$(php -r 'echo (int)floor(microtime(true)*1000);')
# Call 1790859014 is before the previous activation frontier — open a 10-day window
ACT=$(php -r 'echo (int)floor(microtime(true)*1000) - 10*86400*1000;')

sqlite3 "$DB" "UPDATE m_CloudSTTSetting SET
  activation_at_ms=$ACT,
  activated=1, user_paused=0, internal_enabled=1, min_duration_sec=1,
  incoming_enabled=1, outgoing_enabled=1, updated_at_ms=$NOW
WHERE singleton_key='default';"

sqlite3 "$DB" "UPDATE m_CloudSTTDiscoveryState SET
  cursor_endtime_raw='',
  cursor_endtime_ms=0,
  cursor_cdr_id=0,
  late_cursor_endtime_raw='',
  late_cursor_endtime_ms=0,
  late_cursor_cdr_id=0,
  enable_frontier_pending=0,
  last_scan_error_code=NULL,
  next_provider_check_at_ms=0,
  provider_reachability='reachable',
  provider_auth_state='valid',
  balance_state='known',
  balance_amount_decimal='999999',
  balance_currency='LOCAL',
  balance_checked_at_ms=$NOW,
  admission_primary_state='open',
  maintenance_mode=0,
  db_integrity_state='ok'
WHERE singleton_key='default';"

sqlite3 "$DB" "DELETE FROM m_CloudSTTDiscoverySkip;"

pkill -f WorkerCloudSpeechToTextDiscovery 2>/dev/null || true
sleep 1
nohup php "$MOD/bin/WorkerCloudSpeechToTextDiscovery.php" start >/tmp/disc2.log 2>&1 &
sleep 2
# keep submit/processor alive
if ! tr '\0' ' ' < /proc/$(ls /proc | head)/cmdline 2>/dev/null | grep -q Submit; then
  :
fi
if ! ps | grep -v grep | grep -q WorkerCloudSpeechToTextSubmit; then
  nohup php "$MOD/bin/WorkerCloudSpeechToTextSubmit.php" start >/tmp/sub2.log 2>&1 &
fi
if ! ps | grep -v grep | grep -q WorkerCloudSpeechToTextProcessor; then
  nohup php "$MOD/bin/WorkerCloudSpeechToTextProcessor.php" start >/tmp/proc2.log 2>&1 &
fi
sleep 4

echo "== after restart =="
grep discovery /storage/usbdisk1/mikopbx/log/ModuleCloudSpeechToText/module.log | tail -8
sqlite3 -header -column "$DB" "SELECT cursor_endtime_raw, cursor_cdr_id, last_scan_completed_at_ms FROM m_CloudSTTDiscoveryState;"
sqlite3 -header -column "$DB" "SELECT id,state,reason_code,logical_call_id FROM m_CloudSTTJob ORDER BY id DESC LIMIT 12;"

i=0
while [ "$i" -lt 40 ]; do
  i=$((i+1))
  NOW2=$(php -r 'echo (int)floor(microtime(true)*1000);')
  sqlite3 "$DB" "UPDATE m_CloudSTTDiscoveryState SET balance_checked_at_ms=$NOW2 WHERE singleton_key='default';"
  sqlite3 "$DB" "UPDATE m_CloudSTTCallTranscript SET stable_after_ms=$NOW2-1000 WHERE logical_call_id='mikopbx-1790859014.0' AND current_revision_id IS NULL;" 2>/dev/null || true
  echo "-- t=$i --"
  sqlite3 -header -column "$DB" "SELECT id,state,reason_code,logical_call_id FROM m_CloudSTTJob WHERE logical_call_id='mikopbx-1790859014.0';"
  P=$(sqlite3 "$DB" "SELECT COUNT(*) FROM m_CloudSTTCallTranscript WHERE logical_call_id='mikopbx-1790859014.0' AND current_revision_id IS NOT NULL;")
  if [ "$P" -gt 0 ]; then
    sqlite3 -header -column "$DB" "SELECT revision, completeness_status, substr(search_text,1,400) FROM m_CloudSTTCallTranscriptRevision WHERE call_transcript_id=(SELECT id FROM m_CloudSTTCallTranscript WHERE logical_call_id='mikopbx-1790859014.0');"
    sqlite3 -header -column "$DB" "SELECT model, substr(plain_text,1,200) FROM m_CloudSTTResult ORDER BY id DESC LIMIT 3;"
    echo PIPELINE_BASE_OK
    exit 0
  fi
  sleep 3
done
echo TIMEOUT
grep discovery /storage/usbdisk1/mikopbx/log/ModuleCloudSpeechToText/module.log | tail -15
exit 1
