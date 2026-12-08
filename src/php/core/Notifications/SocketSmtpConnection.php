<?php
/**
 * SmtpConnection over a real TCP socket.
 */

namespace Core\Notifications;

class SocketSmtpConnection implements SmtpConnection
{
    /** @var resource */
    private $socket;

    public function __construct(string $host, int $port, int $timeoutSeconds = 15)
    {
        $errno = 0;
        $errstr = '';
        $socket = @fsockopen($host, $port, $errno, $errstr, $timeoutSeconds);
        if ($socket === false) {
            throw new \RuntimeException("Cannot connect to mail server {$host}:{$port}: {$errstr} ({$errno})");
        }
        stream_set_timeout($socket, $timeoutSeconds);
        $this->socket = $socket;
    }

    public function writeLine(string $line): void
    {
        if (fwrite($this->socket, $line . "\r\n") === false) {
            throw new \RuntimeException('Mail server connection closed while writing');
        }
    }

    public function readReply(): array
    {
        $code = 0;
        $text = '';
        do {
            $line = fgets($this->socket, 1024);
            if ($line === false) {
                throw new \RuntimeException('Mail server connection closed while reading');
            }
            $line = rtrim($line, "\r\n");
            $code = (int) substr($line, 0, 3);
            $text .= ($text === '' ? '' : "\n") . $line;
            $more = strlen($line) >= 4 && $line[3] === '-';
        } while ($more);

        return [$code, $text];
    }

    public function enableTls(): void
    {
        if (stream_socket_enable_crypto($this->socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
            throw new \RuntimeException('TLS negotiation with the mail server failed');
        }
    }

    public function close(): void
    {
        if (is_resource($this->socket)) {
            fclose($this->socket);
        }
    }
}
