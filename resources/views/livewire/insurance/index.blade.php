<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\Attachment;
use App\Models\Item;
use App\Support\ContractOverview;
use App\Support\Finance\AmountInput;
use App\Support\Finance\InsuranceCheck;
use App\Support\Finance\Insurances;
use App\Support\Finance\SubscriptionMatcher;
use App\Support\Modules\ModuleAccess;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

/**
 * Insurance folder: all policies with premium, cover, deadlines and documents, entered and changed here.
 * Whether something important is missing is told by the provision check.
 */
new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold, WithFileUploads;

    private const EMPTY = [
        'type' => 'liability', 'title' => '', 'provider' => '', 'policy_number' => '', 'premium' => '', 'interval' => '1', 'starts_on' => '', 'renewal_on' => '',
        'notice_months' => '3', 'sum_insured' => '', 'deductible' => '', 'insured' => '', 'claims_phone' => '', 'contact' => '', 'notes' => '', 'payment_key' => '',
    ];

    /** @var array<string, string> */
    public array $form = self::EMPTY;

    public bool $showForm = false;

    public ?int $editingId = null;

    #[Url(as: 'open')]
    public ?int $openId = null;

    public string $cancelTo = '';

    /** @var array<int, mixed> */
    public array $uploads = [];

    public function mount(): void
    {
        $this->resolveHousehold();
    }

    public function start(string $type = 'liability'): void
    {
        abort_unless(isset(InsuranceCheck::types()[$type]), 404);
        $this->resetValidation();
        $this->editingId = null;
        $this->form = ['type' => $type] + self::EMPTY;
        $this->showForm = true;
        $this->dispatch('insurance-form');
    }

    public function edit(int $itemId): void
    {
        $row = $this->row($itemId);
        $this->resetValidation();
        $this->form = array_map(fn ($value) => (string) $value, [
            'type' => $row['type'] ?? 'other',
            'title' => $row['title'],
            'provider' => $row['provider'],
            'policy_number' => $row['policy_number'],
            'premium' => $row['premium'] > 0 ? AmountInput::format($row['premium']) : '',
            'interval' => $row['interval'],
            'starts_on' => $row['starts_on'],
            'renewal_on' => $row['renewal_on'],
            'notice_months' => $row['notice_months'] ?? 3,
            'sum_insured' => $row['sum_insured'] !== null ? AmountInput::format($row['sum_insured']) : '',
            'deductible' => $row['deductible'] !== null ? AmountInput::format($row['deductible']) : '',
            'insured' => $row['insured'],
            'claims_phone' => $row['claims_phone'],
            'contact' => $row['contact'],
            'notes' => $row['notes'],
            'payment_key' => $row['payments'][0] ?? '',
        ]);
        $this->editingId = $itemId;
        $this->showForm = true;
        $this->dispatch('insurance-form');
    }

    public function save(): void
    {
        foreach (['premium', 'sum_insured', 'deductible'] as $field) {
            $this->form[$field] = AmountInput::normalise((string) $this->form[$field]);
        }

        $types = InsuranceCheck::types();
        $data = $this->validate([
            'form.type' => ['required', Rule::in([...array_keys($types), 'other'])],
            'form.title' => ['nullable', 'string', 'max:255'],
            'form.provider' => ['nullable', 'string', 'max:255'],
            'form.policy_number' => ['nullable', 'string', 'max:255'],
            'form.premium' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'form.interval' => ['required', Rule::in(array_map('strval', Insurances::INTERVALS))],
            'form.starts_on' => ['nullable', 'date'],
            'form.renewal_on' => ['nullable', 'date'],
            'form.notice_months' => ['nullable', 'integer', 'between:0,24'],
            'form.sum_insured' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'form.deductible' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'form.insured' => ['nullable', 'string', 'max:255'],
            'form.claims_phone' => ['nullable', 'string', 'max:100'],
            'form.contact' => ['nullable', 'string', 'max:255'],
            'form.notes' => ['nullable', 'string', 'max:5000'],
            'form.payment_key' => ['nullable', 'string', 'max:255'],
        ], attributes: ['form.premium' => __('Premium'), 'form.sum_insured' => __('Sum insured'), 'form.deductible' => __('Deductible'), 'form.notice_months' => __('Notice period')])['form'];

        $data = array_map(fn ($value) => $value === '' ? null : $value, $data);
        $label = $types[$data['type']]['label'] ?? __('Insurance');

        foreach (['premium', 'sum_insured', 'deductible'] as $field) {
            $data[$field] = $data[$field] !== null ? (float) $data[$field] : null;
        }

        $item = Insurances::save($this->currentUser(), (int) $this->householdId, $this->editingId ? $this->findItem($this->editingId) : null, [
            'title' => $data['title'] ?? $label.($data['provider'] ? ' – '.$data['provider'] : ''),
            'interval' => (int) $data['interval'],
            'notice_months' => $data['notice_months'] !== null ? (int) $data['notice_months'] : null,
        ] + $data);

        $this->openId = $item->id;
        $this->cancel();
        $this->dispatch('toast', message: __('":name" saved.', ['name' => $item->title]));
    }

    public function cancel(): void
    {
        $this->reset('showForm', 'editingId', 'form');
        $this->resetValidation();
    }

    public function toggle(int $itemId): void
    {
        $row = $this->row($itemId);
        $this->openId = $this->openId === $itemId ? null : $itemId;
        $this->cancelTo = (string) ($row['renewal_on'] ?? '');
        $this->uploads = [];
    }

    /**
     * The insurance was cancelled: it stays in the list until it ends and then disappears on its own.
     */
    public function markCancelled(int $itemId): void
    {
        $this->validate(['cancelTo' => ['required', 'date']], attributes: ['cancelTo' => __('Cancelled to')]);
        Insurances::cancelTo($this->findItem($itemId), Carbon::parse($this->cancelTo));
        $this->dispatch('toast', message: __('Noted as cancelled.'));
    }

    public function continueAgain(int $itemId): void
    {
        Insurances::cancelTo($this->findItem($itemId), null);
    }

    public function updatedUploads(): void
    {
        $this->validate(['uploads.*' => ['file', 'max:'.Attachment::MAX_KILOBYTES, 'mimes:'.implode(',', Attachment::EXTENSIONS)]], attributes: ['uploads.*' => __('File')]);
        $item = $this->findItem((int) $this->openId);

        foreach ($this->uploads as $upload) {
            Attachment::storeUpload($upload, (int) $item->household_id, $item->id, $this->currentUser()->id);
        }

        $this->uploads = [];
    }

    public function link(string $key): void
    {
        $this->form['payment_key'] = $key;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(int $itemId): array
    {
        return collect(Insurances::for($this->currentUser())['rows'])->firstWhere('item_id', $itemId) ?? abort(404);
    }

    private function findItem(int $itemId): Item
    {
        return collect(ContractOverview::for($this->currentUser(), (int) $this->householdId)['contracts'])->first(fn (array $contract) => $contract['item']->id === $itemId)['item'] ?? abort(404);
    }

    public function with(): array
    {
        $user = $this->currentUser();

        return [
            'folder' => Insurances::for($user),
            'types' => InsuranceCheck::types(),
            'intervals' => Insurances::intervals(),
            'payees' => $this->showForm ? SubscriptionMatcher::payees($user, (int) $this->householdId) : [],
            'canWriteLetters' => ModuleAccess::allows($user, 'contracts'),
            'canCheck' => ModuleAccess::allows($user, 'provision'),
        ];
    }
}; ?>

