<?php

namespace Tests\Feature;

use App\Models\Package;
use App\Models\StudentLicense;
use App\Models\User;
use App\Support\ImageUploads;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Permit photos are in their own card of the student form: they must be saved
 * (and shown again) even when the permit number has not been typed yet.
 */
class StudentLicensePhotoTest extends TestCase
{
    use RefreshDatabase;

    /** 1x1 PNG */
    private const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
        Package::create(['name' => 'INTERMEDIO', 'lessons' => 7, 'price' => 530, 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        foreach (StudentLicense::all() as $license) {
            ImageUploads::delete($license->license_photo_url);
            ImageUploads::delete($license->license_photo_back_url);
        }
        parent::tearDown();
    }

    private function payload(array $extra = []): array
    {
        return $extra + [
            'first_name' => 'Ana', 'last_name' => 'Perez',
            'birth_date' => '2001-11-29', 'gender' => 'F',
            'address' => '6102 23rd Ave', 'city' => 'Brooklyn', 'state' => 'NY', 'zip_code' => '11204',
            'phone' => '347-969-8128', 'email' => 'ana@test.com',
            'package' => 'INTERMEDIO', 'transmission' => 'Automático', 'paid_amount' => 0,
            'license_number' => '', 'expiration_date' => '', 'license_class' => '',
        ];
    }

    public function test_permit_photos_are_saved_without_a_permit_number(): void
    {
        $res = $this->postJson('/students', $this->payload([
            'license_photo' => self::PNG, 'license_photo_back' => self::PNG,
        ]))->assertOk();

        $front = $res->json('student.license.license_photo_url');
        $back = $res->json('student.license.license_photo_back_url');
        $this->assertNotNull($front);
        $this->assertNotNull($back);
        $this->assertNull($res->json('student.license.license_number'));

        // The stored photo is served to the dashboard
        $this->get($front)->assertOk();

        // Editing without touching the photos keeps them, and the number can be added later
        $id = $res->json('student.db_id');
        $this->putJson("/students/{$id}", $this->payload([
            'license_photo' => $front, 'license_photo_back' => $back,
            'license_number' => '123456789', 'expiration_date' => '2027-01-01', 'license_class' => 'DJ',
        ]))->assertOk()
            ->assertJsonPath('student.license.license_photo_url', $front)
            ->assertJsonPath('student.license.license_photo_back_url', $back)
            ->assertJsonPath('student.license.license_number', '123456789');

        // Removing the number keeps the permit while it still has photos
        $this->putJson("/students/{$id}", $this->payload([
            'license_photo' => $front, 'license_photo_back' => $back,
        ]))->assertOk()
            ->assertJsonPath('student.license.license_photo_url', $front)
            ->assertJsonPath('student.license.license_number', null);

        // Removing number and photos deletes the permit and its files
        $this->putJson("/students/{$id}", $this->payload())->assertOk()
            ->assertJsonPath('student.license', null);
        $this->assertFileDoesNotExist(ImageUploads::path($front));
        $this->assertSame(0, StudentLicense::count());
    }

    public function test_several_students_may_have_a_permit_without_number(): void
    {
        $this->postJson('/students', $this->payload(['license_photo' => self::PNG]))->assertOk();
        $this->postJson('/students', $this->payload(['license_photo' => self::PNG, 'email' => 'otra@test.com']))->assertOk();

        $this->assertSame(2, StudentLicense::whereNull('license_number')->count());
    }
}
