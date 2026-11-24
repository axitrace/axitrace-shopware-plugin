<?php

declare(strict_types=1);

namespace AxitraceShopware6\Tests\Unit\Relay;

use AxitraceShopware6\Relay\Core\SelfThrottle;
use AxitraceShopware6\Relay\ShopwareRelayAdapter;
use PHPUnit\Framework\TestCase;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpClient\MockHttpClient;

/**
 * Credentials, the on/off rule and the platform cache of the Shopware relay.
 */
final class ShopwareRelayAdapterTest extends TestCase
{
    private RelayTestShop $shop;

    protected function setUp(): void
    {
        $this->shop = new RelayTestShop($this->createMock(SystemConfigService::class));
    }

    public function testCredentialsAreGeneratedOnceAndKept(): void
    {
        self::assertNull($this->shop->config->getRelayCredentials());

        $first = $this->shop->config->ensureRelayCredentials();
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $first->key);
        self::assertSame($first->key, $this->shop->stored['AxitraceShopware6.runtime.relayKey|']);
        self::assertEquals($first, $this->shop->config->ensureRelayCredentials(), 'stored credentials are kept');

        $this->shop->stored['AxitraceShopware6.runtime.relayParam|'] = 'not-a-pool-name';
        self::assertNull($this->shop->config->getRelayCredentials(), 'malformed credentials count as none');
    }

    public function testTheRelayIsOnOnlyWithPublicKeySecretKeyAndCredentials(): void
    {
        $adapter = $this->shop->adapter(new MockHttpClient());
        self::assertFalse($adapter->relayConfig()->isEnabled());

        $this->shop->configured();
        $config = $adapter->relayConfig();
        self::assertTrue($config->isEnabled());
        self::assertSame(RelayTestShop::PK, $config->publicKey);
        self::assertSame('https://stat.axitrace.com', $config->ingestionBase, 'the ingestion host of the server-side events, never the tracking domain');

        unset($this->shop->stored['AxitraceShopware6.config.secretKey|']);
        self::assertFalse($adapter->relayConfig()->isEnabled());
    }

    public function testTheThrottleStateLivesInThePlatformCache(): void
    {
        $adapter = $this->shop->adapter(new MockHttpClient());
        $throttle = new SelfThrottle($adapter);
        for ($i = 0; $i < SelfThrottle::FAILURE_LIMIT; ++$i) {
            $throttle->recordFailure();
        }

        self::assertTrue((new SelfThrottle($adapter))->isThrottled());
        $this->shop->clock->modify('+' . (SelfThrottle::WINDOW_SECONDS + 1) . ' seconds');
        self::assertFalse((new SelfThrottle($adapter))->isThrottled());
    }

    public function testTheLibraryIsTheReleaseBundlePath(): void
    {
        self::assertStringEndsWith('/src/' . ShopwareRelayAdapter::LIBRARY_RELATIVE_PATH, ShopwareRelayAdapter::libraryFile());
        self::assertSame(is_file(ShopwareRelayAdapter::libraryFile()), ShopwareRelayAdapter::isLibraryBundled());
    }
}
