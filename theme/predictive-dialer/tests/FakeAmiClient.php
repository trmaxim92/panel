<?php
declare(strict_types=1);

namespace PredictiveDialerDev;

/**
 * In-memory AMI stub for unit tests (no TCP).
 */
final class FakeAmiClient extends AmiClient
{
    /** @var list<array<string,mixed>> */
    public array $sent = [];
    /** @var list<array<string,string>> */
    public array $queue = [];
    /** @var list<array<string,string>> */
    public array $events = [];
    /** @var array<string,bool> extensions whose phone is idle (ExtensionState = 0) */
    public array $idleExtensions = [];
    /** @var array<string,bool> extensions paused in the queue */
    public array $pausedExtensions = [];
    /** @var array<string,string> extension => QueueMember Status (device state, lies for Local/) */
    public array $queueMembers = [];

    public function __construct()
    {
        parent::__construct([
            'host' => '127.0.0.1',
            'port' => 5038,
            'user' => 'test',
            'secret' => 'test',
        ]);
    }

    public function connect(): void
    {
        // no-op
    }

    public function disconnect(): void
    {
        // no-op
    }

    public function send(array $fields, float $waitSeconds = 8.0): array
    {
        $action = (string)($fields['Action'] ?? '');
        if ($action === 'ExtensionState') {
            $this->sent[] = $fields;
            $ext = (string)($fields['Exten'] ?? '');
            return [
                'Response' => 'Success',
                'Exten' => $ext,
                'Status' => isset($this->idleExtensions[$ext]) ? '0' : '-1',
            ];
        }
        if ($action === 'QueueStatus') {
            $this->sent[] = $fields;
            $queue = (string)($fields['Queue'] ?? '');
            foreach ($this->queueMembers as $ext => $status) {
                $this->events[] = [
                    'Event' => 'QueueMember',
                    'Queue' => $queue,
                    'Location' => 'Local/' . $ext . '@internal/n',
                    'StateInterface' => $ext . '@internal-hints',
                    'Status' => (string)$status,
                    'Paused' => isset($this->pausedExtensions[$ext]) ? '1' : '0',
                ];
            }
            foreach (array_keys($this->pausedExtensions) as $ext) {
                if (isset($this->queueMembers[$ext])) {
                    continue;
                }
                $this->events[] = [
                    'Event' => 'QueueMember',
                    'Queue' => $queue,
                    'Location' => 'Local/' . $ext . '@internal/n',
                    'Paused' => '1',
                    'Status' => '1',
                ];
            }
            $this->events[] = ['Event' => 'QueueStatusComplete'];
            return ['Response' => 'Success'];
        }
        $this->sent[] = $fields;
        if ($this->queue !== []) {
            return array_shift($this->queue);
        }
        return ['Response' => 'Success', 'Message' => 'Originate successfully queued', 'ActionID' => (string)($fields['ActionID'] ?? '')];
    }

    public function poll(float $timeoutSeconds = 0.5): ?array
    {
        if ($this->events === []) {
            return null;
        }
        return array_shift($this->events);
    }

    /** @param array<string,string> $resp */
    public function pushResponse(array $resp): void
    {
        $this->queue[] = $resp;
    }

    /** @param array<string,string> $event */
    public function pushEvent(array $event): void
    {
        $this->events[] = $event;
    }
}
