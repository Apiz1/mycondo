<?php

namespace App\Enums;

enum PaymentMethod: string
{
    case Transfer = 'transfer';
    case Billplz = 'billplz';
    case Stripe = 'stripe';
}