<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\FinanceDashboard;
use App\Models\FinancialReport;
use App\Models\FinancialReportRun;
use App\Models\Household;
use App\Models\PaperlessInstance;
use App\Support\Finance\DashboardPresenter;
use App\Support\Finance\FinanceScope;
use App\Support\Finance\Reports\ReportPeriod;
use App\Support\Finance\Reports\ReportRunner;
use App\Support\Finance\Reports\ReportSections;
use App\Support\Finance\ScopeChoices;
use App\Support\Paperless\PaperlessClient;
use App\Support\Paperless\PaperlessException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Finance reports for the app: put together from sections, looked at, created as PDF, scheduled and
 * filed in paperless.
 */
class FinanceReportsController extends ApiController
{
    public function __construct(private ReportRunner $runner) {}

    public function index(): JsonResponse
    {
        $user = $this->user();
        $household = $this->household();
        $labels = fn (array $options): array => array_map(fn (int|string $key, string $label): array => ['key' => (string) $key, 'label' => $label], array_keys($options), $options);

        return $this->ok([
            'reports' => FinancialReport::where('user_id', $user->id)->orderBy('name')->get()->map(fn (FinancialReport $report): array => $this->present($report))->values()->all(),
            'runs' => FinancialReportRun::where('user_id', $user->id)->orderByDesc('id')->limit(40)->get()->map(fn (FinancialReportRun $run): array => $this->presentRun($run))->values()->all(),
            'presets' => collect(ReportSections::presets())->map(fn (array $preset, string $key): array => ['key' => $key, 'icon' => $preset['icon'], 'name' => $preset['name'], 'text' => $preset['text'], 'period' => $preset['period'], 'sections' => ReportSections::clean($user, $preset['sections'])])->values()->all(),
            'groups' => $labels(ReportSections::groups()),
            'sections' => collect(ReportSections::availableTo($user))->map(fn (array $section, string $key): array => ['key' => $key, 'group' => $section['group'], 'label' => $section['label'], 'text' => $section['text']])->values()->all(),
            'periods' => $labels(ReportPeriod::options()),
            'frequencies' => $labels(FinancialReport::frequencies()),
            'instances' => PaperlessInstance::query()->availableTo($user)->orderBy('name')->get()->map(fn (PaperlessInstance $instance): array => ['id' => $instance->id, 'name' => $instance->name])->values()->all(),
            'dashboards' => FinanceDashboard::where('user_id', $user->id)->orderBy('position')->get()->map(fn (FinanceDashboard $dashboard): array => ['id' => $dashboard->id, 'name' => $dashboard->name, 'icon' => $dashboard->icon, 'scope' => ScopeChoices::ticked($user, $dashboard->financeScope()->ownedBy($user))])->values()->all(),
            'choices' => DashboardPresenter::choices($user, $household->id),
            'everything' => ScopeChoices::ticked($user, new FinanceScope),
        ]);
    }

    /**
     * Tags, correspondents and document types of a paperless connection.
     */
    public function paperless(int $instance): JsonResponse
    {
        $user = $this->user();
        $model = PaperlessInstance::query()->availableTo($user)->findOrFail($instance);
        $named = fn (array $rows): array => array_map(fn (int $id, string $name): array => ['id' => $id, 'name' => $name], array_keys($rows), $rows);

        try {
            $client = PaperlessClient::for($model, $user);

            return $this->ok(['tags' => $named($client->tags()), 'correspondents' => $named($client->correspondents()), 'document_types' => $named($client->documentTypes())]);
        } catch (PaperlessException) {
            abort(502, __('paperless is not reachable.'));
        }
    }

    public function store(Request $request): JsonResponse
    {
        return $this->ok($this->save($request, $this->blank()), 201);
    }

    public function update(Request $request, int $report): JsonResponse
    {
        return $this->ok($this->save($request, $this->find($report)));
    }

    public function destroy(int $report): JsonResponse
    {
        $this->find($report)->delete();

        return $this->ok();
    }

    /**
     * Stops the schedule or starts it again.
     */
    public function pause(int $report): JsonResponse
    {
        $model = $this->find($report);
        $model->update(['next_run_at' => $model->next_run_at ? null : $model->nextRunAfter(now())]);

        return $this->ok($this->present($model));
    }

    public function run(int $report): JsonResponse
    {
        $run = $this->runner->run($this->find($report));
        abort_if($run->path === null, 500, __('The report could not be created. Please try again.'));

        return $this->ok($this->presentRun($run->refresh()), 201);
    }

    /**
     * The report as PDF without saving anything.
     */
    public function preview(Request $request): Response
    {
        $report = $this->fill($this->blank(), $this->validated($request));

        return response($this->runner->pdf($report, $this->user()), 200, $this->headers() + ['Content-Disposition' => 'inline; filename="vorschau.pdf"']);
    }

    public function file(int $run): StreamedResponse
    {
        $model = $this->findRun($run);
        abort_unless($model->path && Storage::disk(FinancialReportRun::DISK)->exists($model->path), 404);

        return Storage::disk(FinancialReportRun::DISK)->response($model->path, (Str::slug($model->title) ?: 'report').'.pdf', $this->headers());
    }

    public function destroyRun(int $run): JsonResponse
    {
        $this->findRun($run)->delete();

        return $this->ok();
    }

