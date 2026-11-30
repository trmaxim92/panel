<?php
declare(strict_types=1);

$base = dirname(__DIR__);
require_once $base . '/src/AmiClient.php';
require_once $base . '/src/CampaignDb.php';
require_once $base . '/src/OutboundRoute.php';
require_once $base . '/src/AmdDialplan.php';
require_once $base . '/src/Dialer.php';
require_once $base . '/src/LabHarness.php';
require_once __DIR__ . '/FakeAmiClient.php';
require_once __DIR__ . '/Assert.php';
