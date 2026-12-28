<?php

namespace App\Support\Collections;

use App\Models\Collection;
use App\Models\CollectionForm;
use App\Models\CollectionProperty;
use App\Models\Item;
use App\Models\User;
use App\Support\WebPush;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Forms by link for people outside: they can only add entries, never see any. Off until a member
 * switches one on, always with an end and a limit, and never for system or protected collections.
 */
class PublicForms
{
    public const DAYS = [1, 7, 30, 90];

    public const LIMITS = [10, 25, 50, 100, 500];

    /** Kinds of columns a stranger may fill: no files, no people, no links into the household. */
    private const TYPES = [
        CollectionProperty::TYPE_TEXT, CollectionProperty::TYPE_LONG_TEXT, CollectionProperty::TYPE_NUMBER, CollectionProperty::TYPE_DATE,
        CollectionProperty::TYPE_SELECT, CollectionProperty::TYPE_MULTI_SELECT, CollectionProperty::TYPE_CHECKBOX, CollectionProperty::TYPE_RATING,
        CollectionProperty::TYPE_EMAIL, CollectionProperty::TYPE_PHONE, CollectionProperty::TYPE_URL, CollectionProperty::TYPE_ADDRESS,
    ];

    public static function allowedFor(Collection $collection): bool
    {
        return $collection->system_key === null && ! $collection->protected;
    }

    /**
     * @return SupportCollection<int, CollectionProperty>
     */
    public static function possibleFields(Collection $collection): SupportCollection
    {
        return CollectionProperty::where('collection_id', $collection->id)->whereIn('type', self::TYPES)->orderBy('position')->orderBy('id')->get()->toBase();
    }

    /**
     * Switches the form on or changes it; a new end counts from today.
     *
     * @param  array{title?: ?string, intro?: ?string, fields?: list<int|string>, days?: int, max_entries?: int}  $data
     */
    public static function save(Collection $collection, User $user, array $data): CollectionForm
    {
        abort_unless(self::allowedFor($collection), 422);
        $possible = self::possibleFields($collection)->pluck('id')->all();
        $form = CollectionForm::where('collection_id', $collection->id)->first();

        if (! $form) {
            $form = new CollectionForm(['collection_id' => $collection->id, 'created_by' => $user->id, 'title' => $collection->name, 'fields' => $possible, 'max_entries' => 50, 'expires_at' => now()->addDays(30)]);
            $form->token = Str::random(40);
        }

        if (array_key_exists('title', $data)) {
            $form->title = mb_substr(trim((string) $data['title']), 0, 150) ?: $collection->name;
        }

        if (array_key_exists('intro', $data)) {
            $form->intro = mb_substr(trim((string) $data['intro']), 0, 2000) ?: null;
        }

        if (isset($data['fields'])) {
            $form->fields = array_values(array_intersect($possible, array_map('intval', $data['fields'])));
        }

        if (isset($data['days'])) {
            abort_unless(in_array((int) $data['days'], self::DAYS, true), 422);
            $form->expires_at = now()->addDays((int) $data['days']);
        }

        if (isset($data['max_entries'])) {
            abort_unless(in_array((int) $data['max_entries'], self::LIMITS, true), 422);
            $form->max_entries = (int) $data['max_entries'];
        }

        $form->save();

        return $form;
    }

    /**
     * The form behind a link; null when it does not exist, is over or full, or may no longer be filled.
     */
    public static function find(string $token): ?CollectionForm
    {
        $form = strlen($token) >= 32 ? CollectionForm::query()->whereShareToken('token', $token)->with('collection')->first() : null;

        return $form && $form->isOpen() && $form->collection && self::allowedFor($form->collection) ? $form : null;
    }

    /**
     * @return SupportCollection<int, CollectionProperty>
     */
    public static function fields(CollectionForm $form): SupportCollection
    {
        return self::possibleFields($form->collection ?? new Collection)->filter(fn (CollectionProperty $property): bool => in_array($property->id, $form->fields, true))->values();
    }

