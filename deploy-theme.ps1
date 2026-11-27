# Deploy overlay + theme from local machine to VPS MikoPBX via git on server
param(
  [string]$HostName = 'root@45.8.146.21',
  [string]$RemoteDir = '/opt/skyscale-pbx'
)

$ErrorActionPreference = 'Stop'
Set-Location $PSScriptRoot

Write-Host "==> Push local commits first, then pull+apply on $HostName"

ssh $HostName @"
set -e
if [ ! -d '$RemoteDir/.git' ]; then
  git clone git@github.com:trmaxim92/panel.git '$RemoteDir'
else
  cd '$RemoteDir' && git pull --ff-only
fi
cd '$RemoteDir'
bash deploy-overlay.sh
"@

Write-Host "OK — overlay+theme deployed on VPS via git"
