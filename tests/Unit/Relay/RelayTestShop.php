<?php

declare(strict_types=1);

namespace AxitraceShopware6\Tests\Unit\Relay;

use AxitraceShopware6\Config\AxitraceCrypto;
use AxitraceShopware6\Config\PluginConfig;
use AxitraceShopware6\HttpClient\IngestionApiClient;
use AxitraceShopware6\Relay\ShopwareRelayAdapter;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\AbstractLogger;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;

/**
 * A Sales Channel with an in-memory system_config, a mock ingestion and the
 * relay wired against them.
 */
final class RelayTestShop extends AbstractLogger
{
    public const PK = 'pk_live_0123456789abcdef0123456789abcdef';
    public const SK = 'sk_live_abcdefghijklmnop1234';
    public const CHANNEL = '0191d3d2c1ce7a2ba9d1f2f2c8b1a0ff';

    /** @var array<string, mixed> key "<key>|<channel>" */
    public array $stored = [];

    /** @var list<array{string, string}> level, message */
    public array $logs = [];

    public readonly MockClock $clock;
    public readonly PluginConfig $config;

    /**
     * @param SystemConfigService&MockObject $service a fresh mock from the test
     */
    public function __construct(SystemConfigService&MockObject $service)
    {
        $this->clock = new MockClock('2026-11-24 12:00:00 UTC');
        $service->method('get')->willReturnCallback(fn (string $key, ?string $channel = null): mixed => $this->stored[$key . '|' . $channel] ?? $this->stored[$key . '|'] ?? null);
        $service->method('set')->willReturnCallback(function (string $key, mixed $value, ?string $channel = null): void {
            $this->stored[$key . '|' . $channel] = $value;
        });
        $this->config = new PluginConfig($service, new AxitraceCrypto('secret'), $this);
    }

    /** Public key, secret key and relay credentials: the relay is on. */
    public function configured(): void
    {
        $this->stored['AxitraceShopware6.config.publicKey|'] = self::PK;
        $this->stored['AxitraceShopware6.config.secretKey|'] = self::SK;
        $this->config->ensureRelayCredentials();
    }

    public function adapter(MockHttpClient $http): ShopwareRelayAdapter
    {
        return (new ShopwareRelayAdapter($this->config, $http, new ArrayAdapter(), $this, $this->clock, new IngestionApiClient($http, $this)))
            ->forSalesChannel(self::CHANNEL);
    }

    public function log($level, \Stringable|string $message, array $context = []): void
    {
        $this->logs[] = [(string) $level, (string) $message];
    }
}
