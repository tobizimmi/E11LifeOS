<?php

use App\Models\ApiToken;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Support\Security\ApiConfirmation;
use App\Support\Security\SecurityLog;
use App\Support\Security\Vault;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/**
 * Protected areas: switching them on (codes first, then this browser), approving and blocking devices.
 * Every change needs Face ID or the password within the last 15 minutes on an approved device.
 */
new class extends Component
{
    /** @var list<string> shown once */
    public array $codes = [];

    public bool $saved = false;

    /** The code from the mail, asked for at the first setup. */
    public string $mailCode = '';

    #[Locked]
    public ?string $mailedTo = null;

    private function user(): User
    {
        return Auth::user() ?? abort(401);
    }

    /**
     * Without a confirmation the lock sheet opens; the member taps again afterwards.
     */
    private function mayChange(): bool
    {
        if (Vault::confirmed() && (! Vault::isSetUp($this->user()) || Vault::isOpen($this->user()))) {
            return true;
        }

        $this->js("window.dispatchEvent(new CustomEvent('vault-needed'))");

        return false;
    }

    public function setUp(): void
    {
        $user = $this->user();

        if (Vault::isSetUp($user) || ! $this->mayChange()) {
            return;
        }

        if (! $this->isProven()) {
            $this->sendMailCode();

            return;
        }

        $this->codes = Vault::newCodes($user);
        $this->saved = false;
    }

    /**
     * A stolen password must not be enough to become the first approved device.
     */
    private function isProven(): bool
    {
        return ! Vault::needsMailCode() || (int) session('vault.proven_at', 0) > now()->subMinutes(15)->getTimestamp();
    }

    public function sendMailCode(): void
    {
        $this->resetErrorBag('mailCode');
        $user = $this->user();

        if (Vault::isSetUp($user) || ! $this->mayChange()) {
            return;
        }

        // The field shows in any case: an administrator can hand out a code as well.
        $this->mailedTo = preg_replace('/(?<=.).(?=[^@]*?.@)/u', '•', Vault::mailAddress($user));
        $this->mailCode = '';

        if (! RateLimiter::attempt('vault-mail:'.$user->id, 5, fn (): bool => true, 3600)) {
            $this->addError('mailCode', __('Too many attempts. Please wait a moment.'));

            return;
        }

        try {
            Vault::sendMailCode($user);
        } catch (Throwable $exception) {
            report($exception);
            $this->addError('mailCode', __('The mail could not be sent. Please try again later or ask your administrator.'));

        }
    }

    public function checkMailCode(): void
    {
        $this->resetErrorBag('mailCode');
        $user = $this->user();
        $key = 'vault-mail-code:'.$user->id;

        if (RateLimiter::tooManyAttempts($key, 5)) {
            $this->addError('mailCode', __('Too many attempts. Please wait a moment.'));

            return;
        }

        if (! Vault::checkMailCode($user, $this->mailCode)) {
            RateLimiter::hit($key, 900);
            $this->addError('mailCode', __('The code is not valid.'));

            return;
        }

        RateLimiter::clear($key);
        session(['vault.proven_at' => now()->getTimestamp()]);
        $this->reset('mailCode', 'mailedTo');
        $this->setUp();
    }

    public function activate(string $publicKey): void
    {
        $user = $this->user();
        $this->validate(['saved' => ['accepted']], ['saved.accepted' => __('Please store the codes first: without them a lost phone locks you out.')]);

        if (Vault::isSetUp($user) || count($user->vault_codes ?? []) !== Vault::CODES || ! $this->mayChange() || ! $this->isProven()) {
            return;
        }

        Vault::register($user, '', approved: true, publicKey: $publicKey);
        $user->forceFill(['vault_enabled_at' => now()])->save();
        SecurityLog::record($user, 'vault_enabled');
        SecurityLog::alert($user, __('The protection of sensitive areas was set up'), [
            __('Device: :device', ['device' => SecurityLog::device((string) request()->userAgent())]),
            __('If this was not you, change your password.'),
        ]);
        session()->forget('vault.proven_at');
        $this->codes = [];
        $this->dispatch('toast', message: __('Your sensitive areas are protected now.'));

        // Back to where the lock page interrupted.
        if ($next = session()->pull('url.intended')) {
            $this->redirect($next, navigate: true);
        }
    }

    public function approve(int $id): void
    {
        if ($this->mayChange()) {
            Vault::approve($this->user(), TrustedDevice::where('user_id', $this->user()->id)->findOrFail($id));
            $this->dispatch('toast', message: __('Device approved.'));
        }
    }

    public function block(int $id): void
    {
        if ($this->mayChange()) {
            $device = TrustedDevice::where('user_id', $this->user()->id)->findOrFail($id);
            $device->delete();
            SecurityLog::record($this->user(), 'vault_device_removed', details: $device->name);
            $this->dispatch('toast', message: __('Device blocked.'));
        }
    }

    public function toggleApp(int $id): void
    {
        if (! Vault::isSetUp($this->user()) || ! $this->mayChange()) {
            return;
        }

        $token = ApiToken::where('user_id', $this->user()->id)->whereNull('scope')->findOrFail($id);
        $trusted = $token->trusted_at === null;
        $token->forceFill(['trusted_at' => $trusted ? now() : null] + ($trusted ? [] : ['unlock_hash' => null]))->save();
        ApiConfirmation::forget($token);
        SecurityLog::record($this->user(), $trusted ? 'vault_device_added' : 'vault_device_removed', details: $token->name);
    }

    public function renewCodes(): void
    {
        if (Vault::isSetUp($this->user()) && $this->mayChange()) {
            $this->codes = Vault::newCodes($this->user());
            SecurityLog::record($this->user(), 'vault_codes_renewed');
        }
    }

    /**
     * Only after opening with a passkey here: that proves it works before the password stops counting.
     */
    public function togglePasskeyOnly(): void
    {
        $this->resetErrorBag('passkeyOnly');
        $user = $this->user();

        if (! Vault::isSetUp($user) || ! $this->mayChange()) {
            return;
        }

        if ($user->vault_passkey_only) {
            Vault::setPasskeyOnly($user, false);
            $this->dispatch('toast', message: __('The password opens your protected areas again.'));

            return;
        }

        if (! $user->passkeys()->exists() || ($user->vault_codes ?? []) === []) {
            $this->addError('passkeyOnly', $user->passkeys()->exists() ? __('Create new emergency codes first: they are your way in if the passkey is lost.') : __('Add a passkey above first.'));

            return;
        }

        if (! Vault::confirmedWithPasskey()) {
            Vault::lock();
            $this->addError('passkeyOnly', __('Please open once with your passkey, then tap here again.'));
            $this->mayChange();

            return;
        }

        Vault::setPasskeyOnly($user, true);
        $this->dispatch('toast', message: __('From now on only your passkey opens the protected areas.'));
    }

    public function hideCodes(): void
    {
        $this->codes = [];
    }

    public function switchOff(): void
    {
        if (Vault::isSetUp($this->user()) && ! Vault::required() && $this->mayChange()) {
            Vault::off($this->user());
            $this->codes = [];
            $this->dispatch('toast', message: __('The protection is switched off.'));
        }
    }

    public function with(): array
    {
        $user = $this->user();
        $on = Vault::isSetUp($user);

        return [
            'on' => $on,
            'required' => Vault::required(),
            'open' => Vault::isOpen($user),
            'current' => $on ? Vault::device($user)?->id : null,
            'pending' => $on ? TrustedDevice::where('user_id', $user->id)->pending()->latest()->get() : collect(),
            'devices' => $on ? TrustedDevice::where('user_id', $user->id)->approved()->latest('last_used_at')->get() : collect(),
            'apps' => $on ? ApiToken::where('user_id', $user->id)->whereNull('scope')->get()->sortByDesc(fn (ApiToken $app) => $app->last_used_at ?? $app->created_at)->values() : collect(),
            'codesLeft' => count($user->vault_codes ?? []),
            'hasPasskey' => $user->passkeys()->exists(),
            'passkeyCount' => $user->passkeys()->count(),
            'passkeyOnly' => Vault::passkeyOnly($user),
        ];
    }
}; ?>

