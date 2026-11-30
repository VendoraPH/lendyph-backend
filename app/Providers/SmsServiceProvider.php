<?php

namespace App\Providers;

use App\Services\Sms\SmsGate;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

/**
 * Production refuses to boot with the owner's sign-off on and no Semaphore
 * key (SmsGate::PRODUCTION_REFUSAL), so a half-made go-live fails at deploy
 * instead of quietly logging texts it was meant to send.
 */
class SmsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $refusal = $this->app->make(SmsGate::class)->bootRefusal();

        if ($refusal !== null) {
            throw new RuntimeException($refusal);
        }
    }
}
