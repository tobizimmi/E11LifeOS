<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Contact;
use App\Models\ContactNote;
use App\Support\People\CallerHints;
use App\Support\People\ContactImport;
use App\Support\People\ContactSync;
use App\Support\People\PersonNotes;
use App\Support\People\PersonOverview;
use App\Support\Security\Vault;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The page of a person in the app: notes, calls and mails, what the iPhone shows when they ring, and
 * people taken over from the contacts of the phone.
 */
class ContactNoteController extends ApiController
{
    /** What the app sends about people from the contacts of the phone. */
    private const CARDS = [
        'people' => ['required', 'array', 'min:1', 'max:500'],
        'people.*.name' => ['required', 'string', 'max:120'],
        'people.*.phones' => ['sometimes', 'array', 'max:20'],
        'people.*.phones.*.label' => ['nullable', 'string', 'max:120'],
        'people.*.phones.*.value' => ['required', 'string', 'max:64'],
        'people.*.emails' => ['sometimes', 'array', 'max:20'],
        'people.*.emails.*.label' => ['nullable', 'string', 'max:120'],
        'people.*.emails.*.value' => ['required', 'string', 'max:255'],
        'people.*.birthday' => ['nullable', 'date_format:Y-m-d'],
        'people.*.birth_year_known' => ['sometimes', 'boolean'],
        'people.*.address' => ['nullable', 'string', 'max:500'],
    ];

    public function overview(int $person): JsonResponse
    {
        return $this->ok($this->page($this->person($person)));
    }

    public function store(Request $request, int $person): JsonResponse
    {
        $model = $this->person($person);
        PersonNotes::save($model, $this->user(), $request->validate(PersonNotes::rules()));

        return $this->ok($this->page($model), 201);
    }

    /**
     * A single note with its text; a confidential one only while the protected areas are open. The app
     * keeps nothing of it.
     */
    public function show(int $note): JsonResponse
    {
        $model = PersonNotes::own($this->user(), $this->householdId(), $note);

        if ($model->confidential) {
            Vault::demand($this->user());
        }

        return $this->ok(['id' => $model->id, 'body' => $model->body]);
    }

    public function update(Request $request, int $note): JsonResponse
    {
        $model = PersonNotes::own($this->user(), $this->householdId(), $note);
        PersonNotes::save($model->contact, $this->user(), $request->validate(PersonNotes::rules(new: false)), $model);

        return $this->ok($this->page($model->contact));
    }

    public function destroy(int $note): JsonResponse
    {
        return $this->deleted(PersonNotes::own($this->user(), $this->householdId(), $note));
    }

    public function toTask(Request $request, int $note): JsonResponse
    {
        $data = $request->validate(['title' => ['required', 'string', 'max:255'], 'due' => ['nullable', 'date_format:Y-m-d']]);
        $task = PersonNotes::toTask($this->usable($note), $this->user(), $data['title'], $data['due'] ?? null);

        return $this->ok(['id' => $task->id, 'title' => $task->title], 201);
    }

    public function toGift(Request $request, int $note): JsonResponse
    {
        $data = $request->validate(['title' => ['required', 'string', 'max:255']]);

        return $this->ok(['id' => PersonNotes::toGift($this->usable($note), $this->user(), $data['title'])->id], 201);
    }

    /**
     * For the call screen of the iPhone, and which people it cannot recognise by their number.
     */
    public function callers(): JsonResponse
    {
        $rows = CallerHints::for($this->user(), $this->householdId());
        $covered = array_column($rows, 'contact_id');

        return $this->ok([
            'entries' => $rows,
            'unreadable' => Contact::query()->visibleTo($this->user(), $this->householdId())->where('call_hint', true)->whereNotNull('phone')->whereNotIn('id', $covered)->orderBy('name')->pluck('name')->all(),
        ]);
    }

    public function import(Request $request): JsonResponse
    {
        $data = $request->validate(self::CARDS);

        return $this->ok(ContactImport::take($this->user(), $this->householdId(), array_values($data['people'])));
    }

    /**
     * People who are here already, as they stand in the contacts of the phone now; `answers` decides what
     * was changed on both sides.
     */
    public function phoneSync(Request $request): JsonResponse
    {
        $data = $request->validate(self::CARDS + [
            'people.*.id' => ['required', 'integer'],
            'answers' => ['sometimes', 'array', 'max:500'],
            'answers.*' => ['array:'.implode(',', ContactSync::FIELDS)],
            'answers.*.*' => ['in:here,phone'],
        ]);

        return $this->ok(ContactSync::take($this->user(), $this->householdId(), array_values($data['people']), $data['answers'] ?? []));
    }

    /**
     * What would change in the contact of the phone if it followed this person. Changes nothing.
     */
    public function phoneCompare(Request $request, int $person): JsonResponse
    {
        $data = $request->validate(self::CARDS);

        return $this->ok(['changes' => ContactSync::ahead($this->person($person), ContactSync::card($data['people'][0]))]);
    }

    /**
     * @return array<string, mixed>
     */
    private function page(Contact $person): array
    {
        // The app keeps a copy for offline use, so the text of confidential notes never goes along.
        return (new PersonOverview($person, $this->user(), $this->householdId(), confidentialOpen: false))->all() + ['last_contact_on' => $person->last_contact_on?->toDateString()];
    }

    private function usable(int $id): ContactNote
    {
        return PersonNotes::own($this->user(), $this->householdId(), $id);
    }

    private function person(int $id): Contact
    {
        return Contact::query()->visibleTo($this->user(), $this->householdId())->findOrFail($id);
    }

    private function householdId(): int
    {
        return $this->user()->currentHousehold()->id ?? abort(404, __('You are not a member of a household yet.'));
    }
}
