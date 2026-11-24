<?php

declare(strict_types=1);

namespace AxitraceShopware6\Relay\Core;

/** Ingestion's answer as the platform HTTP client received it. Header names lower-case. */
final class OutboundResponse
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body,
    ) {
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
