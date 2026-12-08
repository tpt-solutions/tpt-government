<?php
/**
 * Delivers pending notifications from the outbox by email.
 *
 * Usage:
 *   php scripts/deliver-notifications.php [limit]
 *
 * Configuration (environment variables):
 *   MAIL_HOST       SMTP server. Required. If unset, nothing is sent and rows stay pending.
 *   MAIL_PORT       default 587
 *   MAIL_FROM       sender address. Required when MAIL_HOST is set.
 *   MAIL_USERNAME   optional. Sent only after STARTTLS.
 *   MAIL_PASSWORD   optional.
 *   MAIL_STARTTLS   default 1. Must stay 1 when credentials are set.
 *   MAIL_EHLO       name given to the server, default localhost
 *   MAIL_MAX_ATTEMPTS default 5
 *
 * Exit status: 0 on a completed run (including "not configured"), 1 on a configuration or database error.
 */

require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/src/php/core/Autoloader.php';
(new \Core\Autoloader(dirname(__DIR__) . '/src/php'))->register();

use Core\Database;
use Core\NotificationOutbox;
use Core\Notifications\NotificationWorker;
use Core\Notifications\SmtpTransport;
use Core\Notifications\SocketSmtpConnection;

$limit = isset($argv[1]) ? max(1, (int) $argv[1]) : 50;
$host = getenv('MAIL_HOST') ?: '';

try {
    $db = Database::getInstance();
    $outbox = new NotificationOutbox($db);

    if ($host === '') {
        $pending = count($outbox->pending($limit));
        echo "Email is not configured (MAIL_HOST is unset). Nothing sent; {$pending} row(s) remain pending.\n";
        exit(0);
    }

    $from = getenv('MAIL_FROM') ?: '';
    if (filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
        throw new \RuntimeException('MAIL_FROM must be set to a valid sender address');
    }
    $username = getenv('MAIL_USERNAME') ?: null;
    $password = getenv('MAIL_PASSWORD') ?: null;
    // "0" must turn STARTTLS off. Do not use ?: here: it treats "0" as unset.
    $startTlsSetting = getenv('MAIL_STARTTLS');
    $startTls = $startTlsSetting === false || $startTlsSetting === '' || $startTlsSetting !== '0';

    $transport = new SmtpTransport(
        new SocketSmtpConnection($host, (int) (getenv('MAIL_PORT') ?: 587)),
        $from,
        getenv('MAIL_EHLO') ?: 'localhost',
        $username,
        $password,
        $startTls
    );

    $worker = new NotificationWorker($outbox, $db, $transport, (int) (getenv('MAIL_MAX_ATTEMPTS') ?: 5));
    $counts = $worker->run($limit);

    echo sprintf(
        "sent=%d retry=%d failed=%d skipped=%d\n",
        $counts['sent'],
        $counts['retry'],
        $counts['failed'],
        $counts['skipped']
    );
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, 'Notification delivery stopped: ' . $e->getMessage() . "\n");
    exit(1);
}
