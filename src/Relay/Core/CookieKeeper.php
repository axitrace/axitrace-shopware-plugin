<?php

declare(strict_types=1);

namespace AxitraceShopware6\Relay\Core;

/**
 * Re-sets the SDK's first-party cookies from the server, so Safari (ITP caps
 * cookies written by script at 7 days) keeps the visitor id and the stored ad
 * click ids for their full SDK lifetime (decision D9: the `k` op and every `s`).
 *
 * Only values the browser itself sent in this request's own cookies are re-set,
 * and only when they pass the SDK's shape checks; nothing from the body or the
 * query string is ever written into a cookie. The shapes leave no room for CR,
 * LF, `;` or `,`, so no header or cookie attribute can be injected.
 */
final class CookieKeeper
{
    public const VISITOR_COOKIE = 'vt_vid';

    /** IdentityManager._persist in velitrack-sdk.js: one year. */
    public const VISITOR_TTL_SECONDS = 31536000;

    private const VISITOR_PATTERN = '/^[A-Za-z0-9_-]{8,64}$/';

    /** "v2|<firstSeenMs>|<clickId>", the SDK click-id cookie format. */
    private const CLICK_ID_PATTERN = '/^v2\|(\d{10,16})\|[A-Za-z0-9_.-]{8,500}$/';

    /**
     * The SDK's persisted click-id cookies (PERSISTED_CLICK_IDS in
     * velitrack-sdk.js): cookie name => maximum age in days.
     */
    public const CLICK_ID_COOKIES = [
        '_gclid' => 90,
        '_gbraid' => 90,
        '_wbraid' => 90,
        '_ttclid' => 90,
        '_rdt_cid' => 28,
        '_oppref' => 28,
        '_axi_msclkid' => 90,
        '_axi_twclid' => 90,
        '_axi_epik' => 60,
        '_axi_li_fat_id' => 30,
        '_axi_sccid' => 28,
    ];

    /**
     * Set-Cookie header values for the cookies of this request worth keeping.
     *
     * @return list<string>
     */
    public static function setCookieValues(RelayRequest $request, int $now): array
    {
        $lines = [];
        $visitor = $request->cookie(self::VISITOR_COOKIE);
        if ($visitor !== null && preg_match(self::VISITOR_PATTERN, $visitor) === 1) {
            $lines[] = self::line(self::VISITOR_COOKIE, $visitor, self::VISITOR_TTL_SECONDS, $request->secure);
        }

        foreach (self::CLICK_ID_COOKIES as $name => $maxAgeDays) {
            $value = $request->cookie($name);
            if ($value === null || preg_match(self::CLICK_ID_PATTERN, $value, $match) !== 1) {
                continue;
            }
            // The SDK window runs from the first sighting, never from now: a kept
            // cookie must not outlive the click's attribution window.
            $remaining = $maxAgeDays * 86400 - ($now - intdiv((int) $match[1], 1000));
            if ($remaining <= 0 || $remaining > $maxAgeDays * 86400) {
                continue;
            }
            $lines[] = self::line($name, $value, $remaining, $request->secure);
        }

        return $lines;
    }

    /**
     * The same cookies as `Set-Cookie` headers.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function headers(RelayRequest $request, int $now): array
    {
        return array_map(static fn (string $line): array => ['Set-Cookie', $line], self::setCookieValues($request, $now));
    }

    private static function line(string $name, string $value, int $maxAge, bool $secure): string
    {
        // rawurlencode matches the SDK's encodeURIComponent for these shapes.
        return $name . '=' . rawurlencode($value) . '; Max-Age=' . $maxAge . '; Path=/; SameSite=Lax' . ($secure ? '; Secure' : '');
    }
}
