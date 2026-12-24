<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\Concerns\InteractsWithPermissions;
use Tests\TestCase;

class PrivilegeGuardTest extends TestCase
{
    use InteractsWithPermissions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_admin_cannot_promote_themselves_or_others_to_super_admin(): void
    {
        $admin = $this->userWithRole('admin');
        $target = User::factory()->create();

        foreach (['super-admin', 'superadmin'] as $role) {
            foreach ([$admin, $target] as $user) {
                $this->actingAs($admin)
                    ->put(route('admin.users.update', $user), $this->payload($user, ['roles' => [$role]]))
                    ->assertSessionHasErrors('roles');
                $this->assertFalse($user->fresh()->hasRole($role));
            }
        }
    }

    public function test_admin_can_still_assign_editor_and_viewer(): void
    {
        $admin = $this->userWithRole('admin');
        $target = User::factory()->create();

        $this->actingAs($admin)
            ->put(route('admin.users.update', $target), $this->payload($target, ['roles' => ['editor', 'viewer']]))
            ->assertSessionHasNoErrors();

        $this->assertTrue($target->fresh()->hasAllRoles(['editor', 'viewer']));
    }

    public function test_super_admin_can_grant_super_admin(): void
    {
        $target = User::factory()->create();

        $this->actingAs($this->userWithRole('super-admin'))
            ->put(route('admin.users.update', $target), $this->payload($target, ['roles' => ['super-admin']]))
            ->assertSessionHasNoErrors();

        $this->assertTrue($target->fresh()->hasRole('super-admin'));
    }

    public function test_admin_cannot_edit_delete_or_impersonate_a_super_admin(): void
    {
        $admin = $this->userWithRole('admin');
        $super = $this->userWithRole('superadmin');

        $this->actingAs($admin)->put(route('admin.users.update', $super), $this->payload($super))->assertForbidden();
        $this->actingAs($admin)->delete(route('admin.users.destroy', $super));
        $this->ensurePermissionsExist(['users.impersonate']);
        $admin->givePermissionTo('users.impersonate');
        $this->actingAs($admin)->post(route('admin.users.impersonate', $super));

        $this->assertModelExists($super);
        $this->assertAuthenticatedAs($admin);
    }

    public function test_permissions_cannot_be_granted_by_someone_who_lacks_them(): void
    {
        $manager = $this->createUserWithPermissions(['admin.access', 'users.update', 'roles.create', 'roles.update']);
        $target = User::factory()->create();

        $this->actingAs($manager)
            ->put(route('admin.users.update', $target), $this->payload($target, ['permissions' => ['users.delete']]))
            ->assertSessionHasErrors('permissions');
        $this->actingAs($manager)
            ->post(route('admin.roles.store'), ['name' => 'sneaky', 'permissions' => ['users.delete']])
            ->assertSessionHasErrors('permissions');
        $this->actingAs($manager)
            ->put(route('admin.roles.update', Role::findByName('super-admin')), ['name' => 'super-admin', 'permissions' => []])
            ->assertForbidden();
    }

    public function test_list_permission_is_enough_to_see_users_but_not_to_edit_them(): void
    {
        $user = $this->createUserWithPermissions(['admin.access', 'users.view']);

        $this->actingAs($user)->get(route('admin.users.index'))->assertOk();
        $this->actingAs($user)->get(route('admin.users.edit', $user))->assertForbidden();
    }

    public function test_deactivated_user_is_signed_out(): void
    {
        $editor = $this->userWithRole('editor');
        $editor->update(['is_active' => false]);

        $this->actingAs($editor->fresh())
            ->get(route('editor.dashboard'))
            ->assertRedirect(route('login'))
            ->assertSessionHas('error', 'Your account is inactive.');
        $this->assertGuest();
    }

    public function test_registered_user_can_open_the_dashboard(): void
    {
        $this->post(route('register'), [
            'name' => 'New', 'email' => 'new@example.com', 'password' => 'password', 'password_confirmation' => 'password',
        ]);

        $this->assertTrue(User::query()->where('email', 'new@example.com')->firstOrFail()->hasRole('viewer'));
        $this->followingRedirects()->get(route('dashboard'))->assertOk();
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function payload(User $user, array $overrides = []): array
    {
        return [
            'name' => $user->name,
            'email' => $user->email,
            'is_active' => true,
            'roles' => [],
            'permissions' => [],
            'preferred_locale' => 'en',
            'timezone' => 'UTC',
            'date_format' => 'locale_default',
            'time_format' => '24h',
            ...$overrides,
        ];
    }
}
