<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\FinanceDashboard;
use App\Models\FinancialReport;
use App\Models\FinancialReportRun;
use App\Models\PaperlessInstance;
use App\Support\Finance\FinanceScope;
use App\Support\Finance\Reports\ReportPeriod;
use App\Support\Finance\Reports\ReportRunner;
use App\Support\Finance\Reports\ReportSections;
use App\Support\Finance\ScopeChoices;
use App\Support\Paperless\PaperlessClient;
use App\Support\Paperless\PaperlessException;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/**
 * Report builder: put a finance report together from sections, look at it, create it as PDF, have it
 * created on a schedule and filed in paperless.
 */
new #[Layout('layouts.app')] class extends Component
{
    use InteractsWithHousehold;

    /** "list", "edit" or "preview". */
    public string $mode = 'list';

    public ?int $editingId = null;

    /** @var array<string, mixed> */
    public array $form = [];

    /** @var array<int, string> */
    public array $tags = [];

    /** @var array<int, string> */
    public array $correspondents = [];

    /** @var array<int, string> */
    public array $documentTypes = [];

    public bool $paperlessFailed = false;

    public function mount(): void
    {
        $this->resolveHousehold();
        $this->form = $this->blank();
    }

    /**
     * @return array<string, mixed>
     */
    private function blank(): array
    {
        return [
            'name' => '', 'intro' => '', 'period' => 'last_month', 'custom_from' => '', 'custom_to' => '', 'sections' => [], 'scope' => ScopeChoices::ticked($this->currentUser(), new FinanceScope), 'compare' => true,
            'frequency' => FinancialReport::MANUAL, 'first_run_on' => today()->addMonthNoOverflow()->startOfMonth()->toDateString(), 'run_time' => '07:00', 'notify' => true,
            'to_paperless' => false, 'paperless_instance_id' => '', 'paperless_tag_ids' => [], 'paperless_correspondent_id' => '', 'paperless_document_type_id' => '',
        ];
    }

    public function start(?string $preset = null): void
    {
        $this->resetValidation();
        $this->editingId = null;
        $this->form = $this->blank();

        if ($preset !== null) {
            $chosen = ReportSections::presets()[$preset] ?? abort(404);
            $this->form = array_merge($this->form, ['name' => $chosen['name'], 'period' => $chosen['period'], 'sections' => ReportSections::clean($this->currentUser(), $chosen['sections'])]);
        }

        $this->mode = 'edit';
    }

    public function edit(int $id): void
    {
        $report = $this->find($id);
        $this->resetValidation();
        $this->editingId = $report->id;
        $this->form = [
            'name' => $report->name,
            'intro' => (string) $report->intro,
            'period' => $report->period,
            'custom_from' => (string) $report->custom_from?->toDateString(),
            'custom_to' => (string) $report->custom_to?->toDateString(),
            'sections' => ReportSections::clean($this->currentUser(), $report->sections),
            'scope' => ScopeChoices::ticked($this->currentUser(), $report->financeScope()->ownedBy($this->currentUser())),
            'compare' => (bool) ($report->options['compare'] ?? false),
            'frequency' => $report->frequency,
            'first_run_on' => (string) ($report->first_run_on?->toDateString() ?? $this->blank()['first_run_on']),
            'run_time' => $report->run_time,
            'notify' => $report->notify,
            'to_paperless' => $report->to_paperless,
            'paperless_instance_id' => (string) $report->paperless_instance_id,
            'paperless_tag_ids' => array_map('intval', $report->paperless_tag_ids ?? []),
            'paperless_correspondent_id' => (string) $report->paperless_correspondent_id,
            'paperless_document_type_id' => (string) $report->paperless_document_type_id,
        ];
        $this->mode = 'edit';

        if ($report->to_paperless) {
            $this->loadPaperless();
        }
    }

    public function duplicate(int $id): void
    {
        $this->edit($id);
        $this->editingId = null;
        $this->form['name'] = __(':name (copy)', ['name' => $this->form['name']]);
        // Two reports with the same schedule are hardly ever wanted.
        $this->form['frequency'] = FinancialReport::MANUAL;
    }

    /**
     * Counts the same as one of the member's dashboards.
     */
    public function takeScope(int $dashboardId): void
    {
        $dashboard = FinanceDashboard::where('user_id', $this->currentUser()->id)->find($dashboardId) ?? abort(404);
        $this->form['scope'] = ScopeChoices::ticked($this->currentUser(), $dashboard->financeScope()->ownedBy($this->currentUser()));
    }

    public function toggleSection(string $key): void
    {
        abort_unless(isset(ReportSections::availableTo($this->currentUser())[$key]), 404);
        $this->form['sections'] = in_array($key, $this->form['sections'], true)
            ? array_values(array_diff($this->form['sections'], [$key]))
            : [...$this->form['sections'], $key];
    }

    public function moveSection(string $key, int $by): void
    {
        $sections = array_values($this->form['sections']);
        $index = array_search($key, $sections, true);
        $target = $index === false ? -1 : $index + ($by < 0 ? -1 : 1);

        if ($index === false || ! isset($sections[$target])) {
            return;
        }

        [$sections[$index], $sections[$target]] = [$sections[$target], $sections[$index]];
        $this->form['sections'] = $sections;
    }

    public function toggleTag(int $tagId): void
    {
        $chosen = array_map('intval', $this->form['paperless_tag_ids']);
        $this->form['paperless_tag_ids'] = in_array($tagId, $chosen, true) ? array_values(array_diff($chosen, [$tagId])) : [...$chosen, $tagId];
    }

    public function updated(string $property): void
    {
        if ($property === 'form.paperless_instance_id') {
            $this->form['paperless_tag_ids'] = [];
            $this->form['paperless_correspondent_id'] = '';
            $this->form['paperless_document_type_id'] = '';
        }

        if (in_array($property, ['form.to_paperless', 'form.paperless_instance_id'], true) && $this->form['to_paperless']) {
            $this->loadPaperless();
        }
    }

    /**
     * Tags, correspondents and document types to choose from; without a connection the report can still be saved.
     */
    private function loadPaperless(): void
    {
        $this->reset('tags', 'correspondents', 'documentTypes', 'paperlessFailed');
        $user = $this->currentUser();
        $instance = PaperlessInstance::query()->availableTo($user)->find($this->form['paperless_instance_id'] ?: null) ?? PaperlessInstance::defaultFor($user);

        if (! $instance) {
            return;
        }

        $this->form['paperless_instance_id'] = (string) $instance->id;

        try {
            $client = PaperlessClient::for($instance, $user);
            $this->tags = $client->tags();
            $this->correspondents = $client->correspondents();
            $this->documentTypes = $client->documentTypes();
        } catch (PaperlessException) {
            $this->paperlessFailed = true;
        }
    }

    public function save(): void
    {
        $report = $this->store();
        $this->mode = 'list';
        $this->dispatch('toast', message: __('":name" saved.', ['name' => $report->name]));
    }

    public function saveAndRun(ReportRunner $runner): void
    {
        $report = $this->store();
        $this->mode = 'list';
        $this->execute($runner, $report);
    }

    public function run(int $id, ReportRunner $runner): void
    {
        $this->execute($runner, $this->find($id));
    }

    public function preview(): void
    {
        $this->validated();
        $this->mode = 'preview';
    }

    public function pause(int $id): void
    {
        $report = $this->find($id);
        $report->update(['next_run_at' => $report->next_run_at ? null : $report->nextRunAfter(now())]);
    }

    public function delete(int $id): void
    {
        $this->find($id)->delete();
        $this->mode = 'list';
    }

    public function deleteRun(int $id): void
    {
        (FinancialReportRun::where('user_id', $this->currentUser()->id)->find($id) ?? abort(404))->delete();
    }

    private function execute(ReportRunner $runner, FinancialReport $report): void
    {
        $run = $runner->run($report);
        $this->dispatch('toast', message: match (true) {
            $run->path === null => __('The report could not be created. Please try again.'),
            $run->paperless_status === FinancialReportRun::UPLOADED => __('Report created and filed in paperless.'),
            $run->paperless_status === FinancialReportRun::QUEUED => __('Report created. paperless was not reachable, the upload follows automatically.'),
            default => __('Report created.'),
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(): array
    {
        $user = $this->currentUser();
        $scheduled = $this->form['frequency'] !== FinancialReport::MANUAL;

        return $this->validate([
            'form.name' => ['required', 'string', 'max:120'],
            'form.intro' => ['nullable', 'string', 'max:3000'],
            'form.period' => ['required', Rule::in(array_keys(ReportPeriod::options()))],
            'form.custom_from' => ['nullable', 'required_if:form.period,custom', 'date'],
            'form.custom_to' => ['nullable', 'required_if:form.period,custom', 'date', 'after_or_equal:form.custom_from'],
            'form.sections' => ['required', 'array', 'min:1'],
            'form.sections.*' => ['string', Rule::in(array_keys(ReportSections::availableTo($user)))],
            'form.scope' => ['array'],
            'form.compare' => ['boolean'],
            'form.frequency' => ['required', Rule::in(FinancialReport::FREQUENCIES)],
            'form.first_run_on' => $scheduled ? ['required', 'date', ...($this->form['frequency'] === FinancialReport::ONCE ? ['after_or_equal:today'] : [])] : ['nullable'],
            'form.run_time' => ['required', 'date_format:H:i'],
            'form.notify' => ['boolean'],
            'form.to_paperless' => ['boolean'],
            'form.paperless_instance_id' => ['nullable', Rule::in(PaperlessInstance::query()->availableTo($user)->pluck('id')->map(fn (int $id) => (string) $id)->all())],
            'form.paperless_tag_ids' => ['array'],
            'form.paperless_tag_ids.*' => ['integer'],
            'form.paperless_correspondent_id' => ['nullable', 'integer'],
            'form.paperless_document_type_id' => ['nullable', 'integer'],
        ], messages: ['form.sections.required' => __('Choose at least one section.')], attributes: [
            'form.name' => __('Name'), 'form.custom_from' => __('From'), 'form.custom_to' => __('Until'), 'form.first_run_on' => __('Date'), 'form.run_time' => __('Time'),
        ])['form'];
    }

    private function store(): FinancialReport
    {
        $data = $this->validated();
        $report = $this->fillReport($this->editingId ? $this->find($this->editingId) : new FinancialReport(['user_id' => $this->currentUser()->id, 'household_id' => $this->householdId]), $data);
        $report->next_run_at = $report->nextRunAfter(now());
        $report->save();
        $this->editingId = $report->id;

        return $report;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function fillReport(FinancialReport $report, array $data): FinancialReport
    {
        $custom = $data['period'] === ReportPeriod::CUSTOM;

        return $report->fill([
            'name' => trim($data['name']),
            'intro' => trim((string) $data['intro']) ?: null,
            'period' => $data['period'],
            'custom_from' => $custom ? $data['custom_from'] : null,
            'custom_to' => $custom ? $data['custom_to'] : null,
            'sections' => array_values($data['sections']),
            'account_ids' => null,
            'options' => ['compare' => (bool) $data['compare'], 'scope' => ScopeChoices::fromTicked($this->currentUser(), $data['scope'])->toArray()],
            'frequency' => $data['frequency'],
            'first_run_on' => $data['frequency'] === FinancialReport::MANUAL ? null : $data['first_run_on'],
            'run_time' => $data['run_time'],
            'notify' => (bool) $data['notify'],
            'to_paperless' => (bool) $data['to_paperless'],
            'paperless_instance_id' => ($data['paperless_instance_id'] ?? '') ?: null,
            'paperless_tag_ids' => array_map('intval', array_values($data['paperless_tag_ids'] ?? [])),
            'paperless_correspondent_id' => ($data['paperless_correspondent_id'] ?? '') ?: null,
            'paperless_document_type_id' => ($data['paperless_document_type_id'] ?? '') ?: null,
        ]);
    }

    private function find(int $id): FinancialReport
    {
        return FinancialReport::where('user_id', $this->currentUser()->id)->find($id) ?? abort(404);
    }

    public function with(ReportRunner $runner): array
    {
        $user = $this->currentUser();
        $preview = null;

        if ($this->mode === 'preview') {
            $report = $this->fillReport(new FinancialReport(['user_id' => $user->id, 'household_id' => $this->householdId]), $this->form);
            $preview = ['report' => $report, 'user' => $user] + $runner->data($report, $user);
        }

        return [
            'reports' => $this->mode === 'list' ? FinancialReport::where('user_id', $user->id)->orderBy('name')->get() : collect(),
            'runs' => $this->mode === 'list' ? FinancialReportRun::where('user_id', $user->id)->orderByDesc('id')->limit(40)->get() : collect(),
            'presets' => ReportSections::presets(),
            'available' => ReportSections::availableTo($user),
            'groups' => ReportSections::groups(),
            'periods' => ReportPeriod::options(),
            'frequencies' => FinancialReport::frequencies(),
            'choices' => $this->mode === 'edit' ? ScopeChoices::for($user, (int) $this->householdId) : null,
            'dashboards' => $this->mode === 'edit' ? FinanceDashboard::where('user_id', $user->id)->orderBy('position')->get(['id', 'name', 'icon']) : collect(),
            'instances' => $this->mode === 'edit' ? PaperlessInstance::query()->availableTo($user)->orderBy('name')->get() : collect(),
            'preview' => $preview,
        ];
    }
}; ?>

@php
    $input = 'mt-1 block w-full rounded-lg border-gray-300 text-sm shadow-xs dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200';
    $label = 'text-sm text-gray-700 dark:text-gray-300';
    $card = 'rounded-2xl bg-white p-5 shadow-xs dark:bg-gray-800';
    $check = 'rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600 dark:bg-gray-900';
    $paperlessText = ['uploaded' => '🗂️ '.__('in paperless'), 'queued' => '⏳ '.__('on its way to paperless'), 'failed' => '⚠️ '.__('not in paperless')];
@endphp

<div x-on:page-primary.window="$wire.start()">
    <x-slot name="header">
        <div class="flex items-center justify-between gap-3">
            <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">{{ __('Finance reports') }}</h2>
            <x-primary-button type="button" x-on:click="$dispatch('page-primary')" class="shrink-0">+ {{ __('New report') }}</x-primary-button>
        </div>
    </x-slot>

    <div class="py-6">
        <div class="mx-auto max-w-5xl space-y-5 px-4 sm:px-6 lg:px-8">
            @if ($mode === 'list')
                @if ($reports->isNotEmpty())
                    <section class="space-y-3">
                        @foreach ($reports as $report)
                            <article wire:key="report-{{ $report->id }}" class="{{ $card }}">
                                <div class="flex flex-wrap items-start gap-3">
                                    <div class="min-w-0 flex-1">
                                        <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ $report->name }}</h3>
                                        <p class="mt-0.5 text-sm text-gray-600 dark:text-gray-300">{{ $periods[$report->period] ?? $report->period }} · {{ trans_choice(':count section|:count sections', count($report->sections)) }}</p>
                                        <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">
                                            @if ($report->next_run_at)
                                                🔁 {{ $frequencies[$report->frequency] }} · {{ __('next on :date', ['date' => $report->next_run_at->translatedFormat('j. F Y, H:i')]) }}
                                            @elseif ($report->frequency === \App\Models\FinancialReport::ONCE)
                                                ✓ {{ __('One-off date has passed') }}
                                            @elseif ($report->frequency !== \App\Models\FinancialReport::MANUAL)
                                                ⏸ {{ __('Paused') }}
                                            @endif
                                            @if ($report->to_paperless) · 🗂️ {{ __('goes to paperless') }}@endif
                                        </p>
                                    </div>
                                    <x-primary-button type="button" wire:click="run({{ $report->id }})" wire:loading.attr="disabled" wire:target="run({{ $report->id }})"><span wire:loading.remove wire:target="run({{ $report->id }})">{{ __('Create now') }}</span><span wire:loading wire:target="run({{ $report->id }})">{{ __('Creating …') }}</span></x-primary-button>
                                </div>
                                <div class="mt-3 flex flex-wrap gap-x-4 gap-y-1 text-sm">
                                    <button type="button" wire:click="edit({{ $report->id }})" class="text-indigo-600 hover:underline dark:text-indigo-400">{{ __('Edit') }}</button>
                                    <button type="button" wire:click="duplicate({{ $report->id }})" class="text-indigo-600 hover:underline dark:text-indigo-400">{{ __('Duplicate') }}</button>
                                    @if ($report->next_run_at || $report->nextRunAfter(now()))
                                        <button type="button" wire:click="pause({{ $report->id }})" class="text-indigo-600 hover:underline dark:text-indigo-400">{{ $report->next_run_at ? __('Pause schedule') : __('Resume schedule') }}</button>
                                    @endif
                                    <button type="button" wire:click="delete({{ $report->id }})" wire:confirm="{{ __('Delete this report and all PDFs created from it? Copies in paperless stay.') }}" class="ms-auto text-red-600 hover:underline dark:text-red-400">{{ __('Delete') }}</button>
                                </div>
                            </article>
                        @endforeach
                    </section>
                @endif

                <section class="{{ $card }}">
                    <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ $reports->isEmpty() ? __('Start with a template') : __('More templates') }}</h3>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ __('Everything can be changed afterwards: sections, order, period and schedule.') }}</p>
                    <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        @foreach ($presets as $key => $preset)
                            <button type="button" wire:click="start('{{ $key }}')" class="rounded-xl p-4 text-left ring-1 ring-gray-200 hover:bg-gray-50 dark:ring-gray-700 dark:hover:bg-gray-700"><span class="font-medium text-gray-900 dark:text-gray-100">{{ $preset['icon'] }} {{ $preset['name'] }}</span><span class="mt-1 block text-sm text-gray-500 dark:text-gray-400">{{ $preset['text'] }}</span></button>
                        @endforeach
                    </div>
                </section>

                @if ($runs->isNotEmpty())
                    <section class="{{ $card }}">
                        <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Created reports') }}</h3>
                        <ul class="mt-2 divide-y divide-gray-100 text-sm dark:divide-gray-700">
                            @foreach ($runs as $run)
                                <li wire:key="run-{{ $run->id }}" class="flex flex-wrap items-center gap-x-4 gap-y-1 py-2.5">
                                    <span class="min-w-0 flex-1">
                                        @if ($run->path)
                                            <a href="{{ route('finance-reports.download', $run) }}" target="_blank" rel="noopener" class="font-medium text-gray-900 hover:underline dark:text-gray-100">{{ $run->title }}</a>
                                        @else
                                            <span class="font-medium text-gray-900 dark:text-gray-100">⚠️ {{ $run->title }}</span>
                                        @endif
                                        <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $run->created_at->format('d.m.Y H:i') }} · {{ $run->scheduled ? __('on schedule') : __('by hand') }}@if (! $run->path) · {{ __('failed') }}@endif @if ($run->paperless_status) · {{ $paperlessText[$run->paperless_status] ?? '' }}@endif</span>
                                    </span>
                                    @if ($run->path)<a href="{{ route('finance-reports.download', ['run' => $run, 'download' => 1]) }}" class="text-indigo-600 hover:underline dark:text-indigo-400">{{ __('Download') }}</a>@endif
                                    <button type="button" wire:click="deleteRun({{ $run->id }})" wire:confirm="{{ __('Delete this PDF?') }}" class="text-red-600 hover:underline dark:text-red-400">{{ __('Delete') }}</button>
                                </li>
                            @endforeach
                        </ul>
                    </section>
                @endif
            @elseif ($mode === 'preview')
                <div class="flex flex-wrap items-center gap-2">
                    <x-secondary-button type="button" wire:click="$set('mode', 'edit')">← {{ __('Back to editing') }}</x-secondary-button>
                    <x-primary-button type="button" wire:click="saveAndRun">{{ __('Save and create PDF') }}</x-primary-button>
                </div>
                <section class="overflow-x-auto rounded-2xl bg-white p-5 text-sm shadow-xs sm:p-8">
                    @include('finance.reports.styles')
                    <div class="min-w-[34rem]">@include('finance.reports.body', $preview)</div>
                </section>
            @else
                <form wire:submit="save" class="space-y-5">
                    <section class="{{ $card }}">
                        <div class="grid gap-3 sm:grid-cols-6">
                            <label class="{{ $label }} sm:col-span-3">{{ __('Name') }}<input type="text" wire:model="form.name" class="{{ $input }}" placeholder="{{ __('e.g. monthly report') }}"><x-input-error :messages="$errors->get('form.name')" /></label>
                            <label class="{{ $label }} sm:col-span-3">{{ __('Period') }}
                                <select wire:model.live="form.period" class="{{ $input }}">
                                    @foreach ($periods as $key => $period)
                                        <option value="{{ $key }}">{{ $period }}</option>
                                    @endforeach
                                </select>
                            </label>
                            @if ($form['period'] === 'custom')
                                <label class="{{ $label }} sm:col-span-3">{{ __('From') }}<input type="date" wire:model="form.custom_from" class="{{ $input }}"><x-input-error :messages="$errors->get('form.custom_from')" /></label>
                                <label class="{{ $label }} sm:col-span-3">{{ __('Until') }}<input type="date" wire:model="form.custom_to" class="{{ $input }}"><x-input-error :messages="$errors->get('form.custom_to')" /></label>
                            @endif
                            <label class="{{ $label }} sm:col-span-6">{{ __('Introduction (optional)') }}<textarea wire:model="form.intro" rows="2" class="{{ $input }}" placeholder="{{ __('Text at the start of the report') }}"></textarea></label>
                            <label class="flex items-center gap-2 {{ $label }} sm:col-span-6"><input type="checkbox" wire:model="form.compare" class="{{ $check }}">{{ __('Compare with the period before') }}</label>
                        </div>
                    </section>

                    <details class="{{ $card }}" @if ($editingId) open @endif>
                        <summary class="cursor-pointer font-semibold text-gray-900 dark:text-gray-100">{{ __('What counts in this report?') }}</summary>
                        @if ($dashboards->isNotEmpty())
                            <label class="mt-3 block {{ $label }}">{{ __('Same as a dashboard') }}
                                <select x-on:change="$event.target.value && $wire.takeScope(parseInt($event.target.value)); $event.target.value = ''" class="{{ $input }} sm:max-w-sm"><option value="">{{ __('Choose …') }}</option>@foreach ($dashboards as $dashboard)<option value="{{ $dashboard->id }}">{{ trim($dashboard->icon.' '.$dashboard->name) }}</option>@endforeach</select>
                            </label>
                        @endif
                        <div class="mt-4">@include('finance.scope-fields', ['model' => 'form.scope', 'selected' => $form['scope']])</div>
                    </details>

                    <div class="grid items-start gap-5 lg:grid-cols-2">
                        <section class="{{ $card }}">
                            <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Sections to choose from') }}</h3>
                            @foreach ($groups as $group => $heading)
                                @php($inGroup = array_filter($available, fn (array $section) => $section['group'] === $group))
                                @continue($inGroup === [])
                                <h4 class="mt-4 text-sm font-medium text-gray-500 dark:text-gray-400">{{ $heading }}</h4>
                                <ul class="mt-1">
                                    @foreach ($inGroup as $key => $section)
                                        <li wire:key="section-{{ $key }}"><label class="flex cursor-pointer items-start gap-3 rounded-lg px-2 py-2 hover:bg-gray-50 dark:hover:bg-gray-700/50"><input type="checkbox" wire:click="toggleSection('{{ $key }}')" @checked(in_array($key, $form['sections'], true)) class="mt-0.5 {{ $check }}"><span class="min-w-0 text-sm"><span class="text-gray-900 dark:text-gray-100">{{ $section['label'] }}</span><span class="block text-xs text-gray-500 dark:text-gray-400">{{ $section['text'] }}</span></span></label></li>
                                    @endforeach
                                </ul>
                            @endforeach
                        </section>

                        <div class="space-y-5">
                            <section class="{{ $card }}">
                                <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Your report') }}</h3>
                                <x-input-error :messages="$errors->get('form.sections')" />
                                <ol class="mt-2 divide-y divide-gray-100 text-sm dark:divide-gray-700">
                                    @forelse ($form['sections'] as $key)
                                        <li wire:key="chosen-{{ $key }}" class="flex items-center gap-1 py-1.5">
                                            <span class="w-6 shrink-0 tabular-nums text-gray-500 dark:text-gray-400">{{ $loop->iteration }}</span>
                                            <span class="min-w-0 flex-1 text-gray-900 dark:text-gray-100">{{ $available[$key]['label'] ?? $key }}</span>
                                            <button type="button" wire:click="moveSection('{{ $key }}', -1)" @disabled($loop->first) class="flex h-9 w-9 items-center justify-center rounded-md text-gray-600 hover:bg-gray-100 disabled:opacity-30 dark:text-gray-300 dark:hover:bg-gray-700" aria-label="{{ __('Move up') }}">↑</button>
                                            <button type="button" wire:click="moveSection('{{ $key }}', 1)" @disabled($loop->last) class="flex h-9 w-9 items-center justify-center rounded-md text-gray-600 hover:bg-gray-100 disabled:opacity-30 dark:text-gray-300 dark:hover:bg-gray-700" aria-label="{{ __('Move down') }}">↓</button>
                                            <button type="button" wire:click="toggleSection('{{ $key }}')" class="flex h-9 w-9 items-center justify-center rounded-md text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-700" aria-label="{{ __('Remove') }}">✕</button>
                                        </li>
                                    @empty
                                        <li class="py-2 text-gray-500 dark:text-gray-400">{{ __('Choose at least one section.') }}</li>
                                    @endforelse
                                </ol>
                            </section>

                            <section class="{{ $card }}">
                                <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('Create automatically') }}</h3>
                                <div class="mt-3 grid gap-3 sm:grid-cols-2">
                                    <label class="{{ $label }} sm:col-span-2">{{ __('How often?') }}
                                        <select wire:model.live="form.frequency" class="{{ $input }}">
                                            @foreach ($frequencies as $key => $frequency)
                                                <option value="{{ $key }}">{{ $frequency }}</option>
                                            @endforeach
                                        </select>
                                    </label>
                                    @if ($form['frequency'] !== 'none')
                                        <label class="{{ $label }}">{{ $form['frequency'] === 'once' ? __('On this date') : __('First time on') }}<input type="date" wire:model="form.first_run_on" class="{{ $input }}"><x-input-error :messages="$errors->get('form.first_run_on')" /></label>
                                        <label class="{{ $label }}">{{ __('Time') }}<input type="time" wire:model="form.run_time" class="{{ $input }}"><x-input-error :messages="$errors->get('form.run_time')" /></label>
                                        <label class="flex items-center gap-2 {{ $label }} sm:col-span-2"><input type="checkbox" wire:model="form.notify" class="{{ $check }}">{{ __('Notify me when it is ready') }}</label>
                                    @endif
                                </div>
                            </section>

                            <section class="{{ $card }}">
                                <h3 class="font-semibold text-gray-900 dark:text-gray-100">{{ __('File in paperless') }}</h3>
                                @if ($instances->isEmpty())
                                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ __('No paperless connection set up yet.') }} <a href="{{ route('profile') }}" wire:navigate class="text-indigo-600 underline dark:text-indigo-400">{{ __('To the settings') }}</a></p>
                                @else
                                    <label class="mt-3 flex items-center gap-2 {{ $label }}"><input type="checkbox" wire:model.live="form.to_paperless" class="{{ $check }}">{{ __('Save every created report in paperless') }}</label>
                                    @if ($form['to_paperless'])
                                        <div class="mt-3 grid gap-3 sm:grid-cols-2">
                                            @if ($instances->count() > 1)
                                                <label class="{{ $label }} sm:col-span-2">{{ __('paperless instance') }}
                                                    <select wire:model.live="form.paperless_instance_id" class="{{ $input }}">
                                                        @foreach ($instances as $instance)
                                                            <option value="{{ $instance->id }}">{{ $instance->name }}</option>
                                                        @endforeach
                                                    </select>
                                                </label>
                                            @endif
                                            @if ($paperlessFailed)
                                                <p class="text-xs text-amber-700 sm:col-span-2 dark:text-amber-300">{{ __('paperless is not reachable, so tags cannot be chosen right now. The report is filed anyway as soon as the connection is back.') }}</p>
                                            @endif
                                            @if ($correspondents !== [])
                                                <label class="{{ $label }}">{{ __('Correspondent') }}<select wire:model="form.paperless_correspondent_id" class="{{ $input }}"><option value="">–</option>@foreach ($correspondents as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select></label>
                                            @endif
                                            @if ($documentTypes !== [])
                                                <label class="{{ $label }}">{{ __('Type of document') }}<select wire:model="form.paperless_document_type_id" class="{{ $input }}"><option value="">–</option>@foreach ($documentTypes as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select></label>
                                            @endif
                                            @if ($tags !== [])
                                                <div class="sm:col-span-2">
                                                    <p class="{{ $label }}">{{ __('Tags') }}</p>
                                                    <div class="mt-1 flex max-h-40 flex-wrap gap-1.5 overflow-y-auto">
                                                        @foreach ($tags as $id => $name)
                                                            @php($chosen = in_array($id, $form['paperless_tag_ids'], true))
                                                            <button type="button" wire:key="tag-{{ $id }}" wire:click="toggleTag({{ $id }})" aria-pressed="{{ $chosen ? 'true' : 'false' }}" @class(['rounded-full px-3 py-1 text-xs ring-1', 'bg-indigo-600 text-white ring-indigo-600' => $chosen, 'text-gray-700 ring-gray-300 hover:bg-gray-50 dark:text-gray-300 dark:ring-gray-600 dark:hover:bg-gray-700' => ! $chosen])>{{ $name }}</button>
                                                        @endforeach
                                                    </div>
                                                </div>
                                            @endif
                                        </div>
                                    @endif
                                @endif
                            </section>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <x-primary-button>{{ __('Save') }}</x-primary-button>
                        <x-secondary-button type="button" wire:click="preview">👁 {{ __('Preview') }}</x-secondary-button>
                        <x-secondary-button type="button" wire:click="saveAndRun" wire:loading.attr="disabled">{{ __('Save and create PDF') }}</x-secondary-button>
                        <x-secondary-button type="button" wire:click="$set('mode', 'list')">{{ __('Cancel') }}</x-secondary-button>
                    </div>
                </form>
            @endif
        </div>
    </div>
</div>
