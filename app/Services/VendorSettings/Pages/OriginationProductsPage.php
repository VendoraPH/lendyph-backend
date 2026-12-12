<?php

namespace App\Services\VendorSettings\Pages;

use App\Models\OriginationProductSetting;

/** Loan Origination's per-product settings: each product's own business setup, so a summary. */
final class OriginationProductsPage extends SettingsPage
{
    public function key(): string
    {
        return 'origination_products';
    }

    public function label(): string
    {
        return 'Loan Origination products';
    }

    public function fields(): array
    {
        $total = OriginationProductSetting::query()->count();
        $online = OriginationProductSetting::query()->where('online', true)->count();

        return [
            self::summary('products', 'Products offered online', $total === 0 ? 'None set' : $online.' of '.self::countOf($total, 'product').' online'),
        ];
    }
}
