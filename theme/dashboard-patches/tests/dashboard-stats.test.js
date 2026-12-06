'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');

const Stats = require('../dashboard-stats.js');

test('normalizeDisposition trims and uppercases', () => {
    assert.equal(Stats.normalizeDisposition(' answered '), 'ANSWERED');
    assert.equal(Stats.normalizeDisposition('No Answer'), 'NOANSWER');
    assert.equal(Stats.normalizeDisposition(null), '');
    assert.equal(Stats.normalizeDisposition(undefined), '');
});

test('isMissed treats only ANSWERED/ANSWER (and empty) as not missed', () => {
    assert.equal(Stats.isMissed({ disposition: 'ANSWERED' }), false);
    assert.equal(Stats.isMissed({ disposition: ' answer ' }), false);
    assert.equal(Stats.isMissed({ disposition: '' }), false);
    assert.equal(Stats.isMissed({}), false);
    assert.equal(Stats.isMissed(null), false);
    assert.equal(Stats.isMissed({ disposition: 'NOANSWER' }), true);
    assert.equal(Stats.isMissed({ disposition: 'CANCEL' }), true);
    assert.equal(Stats.isMissed({ disposition: 'BUSY' }), true);
});

test('isIncoming prefers server callDirection', () => {
    assert.equal(Stats.isIncoming({ callDirection: 'in', src_num: '205' }), true);
    assert.equal(Stats.isIncoming({ callDirection: 'out', src_num: '79990000000' }), false);
    assert.equal(Stats.isIncoming({ callDirection: 'IN' }), true);
});

test('isIncoming falls back to extension heuristic', () => {
    assert.equal(Stats.isIncoming({ src_num: '205' }), false);
    assert.equal(Stats.isIncoming({ src_num: '2001' }), false);
    assert.equal(Stats.isIncoming({ src_num: '79125520956' }), true);
    assert.equal(Stats.isIncoming({ src_num: '+79125520956' }), true);
    assert.equal(Stats.isIncoming({}), true);
});

test('classify normalizes fields and numbers', () => {
    const c = Stats.classify({
        disposition: 'ANSWERED',
        totalBillsec: '17',
        src_num: 205,
        did: '79016206510',
        src_name: 'Анастасия',
    });
    assert.equal(c.missed, false);
    assert.equal(c.incoming, false);
    assert.equal(c.billsec, 17);
    assert.equal(c.src, '205');
    assert.equal(c.dst, '79016206510');
    assert.equal(c.srcName, 'Анастасия');
    assert.equal(Stats.classify({ totalBillsec: 'oops' }).billsec, 0);
    assert.equal(Stats.classify({ totalBillsec: -5 }).billsec, -5);
});

test('summarize counts total/in/out/missed', () => {
    const s = Stats.summarize([
        { callDirection: 'in', disposition: 'ANSWERED' },
        { callDirection: 'in', disposition: 'NOANSWER' },
        { callDirection: 'out', disposition: 'ANSWERED' },
        { callDirection: 'out', disposition: 'CANCEL' },
    ]);
    assert.deepEqual(s, { total: 4, inn: 2, out: 2, miss: 2 });
    assert.deepEqual(Stats.summarize([]), { total: 0, inn: 0, out: 0, miss: 0 });
    assert.deepEqual(Stats.summarize(null), { total: 0, inn: 0, out: 0, miss: 0 });
});

test('departmentName falls back to Прочие', () => {
    assert.equal(Stats.departmentName({ department: 'Поддержка' }), 'Поддержка');
    assert.equal(Stats.departmentName({ department: '  Реактивация ' }), 'Реактивация');
    assert.equal(Stats.departmentName({ department: '' }), 'Прочие');
    assert.equal(Stats.departmentName({}), 'Прочие');
    assert.equal(Stats.departmentName(null), 'Прочие');
});

test('aggregateDepartments shows every known department even with zero calls', () => {
    const rows = Stats.aggregateDepartments([], [
        { value: 'ug-1', label: 'Поддержка' },
        { value: 'ug-2', label: 'Реактивация' },
    ]);
    assert.deepEqual(rows.map((r) => r.name), ['Поддержка', 'Реактивация']);
    rows.forEach((r) => {
        assert.equal(r.total, 0);
        assert.equal(r.pct, 0);
        assert.equal(r.ratio, 0);
        assert.equal(r.avgBillsec, 0);
    });
});

