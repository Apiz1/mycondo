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
use App\Services\PaymentSettlement;

class StripeWebhookController extends Controller
{
    public function __invoke(Request $request, BillplzService $billplz, PaymentSettlement $settlement)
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

            DB::transaction(function () use ($session, $settlement) {
                $payment = Payment::where('stripe_session_id', $session['id'] ?? null)
                    ->lockForUpdate()
                    ->first();

                if (! $payment) {
                    return;
                }

                $settlement->settle($payment, (int) ($session['amount_total'] ?? 0), 'stripe');
            });

        return response()->json(['status' => 'ok']);
    }
}