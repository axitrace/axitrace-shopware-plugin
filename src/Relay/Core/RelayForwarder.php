<?php

declare(strict_types=1);

namespace AxitraceShopware6\Relay\Core;

/**
 * Forwards the `c` (runtime config) and `s` (event send) ops to the configured
 * ingestion base, signed with axitrace-proxy-v1 and the store's relay key, so
 * ingestion can trust the visitor address and stamps ingestPath=plugin_relay.
 *
 * - Target: RelayConfig::$ingestionBase + a fixed path; nothing in the request
 *   chooses the host or the path (security rule 4.1). `c` carries the store's own
 *   public key, never the caller's.
 * - Headers: an allow-list (User-Agent, Origin, Referer, Accept-Language,
 *   Sec-CH-UA*, plus the SDK's Content-Type, X-VeliTrack-SDK and X-Bot-Score in
 *   their known shapes, which the bot filter needs). Cookies: `vt_vid` only; the
 *   shop's session and login cookies never leave the shop.
 * - The visitor address is the one the platform resolved for this request; the
 *   relay never forwards X-Forwarded-For (security rule 3.3). A private or
 *   malformed address is not asserted at all.
 */
final class RelayForwarder
{
    private const PASSED_HEADERS = ['user-agent', 'origin', 'referer', 'accept-language'];
    private const MAX_HEADER_LENGTH = 2048;
    private const VISITOR_PATTERN = '/^[A-Za-z0-9_-]{8,64}$/';
    private const SHAPED_HEADERS = [
        'content-type' => '~^(application/json|text/plain)(;\s*charset=[A-Za-z0-9_-]{1,20})?$~i',
        'x-velitrack-sdk' => '/^[0-9A-Za-z._-]{1,32}$/',
        'x-bot-score' => '/^[01]$/',
    ];

    public function __construct(
        private readonly PlatformAdapter $platform,
        private readonly SelfThrottle $throttle,
    ) {
    }

    public function forward(RelayRequest $request, RelayConfig $config): RelayResponse
    {
        $op = $request->op();
        $isConfig = $op === RelayOp::Config;
        $requestUri = $isConfig ? '/sdk-config?' . $this->configQuery($request, $config) : '/track';
        $method = $isConfig ? 'GET' : 'POST';
        $body = $isConfig ? '' : $request->body;

        $headers = $this->forwardedHeaders($request, $config);
        $ip = self::assertableIp($request->clientIp);
        if ($ip !== null) {
            $timestamp = (string) $this->platform->now();
            $headers[ProxySigner::HEADER_IP] = $ip;
            $headers[ProxySigner::HEADER_TIME] = $timestamp;
            $headers[ProxySigner::HEADER_SIGNATURE] = ProxySigner::sign($config->relayKey, $config->publicKey, $timestamp, $ip, $method, $requestUri, $body);
        }

        try {
            $answer = $this->platform->send(new OutboundRequest($method, rtrim($config->ingestionBase, '/') . $requestUri, $headers, $body));
        } catch (RelayTransportException $failure) {
            $this->throttle->recordFailure();
            $this->platform->logFailure('AxiTrace relay: ingestion unreachable for op ' . $request->rawOp . ': ' . $failure->getMessage());

            return RelayResponse::error(503, 'relay_unavailable')->withHeaders([['Retry-After', (string) SelfThrottle::WINDOW_SECONDS]]);
        }

        if ($answer->status >= 500 || $answer->status < 200 || ($answer->status >= 300 && $answer->status < 400)) {
            $this->throttle->recordFailure();
            $this->platform->logFailure('AxiTrace relay: ingestion answered HTTP ' . $answer->status . ' for op ' . $request->rawOp);
            if ($answer->status < 500) {
                return RelayResponse::error(502, 'relay_unexpected_answer');
            }
        }

        return new RelayResponse($answer->status, $this->answerHeaders($answer, $isConfig), $answer->body);
    }

    /**
     * @return array<string, string>
     */
    private function forwardedHeaders(RelayRequest $request, RelayConfig $config): array
    {
        $headers = [];
        foreach ($request->headers as $name => $value) {
            $name = strtolower($name);
            if (!self::isSafeValue($value)) {
                continue;
            }
            if (\in_array($name, self::PASSED_HEADERS, true) || str_starts_with($name, 'sec-ch-ua')) {
                $headers[self::canonicalName($name)] = $value;
                continue;
            }
            $shape = self::SHAPED_HEADERS[$name] ?? null;
            if ($shape !== null && preg_match($shape, $value) === 1) {
                $headers[self::canonicalName($name)] = $value;
            }
        }
        // The store's own key: a relay serves exactly one workspace.
        $headers['X-VeliTrack-Public-Key'] = $config->publicKey;
        if ($request->op() === RelayOp::Send && !isset($headers['Content-Type'])) {
            $headers['Content-Type'] = 'application/json';
        }
        $visitor = $request->cookie(CookieKeeper::VISITOR_COOKIE);
        if ($visitor !== null && preg_match(self::VISITOR_PATTERN, $visitor) === 1) {
            $headers['Cookie'] = CookieKeeper::VISITOR_COOKIE . '=' . $visitor;
        }

        return $headers;
    }

    /** `pk` is the store's key; the SDK's `v` and `r` pass only as short digits. */
    private function configQuery(RelayRequest $request, RelayConfig $config): string
    {
        $query = 'pk=' . rawurlencode($config->publicKey);
        foreach (['v', 'r'] as $name) {
            $value = $request->query[$name] ?? '';
            if ($value !== '' && \strlen($value) <= 4 && ctype_digit($value)) {
                $query .= '&' . $name . '=' . $value;
            }
        }

        return $query;
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    private function answerHeaders(OutboundResponse $answer, bool $isConfig): array
    {
        $type = $answer->header('content-type');
        $headers = [['Content-Type', $type !== null && self::isSafeValue($type) && preg_match('~^(application/json|text/plain)~i', $type) === 1 ? $type : 'application/json; charset=utf-8']];
        $cache = $answer->header('cache-control');
        // A config answer may be cached as ingestion allows (workspace-level data
        // only); a send answer never.
        $headers[] = ['Cache-Control', $isConfig && $cache !== null && self::isSafeValue($cache) ? $cache : 'no-store'];

        return $headers;
    }

    private static function assertableIp(string $ip): ?string
    {
        $valid = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);

        return \is_string($valid) ? $valid : null;
    }

    private static function isSafeValue(string $value): bool
    {
        return $value !== '' && \strlen($value) <= self::MAX_HEADER_LENGTH && preg_match('/[\x00-\x1F\x7F]/', $value) !== 1;
    }

    private static function canonicalName(string $name): string
    {
        return implode('-', array_map(static fn (string $part): string => ucfirst($part), explode('-', $name)));
    }
}
