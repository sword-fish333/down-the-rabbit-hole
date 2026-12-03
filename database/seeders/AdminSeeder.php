<?php

namespace Database\Seeders;

use App\Models\Admin;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * The first main admin, from the environment (config/platform.php → admin).
 * There is no default password on purpose: a credential written into this
 * repository opens every environment ever seeded from it. Re-running it leaves
 * an existing admin — and a password changed since — untouched.
 */
class AdminSeeder extends Seeder
{
    public function run(): void
    {
        $password = (string) config('platform.admin.password');

        if ($password === '') {
            throw new RuntimeException('Set ADMIN_PASSWORD before seeding the first admin.');
        }

        Admin::firstOrCreate(
            ['email' => config('platform.admin.email')],
            ['name' => 'Master', 'role' => Admin::MAIN_ADMIN_ROLE, 'password' => $password, 'enabled' => true],
        );
    }
}
