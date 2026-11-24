<?php

declare(strict_types=1);

namespace AxitraceShopware6\Relay\Core;

/**
 * The store's relay key and relay query parameter.
 *
 * The key (43 characters of base64url from 32 random bytes) signs every forwarded
 * request with axitrace-proxy-v1; it reaches AxiTrace in the store domain claim and
 * becomes active once the verified store serves its fingerprint in the domain
 * proof (`relay_key_fp`). The parameter is one neutral name from the relay pool,
 * picked per store, so no list can block every store's relay by one rule.
 */
final class RelayCredentials
{
    private const KEY_PATTERN = '/^[A-Za-z0-9_-]{43,64}$/';

    public function __construct(
        public readonly string $key,
        public readonly string $param,
    ) {
    }

    /**
     * Fresh credentials from 32 random bytes for the key and 4 for the parameter.
     */
    public static function generate(string $keyBytes, string $paramBytes): self
    {
        if (\strlen($keyBytes) < 32 || \strlen($paramBytes) < 4) {
            throw new \InvalidArgumentException('Relay credentials need 32 key bytes and 4 parameter bytes.');
        }

        return new self(rtrim(strtr(base64_encode($keyBytes), '+/', '-_'), '='), RelayParamPicker::pick($paramBytes));
    }

    /** Credentials read back from storage, or null when anything is malformed. */
    public static function fromStored(mixed $key, mixed $param): ?self
    {
        if (!\is_string($key) || !\is_string($param) || !self::isWellFormedKey($key) || !RelayParamPicker::isPoolName($param)) {
            return null;
        }

        return new self($key, $param);
    }

    public static function isWellFormedKey(string $key): bool
    {
        return preg_match(self::KEY_PATTERN, $key) === 1;
    }

    /** sha256 hex of the key: the `relay_key_fp` the domain proof serves. */
    public function fingerprint(): string
    {
        return hash('sha256', $this->key);
    }
}
