<?php

use App\Livewire\Concerns\KeepsFormsComplete;
use App\Models\Household;
use App\Models\KioskImage;
use App\Models\ShoppingListEntry;
use App\Support\Kiosk\FamilyScreen;
use App\Support\SmartCapture;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

/**
 * Family / kiosk dashboard: a large, glanceable full-screen view for a wall tablet in the kitchen –
 * the day's agenda and the open shopping list, refreshing itself so the whole household stays in sync.
 * A bar that comes with a tap changes to the week, the shopping list and the smart home dashboards.
 */
new #[Layout('layouts.wall')] class extends Component
{
    use KeepsFormsComplete, WithFileUploads;

    /** "home", "week", "shopping" or "board-{id}". */
    #[Url(except: 'home')]
    public string $view = 'home';

    public bool $showSettings = false;

    /**
     * @var array{panels: list<string>, note: string, photos: bool, seconds: int, dim: int, nav: bool, party: bool}
     */
    public array $settings = ['panels' => [], 'note' => '', 'photos' => true, 'seconds' => 60, 'dim' => 50, 'nav' => false, 'party' => true];

    /** @var array<int, \Livewire\Features\SupportFileUploads\TemporaryUploadedFile> */
    public array $photos = [];

    private function household(): Household
    {
        return Auth::user()->currentHousehold() ?? abort(404);
    }

    public function openSettings(): void
    {
        $this->settings = FamilyScreen::settings($this->household());
        $this->resetValidation();
        $this->showSettings = true;
    }

    public function saveSettings(): void
    {
        $this->settings['seconds'] = (int) $this->settings['seconds'];
        $this->settings['dim'] = (int) $this->settings['dim'];

        FamilyScreen::save($this->household(), $this->validate([
            'settings.panels' => ['array'],
            'settings.panels.*' => [Rule::in(FamilyScreen::PANELS)],
            'settings.note' => ['nullable', 'string', 'max:300'],
            'settings.photos' => ['boolean'],
            'settings.seconds' => [Rule::in(FamilyScreen::SECONDS)],
            'settings.dim' => [Rule::in(FamilyScreen::DIMS)],
            'settings.nav' => ['boolean'],
            'settings.party' => ['boolean'],
        ], attributes: ['settings.note' => __('Note for everybody')])['settings']);
        $this->showSettings = false;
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
            return ['agenda' => [], 'week' => [], 'shopping' => collect(), 'today' => $today, 'extras' => [], 'boards' => collect(), 'board' => null, 'images' => collect(), 'screen' => $this->settings, 'panels' => [], 'party' => null];
        }

        $boards = FamilyScreen::boards($user, $household->id);
        $board = str_starts_with($this->view, 'board-') ? $boards->firstWhere('id', (int) substr($this->view, 6)) : null;

        // A dashboard that is gone or locked in the meantime: back to the day.
        if (! $board && ! in_array($this->view, ['home', 'week', 'shopping'], true)) {
            $this->view = 'home';
        }

        return [
            'today' => $today,
            'agenda' => $this->view === 'home' ? FamilyScreen::agenda($user, $household->id, $today, $today) : [],
            'week' => $this->view === 'week' ? collect(FamilyScreen::agenda($user, $household->id, $today, $today->copy()->addDays(6)))->groupBy('date')->all() : [],
            'shopping' => in_array($this->view, ['home', 'shopping'], true) ? FamilyScreen::shopping($household->id) : collect(),
            'extras' => $this->view === 'home' ? FamilyScreen::extras($user, $household) : [],
            'boards' => $boards,
            'board' => $board,
            'images' => FamilyScreen::images($household->id),
            'screen' => FamilyScreen::settings($household),
            'panels' => FamilyScreen::panels(),
            'party' => FamilyScreen::celebration($user, $household),
        ];
    }
}; ?>

