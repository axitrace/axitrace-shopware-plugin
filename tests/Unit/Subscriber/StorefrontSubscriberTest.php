<?php

declare(strict_types=1);

namespace AxitraceShopware6\Tests\Unit\Subscriber;

use AxitraceShopware6\Config\AxitraceCrypto;
use AxitraceShopware6\Config\PluginConfig;
use AxitraceShopware6\Consent\ConsentGate;
use AxitraceShopware6\EventId\UuidV5Generator;
use AxitraceShopware6\Exclusion\CustomerGroupExclusion;
use AxitraceShopware6\Normalizer\OrderEventNormalizer;
use AxitraceShopware6\Normalizer\PinterestCatalogIdResolver;
use AxitraceShopware6\Order\PaidTransactionResolver;
use AxitraceShopware6\Storefront\PurchaseContextProvider;
use AxitraceShopware6\Subscriber\StorefrontSubscriber;
use AxitraceShopware6\Tests\Unit\Normalizer\OrderFixtures;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Content\Category\CategoryCollection;
use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Content\Product\Aggregate\ProductManufacturer\ProductManufacturerEntity;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\SalesChannelRequest;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Storefront\Event\StorefrontRenderEvent;
use Shopware\Storefront\Page\Checkout\Confirm\CheckoutConfirmPage;
use Shopware\Storefront\Page\Checkout\Finish\CheckoutFinishPage;
use Shopware\Storefront\Page\Product\ProductPage;
use Shopware\Storefront\Page\Product\ProductPageCriteriaEvent;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class StorefrontSubscriberTest extends TestCase
{
    public function testPageIsReadFromOfficialEventParameters(): void
    {
        [$subscriber, $context] = $this->subscriber();
        $product = new SalesChannelProductEntity();
        $product->setId('0191d3d2c1ce7a2ba9d1f2f2c8b1a001');
        $product->setProductNumber('Variant-A');
        $product->setTranslated(['name' => 'Variant A']);
        $product->setCalculatedPrice($this->price(12.5));
        $manufacturer = new ProductManufacturerEntity();
        $manufacturer->setId('0191d3d2c1ce7a2ba9d1f2f2c8b1a002');
        $manufacturer->setName('Raw brand');
        $manufacturer->setTranslated(['name' => 'Translated brand']);
        $product->setManufacturer($manufacturer);
        $category = new CategoryEntity();
        $category->setId('0191d3d2c1ce7a2ba9d1f2f2c8b1a003');
        $category->setName('Raw category');
        $category->setTranslated(['name' => 'Translated category']);
        $product->setCategories(new CategoryCollection([$category]));
        $page = new ProductPage();
        $page->setProduct($product);
        $event = new StorefrontRenderEvent('view', ['page' => $page], Request::create('/detail/x'), $context);

        $subscriber->onStorefrontRender($event);

        self::assertSame('Variant-A', $event->getParameters()['axitraceProductContext']['sku']);
        self::assertSame('variant-a', $event->getParameters()['axitraceProductContext']['pinterest_id']);
        self::assertSame('Translated brand', $event->getParameters()['axitraceProductContext']['brand']);
        self::assertSame('Translated category', $event->getParameters()['axitraceProductContext']['category']);
        self::assertSame('/en/axitrace/storefront-context', $event->getParameters()['axitraceConfig']['storefrontContextUrl']);
    }

    public function testTrackingStatusUrlIsRenderedOnlyWithExcludedCustomerGroups(): void
    {
        [$subscriber, $context] = $this->subscriber();
        $event = new StorefrontRenderEvent('view', [], Request::create('/'), $context);
        $subscriber->onStorefrontRender($event);
        self::assertArrayNotHasKey('trackingStatusUrl', $event->getParameters()['axitraceConfig'], 'without the setting the page is unchanged');

        [$subscriber, $context] = $this->subscriber(excludedGroups: ['0191d3d2c1ce7a2ba9d1f2f2c8b1ab2b']);
        $event = new StorefrontRenderEvent('view', [], Request::create('/'), $context);
        $subscriber->onStorefrontRender($event);
        $config = $event->getParameters()['axitraceConfig'];
        self::assertSame('/en/axitrace/tracking-status', $config['trackingStatusUrl']);
        self::assertStringNotContainsString('0191d3d2c1ce7a2ba9d1f2f2c8b1ab2b', (string) json_encode($config), 'the page is shared by the HTTP cache: no group and no visitor decision in it');
    }

    public function testTransportChainWithoutRelayIsStatOnly(): void
    {
        [$subscriber, $context] = $this->subscriber();
        $event = new StorefrontRenderEvent('view', [], Request::create('/'), $context);
        $subscriber->onStorefrontRender($event);

        $config = $event->getParameters()['axitraceConfig'];
        self::assertSame([['kind' => 'stat', 'base' => 'https://stat.axitrace.com']], $config['eventBases']);
        self::assertSame([['kind' => 'stat', 'base' => 'https://stat.axitrace.com']], $config['scriptSources']);
    }

    public function testTransportChainCarriesTrackingDomainAndTheShopDomainRelay(): void
    {
        $relayKey = str_repeat('k', 43);
        [$subscriber, $context] = $this->subscriber(extraConfig: [
            'AxitraceShopware6.config.trackingDomain' => 'pixel.shop.example',
            'AxitraceShopware6.config.secretKey' => 'sk_live_abcdefghijklmnop1234',
            'AxitraceShopware6.runtime.relayKey' => $relayKey,
            'AxitraceShopware6.runtime.relayParam' => 'nuzivok',
        ]);
        $request = Request::create('/');
        $request->attributes->set(SalesChannelRequest::ATTRIBUTE_STOREFRONT_URL, 'https://shop.example/de');
        $event = new StorefrontRenderEvent('view', [], $request, $context);
        $subscriber->onStorefrontRender($event);

        $config = $event->getParameters()['axitraceConfig'];
        $classic = [['kind' => 'cname', 'base' => 'https://pixel.shop.example'], ['kind' => 'stat', 'base' => 'https://stat.axitrace.com']];
        $map = ['c' => '/?nuzivok=c', 's' => '/?nuzivok=s', 'k' => '/?nuzivok=k'];
        self::assertSame([...$classic, ['kind' => 'origin', 'base' => 'https://shop.example/de', 'map' => $map]], $config['eventBases']);
        self::assertSame($config['eventBases'], $config['scriptSources'], 'no bundled SDK in a source checkout: the relay is no script source');
        self::assertStringNotContainsString($relayKey, (string) json_encode($config), 'the relay key never reaches a page');
    }

    public function testNoRelayEntryWithoutTheSecretKey(): void
    {
        [$subscriber, $context] = $this->subscriber(extraConfig: [
            'AxitraceShopware6.runtime.relayKey' => str_repeat('k', 43),
            'AxitraceShopware6.runtime.relayParam' => 'nuzivok',
        ]);
        $request = Request::create('/');
        $request->attributes->set(SalesChannelRequest::ATTRIBUTE_STOREFRONT_URL, 'https://shop.example');
        $event = new StorefrontRenderEvent('view', [], $request, $context);
        $subscriber->onStorefrontRender($event);

        self::assertSame([['kind' => 'stat', 'base' => 'https://stat.axitrace.com']], $event->getParameters()['axitraceConfig']['eventBases']);
    }

    public function testBootstrapFallsBackToTheNextSdkSourceAndPassesTheChain(): void
    {
        $template = file_get_contents(__DIR__ . '/../../../src/Resources/views/storefront/layout/meta.html.twig');
        self::assertIsString($template);

        self::assertStringContainsString('script.onerror = function () {', $template);
        self::assertStringContainsString('injectSdk(sources, index + 1);', $template);
        self::assertStringContainsString('options.eventBases = config.eventBases;', $template);
        self::assertStringContainsString('options.scriptSources = config.scriptSources;', $template);
    }

    public function testBootstrapAsksTheTrackingStatusBeforeTheSdkLoads(): void
    {
        $template = file_get_contents(__DIR__ . '/../../../src/Resources/views/storefront/layout/meta.html.twig');
        self::assertIsString($template);

        self::assertStringContainsString("{% if axitraceConfig.consent.mode == 'off' and axitraceConfig.trackingStatusUrl is not defined and (axitraceConfig.scriptSources is not defined or axitraceConfig.scriptSources|length < 2) %}", $template, 'no static SDK tag when the visitor must be checked first, nor when a blocked tag must fall back to the next source');
        $loadAndInit = substr($template, (int) strpos($template, 'function loadAndInit()'), (int) strpos($template, 'function injectAndInit()') - (int) strpos($template, 'function loadAndInit()'));
        self::assertStringContainsString('window.fetch(config.trackingStatusUrl', $loadAndInit);
        self::assertStringContainsString('status.track === false', $loadAndInit);
        self::assertStringNotContainsString('createElement', $loadAndInit, 'the SDK tag is injected only after the answer');
    }

    public function testProductPageCriteriaLoadsCategoriesForInitialPageVisit(): void
    {
        [$subscriber, $context] = $this->subscriber();
        $criteria = new Criteria();
        $event = new ProductPageCriteriaEvent('0191d3d2c1ce7a2ba9d1f2f2c8b1a001', $criteria, $context);

        $subscriber->onProductPageCriteria($event);

        self::assertTrue($criteria->hasAssociation('categories'));
    }

    public function testProductPageCriteriaRemainsUntouchedWhenPluginIsDisabled(): void
    {
        [$subscriber, $context] = $this->subscriber(null, false);
        $criteria = new Criteria();
        $event = new ProductPageCriteriaEvent('0191d3d2c1ce7a2ba9d1f2f2c8b1a001', $criteria, $context);

        $subscriber->onProductPageCriteria($event);

        self::assertFalse($criteria->hasAssociation('categories'));
    }

    public function testCheckoutContextContainsPricedVariantItemsAndQuantity(): void
    {
        [$subscriber, $context] = $this->subscriber();
        $cart = new Cart('token');
        $cart->setPrice(new CartPrice(25, 30, 30, new CalculatedTaxCollection(), new TaxRuleCollection(), CartPrice::TAX_STATE_GROSS));
        $item = new LineItem('line-1', LineItem::PRODUCT_LINE_ITEM_TYPE, '0191d3d2c1ce7a2ba9d1f2f2c8b1a009', 2);
        $item->setLabel('Variant A');
        $item->setPayload(['productNumber' => 'Variant-A']);
        $item->setPrice($this->price(15, 2));
        $cart->add($item);
        $page = new CheckoutConfirmPage();
        $page->setCart($cart);
        $request = Request::create('/checkout/confirm');
        $request->attributes->set('_route', 'frontend.checkout.confirm.page');
        $event = new StorefrontRenderEvent('view', ['page' => $page], $request, $context);

        $subscriber->onStorefrontRender($event);

        $checkout = $event->getParameters()['axitraceCheckoutContext'];
        self::assertSame(2, $checkout['quantity']);
        self::assertSame(30.0, $checkout['value']);
        self::assertSame('Variant-A', $checkout['items'][0]['item_id']);
        self::assertSame('variant-a', $checkout['items'][0]['pinterest_id']);
        self::assertSame(15.0, $checkout['items'][0]['price']);
    }

    public function testMissingPageDoesNotCreateContext(): void
    {
        [$subscriber, $context] = $this->subscriber();
        $event = new StorefrontRenderEvent('view', [], Request::create('/'), $context);
        $subscriber->onStorefrontRender($event);

        self::assertArrayNotHasKey('axitraceProductContext', $event->getParameters());
        self::assertArrayNotHasKey('axitraceCheckoutContext', $event->getParameters());
    }

    public function testExtractionFailureIsLoggedAndExposedToTemplate(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('critical')->with(self::stringContains('product context initialization failed'));
        [$subscriber, $context] = $this->subscriber($logger);
        $page = new ProductPage(); // deliberately no product: getProduct() throws an Error
        $request = Request::create('/detail/x');
        $request->attributes->set('_route', 'frontend.detail.page');
        $event = new StorefrontRenderEvent('view', ['page' => $page], $request, $context);

        $subscriber->onStorefrontRender($event);

        $error = $event->getParameters()['axitraceProductContextError'];
        self::assertMatchesRegularExpression('/^(?:Error|TypeError): .*ProductPage/', $error);

        $template = file_get_contents(__DIR__ . '/../../../src/Resources/views/storefront/layout/meta.html.twig');
        self::assertIsString($template);
        self::assertStringContainsString('AxiTrace product context could not be loaded.', $template);
        self::assertStringNotContainsString("' + {{ axitraceProductContextError", $template, 'Exception details must not be rendered to shoppers.');
    }

    public function testFinishPageOfAPaidOrderCarriesTheServerSidePurchaseEventId(): void
    {
        [$subscriber, $context] = $this->subscriber(finishOrder: $this->finishOrder('paid'));
        $event = $this->finishPageEvent($context);

        $subscriber->onStorefrontRender($event);

        $parameters = $event->getParameters();
        self::assertSame('purchase', $parameters['axitraceConfig']['pageType']);
        self::assertSame(
            (new UuidV5Generator())->forOrder(OrderFixtures::ORDER_ID, OrderFixtures::TRANSACTION_ID),
            $parameters['axitracePurchaseContext']['eventId'],
        );
        self::assertSame('10042', $parameters['axitracePurchaseContext']['orderNumber']);
    }

    public function testFinishPageOfAnOrderAwaitingPaymentHasNoPurchaseContext(): void
    {
        [$subscriber, $context] = $this->subscriber(finishOrder: $this->finishOrder('open'));
        $event = $this->finishPageEvent($context);

        $subscriber->onStorefrontRender($event);

        self::assertArrayNotHasKey('axitracePurchaseContext', $event->getParameters());
        self::assertArrayNotHasKey('axitracePurchaseContextError', $event->getParameters());
    }

    public function testOnlyTheFinishPageCarriesAPurchaseContext(): void
    {
        [$subscriber, $context] = $this->subscriber(finishOrder: $this->finishOrder('paid'));
        $page = new CheckoutFinishPage();
        $page->setOrder($this->finishOrder('paid'));
        $request = Request::create('/checkout/confirm');
        $request->attributes->set('_route', 'frontend.checkout.confirm.page');
        $event = new StorefrontRenderEvent('view', ['page' => $page], $request, $context);

        $subscriber->onStorefrontRender($event);

        self::assertArrayNotHasKey('axitracePurchaseContext', $event->getParameters());
    }

    public function testPurchaseContextFailureIsLoggedAndExposedToTemplate(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('critical')->with(self::stringContains('purchase context initialization failed'));
        [$subscriber, $context] = $this->subscriber($logger, finishOrder: $this->finishOrder('paid'), repositoryFails: true);
        $event = $this->finishPageEvent($context);

        $subscriber->onStorefrontRender($event);

        self::assertStringContainsString('RuntimeException: database gone', $event->getParameters()['axitracePurchaseContextError']);
        self::assertArrayNotHasKey('axitracePurchaseContext', $event->getParameters());

        $template = file_get_contents(__DIR__ . '/../../../src/Resources/views/storefront/layout/meta.html.twig');
        self::assertIsString($template);
        self::assertStringContainsString('id="axitrace-purchase-context"', $template);
        self::assertStringContainsString('AxiTrace purchase context could not be loaded.', $template);
    }

    private function finishOrder(string $transactionState): OrderEntity
    {
        $order = OrderFixtures::order([OrderFixtures::lineItem(null)], [OrderFixtures::transaction($transactionState)]);
        $order->setSalesChannelId('sales-channel');

        return $order;
    }

    private function finishPageEvent(SalesChannelContext $context): StorefrontRenderEvent
    {
        $page = new CheckoutFinishPage();
        $page->setOrder(OrderFixtures::order([], []));
        $request = Request::create('/checkout/finish');
        $request->attributes->set('_route', 'frontend.checkout.finish.page');

        return new StorefrontRenderEvent('view', ['page' => $page], $request, $context);
    }

    /**
     * @param list<string>         $excludedGroups
     * @param array<string, mixed> $extraConfig    more system_config values (key => value)
     *
     * @return array{StorefrontSubscriber, SalesChannelContext}
     */
    private function subscriber(
        ?LoggerInterface $logger = null,
        bool $enabled = true,
        array $excludedGroups = [],
        ?OrderEntity $finishOrder = null,
        bool $repositoryFails = false,
        array $extraConfig = [],
    ): array {
        $configService = $this->createMock(SystemConfigService::class);
        $configService->method('get')->willReturnCallback(static fn (string $key) => \array_key_exists($key, $extraConfig) ? $extraConfig[$key] : match ($key) {
            'AxitraceShopware6.config.enabled' => $enabled,
            'AxitraceShopware6.config.excludedCustomerGroups' => $excludedGroups,
            'AxitraceShopware6.config.publicKey' => 'pk_test_abcdef1234567890abcdef1234567890',
            'AxitraceShopware6.config.pinterestCatalogIdMode' => 'product_number_lowercase',
            default => null,
        });
        $logger ??= $this->createStub(LoggerInterface::class);
        $router = $this->createMock(UrlGeneratorInterface::class);
        $router->method('generate')->willReturnCallback(static fn (string $name): string => match ($name) {
            'frontend.axitrace.tracking-status' => '/en/axitrace/tracking-status',
            default => '/en/axitrace/storefront-context',
        });
        $currency = new CurrencyEntity();
        $currency->setIsoCode('EUR');
        $context = $this->createMock(SalesChannelContext::class);
        $context->method('getSalesChannelId')->willReturn('sales-channel');
        $context->method('getCurrency')->willReturn($currency);

        $context->method('getContext')->willReturn(Context::createDefaultContext());

        $config = new PluginConfig($configService, new AxitraceCrypto('secret'), $logger);

        $orderRepository = $this->createMock(EntityRepository::class);
        $orderRepository->method('search')->willReturnCallback(static function (Criteria $criteria) use ($finishOrder, $repositoryFails): EntitySearchResult {
            if ($repositoryFails) {
                throw new \RuntimeException('database gone');
            }
            $orders = new OrderCollection($finishOrder !== null ? [$finishOrder] : []);

            return new EntitySearchResult('order', $orders->count(), $orders, null, $criteria, Context::createDefaultContext());
        });

        return [new StorefrontSubscriber(
            $config,
            new PinterestCatalogIdResolver(),
            new CustomerGroupExclusion($config),
            $router,
            $logger,
            new PurchaseContextProvider(
                $orderRepository,
                $config,
                new ConsentGate(),
                new CustomerGroupExclusion($config),
                new OrderEventNormalizer(),
                new PinterestCatalogIdResolver(),
                new PaidTransactionResolver(),
                new UuidV5Generator(),
            ),
        ), $context];
    }

    private function price(float $unit, int $quantity = 1): CalculatedPrice
    {
        return new CalculatedPrice($unit, $unit * $quantity, new CalculatedTaxCollection(), new TaxRuleCollection(), $quantity);
    }
}
