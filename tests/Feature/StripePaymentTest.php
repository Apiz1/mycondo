<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Residency;
use App\Models\Unit;
use App\Models\UnitType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StripePaymentTest extends TestCase
{
    use RefreshDatabase;

    private User $resident;
    private Invoice $ownInvoice;
    private Invoice $otherInvoice;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.stripe.secret' => 'sk_test_fake',
            'services.stripe.webhook_secret' => 'whsec_test',
            'app.url' => 'https://api.test',
            'app.frontend_url' => 'https://web.test',
        ]);

        $type = UnitType::create(['name' => 'Standard', 'monthly_fee' => 150]);
        $ownUnit = Unit::create(['unit_type_id' => $type->id, 'block' => 'A', 'unit_number' => '1']);
        $otherUnit = Unit::create(['unit_type_id' => $type->id, 'block' => 'A', 'unit_number' => '2']);

        $this->resident = User::factory()->create(['role' => UserRole::Resident]);
        Residency::create(['user_id' => $this->resident->id, 'unit_id' => $ownUnit->id, 'relationship' => 'owner']);

        $this->ownInvoice = $this->makeInvoice($ownUnit);
        $this->otherInvoice = $this->makeInvoice($otherUnit);
    }

    private function makeInvoice(Unit $unit): Invoice
    {
        return Invoice::create([
            'unit_id' => $unit->id,
            'period' => '2026-11-01',
            'amount' => 150,
            'due_date' => '2026-11-15',
            'status' => InvoiceStatus::Unpaid,
        ]);
    }

    private function fakeStripe(): void
    {
        Http::fake([
            'api.stripe.com/*' => Http::response([
                'id' => 'cs_test_123',
                'url' => 'https://checkout.stripe.com/c/pay/cs_test_123',
            ], 200),
        ]);
    }

    private function pendingStripePayment(PaymentStatus $status = PaymentStatus::Pending): Payment
    {
        return Payment::create([
            'invoice_id' => $this->ownInvoice->id,
            'paid_by' => $this->resident->id,
            'method' => PaymentMethod::Stripe,
            'amount' => 150,
            'status' => $status,
            'stripe_session_id' => 'cs_test_123',
            'stripe_url' => 'https://checkout.stripe.com/c/pay/cs_test_123',
        ]);
    }

    private function eventPayload(array $session = [], string $type = 'checkout.session.completed'): string
    {
        return json_encode([
            'id' => 'evt_test_1',
            'type' => $type,
            'data' => ['object' => array_merge([
                'id' => 'cs_test_123',
                'payment_status' => 'paid',
                'amount_total' => 15000,
            ], $session)],
        ]);
    }

    private function sendWebhook(string $payload, ?string $signature = null)
    {
        $signature ??= 't='.time().',v1='.hash_hmac('sha256', time().'.'.$payload, 'whsec_test');

        return $this->call('POST', '/api/webhooks/stripe', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $signature,
        ], $payload);
    }

    public function test_resident_can_start_a_stripe_payment(): void
    {
        Sanctum::actingAs($this->resident);
        $this->fakeStripe();

        $this->postJson("/api/v1/invoices/{$this->ownInvoice->id}/pay/stripe")
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending');

        $this->assertDatabaseHas('payments', [
            'invoice_id' => $this->ownInvoice->id,
            'stripe_session_id' => 'cs_test_123',
            'stripe_url' => 'https://checkout.stripe.com/c/pay/cs_test_123',
        ]);

        Http::assertSent(fn ($request) => $request['line_items'][0]['price_data']['unit_amount'] == 15000
            && $request['line_items'][0]['price_data']['currency'] === 'myr');
    }

    public function test_starting_twice_reuses_the_same_session(): void
    {
        Sanctum::actingAs($this->resident);
        $this->fakeStripe();

        $this->postJson("/api/v1/invoices/{$this->ownInvoice->id}/pay/stripe")->assertCreated();
        $this->postJson("/api/v1/invoices/{$this->ownInvoice->id}/pay/stripe")->assertOk();

        Http::assertSentCount(1);
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_resident_cannot_pay_another_units_invoice_with_stripe(): void
    {
        Sanctum::actingAs($this->resident);

        $this->postJson("/api/v1/invoices/{$this->otherInvoice->id}/pay/stripe")->assertForbidden();
    }

    public function test_a_stripe_failure_leaves_no_payment_behind(): void
    {
        Http::fake(['api.stripe.com/*' => Http::response(['error' => 'down'], 500)]);
        Sanctum::actingAs($this->resident);

        $this->postJson("/api/v1/invoices/{$this->ownInvoice->id}/pay/stripe")->assertStatus(502);

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_a_valid_webhook_approves_the_payment_and_pays_the_invoice(): void
    {
        $payment = $this->pendingStripePayment();

        $this->sendWebhook($this->eventPayload())->assertOk();

        $this->assertSame(PaymentStatus::Approved, $payment->fresh()->status);
        $this->assertSame(InvoiceStatus::Paid, $this->ownInvoice->fresh()->status);
    }

    public function test_a_replayed_webhook_changes_nothing(): void
    {
        $payment = $this->pendingStripePayment();
        $payload = $this->eventPayload();

        $this->sendWebhook($payload)->assertOk();
        $verifiedAt = $payment->fresh()->verified_at;

        $this->sendWebhook($payload)->assertOk();

        $this->assertEquals($verifiedAt, $payment->fresh()->verified_at);
        $this->assertSame(InvoiceStatus::Paid, $this->ownInvoice->fresh()->status);
    }

    public function test_a_webhook_with_an_invalid_signature_is_rejected(): void
    {
        $payment = $this->pendingStripePayment();

        $this->sendWebhook($this->eventPayload(), 't='.time().',v1=not-a-real-signature')
            ->assertStatus(400);

        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertSame(InvoiceStatus::Unpaid, $this->ownInvoice->fresh()->status);
    }

    public function test_a_webhook_with_a_missing_signature_is_rejected(): void
    {
        $this->pendingStripePayment();

        $this->call('POST', '/api/webhooks/stripe', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $this->eventPayload())->assertStatus(400);
    }

    public function test_an_unpaid_session_leaves_the_payment_pending(): void
    {
        $payment = $this->pendingStripePayment();

        $this->sendWebhook($this->eventPayload(['payment_status' => 'unpaid']))->assertOk();

        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
    }

    public function test_other_event_types_are_ignored(): void
    {
        $payment = $this->pendingStripePayment();

        $this->sendWebhook($this->eventPayload([], 'checkout.session.expired'))->assertOk();

        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
    }

    public function test_a_webhook_with_the_wrong_amount_leaves_the_payment_pending(): void
    {
        $payment = $this->pendingStripePayment();

        $this->sendWebhook($this->eventPayload(['amount_total' => 100]))->assertOk();

        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertSame(InvoiceStatus::Unpaid, $this->ownInvoice->fresh()->status);
    }

    public function test_a_webhook_for_an_unknown_session_is_acknowledged_and_ignored(): void
    {
        $this->sendWebhook($this->eventPayload(['id' => 'cs_unknown']))->assertOk();

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_a_payment_that_arrives_after_a_cancel_is_still_approved(): void
    {
        $payment = $this->pendingStripePayment(PaymentStatus::Cancelled);

        $this->sendWebhook($this->eventPayload())->assertOk();

        $this->assertSame(PaymentStatus::Approved, $payment->fresh()->status);
        $this->assertSame(InvoiceStatus::Paid, $this->ownInvoice->fresh()->status);
    }

    public function test_a_late_payment_for_an_already_paid_invoice_stays_cancelled(): void
    {
        $payment = $this->pendingStripePayment(PaymentStatus::Cancelled);
        $this->ownInvoice->update(['status' => InvoiceStatus::Paid]);

        $this->sendWebhook($this->eventPayload())->assertOk();

        $this->assertSame(PaymentStatus::Cancelled, $payment->fresh()->status);
        $this->assertSame(InvoiceStatus::Paid, $this->ownInvoice->fresh()->status);
    }
}