<?php

namespace Tests\Feature\Invoices;

use App\Enums\InvoiceStatus;
use App\Enums\Role;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * The stored invoice status only decides cancelled vs. active; whether an
 * active invoice is paid must always follow its recorded payments, both
 * when payments change and when the invoice's charges are edited.
 */
class InvoicePaymentStatusTest extends TestCase
{
    use RefreshDatabase;

    private function accountant(): User
    {
        return User::factory()->create(['role' => Role::Accountant]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function editPayload(Invoice $invoice, array $overrides = []): array
    {
        return [
            'rent_amount' => $invoice->rent_amount,
            'utility_amount' => $invoice->utility_amount,
            'late_fee_amount' => $invoice->late_fee_amount,
            'discount_amount' => $invoice->discount_amount,
            'due_date' => $invoice->due_date->toDateString(),
            'status' => $invoice->status->value,
            ...$overrides,
        ];
    }

    public function test_raising_the_charges_on_a_paid_invoice_reopens_it(): void
    {
        $invoice = Invoice::factory()->create(['rent_amount' => 300, 'utility_amount' => 0]);
        Payment::factory()->create(['invoice_id' => $invoice->id, 'amount' => 300]);
        $invoice->refresh();
        $this->assertSame(InvoiceStatus::Paid, $invoice->status);

        $this->actingAs($this->accountant())
            ->put("/invoices/{$invoice->id}", $this->editPayload($invoice, ['utility_amount' => 40]))
            ->assertRedirect("/invoices/{$invoice->id}");

        $invoice->refresh();
        $this->assertSame('340.00', $invoice->total_amount);
        $this->assertSame(InvoiceStatus::Unpaid, $invoice->status);
        $this->assertNull($invoice->paid_at);
        $this->assertSame('partial', $invoice->paymentStatus());

        // It now shows up under "Partially paid", not "Paid".
        $this->get('/invoices?status=partial')->assertSee($invoice->invoice_number);
        $this->get('/invoices?status=paid')->assertDontSee($invoice->invoice_number);
    }

    public function test_lowering_the_total_to_the_amount_already_paid_settles_the_invoice(): void
    {
        $invoice = Invoice::factory()->create(['rent_amount' => 300, 'utility_amount' => 25]);
        $payment = Payment::factory()->create([
            'invoice_id' => $invoice->id,
            'amount' => 300,
            'paid_at' => now()->subDays(3),
        ]);
        $invoice->refresh();
        $this->assertSame(InvoiceStatus::Unpaid, $invoice->status);

        $this->actingAs($this->accountant())
            ->put("/invoices/{$invoice->id}", $this->editPayload($invoice, ['discount_amount' => 25]))
            ->assertRedirect("/invoices/{$invoice->id}");

        $invoice->refresh();
        $this->assertSame(InvoiceStatus::Paid, $invoice->status);
        $this->assertTrue($invoice->paid_at->isSameDay($payment->paid_at));
        $this->assertSame(0, Invoice::overdue()->whereKey($invoice->id)->count());
    }

    public function test_choosing_paid_without_payments_keeps_the_invoice_unpaid_and_explains_why(): void
    {
        $invoice = Invoice::factory()->create(['rent_amount' => 300, 'utility_amount' => 0]);

        $response = $this->actingAs($this->accountant())
            ->put("/invoices/{$invoice->id}", $this->editPayload($invoice, ['status' => 'paid']));

        $response->assertRedirect("/invoices/{$invoice->id}");
        $this->assertStringContainsString('balance of $300.00 remains', session('status'));

        $invoice->refresh();
        $this->assertSame(InvoiceStatus::Unpaid, $invoice->status);
        $this->assertNull($invoice->paid_at);

        // The audit log ends on the status the invoice actually has.
        $lastLog = Activity::where('subject_type', Invoice::class)
            ->where('subject_id', $invoice->id)
            ->latest('id')
            ->first();
        $this->assertSame('unpaid', $lastLog->properties['attributes']['status']);

        // Used to be a 500: the page formatted the missing paid_at.
        $this->get("/invoices/{$invoice->id}")->assertOk();
    }

    public function test_an_invoice_can_still_be_cancelled_and_reactivated_from_the_edit_form(): void
    {
        $invoice = Invoice::factory()->create(['rent_amount' => 300, 'utility_amount' => 0]);
        Payment::factory()->create(['invoice_id' => $invoice->id, 'amount' => 300]);
        $invoice->refresh();
        $accountant = $this->accountant();

        $this->actingAs($accountant)
            ->put("/invoices/{$invoice->id}", $this->editPayload($invoice, ['status' => 'cancelled']));
        $this->assertSame(InvoiceStatus::Cancelled, $invoice->fresh()->status);

        // Reactivating as "unpaid" can't hide the payment that covers it.
        $this->actingAs($accountant)
            ->put("/invoices/{$invoice->id}", $this->editPayload($invoice->fresh(), ['status' => 'unpaid']));
        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
    }

    public function test_payments_cannot_be_recorded_against_a_cancelled_invoice(): void
    {
        $invoice = Invoice::factory()->cancelled()->create(['rent_amount' => 300, 'utility_amount' => 0]);

        $this->actingAs($this->accountant())
            ->from("/invoices/{$invoice->id}")
            ->post("/invoices/{$invoice->id}/payments", [
                'amount' => 100,
                'payment_method' => 'cash',
                'paid_at' => now()->toDateString(),
            ])
            ->assertRedirect("/invoices/{$invoice->id}")
            ->assertSessionHasErrors(['amount' => 'Payments cannot be recorded against a cancelled invoice.']);

        $this->assertSame(0, $invoice->payments()->count());
    }

    public function test_split_payments_with_cents_settle_the_invoice(): void
    {
        $invoice = Invoice::factory()->create(['rent_amount' => 300, 'utility_amount' => 0]);

        Payment::factory()->create(['invoice_id' => $invoice->id, 'amount' => 100.10]);
        Payment::factory()->create(['invoice_id' => $invoice->id, 'amount' => 199.90]);

        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
    }

    public function test_a_legacy_paid_invoice_without_paid_at_still_renders(): void
    {
        $invoice = Invoice::factory()->create(['rent_amount' => 300, 'utility_amount' => 0]);
        $invoice->updateQuietly(['status' => InvoiceStatus::Paid, 'paid_at' => null]);

        $accountant = $this->accountant();

        $this->actingAs($accountant)->get("/invoices/{$invoice->id}")->assertOk();
        $this->actingAs($accountant)->get("/invoices/{$invoice->id}/pdf")->assertOk();
    }
}
