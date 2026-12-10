<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use Illuminate\Database\Eloquent\Model;

class Payment extends Model
{
   protected $fillable = ['invoice_id', 'paid_by', 'verified_by', 'method', 'amount', 'status', 'proof_path', 'note', 'verified_at','billplz_bill_id','billplz_url','stripe_session_id','stripe_url','review_note'];
   
   protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'method' => PaymentMethod::class,
            'status' => PaymentStatus::class,
            'verified_at' => 'datetime',
        ];
    }

    public function invoice() { return $this->belongsTo(Invoice::class); }
    public function payer() { return $this->belongsTo(User::class, 'paid_by'); }
}
