<?php

use App\Livewire\Concerns\KeepsFormsComplete;
use App\Models\Household;
use App\Models\KioskImage;
use App\Support\Kiosk\FamilyScreen;
use App\Support\Kiosk\KioskLock;
use App\Support\Kiosk\Presence;
use Illuminate\Support\Facades\Auth;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

/**
 * What the family screen shows, how its views take turns, and the photos behind it; the same for the whole
 * household. Opened with the cog of the family screen.
 */
new class extends Component
{
    use KeepsFormsComplete, WithFileUploads;

    /**
     * @var array{panels: list<string>, note: string, photos: bool, seconds: int, dim: int, nav: bool, party: bool, pause: int, effect: string, from: int|string|null, until: int|string|null, sky: bool, night: string, guard: bool, relock: int|string, hold: int|string, wake_at_night: bool, awake: int|string}
     */
    public array $settings = ['panels' => [], 'note' => '', 'photos' => true, 'seconds' => 60, 'dim' => 50, 'nav' => false, 'party' => true, 'pause' => 60, 'effect' => 'fade', 'from' => null, 'until' => null, 'sky' => true, 'night' => 'off', 'guard' => true, 'relock' => 300, 'hold' => 5, 'wake_at_night' => false, 'awake' => 20];

    /** @var list<list<array{id: int|string, on: string}>> devices that keep the screen on: all of a group, one group is enough */
    public array $groups = [];

    /** A new code for the lock; what is set is never shown. */
    public string $code = '';

    /** @var array<int, array{from: string, until: string}> dark hours by day, 1 is Monday */
    public array $nights = [];

    public bool $turns = true;

    /** @var list<string> every view, those that take turns first and in their order */
    public array $order = [];

    /** @var list<string> */
    public array $chosen = [];

    /** @var array<string, int|string> seconds by view */
    public array $stays = [];

    /** @var array<int, \Livewire\Features\SupportFileUploads\TemporaryUploadedFile> */
    public array $photos = [];

    private function household(): Household
    {
        return Auth::user()->currentHousehold() ?? abort(404);
    }

    /**
     * @return array<string, string>
     */
    private function views(): array
    {
        return FamilyScreen::views(FamilyScreen::boards(Auth::user(), $this->household()->id));
    }

    public function mount(): void
    {
        $settings = FamilyScreen::settings($this->household());
        $views = array_keys($this->views());
        $this->settings = array_intersect_key($settings, $this->settings);
        $this->nights = $settings['nights'];
        $this->groups = array_map(fn (array $group): array => array_map(fn (array $rule): array => ['id' => $rule['id'], 'on' => $rule['on'] ? 'on' : 'off'], $group), $settings['wake_groups']);
        $this->turns = $settings['rotate'] > 0;
        $this->chosen = $settings['rotation'];
        // Dashboards that are locked right now keep their place.
        $this->order = array_values(array_unique([...$settings['rotation'], ...$views]));

        foreach ($this->order as $view) {
            $this->stays[$view] = $settings['stays'][$view] ?? ($settings['rotate'] ?: 60);
        }
    }

    public function move(string $view, int $by): void
    {
        $shown = array_keys($this->views());
        $order = array_values(array_filter($this->order, fn (string $key): bool => in_array($key, $shown, true)));
        $from = array_search($view, $order, true);
        $to = $from === false ? -1 : $from + ($by < 0 ? -1 : 1);

        if ($from === false || ! isset($order[$to])) {
            return;
        }

        [$order[$from], $order[$to]] = [$order[$to], $order[$from]];
        $this->order = [...$order, ...array_values(array_diff($this->order, $order))];
    }

    /**
     * The rows of the plan: which day each stands for, and the days it sets.
     *
     * @return array<int, array{label: string, days: list<int>}>
     */
    private function nightRows(): array
    {
        return match ($this->settings['night']) {
            'same' => [1 => ['label' => __('Every day'), 'days' => range(1, 7)]],
            'weekend' => [1 => ['label' => __('Monday to Friday'), 'days' => range(1, 5)], 6 => ['label' => __('Saturday and Sunday'), 'days' => [6, 7]]],
            'daily' => collect(range(1, 7))->mapWithKeys(fn (int $day): array => [$day => ['label' => now()->startOfWeek()->addDays($day - 1)->translatedFormat('l'), 'days' => [$day]]])->all(),
            default => [],
        };
    }

    public function addGroup(): void
    {
        if (count($this->groups) < Presence::MAX_GROUPS) {
            $this->groups[] = [['id' => '', 'on' => 'on']];
        }
    }

    public function addRule(int $group): void
    {
        if (isset($this->groups[$group]) && count($this->groups[$group]) < Presence::MAX_RULES) {
            $this->groups[$group][] = ['id' => '', 'on' => 'on'];
        }
    }

    public function removeRule(int $group, int $rule): void
    {
        unset($this->groups[$group][$rule]);
        $this->groups = array_values(array_filter(array_map(array_values(...), $this->groups)));
    }

    /**
     * @return list<list<array{id: int, on: bool}>>
     */
    private function filledGroups(): array
    {
        $filled = array_map(fn (array $group): array => array_values(array_filter($group, fn (array $rule): bool => (int) $rule['id'] > 0)), $this->groups);

        return array_map(fn (array $group): array => array_map(fn (array $rule): array => ['id' => (int) $rule['id'], 'on' => $rule['on'] !== 'off'], $group), array_values(array_filter($filled)));
    }

    public function removeCode(): void
    {
        KioskLock::setCode($this->household(), null);
    }

    public function save(): void
    {
        $this->validate(['code' => ['nullable', 'regex:'.KioskLock::CODE]], ['code.regex' => __('The code needs four to eight digits.')]);
        $hour = fn (mixed $value): ?int => $value === null || $value === '' ? null : (int) $value;
        $this->settings = ['seconds' => (int) $this->settings['seconds'], 'dim' => (int) $this->settings['dim'], 'pause' => (int) $this->settings['pause'], 'relock' => (int) $this->settings['relock'], 'hold' => (int) $this->settings['hold'], 'awake' => (int) $this->settings['awake'], 'from' => $hour($this->settings['from']), 'until' => $hour($this->settings['until'])] + $this->settings;
        foreach ($this->nightRows() as $first => $row) {
            foreach ($row['days'] as $day) {
                $this->nights[$day] = ['from' => (string) ($this->nights[$first]['from'] ?? ''), 'until' => (string) ($this->nights[$first]['until'] ?? '')];
            }
        }

        $data = $this->settings + [
            'wake_groups' => $this->filledGroups(),
            'nights' => $this->nights,
            'rotate' => $this->turns ? 60 : 0,
            'rotation' => array_values(array_intersect($this->order, $this->chosen)),
            'stays' => array_map(intval(...), $this->stays),
        ];

        $valid = validator(['settings' => $data], FamilyScreen::rules('settings.'), attributes: ['settings.note' => __('Note for everybody')])->validate()['settings'];
        FamilyScreen::save($this->household(), $valid);

        if ($this->code !== '') {
            KioskLock::setCode($this->household(), $this->code);
            $this->reset('code');
        }

        $this->dispatch('kiosk-set-up');
    }

    /**
     * Photos are kept as soon as they are chosen.
     */
    public function updatedPhotos(): void
    {
        $this->validate(['photos' => ['array', 'max:30'], 'photos.*' => ['image', 'max:15360']], attributes: ['photos.*' => __('Photo')]);

        foreach ($this->photos as $photo) {
            KioskImage::store($photo, $this->household()->id, (int) Auth::id());
        }

        $this->reset('photos');
    }

    public function deletePhoto(int $id): void
    {
        (KioskImage::where('household_id', $this->household()->id)->find($id) ?? abort(404))->delete();
    }

    public function with(): array
    {
        $views = $this->views();

        return [
            'views' => $views,
            'rows' => array_values(array_filter($this->order, fn (string $key): bool => isset($views[$key]))),
            'hasCode' => KioskLock::hasCode($this->household()),
            'devices' => Presence::devices(Auth::user(), $this->household()->id),
            'nightRows' => $this->nightRows(),
            'images' => FamilyScreen::images($this->household()->id),
            'panels' => FamilyScreen::panels(),
        ];
    }
}; ?>

