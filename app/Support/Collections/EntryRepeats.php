<?php

namespace App\Support\Collections;

use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\HouseholdMember;
use App\Models\Item;
use App\Models\User;
use App\Support\Recurrence;
use Illuminate\Support\Carbon;

/**
 * Entries that come again: a template of a collection can add its entry every day, week, month or
 * year ("read the meters on the 1st"). Kept with the template: repeat, next (the day), anchor (the
 * day of the month it started with) and by (whose entry it becomes).
 */
class EntryRepeats
{
    public const RULES = [Recurrence::DAILY, Recurrence::WEEKLY, Recurrence::MONTHLY, Recurrence::YEARLY];

    /**
     * @return array<string, string>
     */
    public static function choices(): array
    {
        return ['' => __('Does not repeat'), Recurrence::DAILY => __('Every day'), Recurrence::WEEKLY => __('Every week'), Recurrence::MONTHLY => __('Every month'), Recurrence::YEARLY => __('Every year')];
    }

    /**
     * Switches the repetition of a template on or off, from a day on (tomorrow at the earliest:
     * the entries are added at night).
     */
    public static function set(Collection $collection, string $templateId, string $rule, ?string $from, User $user): bool
    {
        if (! in_array($rule, ['', ...self::RULES], true)) {
            return false;
        }

        $day = $from !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) === 1 ? max($from, today()->addDay()->toDateString()) : today()->addDay()->toDateString();

        return EntryCopies::changeTemplate($collection, $templateId, $rule === ''
            ? ['repeat' => '', 'next' => '', 'anchor' => 0, 'by' => 0]
            : ['repeat' => $rule, 'next' => $day, 'anchor' => Carbon::parse($day)->day, 'by' => $user->id]);
    }

    /**
     * Adds the entries whose day has come; one that was missed (server off) comes once, not many times.
     *
     * @return int how many were added
     */
    public static function run(?Carbon $now = null): int
    {
        $today = ($now ?? now())->copy()->startOfDay();
        $added = 0;

        foreach (Collection::query()->whereNotNull('entry_templates')->get() as $collection) {
            foreach (EntryCopies::templates($collection) as $template) {
                if ($template['repeat'] === '' || $template['next'] === '' || $template['next'] > $today->toDateString()) {
                    continue;
                }

                // Noted first: an error must not add the same entry every day.
                $day = $template['next'];
                EntryCopies::changeTemplate($collection, $template['id'], ['next' => (string) Recurrence::next($day, $template['repeat'], $today, $template['anchor'] ?: null)]);
                $added += rescue(fn (): bool => self::add($collection, $template, $day), false) ? 1 : 0;
            }
        }

        return $added;
    }

    /**
     * @param  array{id: string, name: string, title: string, values: array<int|string, mixed>, tags: list<string>, body: string, standard: bool, repeat: string, next: string, anchor: int, by: int}  $template
     */
    private static function add(Collection $collection, array $template, string $day): bool
    {
        $members = HouseholdMember::where('household_id', $collection->household_id)->pluck('user_id')->map(fn (mixed $id): int => (int) $id)->values()->all();
        $user = User::whereIn('id', $members)->find($template['by']);

        // Whoever set it up left the household.
        if ($user === null) {
            return false;
        }

        $entry = new Item([
            'household_id' => $collection->household_id,
            'collection_id' => $collection->id,
            'type' => Item::TYPE_ENTRY,
            'visibility' => $collection->entryVisibility(),
            'title' => $template['title'] ?: $template['name'],
            'content' => ['body' => $template['body']],
            'created_by' => $user->id,
            'position' => (int) Item::where('collection_id', $collection->id)->max('position') + 1,
        ]);
        $shift = null;

        foreach (CollectionProperty::where('collection_id', $collection->id)->orderBy('position')->orderBy('id')->get() as $property) {
            if ($property->isComputed() || $property->isFiles()) {
                continue;
            }

            $value = $template['values'][$property->id] ?? $property->resolvedDefault($user->id);

            // The first date becomes the day it is due; the others keep their distance to it.
            if ($property->type === CollectionProperty::TYPE_DATE && is_string($template['values'][$property->id] ?? null)) {
                $value = (string) (new Item)->forceFill(['properties' => $template['values']])->propertySpan($property);
                $shift ??= (int) Carbon::parse(substr($value, 0, 10))->diffInDays(Carbon::parse($day), false);
                $value = (string) preg_replace_callback('/\d{4}-\d{2}-\d{2}/', fn (array $match): string => Carbon::parse($match[0])->addDays($shift)->toDateString(), $value);
            }

            $value = $property->normalizeValue($value, $members);
            $value !== null && $entry->setPropertyValue($property, $value);
        }

        $entry->save();
        $entry->syncTagNames($template['tags']);

        return true;
    }
}
