<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\OdysseyPlan;
use App\Models\OdysseyShare;
use App\Models\OdysseySnapshot;
use App\Support\AiException;
use App\Support\Life\OdysseyAssistant;
use App\Support\PdfTheme;
use App\Support\QuickCapture;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Mobile API for the Odyssey plan: the three life designs, snapshots, sharing, the "next step" as a
 * task, AI help and the PDF. Personal – only the member's own plans and ones shared with them.
 */
class OdysseyController extends ApiController
{
    public function index(): JsonResponse
    {
        $plans = OdysseyPlan::where('user_id', $this->user()->id)->get()->keyBy('variant');
        $byVariant = collect(OdysseyPlan::VARIANTS)->mapWithKeys(fn (string $variant) => [$variant => $plans->get($variant)])->all();

        $members = QuickCapture::members($this->householdId());
        unset($members[(int) $this->user()->id]);

        return $this->ok([
            'variants' => collect(OdysseyPlan::variants())->map(fn (array $v, string $key) => ['key' => $key, 'label' => $v['label'], 'icon' => $v['icon'], 'prompt' => $v['prompt']])->values()->all(),
            'gauges' => collect(OdysseyPlan::gauges())->map(fn (array $g, string $key) => ['key' => $key, 'label' => $g['label'], 'hint' => $g['hint']])->values()->all(),
            'gauge_max' => OdysseyPlan::GAUGE_MAX,
            'years' => OdysseyPlan::YEARS,
            'question_count' => OdysseyPlan::QUESTIONS,
            'plans' => collect($byVariant)->map(fn (?OdysseyPlan $plan, string $variant) => $this->planData($plan, $variant))->values()->all(),
            'best_variant' => OdysseyPlan::bestVariant($byVariant),
            'ai_enabled' => OdysseyAssistant::isConfigured(),
            'members' => collect($members)->map(fn (string $name, int $id) => ['id' => $id, 'name' => $name])->values()->all(),
            'my_shares' => OdysseyShare::where('owner_user_id', $this->user()->id)->pluck('viewer_user_id')->map(fn ($id) => (int) $id)->all(),
            'shared_with_me' => OdysseyShare::where('viewer_user_id', $this->user()->id)->with('owner:id,name')->get()
                ->map(fn (OdysseyShare $s) => ['user_id' => (int) $s->owner_user_id, 'name' => (string) $s->owner?->name])->values()->all(),
            'snapshots' => OdysseySnapshot::where('user_id', $this->user()->id)->orderByDesc('captured_on')->orderByDesc('id')->get()
                ->map(fn (OdysseySnapshot $s) => ['id' => $s->id, 'captured_on' => $s->captured_on->toDateString(), 'reason' => $s->reason])->all(),
        ]);
    }

