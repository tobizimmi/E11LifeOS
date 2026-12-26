<?php

namespace App\Support\Tax;

/**
 * All filled figures by annex in the order of the form, to type into WISO, ELSTER or another program.
 */
class TaxFillIn
{
    /**
     * @param  array<string, array<string, mixed>>  $fields  {@see TaxReturnData::fields()}
     * @return list<array{form: string, group: string, rows: list<array{key: string, label: string, line: string, code: string, text: string}>}>
     */
    public static function forms(array $fields): array
    {
        $forms = [];

        foreach (TaxReturnFields::sections() as $section => $meta) {
            foreach (collect($fields)->filter(fn (array $field): bool => $field['section'] === $section && $field['line'] !== '' && abs($field['value']) >= 0.005)->groupBy('group', true) as $group => $rows) {
                $forms[] = [
                    'form' => $meta['form'], 'group' => (string) $group,
                    'rows' => $rows->map(fn (array $field, string $key): array => ['key' => $key, 'label' => $field['label'], 'line' => $field['line'], 'code' => $field['code'], 'text' => self::text((float) $field['value'], $field['type'])])
                        ->sortBy(fn (array $row): int => (int) $row['line'])->values()->all(),
                ];
            }
        }

        return $forms;
    }

    /**
     * As the programs take it: whole euros, cents only where the form has them.
     */
    public static function text(float $value, string $type): string
    {
        return $type === 'cents' ? number_format($value, 2, ',', '') : number_format($type === 'days' || $type === 'km' ? floor($value) : round($value), 0, ',', '');
    }
}
