<?php
/**
 * Sends email through an SMTP server.
 *
 * Every reply code is checked. A refused command throws with the server's text, so a rejected message is
 * never reported as sent. Credentials are only sent after STARTTLS when it is enabled.
 */

namespace Core\Notifications;

class SmtpTransport implements MailTransport
{
    private SmtpConnection $connection;
    private string $from;
    private string $ehloName;
    private ?string $username;
    private ?string $password;
    private bool $startTls;

    public function __construct(
        SmtpConnection $connection,
        string $from,
        string $ehloName,
        ?string $username,
        ?string $password,
        bool $startTls
    ) {
        if (filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('The sender address is not a valid email address');
        }
        if (($username !== null || $password !== null) && !$startTls) {
            throw new \InvalidArgumentException('SMTP credentials require STARTTLS; refusing to send them in clear text');
        }
        $this->connection = $connection;
        $this->from = $from;
        $this->ehloName = self::stripLineBreaks($ehloName);
        $this->username = $username;
        $this->password = $password;
        $this->startTls = $startTls;
    }

    public function send(string $to, string $subject, string $body): void
    {
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('The recipient address is not a valid email address');
        }

        try {
            $this->expect(220, $this->connection->readReply(), 'greeting');
            $this->ehlo();

            if ($this->startTls) {
                $this->command('STARTTLS', 220, 'STARTTLS');
                $this->connection->enableTls();
                $this->ehlo();
            }

            if ($this->username !== null) {
                $this->command('AUTH LOGIN', 334, 'AUTH');
                $this->command(base64_encode((string) $this->username), 334, 'AUTH username');
                $this->command(base64_encode((string) $this->password), 235, 'AUTH password');
            }

            $this->command('MAIL FROM:<' . $this->from . '>', 250, 'MAIL FROM');
            $this->command('RCPT TO:<' . $to . '>', [250, 251], 'RCPT TO');
            $this->command('DATA', 354, 'DATA');
            $this->connection->writeLine($this->message($to, $subject, $body));
            $this->expect(250, $this->connection->readReply(), 'message end');
            $this->connection->writeLine('QUIT');
            $this->connection->readReply();
        } finally {
            $this->connection->close();
        }
    }

    private function ehlo(): void
    {
        $this->command('EHLO ' . $this->ehloName, 250, 'EHLO');
    }

    /** @param int|int[] $expected */
    private function command(string $line, $expected, string $step): void
    {
        $this->connection->writeLine($line);
        $this->expect($expected, $this->connection->readReply(), $step);
    }

    /** @param int|int[] $expected */
    private function expect($expected, array $reply, string $step): void
    {
        $codes = (array) $expected;
        if (!in_array($reply[0], $codes, true)) {
            throw new \RuntimeException("Mail server refused {$step} ({$reply[0]}): {$reply[1]}");
        }
    }

    private function message(string $to, string $subject, string $body): string
    {
        $encodedSubject = '=?UTF-8?B?' . base64_encode(self::stripLineBreaks($subject)) . '?=';
        $headers = [
            'From: ' . $this->from,
            'To: ' . self::stripLineBreaks($to),
            'Subject: ' . $encodedSubject,
            'Date: ' . date('r'),
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: 8bit',
        ];

        // Dot-stuffing: a line starting with '.' must be doubled, and a lone '.' ends the message.
        $lines = preg_split('/\r\n|\r|\n/', $body);
        $escaped = array_map(static fn (string $line): string => str_starts_with($line, '.') ? '.' . $line : $line, $lines);

        return implode("\r\n", $headers) . "\r\n\r\n" . implode("\r\n", $escaped) . "\r\n.";
    }

    private static function stripLineBreaks(string $value): string
    {
        return trim(str_replace(["\r", "\n"], ' ', $value));
    }
}
