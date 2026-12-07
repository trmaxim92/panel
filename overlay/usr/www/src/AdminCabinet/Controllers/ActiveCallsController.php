<?php
/*
 * SkyScale — Active calls: queues, agents, listen and whisper.
 */

namespace MikoPBX\AdminCabinet\Controllers;

use MikoPBX\AdminCabinet\Library\ActiveCallPairer;
use MikoPBX\AdminCabinet\Library\QueueSnapshot;
use MikoPBX\AdminCabinet\Library\WebAmiClient;
use MikoPBX\Common\Models\CallQueues;
use MikoPBX\Common\Models\Extensions;
use MikoPBX\Common\Models\PbxSettings;
use MikoPBX\Common\Models\Sip;

class ActiveCallsController extends BaseController
{
    /** Fully specified channel name (PJSIP/204-00000001, Local/204@internal/n-...). */
    private const CHANNEL_RE = '~^[A-Za-z0-9][A-Za-z0-9_./@;\-]{0,127}$~';

    private const SPY_OPTIONS = [
        'listen'  => 'qEuS',
        'whisper' => 'qwEuS',
    ];

    public function initialize(): void
    {
        parent::initialize();
        $this->view->submitMode = null;
    }

    public function indexAction(): void
    {
        $this->view->queues = $this->loadQueues();
        $this->view->extensions = $this->loadExtensions();
        $this->view->adminUser = (string)PbxSettings::getValueByKey('WebAdminLogin');
    }

    /**
     * AJAX: active calls, queue agents and waiting callers.
     */
    public function listAction(): void
    {
        $this->view->success = true;
        try {
            $queues = $this->loadQueues();
            $queue = trim((string)$this->request->get('queue'));
            if ($queue === '' || !in_array($queue, array_column($queues, 'id'), true)) {
                $queue = $queues[0]['id'] ?? '';
            }

            $extensions = $this->loadExtensions();
            [$channels, $queueData, $hints] = $this->fetchSnapshot($queue);

            $calls = ActiveCallPairer::pair($channels, $extensions);
            $snapshot = QueueSnapshot::parse($queueData);
            $listening = $this->listeningExtensions($channels);
            [$agents, $waiting] = $this->buildQueueView(
                $snapshot,
                $calls,
                $listening,
                $extensions,
                $hints,
                $this->softStatuses()
            );

            $this->view->data = [
                'queues'     => $queues,
                'queue'      => $queue,
                'queueLabel' => $this->queueLabel($queues, $queue),
                'waiting'    => $waiting,
                'agents'     => $agents,
                'calls'      => $calls,
                'ts'         => time(),
            ];
        } catch (\Throwable $e) {
            $this->view->success = false;
            $this->view->message = $e->getMessage();
            $this->view->data = ['calls' => [], 'agents' => [], 'waiting' => [], 'queues' => []];
        }
    }

