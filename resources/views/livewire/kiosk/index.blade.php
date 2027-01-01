<?php

use App\Models\Household;
use App\Models\ShoppingListEntry;
use App\Support\Kiosk\FamilyScreen;
use App\Support\Kiosk\KioskLock;
use App\Support\Kiosk\Presence;
use App\Support\SmartCapture;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Family / kiosk dashboard: a large, glanceable full-screen view for a wall tablet in the kitchen –
 * the day's agenda and the open shopping list, refreshing itself so the whole household stays in sync.
 * A bar that comes with a tap changes to the week, the shopping list and the smart home dashboards.
 */
new #[Layout('layouts.wall')] class extends Component
{
    /** "home", "week", "shopping" or "board-{id}". */
    #[Url(except: 'home')]
    public string $view = 'home';

    public bool $showSettings = false;

    private function household(): Household
    {
        return Auth::user()->currentHousehold() ?? abort(404);
    }

    #[On('kiosk-set-up')]
    public function closeSettings(): void
    {
        $this->showSettings = false;
    }

    /**
     * @return array{title: string, date: ?string, time: ?string, label: string}
     */
    #[Renderless]
    public function hear(string $text): array
    {
        return FamilyScreen::hear(Auth::user(), $this->household()->id, mb_substr($text, 0, 500));
    }

    /**
     * @return ?array{message: string, undo: array{kind: string, ids: list<int>}}
     */
    public function addEvent(string $text, ?string $date = null): ?array
    {
        $isDay = $date !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && strtotime($date) !== false;

        return FamilyScreen::addEvent(Auth::user(), $this->household()->id, mb_substr($text, 0, 500), $isDay ? $date : null);
    }

    /**
     * @return ?array{message: string, undo: array{kind: string, ids: list<int>}}
     */
    public function addShopping(string $text): ?array
    {
        return FamilyScreen::addShopping(Auth::user(), $this->household()->id, $text);
    }

    /**
     * @param  array{kind?: string, ids?: list<int>}  $undo
     */
    public function takeBack(array $undo): void
    {
        abort_unless(in_array($undo['kind'] ?? null, ['item', 'shopping'], true) && is_array($undo['ids'] ?? null), 422);
        SmartCapture::undo(Auth::user(), $this->household()->id, ['kind' => $undo['kind'], 'ids' => array_values($undo['ids'])]);
    }

    /**
     * Ticks an item off on the shopping view.
     */
    public function tick(int $id): void
    {
        $entry = ShoppingListEntry::where('household_id', $this->household()->id)->find($id) ?? abort(404);
        $entry->update(['checked' => true]);
    }

    public function with(): array
    {
        $user = Auth::user();
        $household = $user->currentHousehold();
        $today = today();

        if (! $household) {
            abort(404);
        }

        $isLocked = KioskLock::isLocked($user);
        $this->showSettings = $this->showSettings && ! $isLocked;
        $boards = FamilyScreen::boards($user, $household->id);
        $views = FamilyScreen::views($boards);
        $screen = FamilyScreen::settings($household);
        $board = str_starts_with($this->view, 'board-') ? $boards->firstWhere('id', (int) substr($this->view, 6)) : null;

        // A dashboard that is gone or locked in the meantime: back to the day.
        if (! $board && ! in_array($this->view, ['home', 'week', 'shopping', 'calm'], true)) {
            $this->view = 'home';
        }

        return [
            'today' => $today,
            'agenda' => $this->view === 'home' ? FamilyScreen::agenda($user, $household->id, $today, $today) : [],
            'week' => $this->view === 'week' ? collect(FamilyScreen::agenda($user, $household->id, $today, $today->copy()->addDays(6)))->groupBy('date')->all() : [],
            'shopping' => in_array($this->view, ['home', 'shopping'], true) ? FamilyScreen::shopping($household->id) : collect(),
            'extras' => $this->view === 'home' ? FamilyScreen::extras($user, $household) : [],
            'views' => $views,
            'turns' => FamilyScreen::turns($screen, $views),
            'board' => $board,
            'images' => FamilyScreen::images($household->id),
            'screen' => $screen,
            'isLocked' => $isLocked,
            'isSteered' => Presence::isSteered($household),
            'hasCode' => KioskLock::hasCode($household),
            'hasPasskey' => $user->passkeys()->exists(),
            'sky' => FamilyScreen::sky($user),
            'panels' => FamilyScreen::panels(),
            'party' => FamilyScreen::celebration($user, $household),
        ];
    }
}; ?>

