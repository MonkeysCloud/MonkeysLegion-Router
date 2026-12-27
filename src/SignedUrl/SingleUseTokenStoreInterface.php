<?php
declare(strict_types=1);

namespace MonkeysLegion\Router\SignedUrl;

use RuntimeException;

/**
 * Shared, atomic storage for issued signed URL tokens. Token IDs are opaque
 * SHA-256 hex digests generated anew per issuance, never reissued or restored.
 * Expiration is an exclusive Unix timestamp in seconds. Use the same store
 * across all issuers and redeemers that must share redemption state.
 *
 * Implementations must not fall back to a non-atomic read/delete sequence or
 * treat a cache miss as an unused token. Consumed state must not be rolled back
 * by another transaction or resurrected by a stale replica or backup.
 */
interface SingleUseTokenStoreInterface
{
    /**
     * Insert a live token only if absent. True means registration committed.
     *
     * @throws RuntimeException if the storage operation fails
     */
    public function register(string $tokenId, int $expiresAt): bool;

    /**
     * Remove exactly the matching live token (ID and expiry) in one atomic
     * operation. True means the removal committed and no competing caller can
     * redeem it. Missing, expired, or already consumed tokens return false.
     *
     * @throws RuntimeException if the storage operation fails
     */
    public function consume(string $tokenId, int $expiresAt): bool;
}
