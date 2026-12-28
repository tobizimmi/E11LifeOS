<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\SmartHomeEntity;
use App\Support\SmartHome\DeviceButtons;
use App\Support\SmartHome\EntityControl;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/**
 * A light, switch or scene as a button inside a page.
 */
new class extends Component
{
    use InteractsWithHousehold;

    #[Locked]
    public int $deviceId;

    private function device(): ?SmartHomeEntity
    {
        return DeviceButtons::isOpen(Auth::user()) ? DeviceButtons::find(Auth::user(), (int) $this->householdId, $this->deviceId) : null;
    }

    public function press(): void
    {
        $device = $this->device() ?? abort(404);
        $error = EntityControl::attempt(fn () => EntityControl::press(Auth::user(), $device));
        $this->dispatch('toast', message: $error ?? ($device->isRunnable() ? __(':name started.', ['name' => $device->name]) : __(':name switched.', ['name' => $device->name])));
    }

    public function with(): array
    {
        return ['device' => $this->device(), 'closed' => ! DeviceButtons::isOpen(Auth::user())];
    }
}; ?>

<section class="page-live">
    @if ($device)
        <button type="button" wire:click="press" wire:loading.attr="disabled" @unless ($device->isRunnable()) aria-pressed="{{ $device->isOn() ? 'true' : 'false' }}" @endunless class="flex min-h-14 w-full items-center gap-3 px-4 py-3 text-start disabled:opacity-60">
            <span class="text-xl" aria-hidden="true">{{ $device->icon() }}</span>
            <span class="min-w-0 flex-1"><span class="block truncate font-medium text-gray-900 dark:text-gray-100">{{ $device->name }}</span>@if ($device->area)<span class="block truncate text-xs text-gray-500 dark:text-gray-400">{{ $device->area }}</span>@endif</span>
            <span @class(['rounded-full px-3 py-1 text-sm font-medium', 'bg-indigo-600 text-white' => ! $device->isRunnable() && $device->isOn(), 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-200' => $device->isRunnable() || ! $device->isOn()])>{{ $device->isRunnable() ? __('Start it') : $device->displayState() }}</span>
        </button>
    @else
        <p class="px-4 py-3 text-sm text-gray-500 dark:text-gray-400">{{ $closed ? __('This device is not approved for the smart home yet.') : __('This device is no longer available.') }}</p>
    @endif
</section>