@php
    $photoUrls = $screen['photos'] ? $images->map(fn ($image) => route('kiosk.image', $image->id))->values() : collect();
    // One surface for everything: glass that lets the photo through, with a fine edge of light.
    $card = 'rounded-[1.75rem] border border-white/10 backdrop-blur-xl '.($photoUrls->isNotEmpty() ? 'bg-black/35' : 'bg-white/[0.055]');
    $views = collect(['home' => '👪 '.__('Family'), 'week' => '🗓️ '.__('Week'), 'shopping' => '🛒 '.__('Shopping run')])
        ->union($boards->mapWithKeys(fn ($item) => ['board-'.$item->id => ($item->icon ?: '💡').' '.$item->name]));
    $button = 'inline-flex min-h-12 items-center justify-center gap-2 rounded-2xl px-5 text-base font-medium sm:text-lg';
    $dock = 'border border-white/15 bg-white/10 shadow-lg backdrop-blur-xl transition active:scale-[0.97]';
    $clock = now()->format('H:i');
    $next = collect($agenda)->search(fn (array $event) => ($event['time'] ?? '') >= $clock && ($event['time'] ?? null) !== null);
    $middle = array_filter(['upcoming', 'meals', 'birthdays'], fn (string $panel) => ! empty($extras[$panel]));
    $aisles = \App\Support\ShoppingAisles::all();
    $byAisle = $shopping->groupBy(fn ($entry) => isset($aisles[$entry->aisle]) ? $entry->aisle : 'other')->sortBy(fn ($entries, $aisle) => array_search($aisle, array_keys($aisles), true));
@endphp

