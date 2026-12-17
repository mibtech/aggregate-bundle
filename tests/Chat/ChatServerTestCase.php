<?php

namespace Mibtech\FoundryBundle\Tests\Chat;

use Doctrine\DBAL\Connection;
use Mibtech\FoundryBundle\Tests\Api\FoundryApiTestCase;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The server and the worker run in their own processes: a turn's response stays open until the
 * worker has written the answer, so the test's process can run neither of them.
 */
abstract class ChatServerTestCase extends FoundryApiTestCase
{
    protected HttpClientInterface $http;

    /** @var list<resource> */
    private array $processes = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::console(['command' => 'messenger:setup-transports']);
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);
        $connection->executeStatement('DELETE FROM messenger_messages');

        $root = \dirname(__DIR__, 2);
        $port = self::freePort();
        $this->start(['php', '-S', '127.0.0.1:'.$port, $root.'/tests/Fixtures/public/index.php'], ['PHP_CLI_SERVER_WORKERS' => '4'], 'server');
        $this->start(['php', $root.'/tests/Fixtures/bin/console', 'messenger:consume', 'chat', '--time-limit=60', '--sleep=0.05'], [], 'worker');
        $this->http = HttpClient::create(['base_uri' => 'http://127.0.0.1:'.$port, 'timeout' => 30]);
        self::waitForPort($port);
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            proc_terminate($process);
            proc_close($process);
        }
        $this->processes = [];
        parent::tearDown();
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers
     */
    protected function request(string $method, string $path, string $user, ?array $body = null, array $headers = []): ResponseInterface
    {
        return $this->http->request($method, $path, [
            'headers' => $headers + ['X-User' => $user, 'Accept' => 'text/event-stream', 'Content-Type' => 'application/ld+json'],
            'body' => null === $body ? '' : json_encode($body, \JSON_THROW_ON_ERROR),
        ]);
    }

    protected function reader(ResponseInterface $response): SseReader
    {
        return new SseReader($this->http, $response);
    }

    /**
     * @param list<string>          $command
     * @param array<string, string> $env
     */
    private function start(array $command, array $env, string $log): void
    {
        $file = \dirname(__DIR__).'/Fixtures/var/log/'.$log.'.log';
        @mkdir(\dirname($file), recursive: true);
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $file, 'a'], 2 => ['file', $file, 'a']], $pipes, env_vars: $env + getenv());
        \assert(\is_resource($process));
        $this->processes[] = $process;
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        \assert(\is_resource($socket));
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    private static function waitForPort(int $port): void
    {
        for ($try = 0; $try < 100; ++$try) {
            $connection = @fsockopen('127.0.0.1', $port);
            if (false !== $connection) {
                fclose($connection);

                return;
            }
            usleep(50_000);
        }
        self::fail('The test server did not start.');
    }
}
