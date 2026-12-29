<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\ShoppingList;
use App\Models\ShoppingListReminder;
use App\Support\Shopping\MyLists;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Notes pinned above the shopping list ("take the deposit bottles"): they stay visible and can be ticked off.
 */
class ShoppingNotesController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        return $this->ok($this->list($request)->reminders()->get()->map(fn (ShoppingListReminder $note): array => $this->data($note))->all());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['text' => ['required', 'string', 'max:255']]);
        $note = $this->list($request)->reminders()->create(['text' => trim($data['text'])]);

        return $this->ok($this->data($note), 201);
    }

    public function toggle(int $note): JsonResponse
    {
        $model = $this->find($note);
        $model->update(['done_at' => $model->done_at ? null : now()]);

        return $this->ok($this->data($model));
    }

    public function destroy(int $note): JsonResponse
    {
        return $this->deleted($this->find($note));
    }

    /** The list the app names, otherwise the standard one. */
    private function list(Request $request): ShoppingList
    {
        $id = $request->validate(['list' => ['sometimes', 'integer']])['list'] ?? null;

        return $id === null ? MyLists::standard($this->user(), $this->householdId()) : (MyLists::accepted($this->user(), $this->householdId(), (int) $id) ?? abort(404));
    }

    private function householdId(): int
    {
        return $this->user()->currentHousehold()->id ?? abort(404);
    }

    private function find(int $id): ShoppingListReminder
    {
        return MyLists::notes($this->user(), $this->householdId())->findOrFail($id);
    }

    /**
     * @return array{id: int, text: string, done: bool}
     */
    private function data(ShoppingListReminder $note): array
    {
        return ['id' => $note->id, 'text' => $note->text, 'done' => $note->done_at !== null];
    }
}
