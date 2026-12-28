<?php

namespace App\Support\Collections;

use App\Models\Collection;
use App\Models\CollectionProperty;
use App\Models\Item;
use App\Models\User;
use App\Support\PropertyDisplay;
use Illuminate\Support\Carbon;

/**
 * Works out the formula of a column for one entry (no eval). It calculates with numbers, texts and
 * dates: "{Preis} * {Menge}", "{Kauf} + 14", "{Fällig} - HEUTE()", "WENN({Menge} > 10; "viel"; "wenig")".
 * Columns are named in braces; functions have a German and an English name (self::FUNCTIONS).
 *
 * An empty number counts as 0, an empty date makes the result empty. A formula that is wrong or
 * divides by zero gives null (shown as empty), so it never breaks a view; problem() says what is wrong.
 */
class FormulaEvaluator
{
    /** Name => [what it is called inside, fewest values, most values]. */
    public const FUNCTIONS = [
        'WENN' => ['if', 2, 3], 'IF' => ['if', 2, 3], 'UND' => ['and', 1, 20], 'AND' => ['and', 1, 20], 'ODER' => ['or', 1, 20], 'OR' => ['or', 1, 20],
        'NICHT' => ['not', 1, 1], 'NOT' => ['not', 1, 1], 'LEER' => ['empty', 1, 1], 'EMPTY' => ['empty', 1, 1],
        'HEUTE' => ['today', 0, 0], 'TODAY' => ['today', 0, 0], 'DATUM' => ['date', 1, 1], 'DATE' => ['date', 1, 1],
        'JAHR' => ['year', 1, 1], 'YEAR' => ['year', 1, 1], 'MONAT' => ['month', 1, 1], 'MONTH' => ['month', 1, 1], 'TAG' => ['day', 1, 1], 'DAY' => ['day', 1, 1],
        'PLUSMONATE' => ['addmonths', 2, 2], 'ADDMONTHS' => ['addmonths', 2, 2],
        'RUNDEN' => ['round', 1, 2], 'ROUND' => ['round', 1, 2], 'AUFRUNDEN' => ['roundup', 1, 2], 'ROUNDUP' => ['roundup', 1, 2], 'ABRUNDEN' => ['rounddown', 1, 2], 'ROUNDDOWN' => ['rounddown', 1, 2],
        'ABS' => ['abs', 1, 1], 'MIN' => ['min', 1, 20], 'MAX' => ['max', 1, 20],
        'ENTHÄLT' => ['contains', 2, 2], 'CONTAINS' => ['contains', 2, 2], 'GROSS' => ['upper', 1, 1], 'UPPER' => ['upper', 1, 1], 'KLEIN' => ['lower', 1, 1], 'LOWER' => ['lower', 1, 1],
        'LÄNGE' => ['length', 1, 1], 'LENGTH' => ['length', 1, 1],
    ];

    /** Stands for a date that is not filled in: calculating with it gives nothing, not 1 January 1970. */
    private const NO_DATE = "\0no date";

    private const MOST_CHARACTERS = 1000;

    /**
     * @var list<array{type: string, value: string}>
     */
    private array $tokens = [];

    private int $pos = 0;

    /**
     * Formulas being worked out right now, so that two that mention each other come to an end.
     *
     * @var array<int, true>
     */
    private static array $open = [];

    /**
     * @param  \Closure(string): (float|bool|string|Carbon|null)  $lookUp  value of a column by its lower-cased name
     */
    private function __construct(private \Closure $lookUp) {}

    /**
     * The result as a number, for sums, charts and older callers; null when it is none.
     *
     * @param  iterable<int, CollectionProperty>  $properties  The entry's collection's columns.
     */
    public static function forItem(CollectionProperty $formula, Item $item, iterable $properties): ?float
    {
        $result = self::result($formula, $item, $properties);

        return is_float($result) ? $result : null;
    }

    /**
     * @param  iterable<int, CollectionProperty>  $properties  The entry's collection's columns.
     */
    public static function result(CollectionProperty $formula, Item $item, iterable $properties): float|bool|string|Carbon|null
    {
        $expression = $formula->formulaExpression();
        $key = (int) $formula->id;

        if (trim($expression) === '' || isset(self::$open[$key])) {
            return null;
        }

        self::$open[$key] = true;

        try {
            return self::calculate($expression, fn (string $name): float|bool|string|Carbon|null => self::valueOf($name, $item, $properties));
        } finally {
            unset(self::$open[$key]);
        }
    }

