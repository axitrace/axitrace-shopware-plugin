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
     * Marks an answer the relay made itself (never one it forwarded from ingestion): the web SDK
     * treats any non-2xx carrying it as a transport failure and tries the next chain entry, so
     * a relay refusal (unknown op, relay off, ingestion unreachable) is never mistaken for an
     * ingestion validation answer. Neutral name: no tracking stem a filter list could match.
     */
    public const OWN_ANSWER_HEADER = 'X-Axi-R';

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body,
    ) {
    }

    /** A JSON error answer of the relay itself that never echoes request input. */
    public static function error(int $status, string $code): self
    {
        return new self($status, [
            ['Content-Type', 'application/json; charset=utf-8'],
            ['Cache-Control', 'no-store'],
            [self::OWN_ANSWER_HEADER, '1'],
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
