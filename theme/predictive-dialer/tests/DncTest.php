<?php
declare(strict_types=1);

use PredictiveDialerDev\CampaignDb;
use PredictiveDialerDev\Dialer;
use PredictiveDialerDev\FakeAmiClient;

final class DncTest
{
    public function run(): void
    {
        echo "== DncTest ==\n";
        $path = sys_get_temp_dir() . '/pd_dnc_' . bin2hex(random_bytes(4)) . '.db';
        $db = new CampaignDb($path);

        Assert::true($db->addDnc('89001112233', 'отказ'), 'addDnc normalize 8→7');
        Assert::true($db->isDnc('79001112233'), 'isDnc');
        Assert::same(null, $db->addPhoneReturnId('79001112233'), 'cannot add lead on DNC');

        $id = $db->addPhoneReturnId('79001112234', 'Иван');
        Assert::notNull($id, 'add with name');
        Assert::same('Иван', $db->getLead((int)$id)['name'] ?? null, 'name stored');

        $db->addDnc('79001112234', 'жалоба');
        Assert::same('dnc', $db->getLead((int)$id)['status'] ?? null, 'active lead → dnc');

        $idConn = $db->addPhoneReturnId('79001112239');
        Assert::notNull($idConn, 'lead for connected DNC');
        $db->claimById((int)$idConn);
        $db->mark((int)$idConn, 'connected', null, 'Local/79001112239@outgoing/n');
        $db->addDnc('79001112239', 'во время разговора');
        Assert::same('dnc', $db->getLead((int)$idConn)['status'] ?? null, 'connected lead → dnc');

        $id2 = $db->addPhoneReturnId('79001112235');
        Assert::notNull($id2, 'normal lead');
        $next = $db->nextDialable();
        Assert::same((int)$id2, (int)($next['id'] ?? 0), 'nextDialable skips DNC lead');

        $imp = $db->importText("79001112233,SkipMe\n79001112236,Пётр\n");
        Assert::same(1, $imp['added'], 'import skips DNC phone');
        Assert::same(1, $imp['skipped'], 'DNC counted as skipped');
        $lead36 = null;
        foreach ($db->recent(10) as $r) {
            if ($r['phone'] === '79001112236') {
                $lead36 = $r;
            }
        }
        Assert::same('Пётр', $lead36['name'] ?? null, 'CSV name imported');

        $dncImp = $db->importDncText("79009990001\n79009990001\nbad\n");
        Assert::same(1, $dncImp['added'], 'dnc import added');
        Assert::true($dncImp['skipped'] >= 0, 'dnc import skipped ok');
        Assert::true($db->removeDnc('79001112233'), 'removeDnc');
        Assert::true(!$db->isDnc('79001112233'), 'removed');

        // dialer tick must not dial DNC numbers
        $db2 = new CampaignDb(sys_get_temp_dir() . '/pd_dnc2_' . bin2hex(random_bytes(3)) . '.db');
        $db2->addPhone('79007770001');
        $db2->addDnc('79007770001');
        $ami = new FakeAmiClient();
        $d = new Dialer([
            'queue' => 'Q',
            'force_free_agents' => 1,
            'max_concurrent' => 1,
            'skip_dialplan_install' => true,
            'lab_mode' => true,
            'campaign_paused' => false,
            'stuck_seconds' => 90,
            'max_attempts' => 3,
            'retry_delay_minutes' => 1,
            'amd_enabled' => false,
        ], $db2, $ami);
        $r = $d->tick();
        Assert::same('очередь номеров пуста', $r['msg'] ?? '', 'tick sees empty after DNC scrub');
        Assert::same(0, count($ami->sent), 'no Originate for DNC');

        @unlink($path);
    }
}
