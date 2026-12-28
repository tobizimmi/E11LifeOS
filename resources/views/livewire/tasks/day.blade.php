<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Support\Life\TripRoutes;
use App\Support\Today\Replan;
use App\Support\Today\TravelTimes;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * "My day": the plan of today, tomorrow or another day (tasks/day-plan does the work).
 */
new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold;

    #[Url(except: '')]
    public string $date = '';

    /** Straight into the suggestion (link "Plan the day"). */
    #[Url(except: false)]
    public bool $plan = false;

    /** @var array{on: bool, mode: string, address: string} */
    public array $travel = ['on' => false, 'mode' => 'car', 'address' => ''];

    public function mount(): void
    {
        $this->resolveHousehold();
        $settings = TravelTimes::settings($this->currentUser());
        $this->travel = ['on' => $settings['on'], 'mode' => $settings['mode'], 'address' => $settings['home']['address'] ?? ''];
        $this->show($this->date);
    }

    public function choose(string $date): void
    {
        $this->plan = false;
        $this->show($date);
    }

    /**
     * Ways to appointments: the address is looked up at once, the ways after the answer.
     *
     */
    public function saveTravel(): void
    {
        $data = $this->validate(['travel.on' => ['boolean'], 'travel.mode' => ['required', Rule::in(array_keys(TripRoutes::modes()))], 'travel.address' => ['nullable', 'required_if_accepted:travel.on', 'string', 'max:150']], attributes: ['travel.address' => __('Address')])['travel'];
        $user = $this->currentUser();

        if (! TravelTimes::save($user, (bool) $data['on'], $data['mode'], (string) $data['address'])) {
            $this->addError('travel.address', __('This address was not found. Try it with street, number and town.'));

            return;
        }

        $this->travel['address'] = TravelTimes::settings($user)['home']['address'] ?? '';
        $householdId = (int) $this->householdId;
        defer(fn () => TravelTimes::warm($user, $householdId));
        $this->dispatch('toast', message: $data['on'] ? __('Saved. The ways appear within a few minutes.') : __('Switched off. The address is deleted.'));
    }

    private function show(string $date): void
    {
        $this->date = Replan::isDay($date) && $date !== today()->toDateString() && $date <= today()->addDays(30)->toDateString() ? $date : '';
    }
}; ?>

@php($shown = $date !== '' ? $date : today()->toDateString())
<div>
    <x-slot name="header">
        <x-page-header :title="__('My day')">
            @if (\App\Support\Today\FamilyDay::isPossible((int) $householdId))
                <x-header-link :href="route('tasks.family', $date !== '' ? ['date' => $date] : [])" icon="user-group" :label="__('Family day')" />
            @endif
            <x-header-link :href="route('tasks.index')" icon="list-bullet" :label="__('All tasks')" />
        </x-page-header>
    </x-slot>

    <div class="py-4 sm:py-6">
        <div class="mx-auto max-w-2xl space-y-4 px-4 sm:px-6">
            <div class="flex gap-2 overflow-x-auto" role="group" aria-label="{{ __('Day') }}">
                @foreach (range(0, 6) as $offset)
                    @php($day = today()->addDays($offset))
                    <button type="button" wire:click="choose('{{ $day->toDateString() }}')" aria-pressed="{{ $shown === $day->toDateString() ? 'true' : 'false' }}" @class(['min-h-11 shrink-0 rounded-full px-4 text-sm font-medium', 'bg-indigo-600 text-white' => $shown === $day->toDateString(), 'bg-white text-gray-700 shadow-xs dark:bg-gray-800 dark:text-gray-200' => $shown !== $day->toDateString()])>{{ $offset === 0 ? __('Today') : ($offset === 1 ? __('Tomorrow') : $day->translatedFormat('D j.')) }}</button>
                @endforeach
            </div>
            <livewire:tasks.day-plan :date="$shown" :planning="$plan" :key="'day-'.$shown" />

            @if ($shown === today()->toDateString())
                <x-success-line class="rounded-2xl bg-white px-4 py-2 shadow-xs dark:bg-gray-800" />
            @endif

            <details class="rounded-2xl bg-white shadow-xs dark:bg-gray-800" wire:ignore.self>
                <summary class="flex min-h-12 cursor-pointer items-center gap-2 px-4 text-sm font-medium text-gray-900 dark:text-gray-100"><span class="min-w-0 flex-1">{!! \App\Support\Symbols::html('🚗') !!} {{ __('Travel times to appointments') }}</span><span class="font-normal text-gray-500 dark:text-gray-400">{{ $travel['on'] ? __('On') : __('Off') }}</span><x-icon name="chevron-down" class="size-4 text-gray-400" /></summary>
                <form wire:submit="saveTravel" class="space-y-3 px-4 pb-4" x-data="{ on: $wire.entangle('travel.on') }">
                    <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('For calendar appointments with an address, your day shows when to leave.') }}</p>
                    <label class="flex min-h-11 items-start gap-3 text-sm text-gray-800 dark:text-gray-200"><input type="checkbox" x-model="on" class="mt-0.5 size-5 rounded border-gray-300 text-indigo-600 dark:border-gray-600 dark:bg-gray-900"> <span>{{ __('Look up travel times') }}<span class="block text-xs text-gray-500 dark:text-gray-400">{{ __('Your address and those of the appointments go to the map services of OpenStreetMap. Titles and names stay here.') }}</span></span></label>
                    <div x-show="on" x-cloak class="grid gap-3 sm:grid-cols-[1fr_auto]">
                        <div><x-input-label for="travel-address" :value="__('Where do you start from?')" /><x-text-input id="travel-address" wire:model="travel.address" maxlength="150" autocomplete="street-address" class="mt-1 block w-full" placeholder="{{ __('Street, number, town') }}" /><x-input-error :messages="$errors->get('travel.address')" class="mt-1" /></div>
                        <div><x-input-label for="travel-mode" :value="__('How?')" /><select id="travel-mode" wire:model="travel.mode" class="mt-1 block w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">@foreach (\App\Support\Life\TripRoutes::modes() as $mode => $look)<option value="{{ $mode }}">{{ $look['label'] }}</option>@endforeach</select></div>
                    </div>
                    <x-secondary-button type="submit">{{ __('Save') }}</x-secondary-button>
                </form>
            </details>
        </div>
    </div>
</div>
