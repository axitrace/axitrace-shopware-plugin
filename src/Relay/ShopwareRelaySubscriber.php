<?php

declare(strict_types=1);

namespace AxitraceShopware6\Relay;

use AxitraceShopware6\Config\PluginConfig;
use AxitraceShopware6\Relay\Core\RelayHandler;
use AxitraceShopware6\Relay\Core\RelayRequest;
use AxitraceShopware6\Relay\Core\RelayResponse;
use Psr\Log\LoggerInterface;
use Shopware\Core\PlatformRequest;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The shop-domain relay on Shopware (ad-blocker plan T18, decision D9).
 *
 * On `kernel.request` with priority PRIORITY: above Shopware's session start (40)
 * and Symfony's router (32), so no session, routing, controller, Sales Channel
 * context or template runs for a relay request. Shopware's RequestTransformer has
 * already resolved the Sales Channel from the domain: a request to a storefront's
 * home URL that carries the shop's relay query parameter (`<storefront>/?<param>=c|s|l|k`)
 * is answered by the shared relay core; every other request is left untouched.
 *
 * The visitor address is Symfony's client IP: the socket peer, or the address a
 * proxy the merchant configured in TRUSTED_PROXIES verified, never a forwarding
 * header from an untrusted hop (security rule 3.3).
 */
final class ShopwareRelaySubscriber implements EventSubscriberInterface
{
    public const PRIORITY = 64;

    public function __construct(
        private readonly ShopwareRelayAdapter $adapter,
        private readonly PluginConfig $config,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onKernelRequest', self::PRIORITY]];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();

        try {
            $relay = $this->relayRequest($request);
        } catch (\Throwable $e) {
            // Deciding whether this is a relay request failed (configuration read):
            // the page itself still renders; the failure is logged where alerts go.
            $this->logger->critical('AxiTrace: shop-domain relay check failed: ' . $e::class . ': ' . $e->getMessage());

            return;
        }
        if ($relay === null) {
            return;
        }
        [$salesChannelId, $relayRequest] = $relay;

        try {
            $answer = (new RelayHandler($this->adapter->forSalesChannel($salesChannelId)))->handle($relayRequest);
        } catch (\Throwable $e) {
            $this->logger->critical('AxiTrace: shop-domain relay failed: ' . $e::class . ': ' . $e->getMessage());
            $answer = RelayResponse::error(503, 'relay_unavailable');
        }

        $event->setResponse(ShopwareRelayAdapter::toResponse($answer));
    }

    /**
     * The Sales Channel and the relay request, or null when the request is not one.
     *
     * @return array{0: string, 1: RelayRequest}|null
     */
    public function relayRequest(Request $request): ?array
    {
        $salesChannelId = $request->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID);
        if (!\is_string($salesChannelId) || $salesChannelId === '') {
            return null;
        }
        $query = $request->query->all();
        $credentials = $this->config->getRelayCredentials();
        if ($credentials === null || !\is_string($query[$credentials->param] ?? null) || $request->getPathInfo() !== '/') {
            return null;
        }

        return [$salesChannelId, self::fromSymfony($request, $query[$credentials->param], $query)];
    }

    /**
     * @param array<mixed> $query
     */
    private static function fromSymfony(Request $request, string $op, array $query): RelayRequest
    {
        $strings = static function (array $values): array {
            $out = [];
            foreach ($values as $name => $value) {
                if (\is_string($name) && \is_string($value)) {
                    $out[$name] = $value;
                }
            }

            return $out;
        };
        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            $first = $values[0] ?? null;
            if (\is_string($first)) {
                $headers[strtolower($name)] = $first;
            }
        }
        $method = $request->getRealMethod();

        return new RelayRequest(
            $op,
            $method,
            $strings($query),
            $headers,
            $strings($request->cookies->all()),
            $method === 'POST' ? $request->getContent() : '',
            (string) $request->getClientIp(),
            $request->isSecure(),
        );
    }
}
