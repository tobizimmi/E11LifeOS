<?php

namespace App\Support\Tax;

use App\Support\AiFeatures;
use App\Support\StructuredAi;

/**
 * Reads the yearly wage tax certificate (Lohnsteuerbescheinigung) from a photo or PDF: the numbers
 * the tax return needs, by the figures printed on the form. Nothing is saved here – the member
 * checks the values first.
 */
class WageCertificateAi extends StructuredAi
{
    protected const FEATURE = AiFeatures::RECEIPTS;

    public const MEDIA_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf'];

    /** Field of the tax return => number on the certificate. */
    public const NUMBERS = [
        'n.gross' => 3, 'n.wage_tax' => 4, 'n.soli' => 5, 'n.church' => 6,
        'vor.pension_employer' => 22, 'vor.pension_employee' => 23, 'vor.health' => 25, 'vor.care' => 26, 'vor.unemployment' => 27,
    ];

    /**
     * @return array{year: ?int, values: array<string, float>}
     */
    public function read(string $data, string $mediaType): array
    {
        $isPdf = $mediaType === 'application/pdf';
        $numbers = array_values(self::NUMBERS);

        $result = $this->ask([
            ['type' => $isPdf ? 'document' : 'image', 'source' => ['type' => 'base64', 'mediaType' => $mediaType, 'data' => base64_encode($data)]],
            ['type' => 'text', 'text' => 'Das ist ein Ausdruck der elektronischen Lohnsteuerbescheinigung. Lies das Kalenderjahr und die Beträge zu den gedruckten Nummern '
                .implode(', ', $numbers).'. Nummer 22 und 23 sind jeweils der Teil a) (gesetzliche Rentenversicherung). '
                .'Gib Beträge in Euro mit Cent an (die Cent stehen in einer eigenen Spalte). Ist ein Feld leer oder nicht sicher lesbar, lass die Nummer weg und rate nie. '
                .'Ist es keine Lohnsteuerbescheinigung, gib year 0 und eine leere Liste zurück.'],
        ], [
            'type' => 'object',
            'properties' => [
                'year' => ['type' => 'integer'],
                'values' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => ['number' => ['type' => 'integer', 'enum' => $numbers], 'amount' => ['type' => 'number']],
                    'required' => ['number', 'amount'],
                ]],
            ],
            'required' => ['year', 'values'],
        ], 1500);

        $fields = array_flip(self::NUMBERS);
        $values = [];

        foreach (is_array($result['values'] ?? null) ? $result['values'] : [] as $row) {
            $amount = is_numeric($row['amount'] ?? null) ? (float) $row['amount'] : 0.0;

            if (isset($fields[$row['number'] ?? 0]) && $amount > 0 && $amount < 10000000) {
                $values[$fields[$row['number']]] = round($amount, 2);
            }
        }

        $year = (int) ($result['year'] ?? 0);

        return ['year' => $year >= 2000 && $year <= (int) now()->year ? $year : null, 'values' => $values];
    }
}
