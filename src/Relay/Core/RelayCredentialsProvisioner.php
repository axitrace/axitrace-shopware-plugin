<?php

declare(strict_types=1);

namespace AxitraceShopware6\Relay\Core;

/**
 * Makes sure the store has relay credentials: called on install/activation and
 * on every upgrade path (stored credentials are kept; missing or malformed ones
 * are generated and saved).
 */
final class RelayCredentialsProvisioner
{
    public function __construct(private readonly PlatformAdapter $platform)
    {
    }

    /**
     * @return array{0: RelayCredentials, 1: bool} the credentials and whether they were generated now
     */
    public function ensure(): array
    {
        $stored = $this->platform->loadCredentials();
        if ($stored !== null) {
            return [$stored, false];
        }
        $fresh = RelayCredentials::generate($this->platform->randomBytes(32), $this->platform->randomBytes(4));
        $this->platform->saveCredentials($fresh);

        return [$fresh, true];
    }
}
