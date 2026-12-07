<?php
declare(strict_types=1);

namespace PredictiveDialerDev;

require_once __DIR__ . '/OutboundRoute.php';
require_once __DIR__ . '/AgentStatus.php';

class AmiClient
{
    /** @var resource|null */
    private $sock = null;
    private string $host;
    private int $port;
    private string $user;
    private string $secret;
    private bool $events;

    /** @var list<array<string,string>> Events observed while waiting for Action replies. */
    private array $eventBuffer = [];

    public function __construct(array $cfg, bool $events = false)
    {
        $this->host = $cfg['host'] ?? '127.0.0.1';
        $this->port = (int)($cfg['port'] ?? 5038);
        $this->user = $cfg['user'] ?? 'phpagi';
        $this->secret = $cfg['secret'] ?? 'phpagi';
        $this->events = $events;
    }

    public function connect(): void
    {
        $errno = 0;
        $errstr = '';
        $this->sock = @fsockopen($this->host, $this->port, $errno, $errstr, 5);
        if (!$this->sock) {
            throw new \RuntimeException("AMI connect failed: $errstr ($errno)");
        }
        stream_set_timeout($this->sock, 5);
        $banner = fgets($this->sock, 512);
        if ($banner === false || trim($banner) === '') {
            throw new \RuntimeException('AMI: empty banner');
        }
        $this->eventBuffer = [];
        $resp = $this->send([
            'Action' => 'Login',
            'Username' => $this->user,
            'Secret' => $this->secret,
            'Events' => $this->events ? 'on' : 'off',
        ]);
        if (($resp['Response'] ?? '') !== 'Success') {
            throw new \RuntimeException('AMI login failed: ' . ($resp['Message'] ?? 'unknown'));
        }
    }

    public function disconnect(): void
    {
        if ($this->sock) {
            try {
                $this->send(['Action' => 'Logoff'], 3.0);
            } catch (\Throwable $e) {
                // ignore
            }
            fclose($this->sock);
            $this->sock = null;
        }
        $this->eventBuffer = [];
    }

    /**
     * @param array<string,string|int> $fields
     * @return array<string,string>
     */
    public function send(array $fields, float $waitSeconds = 8.0): array
    {
        if (!$this->sock) {
            throw new \RuntimeException('AMI not connected');
        }
        if (!isset($fields['ActionID'])) {
            $fields['ActionID'] = bin2hex(random_bytes(8));
        }
        $packet = '';
        foreach ($fields as $k => $v) {
            $packet .= $k . ': ' . $v . "\r\n";
        }
        $packet .= "\r\n";
        stream_set_timeout($this->sock, max(1, (int)ceil(min(5, $waitSeconds))));
        fwrite($this->sock, $packet);

        $actionId = (string)$fields['ActionID'];
        $deadline = microtime(true) + $waitSeconds;
        while (microtime(true) < $deadline) {
            $remaining = max(0.2, $deadline - microtime(true));
            stream_set_timeout($this->sock, max(1, (int)ceil(min(5, $remaining))));
            $msg = $this->readMessage();
            if ($msg === []) {
                continue;
            }
            // Never drop events on an events-enabled connection — buffer for poll().
            if (isset($msg['Event'])) {
                $this->eventBuffer[] = $msg;
                continue;
            }
            if (($msg['ActionID'] ?? '') === $actionId) {
                return $msg;
            }
            // Unrelated response (rare) — keep waiting for our ActionID.
        }
        return ['Response' => 'Error', 'Message' => 'AMI timeout'];
    }

    /**
     * Non-blocking-ish event/message poll.
     * Drains the in-memory event buffer first (filled during send()).
     * @return array<string,string>|null
     */
    public function poll(float $timeoutSeconds = 0.5): ?array
    {
        if ($this->eventBuffer !== []) {
            return array_shift($this->eventBuffer);
        }
        if (!$this->sock) {
            return null;
        }
        $sec = (int)floor($timeoutSeconds);
        $usec = (int)(($timeoutSeconds - $sec) * 1_000_000);
        stream_set_timeout($this->sock, max(0, $sec), max(1000, $usec));
        $msg = $this->readMessage();
        return $msg === [] ? null : $msg;
    }

    /** @return int how many buffered events are waiting */
    public function bufferedEventCount(): int
    {
        return count($this->eventBuffer);
    }

