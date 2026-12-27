@php
    $user = auth()->user();
    $name = (string) request()->route()?->getName();
    // Approved, but it has not shown its key in this session yet: done quietly, then the page is loaded anew.
    $provable = \App\Support\Security\Vault::isSetUp($user) && ! \App\Support\Security\Vault::trusted($user) && \App\Support\Security\Vault::isBound(\App\Support\Security\Vault::device($user));
    $armed = \App\Support\Security\Vault::on($user) && \App\Support\Security\Vault::needsConfirmation($name);
@endphp
<div x-data="vaultSheet(@js(['until' => now()->getTimestamp() + \App\Support\Security\Vault::secondsLeft(), 'armed' => $armed, 'provable' => $provable]))"
    data-vault-sheet
    x-on:vault-needed.window="cover()" x-on:vault-opened.window="opened($event.detail)"
    x-show="shown" x-cloak x-trap.noscroll="shown"
    role="dialog" aria-modal="true" aria-label="{{ __('Protected area') }}"
    class="fixed inset-0 z-[90] overflow-y-auto bg-gray-50 dark:bg-gray-950">
    <div class="flex min-h-full items-center justify-center p-4">
        <div class="w-full max-w-md rounded-2xl bg-white p-6 shadow-xs ring-1 ring-gray-900/5 dark:bg-gray-800 dark:ring-white/10">
            <x-vault-lock />
            <p class="mt-4 text-center text-sm">
                @if ($armed)
                    <a href="{{ route('dashboard') }}" class="inline-flex min-h-11 items-center text-gray-600 underline dark:text-gray-400">{{ __('Back to the overview') }}</a>
                @else
                    <button type="button" x-on:click="shown = false" class="min-h-11 text-gray-600 underline dark:text-gray-400">{{ __('Cancel') }}</button>
                @endif
            </p>
        </div>
    </div>
</div>
