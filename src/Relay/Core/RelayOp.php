<?php

declare(strict_types=1);

namespace AxitraceShopware6\Relay\Core;

/**
 * The ops the shop-domain relay serves (web-sdk/transport-ops.json): `c` the SDK
 * runtime config, `s` an event send, `l` the bundled SDK library, `k` the
 * once-per-session cookie keep. `k` and `s` are POST-only and `c` and `l` GET-only,
 * so a full-page cache, which stores GET answers, can never store a response that
 * carries Set-Cookie (decision A15 of the ad-blocker plan).
 */
enum RelayOp: string
{
    case Config = 'c';
    case Send = 's';
    case Library = 'l';
    case Keep = 'k';

    /** The one HTTP method the op accepts. */
    public function method(): string
    {
        return match ($this) {
            self::Config, self::Library => 'GET',
            self::Send, self::Keep => 'POST',
        };
    }
}
