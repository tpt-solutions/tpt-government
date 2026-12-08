<?php
/**
 * Sends one email. Implementations throw on any failure; returning normally means the server accepted the message.
 */

namespace Core\Notifications;

interface MailTransport
{
    /**
     * @throws \RuntimeException if the message was not accepted
     */
    public function send(string $to, string $subject, string $body): void;
}
