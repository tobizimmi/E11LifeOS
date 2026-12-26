<?php

use App\Models\RealEstate;
use App\Models\RealEstateHelper;
use App\Models\RealEstateTimeEntry;
use App\Models\User;
use App\Support\RealEstate\HelperTime;
use App\Support\WebPush;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/**
 * Time clock of a building site: helpers open the property's secret link (QR code on site) and
 * identify themselves with their PIN. No names are shown before that.
 */
new #[Layout('layouts.guest')] class extends Component
{
    private const REMEMBER_DAYS = 90;

    #[Locked]
    public string $token = '';

    #[Locked]
    public ?int $helperId = null;

    public string $pin = '';

    public bool $remember = false;

    public bool $registering = false;

    public string $name = '';

    /** Shown once after someone registered. */
    #[Locked]
    public ?string $newPin = null;

    /** The entry that was just finished. */
    #[Locked]
    public ?int $finishedId = null;

    public int $break = 0;

    public string $note = '';

    public bool $donated = false;

    public function mount(string $token): void
    {
        $this->token = $token;
        $realEstate = $this->realEstate();
        [$id, $pin] = array_pad(explode('|', (string) request()->cookie($this->cookieName($realEstate)), 2), 2, '');
        $helper = $id !== '' ? $realEstate->helpers()->where('active', true)->find((int) $id) : null;

        // The PIN is part of the cookie, so a new PIN signs the device out.
        if ($helper instanceof RealEstateHelper && hash_equals((string) $helper->pin, $pin)) {
            $this->helperId = $helper->id;
            $this->remember = true;
        }
    }

    private function realEstate(): RealEstate
    {
        return (strlen($this->token) >= 32 ? RealEstate::whereShareToken('clock_token', $this->token)->first() : null) ?? abort(404);
    }

    private function helper(): RealEstateHelper
    {
        return RealEstateHelper::where('real_estate_id', $this->realEstate()->id)->where('active', true)->find($this->helperId) ?? abort(403);
    }

    private function cookieName(RealEstate $realEstate): string
    {
        return 'e11_clock_'.$realEstate->id;
    }

    /**
     * Guessing a PIN is slow: ten wrong ones per device address, a hundred per property and hour.
     *
     * @return array<string, array{0: int, 1: int}>
     */
    private function limits(RealEstate $realEstate): array
    {
        return ['estate-clock:'.$realEstate->id.':'.request()->ip() => [10, 900], 'estate-clock:'.$realEstate->id => [100, 3600]];
    }

    public function enter(): void
    {
        $realEstate = $this->realEstate();
        $this->validate(['pin' => ['required', 'digits:4']], ['pin.*' => __('Enter your four-digit PIN.')]);

        foreach ($this->limits($realEstate) as $key => [$max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $this->pin = '';
                $this->addError('pin', __('Too many attempts. Please try again in :minutes minutes.', ['minutes' => (int) ceil(RateLimiter::availableIn($key) / 60)]));

                return;
            }
        }

        $helper = HelperTime::helperByPin($realEstate, $this->pin);
        $this->pin = '';

        if (! $helper) {
            foreach ($this->limits($realEstate) as $key => [, $seconds]) {
                RateLimiter::hit($key, $seconds);
            }

            $this->addError('pin', __('This PIN is not known here.'));

            return;
        }

        RateLimiter::clear(array_key_first($this->limits($realEstate)));
        $this->identify($helper);
    }

    private function identify(RealEstateHelper $helper): void
    {
        $this->reset('finishedId', 'break', 'note', 'donated', 'registering', 'name');
        $this->helperId = $helper->id;

        if ($this->remember) {
            Cookie::queue(Cookie::make($this->cookieName($helper->realEstate), $helper->id.'|'.$helper->pin, self::REMEMBER_DAYS * 1440));
        }
    }

    /**
     * Someone new enters their name and gets a PIN; the owner sees them and sets the rate.
     */
    public function register(WebPush $webPush): void
    {
        $realEstate = $this->realEstate();
        abort_unless($realEstate->clock_registration, 403);
        $this->name = trim($this->name);
        $this->validate(['name' => ['required', 'string', 'min:2', 'max:80']], attributes: ['name' => __('Name')]);
        $key = 'estate-clock-register:'.$realEstate->id.':'.request()->ip();

        if (RateLimiter::tooManyAttempts($key, 5) || $realEstate->helpers()->where('confirmed', false)->count() >= HelperTime::MAX_UNCONFIRMED) {
            $this->addError('name', __('No more registrations at the moment. Please ask the owner for a PIN.'));

            return;
        }

        RateLimiter::hit($key, 3600);
        $helper = HelperTime::addHelper($realEstate, ['name' => $this->name, 'hourly_rate' => 0.0, 'budget_item_id' => null], null);
        $this->identify($helper);
        $this->newPin = (string) $helper->pin;
        $owner = User::find($realEstate->created_by);

        if ($owner) {
            $webPush->send($owner, __('New helper: :name', ['name' => $helper->name]), __('Registered at the time clock of :property. Set an hourly rate if the help is paid.', ['property' => $realEstate->name]), route('real-estate.show', ['realEstate' => $realEstate->id, 'tab' => 'time']));
        }
    }

    public function clockIn(): void
    {
        HelperTime::clockIn($this->helper());
        $this->reset('finishedId', 'break', 'note', 'donated');
    }

    public function clockOut(): void
    {
        $data = $this->validate([
            'break' => ['required', 'integer', 'min:0', 'max:'.HelperTime::MAX_BREAK],
            'note' => ['nullable', 'string', 'max:500'],
            'donated' => ['boolean'],
        ], attributes: ['break' => __('Break'), 'note' => __('Note')]);
        $helper = $this->helper();
        $running = HelperTime::running($helper);

        if ($running && $data['break'] > 0 && $data['break'] >= $running->started_at->diffInMinutes(now())) {
            $this->addError('break', __('The break is longer than the work.'));

            return;
        }

        $this->finishedId = HelperTime::clockOut($helper, (int) $data['break'], trim((string) $data['note']) ?: null, $data['donated'])?->id;
        $this->reset('break', 'note', 'donated');
    }

    public function leave(): void
    {
        Cookie::queue(Cookie::forget($this->cookieName($this->realEstate())));
        $this->reset('helperId', 'newPin', 'finishedId', 'remember', 'break', 'note', 'donated');
    }

    public function with(): array
    {
        $realEstate = $this->realEstate();
        $helper = $this->helperId ? RealEstateHelper::where('real_estate_id', $realEstate->id)->where('active', true)->find($this->helperId) : null;
        $entries = $helper ? RealEstateTimeEntry::where('helper_id', $helper->id)->whereNotNull('ended_at')->orderByDesc('started_at')->limit(200)->get() : collect();

        return [
            'realEstate' => $realEstate,
            'helper' => $helper,
            'running' => $helper ? HelperTime::running($helper) : null,
            'finished' => $this->finishedId ? $entries->firstWhere('id', $this->finishedId) : null,
            'entries' => $entries->take(10),
            'monthMinutes' => (int) $entries->filter(fn (RealEstateTimeEntry $entry) => $entry->status !== RealEstateTimeEntry::REJECTED && $entry->started_at->isSameMonth(Carbon::now()))->sum('minutes'),
            'best' => $helper && $realEstate->clock_ranking ? HelperTime::helperOfTheMonth($realEstate) : null,
            'statuses' => RealEstateTimeEntry::statusLabels(),
        ];
    }
}; ?>

