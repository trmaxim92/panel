/*
 * SkyScale dashboard — pure statistics helpers.
 *
 * No DOM, no jQuery, no moment: fully unit-testable in Node and browser.
 * Exposed as window.DashboardStats (browser) or module.exports (Node).
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) {
        module.exports = factory();
    } else {
        root.DashboardStats = factory();
    }
}(typeof self !== 'undefined' ? self : this, function () {
    'use strict';

    var ANSWERED_DISPOSITIONS = { ANSWERED: true, ANSWER: true };
    var OTHER_DEPARTMENT = 'Прочие';
    var EXTENSION_RE = /^\d{2,4}$/;

    function str(value) {
        return value === null || value === undefined ? '' : String(value);
    }

    function num(value) {
        var n = Number(value);
        return Number.isFinite(n) ? n : 0;
    }

    function normalizeDisposition(disposition) {
        return str(disposition).toUpperCase().replace(/\s+/g, '');
    }

    function isMissed(group) {
        var d = normalizeDisposition(group && group.disposition);
        return d !== '' && ANSWERED_DISPOSITIONS[d] !== true;
    }

    /**
     * Direction of a call.
     * Prefers the server-provided callDirection ('in'/'out'); falls back to
     * the legacy heuristic: a 2-4 digit src_num is an internal extension.
     */
    function isIncoming(group) {
        var dir = str(group && group.callDirection).toLowerCase();
        if (dir === 'in') return true;
        if (dir === 'out') return false;
        var src = str(group && group.src_num);
        return !EXTENSION_RE.test(src);
    }

    function classify(group) {
        var g = group || {};
        return {
            missed: isMissed(g),
            incoming: isIncoming(g),
            billsec: num(g.totalBillsec),
            src: str(g.src_num),
            dst: str(g.dst_num || g.did),
            srcName: str(g.src_name),
            dstName: str(g.dst_name),
            disposition: normalizeDisposition(g.disposition),
        };
    }

    function summarize(records) {
        var total = 0;
        var inn = 0;
        var out = 0;
        var miss = 0;
        (records || []).forEach(function (group) {
            var c = classify(group);
            total += 1;
            if (c.missed) miss += 1;
            if (c.incoming) inn += 1;
            else out += 1;
        });
        return { total: total, inn: inn, out: out, miss: miss };
    }

    function departmentName(group) {
        var name = str(group && group.department).trim();
        return name || OTHER_DEPARTMENT;
    }

    function emptyStat(name) {
        return { name: name, total: 0, inn: 0, out: 0, miss: 0, billsec: 0 };
    }

    /**
     * Aggregate calls by department.
     *
     * @param {Array} records     CDR groups from /pbxcore/api/v3/cdr
     * @param {Array} departments Reference list [{value,label}] — every known
     *                            department is shown even with zero calls.
     * @returns {Array<{name,total,inn,out,miss,avgBillsec,pct,ratio}>}
     */
    function aggregateDepartments(records, departments) {
        var stats = {};
        var seen = [];

        (records || []).forEach(function (group) {
            var name = departmentName(group);
            if (!stats[name]) {
                stats[name] = emptyStat(name);
                seen.push(name);
            }
            var s = stats[name];
            var c = classify(group);
            s.total += 1;
            if (c.incoming) s.inn += 1;
            else s.out += 1;
            if (c.missed) s.miss += 1;
            s.billsec += c.billsec;
        });

        var order = [];
        function push(name) {
            if (name && order.indexOf(name) === -1) order.push(name);
        }
        (departments || []).forEach(function (d) {
            push(str(d && d.label).trim());
        });
        seen.forEach(push);
        // «Прочие» всегда последними.
        var otherIdx = order.indexOf(OTHER_DEPARTMENT);
        if (otherIdx !== -1) {
            order.splice(otherIdx, 1);
            order.push(OTHER_DEPARTMENT);
        }

        var totals = order.map(function (name) {
            return stats[name] ? stats[name].total : 0;
        });
        var all = totals.reduce(function (a, b) { return a + b; }, 0);
        var max = Math.max.apply(null, [1].concat(totals));

        return order.map(function (name) {
            var s = stats[name] || emptyStat(name);
            return {
                name: name,
                total: s.total,
                inn: s.inn,
                out: s.out,
                miss: s.miss,
                avgBillsec: s.total ? Math.round(s.billsec / s.total) : 0,
                pct: all ? Math.round((s.total / all) * 100) : 0,
                ratio: Math.round((s.total / max) * 100),
            };
        });
    }

    /** HTML-escape for values inserted into innerHTML templates. */
    function escapeHtml(value) {
        return str(value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function formatDuration(seconds) {
        var s = num(seconds);
        if (s <= 0) return '—';
        var m = Math.floor(s / 60);
        var r = Math.floor(s % 60);
        return m + ':' + String(r).padStart(2, '0');
    }

    function pctChange(cur, prev) {
        var c = num(cur);
        var p = num(prev);
        if (p === 0) {
            return c === 0
                ? { text: '0%', cls: 'is-flat' }
                : { text: '↑ +100%', cls: 'is-up' };
        }
        var pct = Math.round(((c - p) / p) * 100);
        if (pct > 0) return { text: '↑ +' + pct + '%', cls: 'is-up' };
        if (pct < 0) return { text: '↓ ' + pct + '%', cls: 'is-down' };
        return { text: '0%', cls: 'is-flat' };
    }

    /**
     * Whether another CDR page must be requested.
     * The CDR API caps `limit` at 1000 server-side, so callers must paginate
     * instead of asking for an impossible limit.
     */
    function hasMorePages(received, pageSize, total, maxRecords) {
        if (received >= maxRecords) return false;
        if (Number.isFinite(total)) return received < total;
        return received >= pageSize;
    }

    return {
        OTHER_DEPARTMENT: OTHER_DEPARTMENT,
        normalizeDisposition: normalizeDisposition,
        isMissed: isMissed,
        isIncoming: isIncoming,
        classify: classify,
        summarize: summarize,
        departmentName: departmentName,
        aggregateDepartments: aggregateDepartments,
        escapeHtml: escapeHtml,
        formatDuration: formatDuration,
        pctChange: pctChange,
        hasMorePages: hasMorePages,
    };
}));
