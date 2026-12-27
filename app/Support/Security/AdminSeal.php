<?php

namespace App\Support\Security;

use App\Models\AdminKey;
use App\Models\User;
use App\Notifications\AdminCode;
use App\Support\Security\Passkeys\AuthenticationOptions;
use App\Support\Security\Passkeys\FindAdminKey;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

/**
 * The strongest confirmation there is, for actions that lift the protection of others: an administrator
 * on an approved, open device (Vault), a code from their mailbox and a security key (YubiKey; one in
 * use and one as a backup). Then such actions are possible for ten minutes in this session.
 */
class AdminSeal
{
    public const MAX_KEYS = 2;

    public const SECONDS = 600;

    private const CODE = 'admin.seal_code_at';

    private const SEALED = 'admin.sealed_at';

    /**
     * @return Collection<int, AdminKey>
     */
    public static function keys(User $admin): Collection
    {
        return AdminKey::where('authenticatable_id', $admin->id)->orderBy('id')->get();
    }

    /**
     * From the first registered key on, other far-reaching settings ask for it too: a new administrator
     * could otherwise bring an own key.
     */
    public static function inUse(): bool
    {
        return AdminKey::query()->exists();
    }

    /**
     * An administrator, here and now, on an approved device that is open.
     */
    public static function isReady(User $admin): bool
    {
        return $admin->isAdmin() && Vault::isSetUp($admin) && Vault::isOpen($admin);
    }

    public static function isConfirmed(User $admin): bool
    {
        return self::isReady($admin) && Auth::id() === $admin->id && self::keys($admin)->isNotEmpty() && self::isFresh(self::SEALED);
    }

    public static function hasCode(User $admin): bool
    {
        return self::isReady($admin) && self::isFresh(self::CODE);
    }

    public static function sendCode(User $admin): void
    {
        abort_unless(self::isReady($admin), 423);
        $code = (string) random_int(100000, 999999);
        Cache::put(self::cacheKey($admin), hash('sha256', $code), now()->addSeconds(self::SECONDS));
        Notification::route('mail', Vault::mailAddress($admin))->notify(new AdminCode($code));
    }

    public static function checkCode(User $admin, string $code): bool
    {
        $expected = Cache::get(self::cacheKey($admin));

        if (! self::isReady($admin) || ! is_string($expected) || ! hash_equals($expected, hash('sha256', (string) preg_replace('/\D/', '', $code)))) {
            return false;
        }

        Cache::forget(self::cacheKey($admin));
        session([self::CODE => now()->getTimestamp()]);

        return true;
    }

    /**
     * The question for the security key (JSON for the browser).
     */
    public static function options(User $admin): string
    {
        abort_unless(self::hasCode($admin) && self::keys($admin)->isNotEmpty(), 423);
        $json = app(AuthenticationOptions::class)->execute(self::keys($admin)->map(fn (AdminKey $key): string => $key->data->publicKeyCredentialId)->values()->all());
        // Kept apart from signing in, so the answer to one question cannot serve the other.
        session()->forget('passkey-authentication-options');
        session(['admin.seal_options' => $json]);

        return $json;
    }

    public static function checkKey(User $admin, string $credential): bool
    {
        $options = session()->pull('admin.seal_options');

        if (! self::hasCode($admin) || ! is_string($options)) {
            return false;
        }

        $key = rescue(fn () => app(FindAdminKey::class)->execute($credential, $options), null, false);

        if (! $key instanceof AdminKey || (int) $key->getAttribute('authenticatable_id') !== $admin->id) {
            return false;
        }

        session()->forget(self::CODE);
        session([self::SEALED => now()->getTimestamp()]);

        return true;
    }

    public static function forget(): void
    {
        session()->forget([self::CODE, self::SEALED, 'admin.seal_options']);
    }

    private static function isFresh(string $key): bool
    {
        return (int) session($key, 0) > now()->getTimestamp() - self::SECONDS;
    }

    private static function cacheKey(User $admin): string
    {
        return 'admin-seal:'.$admin->id;
    }
}