@php
    $input = 'mt-1 block w-full rounded-lg border-gray-300 text-sm shadow-xs dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200';
    $label = 'text-sm text-gray-700 dark:text-gray-300';
    $card = 'rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800';
    $euro = fn (?float $value, int $decimals = 2) => $value === null ? '–' : number_format($value, $decimals, ',', '.').' €';
    $date = fn (?string $value) => $value ? \Illuminate\Support\Carbon::parse($value)->format('d.m.Y') : null;
@endphp

<div x-on:page-primary.window="$wire.start()">
    <x-slot name="header">
        <div class="flex items-center justify-between gap-3">
            <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">{{ __('Insurances') }}</h2>
            <x-primary-button type="button" x-on:click="$dispatch('page-primary')" class="shrink-0">+ {{ __('Add') }}</x-primary-button>
        </div>
    </x-slot>

    <div class="py-6">
        <div class="mx-auto max-w-5xl space-y-5 px-4 sm:px-6 lg:px-8">
            <section class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <div class="{{ $card }}">
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Per month') }}</p>
                    <p class="mt-1 text-2xl font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($folder['monthly']) }}</p>
                </div>
                <div class="{{ $card }}">
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Per year') }}</p>
                    <p class="mt-1 text-2xl font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($folder['yearly'], 0) }}</p>
                </div>
                <div class="{{ $card }}">
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Policies') }}</p>
                    <p class="mt-1 text-2xl font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ count($folder['rows']) }}</p>
                </div>
                <div class="{{ $card }}">
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Important gaps') }}</p>
                    <p class="mt-1 text-2xl font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $folder['gaps'] === [] ? '✓' : '⚠️ '.count($folder['gaps']) }}</p>
                    @if ($canCheck)<a href="{{ route('provision.index') }}" wire:navigate class="mt-1 inline-block text-xs text-indigo-600 hover:underline dark:text-indigo-400">{{ __('To the check') }}</a>@endif
                </div>
            </section>

            @if ($showForm)
                <form wire:submit="save" x-data x-init="$el.scrollIntoView({ block: 'start', behavior: 'smooth' })" x-on:insurance-form.window="$nextTick(() => $el.scrollIntoView({ block: 'start', behavior: 'smooth' }))" class="scroll-mt-20 {{ $card }}">
                    <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ $editingId ? __('Edit insurance') : __('New insurance') }}</h3>
                    <div class="mt-3 grid gap-3 sm:grid-cols-6">
                        <label class="{{ $label }} sm:col-span-3">{{ __('Kind of insurance') }}
                            <select wire:model="form.type" class="{{ $input }}">
                                @foreach ($types as $key => $type)
                                    <option value="{{ $key }}">{{ $type['icon'] }} {{ $type['label'] }}</option>
                                @endforeach
                                <option value="other">📄 {{ __('Other insurance') }}</option>
                            </select>
                        </label>
                        <label class="{{ $label }} sm:col-span-3">{{ __('Insurer') }}<input type="text" wire:model="form.provider" class="{{ $input }}" placeholder="{{ __('e.g. HUK, Allianz') }}"></label>
                        <label class="{{ $label }} sm:col-span-2">{{ __('Premium') }} (€)<input type="text" inputmode="decimal" wire:model="form.premium" class="{{ $input }}"><x-input-error :messages="$errors->get('form.premium')" /></label>
                        <label class="{{ $label }} sm:col-span-2">{{ __('Payment interval') }}
                            <select wire:model="form.interval" class="{{ $input }}">
                                @foreach ($intervals as $months => $interval)
                                    <option value="{{ $months }}">{{ $interval }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="{{ $label }} sm:col-span-2">{{ __('Policy number') }}<input type="text" wire:model="form.policy_number" class="{{ $input }}"></label>
                        <label class="{{ $label }} sm:col-span-3">{{ __('Renews on (main due date)') }}<input type="date" wire:model="form.renewal_on" class="{{ $input }}"><x-input-error :messages="$errors->get('form.renewal_on')" /></label>
                        <label class="{{ $label }} sm:col-span-3">{{ __('Notice period (months)') }}<input type="number" min="0" max="24" wire:model="form.notice_months" class="{{ $input }}"><span class="mt-1 block text-xs text-gray-500 dark:text-gray-400">{{ __('The deadline to cancel is worked out from this, you are reminded in time.') }}</span><x-input-error :messages="$errors->get('form.notice_months')" /></label>
                    </div>
                    <details class="mt-4" @if ($editingId) open @endif>
                        <summary class="cursor-pointer text-sm font-medium text-indigo-600 dark:text-indigo-400">{{ __('More details (cover, deductible, claims number, debit)') }}</summary>
                        <div class="mt-3 grid gap-3 sm:grid-cols-6">
                            <label class="{{ $label }} sm:col-span-6">{{ __('Name') }}<input type="text" wire:model="form.title" class="{{ $input }}" placeholder="{{ __('made from kind and insurer if empty') }}"></label>
                            <label class="{{ $label }} sm:col-span-2">{{ __('Sum insured') }} (€)<input type="text" inputmode="decimal" wire:model="form.sum_insured" class="{{ $input }}"><x-input-error :messages="$errors->get('form.sum_insured')" /></label>
                            <label class="{{ $label }} sm:col-span-2">{{ __('Deductible') }} (€)<input type="text" inputmode="decimal" wire:model="form.deductible" class="{{ $input }}"><x-input-error :messages="$errors->get('form.deductible')" /></label>
                            <label class="{{ $label }} sm:col-span-2">{{ __('Insured since') }}<input type="date" wire:model="form.starts_on" class="{{ $input }}"></label>
                            <label class="{{ $label }} sm:col-span-2">{{ __('Who or what is insured') }}<input type="text" wire:model="form.insured" class="{{ $input }}" placeholder="{{ __('e.g. whole family') }}"></label>
                            <label class="{{ $label }} sm:col-span-2">{{ __('Phone for claims') }}<input type="tel" wire:model="form.claims_phone" class="{{ $input }}"></label>
                            <label class="{{ $label }} sm:col-span-2">{{ __('Contact person') }}<input type="text" wire:model="form.contact" class="{{ $input }}"></label>
                            <label class="{{ $label }} sm:col-span-6">{{ __('Debit in the bank bookings') }}
                                <select wire:model="form.payment_key" class="{{ $input }}">
                                    <option value="">–</option>
                                    @if ($form['payment_key'] !== '' && ! collect($payees)->contains('key', $form['payment_key']))
                                        <option value="{{ $form['payment_key'] }}">{{ $form['payment_key'] }}</option>
                                    @endif
                                    @foreach ($payees as $payee)
                                        <option value="{{ $payee['key'] }}">{{ $payee['name'] }} · {{ $euro($payee['amount']) }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="{{ $label }} sm:col-span-6">{{ __('Notes') }}<textarea wire:model="form.notes" rows="2" class="{{ $input }}"></textarea></label>
                        </div>
                    </details>
                    <div class="mt-4 flex gap-2">
                        <x-primary-button>{{ __('Save') }}</x-primary-button>
                        <x-secondary-button type="button" wire:click="cancel">{{ __('Cancel') }}</x-secondary-button>
                    </div>
                </form>
            @endif

            {{-- What needs attention --}}
            @if ($folder['deadlines'] !== [] || $folder['gaps'] !== [] || $folder['duplicates'] !== [])
                <section class="{{ $card }}">
                    <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Needs your attention') }}</h3>
                    <ul class="mt-2 divide-y divide-gray-100 text-sm dark:divide-gray-700">
                        @foreach ($folder['deadlines'] as $row)
                            <li class="flex flex-wrap items-center gap-2 py-2"><span class="min-w-0 flex-1 text-gray-800 dark:text-gray-200">⏰ {{ __(':name: cancel by :date', ['name' => $row['title'], 'date' => $date($row['cancel_by'])]) }} <span class="text-gray-500 dark:text-gray-400">({{ trans_choice(':count day left|:count days left', $row['days_left']) }})</span></span><button type="button" wire:click="toggle({{ $row['item_id'] }})" class="text-xs text-indigo-600 hover:underline dark:text-indigo-400">{{ __('Details') }}</button></li>
                        @endforeach
                        @foreach ($folder['gaps'] as $gap)
                            <li class="flex flex-wrap items-center gap-2 py-2"><span class="min-w-0 flex-1 text-gray-800 dark:text-gray-200">⚠️ {{ __('Missing: :name', ['name' => $gap['label']]) }}</span><button type="button" wire:click="start('{{ $gap['key'] }}')" class="text-xs text-indigo-600 hover:underline dark:text-indigo-400">+ {{ __('I have one') }}</button></li>
                        @endforeach
                        @foreach ($folder['duplicates'] as $name)
                            <li class="py-2 text-gray-800 dark:text-gray-200">👯 {{ __(':name exists twice – check whether you need both.', ['name' => $name]) }}</li>
                        @endforeach
                    </ul>
                </section>
            @endif

            {{-- Policies --}}
            <section class="space-y-3">
                @forelse ($folder['rows'] as $row)
                    <article wire:key="insurance-{{ $row['item_id'] }}" class="overflow-hidden rounded-2xl bg-white shadow-xs dark:bg-gray-800">
                        <button type="button" wire:click="toggle({{ $row['item_id'] }})" aria-expanded="{{ $openId === $row['item_id'] ? 'true' : 'false' }}" class="flex w-full items-center gap-4 p-4 text-left hover:bg-gray-50 dark:hover:bg-gray-700/40">
                            <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-gray-100 text-xl dark:bg-gray-700" aria-hidden="true">{{ $row['icon'] }}</span>
                            <span class="min-w-0 flex-1">
                                <span class="block font-medium text-gray-900 dark:text-gray-100">{{ $row['title'] }}</span>
                                <span lang="de" class="block hyphens-auto text-sm text-gray-500 dark:text-gray-400">{{ collect([str_contains($row['title'], $row['type_label']) ? null : $row['type_label'], $row['provider'] && ! str_contains($row['title'], $row['provider']) ? $row['provider'] : null, $row['sum_insured'] !== null ? __('Cover :amount', ['amount' => $euro($row['sum_insured'], 0)]) : null, count($row['attachments']) ? '📎 '.count($row['attachments']) : null])->filter()->implode(' · ') }}</span>
                                @if ($row['cancelled_to'])
                                    <span class="mt-1 inline-block rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-700 dark:bg-gray-700 dark:text-gray-300">{{ __('cancelled to :date', ['date' => $date($row['cancelled_to'])]) }}</span>
                                @elseif ($row['cancel_by'] && $row['days_left'] >= 0)
                                    <span @class(['mt-1 inline-block rounded-full px-2 py-0.5 text-xs', 'bg-amber-50 text-amber-900 dark:bg-amber-900/40 dark:text-amber-100' => $row['days_left'] <= 90, 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-300' => $row['days_left'] > 90])>{{ __('Cancel by :date', ['date' => $date($row['cancel_by'])]) }}</span>
                                @endif
                            </span>
                            <span class="shrink-0 text-right">
                                <span class="block font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $euro($row['premium']) }}</span>
                                <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $intervals[$row['interval']] ?? '' }}</span>
                            </span>
                        </button>

                        @if ($openId === $row['item_id'])
                            <div class="space-y-4 border-t border-gray-100 p-5 dark:border-gray-700">
                                <dl class="grid grid-cols-2 gap-3 text-sm sm:grid-cols-3">
                                    @foreach ([
                                        __('Policy number') => $row['policy_number'],
                                        __('Sum insured') => $row['sum_insured'] !== null ? $euro($row['sum_insured'], 0) : null,
                                        __('Deductible') => $row['deductible'] !== null ? $euro($row['deductible'], 0) : null,
                                        __('Who or what is insured') => $row['insured'],
                                        __('Insured since') => $date($row['starts_on']),
                                        __('Renews on (main due date)') => $date($row['renewal_on']),
                                        __('Contact person') => $row['contact'],
                                        __('Per year') => $euro($row['monthly'] * 12),
                                    ] as $term => $value)
                                        @continue($value === null || $value === '')
                                        <div><dt class="text-xs text-gray-500 dark:text-gray-400">{{ $term }}</dt><dd class="font-medium break-words text-gray-900 dark:text-gray-100">{{ $value }}</dd></div>
                                    @endforeach
                                    @if ($row['claims_phone'])
                                        <div><dt class="text-xs text-gray-500 dark:text-gray-400">{{ __('Phone for claims') }}</dt><dd><a href="tel:{{ preg_replace('/[^0-9+]/', '', $row['claims_phone']) }}" class="font-medium text-indigo-600 hover:underline dark:text-indigo-400">📞 {{ $row['claims_phone'] }}</a></dd></div>
                                    @endif
                                </dl>
                                @if ($row['notes'])<p class="whitespace-pre-line text-sm text-gray-700 dark:text-gray-300">{{ $row['notes'] }}</p>@endif

                                <div>
                                    <p class="text-sm font-medium text-gray-900 dark:text-gray-100">📎 {{ __('Documents') }}</p>
                                    <ul class="mt-1 space-y-1 text-sm">
                                        @foreach ($row['attachments'] as $attachment)
                                            <li wire:key="insurance-file-{{ $attachment->id }}"><a href="{{ $attachment->url() }}" target="_blank" rel="noopener" class="break-words text-indigo-600 hover:underline dark:text-indigo-400">{{ $attachment->original_name }}</a></li>
                                        @endforeach
                                    </ul>
                                    <label class="mt-2 inline-flex cursor-pointer items-center gap-2 rounded-lg border border-dashed border-gray-300 px-3 py-2 text-sm text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:text-gray-300 dark:hover:bg-gray-700 pointer-coarse:min-h-11"><input type="file" multiple wire:model="uploads" class="sr-only"><span wire:loading.remove wire:target="uploads">+ {{ __('Add policy or letter') }}</span><span wire:loading wire:target="uploads">{{ __('Uploading …') }}</span></label>
                                    <x-input-error :messages="$errors->get('uploads.*')" />
                                </div>

                                <div class="flex flex-wrap items-center gap-2">
                                    <x-secondary-button type="button" wire:click="edit({{ $row['item_id'] }})">✏️ {{ __('Edit') }}</x-secondary-button>
                                    @if ($canWriteLetters && ! $row['cancelled_to'])
                                        <a href="{{ route('letters.index', ['template' => 'cancellation', 'entry' => $row['item_id']]) }}" wire:navigate class="inline-flex items-center rounded-md border border-gray-300 bg-white px-4 py-2 text-xs font-semibold text-gray-700 shadow-xs hover:bg-gray-50 dark:border-gray-500 dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-gray-700">✉️ {{ __('Write cancellation') }}</a>
                                    @endif
                                    <a href="{{ $row['url'] }}" wire:navigate class="ms-auto text-sm text-indigo-600 hover:underline dark:text-indigo-400">{{ __('Open entry') }}</a>
                                </div>

                                @if ($row['cancelled_to'])
                                    <button type="button" wire:click="continueAgain({{ $row['item_id'] }})" class="text-sm text-indigo-600 hover:underline dark:text-indigo-400">↺ {{ __('It goes on after all') }}</button>
                                @else
                                    <form wire:submit="markCancelled({{ $row['item_id'] }})" class="flex flex-wrap items-end gap-2">
                                        <label class="{{ $label }}">{{ __('Cancelled to') }}<input type="date" wire:model="cancelTo" class="{{ $input }}"></label>
                                        <x-secondary-button type="submit">{{ __('Note as cancelled') }}</x-secondary-button>
                                        <x-input-error class="w-full" :messages="$errors->get('cancelTo')" />
                                    </form>
                                @endif
                            </div>
                        @endif
                    </article>
                @empty
                    @if (! $showForm)
                        <div class="{{ $card }} text-center">
                            <p class="text-gray-800 dark:text-gray-200">{{ __('No insurances yet.') }}</p>
                            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Add your policies: kind, insurer and premium are enough. Deadlines, cover and documents can follow later.') }}</p>
                            <x-primary-button type="button" wire:click="start" class="mt-4">+ {{ __('Add insurance') }}</x-primary-button>
                        </div>
                    @endif
                @endforelse
            </section>

            <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Insurances are entries of your contracts list: changes there show up here and the other way round.') }}</p>
        </div>
    </div>
</div>
