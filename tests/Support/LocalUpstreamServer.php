<?php

namespace Restruct\Silverstripe\VideoConsentGate\Tests\Support;

/**
 * Starts the local upstream (`php -S 127.0.0.2:<port>` with tests/fixtures/upstream-router.php) for a test class,
 * logs every hit, and skips the class when the server cannot be started (no ext-curl, cannot bind 127.0.0.2).
 */
trait LocalUpstreamServer
{
    /** @var resource|null */
    private static $server = null;

    private static int $port = 0;

    private static string $hitLog = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (!function_exists('curl_init') || !function_exists('proc_open')) {
            return;
        }
        self::$hitLog = tempnam(sys_get_temp_dir(), 'vcg-hits');
        $router = dirname(__DIR__) . '/fixtures/upstream-router.php';
        for ($try = 0; $try < 5 && !self::$server; $try++) {
            $port = random_int(20000, 40000);
            # Several workers: the dripping response must not block the requests of the tests after it
            $env = array_merge(getenv(), ['VCG_HIT_LOG' => self::$hitLog, 'PHP_CLI_SERVER_WORKERS' => '4']);
            $proc = proc_open(
                [PHP_BINARY, '-S', "127.0.0.2:$port", $router],
                [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
                $pipes,
                null,
                $env
            );
            if (!is_resource($proc)) {
                continue;
            }
            for ($i = 0; $i < 50; $i++) {
                $sock = @fsockopen('127.0.0.2', $port, $errno, $errstr, 0.1);
                if ($sock) {
                    fclose($sock);
                    self::$server = $proc;
                    self::$port = $port;
                    break;
                }
                usleep(50000);
            }
            if (!self::$server) {
                proc_terminate($proc);
            }
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server) {
            proc_terminate(self::$server);
            self::$server = null;
        }
        if (self::$hitLog && is_file(self::$hitLog)) {
            unlink(self::$hitLog);
        }
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (!self::$server) {
            $this->markTestSkipped('Cannot start php -S on 127.0.0.2 (or ext-curl missing)');
        }
        file_put_contents(self::$hitLog, '');
    }

    private function transport(): PlainHttpCurlTransport
    {
        return new PlainHttpCurlTransport(self::$port);
    }

    /** @return string[] */
    private static function hits(): array
    {
        return array_values(array_filter(explode("\n", (string) file_get_contents(self::$hitLog))));
    }
}
