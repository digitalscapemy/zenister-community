<?php

namespace Database\Seeders;

use App\Actions\Teams\CreateTeam;
use App\Enums\AdminRole;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Local-only demo account for looking at the app in a browser.
 *
 *   php artisan db:seed --class=DemoSeeder
 *
 * Login: demo@zenister.test / zenister-demo-1
 *
 * For channels, posts, inbox threads, numbers and flows to look at, also
 * run DemoContentSeeder.
 */
class DemoSeeder extends Seeder
{
    public function run(CreateTeam $createTeam): void
    {
        if (! app()->environment('local')) {
            $this->command?->warn('DemoSeeder only runs in the local environment.');

            return;
        }

        $user = User::firstOrCreate(
            ['email' => 'demo@zenister.test'],
            ['name' => 'Aina Demo', 'password' => 'zenister-demo-1'],
        );

        // Not mass assignable, so set it directly.
        // The demo account is also a superadmin, so /admin can be opened locally.
        $user->forceFill([
            'email_verified_at' => now(),
            'admin_role' => AdminRole::Superadmin,
        ])->save();

        if ($user->teams()->doesntExist()) {
            $createTeam->handle($user, 'Kopi Tanjung');
        }
    }
}
