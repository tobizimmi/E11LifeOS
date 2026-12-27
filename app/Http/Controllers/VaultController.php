<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\Security\DeviceKey;
use App\Support\Security\Passkeys\AuthenticationOptions;
use App\Support\Security\SecurityLog;
use App\Support\Security\Vault;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Session;
use Illuminate\View\View;
use Livewire\Livewire;
use Spatie\LaravelPasskeys\Actions\FindPasskeyToAuthenticateAction;
use Spatie\LaravelPasskeys\Models\Passkey;
use Throwable;

/**
 * The lock of the protected areas (App\Support\Security\Vault): Face ID or password, asking for this
 * browser to be approved, and the one-time codes for a lost phone. Used by the lock page and the sheet
 * that covers an open page when the time is up (component x-vault-lock).
 */
class VaultController extends Controller
{
    public function show(Request $request): View|RedirectResponse
    {
        $user = $this->user($request);

        if (Vault::isOpen($user)) {
            return redirect()->intended(route('dashboard'));
        }

        // Nothing to open yet: the page explains the setup and leads to it.
        if (Vault::on($user) && ! Vault::isSetUp($user)) {
            return view('vault.setup');
        }

        // The smart home needs no Face ID, only this device.
        if (Vault::trusted($user) && ! $this->asksForFace($request)) {
            return redirect()->to($this->next($request));
        }

        // The page has no Livewire component, but the lock needs Alpine, which comes with Livewire.
        Livewire::forceAssetInjection();

        return view('vault.unlock', ['next' => $this->next($request), 'deviceOnly' => ! $this->asksForFace($request)]);
    }

    public function state(Request $request): JsonResponse
    {
        return $this->answer($this->user($request));
    }

    /**
     * Something new for the browser to sign with its key.
     */
    public function challenge(): JsonResponse
    {
        return response()->json(['challenge' => DeviceKey::challenge()])->header('Cache-Control', 'no-store');
    }

    /**
     * The browser shows that it has the key of its approval (without the member doing anything).
     */
    public function prove(Request $request): JsonResponse
    {
        $data = $request->validate(['challenge' => ['required', 'string', 'max:100'], 'signature' => ['required', 'string', 'max:200']]);
        $user = $this->user($request);
        Vault::prove($user, $data['challenge'], $data['signature']);

        return $this->answer($user);
    }

    public function options(Request $request, AuthenticationOptions $options): JsonResponse
    {
        $passkeys = $this->user($request)->passkeys;
        abort_if($passkeys->isEmpty(), 404);

        return response()->json(json_decode($options->execute($passkeys->map(fn (Passkey $passkey) => $passkey->data->publicKeyCredentialId)->all()), true));
    }

    /**
     * Face ID (a passkey) or the password: opens the areas for 15 minutes on an approved device, which
     * signs a challenge along with it every time.
     */
    public function confirm(Request $request, FindPasskeyToAuthenticateAction $findPasskey): JsonResponse
    {
        $data = $request->validate(['credential' => ['required_without:password', 'nullable', 'string', 'max:20000'], 'password' => ['required_without:credential', 'nullable', 'string', 'max:255'], 'challenge' => ['nullable', 'string', 'max:100'], 'signature' => ['nullable', 'string', 'max:200']]);
        $user = $this->user($request);
        $strong = filled($data['credential'] ?? null);

        if (! $strong && Vault::passkeyOnly($user)) {
            return response()->json(['message' => __('The password alone opens nothing here. Please use your passkey.')], 422);
        }

        if (! $strong && Vault::renewsWithPasskey($user)) {
            return response()->json(['message' => __('This device has to be approved again. Please use your passkey for that.')], 422);
        }

        $this->guard($user, 'confirm-password:'.$user->id);

        if ($strong) {
            $options = Session::pull('passkey-authentication-options');
            $passkey = $options ? rescue(fn () => $findPasskey->execute($data['credential'], $options), null, false) : null;
            $valid = $passkey?->authenticatable instanceof User && $passkey->authenticatable->id === $user->id;
        } else {
            $valid = Hash::check((string) ($data['password'] ?? ''), $user->password);
        }

        if (! $valid) {
            RateLimiter::hit('confirm-password:'.$user->id, 300);
            SecurityLog::record($user, 'login_failed', $request, 'vault');

            return response()->json(['message' => $strong ? (Vault::passkeyOnly($user) ? __('This passkey could not be verified. Please try again.') : __('This passkey could not be verified. Please use your password.')) : __('The password is incorrect.')], 422);
        }

        RateLimiter::clear('confirm-password:'.$user->id);
        Vault::prove($user, (string) ($data['challenge'] ?? ''), (string) ($data['signature'] ?? ''));
        Vault::confirm($strong);

        return $this->answer($user);
    }

