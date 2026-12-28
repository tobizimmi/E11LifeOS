<?php

namespace App\Support\Security;

use App\Models\ApiToken;
use App\Models\SecurityEvent;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Notifications\VaultSetupCode;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Protected areas, like in a banking app: finances, health, documents and the smart home open only on
 * devices the member approved, the sensitive ones additionally only for 15 minutes after Face ID (a
 * passkey) or the password. Off until the member switches it on in the profile.
 *
 * One place decides for pages, Livewire requests, downloads and the app (RequireVault), and for what
 * other places show of these areas: hides()/mask() for the search, start page and calendar of a
 * request, withholds() for everything that leaves the app (push, e-mail, calendar feed).
 */
class Vault
{
    public const FINANCE = 'finance';

    public const HEALTH = 'health';

    public const DOCUMENTS = 'documents';

    public const SMART_HOME = 'smart_home';

    public const EXPORT = 'export';

    /** How long the areas stay open after Face ID or the password; the same as Security::SENSITIVE. */
    public const SECONDS = ApiConfirmation::SECONDS;

    private const OLD_COOKIE = 'e11_device';

    public const CODES = 8;

    public const HAND_CODE_MINUTES = 60;

    /** How long after its approval an app may be opened with the password although only passkeys count. */
    public const PAIRING_MINUTES = 15;

    /** Session: when the member confirmed with a passkey (or an emergency code), not with the password. */
    private const STRONG = 'vault.strong_at';

    /** Session: the device that proved with its key that it is the approved one. */
    private const PROVEN = 'vault.proven_device';

    /**
     * Names of routes (web, and the app's without "api.v1.") and Livewire components.
     */
    private const AREAS = [
        self::FINANCE => [
            'finance.*', 'finances', 'finance-overview.*', 'finance-reports.*', 'financing.*', 'insurance.*', 'net-worth', 'net-worth.*', 'contracts.*', 'cashflow.*',
            'wealth-plan.*', 'retirement.*', 'tax-return.*', 'provision.*', 'budgets.*', 'transactions.*', 'banking.*',
            'portfolio.*', 'portfolios.*', 'positions.*', 'watchlist.*', 'recommendations', 'recommendations.*', 'strategy', 'quote', 'quotes',
            'real-estate.bank', 'real-estate.bank.*', 'real-estate.bank-*',
        ],
        self::HEALTH => ['health.*', 'emergency.*'],
        self::DOCUMENTS => ['documents.*', 'documents-panel', 'paperless.*', 'paperless-inbox', 'external-links.file', 'drives.*'],
        self::SMART_HOME => ['smart-home.*', 'automations.*', 'embeds.device'],
        self::EXPORT => ['profile.export', 'profile.export.*'],
    ];

    /**
     * Public links, answers of other sites and the links an entry shows itself (their files stay protected).
     */
    private const OPEN = [
        'documents.public', 'documents.public.*', 'drives.google.callback', 'portfolio.banking.link.callback', 'smart-home.webhook',
        'documents.links.index', 'documents.links.store', 'documents.links.destroy', 'documents.links.paid', 'documents.links.upload', 'documents.links.booking-receipt',
        'emergency.access', 'emergency.shared-pdf',
    ];

    /** Asks for Face ID although its area only needs an approved device. */
    private const CAMERAS = ['smart-home.camera', 'smart-home.camera.api'];

    /** Set while something is worked out that is not shown in this request (unmasked()). */
    private static bool $working = false;

    /**
     * Whether the areas are protected for the member: set up by themselves, or required for everyone
     * (then they stay closed until it is set up).
     */
    public static function on(?User $user): bool
    {
        return $user !== null && (self::required() || self::isSetUp($user));
    }

    public static function required(): bool
    {
        return (bool) config('security.require_vault');
    }

    public static function isSetUp(User $user): bool
    {
        return $user->vault_enabled_at !== null;
    }

    /**
     * The protected area a route or component belongs to, null for everything else.
     */
    public static function areaOf(?string $name): ?string
    {
        $name = Str::after((string) $name, 'api.v1.');

        if ($name === '' || Str::is(self::OPEN, $name)) {
            return null;
        }

        foreach (self::AREAS as $area => $patterns) {
            if (Str::is($patterns, $name)) {
                return $area;
            }
        }

        return null;
    }