<div wire:poll.visible.60s class="relative isolate flex min-h-screen flex-col bg-[#0a0c14] text-white md:h-dvh md:min-h-0 md:overflow-hidden"
     style="padding: calc(env(safe-area-inset-top, 0px) + 1.25rem) calc(env(safe-area-inset-right, 0px) + 1.5rem) calc(env(safe-area-inset-bottom, 0px) + 6.25rem) calc(env(safe-area-inset-left, 0px) + 1.5rem)"
     x-data="familyScreen({ texts: @js(['unheard' => __('Nothing was understood. Please try again or type it.'), 'blocked' => __('The microphone is not allowed here. You can type it, or use the microphone of the keyboard.'), 'failed' => __('Not saved. Please check the connection and try again.')]) })"
     data-photos="{{ $photoUrls->toJson() }}" data-seconds="{{ $screen['seconds'] }}" data-pinned="{{ $screen['nav'] ? 1 : 0 }}" data-party="{{ $party['kind'] ?? '' }}"
     x-on:pointerdown="touched()">

    {{-- Photos behind everything, one fading into the next (resources/js/app.js, familyScreen); without photos a quiet evening sky --}}
    <div wire:ignore class="fixed inset-0 -z-20 overflow-hidden" style="background: radial-gradient(90% 80% at 8% 0%, #2b3566 0%, transparent 60%), radial-gradient(80% 90% at 100% 100%, #43264f 0%, transparent 55%), #0a0c14" aria-hidden="true">
        <div x-ref="photoA" class="absolute inset-0 bg-cover bg-center opacity-0 transition-opacity duration-[1500ms]"></div>
        <div x-ref="photoB" class="absolute inset-0 bg-cover bg-center opacity-0 transition-opacity duration-[1500ms]"></div>
    </div>
    @if ($photoUrls->isNotEmpty())
        {{-- Darker at the top and bottom, where text stands on the photo itself. --}}
        <div class="fixed inset-0 -z-10" style="background: linear-gradient(to bottom, rgba(0,0,0,.45), transparent 35%, transparent 65%, rgba(0,0,0,.5)), rgba(0,0,0,{{ $screen['dim'] / 100 }})" aria-hidden="true"></div>
    @endif

    <header class="flex shrink-0 flex-wrap items-end justify-between gap-x-8 gap-y-3 pb-5">
        <div class="min-w-0">
            <p class="font-semibold leading-none tracking-tight" style="font-size: clamp(1.9rem, 4.2vw, 3.25rem)">{{ $today->translatedFormat('l') }}</p>
            <p class="mt-1.5 text-lg text-white/70 sm:text-xl">{{ $today->translatedFormat('j. F Y') }}</p>
        </div>
        <div class="ms-auto flex items-end gap-6 lg:gap-10">
            @if (! empty($extras['weather']))
                <div class="flex items-end gap-5" role="group" aria-label="{{ __('Weather') }}">
                    @foreach ($extras['weather'] as $row)
                        <div wire:key="weather-{{ $loop->index }}" @class(['text-center', 'max-md:hidden' => $loop->index === 1, 'max-lg:hidden' => $loop->index > 1])>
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
            <div class="flex w-full flex-wrap gap-2.5">
                @if ($party)
                    <p wire:key="party" class="rounded-full bg-gradient-to-r from-amber-300 to-rose-300 px-5 py-2 text-lg font-semibold text-gray-950">{{ $party['kind'] === 'birthday' ? '🎂' : '🎆' }} {{ $party['text'] }}</p>
                @endif
                @if (! empty($extras['note']))
                    <p wire:key="note" class="min-w-0 rounded-3xl border border-amber-200/30 bg-amber-200/15 px-5 py-2 text-lg text-amber-50 backdrop-blur-xl">📌 <span class="whitespace-pre-line">{{ $extras['note'] }}</span></p>
                @endif
                @if (! empty($extras['trip']))
                    <p wire:key="trip" class="rounded-full border border-white/10 bg-white/10 px-5 py-2 text-lg backdrop-blur-xl">✈️ {{ $extras['trip']['days'] === 0 ? __(':trip has begun', ['trip' => $extras['trip']['title']]) : trans_choice(':count day until :trip|:count days until :trip', $extras['trip']['days'], ['trip' => $extras['trip']['title']]) }}</p>
                @endif
            </div>
        @endif
    </header>

    @if ($board)
        {{-- The cards bring their own light and dark colours, so they stand on a surface of the same. --}}
        <section wire:key="view-{{ $view }}" class="min-h-0 flex-1 overflow-y-auto rounded-[1.75rem] bg-gray-100/95 p-4 text-gray-900 sm:p-6 dark:bg-gray-950/80 dark:text-gray-100">
            <livewire:smart-home.dashboard :dashboard-id="$board->id" :wall="true" wire:key="kiosk-board-{{ $board->id }}" />
        </section>
    @elseif ($view === 'week')
        <div wire:key="view-week" class="grid min-h-0 flex-1 gap-4 md:auto-rows-fr md:grid-cols-2 lg:grid-cols-4">
            @for ($offset = 0; $offset < 7; $offset++)
                @php($day = $today->copy()->addDays($offset))
                <section wire:key="day-{{ $day->toDateString() }}" @class(['flex min-h-0 flex-col p-5', $card, 'lg:row-span-2 ring-1 ring-indigo-300/40' => $offset === 0])>
                    <h2 class="flex shrink-0 items-baseline justify-between gap-2 pb-2 text-xl font-semibold tracking-tight">{{ FamilyScreen::day($day) }} <span class="text-base font-normal text-white/60">{{ $day->translatedFormat('j. M') }}</span></h2>
                    <div class="e11-roll min-h-0 flex-1" x-roll>
                        @forelse ($week[$day->toDateString()] ?? [] as $event)
                            <p class="flex gap-3 py-1.5 text-base leading-snug sm:text-lg"><span class="w-12 shrink-0 tabular-nums text-indigo-200">{{ $event['time'] ?? '' }}</span><span class="min-w-0">{{ $event['title'] }}</span></p>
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
        <div wire:key="view-home" @class(['grid min-h-0 flex-1 gap-4 lg:gap-5 md:grid-cols-2', 'md:max-lg:grid-rows-[1.2fr_1fr] lg:grid-cols-[1.15fr_1fr_0.9fr]' => $middle !== [], 'lg:grid-cols-[1.3fr_1fr]' => $middle === []])>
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
                <div class="flex min-h-0 flex-col gap-4 md:max-lg:order-last md:max-lg:col-span-2 md:max-lg:flex-row lg:gap-5">
                    @foreach ($middle as $panel)
                        {{-- The first one takes the room, the others only what they need. --}}
                        <section wire:key="extra-{{ $panel }}" @class(['flex min-h-0 min-w-0 flex-col p-5 sm:p-6 md:max-lg:flex-1', $card, 'lg:flex-1' => $loop->first, 'lg:max-h-[42%] lg:shrink-0' => ! $loop->first])>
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

    {{-- Bottom: speak, and the bar that comes with a tap --}}
    <div class="pointer-events-none fixed inset-x-0 bottom-0 z-20 px-4 *:pointer-events-auto" style="padding-bottom: calc(env(safe-area-inset-bottom, 0px) + 1.1rem)">
        <nav x-show="nav" x-cloak x-transition:enter="transition duration-300 ease-out" x-transition:enter-start="translate-y-4 opacity-0" x-transition:leave="transition duration-200" x-transition:leave-end="translate-y-4 opacity-0" class="mx-auto mb-3 flex w-max max-w-full gap-1 overflow-x-auto rounded-[1.4rem] border border-white/15 bg-gray-900/85 p-1.5 shadow-2xl backdrop-blur-2xl" aria-label="{{ __('Views') }}">
            @foreach ($views as $key => $label)
                <button type="button" wire:key="go-{{ $key }}" wire:click="$set('view', '{{ $key }}')" aria-current="{{ $view === $key ? 'page' : 'false' }}" @class(['min-h-12 shrink-0 whitespace-nowrap rounded-2xl px-4.5 text-base font-medium transition active:scale-[0.97]', 'bg-white text-gray-950' => $view === $key, 'text-white/85 hover:bg-white/10' => $view !== $key])>{{ $label }}</button>
            @endforeach
            <button type="button" wire:click="openSettings" class="flex min-h-12 w-12 shrink-0 items-center justify-center rounded-2xl text-white/85 hover:bg-white/10" aria-label="{{ __('Set up the family screen') }}"><x-icon name="cog-6-tooth" class="h-6 w-6" /></button>
            <a href="{{ route('dashboard') }}" class="flex min-h-12 w-12 shrink-0 items-center justify-center rounded-2xl text-white/85 hover:bg-white/10" aria-label="{{ __('Exit') }}"><x-icon name="x-mark" class="h-6 w-6" /></a>
        </nav>
        <div class="mx-auto flex w-max max-w-full items-center justify-center gap-3">
            <button type="button" x-on:click="speak('event')" class="{{ $dock }} flex min-h-14 items-center gap-3 rounded-full ps-2 pe-6 text-lg font-medium"><span class="flex h-10 w-10 items-center justify-center rounded-full bg-indigo-500"><x-icon name="microphone" class="h-5.5 w-5.5" /></span> {{ __('Appointment') }}</button>
            <button type="button" x-on:click="speak('shopping')" class="{{ $dock }} flex min-h-14 items-center gap-3 rounded-full ps-2 pe-6 text-lg font-medium"><span class="flex h-10 w-10 items-center justify-center rounded-full bg-emerald-600"><x-icon name="microphone" class="h-5.5 w-5.5" /></span> {{ __('Shopping run') }}</button>
            <button type="button" x-on:pointerdown.stop x-on:click="nav ? hideBar() : touched()" class="{{ $dock }} flex h-14 w-14 shrink-0 items-center justify-center rounded-full" x-bind:aria-expanded="nav" aria-label="{{ __('Views') }}"><x-icon name="squares-2x2" class="h-6 w-6" /></button>
        </div>
    </div>

    {{-- Listening and what was understood; nothing in here comes from the server's rendering --}}
    <div wire:ignore>
        <div x-show="mode !== ''" x-cloak x-transition.opacity class="fixed inset-0 z-30 flex items-center justify-center bg-black/75 p-4" x-on:click.self="close()" x-on:keydown.escape.window="close()">
            <div role="dialog" aria-modal="true" x-bind:aria-label="mode === 'event' ? @js(__('Appointment')) : @js(__('Shopping run'))" class="w-full max-w-xl rounded-3xl bg-gray-900 p-6 text-center shadow-2xl ring-1 ring-white/10">
                <template x-if="! done">
                    <div class="space-y-5">
                        <button type="button" x-on:click="listening ? stop() : listen()" x-show="canListen" class="mx-auto flex h-24 w-24 items-center justify-center rounded-full text-white transition" x-bind:class="listening ? 'animate-pulse bg-red-600' : 'bg-indigo-600'" x-bind:aria-label="listening ? @js(__('Stop')) : @js(__('Speak'))"><x-icon name="microphone" class="h-12 w-12" /></button>
                        <p class="text-lg text-gray-300" x-text="listening ? @js(__('I am listening …')) : (mode === 'event' ? @js(__('e.g. “Dentist on Thursday at 10:30”')) : @js(__('e.g. “2 litres of milk, bread and eggs”')))"></p>
                        <input type="text" x-ref="spoken" x-model="text" x-on:input.debounce.500ms="understand()" x-on:keydown.enter.prevent="confirm()" autocomplete="off" aria-label="{{ __('What was said') }}" class="w-full rounded-2xl border-gray-600 bg-gray-800 px-4 py-3 text-center text-xl text-white">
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
                </template>
                <template x-if="done">
                    <div class="space-y-5" role="status">
                        <p class="text-5xl" aria-hidden="true">✅</p>
                        <p class="text-xl text-white" x-text="done.message"></p>
                        <div class="flex gap-3">
                            <button type="button" x-show="done.undo.ids.length" x-on:click="takeBack()" class="{{ $button }} flex-1 bg-white/10 text-gray-100">{{ __('Undo') }}</button>
                            <button type="button" x-on:click="speak(mode)" class="{{ $button }} flex-1 bg-white/10 text-gray-100">{{ __('Another entry') }}</button>
                            <button type="button" x-on:click="close()" class="{{ $button }} flex-1 bg-indigo-600 text-white">{{ __('Close') }}</button>
                        </div>
                    </div>
                </template>
            </div>
        </div>
    </div>

    @if ($showSettings)
        @include('kiosk.partials.settings')
    @endif
</div>