    /**
     * The result as it is shown, numbers in the format of the column.
     *
     * @param  iterable<int, CollectionProperty>  $properties
     */
    public static function display(CollectionProperty $formula, Item $item, iterable $properties): ?string
    {
        $result = self::result($formula, $item, $properties);

        return is_float($result) ? PropertyFormat::number($formula, $result) : ($result === null || $result === '' ? null : self::text($result));
    }

    /**
     * Evaluates an expression with number references, or null when it is malformed or no number.
     *
     * @param  array<string, float>  $values
     */
    public static function evaluate(string $expression, array $values): ?float
    {
        $result = self::calculate($expression, fn (string $name): float => $values[$name] ?? 0.0);

        return is_float($result) ? $result : null;
    }

    /**
     * @param  \Closure(string): (float|bool|string|Carbon|null)  $lookUp
     */
    public static function calculate(string $expression, \Closure $lookUp): float|bool|string|Carbon|null
    {
        try {
            $result = (self::parse($expression, $lookUp))();

            return $result === self::NO_DATE || (is_float($result) && ! is_finite($result)) ? null : ($result ?? 0.0);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * What is wrong with a formula, in words; null when it can be worked out.
     *
     * @param  iterable<int, CollectionProperty>  $properties
     */
    public static function problem(string $expression, iterable $properties, string $title = ''): ?string
    {
        if (trim($expression) === '') {
            return null;
        }

        try {
            self::parse($expression, fn (string $name): float => 0.0);
        } catch (FormulaProblem $problem) {
            return $problem->getMessage();
        } catch (\Throwable) {
            return __('This formula cannot be worked out.');
        }

        $known = [mb_strtolower($title), mb_strtolower(__('Title'))];

        foreach ($properties as $property) {
            if (self::isUsable($property)) {
                $known[] = mb_strtolower(trim($property->name));
            }
        }

        preg_match_all('/\{([^}]*)\}/u', (string) preg_replace('/"[^"]*"/u', '', $expression), $names);

        foreach ($names[1] as $name) {
            if (! in_array(mb_strtolower(trim($name)), $known, true)) {
                return __('There is no column “:name” to calculate with.', ['name' => trim($name)]);
            }
        }

        return null;
    }

    /**
     * Whether a formula can use the values of a column.
     */
    public static function isUsable(CollectionProperty $property): bool
    {
        return ! $property->isFiles() && ! in_array($property->type, [CollectionProperty::TYPE_RELATION, CollectionProperty::TYPE_BUTTON, CollectionProperty::TYPE_DOCUMENTS], true);
    }

    // ── Values ───────────────────────────────────────────────────────────

    /**
     * @param  iterable<int, CollectionProperty>  $properties
     */
    private static function valueOf(string $name, Item $item, iterable $properties): float|bool|string|Carbon|null
    {
        $columns = collect($properties);
        $property = $columns->first(fn (CollectionProperty $column): bool => mb_strtolower(trim($column->name)) === $name);

        if (! $property instanceof CollectionProperty) {
            $collection = $item->relationLoaded('collection') ? $item->collection : null;
            $title = $collection instanceof Collection ? $collection->titleName() : __('Title');

            return in_array($name, [mb_strtolower($title), mb_strtolower(__('Title'))], true) ? self::title($item) : null;
        }

        if (! self::isUsable($property)) {
            return null;
        }

        $value = match ($property->type) {
            CollectionProperty::TYPE_FORMULA => self::result($property, $item, $columns),
            CollectionProperty::TYPE_ROLLUP => RollupResolver::forItem($property, $item, $columns),
            CollectionProperty::TYPE_LOOKUP => LookupResolver::forItem($property, $item, $columns),
            default => $item->propertyValue($property),
        };

        return match ($property->type) {
            CollectionProperty::TYPE_FORMULA, CollectionProperty::TYPE_ROLLUP, CollectionProperty::TYPE_LOOKUP => $value,
            CollectionProperty::TYPE_NUMBER, CollectionProperty::TYPE_RATING, CollectionProperty::TYPE_PROGRESS => is_numeric($value) ? (float) $value : null,
            CollectionProperty::TYPE_CHECKBOX => (bool) $value,
            CollectionProperty::TYPE_DATE, CollectionProperty::TYPE_CREATED_AT, CollectionProperty::TYPE_UPDATED_AT => is_string($value) && $value !== '' ? Carbon::parse(substr($value, 0, 10))->startOfDay() : self::NO_DATE,
            CollectionProperty::TYPE_SELECT, CollectionProperty::TYPE_MULTI_SELECT => implode(', ', array_filter(array_map(fn (mixed $id): ?string => $property->option((string) $id)['name'] ?? null, (array) $value))),
            CollectionProperty::TYPE_PERSON, CollectionProperty::TYPE_CREATED_BY => self::person((int) $value),
            CollectionProperty::TYPE_AUTO_NUMBER => PropertyDisplay::format($property, $item)['text'] ?? '',
            default => is_scalar($value) ? (string) $value : '',
        };
    }

    private static function title(Item $item): float|string|Carbon
    {
        $value = TitleColumn::value($item);

        return is_string($value) && TitleColumn::typeOf($item->collection_id) === CollectionProperty::TYPE_DATE ? Carbon::parse($value) : ($value ?? $item->title);
    }

    private static function person(int $id): string
    {
        $key = 'formula.person.'.$id;
        $known = request()->attributes->get($key);

        if (! is_string($known)) {
            $known = $id > 0 ? (string) User::whereKey($id)->value('name') : '';
            request()->attributes->set($key, $known);
        }

        return $known;
    }

    public static function text(float|bool|string|Carbon|null $value): string
    {
        return match (true) {
            $value === self::NO_DATE => '',
            is_float($value) => rtrim(rtrim(number_format($value, 4, ',', ''), '0'), ','),
            is_bool($value) => $value ? __('Yes') : __('No'),
            $value instanceof Carbon => $value->format('d.m.Y'),
            default => (string) $value,
        };
    }

    private static function number(mixed $value): float
    {
        return match (true) {
            $value === null, $value === '' => 0.0,
            is_float($value) => $value,
            is_bool($value) => $value ? 1.0 : 0.0,
            is_string($value) && is_numeric(str_replace(',', '.', $value)) => (float) str_replace(',', '.', $value),
            default => throw new \RuntimeException('Not a number'),
        };
    }

    private static function date(mixed $value): Carbon
    {
        return $value instanceof Carbon ? $value->copy() : throw new \RuntimeException('Not a date');
    }

    private static function truth(mixed $value): bool
    {
        return $value !== self::NO_DATE && $value !== null && $value !== '' && $value !== false && $value !== 0.0;
    }

    private static function calculateWith(string $sign, mixed $left, mixed $right): float|string|Carbon
    {
        if ($sign === '&') {
            return self::text($left).self::text($right);
        }

        if (in_array(self::NO_DATE, [$left, $right], true)) {
            throw new \RuntimeException('An empty date');
        }

        if ($left instanceof Carbon || $right instanceof Carbon) {
            return match (true) {
                $sign === '-' && $left instanceof Carbon && $right instanceof Carbon => (float) round($right->diffInDays($left, false)),
                $sign === '+' && ! ($left instanceof Carbon && $right instanceof Carbon) => $left instanceof Carbon ? self::days($left, self::number($right)) : self::days(self::date($right), self::number($left)),
                $sign === '-' && $left instanceof Carbon => self::days($left, -self::number($right)),
                default => throw new \RuntimeException('Not possible with dates'),
            };
        }

        // Two texts are put together, "12" and "3" are still numbers.
        if ($sign === '+' && ((is_string($left) && $left !== '' && ! is_numeric(str_replace(',', '.', $left))) || (is_string($right) && $right !== '' && ! is_numeric(str_replace(',', '.', $right))))) {
            return self::text($left).self::text($right);
        }

        [$a, $b] = [self::number($left), self::number($right)];

        return match ($sign) {
            '+' => $a + $b,
            '-' => $a - $b,
            '*' => $a * $b,
            default => $b === 0.0 ? throw new \RuntimeException('Division by zero') : $a / $b,
        };
    }

    private static function days(Carbon $date, float $days): Carbon
    {
        return abs($days) > 100000 ? throw new \RuntimeException('Too far away') : $date->copy()->addDays((int) round($days));
    }

    private static function compare(string $sign, mixed $left, mixed $right): bool
    {
        $isNothing = fn (mixed $value): bool => $value === null || $value === '' || $value === self::NO_DATE;

        if ($left instanceof Carbon || $right instanceof Carbon || in_array(self::NO_DATE, [$left, $right], true)) {
            if ($isNothing($left) || $isNothing($right)) {
                $same = $isNothing($left) && $isNothing($right);

                return ($sign === '=' && $same) || ($sign === '<>' && ! $same);
            }

            $order = self::date($left)->startOfDay() <=> self::date($right)->startOfDay();
        } elseif (is_string($left) || is_string($right)) {
            $numbers = is_numeric(str_replace(',', '.', self::text($left))) && is_numeric(str_replace(',', '.', self::text($right)));
            $order = $numbers ? self::number(self::text($left)) <=> self::number(self::text($right)) : mb_strtolower(self::text($left)) <=> mb_strtolower(self::text($right));
        } else {
            $order = self::number($left) <=> self::number($right);
        }

        return match ($sign) {
            '=' => $order === 0,
            '<>' => $order !== 0,
            '<' => $order < 0,
            '>' => $order > 0,
            '<=' => $order <= 0,
            default => $order >= 0,
        };
    }

    /**
     * @param  list<\Closure(): (float|bool|string|Carbon|null)>  $values  worked out only when needed
     */
    private static function call(string $function, array $values): float|bool|string|Carbon|null
    {
        $all = fn (): array => array_map(fn (\Closure $value): mixed => $value(), $values);

        return match ($function) {
            'if' => self::truth($values[0]()) ? $values[1]() : (isset($values[2]) ? $values[2]() : ''),
            'and' => collect($values)->every(fn (\Closure $value): bool => self::truth($value())),
            'or' => collect($values)->contains(fn (\Closure $value): bool => self::truth($value())),
            'not' => ! self::truth($values[0]()),
            'empty' => in_array($values[0](), [null, '', self::NO_DATE, false], true),
            'today' => today(),
            'date' => self::readDate(self::text($values[0]())),
            'year' => (float) self::date($values[0]())->year,
            'month' => (float) self::date($values[0]())->month,
            'day' => (float) self::date($values[0]())->day,
            'addmonths' => self::date($values[0]())->addMonthsNoOverflow((int) max(-1200, min(1200, self::number($values[1]())))),
            'round', 'roundup', 'rounddown' => ColumnSummary::round(self::number($values[0]()), ['round' => 'near', 'roundup' => 'up', 'rounddown' => 'down'][$function], (int) max(-6, min(6, isset($values[1]) ? self::number($values[1]()) : 0))),
            'abs' => abs(self::number($values[0]())),
            'min', 'max' => self::extreme($all(), $function === 'max'),
            'contains' => ($part = mb_strtolower(self::text($values[1]()))) !== '' && str_contains(mb_strtolower(self::text($values[0]())), $part),
            'upper' => mb_strtoupper(self::text($values[0]())),
            'lower' => mb_strtolower(self::text($values[0]())),
            default => (float) mb_strlen(self::text($values[0]())),
        };
    }

    /**
     * @param  list<mixed>  $values
     */
    private static function extreme(array $values, bool $largest): float|Carbon
    {
        $dates = array_values(array_filter($values, fn (mixed $value): bool => $value instanceof Carbon));

        if ($dates !== []) {
            usort($dates, fn (Carbon $a, Carbon $b): int => $a <=> $b);

            return $largest ? end($dates) : $dates[0];
        }

        $numbers = array_map(self::number(...), $values);

        return $largest ? max($numbers) : min($numbers);
    }

    private static function readDate(string $text): Carbon
    {
        return match (1) {
            preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', trim($text), $m) => Carbon::createStrict((int) $m[1], (int) $m[2], (int) $m[3]),
            preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', trim($text), $m) => Carbon::createStrict((int) $m[3], (int) $m[2], (int) $m[1]),
            default => throw new \RuntimeException('No date'),
        };
    }

    // ── Reading the formula ──────────────────────────────────────────────

    /**
     * @param  \Closure(string): (float|bool|string|Carbon|null)  $lookUp
     * @return \Closure(): (float|bool|string|Carbon|null)
     */
    private static function parse(string $expression, \Closure $lookUp): \Closure
    {
        $reader = new self($lookUp);
        $reader->tokens = $reader->tokenize(mb_substr($expression, 0, self::MOST_CHARACTERS));
        $value = $reader->comparison();

        if (($left = $reader->peek()) !== null) {
            throw new FormulaProblem(__('“:part” does not fit here.', ['part' => $left['value']]));
        }

        return $value;
    }

    /**
     * @return list<array{type: string, value: string}>
     */
    private function tokenize(string $expression): array
    {
        $tokens = [];
        // Typographic signs that phones put in by themselves.
        $rest = strtr($expression, ['„' => '"', '“' => '"', '”' => '"', '−' => '-', '–' => '-', '×' => '*', '·' => '*', '÷' => '/', '≤' => '<=', '≥' => '>=', '≠' => '<>', '!=' => '<>', '==' => '=']);

        while (($rest = ltrim($rest)) !== '') {
            [$type, $value, $length] = match (1) {
                preg_match('/^\{([^{}]*)\}/u', $rest, $m) => ['ref', mb_strtolower(trim($m[1])), strlen($m[0])],
                preg_match('/^"([^"]*)"/u', $rest, $m) => ['text', $m[1], strlen($m[0])],
                // A comma between digits is a decimal comma; values of a function are separated by ";" or ", ".
                preg_match('/^(\d+(?:[.,]\d+)?|\.\d+)/', $rest, $m) => ['num', str_replace(',', '.', $m[0]), strlen($m[0])],
                preg_match('/^\p{L}+/u', $rest, $m) => ['name', mb_strtoupper($m[0]), strlen($m[0])],
                preg_match('/^(<=|>=|<>|[-+*\/()&=<>])/', $rest, $m) => [$m[0], $m[0], strlen($m[0])],
                preg_match('/^[;,]/', $rest, $m) => [';', ';', 1],
                preg_match('/^["{]/', $rest) => throw new FormulaProblem($rest[0] === '{' ? __('A “}” is missing.') : __('A quotation mark is missing.')),
                default => throw new FormulaProblem(__('“:part” does not fit here.', ['part' => mb_substr($rest, 0, 1)])),
            };
            $tokens[] = ['type' => $type, 'value' => $value];
            $rest = substr($rest, $length);
        }

        return $tokens;
    }

    /**
     * @return \Closure(): (float|bool|string|Carbon|null)
     */
    private function comparison(): \Closure
    {
        $left = $this->sum();
        $sign = $this->take(['=', '<>', '<', '>', '<=', '>=']);

        if ($sign === null) {
            return $left;
        }

        $right = $this->sum();

        return fn (): bool => self::compare($sign, $left(), $right());
    }

    /**
     * @return \Closure(): (float|bool|string|Carbon|null)
     */
    private function sum(): \Closure
    {
        $value = $this->product();

        while (($sign = $this->take(['+', '-', '&'])) !== null) {
            [$left, $right] = [$value, $this->product()];
            $value = fn (): float|string|Carbon => self::calculateWith($sign, $left(), $right());
        }

        return $value;
    }

    /**
     * @return \Closure(): (float|bool|string|Carbon|null)
     */
    private function product(): \Closure
    {
        $value = $this->factor();

        while (($sign = $this->take(['*', '/'])) !== null) {
            [$left, $right] = [$value, $this->factor()];
            $value = fn (): float|string|Carbon => self::calculateWith($sign, $left(), $right());
        }

        return $value;
    }

    /**
     * @return \Closure(): (float|bool|string|Carbon|null)
     */
    private function factor(): \Closure
    {
        $token = $this->peek() ?? throw new FormulaProblem(__('Something is missing at the end.'));
        $this->pos++;

        switch ($token['type']) {
            case '+':
                return $this->factor();
            case '-':
                $value = $this->factor();

                return fn (): float => -self::number($value());
            case '(':
                $value = $this->comparison();
                $this->take([')']) ?? throw new FormulaProblem(__('A “)” is missing.'));

                return $value;
            case 'num':
                return fn (): float => (float) $token['value'];
            case 'text':
                return fn (): string => $token['value'];
            case 'ref':
                return fn (): float|bool|string|Carbon|null => ($this->lookUp)($token['value']);
            case 'name':
                return $this->functionCall($token['value']);
            default:
                throw new FormulaProblem(__('“:part” does not fit here.', ['part' => $token['value']]));
        }
    }

    /**
     * @return \Closure(): (float|bool|string|Carbon|null)
     */
    private function functionCall(string $name): \Closure
    {
        [$function, $fewest, $most] = self::FUNCTIONS[$name] ?? throw new FormulaProblem(__('“:part” is not known. Columns stand in braces, texts in quotation marks.', ['part' => $name]));
        $this->take(['(']) ?? throw new FormulaProblem(__('“(” is missing after :name.', ['name' => $name]));
        $values = [];

        if ($this->take([')']) === null) {
            do {
                $values[] = $this->comparison();
            } while ($this->take([';']) !== null);

            $this->take([')']) ?? throw new FormulaProblem(__('A “)” is missing.'));
        }

        if (count($values) < $fewest || count($values) > $most) {
            throw new FormulaProblem(__(':name needs a different number of values, separated by “;”.', ['name' => $name]));
        }

        return fn (): float|bool|string|Carbon|null => self::call($function, $values);
    }

    /**
     * Moves on when the next part is one of these.
     *
     * @phpstan-impure
     *
     * @param  list<string>  $types
     */
    private function take(array $types): ?string
    {
        $token = $this->peek();

        if ($token === null || ! in_array($token['type'], $types, true)) {
            return null;
        }

        $this->pos++;

        return $token['type'];
    }

    /**
     * @return array{type: string, value: string}|null
     */
    private function peek(): ?array
    {
        return $this->tokens[$this->pos] ?? null;
    }
}
