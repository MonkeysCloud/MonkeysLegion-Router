<?php
declare(strict_types=1);

namespace MonkeysLegion\Router\Tests;

use InvalidArgumentException;
use LogicException;
use MonkeysLegion\Router\SignedUrl\SingleUseTokenStoreInterface;
use MonkeysLegion\Router\SignedUrlGenerator;
use MonkeysLegion\Router\UrlGenerator;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SingleUseSignedUrlTest extends TestCase
{
    private const SECRET = 'this-is-a-secret-key-1234';

    public function testLegacySignaturesRemainReusableAndNeverConsultTheStore(): void
    {
        $store = $this->createMock(SingleUseTokenStoreInterface::class);
        $store->expects(self::never())->method('register');
        $store->expects(self::never())->method('consume');
        $signed = $this->generator($store);
        $url = $signed->generate('redeem', ['id' => 42, 'next' => 'somewhere else']);
        $unsigned = '/redeem/42?next=somewhere+else';

        self::assertSame($unsigned . '&signature=' . hash_hmac('sha256', $unsigned, self::SECRET), $url);
        self::assertTrue($signed->validate($url));
        self::assertTrue($signed->validate($url));
        self::assertFalse($signed->consumeSingleUse($url));
    }

    public function testInspectionAndTamperingDoNotConsumeTheToken(): void
    {
        $store = $this->createMock(SingleUseTokenStoreInterface::class);
        $registration = [];
        $store->expects(self::once())->method('register')->willReturnCallback(
            static function (string $tokenId, int $expiresAt) use (&$registration): bool {
                $registration = [$tokenId, $expiresAt];
                return true;
            },
        );
        $store->expects(self::once())->method('consume')->willReturnCallback(
            static function (string $tokenId, int $expiresAt) use (&$registration): bool {
                self::assertSame($registration, [$tokenId, $expiresAt]);
                return true;
            },
        );
        $signed = $this->generator($store);
        $url = $signed->generateSingleUse('redeem', 60, ['id' => 42, 'next' => 'somewhere else'], 'https://example.org:8443');
        self::assertStringStartsWith('https://example.org:8443/redeem/42?next=somewhere+else&expires=', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        self::assertSame(hash('sha256', $query['signature']), $registration[0]);

        self::assertFalse($signed->validate($url));
        self::assertFalse($this->generator()->validate($url));
        self::assertFalse($this->generator()->consumeSingleUse($url));
        self::assertFalse($signed->consumeSingleUse(str_replace('example.org', 'example.net', $url)));
        self::assertFalse($signed->consumeSingleUse(str_replace('/42?', '/43?', $url)));
        self::assertFalse($signed->consumeSingleUse(str_replace('somewhere+else', 'somewhere%20else', $url)));
        self::assertFalse($signed->consumeSingleUse(str_replace('expires=' . $query['expires'], 'expires=9999999999', $url)));
        $withoutNonce = str_replace('&_ml_single_use=' . $query['_ml_single_use'], '', $url);
        self::assertFalse($signed->validate($withoutNonce));
        self::assertFalse($signed->consumeSingleUse($withoutNonce));
        self::assertFalse($signed->consumeSingleUse($url . '&signature=' . $query['signature']));
        self::assertFalse($signed->consumeSingleUse($url . '#fragment'));
        self::assertTrue($signed->consumeSingleUse($url));
    }

    public function testExpiredAndMalformedUrlsAreRejectedWithoutConsultingTheStore(): void
    {
        $store = $this->createMock(SingleUseTokenStoreInterface::class);
        $store->expects(self::never())->method('consume');
        $signed = $this->generator($store);
        $unsigned = '/redeem/42?expires=1&_ml_single_use=' . str_repeat('a', 32);
        $signature = hash_hmac('sha256', "monkeyslegion.router.single-use.v1\0" . $unsigned, self::SECRET);
        self::assertFalse($signed->consumeSingleUse($unsigned . '&signature=' . $signature));
        self::assertFalse($signed->consumeSingleUse($unsigned . '&signature[]=a'));
        self::assertFalse($signed->validate($unsigned . '&signature[]=a'));
    }

    public function testIssuanceRequiresAStore(): void
    {
        $this->expectException(LogicException::class);
        $this->generator()->generateSingleUse('redeem', 60, ['id' => 42]);
    }

    public function testIssuanceRequiresAPositiveRepresentableTtl(): void
    {
        foreach ([0, -1, PHP_INT_MAX] as $ttl) {
            try {
                $this->generator()->generateSingleUse('redeem', $ttl, ['id' => 42]);
                self::fail('An invalid TTL was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('expiration', $exception->getMessage());
            }
        }
    }

    public function testReservedQueryParametersCannotBeSuppliedByTheCaller(): void
    {
        $store = $this->createMock(SingleUseTokenStoreInterface::class);
        $store->expects(self::never())->method('register');
        $signed = $this->generator($store);
        foreach (['expires', '_ml_single_use', 'signature', 'signature[]', '.ml.single.use'] as $name) {
            try {
                $signed->generateSingleUse('redeem', 60, ['id' => 42, $name => 'override']);
                self::fail('A reserved signing parameter was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('reserved', $exception->getMessage());
            }
        }
    }

    public function testRegistrationFailureDoesNotReturnAUrl(): void
    {
        $store = $this->createMock(SingleUseTokenStoreInterface::class);
        $store->expects(self::once())->method('register')->willReturn(false);

        $this->expectException(RuntimeException::class);
        $this->generator($store)->generateSingleUse('redeem', 60, ['id' => 42]);
    }

    public function testConsumptionFailsClosedOnStorageError(): void
    {
        $store = $this->createMock(SingleUseTokenStoreInterface::class);
        $store->expects(self::once())->method('register')->willReturn(true);
        $store->expects(self::once())->method('consume')->willThrowException(new RuntimeException('store unavailable'));
        $signed = $this->generator($store);

        self::assertFalse($signed->consumeSingleUse($signed->generateSingleUse('redeem', 60, ['id' => 42])));
    }

    private function generator(?SingleUseTokenStoreInterface $store = null): SignedUrlGenerator
    {
        $urls = new UrlGenerator();
        $urls->register('redeem', '/redeem/{id}', ['GET'], ['id']);

        return new SignedUrlGenerator($urls, self::SECRET, singleUseStore: $store);
    }
}
