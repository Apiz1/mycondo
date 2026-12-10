<?php

namespace App\Services;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\ActivityLog;
use App\Models\Payment;
use Illuminate\Support\Facades\DB;
use LogicException;

class OnlinePaymentCanceller
{
    public function __construct(
        private BillplzService $billplz,
        private StripeService $stripe,
    ) {}

    /**
     * Voids an unpaid online payment at its gateway, then marks it cancelled.
     * Returns false if it cannot be cancelled (already completed or paid).
     * Throws RuntimeException if the gateway cannot be reached.
     */
    public function cancel(Payment $payment, string $reason): bool
    {
        return DB::transaction(function () use ($payment, $reason) {
            $payment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($payment->status === PaymentStatus::Cancelled) {
                return true;
            }

            if ($payment->status !== PaymentStatus::Pending) {
                return false;
            }

            // The gateway is asked first: marking it cancelled while the link is still payable could lose a payment
            $voided = match ($payment->method) {
                PaymentMethod::Billplz => $payment->billplz_bill_id
                    ? $this->billplz->voidBill($payment->billplz_bill_id)
                    : true,
                PaymentMethod::Stripe => $payment->stripe_session_id
                    ? $this->stripe->voidCheckoutSession($payment->stripe_session_id)
                    : true,
                default => throw new LogicException('Only online payments can be cancelled here.'),
            };

            if (! $voided) {
                return false; // already paid at the gateway: its webhook will settle it
            }

            $payment->update([
                'status' => PaymentStatus::Cancelled,
                'review_note' => $reason,
            ]);

            ActivityLog::record('payment.cancelled', "Payment #{$payment->id} cancelled: {$reason}", $payment);

            return true;
        });
    }
}