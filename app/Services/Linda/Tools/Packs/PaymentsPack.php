<?php

namespace App\Services\Linda\Tools\Packs;

use App\Services\Linda\Answers\PaymentBreakdownAnswer;

/** Payments: collected amounts by date or by method. */
final class PaymentsPack extends LindaPack
{
    public static function tools(): array
    {
        return [PaymentBreakdownAnswer::class];
    }

    public static function pages(): array
    {
        return [
            'payment_history' => ['label' => 'Open Payment History', 'url' => '/payments/history', 'needs' => ['payments:view']],
        ];
    }
}
