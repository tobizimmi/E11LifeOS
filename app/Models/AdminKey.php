<?php

namespace App\Models;

use Spatie\LaravelPasskeys\Models\Passkey;

/**
 * A security key (YubiKey) of an administrator, see App\Support\Security\AdminSeal. Stored like a
 * passkey but in its own table, so it can never be used to sign in or to open the protected areas.
 */
class AdminKey extends Passkey
{
    protected $table = 'admin_keys';
}