<section x-data x-on:vault-opened.window="$wire.$refresh()" @if ($on) wire:poll.visible.20s @endif>
    <header>
        <h2 class="text-lg font-medium text-gray-900 dark:text-gray-100">🛡️ {{ __('Protected areas') }}</h2>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Like in a banking app: finances, health, emergency folder, paperless and drives open only on devices you approved, and for 15 minutes after Face ID. The smart home only needs an approved device; locks, alarm and cameras also ask for Face ID.') }}</p>
    </header>

    @if ($codes !== [])
        <div class="mt-4 rounded-xl bg-amber-50 p-4 dark:bg-amber-900/30">
            <h3 class="font-medium text-amber-900 dark:text-amber-100">{{ __('Your emergency codes') }}</h3>
            <p class="mt-1 text-sm text-amber-900 dark:text-amber-100">{{ __('Print them or keep them in your password manager. Each works once and approves a new device if your phone is lost. They are shown only now.') }}</p>
            <ul class="mt-3 grid grid-cols-1 gap-1 font-mono text-sm text-gray-900 min-[380px]:grid-cols-2 dark:text-gray-100" x-ref="codes">
                @foreach ($codes as $code)<li>{{ $code }}</li>@endforeach
            </ul>
            <button type="button" x-data="{ done: false }" x-on:click="navigator.clipboard?.writeText([...$refs.codes.children].map((entry) => entry.textContent.trim()).join('\n')).then(() => done = true)" class="mt-2 min-h-11 text-sm font-medium text-indigo-700 underline dark:text-indigo-300"><span x-text="done ? @js(__('Copied')) : @js(__('Copy all'))">{{ __('Copy all') }}</span></button>
            @if ($on)
                <x-primary-button type="button" wire:click="hideCodes" class="mt-2 w-full">{{ __('I stored them') }}</x-primary-button>
            @else
                <label class="mt-2 flex min-h-11 items-center gap-3 text-sm text-gray-900 dark:text-gray-100"><input type="checkbox" wire:model="saved" class="size-5 rounded border-gray-300 text-indigo-600"> {{ __('I stored the codes in a safe place.') }}</label>
                <x-input-error :messages="$errors->get('saved')" class="mt-1" />
                <x-primary-button type="button" x-data="vaultSetup({{ \Illuminate\Support\Js::from(['slot' => Vault::keySlot(auth()->user()), 'failed' => __('This browser could not create its key. Please try again or use another browser.')]) }})" x-on:click="activate()" class="mt-3 w-full">{{ __('Switch the protection on') }}</x-primary-button>
            @endif
        </div>
    @endif

    @if (! $on)
        @if ($required)
            <p class="mt-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-900 dark:bg-amber-900/30 dark:text-amber-100">{{ __('Required for everyone here: until you set it up, these areas stay closed.') }}</p>
        @endif
        @if ($mailedTo)
            <form wire:submit="checkMailCode" class="mt-4 rounded-xl bg-indigo-50 p-4 dark:bg-indigo-900/30">
                <x-input-label for="vault-mail-code" :value="__('Code from the e-mail to :address', ['address' => $mailedTo])" />
                <x-text-input id="vault-mail-code" wire:model="mailCode" inputmode="numeric" autocomplete="one-time-code" maxlength="10" class="mt-1 block w-full text-lg tracking-widest" required />
                <x-input-error :messages="$errors->get('mailCode')" class="mt-1" />
                <p class="mt-2 text-xs text-gray-600 dark:text-gray-400">{{ __('So a stolen password alone is not enough to set this up. The code is valid for 15 minutes.') }} {{ __('No mail? Your administrator can create a code for you.') }}</p>
                <div class="mt-3 flex flex-wrap items-center gap-3">
                    <x-primary-button>{{ __('Continue') }}</x-primary-button>
                    <button type="button" wire:click="sendMailCode" class="min-h-11 text-sm text-indigo-700 underline dark:text-indigo-300">{{ __('Send again') }}</button>
                </div>
            </form>
        @elseif ($codes === [])
            <x-input-error :messages="$errors->get('mailCode')" class="mt-3" />
            @unless ($hasPasskey)
                <p class="mt-4 rounded-lg bg-gray-50 p-3 text-sm text-gray-700 dark:bg-gray-900/40 dark:text-gray-300">{{ __('Tip: add a passkey above first. Then Face ID is enough; otherwise you type your password each time.') }}</p>
            @endunless
            <x-primary-button type="button" wire:click="setUp" class="mt-4">{{ __('Set up') }}</x-primary-button>
        @endif
    @else
        @foreach ($pending as $device)
            <div wire:key="pending-{{ $device->id }}" class="mt-4 rounded-xl bg-indigo-50 p-4 dark:bg-indigo-900/30">
                <p class="font-medium text-gray-900 dark:text-gray-100">{{ __(':name wants access', ['name' => $device->name]) }}</p>
                <p class="mt-1 text-sm text-gray-700 dark:text-gray-300">{{ __('Allow it only if the new device shows this number:') }}</p>
                <p class="my-2 text-3xl font-semibold tracking-widest tabular-nums text-gray-900 dark:text-gray-100">{{ $device->code }}</p>
                <p class="text-xs text-gray-600 dark:text-gray-400">{{ $device->created_at->diffForHumans() }} · {{ $device->ip_address }}</p>
                <div class="mt-3 flex flex-wrap gap-2">
                    <x-primary-button type="button" wire:click="approve({{ $device->id }})">{{ __('Allow') }}</x-primary-button>
                    <x-secondary-button type="button" wire:click="block({{ $device->id }})">{{ __('Reject') }}</x-secondary-button>
                </div>
            </div>
        @endforeach

        <h3 class="mt-6 text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Approved browsers') }}</h3>
        <ul class="mt-1 divide-y divide-gray-100 dark:divide-gray-700">
            @forelse ($devices as $device)
                <li wire:key="trusted-{{ $device->id }}" class="flex items-center justify-between gap-3 py-2 text-sm">
                    <span class="min-w-0">
                        <span class="block truncate font-medium text-gray-900 dark:text-gray-100">{{ $device->name }}@if ($device->id === $current) · {{ __('this device') }}@endif</span>
                        <span class="block text-xs text-gray-500 dark:text-gray-400">{{ __('last used :time', ['time' => ($device->last_used_at ?? $device->created_at)->diffForHumans()]) }}@if ($device->isOutdated()) · <span class="text-amber-700 dark:text-amber-300">{{ __('has to be approved again') }}</span>@endif</span>
                    </span>
                    <button type="button" wire:click="block({{ $device->id }})" wire:confirm="{{ $device->id === $current ? __('Block this device here? You then need another approved device or an emergency code.') : __('Block this device for protected areas?') }}" class="min-h-11 shrink-0 text-red-600 underline dark:text-red-400">{{ __('Block') }}</button>
                </li>
            @empty
                <li class="py-2 text-sm text-gray-500 dark:text-gray-400">{{ __('No browser approved.') }}</li>
            @endforelse
        </ul>

        @if ($apps->isNotEmpty())
            <h3 class="mt-6 text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Mobile app') }}</h3>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Every sign-in of the app has its own line. The phone you are using is at the top; open the app shortly before if you are not sure.') }}</p>
            <ul class="mt-1 divide-y divide-gray-100 dark:divide-gray-700">
                @foreach ($apps as $app)
                    <li wire:key="app-{{ $app->id }}" class="flex items-center justify-between gap-3 py-2 text-sm">
                        <span class="min-w-0">
                            <span class="block truncate font-medium text-gray-900 dark:text-gray-100">{{ $app->name }}</span>
                            <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $app->trusted_at ? __('approved') : __('not approved') }} · {{ __('last used :time', ['time' => ($app->last_used_at ?? $app->created_at)->diffForHumans()]) }} · {{ __('Signed in :date', ['date' => $app->created_at->format('d.m.Y H:i')]) }}</span>
                        </span>
                        <button type="button" wire:click="toggleApp({{ $app->id }})" @class(['min-h-11 shrink-0 underline', 'text-red-600 dark:text-red-400' => $app->trusted_at, 'text-indigo-600 dark:text-indigo-400' => ! $app->trusted_at])>{{ $app->trusted_at ? __('Block') : __('Allow') }}</button>
                    </li>
                @endforeach
            </ul>
        @endif

        <div class="mt-6 rounded-xl bg-gray-50 p-4 dark:bg-gray-900/40">
            <h3 class="text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Only with a passkey') }}</h3>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $passkeyOnly ? __('On: your password opens nothing here any more, not even if someone knows it. If you lose your passkey, an emergency code together with the password helps.') : __('Then your password no longer opens the protected areas, only Face ID, Touch ID, Windows Hello or a YubiKey.') }}</p>
            @if ($passkeyCount === 1)
                <p class="mt-2 text-sm text-amber-700 dark:text-amber-300">{{ __('You have only one passkey. A second one, for example on a YubiKey, saves you if it is lost.') }}</p>
            @endif
            <x-input-error :messages="$errors->get('passkeyOnly')" class="mt-2" />
            @if ($passkeyOnly)
                <button type="button" wire:click="togglePasskeyOnly" wire:confirm="{{ __('Allow the password again? Whoever knows it can then open the areas on an approved device.') }}" class="mt-1 min-h-11 text-sm text-red-600 underline dark:text-red-400">{{ __('Allow the password again') }}</button>
            @else
                <x-secondary-button type="button" wire:click="togglePasskeyOnly" class="mt-3">{{ __('Switch on') }}</x-secondary-button>
            @endif
        </div>

        @if ($codes === [])
            <div class="mt-6 flex flex-wrap items-center gap-x-5 gap-y-1 text-sm">
                <span @class(['text-gray-600 dark:text-gray-400' => $codesLeft > 2, 'font-medium text-amber-700 dark:text-amber-300' => $codesLeft <= 2])>{{ __('Emergency codes left: :count', ['count' => $codesLeft]) }}</span>
                <button type="button" wire:click="renewCodes" wire:confirm="{{ __('Create new codes? The old ones stop working.') }}" class="min-h-11 text-indigo-600 underline dark:text-indigo-400">{{ __('New codes') }}</button>
                @unless ($required)<button type="button" wire:click="switchOff" wire:confirm="{{ __('Switch the protection off? All devices can then open everything again.') }}" class="min-h-11 text-red-600 underline dark:text-red-400">{{ __('Switch off') }}</button>@endunless
            </div>
            @if ($open)
                <form method="POST" action="{{ route('vault.lock') }}" class="mt-2">@csrf<x-secondary-button type="submit">{{ __('Lock now') }}</x-secondary-button></form>
            @endif
        @endif
    @endif
</section>
