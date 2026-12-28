<?php

namespace App\Support\Collections;

use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\Item;
use App\Models\User;
use App\Support\QuickCapture;
use Illuminate\Support\Facades\DB;

/**
 * A button column: one tap sets other columns of the entry ("done today by me") and, if wanted, adds a
 * task. Settings in the column's options: label, steps (property, value), task (its text), confirm.
 */
class EntryButton
{
    public const MOST_STEPS = 6;

    /**
     * @return array{label: string, steps: list<array{property: int, value: string}>, task: string, confirm: bool}
     */
    public static function config(CollectionProperty $button): array
    {
        $options = $button->options ?? [];
        $steps = [];

        foreach (is_array($options['steps'] ?? null) ? $options['steps'] : [] as $step) {
            if (is_array($step) && isset($step['property'])) {
                $steps[] = ['property' => (int) $step['property'], 'value' => is_scalar($step['value'] ?? null) ? (string) $step['value'] : ''];
            }
        }

        return [
            'label' => is_string($options['label'] ?? null) && $options['label'] !== '' ? $options['label'] : $button->name,
            'steps' => array_slice($steps, 0, self::MOST_STEPS),
            'task' => is_string($options['task'] ?? null) ? $options['task'] : '',
            'confirm' => ($options['confirm'] ?? false) === true,
        ];
    }

    /**
     * Columns a button can set.
     */
    public static function canSet(CollectionProperty $property): bool
    {
        return ! $property->isFiles() && ! $property->isComputed() && $property->type !== CollectionProperty::TYPE_RELATION;
    }

    /**
     * Values that are only worked out when the button is pressed.
     *
     * @return array<string, string>
     */
    public static function moving(CollectionProperty $property): array
    {
        return match ($property->type) {
            CollectionProperty::TYPE_DATE => ['today' => __('Today'), 'today+1' => __('Tomorrow'), 'today+7' => __('In a week'), 'today+30' => __('In 30 days'), 'today+365' => __('In a year')],
            CollectionProperty::TYPE_PERSON => ['me' => __('Whoever presses it')],
            CollectionProperty::TYPE_NUMBER => ['+1' => __('One more'), '-1' => __('One less')],
            CollectionProperty::TYPE_PROGRESS => ['+10' => __('10 % more'), '100' => '100 %'],
            CollectionProperty::TYPE_CHECKBOX => ['toggle' => __('The other way round'), '1' => __('Ticked')],
            default => [],
        };
    }

    /**
     * Settings as they can be stored; null when something does not fit the collection.
     *
     * @param  array<string, mixed>  $given
     * @param  list<int>  $members
     * @return array<string, mixed>|null
     */
    public static function options(CollectionProperty $button, array $given, array $members): ?array
    {
        $now = self::config($button);
        $columns = CollectionProperty::where('collection_id', $button->collection_id)->get()->keyBy('id');
        $steps = [];

        foreach (array_key_exists('steps', $given) ? (array) $given['steps'] : $now['steps'] as $step) {
            $column = is_array($step) ? $columns->get((int) ($step['property'] ?? 0)) : null;
            $value = is_array($step) && is_scalar($step['value'] ?? null) ? trim((string) $step['value']) : '';

            if (! $column instanceof CollectionProperty || ! self::canSet($column)) {
                // A column that was deleted meanwhile is left out, a wrong one is refused.
                if (array_key_exists('steps', $given) && $column !== null) {
                    return null;
                }

                continue;
            }

            if ($value !== '' && ! self::isMoving($column, $value) && self::fixed($column, $value, $members) === null) {
                return null;
            }

            $steps[] = ['property' => $column->id, 'value' => mb_substr($value, 0, 500)];
        }

        $text = fn (string $key, int $length): string => mb_substr(trim(is_string($given[$key] ?? null) ? $given[$key] : (string) $now[$key]), 0, $length);

        return array_filter([
            'label' => ($label = $text('label', 40)) === $button->name ? '' : $label,
            'steps' => array_slice($steps, 0, self::MOST_STEPS),
            'task' => $text('task', 200),
            'confirm' => (bool) ($given['confirm'] ?? $now['confirm']),
        ]);
    }

    /**
     * Does what the button is for. The entry must be one the member may change.
     *
     * @param  list<int>  $members
     */
    public static function press(CollectionProperty $button, Item $entry, User $user, array $members): string
    {
        $config = self::config($button);
        $columns = CollectionProperty::where('collection_id', $button->collection_id)->get()->keyBy('id');

        return DB::transaction(function () use ($config, $columns, $entry, $user, $members): string {
            foreach ($config['steps'] as $step) {
                $column = $columns->get($step['property']);

                if ($column instanceof CollectionProperty && self::canSet($column)) {
                    $entry->setPropertyValue($column, self::value($column, $step['value'], $entry, $user, $members));
                }
            }

            $entry->save();

            if ($config['task'] === '') {
                return __('Done.');
            }

            $collection = $entry->collection;
            $title = str_ireplace(['{'.($collection instanceof Collection ? $collection->titleName() : '').'}', '{'.__('Title').'}'], $entry->title, $config['task']);

            // What a private entry is about stays private.
            QuickCapture::task($user, $entry->household_id, $title, private: $entry->visibility !== Item::VISIBILITY_SHARED || ($collection instanceof Collection && $collection->isPrivate()));

            return __('Done, and a task was added.');
        });
    }

    /**
     * Sets one column and saves; false when the value does not fit.
     *
     * @param  list<int>  $members
     */
    public static function setOne(CollectionProperty $column, string $value, Item $entry, User $user, array $members): bool
    {
        if ($value !== '' && ! self::isMoving($column, $value) && self::fixed($column, $value, $members) === null) {
            return false;
        }

        $entry->setPropertyValue($column, self::value($column, $value, $entry, $user, $members));
        $entry->save();

        return true;
    }

    private static function isMoving(CollectionProperty $column, string $value): bool
    {
        return match ($column->type) {
            CollectionProperty::TYPE_DATE => preg_match('/^today(\+\d{1,3})?$/', $value) === 1,
            CollectionProperty::TYPE_PERSON => $value === 'me',
            CollectionProperty::TYPE_NUMBER, CollectionProperty::TYPE_PROGRESS => preg_match('/^[+-]\d{1,6}$/', $value) === 1,
            CollectionProperty::TYPE_CHECKBOX => $value === 'toggle',
            default => false,
        };
    }

    /**
     * @param  list<int>  $members
     */
    private static function value(CollectionProperty $column, string $value, Item $entry, User $user, array $members): mixed
    {
        if ($value === '') {
            return null;
        }

        if (! self::isMoving($column, $value)) {
            return self::fixed($column, $value, $members);
        }

        $now = $entry->propertyValue($column);

        return $column->normalizeValue(match ($column->type) {
            CollectionProperty::TYPE_DATE => today()->addDays((int) substr($value, 6))->toDateString(),
            CollectionProperty::TYPE_PERSON => $user->id,
            CollectionProperty::TYPE_CHECKBOX => ! $now,
            default => (is_numeric($now) ? $now : 0) + (int) $value,
        }, $members);
    }

    /**
     * @param  list<int>  $members
     */
    private static function fixed(CollectionProperty $column, string $value, array $members): mixed
    {
        return $column->normalizeValue(match ($column->type) {
            CollectionProperty::TYPE_MULTI_SELECT => array_map(trim(...), explode(',', $value)),
            CollectionProperty::TYPE_NUMBER => str_replace(',', '.', $value),
            default => $value,
        }, $members);
    }
}