    public function update(Request $request, string $variant): JsonResponse
    {
        abort_unless(in_array($variant, OdysseyPlan::VARIANTS, true), 404);

        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:255'],
            'summary' => ['nullable', 'string', 'max:5000'],
            'years' => ['array'],
            'years.*' => ['nullable', 'string', 'max:500'],
            'year_dates' => ['array'],
            'year_dates.*' => ['nullable', 'date_format:Y-m-d'],
            'questions' => ['array'],
            'questions.*' => ['nullable', 'string', 'max:1000'],
            'next_step' => ['nullable', 'string', 'max:500'],
            'weather' => ['nullable', 'string', 'max:500'],
            'gauges' => ['array'],
            'gauges.*' => ['integer'],
        ]);

        $plan = $this->plan($variant);
        $plan->update($this->onlySent($request, [
            'title' => $this->clean($data['title'] ?? null, 255),
            'summary' => $this->clean($data['summary'] ?? null, 5000),
            'years' => array_map(fn ($line) => mb_substr(trim((string) $line), 0, 500), is_array($data['years'] ?? null) ? $data['years'] : []),
            'year_dates' => array_map(fn ($date) => preg_match('/^\d{4}-\d{2}-\d{2}$/', trim((string) $date)) === 1 ? trim((string) $date) : '', is_array($data['year_dates'] ?? null) ? $data['year_dates'] : []),
            'questions' => array_map(fn ($line) => mb_substr(trim((string) $line), 0, 1000), is_array($data['questions'] ?? null) ? $data['questions'] : []),
            'next_step' => $this->clean($data['next_step'] ?? null, 500),
            'weather' => $this->clean($data['weather'] ?? null, 500),
            'gauges' => collect(OdysseyPlan::GAUGES)->mapWithKeys(fn (string $key) => [$key => max(0, min(OdysseyPlan::GAUGE_MAX, (int) ($data['gauges'][$key] ?? 0)))])->all(),
        ]));

        return $this->ok($this->planData($plan->refresh(), $variant));
    }

    public function clear(string $variant): JsonResponse
    {
        abort_unless(in_array($variant, OdysseyPlan::VARIANTS, true), 404);

        $plan = $this->plan($variant);
        $plan->update(['title' => null, 'summary' => null, 'years' => [], 'year_dates' => [], 'questions' => [], 'next_step' => null, 'weather' => null, 'gauges' => []]);

        return $this->ok($this->planData($plan->refresh(), $variant));
    }

    public function task(Request $request, string $variant): JsonResponse
    {
        abort_unless(in_array($variant, OdysseyPlan::VARIANTS, true), 404);

        $text = trim((string) $request->input('text', $this->plan($variant)->next_step));
        abort_if($text === '', 422);

        $task = QuickCapture::task($this->user(), $this->householdId(), $text, now()->addDays(7)->toDateString(), [], ['odyssey'], true);
        abort_if($task === null, 422);

        return $this->ok(['task_id' => $task->id], 201);
    }

    public function snapshot(): JsonResponse
    {
        $plans = OdysseyPlan::where('user_id', $this->user()->id)->get();
        abort_if($plans->isEmpty() || $plans->every(fn (OdysseyPlan $plan) => ! $plan->isStarted()), 422);

        $snapshot = OdysseySnapshot::create([
            'user_id' => $this->user()->id,
            'household_id' => $this->householdId(),
            'captured_on' => now()->toDateString(),
            'reason' => OdysseySnapshot::REASON_MANUAL,
            'payload' => $plans->map(fn (OdysseyPlan $plan) => $plan->toSnapshotArray())->values()->all(),
        ]);

        return $this->ok(['id' => $snapshot->id, 'captured_on' => $snapshot->captured_on->toDateString()], 201);
    }

    public function showSnapshot(int $snapshot): JsonResponse
    {
        $model = OdysseySnapshot::where('user_id', $this->user()->id)->findOrFail($snapshot);

        return $this->ok(['id' => $model->id, 'captured_on' => $model->captured_on->toDateString(), 'reason' => $model->reason, 'plans' => $model->payload ?? []]);
    }

    public function ai(Request $request, string $variant): JsonResponse
    {
        abort_unless(in_array($variant, OdysseyPlan::VARIANTS, true), 404);
        abort_unless(OdysseyAssistant::isConfigured(), 422);

        $mode = $request->validate(['mode' => ['required', Rule::in(['questions', 'brainstorm'])]])['mode'];
        $context = $this->plan($variant)->toSnapshotArray();

        try {
            $result = $mode === 'questions'
                ? ['questions' => (new OdysseyAssistant)->questions($variant, $context)]
                : (new OdysseyAssistant)->brainstorm($variant, $context);
        } catch (AiException) {
            abort(503, __('The AI is not available right now.'));
        }

        return $this->ok($result);
    }

    public function shared(int $owner): JsonResponse
    {
        abort_unless(OdysseyShare::where('owner_user_id', $owner)->where('viewer_user_id', $this->user()->id)->exists(), 403);

        $plans = OdysseyPlan::where('user_id', $owner)->get()->keyBy('variant');

        return $this->ok([
            'plans' => collect(OdysseyPlan::VARIANTS)->map(fn (string $variant) => $this->planData($plans->get($variant), $variant))->values()->all(),
        ]);
    }

    public function share(Request $request): JsonResponse
    {
        $viewerId = (int) $request->validate(['user_id' => ['required', 'integer']])['user_id'];
        abort_unless(array_key_exists($viewerId, QuickCapture::members($this->householdId())) && $viewerId !== (int) $this->user()->id, 422);

        OdysseyShare::firstOrCreate(['owner_user_id' => $this->user()->id, 'viewer_user_id' => $viewerId], ['household_id' => $this->householdId()]);

        return $this->ok(['my_shares' => OdysseyShare::where('owner_user_id', $this->user()->id)->pluck('viewer_user_id')->map(fn ($id) => (int) $id)->all()]);
    }

    public function unshare(int $user): JsonResponse
    {
        OdysseyShare::where('owner_user_id', $this->user()->id)->where('viewer_user_id', $user)->delete();

        return $this->ok(['my_shares' => OdysseyShare::where('owner_user_id', $this->user()->id)->pluck('viewer_user_id')->map(fn ($id) => (int) $id)->all()]);
    }

    public function pdf(): Response
    {
        $plans = OdysseyPlan::where('user_id', $this->user()->id)->get()->keyBy('variant');

        $html = view('odyssey.plan', [
            'user' => $this->user(),
            'variants' => OdysseyPlan::variants(),
            'gauges' => OdysseyPlan::gauges(),
            'gaugeMax' => OdysseyPlan::GAUGE_MAX,
            'years' => OdysseyPlan::YEARS,
            'questions' => OdysseyPlan::QUESTIONS,
            'plans' => collect(OdysseyPlan::VARIANTS)->mapWithKeys(fn (string $variant) => [$variant => $plans->get($variant)])->all(),
        ])->render();

        return response(PdfTheme::render($html, $this->householdId(), footer: false), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.(Str::slug(__('Odyssey plan').' '.$this->user()->name, '-', 'de') ?: 'odyssey-plan').'.pdf"',
        ]);
    }

    private function householdId(): int
    {
        return (int) $this->user()->currentHousehold()?->id;
    }

    private function plan(string $variant): OdysseyPlan
    {
        return OdysseyPlan::firstOrCreate(['user_id' => $this->user()->id, 'variant' => $variant], ['household_id' => $this->householdId()]);
    }

    private function clean(?string $value, int $max): ?string
    {
        $value = mb_substr(trim((string) $value), 0, $max);

        return $value !== '' ? $value : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function planData(?OdysseyPlan $plan, string $variant): array
    {
        if ($plan === null) {
            return [
                'variant' => $variant,
                'title' => null,
                'summary' => null,
                'years' => array_fill(0, OdysseyPlan::YEARS, ''),
                'year_dates' => array_fill(0, OdysseyPlan::YEARS, null),
                'questions' => array_fill(0, OdysseyPlan::QUESTIONS, ''),
                'next_step' => null,
                'weather' => null,
                'gauges' => collect(OdysseyPlan::GAUGES)->mapWithKeys(fn (string $key) => [$key => 0])->all(),
                'started' => false,
                'updated_at' => null,
            ];
        }

        $questions = is_array($plan->questions) ? $plan->questions : [];

        return [
            'variant' => $variant,
            'title' => $plan->title,
            'summary' => $plan->summary,
            'years' => array_map(fn (int $n) => $plan->year($n), range(1, OdysseyPlan::YEARS)),
            'year_dates' => array_map(fn (int $n) => $plan->yearDate($n), range(1, OdysseyPlan::YEARS)),
            'questions' => array_map(fn (int $i) => (string) ($questions[$i] ?? ''), range(0, OdysseyPlan::QUESTIONS - 1)),
            'next_step' => $plan->next_step,
            'weather' => $plan->weather,
            'gauges' => collect(OdysseyPlan::GAUGES)->mapWithKeys(fn (string $key) => [$key => $plan->gauge($key)])->all(),
            'started' => $plan->isStarted(),
            'updated_at' => $plan->updated_at?->toIso8601String(),
        ];
    }
}
