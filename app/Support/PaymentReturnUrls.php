<?php

namespace App\Support;

class PaymentReturnUrls
{
    public static function success(string $client, int|string $invoiceId): string
    {
        return $client === 'mobile'
            ? self::api('/payments/return?status=success')
            : self::web($invoiceId) . '?payment=success';
    }

    public static function cancel(string $client, int|string $invoiceId): string
    {
        return $client === 'mobile'
            ? self::api('/payments/return?status=cancelled')
            : self::web($invoiceId) . '?payment=cancelled';
    }

    public static function billplz(string $client, int|string $invoiceId): string
    {
        return $client === 'mobile'
            ? self::api('/payments/return')
            : self::web($invoiceId);
    }

    private static function web(int|string $invoiceId): string
    {
        return rtrim(config('app.frontend_url'), '/') . "/invoices/{$invoiceId}";
    }

    private static function api(string $path): string
    {
        return rtrim(config('app.url'), '/') . $path;
    }
}