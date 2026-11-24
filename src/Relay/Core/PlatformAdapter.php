<?php

declare(strict_types=1);

namespace AxitraceShopware6\Relay\Core;

/**
 * Everything the relay core needs from the shop platform (WordPress, PrestaShop,
 * Shopware, Magento). The core itself reads no superglobal, no clock, no random
 * source and does no I/O of its own.
 */
interface PlatformAdapter
{
    /** The relay configuration of the current store. */
    public function relayConfig(): RelayConfig;

    /** Stored relay credentials, or null when none (or malformed ones) are stored. */
    public function loadCredentials(): ?RelayCredentials;

    public function saveCredentials(RelayCredentials $credentials): void;

    /** Cryptographically secure random bytes. */
    public function randomBytes(int $length): string;

    /**
     * Sends one request to ingestion with OutboundRequest::CONNECT_TIMEOUT_MS and
     * TOTAL_TIMEOUT_MS, without following redirects.
     *
     * @throws RelayTransportException when no HTTP answer arrived
     */
    public function send(OutboundRequest $request): OutboundResponse;

    public function cacheGet(string $key): ?string;

    public function cacheSet(string $key, string $value, int $ttlSeconds): void;

    /** Unix time in seconds. */
    public function now(): int;

    /** Records a relay failure where the merchant sees it (platform log). */
    public function logFailure(string $message): void;

    /** Sends the answer and ends the request: nothing of the shop runs after it. */
    public function emit(RelayResponse $response): never;
}
