#!/bin/sh
set -e
DB=/storage/usbdisk1/mikopbx/custom_modules/ModuleCloudSpeechToText/db/module.db
MOD=/storage/usbdisk1/mikopbx/custom_modules/ModuleCloudSpeechToText
NOW=$(php -r 'echo (int)floor(microtime(true)*1000);')
ACT=$(php -r 'echo (int)floor(microtime(true)*1000) - 30*86400*1000;')

sqlite3 "$DB" "UPDATE m_CloudSTTSetting SET activation_at_ms=$ACT, rules_effective_at_ms=0, updated_at_ms=$NOW WHERE singleton_key='default';"
sqlite3 "$DB" "UPDATE m_CloudSTTDiscoveryState SET
  restore_recovery_cdr_floor_ms=0,
  restore_recovery_state='none',
  restore_recovery_anti_replay_floor_sequence=0,
  cursor_endtime_raw='',
  cursor_endtime_ms=0,
  cursor_cdr_id=0,
  late_cursor_endtime_raw='',
  late_cursor_endtime_ms=0,
  late_cursor_cdr_id=0,
  enable_frontier_pending=0,
  balance_checked_at_ms=$NOW,
  admission_primary_state='open'
WHERE singleton_key='default';"
sqlite3 "$DB" "DELETE FROM m_CloudSTTDiscoverySkip;"

pkill -f WorkerCloudSpeechToTextDiscovery 2>/dev/null || true
sleep 1
nohup php "$MOD/bin/WorkerCloudSpeechToTextDiscovery.php" start >/tmp/disc3.log 2>&1 &
sleep 5
echo "== discovery log =="
grep discovery /storage/usbdisk1/mikopbx/log/ModuleCloudSpeechToText/module.log | tail -6
echo "== jobs for target =="
sqlite3 -header -column "$DB" "SELECT id,state,reason_code,logical_call_id FROM m_CloudSTTJob WHERE logical_call_id='mikopbx-1790859014.0';"

i=0
while [ "$i" -lt 50 ]; do
  i=$((i+1))
  NOW2=$(php -r 'echo (int)floor(microtime(true)*1000);')
  sqlite3 "$DB" "UPDATE m_CloudSTTDiscoveryState SET balance_checked_at_ms=$NOW2 WHERE singleton_key='default';"
  sqlite3 "$DB" "UPDATE m_CloudSTTCallTranscript SET stable_after_ms=$NOW2-1000 WHERE logical_call_id='mikopbx-1790859014.0' AND current_revision_id IS NULL;" 2>/dev/null || true
  echo "-- t=$i --"
  sqlite3 -header -column "$DB" "SELECT id,state,reason_code FROM m_CloudSTTJob WHERE logical_call_id='mikopbx-1790859014.0';"
  sqlite3 -header -column "$DB" "SELECT model, substr(plain_text,1,180) FROM m_CloudSTTResult WHERE job_id IN (SELECT id FROM m_CloudSTTJob WHERE logical_call_id='mikopbx-1790859014.0') ORDER BY id DESC LIMIT 1;"
  P=$(sqlite3 "$DB" "SELECT COUNT(*) FROM m_CloudSTTCallTranscript WHERE logical_call_id='mikopbx-1790859014.0' AND current_revision_id IS NOT NULL;")
  if [ "$P" -gt 0 ]; then
    sqlite3 -header -column "$DB" "SELECT revision, completeness_status, substr(search_text,1,400) FROM m_CloudSTTCallTranscriptRevision WHERE call_transcript_id=(SELECT id FROM m_CloudSTTCallTranscript WHERE logical_call_id='mikopbx-1790859014.0');"
    echo PIPELINE_BASE_OK
    exit 0
  fi
  sleep 3
done
echo TIMEOUT
grep -E 'discovery|submit|poll|publication' /storage/usbdisk1/mikopbx/log/ModuleCloudSpeechToText/module.log | tail -25
exit 1
