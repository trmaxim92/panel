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


if __name__ == "__main__":
    main()
