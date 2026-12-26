<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\Kid;
use App\Models\TaxReturn;
use App\Support\AiException;
use App\Support\Tax\BusinessTax;
use App\Support\Tax\TaxAssessment;
use App\Support\Tax\TaxFillIn;
use App\Support\Tax\TaxParameters;
use App\Support\Tax\TaxReturnData;
use App\Support\Tax\TaxReturnFields;
use App\Support\Tax\TaxReturnInput;
use App\Support\Tax\TaxReturnPdf;
use App\Support\Tax\TaxReturnResult;
use App\Support\Tax\TaxTips;
use App\Support\Tax\WageCertificateAi;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

/**
 * Prepares the income tax return: collects the figures from the whole app, lets the member correct
 * every one of them, estimates the result, gives tips and exports the official forms.
 */
new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold;
    use WithFileUploads;

    /** form, result, tips, export or notice */
    #[Url(except: 'form')]
    public string $tab = 'form';

    #[Url(except: 0)]
    public int $year = 0;

    /**
     * @var array<string, mixed>
     */
    public array $person = [];

    /** Photo or PDF of the wage tax certificate; read once, never stored. */
    public $certificate = null;

    /** @var array<string, float> values read from it, waiting for a yes */
    #[Locked]
    public array $certificateValues = [];

    #[Locked]
    public ?int $certificateYear = null;

    public ?string $certificateMessage = null;

    /** "a" for the member, "b" for the partner on a joint return. */
    public string $certificateFor = 'a';

    public function mount(): void
    {
        $this->resolveHousehold();
        $this->year = TaxReturnInput::year($this->year);
        $this->tab = in_array($this->tab, ['form', 'result', 'tips', 'export', 'notice'], true) ? $this->tab : 'form';
        $this->loadPerson();
    }

    private function taxReturn(): TaxReturn
    {
        return TaxReturn::for($this->currentUser(), (int) $this->householdId, $this->year);
    }

    private function loadPerson(): void
    {
        $this->person = TaxReturnInput::person($this->currentUser(), $this->taxReturn());
    }

    public function updatedYear(): void
    {
        $this->dropCertificate();
        $this->mount();
    }

    public function savePerson(): void
    {
        $data = $this->validate(TaxReturnInput::rules(), attributes: TaxReturnInput::attributes())['person'];

        $this->taxReturn()->update(['person' => $data]);
        $this->dispatch('toast', message: __('Saved.'));
    }

    /**
     * The switches act at once – they decide which fields are shown.
     */
    public function updatedPerson(mixed $value, string $key): void
    {
        if (in_array($key, ['joint', 'single_parent', 'kap'], true)) {
            $return = $this->taxReturn();
            $return->update(['person' => array_merge($return->person ?? [], [$key => (bool) $value])]);
        }
    }

    public function addChild(): void
    {
        $this->person['children'][] = ['first' => '', 'name' => $this->person['name'] ?? '', 'birth' => '', 'id' => ''];
    }

    public function takeKids(): void
    {
        foreach (Kid::where('household_id', $this->householdId)->orderBy('birth_date')->get() as $kid) {
            $this->person['children'][] = ['first' => $kid->name, 'name' => $this->person['name'] ?? '', 'birth' => $kid->birth_date?->toDateString() ?? '', 'id' => ''];
        }

        $this->savePerson();
    }

    public function removeChild(int $index): void
    {
        unset($this->person['children'][$index]);
        $this->person['children'] = array_values($this->person['children']);
        $return = $this->taxReturn();
        $return->update(['entries' => TaxReturnInput::withoutChild($return->entries ?? [], $index)]);
        $this->savePerson();
    }

    /**
     * The member's own figure for a field; empty takes the collected one again.
     */
    public function setEntry(string $key, string $value): void
    {
        $return = $this->taxReturn();
        abort_unless(array_key_exists($key, TaxReturnData::for($return)->fields()), 404);
        $this->resetErrorBag('entry.'.$key);

        if (! TaxReturnInput::setEntry($return, $key, $value)) {
            $this->addError('entry.'.$key, __('Please enter an amount.'));
        }
    }

    /**
     * Reads the photo or PDF of the certificate; the values are shown first and saved on request.
     */
    public function readCertificate(WageCertificateAi $ai): void
    {
        $this->reset('certificateValues', 'certificateYear', 'certificateMessage');
        $this->validate(['certificate' => ['required', 'file', 'max:10240']]);
        $type = (string) $this->certificate->getMimeType();

        if (! in_array($type, WageCertificateAi::MEDIA_TYPES, true)) {
            $this->certificateMessage = __('Please choose a photo or a PDF.');

            return;
        }

        try {
            $result = $ai->read((string) file_get_contents($this->certificate->getRealPath()), $type);
        } catch (AiException $exception) {
            $this->certificateMessage = $exception->getMessage();

            return;
        }

        if ($result['values'] === []) {
            $this->certificateMessage = __('No values found. A sharp photo from straight above works best.');

            return;
        }

        $this->certificateYear = $result['year'];
        $this->certificateValues = $result['values'];
    }

    public function takeCertificate(): void
    {
        $return = $this->taxReturn();
        $suffix = $this->certificateFor === 'b' && $return->isJoint() ? '_b' : '';

        foreach (array_intersect_key($this->certificateValues, WageCertificateAi::NUMBERS) as $key => $value) {
            TaxReturnInput::setEntry($return, $key.$suffix, number_format((float) $value, 2, ',', ''));
        }

        $this->dispatch('toast', message: trans_choice(':count figure taken over.|:count figures taken over.', count($this->certificateValues)));
        $this->dropCertificate();
    }

    public function dropCertificate(): void
    {
        $this->reset('certificate', 'certificateValues', 'certificateYear', 'certificateMessage', 'certificateFor');
    }

    // ── Notice of the tax office ─────────────────────────────────────────
    public function setNotice(string $key, string $value): void
    {
        $this->resetErrorBag('notice.'.$key);

        if (! TaxAssessment::set($this->taxReturn(), $key, $value)) {
            $this->addError('notice.'.$key, $key === 'notice_on' ? __('Please check the date.') : __('Please enter an amount.'));
        }
    }

    public function remindOfObjection(): void
    {
        if (TaxAssessment::remind($this->taxReturn(), $this->currentUser())) {
            $this->dispatch('toast', message: __('Added to your tasks.'));
        }
    }

    public function toggleFiled(): void
    {
        $return = $this->taxReturn();
        $return->update(['filed_on' => $return->filed_on ? null : today()]);

        if ($return->filed_on) {
            $this->dispatch('celebrate');
        }
    }

    public function with(): array
    {
        $return = $this->taxReturn();
        $data = TaxReturnData::for($return);
        $fields = $data->fields();
        $result = TaxReturnResult::calculate($return, $fields);

        return [
            'return' => $return,
            'data' => $data,
            'result' => $result,
            'sections' => collect(TaxReturnFields::sections())->map(fn (array $section, string $key) => $section + ['fields' => array_filter($fields, fn (array $field) => $field['section'] === $key)])
                ->filter(fn (array $section, string $key) => $section['fields'] !== [] || $key === 'kind')->all(),
            'tips' => $this->tab === 'tips' ? TaxTips::for($return, $data, $fields, $result) : [],
            'news' => $this->tab === 'tips' ? TaxTips::news() : [],
            'notice' => $this->tab === 'notice' ? TaxAssessment::compare($return, $result, $data->properties) : null,
            'fillIn' => $this->tab === 'export' ? TaxFillIn::forms($fields) : [],
            'deadlines' => TaxParameters::deadlines($this->year),
            'years' => range(max(2024, (int) now()->year), 2024),
            'hasForms' => TaxReturnPdf::hasForms($this->year),
            'kidsAvailable' => ($this->person['children'] ?? []) === [] && Kid::where('household_id', $this->householdId)->exists(),
            'legalForms' => BusinessTax::forms(),
        ];
    }
}; ?>

