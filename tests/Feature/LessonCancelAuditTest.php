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
 * Cancelling from the dashboard keeps who, when and why; road tests require the reason.
 */
class LessonCancelAuditTest extends TestCase
{
    use RefreshDatabase;

    private Student $student;
    private Instructor $instructor;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->actingAs(User::factory()->create(['name' => 'Angela']));

        $this->instructor = Instructor::create([
            'first_name' => 'Ivan', 'last_name' => 'Teacher', 'birth_date' => '1980-01-01', 'gender' => 'M',
            'address' => 'x', 'city' => 'NY', 'state' => 'NY', 'zip_code' => '1', 'phone' => '555', 'email' => 'ivan@test.com', 'status' => 'Disponible',
        ]);
        $this->student = new Student([
            'first_name' => 'Ana', 'last_name' => 'Perez', 'address' => 'x', 'city' => 'Brooklyn', 'state' => 'NY',
            'zip_code' => '11204', 'phone' => '347-555-0100', 'email' => 'ana@test.com', 'birth_date' => '2000-01-01', 'gender' => 'F',
            'transmission' => 'Automático', 'paid_amount' => 0,
        ]);
        $this->student->purchasePackage(Package::create(['name' => 'P5', 'lessons' => 5, 'price' => 300, 'is_active' => true]));
        $this->student->save();
    }

    private function lesson(string $type): Lesson
    {
        $start = Carbon::now(config('app.school_timezone'))->addDay()->format('Y-m-d 10:00:00');

        return Lesson::create([
            'student_id' => $this->student->id, 'instructor_id' => $this->instructor->id,
            'starts_at' => $start, 'ends_at' => Carbon::parse($start)->addMinutes(45), 'duration_minutes' => 45,
            'status' => Lesson::STATUS_SCHEDULED, 'type' => $type, 'location' => $type === 'road_test' ? 'DMV Red Hook' : null,
        ]);
    }

    public function test_road_test_cancellation_requires_a_reason_and_is_audited(): void
    {
        $test = $this->lesson('road_test');

        $this->putJson("/lessons/{$test->id}/status", ['status' => 'cancelled'])->assertJsonValidationErrors('reason');
        $this->putJson("/lessons/{$test->id}/status", ['status' => 'cancelled', 'reason' => '   '])->assertJsonValidationErrors('reason');
        $this->assertSame(Lesson::STATUS_SCHEDULED, $test->fresh()->status);

        $res = $this->putJson("/lessons/{$test->id}/status", ['status' => 'cancelled', 'reason' => 'El estudiante no trajo el permiso'])
            ->assertOk()
            ->assertJsonPath('lesson.status', 'cancelled')
            ->assertJsonPath('lesson.cancel_reason', 'El estudiante no trajo el permiso')
            ->assertJsonPath('lesson.cancelled_by', 'Angela');
        $this->assertNotNull($res->json('lesson.cancelled_at'));

        // The reason reaches the dashboard data
        $this->get('/driving')->assertOk()->assertSee('El estudiante no trajo el permiso');
    }

    public function test_regular_lessons_may_be_cancelled_without_a_reason(): void
    {
        $lesson = $this->lesson('lesson');

        $this->putJson("/lessons/{$lesson->id}/status", ['status' => 'cancelled'])->assertOk()
            ->assertJsonPath('lesson.cancel_reason', null)
            ->assertJsonPath('lesson.cancelled_by', 'Angela');

        // Completing keeps no cancel data
        $other = $this->lesson('lesson');
        $other->update(['starts_at' => $other->starts_at->subDays(2), 'ends_at' => $other->ends_at->subDays(2)]);
        $this->putJson("/lessons/{$other->id}/status", ['status' => 'completed'])->assertOk()
            ->assertJsonPath('lesson.cancelled_by', null);
    }
}
