# Install Predictive Dialer into local mikopbx-dev only (no VPS, no git).
$ErrorActionPreference = 'Stop'
$Root = Split-Path (Split-Path $PSScriptRoot -Parent) -Parent
if (-not (Test-Path (Join-Path $Root 'docker-compose.dev.yml'))) {
  $Root = 'c:\call\mikopbx'
}
Set-Location $Root

$name = 'mikopbx-dev'
$running = docker ps --format '{{.Names}}' | Select-String -Pattern "^$name$"
if (-not $running) {
  Write-Host "Container $name is not running. Start with .\dev-up.ps1"
  exit 1
}

$dest = '/storage/usbdisk1/mikopbx/custom_modules/PredictiveDialerDev'
Write-Host "==> Install to ${name}:${dest}"
docker exec $name sh -c "mkdir -p $dest/bin $dest/src $dest/sql $dest/data $dest/web"
docker cp "$PSScriptRoot\conf.json" "${name}:${dest}/conf.json"
docker cp "$PSScriptRoot\sql\schema.sql" "${name}:${dest}/sql/schema.sql"
docker cp "$PSScriptRoot\src\AmiClient.php" "${name}:${dest}/src/AmiClient.php"
docker cp "$PSScriptRoot\src\CampaignDb.php" "${name}:${dest}/src/CampaignDb.php"
docker cp "$PSScriptRoot\src\Dialer.php" "${name}:${dest}/src/Dialer.php"
docker cp "$PSScriptRoot\src\LabHarness.php" "${name}:${dest}/src/LabHarness.php"
docker cp "$PSScriptRoot\src\AmdDialplan.php" "${name}:${dest}/src/AmdDialplan.php"
docker exec $name sh -c "mkdir -p $dest/asterisk"
docker cp "$PSScriptRoot\asterisk\amd.conf" "${name}:${dest}/asterisk/amd.conf"
docker cp "$PSScriptRoot\asterisk\amd.conf" "${name}:/etc/asterisk/amd.conf"
docker exec $name asterisk -rx "module load app_amd.so" 2>$null | Out-Null
docker cp "$PSScriptRoot\bin\cli.php" "${name}:${dest}/bin/cli.php"
docker cp "$PSScriptRoot\web\index.php" "${name}:${dest}/web/index.php"
docker cp "$PSScriptRoot\README.md" "${name}:${dest}/README.md"

Write-Host "==> Ensure UI port 18099 (recreate container if missing)"
$portOk = docker port $name 8099 2>$null
if (-not $portOk) {
  Write-Host "Port 8099 not published. Run: docker compose -f docker-compose.dev.yml up -d"
}

Write-Host "==> Start / restart dashboard on :8099"
docker exec $name sh -c @"
pkill -f 'PredictiveDialerDev/web/index.php' 2>/dev/null || true
nohup php -S 0.0.0.0:8099 -t $dest/web $dest/web/index.php > $dest/data/ui.log 2>&1 &
echo started_ui
"@

Write-Host "==> Init DB + status"
docker exec $name php "$dest/bin/cli.php" status

Write-Host @"

OK.
  Панель: https://127.0.0.1:18443/admin-cabinet/predictive-dialer/index
  (меню: Телефония → Предиктивный прозвон)
  CLI: docker exec mikopbx-dev php $dest/bin/cli.php lab-demo

После правок overlay: .\dev-apply-overlay.ps1
"@
