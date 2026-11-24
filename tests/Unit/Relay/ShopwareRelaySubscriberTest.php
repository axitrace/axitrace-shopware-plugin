<?php

declare(strict_types=1);

namespace AxitraceShopware6\Tests\Unit\Relay;

use AxitraceShopware6\Relay\Core\ProxySigner;
use AxitraceShopware6\Relay\Core\RelayCredentials;
use AxitraceShopware6\Relay\ShopwareRelaySubscriber;
use PHPUnit\Framework\TestCase;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\EventListener\RouterListener;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Which requests the Shopware relay takes over, what it forwards and what it
 * answers; every other request goes on to routing untouched.
 */
final class ShopwareRelaySubscriberTest extends TestCase
{
    private RelayTestShop $shop;

    /** @var list<array{method: string, url: string, options: array<string, mixed>}> */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->shop = new RelayTestShop($this->createMock(SystemConfigService::class));
        $this->sent = [];
    }

    private function subscriber(MockResponse ...$answers): ShopwareRelaySubscriber
    {
        $answers = $answers !== [] ? $answers : [new MockResponse('{"ok":true}', ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']])];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$answers): MockResponse {
            $this->sent[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return array_shift($answers) ?? new MockResponse('{}');
        });

        return new ShopwareRelaySubscriber($this->shop->adapter($http), $this->shop->config, $this->shop);
    }

    private function credentials(): RelayCredentials
    {
        $credentials = $this->shop->config->getRelayCredentials();
        self::assertNotNull($credentials);

        return $credentials;
    }

    /**
     * @param array<string, string> $cookies
     */
    private function storefrontRequest(string $uri, string $method = 'GET', array $cookies = [], string $body = ''): Request
    {
        $request = Request::create('https://shop.example' . $uri, $method, [], $cookies, [], ['REMOTE_ADDR' => '203.0.113.7', 'HTTP_USER_AGENT' => 'Mozilla/5.0 Test', 'HTTP_X_FORWARDED_FOR' => '9.9.9.9', 'CONTENT_TYPE' => 'application/json'], $body);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID, RelayTestShop::CHANNEL);

        return $request;
    }

    private function dispatch(ShopwareRelaySubscriber $subscriber, Request $request): RequestEvent
    {
        $event = new RequestEvent($this->createMock(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
        $subscriber->onKernelRequest($event);

        return $event;
    }

    public function testItRunsBeforeSessionStartAndRouting(): void
    {
        [, $priority] = ShopwareRelaySubscriber::getSubscribedEvents()[KernelEvents::REQUEST];
        $routerPriority = RouterListener::getSubscribedEvents()[KernelEvents::REQUEST][0][1];

        self::assertGreaterThan(40, $priority, 'Shopware starts the storefront session at 40');
        self::assertGreaterThan($routerPriority, $priority);
    }

    public function testASendIsForwardedSignedAndKeepsTheVisitorCookie(): void
    {
        $this->shop->configured();
        $param = $this->credentials()->param;
        $subscriber = $this->subscriber();

        $event = $this->dispatch($subscriber, $this->storefrontRequest('/?' . $param . '=s', 'POST', ['vt_vid' => 'vid_abcdefgh12', 'session-' => 'shopware-session'], '{"event":"page.view"}'));

        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"ok":true}', $response->getContent());
        self::assertCount(1, $this->sent);
        self::assertSame('https://stat.axitrace.com/track', $this->sent[0]['url']);
        $headers = implode("\n", $this->sent[0]['options']['headers']);
        self::assertStringContainsString('cookie: vt_vid=vid_abcdefgh12', strtolower($headers));
        self::assertStringNotContainsString('shopware-session', $headers, 'the shop session never leaves the shop');
        self::assertStringNotContainsString('9.9.9.9', $headers, 'never a visitor-written forwarding header');
        self::assertStringContainsString(strtolower(ProxySigner::HEADER_IP) . ': 203.0.113.7', strtolower($headers));
        $cookies = $response->headers->getCookies();
        self::assertSame(['vt_vid'], array_map(static fn ($cookie) => $cookie->getName(), $cookies));
        self::assertTrue($cookies[0]->isSecure());
    }

    public function testTheKeepOpAnswers204WithTheCookieAndAGetOfItIsRefused(): void
    {
        $this->shop->configured();
        $param = $this->credentials()->param;
        $subscriber = $this->subscriber();

        $kept = $this->dispatch($subscriber, $this->storefrontRequest('/?' . $param . '=k', 'POST', ['vt_vid' => 'vid_abcdefgh12']))->getResponse();
        self::assertNotNull($kept);
        self::assertSame(204, $kept->getStatusCode());
        self::assertCount(1, $kept->headers->getCookies());

        $refused = $this->dispatch($subscriber, $this->storefrontRequest('/?' . $param . '=k', 'GET', ['vt_vid' => 'vid_abcdefgh12']))->getResponse();
        self::assertNotNull($refused);
        self::assertSame(405, $refused->getStatusCode(), 'a page cache stores GET answers: no Set-Cookie on a GET');
        self::assertSame([], $refused->headers->getCookies());
        self::assertSame([], $this->sent);
    }

    public function testWithoutTheSecretKeyARelayRequestIs404(): void
    {
        $this->shop->configured();
        unset($this->shop->stored['AxitraceShopware6.config.secretKey|']);
        $param = $this->credentials()->param;

        $response = $this->dispatch($this->subscriber(), $this->storefrontRequest('/?' . $param . '=c'))->getResponse();

        self::assertNotNull($response);
        self::assertSame(404, $response->getStatusCode());
        self::assertSame([], $this->sent);
    }

    public function testOtherRequestsAreLeftToShopware(): void
    {
        $this->shop->configured();
        $param = $this->credentials()->param;
        $subscriber = $this->subscriber();

        self::assertNull($this->dispatch($subscriber, $this->storefrontRequest('/'))->getResponse(), 'the home page');
        self::assertNull($this->dispatch($subscriber, $this->storefrontRequest('/detail/1?' . $param . '=c'))->getResponse(), 'not the storefront home URL');
        self::assertNull($this->dispatch($subscriber, $this->storefrontRequest('/?other=c'))->getResponse(), 'not the relay parameter');
        $api = Request::create('https://shop.example/?' . $param . '=c');
        self::assertNull($this->dispatch($subscriber, $api)->getResponse(), 'no Sales Channel: not a storefront request');
        $sub = new RequestEvent($this->createMock(HttpKernelInterface::class), $this->storefrontRequest('/?' . $param . '=c'), HttpKernelInterface::SUB_REQUEST);
        $subscriber->onKernelRequest($sub);
        self::assertNull($sub->getResponse(), 'only the main request');
        self::assertSame([], $this->sent);
    }

    public function testAShopWithoutRelayCredentialsLeavesEveryRequestToShopware(): void
    {
        self::assertNull($this->dispatch($this->subscriber(), $this->storefrontRequest('/?nuzivok=c'))->getResponse());
    }

    public function testAFailingIngestionAnswers503AndIsLogged(): void
    {
        $this->shop->configured();
        $param = $this->credentials()->param;

        $response = $this->dispatch($this->subscriber(new MockResponse('', ['error' => 'connection refused'])), $this->storefrontRequest('/?' . $param . '=c'))->getResponse();

        self::assertNotNull($response);
        self::assertSame(503, $response->getStatusCode());
        self::assertNotSame([], array_filter($this->shop->logs, static fn (array $log): bool => $log[0] === 'error' && str_contains($log[1], 'unreachable')));
    }

    public function testTheSdkConfigIsForwardedWithTheStorePublicKey(): void
    {
        $this->shop->configured();
        $param = $this->credentials()->param;

        $this->dispatch($this->subscriber(), $this->storefrontRequest('/?' . $param . '=c&pk=pk_live_ffffffffffffffffffffffffffffffff&v=2'));

        self::assertSame('GET', $this->sent[0]['method']);
        self::assertSame('https://stat.axitrace.com/sdk-config?pk=' . RelayTestShop::PK . '&v=2', $this->sent[0]['url']);
    }
}
