<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\RealEstate;
use App\Models\RealEstatePhoto;
use App\Support\Editing\OverwriteGuard;
use App\Support\RealEstate\EstatePhotos;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

/**
 * The picture folder of a property: before, building site, pipes, finished.
 */
new class extends Component
{
    use InteractsWithHousehold;
    use WithFileUploads;

    #[Locked]
    public int $realEstateId;

    #[Url(as: 'pictures', except: 'all')]
    public string $view = 'all';

    #[Url(as: 'flat', except: 0)]
    public int $unit = 0;

    public bool $adding = false;

    /**
     * Applies to all pictures that are added next.
     *
     * @var array<string, mixed>
     */
    public array $target = ['section' => RealEstatePhoto::BEFORE, 'unit_id' => '', 'room' => '', 'note' => ''];

    public $upload = null;

    /**
     * Picture that is open, with its details.
     */
    public ?int $openId = null;

    /**
     * @var array<string, mixed>
     */
    public array $details = [];

    public bool $choosing = false;

    /**
     * @var array<int, int|string>
     */
    public array $chosen = [];

    /**
     * @var array<string, mixed>
     */
    public array $change = ['section' => '', 'unit_id' => '', 'room' => ''];

    public function mount(int $realEstateId): void
    {
        $this->resolveHousehold();
        $this->realEstateId = $realEstateId;
        $this->view = in_array($this->view, $this->views(), true) ? $this->view : 'all';
    }

    /**
     * @return list<string>
     */
    private function views(): array
    {
        return ['all', ...RealEstatePhoto::SECTIONS, 'compare', 'starred'];
    }

    private function estate(): RealEstate
    {
        return RealEstate::query()->visibleTo(Auth::user(), (int) $this->householdId)->findOrFail($this->realEstateId);
    }

    private function photo(int $id): RealEstatePhoto
    {
        return $this->estate()->photos()->findOrFail($id);
    }

    // ── Adding ───────────────────────────────────────────────────────────

    public function startAdding(): void
    {
        $this->resetValidation();
        $this->target['section'] = in_array($this->view, RealEstatePhoto::SECTIONS, true) ? $this->view : $this->target['section'];
        $this->target['unit_id'] = $this->unit ?: '';
        $this->adding = true;
    }

    public function stopAdding(): void
    {
        $this->reset('adding', 'upload');
    }

    /**
     * Called after each upload, so many pictures arrive one by one.
     */
    public function store(): bool
    {
        $realEstate = $this->estate();
        $this->validate(['upload' => ['required', 'image', 'max:'.EstatePhotos::MAX_KILOBYTES]] + EstatePhotos::rules($realEstate, 'target.'), attributes: ['upload' => __('Picture')]);
        EstatePhotos::store($realEstate, $this->upload, $this->target, Auth::user(), 'upload');
        $this->reset('upload');

        return true;
    }

    public function added(int $count): void
    {
        if ($count > 0) {
            $this->adding = $this->getErrorBag()->isNotEmpty();
            $this->dispatch('toast', message: trans_choice(':count picture saved.|:count pictures saved.', $count, ['count' => $count]));
        }
    }

    // ── One picture ──────────────────────────────────────────────────────

    public function open(int $id): void
    {
        $photo = $this->photo($id);
        $this->resetValidation();
        $this->openId = $photo->id;
        OverwriteGuard::opened($this->getId(), $photo);
        $this->details = ['section' => $photo->section, 'unit_id' => $photo->unit_id ?? '', 'room' => (string) $photo->room, 'note' => (string) $photo->note, 'taken_on' => (string) $photo->taken_on?->toDateString()];
    }

    public function close(): void
    {
        $this->reset('openId', 'details');
    }

    public function save(): void
    {
        $this->validate(EstatePhotos::rules($this->estate(), 'details.'));
        $this->photo((int) $this->openId)->update(EstatePhotos::clean($this->details));
        $this->close();
        $this->dispatch('toast', message: __('Saved.'));
    }

    public function toggleStar(int $id): void
    {
        $photo = $this->photo($id);
        $photo->update(['starred' => ! $photo->starred]);
    }

    public function toggleCover(int $id): void
    {
        EstatePhotos::toggleCover($this->photo($id));
    }

    public function delete(int $id): void
    {
        $this->photo($id)->delete();
        $this->close();
        $this->dispatch('toast', message: __('Picture deleted.'));
    }

    // ── Several pictures ─────────────────────────────────────────────────

    public function toggleChoosing(): void
    {
        $this->choosing = ! $this->choosing;
        $this->reset('chosen', 'change');
    }

    /**
     * @return Collection<int, RealEstatePhoto>
     */
    private function chosenPhotos(): Collection
    {
        return $this->estate()->photos()->whereIn('id', array_map('intval', $this->chosen))->get();
    }

    /**
     * Only what is filled in changes.
     */
    public function changeChosen(): void
    {
        $data = $this->validate([
            'chosen' => ['required', 'array'],
            'change.section' => ['nullable', Rule::in(RealEstatePhoto::SECTIONS)],
            'change.unit_id' => ['nullable', 'integer', Rule::exists('real_estate_units', 'id')->where('real_estate_id', $this->realEstateId)],
            'change.room' => ['nullable', 'string', 'max:80'],
        ], ['chosen.required' => __('Choose at least one picture.')]);
        $photos = $this->chosenPhotos();
        $change = array_filter(array_map(fn ($value) => is_string($value) ? trim($value) : $value, $data['change']));
        $photos->each(fn (RealEstatePhoto $photo) => $photo->update($change));
        $this->toggleChoosing();
        $this->dispatch('toast', message: __('Saved.'));
    }

    public function starChosen(): void
    {
        $this->chosenPhotos()->each(fn (RealEstatePhoto $photo) => $photo->update(['starred' => true]));
        $this->toggleChoosing();
    }

    public function deleteChosen(): void
    {
        $photos = $this->chosenPhotos();
        $photos->each(fn (RealEstatePhoto $photo) => $photo->delete());
        $this->toggleChoosing();
        $this->dispatch('toast', message: trans_choice(':count picture deleted.|:count pictures deleted.', $photos->count(), ['count' => $photos->count()]));
    }

    public function with(): array
    {
        $realEstate = $this->estate()->load('photos.unit', 'units');
        $unit = $realEstate->units->contains('id', $this->unit) ? $this->unit : null;
        $groups = $this->view === 'compare' ? [] : EstatePhotos::groups($realEstate, $this->view, $unit);
        $order = collect($this->view === 'compare' ? EstatePhotos::comparisons($realEstate, $unit) : $groups)->flatMap(fn (array $group) => isset($group['photos']) ? $group['photos'] : $group['before']->concat($group['after']))->pluck('id')->values();
        $position = $this->openId ? $order->search($this->openId) : false;

        return [
            'realEstate' => $realEstate,
            'counts' => EstatePhotos::counts($realEstate, $unit),
            'groups' => $groups,
            'comparisons' => $this->view === 'compare' ? EstatePhotos::comparisons($realEstate, $unit) : [],
            'rooms' => EstatePhotos::rooms($realEstate),
            'current' => $this->openId ? $realEstate->photos->firstWhere('id', $this->openId) : null,
            'previous' => $position !== false && $position > 0 ? $order[$position - 1] : null,
            'next' => $position !== false ? $order->get($position + 1) : null,
            'megabytes' => round($realEstate->photos->sum('size') / 1048576, 1),
        ];
    }
}; ?>

