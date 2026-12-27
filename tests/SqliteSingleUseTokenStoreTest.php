<?php
declare(strict_types=1);

namespace MonkeysLegion\Router\Tests;

use MonkeysLegion\Router\SignedUrl\SqliteSingleUseTokenStore;
use MonkeysLegion\Router\SignedUrlGenerator;
use MonkeysLegion\Router\UrlGenerator;
use PDO;
use PHPUnit\Framework\TestCase;

final class SqliteSingleUseTokenStoreTest extends TestCase
{
    private ?string $directory = null;
    private string $databasePath;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('pdo_sqlite is required for the SQLite store.');
        }
        $directory = sys_get_temp_dir() . '/ml-signed-url-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory, 0700));
        $this->directory = $directory;
        $this->databasePath = $directory . '/tokens.sqlite';
    }

    protected function tearDown(): void
    {
        if ($this->directory !== null) {
            foreach (glob($this->directory . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($this->directory);
        }
    }

    public function testRedemptionIsSharedAndReplayIsRejectedAcrossConnections(): void
    {
        $issuer = $this->generator();
        $first = $issuer->generateSingleUse('redeem', 60);
        $second = $issuer->generateSingleUse('redeem', 60);
        self::assertNotSame($first, $second);
        unset($issuer);

        self::assertFalse($this->generator()->validate($first));
        self::assertTrue($this->generator()->consumeSingleUse($first));
        self::assertFalse($this->generator()->consumeSingleUse($first));
        self::assertTrue($this->generator()->consumeSingleUse($second));
        self::assertFalse($this->generator()->consumeSingleUse($second));
    }

    public function testStoreRequiresLiveMatchingTokensAndCanPruneExpiredRows(): void
    {
        $store = new SqliteSingleUseTokenStore($this->databasePath);
        $expiry = time() + 60;
        $token = hash('sha256', 'test token');
        self::assertFalse($store->consume($token, $expiry));
        self::assertFalse($store->register($token, time()));
        self::assertTrue($store->register($token, $expiry));
        self::assertFalse($store->register($token, $expiry + 60));
        self::assertFalse($store->consume($token, $expiry + 60));

        // Seed an already expired record instead of waiting on a real TTL.
        $db = new PDO('sqlite:' . $this->databasePath);
        $statement = $db->prepare('INSERT INTO ml_signed_url_tokens VALUES (?, 1)');
        $expired = hash('sha256', 'expired token');
        $statement->execute([$expired]);
        self::assertFalse($store->consume($expired, 1));
        self::assertSame(1, $store->pruneExpired());
        self::assertSame(0, $store->pruneExpired());
        self::assertTrue($store->consume($token, $expiry));
    }

    public function testCompetingProcessesHaveExactlyOneWinner(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is required for the cross-process test.');
        }
        $expiry = time() + 60;
        $token = hash('sha256', 'contended token');
        $store = new SqliteSingleUseTokenStore($this->databasePath);
        self::assertTrue($store->register($token, $expiry));

        $code = <<<'PHP'
            require $argv[1];
            require $argv[2];
            $store = new \MonkeysLegion\Router\SignedUrl\SqliteSingleUseTokenStore($argv[3]);
            echo "ready\n";
            if (fgets(STDIN) !== "go\n") {
                exit(2);
            }
            echo $store->consume($argv[4], (int) $argv[5]) ? 'won' : 'lost';
            PHP;
        $src = dirname(__DIR__) . '/src/SignedUrl';
        $processes = [];
        try {
            for ($i = 0; $i < 3; ++$i) {
                $process = proc_open([
                    PHP_BINARY, '-r', $code, $src . '/SingleUseTokenStoreInterface.php',
                    $src . '/SqliteSingleUseTokenStore.php', $this->databasePath, $token, (string) $expiry,
                ], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
                self::assertIsResource($process);
                $processes[] = [$process, $pipes];
                stream_set_timeout($pipes[1], 10);
                self::assertSame("ready\n", fgets($pipes[1]));
            }
            foreach ($processes as [, $pipes]) {
                fwrite($pipes[0], "go\n");
            }
            $results = [];
            foreach ($processes as [, $pipes]) {
                $results[] = stream_get_contents($pipes[1]);
            }
            sort($results);
            self::assertSame(['lost', 'lost', 'won'], $results);
            self::assertFalse($store->consume($token, $expiry));
        } finally {
            foreach ($processes as [$process, $pipes]) {
                foreach ($pipes as $pipe) {
                    fclose($pipe);
                }
                proc_close($process);
            }
        }
    }

    private function generator(): SignedUrlGenerator
    {
        $urls = new UrlGenerator();
        $urls->register('redeem', '/redeem', ['GET'], []);
        return new SignedUrlGenerator($urls, 'this-is-a-secret-key-1234', new SqliteSingleUseTokenStore($this->databasePath));
    }
}
