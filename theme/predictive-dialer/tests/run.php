<?php
declare(strict_types=1);

/**
 * Lightweight test runner (no PHPUnit).
 * Usage:
 *   docker exec mikopbx-dev php /storage/.../PredictiveDialerDev/tests/run.php
 *   or after install-dev: docker exec mikopbx-dev php .../tests/run.php
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/CampaignDbTest.php';
require_once __DIR__ . '/DialerTest.php';
require_once __DIR__ . '/DncTest.php';

Assert::reset();
echo "Predictive Dialer tests\n";
echo str_repeat('=', 40) . "\n";

(new CampaignDbTest())->run();
echo "\n";
(new DialerTest())->run();
echo "\n";
(new DncTest())->run();

exit(Assert::summary());
