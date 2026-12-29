<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Household;
use App\Models\ShoppingList;
use App\Models\ShoppingListEntry;
use App\Models\ShoppingListReminder;
use App\Models\ShoppingStore;
use App\Support\ProductLookup;
use App\Support\Shopping\MyLists;
use App\Support\Shopping\ShoppingNeeds;
use App\Support\Shopping\ShoppingReminder;
use App\Support\Shopping\ShoppingScan;
use App\Support\Shopping\ShoppingTrip;
use App\Support\ShoppingAisles;
use App\Support\ShoppingLists;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Mobile API for all shopping lists of the household: several lists, changing and deleting
 * entries, frequent items, barcodes and the public link. The first list on its own stays at
 * {@see LifeController::shopping()}, which the app keeps offline.
 */
class ShoppingListsController extends ApiController
{
    public function index(): JsonResponse
    {
        $household = $this->household();
        $standard = MyLists::standard($this->user(), $household->id)->id;

        return $this->ok([
            // The standard list comes first: the app keeps the first one offline.
            'lists' => MyLists::shown($this->user(), $household->id)->sortByDesc(fn (ShoppingList $list): bool => $list->id === $standard)->values()->map(fn (ShoppingList $list): array => $this->listData($list))->all(),
            'invitations' => MyLists::shared($this->user(), $household->id, 'invited')->map(fn (ShoppingList $list): array => $this->listData($list) + ['from' => $list->sharerName()])->all(),
            'shared' => MyLists::shared($this->user(), $household->id, 'declined')->map(fn (ShoppingList $list): array => $this->listData($list))->all(),
            'icons' => ShoppingList::ICONS,
            'ask' => ['from' => ShoppingTrip::threshold($this->user()), 'choices' => ShoppingTrip::CHOICES, 'hour' => ShoppingReminder::hour($this->user()), 'hours' => ShoppingReminder::HOURS],
            'stores' => ShoppingStore::where('household_id', $household->id)->orderBy('position')->orderBy('id')->get(['id', 'name'])
                ->map(fn (ShoppingStore $store): array => ['id' => $store->id, 'name' => $store->name])->all(),
            'aisles' => collect(ShoppingAisles::all())->map(fn (array $aisle, string $key): array => ['key' => $key, 'label' => $aisle['label']])->values()->all(),
        ]);
    }

    public function show(int $list): JsonResponse
    {
        $model = $this->open($list);
        $isForeign = $model->household_id !== $this->household()->id;

        return $this->ok($this->listData($model) + [
            'items' => ShoppingListEntry::where('shopping_list_id', $model->id)->with('creator:id,name')->orderBy('checked')->orderBy('position')->orderBy('id')->get()
                ->map(fn (ShoppingListEntry $entry): array => $this->entryData($entry))->all(),
            'frequent' => ShoppingLists::frequent($this->household()->id, $model->id, 12),
            'needs' => ShoppingNeeds::for($this->user(), $model),
            'notes' => $model->reminders()->get()->map(fn (ShoppingListReminder $note): array => ['id' => $note->id, 'text' => $note->text, 'done' => $note->done_at !== null])->all(),
        ] + ($isForeign ? [] : ['trip' => $this->tripData($model)]));
    }

    /**
     * What a list is for this member: the standard one, or whether a shared one stands with the own ones.
     */
    public function mine(Request $request, int $list): JsonResponse
    {
        $model = MyLists::find($this->user(), $this->household()->id, $list) ?? abort(404);
        $data = $request->validate(['standard' => ['sometimes', 'accepted'], 'accepted' => ['sometimes', 'boolean']]);

        if (isset($data['accepted'])) {
            abort_if($model->household_id === $this->household()->id, 422);
            $data['accepted'] ? MyLists::accept($this->user(), $model) : MyLists::decline($this->user(), $model);
        }

        if (isset($data['standard'])) {
            MyLists::setStandard($this->user(), $this->household()->id, $model);
        }

        return $this->index();
    }

    /**
     * A suggestion the member does not need; it stays away for a week.
     */
    public function dismissNeed(Request $request): JsonResponse
    {
        ShoppingNeeds::dismiss($this->user(), $this->household()->id, $request->validate(['label' => ['required', 'string', 'max:255']])['label']);

        return $this->ok();
    }

    public function store(Request $request): JsonResponse
    {
        $household = $this->household();
        $list = ShoppingList::create($this->validated($request, true) + [
            'household_id' => $household->id,
            'icon' => ShoppingList::ICONS[0],
            'position' => (int) ShoppingList::where('household_id', $household->id)->max('position') + 1,
            'created_by' => $this->user()->id,
        ]);

        return $this->ok($this->listData($list), 201);
    }

