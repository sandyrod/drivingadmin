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
        \Illuminate\Support\Facades\Artisan::call('migrate:rollback', ['--path' => 'database/migrations/2026_12_07_000000_create_student_invoices_table.php']);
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