@php
    $euro = fn (float $value, int $decimals = 0) => number_format($value, $decimals, ',', '.').' €';
    $card = 'rounded-2xl bg-white p-4 shadow-xs sm:p-5 dark:bg-gray-800';
    $input = 'mt-1 block w-full rounded-lg border-gray-300 text-sm font-normal dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200';
    $label = 'block text-xs font-medium text-gray-600 dark:text-gray-300';
    $show = fn (float $value, string $type) => in_array($type, ['days', 'km'], true) ? number_format($value, 0, ',', '.') : number_format($value, 2, ',', '.');
    $personMissing = TaxReturnInput::missing($return);
    $religions = ['VD' => __('no church tax'), 'EV' => __('Protestant'), 'RK' => __('Roman Catholic')];
@endphp

<div>
    <x-slot name="header">
        <x-page-header :title="__('Tax return')" />
    </x-slot>

    <div class="py-4 sm:py-6">
        <div class="mx-auto max-w-4xl space-y-5 px-4 sm:px-6 lg:px-8">
            <section @class(['rounded-2xl p-4 shadow-xs sm:p-5', 'bg-indigo-600 text-white' => $result['complete'], 'bg-white dark:bg-gray-800' => ! $result['complete']])>
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0">
                        @if ($result['complete'])
                            <p class="text-sm text-indigo-100">{{ $result['refund'] >= 0 ? __('Estimated refund :year', ['year' => $year]) : __('Estimated back payment :year', ['year' => $year]) }}</p>
                            <p class="mt-1 text-3xl font-semibold tabular-nums">≈ {{ $euro(abs($result['refund'])) }}</p>
                        @else
                            <p class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Start with your wage tax certificate') }}</p>
                            <p class="mt-0.5 text-sm text-gray-600 dark:text-gray-300">{{ __('Enter gross wage and tax from the certificate – everything the app knows is already filled in below.') }}</p>
                        @endif
                        <p @class(['mt-1 text-sm', 'text-indigo-100' => $result['complete'], 'text-gray-500 dark:text-gray-400' => ! $result['complete']])>
                            @if ($return->filed_on) ✓ {{ __('Filed on :date', ['date' => $return->filed_on->format('d.m.Y')]) }}
                            @elseif ($result['must_file'] !== []) {{ __('Due by :date', ['date' => \Illuminate\Support\Carbon::parse($deadlines['own'])->format('d.m.Y')]) }} · {{ implode(', ', $result['must_file']) }}
                            @else {{ __('Voluntary: possible until :date', ['date' => \Illuminate\Support\Carbon::parse($deadlines['voluntary'])->format('d.m.Y')]) }} @endif
                        </p>
                    </div>
                    <select wire:model.live="year" aria-label="{{ __('Tax year') }}" class="rounded-lg border-gray-300 text-sm text-gray-900 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200">
                        @foreach ($years as $option)<option value="{{ $option }}">{{ __('Tax year :year', ['year' => $option]) }}</option>@endforeach
                    </select>
                </div>
            </section>

            <x-section-nav area="tax_return" :label="__('Tax return')" :active="$tab" :groups="['' => ['form' => ['✏️', __('Figures')], 'result' => ['🧮', __('Result')], 'tips' => ['💡', __('Tips')], 'export' => ['📄', __('Export')], 'notice' => ['📬', __('Tax notice')]]]" />

            @if ($tab === 'form')
                @if (\App\Support\Tax\WageCertificateAi::isConfigured())
                    <section class="{{ $card }}" wire:key="certificate-{{ $year }}">
                        <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Wage tax certificate by photo') }}</h3>
                        @if ($certificateValues === [])
                            <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ __('Photograph the certificate or choose the PDF. You check the values before they are taken over.') }}</p>
                            <form wire:submit="readCertificate" class="mt-3 flex flex-wrap items-center gap-3">
                                <input type="file" wire:model="certificate" accept="image/*,application/pdf" aria-label="{{ __('Wage tax certificate') }}" class="block min-w-0 max-w-full text-sm text-gray-600 file:mr-3 file:min-h-10 file:rounded-md file:border-0 file:bg-indigo-50 file:px-3 file:text-indigo-700 dark:text-gray-300">
                                <x-secondary-button type="submit" wire:loading.attr="disabled" wire:target="certificate, readCertificate">{{ __('Read values') }}</x-secondary-button>
                                <span wire:loading wire:target="certificate, readCertificate" class="text-sm text-gray-500 dark:text-gray-400">{{ __('Reading …') }}</span>
                            </form>
                            <x-input-error :messages="$errors->get('certificate')" class="mt-1" />
                            @if ($certificateMessage)<p class="mt-2 text-sm text-amber-700 dark:text-amber-300" role="status">{{ $certificateMessage }}</p>@endif
                            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('For reading, the picture is sent to the AI service of this server. It is not stored.') }}</p>
                        @else
                            @if ($certificateYear !== null && $certificateYear !== $year)<p class="mt-2 rounded-xl bg-amber-50 p-3 text-sm text-amber-900 dark:bg-amber-900/30 dark:text-amber-100">{{ __('The certificate is for :found, but the tax year :year is open.', ['found' => $certificateYear, 'year' => $year]) }}</p>@endif
                            <dl class="mt-3 divide-y divide-gray-100 text-sm dark:divide-gray-700">
                                @foreach ($certificateValues as $key => $value)
                                    <div class="flex justify-between gap-3 py-2"><dt class="text-gray-700 dark:text-gray-300">{{ $sections[strtok($key, '.')]['fields'][$key]['label'] ?? $key }} <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('No. :number', ['number' => \App\Support\Tax\WageCertificateAi::NUMBERS[$key]]) }}</span></dt><dd class="shrink-0 font-medium tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($value, 2) }}</dd></div>
                                @endforeach
                            </dl>
                            @if ($return->isJoint())
                                <div class="mt-3 flex gap-4 text-sm text-gray-700 dark:text-gray-300">@foreach (['a' => __('You'), 'b' => __('Partner')] as $who => $text)<label class="flex min-h-10 items-center gap-2"><input type="radio" wire:model="certificateFor" value="{{ $who }}" class="border-gray-300 text-indigo-600"> {{ $text }}</label>@endforeach</div>
                            @endif
                            <div class="mt-3 flex flex-wrap gap-2"><x-primary-button type="button" wire:click="takeCertificate">{{ __('Correct, take over') }}</x-primary-button><x-secondary-button type="button" wire:click="dropCertificate">{{ __('Discard') }}</x-secondary-button></div>
                        @endif
                    </section>
                @endif

                <details class="{{ $card }} group" wire:key="person-{{ $year }}" @if ($personMissing > 3) open @endif>
                    <summary class="flex min-h-10 cursor-pointer items-center gap-3">
                        <x-icon name="user-circle" class="h-6 w-6 text-indigo-600 dark:text-indigo-400" />
                        <span class="min-w-0 flex-1"><span class="block font-semibold text-gray-900 dark:text-gray-100">{{ __('Personal data') }}</span><span class="block text-xs text-gray-500 dark:text-gray-400">{{ $personMissing > 0 ? trans_choice(':count entry missing for the forms|:count entries missing for the forms', $personMissing) : __('complete') }} · Hauptvordruck ESt 1 A</span></span>
                        <x-icon name="chevron-down" class="h-5 w-5 text-gray-500 dark:text-gray-400 transition-transform group-open:rotate-180" stroke-width="2" />
                    </summary>
                    <form wire:submit="savePerson" class="mt-4 space-y-4">
                        <div class="flex flex-wrap gap-x-6 gap-y-1">
                            @foreach (['joint' => __('Joint return with partner'), 'single_parent' => __('Single parent'), 'kap' => __('Hand in Anlage KAP')] as $key => $text)
                                <label class="flex min-h-10 items-center gap-2 text-sm text-gray-700 dark:text-gray-300"><input type="checkbox" wire:model.live="person.{{ $key }}" class="rounded-sm border-gray-300 text-indigo-600"> {{ $text }}</label>
                            @endforeach
                        </div>
                        @foreach (($person['joint'] ?? false) ? ['', 'b_'] : [''] as $prefix)
                            <fieldset class="grid grid-cols-2 gap-3 sm:grid-cols-3">
                                @if ($person['joint'] ?? false)<legend class="mb-1 text-sm font-semibold text-gray-900 dark:text-gray-100">{{ $prefix === '' ? __('You') : __('Partner') }}</legend>@endif
                                @foreach (['first' => __('First name'), 'name' => __('Surname'), 'birth' => __('Date of birth'), 'tax_id' => __('Tax ID'), 'job' => __('Occupation'), 'workplace' => __('Workplace address')] as $key => $text)
                                    <label class="{{ $label }}">{{ $text }}<input type="{{ $key === 'birth' ? 'date' : 'text' }}" @if ($key === 'tax_id') inputmode="numeric" @endif wire:model="person.{{ $prefix.$key }}" class="{{ $input }}"><x-input-error :messages="$errors->get('person.'.$prefix.$key)" /></label>
                                @endforeach
                                <label class="{{ $label }}">{{ __('Religion') }}<select wire:model="person.{{ $prefix }}religion" class="{{ $input }}">@foreach ($religions as $key => $text)<option value="{{ $key }}">{{ $text }}</option>@endforeach</select></label>
                            </fieldset>
                        @endforeach
                        <fieldset class="grid grid-cols-2 gap-3 sm:grid-cols-3">
                            @foreach (['street' => __('Street and number'), 'zip' => __('ZIP code'), 'city' => __('City'), 'office' => __('Tax office'), 'tax_number' => __('Tax number'), 'iban' => 'IBAN', 'phone' => __('Phone')] as $key => $text)
                                <label class="{{ $label }}">{{ $text }}<input type="text" wire:model="person.{{ $key }}" class="{{ $input }}"><x-input-error :messages="$errors->get('person.'.$key)" /></label>
                            @endforeach
                            <label class="{{ $label }}">{{ __('Federal state') }}<select wire:model="person.state" class="{{ $input }}"><option value="">–</option>@foreach (TaxReturnInput::STATES as $key => $text)<option value="{{ $key }}">{{ $text }}</option>@endforeach</select></label>
                            <label class="{{ $label }}">{{ __('Way to work') }}<select wire:model="person.commute" class="{{ $input }}"><option value="car">{{ __('Own car') }}</option><option value="other">{{ __('Bike, bus, train, on foot') }}</option></select></label>
                            @if ($person['joint'] ?? false)
                                <label class="{{ $label }}">{{ __('Married since') }}<input type="date" wire:model="person.married" class="{{ $input }}"></label>
                                <label class="{{ $label }}">{{ __('Tax classes') }}<select wire:model="person.classes" class="{{ $input }}"><option value="">–</option><option value="4/4">IV / IV</option><option value="3/5">III / V</option></select></label>
                            @endif
                        </fieldset>
                        <fieldset>
                            <legend class="text-sm font-semibold text-gray-900 dark:text-gray-100">{{ __('Children') }}</legend>
                            @foreach ($person['children'] ?? [] as $index => $child)
                                <div wire:key="child-{{ $index }}" class="mt-2 grid grid-cols-2 items-end gap-3 rounded-xl bg-gray-50 p-3 sm:grid-cols-5 dark:bg-gray-900/40">
                                    @foreach (['first' => __('First name'), 'name' => __('Surname'), 'birth' => __('Date of birth'), 'id' => __('Tax ID')] as $key => $text)
                                        <label class="{{ $label }}">{{ $text }}<input type="{{ $key === 'birth' ? 'date' : 'text' }}" wire:model="person.children.{{ $index }}.{{ $key }}" class="{{ $input }}"><x-input-error :messages="$errors->get('person.children.'.$index.'.'.$key)" /></label>
                                    @endforeach
                                    <button type="button" wire:click="removeChild({{ $index }})" wire:confirm="{{ __('Remove this child with its figures?') }}" class="min-h-10 text-sm text-red-600 underline dark:text-red-400">{{ __('Remove') }}</button>
                                </div>
                            @endforeach
                            <div class="mt-2 flex flex-wrap gap-2">
                                <x-secondary-button type="button" wire:click="addChild">{{ __('Add child') }}</x-secondary-button>
                                @if ($kidsAvailable)<x-secondary-button type="button" wire:click="takeKids">{{ __('Take over from “Kids”') }}</x-secondary-button>@endif
                            </div>
                        </fieldset>
                        <div class="e11-actions flex flex-wrap items-center gap-3"><x-primary-button>{{ __('Save') }}</x-primary-button><p class="text-xs text-gray-500 dark:text-gray-400">🔒 {{ __('Stored encrypted, visible to you only.') }}</p></div>
                    </form>
                </details>

                @if ($data->notes !== [])
                    <ul class="space-y-1.5 rounded-2xl bg-amber-50 p-4 text-sm text-amber-900 dark:bg-amber-900/30 dark:text-amber-100">@foreach ($data->notes as $note)<li>⚠️ {{ $note }}</li>@endforeach</ul>
                @endif

                @foreach ($sections as $sectionKey => $section)
                    @php($filled = collect($section['fields'])->filter(fn ($field) => abs($field['value']) >= 0.005)->count())
                    @continue($sectionKey === 'kap' && ! $return->personal('kap') && $filled === 0)
                    <details class="{{ $card }} group" wire:key="section-{{ $sectionKey }}-{{ $year }}" @if ($sectionKey === 'n') open @endif>
                        <summary class="flex min-h-10 cursor-pointer items-center gap-3">
                            <x-icon :name="$section['icon']" class="h-6 w-6 text-indigo-600 dark:text-indigo-400" />
                            <span class="min-w-0 flex-1"><span class="block font-semibold text-gray-900 dark:text-gray-100">{{ $section['title'] }}</span><span class="block text-xs text-gray-500 dark:text-gray-400">{{ $section['form'] }}{{ $filled > 0 ? ' · '.trans_choice(':count figure|:count figures', $filled) : '' }}</span></span>
                            <x-icon name="chevron-down" class="h-5 w-5 text-gray-500 dark:text-gray-400 transition-transform group-open:rotate-180" stroke-width="2" />
                        </summary>
                        <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">{{ $section['hint'] }}</p>
                        @if ($sectionKey === 'kap')
                            <label class="mt-2 flex min-h-10 items-center gap-2 text-sm font-medium text-gray-800 dark:text-gray-200"><input type="checkbox" wire:model.live="person.kap" class="rounded-sm border-gray-300 text-indigo-600"> {{ __('Hand in Anlage KAP') }}</label>
                            <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Usually not necessary: the bank has already paid the tax. Without the tick these figures do not count.') }}</p>
                        @elseif ($sectionKey === 'g' && $data->business)
                            <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ $legalForms[$data->business['profile']->legal_form]['label'] ?? '' }} · {{ $data->business['separate'] ? __('own declaration, see Export') : __('EÜR as part of this return') }} · <a href="{{ route('business.settings') }}" wire:navigate class="text-indigo-600 underline dark:text-indigo-400">{{ __('Change') }}</a></p>
                        @endif
                        @foreach (collect($section['fields'])->groupBy('group', true) as $group => $groupFields)
                            @if ($group !== '')<h4 class="mt-4 text-sm font-semibold text-gray-900 dark:text-gray-100">{{ $group }}</h4>@endif
                            <ul class="mt-2 divide-y divide-gray-100 dark:divide-gray-700">
                                @foreach ($groupFields as $key => $field)
                                    <li wire:key="field-{{ $year }}-{{ $key }}" class="flex flex-wrap items-center gap-x-4 gap-y-1 py-2.5">
                                        <label for="field-{{ $key }}" class="min-w-0 flex-1 basis-48">
                                            <span class="block text-sm text-gray-900 dark:text-gray-100">{{ $field['label'] }}</span>
                                            <span class="block text-xs text-gray-500 dark:text-gray-400">{{ collect([$field['line'] !== '' ? __('Line :line', ['line' => $field['line']]) : null, $field['hint'] ?: null])->filter()->implode(' · ') }}</span>
                                        </label>
                                        <div class="w-full sm:w-52">
                                            <div class="relative">
                                                <input id="field-{{ $key }}" type="text" inputmode="decimal" value="{{ $field['own'] ? $show($field['value'], $field['type']) : '' }}" placeholder="{{ $field['auto'] !== null ? $show($field['auto'], $field['type']) : '0' }}" wire:change="setEntry(@js($key), $event.target.value)"
                                                    @class(['block w-full rounded-lg pe-12 text-end text-sm tabular-nums dark:bg-gray-900', 'border-indigo-400 text-gray-900 dark:border-indigo-500 dark:text-gray-100' => $field['own'], 'border-gray-300 dark:border-gray-700 dark:text-gray-200' => ! $field['own'], 'placeholder:text-gray-900 dark:placeholder:text-gray-100' => $field['auto'] !== null])>
                                                <span class="pointer-events-none absolute inset-y-0 end-3 flex items-center text-xs text-gray-500 dark:text-gray-400">{{ ['days' => __('days'), 'km' => 'km', 'percent' => '%'][$field['type']] ?? '€' }}</span>
                                            </div>
                                            @if ($field['own'] && $field['auto'] !== null)
                                                <button type="button" wire:click="setEntry(@js($key), '')" class="mt-0.5 min-h-8 text-start text-xs text-indigo-600 underline dark:text-indigo-400">{{ __('Take :value from the app again', ['value' => $show($field['auto'], $field['type'])]) }}</button>
                                            @elseif ($field['source'] !== '')
                                                <span class="mt-0.5 block text-xs text-emerald-700 dark:text-emerald-400">✓ @if ($field['url'])<a href="{{ $field['url'] }}" wire:navigate class="underline">{{ $field['source'] }}</a>@else{{ $field['source'] }}@endif</span>
                                            @endif
                                            <x-input-error :messages="$errors->get('entry.'.$key)" />
                                        </div>
                                    </li>
                                @endforeach
                            </ul>
                        @endforeach
                    </details>
                @endforeach
                <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Green figures come from the app. Type over any of them; clear the field to get the collected figure back.') }}@if (! $hasForms) {{ __('Line numbers are those of the 2025 forms and may differ for this year.') }}@endif</p>
            @elseif ($tab === 'result')
                @if ($result['provisional'])<p class="rounded-2xl bg-amber-50 p-4 text-sm text-amber-900 dark:bg-amber-900/30 dark:text-amber-100">{{ __('The tax rates for this year are not final yet. The app calculates with the latest known ones.') }}</p>@endif
                <section class="{{ $card }}">
                    <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('From income to taxable income') }}</h3>
                    <dl class="mt-3 space-y-1.5 text-sm tabular-nums text-gray-700 dark:text-gray-300">
                        @foreach ($result['rows'] as $row)
                            @continue(abs($row['amount']) < 0.5)
                            <div class="flex justify-between gap-3"><dt>{{ $row['label'] }}</dt><dd @class(['text-rose-700 dark:text-rose-400' => $row['amount'] < 0])>{{ $euro($row['amount']) }}</dd></div>
                        @endforeach
                        <div class="flex justify-between gap-3 border-t border-gray-200 pt-2 font-semibold text-gray-900 dark:border-gray-700 dark:text-gray-100"><dt>{{ __('Taxable income') }}</dt><dd>{{ $euro($result['taxable']) }}</dd></div>
                    </dl>
                    <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('Work expenses: :total entered, :deducted deducted (at least the flat rate of 1,230 €). Way to work :commute, home office :home.', ['total' => $euro($result['work']['a']['total']), 'deducted' => $euro($result['work']['a']['deducted']), 'commute' => $euro($result['work']['a']['commute']), 'home' => $euro($result['work']['a']['home'])]) }}</p>
                </section>
                <section class="{{ $card }}">
                    <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Tax') }}</h3>
                    <div class="mt-3 overflow-x-auto"><table class="w-full text-xs tabular-nums sm:text-sm text-gray-700 dark:text-gray-300">
                        <thead class="text-xs text-gray-500 dark:text-gray-400"><tr><th></th><th class="py-1 text-right font-medium">{{ __('Tax due') }}</th><th class="text-right font-medium">{{ __('Paid') }}</th><th class="text-right font-medium">{{ __('Back') }}</th></tr></thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                            @foreach (['income_tax' => __('Income tax'), 'soli' => __('Solidarity surcharge'), 'church' => __('Church tax')] as $key => $text)
                                <tr><th class="py-2 text-left font-normal">{{ $text }}</th><td class="text-right">{{ $euro($result['due'][$key]) }}</td><td class="text-right">{{ $euro($result['paid'][$key]) }}</td><td class="text-right font-medium">{{ $euro($result['paid'][$key] - $result['due'][$key]) }}</td></tr>
                            @endforeach
                            <tr class="font-semibold text-gray-900 dark:text-gray-100"><th class="py-2 text-left">{{ $result['refund'] >= 0 ? __('Refund') : __('Back payment') }}</th><td></td><td></td><td class="text-right">{{ $euro(abs($result['refund'])) }}</td></tr>
                        </tbody>
                    </table></div>
                    <ul class="mt-3 space-y-1 text-sm text-gray-600 dark:text-gray-300">
                        <li>{{ __('Your next euro is taxed with :rate %.', ['rate' => number_format($result['marginal'] * 100, 1, ',', '.')]) }}</li>
                        @if (array_sum($result['credits']) > 0)<li>{{ __('Direct reductions: :amount (household, craftsmen, energy, parties, trade tax)', ['amount' => $euro(array_sum($result['credits']))]) }}</li>@endif
                        @if ($result['child_allowance'])<li>{{ __('The child allowance is better for you than child benefit – the difference is included.') }}</li>@endif
                        @if ($result['medical_costs'] > 0)<li>{{ __('Reasonable burden for medical costs: :amount', ['amount' => $euro($result['burden'])]) }}</li>@endif
                    </ul>
                </section>
                <p class="text-xs text-gray-500 dark:text-gray-400">ℹ️ {{ __('Estimate for the usual cases. Not covered: pensions, foreign income, severance pay, loss carry-forward, disability allowances and trade tax details. The notice of the tax office decides; this is no tax advice.') }}</p>
            @elseif ($tab === 'tips')
                @if ($tips === [])
                    <x-empty-state icon="light-bulb" :title="__('No tips at the moment')" :text="__('Enter your wage first – then the app checks what else is possible.')" />
                @else
                    <ul class="grid gap-3 md:grid-cols-2">
                        @foreach ($tips as $tip)
                            <li wire:key="tip-{{ $tip['key'] }}" class="{{ $card }} flex flex-col">
                                <div class="flex items-start justify-between gap-3"><p class="font-semibold text-gray-900 dark:text-gray-100">{{ $tip['icon'] }} {{ $tip['title'] }}</p>@if ($tip['gain'])<span class="shrink-0 rounded-full bg-emerald-100 px-2 py-0.5 text-xs font-semibold text-emerald-800 dark:bg-emerald-900/50 dark:text-emerald-200">{{ __('up to :amount', ['amount' => $euro($tip['gain'])]) }}</span>@endif</div>
                                <p class="mt-1 flex-1 text-sm text-gray-600 dark:text-gray-300">{{ $tip['text'] }}</p>
                                @if ($tip['url'])<a href="{{ $tip['url'] }}" wire:navigate class="mt-2 text-sm font-medium text-indigo-600 hover:underline dark:text-indigo-400">{{ __('Take a look') }} →</a>@endif
                            </li>
                        @endforeach
                    </ul>
                @endif
                <section class="{{ $card }}">
                    <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('What is new') }}</h3>
                    <ul class="mt-2 divide-y divide-gray-100 dark:divide-gray-700">
                        @foreach ($news as $item)<li class="flex gap-3 py-2.5"><span class="w-12 shrink-0 text-sm font-semibold text-gray-500 dark:text-gray-400">{{ $item['year'] }}</span><div><p class="text-sm font-medium text-gray-900 dark:text-gray-100">{{ $item['title'] }}@if ($item['planned']) <span class="ms-1 rounded-full bg-amber-100 px-2 py-0.5 text-xs text-amber-900 dark:bg-amber-900/50 dark:text-amber-100">{{ __('planned') }}</span>@endif</p><p class="text-sm text-gray-600 dark:text-gray-300">{{ $item['text'] }}</p></div></li>@endforeach
                    </ul>
                </section>
                <div class="flex flex-wrap gap-2">
                    @foreach ([[route('knowledge.index', ['category' => 'taxes']), __('Tax tips to read')], [route('knowledge.index', ['tab' => 'news', 'topic' => 'taxes']), __('Tax news')], [route('retirement.index', ['tab' => 'tips']), __('Building wealth')]] as [$link, $text])<a href="{{ $link }}" wire:navigate class="inline-flex min-h-10 items-center rounded-lg bg-white px-4 text-sm font-medium text-gray-700 shadow-xs dark:bg-gray-800 dark:text-gray-200">{{ $text }}</a>@endforeach
                </div>
            @elseif ($tab === 'notice')
                <section class="{{ $card }}">
                    <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Check the tax notice') }}</h3>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ __('Type in what the tax office has fixed. You see at once where it differs from your return.') }}</p>
                    <label class="mt-3 block max-w-xs text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Date of the notice') }}<input type="date" value="{{ $notice['notice_on'] }}" wire:key="notice-on-{{ $year }}" wire:change="setNotice('notice_on', $event.target.value)" class="{{ $input }}"><x-input-error :messages="$errors->get('notice.notice_on')" /></label>
                    @if ($notice['deadline'])
                        <div @class(['mt-3 rounded-xl p-3 text-sm', 'bg-gray-100 text-gray-800 dark:bg-gray-900/50 dark:text-gray-200' => $notice['days_left'] < 0, 'bg-amber-50 text-amber-900 dark:bg-amber-900/30 dark:text-amber-100' => $notice['days_left'] >= 0])>
                            <p class="font-medium">{{ $notice['days_left'] >= 0 ? __('Objection possible until :date', ['date' => \Illuminate\Support\Carbon::parse($notice['deadline'])->format('d.m.Y')]) : __('The time for an objection ended on :date.', ['date' => \Illuminate\Support\Carbon::parse($notice['deadline'])->format('d.m.Y')]) }}</p>
                            <p class="mt-0.5">{{ __('One month, counted from the fourth day after the date of the notice. Better send it a few days earlier.') }}</p>
                            @if ($notice['days_left'] >= 0)
                                <div class="mt-2 flex flex-wrap gap-2">
                                    @if ($notice['task'])<span class="inline-flex min-h-10 items-center">✓ {{ __('A task reminds you.') }}</span>@else<x-secondary-button type="button" wire:click="remindOfObjection" class="min-h-10">{{ __('Remind me') }}</x-secondary-button>@endif
                                    <a href="{{ route('letters.index', ['template' => 'objection']) }}" wire:navigate class="inline-flex min-h-10 items-center rounded-lg px-4 text-sm font-semibold ring-1 ring-current">{{ __('Write an objection') }}</a>
                                </div>
                            @endif
                        </div>
                    @endif
                </section>
                <section class="{{ $card }}">
                    @if ($notice['checked'] > 0)
                        <p @class(['mb-2 font-semibold', 'text-amber-800 dark:text-amber-200' => $notice['worse'] > 0, 'text-green-700 dark:text-green-400' => $notice['worse'] === 0])>{{ $notice['worse'] > 0 ? trans_choice(':count figure is to your disadvantage. The notes in the notice say why.|:count figures are to your disadvantage. The notes in the notice say why.', $notice['worse']) : __('No figure is to your disadvantage so far.') }}</p>
                    @endif
                    <ul class="divide-y divide-gray-100 dark:divide-gray-700">
                        @foreach ($notice['rows'] as $row)
                            <li wire:key="notice-{{ $year }}-{{ $row['key'] }}" class="flex flex-wrap items-center gap-x-4 gap-y-1 py-3">
                                <label for="notice-{{ $row['key'] }}" class="min-w-0 flex-1 basis-48"><span class="block text-sm font-medium text-gray-900 dark:text-gray-100">{{ $row['label'] }}</span><span class="block text-xs tabular-nums text-gray-600 dark:text-gray-400">{{ __('In your return: :amount', ['amount' => $euro($row['own'], 2)]) }}</span></label>
                                <div class="w-full sm:w-52">
                                    <input id="notice-{{ $row['key'] }}" type="text" inputmode="decimal" value="{{ $row['office'] === null ? '' : $show($row['office'], 'cents') }}" placeholder="{{ __('in the notice') }}" wire:change="setNotice(@js($row['key']), $event.target.value)" class="block min-h-10 w-full rounded-lg border-gray-300 text-end text-sm tabular-nums dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                                    @if ($row['difference'] !== null)<span @class(['mt-0.5 block text-end text-xs tabular-nums', 'font-medium text-amber-800 dark:text-amber-200' => $row['worse'], 'text-gray-600 dark:text-gray-400' => ! $row['worse']])>{{ abs($row['difference']) <= 5 ? __('matches') : ($row['difference'] > 0 ? '+' : '').$euro($row['difference'], 2) }}</span>@endif
                                    <x-input-error :messages="$errors->get('notice.'.$row['key'])" />
                                </div>
                            </li>
                        @endforeach
                    </ul>
                    <p class="mt-2 text-xs text-gray-600 dark:text-gray-400">{{ __('The figures of your return are an estimate; small differences are normal. Stored encrypted, visible to you only.') }}</p>
                </section>
            @else
                @if ($personMissing > 0)<p class="rounded-2xl bg-amber-50 p-4 text-sm text-amber-900 dark:bg-amber-900/30 dark:text-amber-100">{{ trans_choice(':count personal entry is still missing.|:count personal entries are still missing.', $personMissing) }} <button type="button" wire:click="$set('tab', 'form')" class="underline">{{ __('Add now') }}</button></p>@endif
                <div class="grid gap-4 md:grid-cols-2">
                    <section class="{{ $card }} flex flex-col">
                        <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Official forms') }}</h3>
                        <p class="mt-1 flex-1 text-sm text-gray-600 dark:text-gray-300">{{ $hasForms ? __('The forms of the tax administration for 2025, filled in with your figures. Print, check, sign and send.') : __('Forms are on board for the tax year 2025. For other years use the overview; its order is that of the annexes.') }}</p>
                        @if ($hasForms)<a href="{{ route('tax-return.pdf', ['year' => $year, 'kind' => 'forms']) }}" target="_blank" class="mt-3 inline-flex min-h-10 items-center justify-center gap-2 rounded-lg bg-indigo-600 px-4 text-sm font-semibold text-white hover:bg-indigo-500">{{ __('Open forms (PDF)') }}</a>@endif
                    </section>
                    <section class="{{ $card }} flex flex-col">
                        <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Overview for ELSTER') }}</h3>
                        <p class="mt-1 flex-1 text-sm text-gray-600 dark:text-gray-300">{{ __('All figures by annex, line and code, with source and calculation – to type into ELSTER or for your tax adviser.') }}</p>
                        <a href="{{ route('tax-return.pdf', ['year' => $year, 'kind' => 'overview']) }}" target="_blank" class="mt-3 inline-flex min-h-10 items-center justify-center rounded-lg bg-white px-4 text-sm font-semibold text-gray-700 ring-1 ring-gray-300 hover:bg-gray-50 dark:bg-gray-800 dark:text-gray-200 dark:ring-gray-600">{{ __('Open overview (PDF)') }}</a>
                    </section>
                    @if ($data->business)
                        <section class="{{ $card }} flex flex-col md:col-span-2">
                            <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Business: :name', ['name' => $data->business['profile']->company_name]) }}</h3>
                            <ul class="mt-2 flex-1 space-y-1.5 text-sm text-gray-600 dark:text-gray-300">@foreach ($data->business['documents'] as $document)<li><span class="font-medium text-gray-900 dark:text-gray-100">{{ $document['name'] }}</span> – {{ $document['text'] }}</li>@endforeach</ul>
                            <a href="{{ route('tax-return.pdf', ['year' => $year, 'kind' => 'business']) }}" target="_blank" class="mt-3 inline-flex min-h-10 items-center justify-center self-start rounded-lg bg-white px-4 text-sm font-semibold text-gray-700 ring-1 ring-gray-300 hover:bg-gray-50 dark:bg-gray-800 dark:text-gray-200 dark:ring-gray-600">{{ $data->business['separate'] ? __('Own declaration (PDF)') : __('EÜR (PDF)') }}</a>
                        </section>
                    @endif
                </div>
                @if ($fillIn !== [])
                    <section class="{{ $card }}">
                        <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('To type into WISO, ELSTER & Co.') }}</h3>
                        <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ __('Sorted like the forms. Tap an amount to copy it.') }}</p>
                        @foreach ($fillIn as $form)
                            <details class="mt-2 border-t border-gray-100 pt-2 dark:border-gray-700" wire:key="fill-{{ $loop->index }}"><summary class="flex min-h-11 cursor-pointer items-center text-sm font-medium text-gray-900 dark:text-gray-100">{{ $form['form'] }}@if ($form['group'] !== '') · {{ $form['group'] }}@endif</summary>@include('tax.fill-in', ['rows' => $form['rows']])</details>
                        @endforeach
                    </section>
                @endif
                <section class="{{ $card }} text-sm text-gray-600 dark:text-gray-300">
                    <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('How to hand it in') }}</h3>
                    @if ($result['must_be_electronic'])
                        <p class="mt-1 rounded-xl bg-amber-50 p-3 text-amber-900 dark:bg-amber-900/30 dark:text-amber-100">{{ __('With self-employment the return must be sent electronically (ELSTER or tax software). Paper forms are not accepted then – Anlage G, S and EÜR do not even exist on paper. Use the PDFs as a template.') }}</p>
                    @else
                        <p class="mt-1">{{ __('Employees and landlords may send the return on paper: print, sign on page 2 of the main form and post it to your tax office. Online with ELSTER is faster.') }}</p>
                    @endif
                    <ul class="mt-2 list-disc space-y-1 ps-5">
                        <li>{{ __('The app cannot send the return itself: only certified software may transmit to ELSTER.') }}</li>
                        <li>{{ __('Fields marked with an “e” are already known to the tax office. Check them against your certificates.') }}</li>
                        @if ($hasForms)<li>{{ __('The forms assume: a five-day week at one workplace all year, children living with you all year, no letting to relatives or as a holiday home, and rent and capital income belonging to you. If that differs, correct it by hand.') }}</li>@endif
                        <li>{{ __('Keep receipts; send them only when asked.') }}</li>
                    </ul>
                    <div class="mt-3 flex flex-wrap gap-2">
                        <a href="https://www.elster.de" target="_blank" rel="noopener noreferrer" class="inline-flex min-h-10 items-center rounded-lg px-4 text-sm font-semibold text-gray-700 ring-1 ring-gray-300 dark:text-gray-200 dark:ring-gray-600">{{ __('Open ELSTER') }}</a>
                        <x-secondary-button type="button" wire:click="toggleFiled">{{ $return->filed_on ? __('Mark as not filed') : __('Mark as filed') }}</x-secondary-button>
                    </div>
                </section>
            @endif
        </div>
    </div>
</div>
