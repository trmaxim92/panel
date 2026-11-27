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