@php
    $field = 'mt-1 block min-h-10 w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200';
    $button = 'inline-flex min-h-10 items-center rounded-lg px-3 text-sm font-medium text-gray-700 ring-1 ring-gray-300 hover:bg-gray-50 dark:text-gray-200 dark:ring-gray-600 dark:hover:bg-gray-700';
    $sections = \App\Models\RealEstatePhoto::sectionLabels();
    $chips = ['all' => __('All pictures')] + $sections + ['compare' => __('Before and after'), 'starred' => '★ '.__('For the ad')];
    $url = fn ($photo, array $query = []) => route('real-estate.photo', ['realEstate' => $realEstate->id, 'photo' => $photo->id] + $query);
@endphp

<div class="space-y-4">
    <datalist id="photo-rooms">@foreach ($rooms as $room)<option value="{{ $room }}"></option>@endforeach</datalist>

    <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-sm text-gray-600 dark:text-gray-400">{{ $counts['all'] === 0 ? __('Keep pictures from before, during and after the work in one place.') : trans_choice(':count picture|:count pictures', $counts['all'], ['count' => $counts['all']]).' · '.number_format($megabytes, 1, ',', '.').' MB' }}</p>
        <div class="flex flex-wrap gap-2">
            @if ($counts['all'] > 0)<button type="button" wire:click="toggleChoosing" class="{{ $button }}">{{ $choosing ? __('Cancel') : __('Choose several') }}</button>@endif
            @unless ($choosing)<x-primary-button type="button" wire:click="startAdding" class="min-h-10">{{ __('Add pictures') }}</x-primary-button>@endunless
        </div>
    </div>

    @if ($counts['all'] > 0)
        <div class="flex flex-wrap gap-2" role="group" aria-label="{{ __('Show') }}">
            @foreach ($chips as $key => $label)
                @if (in_array($key, ['all', 'pipes'], true) || $counts[$key] > 0 || $view === $key)
                    <button type="button" wire:click="$set('view', '{{ $key }}')" aria-pressed="{{ $view === $key ? 'true' : 'false' }}" @class(['min-h-10 rounded-full px-3.5 text-sm font-medium', 'bg-indigo-600 text-white' => $view === $key, 'bg-white text-gray-700 ring-1 ring-gray-300 hover:bg-gray-50 dark:bg-gray-800 dark:text-gray-200 dark:ring-gray-600 dark:hover:bg-gray-700' => $view !== $key])>{{ $label }} <span class="opacity-75">{{ $counts[$key] }}</span></button>
                @endif
            @endforeach
            @if ($realEstate->units->isNotEmpty())
                <select wire:model.live.number="unit" aria-label="{{ __('Flat') }}" class="min-h-10 max-w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200"><option value="0">{{ __('All flats') }}</option>@foreach ($realEstate->units as $option)<option value="{{ $option->id }}">{{ $option->name }}</option>@endforeach</select>
            @endif
        </div>
    @endif

    @if ($choosing)
        <div class="sticky top-16 z-20 space-y-3 rounded-2xl bg-white p-4 shadow-lg ring-1 ring-gray-200 lg:top-2 dark:bg-gray-800 dark:ring-gray-700">
            <p class="text-sm font-medium text-gray-900 dark:text-gray-100">{{ $chosen === [] ? __('Tap the pictures you want to change.') : trans_choice(':count picture chosen|:count pictures chosen', count($chosen), ['count' => count($chosen)]) }}</p>
            @if ($chosen !== [])
                <div class="grid gap-2 sm:grid-cols-3">
                    <select wire:model="change.section" aria-label="{{ __('Section') }}" class="{{ $field }}"><option value="">{{ __('Keep the section') }}</option>@foreach ($sections as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
                    @if ($realEstate->units->isNotEmpty())<select wire:model="change.unit_id" aria-label="{{ __('Flat') }}" class="{{ $field }}"><option value="">{{ __('Keep the flat') }}</option>@foreach ($realEstate->units as $option)<option value="{{ $option->id }}">{{ $option->name }}</option>@endforeach</select>@endif
                    <input type="text" wire:model="change.room" list="photo-rooms" placeholder="{{ __('Room (unchanged)') }}" aria-label="{{ __('Room') }}" class="{{ $field }}">
                </div>
                <x-input-error :messages="array_merge($errors->get('change.section'), $errors->get('change.unit_id'), $errors->get('change.room'))" />
                <div class="flex flex-wrap gap-2">
                    <x-primary-button type="button" wire:click="changeChosen" class="min-h-10">{{ __('Apply') }}</x-primary-button>
                    <button type="button" wire:click="starChosen" class="{{ $button }}">★ {{ __('For the ad') }}</button>
                    <button type="button" wire:click="deleteChosen" wire:confirm="{{ __('Delete the chosen pictures?') }}" class="inline-flex min-h-10 items-center rounded-lg px-3 text-sm font-medium text-red-700 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-950/40">{{ __('Delete') }}</button>
                </div>
            @endif
        </div>
    @endif

    @if ($counts['all'] === 0)
        <div class="rounded-2xl bg-white p-8 text-center shadow-xs dark:bg-gray-800">
            <p class="text-4xl" aria-hidden="true">📷</p>
            <p class="mx-auto mt-2 max-w-md text-gray-700 dark:text-gray-300">{{ __('Photograph pipes and cables before the wall is closed. Years later you still know where you may drill.') }}</p>
        </div>
    @endif

    @if ($view === 'pipes' && $counts['all'] > 0)<p class="text-sm text-gray-600 dark:text-gray-400">{{ $counts['pipes'] > 0 ? __('Look here before you drill. The pictures are sorted by room.') : __('Nothing here yet. Photograph pipes and cables before the wall is closed.') }}</p>@endif
    @if ($view === 'starred')
        <div class="flex flex-wrap items-center gap-3">
            <p class="text-sm text-gray-600 dark:text-gray-400">{{ $counts['starred'] > 0 ? __('These pictures are for your ad.') : __('Open a picture and choose “For the ad”.') }}</p>
            @if ($counts['starred'] > 0)<a href="{{ route('real-estate.photos-zip', ['realEstate' => $realEstate->id, 'view' => 'starred', 'unit' => $unit ?: null]) }}" class="{{ $button }}">{{ __('Download as ZIP') }}</a>@endif
        </div>
    @elseif (in_array($view, \App\Models\RealEstatePhoto::SECTIONS, true) && $counts[$view] > 0)
        <a href="{{ route('real-estate.photos-zip', ['realEstate' => $realEstate->id, 'view' => $view, 'unit' => $unit ?: null]) }}" class="{{ $button }}">{{ __('Download as ZIP') }}</a>
    @endif

    @foreach ($groups as $group)
        <section wire:key="group-{{ $view }}-{{ $loop->index }}" class="space-y-2">
            <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ $group['title'] }} <span class="text-sm font-normal text-gray-600 dark:text-gray-400">{{ count($group['photos']) }}</span></h3>
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">
                @foreach ($group['photos'] as $photo)
                    @if ($choosing)
                        <label wire:key="choose-{{ $photo->id }}" class="relative block cursor-pointer">
                            <input type="checkbox" wire:model.live="chosen" value="{{ $photo->id }}" class="peer absolute left-2 top-2 z-10 h-6 w-6 rounded-sm border-gray-300 text-indigo-600">
                            <img src="{{ $url($photo, ['small' => 1]) }}" alt="{{ $photo->place() ?: $sections[$photo->section] }}" loading="lazy" class="aspect-[4/3] w-full rounded-xl object-cover peer-checked:ring-4 peer-checked:ring-indigo-500">
                        </label>
                    @else
                        <figure wire:key="photo-{{ $photo->id }}" class="min-w-0">
                            <button type="button" wire:click="open({{ $photo->id }})" class="relative block w-full rounded-xl focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600" aria-label="{{ __('Open picture: :title', ['title' => $photo->place() ?: $sections[$photo->section]]) }}">
                                <img src="{{ $url($photo, ['small' => 1]) }}" alt="" loading="lazy" class="aspect-[4/3] w-full rounded-xl bg-gray-100 object-cover dark:bg-gray-700">
                                @if ($photo->starred || $photo->is_cover)<span class="absolute right-2 top-2 rounded-full bg-black/60 px-2 py-0.5 text-xs text-white">{{ implode(' · ', array_filter([$photo->is_cover ? __('Cover') : null, $photo->starred ? '★' : null])) }}</span>@endif
                            </button>
                            <figcaption class="mt-1 text-xs text-gray-600 dark:text-gray-400"><span class="block truncate">{{ implode(' · ', array_filter([$photo->taken_on?->format('d.m.Y'), $view === 'all' || $view === 'starred' ? $photo->place() : null])) }}</span>@if ($photo->note)<span class="line-clamp-2 break-words">{{ $photo->note }}</span>@endif</figcaption>
                        </figure>
                    @endif
                @endforeach
            </div>
        </section>
    @endforeach

    @foreach ($comparisons as $pair)
        <section wire:key="pair-{{ $loop->index }}" class="space-y-2 rounded-2xl bg-white p-4 shadow-xs dark:bg-gray-800">
            <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ $pair['title'] }}</h3>
            <div class="grid grid-cols-2 gap-3">
                @foreach (['before' => $sections['before'], 'after' => $sections['after']] as $side => $label)
                    <div class="space-y-2">
                        <p class="text-sm text-gray-600 dark:text-gray-400">{{ $label }}</p>
                        @foreach ($pair[$side] as $photo)<button type="button" wire:key="pair-photo-{{ $photo->id }}" wire:click="open({{ $photo->id }})" class="block w-full" aria-label="{{ __('Open picture: :title', ['title' => $pair['title']]) }}"><img src="{{ $url($photo, ['small' => 1]) }}" alt="" loading="lazy" class="aspect-[4/3] w-full rounded-xl object-cover"></button>@endforeach
                    </div>
                @endforeach
            </div>
        </section>
    @endforeach
    @if ($view === 'compare' && $comparisons === [])<p class="text-sm text-gray-600 dark:text-gray-400">{{ __('Give pictures from before and after the work the same room, then they stand side by side here.') }}</p>@endif

    @if ($adding)
        <x-sheet close="stopAdding" :label="__('Add pictures')" size="md" wire:key="photos-add">
            <x-slot:header><strong class="text-base text-gray-900 dark:text-gray-100">{{ __('Add pictures') }}</strong></x-slot:header>
            <div class="space-y-4" x-data="{
                total: 0, done: 0, busy: false, failed: false,
                async send(files) {
                    if (this.busy || files.length === 0) return;
                    this.total = files.length; this.done = 0; this.busy = true; this.failed = false;
                    for (const file of files) {
                        const uploaded = await new Promise((resolve) => $wire.upload('upload', file, () => resolve(true), () => resolve(false)));
                        const stored = uploaded && await $wire.store();
                        if (! stored) { this.failed = true; break; }
                        this.done++;
                    }
                    this.busy = false;
                    if (! this.failed) await $wire.added(this.done);
                },
            }">
                <fieldset>
                    <legend class="text-sm text-gray-700 dark:text-gray-300">{{ __('What do they show?') }}</legend>
                    <div class="mt-1 flex flex-wrap gap-2">
                        @foreach ($sections as $key => $label)
                            <label class="cursor-pointer"><input type="radio" wire:model="target.section" value="{{ $key }}" class="peer sr-only"><span class="inline-flex min-h-10 items-center rounded-full px-3.5 text-sm font-medium text-gray-700 ring-1 ring-gray-300 peer-checked:bg-indigo-600 peer-checked:text-white peer-checked:ring-indigo-600 peer-focus-visible:outline-2 peer-focus-visible:outline-offset-2 peer-focus-visible:outline-indigo-600 dark:text-gray-200 dark:ring-gray-600">{{ $label }}</span></label>
                        @endforeach
                    </div>
                </fieldset>
                <div class="grid gap-3 sm:grid-cols-2">
                    @if ($realEstate->units->isNotEmpty())<label class="block text-sm text-gray-700 dark:text-gray-300">{{ __('Flat') }}<select wire:model="target.unit_id" class="{{ $field }}"><option value="">{{ __('Whole building') }}</option>@foreach ($realEstate->units as $option)<option value="{{ $option->id }}">{{ $option->name }}</option>@endforeach</select><x-input-error :messages="$errors->get('target.unit_id')" /></label>@endif
                    <label class="block text-sm text-gray-700 dark:text-gray-300">{{ __('Room') }}<input type="text" wire:model="target.room" list="photo-rooms" class="{{ $field }}"><x-input-error :messages="$errors->get('target.room')" /></label>
                </div>
                <label class="block text-sm text-gray-700 dark:text-gray-300">{{ __('Note') }}<input type="text" wire:model="target.note" placeholder="{{ __('e.g. Water pipe 40 cm above the floor') }}" class="{{ $field }}"><x-input-error :messages="$errors->get('target.note')" /></label>
                <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('This applies to all pictures you choose now. The day comes from the picture.') }}</p>

                <label class="flex min-h-24 cursor-pointer flex-col items-center justify-center gap-1 rounded-xl border-2 border-dashed border-gray-300 p-4 text-center text-sm font-medium text-indigo-700 hover:bg-indigo-50/50 dark:border-gray-600 dark:text-indigo-300 dark:hover:bg-gray-700/50" x-on:dragover.prevent x-on:drop.prevent="send([...$event.dataTransfer.files])">
                    <span x-show="! busy">{{ __('Choose pictures') }}</span>
                    <span x-show="busy" x-cloak role="status" x-text="@js(__('Picture :number of :total')).replace(':number', Math.min(done + 1, total)).replace(':total', total)"></span>
                    <progress x-show="busy" x-cloak class="w-full" :max="total" :value="done" aria-hidden="true"></progress>
                    <input type="file" multiple accept="image/*" class="sr-only" x-bind:disabled="busy" x-on:change="send([...$event.target.files]); $event.target.value = ''">
                </label>
                <p x-show="failed" x-cloak role="alert" class="text-sm text-red-700 dark:text-red-400" x-text="@js(__(':done of :total pictures were saved, then one failed.')).replace(':done', done).replace(':total', total)"></p>
                <x-input-error :messages="$errors->get('upload')" />
            </div>
        </x-sheet>
    @endif

    @if ($current)
        <x-sheet close="close" :label="__('Picture')" wire:key="photo-open-{{ $current->id }}">
            <x-slot:header><span class="truncate font-medium text-gray-900 dark:text-gray-100">{{ $current->place() ?: $sections[$current->section] }}</span></x-slot:header>
            <div class="space-y-4">
                <div class="relative">
                    <a href="{{ $url($current) }}" target="_blank" rel="noopener"><img src="{{ $url($current) }}" alt="{{ $current->note ?: ($current->place() ?: $sections[$current->section]) }}" class="mx-auto max-h-[55dvh] rounded-xl object-contain"></a>
                    @if ($previous)<button type="button" wire:click="open({{ $previous }})" class="absolute left-2 top-1/2 flex h-11 w-11 -translate-y-1/2 items-center justify-center rounded-full bg-black/60 text-xl text-white" aria-label="{{ __('Previous picture') }}">‹</button>@endif
                    @if ($next)<button type="button" wire:click="open({{ $next }})" class="absolute right-2 top-1/2 flex h-11 w-11 -translate-y-1/2 items-center justify-center rounded-full bg-black/60 text-xl text-white" aria-label="{{ __('Next picture') }}">›</button>@endif
                </div>
                <div class="flex flex-wrap gap-2">
                    <button type="button" wire:click="toggleStar({{ $current->id }})" aria-pressed="{{ $current->starred ? 'true' : 'false' }}" class="{{ $button }}">{{ $current->starred ? '★' : '☆' }} {{ __('For the ad') }}</button>
                    <button type="button" wire:click="toggleCover({{ $current->id }})" aria-pressed="{{ $current->is_cover ? 'true' : 'false' }}" class="{{ $button }}">{{ $current->is_cover ? '✓ '.__('Cover') : __('Use as cover') }}</button>
                    <a href="{{ $url($current, ['download' => 1]) }}" class="{{ $button }}">{{ __('Download') }}</a>
                </div>
                <form wire:submit="save" id="photo-form" class="grid gap-3 sm:grid-cols-2">
                    <label class="block text-sm text-gray-700 dark:text-gray-300">{{ __('Section') }}<select wire:model="details.section" class="{{ $field }}">@foreach ($sections as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></label>
                    @if ($realEstate->units->isNotEmpty())<label class="block text-sm text-gray-700 dark:text-gray-300">{{ __('Flat') }}<select wire:model="details.unit_id" class="{{ $field }}"><option value="">{{ __('Whole building') }}</option>@foreach ($realEstate->units as $option)<option value="{{ $option->id }}">{{ $option->name }}</option>@endforeach</select></label>@endif
                    <label class="block text-sm text-gray-700 dark:text-gray-300">{{ __('Room') }}<input type="text" wire:model="details.room" list="photo-rooms" class="{{ $field }}"><x-input-error :messages="$errors->get('details.room')" /></label>
                    <label class="block text-sm text-gray-700 dark:text-gray-300">{{ __('Taken on') }}<input type="date" wire:model="details.taken_on" class="{{ $field }}"><x-input-error :messages="$errors->get('details.taken_on')" /></label>
                    <label class="block text-sm text-gray-700 sm:col-span-2 dark:text-gray-300">{{ __('Note') }}<textarea wire:model="details.note" rows="2" class="{{ $field }}"></textarea><x-input-error :messages="$errors->get('details.note')" /></label>
                </form>
            </div>
            <x-slot:footer>
                <x-primary-button type="submit" form="photo-form" class="min-h-10">{{ __('Save') }}</x-primary-button>
                <button type="button" wire:click="delete({{ $current->id }})" wire:confirm="{{ __('Delete this picture?') }}" class="ms-auto inline-flex min-h-10 items-center rounded-lg px-3 text-sm font-medium text-red-700 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-950/40">{{ __('Delete') }}</button>
            </x-slot:footer>
        </x-sheet>
    @endif
</div>
