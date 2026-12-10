<?php

namespace App\Console\Commands;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Services\OnlinePaymentCanceller;
use Illuminate\Console\Command;
use RuntimeException;

class CancelStaleOnlinePayments extends Command
{
    protected $signature = 'payments:cancel-stale {--hours=24}';

    protected $description = 'Cancel online payments that were started but never completed';

    public function handle(OnlinePaymentCanceller $canceller): int
    {
        $hours = (int) $this->option('hours');

        $stale = Payment::query()
            ->where('status', PaymentStatus::Pending->value)
            ->whereIn('method', [PaymentMethod::Billplz->value, PaymentMethod::Stripe->value])
            ->where('created_at', '<', now()->subHours($hours))
            ->get();

        $cancelled = 0;

        foreach ($stale as $payment) {
            try {
                if ($canceller->cancel($payment, "Cancelled automatically: not completed within {$hours} hours")) {
                    $cancelled++;
                }
            } catch (RuntimeException $e) {
                // Gateway unreachable: leave it pending, the next run tries again
                report($e);
            }
        }

        $this->info("Cancelled {$cancelled} of {$stale->count()} stale online payments.");

        return self::SUCCESS;
    }
}