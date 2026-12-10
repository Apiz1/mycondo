<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentStatus;
use App\Models\ActivityLog;
use App\Models\Invoice;
use App\Models\Payment;
use App\Notifications\PaymentReviewed;
use Illuminate\Support\Facades\Log;

/**
 * Called by the gateway webhooks, inside their transaction, with the payment row already locked.
 */
class PaymentSettlement
{
    public function settle(Payment $payment, int $paidSen, string $gateway): void
    {
        // A payment we cancelled can still be paid (Billplz revives deleted bills when the customer pays)
        $late = $payment->status === PaymentStatus::Cancelled;

        if ($payment->status !== PaymentStatus::Pending && ! $late) {
            return; // already handled
        }

        if ($late) {
            $invoice = Invoice::whereKey($payment->invoice_id)->lockForUpdate()->first();

            if ($invoice->status === InvoiceStatus::Paid) {
                Log::error("{$gateway} webhook: cancelled payment was paid but the invoice is already paid", [
                    'payment' => $payment->id,
                ]);

                ActivityLog::record(
                    'security.late_duplicate_payment',
                    "Cancelled payment #{$payment->id} was paid, but the invoice is already paid. A refund is needed.",
                    $payment,
                    ['gateway' => $gateway, 'received' => $paidSen],
                );

                return;
            }
        }

        $expectedSen = (int) round(((float) $payment->amount) * 100);

        if ($paidSen !== $expectedSen) {
            Log::error("{$gateway} webhook: amount mismatch", [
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

            return; // left as it is for the committee to look at
        }

        $payment->update([
            'status' => PaymentStatus::Approved,
            'verified_at' => now(),
            'review_note' => null,
        ]);

        $payment->invoice()->update(['status' => InvoiceStatus::Paid->value]);

        ActivityLog::record(
            "payment.{$gateway}_paid",
            ucfirst($gateway)." payment received for payment #{$payment->id}",
            $payment,
        );

        if ($late) {
            ActivityLog::record(
                'payment.paid_after_cancel',
                "Payment #{$payment->id} was cancelled but then paid, so it was approved.",
                $payment,
            );
        }

        $payment->payer->notify(new PaymentReviewed($payment));
    }
}