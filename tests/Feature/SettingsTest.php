<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Configuración: visible columns of the Google Sheets simulator.
 */
class SettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_hidden_sheet_columns_are_saved_and_sent_to_the_dashboard(): void
    {
        $this->actingAs(User::factory()->create());

        $this->putJson('/settings/sheet-columns', ['hidden' => ['students' => ['phone', 'contract'], 'payments' => ['notes']]])
            ->assertOk()
            ->assertJsonPath('hidden.students', ['phone', 'contract'])
            ->assertJsonPath('hidden.instructors', []);

        $this->assertSame(['phone', 'contract'], Setting::get(Setting::SHEET_HIDDEN_COLUMNS)['students']);

        $this->get('/driving')->assertOk()
            ->assertSee('"students":["phone","contract"]', false)
            ->assertSee('view-configuracion', false);
    }

    public function test_invalid_column_ids_are_rejected(): void
    {
        $this->actingAs(User::factory()->create());

        $this->putJson('/settings/sheet-columns', ['hidden' => ['students' => ['<script>']]])
            ->assertStatus(422);
    }

    public function test_guests_cannot_change_settings(): void
    {
        $this->putJson('/settings/sheet-columns', ['hidden' => []])->assertUnauthorized();
    }
}
