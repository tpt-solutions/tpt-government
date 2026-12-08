<?php
/**
 * SmtpConnection that replays scripted server replies and records what the client wrote.
 */

namespace TPT\Tests\Support;

use Core\Notifications\SmtpConnection;

class ScriptedSmtpConnection implements SmtpConnection
{
    /** @var array<int, array{0: int, 1: string}> */
    private array $replies;
    /** @var string[] */
    public array $written = [];
    public bool $tlsEnabled = false;
    public bool $closed = false;

    /** @param array<int, array{0: int, 1: string}> $replies */
    public function __construct(array $replies)
    {
        $this->replies = $replies;
    }

    public function writeLine(string $line): void
    {
        $this->written[] = $line;
    }

    public function readReply(): array
    {
        if ($this->replies === []) {
            throw new \RuntimeException('Scripted connection has no more replies');
        }
        return array_shift($this->replies);
    }

    public function enableTls(): void
    {
        $this->tlsEnabled = true;
    }

    public function close(): void
    {
        $this->closed = true;
    }
}
