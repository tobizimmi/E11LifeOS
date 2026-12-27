<?php

namespace App\Support\Today;

use App\Events\HouseholdItemsChanged;
use App\Models\Collection as TaskCollection;
use App\Models\CollectionProperty;
use App\Models\Item;
use App\Models\User;
use App\Support\Shopping\ShoppingReminder;
use App\Support\WebPush;
use Illuminate\Support\Facades\URL;

/**
 * Tasks somebody else gave you: accept them, hand them back, tick them off or move them – from the
 * notification itself (signed links, no session needed), the overview and the app.
 */
class TaskHandover
{
    public const ACTIONS = ['accept', 'back', 'done', 'tomorrow'];

    /**
     * Buttons for a notification; the links are valid for a week.
     *
     * @param  list<string>  $actions
     * @return list<array{label: string, url: string}>
     */
    public static function buttons(User $user, Item $task, array $actions): array
    {
        $labels = ['accept' => __('Accept'), 'back' => __('Hand back'), 'done' => __('Done'), 'tomorrow' => __('Tomorrow')];

        return array_map(fn (string $action): array => [
            'label' => $labels[$action],
            'url' => URL::temporarySignedRoute('push.task', now()->addWeek(), ['user' => $user->id, 'task' => $task->id, 'action' => $action]),
        ], $actions);
    }

    /**
     * The same buttons for the iPhone app, which knows them by name: action => signed address.
     *
     * @param  list<array{label: string, url: string}>  $buttons
     * @return array<string, string>
     */
    public static function answers(array $buttons): array
    {
        $answers = [];

        foreach ($buttons as $button) {
            $path = (string) parse_url($button['url'], PHP_URL_PATH);

            if ((str_contains($path, '/push-task/') && in_array(basename($path), self::ACTIONS, true)) || (str_contains($path, '/push-shopping/') && in_array(basename($path), ShoppingReminder::ACTIONS, true))) {
                $answers[basename($path)] = $button['url'];
            }
        }

        return $answers;
    }

    /**
     * Notes who gave the task away, until it is accepted.
     */
    public static function mark(Item $task, ?int $by): void
    {
        $content = $task->content ?? [];
        unset($content['assigned_by']);
        $task->content = $by !== null ? $content + ['assigned_by' => $by] : ($content ?: null);
        $task->saveQuietly();
    }

    public static function giver(Item $task): ?int
    {
        return isset($task->content['assigned_by']) ? (int) $task->content['assigned_by'] : null;
    }

    /**
     * Carries out an answer of this member; null when it is not (any more) theirs to answer.
     */
    public static function answer(User $user, int $taskId, string $action): ?string
    {
        $task = Item::query()->ofType(Item::TYPE_TODO)->visibleTo($user)->with('collection.properties')->find($taskId);

        if (! $task || ! $user->households()->whereKey($task->household_id)->exists() || self::person($task) !== $user->id) {
            return null;
        }

        if ($task->done) {
            return __('This task is already done.');
        }

        if ($action === 'accept') {
            self::mark($task, null);

            return __('Accepted: :title', ['title' => self::short($task)]);
        }

        if ($action === 'done') {
            $task->update(['done' => true]);

            return __('Done: :title', ['title' => self::short($task)]);
        }

        if ($action === 'tomorrow') {
            Replan::move($task, today()->addDay()->toDateString());

            return __('Moved to tomorrow');
        }

        return $action === 'back' ? self::handBack($user, $task) : null;
    }

    /**
     * Back to whoever gave it away; without that person it is open for everybody again.
     */
    private static function handBack(User $user, Item $task): string
    {
        $giver = User::find(self::giver($task) ?? 0);
        $giver = $giver && $giver->id !== $user->id && $giver->households()->whereKey($task->household_id)->exists() ? $giver : null;
        $property = self::assigneeProperty($task);

        if ($property) {
            $task->setPropertyValue($property, $giver?->id);
        }

        // Quietly: the giver gets the message below, not "New task for you".
        self::mark($task, null);
        HouseholdItemsChanged::dispatch((int) $task->household_id, $task->type);

        if ($giver) {
            app(WebPush::class)->send($giver, '↩️ '.__(':name hands a task back', ['name' => $user->name]), $task->title, route('tasks.index', ['task' => $task->id]));
        }

        return $giver ? __('Handed back to :name.', ['name' => $giver->name]) : __('The task is open for everybody again.');
    }

    public static function assigneeProperty(Item $task): ?CollectionProperty
    {
        $collection = $task->collection;

        return $collection instanceof TaskCollection ? $collection->systemProperty('assignee') : null;
    }

    /**
     * The assigned member, otherwise whoever created the task.
     */
    private static function person(Item $task): int
    {
        $property = self::assigneeProperty($task);

        return (int) (($property ? $task->propertyValue($property) : null) ?: $task->created_by);
    }

    private static function short(Item $task): string
    {
        return mb_strimwidth($task->title, 0, 40, '…');
    }
}
