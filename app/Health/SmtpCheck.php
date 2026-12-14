<?php

namespace App\Health;

use Illuminate\Support\ConfigurationUrlParser;
use RuntimeException;
use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Result;
use Throwable;

/**
 * Verifies the default SMTP mailer's EHLO and TLS handshake.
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
            return $result->ok()->shortSummary('skipped');
        }

        if (filled($config['url'] ?? null)) {
            try {
                $config = (new ConfigurationUrlParser)->parseConfiguration($config);
            } catch (Throwable) {
                return $result->failed('SMTP URL is invalid (MAIL_URL).');
            }
        }

        $host = (string) ($config['host'] ?? '');
        $scheme = $config['driver'] ?? $config['scheme'] ?? null;
        $encryption = $config['encryption'] ?? null;
        $implicitTls = $scheme === 'smtps' || $encryption === 'ssl' || (int) ($config['port'] ?? 0) === 465;
        $port = (int) ($config['port'] ?? ($implicitTls ? 465 : 25));
        $domain = ($config['local_domain'] ?? null) ?: parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost';

        if ($host === '') {
            return $result->failed('SMTP host is not configured (MAIL_HOST).');
        }

        if (preg_match('/\s/', $domain)) {
            return $result->failed('SMTP EHLO domain is invalid.');
        }

        $result->meta(['host' => $host, 'port' => $port]);

        try {
            $this->handshake(
                $host,
                $port,
                $domain,
                $implicitTls,
                ($config['require_tls'] ?? false) || $encryption === 'tls',
                (bool) ($config['auto_tls'] ?? true),
            );
        } catch (Throwable $exception) {
            return $result->failed("SMTP {$host}:{$port} check failed: {$exception->getMessage()}");
        }

        return $result->ok()->shortSummary("{$host}:{$port}");
    }

    private function handshake(string $host, int $port, string $domain, bool $implicitTls, bool $requireTls, bool $autoTls): void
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

            $ehlo = $this->ehlo($socket, $domain);
            $offersStartTls = preg_match('/^250[ -]STARTTLS[ \t\r]*$/mi', $ehlo) === 1;

            if (! $implicitTls && ($requireTls || ($autoTls && $offersStartTls))) {
                if (! $offersStartTls) {
                    throw new RuntimeException('server does not offer required STARTTLS');
                }

                fwrite($socket, "STARTTLS\r\n");
                if (! str_starts_with($this->readReply($socket), '220')) {
                    throw new RuntimeException('STARTTLS rejected by the server');
                }

                if (@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
                    throw new RuntimeException('STARTTLS handshake failed');
                }

                $this->ehlo($socket, $domain);
            }

            fwrite($socket, "QUIT\r\n");
        } finally {
            fclose($socket);
        }
    }

    /** @param resource $socket */
    private function ehlo($socket, string $domain): string
    {
        fwrite($socket, "EHLO {$domain}\r\n");
        $reply = $this->readReply($socket);

        if (! str_starts_with($reply, '250')) {
            throw new RuntimeException('EHLO rejected: '.trim($reply));
        }

        return $reply;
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
