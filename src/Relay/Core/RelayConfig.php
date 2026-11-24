<?php

declare(strict_types=1);

namespace AxitraceShopware6\Relay\Core;

/**
 * What the relay needs from the store's configuration. `ingestionBase` is the
 * configured AxiTrace ingestion origin (https://stat.axitrace.com, or a local
 * developer override): the only host the relay ever forwards to, never anything
 * derived from the request (security rule 4.1). An empty relay key means the
 * relay is off.
 */
final class RelayConfig
{
    public function __construct(
        public readonly string $publicKey,
        public readonly string $relayKey,
        public readonly string $ingestionBase,
        public readonly string $libraryFile,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->publicKey !== '' && RelayCredentials::isWellFormedKey($this->relayKey) && $this->ingestionBase !== '';
    }
}
