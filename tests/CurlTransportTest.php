<?php

declare(strict_types=1);

namespace PdfGigi\Tests;

use PdfGigi\CurlTransport;
use PdfGigi\Exception\ConnectionException;
use PHPUnit\Framework\TestCase;

/**
 * The real transport against a real local server. Every PHP notice during a request, deprecations
 * included, is turned into an exception, so a call that a newer PHP deprecates fails the test.
 */
final class CurlTransportTest extends TestCase
{
    /** @var resource|null */
    private $server = null;
    private int $port = 0;
    private string $router = '';

    protected function setUp(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->port = (int) substr(strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        $this->router = (string) tempnam(sys_get_temp_dir(), 'pdfgigi-router');
        file_put_contents($this->router, '<?php header("X-Request-Id: req_local"); http_response_code(201); echo $_SERVER["REQUEST_METHOD"] . " " . file_get_contents("php://input");');
        $this->server = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$this->port}", $this->router],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
        );
        for ($i = 0; $i < 50; $i++) {
            $probe = @fsockopen('127.0.0.1', $this->port);
            if ($probe !== false) {
                fclose($probe);

                return;
            }
            usleep(100_000);
        }
        self::fail('The local test server did not start.');
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        if ($this->router !== '') {
            unlink($this->router);
        }
    }

    /**
     * Runs $call with every PHP notice turned into an exception. Set here, around the call itself,
     * so it is the innermost handler whatever the test runner installs.
     */
    private static function strictly(callable $call): mixed
    {
        set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
            throw new \ErrorException($message, 0, $level, $file, $line);
        }, E_ALL);
        try {
            return $call();
        } finally {
            restore_error_handler();
        }
    }

    public function testAnswerIsReadWithoutAnyPhpNotice(): void
    {
        $url = "http://127.0.0.1:{$this->port}/v1/render";
        $answer = self::strictly(static fn () => (new CurlTransport())->send('POST', $url, ['Content-Type' => 'application/json'], '{"a":1}', 10.0));

        self::assertSame(201, $answer->status);
        self::assertSame('POST {"a":1}', $answer->body);
        self::assertSame('req_local', $answer->header('x-request-id'));
    }

    public function testUnreachableServerThrowsWithoutAnyPhpNotice(): void
    {
        proc_terminate($this->server);
        proc_close($this->server);
        $this->server = null;

        $this->expectException(ConnectionException::class);
        $url = "http://127.0.0.1:{$this->port}/v1/account";
        self::strictly(static fn () => (new CurlTransport())->send('GET', $url, [], null, 5.0));
    }
}
