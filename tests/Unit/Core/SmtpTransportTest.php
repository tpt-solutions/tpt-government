<?php
/**
 * Unit tests for the SMTP transport, driven by a scripted server.
 */

namespace TPT\Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use Core\Notifications\SmtpTransport;
use TPT\Tests\Support\ScriptedSmtpConnection;

class SmtpTransportTest extends TestCase
{
    private function happyReplies(): array
    {
        return [
            [220, 'ready'],        // greeting
            [250, 'hello'],        // EHLO
            [250, 'queued'],       // MAIL FROM
            [250, 'accepted'],     // RCPT TO
            [354, 'go ahead'],     // DATA
            [250, 'ok'],           // end of message
            [221, 'bye'],          // QUIT
        ];
    }

    public function testSendsTheExpectedDialogueAndClosesTheConnection(): void
    {
        $conn = new ScriptedSmtpConnection($this->happyReplies());
        $transport = new SmtpTransport($conn, 'noreply@example.test', 'localhost', null, null, false);

        $transport->send('citizen@example.test', 'Consent approved', "Line one\n.hidden dot line");

        $this->assertSame('EHLO localhost', $conn->written[0]);
        $this->assertSame('MAIL FROM:<noreply@example.test>', $conn->written[1]);
        $this->assertSame('RCPT TO:<citizen@example.test>', $conn->written[2]);
        $this->assertSame('DATA', $conn->written[3]);
        $this->assertSame('QUIT', $conn->written[5]);
        $this->assertTrue($conn->closed);
    }

    public function testMessageIsDotStuffedAndSubjectEncoded(): void
    {
        $conn = new ScriptedSmtpConnection($this->happyReplies());
        $transport = new SmtpTransport($conn, 'noreply@example.test', 'localhost', null, null, false);

        $transport->send('citizen@example.test', 'Consent approved', "Line one\n.hidden dot line");

        $message = $conn->written[4];
        $this->assertStringContainsString('Subject: =?UTF-8?B?' . base64_encode('Consent approved') . '?=', $message);
        $this->assertStringContainsString("\r\n..hidden dot line", $message);
        $this->assertStringEndsWith("\r\n.", $message);
    }

    public function testRejectedRecipientThrowsWithTheServerText(): void
    {
        $replies = [
            [220, 'ready'], [250, 'hello'], [250, 'queued'],
            [550, 'No such user here'],
        ];
        $conn = new ScriptedSmtpConnection($replies);
        $transport = new SmtpTransport($conn, 'noreply@example.test', 'localhost', null, null, false);

        try {
            $transport->send('nobody@example.test', 'Subject', 'Body');
            $this->fail('A rejected recipient must not be reported as sent');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('RCPT TO', $e->getMessage());
            $this->assertStringContainsString('No such user here', $e->getMessage());
        }
        $this->assertTrue($conn->closed, 'The connection must be closed after a failure');
    }

    public function testCredentialsRequireStartTlsAndTheRefusalHappensBeforeAnyConnection(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('STARTTLS');

        new SmtpTransport(new ScriptedSmtpConnection([]), 'noreply@example.test', 'localhost', 'user', 'secret', false);
    }

    public function testStartTlsIsNegotiatedBeforeAuthentication(): void
    {
        $replies = [
            [220, 'ready'], [250, 'hello'],
            [220, 'go ahead tls'],               // STARTTLS
            [250, 'hello again'],                // EHLO after TLS
            [334, 'username?'], [334, 'password?'], [235, 'authenticated'],
            [250, 'queued'], [250, 'accepted'], [354, 'go'], [250, 'ok'], [221, 'bye'],
        ];
        $conn = new ScriptedSmtpConnection($replies);
        $transport = new SmtpTransport($conn, 'noreply@example.test', 'localhost', 'user', 'secret', true);

        $transport->send('citizen@example.test', 'S', 'B');

        $this->assertTrue($conn->tlsEnabled);
        $this->assertSame('STARTTLS', $conn->written[1]);
        $this->assertSame('AUTH LOGIN', $conn->written[3]);
        $this->assertSame(base64_encode('user'), $conn->written[4]);
    }

    public function testInvalidRecipientIsRefusedWithoutSpeakingToTheServer(): void
    {
        $conn = new ScriptedSmtpConnection([]);
        $transport = new SmtpTransport($conn, 'noreply@example.test', 'localhost', null, null, false);

        $this->expectException(\InvalidArgumentException::class);
        try {
            $transport->send("bad@example.test\r\nBCC: victim@example.test", 'S', 'B');
        } finally {
            $this->assertSame([], $conn->written);
        }
    }

    public function testLineBreaksInTheSubjectCannotAddHeaders(): void
    {
        $conn = new ScriptedSmtpConnection($this->happyReplies());
        $transport = new SmtpTransport($conn, 'noreply@example.test', 'localhost', null, null, false);

        $transport->send('citizen@example.test', "Hi\r\nBcc: someone@example.test", 'B');

        // The subject is base64-encoded, so no header line can be injected through it.
        $this->assertStringNotContainsString("\r\nBcc:", $conn->written[4]);
        $this->assertStringContainsString('Subject: =?UTF-8?B?' . base64_encode('Hi  Bcc: someone@example.test') . '?=', $conn->written[4]);
    }
}