    /**
     * Asks the approved devices to allow this browser.
     */
    public function device(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['nullable', 'string', 'max:100'], 'key' => ['required', 'string', 'max:200']]);
        $user = $this->user($request);
        abort_unless(Vault::isSetUp($user) && Vault::confirmed(), 423);

        if (! Vault::trusted($user)) {
            Vault::register($user, (string) ($data['name'] ?? ''), approved: false, publicKey: $data['key']);
        }

        return $this->answer($user);
    }

    /**
     * A one-time code approves this browser without another device. Where only passkeys count, it also
     * stands in for a lost passkey, together with the password.
     */
    public function code(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:40'], 'name' => ['nullable', 'string', 'max:100'], 'password' => ['nullable', 'string', 'max:255'], 'key' => ['nullable', 'string', 'max:200']]);
        $user = $this->user($request);
        // Checked first, so no code is spent on a browser that cannot be approved.
        abort_if(! Vault::trusted($user) && DeviceKey::publicKey((string) ($data['key'] ?? '')) === null, 422, __('This browser could not create its key. Please try again or use another browser.'));
        $instead = Vault::passkeyOnly($user) && ! Vault::confirmed();
        abort_unless(Vault::isSetUp($user) && ($instead || Vault::confirmed()), 423);
        $this->guard($user, 'vault-code:'.$user->id);

        // The code is only spent when the password is right.
        if (($instead && ! Hash::check((string) ($data['password'] ?? ''), $user->password)) || ! Vault::useCode($user, $data['code'])) {
            RateLimiter::hit('vault-code:'.$user->id, 900);

            return response()->json(['message' => $instead ? __('Password or code is not right, or the code was already used.') : __('This code is not valid or was already used.')], 422);
        }

        RateLimiter::clear('vault-code:'.$user->id);

        if ($instead) {
            Vault::confirm(strong: true);
        }

        if (! Vault::trusted($user)) {
            Vault::register($user, (string) ($data['name'] ?? ''), approved: true, publicKey: (string) ($data['key'] ?? ''));
        }

        SecurityLog::record($user, 'vault_code_used', $request);
        SecurityLog::alert($user, __('An emergency code opened your protected areas'), [
            __('Codes left: :count', ['count' => count($user->vault_codes ?? [])]),
            __('If this was not you, change your password and block the device in your profile.'),
        ]);

        return $this->answer($user);
    }

    /**
     * Renews an approval from before browsers had keys: first sends the code, then takes it.
     */
    public function renew(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['nullable', 'string', 'max:20'], 'key' => ['required_with:code', 'nullable', 'string', 'max:200']]);
        $user = $this->user($request);
        abort_unless(Vault::confirmed() && Vault::canRenew($user) && ! Vault::renewsWithPasskey($user), 423, __('This device has to be approved again. Please use your passkey for that.'));

        if (Vault::needsMailCode() && blank($data['code'] ?? null)) {
            abort_unless(RateLimiter::attempt('vault-mail:'.$user->id, 5, fn (): bool => true, 3600), 429, __('Too many attempts. Please wait a moment.'));

            try {
                Vault::sendMailCode($user);
            } catch (Throwable $exception) {
                report($exception);

                return response()->json(['message' => __('The mail could not be sent. Please try again later or ask your administrator.')], 503);
            }

            return response()->json(['mailed' => true]);
        }

        abort_if(DeviceKey::publicKey((string) ($data['key'] ?? '')) === null, 422, __('This browser could not create its key. Please try again or use another browser.'));
        $this->guard($user, 'vault-mail-code:'.$user->id);

        if (Vault::needsMailCode() && ! Vault::checkMailCode($user, (string) $data['code'])) {
            RateLimiter::hit('vault-mail-code:'.$user->id, 900);

            return response()->json(['message' => __('The code is not valid.')], 422);
        }

        RateLimiter::clear('vault-mail-code:'.$user->id);
        Vault::register($user, (string) Vault::device($user)?->name, approved: true, publicKey: (string) $data['key']);

        return $this->answer($user);
    }

    /**
     * Closes the areas at once ("Lock now").
     */
    public function lock(Request $request): RedirectResponse
    {
        Vault::lock();

        return redirect()->route('dashboard');
    }

    private function answer(User $user): JsonResponse
    {
        // During the setup there is no approved device yet; being the member is enough.
        $trusted = ! Vault::isSetUp($user) || Vault::trusted($user);

        return response()->json([
            'confirmed' => Vault::confirmed() && ! Vault::renewsWithPasskey($user),
            'seconds' => Vault::secondsLeft(),
            'trusted' => $trusted,
            'hasPasskey' => $user->passkeys()->exists(),
            // Approved, but the key was not shown in this session yet: the browser does it by itself.
            'provable' => ! $trusted && Vault::isBound(Vault::device($user)),
            'renewable' => ! $trusted && Vault::canRenew($user),
            'code' => $trusted ? null : Vault::device($user)?->code,
        ])->header('Cache-Control', 'no-store');
    }

    private function guard(User $user, string $key): void
    {
        if (RateLimiter::tooManyAttempts($key, 5)) {
            SecurityLog::lockout($user);
            abort(429, __('auth.throttle', ['seconds' => RateLimiter::availableIn($key), 'minutes' => ceil(RateLimiter::availableIn($key) / 60)]));
        }
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    private function asksForFace(Request $request): bool
    {
        $area = Vault::areaOfUrl($this->next($request));

        return $area === null || Vault::isSecret($area) || str_contains($this->next($request), 'camera');
    }

    /**
     * Where to go once open: the page that was asked for.
     */
    private function next(Request $request): string
    {
        return (string) $request->session()->get('url.intended', route('dashboard'));
    }
}
