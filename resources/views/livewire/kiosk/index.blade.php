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
     * @var array{panels: list<string>, note: string, photos: bool, seconds: int, dim: int, nav: bool}
     */
    public array $settings = ['panels' => [], 'note' => '', 'photos' => true, 'seconds' => 60, 'dim' => 50, 'nav' => false];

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
            return ['agenda' => [], 'week' => [], 'shopping' => collect(), 'today' => $today, 'extras' => [], 'boards' => collect(), 'board' => null, 'images' => collect(), 'screen' => $this->settings, 'panels' => []];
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
        ];
    }
}; ?>

@php
    $photoUrls = $screen['photos'] ? $images->map(fn ($image) => route('kiosk.image', $image->id))->values() : collect();
    $card = $photoUrls->isNotEmpty() ? 'bg-black/45 backdrop-blur-sm' : 'bg-white/5';
    $views = collect(['home' => '👪 '.__('Family'), 'week' => '🗓️ '.__('Week'), 'shopping' => '🛒 '.__('Shopping run')])
        ->union($boards->mapWithKeys(fn ($item) => ['board-'.$item->id => ($item->icon ?: '💡').' '.$item->name]));
    $button = 'inline-flex min-h-12 items-center justify-center gap-2 rounded-2xl px-5 text-base font-medium sm:text-lg';
@endphp

