<?php

declare(strict_types=1);

namespace AxitraceShopware6\Relay\Core;

/**
 * Serves the SDK build bundled into the plugin package at release (`l` op), with
 * an ETag and a one-day public cache, answering 304 to a matching If-None-Match.
 * The plugin never downloads code at runtime: without a bundled file the answer
 * is 404 and the page loads the SDK from its other sources. A package built
 * without the bundle is recorded in the platform log (at most once an hour), so
 * it is visible instead of silently costing every page its first SDK source.
 */
final class RelayLibrary
{
    public const CACHE_CONTROL = 'public, max-age=86400';
    public const NOT_BUNDLED_LOG_SECONDS = 3600;
    private const NOT_BUNDLED_LOG_KEY = 'axitrace_relay_library_missing';

    public static function serve(RelayRequest $request, string $file, PlatformAdapter $platform): RelayResponse
    {
        if ($file === '' || !is_file($file) || !is_readable($file)) {
            return self::notBundled($platform, $file === '' ? 'no SDK file is configured' : 'the bundled SDK file is missing or unreadable');
        }
        $hash = hash_file('sha256', $file);
        $code = file_get_contents($file);
        if ($hash === false || $code === false) {
            return self::notBundled($platform, 'the bundled SDK file could not be read');
        }
        $etag = '"' . substr($hash, 0, 32) . '"';
        $headers = [
            ['Cache-Control', self::CACHE_CONTROL],
            ['ETag', $etag],
        ];

        if (self::matches($request->header('if-none-match'), $etag)) {
            return new RelayResponse(304, $headers, '');
        }

        return new RelayResponse(200, array_merge([['Content-Type', 'application/javascript; charset=utf-8']], $headers), $code);
    }

    private static function notBundled(PlatformAdapter $platform, string $reason): RelayResponse
    {
        if ($platform->cacheGet(self::NOT_BUNDLED_LOG_KEY) === null) {
            $platform->cacheSet(self::NOT_BUNDLED_LOG_KEY, '1', self::NOT_BUNDLED_LOG_SECONDS);
            $platform->logFailure('AxiTrace relay: ' . $reason . ' (op l answered 404 not_bundled); reinstall the plugin package that ships the SDK build');
        }

        return RelayResponse::error(404, 'not_bundled');
    }

    private static function matches(?string $ifNoneMatch, string $etag): bool
    {
        if ($ifNoneMatch === null || $ifNoneMatch === '') {
            return false;
        }
        foreach (explode(',', $ifNoneMatch) as $candidate) {
            $candidate = trim($candidate);
            if (str_starts_with($candidate, 'W/')) {
                $candidate = substr($candidate, 2);
            }
            if ($candidate === $etag || $candidate === '*') {
                return true;
            }
        }

        return false;
    }
}
