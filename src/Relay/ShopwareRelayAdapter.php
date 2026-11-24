<?php

declare(strict_types=1);

namespace AxitraceShopware6\Relay;

use AxitraceShopware6\Config\PluginConfig;
use AxitraceShopware6\HttpClient\IngestionApiClient;
use AxitraceShopware6\Relay\Core\OutboundRequest;
use AxitraceShopware6\Relay\Core\OutboundResponse;
use AxitraceShopware6\Relay\Core\PlatformAdapter;
use AxitraceShopware6\Relay\Core\RelayConfig;
use AxitraceShopware6\Relay\Core\RelayCredentials;
use AxitraceShopware6\Relay\Core\RelayResponse;
use AxitraceShopware6\Relay\Core\RelayTransportException;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The shop-domain relay on Shopware (ad-blocker plan T18, decision D9): what the
 * shared relay core needs from the platform, for one Sales Channel.
 *
 * The relay is on only with the channel's public key, its secret key (the relay
 * key reaches AxiTrace only in a secret-key claim) and stored relay credentials;
 * otherwise a relay request is answered 404 by the core. It forwards only to the
 * ingestion base the server-side events use (IngestionApiClient::baseUrl():
 * stat.axitrace.com unless AXITRACE_API_BASE_URL passes its SSRF checks), never to
 * the merchant's tracking domain or anything from the request.
 */
final class ShopwareRelayAdapter implements PlatformAdapter
{
    /** Where the release ZIP puts the SDK build (scripts/build-zip.sh), below src/. */
    public const LIBRARY_RELATIVE_PATH = 'Resources/relay/sdk.min.js';

    private const CACHE_PREFIX = 'axitrace_relay_';

    public function __construct(
        private readonly PluginConfig $config,
        private readonly HttpClientInterface $httpClient,
        private readonly CacheItemPoolInterface $cache,
        private readonly LoggerInterface $logger,
        private readonly ClockInterface $clock,
        private readonly IngestionApiClient $ingestion,
        private readonly ?string $salesChannelId = null,
    ) {
    }

    /** The same adapter for the Sales Channel a request was routed to. */
    public function forSalesChannel(string $salesChannelId): self
    {
        return new self($this->config, $this->httpClient, $this->cache, $this->logger, $this->clock, $this->ingestion, $salesChannelId);
    }

    /** The bundled SDK build of this plugin copy. */
    public static function libraryFile(): string
    {
        return \dirname(__DIR__) . '/' . self::LIBRARY_RELATIVE_PATH;
    }

    public static function isLibraryBundled(): bool
    {
        return is_file(self::libraryFile());
    }

    public function relayConfig(): RelayConfig
    {
        $credentials = $this->config->getRelayCredentials();
        $publicKey = $this->config->getPublicKey($this->salesChannelId);
        $enabled = $credentials !== null && $publicKey !== '' && $this->config->getSecretKey($this->salesChannelId) !== '';

        return new RelayConfig(
            $publicKey,
            $enabled ? $credentials->key : '',
            $this->ingestion->baseUrl(),
            self::libraryFile(),
        );
    }

    public function loadCredentials(): ?RelayCredentials
    {
        return $this->config->getRelayCredentials();
    }

    public function saveCredentials(RelayCredentials $credentials): void
    {
        $this->config->setRelayCredentials($credentials);
    }

    public function randomBytes(int $length): string
    {
        return random_bytes(max(1, $length));
    }

    public function send(OutboundRequest $request): OutboundResponse
    {
        $options = [
            'headers'       => $request->headers,
            'timeout'       => OutboundRequest::CONNECT_TIMEOUT_MS / 1000,
            'max_duration'  => OutboundRequest::TOTAL_TIMEOUT_MS / 1000,
            'max_redirects' => 0,
        ];
        if ($request->method !== 'GET') {
            $options['body'] = $request->body;
        }

        try {
            $response = $this->httpClient->request($request->method, $request->url, $options);
            $status = $response->getStatusCode();
            $headers = [];
            foreach ($response->getHeaders(false) as $name => $values) {
                $headers[strtolower($name)] = (string) ($values[0] ?? '');
            }
            $body = $response->getContent(false);
        } catch (ExceptionInterface $e) {
            throw new RelayTransportException($e::class . ': ' . $e->getMessage(), 0, $e);
        }

        return new OutboundResponse($status, $headers, $body);
    }

    public function cacheGet(string $key): ?string
    {
        $item = $this->cache->getItem(self::cacheKey($key));
        $value = $item->isHit() ? $item->get() : null;

        return \is_string($value) ? $value : null;
    }

    public function cacheSet(string $key, string $value, int $ttlSeconds): void
    {
        $item = $this->cache->getItem(self::cacheKey($key));
        $item->set($value);
        $item->expiresAfter($ttlSeconds);
        $this->cache->save($item);
    }

    public function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }

    public function logFailure(string $message): void
    {
        $this->logger->error($message);
    }

    /**
     * Outside the kernel only: ShopwareRelaySubscriber answers through the kernel
     * with toResponse(), so Shopware's own response listeners still run.
     */
    public function emit(RelayResponse $response): never
    {
        self::toResponse($response)->send();
        exit;
    }

    /** The relay answer as a Symfony response (several Set-Cookie lines kept). */
    public static function toResponse(RelayResponse $relay): Response
    {
        $response = new Response($relay->body, $relay->status);
        $response->headers->set('X-Robots-Tag', 'noindex');
        foreach ($relay->headers as [$name, $value]) {
            $response->headers->set($name, $value, strcasecmp($name, 'Set-Cookie') !== 0);
        }

        return $response;
    }

    private static function cacheKey(string $key): string
    {
        return self::CACHE_PREFIX . hash('sha256', $key);
    }
}
