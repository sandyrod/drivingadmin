<?php

namespace Tests\Feature;

use App\Models\Package;
use App\Models\Student;
use App\Models\StudentInvoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Ledger "+": one invoice can bill several packages/services, each with its quantity.
 */
class StudentInvoiceTest extends TestCase
{
    use RefreshDatabase;

    private string $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
        $this->today = now(config('app.school_timezone'))->toDateString();
    }

    private function makeStudent(?Package $package = null): Student
    {
        $student = new Student([
            'first_name' => 'Ana', 'last_name' => 'Test', 'address' => 'x', 'city' => 'NY', 'state' => 'NY',
            'zip_code' => '10001', 'phone' => '555', 'email' => 'ana@test.com',
            'transmission' => 'Automático', 'paid_amount' => 0,
        ]);
        if ($package) {
            $student->purchasePackage($package);
        }
        $student->save();

        return $student;
    }

    private function pkg(string $name, int $lessons, float $price, bool $service = false): Package
    {
        return Package::create([
            'name' => $name, 'lessons' => $lessons, 'price' => $price, 'is_active' => true, 'is_individual_service' => $service,
        ]);
    }

    public function test_one_invoice_bills_several_packages_and_services(): void
    {
        $student = $this->makeStudent($this->pkg('Basic 5', 5, 300));
        $lesson = $this->pkg('1 Lesson', 1, 60, true);
        $car = $this->pkg('Car for Road Test', 0, 150, true);

        $res = $this->postJson("/students/{$student->id}/charges", [
            'items' => [
                ['package_id' => $lesson->id, 'quantity' => 3],
                ['package_id' => $car->id, 'quantity' => 1],
            ],
            'charge_date' => $this->today,
            'notes' => 'Road test pack',
        ])->assertOk();

        $invoice = StudentInvoice::with('charges')->sole();
        $this->assertCount(2, $invoice->charges);
        $this->assertSame($invoice->number, $res->json('invoice.number'));
        $this->assertEquals(330, $res->json('invoice.amount'));

        $student->refresh();
        $this->assertEquals(630, (float) $student->plan_cost);
        $this->assertEquals(630, (float) $student->debt_amount);
        $this->assertSame(8, (int) $student->package_lessons);

        $this->get("/invoices/{$invoice->id}")->assertOk()
            ->assertSee($invoice->number)
            ->assertSee('1 Lesson')
            ->assertSee('Car for Road Test')
            ->assertSee('Qty')
            ->assertSee('$180.00', false)
            ->assertSee('$330.00', false)
            ->assertSee('Road test pack');

        // The student's full invoice lists every line
        $this->get("/students/{$student->id}/invoice")->assertOk()
            ->assertSee('Basic 5')->assertSee('1 Lesson')->assertSee('Car for Road Test')
            ->assertSee('$630.00 USD', false);
    }

    public function test_without_package_the_first_line_becomes_the_enrollment_package(): void
    {
        $student = $this->makeStudent();
        $basic = $this->pkg('Basic 5', 5, 300);
        $car = $this->pkg('Car for Road Test', 0, 150, true);

        $res = $this->postJson("/students/{$student->id}/charges", [
            'items' => [['package_id' => $basic->id, 'quantity' => 1], ['package_id' => $car->id, 'quantity' => 2]],
            'charge_date' => $this->today,
        ])->assertOk();

        $student->refresh();
        $this->assertSame($basic->id, $student->package_id);
        $this->assertEquals(600, (float) $student->plan_cost);
        $this->assertSame(1, $student->charges()->count());
        $this->assertEquals(300, $res->json('invoice.amount'));
    }

    public function test_a_single_package_without_enrollment_creates_no_extra_invoice(): void
    {
        $student = $this->makeStudent();
        $basic = $this->pkg('Basic 5', 5, 300);

        $this->postJson("/students/{$student->id}/charges", [
            'package_id' => $basic->id,   // old single-package payload still works
            'charge_date' => $this->today,
        ])->assertOk()->assertJsonPath('invoice', null);

        $this->assertSame($basic->id, $student->refresh()->package_id);
        $this->assertSame(0, StudentInvoice::count());
    }

    public function test_existing_charges_become_invoices_with_the_same_number(): void
    {
        $student = $this->makeStudent($this->pkg('Basic 5', 5, 300));
        // This migration and the later ones that change its tables
        \Illuminate\Support\Facades\Artisan::call('migrate:rollback', ['--path' => [
            'database/migrations/2026_12_07_000000_create_student_invoices_table.php',
            'database/migrations/2026_12_15_000000_add_discounts_void_and_road_test_services.php',
        ]]);
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasTable('student_invoices'));

        foreach ([7, 12] as $id) {
            \Illuminate\Support\Facades\DB::table('student_charges')->insert([
                'id' => $id, 'student_id' => $student->id, 'description' => "Old {$id}", 'lessons' => 1,
                'amount' => 50, 'charge_date' => '2026-11-25', 'notes' => "note {$id}",
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        \Illuminate\Support\Facades\Artisan::call('migrate');

        $this->assertEquals([7, 12], StudentInvoice::orderBy('id')->pluck('id')->all());
        $charge = \App\Models\StudentCharge::find(12);
        $this->assertSame(12, (int) $charge->student_invoice_id);
        $this->assertStringEndsWith('-012', $charge->number);
        $this->assertSame('note 12', $charge->invoice->notes);
        $this->assertEquals(50, (float) $charge->unit_price);

        // New invoices continue after the old ids
        $new = $student->addInvoice([['package' => $this->pkg('Extra', 1, 60), 'quantity' => 1]], $this->today);
        $this->assertGreaterThan(12, $new->id);
    }

    public function test_line_and_invoice_discounts(): void
    {
        $student = $this->makeStudent($this->pkg('Basic 5', 5, 300));
        $lesson = $this->pkg('1 Lesson', 1, 60, true);
        $car = $this->pkg('Car for Road Test', 0, 150, true);

        // 3 × 60 = 180 - 10% = 162; car 150 - $20 = 130; subtotal 292 - 10% = 262.80
        $res = $this->postJson("/students/{$student->id}/charges", [
            'items' => [
                ['package_id' => $lesson->id, 'quantity' => 3, 'discount_type' => 'percent', 'discount_value' => 10],
                ['package_id' => $car->id, 'quantity' => 1, 'discount_type' => 'amount', 'discount_value' => 20],
            ],
            'discount_type' => 'percent', 'discount_value' => 10,
            'charge_date' => $this->today,
        ])->assertOk();

        $this->assertEquals(262.80, $res->json('invoice.amount'));
        $invoice = StudentInvoice::with('charges')->sole();
        $this->assertEquals(29.20, (float) $invoice->discount_amount);
        $this->assertEquals(262.80, round((float) $invoice->charges->sum('amount'), 2));
        $this->assertEquals(562.80, (float) $student->refresh()->plan_cost);

        $this->get("/invoices/{$invoice->id}")->assertOk()
            ->assertSee('Discount 10%: -$18.00', false)
            ->assertSee('Discount $20.00: -$20.00', false)
            ->assertSee('Subtotal:')->assertSee('$292.00', false)
            ->assertSee('-$29.20', false)
            ->assertSee('$262.80', false);
    }

    public function test_discounts_cannot_go_over_the_amount_or_100_percent(): void
    {
        $student = $this->makeStudent($this->pkg('Basic 5', 5, 300));
        $lesson = $this->pkg('1 Lesson', 1, 60, true);

        $this->postJson("/students/{$student->id}/charges", [
            'items' => [['package_id' => $lesson->id, 'discount_type' => 'percent', 'discount_value' => 150]],
            'charge_date' => $this->today,
        ])->assertStatus(422)->assertJsonValidationErrors('items.0.discount_value');

        // A fixed amount bigger than the line just makes it free
        $this->postJson("/students/{$student->id}/charges", [
            'items' => [['package_id' => $lesson->id, 'discount_type' => 'amount', 'discount_value' => 500]],
            'charge_date' => $this->today,
        ])->assertOk()->assertJsonPath('invoice.amount', 0);
    }

    public function test_discounted_enrollment_package(): void
    {
        $student = $this->makeStudent();
        $basic = $this->pkg('Basic 5', 5, 300);

        $this->postJson("/students/{$student->id}/charges", [
            'items' => [['package_id' => $basic->id, 'discount_type' => 'amount', 'discount_value' => 50]],
            'charge_date' => $this->today,
        ])->assertOk();

        $this->assertEquals(250, (float) $student->refresh()->plan_cost);
    }

    private function invoiceFor(Student $student, Package $package, int $quantity = 1): StudentInvoice
    {
        $id = $this->postJson("/students/{$student->id}/charges", [
            'items' => [['package_id' => $package->id, 'quantity' => $quantity]],
            'charge_date' => $this->today,
        ])->assertOk()->json('invoice.db_id');

        return StudentInvoice::findOrFail($id);
    }

    public function test_voided_invoice_is_shown_but_does_not_count(): void
    {
        $student = $this->makeStudent($this->pkg('Basic 5', 5, 300));
        $invoice = $this->invoiceFor($student, $this->pkg('1 Lesson', 1, 60, true), 2);
        $this->assertEquals(420, (float) $student->refresh()->plan_cost);

        $res = $this->putJson("/invoices/{$invoice->id}/void")->assertOk()
            ->assertJsonPath('student.cost', 300)
            ->assertJsonPath('student.package_lessons', 5)
            ->assertJsonPath('student.invoices.0.voided', true)
            ->assertJsonCount(0, 'student.charges');

        $this->get("/invoices/{$invoice->id}")->assertOk()->assertSee('VOID');
        $this->get("/students/{$student->id}/invoice")->assertOk()->assertDontSee('1 Lesson');

        // Voiding twice is refused; deleting it afterwards doesn't touch the balance again
        $this->putJson("/invoices/{$invoice->id}/void")->assertStatus(422);
        $this->deleteJson("/invoices/{$invoice->id}")->assertOk()->assertJsonPath('student.cost', 300);
    }

    public function test_deleted_invoice_disappears_and_does_not_count(): void
    {
        $student = $this->makeStudent($this->pkg('Basic 5', 5, 300));
        $invoice = $this->invoiceFor($student, $this->pkg('1 Lesson', 1, 60, true));

        $this->deleteJson("/invoices/{$invoice->id}")->assertOk()
            ->assertJsonPath('student.cost', 300)
            ->assertJsonCount(0, 'student.invoices');

        $this->assertSoftDeleted('student_invoices', ['id' => $invoice->id]);
        $this->get("/invoices/{$invoice->id}")->assertNotFound();
    }

    public function test_invoice_with_lessons_in_use_cannot_be_voided(): void
    {
        $student = $this->makeStudent($this->pkg('Theory', 0, 50));
        $invoice = $this->invoiceFor($student, $this->pkg('1 Lesson', 1, 60, true));
        $instructor = \App\Models\Instructor::create([
            'first_name' => 'Ivan', 'last_name' => 'T', 'birth_date' => '1980-01-01', 'gender' => 'M',
            'address' => 'x', 'city' => 'NY', 'state' => 'NY', 'zip_code' => '10001', 'phone' => '555', 'email' => 'i@test.com',
        ]);
        \Illuminate\Support\Facades\Notification::fake();
        $this->postJson('/lessons', [
            'student_id' => $student->id, 'instructor_id' => $instructor->id,
            'date' => now(config('app.school_timezone'))->addDay()->toDateString(), 'time' => '10:00', 'duration_minutes' => 45,
        ])->assertOk();

        $this->putJson("/invoices/{$invoice->id}/void")->assertStatus(422);
        $this->deleteJson("/invoices/{$invoice->id}")->assertStatus(422);
        $this->assertNull($invoice->refresh()->voided_at);
    }

    private function pay(Student $student, float $amount, ?int $invoiceId = null)
    {
        return $this->postJson('/payments', [
            'student_id' => $student->id, 'amount' => $amount, 'payment_method' => 'Cash',
            'payment_date' => $this->today, 'student_invoice_id' => $invoiceId,
        ]);
    }

    public function test_deleting_an_invoice_deletes_its_payments(): void
    {
        $student = $this->makeStudent($this->pkg('Basic 5', 5, 300));
        $invoice = $this->invoiceFor($student, $this->pkg('1 Lesson', 1, 60, true), 2);   // +120 → 420
        $linked = $this->pay($student, 100, $invoice->id)->assertOk()
            ->assertJsonPath('payment.invoice_number', $invoice->number)->json('payment.db_id');
        $general = $this->pay($student, 50)->assertOk()->json('payment.db_id');
        $this->assertEquals(150, (float) $student->refresh()->paid_amount);

        $this->get("/payments/{$linked}/receipt")->assertOk()->assertSee($invoice->number);

        $this->deleteJson("/invoices/{$invoice->id}")->assertOk()
            ->assertJsonPath('deleted_payment_ids', [$linked])
            ->assertJsonPath('student.cost', 300)
            ->assertJsonPath('student.paid', 50)
            ->assertJsonPath('student.debt', 250);

        $this->assertSoftDeleted('student_payments', ['id' => $linked]);
        $this->assertNotSoftDeleted('student_payments', ['id' => $general]);
        $this->get("/payments/{$linked}/receipt")->assertNotFound();
        $this->get("/students/{$student->id}/invoice")->assertOk()->assertDontSee('ABO-' . str_pad($linked, 4, '0', STR_PAD_LEFT));
    }

    public function test_voiding_keeps_the_payments_and_new_ones_cannot_use_it(): void
    {
        $student = $this->makeStudent($this->pkg('Basic 5', 5, 300));
        $invoice = $this->invoiceFor($student, $this->pkg('1 Lesson', 1, 60, true));
        $linked = $this->pay($student, 60, $invoice->id)->assertOk()->json('payment.db_id');

        $this->putJson("/invoices/{$invoice->id}/void")->assertOk()->assertJsonPath('deleted_payment_ids', []);
        $this->assertNotSoftDeleted('student_payments', ['id' => $linked]);

        $this->pay($student, 10, $invoice->id)->assertStatus(422);
    }

    public function test_inactive_packages_are_rejected(): void
    {
        $student = $this->makeStudent($this->pkg('Basic 5', 5, 300));
        $old = Package::create(['name' => 'Old', 'lessons' => 1, 'price' => 10, 'is_active' => false]);

        $this->postJson("/students/{$student->id}/charges", [
            'items' => [['package_id' => $old->id, 'quantity' => 1]],
            'charge_date' => $this->today,
        ])->assertStatus(422)->assertJsonValidationErrors('items.0.package_id');

        $this->assertSame(0, StudentInvoice::count());
    }
}
