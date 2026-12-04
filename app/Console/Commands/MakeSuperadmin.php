<?php

namespace App\Console\Commands;

use App\Actions\Admin\SetSuperadmin;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('zenister:make-superadmin {email : Email address of an existing user} {--revoke : Remove superadmin access instead}')]
#[Description('Give an existing user access to the /admin panel')]
class MakeSuperadmin extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(SetSuperadmin $setSuperadmin): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));

        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $this->components->error("No user with the email [{$email}]. They must register first.");

            return self::FAILURE;
        }

        $revoke = (bool) $this->option('revoke');

        $setSuperadmin->handle($user, ! $revoke);

        $this->components->info($revoke
            ? "{$user->email} is no longer a superadmin."
            : "{$user->email} is now a superadmin and can open /admin.");

        return self::SUCCESS;
    }
}
