<?php

declare(strict_types=1);

namespace AxitraceShopware6\Relay\Core;

/**
 * Keeps a struggling ingestion from slowing the shop: after FAILURE_LIMIT failed
 * forwards within WINDOW_SECONDS the relay answers 503 at once (no outbound call)
 * until the window has passed, and the SDK moves on to its next transport entry.
 * State lives in the platform cache, so it is shared by the shop's PHP workers.
 */
final class SelfThrottle
{
    public const FAILURE_LIMIT = 5;
    public const WINDOW_SECONDS = 60;
    private const CACHE_KEY = 'axitrace_relay_failures';

    public function __construct(private readonly PlatformAdapter $platform)
    {
    }

    public function isThrottled(): bool
    {
        return \count($this->recentFailures()) >= self::FAILURE_LIMIT;
    }

    public function recordFailure(): void
    {
        $failures = $this->recentFailures();
        $failures[] = $this->platform->now();
        $failures = \array_slice($failures, -self::FAILURE_LIMIT);
        $this->platform->cacheSet(self::CACHE_KEY, implode(',', $failures), self::WINDOW_SECONDS);
    }

    /**
     * @return list<int>
     */
    private function recentFailures(): array
    {
        $raw = $this->platform->cacheGet(self::CACHE_KEY);
        if ($raw === null || $raw === '') {
            return [];
        }
        $cutoff = $this->platform->now() - self::WINDOW_SECONDS;
        $failures = [];
        foreach (explode(',', $raw) as $stamp) {
            if (ctype_digit($stamp) && (int) $stamp > $cutoff) {
                $failures[] = (int) $stamp;
            }
        }

        return $failures;
    }
}
