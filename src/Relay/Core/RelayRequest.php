<?php

declare(strict_types=1);

namespace AxitraceShopware6\Relay\Core;

/**
 * One browser request that carried the store's relay query parameter, as the
 * platform adapter read it. Header names are lower-case. Nothing here is trusted:
 * the op is allow-listed, the method checked per op (A15), and only the headers
 * and cookies the forwarder and the cookie keeper allow-list are ever used.
 */
final class RelayRequest
{
    /** Bodies above this are refused (ingestion's own proxy body limit is 1 MiB). */
    public const MAX_BODY_BYTES = 1048576;

    /**
     * @param array<string, string> $query   the request's query parameters
     * @param array<string, string> $headers lower-case header name => value
     * @param array<string, string> $cookies cookie name => value (already URL-decoded, as PHP does)
     */
    public function __construct(
        public readonly string $rawOp,
        public readonly string $method,
        public readonly array $query,
        public readonly array $headers,
        public readonly array $cookies,
        public readonly string $body,
        public readonly string $clientIp,
        public readonly bool $secure,
    ) {
    }

    /** The allow-listed op, or null for anything else. */
    public function op(): ?RelayOp
    {
        return RelayOp::tryFrom($this->rawOp);
    }

    /**
     * Null when the request may be served, otherwise the refusal: 400 for an
     * unknown op, 405 for the wrong method, 413 for an oversized body.
     */
    public function refusal(): ?RelayResponse
    {
        $op = $this->op();
        if ($op === null) {
            return RelayResponse::error(400, 'unknown_op');
        }
        if (strtoupper($this->method) !== $op->method()) {
            return RelayResponse::error(405, 'method_not_allowed')->withHeaders([['Allow', $op->method()]]);
        }
        if (\strlen($this->body) > self::MAX_BODY_BYTES) {
            return RelayResponse::error(413, 'body_too_large');
        }

        return null;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function cookie(string $name): ?string
    {
        return $this->cookies[$name] ?? null;
    }
}
