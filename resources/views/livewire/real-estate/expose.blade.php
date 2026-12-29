<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\RealEstate;
use App\Support\Editing\OverwriteGuard;
use App\Support\Finance\AmountInput;
use App\Support\RealEstate\EstateExpose;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Texts, details and pictures of the exposé: for letting, for selling or for the bank.
 */
new class extends Component
{
    use InteractsWithHousehold;

    private const NUMBERS = ['price', 'utilities', 'deposit', 'energy_value'];

    #[Locked]
    public int $realEstateId;

    #[Url(as: 'for', except: 'rent')]
    public string $purpose = 'rent';

    /**
     * @var array<string, mixed>
     */
    public array $form = [];

    public function mount(int $realEstateId): void
    {
        $this->resolveHousehold();
        $this->realEstateId = $realEstateId;
        $this->fill(['purpose' => in_array($this->purpose, EstateExpose::PURPOSES, true) ? $this->purpose : EstateExpose::RENT]);
        $this->load();
    }

    public function choose(string $purpose): void
    {
        abort_unless(in_array($purpose, EstateExpose::PURPOSES, true), 404);
        $this->purpose = $purpose;
        $this->load();
    }

    private function estate(): RealEstate
    {
        return RealEstate::query()->visibleTo(Auth::user(), (int) $this->householdId)->findOrFail($this->realEstateId);
    }

    private function load(): void
    {
        $this->resetValidation();
        $this->form = EstateExpose::inputs($this->estate(), $this->purpose, Auth::user());
        OverwriteGuard::opened($this->getId(), $this->estate());
        $this->form['unit_id'] ??= '';

        foreach (self::NUMBERS as $key) {
            $this->form[$key] = $this->form[$key] === null ? '' : AmountInput::format((float) $this->form[$key]);
        }
    }

    public function updatedFormUnitId(): void
    {
        $unit = $this->estate()->units->firstWhere('id', (int) $this->form['unit_id']);

        if ($unit?->target_rent && $this->form['price'] === '') {
            $this->form['price'] = AmountInput::format($unit->target_rent);
        }
    }

    public function togglePhoto(int $id): void
    {
        $photos = array_map('intval', $this->form['photos']);

        if (in_array($id, $photos, true)) {
            $this->form['photos'] = array_values(array_diff($photos, [$id]));
        } elseif (count($photos) < EstateExpose::MAX_PHOTOS) {
            $this->form['photos'] = [...$photos, $id];
        } else {
            $this->dispatch('toast', message: __('At most :count pictures.', ['count' => EstateExpose::MAX_PHOTOS]));
        }
    }

    public function save(bool $open = false): void
    {
        $realEstate = $this->estate();
        $typed = $this->form;

        foreach (self::NUMBERS as $key) {
            $this->form[$key] = trim((string) $typed[$key]) === '' ? null : AmountInput::normalise((string) $typed[$key]);
        }

        try {
            $data = $this->validate(EstateExpose::rules($realEstate, 'form.'), attributes: ['form.price' => $this->purpose === 'rent' ? __('Cold rent') : __('Purchase price'), 'form.utilities' => __('Monthly utilities'), 'form.deposit' => __('Deposit'), 'form.energy_value' => __('Energy value'), 'form.contact_email' => __('Email')])['form'];
        } finally {
            $this->form = $typed;
        }

        EstateExpose::save($realEstate, $this->purpose, $data);
        $this->dispatch('toast', message: __('Saved.'));

        if ($open) {
            $this->redirectRoute('real-estate.expose-pdf', ['realEstate' => $this->realEstateId, 'purpose' => $this->purpose]);
        }
    }

    public function with(): array
    {
        $realEstate = $this->estate();
        $in = $this->form;

        foreach (self::NUMBERS as $key) {
            $in[$key] = trim((string) $in[$key]) === '' ? null : 1.0;
        }

        return [
            'realEstate' => $realEstate,
            'missing' => EstateExpose::missing($realEstate, $this->purpose, $in),
            'choices' => $realEstate->photos->sortByDesc('starred')->values(),
        ];
    }
}; ?>

@php
    $input = 'mt-1 block min-h-10 w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200';
    $label = 'block text-sm text-gray-700 dark:text-gray-300';
    $card = 'space-y-3 rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800';
    $heading = 'font-semibold text-gray-900 dark:text-gray-100';
    $bank = $purpose === 'bank';
    $rent = $purpose === 'rent';
    $texts = array_filter([
        'plan' => $bank ? [__('What you plan'), __('What do you want to buy or build, and why does it pay off?')] : null,
        'location' => [__('Where it is'), __('Shops, school, train, quiet or central')],
        'description' => [$rent ? __('The flat') : __('The property'), __('Rooms, light, condition, what has been renewed')],
        'equipment' => [__('Fittings'), __('Fitted kitchen, balcony, floors, cellar, parking')],
        'other' => [__('Anything else'), null],
    ]);
