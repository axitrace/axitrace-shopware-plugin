<?php

declare(strict_types=1);

namespace AxitraceShopware6\Relay\Core;

/**
 * The SDK 0.28 init fields every plugin renders: `eventBases` and `scriptSources`,
 * lists of `{kind, base, map?}` in the default plugin order cname -> stat -> origin
 * (decision D9; /sdk-config `transportOrder` can reorder them centrally).
 *
 * The relay `origin` entry maps the ops onto the store's relay parameter:
 * `{"kind":"origin","base":"https://shop.example","map":{"c":"/?<param>=c","s":"/?<param>=s","k":"/?<param>=k","l":"/?<param>=l"}}`;
 * `l` only when the SDK build is bundled. Entries without a map use the classic
 * ingestion paths.
 */
final class TransportEntries
{
    /**
     * @param string      $cnameBase the merchant's verified tracking domain origin, or ''
     * @param string      $statBase  the default ingestion origin
     * @param string      $storeBase the store's home URL without a trailing slash, or '' for no relay
     * @param string|null $param     the store's relay parameter, or null for no relay
     *
     * @return array{eventBases: list<array<string, mixed>>, scriptSources: list<array<string, mixed>>}
     */
    public static function build(string $cnameBase, string $statBase, string $storeBase, ?string $param, bool $libraryBundled): array
    {
        $classic = [];
        if ($cnameBase !== '') {
            $classic[] = ['kind' => 'cname', 'base' => rtrim($cnameBase, '/')];
        }
        $classic[] = ['kind' => 'stat', 'base' => rtrim($statBase, '/')];

        if ($param === null || $storeBase === '' || !RelayParamPicker::isPoolName($param)) {
            return ['eventBases' => $classic, 'scriptSources' => $classic];
        }

        $map = [];
        foreach ([RelayOp::Config, RelayOp::Send, RelayOp::Keep] as $op) {
            $map[$op->value] = '/?' . $param . '=' . $op->value;
        }
        $events = array_merge($classic, [['kind' => 'origin', 'base' => rtrim($storeBase, '/'), 'map' => $map]]);
        if ($libraryBundled) {
            $map[RelayOp::Library->value] = '/?' . $param . '=' . RelayOp::Library->value;
        }
        $scripts = array_merge($classic, [['kind' => 'origin', 'base' => rtrim($storeBase, '/'), 'map' => $map]]);

        return ['eventBases' => $events, 'scriptSources' => $scripts];
    }
}