    /**
     * Checks what was sent and adds the entry; false when the limit was reached meanwhile.
     *
     * @param  array<string, mixed>  $input
     */
    public static function submit(CollectionForm $form, array $input): bool
    {
        $collection = $form->collection ?? abort(404);
        $fields = self::fields($form);
        $rules = ['title' => ['required', 'string', 'max:255', function (string $attribute, mixed $value, \Closure $fail) use ($collection): void {
            $problem = TitleColumn::problem(TitleColumn::type($collection), is_string($value) ? $value : '');

            if ($problem !== null) {
                $fail($problem);
            }
        }]];
        $names = ['title' => $collection->titleName()];

        foreach ($fields as $field) {
            $key = 'values.'.$field->id;
            $names[$key] = $field->name;
            $rules[$key] = [$field->required && $field->type !== CollectionProperty::TYPE_CHECKBOX ? 'required' : 'nullable', ...self::rules($field)];
        }

        $data = Validator::make($input, $rules, [], $names)->validate();

        return DB::transaction(function () use ($form, $collection, $fields, $data): bool {
            // Counted in the database, so that two at the same moment cannot pass the limit.
            if (CollectionForm::whereKey($form->id)->whereColumn('received', '<', 'max_entries')->where('expires_at', '>', now())->increment('received') === 0) {
                return false;
            }

            $entry = new Item([
                'household_id' => $collection->household_id,
                'collection_id' => $collection->id,
                'type' => Item::TYPE_ENTRY,
                'visibility' => $collection->entryVisibility(),
                'title' => trim($data['title']),
                'content' => ['via_form' => now()->toDateString()],
                'created_by' => $form->created_by,
                'position' => (int) Item::where('collection_id', $collection->id)->max('position') + 1,
            ]);

            foreach ($fields as $field) {
                $entry->setPropertyValue($field, $field->normalizeValue($data['values'][$field->id] ?? null));
            }

            $entry->save();

            if ($form->creator) {
                app(WebPush::class)->send($form->creator, __('New entry by form'), $collection->name.': '.Str::limit($entry->title, 80), route('collections.show', ['collection' => $collection->id, 'entry' => $entry->id]));
            }

            return true;
        });
    }

    /**
     * @return list<mixed>
     */
    private static function rules(CollectionProperty $field): array
    {
        $options = array_column($field->selectOptions(), 'id');
        $fits = fn (string $message): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($field, $message): void {
            if ($value !== null && $value !== '' && $field->normalizeValue($value) === null) {
                $fail($message);
            }
        };

        return match ($field->type) {
            CollectionProperty::TYPE_LONG_TEXT => ['string', 'max:5000'],
            CollectionProperty::TYPE_NUMBER => ['numeric'],
            CollectionProperty::TYPE_RATING => ['integer', 'between:1,5'],
            CollectionProperty::TYPE_DATE => ['date_format:Y-m-d'],
            CollectionProperty::TYPE_SELECT => ['string', 'in:'.implode(',', $options)],
            CollectionProperty::TYPE_MULTI_SELECT => ['array', 'max:50'],
            CollectionProperty::TYPE_CHECKBOX => ['boolean'],
            CollectionProperty::TYPE_EMAIL => ['string', 'max:255', $fits(__('Please enter a valid e-mail address.'))],
            CollectionProperty::TYPE_PHONE => ['string', 'max:40', $fits(__('Please enter a valid phone number.'))],
            CollectionProperty::TYPE_URL => ['string', 'max:2000', $fits(__('Please enter an address that starts with https://.'))],
            default => ['string', 'max:1000'],
        };
    }

    /**
     * What the settings of the web and the app show.
     *
     * @return array{allowed: bool, url: ?string, open: bool, title: string, intro: ?string, fields: list<int>, possible: list<array{id: int, name: string}>, max_entries: int, received: int, expires_at: ?string, days: list<int>, limits: list<int>}
     */
    public static function describe(Collection $collection): array
    {
        $form = self::allowedFor($collection) ? CollectionForm::where('collection_id', $collection->id)->first() : null;
        $possible = self::possibleFields($collection);

        return [
            'allowed' => self::allowedFor($collection),
            'url' => $form?->token ? route('collections.form', $form->token) : null,
            'open' => $form?->isOpen() ?? false,
            'title' => $form->title ?? $collection->name,
            'intro' => $form?->intro,
            'fields' => array_values($form->fields ?? $possible->pluck('id')->all()),
            'possible' => array_values($possible->map(fn (CollectionProperty $property): array => ['id' => $property->id, 'name' => $property->name])->all()),
            'max_entries' => $form->max_entries ?? 50,
            'received' => $form->received ?? 0,
            'expires_at' => $form?->expires_at->toIso8601String(),
            'days' => self::DAYS,
            'limits' => self::LIMITS,
        ];
    }
}
