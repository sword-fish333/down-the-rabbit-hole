<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

/**
 * No environment may start with a credential that is written down in this
 * repository: the first admin's password comes from the environment, and the
 * demo accounts exist only where nobody real signs in.
 */
class SeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_first_admin_needs_a_password_from_the_environment(): void
    {
        config(['platform.admin.password' => null]);

        $this->expectException(RuntimeException::class);

        $this->seed(AdminSeeder::class);
    }

    public function test_the_first_admin_is_seeded_once_and_never_overwritten(): void
    {
        config(['platform.admin.email' => 'owner@example.com', 'platform.admin.password' => 'first-secret1']);
        $this->seed(AdminSeeder::class);

        config(['platform.admin.password' => 'second-secret2']);
        $this->seed(AdminSeeder::class);

        $admin = Admin::where('email', 'owner@example.com')->sole();
        $this->assertTrue($admin->isMainAdmin());
        $this->assertTrue(Hash::check('first-secret1', $admin->password));
    }

    public function test_demo_accounts_are_never_seeded_outside_local_and_testing(): void
    {
        $this->app['env'] = 'production';

        // --force, as a deploy would: in production db:seed otherwise stops to ask.
        $this->artisan('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true])->assertSuccessful();

        $this->assertDatabaseCount('admins', 0);
        $this->assertSame(0, User::count());
        $this->assertDatabaseHas('learning_modes', ['slug' => 'socratic']);
    }
}
