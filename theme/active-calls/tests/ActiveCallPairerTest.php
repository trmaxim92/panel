<?php
/*
 * ActiveCallPairer + QueueSnapshot tests.
 * Run: php theme/active-calls/tests/ActiveCallPairerTest.php
 */

declare(strict_types=1);

$files = [
    'ActiveCallPairer' => [
        __DIR__ . '/../../../overlay/usr/www/src/AdminCabinet/Library/ActiveCallPairer.php',
        '/offload/rootfs/usr/www/src/AdminCabinet/Library/ActiveCallPairer.php',
    ],
    'QueueSnapshot' => [
        __DIR__ . '/../../../overlay/usr/www/src/AdminCabinet/Library/QueueSnapshot.php',
        '/offload/rootfs/usr/www/src/AdminCabinet/Library/QueueSnapshot.php',
    ],
];
foreach ($files as $expected => $candidates) {
    foreach ($candidates as $file) {
        if (is_file($file)) {
            require_once $file;
            break;
        }
    }
    $fqcn = "MikoPBX\\AdminCabinet\\Library\\$expected";
    if (!class_exists($fqcn)) {
        fwrite(STDERR, "$expected not found\n");
        exit(1);
    }
}

use MikoPBX\AdminCabinet\Library\ActiveCallPairer;
use MikoPBX\AdminCabinet\Library\QueueSnapshot;

$passed = 0;
$failed = 0;

function check(string $name, bool $ok, $expected = null, $actual = null): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "  ok   $name\n";
        return;
    }
    $failed++;
    echo "  FAIL $name";
    if ($expected !== null || $actual !== null) {
        echo ' (expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . ')';
    }
    echo "\n";
}

$internal = ['204' => 'Максим', '205' => 'Анастасия'];

// ---------- call pairing ----------

$inbound = [
    [
        'Channel' => 'PJSIP/204-00000001',
        'BridgedChannel' => 'PJSIP/79001234567-00000002',
        'CallerIDNum' => '79001234567',
        'ConnectedLineNum' => '204',
        'Duration' => '42',
    ],
    [
        'Channel' => 'PJSIP/79001234567-00000002',
        'BridgedChannel' => 'PJSIP/204-00000001',
        'CallerIDNum' => '79001234567',
        'ConnectedLineNum' => '204',
        'Duration' => '42',
    ],
];
$calls = ActiveCallPairer::pair($inbound, $internal);
check('inbound: one pair', count($calls) === 1, 1, count($calls));
check('inbound: agent channel', ($calls[0]['channel'] ?? '') === 'PJSIP/204-00000001');
check('inbound: agent ext', ($calls[0]['agentExt'] ?? '') === '204');
check('inbound: agent name', ($calls[0]['agentName'] ?? '') === 'Максим');
check('inbound: peer number', ($calls[0]['peer'] ?? '') === '79001234567');
check('inbound: direction', ($calls[0]['direction'] ?? '') === 'in');
check('inbound: duration', ($calls[0]['duration'] ?? 0) === 42);
check('inbound: caller', ($calls[0]['caller'] ?? '') === '79001234567');
check('inbound: callee', ($calls[0]['callee'] ?? '') === '204');
check('inbound: callee name', ($calls[0]['calleeName'] ?? '') === 'Максим');

$outbound = [
    [
        'Channel' => 'PJSIP/204-00000011',
        'BridgedChannel' => 'PJSIP/79005550000-00000012',
        'CallerIDNum' => '204',
        'ConnectedLineNum' => '79005550000',
        'Duration' => '7',
    ],
    [
        'Channel' => 'PJSIP/79005550000-00000012',
        'BridgedChannel' => 'PJSIP/204-00000011',
        'CallerIDNum' => '79005550000',
        'ConnectedLineNum' => '204',
        'Duration' => '7',
    ],
];
$calls = ActiveCallPairer::pair($outbound, $internal);
check('outbound: direction', ($calls[0]['direction'] ?? '') === 'out');
check('outbound: peer number', ($calls[0]['peer'] ?? '') === '79005550000');

$internalCall = [
    [
        'Channel' => 'PJSIP/204-00000021',
        'BridgedChannel' => 'PJSIP/205-00000022',
        'CallerIDNum' => '204',
        'ConnectedLineNum' => '205',
        'Duration' => '5',
    ],
    [
        'Channel' => 'PJSIP/205-00000022',
        'BridgedChannel' => 'PJSIP/204-00000021',
        'CallerIDNum' => '204',
        'ConnectedLineNum' => '205',
        'Duration' => '5',
    ],
];
$calls = ActiveCallPairer::pair($internalCall, $internal);
check('internal: one call', count($calls) === 1, 1, count($calls));
check('internal: agent is callee', ($calls[0]['agentExt'] ?? '') === '205');
check('internal: peer is caller', ($calls[0]['peer'] ?? '') === '204');

