<?php

use App\Models\AdminKey;
use App\Models\User;
use App\Support\Security\AdminSeal;
use App\Support\Security\Passkeys\AdminKeyOptions;
use App\Support\Security\Passkeys\StoreAdminKey;
use App\Support\Security\SecurityLog;
use App\Support\Security\Vault;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/**
 * Confirming protected actions of an administrator (App\Support\Security\AdminSeal): code from the
 * mail, then the security key. Also registers the two keys – the first one after the mail code, every
 * further change only with a key that is already known.
 */
new class extends Component
{
    public string $code = '';

    #[Locked]
    public bool $sent = false;

    public string $name = '';

    public bool $adding = false;

    public function mount(): void
    {
        $this->authorize('admin');
    }

    private function admin(): User
    {
        $this->authorize('admin');

        return Auth::user() ?? abort(401);
    }

    /**
     * The own approved device has to be open; otherwise the lock sheet asks.
     */
    private function isReady(): bool
    {
        if (AdminSeal::isReady($this->admin())) {
            return true;
        }

        if (Vault::isSetUp($this->admin())) {
            $this->js("window.dispatchEvent(new CustomEvent('vault-needed'))");
        }

        return false;
    }

    public function sendCode(): void
    {
        $this->resetErrorBag();

        if (! $this->isReady()) {
            return;
        }

        if (! RateLimiter::attempt('admin-seal-mail:'.$this->admin()->id, 5, fn (): bool => true, 3600)) {
            $this->addError('code', __('Too many attempts. Please wait a moment.'));

            return;
        }

        if (! Vault::needsMailCode()) {
            $this->addError('code', __('No mail server is set up. Without mails these actions only work on the server.'));

            return;
        }

        try {
            AdminSeal::sendCode($this->admin());
            $this->sent = true;
            $this->code = '';
        } catch (Throwable $exception) {
            report($exception);
            $this->addError('code', __('The mail could not be sent. Please check the mail settings.'));
        }
    }

    public function checkCode(): void
    {
        $this->resetErrorBag();
        $key = 'admin-seal-code:'.$this->admin()->id;

        if (! $this->isReady()) {
            return;
        }

        if (RateLimiter::tooManyAttempts($key, 5)) {
            $this->addError('code', __('Too many attempts. Please wait a moment.'));

            return;
        }

        if (! AdminSeal::checkCode($this->admin(), $this->code)) {
            RateLimiter::hit($key, 900);
            $this->addError('code', __('The code is not valid.'));

            return;
        }

        RateLimiter::clear($key);
        $this->reset('code', 'sent');
    }

    public function keyOptions(): ?string
    {
        return $this->isReady() && AdminSeal::hasCode($this->admin()) ? AdminSeal::options($this->admin()) : null;
    }

    public function checkKey(string $credential): void
    {
        $this->resetErrorBag();

        if (! AdminSeal::checkKey($this->admin(), $credential)) {
            SecurityLog::record($this->admin(), 'admin_key_failed');
            $this->addError('key', __('The security key could not be verified.'));

            return;
        }

        SecurityLog::record($this->admin(), 'admin_key_used');
        $this->dispatch('admin-sealed');
    }

    private function mayAdd(): bool
    {
        $keys = AdminSeal::keys($this->admin());

        return $keys->count() < AdminSeal::MAX_KEYS && ($keys->isEmpty() ? AdminSeal::hasCode($this->admin()) : AdminSeal::isConfirmed($this->admin()));
    }

    /**
     * Registration options for the browser; called by the Alpine component passkeyRegister.
     */
    public function prepare(AdminKeyOptions $options): ?string
    {
        if (! $this->isReady() || ! $this->mayAdd()) {
            return null;
        }

        $this->validate(['name' => ['required', 'string', 'max:60']], attributes: ['name' => __('Name of the key')]);
        $json = $options->forAdmin($this->admin());
        session(['admin.key_options' => $json]);

        return $json;
    }

    public function store(string $credential, StoreAdminKey $store): void
    {
        $options = session()->pull('admin.key_options');
        abort_unless(is_string($options) && $this->mayAdd(), 422);
        $this->validate(['name' => ['required', 'string', 'max:60']]);

        try {
            $key = $store->forAdmin($this->admin(), $credential, $options, request()->getHost(), trim($this->name));
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);
            $this->addError('name', __('The security key could not be saved. Please try again.'));

            return;
        }

        AdminSeal::forget();
        SecurityLog::record($this->admin(), 'admin_key_added', details: $key->name);
        SecurityLog::alert($this->admin(), __('A security key for administration was added'), [__('Name: :name', ['name' => $key->name]), __('If this was not you, change your password.')]);
        $this->reset('name', 'adding');
        $this->dispatch('toast', message: __('Security key saved.'));
    }

    public function remove(int $id): void
    {
        if (! AdminSeal::isConfirmed($this->admin())) {
            return;
        }

        $key = AdminKey::where('authenticatable_id', $this->admin()->id)->findOrFail($id);
        $key->delete();
        SecurityLog::record($this->admin(), 'admin_key_removed', details: $key->name);
        SecurityLog::alert($this->admin(), __('A security key for administration was removed'), [__('Name: :name', ['name' => $key->name]), __('If this was not you, change your password.')]);
    }

    public function with(): array
    {
        $admin = $this->admin();

        return [
            'keys' => AdminSeal::keys($admin),
            'isSetUp' => Vault::isSetUp($admin),
            'hasCode' => AdminSeal::hasCode($admin),
            'confirmed' => AdminSeal::isConfirmed($admin),
        ];
    }
}; ?>