    /**
     * AJAX: ring the supervisor phone and attach ChanSpy to the selected channel.
     */
    public function spyAction(): void
    {
        $this->view->success = false;
        if (!$this->request->isPost()) {
            $this->view->message = 'Метод не поддерживается';
            return;
        }

        $supervisor = trim((string)$this->request->getPost('supervisor'));
        $channel = trim((string)$this->request->getPost('channel'));
        $mode = (string)$this->request->getPost('mode', 'listen');

        if (!isset(self::SPY_OPTIONS[$mode])) {
            $this->view->message = 'Неизвестный режим';
            return;
        }
        if (!isset($this->loadExtensions()[$supervisor])) {
            $this->view->message = 'Некорректный телефон супервизора';
            return;
        }
        if (!preg_match(self::CHANNEL_RE, $channel)) {
            $this->view->message = 'Некорректный канал вызова';
            return;
        }

        // Spy only on calls that are actually active right now.
        $active = array_column(
            ActiveCallPairer::pair($this->fetchChannels(), $this->loadExtensions()),
            'channel'
        );
        if (!in_array($channel, $active, true)) {
            $this->view->message = 'Вызов уже завершён';
            return;
        }

        $ami = new WebAmiClient();
        try {
            if (!$ami->connect(null, null, null, 'off')) {
                $this->view->message = 'AMI недоступен';
                return;
            }
            $response = $ami->Originate(
                channel: 'Local/' . $supervisor . '@internal/n',
                application: 'ChanSpy',
                data: $channel . ',' . self::SPY_OPTIONS[$mode],
                timeout: 30000,
                callerid: 'Наблюдение',
                async: true
            );
        } catch (\Throwable $e) {
            $this->view->message = 'AMI: ' . $e->getMessage();
            return;
        } finally {
            $ami->disconnect();
        }

        if (strcasecmp((string)($response['Response'] ?? ''), 'Success') !== 0) {
            $this->view->message = 'Не удалось подключиться: ' . (string)($response['Message'] ?? 'AMI error');
            return;
        }

        $this->view->success = true;
        $this->view->message = $mode === 'whisper'
            ? "Звоним на {$supervisor}. После ответа говорите — менеджер услышит вас, клиент нет."
            : "Звоним на {$supervisor}. После ответа вы слушаете вызов.";
        $this->view->data = ['supervisor' => $supervisor, 'mode' => $mode, 'spy' => $channel];
    }

    /**
     * @return array<int, array{id: string, name: string, ext: string, label: string}>
     */
    private function loadQueues(): array
    {
        $result = [];
        foreach (CallQueues::find() as $queue) {
            $name = trim((string)$queue->name);
            $ext = trim((string)$queue->extension);
            $result[] = [
                'id'    => (string)$queue->uniqid,
                'name'  => $name,
                'ext'   => $ext,
                'label' => trim($name . ' [' . $ext . ']'),
            ];
        }

        return $result;
    }

    /**
     * SIP extensions available as a supervisor phone.
     *
     * @return array<string, string> extension number => display name
     */
    private function loadExtensions(): array
    {
        $names = [];
        foreach (Extensions::find(["type = 'SIP'"]) as $extension) {
            $names[(string)$extension->number] = trim((string)$extension->callerid);
        }

        $result = [];
        foreach (Sip::find(["disabled = '0'"]) as $sip) {
            $number = (string)$sip->extension;
            if ($number === '' || !ctype_digit($number) || !isset($names[$number])) {
                continue;
            }
            $result[$number] = $names[$number];
        }
        ksort($result, SORT_NATURAL);

        return $result;
    }

