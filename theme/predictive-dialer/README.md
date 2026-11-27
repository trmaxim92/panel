# Predictive Dialer (DEV)

Progressive dialer (client answer → sales queue). Dev: `install-dev.ps1`. Prod: `git push` → on VPS `git pull && bash deploy-overlay.sh`.

## Flow

1. Worker sees a free agent in queue `QUEUE-F383` (Отдел продаж)
2. Takes next lead (`new`) from SQLite
3. AMI `Originate` → client via `Local/<number>@outgoing`
4. On answer → `Queue(QUEUE-F383)` → free manager

## Install (local only)

```powershell
cd c:\call\mikopbx
.\theme\predictive-dialer\install-dev.ps1
```

**Панель (рус.):** [https://127.0.0.1:18443/admin-cabinet/predictive-dialer/index](https://127.0.0.1:18443/admin-cabinet/predictive-dialer/index)  
Меню: **Телефония → Предиктивный прозвон**

После изменений UI: `.\dev-apply-overlay.ps1`

## Тесты

```powershell
cd c:\call\mikopbx
.\theme\predictive-dialer\run-tests.ps1
```

Юнит-тесты `CampaignDb` + `Dialer` (Fake AMI, SQLite temp DB) внутри `mikopbx-dev`.

## CLI (inside container)

```bash
$CLI = "/storage/usbdisk1/mikopbx/custom_modules/PredictiveDialerDev/bin/cli.php"

docker exec mikopbx-dev php $CLI help
docker exec mikopbx-dev php $CLI status
docker exec mikopbx-dev php $CLI list

# Lab without softphones / PSTN (fake customer + LabBot agent)
docker exec mikopbx-dev php $CLI lab-setup
docker exec mikopbx-dev php $CLI lab-demo

# Real progressive worker (agents must be registered)
docker exec mikopbx-dev php $CLI add 79001234567
docker exec -it mikopbx-dev php $CLI run

# Lab worker loop
docker exec -it mikopbx-dev php $CLI run --lab

docker exec mikopbx-dev php $CLI stop
```

## Config

`/storage/usbdisk1/mikopbx/custom_modules/PredictiveDialerDev/conf.json`