@php
    $hours = fn (int $minutes) => \App\Support\RealEstate\HelperTime::hours($minutes);
    $primary = 'flex min-h-14 w-full items-center justify-center rounded-2xl px-5 text-lg font-semibold text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-500 disabled:opacity-60';
    $muted = 'text-sm text-gray-500 dark:text-gray-400';
@endphp

<div class="space-y-5">
    <div class="text-center">
        <h1 class="text-lg font-semibold text-gray-900 dark:text-gray-100">{{ __('Time clock') }}</h1>
        <p class="{{ $muted }}">{{ $realEstate->name }}</p>
    </div>

    @if (! $helper)
        @if ($registering)
            <form wire:submit="register" class="space-y-4">
                <div>
                    <x-input-label for="clock-name" :value="__('Your name')" />
                    <x-text-input id="clock-name" wire:model="name" class="mt-1 block w-full" type="text" autocomplete="name" required autofocus />
                    <x-input-error :messages="$errors->get('name')" class="mt-1" />
                </div>
                <button type="submit" wire:loading.attr="disabled" class="{{ $primary }} bg-indigo-600">{{ __('Get my PIN') }}</button>
                <button type="button" wire:click="$set('registering', false)" class="min-h-11 w-full text-sm text-indigo-600 dark:text-indigo-400">{{ __('I already have a PIN') }}</button>
            </form>
        @else
            <form wire:submit="enter" class="space-y-4">
                <div>
                    <x-input-label for="clock-pin" :value="__('Your PIN')" class="text-center" />
                    <input id="clock-pin" wire:model="pin" x-on:input="if ($el.value.length === 4) $wire.set('pin', $el.value).then(() => $wire.enter())" type="password" inputmode="numeric" pattern="[0-9]*" maxlength="4" autocomplete="off" autofocus
                        class="mt-2 block w-full rounded-2xl border-gray-300 py-4 text-center text-3xl tracking-[0.5em] dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100">
                    <x-input-error :messages="$errors->get('pin')" class="mt-2 text-center" />
                </div>
                <label class="flex min-h-11 items-center justify-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                    <input type="checkbox" wire:model="remember" class="rounded-sm border-gray-300 text-indigo-600 dark:border-gray-700 dark:bg-gray-900">
                    {{ __('Remember me on this phone') }}
                </label>
                <button type="submit" wire:loading.attr="disabled" class="{{ $primary }} bg-indigo-600">{{ __('Next') }}</button>
                @if ($realEstate->clock_registration)
                    <button type="button" wire:click="$set('registering', true)" class="min-h-11 w-full text-sm text-indigo-600 dark:text-indigo-400">{{ __('I am new here') }}</button>
                @else
                    <p class="text-center text-xs text-gray-500 dark:text-gray-400">{{ __('You get your PIN from the owner.') }}</p>
                @endif
            </form>
        @endif
    @else
        <p class="text-center text-base text-gray-900 dark:text-gray-100">{{ __('Hello :name!', ['name' => $helper->name]) }}</p>

        @if ($newPin)
            <div class="rounded-2xl bg-indigo-50 p-4 text-center dark:bg-indigo-950/50" role="status">
                <p class="text-sm text-indigo-900 dark:text-indigo-200">{{ __('This is your PIN. Remember it for next time:') }}</p>
                <p class="mt-1 text-3xl font-semibold tracking-[0.3em] text-indigo-900 dark:text-indigo-100">{{ $newPin }}</p>
            </div>
        @endif

        @if ($finished)
            <div class="rounded-2xl bg-green-50 p-4 text-center dark:bg-green-950/40" role="status">
                <p class="text-2xl font-semibold text-green-900 dark:text-green-100">{{ $hours($finished->minutes) }} h</p>
                <p class="mt-1 text-sm text-green-800 dark:text-green-200">{{ $finished->donated ? __('Donated. Thank you very much!') : __('Saved. Thank you for your help!') }}</p>
            </div>
        @endif

        @if ($running)
            <div class="space-y-4">
                <div class="text-center" x-data="{ start: {{ $running->started_at->getTimestampMs() }}, now: Date.now(), get text() { const m = Math.max(0, Math.floor((this.now - this.start) / 60000)); return Math.floor(m / 60) + ':' + String(m % 60).padStart(2, '0') } }" x-init="setInterval(() => now = Date.now(), 10000)" wire:key="running-{{ $running->id }}">
                    <p class="text-5xl font-semibold tabular-nums text-gray-900 dark:text-gray-100" x-text="text">{{ $hours((int) $running->started_at->diffInMinutes(now())) }}</p>
                    <p class="mt-1 {{ $muted }}">{{ $running->started_at->isToday() ? __('since :time', ['time' => $running->started_at->format('H:i')]) : __('since :date, :time', ['date' => $running->started_at->format('d.m.'), 'time' => $running->started_at->format('H:i')]) }}</p>
                </div>
                @if ($running->isLong())
                    <p class="rounded-xl bg-amber-50 p-3 text-sm text-amber-900 dark:bg-amber-950/40 dark:text-amber-200">{{ __('Did you forget to clock out? Clock out now and tell the owner the right time in the note.') }}</p>
                @endif
                <form wire:submit="clockOut" class="space-y-4">
                    <div>
                        <x-input-label for="clock-break" :value="__('Break')" />
                        <select id="clock-break" wire:model="break" class="mt-1 block min-h-11 w-full rounded-xl border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
                            @foreach ([0, 15, 30, 45, 60, 90, 120] as $minutes)
                                <option value="{{ $minutes }}">{{ $minutes === 0 ? __('No break') : __(':count minutes', ['count' => $minutes]) }}</option>
                            @endforeach
                        </select>
                        <x-input-error :messages="$errors->get('break')" class="mt-1" />
                    </div>
                    <div>
                        <x-input-label for="clock-note" :value="__('What did you do? (optional)')" />
                        <x-text-input id="clock-note" wire:model="note" class="mt-1 block min-h-11 w-full" type="text" maxlength="500" />
                        <x-input-error :messages="$errors->get('note')" class="mt-1" />
                    </div>
                    <label class="flex min-h-11 items-center gap-3 text-sm text-gray-700 dark:text-gray-300">
                        <input type="checkbox" wire:model="donated" class="size-5 rounded-sm border-gray-300 text-indigo-600 dark:border-gray-700 dark:bg-gray-900">
                        {{ __('I donate this time (no payment)') }}
                    </label>
                    <button type="submit" wire:loading.attr="disabled" class="{{ $primary }} bg-red-600">{{ __('Clock out') }}</button>
                </form>
            </div>
        @else
            <button type="button" wire:click="clockIn" wire:loading.attr="disabled" class="{{ $primary }} bg-green-700">{{ __('Clock in') }}</button>
        @endif

        @if ($monthMinutes > 0 || $best)
            <div class="space-y-1 text-center {{ $muted }}">
                @if ($monthMinutes > 0)<p>{{ __('You this month: :hours h', ['hours' => $hours($monthMinutes)]) }}</p>@endif
                @if ($best)<p>{{ __('Helper of the month: :name with :hours h', ['name' => $best['name'], 'hours' => $hours($best['minutes'])]) }}</p>@endif
            </div>
        @endif

        @if ($entries->isNotEmpty())
            <details class="group rounded-2xl ring-1 ring-gray-200 dark:ring-gray-700" wire:ignore.self>
                <summary class="flex min-h-12 cursor-pointer list-none items-center justify-between px-4 text-sm font-medium text-gray-900 dark:text-gray-100 [&::-webkit-details-marker]:hidden">{{ __('My last times') }}<x-icon name="chevron-down" class="size-5 text-gray-500 dark:text-gray-400 transition-transform group-open:rotate-180 motion-reduce:transition-none" /></summary>
                <ul class="divide-y divide-gray-100 px-4 pb-2 text-sm dark:divide-gray-700">
                    @foreach ($entries as $entry)
                        <li wire:key="own-{{ $entry->id }}" class="flex items-center justify-between gap-3 py-2">
                            <span class="text-gray-700 dark:text-gray-300">{{ $entry->started_at->format('d.m.') }}, {{ $entry->started_at->format('H:i') }}–{{ $entry->ended_at->format('H:i') }}<br><span class="text-xs text-gray-500 dark:text-gray-400">{{ $statuses[$entry->status] }}@if ($entry->donated) · {{ __('donated') }}@endif</span></span>
                            <span class="font-medium tabular-nums text-gray-900 dark:text-gray-100">{{ $hours($entry->minutes) }} h</span>
                        </li>
                    @endforeach
                </ul>
            </details>
        @endif

        <button type="button" wire:click="leave" class="min-h-11 w-full text-sm text-indigo-600 dark:text-indigo-400">{{ __('Not you? Switch person') }}</button>
    @endif
</div>
