<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\FinanceDashboard;
use App\Models\Household;
use App\Support\Finance\DashboardCards;
use App\Support\Finance\DashboardData;
use App\Support\Finance\DashboardPresenter;
use App\Support\Finance\FinanceCoach;
use App\Support\Finance\FinanceOverview;
use App\Support\Finance\ScopeChoices;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The member's finance dashboards for the app: cards with their data, own dashboards from templates,
 * what counts on each and the hints of the finance manager.
 */
class FinanceDashboardsController extends ApiController
{
    /** As many dashboards as the web allows. */
    private const MAX = 20;

    public function __construct(private DashboardData $data) {}

    public function show(Request $request): JsonResponse
    {
        $household = $this->household();
        $user = $this->user();
        $dashboards = DashboardCards::dashboards($user);
        $dashboard = $dashboards->firstWhere('id', $request->integer('dashboard')) ?? $dashboards->first() ?? abort(404);

        return $this->ok($this->payload($dashboard, $household->id));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['template' => ['nullable', Rule::in(array_keys($this->templates()))], 'copy' => ['nullable', 'integer']]);
        $household = $this->household();
        $user = $this->user();
        abort_if(FinanceDashboard::where('user_id', $user->id)->count() >= self::MAX, 422, __('At most :count dashboards are possible.', ['count' => self::MAX]));

        if (! empty($data['copy'])) {
            $source = $this->find((int) $data['copy']);
            $dashboard = $source->replicate();
            $dashboard->fill(['name' => mb_substr(__(':name (copy)', ['name' => $source->name]), 0, 60), 'position' => (int) FinanceDashboard::where('user_id', $user->id)->max('position') + 1])->save();
        } else {
            $dashboard = DashboardCards::create($user, $data['template'] ?? null);
        }

        return $this->ok($this->payload($dashboard, $household->id), 201);
    }

    /**
     * Name, icon, period, cards (order and width), what counts, or one place to the left or right.
     */
    public function update(Request $request, int $dashboard): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:60'],
            'icon' => ['sometimes', 'nullable', 'string', 'max:8'],
            'range' => ['sometimes', Rule::in(array_keys(FinanceOverview::RANGES))],
            'cards' => ['sometimes', 'array', 'max:60'],
            'cards.*.key' => ['required', 'string'],
            'cards.*.size' => ['nullable', Rule::in(DashboardCards::SIZES)],
            'scope' => ['sometimes', 'array'],
            'move' => ['sometimes', Rule::in([-1, 1])],
        ]);
        $household = $this->household();
        $user = $this->user();
        $model = $this->find($dashboard);
        $changes = [];

        if (isset($data['name'])) {
            $changes['name'] = trim($data['name']);
        }

        if (array_key_exists('icon', $data)) {
            $changes['icon'] = trim((string) $data['icon']) ?: null;
        }

        if (isset($data['range'])) {
            $changes['range'] = $data['range'];
        }

        if (array_key_exists('cards', $data)) {
            $changes['widgets'] = DashboardCards::clean($user, $data['cards']);
        }

        if (array_key_exists('scope', $data)) {
            $changes['scope'] = ScopeChoices::fromTicked($user, $data['scope'])->toArray();
        }

        if ($changes !== []) {
            $model->update($changes);
        }

        if (isset($data['move'])) {
            $this->move($model, (int) $data['move']);
        }

        return $this->ok($this->payload($model->refresh(), $household->id));
    }

    public function destroy(int $dashboard): JsonResponse
    {
        $household = $this->household();
        $this->find($dashboard)->delete();
        $next = DashboardCards::dashboards($this->user())->first() ?? abort(404);

        return $this->ok($this->payload($next, $household->id));
    }

    /**
     * Everything that can be ticked and what counts on this dashboard right now.
     */
    public function scope(int $dashboard): JsonResponse
    {
        $household = $this->household();
        $model = $this->find($dashboard);

        return $this->ok([
            'choices' => DashboardPresenter::choices($this->user(), $household->id),
            'ticked' => ScopeChoices::ticked($this->user(), $model->financeScope()->ownedBy($this->user())),
        ]);
    }

    public function hideHint(Request $request): JsonResponse
    {
        FinanceCoach::hide($this->user(), $request->validate(['key' => ['required', 'string', 'max:255']])['key']);

        return $this->ok();
    }

    private function move(FinanceDashboard $dashboard, int $by): void
    {
        $ids = FinanceDashboard::where('user_id', $this->user()->id)->orderBy('position')->orderBy('id')->pluck('id')->all();
        $from = (int) array_search($dashboard->id, $ids, true);
        $to = $from + $by;

        if (! isset($ids[$to])) {
            return;
        }

        [$ids[$from], $ids[$to]] = [$ids[$to], $ids[$from]];

        foreach ($ids as $position => $id) {
            FinanceDashboard::whereKey($id)->update(['position' => $position]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(FinanceDashboard $dashboard, int $householdId): array
    {
        $user = $this->user();

        return [
            'dashboards' => DashboardCards::dashboards($user)->map(fn (FinanceDashboard $row): array => ['id' => $row->id, 'name' => $row->name, 'icon' => $row->icon])->values()->all(),
            'dashboard' => ['id' => $dashboard->id, 'name' => $dashboard->name, 'icon' => $dashboard->icon, 'range' => $dashboard->range, 'cards' => $dashboard->cards($user)],
            'data' => DashboardPresenter::cards($this->data->for($user, $householdId, $dashboard)),
            'catalogue' => collect(DashboardCards::availableTo($user))->map(fn (array $card, string $key): array => ['key' => $key, 'icon' => $card['icon'], 'label' => $card['label'], 'text' => $card['text'], 'size' => $card['size']])->values()->all(),
            'templates' => collect($this->templates())->map(fn (array $template, string $key): array => ['key' => $key, 'icon' => $template['icon'], 'name' => $template['name'], 'text' => $template['text']])->values()->all(),
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function templates(): array
    {
        return array_filter(DashboardCards::templates(), fn (array $template): bool => $template['addon'] === null || $this->user()->canUseAddon($template['addon']));
    }

    private function find(int $id): FinanceDashboard
    {
        return FinanceDashboard::where('user_id', $this->user()->id)->findOrFail($id);
    }

    private function household(): Household
    {
        return $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));
    }
}