@php
    $photoUrls = $screen['photos'] ? $images->map(fn ($image) => route('kiosk.image', $image->id))->values() : collect();
    // One surface for everything: glass that lets the photo through, with a fine edge of light.
    // While the weather moves behind it the glass is clear: blurring it anew thirty times a second would wear a tablet out.
    $moves = $screen['sky'] && $sky;
    $card = 'rounded-[1.75rem] border border-white/10 '.($moves ? 'bg-[#10131f]/60' : 'backdrop-blur-xl '.($photoUrls->isNotEmpty() ? 'bg-black/35' : 'bg-white/[0.055]'));
    $button = 'inline-flex min-h-12 items-center justify-center gap-2 rounded-2xl px-5 text-base font-medium sm:text-lg';
    $dock = 'border border-white/15 bg-white/10 shadow-lg backdrop-blur-xl transition active:scale-[0.97]';
    $clock = now()->format('H:i');
    $next = collect($agenda)->search(fn (array $event) => ($event['time'] ?? '') >= $clock && ($event['time'] ?? null) !== null);
    $middle = array_filter(['upcoming', 'meals', 'birthdays'], fn (string $panel) => ! empty($extras[$panel]));
    $aisles = \App\Support\ShoppingAisles::all();
    $byAisle = $shopping->groupBy(fn ($entry) => isset($aisles[$entry->aisle]) ? $entry->aisle : 'other')->sortBy(fn ($entries, $aisle) => array_search($aisle, array_keys($aisles), true));
@endphp

