<?php

declare(strict_types=1);

namespace AxitraceShopware6\Relay\Core;

/**
 * What the relay answers the browser: a status, headers in emit order (a list,
 * so several Set-Cookie lines survive) and a body. The platform adapter emits it
 * and ends the request.
 */
final class RelayResponse
{
    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body,
    ) {
    }

    /** A JSON error answer that never echoes request input. */
    public static function error(int $status, string $code): self
    {
        return new self($status, [
            ['Content-Type', 'application/json; charset=utf-8'],
            ['Cache-Control', 'no-store'],
        ], '{"error":"' . $code . '"}');
    }

    /**
     * The same answer with more headers appended.
     *
     * @param list<array{0: string, 1: string}> $headers
     */
    public function withHeaders(array $headers): self
    {
        return new self($this->status, array_merge($this->headers, $headers), $this->body);
    }

    /** The first value of a header (case-insensitive), or null. */
    public function header(string $name): ?string
    {
        foreach ($this->headers as [$headerName, $value]) {
            if (strcasecmp($headerName, $name) === 0) {
                return $value;
            }
        }

        return null;
    }
}