$dialing = [
    [
        'Channel' => 'PJSIP/207-00000592',
        'BridgedChannel' => '',
        'Application' => 'Dial',
        'CallerIDNum' => '207',
        'ConnectedLineNum' => '79101844465',
        'Duration' => '23',
    ],
];
$withAgent = $internal + ['207' => 'Тимонина'];
$calls = ActiveCallPairer::pair($dialing, $withAgent);
check('dialing: one call', count($calls) === 1, 1, count($calls));
check('dialing: state', ($calls[0]['state'] ?? '') === 'dialing');
check('dialing: agent 207', ($calls[0]['agentExt'] ?? '') === '207');
check('dialing: peer', ($calls[0]['peer'] ?? '') === '79101844465');
check('dialing: direction out', ($calls[0]['direction'] ?? '') === 'out');

$sameExt = [
    [
        'Channel' => 'Local/207@internal/n-00000101',
        'BridgedChannel' => 'PJSIP/207-00000102',
        'CallerIDNum' => '207',
        'ConnectedLineNum' => '207',
        'Duration' => '9',
    ],
    [
        'Channel' => 'PJSIP/207-00000102',
        'BridgedChannel' => 'Local/207@internal/n-00000101',
        'CallerIDNum' => '207',
        'ConnectedLineNum' => '207',
        'Duration' => '9',
    ],
];
check('same ext pair: skipped', count(ActiveCallPairer::pair($sameExt, $withAgent)) === 0);

$dualDial = [
    [
        'Channel' => 'Local/207@internal/n-00000111',
        'BridgedChannel' => '',
        'Application' => 'Dial',
        'CallerIDNum' => '207',
        'ConnectedLineNum' => '79101844465',
        'Duration' => '5',
    ],
    [
        'Channel' => 'PJSIP/207-00000112',
        'BridgedChannel' => '',
        'Application' => 'Dial',
        'CallerIDNum' => '207',
        'ConnectedLineNum' => '79101844465',
        'Duration' => '5',
    ],
];
$calls = ActiveCallPairer::pair($dualDial, $withAgent);
check('dialing dedupe: one call', count($calls) === 1, 1, count($calls));
check('dialing dedupe: phone leg wins', strpos((string)($calls[0]['channel'] ?? ''), 'PJSIP/') === 0);

$selfDial = [
    [
        'Channel' => 'Local/207@internal/n-00000121',
        'BridgedChannel' => '',
        'Application' => 'Dial',
        'CallerIDNum' => '207',
        'ConnectedLineNum' => '207',
        'Duration' => '2',
    ],
];
check('dialing self: skipped', count(ActiveCallPairer::pair($selfDial, $withAgent)) === 0);

$local = [
    [
        'Channel' => 'Local/205@internal/n-00000031',
        'BridgedChannel' => 'PJSIP/79007770000-00000032',
        'CallerIDNum' => '79007770000',
        'ConnectedLineNum' => '205',
        'Duration' => '12',
    ],
];
$calls = ActiveCallPairer::pair($local, $internal);
check('local: agent ext', ($calls[0]['agentExt'] ?? '') === '205');
check('local: agent name', ($calls[0]['agentName'] ?? '') === 'Анастасия');

check('unbridged: skipped', count(ActiveCallPairer::pair([
    ['Channel' => 'PJSIP/204-00000041', 'BridgedChannel' => '', 'Duration' => '1'],
], $internal)) === 0);

$two = [
    [
        'Channel' => 'PJSIP/204-00000051',
        'BridgedChannel' => 'PJSIP/79001110000-00000052',
        'CallerIDNum' => '79001110000',
        'ConnectedLineNum' => '204',
        'Duration' => '10',
    ],
    [
        'Channel' => 'PJSIP/205-00000053',
        'BridgedChannel' => 'PJSIP/79002220000-00000054',
        'CallerIDNum' => '79002220000',
        'ConnectedLineNum' => '205',
        'Duration' => '99',
    ],
];
$calls = ActiveCallPairer::pair($two, $internal);
check('sort: longest first', ($calls[0]['duration'] ?? 0) === 99);
check('sort: both calls', count($calls) === 2);

