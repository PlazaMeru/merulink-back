<?php

namespace Tests\Feature;

use App\Helpers\PermissionHelper;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The emergency user is identified through config('app.emergency_user'), so it keeps
 * working when the configuration is cached (env() returns null under config:cache).
 */
class EmergencyUserTest extends TestCase
{
    use RefreshDatabase;

    private const USERNAME = 'emergencia';

    private const PASSWORD = 'secret-password';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.emergency_user' => self::USERNAME]);

        $this->user = User::factory()->create([
            'username' => self::USERNAME,
            'password' => self::PASSWORD,
            'status' => true,
            'change_pass_next_login' => false,
        ]);
    }

    public function test_login_grants_fixed_employee_permissions_to_the_emergency_user(): void
    {
        $this->postJson('/api/login', ['username' => self::USERNAME, 'password' => self::PASSWORD])
            ->assertOk()
            ->assertJsonPath('user.permissions', PermissionHelper::emergencyEmployeePermissions());
    }

    public function test_menu_is_built_from_the_emergency_user_permissions(): void
    {
        Sanctum::actingAs($this->user);

        $this->getJson('/api/me/menu')
            ->assertOk()
            ->assertJsonFragment(['id' => 'RRHH', 'path' => '/empleados']);
    }

    public function test_other_users_do_not_get_emergency_permissions(): void
    {
        config(['app.emergency_user' => 'someone-else']);

        $this->postJson('/api/login', ['username' => self::USERNAME, 'password' => self::PASSWORD])
            ->assertOk()
            ->assertJsonPath('user.permissions', []);
    }
}
