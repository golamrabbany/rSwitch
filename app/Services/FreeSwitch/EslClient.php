<?php

namespace App\Services\FreeSwitch;

use RuntimeException;

/**
 * Minimal FreeSWITCH event-socket client: authenticate, run one `api` command,
 * return its body. Replaces the AMI socket code the provisioning services used.
 * A fresh connection per call keeps it stateless; provisioning is rare enough.
 */
class EslClient
{
    private const TIMEOUT_SECONDS = 3;

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $password,
    ) {}

    /**
     * Run an API command (e.g. "reloadacl") and return FreeSWITCH's reply body.
     *
     * @throws RuntimeException when FreeSWITCH is unreachable, refuses the password, or times out
     */
    public function api(string $command): string
    {
        if (preg_match('/[\r\n]/', $command)) {
            throw new RuntimeException('ESL command must be a single line');
        }

        $socket = @fsockopen($this->host, $this->port, $errno, $errstr, self::TIMEOUT_SECONDS);
        if (! $socket) {
            throw new RuntimeException("ESL connect to {$this->host}:{$this->port} failed: {$errstr}");
        }

        try {
            stream_set_timeout($socket, self::TIMEOUT_SECONDS);
            $this->read($socket); // Content-Type: auth/request
            $this->send($socket, "auth {$this->password}");
            $auth = $this->read($socket);
            if (! str_contains($auth['headers']['Reply-Text'] ?? '', '+OK')) {
                throw new RuntimeException('ESL authentication rejected');
            }
            $this->send($socket, "api {$command}");

            return $this->read($socket)['body'];
        } finally {
            fclose($socket);
        }
    }

    private function send($socket, string $line): void
    {
        fwrite($socket, $line."\n\n");
    }

    /** @return array{headers: array<string,string>, body: string} */
    private function read($socket): array
    {
        $headers = [];
        while (($line = fgets($socket)) !== false) {
            $line = rtrim($line, "\r\n");
            if ($line === '') {
                break;
            }
            [$key, $value] = array_pad(explode(':', $line, 2), 2, '');
            $headers[trim($key)] = urldecode(trim($value));
        }
        if (stream_get_meta_data($socket)['timed_out']) {
            throw new RuntimeException('ESL read timed out');
        }

        $body = '';
        $length = (int) ($headers['Content-Length'] ?? 0);
        while ($length > 0 && ! feof($socket)) {
            $chunk = fread($socket, $length);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $body .= $chunk;
            $length -= strlen($chunk);
        }

        return ['headers' => $headers, 'body' => $body];
    }
}
