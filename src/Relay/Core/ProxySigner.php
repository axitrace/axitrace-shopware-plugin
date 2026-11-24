<?php

declare(strict_types=1);

namespace AxitraceShopware6\Relay\Core;

/**
 * axitrace-proxy-v1, the signature ingestion verifies before it trusts the
 * visitor address a relay asserts (ingestion-api/client_ip_auto.go):
 *
 *   signing key = hex(HMAC-SHA256(key, "axitrace-proxy-v1"))
 *   message     = join("\n", [label, public_key, timestamp, ip, method, request_uri, hex(sha256(body))])
 *   signature   = hex(HMAC-SHA256(signing key, message))
 *
 * Shared vectors: php-relay-core/tests/fixtures/proxy-v1-vectors.json (also read by
 * ingestion-api TestProxyV1Vectors).
 */
final class ProxySigner
{
    public const LABEL = 'axitrace-proxy-v1';
    public const HEADER_IP = 'X-Axitrace-Proxy-IP';
    public const HEADER_TIME = 'X-Axitrace-Proxy-Time';
    public const HEADER_SIGNATURE = 'X-Axitrace-Proxy-Signature';

    public static function sign(string $key, string $publicKey, string $timestamp, string $ip, string $method, string $requestUri, string $body): string
    {
        $signingKey = hash_hmac('sha256', self::LABEL, $key);
        $message = implode("\n", [self::LABEL, $publicKey, $timestamp, $ip, $method, $requestUri, hash('sha256', $body)]);

        return hash_hmac('sha256', $message, $signingKey);
    }
}
