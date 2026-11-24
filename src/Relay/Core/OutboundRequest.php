<?php

declare(strict_types=1);

namespace AxitraceShopware6\Relay\Core;

/** The request the relay sends to ingestion. Headers: name => value. */
final class OutboundRequest
{
    public const CONNECT_TIMEOUT_MS = 1000;
    public const TOTAL_TIMEOUT_MS = 2000;

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly string $method,
        public readonly string $url,
        public readonly array $headers,
        public readonly string $body,
    ) {
    }
}
