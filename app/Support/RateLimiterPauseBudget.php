<?php

namespace App\Support;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use WeakReference;

/**
 * The total time one request may pause for the rate limiter's deadlock retries
 * (RateLimiterStore). The retry cap is per store call, and a sign-in makes
 * about 18 of them across its limits, so without this a contended request
 * could pause for about 2 s. Once the budget is spent, contention answers 409
 * at once.
 *
 * Bound scoped, so Octane and the queue worker start each request or job with
 * a fresh one. It also starts afresh when the container's request changes, so
 * requests that share one application (tests) each get their own.
 */
final class RateLimiterPauseBudget
{
    public const MILLISECONDS = 250;

    private int $spent = 0;

    /** @var WeakReference<Request>|null */
    private ?WeakReference $request = null;

    public function __construct(private readonly int $milliseconds = self::MILLISECONDS) {}

    /** Charge a pause to this request's budget; false, charging nothing, when it doesn't fit. */
    public function take(int $milliseconds): bool
    {
        $request = $this->currentRequest();

        if ($this->request?->get() !== $request) {
            $this->request = $request === null ? null : WeakReference::create($request);
            $this->spent = 0;
        }

        if ($this->spent + $milliseconds > $this->milliseconds) {
            return false;
        }

        $this->spent += $milliseconds;

        return true;
    }

    private function currentRequest(): ?Request
    {
        $container = Container::getInstance();

        return $container->bound('request') ? $container->make('request') : null;
    }
}
