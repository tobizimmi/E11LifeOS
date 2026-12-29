<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Attachment;
use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\Household;
use App\Models\Item;
use App\Models\Space;
use App\Models\Tag;
use App\Models\User;
use App\Support\AiException;
use App\Support\BrainAi;
use App\Support\CollectionReport;
use App\Support\Collections\EntryExport;
use App\Support\Editing\TextMerge;
use App\Support\EntryAi;
use App\Support\Links;
use App\Support\Security\ApiTaskLens;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Mobile API: what an entry of a collection has besides its plain fields – tags, notes, linked fields
 * and files –, filling an entry from a document, and the PDF report of a collection.
 */
class EntryExtrasController extends ApiController
{
    public function show(int $item): JsonResponse
    {
        return $this->ok($this->extras($this->entry($item)));
    }

    public function update(Request $request, int $item): JsonResponse
    {
        $entry = $this->entry($item);
        $data = $request->validate([
            'tags' => ['sometimes', 'array', 'max:50'],
            'tags.*' => ['string', 'max:60'],
            'body' => ['sometimes', 'nullable', 'string', 'max:100000'],
            'private' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('private', $data)) {
            abort_unless($this->mayHide($entry), 403);
            $entry->update(['visibility' => $data['private'] ? Item::VISIBILITY_PRIVATE : Item::VISIBILITY_SHARED]);
        }

        if (array_key_exists('body', $data)) {
            // With the text it had shown, the app keeps what someone else wrote in the meantime.
            $known = $request->input('known_body');
            $body = is_string($known) ? TextMerge::merge($known, (string) $data['body'], $entry->body()) : (string) $data['body'];
            $entry->update(['content' => [...($entry->content ?? []), 'body' => mb_substr($body, 0, 100000)]]);
        }

        if (isset($data['tags'])) {
            $entry->syncTagNames($data['tags']);
        }

        return $this->ok($this->extras($entry->refresh()));
    }

    /**
     * Tags the AI finds fitting and that the entry does not have yet.
     */
    public function suggestTags(int $item, BrainAi $ai): JsonResponse
    {
        $entry = $this->entry($item);
        $limiter = 'brain-tags:'.$this->user()->id;
        abort_if(RateLimiter::tooManyAttempts($limiter, 60), 429, __('Too many requests in a short time. Please try again in a few minutes.'));
        RateLimiter::hit($limiter, 3600);

        try {
            $names = $ai->suggestTags($entry->title, $entry->body(), $this->tagNames());
        } catch (AiException $exception) {
            abort(422, $exception->getMessage());
        }

        return $this->ok(array_values(array_diff($names, $entry->tags->pluck('name')->all())));
    }

    /**
     * Adds a file to one of the file or picture fields.
     */
    public function storeFile(Request $request, int $item, int $property): JsonResponse
    {
        $entry = $this->entry($item);
        $field = $this->fileField($entry, $property);
        $request->validate(['file' => ['required', ...Attachment::rules()]]);
        $file = Attachment::storeUpload($request->file('file'), $entry->household_id, $entry->id, $this->user()->id);
        $entry->setPropertyValue($field, $field->normalizeValue([...$this->fileIds($entry, $field), $file->id]));
        $entry->save();

        return $this->ok($this->extras($entry), 201);
    }

    public function destroyFile(int $item, int $property, int $attachment): JsonResponse
    {
        $entry = $this->entry($item);
        $field = $this->fileField($entry, $property);
        abort_unless(in_array($attachment, $this->fileIds($entry, $field), true), 404);
        $entry->setPropertyValue($field, $field->normalizeValue(array_diff($this->fileIds($entry, $field), [$attachment])));
        $entry->save();
        Attachment::where('item_id', $entry->id)->find($attachment)?->delete();

        return $this->ok($this->extras($entry));
    }

    /**
     * The AI reads a PDF or photo and names the values for the fields; nothing is saved.
     */
    public function readDocument(Request $request, int $collection, EntryAi $ai): JsonResponse
    {
        $model = $this->collection($collection)->load('properties');
        $file = $request->validate(['file' => ['required', 'file', 'mimetypes:'.implode(',', EntryAi::MEDIA_TYPES), 'max:20480']])['file'];

        try {
            $read = $ai->extract($model, (string) file_get_contents($file->getRealPath()), (string) $file->getMimeType());
        } catch (AiException $exception) {
            abort(422, $exception->getMessage());
        }

        return $this->ok(['title' => $read['title'], 'values' => (object) $read['values'], 'notes' => $read['notes']]);
    }

    /**
     * The entries the app shows, in its order, as a PDF or as a table for Excel.
     */
    public function report(Request $request, int $collection): Response
    {
        $model = $this->collection($collection)->load('properties');
        $data = $request->validate(['ids' => ['required', 'array', 'max:2000'], 'ids.*' => ['integer'], 'format' => ['sometimes', 'in:pdf,csv']]);
        $ids = array_map(intval(...), $data['ids']);
        $order = array_flip($ids);
        $entries = Item::query()->forHousehold($model->household_id)->visibleTo($this->user())->where('collection_id', $model->id)->whereIn('items.id', $ids)
            ->when($model->isTasks(), fn ($query) => $query->inTaskLens(Space::CONTEXT_PERSONAL, $model->household_id))
            ->with('creator', 'tags', 'attachments')->get()
            ->sortBy(fn (Item $entry): int => $order[$entry->id])->values()
            // Formulas are worked out with the fields of the collection.
            ->each(fn (Item $entry) => $entry->setRelation('collection', $model));

        $fields = CollectionProperty::where('collection_id', $model->id)->orderBy('position')->orderBy('id')->get();
        $refs = [];

        foreach ($entries as $entry) {
            foreach ($fields->where('type', CollectionProperty::TYPE_RELATION) as $relation) {
                array_push($refs, ...array_filter(array_map(Links::parseKey(...), (array) $entry->propertyValue($relation))));
            }
        }

        $names = User::whereIn('id', $this->household()->members()->pluck('user_id'))->pluck('name', 'id')->all();
        $nodes = Links::nodes($refs, $this->user(), $model->household_id);

        if (($data['format'] ?? 'pdf') === 'csv') {
            return response(EntryExport::csv($model, $entries, $fields, $names, $nodes), 200, ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        $pdf = CollectionReport::pdf($model, $entries, $fields, $names, $nodes);

        return response($pdf, 200, ['Content-Type' => 'application/pdf']);
    }

    /**
     * Only the author hides an entry from the others, as in the browser.
     */
    private function mayHide(Item $entry): bool
    {
        $collection = $entry->collection;

        return $collection instanceof Collection && ! $collection->isPrivate() && $entry->visibilityCanBeChangedBy($this->user());
    }

    /**
     * A picture for the notes of an entry; the app puts it into the text.
     */
    public function storePicture(Request $request, int $item): JsonResponse
    {
        $entry = $this->entry($item);
        $request->validate(['file' => ['required', ...Attachment::rules()]]);
        $attachment = Attachment::storeUpload($request->file('file'), $entry->household_id, $entry->id, $this->user()->id);

        return $this->ok(['id' => $attachment->id, 'is_image' => $attachment->isImage(), 'name' => $attachment->original_name, 'path' => '/attachments/'.$attachment->id], 201);
    }

    /**
     * @return array<string, mixed>
     */
    private function extras(Item $entry): array
    {
        $fields = CollectionProperty::where('collection_id', $entry->collection_id)->orderBy('position')->get();
        $relations = [];
        $files = [];
        // Work tasks never show up in the app's normal answers.
        $work = ApiTaskLens::workTaskIds($entry->household_id);

        foreach ($fields as $field) {
            if ($field->type === CollectionProperty::TYPE_RELATION) {
                $keys = array_values(array_filter((array) $entry->propertyValue($field), 'is_string'));
                $nodes = Links::nodes(array_values(array_filter(array_map(Links::parseKey(...), $keys))), $this->user(), $entry->household_id);
                $relations[$field->id] = array_values(array_map(
                    fn (string $key): array => ['key' => $key, 'title' => $nodes[$key]['title'], 'icon' => $nodes[$key]['icon'], 'kind' => $nodes[$key]['kind']],
                    array_filter($keys, fn (string $key): bool => isset($nodes[$key]) && ! ($nodes[$key]['type'] === Links::ITEM && in_array($nodes[$key]['id'], $work, true))),
                ));
            }

            if ($field->isFiles()) {
                $ids = $this->fileIds($entry, $field);
                $files[$field->id] = Attachment::where('item_id', $entry->id)->whereIn('id', $ids)->get()
                    ->map(fn (Attachment $file): array => ['id' => $file->id, 'name' => $file->original_name, 'is_image' => $file->isImage()])->values()->all();
            }
        }

        return [
            'tags' => $entry->tags()->orderBy('name')->pluck('name')->all(),
            'known_tags' => $this->tagNames(),
            'body' => $entry->body(),
            'relations' => (object) $relations,
            'files' => (object) $files,
            // Null when it is not up to this member.
            'private' => $this->mayHide($entry) ? $entry->isPrivate() : null,
        ];
    }

    /**
     * @return list<string>
     */
    private function tagNames(): array
    {
        return array_values(Tag::where('household_id', $this->household()->id)->orderBy('name')->pluck('name')->all());
    }

    /**
     * @return list<int>
     */
    private function fileIds(Item $entry, CollectionProperty $field): array
    {
        return array_values(array_map(intval(...), array_filter((array) $entry->propertyValue($field), 'is_numeric')));
    }

    private function fileField(Item $entry, int $id): CollectionProperty
    {
        $field = CollectionProperty::where('collection_id', $entry->collection_id)->findOrFail($id);
        abort_unless($field->isFiles(), 422);

        return $field;
    }

    private function entry(int $id): Item
    {
        $entry = Item::query()->forHousehold($this->household()->id)->visibleTo($this->user())->whereNotNull('collection_id')->with('tags')->findOrFail($id);
        ApiTaskLens::guard($entry);

        return $entry;
    }

    private function collection(int $id): Collection
    {
        return Collection::query()->visibleTo($this->user(), $this->household()->id)->findOrFail($id);
    }

    private function household(): Household
    {
        return $this->user()->currentHousehold() ?? abort(404, __('You are not a member of a household yet.'));
    }
}