    /**
     * @return array{0: array<int, array<string, string>>, 1: array<string, mixed>, 2: array<string, string>}
     */
    private function fetchSnapshot(string $queue): array
    {
        $ami = new WebAmiClient();
        try {
            if (!$ami->connect()) {
                throw new \RuntimeException('AMI недоступен');
            }
            $channels = $ami->sendRequestTimeout('CoreShowChannels');
            $queueStatus = $queue !== ''
                ? $ami->sendRequestTimeout('QueueStatus', ['Queue' => $queue])
                : [];

            // Hint state (Idle/InUse/Busy/Ringing/Unavailable) is more reliable
            // than QueueMember.Status for Local/<ext> agent channels.
            $hints = [];
            $members = QueueSnapshot::parse(is_array($queueStatus['data'] ?? null) ? $queueStatus['data'] : [])['members'];
            foreach ($members as $member) {
                $ext = QueueSnapshot::memberExtension($member);
                if ($ext === '') {
                    continue;
                }
                $state = $ami->ExtensionState($ext, 'internal-hints');
                $hints[$ext] = (string)($state['Status'] ?? '');
            }
        } finally {
            $ami->disconnect();
        }

        $events = $channels['data']['CoreShowChannel'] ?? [];
        $queueData = $queueStatus['data'] ?? [];

        return [
            is_array($events) ? $events : [],
            is_array($queueData) ? $queueData : [],
            $hints,
        ];
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function fetchChannels(): array
    {
        $ami = new WebAmiClient();
        try {
            if (!$ami->connect()) {
                throw new \RuntimeException('AMI недоступен');
            }
            $response = $ami->sendRequestTimeout('CoreShowChannels');
        } finally {
            $ami->disconnect();
        }

        $events = $response['data']['CoreShowChannel'] ?? [];

        return is_array($events) ? $events : [];
    }

    /**
     * Agent extensions that are currently spied on (Snoop/<channel>).
     *
     * @param array<int, array<string, string>> $channels
     * @return array<string, true>
     */
    private function listeningExtensions(array $channels): array
    {
        $result = [];
        foreach ($channels as $channel) {
            $name = (string)($channel['Channel'] ?? '');
            if (stripos($name, 'Snoop/') !== 0) {
                continue;
            }
            $ext = ActiveCallPairer::extensionFromChannel(substr($name, 6));
            if ($ext !== '') {
                $result[$ext] = true;
            }
        }

        return $result;
    }

    /**
     * @param array{members: array<int, array<string, string>>, entries: array<int, array<string, string>>} $snapshot
     * @param array<int, array<string, mixed>> $calls
     * @param array<string, true> $listening
     * @param array<string, string> $extensions
     * @param array<string, string> $hints
     * @param array<string, string> $soft
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>}
     */
    private function buildQueueView(
        array $snapshot,
        array $calls,
        array $listening,
        array $extensions,
        array $hints,
        array $soft = []
    ): array {
        $callByAgent = [];
        foreach ($calls as $call) {
            $ext = (string)$call['agentExt'];
            $previous = $callByAgent[$ext] ?? null;
            // A talking call is more important than a parallel dialing attempt.
            if ($previous === null
                || (($previous['state'] ?? '') === 'dialing' && ($call['state'] ?? '') === 'talking')
            ) {
                $callByAgent[$ext] = $call;
            }
        }

        $agents = [];
        foreach ($snapshot['members'] as $member) {
            $ext = QueueSnapshot::memberExtension($member);
            if ($ext === '') {
                continue;
            }

            $call = $callByAgent[$ext] ?? null;
            $agents[$ext] = [
                'ext'     => $ext,
                'name'    => $extensions[$ext] ?? '',
                'status'  => QueueSnapshot::agentStatus(
                    $member,
                    $call,
                    isset($listening[$ext]),
                    $hints[$ext] ?? null
                ),
                'peer'    => $call['peer'] ?? '',
                'channel' => $call['channel'] ?? '',
                'soft'    => $soft[$ext] ?? '',
            ];
        }
        ksort($agents, SORT_NATURAL);

        $waiting = [];
        foreach ($snapshot['entries'] as $entry) {
            $waiting[] = [
                'caller'   => trim((string)($entry['CallerIDNum'] ?? '')),
                'wait'     => (int)($entry['Wait'] ?? 0),
                'position' => (int)($entry['Position'] ?? 0),
            ];
        }
        usort($waiting, static fn (array $a, array $b): int => $a['position'] <=> $b['position']);

        return [array_values($agents), $waiting];
    }

    /**
     * Softphone presence statuses written by /ss-status.php (online|dial|busy).
     *
     * @return array<string, string> extension => status
     */
    private function softStatuses(): array
    {
        $files = glob('/storage/usbdisk1/mikopbx/custom_modules/*/data/agent_status.json') ?: [];
        foreach ($files as $file) {
            $data = json_decode((string)@file_get_contents($file), true);
            if (!is_array($data)) {
                continue;
            }
            $result = [];
            foreach ($data as $ext => $status) {
                $ext = (string)$ext;
                $status = is_array($status) ? (string)($status['status'] ?? '') : (string)$status;
                if ($ext !== '' && $status !== '') {
                    $result[$ext] = $status;
                }
            }
            return $result;
        }

        return [];
    }

    /**
     * @param array<int, array{id: string, name: string, ext: string, label: string}> $queues
     */
    private function queueLabel(array $queues, string $id): string
    {
        foreach ($queues as $queue) {
            if ($queue['id'] === $id) {
                return $queue['label'];
            }
        }

        return '';
    }
}