    /**
     * @return array<string, mixed>
     */
    private function save(Request $request, FinancialReport $report): array
    {
        // What the app left out of an existing report stays as it is.
        $known = $report->exists ? $report->only(['intro', 'paperless_instance_id', 'paperless_tag_ids', 'paperless_correspondent_id', 'paperless_document_type_id']) : [];
        $this->fill($report, $this->validated($request) + $known);
        $report->next_run_at = $report->nextRunAfter(now());
        $report->save();

        return $this->present($report);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        $user = $this->user();
        $frequency = $request->input('frequency');

        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'intro' => ['nullable', 'string', 'max:3000'],
            'period' => ['required', Rule::in(array_keys(ReportPeriod::options()))],
            'custom_from' => ['nullable', 'required_if:period,custom', 'date'],
            'custom_to' => ['nullable', 'required_if:period,custom', 'date', 'after_or_equal:custom_from'],
            'sections' => ['required', 'array', 'min:1'],
            'sections.*' => ['string', Rule::in(array_keys(ReportSections::availableTo($user)))],
            'scope' => ['required', 'array'],
            'compare' => ['required', 'boolean'],
            'frequency' => ['required', Rule::in(FinancialReport::FREQUENCIES)],
            'first_run_on' => $frequency !== FinancialReport::MANUAL ? ['required', 'date', ...($frequency === FinancialReport::ONCE ? ['after_or_equal:today'] : [])] : ['nullable'],
            'run_time' => ['required', 'date_format:H:i'],
            'notify' => ['required', 'boolean'],
            'to_paperless' => ['required', 'boolean'],
            'paperless_instance_id' => ['nullable', Rule::in(PaperlessInstance::query()->availableTo($user)->pluck('id')->all())],
            'paperless_tag_ids' => ['nullable', 'array'],
            'paperless_tag_ids.*' => ['integer'],
            'paperless_correspondent_id' => ['nullable', 'integer'],
            'paperless_document_type_id' => ['nullable', 'integer'],
        ], messages: ['sections.required' => __('Choose at least one section.')], attributes: [
            'name' => __('Name'), 'custom_from' => __('From'), 'custom_to' => __('Until'), 'first_run_on' => __('Date'), 'run_time' => __('Time'),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function fill(FinancialReport $report, array $data): FinancialReport
    {
        $custom = $data['period'] === ReportPeriod::CUSTOM;

        return $report->fill([
            'name' => trim($data['name']),
            'intro' => trim((string) ($data['intro'] ?? '')) ?: null,
            'period' => $data['period'],
            'custom_from' => $custom ? $data['custom_from'] : null,
            'custom_to' => $custom ? $data['custom_to'] : null,
            'sections' => array_values(array_unique($data['sections'])),
            'account_ids' => null,
            'options' => ['compare' => (bool) $data['compare'], 'scope' => ScopeChoices::fromTicked($this->user(), $data['scope'])->toArray()],
            'frequency' => $data['frequency'],
            'first_run_on' => $data['frequency'] === FinancialReport::MANUAL ? null : $data['first_run_on'],
            'run_time' => $data['run_time'],
            'notify' => (bool) $data['notify'],
            'to_paperless' => (bool) $data['to_paperless'],
            'paperless_instance_id' => $data['paperless_instance_id'] ?? null,
            'paperless_tag_ids' => array_map('intval', array_values($data['paperless_tag_ids'] ?? [])),
            'paperless_correspondent_id' => $data['paperless_correspondent_id'] ?? null,
            'paperless_document_type_id' => $data['paperless_document_type_id'] ?? null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(FinancialReport $report): array
    {
        $user = $this->user();

        return [
            'id' => $report->id,
            'name' => $report->name,
            'intro' => $report->intro,
            'period' => $report->period,
            'custom_from' => $report->custom_from?->toDateString(),
            'custom_to' => $report->custom_to?->toDateString(),
            'sections' => ReportSections::clean($user, $report->sections),
            'scope' => ScopeChoices::ticked($user, $report->financeScope()->ownedBy($user)),
            'compare' => (bool) ($report->options['compare'] ?? false),
            'frequency' => $report->frequency,
            'first_run_on' => $report->first_run_on?->toDateString(),
            'run_time' => substr((string) $report->run_time, 0, 5),
            'next_run_at' => $report->next_run_at?->toIso8601String(),
            'last_run_at' => $report->last_run_at?->toIso8601String(),
            'notify' => (bool) $report->notify,
            'to_paperless' => (bool) $report->to_paperless,
            'paperless_instance_id' => $report->paperless_instance_id,
            'paperless_tag_ids' => array_map('intval', $report->paperless_tag_ids ?? []),
            'paperless_correspondent_id' => $report->paperless_correspondent_id,
            'paperless_document_type_id' => $report->paperless_document_type_id,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentRun(FinancialReportRun $run): array
    {
        return ['id' => $run->id, 'title' => $run->title, 'created_at' => $run->created_at?->toIso8601String(), 'size' => $run->size, 'scheduled' => (bool) $run->scheduled, 'paperless' => $run->paperless_status, 'available' => $run->path !== null];
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array
    {
        return ['Content-Type' => 'application/pdf', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store'];
    }

    private function blank(): FinancialReport
    {
        return new FinancialReport(['user_id' => $this->user()->id, 'household_id' => $this->household()->id]);
    }

    private function find(int $id): FinancialReport
    {
        return FinancialReport::where('user_id', $this->user()->id)->findOrFail($id);
    }

    private function findRun(int $id): FinancialReportRun
    {
        return FinancialReportRun::where('user_id', $this->user()->id)->findOrFail($id);
    }

    private function household(): Household
    {
        return $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));
    }
}
