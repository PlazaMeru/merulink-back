<?php

namespace Tests\Feature;

use App\Models\DecreedHoliday;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class DecreedHolidayTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/api/decreed-holidays';

    public function test_unauthenticated_requests_are_rejected(): void
    {
        $this->getJson(self::ENDPOINT)->assertUnauthorized();
        $this->postJson(self::ENDPOINT, ['date' => '2026-12-07', 'title' => 'Decreto'])->assertUnauthorized();
    }

    public function test_authenticated_user_can_create_a_decreed_holiday(): void
    {
        $this->actingAsUser();

        $this->postJson(self::ENDPOINT, ['date' => '2026-12-07', 'title' => 'Día no laborable por decreto'])
            ->assertCreated()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('data.date', '2026-12-07')
            ->assertJsonPath('data.title', 'Día no laborable por decreto');

        $this->assertDatabaseCount('decreed_holidays', 1);
        $this->assertSame('2026-12-07', DecreedHoliday::first()->date->format('Y-m-d'));
    }

    public function test_duplicate_date_is_rejected(): void
    {
        $this->actingAsUser();
        DecreedHoliday::create(['date' => '2026-12-07', 'title' => 'Decreto']);

        $this->postJson(self::ENDPOINT, ['date' => '2026-12-07', 'title' => 'Otro decreto'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('date');

        $this->assertDatabaseCount('decreed_holidays', 1);
    }

    public function test_invalid_payload_is_rejected(): void
    {
        $this->actingAsUser();

        $this->postJson(self::ENDPOINT, ['date' => '07/12/2026', 'title' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['date', 'title']);

        $this->assertDatabaseCount('decreed_holidays', 0);
    }

    public function test_index_lists_ordered_by_date_and_filters_by_year(): void
    {
        $this->actingAsUser();
        DecreedHoliday::create(['date' => '2026-12-07', 'title' => 'Diciembre']);
        DecreedHoliday::create(['date' => '2026-03-02', 'title' => 'Marzo']);
        DecreedHoliday::create(['date' => '2027-01-15', 'title' => 'Siguiente año']);

        $this->getJson(self::ENDPOINT)
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.date', '2026-03-02')
            ->assertJsonPath('data.1.date', '2026-12-07')
            ->assertJsonPath('data.2.date', '2027-01-15');

        $this->getJson(self::ENDPOINT.'?year=2026')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.title', 'Marzo')
            ->assertJsonPath('data.1.title', 'Diciembre');
    }

    public function test_authenticated_user_can_delete_a_decreed_holiday(): void
    {
        $this->actingAsUser();
        $holiday = DecreedHoliday::create(['date' => '2026-12-07', 'title' => 'Decreto']);

        $this->deleteJson(self::ENDPOINT.'/'.$holiday->id)
            ->assertOk()
            ->assertJsonPath('status', 'ok');

        $this->assertDatabaseMissing('decreed_holidays', ['id' => $holiday->id]);
    }

    public function test_creating_and_deleting_require_the_edit_attendances_permission(): void
    {
        $this->actingAsUser([]);
        $holiday = DecreedHoliday::create(['date' => '2026-12-07', 'title' => 'Decreto']);

        $this->getJson(self::ENDPOINT)->assertOk();
        $this->postJson(self::ENDPOINT, ['date' => '2026-12-08', 'title' => 'Otro decreto'])->assertForbidden();
        $this->deleteJson(self::ENDPOINT.'/'.$holiday->id)->assertForbidden();

        $this->assertDatabaseCount('decreed_holidays', 1);
    }

    /**
     * @param  array<int, string>  $permissions
     */
    private function actingAsUser(array $permissions = ['edit-attendances']): void
    {
        $user = User::create([
            'username' => 'rrhh',
            'password' => Hash::make('secret-password'),
        ]);

        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'sanctum');
        }
        $user->givePermissionTo($permissions);

        Sanctum::actingAs($user);
    }
}
