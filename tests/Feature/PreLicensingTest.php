<?php

namespace Tests\Feature;

use App\Models\Instructor;
use App\Models\Lesson;
use App\Models\Package;
use App\Models\Student;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Pre-Licensing course: a 5-hour class booked from the packages that include it.
 */
class PreLicensingTest extends TestCase
{
    use RefreshDatabase;

    private string $tomorrow;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
        Notification::fake();
        $this->tomorrow = Carbon::now(config('app.school_timezone'))->addDay()->format('Y-m-d');
    }

    private function pkg(string $name, int $lessons, bool $preLicensing): Package
    {
        return Package::create([
            'name' => $name, 'lessons' => $lessons, 'price' => 100, 'is_active' => true, 'includes_prelicensing' => $preLicensing,
        ]);
    }

    private function makeStudent(?Package $package = null): Student
    {
        static $n = 0;
        $n++;
        $student = new Student([
            'first_name' => 'Ana' . $n, 'last_name' => 'Test', 'address' => 'x', 'city' => 'NY', 'state' => 'NY',
            'zip_code' => '10001', 'phone' => '555', 'email' => "ana{$n}@test.com",
            'transmission' => 'Automático', 'paid_amount' => 0,
        ]);
        if ($package) {
            $student->purchasePackage($package);
        }
        $student->save();

        return $student;
    }

    private function makeInstructor(): Instructor
    {
        static $n = 0;
        $n++;

        return Instructor::create([
            'first_name' => 'Ivan' . $n, 'last_name' => 'Teacher', 'birth_date' => '1980-01-01', 'gender' => 'M',
            'address' => 'x', 'city' => 'NY', 'state' => 'NY', 'zip_code' => '10001', 'phone' => '555',
            'email' => "ivan{$n}@test.com",
        ]);
    }

    private function bookPre(Student $s, Instructor $i, string $time = '09:00')
    {
        return $this->postJson('/lessons', [
            'student_id' => $s->id, 'instructor_id' => $i->id, 'type' => 'pre_licensing',
            'date' => $this->tomorrow, 'time' => $time, 'duration_minutes' => Lesson::PRE_LICENSING_MINUTES,
        ]);
    }

    public function test_existing_pre_licensing_packages_are_marked(): void
    {
        $this->assertTrue((bool) Package::where('name', 'Pre-Licensing Class 5 HOURS MOVIES')->value('includes_prelicensing'));
        $this->assertTrue((bool) Package::where('name', '5-Hour Pre-Licensing Class Only')->value('includes_prelicensing'));
        $this->assertFalse((bool) Package::where('name', 'Single Lesson')->value('includes_prelicensing'));
    }

    public function test_student_with_the_course_books_one_five_hour_class(): void
    {
        $student = $this->makeStudent($this->pkg('Pre-Licensing 5h', 0, true));
        $instructor = $this->makeInstructor();

        $res = $this->bookPre($student, $instructor)->assertOk()
            ->assertJsonPath('lesson.type', 'pre_licensing')
            ->assertJsonPath('lesson.duration_minutes', 300)
            ->assertJsonPath('lesson.end_time', '14:00')
            ->assertJsonPath('lesson.vehicle', null);

        // It doesn't use driving lessons
        $this->assertSame(0, $student->refresh()->usedLessonMinutes());

        // Only one class per course bought
        $this->bookPre($student, $instructor, '15:00')->assertStatus(422)
            ->assertJsonPath('message', 'El estudiante ya agendó todas sus clases Pre-Licensing.');

        // Cancelling gives it back
        $this->putJson('/lessons/' . $res->json('lesson.db_id') . '/status', ['status' => 'cancelled'])->assertOk();
        $this->bookPre($student, $instructor, '15:00')->assertOk();
    }

    public function test_student_without_the_course_cannot_book_it(): void
    {
        $student = $this->makeStudent($this->pkg('Basic 5', 5, false));

        $this->bookPre($student, $this->makeInstructor())->assertStatus(422)
            ->assertJsonPath('message', 'El estudiante no tiene el curso Pre-Licensing. Agrégalo desde el Ledger antes de agendarlo.');
    }

    public function test_only_the_five_hour_duration_is_accepted(): void
    {
        $student = $this->makeStudent($this->pkg('Pre-Licensing 5h', 0, true));

        $this->postJson('/lessons', [
            'student_id' => $student->id, 'instructor_id' => $this->makeInstructor()->id, 'type' => 'pre_licensing',
            'date' => $this->tomorrow, 'time' => '09:00', 'duration_minutes' => 45,
        ])->assertStatus(422)->assertJsonValidationErrors('duration_minutes');
    }

    public function test_invoice_lines_give_one_class_per_unit(): void
    {
        $student = $this->makeStudent($this->pkg('Basic 5', 5, false));
        $course = $this->pkg('Pre-Licensing 5h', 0, true);
        $this->postJson("/students/{$student->id}/charges", [
            'items' => [['package_id' => $course->id, 'quantity' => 2]],
            'charge_date' => Carbon::now(config('app.school_timezone'))->toDateString(),
        ])->assertOk()->assertJsonPath('student.prelicensing.0.count', 2);

        $this->assertSame(2, $student->refresh()->preLicensingBought());
    }

    public function test_several_students_share_the_same_session(): void
    {
        $course = $this->pkg('Pre-Licensing 5h', 0, true);
        $instructor = $this->makeInstructor();
        $a = $this->makeStudent($course);
        $b = $this->makeStudent($course);
        $c = $this->makeStudent($course);

        $this->bookPre($a, $instructor, '09:00')->assertOk();
        $this->bookPre($b, $instructor, '09:00')->assertOk();

        // Overlapping at another time is still a conflict
        $this->bookPre($c, $instructor, '10:00')->assertStatus(422)
            ->assertJsonPath('message', 'El instructor ya tiene una clase en ese horario.');

        // And a driving lesson can't go inside the session
        $driver = $this->makeStudent($this->pkg('Basic 5', 5, false));
        $this->postJson('/lessons', [
            'student_id' => $driver->id, 'instructor_id' => $instructor->id,
            'date' => $this->tomorrow, 'time' => '11:00', 'duration_minutes' => 45,
        ])->assertStatus(422);
    }

    public function test_road_test_services_are_listed_to_schedule(): void
    {
        $both = Package::create([
            'name' => 'Road Test Pack', 'lessons' => 1, 'price' => 200, 'is_active' => true,
            'includes_road_test_appointment' => true, 'includes_road_test_car' => true,
        ]);
        $student = $this->makeStudent($both);
        $car = Package::create(['name' => 'Car only', 'lessons' => 0, 'price' => 150, 'is_active' => true, 'includes_road_test_car' => true]);
        $res = $this->postJson("/students/{$student->id}/charges", [
            'items' => [['package_id' => $car->id, 'quantity' => 1]],
            'charge_date' => Carbon::now(config('app.school_timezone'))->toDateString(),
        ])->assertOk();

        $res->assertJsonPath('student.road_test_appointment.0.name', 'Road Test Pack')
            ->assertJsonPath('student.road_test_car.0.count', 1)
            ->assertJsonPath('student.road_test_car.1.name', 'Car only');

        $this->putJson('/packages/' . $car->id, [
            'name' => 'Car only', 'lessons' => 0, 'price' => 150, 'is_active' => true,
            'includes_road_test_appointment' => true, 'includes_road_test_car' => false,
            'show_on_landing' => true, 'is_featured' => false, 'is_individual_service' => true, 'is_on_sale' => false,
        ])->assertOk()
            ->assertJsonPath('package.includes_road_test_appointment', true)
            ->assertJsonPath('package.includes_road_test_car', false);
    }

    public function test_package_form_saves_the_option(): void
    {
        $this->postJson('/packages', [
            'name' => 'Pre-Licensing + 3 lessons', 'lessons' => 3, 'price' => 250, 'is_active' => true,
            'includes_prelicensing' => true, 'show_on_landing' => true, 'is_featured' => false,
            'is_individual_service' => false, 'is_on_sale' => false,
        ])->assertOk()->assertJsonPath('package.includes_prelicensing', true);
    }
}