@endphp

<div class="space-y-5">
    <div class="flex gap-1 rounded-xl bg-gray-100 p-1 dark:bg-gray-800" role="group" aria-label="{{ __('Exposé') }}">
        @foreach (\App\Support\RealEstate\EstateExpose::purposeLabels() as $key => $title)<button type="button" wire:click="choose('{{ $key }}')" aria-pressed="{{ $purpose === $key ? 'true' : 'false' }}" @class(['min-h-10 flex-1 rounded-lg px-2 text-sm font-medium', 'bg-white text-gray-900 shadow-xs dark:bg-gray-700 dark:text-gray-100' => $purpose === $key, 'text-gray-600 hover:text-gray-900 dark:text-gray-400 dark:hover:text-gray-100' => $purpose !== $key])>{{ $title }}</button>@endforeach
    </div>

    @if ($missing !== [])
        <div class="rounded-2xl bg-amber-50 p-4 text-sm text-amber-900 dark:bg-amber-950/40 dark:text-amber-200">
            <p class="font-medium">{{ $bank ? __('Banks will ask for this:') : __('This is still missing. An ad has to state the energy figures if there is a certificate.') }}</p>
            <p class="mt-1">{{ implode(', ', $missing) }}</p>
        </div>
    @endif

    <form wire:submit="save" class="space-y-5" wire:key="expose-{{ $purpose }}">
        <section class="{{ $card }}">
            <h3 class="{{ $heading }}">{{ __('Main details') }}</h3>
            <div class="grid gap-3 sm:grid-cols-2">
                <label class="{{ $label }} sm:col-span-2">{{ __('Headline') }}<input type="text" wire:model="form.headline" placeholder="{{ __('e.g. Bright 3-room flat with balcony') }}" class="{{ $input }}"><x-input-error :messages="$errors->get('form.headline')" /></label>
                @if ($rent)
                    @if ($realEstate->units->isNotEmpty())<label class="{{ $label }}">{{ __('Flat') }}<select wire:model.live="form.unit_id" class="{{ $input }}"><option value="">{{ __('Whole building') }}</option>@foreach ($realEstate->units as $option)<option value="{{ $option->id }}">{{ $option->name }}</option>@endforeach</select></label>@endif
                    <label class="{{ $label }}">{{ __('Available from') }}<input type="date" wire:model="form.available_from" class="{{ $input }}"><x-input-error :messages="$errors->get('form.available_from')" /></label>
                @endif
                @unless ($bank)<label class="{{ $label }}">{{ $rent ? __('Cold rent') : __('Purchase price') }}<input type="text" inputmode="decimal" wire:model.blur="form.price" class="{{ $input }}"><x-input-error :messages="$errors->get('form.price')" /></label>@endunless
                @if ($rent)
                    <label class="{{ $label }}">{{ __('Monthly utilities') }}<input type="text" inputmode="decimal" wire:model="form.utilities" class="{{ $input }}"><x-input-error :messages="$errors->get('form.utilities')" /></label>
                    <label class="{{ $label }}">{{ __('Deposit') }}<input type="text" inputmode="decimal" wire:model="form.deposit" class="{{ $input }}"><span class="mt-0.5 block text-xs text-gray-600 dark:text-gray-400">{{ __('At most three cold rents') }}</span><x-input-error :messages="$errors->get('form.deposit')" /></label>
                @endif
                <label class="flex min-h-10 items-center gap-2 text-sm text-gray-700 sm:col-span-2 dark:text-gray-300"><input type="checkbox" wire:model="form.show_address" class="rounded-sm border-gray-300 text-indigo-600">{{ __('Show street and house number') }}</label>
            </div>
            @if ($bank)<p class="text-sm text-gray-600 dark:text-gray-400">{{ __('Costs, financing and monthly figures come from the property by themselves.') }}</p>@endif
        </section>

        <section class="{{ $card }}">
            <h3 class="{{ $heading }}">{{ __('Texts') }}</h3>
            @foreach ($texts as $key => [$title, $hint])<label class="{{ $label }}">{{ $title }}<textarea wire:model.blur="form.{{ $key }}" rows="3" @if ($hint) placeholder="{{ $hint }}" @endif class="{{ $input }}"></textarea><x-input-error :messages="$errors->get('form.'.$key)" /></label>@endforeach
        </section>

        <section class="{{ $card }}">
            <h3 class="{{ $heading }}">{{ __('Pictures') }} <span class="text-sm font-normal text-gray-600 dark:text-gray-400">{{ __(':count chosen', ['count' => count($form['photos'])]) }}</span></h3>
            @if ($choices->isEmpty())
                <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('There are no pictures yet.') }} <a href="{{ route('real-estate.show', ['realEstate' => $realEstate->id, 'tab' => 'photos']) }}" wire:navigate class="text-indigo-600 underline dark:text-indigo-400">{{ __('Add pictures') }}</a></p>
            @else
                <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('They appear in the order you tap them. The cover comes first.') }}</p>
                <div class="grid max-h-96 grid-cols-3 gap-2 overflow-y-auto p-1 sm:grid-cols-5 lg:grid-cols-6">
                    @foreach ($choices as $photo)
                        @php $position = array_search($photo->id, array_map('intval', $form['photos']), true); @endphp
                        <button type="button" wire:key="pick-{{ $photo->id }}" wire:click="togglePhoto({{ $photo->id }})" aria-pressed="{{ $position !== false ? 'true' : 'false' }}" aria-label="{{ $photo->place() ?: __('Picture') }}" class="relative">
                            <img src="{{ route('real-estate.photo', ['realEstate' => $realEstate->id, 'photo' => $photo->id, 'small' => 1]) }}" alt="" loading="lazy" @class(['aspect-square w-full rounded-lg object-cover', 'ring-3 ring-indigo-500' => $position !== false])>
                            @if ($position !== false)<span class="absolute right-1 top-1 flex h-6 min-w-6 items-center justify-center rounded-full bg-indigo-600 px-1 text-xs font-semibold text-white">{{ $position + 1 }}</span>@endif
                        </button>
                    @endforeach
                </div>
            @endif
            @unless ($rent)<label class="flex min-h-10 items-center gap-2 text-sm text-gray-700 dark:text-gray-300"><input type="checkbox" wire:model="form.compare" class="rounded-sm border-gray-300 text-indigo-600">{{ __('Show before and after by room') }}</label>@endunless
        </section>

        <section class="{{ $card }}">
            <h3 class="{{ $heading }}">{{ __('Energy certificate') }}</h3>
            <div class="grid gap-3 sm:grid-cols-2">
                <label class="{{ $label }}">{{ __('Type') }}<select wire:model.live="form.energy_type" class="{{ $input }}"><option value="">–</option>@foreach (\App\Support\RealEstate\EstateExpose::energyLabels() as $key => $title)<option value="{{ $key }}">{{ $title }}</option>@endforeach</select></label>
                @if ($form['energy_type'] !== 'exempt')
                    <label class="{{ $label }}">{{ __('Energy value in kWh per m² and year') }}<input type="text" inputmode="decimal" wire:model.blur="form.energy_value" class="{{ $input }}"><x-input-error :messages="$errors->get('form.energy_value')" /></label>
                    <label class="{{ $label }}">{{ __('Efficiency class') }}<select wire:model.live="form.energy_class" class="{{ $input }}"><option value="">–</option>@foreach (\App\Support\RealEstate\EstateExpose::ENERGY_CLASSES as $class)<option value="{{ $class }}">{{ $class }}</option>@endforeach</select></label>
                    <label class="{{ $label }}">{{ __('Energy source of the heating') }}<input type="text" wire:model.blur="form.energy_carrier" placeholder="{{ __('e.g. Gas') }}" class="{{ $input }}"><x-input-error :messages="$errors->get('form.energy_carrier')" /></label>
                @endif
            </div>
        </section>

        <section class="{{ $card }}">
            <h3 class="{{ $heading }}">{{ __('Contact') }}</h3>
            <div class="grid gap-3 sm:grid-cols-3">
                <label class="{{ $label }}">{{ __('Name') }}<input type="text" wire:model="form.contact_name" class="{{ $input }}"><x-input-error :messages="$errors->get('form.contact_name')" /></label>
                <label class="{{ $label }}">{{ __('Phone') }}<input type="tel" wire:model="form.contact_phone" class="{{ $input }}"><x-input-error :messages="$errors->get('form.contact_phone')" /></label>
                <label class="{{ $label }}">{{ __('Email') }}<input type="email" wire:model="form.contact_email" class="{{ $input }}"><x-input-error :messages="$errors->get('form.contact_email')" /></label>
            </div>
        </section>

        <div class="e11-actions e11-actions-bar flex flex-wrap items-center gap-2">
            <x-primary-button type="button" wire:click="save(true)" class="min-h-10">{{ __('Save and open PDF') }}</x-primary-button>
            <x-secondary-button type="submit" class="min-h-10">{{ __('Save') }}</x-secondary-button>
            @if ($bank)<a href="{{ route('real-estate.bank') }}" wire:navigate class="inline-flex min-h-10 items-center text-sm font-medium text-indigo-600 hover:underline dark:text-indigo-400">{{ __('All properties for the bank') }}</a>@endif
        </div>
    </form>
</div>
