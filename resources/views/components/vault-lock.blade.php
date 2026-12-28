@props(['next' => null, 'deviceOnly' => false])

{{--
    Opens the protected areas (Alpine component vaultLock in app.js): Face ID or password, then, on a new
    device, waiting for its approval. With "next" it goes there afterwards, otherwise it dispatches "vault-opened".
--}}
@php
    $user = auth()->user();
    $hasPasskey = $user->passkeys()->exists();
    $passkeyOnly = \App\Support\Security\Vault::passkeyOnly($user);
    $trusted = ! \App\Support\Security\Vault::isSetUp($user) || \App\Support\Security\Vault::trusted($user);
    $device = $trusted ? null : \App\Support\Security\Vault::device($user);
@endphp
<div x-data="vaultLock(@js([
        'next' => $next,
        'confirmed' => \App\Support\Security\Vault::confirmed() && ! \App\Support\Security\Vault::renewsWithPasskey($user),
        'trusted' => $trusted,
        'hasPasskey' => $hasPasskey,
        'code' => $device?->code,
        'provable' => \App\Support\Security\Vault::isBound($device),
        'renewable' => ! $trusted && \App\Support\Security\Vault::canRenew($user),
        'deviceOnly' => $deviceOnly,
        'slot' => \App\Support\Security\Vault::keySlot($user),
        'urls' => ['state' => route('vault.state'), 'options' => route('vault.options'), 'confirm' => route('vault.confirm'), 'device' => route('vault.device'), 'code' => route('vault.code'), 'challenge' => route('vault.challenge'), 'prove' => route('vault.prove'), 'renew' => route('vault.renew')],
        'texts' => ['cancelled' => __('Cancelled.'), 'failed' => __('That did not work. Please try again.'), 'noKey' => __('This browser could not create its key. Please try again or use another browser.'),
            'face' => __('Open with Face ID'), 'touch' => __('Open with Touch ID'), 'hello' => __('Open with Windows Hello'), 'passkey' => __('Open with a passkey')],
    ]))" data-vault-lock {{ $attributes->merge(['class' => 'text-start']) }}>

    <div class="flex flex-col items-center text-center">
        <span class="flex size-14 items-center justify-center rounded-full bg-indigo-50 text-indigo-600 dark:bg-indigo-900/40 dark:text-indigo-300"><x-icon name="shield-check" class="size-7" /></span>
        <h1 class="mt-3 text-lg font-semibold text-gray-900 dark:text-gray-100">{{ __('Protected area') }}</h1>
    </div>

    {{-- 1. It is you --}}
    <div x-show="! confirmed" class="mt-3 space-y-4">
        <p class="text-center text-sm text-gray-600 dark:text-gray-400">{{ __('Please confirm that it is you. Then it stays open for 15 minutes.') }}</p>
            <button type="button" x-show="supported && hasPasskey" @unless ($hasPasskey) x-cloak @endunless x-on:click="passkey()" x-bind:disabled="busy" class="flex min-h-12 w-full items-center justify-center gap-2 rounded-xl bg-indigo-600 px-4 font-semibold text-white hover:bg-indigo-700 disabled:opacity-60" x-text="texts[method]">{{ __('Open with a passkey') }}</button>
        @if ($passkeyOnly)
            <p x-show="! supported" x-cloak class="text-center text-sm text-gray-600 dark:text-gray-400">{{ __('This browser does not support passkeys.') }}</p>
            {{-- Password fields are only there while the lock shows: browsers otherwise offer passkeys and passwords in every text field of the page. --}}
            <template x-if="visible">
            <details class="text-sm">
                <summary class="flex min-h-11 cursor-pointer items-center justify-center text-gray-600 underline dark:text-gray-400">{{ __('Passkey lost?') }}</summary>
                <form x-on:submit.prevent="rescue()" class="space-y-3 pt-2">
                    <p class="text-gray-600 dark:text-gray-400">{{ __('An emergency code together with your password opens the areas once. Then add a new passkey in your profile.') }}</p>
                    <input type="text" name="username" value="{{ $user->email }}" autocomplete="username" class="hidden" tabindex="-1" aria-hidden="true">
                    <div>
                        <x-input-label for="vault-rescue-password" :value="__('Password')" />
                        <x-text-input id="vault-rescue-password" x-ref="rescuePassword" type="password" class="mt-1 block w-full" autocomplete="current-password" required />
                    </div>
                    <div>
                        <x-input-label for="vault-rescue-code" :value="__('Emergency code')" />
                        <x-text-input id="vault-rescue-code" x-ref="rescueCode" class="mt-1 block w-full font-mono uppercase" autocomplete="off" autocapitalize="characters" placeholder="ABCDE-FGHJK-LMNPQ" maxlength="40" required />
                    </div>
                    <x-primary-button x-bind:disabled="busy" class="w-full justify-center">{{ __('Open with the code') }}</x-primary-button>
                </form>
            </details>
            </template>
        @else
            <button type="button" x-show="supported && hasPasskey && ! typing" @unless ($hasPasskey) x-cloak @endunless x-on:click="typing = true; $nextTick(() => $refs.password.focus())" class="block min-h-11 w-full text-center text-sm text-gray-600 underline dark:text-gray-400">{{ __('Use the password instead') }}</button>
        <template x-if="visible && (typing || ! supported || ! hasPasskey)">
        <form x-on:submit.prevent="password()" class="space-y-3">
            <input type="text" name="username" value="{{ $user->email }}" autocomplete="username" class="hidden" tabindex="-1" aria-hidden="true">
            <div>
                <x-input-label for="vault-password" :value="__('Password')" />
                <x-text-input id="vault-password" x-ref="password" type="password" class="mt-1 block w-full" autocomplete="current-password" required />
            </div>
            <x-primary-button x-bind:disabled="busy" class="w-full justify-center">{{ __('Confirm') }}</x-primary-button>
        </form>
        </template>
            <p x-show="! hasPasskey" @if ($hasPasskey) x-cloak @endif class="text-center text-xs text-gray-500 dark:text-gray-400">{{ __('With a passkey this works with Face ID: add one in your profile under “Login & security”.') }}</p>
        @endif
    </div>

    {{-- 2. This device --}}
    <div x-show="confirmed && ! trusted" x-cloak class="mt-3 space-y-4">
        <div x-show="! code" class="space-y-3">
            <p x-show="! renewable" class="text-center text-sm text-gray-600 dark:text-gray-400">{{ __('This device is not approved yet. Allow it once on a device you already use.') }}</p>
            <div x-show="renewable" x-cloak class="space-y-3 rounded-xl bg-indigo-50 p-4 text-sm dark:bg-indigo-900/30">
                <p class="text-gray-800 dark:text-gray-200">{{ __('Approvals are now tied to the device with a key of its own. Please approve this device once more; you then allow your other devices from here.') }}</p>
                <x-primary-button type="button" x-show="! mailed" x-on:click="sendCode()" x-bind:disabled="busy" class="w-full justify-center">{{ __('Send me a code by e-mail') }}</x-primary-button>
                <form x-show="mailed" x-cloak x-on:submit.prevent="renew()" class="space-y-3">
                    <x-input-label for="vault-renew-code" :value="__('Code from the e-mail')" />
                    <x-text-input id="vault-renew-code" x-ref="renewCode" inputmode="numeric" autocomplete="one-time-code" maxlength="10" class="block w-full text-lg tracking-widest" required />
                    <x-primary-button x-bind:disabled="busy" class="w-full justify-center">{{ __('Approve this device') }}</x-primary-button>
                </form>
            </div>
            <div x-show="! renewable">
                <x-input-label for="vault-name" :value="__('Name of this device')" />
                <x-text-input id="vault-name" x-model="name" class="mt-1 block w-full" maxlength="100" :placeholder="\App\Support\Security\SecurityLog::device((string) request()->userAgent())" />
            </div>
            <x-primary-button type="button" x-show="! renewable" x-on:click="ask()" x-bind:disabled="busy" class="w-full justify-center">{{ __('Ask for approval') }}</x-primary-button>
        </div>
        <div x-show="code" class="space-y-2 text-center" role="status">
            <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('Open on your approved device: Profile, “Login & security”, or in the iPhone app: Settings, “Account & security”, “Approve browsers”. Allow the device with this number:') }}</p>
            <p class="text-3xl font-semibold tracking-widest tabular-nums text-gray-900 dark:text-gray-100" x-text="code"></p>
            <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('This page opens by itself as soon as you allow it.') }}</p>
        </div>
        <details class="text-sm">
            <summary class="flex min-h-11 cursor-pointer items-center justify-center text-gray-600 underline dark:text-gray-400">{{ __('No other device at hand?') }}</summary>
            <form x-on:submit.prevent="emergency()" class="space-y-3 pt-2">
                <x-input-label for="vault-code" :value="__('Emergency code')" />
                <x-text-input id="vault-code" x-ref="emergency" class="block w-full font-mono uppercase" autocomplete="off" autocapitalize="characters" placeholder="ABCDE-FGHJK-LMNPQ" maxlength="40" required />
                <x-primary-button x-bind:disabled="busy" class="w-full justify-center">{{ __('Approve with the code') }}</x-primary-button>
            </form>
        </details>
    </div>

    <p x-show="error" x-cloak x-text="error" role="alert" class="mt-3 text-center text-sm text-red-600 dark:text-red-400"></p>
</div>