@php
    $select = 'w-full rounded-xl border-gray-300 bg-white text-base dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100';
    $row = 'flex min-h-12 cursor-pointer items-center gap-3 rounded-xl bg-gray-100 px-4 py-2 dark:bg-gray-800';
    $check = 'h-5 w-5 shrink-0 rounded-sm border-gray-400 text-indigo-600 dark:bg-gray-900';
    $hint = 'text-sm text-gray-600 dark:text-gray-400';
    $time = fn (int $seconds) => $seconds < 60 ? trans_choice(':count second|:count seconds', $seconds) : trans_choice(':count minute|:count minutes', intdiv($seconds, 60));
@endphp

<form wire:submit="save" class="space-y-8">
    <section class="space-y-3">
        <h3 class="text-lg font-semibold">{{ __('What it shows') }}</h3>
        <div class="grid gap-2 sm:grid-cols-2">
            @foreach ($panels as $key => $panel)
                <label class="{{ $row }}"><input type="checkbox" wire:model="settings.panels" value="{{ $key }}" class="{{ $check }}"> {{ $panel['icon'] }} {{ $panel['label'] }}</label>
            @endforeach
        </div>
        <p class="{{ $hint }}">{{ __('The weather is for the place in your profile. Birthdays, meals and trips appear only when they are shared with the household.') }}</p>
        <label class="block">{{ __('Note for everybody') }}
            <textarea wire:model="settings.note" rows="2" maxlength="300" placeholder="{{ __('e.g. Grandma comes on Sunday. Put the bins out!') }}" class="mt-1 {{ $select }}"></textarea>
            <x-input-error :messages="$errors->get('settings.note')" />
        </label>
    </section>

    <section class="space-y-3">
        <h3 class="text-lg font-semibold">{{ __('Change between the views') }}</h3>
        <label class="{{ $row }}"><input type="checkbox" wire:model.live="turns" class="{{ $check }}"> {{ __('Change the views by itself') }}</label>
        @if ($turns)
            <ul class="divide-y divide-gray-200 overflow-hidden rounded-2xl bg-gray-100 dark:divide-gray-700 dark:bg-gray-800">
                @foreach ($rows as $key)
                    <li wire:key="turn-{{ $key }}" class="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-2">
                        <label class="flex min-h-11 min-w-0 flex-1 cursor-pointer items-center gap-3"><input type="checkbox" wire:model="chosen" value="{{ $key }}" class="{{ $check }}"> <span class="truncate">{{ $views[$key] }}</span></label>
                        <select wire:model="stays.{{ $key }}" aria-label="{{ __('How long :view stays', ['view' => $views[$key]]) }}" class="w-40 rounded-xl border-gray-300 bg-white text-base dark:border-gray-600 dark:bg-gray-900">
                            @foreach (array_slice(\App\Support\Kiosk\FamilyScreen::ROTATES, 1) as $seconds)
                                <option value="{{ $seconds }}">{{ $time($seconds) }}</option>
                            @endforeach
                        </select>
                        <span class="flex">
                            <button type="button" wire:click="move('{{ $key }}', -1)" @disabled($loop->first) class="flex h-11 w-10 items-center justify-center text-xl disabled:opacity-25" aria-label="{{ __('Move :view up', ['view' => $views[$key]]) }}">↑</button>
                            <button type="button" wire:click="move('{{ $key }}', 1)" @disabled($loop->last) class="flex h-11 w-10 items-center justify-center text-xl disabled:opacity-25" aria-label="{{ __('Move :view down', ['view' => $views[$key]]) }}">↓</button>
                        </span>
                    </li>
                @endforeach
            </ul>
            <div class="grid gap-3 sm:grid-cols-2">
                <label>{{ __('Transition') }}
                    <select wire:model="settings.effect" class="mt-1 {{ $select }}">
                        @foreach (['fade' => __('Fade softly'), 'slide' => __('Slide sideways'), 'none' => __('Change at once')] as $key => $label)
                            <option value="{{ $key }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label>{{ __('Wait after a touch') }}
                    <select wire:model="settings.pause" class="mt-1 {{ $select }}">
                        @foreach (\App\Support\Kiosk\FamilyScreen::PAUSES as $seconds)
                            <option value="{{ $seconds }}">{{ $time($seconds) }}</option>
                        @endforeach
                    </select>
                </label>
                @foreach (['from' => __('Change from'), 'until' => __('Change until')] as $key => $label)
                    <label>{{ $label }}
                        <select wire:model="settings.{{ $key }}" class="mt-1 {{ $select }}">
                            <option value="">{{ __('all day') }}</option>
                            @for ($hour = 0; $hour < 24; $hour++)
                                <option value="{{ $hour }}">{{ __(':time o’clock', ['time' => $hour]) }}</option>
                            @endfor
                        </select>
                    </label>
                @endforeach
            </div>
            <p class="{{ $hint }}">{{ __('A long list runs through first, then the next view comes. Outside the hours the family view stays.') }}</p>
        @endif
        <label class="{{ $row }}"><input type="checkbox" wire:model="settings.nav" class="{{ $check }}"> {{ __('Always show the bar with the views') }}</label>
    </section>

    <section class="space-y-3">
        <h3 class="text-lg font-semibold">{{ __('Lock for guests') }}</h3>
        <p class="{{ $hint }}">{{ __('With the lock in the bar the screen shows everything but takes no input, and nobody gets to the rest of the app. It opens with the code, Face ID or the password of the signed-in account. The lock holds on this device also after a restart.') }}</p>
        <label class="block">{{ $hasCode ? __('New code') : __('Code with four to eight digits') }}
            <input type="text" wire:model="code" inputmode="numeric" maxlength="8" autocomplete="off" placeholder="{{ $hasCode ? __('A code is set') : '' }}" class="mt-1 {{ $select }}">
            <x-input-error :messages="$errors->get('code')" />
        </label>
        @if ($hasCode)
            <button type="button" wire:click="removeCode" wire:confirm="{{ __('Remove the code?') }}" class="min-h-11 text-sm text-red-700 underline dark:text-red-300">{{ __('Remove the code') }}</button>
        @endif
        <label class="{{ $row }}"><input type="checkbox" wire:model="settings.guard" class="{{ $check }}"> {{ __('Leaving and setting up always need the code, also while it is not locked') }}</label>
        <label class="block">{{ __('Lock again after unlocking') }}
            <select wire:model="settings.relock" class="mt-1 {{ $select }}">
                @foreach (\App\Support\Kiosk\KioskLock::RELOCKS as $seconds)
                    <option value="{{ $seconds }}">{{ $seconds === 0 ? __('Never') : __('after :time without a touch', ['time' => $time($seconds)]) }}</option>
                @endforeach
            </select>
        </label>
    </section>

    <section class="space-y-3">
        <h3 class="text-lg font-semibold">{{ __('Dark at night') }}</h3>
        <label class="block">{{ __('When the screen goes dark') }}
            <select wire:model.live="settings.night" class="mt-1 {{ $select }}">
                @foreach (['off' => __('Never'), 'same' => __('The same every day'), 'weekend' => __('Monday to Friday and weekend apart'), 'daily' => __('Each day on its own')] as $key => $label)
                    <option value="{{ $key }}">{{ $label }}</option>
                @endforeach
            </select>
        </label>
        @if ($nightRows !== [])
            <ul class="divide-y divide-gray-200 overflow-hidden rounded-2xl bg-gray-100 dark:divide-gray-700 dark:bg-gray-800">
                @foreach ($nightRows as $day => $night)
                    <li wire:key="night-{{ $settings['night'] }}-{{ $day }}" class="flex flex-wrap items-center gap-x-3 gap-y-2 px-4 py-2.5">
                        <span class="min-w-32 flex-1">{{ $night['label'] }}</span>
                        <input type="time" wire:model="nights.{{ $day }}.from" aria-label="{{ __(':day, dark from', ['day' => $night['label']]) }}" class="rounded-xl border-gray-300 bg-white dark:border-gray-600 dark:bg-gray-900">
                        <span>{{ __('until') }}</span>
                        <input type="time" wire:model="nights.{{ $day }}.until" aria-label="{{ __(':day, dark until', ['day' => $night['label']]) }}" class="rounded-xl border-gray-300 bg-white dark:border-gray-600 dark:bg-gray-900">
                    </li>
                @endforeach
            </ul>
            <p class="{{ $hint }}">{{ __('Each time begins on the evening of its day and may go on into the next morning. A tap brings the screen back, without a code. Set the auto-lock of the tablet to “Never”, so that it does not lock by itself.') }}</p>
        @endif
    </section>

    <section class="space-y-3">
        <h3 class="text-lg font-semibold">{{ __('Only on when somebody is there') }}</h3>
        <p class="{{ $hint }}">{{ __('Choose devices of your smart home, for example the unlocked front door or a light. Within a group all devices have to fit, and one group that fits is enough. Otherwise the screen goes dark, and a tap wakes it. Without a group it stays on.') }}</p>
        @if ($devices->isEmpty())
            <p class="rounded-xl bg-gray-100 px-4 py-3 text-sm dark:bg-gray-800">{{ __('No suitable devices yet. Add a door lock, a switch or a sensor under “Smart Home”; the area also has to be open on this device.') }}</p>
        @else
            @php($byId = $devices->flatten(1)->keyBy('id'))
            @foreach ($groups as $g => $group)
                @if ($g > 0)
                    <p class="text-center text-sm font-semibold">{{ __('OR') }}</p>
                @endif
                <div wire:key="group-{{ $g }}" role="group" aria-label="{{ __('Group :number', ['number' => $g + 1]) }}" class="space-y-2 rounded-2xl bg-gray-100 p-3 dark:bg-gray-800">
                    @foreach ($group as $r => $rule)
                        @php($states = Presence::states($byId->get((int) $rule['id'])))
                        @if ($r > 0)
                            <p class="ps-1 text-sm font-semibold text-gray-600 dark:text-gray-400">{{ __('AND') }}</p>
                        @endif
                        <div wire:key="rule-{{ $g }}-{{ $r }}" class="flex flex-wrap items-center gap-2">
                            <select wire:model.live="groups.{{ $g }}.{{ $r }}.id" aria-label="{{ __('Device') }}" class="min-w-0 flex-1 basis-56 rounded-xl border-gray-300 bg-white text-base dark:border-gray-600 dark:bg-gray-900">
                                <option value="">{{ __('Choose a device') }}</option>
                                @if ((int) $rule['id'] > 0 && ! $byId->has((int) $rule['id']))
                                    <option value="{{ $rule['id'] }}">{{ __('This device no longer exists') }}</option>
                                @endif
                                @foreach ($devices as $kind => $entities)
                                    <optgroup label="{{ $kind }}">
                                        @foreach ($entities as $entity)
                                            <option value="{{ $entity->id }}">{{ $entity->name }} ({{ __('now: :state', ['state' => $entity->displayState()]) }})</option>
                                        @endforeach
                                    </optgroup>
                                @endforeach
                            </select>
                            <select wire:model="groups.{{ $g }}.{{ $r }}.on" aria-label="{{ __('State that counts') }}" class="w-36 rounded-xl border-gray-300 bg-white text-base dark:border-gray-600 dark:bg-gray-900">
                                <option value="on">{{ $states['on'] }}</option>
                                <option value="off">{{ $states['off'] }}</option>
                            </select>
                            <button type="button" wire:click="removeRule({{ $g }}, {{ $r }})" class="flex h-11 w-11 items-center justify-center text-gray-600 dark:text-gray-400" aria-label="{{ __('Remove the device') }}"><x-icon name="x-mark" class="h-5 w-5" /></button>
                        </div>
                    @endforeach
                    @if (count($group) < Presence::MAX_RULES)
                        <button type="button" wire:click="addRule({{ $g }})" class="min-h-11 px-1 text-sm font-medium text-indigo-700 dark:text-indigo-300">{{ __('+ AND another device') }}</button>
                    @endif
                </div>
            @endforeach
            @if (count($groups) < Presence::MAX_GROUPS)
                <button type="button" wire:click="addGroup" class="min-h-12 w-full rounded-2xl border-2 border-dashed border-gray-400 font-medium dark:border-gray-600">{{ $groups === [] ? __('Choose a device') : __('+ OR another group') }}</button>
            @endif
            <p class="{{ $hint }}">{{ __('With sensors “On” can also mean locked. Look what the list shows while the door is unlocked and choose that state.') }}</p>
            <label class="block">{{ __('Stay on afterwards') }}
                <select wire:model="settings.hold" class="mt-1 {{ $select }}">
                    @foreach (Presence::HOLDS as $minutes)
                        <option value="{{ $minutes }}">{{ $time($minutes * 60) }}</option>
                    @endforeach
                </select>
            </label>
            <label class="{{ $row }}"><input type="checkbox" wire:model="settings.wake_at_night" class="{{ $check }}"> {{ __('Also come on during the dark hours of the night') }}</label>
        @endif
    </section>

    <section class="space-y-3">
        <h3 class="text-lg font-semibold">{{ __('Waking the dark screen') }}</h3>
        <label class="block">{{ __('After a tap it stays on for') }}
            <select wire:model="settings.awake" class="mt-1 {{ $select }}">
                @foreach (FamilyScreen::AWAKES as $minutes)
                    <option value="{{ $minutes }}">{{ $time($minutes * 60) }}</option>
                @endforeach
            </select>
        </label>
        <p class="{{ $hint }}">{{ __('This counts from the last touch. As long as somebody is there it stays on anyway.') }}</p>
    </section>

    <section class="space-y-3">
        <h3 class="text-lg font-semibold">{{ __('Photos in the background') }}</h3>
        <label class="{{ $row }}"><input type="checkbox" wire:model="settings.photos" class="{{ $check }}"> {{ __('Show photos') }}</label>
        <div class="grid grid-cols-3 gap-2 sm:grid-cols-5">
            <label class="flex aspect-square cursor-pointer flex-col items-center justify-center gap-1 rounded-xl border-2 border-dashed border-gray-400 text-center text-sm hover:bg-gray-50 dark:border-gray-600 dark:hover:bg-gray-800">
                <span class="text-3xl leading-none" aria-hidden="true">+</span> {{ __('Upload photos') }}
                <input type="file" wire:model="photos" multiple accept="image/*" class="sr-only">
            </label>
            @foreach ($images as $image)
                <div wire:key="photo-{{ $image->id }}" class="relative aspect-square overflow-hidden rounded-xl bg-gray-200 dark:bg-gray-800">
                    <img src="{{ route('kiosk.image', $image->id) }}" alt="" loading="lazy" class="h-full w-full object-cover">
                    <button type="button" wire:click="deletePhoto({{ $image->id }})" wire:confirm="{{ __('Delete this photo?') }}" class="absolute end-1 top-1 flex h-9 w-9 items-center justify-center rounded-full bg-black/70 text-white" aria-label="{{ __('Delete photo') }}"><x-icon name="trash" class="h-5 w-5" /></button>
                </div>
            @endforeach
        </div>
        <p wire:loading wire:target="photos" class="text-sm text-indigo-700 dark:text-indigo-300" role="status">{{ __('Photos are being uploaded …') }}</p>
        <x-input-error :messages="[...$errors->get('photos'), ...\Illuminate\Support\Arr::flatten($errors->get('photos.*'))]" />
        <div class="grid gap-3 sm:grid-cols-2">
            <label>{{ __('Each photo stays') }}
                <select wire:model="settings.seconds" class="mt-1 {{ $select }}">
                    @foreach (\App\Support\Kiosk\FamilyScreen::SECONDS as $seconds)
                        <option value="{{ $seconds }}">{{ $time($seconds) }}</option>
                    @endforeach
                </select>
            </label>
            <label>{{ __('Darken the photos') }}
                <select wire:model="settings.dim" class="mt-1 {{ $select }}">
                    @foreach ([30 => __('a little'), 50 => __('medium'), 70 => __('strongly')] as $dim => $label)
                        <option value="{{ $dim }}">{{ $label }}</option>
                    @endforeach
                </select>
            </label>
        </div>
    </section>

    <section class="space-y-3">
        <h3 class="text-lg font-semibold">{{ __('Weather and celebrations') }}</h3>
        <label class="{{ $row }}"><input type="checkbox" wire:model="settings.sky" class="{{ $check }}"> {{ __('Let the current weather move in the background') }}</label>
        <p class="{{ $hint }}">{{ __('Rain, snow, fog, clouds, thunderstorm, sun or stars, as it is at the place in your profile right now. Choose “Clock and weather” above as a screen saver.') }}</p>
        <div class="flex flex-wrap gap-2">
            @foreach (['rain' => __('Rain'), 'storm' => __('Thunderstorm'), 'snow' => __('Snow'), 'fog' => __('Fog'), 'clouds' => __('Clouds'), 'sun' => __('Sun'), 'stars' => __('Stars')] as $key => $label)
                <button type="button" x-on:click="$dispatch('kiosk-sky', '{{ $key }}')" class="min-h-11 rounded-xl bg-gray-100 px-4 dark:bg-gray-800">{{ $label }}</button>
            @endforeach
        </div>
        <label class="{{ $row }}"><input type="checkbox" wire:model="settings.party" class="{{ $check }}"> {{ __('Celebrate every minute for a moment at the turn of the year and on birthdays') }}</label>
        <p class="{{ $hint }}">{{ __('Birthdays come from “People” (shared with the household) and from the children. Everything stays usable meanwhile.') }}</p>
        <div class="flex flex-wrap gap-2">
            <button type="button" x-on:click="$dispatch('kiosk-party', 'fireworks')" class="min-h-11 rounded-xl bg-gray-100 px-4 dark:bg-gray-800">{{ __('Preview: fireworks') }}</button>
            <button type="button" x-on:click="$dispatch('kiosk-party', 'birthday')" class="min-h-11 rounded-xl bg-gray-100 px-4 dark:bg-gray-800">{{ __('Preview: birthday') }}</button>
        </div>
    </section>

    <x-input-error :messages="\Illuminate\Support\Arr::flatten($errors->get('settings.*'))" />
    <button type="submit" class="sticky bottom-3 flex min-h-13 w-full items-center justify-center rounded-2xl bg-indigo-600 px-5 text-lg font-medium text-white shadow-lg hover:bg-indigo-500">{{ __('Save') }}</button>
</form>
