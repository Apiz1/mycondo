<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class StripeService
{
    public function createCheckoutSession(Payment $payment, Invoice $invoice, User $user, string $client = 'web'): array
    {
        try {
            $response = Http::withToken(config('services.stripe.secret'))
                ->asForm()
                ->post('https://api.stripe.com/v1/checkout/sessions', [
                    'mode' => 'payment',
                    'client_reference_id' => (string) $payment->id,
                    'customer_email' => $user->email,
                    'success_url' => \App\Support\PaymentReturnUrls::success($client, $invoice->id),
                    'cancel_url' => \App\Support\PaymentReturnUrls::cancel($client, $invoice->id),
                    'line_items' => [[
                        'quantity' => 1,
                        'price_data' => [
                            'currency' => 'myr',
                            'unit_amount' => (int) round(((float) $payment->amount) * 100),
                            'product_data' => ['name' => "Maintenance fee #{$invoice->id}"],
                        ],
                    ]],
                ]);
        } catch (ConnectionException $e) {
            throw new RuntimeException('Stripe is unreachable.', 0, $e);
        }

        // RuntimeException is what your controller already turns into a 502
        if ($response->failed()) {
            throw new RuntimeException('Stripe checkout session failed: '.$response->body());
        }

        return $response->json(); // contains 'id' and 'url'
    }

    public function verifySignature(string $payload, ?string $header, int $tolerance = 300): bool
    {
        if (! $header) {
            return false;
        }

        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $item) {
            [$key, $value] = array_pad(explode('=', $item, 2), 2, null);
            if ($key === 't') {
                $timestamp = $value;
            } elseif ($key === 'v1') {
                $signatures[] = $value;
            }
        }

        if (! $timestamp || ! $signatures || abs(time() - (int) $timestamp) > $tolerance) {
            return false;
        }

        $expected = hash_hmac('sha256', "{$timestamp}.{$payload}", config('services.stripe.webhook_secret'));

        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }

        /**
     * Expires an open Checkout Session. Returns true if it is now expired (or already was),
     * false if the customer has completed it, so it cannot be cancelled.
     */
    public function voidCheckoutSession(string $sessionId): bool
    {
        try {
            $expire = Http::withToken(config('services.stripe.secret'))
                ->asForm()
                ->post("https://api.stripe.com/v1/checkout/sessions/{$sessionId}/expire");

            if ($expire->successful()) {
                return true;
            }

            // Not expirable: ask Stripe why (already expired, or already completed)
            $session = Http::withToken(config('services.stripe.secret'))
                ->get("https://api.stripe.com/v1/checkout/sessions/{$sessionId}");
        } catch (ConnectionException $e) {
            throw new RuntimeException('Stripe is unreachable.', 0, $e);
        }

        if ($session->failed()) {
            throw new RuntimeException('Stripe error '.$session->status().': '.$session->body());
        }

        return match ($session->json('status')) {
            'expired' => true,
            'complete' => false,
            default => throw new RuntimeException('Stripe could not expire the session: '.$expire->body()),
        };
    }
}