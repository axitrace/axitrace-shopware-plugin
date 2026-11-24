<?php

declare(strict_types=1);

namespace AxitraceShopware6\Config;

use AxitraceShopware6\Consent\ConsentGate;
use AxitraceShopware6\Consent\ConsentMode;
use AxitraceShopware6\Normalizer\ConversionValueBasis;
use AxitraceShopware6\Relay\Core\RelayCredentials;
use Psr\Log\LoggerInterface;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Per-Sales-Channel settings facade for the AxiTrace plugin.
 *
 * All getters accept an optional Sales Channel ID.  When null is passed,
 * Shopware falls back to the global default value — matching
 * SystemConfigService's own behaviour.
 *
 * The publicKey is stored encrypted via AxitraceCrypto (AES-256-GCM) so that
 * the raw system_config row never contains the plaintext key.
 * Legacy plaintext values (from v0.1.0 before encryption was introduced) are
 * transparently accepted as a fallback if decryption yields an empty string.
 */
final class PluginConfig
{
    private const CONFIG_DOMAIN = 'AxitraceShopware6.config.';
    private const RUNTIME_DOMAIN = 'AxitraceShopware6.runtime.';

    /** Regex that a valid AxiTrace public key must satisfy. */
    private const PUBLIC_KEY_REGEX = '/^pk_(live|test)_[a-f0-9]{32}$/';

    /** Shape of an AxiTrace secret key (sk_live_ followed by the hex secret). */
    private const SECRET_KEY_REGEX = '/^sk_(live|test)_[A-Za-z0-9]{16,128}$/';

    /**
     * RFC 6265 cookie-name-safe subset the consent cookie name must match —
     * it is echoed into the storefront JSON and used in a document.cookie
     * string match, so it is validated on read, never trusted.
     */
    private const CONSENT_COOKIE_REGEX = '/^[A-Za-z0-9_\-.]{1,128}$/';

    /** A Shopware entity id: 32 hex characters. */
    private const SHOPWARE_ID_REGEX = '/^[0-9a-f]{32}$/i';

    public function __construct(
        private readonly SystemConfigService $systemConfigService,
        private readonly AxitraceCrypto $crypto,
        private readonly LoggerInterface $logger,
    ) {
    }

    // -------------------------------------------------------------------------
    // Config fields
    // -------------------------------------------------------------------------

    /**
     * Returns true only when both:
     *  - the master `enabled` flag is true (or unset — defaults to true), AND
     *  - a valid publicKey has been configured.
     */
    public function isEnabled(?string $salesChannelId = null): bool
    {
        $enabled = $this->systemConfigService->get(
            self::CONFIG_DOMAIN . 'enabled',
            $salesChannelId,
        );

        if ($enabled === false) {
            return false;
        }

        return $this->getPublicKey($salesChannelId) !== '';
    }

    /**
     * Returns the decrypted AxiTrace public key for the given Sales Channel.
     *
     * Returns empty string when:
     *  - the config key is not set, or
     *  - decryption fails (corrupted value), or
     *  - the decrypted value does not match the expected format.
     *
     * Legacy plaintext values (pre-encryption) are accepted transparently.
     */
    public function getPublicKey(?string $salesChannelId = null): string
    {
        $raw = (string) $this->systemConfigService->get(
            self::CONFIG_DOMAIN . 'publicKey',
            $salesChannelId,
        );

        if ($raw === '') {
            return '';
        }

        $decrypted = $this->crypto->decrypt($raw);

        // Transparent legacy fallback: if decryption produced nothing but the
        // raw value already matches the pk_ format, treat it as plaintext from
        // a pre-encryption installation (v0.1.0 → v0.1.1 migration path).
        if ($decrypted === '' && preg_match(self::PUBLIC_KEY_REGEX, $raw) === 1) {
            return $raw;
        }

        $resolved = $decrypted !== '' ? $decrypted : '';

        if ($resolved === '') {
            return '';
        }

        if (preg_match(self::PUBLIC_KEY_REGEX, $resolved) !== 1) {
            $this->logger->critical(
                'AxiTrace: publicKey failed format validation',
                ['sales_channel_id' => $salesChannelId],
            );

            return '';
        }

        return $resolved;
    }

