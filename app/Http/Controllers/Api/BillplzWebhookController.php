<?php

namespace App\Http\Controllers\Api;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Payment;
use App\Services\BillplzService;
use App\Notifications\PaymentReviewed;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Services\PaymentSettlement;

class BillplzWebhookController extends Controller
{
    public function __invoke(Request $request, BillplzService $billplz, PaymentSettlement $settlement)
    {
        $params = $request->post();

        if (! $billplz->verifySignature($params)) {
            Log::warning('Billplz callback: invalid signature', ['bill' => $params['id'] ?? null]);

            ActivityLog::record(
                'security.billplz_invalid_signature',
                'Billplz callback with an invalid signature',
                null,
                ['bill_id' => $params['id'] ?? null],
            );

            return response()->json(['message' => 'Invalid signature.'], 403);
        }

        $paid = ($params['paid'] ?? 'false') === 'true' && ($params['state'] ?? '') === 'paid';

            DB::transaction(function () use ($params, $paid, $settlement) {
                $payment = Payment::where('billplz_bill_id', $params['id'] ?? null)
                    ->lockForUpdate()
                    ->first();

                // Unknown bill or not a paid callback: acknowledge so Billplz stops retrying
                if (! $payment || ! $paid) {
                    return;
                }

                $settlement->settle($payment, (int) ($params['paid_amount'] ?? 0), 'billplz');
            });

        return response()->json(['status' => 'ok']);
    }
}