<?php

namespace App\Health;

use RuntimeException;
use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Result;
use Throwable;

/**
 * Verifies the default SMTP mailer is reachable and speaks SMTP (banner + EHLO).
 * No mail is sent and no credentials are used.
 */
class SmtpCheck extends Check
{
    protected int $timeoutSeconds = 5;

    public function timeout(int $seconds): self
    {
        $this->timeoutSeconds = $seconds;

        return $this;
    }

    public function run(): Result
    {
        $result = Result::make();
        $mailer = config('mail.default');
        $config = config("mail.mailers.{$mailer}");

        if (! is_array($config) || ($config['transport'] ?? null) !== 'smtp') {
            return $result->ok()->shortSummary('skipped')->notificationMessage("Mailer [{$mailer}] is not SMTP.");
        }

        $host = (string) ($config['host'] ?? '');
        $port = (int) ($config['port'] ?? 25);
        $implicitTls = ($config['scheme'] ?? null) === 'smtps'
            || ($config['encryption'] ?? null) === 'ssl'
            || $port === 465;

        if ($host === '') {
            return $result->failed('SMTP host is not configured (MAIL_HOST).');
        }

        $result->meta(['host' => $host, 'port' => $port]);

        try {
            $this->handshake($host, $port, $implicitTls);
        } catch (Throwable $exception) {
            return $result->failed("SMTP {$host}:{$port} check failed: {$exception->getMessage()}");
        }

        return $result->ok()->shortSummary("{$host}:{$port}");
    }

    private function handshake(string $host, int $port, bool $implicitTls): void
    {
        $target = ($implicitTls ? 'ssl://' : 'tcp://').$host.':'.$port;
        $socket = @stream_socket_client($target, $errno, $error, $this->timeoutSeconds);

        if ($socket === false) {
            throw new RuntimeException("connection failed ({$errno}) {$error}");
        }

        try {
            stream_set_timeout($socket, $this->timeoutSeconds);

            $banner = $this->readReply($socket);
            if (! str_starts_with($banner, '220')) {
                throw new RuntimeException('unexpected banner: '.trim($banner));
            }

            fwrite($socket, 'EHLO '.(config('mail.mailers.smtp.local_domain') ?: parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost')."\r\n");
            $ehlo = $this->readReply($socket);
            if (! str_starts_with($ehlo, '250')) {
                throw new RuntimeException('EHLO rejected: '.trim($ehlo));
            }

            fwrite($socket, "QUIT\r\n");
        } finally {
            fclose($socket);
        }
    }

    /**
     * Read a full (possibly multi-line) SMTP reply.
     *
     * @param  resource  $socket
     */
    private function readReply($socket): string
    {
        $reply = '';

        while (($line = fgets($socket, 515)) !== false) {
            $reply .= $line;

            if (strlen($line) < 4 || in_array($line[3], [' ', "\r", "\n"], true)) {
                break;
            }
        }

        if (stream_get_meta_data($socket)['timed_out'] ?? false) {
            throw new RuntimeException('timed out waiting for the server reply');
        }

        if ($reply === '') {
            throw new RuntimeException('no response (timeout)');
        }

        return $reply;
    }
}
