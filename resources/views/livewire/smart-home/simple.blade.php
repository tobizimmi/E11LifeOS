<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\SmartHomeEntity;
use App\Support\SmartHome\EntityControl;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/**
 * Smart home for guests and children: a few very large buttons and nothing that can go wrong – the
 * favourites that switch or start something, without locks, doors and settings.
 */
new #[Layout('layouts.wall')] class extends Component
{
    use InteractsWithHousehold;

    private const MOST = 8;

    public bool $failed = false;

    public function press(int $id): void
    {
        $entity = $this->devices()->firstWhere('id', $id) ?? abort(404);
        $this->failed = EntityControl::attempt(fn () => EntityControl::press(Auth::user(), $entity)) !== null;
    }

    public function lightsOff(): void
    {
        foreach ($this->devices()->filter(fn (SmartHomeEntity $entity) => $entity->domain() === 'light' && $entity->isOn()) as $light) {
            $this->press($light->id);
        }
    }

    /**
     * The ★ devices; without any, the first ones that can be switched.
     *
     * @return Collection<int, SmartHomeEntity>
     */
    private function devices(): Collection
    {
        $all = SmartHomeEntity::where('household_id', $this->householdId)->with('connection')->orderBy('position')->orderBy('name')->get()->toBase()
            ->filter(fn (SmartHomeEntity $entity) => $entity->domain() !== 'automation' && ($entity->isSwitchable() || $entity->isRunnable()));
        $favorites = $all->where('favorite', true);

        return ($favorites->isNotEmpty() ? $favorites : $all)->take(self::MOST)->values();
    }

    public function with(): array
    {
        $devices = $this->devices();

        return [
            'devices' => $devices,
            'mayControl' => EntityControl::mayControl(Auth::user(), (int) $this->householdId),
            'lightsOn' => $devices->filter(fn (SmartHomeEntity $entity) => $entity->domain() === 'light' && $entity->isOn())->count(),
        ];
    }
}; ?>

<div class="mx-auto flex min-h-full max-w-5xl flex-col p-4 pb-[max(1rem,env(safe-area-inset-bottom))] sm:p-8" wire:poll.20s>
    <header class="flex items-center justify-between gap-4">
        <h1 class="text-2xl font-semibold tracking-tight sm:text-3xl">{{ __('What should happen?') }}</h1>
        <a href="{{ route('smart-home.index') }}" wire:navigate class="flex min-h-11 items-center px-2 text-gray-600 hover:underline dark:text-gray-400">{{ __('Close') }}</a>
    </header>

    @if ($devices->isEmpty())
        <p class="mt-8 text-lg text-gray-700 dark:text-gray-300">{{ __('Nothing to switch yet. Mark devices with ★ under “Connections & devices”.') }}</p>
    @elseif (! $mayControl)
        <p class="mt-8 text-lg text-gray-700 dark:text-gray-300">{{ __('You may not switch devices in this household.') }}</p>
    @else
        @if ($failed)<p class="mt-4 rounded-2xl bg-red-50 px-4 py-3 text-lg text-red-800 dark:bg-red-900/30 dark:text-red-200" role="alert">{{ __('That did not work. Please try again.') }}</p>@endif
        <div class="mt-6 grid flex-1 auto-rows-fr grid-cols-2 gap-4 lg:grid-cols-4">
            @foreach ($devices as $device)
                @php($on = $device->isOn() && ! $device->isRunnable())
                @php($gone = in_array($device->state, ['unavailable'], true))
                <button type="button" wire:click="press({{ $device->id }})" wire:key="simple-{{ $device->id }}" wire:loading.class="opacity-60" wire:target="press({{ $device->id }})" @disabled($gone)
                    @unless ($device->isRunnable()) aria-pressed="{{ $on ? 'true' : 'false' }}" @endunless
                    @class(['flex min-h-40 flex-col items-center justify-center gap-2 rounded-3xl p-4 text-center transition active:scale-[0.97]', 'bg-amber-300 text-amber-950' => $on, 'bg-white text-gray-900 dark:bg-gray-800 dark:text-gray-100' => ! $on, 'opacity-50' => $gone])>
                    <span class="text-6xl" aria-hidden="true">{{ $device->icon() }}</span>
                    <span class="text-xl font-semibold leading-tight break-words">{{ $device->name }}</span>
                    <span class="text-base opacity-80">{{ $device->isRunnable() ? __('Start') : $device->displayState() }}</span>
                </button>
            @endforeach
        </div>
        @if ($lightsOn > 1)
            <button type="button" wire:click="lightsOff" class="mt-4 min-h-16 rounded-3xl bg-gray-800 text-xl font-semibold text-white active:scale-[0.99] dark:bg-gray-700">🌙 {{ __('All lights off') }}</button>
        @endif
    @endif
</div>