<section x-data x-on:vault-opened.window="$wire.$refresh()" id="seal" class="scroll-mt-20 rounded-2xl bg-white p-4 text-sm shadow-xs dark:bg-gray-800">
    <h3 class="font-medium text-gray-900 dark:text-gray-100">🔐 {{ __('Protected actions') }}</h3>
    <p class="mt-1 text-gray-600 dark:text-gray-400">{{ __('Creating codes and resetting the protection of others takes your approved device, a code by e-mail and your security key (YubiKey).') }}</p>

    @if (! $isSetUp)
        <p class="mt-3 rounded-lg bg-amber-50 p-3 text-amber-900 dark:bg-amber-900/30 dark:text-amber-100">{{ __('Set up your own protected areas first.') }} <a href="{{ route('profile') }}#vault" class="font-medium underline">{{ __('Set up now') }}</a></p>
    @elseif ($confirmed)
        <p class="mt-3 rounded-lg bg-emerald-50 p-3 text-emerald-900 dark:bg-emerald-900/30 dark:text-emerald-100" role="status">{{ __('Confirmed. Protected actions are possible for ten minutes.') }}</p>
    @elseif ($hasCode && $keys->isNotEmpty())
        <div class="mt-3" x-data="securityKey" data-cancelled="{{ __('Cancelled.') }}" data-failed="{{ __('The security key could not be verified.') }}">
            <p class="text-gray-700 dark:text-gray-300">{{ __('Now plug in your security key or hold it to the phone.') }}</p>
            <x-primary-button type="button" x-on:click="check" x-bind:disabled="busy" class="mt-2">{{ __('Confirm with the security key') }}</x-primary-button>
            <p x-show="error" x-cloak x-text="error" role="alert" class="mt-2 text-red-600 dark:text-red-400"></p>
            <x-input-error :messages="$errors->get('key')" class="mt-2" />
        </div>
    @elseif (! $hasCode)
        @if ($keys->isEmpty())
            <p class="mt-3 rounded-lg bg-amber-50 p-3 text-amber-900 dark:bg-amber-900/30 dark:text-amber-100">{{ __('No security key registered yet. Register two: one for every day and one as a backup in a safe place.') }}</p>
        @endif
        @if ($sent)
            <form wire:submit="checkCode" class="mt-3">
                <x-input-label for="seal-code" :value="__('Code from the e-mail')" />
                <div class="mt-1 flex flex-wrap items-center gap-3">
                    <x-text-input id="seal-code" wire:model="code" inputmode="numeric" autocomplete="one-time-code" maxlength="10" class="w-40 text-lg tracking-widest" required />
                    <x-primary-button>{{ __('Continue') }}</x-primary-button>
                    <button type="button" wire:click="sendCode" class="min-h-11 text-indigo-600 underline dark:text-indigo-400">{{ __('Send again') }}</button>
                </div>
            </form>
        @else
            <x-primary-button type="button" wire:click="sendCode" class="mt-3">{{ $keys->isEmpty() ? __('Register a security key') : __('Confirm by e-mail and key') }}</x-primary-button>
        @endif
        <x-input-error :messages="$errors->get('code')" class="mt-2" />
    @endif

    @if ($isSetUp && (($keys->isEmpty() && $hasCode) || ($confirmed && $keys->count() < \App\Support\Security\AdminSeal::MAX_KEYS)))
        <form x-data="passkeyRegister" x-on:submit.prevent="register" class="mt-4 rounded-xl bg-gray-50 p-3 dark:bg-gray-900/40" data-cancelled="{{ __('Cancelled.') }}" data-failed="{{ __('The security key could not be saved. Please try again.') }}">
            <x-input-label for="seal-name" :value="$keys->isEmpty() ? __('Name of the first key') : __('Name of the backup key')" />
            <x-text-input id="seal-name" wire:model="name" maxlength="60" class="mt-1 block w-full" :placeholder="$keys->isEmpty() ? __('e.g. YubiKey on the key ring') : __('e.g. YubiKey in the safe')" required />
            <x-input-error :messages="$errors->get('name')" class="mt-1" />
            <p class="mt-2 text-xs text-gray-600 dark:text-gray-400">{{ __('The key needs a PIN. If it has none yet, the browser asks you to set one.') }}</p>
            <x-primary-button x-bind:disabled="busy" class="mt-3">{{ $keys->isEmpty() ? __('Register the first key') : __('Register the backup key') }}</x-primary-button>
            <p x-show="error" x-cloak x-text="error" role="alert" class="mt-2 text-red-600 dark:text-red-400"></p>
        </form>
    @endif

    @if ($keys->isNotEmpty())
        <ul class="mt-4 divide-y divide-gray-100 dark:divide-gray-700">
            @foreach ($keys as $key)
                <li wire:key="admin-key-{{ $key->id }}" class="flex items-center justify-between gap-3 py-2">
                    <span class="min-w-0"><span class="block truncate font-medium text-gray-900 dark:text-gray-100">{{ $key->name }}</span>
                        <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $key->last_used_at ? __('last used :time', ['time' => $key->last_used_at->diffForHumans()]) : __('not used yet') }}</span></span>
                    @if ($confirmed)<button type="button" wire:click="remove({{ $key->id }})" wire:confirm="{{ __('Remove this security key?') }}" class="min-h-11 shrink-0 text-red-600 underline dark:text-red-400">{{ __('Remove') }}</button>@endif
                </li>
            @endforeach
        </ul>
        @if ($keys->count() < \App\Support\Security\AdminSeal::MAX_KEYS)
            <p class="text-xs text-amber-700 dark:text-amber-300">{{ __('The backup key is still missing. Confirm once, then you can register it.') }}</p>
        @endif
    @endif
</section>
