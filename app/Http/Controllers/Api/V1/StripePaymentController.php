<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\PaymentResource;
use App\Models\ActivityLog;
use App\Models\Invoice;
use App\Services\StripeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

class StripePaymentController extends Controller
{
    public function store(Request $request, Invoice $invoice, StripeService $stripe)
    {
        Gate::authorize('pay', $invoice);

        $client = $request->validate([
        'client' => ['sometimes', 'in:web,mobile'],
        ])['client'] ?? 'web';

        try {
            return DB::transaction(function () use ($request, $invoice, $stripe, $client) {
                $invoice = Invoice::with('unit')->whereKey($invoice->id)->lockForUpdate()->first();

                if ($invoice->status === InvoiceStatus::Paid) {
                    return response()->json(['message' => 'This invoice is already paid.'], 409);
                }

                $pending = $invoice->payments()->where('status', PaymentStatus::Pending->value)->first();

                if ($pending) {
                    if ($pending->method === PaymentMethod::Stripe && $pending->stripe_url) {
                        return new PaymentResource($pending);
                    }

                    return response()->json(['message' => 'A payment for this invoice is already awaiting review.'], 409);
                }

                $payment = $invoice->payments()->create([
                    'paid_by' => $request->user()->id,
                    'method' => PaymentMethod::Stripe,
                    'amount' => $invoice->amount,
                    'status' => PaymentStatus::Pending,
                ]);

                $session = $stripe->createCheckoutSession($payment, $invoice, $request->user(), $client);

                $payment->update([
                    'stripe_session_id' => $session['id'],
                    'stripe_url' => $session['url'],
                ]);

                ActivityLog::record('payment.stripe_started', "Stripe payment started for invoice #{$invoice->id}", $payment);

                return new PaymentResource($payment);
            });
        } catch (RuntimeException $e) {
            report($e);

            return response()->json(['message' => 'The payment gateway is unavailable. Please try again.'], 502);
        }
    }
}