    /**
     * Returns the AxiTrace secret key for the given Sales Channel, or an empty
     * string when it is not configured or not well-formed.
     *
     * The secret key is optional. It authenticates the server-side requests
     * that carry margin data (per-line `unitCost` on purchases) and refunds;
     * without it the plugin sends neither, exactly as before 0.5.0.
     *
     * Read like the public key: an encrypted value is decrypted, a plaintext
     * value saved through the admin form is accepted when it has the expected
     * shape. A malformed value is logged (without the value) and treated as
     * absent, so a typo can never put a wrong key on the wire.
     */
    public function getSecretKey(?string $salesChannelId = null): string
    {
        $raw = trim((string) $this->systemConfigService->get(
            self::CONFIG_DOMAIN . 'secretKey',
            $salesChannelId,
        ));

        if ($raw === '') {
            return '';
        }

        if (preg_match(self::SECRET_KEY_REGEX, $raw) === 1) {
            return $raw;
        }

        $decrypted = $this->crypto->decrypt($raw);
        if ($decrypted !== '' && preg_match(self::SECRET_KEY_REGEX, $decrypted) === 1) {
            return $decrypted;
        }

        $this->logger->critical(
            'AxiTrace: secretKey failed format validation, cost data and refunds are not sent',
            ['sales_channel_id' => $salesChannelId],
        );

        return '';
    }

    /**
     * Encrypts the public key and persists it to system_config.
     *
     * @throws \InvalidArgumentException when the key does not match pk_(live|test)_[hex32]
     */
    public function setPublicKey(string $publicKey, ?string $salesChannelId = null): void
    {
        if ($publicKey !== '' && preg_match(self::PUBLIC_KEY_REGEX, $publicKey) !== 1) {
            throw new \InvalidArgumentException(
                sprintf(
                    'Invalid AxiTrace public key format: "%s". Expected pk_(live|test)_[a-f0-9]{32}.',
                    $publicKey,
                ),
            );
        }

        $encrypted = $this->crypto->encrypt($publicKey);

        $this->systemConfigService->set(
            self::CONFIG_DOMAIN . 'publicKey',
            $encrypted,
            $salesChannelId,
        );
    }

    /**
     * Returns true when the debug mode flag is enabled for the given channel.
     */
    public function isDebugMode(?string $salesChannelId = null): bool
    {
        return (bool) $this->systemConfigService->get(
            self::CONFIG_DOMAIN . 'debugMode',
            $salesChannelId,
        );
    }

    /**
     * Returns the merchant-preferred tracking domain for the browser SDK, or
     * empty string when not configured. Pattern: an apex-or-subdomain (no
     * scheme, no path, no port). Examples: "stat.axitrace.com",
     * "pixel.customer.com".
     *
     * When configured, the StorefrontSubscriber loads `axitrack.js` from
     * `https://{tracking_domain}/axitrack.js` and sets the browser SDK's
     * `apiUrl` to `https://{tracking_domain}`, enabling first-party cookie
     * placement via the customer's CNAME (CNAME → stat.axitrace.com).
     *
     * Server-side dispatch always uses the hardcoded `stat.axitrace.com` —
     * the tracking_domain field has no effect on `IngestionApiClient` (SSRF
     * mitigation). The two paths are independent.
     */
    public function getTrackingDomain(?string $salesChannelId = null): string
    {
        $raw = (string) $this->systemConfigService->get(
            self::CONFIG_DOMAIN . 'trackingDomain',
            $salesChannelId,
        );

        $domain = strtolower(trim($raw));

        // Strip any protocol the merchant may have accidentally pasted.
        $domain = preg_replace('#^https?://#', '', $domain) ?? '';
        // Strip trailing slash / path.
        $domain = explode('/', $domain, 2)[0];

        // Allowlist pattern: only DNS-valid hostnames (no port, no path).
        if ($domain !== '' && preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/', $domain) !== 1) {
            $this->logger->critical(
                'AxiTrace: trackingDomain failed format validation, falling back to default',
                ['sales_channel_id' => $salesChannelId, 'raw' => $domain],
            );
            return '';
        }

        return $domain;
    }

    /**
     * Which order amount is reported as the purchase conversion value
     * (see {@see ConversionValueBasis}). Unset or invalid values fall back to
     * the historical default — order total including VAT and shipping.
     */
    public function getConversionValueBasis(?string $salesChannelId = null): ConversionValueBasis
    {
        return ConversionValueBasis::fromConfigValue(
            $this->systemConfigService->get(self::CONFIG_DOMAIN . 'conversionValueBasis', $salesChannelId),
        );
    }