$unknown = [
    [
        'Channel' => 'PJSIP/204-00000061',
        'BridgedChannel' => 'PJSIP/79003330000-00000062',
        'CallerIDNum' => '12345',
        'ConnectedLineNum' => '54321',
        'Duration' => '3',
    ],
];
$calls = ActiveCallPairer::pair($unknown, $internal);
check('unknown: direction empty', ($calls[0]['direction'] ?? 'x') === '');

// ---------- queue snapshot ----------

$queueData = [
    'QueueParams' => [
        ['Event' => 'QueueParams', 'Queue' => 'QUEUE-1', 'Calls' => '1'],
    ],
    'QueueMember' => [
        ['Event' => 'QueueMember', 'Name' => '204', 'Status' => '1', 'Paused' => '0', 'InCall' => '0'],
        ['Event' => 'QueueMember', 'Name' => '205', 'Status' => '2', 'Paused' => '0', 'InCall' => '1'],
        ['Event' => 'QueueMember', 'Name' => '206', 'Status' => '6', 'Paused' => '0', 'InCall' => '0'],
        ['Event' => 'QueueMember', 'Name' => '207', 'Status' => '5', 'Paused' => '0', 'InCall' => '0'],
        ['Event' => 'QueueMember', 'Name' => '208', 'Status' => '1', 'Paused' => '1', 'InCall' => '0'],
    ],
    'QueueEntry' => [
        ['Event' => 'QueueEntry', 'CallerIDNum' => '79001112233', 'Wait' => '40', 'Position' => '2'],
        ['Event' => 'QueueEntry', 'CallerIDNum' => '79004445566', 'Wait' => '21', 'Position' => '1'],
    ],
];
$snapshot = QueueSnapshot::parse($queueData);
check('queue: members parsed', count($snapshot['members']) === 5);
check('queue: entries parsed', count($snapshot['entries']) === 2);

check('status: available', QueueSnapshot::agentStatus($snapshot['members'][0], null, false, null) === 'available');
check('status: in call by flag', QueueSnapshot::agentStatus($snapshot['members'][1], null, false, null) === 'in_call');
check('status: ringing', QueueSnapshot::agentStatus($snapshot['members'][2], null, false, null) === 'ringing');
check('status: offline', QueueSnapshot::agentStatus($snapshot['members'][3], null, false, null) === 'offline');
check('status: paused is offline', QueueSnapshot::agentStatus($snapshot['members'][4], null, false, null) === 'offline');
check('status: listening wins', QueueSnapshot::agentStatus($snapshot['members'][0], null, true, null) === 'listening');
check('status: in call by bridge', QueueSnapshot::agentStatus($snapshot['members'][0], ['state' => 'talking'], false, null) === 'in_call');

check('hint: idle available', QueueSnapshot::agentStatus($snapshot['members'][0], null, false, '0') === 'available');
check('hint: busy in call', QueueSnapshot::agentStatus($snapshot['members'][0], null, false, '2') === 'in_call');
check('hint: unavailable offline', QueueSnapshot::agentStatus($snapshot['members'][0], null, false, '4') === 'offline');
check('hint: ringing', QueueSnapshot::agentStatus($snapshot['members'][0], null, false, '8') === 'ringing');
check('dialing call => ringing', QueueSnapshot::agentStatus($snapshot['members'][0], ['state' => 'dialing'], false, '2') === 'ringing');
check('talking call => in call', QueueSnapshot::agentStatus($snapshot['members'][0], ['state' => 'talking'], false, '0') === 'in_call');

check('member ext from Name', QueueSnapshot::memberExtension(['Name' => '204', 'Location' => 'Local/204@internal/n']) === '204');
check('member ext from Location', QueueSnapshot::memberExtension(['Name' => '', 'Location' => 'Local/205@internal/n']) === '205');

$single = QueueSnapshot::parse([
    'QueueMember' => ['Event' => 'QueueMember', 'Name' => '204', 'Status' => '1'],
    'QueueEntry' => ['Event' => 'QueueEntry', 'CallerIDNum' => '7900', 'Wait' => '5', 'Position' => '1'],
]);
check('single: one member', count($single['members']) === 1);
check('single: one entry', count($single['entries']) === 1);

$empty = QueueSnapshot::parse([]);
check('empty: no members', $empty['members'] === []);
check('empty: no entries', $empty['entries'] === []);

echo "\nPassed: $passed  Failed: $failed\n";
exit($failed === 0 ? 0 : 1);