test('aggregateDepartments computes counters, percentages and averages', () => {
    const rows = Stats.aggregateDepartments([
        { department: 'Реактивация', callDirection: 'out', disposition: 'ANSWERED', totalBillsec: 30 },
        { department: 'Реактивация', callDirection: 'out', disposition: 'NOANSWER', totalBillsec: 0 },
        { department: 'Поддержка', callDirection: 'in', disposition: 'ANSWERED', totalBillsec: 10 },
        { department: 'Поддержка', callDirection: 'in', disposition: 'CANCEL', totalBillsec: 0 },
    ], [{ label: 'Поддержка' }, { label: 'Реактивация' }]);

    assert.deepEqual(rows.map((r) => r.name), ['Поддержка', 'Реактивация']);

    const support = rows[0];
    assert.equal(support.total, 2);
    assert.equal(support.inn, 2);
    assert.equal(support.out, 0);
    assert.equal(support.miss, 1);
    assert.equal(support.avgBillsec, 5);
    assert.equal(support.pct, 50);
    assert.equal(support.ratio, 100);

    const reactivation = rows[1];
    assert.equal(reactivation.total, 2);
    assert.equal(reactivation.inn, 0);
    assert.equal(reactivation.out, 2);
    assert.equal(reactivation.miss, 1);
    assert.equal(reactivation.avgBillsec, 15);
});

test('aggregateDepartments appends unknown departments and keeps Прочие last', () => {
    const rows = Stats.aggregateDepartments([
        { department: 'Новый отдел', callDirection: 'in' },
        { department: '', callDirection: 'out' },
        { department: 'Поддержка', callDirection: 'in' },
    ], [{ label: 'Поддержка' }, { label: 'Прочие' }]);

    assert.deepEqual(rows.map((r) => r.name), ['Поддержка', 'Новый отдел', 'Прочие']);
    assert.equal(rows[1].total, 1);
    assert.equal(rows[2].total, 1);
});

test('aggregateDepartments tolerates broken input', () => {
    assert.deepEqual(Stats.aggregateDepartments(null, null), []);
    const rows = Stats.aggregateDepartments([null, undefined, {}, 'junk'], undefined);
    assert.equal(rows.length, 1);
    assert.equal(rows[0].name, 'Прочие');
    assert.equal(rows[0].total, 4);
});

test('formatDuration renders mm:ss and dash for zero', () => {
    assert.equal(Stats.formatDuration(0), '—');
    assert.equal(Stats.formatDuration(-3), '—');
    assert.equal(Stats.formatDuration(null), '—');
    assert.equal(Stats.formatDuration(17), '0:17');
    assert.equal(Stats.formatDuration('75'), '1:15');
    assert.equal(Stats.formatDuration(60), '1:00');
    assert.equal(Stats.formatDuration(3599), '59:59');
});

test('pctChange handles zero baselines and directions', () => {
    assert.deepEqual(Stats.pctChange(0, 0), { text: '0%', cls: 'is-flat' });
    assert.deepEqual(Stats.pctChange(5, 0), { text: '↑ +100%', cls: 'is-up' });
    assert.deepEqual(Stats.pctChange(10, 5), { text: '↑ +100%', cls: 'is-up' });
    assert.deepEqual(Stats.pctChange(5, 10), { text: '↓ -50%', cls: 'is-down' });
    assert.deepEqual(Stats.pctChange(7, 7), { text: '0%', cls: 'is-flat' });
});

test('hasMorePages respects total, page size and hard cap', () => {
    assert.equal(Stats.hasMorePages(1000, 1000, 2500, 5000), true);
    assert.equal(Stats.hasMorePages(2500, 1000, 2500, 5000), false);
    assert.equal(Stats.hasMorePages(999, 1000, undefined, 5000), false);
    assert.equal(Stats.hasMorePages(1000, 1000, undefined, 5000), true);
    assert.equal(Stats.hasMorePages(5000, 1000, 99999, 5000), false);
});

test('escapeHtml neutralizes markup and quotes', () => {
    assert.equal(
        Stats.escapeHtml('<script>alert("x")&</script>'),
        '&lt;script&gt;alert(&quot;x&quot;)&amp;&lt;/script&gt;'
    );
    assert.equal(Stats.escapeHtml(null), '');
    assert.equal(Stats.escapeHtml(undefined), '');
    assert.equal(Stats.escapeHtml(0), '0');
    assert.equal(Stats.escapeHtml('ООО "Ромашка" & Co'), 'ООО &quot;Ромашка&quot; &amp; Co');
});

test('aggregateDepartments does not mutate input records', () => {
    const records = [
        { department: 'Поддержка', callDirection: 'in', disposition: 'ANSWERED', totalBillsec: 10 },
    ];
    const snapshot = JSON.stringify(records);
    Stats.aggregateDepartments(records, [{ label: 'Поддержка' }]);
    assert.equal(JSON.stringify(records), snapshot);
});