<div wire:poll.visible.60s class="relative isolate flex h-dvh flex-col overflow-hidden bg-[#0a0c14] text-white"
     style="padding: calc(env(safe-area-inset-top, 0px) + 1.25rem) calc(env(safe-area-inset-right, 0px) + 1.5rem) calc(env(safe-area-inset-bottom, 0px) + 6.25rem) calc(env(safe-area-inset-left, 0px) + 1.5rem)"
     x-data="familyScreen({ urls: @js(['lock' => route('kiosk.lock'), 'unlock' => route('kiosk.unlock'), 'options' => route('vault.options'), 'exit' => route('dashboard'), 'presence' => route('kiosk.presence')]), texts: @js(['unheard' => __('Nothing was understood. Please try again or type it.'), 'blocked' => __('The microphone is not allowed here. You can type it, or use the microphone of the keyboard.'), 'lock' => __('That did not work. Please try again.'), 'cancelled' => __('Cancelled.'), 'failed' => __('Not saved. Please check the connection and try again.'), 'keyboard' => __('Direct listening does not work on this device. Tap the microphone on the keyboard and speak.')]) })"
     data-photos="{{ $photoUrls->toJson() }}" data-seconds="{{ $screen['seconds'] }}" data-pinned="{{ $screen['nav'] ? 1 : 0 }}" data-party="{{ $party['kind'] ?? '' }}" data-sky="{{ $moves ? json_encode([$sky['kind'], $sky['level']]) : '' }}" data-night="{{ $screen['night'] === 'off' ? '' : json_encode($screen['nights']) }}" data-locked="{{ $isLocked ? 1 : 0 }}" data-guard="{{ $hasCode && $screen['guard'] ? 1 : 0 }}" data-relock="{{ $screen['relock'] }}" data-awake="{{ $screen['awake'] }}" data-steered="{{ $isSteered ? 1 : 0 }}" data-wakes-at-night="{{ $screen['wake_at_night'] ? 1 : 0 }}" data-turns="{{ json_encode($turns) }}" data-effect="{{ $screen['effect'] }}" data-pause="{{ $screen['pause'] }}" data-hours="{{ json_encode([$screen['from'], $screen['until']]) }}"
     x-on:pointerdown="touched()" x-on:click="fill($event)" x-on:kiosk-party="peek(() => party($event.detail))" x-on:kiosk-sky="peek(() => showSky($event.detail, 1.1))">

    {{-- Photos behind everything, one fading into the next (resources/js/app.js, familyScreen); without photos a quiet evening sky --}}
    <div wire:ignore class="fixed inset-0 -z-20 overflow-hidden" style="background: radial-gradient(90% 80% at 8% 0%, #2b3566 0%, transparent 60%), radial-gradient(80% 90% at 100% 100%, #43264f 0%, transparent 55%), #0a0c14" aria-hidden="true">
        <div x-ref="photoA" class="absolute inset-0 bg-cover bg-center opacity-0 transition-opacity duration-[1500ms]"></div>
        <div x-ref="photoB" class="absolute inset-0 bg-cover bg-center opacity-0 transition-opacity duration-[1500ms]"></div>
    </div>
    @if ($photoUrls->isNotEmpty())
        {{-- Darker at the top and bottom, where text stands on the photo itself. --}}
        <div class="fixed inset-0 -z-10" style="background: linear-gradient(to bottom, rgba(0,0,0,.45), transparent 35%, transparent 65%, rgba(0,0,0,.5)), rgba(0,0,0,{{ $screen['dim'] / 100 }})" aria-hidden="true"></div>
    @endif

    {{-- The weather outside (resources/js/weather.js), above the photo and below the cards --}}
    <canvas wire:ignore x-ref="sky" class="pointer-events-none fixed inset-0 -z-10 h-full w-full opacity-0 transition-opacity duration-1000" aria-hidden="true"></canvas>

    <header x-ref="head" @class(['e11-head flex shrink-0 flex-wrap items-end justify-between gap-x-4 gap-y-3 pb-5 wall:gap-x-8', 'hidden!' => $view === 'calm'])>
        <div class="min-w-0">
            <p class="font-semibold leading-none tracking-tight" style="font-size: clamp(1.9rem, 4.2vw, 3.25rem)">{{ $today->translatedFormat('l') }}</p>
            <p class="mt-1.5 whitespace-nowrap text-base text-white/70 sm:text-xl">{{ $today->translatedFormat('j. F Y') }}</p>
        </div>
        <div class="ms-auto flex items-end gap-6 lg:gap-10">
            @if (! empty($extras['weather']))
                <div class="hidden items-end gap-5 wall:flex" role="group" aria-label="{{ __('Weather') }}">
                    @foreach ($extras['weather'] as $row)
                        <div wire:key="weather-{{ $loop->index }}" @class(['text-center', 'max-lg:hidden' => $loop->index > 1])>
                            <p class="text-sm text-white/65">{{ $row['day'] }}</p>
                            <p class="my-1 text-3xl leading-none" title="{{ $row['label'] }}">{{ $row['icon'] }}</p>
                            <p class="text-base font-semibold tabular-nums">{{ $row['max'] }}° <span class="font-normal text-white/60">{{ $row['min'] }}°</span></p>
                        </div>
                    @endforeach
                </div>
            @endif
            <p class="font-light tabular-nums" style="font-size: clamp(3.5rem, 9.5vw, 7.25rem); line-height: 0.82; letter-spacing: -0.045em" x-text="now">–</p>
        </div>
        @if ($party || ! empty($extras['trip']) || ! empty($extras['note']))
            @include('kiosk.partials.notices', ['place' => 'head', 'class' => 'hidden w-full flex-wrap gap-2.5 wall:flex'])
        @endif
    </header>

    <main x-ref="page" x-roll class="e11-page e11-roll flex min-h-0 flex-1 flex-col">
    @if ($board)
        {{-- The cards bring their own light and dark colours, so they stand on a surface of the same. --}}
        <section wire:key="view-{{ $view }}" class="min-h-0 flex-1 overflow-y-auto rounded-[1.75rem] bg-gray-100/95 p-4 text-gray-900 sm:p-6 dark:bg-gray-950/80 dark:text-gray-100">
            <livewire:smart-home.dashboard :dashboard-id="$board->id" :wall="true" wire:key="kiosk-board-{{ $board->id }}" />
        </section>
    @elseif ($view === 'calm')
        {{-- Rest for the eyes: the photo, the weather and the time --}}
        <section wire:key="view-calm" class="flex min-h-full flex-1 flex-col items-center justify-center text-center" style="text-shadow: 0 2px 30px rgba(0,0,0,.45)">
            <p class="font-extralight tabular-nums" style="font-size: clamp(6rem, 25vw, 20rem); line-height: 0.95; letter-spacing: -0.05em" x-text="now">–</p>
            <p class="mt-2 font-medium tracking-tight" style="font-size: clamp(1.4rem, 3.6vw, 2.75rem)">{{ $today->translatedFormat('l, j. F') }}</p>
            @if ($sky)
                <p class="mt-3 text-white/85" style="font-size: clamp(1.15rem, 2.6vw, 2rem)">{{ $sky['icon'] }} {{ $sky['temperature'] }}° · {{ $sky['label'] }}</p>
            @endif
            @if ($party)
                <p class="mt-6 rounded-full bg-gradient-to-r from-amber-300 to-rose-300 px-7 py-3 text-2xl font-semibold text-gray-950" style="text-shadow: none">{{ $party['text'] }}</p>
            @endif
        </section>
    @elseif ($view === 'week')
        <div wire:key="view-week" class="grid min-h-0 flex-1 gap-4 wall:auto-rows-fr wall:max-lg:grid-cols-2 lg:grid-cols-4">
            @for ($offset = 0; $offset < 7; $offset++)
                @php($day = $today->copy()->addDays($offset))
                <section wire:key="day-{{ $day->toDateString() }}" @class(['flex min-h-0 flex-col p-5', $card, 'lg:row-span-2 ring-1 ring-indigo-300/40' => $offset === 0])>
                    <h2 class="flex shrink-0 items-baseline justify-between gap-2 pb-2 text-xl font-semibold tracking-tight">{{ FamilyScreen::day($day) }} <span class="text-base font-normal text-white/60">{{ $day->translatedFormat('j. M') }}</span></h2>
                    <div class="e11-roll min-h-0 flex-1" x-roll>
                        @forelse ($week[$day->toDateString()] ?? [] as $event)
                            <p class="flex gap-3 py-1.5 text-base leading-snug sm:text-lg"><span class="w-14 shrink-0 whitespace-nowrap tabular-nums text-indigo-200">{{ $event['time'] ?? '' }}</span><span class="min-w-0">{{ $event['title'] }}</span></p>
                        @empty
                            <p class="text-white/50">{{ __('A free day') }}</p>
                        @endforelse
                    </div>
                </section>
            @endfor
        </div>
    @elseif ($view === 'shopping')
        <section wire:key="view-shopping" class="flex min-h-0 flex-1 flex-col p-5 sm:p-6 {{ $card }}">
            <h2 class="flex shrink-0 items-baseline justify-between pb-3 text-2xl font-semibold tracking-tight">{{ __('Shopping List') }} <span class="text-lg font-normal tabular-nums text-white/60">{{ $shopping->count() }}</span></h2>
            <div class="e11-roll min-h-0 flex-1" x-roll>
                <div class="gap-x-10 sm:columns-2 lg:columns-3">
                    @forelse ($byAisle as $aisle => $entries)
                        <div wire:key="aisle-{{ $aisle }}" class="mb-5 break-inside-avoid">
                            <h3 class="pb-1 text-base font-medium text-white/60">{{ $aisles[$aisle]['icon'] }} {{ $aisles[$aisle]['label'] }}</h3>
                            @foreach ($entries as $entry)
                                <button type="button" wire:key="tick-{{ $entry->id }}" wire:click="tick({{ $entry->id }})" class="flex min-h-13 w-full items-center gap-3.5 border-b border-white/10 text-start text-lg last:border-0 sm:text-xl" aria-label="{{ __('Tick off :item', ['item' => $entry->label]) }}">
                                    <span class="h-6.5 w-6.5 shrink-0 rounded-full border-2 border-white/50" aria-hidden="true"></span>
                                    <span class="min-w-0 flex-1">{{ $entry->label }}</span>
                                    @if ($entry->quantity)<span class="shrink-0 text-base text-white/60">{{ $entry->quantity }}</span>@endif
                                </button>
                            @endforeach
                        </div>
                    @empty
                        <p class="py-6 text-xl text-white/60">{{ __('The shopping list is empty.') }}</p>
                    @endforelse
                </div>
            </div>
        </section>
    @else
        @if ($party || ! empty($extras['trip']) || ! empty($extras['note']) || ! empty($extras['weather']))
            @include('kiosk.partials.notices', ['place' => 'page', 'class' => 'mb-4 flex flex-wrap gap-2.5 wall:hidden'])
        @endif
        <div wire:key="view-home" @class(['grid min-h-0 flex-1 gap-4 lg:gap-5 wall:max-lg:grid-cols-2', 'wall:max-lg:grid-rows-[1.2fr_1fr] lg:grid-cols-[1.15fr_1fr_0.9fr]' => $middle !== [], 'lg:grid-cols-[1.3fr_1fr]' => $middle === []])>
            <section class="flex min-h-0 flex-col p-5 sm:p-6 {{ $card }}">
                <h2 class="shrink-0 pb-3 text-2xl font-semibold tracking-tight">{{ __('Today') }}</h2>
                <div class="e11-roll min-h-0 flex-1" x-roll>
                    @forelse ($agenda as $event)
                        @php($isPast = ($event['time'] ?? null) !== null && $event['time'] < $clock && ! ($event['overdue'] ?? false))
                        <div wire:key="ev-{{ $loop->index }}" @class(['flex items-baseline gap-4 rounded-2xl px-4 py-3', 'bg-white/[0.09]' => $loop->index === $next, 'opacity-45' => $isPast])>
                            <span @class(['w-15 shrink-0 text-xl tabular-nums sm:w-17 sm:text-2xl', 'font-semibold text-white' => $loop->index === $next, 'text-indigo-200' => $loop->index !== $next])>{{ $event['time'] ?? '' }}</span>
                            <span @class(['min-w-0 text-xl leading-snug sm:text-2xl', 'font-semibold' => $loop->index === $next, 'text-rose-200' => $event['overdue'] ?? false])>{{ $event['title'] }}</span>
                        </div>
                    @empty
                        <p class="text-xl text-white/60">{{ __('Nothing scheduled today. Enjoy the day!') }}</p>
                    @endforelse
                </div>
            </section>

            @if ($middle !== [])
                <div class="flex min-h-0 flex-col gap-4 wall:max-lg:order-last wall:max-lg:col-span-2 wall:max-lg:flex-row lg:gap-5">
                    @foreach ($middle as $panel)
                        {{-- The first one takes the room, the others only what they need. --}}
                        <section wire:key="extra-{{ $panel }}" @class(['flex min-h-0 min-w-0 flex-col p-5 sm:p-6 wall:max-lg:flex-1', $card, 'lg:flex-1' => $loop->first, 'lg:max-h-[42%] lg:shrink-0' => ! $loop->first])>
                            <h2 class="shrink-0 pb-2 text-xl font-semibold tracking-tight">{{ $panels[$panel]['label'] }}</h2>
                            <div class="e11-roll min-h-0 flex-1" x-roll>
                                @foreach (collect($extras[$panel])->groupBy('day') as $day => $rows)
                                    <div wire:key="{{ $panel }}-{{ $day }}" class="flex gap-4 border-b border-white/10 py-2.5 last:border-0">
                                        <p class="w-24 shrink-0 text-base text-indigo-200 sm:text-lg">{{ $day }}</p>
                                        <div class="min-w-0 flex-1 space-y-1">
                                            @foreach ($rows as $row)
                                                <p class="text-base leading-snug sm:text-lg">@if ($row['time'] ?? null)<span class="tabular-nums text-white/60">{{ $row['time'] }}</span> @endif{{ $row['title'] ?? $row['name'] }}@if ($row['turns'] ?? null)<span class="text-white/60"> {{ __('turns :age', ['age' => $row['turns']]) }}</span>@endif</p>
                                            @endforeach
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        </section>
                    @endforeach
                </div>
            @endif

            <section class="flex min-h-0 flex-col p-5 sm:p-6 {{ $card }}">
                <h2 class="flex shrink-0 items-baseline justify-between pb-3 text-2xl font-semibold tracking-tight">{{ __('Shopping List') }} <span class="text-lg font-normal tabular-nums text-white/60">{{ $shopping->count() ?: '' }}</span></h2>
                <div class="e11-roll min-h-0 flex-1" x-roll>
                    @forelse ($byAisle->flatten(1) as $entry)
                        <p wire:key="sh-{{ $entry->id }}" class="flex items-baseline gap-3 border-b border-white/10 py-2.5 text-lg last:border-0 sm:text-xl"><span class="min-w-0 flex-1">{{ $entry->label }}</span>@if ($entry->quantity)<span class="shrink-0 text-base text-white/60">{{ $entry->quantity }}</span>@endif</p>
                    @empty
                        <p class="text-xl text-white/60">{{ __('Nothing on the list') }}</p>
                    @endforelse
                </div>
            </section>
        </div>
    @endif

    </main>

    {{-- Bottom: speak, and the bar that comes with a tap --}}
    <div class="pointer-events-none fixed inset-x-0 bottom-0 z-20 px-4 *:pointer-events-auto" style="padding-bottom: calc(env(safe-area-inset-bottom, 0px) + 1.1rem)">
        <nav x-show="nav && ! locked" x-cloak x-transition:enter="transition duration-300 ease-out" x-transition:enter-start="translate-y-4 opacity-0" x-transition:leave="transition duration-200" x-transition:leave-end="translate-y-4 opacity-0" class="mx-auto mb-3 flex w-max max-w-full gap-1 overflow-x-auto rounded-[1.4rem] border border-white/15 bg-gray-900/85 p-1.5 shadow-2xl backdrop-blur-2xl" aria-label="{{ __('Views') }}">
            @foreach ($views as $key => $label)
                <button type="button" wire:key="go-{{ $key }}" wire:click="$set('view', '{{ $key }}')" aria-current="{{ $view === $key ? 'page' : 'false' }}" @class(['min-h-12 shrink-0 whitespace-nowrap rounded-2xl px-4.5 text-base font-medium transition active:scale-[0.97]', 'bg-white text-gray-950' => $view === $key, 'text-white/85 hover:bg-white/10' => $view !== $key])>{{ $label }}</button>
            @endforeach
            <button type="button" x-on:click="guarded('settings')" class="flex min-h-12 w-12 shrink-0 items-center justify-center rounded-2xl text-white/85 hover:bg-white/10" aria-label="{{ __('Set up the family screen') }}"><x-icon name="cog-6-tooth" class="h-6 w-6" /></button>
            <button type="button" x-show="! locked" x-on:click="lockNow()" class="flex min-h-12 w-12 shrink-0 items-center justify-center rounded-2xl text-white/85 hover:bg-white/10" aria-label="{{ __('Lock the family screen') }}"><x-icon name="lock-closed" class="h-6 w-6" /></button>
            <button type="button" x-on:click="guarded('exit')" class="flex min-h-12 w-12 shrink-0 items-center justify-center rounded-2xl text-white/85 hover:bg-white/10" aria-label="{{ __('Exit') }}"><x-icon name="x-mark" class="h-6 w-6" /></button>
        </nav>
        <div x-show="! locked" @if ($isLocked) x-cloak @endif class="mx-auto flex w-max max-w-full items-center justify-center gap-3">
            <button type="button" data-speaks x-on:click="speak('event')" class="{{ $dock }} flex min-h-14 items-center gap-3 rounded-full ps-2 pe-6 text-lg font-medium"><span class="flex h-10 w-10 items-center justify-center rounded-full bg-indigo-500"><x-icon name="microphone" class="h-5.5 w-5.5" /></span> {{ __('Appointment') }}</button>
            <button type="button" data-speaks x-on:click="speak('shopping')" class="{{ $dock }} flex min-h-14 items-center gap-3 rounded-full ps-2 pe-6 text-lg font-medium"><span class="flex h-10 w-10 items-center justify-center rounded-full bg-emerald-600"><x-icon name="microphone" class="h-5.5 w-5.5" /></span> {{ __('Shopping run') }}</button>
            <button type="button" x-on:pointerdown.stop x-on:click="nav ? hideBar() : touched()" class="{{ $dock }} flex h-14 w-14 shrink-0 items-center justify-center rounded-full" x-bind:aria-expanded="nav" aria-label="{{ __('Views') }}"><x-icon name="squares-2x2" class="h-6 w-6" /></button>
        </div>
    </div>

    {{-- Locked for guests: everything can be seen, nothing takes a tap (KeepKioskLocked refuses it on the server as well) --}}
    <div wire:ignore>
        <div x-show="locked" @unless ($isLocked) x-cloak @endunless x-on:pointerdown.stop="hint()" x-on:click.stop="fill($event)" class="fixed inset-0 z-[60] touch-none select-none">
            <div class="absolute inset-x-0 flex justify-center px-4" style="bottom: calc(env(safe-area-inset-bottom, 0px) + 1.1rem)">
                <button type="button" data-speaks x-show="hinting" x-transition.opacity x-cloak x-on:click="ask('unlock')" class="{{ $dock }} flex min-h-14 items-center gap-3 rounded-full px-6 text-lg font-medium"><x-icon name="lock-closed" class="h-5.5 w-5.5" /> {{ __('Locked. Tap here to unlock') }}</button>
                <x-icon x-show="! hinting" name="lock-closed" class="h-5 w-5 text-white/40" />
            </div>
        </div>
        <div x-show="asking !== ''" x-cloak x-on:click.stop.self="cancelAsking()" x-on:pointerdown.stop x-on:keydown.escape.window="cancelAsking()" class="fixed inset-0 z-[65] flex items-center justify-center overflow-y-auto bg-black/80 p-4">
            <div role="dialog" aria-modal="true" aria-label="{{ __('Unlock the family screen') }}" class="w-full max-w-sm space-y-4 rounded-3xl bg-gray-900 p-6 text-center shadow-2xl ring-1 ring-white/10">
                <h2 class="text-xl font-semibold" x-text="asking === 'exit' ? @js(__('Leave the family screen')) : asking === 'settings' ? @js(__('Set up the family screen')) : @js(__('Unlock the family screen'))"></h2>
                @if ($hasPasskey)
                    <button type="button" x-show="canPasskey" x-on:click="byPasskey()" x-bind:disabled="checking" class="{{ $button }} w-full bg-indigo-600 text-white disabled:opacity-50">{{ __('Face ID or passkey') }}</button>
                @endif
                @if ($hasCode)
                    <div data-pad x-show="! typing" class="space-y-3">
                        <p class="flex h-8 items-center justify-center gap-2.5" role="status" x-bind:aria-label="pin.length"><template x-for="n in Math.max(4, pin.length)"><span class="h-3.5 w-3.5 rounded-full border border-white/60" x-bind:class="n <= pin.length && 'bg-white'"></span></template></p>
                        <div class="mx-auto grid max-w-64 grid-cols-3 gap-3">
                            @foreach ([1, 2, 3, 4, 5, 6, 7, 8, 9] as $digit)
                                <button type="button" x-on:click="pin.length < 8 && (pin += '{{ $digit }}')" class="h-16 rounded-full bg-white/10 text-2xl transition active:scale-95 active:bg-white/25">{{ $digit }}</button>
                            @endforeach
                            <button type="button" x-on:click="pin = pin.slice(0, -1)" class="h-16 rounded-full text-2xl" aria-label="{{ __('Delete the last digit') }}">⌫</button>
                            <button type="button" x-on:click="pin.length < 8 && (pin += '0')" class="h-16 rounded-full bg-white/10 text-2xl transition active:scale-95 active:bg-white/25">0</button>
                            <button type="button" x-on:click="open({ code: pin })" x-bind:disabled="pin.length < 4 || checking" class="h-16 rounded-full bg-emerald-600 text-lg font-semibold disabled:opacity-40">OK</button>
                        </div>
                    </div>
                @endif
                <template x-if="asking !== '' && typing">
                    <form x-on:submit.prevent="open({ password: $refs.lockPassword.value })" class="space-y-3">
                        <input type="password" x-ref="lockPassword" autocomplete="current-password" aria-label="{{ __('Password') }}" placeholder="{{ __('Password') }}" class="w-full rounded-2xl border-gray-600 bg-gray-800 text-lg text-white">
                        <button type="submit" x-bind:disabled="checking" class="{{ $button }} w-full bg-indigo-600 text-white disabled:opacity-50">{{ __('Confirm') }}</button>
                    </form>
                </template>
                <p x-show="lockError" x-text="lockError" role="alert" class="text-base text-rose-300"></p>
                <div class="flex justify-center gap-6 text-base text-gray-300">
                    <button type="button" x-show="! typing" x-on:click="typing = true" class="min-h-11 underline">{{ __('Use the password') }}</button>
                    <button type="button" x-on:click="cancelAsking()" class="min-h-11 underline">{{ __('Cancel') }}</button>
                </div>
            </div>
        </div>
    </div>

    {{-- Dark at night, as if the tablet were off: it stays awake, and a tap brings everything back without a code --}}
    <button type="button" wire:ignore x-show="dark" x-cloak x-on:pointerdown.stop="touched()" x-on:click.stop="fill($event)" x-transition:enter="transition-opacity duration-[2500ms]" x-transition:enter-start="opacity-0" x-transition:leave="transition-opacity duration-300" x-transition:leave-end="opacity-0" class="fixed inset-0 z-[70] h-full w-full cursor-none bg-black" aria-label="{{ __('Wake the screen') }}"></button>

    {{-- Listening and what was understood; nothing in here comes from the server's rendering --}}
    <div wire:ignore>
        <div x-ref="dialog" x-show="mode !== ''" x-cloak class="fixed inset-0 z-30 flex justify-center overflow-y-auto bg-black/75 p-4" x-bind:class="byKeyboard ? 'items-start pt-[8vh]' : 'items-center'" x-on:click.self="close()" x-on:keydown.escape.window="close()">
            <div role="dialog" aria-modal="true" x-bind:aria-label="mode === 'event' ? @js(__('Appointment')) : @js(__('Shopping run'))" class="w-full max-w-xl rounded-3xl bg-gray-900 p-6 text-center shadow-2xl ring-1 ring-white/10">
                    <div x-ref="asking" x-show="! done" class="space-y-5">
                        <button type="button" x-on:click="listening ? stop() : listen()" x-show="canListen && ! byKeyboard" class="mx-auto flex h-24 w-24 items-center justify-center rounded-full text-white transition" x-bind:class="listening ? 'animate-pulse bg-red-600' : 'bg-indigo-600'" x-bind:aria-label="listening ? @js(__('Stop')) : @js(__('Speak'))"><x-icon name="microphone" class="h-12 w-12" /></button>
                        <p class="text-lg text-gray-300" x-text="listening ? @js(__('I am listening …')) : byKeyboard && text === '' ? @js(__('Tap the microphone on the keyboard and speak.')) : (mode === 'event' ? @js(__('e.g. “Dentist on Thursday at 10:30”')) : @js(__('e.g. “2 litres of milk, bread and eggs”')))"></p>
                        <button type="button" x-show="canListen && byKeyboard && text === ''" x-on:click="listen()" class="mx-auto min-h-11 rounded-full bg-white/10 px-5 text-base">{{ __('Try listening directly') }}</button>
                        <input type="text" x-ref="spoken" x-model="text" x-on:input.debounce.500ms="understand()" x-on:keydown.enter.prevent="confirm()" autocomplete="off" enterkeyhint="done" aria-label="{{ __('What was said') }}" x-bind:placeholder="mode === 'event' ? @js(__('e.g. “Dentist on Thursday at 10:30”')) : @js(__('e.g. “2 litres of milk, bread and eggs”'))" class="w-full rounded-2xl border-gray-600 bg-gray-800 px-4 py-3 text-center text-xl text-white">
                        <template x-if="mode === 'event' && heard && heard.title">
                            <div class="rounded-2xl bg-white/10 p-4">
                                <p class="text-xl font-semibold text-white" x-text="heard.title"></p>
                                <p class="mt-1 text-lg text-indigo-200" x-show="heard.date" x-text="heard.label"></p>
                                <div x-show="! heard.date" class="mt-3 flex flex-wrap items-center justify-center gap-2">
                                    <span class="w-full text-gray-300">{{ __('Which day?') }}</span>
                                    <button type="button" x-on:click="date = dayFromNow(0)" x-bind:class="date === dayFromNow(0) ? 'bg-indigo-600' : 'bg-white/10'" class="min-h-11 rounded-xl px-4">{{ __('Today') }}</button>
                                    <button type="button" x-on:click="date = dayFromNow(1)" x-bind:class="date === dayFromNow(1) ? 'bg-indigo-600' : 'bg-white/10'" class="min-h-11 rounded-xl px-4">{{ __('Tomorrow') }}</button>
                                    <input type="date" x-model="date" aria-label="{{ __('Date') }}" class="min-h-11 rounded-xl border-gray-600 bg-gray-800 text-white" style="color-scheme: dark">
                                </div>
                            </div>
                        </template>
                        <p x-show="error" x-text="error" role="alert" class="text-base text-rose-300"></p>
                        <div class="flex gap-3">
                            <button type="button" x-on:click="close()" class="{{ $button }} flex-1 bg-white/10 text-gray-100">{{ __('Cancel') }}</button>
                            <button type="button" x-on:click="confirm()" x-bind:disabled="busy || text.trim() === '' || (mode === 'event' && ! (heard && heard.title && (heard.date || date)))" class="{{ $button }} flex-1 bg-indigo-600 text-white disabled:opacity-40" x-text="mode === 'event' ? @js(__('Add to calendar')) : @js(__('On the list'))"></button>
                        </div>
                    </div>
                <template x-if="done">
                    <div class="space-y-5" role="status">
                        <p class="text-5xl" aria-hidden="true">✅</p>
                        <p class="text-xl text-white" x-text="done.message"></p>
                        <div class="flex gap-3">
                            <button type="button" x-show="done.undo.ids.length" x-on:click="takeBack()" class="{{ $button }} flex-1 bg-white/10 text-gray-100">{{ __('Undo') }}</button>
                            <button type="button" data-speaks x-on:click="speak(mode)" class="{{ $button }} flex-1 bg-white/10 text-gray-100">{{ __('Another entry') }}</button>
                            <button type="button" x-on:click="close()" class="{{ $button }} flex-1 bg-indigo-600 text-white">{{ __('Close') }}</button>
                        </div>
                    </div>
                </template>
            </div>
        </div>
    </div>

    @if ($showSettings)
        <div class="fixed inset-0 z-40 overflow-y-auto bg-black/75 p-4 transition-opacity duration-300" x-bind:class="peeking && 'pointer-events-none opacity-0'" wire:key="kiosk-settings" x-on:keydown.escape.window="$wire.set('showSettings', false)">
            <div role="dialog" aria-modal="true" aria-label="{{ __('Set up the family screen') }}" class="mx-auto my-4 max-w-2xl rounded-3xl bg-white p-5 text-gray-900 shadow-2xl sm:p-7 dark:bg-gray-900 dark:text-gray-100">
                <div class="mb-5 flex items-center justify-between gap-3">
                    <h2 class="text-2xl font-semibold tracking-tight">{{ __('Set up the family screen') }}</h2>
                    <button type="button" wire:click="$set('showSettings', false)" class="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-gray-100 dark:bg-gray-800" aria-label="{{ __('Close') }}"><x-icon name="x-mark" class="h-5 w-5" /></button>
                </div>
                <livewire:kiosk.setup wire:key="kiosk-setup" />
            </div>
        </div>
    @endif
</div>
