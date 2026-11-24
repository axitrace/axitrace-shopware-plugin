<?php

declare(strict_types=1);

namespace AxitraceShopware6\Relay\Core;

/**
 * Serves the SDK build bundled into the plugin package at release (`l` op), with
 * an ETag and a one-day public cache, answering 304 to a matching If-None-Match.
 * The plugin never downloads code at runtime: without a bundled file the answer
 * is 404 and the page loads the SDK from its other sources.
 */
final class RelayLibrary
{
    public const CACHE_CONTROL = 'public, max-age=86400';

    public static function serve(RelayRequest $request, string $file): RelayResponse
    {
        if ($file === '' || !is_file($file) || !is_readable($file)) {
            return RelayResponse::error(404, 'not_bundled');
        }
        $hash = hash_file('sha256', $file);
        $code = file_get_contents($file);
        if ($hash === false || $code === false) {
            return RelayResponse::error(404, 'not_bundled');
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
