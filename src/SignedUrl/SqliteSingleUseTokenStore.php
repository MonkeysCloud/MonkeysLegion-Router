<?php
declare(strict_types=1);

namespace MonkeysLegion\Router\SignedUrl;

use InvalidArgumentException;
use PDO;
use RuntimeException;

/**
 * Atomic store for workers on one host, using a dedicated SQLite database and
 * connection (requires pdo_sqlite with SQLite 3.24+). Use the same persistent file
 * on a local filesystem with SQLite-compatible locking, in a directory only
 * trusted application processes can write. Do not use per-worker copies,
 * network filesystems, or restore snapshots while issued URLs may still be live.
 * Multi-host deployments should supply a shared transactional store instead.
 * Call pruneExpired() periodically to reclaim expired rows for reuse.
 */
final class SqliteSingleUseTokenStore implements SingleUseTokenStoreInterface
{
    private readonly PDO $database;

    public function __construct(string $databasePath)
    {
        if ($databasePath === '' || $databasePath === ':memory:' || str_starts_with($databasePath, 'file:')) {
            throw new InvalidArgumentException('A persistent SQLite database file path is required.');
        }
        if (!extension_loaded('pdo_sqlite')) {
            throw new RuntimeException('The pdo_sqlite extension is required for the SQLite token store.');
        }

        $this->database = new PDO('sqlite:' . $databasePath, options: [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 5,
        ]);
        $this->database->exec('PRAGMA synchronous = FULL');
        $this->database->exec('CREATE TABLE IF NOT EXISTS ml_signed_url_tokens (
            token_id TEXT PRIMARY KEY NOT NULL,
            expires_at INTEGER NOT NULL
        )');
        $this->database->exec('CREATE INDEX IF NOT EXISTS ml_signed_url_tokens_expiry
            ON ml_signed_url_tokens (expires_at)');
    }

    public function register(string $tokenId, int $expiresAt): bool
    {
        $statement = $this->database->prepare("INSERT INTO ml_signed_url_tokens (token_id, expires_at)
            SELECT :id, :expiry WHERE :expiry > CAST(strftime('%s', 'now') AS INTEGER)
            ON CONFLICT (token_id) DO NOTHING");
        $statement->bindValue(':id', $tokenId);
        $statement->bindValue(':expiry', $expiresAt, PDO::PARAM_INT);
        $statement->execute();

        return $statement->rowCount() === 1;
    }

    public function consume(string $tokenId, int $expiresAt): bool
    {
        // A single autocommitted conditional DELETE reports one winner, even
        // across processes. The clock is checked inside the write statement.
        $statement = $this->database->prepare("DELETE FROM ml_signed_url_tokens
            WHERE token_id = :id AND expires_at = :expiry
            AND expires_at > CAST(strftime('%s', 'now') AS INTEGER)");
        $statement->bindValue(':id', $tokenId);
        $statement->bindValue(':expiry', $expiresAt, PDO::PARAM_INT);
        $statement->execute();

        return $statement->rowCount() === 1;
    }

    public function pruneExpired(): int
    {
        return $this->database->exec("DELETE FROM ml_signed_url_tokens
            WHERE expires_at <= CAST(strftime('%s', 'now') AS INTEGER)");
    }
}
