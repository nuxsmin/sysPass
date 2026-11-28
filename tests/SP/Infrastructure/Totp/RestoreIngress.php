<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Tests\Infrastructure\Totp;

use Klein\Response;
use PHPUnit\Framework\Assert;
use SP\Core\Context\Session;

/** A separate loopback HTTPS ingress for the offline restore exercise. */
final class RestoreIngress
{
    private string $operator;
    private string $address;
    /** @var resource */
    private $process;
    /** @var list<resource> */
    private array $pipes;

    public function __construct(private readonly string $phaseFile)
    {
        $this->setPhase('closed');
        $this->createCertificate();
        $this->operator = bin2hex(random_bytes(16));
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/RestoreIngressWorker.inc', $phaseFile],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        Assert::assertIsResource($process);
        $this->process = $process;
        $this->pipes = $pipes;
        stream_set_timeout($pipes[1], 5);
        stream_set_blocking($pipes[2], false);
        fwrite($pipes[0], $this->operator . "\n");
        $this->address = trim((string)fgets($pipes[1]));
        if ($this->address === '') {
            $this->close();
            Assert::fail('The isolated restore ingress did not start');
        }
    }

    public function setPhase(string $phase): void
    {
        Assert::assertNotFalse(file_put_contents($this->phaseFile, $phase));
    }

    /**
     * @param callable(string, ?array): array{Session, Response} $dispatch
     * @return array{Session, Response}|int
     */
    public function request(string $route, ?array $form, bool $asOperator, ?callable $dispatch = null): array|int
    {
        $tls = stream_context_create(['ssl' => [
            'cafile' => $this->phaseFile . '.pem',
            'peer_name' => 'localhost',
            'verify_peer' => true,
        ]]);
        $client = stream_socket_client('tls://' . $this->address, timeout: 5, context: $tls);
        Assert::assertIsResource($client);
        stream_set_timeout($client, 5);
        try {
            $packet = json_encode([$route, $form, session_id()], JSON_THROW_ON_ERROR);
            $headers = "POST /dispatch HTTP/1.0\r\nContent-Length: " . strlen($packet) . "\r\n"
                . ($asOperator ? 'X-Test-Operator: ' . $this->operator . "\r\n" : '');
            fwrite($client, $headers . "\r\n" . $packet);
            [$reply, $forward, $errors] = $this->pipes;
            if ($dispatch === null) {
                return $this->status($client);
            }

            $forwarded = fgets($forward);
            Assert::assertIsString($forwarded, 'Ingress did not forward an authorized request. ' . stream_get_contents($errors));
            [$forwardedRoute, $forwardedForm, $sessionId] = json_decode($forwarded, true, flags: JSON_THROW_ON_ERROR);
            session_id($sessionId);
            try {
                $result = $dispatch($forwardedRoute, $forwardedForm);
            } finally {
                fwrite($reply, (string)($result[1]->code() ?? 500) . "\n");
            }
            Assert::assertSame((int)$result[1]->code(), $this->status($client));

            return $result;
        } finally {
            fclose($client);
        }
    }

    /** @param resource $client */
    private function status($client): int
    {
        $line = fgets($client);
        Assert::assertIsString($line, 'Ingress did not return an HTTP response');
        Assert::assertMatchesRegularExpression('/\AHTTP\/1\.0 [0-9]{3} /', $line);

        return (int)explode(' ', $line)[1];
    }

    public function close(): void
    {
        proc_terminate($this->process);
        foreach ($this->pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($this->process);
        unlink($this->phaseFile);
        unlink($this->phaseFile . '.pem');
    }

    private function createCertificate(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        Assert::assertNotFalse($key);
        $csr = openssl_csr_new(['commonName' => 'localhost'], $key, ['digest_alg' => 'sha256']);
        Assert::assertNotFalse($csr);
        $certificate = openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']);
        Assert::assertNotFalse($certificate);
        Assert::assertTrue(openssl_x509_export($certificate, $publicPem));
        Assert::assertTrue(openssl_pkey_export($key, $privatePem));
        $path = $this->phaseFile . '.pem';
        Assert::assertNotFalse(file_put_contents($path, $publicPem . $privatePem));
        Assert::assertTrue(chmod($path, 0600));
    }
}