    public function getPinterestCatalogIdMode(?string $salesChannelId = null): PinterestCatalogIdMode
    {
        return PinterestCatalogIdMode::fromConfigValue(
            $this->systemConfigService->get(self::CONFIG_DOMAIN . 'pinterestCatalogIdMode', $salesChannelId),
        );
    }

    /**
     * The consent mode for the given Sales Channel (see {@see ConsentMode}).
     * Unset → Off: Shopware writes config.xml `defaultValue`s on install only,
     * so existing installs return null until the merchant saves the form —
     * and a plugin update must never start gating tracking by itself.
     */
    public function getConsentMode(?string $salesChannelId = null): ConsentMode
    {
        return ConsentMode::fromConfigValue(
            $this->systemConfigService->get(self::CONFIG_DOMAIN . 'consentMode', $salesChannelId),
        );
    }

    /**
     * The cookie whose presence signals consent. Empty/unset → Shopware's own
     * AxiTrace cookie group cookie. Invalid values fall back to the default —
     * mirroring getTrackingDomain()'s behaviour: log critical + safe fallback,
     * never throw (a mistyped setting must not take the storefront down).
     */
    public function getConsentCookieName(?string $salesChannelId = null): string
    {
        $raw = (string) $this->systemConfigService->get(
            self::CONFIG_DOMAIN . 'consentCookie',
            $salesChannelId,
        );

        $name = trim($raw);

        if ($name === '') {
            return ConsentGate::DEFAULT_CONSENT_COOKIE;
        }

        if (preg_match(self::CONSENT_COOKIE_REGEX, $name) !== 1) {
            $this->logger->critical(
                'AxiTrace: consentCookie failed format validation, falling back to default',
                ['sales_channel_id' => $salesChannelId, 'raw' => $name],
            );

            return ConsentGate::DEFAULT_CONSENT_COOKIE;
        }

        return $name;
    }

    /**
     * The customer groups whose customers are never tracked (see
     * {@see \AxitraceShopware6\Exclusion\CustomerGroupExclusion}), as lowercase
     * Shopware ids. Unset → empty: a plugin update never excludes anyone by
     * itself. Values that are not a Shopware id are dropped, so a corrupted
     * setting can only exclude less, never everyone.
     *
     * @return list<string>
     */
    public function getExcludedCustomerGroupIds(?string $salesChannelId = null): array
    {
        $raw = $this->systemConfigService->get(
            self::CONFIG_DOMAIN . 'excludedCustomerGroups',
            $salesChannelId,
        );

        if (!is_array($raw)) {
            return [];
        }

        $ids = [];
        foreach ($raw as $value) {
            if (is_string($value) && preg_match(self::SHOPWARE_ID_REGEX, $value) === 1) {
                $ids[] = strtolower($value);
            }
        }

        return array_values(array_unique($ids));
    }

    // -------------------------------------------------------------------------
    // Store domain verification (written by StoreDomainClaimer, shop-wide)
    // -------------------------------------------------------------------------

    /**
     * The read-only settings field that shows the merchant the verification
     * outcome. Saving it never triggers a claim (StoreDomainClaimSubscriber).
     */
    public const STORE_DOMAIN_STATUS_TEXT_KEY = self::CONFIG_DOMAIN . 'storeDomainStatus';

    /**
     * The last claim outcome, or null when the shop never claimed.
     *
     * @return array{checked_at: string, hosts: list<array{host: string, status: string, reason: string|null, browser_events_rejected: bool}>, error: string|null}|null
     */
    public function getStoreDomainStatus(): ?array
    {
        $value = $this->systemConfigService->get(self::RUNTIME_DOMAIN . 'storeDomainStatus');
        if (!is_array($value)) {
            return null;
        }

        $hosts = [];
        foreach (is_array($value['hosts'] ?? null) ? $value['hosts'] : [] as $entry) {
            if (!is_array($entry) || !is_string($entry['host'] ?? null) || !is_string($entry['status'] ?? null)) {
                continue;
            }
            $hosts[] = [
                'host'                    => $entry['host'],
                'status'                  => $entry['status'],
                'reason'                  => is_string($entry['reason'] ?? null) ? $entry['reason'] : null,
                'browser_events_rejected' => ($entry['browser_events_rejected'] ?? false) === true,
            ];
        }

        return [
            'checked_at' => is_string($value['checked_at'] ?? null) ? $value['checked_at'] : '',
            'hosts'      => $hosts,
            'error'      => is_string($value['error'] ?? null) ? $value['error'] : null,
        ];
    }