    /**
     * Count agents ready to take a call.
     *
     * QueueMember.Status is the device state of the member interface and lies for
     * Local/<ext> members (reports "not in use" while the phone is busy), so the
     * member list comes from QueueStatus and the state is taken from the hint.
     */
    public function countFreeQueueMembers(string $queue): int
    {
        $queue = preg_replace('/[^\w\-]/', '', $queue) ?? '';
        if ($queue === '') {
            return 0;
        }
        $resp = $this->send([
            'Action' => 'QueueStatus',
            'Queue' => $queue,
        ], 5.0);
        if (($resp['Response'] ?? '') !== 'Success') {
            throw new \RuntimeException('QueueStatus failed: ' . ($resp['Message'] ?? 'unknown'));
        }
        $members = [];
        $kept = [];
        $deadline = microtime(true) + 4.0;
        while (microtime(true) < $deadline) {
            $msg = $this->poll(0.4);
            if ($msg === null) {
                continue;
            }
            $event = $msg['Event'] ?? '';
            if ($event === 'QueueStatusComplete') {
                break;
            }
            if ($event !== 'QueueMember') {
                // Hangup / AMD / OriginateResponse share this socket. Put them back.
                $kept[] = $msg;
                continue;
            }
            if (($msg['Queue'] ?? '') !== '' && (string)$msg['Queue'] !== $queue) {
                continue;
            }
            if (!empty($msg['Paused']) && (string)$msg['Paused'] !== '0') {
                continue;
            }
            $location = (string)($msg['StateInterface'] ?? $msg['Location'] ?? $msg['Name'] ?? '');
            if (preg_match('/(?:^|\/)(\d{2,6})(?:@|$)/', $location, $m)) {
                $members[$m[1]] = true;
            }
        }
        if ($kept !== []) {
            $this->eventBuffer = array_merge($kept, $this->eventBuffer);
        }
        $free = 0;
        foreach (array_keys($members) as $ext) {
            $state = $this->send([
                'Action' => 'ExtensionState',
                'Exten' => (string)$ext,
                'Context' => 'internal-hints',
            ], 3.0);
            if ((string)($state['Status'] ?? '') === '0') {
                $free++;
            }
        }
        return $free;
    }

    /**
     * Idle extensions that are not paused in the queue.
     * Extension state 0 = not in use. Queue pause is a separate flag.
     * @param list<string> $extensions
     * @return list<string>
     */
    public function dialableExtensions(array $extensions, string $queue = ''): array
    {
        $idle = [];
        foreach ($extensions as $ext) {
            $ext = preg_replace('/\D+/', '', $ext) ?? '';
            if ($ext === '') {
                continue;
            }
            $resp = $this->send([
                'Action' => 'ExtensionState',
                'Exten' => $ext,
                'Context' => 'internal-hints',
            ], 3.0);
            if ((string)($resp['Status'] ?? '') === '0') {
                $idle[$ext] = true;
            }
        }
        $paused = $queue !== '' ? $this->pausedExtensions($queue) : [];
        return OutboundRoute::selectDialable($extensions, $idle, $paused);
    }

    /**
     * @return array<string,bool>
     */
    public function pausedExtensions(string $queue): array
    {
        $queue = preg_replace('/[^\w\-]/', '', $queue) ?? '';
        if ($queue === '') {
            return [];
        }
        $resp = $this->send([
            'Action' => 'QueueStatus',
            'Queue' => $queue,
        ], 5.0);
        if (($resp['Response'] ?? '') !== 'Success') {
            throw new \RuntimeException('QueueStatus failed: ' . ($resp['Message'] ?? 'unknown'));
        }
        $paused = [];
        $kept = [];
        $deadline = microtime(true) + 4.0;
        while (microtime(true) < $deadline) {
            $msg = $this->poll(0.4);
            if ($msg === null) {
                continue;
            }
            $event = $msg['Event'] ?? '';
            if ($event === 'QueueStatusComplete') {
                break;
            }
            if ($event !== 'QueueMember') {
                $kept[] = $msg;
                continue;
            }
            if (($msg['Queue'] ?? '') !== '' && (string)$msg['Queue'] !== $queue) {
                continue;
            }
            $location = (string)($msg['Location'] ?? $msg['StateInterface'] ?? $msg['Name'] ?? '');
            if (!preg_match('/(?:^|\/)(\d{2,6})(?:@|$)/', $location, $m)) {
                continue;
            }
            if (!empty($msg['Paused']) && (string)$msg['Paused'] !== '0') {
                // Softphone "Занят"/"Обзвон" pauses are ours: the dialer decides
                // availability by AgentStatus, manual pauses still block.
                if (str_starts_with((string)($msg['PausedReason'] ?? ''), AgentStatus::PAUSE_PREFIX)) {
                    continue;
                }
                $paused[$m[1]] = true;
            }
        }
        if ($kept !== []) {
            $this->eventBuffer = array_merge($kept, $this->eventBuffer);
        }
        return $paused;
    }

    /** @param list<array<string,string>> $events */
    public function bufferEvents(array $events): void
    {
        foreach ($events as $event) {
            if (is_array($event)) {
                $this->eventBuffer[] = $event;
            }
        }
    }

    /** @return list<array<string,string>> */
    public function bufferedEvents(): array
    {
        return $this->eventBuffer;
    }

    /** @return array<string,string> */
    private function readMessage(): array
    {
        $lines = [];
        while ($this->sock && !feof($this->sock)) {
            $line = fgets($this->sock, 4096);
            if ($line === false) {
                break;
            }
            $line = rtrim($line, "\r\n");
            if ($line === '') {
                break;
            }
            $lines[] = $line;
        }
        $out = [];
        foreach ($lines as $line) {
            $pos = strpos($line, ':');
            if ($pos === false) {
                continue;
            }
            $k = substr($line, 0, $pos);
            $v = trim(substr($line, $pos + 1));
            if (array_key_exists($k, $out) && $k === 'Output') {
                $out[$k] .= "\n" . $v;
            } else {
                $out[$k] = $v;
            }
        }
        return $out;
    }
}
