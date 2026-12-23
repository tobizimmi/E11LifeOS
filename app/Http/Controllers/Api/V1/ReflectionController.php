<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\ReflectionEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Reflection tools for the app (upset & reframe, three good things, review, ABC list) and the
 * Mandala goal plans. Entries belong to the member alone.
 */
class ReflectionController extends ApiController
{
    private const KINDS = [ReflectionEntry::KIND_AUFREGER, ReflectionEntry::KIND_GRATITUDE, ReflectionEntry::KIND_RETRO, ReflectionEntry::KIND_ABC];

    private const HISTORY = 50;

    private const FIELDS = 8;

    /**
     * The last entries of every kind.
     */
    public function index(): JsonResponse
    {
        $entries = [];

        foreach (self::KINDS as $kind) {
            $entries[$kind] = ReflectionEntry::query()->forUser($this->user())->where('kind', $kind)->latest()->latest('id')->limit(self::HISTORY)->get()
                ->map(fn (ReflectionEntry $entry) => $this->entryData($entry))->all();
        }

        return $this->ok($entries);
    }

    public function store(Request $request): JsonResponse
    {
        $kind = $request->validate(['kind' => ['required', Rule::in(self::KINDS)]])['kind'];
        [$title, $data] = match ($kind) {
            ReflectionEntry::KIND_AUFREGER => $this->upset($request),
            ReflectionEntry::KIND_GRATITUDE => $this->gratitude($request),
            ReflectionEntry::KIND_RETRO => $this->retro($request),
            default => $this->abc($request),
        };

        return $this->ok($this->entryData($this->create($kind, $title, $data)), 201);
    }

    public function destroy(int $reflection): JsonResponse
    {
        ReflectionEntry::query()->forUser($this->user())->whereIn('kind', self::KINDS)->findOrFail($reflection)->delete();

        return $this->ok(['id' => $reflection]);
    }

    public function mandalas(): JsonResponse
    {
        return $this->ok($this->mandalaQuery()->latest()->latest('id')->get()->map(fn (ReflectionEntry $entry) => $this->mandalaData($entry))->all());
    }

    public function storeMandala(Request $request): JsonResponse
    {
        $data = $this->validateMandala($request);

        return $this->ok($this->mandalaData($this->create(ReflectionEntry::KIND_MANDALA, $data['center'], $data)), 201);
    }

    public function updateMandala(Request $request, int $mandala): JsonResponse
    {
        $entry = $this->mandalaQuery()->findOrFail($mandala);
        $data = $this->validateMandala($request);
        $entry->update(['title' => $data['center'], 'data' => $data]);

        return $this->ok($this->mandalaData($entry));
    }

    public function destroyMandala(int $mandala): JsonResponse
    {
        $this->mandalaQuery()->findOrFail($mandala)->delete();

        return $this->ok(['id' => $mandala]);
    }

    /**
     * @return Builder<ReflectionEntry>
     */
    private function mandalaQuery(): Builder
    {
        return ReflectionEntry::query()->forUser($this->user())->where('kind', ReflectionEntry::KIND_MANDALA);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function create(string $kind, string $title, array $data): ReflectionEntry
    {
        $household = $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));

