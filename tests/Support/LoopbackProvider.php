<?php

declare(strict_types=1);

namespace KaririCode\AI\Platform\Tests\Support;

/**
 * A model server on this computer, in a process of its own. It gives the responses that it was started with, one for
 * each connection, and nothing to a connection after them. It keeps every request that it got.
 */
final class LoopbackProvider
{
    private const int SECONDS = 30;

    private bool $running = true;

    /** @param resource $log */
    private function __construct(
        private readonly int $process,
        private readonly mixed $log,
        public readonly string $url,
        private readonly ?string $certificate,
    ) {}

    /** @param list<string> $responses the bytes of each one */
    public static function start(array $responses, int $delayMs = 0): self
    {
        return self::launch(responses: $responses, delayMs: $delayMs, certificate: null);
    }

    /**
     * Speaks TLS with a certificate for "localhost" that nobody trusts before trust() is called.
     *
     * @param list<string> $responses the bytes of each one
     */
    public static function startTls(array $responses, int $delayMs = 0): self
    {
        return self::launch(responses: $responses, delayMs: $delayMs, certificate: self::certificate());
    }

    /** @param array<string, string> $headers */
    public static function response(int $status, string $body, array $headers = [], ?int $announced = null): string
    {
        $lines = ["HTTP/1.1 {$status} Demo", 'Connection: close', 'Content-Length: ' . ($announced ?? \strlen($body))];
        foreach ($headers + ['Content-Type' => 'application/json'] as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }

        return implode("\r\n", $lines) . "\r\n\r\n" . $body;
    }

    /** OpenSSL reads this variable at each connection. Without it the certificate is one that nobody has signed. */
    public function trust(): self
    {
        putenv('SSL_CERT_FILE=' . $this->certificate);

        return $this;
    }

    /**
     * Ends the server. The first line, the headers with their names in lower case, and the body of each request.
     *
     * @return list<array{line: string, headers: array<string, string>, body: string}>
     */
    public function requests(): array
    {
        $this->stop();
        $requests = [];
        while (false !== $line = fgets($this->log)) {
            [$head, $body] = explode("\r\n\r\n", (string) base64_decode($line, true), 2) + ['', ''];
            $lines = explode("\r\n", $head);
            $request = ['line' => array_shift($lines), 'headers' => [], 'body' => $body];
            foreach ($lines as $header) {
                [$name, $value] = explode(':', $header, 2) + ['', ''];
                $request['headers'][strtolower($name)] = trim($value);
            }
            $requests[] = $request;
        }

        return $requests;
    }

    public function stop(): void
    {
        if (!$this->running) {
            return;
        }
        $this->running = false;
        posix_kill($this->process, SIGKILL);
        pcntl_waitpid($this->process, $status);
        if (null !== $this->certificate) {
            putenv('SSL_CERT_FILE');
            unlink($this->certificate);
        }
    }

    /** @param list<string> $responses */
    private static function launch(array $responses, int $delayMs, ?string $certificate): self
    {
        $context = stream_context_create(null === $certificate ? [] : ['ssl' => ['local_cert' => $certificate]]);
        $server = stream_socket_server(address: 'tcp://127.0.0.1:0', context: $context);
        $pipe = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $process = pcntl_fork();
        if (false === $server || false === $pipe || -1 === $process) {
            throw new \RuntimeException('The test could not start a server.');
        }
        if (0 === $process) {
            pcntl_alarm(self::SECONDS);
            self::serve(server: $server, log: $pipe[1], responses: $responses, delayMs: $delayMs, tls: null !== $certificate);
            // Not exit(): the parent, which is PHPUnit, has destructors and shutdown functions in here.
            posix_kill(posix_getpid(), SIGKILL);
        }
        $port = substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
        fclose($server);
        fclose($pipe[1]);

        return new self(process: $process, log: $pipe[0], url: null === $certificate ? "http://127.0.0.1:{$port}/v1" : "https://localhost:{$port}/v1", certificate: $certificate);
    }

    /**
     * @param resource $server
     * @param resource $log
     * @param list<string> $responses
     */
    private static function serve(mixed $server, mixed $log, array $responses, int $delayMs, bool $tls): void
    {
        while (false !== $client = @stream_socket_accept($server, self::SECONDS)) {
            if ($tls && true !== @stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER)) {
                fclose($client);
                continue;
            }
            // First the log and then the response, so that no request is missing when the test asks.
            fwrite($log, base64_encode(self::received($client)) . "\n");
            usleep($delayMs * 1_000);
            @fwrite($client, array_shift($responses) ?? '');
            fclose($client);
        }
    }

    /** @param resource $client */
    private static function received(mixed $client): string
    {
        $request = '';
        while (!str_ends_with($request, "\r\n\r\n") && false !== $line = fgets($client)) {
            $request .= $line;
        }
        $length = 1 === preg_match('/^Content-Length: (\d+)\r$/im', $request, $match) ? (int) $match[1] : 0;

        return $request . ($length > 0 ? (string) stream_get_contents($client, $length) : '');
    }

    private static function certificate(): string
    {
        $file = tempnam(sys_get_temp_dir(), 'kc-ai-platform-');
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        if (false === $file || false === $key) {
            throw new \RuntimeException('The test could not make a key for its server.');
        }
        $signer = $key; // the next call may write to its argument
        $request = openssl_csr_new(['commonName' => 'localhost'], $signer);
        $certificate = $request instanceof \OpenSSLCertificateSigningRequest ? openssl_csr_sign($request, null, $key, 1) : false;
        if (false === $certificate || !openssl_x509_export($certificate, $public) || !openssl_pkey_export($key, $private)) {
            throw new \RuntimeException('The test could not make a certificate for its server.');
        }
        \assert(\is_string($public) && \is_string($private));
        file_put_contents($file, $public . $private);

        return $file;
    }
}
