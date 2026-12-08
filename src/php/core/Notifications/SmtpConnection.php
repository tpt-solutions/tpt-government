<?php
/**
 * A line-oriented SMTP connection. The socket implementation is the only one that touches the network;
 * tests use a scripted implementation.
 */

namespace Core\Notifications;

interface SmtpConnection
{
    /** Write one command line (CRLF is appended). */
    public function writeLine(string $line): void;

    /** Read one complete reply, following multi-line continuations. @return array{0: int, 1: string} */
    public function readReply(): array;

    /** Upgrade the connection to TLS. */
    public function enableTls(): void;

    public function close(): void;
}
