<?php

declare(strict_types=1);

namespace AxitraceShopware6\Relay\Core;

/**
 * The relay entry point a platform adapter calls once it has seen the store's
 * relay query parameter: refuse what is not allowed, then serve the op.
 *
 *   c  GET   forwarded to /sdk-config
 *   s  POST  forwarded to /track, plus the cookie keep
 *   l  GET   the bundled SDK build
 *   k  POST  the cookie keep alone (204)
 *
 * Without well-formed relay credentials the relay is off (404). When ingestion
 * failed SelfThrottle::FAILURE_LIMIT times in the window, `c` and `s` answer 503
 * at once.
 */
final class RelayHandler
{
    public function __construct(private readonly PlatformAdapter $platform)
    {
    }

    public function handle(RelayRequest $request): RelayResponse
    {
        $refusal = $request->refusal();
        if ($refusal !== null) {
            return $refusal;
        }
        $config = $this->platform->relayConfig();
        if (!$config->isEnabled()) {
            return RelayResponse::error(404, 'relay_off');
        }

        $op = $request->op();
        if ($op === RelayOp::Library) {
            return RelayLibrary::serve($request, $config->libraryFile, $this->platform);
        }
        if ($op === RelayOp::Keep) {
            return new RelayResponse(204, array_merge([['Cache-Control', 'no-store']], CookieKeeper::headers($request, $this->platform->now())), '');
        }

        $throttle = new SelfThrottle($this->platform);
        if ($throttle->isThrottled()) {
            return RelayResponse::error(503, 'relay_unavailable')->withHeaders([['Retry-After', (string) SelfThrottle::WINDOW_SECONDS]]);
        }
        $answer = (new RelayForwarder($this->platform, $throttle))->forward($request, $config);

        return $op === RelayOp::Send ? $answer->withHeaders(CookieKeeper::headers($request, $this->platform->now())) : $answer;
    }

    /** Handles the request, emits the answer and ends the request. */
    public function run(RelayRequest $request): never
    {
        $this->platform->emit($this->handle($request));
    }
}