        return ReflectionEntry::create(['user_id' => $this->user()->id, 'household_id' => $household->id, 'kind' => $kind, 'title' => $title, 'data' => $data]);
    }

    /**
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function upset(Request $request): array
    {
        $data = $request->validate([
            'trigger' => ['required', 'string', 'max:2000'],
            'control' => ['nullable', 'string', 'max:2000'],
            'learn' => ['nullable', 'string', 'max:2000'],
            'advice' => ['nullable', 'string', 'max:2000'],
        ], attributes: ['trigger' => __('What upset you?')]);

        return [Str::limit(trim($data['trigger']), 80), $this->trimmed($data, ['trigger', 'control', 'learn', 'advice'])];
    }

    /**
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function gratitude(Request $request): array
    {
        $data = $request->validate(['items' => ['required', 'array', 'min:1', 'max:3'], 'items.*' => ['nullable', 'string', 'max:500']]);
        $items = array_values(array_filter(array_map(fn ($value) => trim((string) $value), $data['items']), fn (string $value) => $value !== ''));
        abort_if($items === [], 422, __('Please enter a title.'));

        return [now()->isoFormat('DD.MM.YYYY'), ['items' => $items]];
    }

    /**
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function retro(Request $request): array
    {
        $data = $request->validate([
            'good' => ['required', 'string', 'max:2000'],
            'keep' => ['nullable', 'string', 'max:2000'],
            'change' => ['nullable', 'string', 'max:2000'],
            'period' => ['required', 'in:week,month'],
        ], attributes: ['good' => __('What went well?')]);
        $title = $data['period'] === 'month' ? now()->isoFormat('MMMM YYYY') : (string) __('Week :week / :year', ['week' => now()->isoWeek(), 'year' => now()->year]);

        return [$title, $this->trimmed($data, ['good', 'keep', 'change']) + ['period' => $data['period']]];
    }

    /**
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function abc(Request $request): array
    {
        $data = $request->validate(['topic' => ['required', 'string', 'max:120'], 'items' => ['present', 'array', 'max:26'], 'items.*' => ['nullable', 'string', 'max:120']], attributes: ['topic' => __('Topic')]);
        $items = [];

        foreach (range('A', 'Z') as $letter) {
            $value = trim((string) ($data['items'][$letter] ?? ''));

            if ($value !== '') {
                $items[$letter] = $value;
            }
        }

        return [trim($data['topic']), ['topic' => trim($data['topic']), 'items' => $items]];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $keys
     * @return array<string, string>
     */
    private function trimmed(array $data, array $keys): array
    {
        return array_combine($keys, array_map(fn (string $key) => trim((string) ($data[$key] ?? '')), $keys));
    }

    /**
     * Main goal, eight themes and up to eight steps for each of them (empty steps are left out).
     *
     * @return array{center: string, themes: list<string>, actions: array<int, list<string>>}
     */
    private function validateMandala(Request $request): array
    {
        $data = $request->validate([
            'center' => ['required', 'string', 'max:150'],
            'themes' => ['present', 'array', 'max:'.self::FIELDS],
            'themes.*' => ['nullable', 'string', 'max:150'],
            'actions' => ['present', 'array', 'max:'.self::FIELDS],
            'actions.*' => ['nullable', 'array', 'max:'.self::FIELDS],
            'actions.*.*' => ['nullable', 'string', 'max:150'],
        ], attributes: ['center' => __('Main goal')]);
        $themes = [];
        $actions = [];

        for ($field = 0; $field < self::FIELDS; $field++) {
            $themes[] = trim((string) ($data['themes'][$field] ?? ''));
            $filled = array_values(array_filter(array_map(fn ($value) => trim((string) $value), $data['actions'][$field] ?? []), fn (string $value) => $value !== ''));

            if ($filled !== []) {
                $actions[$field] = $filled;
            }
        }

        return ['center' => trim($data['center']), 'themes' => $themes, 'actions' => $actions];
    }

    /**
     * @return array<string, mixed>
     */
    private function mandalaData(ReflectionEntry $entry): array
    {
        $data = $entry->data ?? [];

        return [
            'id' => $entry->id,
            'center' => (string) ($data['center'] ?? $entry->title),
            'themes' => array_map(fn (int $field) => (string) ($data['themes'][$field] ?? ''), range(0, self::FIELDS - 1)),
            'actions' => array_map(fn (int $field) => array_values(array_map('strval', (array) ($data['actions'][$field] ?? []))), range(0, self::FIELDS - 1)),
            'date' => $entry->created_at?->toDateString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function entryData(ReflectionEntry $entry): array
    {
        $data = $entry->data ?? [];

        if ($entry->kind === ReflectionEntry::KIND_ABC) {
            $data['items'] = (object) ($data['items'] ?? []);
        }

        return ['id' => $entry->id, 'kind' => $entry->kind, 'title' => $entry->title, 'date' => $entry->created_at?->toDateString(), 'data' => $data];
    }
}
