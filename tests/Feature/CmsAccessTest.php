<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CmsAccessTest extends TestCase
{
    use RefreshDatabase;

    private function userWith(array $permissions): User
    {
        $role = Role::findOrCreate('cms_test_'.md5(implode(',', $permissions)), 'web');
        foreach ($permissions as $permission) {
            $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole($role);

        return $user;
    }

    public function test_cms_tags_requires_tag_permission(): void
    {
        $this->actingAs($this->userWith([]))->get('/admin/cms-tags')->assertForbidden();
        $this->actingAs($this->userWith(['ViewAny:Tag']))->get('/admin/cms-tags')->assertSuccessful();
    }

    public function test_cms_settings_requires_page_permission(): void
    {
        $this->actingAs($this->userWith([]))->get('/admin/cms-settings')->assertForbidden();
        $this->actingAs($this->userWith(['View:CmsSettings']))->get('/admin/cms-settings')->assertSuccessful();
    }
}
