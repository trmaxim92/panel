#!/usr/bin/env python3
"""Keep transcripts when retention days are unset, and wait for a recording that is still empty."""
from pathlib import Path

MOD = Path("/storage/usbdisk1/mikopbx/custom_modules/ModuleCloudSpeechToText")


def patch(path: Path, old: str, new: str, label: str) -> None:
    text = path.read_text(encoding="utf-8")
    if new in text:
        print(f"{label}: already")
        return
    if old not in text:
        raise SystemExit(f"{label}: anchor missing in {path}")
    path.write_text(text.replace(old, new, 1), encoding="utf-8")
    print(f"{label}: patched")


def main() -> None:
    maint = MOD / "Lib/Processing/MaintenanceService.php"
    patch(
        maint,
        """        $settings = $this->db->fetchOne(
            \"SELECT retention_mode,retention_days FROM m_CloudSTTSetting WHERE singleton_key='default'\"
        );
        if ($state === null || $settings === null || $settings['retention_mode'] !== 'limited'""",
        """        $settings = $this->db->fetchOne(
            \"SELECT retention_mode,retention_days FROM m_CloudSTTSetting WHERE singleton_key='default'\"
        );
        $retentionDays = (int)(is_array($settings) ? ($settings['retention_days'] ?? 0) : 0);
        if ($settings !== null && $settings['retention_mode'] === 'limited' && $retentionDays < 1) {
            return false;
        }
        if ($state === null || $settings === null || $settings['retention_mode'] !== 'limited'""",
        "retention",
    )
    text = maint.read_text(encoding="utf-8")
    old_cut = "$cutoff = $now - ((int)$settings['retention_days'] * 86_400_000);"
    new_cut = "$cutoff = $now - ($retentionDays * 86_400_000);"
    if old_cut in text:
        maint.write_text(text.replace(old_cut, new_cut, 1), encoding="utf-8")
        print("cutoff: patched")
    elif new_cut in text:
        print("cutoff: already")
    else:
        raise SystemExit("cutoff: anchor missing")

    guard = MOD / "Lib/Discovery/RecordingPathGuard.php"
    patch(
        guard,
        """            if ($size <= 0) {
                $this->closeAncestors($ancestors);
                return PathGuardOutcome::rejected(ReasonCode::RecordingEmpty->value, $canonicalRelPath);
            }""",
        """            if ($size <= 0) {
                $this->closeAncestors($ancestors);
                return PathGuardOutcome::missing($canonicalRelPath);
            }""",
        "empty-recording",
    )

    processor = MOD / "Lib/Processing/SubmissionProcessor.php"
    patch(
        processor,
        """        } catch (Throwable) {
            if (!$prepared instanceof PreparedAsyncAudio) {
                $this->releaseLocalClaim($claim, 'audio_preparation_failed');""",
        """        } catch (Throwable $prepError) {
            if (!$prepared instanceof PreparedAsyncAudio) {
                $this->releaseLocalClaim($claim, 'audio_preparation_failed', $prepError->getMessage());""",
        "prep-error",
    )
    patch(
        processor,
        """    private function releaseLocalClaim(ClaimedJob $claim, string $reason): void
    {
        $now = $this->clock->nowMs();""",
        """    private function releaseLocalClaim(ClaimedJob $claim, string $reason, ?string $detail = null): void
    {
        $now = $this->clock->nowMs();
        $detail = str_replace(["\\r", "\\n"], ' ', (string)$detail);
        if (strlen($detail) > 400) {
            $detail = substr($detail, 0, 400);
        }
        $context = $detail === ''
            ? '{}'
            : (json_encode(['error' => $detail], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');""",
        "prep-context",
    )
    patch(
        processor,
        """\"UPDATE m_CloudSTTJob SET state=:target,reason_code=:reason,local_preparation_failures=:failures,next_action_at_ms=:next,terminal_at_ms=:terminal,active_attempt_id=NULL,lease_owner=NULL,lease_token=NULL,lease_expires_at_ms=NULL,lease_acquired_at_ms=NULL,row_version=row_version+1,updated_at_ms=:now WHERE id=:id AND row_version=:version AND generation=:generation AND state='submitting' AND lease_owner=:owner AND lease_token=:token AND lease_expires_at_ms>:now AND reservation_state IN ('none','released') AND NOT EXISTS (SELECT 1 FROM m_CloudSTTRemoteAttempt a WHERE a.job_id=m_CloudSTTJob.id AND a.delivery_class NOT IN ('definitely_not_sent','confirmed_non_billable_rejection'))\",
            [
                'target' => $terminal ? 'failed_local' : 'submit_retry',
                'reason' => $reason,""",
        """\"UPDATE m_CloudSTTJob SET state=:target,reason_code=:reason,reason_context_json=:context,local_preparation_failures=:failures,next_action_at_ms=:next,terminal_at_ms=:terminal,active_attempt_id=NULL,lease_owner=NULL,lease_token=NULL,lease_expires_at_ms=NULL,lease_acquired_at_ms=NULL,row_version=row_version+1,updated_at_ms=:now WHERE id=:id AND row_version=:version AND generation=:generation AND state='submitting' AND lease_owner=:owner AND lease_token=:token AND lease_expires_at_ms>:now AND reservation_state IN ('none','released') AND NOT EXISTS (SELECT 1 FROM m_CloudSTTRemoteAttempt a WHERE a.job_id=m_CloudSTTJob.id AND a.delivery_class NOT IN ('definitely_not_sent','confirmed_non_billable_rejection'))\",
            [
                'target' => $terminal ? 'failed_local' : 'submit_retry',
                'reason' => $reason,
                'context' => $context,""",
        "prep-save",
    )


if __name__ == "__main__":
    main()
