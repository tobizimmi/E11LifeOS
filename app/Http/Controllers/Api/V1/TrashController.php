<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\RecordVersion;
use App\Models\TrashEntry;
use App\Support\RecordHistory;
use App\Support\Trash;
use Illuminate\Http\JsonResponse;

/**
 * Mobile API: what was deleted during the last 30 days.
 */
class TrashController extends ApiController
{
    public function index(): JsonResponse
    {
        return $this->ok([
            'days' => Trash::DAYS,
            'entries' => Trash::of($this->user())->with('user:id,name')->latest('id')->limit(500)->get()->map(fn (TrashEntry $entry): array => [
                'id' => $entry->id, 'title' => $entry->title, 'kind' => Trash::kind($entry)['label'], 'icon' => Trash::kind($entry)['icon'],
                'parts' => $entry->parts, 'files' => $entry->files, 'days_left' => $entry->daysLeft(), 'deleted_at' => $this->moment($entry->created_at),
                'by' => $entry->user_id === $this->user()->id ? null : $entry->user?->name, 'mine' => $entry->user_id === $this->user()->id,
            ])->all(),
        ]);
    }

    /**
     * Earlier values of changed records.
     */
    public function versions(): JsonResponse
    {
        return $this->ok(RecordHistory::of($this->user())->with('user:id,name')->latest('id')->limit(200)->get()->map(fn (RecordVersion $version): array => [
            'id' => $version->id, 'title' => $version->title, 'kind' => Trash::kind($version)['label'], 'icon' => Trash::kind($version)['icon'],
            'fields' => RecordHistory::describe($version), 'changed_at' => $this->moment($version->created_at), 'by' => $version->user_id === $this->user()->id ? null : $version->user?->name,
        ])->all());
    }

    public function bringBack(int $version): JsonResponse
    {
        abort_unless(RecordHistory::restore(RecordHistory::of($this->user())->findOrFail($version)), 422, __('It is not there any more. Look in the trash.'));

        return $this->ok();
    }

    public function restore(int $entry): JsonResponse
    {
        abort_unless(Trash::restore(Trash::of($this->user())->findOrFail($entry)), 422, __('What it belonged to is gone. Bring that back first.'));

        return $this->ok();
    }

    public function destroy(int $entry): JsonResponse
    {
        Trash::forget(Trash::of($this->user())->where('user_id', $this->user()->id)->findOrFail($entry));

        return $this->ok();
    }
}
