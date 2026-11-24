<?php

declare(strict_types=1);

namespace AxitraceShopware6\Relay\Core;

/**
 * Picks the store's relay query parameter from the neutral-name pool
 * (RelayParamPool, generated from web-sdk/transport-ops.json `relayParamPool`).
 */
final class RelayParamPicker
{
    /** One pool name chosen by at least 4 random bytes. */
    public static function pick(string $randomBytes): string
    {
        if (\strlen($randomBytes) < 4) {
            throw new \InvalidArgumentException('The relay parameter needs 4 random bytes.');
        }
        $value = unpack('N', substr($randomBytes, 0, 4));
        $number = \is_array($value) && isset($value[1]) && \is_int($value[1]) ? $value[1] : 0;

        return RelayParamPool::NAMES[$number % \count(RelayParamPool::NAMES)];
    }

    public static function isPoolName(string $name): bool
    {
        return \in_array($name, RelayParamPool::NAMES, true);
    }
}
