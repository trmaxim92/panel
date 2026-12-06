#!/usr/bin/env python3
"""Patch Miko SIPConf.php so trunks that share SBC IPs (Plusofon) only get one identify.

Asterisk IP-identify fails with "No matching endpoint" when two identify objects
claim the same match= addresses. Keep the first trunk's identify; skip later ones.
"""
from __future__ import annotations

import sys
from pathlib import Path

MARKER = "skyscaleClaimedIdentifyIps"
NEEDLE = """        if (empty($providerHosts)) {
            // No literal IP/CIDR available (yet). identify section is omitted; incoming
            // calls from this provider will not be identified by IP until either:
            //   - admin adds an IP/CIDR to \"Additional hosts\" (m_SipHosts), or
            //   - WorkerSipDnsResolver successfully resolves the hostname and we
            //     regenerate via ReloadPJSIPIdentifyAction.
            return '';
        }

        $baseOptions = ["""

INSERT = """        if (empty($providerHosts)) {
            // No literal IP/CIDR available (yet). identify section is omitted; incoming
            // calls from this provider will not be identified by IP until either:
            //   - admin adds an IP/CIDR to \"Additional hosts\" (m_SipHosts), or
            //   - WorkerSipDnsResolver successfully resolves the hostname and we
            //     regenerate via ReloadPJSIPIdentifyAction.
            return '';
        }

        // SkyScale: shared SBC IPs across trunks — only first trunk keeps identify.
        if (!isset($this->skyscaleClaimedIdentifyIps)) {
            $this->skyscaleClaimedIdentifyIps = [];
        }
        $providerHosts = array_values(array_unique($providerHosts));
        $fresh = [];
        foreach ($providerHosts as $ip) {
            $key = strtolower(trim((string)$ip));
            if ($key === '' || isset($this->skyscaleClaimedIdentifyIps[$key])) {
                continue;
            }
            $fresh[] = $ip;
        }
        if ($fresh === []) {
            return '';
        }
        foreach ($fresh as $ip) {
            $this->skyscaleClaimedIdentifyIps[strtolower(trim((string)$ip))] = true;
        }
        $providerHosts = $fresh;

        $baseOptions = ["""


def patch(path: Path) -> str:
    text = path.read_text(encoding="utf-8")
    if MARKER in text:
        return f"{path}: already patched"
    if NEEDLE not in text:
        return f"{path}: NEEDLE MISSING"
    path.write_text(text.replace(NEEDLE, INSERT, 1), encoding="utf-8")
    return f"{path}: PATCHED OK"


def main() -> int:
    paths = [Path(p) for p in sys.argv[1:]] or [
        Path("/usr/www/src/Core/Asterisk/Configs/SIPConf.php"),
        Path("/offload/rootfs/usr/www/src/Core/Asterisk/Configs/SIPConf.php"),
    ]
    rc = 0
    for path in paths:
        if not path.exists():
            print(f"{path}: skip (missing)")
            continue
        msg = patch(path)
        print(msg)
        if "MISSING" in msg:
            rc = 2
    return rc


if __name__ == "__main__":
    raise SystemExit(main())