<div wire:poll.visible.60s class="relative isolate min-h-screen bg-gray-950 p-6 text-gray-100 sm:p-8"
     style="padding-top: calc(env(safe-area-inset-top, 0px) + 1.5rem); padding-left: calc(env(safe-area-inset-left, 0px) + 1.5rem); padding-right: calc(env(safe-area-inset-right, 0px) + 1.5rem); padding-bottom: calc(env(safe-area-inset-bottom, 0px) + 7rem)"
     x-data="familyScreen({ texts: @js(['unheard' => __('Nothing was understood. Please try again or type it.'), 'blocked' => __('The microphone is not allowed here. You can type it, or use the microphone of the keyboard.'), 'failed' => __('Not saved. Please check the connection and try again.')]) })"
     data-photos="{{ $photoUrls->toJson() }}" data-seconds="{{ $screen['seconds'] }}" data-pinned="{{ $screen['nav'] ? 1 : 0 }}"
     x-on:pointerdown="touched()">

    {{-- Photos behind everything, one fading into the next (resources/js/app.js, familyScreen) --}}
    <div wire:ignore class="fixed inset-0 -z-20 overflow-hidden bg-gray-950" aria-hidden="true">
        <div x-ref="photoA" class="absolute inset-0 bg-cover bg-center opacity-0 transition-opacity duration-[1500ms]"></div>
        <div x-ref="photoB" class="absolute inset-0 bg-cover bg-center opacity-0 transition-opacity duration-[1500ms]"></div>
    </div>
    @if ($photoUrls->isNotEmpty())
        <div class="fixed inset-0 -z-10 bg-black" style="opacity: {{ $screen['dim'] / 100 }}" aria-hidden="true"></div>
    @endif

    <header class="flex flex-wrap items-end justify-between gap-4 border-b border-white/10 pb-5">
        <div>
            <p class="text-lg font-medium text-indigo-300 sm:text-2xl">{{ $today->translatedFormat('l') }}</p>
            <p class="text-sm text-gray-300 sm:text-lg">{{ $today->translatedFormat('j. F Y') }}</p>
        </div>
        <p class="font-semibold tabular-nums text-white" style="font-size: clamp(2.75rem, 10vw, 6rem); line-height: 1" x-text="now">–</p>
    </header>

    @if ($board)
        {{-- The cards bring their own light and dark colours, so they stand on a surface of the same. --}}
        <section wire:key="view-{{ $view }}" class="mt-6 rounded-3xl bg-gray-100/95 p-4 text-gray-900 sm:p-5 dark:bg-gray-950/80 dark:text-gray-100">
            <livewire:smart-home.dashboard :dashboard-id="$board->id" :wall="true" wire:key="kiosk-board-{{ $board->id }}" />
        </section>
    @elseif ($view === 'week')
        <div wire:key="view-week" class="mt-6 grid gap-4 md:grid-cols-2 xl:grid-cols-3">
            @for ($offset = 0; $offset < 7; $offset++)
                @php($day = $today->copy()->addDays($offset))
                <section wire:key="day-{{ $day->toDateString() }}" class="rounded-2xl p-4 sm:p-5 {{ $card }}">
                    <h2 class="mb-2 text-lg font-semibold text-indigo-200 sm:text-xl">{{ FamilyScreen::day($day) }} <span class="font-normal text-gray-300">{{ $day->translatedFormat('j. M') }}</span></h2>
                    @forelse ($week[$day->toDateString()] ?? [] as $event)
                        <p class="flex gap-3 py-1 text-base sm:text-lg"><span class="w-14 shrink-0 text-right tabular-nums text-indigo-300">{{ $event['time'] ?? '–' }}</span><span>{{ $event['title'] }}</span></p>
                    @empty
                        <p class="text-gray-400">{{ __('Nothing planned') }}</p>
                    @endforelse
                </section>
            @endfor
        </div>
    @elseif ($view === 'shopping')
        <section wire:key="view-shopping" class="mt-6 rounded-2xl p-4 sm:p-6 {{ $card }}">
            <h2 class="mb-4 text-xl font-semibold text-gray-100 sm:text-2xl">🛒 {{ __('Shopping List') }} <span class="font-normal text-gray-300">{{ $shopping->count() }}</span></h2>
            <div class="grid gap-x-8 sm:grid-cols-2 xl:grid-cols-3">
                @forelse ($shopping as $entry)
                    <button type="button" wire:key="tick-{{ $entry->id }}" wire:click="tick({{ $entry->id }})" class="flex min-h-14 items-center gap-3 border-b border-white/10 text-start text-lg sm:text-xl" aria-label="{{ __('Tick off :item', ['item' => $entry->label]) }}">
                        <span class="h-7 w-7 shrink-0 rounded-full border-2 border-gray-400" aria-hidden="true"></span>
                        <span class="min-w-0 flex-1">{{ $entry->label }}@if ($entry->quantity)<span class="text-gray-300"> · {{ $entry->quantity }}</span>@endif</span>
                    </button>
                @empty
                    <p class="py-6 text-lg text-gray-300 sm:text-xl">{{ __('The shopping list is empty.') }}</p>
                @endforelse
            </div>
        </section>
    @else
        <div wire:key="view-home" class="mt-6 grid gap-6 lg:grid-cols-5">
            {{-- Agenda --}}
            <div class="space-y-6 lg:col-span-3">
                <section>
                    <h2 class="mb-4 text-xl font-semibold text-gray-200 sm:text-2xl">📅 {{ __('Today') }}</h2>
                    @forelse ($agenda as $event)
                        <div wire:key="ev-{{ $loop->index }}" class="mb-2 flex items-baseline gap-3 rounded-2xl px-4 py-3 sm:gap-4 sm:px-5 sm:py-4 {{ $card }}">
                            <span class="w-16 shrink-0 text-right text-lg font-semibold tabular-nums text-indigo-300 sm:w-20 sm:text-2xl">{{ $event['time'] ?? '–' }}</span>
                            <span @class(['text-lg sm:text-2xl', 'text-gray-100' => ! ($event['overdue'] ?? false), 'text-rose-300' => $event['overdue'] ?? false])>{{ $event['title'] }}</span>
                        </div>
                    @empty
                        <p class="rounded-2xl px-5 py-8 text-center text-lg text-gray-300 sm:text-2xl {{ $card }}">{{ __('Nothing scheduled today. Enjoy the day!') }}</p>
                    @endforelse
                </section>
                @include('kiosk.partials.extras', ['only' => ['upcoming', 'meals']])
            </div>

            <div class="space-y-6 lg:col-span-2">
                @include('kiosk.partials.extras', ['only' => ['note', 'weather', 'trip']])
                {{-- Shopping list --}}
                <section>
                    <h2 class="mb-4 text-xl font-semibold text-gray-200 sm:text-2xl">🛒 {{ __('Shopping List') }}</h2>
                    <div class="rounded-2xl p-4 sm:p-5 {{ $card }}">
                        @forelse ($shopping as $entry)
                            <div wire:key="sh-{{ $entry->id }}" class="flex items-baseline gap-3 py-1.5 text-lg sm:text-xl">
                                <span class="text-gray-400">○</span>
                                <span class="text-gray-100">{{ $entry->label }}</span>
                                @if ($entry->quantity)<span class="text-gray-300">· {{ $entry->quantity }}</span>@endif
                            </div>
                        @empty
                            <p class="py-6 text-center text-lg text-gray-300 sm:text-xl">{{ __('The shopping list is empty.') }}</p>
                        @endforelse
                    </div>
                </section>
                @include('kiosk.partials.extras', ['only' => ['birthdays']])
            </div>
        </div>
    @endif

    {{-- Bottom: speak, and the bar that comes with a tap --}}
    <div class="fixed inset-x-0 bottom-0 z-20 px-4" style="padding-bottom: calc(env(safe-area-inset-bottom, 0px) + 1rem)">
        <nav x-show="nav" x-cloak x-transition.opacity.duration.200ms class="mx-auto mb-3 flex w-max max-w-full gap-1 overflow-x-auto rounded-2xl bg-gray-800/95 p-1.5 shadow-xl ring-1 ring-white/10" aria-label="{{ __('Views') }}">
            @foreach ($views as $key => $label)
                <button type="button" wire:key="go-{{ $key }}" wire:click="$set('view', '{{ $key }}')" aria-current="{{ $view === $key ? 'page' : 'false' }}" @class(['min-h-12 shrink-0 whitespace-nowrap rounded-xl px-4 text-base font-medium', 'bg-indigo-600 text-white' => $view === $key, 'text-gray-200 hover:bg-white/10' => $view !== $key])>{{ $label }}</button>
            @endforeach
            <button type="button" wire:click="openSettings" class="flex min-h-12 w-12 shrink-0 items-center justify-center rounded-xl text-gray-200 hover:bg-white/10" aria-label="{{ __('Set up the family screen') }}"><x-icon name="cog-6-tooth" class="h-6 w-6" /></button>
            <a href="{{ route('dashboard') }}" class="flex min-h-12 w-12 shrink-0 items-center justify-center rounded-xl text-gray-200 hover:bg-white/10" aria-label="{{ __('Exit') }}"><x-icon name="x-mark" class="h-6 w-6" /></a>
        </nav>
        <div class="mx-auto flex max-w-xl items-center justify-center gap-3">
            <button type="button" x-on:click="speak('event')" class="{{ $button }} flex-1 bg-indigo-600 text-white shadow-lg hover:bg-indigo-500"><x-icon name="microphone" class="h-6 w-6" /> {{ __('Appointment') }}</button>
            <button type="button" x-on:click="speak('shopping')" class="{{ $button }} flex-1 bg-emerald-700 text-white shadow-lg hover:bg-emerald-600"><x-icon name="microphone" class="h-6 w-6" /> {{ __('Shopping run') }}</button>
            <button type="button" x-on:pointerdown.stop x-on:click="nav ? hideBar() : touched()" class="flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl bg-gray-800/90 text-gray-200 shadow-lg ring-1 ring-white/10 hover:bg-gray-700" x-bind:aria-expanded="nav" aria-label="{{ __('Views') }}"><x-icon name="squares-2x2" class="h-6 w-6" /></button>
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