    public static function areaOfUrl(?string $url): ?string
    {
        $base = rtrim((string) config('app.url'), '/');

        if (blank($url) || (! str_starts_with($url, '/') && ($base === '' || ! str_starts_with($url, $base)))) {
            return null;
        }

        // Behind the proxy the app lives under a path the routes do not know.
        $path = str_starts_with($url, '/') ? $url : '/'.ltrim(Str::after($url, $base), '/');

        try {
            $route = app('router')->getRoutes()->match(Request::create($path));
            $name = (string) $route->getName();

            return self::areaOf($name) ?? (ProtectedCollections::leadsTo($name, $route->parameters()) ? self::FINANCE : null);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Whether an area needs Face ID or the password; the smart home only an approved device.
     */
    public static function isSecret(?string $area): bool
    {
        return $area !== null && $area !== self::SMART_HOME;
    }

    public static function needsConfirmation(string $name): bool
    {
        return in_array(Str::after($name, 'api.v1.'), self::CAMERAS, true) || self::isSecret(self::areaOf($name));
    }

    /**
     * Whether this browser or app installation may open the protected areas of the member. A browser
     * needs both: its cookie and, once per session and at every opening, a signature with its key.
     */
    public static function trusted(User $user): bool
    {
        if (! self::isSetUp($user)) {
            return false;
        }

        if (self::token() instanceof ApiToken) {
            return self::token()->user_id === $user->id && self::token()->trusted_at !== null;
        }

        $device = self::device($user);

        return $device !== null && self::isBound($device) && session(self::PROVEN) === $device->id;
    }

    public static function isBound(?TrustedDevice $device): bool
    {
        return $device?->approved_at !== null && $device->public_key !== null;
    }

    /**
     * Notes whether this browser signed the challenge with the key of its approval.
     */
    public static function prove(User $user, string $challenge, string $signature): bool
    {
        $device = self::device($user);
        $valid = $device !== null && self::isBound($device) && DeviceKey::check($device, $challenge, $signature);
        session([self::PROVEN => $valid ? $device->id : null]);

        return $valid;
    }

    /**
     * An approval from before browsers had keys may be renewed with a code from the mail while there is
     * no device with a key; from then on only an approved device or an emergency code lets others in.
     */
    public static function canRenew(User $user): bool
    {
        return self::device($user)?->isOutdated() === true
            && ! TrustedDevice::where('user_id', $user->id)->approved()->whereNotNull('public_key')->exists();
    }

    /**
     * The mail alone proves too little for the first device with a key: whoever has a passkey opens with
     * it before, the password is not enough here.
     */
    public static function renewsWithPasskey(User $user): bool
    {
        return self::canRenew($user) && ! self::confirmedWithPasskey() && $user->passkeys()->exists();
    }

    /** Under which name the browser keeps its key: separate for live and staging, and for each member. */
    public static function keySlot(User $user): string
    {
        return self::cookieName().':'.$user->id;
    }

    /**
     * Whether Face ID or the password was given here within the last 15 minutes.
     */
    public static function confirmed(): bool
    {
        return self::secondsLeft() > 0;
    }

    public static function secondsLeft(): int
    {
        if ($token = self::token()) {
            return ApiConfirmation::isConfirmed($token) ? self::SECONDS : 0;
        }

        $user = Auth::user();
        $key = $user instanceof User && self::passkeyOnly($user) ? self::STRONG : 'auth.password_confirmed_at';

        return max(0, self::SECONDS - (now()->getTimestamp() - (int) session($key, 0)));
    }

    /**
     * The member chose that the password opens nothing: only a passkey or security key does. An
     * emergency code together with the password is the way back in.
     */
    public static function passkeyOnly(User $user): bool
    {
        return self::isSetUp($user) && $user->vault_passkey_only;
    }

    /**
     * Whether this app installation may be opened with the password: with passkeys only just once, right
     * after its approval in the browser, to store the key that lies behind Face ID from then on.
     */
    public static function appTakesPassword(User $user, ApiToken $token): bool
    {
        return ! self::passkeyOnly($user)
            || ($token->unlock_hash === null && $token->trusted_at !== null && now()->subMinutes(self::PAIRING_MINUTES)->lt($token->trusted_at));
    }

    /**
     * Opens the areas in this browser for 15 minutes. $strong: with a passkey or an emergency code.
     */
    public static function confirm(bool $strong): void
    {
        session(['auth.password_confirmed_at' => now()->getTimestamp()] + ($strong ? [self::STRONG => now()->getTimestamp()] : []));
    }

    public static function lock(): void
    {
        session()->forget(['auth.password_confirmed_at', self::STRONG]);
    }

    public static function confirmedWithPasskey(): bool
    {
        return (int) session(self::STRONG, 0) > now()->getTimestamp() - self::SECONDS;
    }

    public static function setPasskeyOnly(User $user, bool $only): void
    {
        $user->forceFill(['vault_passkey_only' => $only])->save();

        if ($only) {
            // What was opened with the password closes at once.
            ApiToken::where('user_id', $user->id)->get()->each(ApiConfirmation::forget(...));
        }

        SecurityLog::record($user, $only ? 'vault_passkey_only_on' : 'vault_passkey_only_off');
        SecurityLog::alert($user, $only ? __('Your protected areas now open only with a passkey') : __('Your protected areas open with the password again'), [__('If this was not you, change your password.')]);
    }

    public static function isOpen(User $user): bool
    {
        return ! self::on($user) || (self::trusted($user) && self::confirmed());
    }

    public static function allows(User $user, ?string $area): bool
    {
        return $area === null || ! self::on($user) || (self::trusted($user) && (! self::isSecret($area) || self::confirmed()));
    }

    /**
     * Stops an action until the member confirmed (423: the page or the app asks and the member taps again).
     */
    public static function demand(User $user): void
    {
        if (self::isShownTo($user) && ! self::isOpen($user)) {
            throw new HttpException(423, __('Please confirm that it is you.'));
        }
    }

    /**
     * Whether an entry leading into a protected area must not be shown in this request.
     */
    public static function hides(User $user, ?string $url): bool
    {
        return self::closed($user) && ! self::allows($user, self::areaOfUrl($url));
    }

    public static function hidesArea(User $user, string $area): bool
    {
        return self::closed($user) && ! self::allows($user, $area);
    }

    /**
     * Whether a text about this place must not leave the app (push, e-mail, calendar feed). The smart
     * home may: an alarm about water or a door has to be readable at once.
     */
    public static function withholds(User $user, ?string $url): bool
    {
        return self::on($user) && self::isSecret(self::areaOfUrl($url));
    }

    /**
     * The neutral text for entries of a protected area.
     */
    public static function cover(?string $url): string
    {
        return '🔒 '.match (self::areaOfUrl($url)) {
            self::FINANCE => __('Something in your finances'),
            self::HEALTH => __('Something in health or the emergency folder'),
            self::DOCUMENTS => __('Something in your documents'),
            default => __('Something in a protected area'),
        };
    }

    /**
     * Entries with "title" and "url": those of closed areas keep date and link, not the text.
     *
     * @template T of array
     *
     * @param  array<int, T>  $entries
     * @return array<int, T>
     */
    public static function mask(User $user, array $entries): array
    {
        if (! self::closed($user)) {
            return $entries;
        }

        return array_map(fn (array $entry): array => self::hides($user, $entry['url'] ?? null) ? ['title' => self::cover($entry['url'])] + $entry : $entry, $entries);
    }

    /**
     * The same for entries that leave the app.
     *
     * @template T of array
     *
     * @param  array<int, T>  $entries
     * @return array<int, T>
     */
    public static function outgoing(User $user, array $entries): array
    {
        return array_map(fn (array $entry): array => self::withholds($user, $entry['url'] ?? null) ? ['title' => self::cover($entry['url'])] + $entry : $entry, $entries);
    }

    /**
     * Runs something whose result is not shown in this request (the export to Google).
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function unmasked(Closure $work): mixed
    {
        $before = self::$working;
        self::$working = true;

        try {
            return $work();
        } finally {
            self::$working = $before;
        }
    }

    // ── Devices ─────────────────────────────────────────────────────────

    /**
     * This browser's entry, approved or waiting.
     */
    public static function device(User $user): ?TrustedDevice
    {
        $plain = self::deviceKey();

        if ($plain === '') {
            return null;
        }

        $device = TrustedDevice::where('user_id', $user->id)->where('token', hash('sha256', $plain))->first();

        return $device && ($device->approved_at !== null || $device->isPending()) ? $device : null;
    }

    /**
     * Registers this browser with its public key; without $approved another device has to allow it first.
     */
    public static function register(User $user, string $name, bool $approved, string $publicKey): TrustedDevice
    {
        abort_if(DeviceKey::publicKey($publicKey) === null, 422, __('This browser could not create its key. Please try again or use another browser.'));
        $former = $approved ? self::device($user) : null;
        TrustedDevice::where('user_id', $user->id)->whereNull('approved_at')
            ->where(fn ($query) => $query->where('created_at', '<', now()->subMinutes(TrustedDevice::PENDING_MINUTES))->orWhere('token', hash('sha256', self::deviceKey())))->delete();
        abort_if(! $approved && TrustedDevice::where('user_id', $user->id)->pending()->count() >= 3, 429, __('Too many attempts. Please wait a moment.'));

        $plain = Str::random(64);
        $device = TrustedDevice::create([
            'user_id' => $user->id,
            'name' => mb_substr(trim($name) ?: SecurityLog::device((string) request()->userAgent()), 0, 100),
            'token' => hash('sha256', $plain),
            'public_key' => $publicKey,
            'code' => $approved ? null : (string) random_int(1000, 9999),
            'ip_address' => request()->ip(),
            'approved_at' => $approved ? now() : null,
            'last_used_at' => $approved ? now() : null,
        ]);
        self::remember($plain);

        if ($approved) {
            // The same browser again: its former approval goes.
            $former?->delete();
            session([self::PROVEN => $device->id]);
            self::dropOutdated($user);
            SecurityLog::record($user, 'vault_device_added', details: $device->name);
        } else {
            SecurityLog::record($user, 'vault_device_asked', details: $device->name);
            SecurityLog::alert($user, __('A device wants to open your protected areas'), [
                __('Name: :name', ['name' => $device->name]),
                __('Allow it in your profile under “Login & security” if this was you. Otherwise change your password.'),
            ], urgent: true, anchor: '#vault');
        }

        return $device;
    }

    public static function approve(User $user, TrustedDevice $device): void
    {
        abort_unless($device->user_id === $user->id && $device->isPending(), 404);
        $device->update(['approved_at' => now(), 'code' => null]);
        self::dropOutdated($user);
        SecurityLog::record($user, 'vault_device_added', details: $device->name);
    }

    /**
     * With the first device that has a key, approvals without one are over: so the way by mail works only once.
     */
    private static function dropOutdated(User $user): void
    {
        TrustedDevice::where('user_id', $user->id)->approved()->whereNull('public_key')->delete();
    }

    /**
     * Keeps the cookie alive (browsers drop them after 400 days) and notes the last use once a day.
     */
    public static function touch(User $user): void
    {
        $device = self::token() ? null : self::device($user);

        if ($device?->approved_at !== null && ($device->last_used_at === null || $device->last_used_at->lt(now()->subDay()) || request()->cookie(self::cookieName()) === null)) {
            $device->update(['last_used_at' => now()]);
            self::remember(self::deviceKey());
        }
    }

    /**
     * Every installation has its own cookie: live and staging on one domain would otherwise overwrite
     * each other's approval.
     */
    public static function cookieName(): string
    {
        return self::OLD_COOKIE.'_'.substr(hash('sha256', 'device-cookie|'.config('app.key')), 0, 8);
    }

    /**
     * The key of this browser; devices approved before 1.275 still carry it under the shared name.
     */
    private static function deviceKey(): string
    {
        $key = request()->cookie(self::cookieName()) ?? request()->cookie(self::OLD_COOKIE);

        return is_string($key) ? $key : '';
    }

    private static function remember(string $plain): void
    {
        Cookie::queue(Cookie::make(self::cookieName(), $plain, 60 * 24 * 395, httpOnly: true, sameSite: 'lax'));
        // The rest of this request already belongs to the device.
        request()->cookies->set(self::cookieName(), $plain);
    }

    // ── First setup ─────────────────────────────────────────────────────

    /**
     * The first device has no other device to vouch for it, and a stolen password must not be enough to
     * become it: a code goes to the member's mailbox. Where no mail server is set up there is nothing
     * to check against.
     */
    public static function needsMailCode(): bool
    {
        return ! in_array(config('mail.default'), ['log', 'array', 'null', null], true);
    }

    public static function sendMailCode(User $user): void
    {
        Notification::route('mail', self::mailAddress($user))->notify(new VaultSetupCode(self::newMailCode($user)));
    }

    public static function newMailCode(User $user): string
    {
        $code = (string) random_int(100000, 999999);
        Cache::put(self::mailKey($user), hash('sha256', $code), now()->addMinutes(15));

        return $code;
    }

    /**
     * A code an administrator (or the server) hands to the member when the mail does not arrive. Kept
     * apart from the one in the mail, so asking for a mail does not make it worthless.
     */
    public static function newHandCode(User $user): string
    {
        $code = (string) random_int(100000, 999999);
        Cache::put(self::mailKey($user).':hand', hash('sha256', $code), now()->addMinutes(self::HAND_CODE_MINUTES));

        return $code;
    }

    public static function checkMailCode(User $user, string $code): bool
    {
        $hash = hash('sha256', (string) preg_replace('/\D/', '', $code));
        $valid = collect([Cache::get(self::mailKey($user)), Cache::get(self::mailKey($user).':hand')])->contains(fn (mixed $expected): bool => is_string($expected) && hash_equals($expected, $hash));

        if (! $valid) {
            return false;
        }

        Cache::forget(self::mailKey($user));
        Cache::forget(self::mailKey($user).':hand');

        return true;
    }

    /**
     * An address changed in the last 30 days could be the thief's: then the code goes to the one before.
     */
    public static function mailAddress(User $user): string
    {
        $changed = SecurityEvent::where('user_id', $user->id)->where('event', 'email_changed')->where('created_at', '>=', now()->subDays(30))->oldest('id')->first();

        return filled($changed?->details) ? (string) $changed->details : $user->email;
    }

    private static function mailKey(User $user): string
    {
        return 'vault-setup:'.$user->id;
    }

    // ── One-time codes ──────────────────────────────────────────────────

    /**
     * New codes for a lost phone, readable only now; earlier ones stop working.
     *
     * @return list<string>
     */
    public static function newCodes(User $user): array
    {
        $codes = array_map(fn (): string => implode('-', str_split(self::randomCode(), 5)), range(1, self::CODES));
        $user->forceFill(['vault_codes' => array_map(self::codeHash(...), $codes)])->save();

        return $codes;
    }

    public static function useCode(User $user, string $code): bool
    {
        return DB::transaction(function () use ($user, $code): bool {
            $fresh = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $left = $fresh->vault_codes ?? [];
            $hash = self::codeHash($code);

            if (! in_array($hash, $left, true)) {
                return false;
            }

            $fresh->forceFill(['vault_codes' => array_values(array_diff($left, [$hash]))])->save();
            $user->setRawAttributes($fresh->getAttributes(), true);

            return true;
        });
    }

    /**
     * Switches the protection off and forgets all devices and codes.
     */
    public static function off(User $user): void
    {
        self::clear($user);
        SecurityLog::record($user, 'vault_disabled');
        SecurityLog::alert($user, __('The protection of sensitive areas was switched off'), [__('If this was not you, change your password.')]);
    }

    /**
     * For a member who lost all devices and codes: they set the protection up anew, with a new code.
     */
    public static function reset(User $user, User $admin): void
    {
        self::clear($user);
        SecurityLog::record($user, 'vault_reset_by_admin', details: '#'.$admin->id);
        SecurityLog::alert($user, __('An administrator reset your protected areas'), [
            __(':name did this so you can set up the protection again. If you did not ask for it, change your password.', ['name' => $admin->name]),
        ]);
    }

    private static function clear(User $user): void
    {
        $user->forceFill(['vault_enabled_at' => null, 'vault_codes' => null, 'vault_passkey_only' => false])->save();
        TrustedDevice::where('user_id', $user->id)->delete();
        ApiToken::where('user_id', $user->id)->update(['trusted_at' => null, 'unlock_hash' => null]);
    }

    /** Fifteen characters without look-alikes: about 73 bits, so a plain hash is enough. */
    private static function randomCode(): string
    {
        $letters = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

        return implode('', array_map(fn (): string => $letters[random_int(0, strlen($letters) - 1)], range(1, 15)));
    }

    private static function codeHash(string $code): string
    {
        return hash('sha256', (string) preg_replace('/[^A-Z0-9]/', '', mb_strtoupper($code)));
    }

    private static function token(): ?ApiToken
    {
        $token = request()->attributes->get('api_token');

        return $token instanceof ApiToken ? $token : null;
    }

    /**
     * Whether the current request shows something to this member (not a job, a command or a public link).
     */
    public static function isShownTo(User $user): bool
    {
        return ! self::$working && request()->route() !== null && Auth::id() === $user->id;
    }

    private static function closed(User $user): bool
    {
        return self::on($user) && self::isShownTo($user) && ! self::isOpen($user);
    }
}
