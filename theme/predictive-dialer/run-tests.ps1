# Run predictive dialer unit tests inside mikopbx-dev
$ErrorActionPreference = 'Stop'
$name = 'mikopbx-dev'
$dest = '/storage/usbdisk1/mikopbx/custom_modules/PredictiveDialerDev'

$running = docker ps --format '{{.Names}}' | Select-String -Pattern "^$name$"
if (-not $running) {
  Write-Host "Container $name is not running. Start with .\dev-up.ps1"
  exit 1
}

Write-Host "==> Sync sources + tests to $name"
docker exec $name sh -c "mkdir -p $dest/src $dest/sql $dest/tests $dest/asterisk"
docker cp "$PSScriptRoot\src\AmiClient.php" "${name}:${dest}/src/AmiClient.php"
docker cp "$PSScriptRoot\src\CampaignDb.php" "${name}:${dest}/src/CampaignDb.php"
docker cp "$PSScriptRoot\src\AmdDialplan.php" "${name}:${dest}/src/AmdDialplan.php"
docker cp "$PSScriptRoot\src\Dialer.php" "${name}:${dest}/src/Dialer.php"
docker cp "$PSScriptRoot\src\LabHarness.php" "${name}:${dest}/src/LabHarness.php"
docker cp "$PSScriptRoot\sql\schema.sql" "${name}:${dest}/sql/schema.sql"
docker cp "$PSScriptRoot\tests\bootstrap.php" "${name}:${dest}/tests/bootstrap.php"
docker cp "$PSScriptRoot\tests\Assert.php" "${name}:${dest}/tests/Assert.php"
docker cp "$PSScriptRoot\tests\FakeAmiClient.php" "${name}:${dest}/tests/FakeAmiClient.php"
docker cp "$PSScriptRoot\tests\CampaignDbTest.php" "${name}:${dest}/tests/CampaignDbTest.php"
docker cp "$PSScriptRoot\tests\DialerTest.php" "${name}:${dest}/tests/DialerTest.php"
docker cp "$PSScriptRoot\tests\DncTest.php" "${name}:${dest}/tests/DncTest.php"
docker cp "$PSScriptRoot\tests\run.php" "${name}:${dest}/tests/run.php"

Write-Host "==> Run tests"
docker exec $name php "$dest/tests/run.php"
exit $LASTEXITCODE
