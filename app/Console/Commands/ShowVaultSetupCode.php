<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Security\Vault;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * For a member whose mail with the setup code does not arrive.
 */
#[Signature('vault:code {email : The member\'s e-mail address}')]
#[Description('Show a code to set up the protected areas when the mail does not arrive (valid for 15 minutes)')]
class ShowVaultSetupCode extends Command
{
    public function handle(): int
    {
        $user = User::where('email', (string) $this->argument('email'))->first();

        if (! $user || Vault::isSetUp($user)) {
            $this->error('No member without protection found.');

            return self::FAILURE;
        }

        $this->line(Vault::newMailCode($user));

        return self::SUCCESS;
    }
}
