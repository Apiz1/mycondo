<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Http\Client\ConnectionException;
use RuntimeException;

class BillplzService
{
    private function baseUrl(): string
    {
        return config('services.billplz.sandbox')
            ? 'https://www.billplz-sandbox.com/api/v3'
            : 'https://www.billplz.com/api/v3';
    }

   public function createBill(Payment $payment, Invoice $invoice, User $payer, string $client = 'web'): array
    {
        $callbackUrl = config('services.billplz.callback_url') ?: route('billplz.callback');
        $unit = $invoice->unit;
        $unitLabel = ($unit->block ? $unit->block.'-' : '').$unit->unit_number;

        $response = Http::withBasicAuth(config('services.billplz.key'), '')
            ->asForm()
            ->timeout(15)
            ->post($this->baseUrl().'/bills', [
                'collection_id' => config('services.billplz.collection_id'),
                'email' => $payer->email,
                'name' => $payer->name,
                'amount' => (int) round(((float) $payment->amount) * 100), // sen
                'callback_url' => $callbackUrl,
                'redirect_url' => \App\Support\PaymentReturnUrls::billplz($client, $payment->invoice_id),
                'description' => Str::limit("Maintenance fee {$invoice->period->format('F Y')} - Unit {$unitLabel}", 200, ''),
                'reference_1_label' => 'Payment',
                'reference_1' => (string) $payment->id,
            ]);

        if ($response->failed()) {
            throw new RuntimeException('Billplz error '.$response->status().': '.$response->body());
        }

        return $response->json();
    }

        /**
     * Deletes an unpaid bill. Returns true if the bill is now deleted (or already was),
     * false if it has been paid and so cannot be deleted.
     */
    public function voidBill(string $billId): bool
    {
        try {
            $bill = Http::withBasicAuth(config('services.billplz.key'), '')
                ->timeout(15)
                ->get($this->baseUrl()."/bills/{$billId}");

            if ($bill->failed()) {
                throw new RuntimeException('Billplz error '.$bill->status().': '.$bill->body());
            }

            $state = $bill->json('state');

            if ($state === 'paid') {
                return false;
            }

            if ($state === 'deleted') {
                return true;
            }

            $delete = Http::withBasicAuth(config('services.billplz.key'), '')
                ->timeout(15)
                ->delete($this->baseUrl()."/bills/{$billId}");
        } catch (ConnectionException $e) {
            throw new RuntimeException('Billplz is unreachable.', 0, $e);
        }

        // 422 means it was paid in the meantime
        if ($delete->status() === 422) {
            return false;
        }

        if ($delete->failed()) {
            throw new RuntimeException('Billplz error '.$delete->status().': '.$delete->body());
        }

        return true;
    }

    public function verifySignature(array $params, string $prefix = ''): bool
    {
        $key = config('services.billplz.x_signature_key');
        $received = $params['x_signature'] ?? null;

        if (! $key || ! $received) {
            return false;
        }

        unset($params['x_signature']);

        $pairs = $this->flatten($params, $prefix);
        usort($pairs, 'strcasecmp');

        $expected = hash_hmac('sha256', implode('|', $pairs), $key);

        return hash_equals($expected, (string) $received);
    }

    private function flatten(array $params, string $prefix = ''): array
    {
        $pairs = [];

        foreach ($params as $key => $value) {
            if (is_array($value)) {
                $pairs = array_merge($pairs, $this->flatten($value, $prefix.$key));
            } else {
                $pairs[] = $prefix.$key.(string) $value;
            }
        }

        return $pairs;
    }
}