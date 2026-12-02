<?php

namespace App\Http\Controllers\Api;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Payment;
use App\Notifications\PaymentReviewed;
use App\Services\StripeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class StripeWebhookController extends Controller
{
    public function __invoke(Request $request, StripeService $stripe)
    {
        $payload = $request->getContent();

        if (! $stripe->verifySignature($payload, $request->header('Stripe-Signature'))) {
            Log::warning('Stripe webhook: invalid signature');

            ActivityLog::record(
                'security.stripe_invalid_signature',
                'Stripe webhook with an invalid signature',
                null,
                [],
            );

            return response()->json(['message' => 'Invalid signature.'], 400);
        }

        $event = json_decode($payload, true) ?? [];
        $session = $event['data']['object'] ?? [];

        $paid = in_array($event['type'] ?? '', [
            'checkout.session.completed',
            'checkout.session.async_payment_succeeded',
        ]) && ($session['payment_status'] ?? '') === 'paid';

        // Other events: acknowledge so Stripe doesn't retry
        if (! $paid) {
            return response()->json(['status' => 'ignored']);
        }

        DB::transaction(function () use ($session) {
            $payment = Payment::where('stripe_session_id', $session['id'] ?? null)
                ->lockForUpdate()
                ->first();

            // Unknown session or already handled
            if (! $payment || $payment->status !== PaymentStatus::Pending) {
                return;
            }

            $paidSen = (int) ($session['amount_total'] ?? 0);
            $expectedSen = (int) round(((float) $payment->amount) * 100);

            if ($paidSen !== $expectedSen) {
                Log::error('Stripe webhook: amount mismatch', [
                    'payment' => $payment->id,
                    'expected' => $expectedSen,
                    'received' => $paidSen,
                ]);

                ActivityLog::record(
                    'security.amount_mismatch',
                    "Payment amount mismatch for payment #{$payment->id}",
                    $payment,
                    ['expected' => $expectedSen, 'received' => $paidSen],
                );

                return;
            }

            $payment->update([
                'status' => PaymentStatus::Approved,
                'verified_at' => now(),
            ]);

            $payment->invoice()->update(['status' => InvoiceStatus::Paid->value]);

            ActivityLog::record(
                'payment.stripe_paid',
                "Stripe payment received for payment #{$payment->id}",
                $payment,
            );

            $payment->payer->notify(new PaymentReviewed($payment));
        });

        return response()->json(['status' => 'ok']);
    }
}