<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Security\Vault;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * The last way back in for a member without an approved device and without emergency codes. On purpose
 * only on the server: a button for administrators would be a way around the protection.
 */
#[Signature('vault:off {email : The member\'s e-mail address}')]
#[Description('Switch off the protected areas of a member who lost all approved devices and codes')]
class SwitchVaultOff extends Command
{
    public function handle(): int
    {
        $user = User::where('email', (string) $this->argument('email'))->first();

        if (! $user || ! Vault::isSetUp($user)) {
            $this->error('No member with switched on protection found.');

            return self::FAILURE;
        }

        Vault::off($user);
        $this->info('Switched off.');

        return self::SUCCESS;
    }
}