    /**
     * Stores the claim outcome and the plain-English line the settings page shows.
     *
     * @param array{checked_at: string, hosts: list<array{host: string, status: string, reason: string|null, browser_events_rejected: bool}>, error: string|null} $status
     */
    public function setStoreDomainStatus(array $status, string $text): void
    {
        $this->systemConfigService->set(self::RUNTIME_DOMAIN . 'storeDomainStatus', $status);
        $this->systemConfigService->set(self::STORE_DOMAIN_STATUS_TEXT_KEY, $text);
    }

    // -------------------------------------------------------------------------
    // Shop-domain relay credentials (shop-wide, runtime: removed on uninstall)
    // -------------------------------------------------------------------------

    private const RELAY_KEY = self::RUNTIME_DOMAIN . 'relayKey';
    private const RELAY_PARAM = self::RUNTIME_DOMAIN . 'relayParam';

    /**
     * The shop-domain relay key and query parameter, or null when none (or
     * malformed ones) are stored. The key never reaches a storefront page; the
     * page only carries the parameter.
     */
    public function getRelayCredentials(): ?RelayCredentials
    {
        return RelayCredentials::fromStored(
            $this->systemConfigService->get(self::RELAY_KEY),
            $this->systemConfigService->get(self::RELAY_PARAM),
        );
    }

    public function setRelayCredentials(RelayCredentials $credentials): void
    {
        $this->systemConfigService->set(self::RELAY_KEY, $credentials->key);
        $this->systemConfigService->set(self::RELAY_PARAM, $credentials->param);
    }

    /**
     * The stored relay credentials, generated (32 random bytes for the key, 4
     * for the parameter) and stored first when there are none. Called before
     * every store domain claim, so the key reaches AxiTrace with the claim made
     * on activation, on update, after the settings are saved and once a day.
     */
    public function ensureRelayCredentials(): RelayCredentials
    {
        $stored = $this->getRelayCredentials();
        if ($stored !== null) {
            return $stored;
        }
        $fresh = RelayCredentials::generate(random_bytes(32), random_bytes(4));
        $this->setRelayCredentials($fresh);

        return $fresh;
    }

    // -------------------------------------------------------------------------
    // Runtime failure counters (written by event dispatch, read by admin UI)
    // -------------------------------------------------------------------------

    /**
     * Increments the failure counter and records the timestamp + message for
     * the admin failure-visibility banner.
     */
    public function recordFailure(string $errorMessage, ?string $salesChannelId = null): void
    {
        $current = $this->getRecentFailureCount($salesChannelId);

        $this->systemConfigService->set(
            self::RUNTIME_DOMAIN . 'recent_failure_count',
            $current + 1,
            $salesChannelId,
        );

        $this->systemConfigService->set(
            self::RUNTIME_DOMAIN . 'last_failure_at',
            (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            $salesChannelId,
        );

        $this->systemConfigService->set(
            self::RUNTIME_DOMAIN . 'last_failure_message',
            substr($errorMessage, 0, 500),
            $salesChannelId,
        );
    }

    /**
     * Resets all failure counters — called after a successful event dispatch.
     */
    public function clearFailureCounters(?string $salesChannelId = null): void
    {
        $this->systemConfigService->set(
            self::RUNTIME_DOMAIN . 'recent_failure_count',
            0,
            $salesChannelId,
        );

        $this->systemConfigService->set(
            self::RUNTIME_DOMAIN . 'last_failure_at',
            null,
            $salesChannelId,
        );

        $this->systemConfigService->set(
            self::RUNTIME_DOMAIN . 'last_failure_message',
            null,
            $salesChannelId,
        );
    }

    public function getRecentFailureCount(?string $salesChannelId = null): int
    {
        return (int) $this->systemConfigService->get(
            self::RUNTIME_DOMAIN . 'recent_failure_count',
            $salesChannelId,
        );
    }

    public function getLastFailureAt(?string $salesChannelId = null): ?string
    {
        $value = $this->systemConfigService->get(
            self::RUNTIME_DOMAIN . 'last_failure_at',
            $salesChannelId,
        );

        return $value !== null ? (string) $value : null;
    }

    public function getLastFailureMessage(?string $salesChannelId = null): ?string
    {
        $value = $this->systemConfigService->get(
            self::RUNTIME_DOMAIN . 'last_failure_message',
            $salesChannelId,
        );

        return $value !== null ? (string) $value : null;
    }
}