    public function update(Request $request, int $list): JsonResponse
    {
        $model = $this->find($list);
        $model->update($this->validated($request, false));

        return $this->ok($this->listData($model));
    }

    public function destroy(int $list): JsonResponse
    {
        $model = $this->find($list);
        abort_if(ShoppingList::where('household_id', $model->household_id)->count() <= 1, 422, __('The last list stays.'));

        return $this->deleted($model);
    }

    /**
     * One item, or several from one line ("2 l Milch, Butter und 6 Eier").
     */
    public function addEntry(Request $request, int $list): JsonResponse
    {
        $model = $this->open($list);
        $data = $request->validate(['text' => ['required_without:label', 'string', 'max:500'], 'label' => ['required_without:text', 'string', 'max:255'], 'quantity' => ['nullable', 'string', 'max:255']]);
        $entries = isset($data['label'])
            ? [ShoppingLists::add($model, $data['label'], $data['quantity'] ?? null, $this->user()->id)]
            : ShoppingLists::addFromText($model, $data['text'], $this->user()->id);

        return $this->ok(array_map(fn (ShoppingListEntry $entry): array => $this->entryData($entry->refresh()), $entries), 201);
    }

    public function updateEntry(Request $request, int $entry): JsonResponse
    {
        $model = $this->findEntry($entry);
        $data = $request->validate([
            'label' => ['sometimes', 'required', 'string', 'max:255'],
            'quantity' => ['sometimes', 'nullable', 'string', 'max:255'],
            'note' => ['sometimes', 'nullable', 'string', 'max:255'],
            'aisle' => ['sometimes', 'required', Rule::in(array_keys(ShoppingAisles::all()))],
            'list_id' => ['sometimes', 'required', 'integer'],
            'checked' => ['sometimes', 'boolean'],
        ]);

        if (isset($data['list_id'])) {
            // Never from one household into another.
            if ((int) $data['list_id'] !== $model->shopping_list_id) {
                abort_unless($model->household_id === $this->household()->id, 422, __('This cannot be moved there.'));
                $data['shopping_list_id'] = $this->find((int) $data['list_id'])->id;
            }

            unset($data['list_id']);
        }

        foreach (['label', 'quantity', 'note'] as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] = trim((string) $data[$key]) ?: null;
            }
        }

        abort_if(array_key_exists('label', $data) && $data['label'] === null, 422);
        $model->update($data);

        return $this->ok($this->entryData($model));
    }

    public function destroyEntry(int $entry): JsonResponse
    {
        return $this->deleted($this->findEntry($entry));
    }

    /**
     * After shopping: remove what is ticked off, or put everything back on the list.
     */
    public function finish(Request $request, int $list): JsonResponse
    {
        $action = $request->validate(['action' => ['required', 'in:clear,uncheck']])['action'];
        $done = ShoppingListEntry::where('shopping_list_id', $this->open($list)->id)->where('checked', true)->get();

        ShoppingTrip::refill(function () use ($done, $action): void {
            foreach ($done as $entry) {
                $action === 'clear' ? $entry->delete() : $entry->update(['checked' => false]);
            }
        });

        return $this->ok(['count' => $done->count()]);
    }

    public function barcode(string $code, ProductLookup $lookup): JsonResponse
    {
        return $this->ok($lookup->byBarcode($code, $this->household()->id) ?? abort(404, __('This product is not known yet – please type its name.')));
    }

    /**
     * One scanned product onto the list ("unknown": the app asks for its name, then sends it along).
     */
    public function scan(Request $request, int $list): JsonResponse
    {
        $model = $this->open($list);
        $data = $request->validate(['code' => ['required', 'string', 'max:500'], 'name' => ['nullable', 'string', 'max:255']]);
        $code = ProductLookup::barcodeFrom($data['code']);

        if ($code !== null && filled($data['name'] ?? null)) {
            $result = ['status' => ShoppingScan::ADDED, 'code' => $code, 'entry' => ShoppingScan::name($this->user(), $model, $code, $data['name'])];
        } else {
            $result = ShoppingScan::add($this->user(), $model, $data['code']);
        }

        return $this->ok(['entry' => $result['entry'] ? $this->entryData($result['entry']->refresh()) : null] + $result);
    }

    /**
     * One piece less or more of a scanned entry; null when it left the list.
     */
    public function pieces(Request $request, int $entry): JsonResponse
    {
        $by = $request->validate(['by' => ['required', 'integer', 'in:-1,1']])['by'];
        $model = $this->findEntry($entry);
        $changed = (int) $by === 1 ? ShoppingScan::more($model) : ShoppingScan::less($model);

        return $this->ok(['entry' => $changed ? $this->entryData($changed) : null]);
    }

    /**
     * Puts going shopping with this list on a day (a task that ticks itself off).
     */
    public function plan(Request $request, int $list): JsonResponse
    {
        $model = $this->find($list);
        $date = $request->validate(['date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today', 'before:+2 years']])['date'];
        ShoppingTrip::plan($this->user(), $model, $date);

        return $this->ok(['trip' => $this->tripData($model)]);
    }

    public function ask(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required_without:hour', 'integer', Rule::in(ShoppingTrip::CHOICES)],
            'hour' => ['required_without:from', 'integer', Rule::in(ShoppingReminder::HOURS)],
        ]);

        if (isset($data['from'])) {
            ShoppingTrip::saveThreshold($this->user(), (int) $data['from']);
        }

        if (isset($data['hour'])) {
            ShoppingReminder::saveHour($this->user(), (int) $data['hour']);
        }

        return $this->ok(['from' => ShoppingTrip::threshold($this->user()), 'hour' => ShoppingReminder::hour($this->user())]);
    }

    /**
     * @return array{task_id: int, date: ?string}|null
     */
    private function tripData(ShoppingList $list): ?array
    {
        $trip = ShoppingTrip::for($list);

        return $trip ? ['task_id' => $trip->id, 'date' => $trip->dueDate()] : null;
    }

    public function share(Request $request, int $list): JsonResponse
    {
        $model = $this->find($list);
        $data = $request->validate(['days' => ['present', 'nullable', 'integer', Rule::in([7, 30, 90])]]);

        if (! $model->share_token) {
            $model->share_token = Str::random(40);
        }

        $model->forceFill(['share_expires_at' => $this->linkExpiry($data['days'])])->save();

        return $this->ok($this->listData($model));
    }

    public function unshare(int $list): JsonResponse
    {
        $model = $this->find($list);
        $model->update(['share_token' => null, 'share_expires_at' => null]);

        return $this->ok($this->listData($model));
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, bool $creating): array
    {
        $data = $request->validate([
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:60'],
            'icon' => ['sometimes', 'required', Rule::in(ShoppingList::ICONS)],
            'store_id' => ['sometimes', 'nullable', 'integer'],
            'to_pantry' => ['sometimes', 'boolean'],
        ]);

        if (isset($data['store_id'])) {
            $data['store_id'] = ShoppingStore::where('household_id', $this->household()->id)->findOrFail($data['store_id'])->id;
        }

        return $data;
    }

    /** Also one another household shares; what only its owners decide asks find(). */
    private function open(int $id): ShoppingList
    {
        return MyLists::accepted($this->user(), $this->household()->id, $id) ?? abort(404, __('Please accept the list first.'));
    }

    private function find(int $id): ShoppingList
    {
        return ShoppingList::where('household_id', $this->household()->id)->findOrFail($id);
    }

    private function findEntry(int $id): ShoppingListEntry
    {
        return MyLists::entries($this->user(), $this->household()->id)->findOrFail($id);
    }

    private function household(): Household
    {
        return $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));
    }

    /**
     * @return array<string, mixed>
     */
    private function listData(ShoppingList $list): array
    {
        $isForeign = $list->household_id !== $this->household()->id;

        return [
            'id' => $list->id,
            'name' => $list->name,
            'icon' => $list->icon ?: ShoppingList::ICONS[0],
            'store_id' => $list->store_id,
            'to_pantry' => (bool) $list->to_pantry,
            'open_count' => (int) ($list->getAttribute('open_count') ?? $list->entries()->where('checked', false)->count()),
            'standard' => $list->id === MyLists::standard($this->user(), $this->household()->id)->id,
            // More than the household writes on it: then each item says who added it.
            'together' => $isForeign || $list->shareGroups()->exists(),
            // Set for a list of another household.
            'household' => $isForeign ? $list->household()->value('name') : null,
            'owner' => $isForeign ? MyLists::ownerName($list) : null,
            'aisle_order' => $list->store instanceof ShoppingStore ? $list->store->aisleOrder() : null,
            'share_url' => ! $isForeign && $list->share_token ? route('shopping-list.shared', $list->share_token) : null,
            'share_expires_at' => $this->moment($list->getAttribute('share_expires_at')),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function entryData(ShoppingListEntry $entry): array
    {
        return ['id' => $entry->id, 'list_id' => $entry->shopping_list_id, 'label' => $entry->label, 'quantity' => $entry->quantity, 'note' => $entry->note, 'aisle' => $entry->aisle, 'checked' => (bool) $entry->checked, 'by' => $entry->creator?->name, 'at' => $this->moment($entry->created_at)];
    }
}
