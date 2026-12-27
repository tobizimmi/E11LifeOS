<?php

namespace App\Console\Commands;

use App\Models\AdminKey;
use App\Models\User;
use App\Support\Security\SecurityLog;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * For an administrator who lost both security keys; on purpose only on the server.
 */
#[Signature('admin:forget-keys {email : The administrator\'s e-mail address}')]
#[Description('Remove the security keys of an administrator who lost both')]
class ForgetAdminKeys extends Command
{
    public function handle(): int
    {
        $admin = User::where('email', (string) $this->argument('email'))->first();
        $count = $admin ? AdminKey::where('authenticatable_id', $admin->id)->delete() : 0;

        if ($admin && $count > 0) {
            SecurityLog::record($admin, 'admin_key_removed', details: 'server');
        }

        $this->info("Removed: {$count}");

        return self::SUCCESS;
    }
}
