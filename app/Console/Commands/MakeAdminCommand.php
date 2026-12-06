<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('user:admin {email : E-mail address of an existing user} {--revoke : Remove admin rights instead of granting them}')]
#[Description('Grant (or revoke) administrator rights for a user')]
class MakeAdminCommand extends Command
{
    public function handle(): int
    {
        $user = User::where('email', $this->argument('email'))->first();

        if (! $user) {
            $this->error('No user found with that e-mail address.');

            return self::FAILURE;
        }

        $user->forceFill(['is_admin' => ! $this->option('revoke')])->save();

        $this->info($this->option('revoke')
            ? "Admin rights revoked for {$user->email}."
            : "{$user->email} is now an administrator.");

        return self::SUCCESS;
    }
}
