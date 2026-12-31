<?php

namespace Tests\Unit;

use App\Support\Kiosk\SpokenText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SpokenTextTest extends TestCase
{
    #[DataProvider('appointments')]
    public function test_a_spoken_appointment_becomes_readable(string $spoken, string $written): void
    {
        $this->assertSame($written, SpokenText::appointment($spoken));
    }

    /**
     * @return list<array{string, string}>
     */
    public static function appointments(): array
    {
        return [
            ['Zahnarzt am Donnerstag um halb neun', 'Zahnarzt am Donnerstag um 8:30 Uhr'],
            ['Termin Friseur am 5. Januar um 14 Uhr 30', 'Friseur am 5.1. um 14:30 Uhr'],
            ['Trage einen Termin Elternabend am 12. Februar 2027 um 19 Uhr ein', 'Elternabend am 12.2.2027 um 19 Uhr'],
            ['Müll rausbringen um 6 Uhr abends', 'Müll rausbringen um 18 Uhr'],
            ['Tierarzt in zwei Wochen um Viertel nach drei', 'Tierarzt in 2 Wochen um 3:15 Uhr'],
            ['Kindergeburtstag am 3. März', 'Kindergeburtstag am 3.3.'],
            ['Kino am Samstag um 20:15 Uhr', 'Kino am Samstag um 20:15 Uhr'],
        ];
    }

    /**
     * @param  list<string>  $items
     */
    #[DataProvider('shopping')]
    public function test_spoken_shopping_becomes_single_items(string $spoken, array $items): void
    {
        $isKnown = fn (string $word): bool => preg_match('/milch|brot|butter|cola|gurke|tomate|paprika|reis/iu', $word) === 1;

        $this->assertSame($items, array_map(fn (array $item): string => trim($item['quantity'].' '.$item['label']), SpokenText::items($spoken, $isKnown)));
    }

    /**
     * @return list<array{string, list<string>}>
     */
    public static function shopping(): array
    {
        return [
            ['zwei Liter Milch Brot rote Paprika', ['2 Liter Milch', 'Brot', 'Rote Paprika']],
            ['setze Milch und Butter auf die Einkaufsliste', ['Milch', 'Butter']],
            ['2 Gurken 3 Tomaten', ['2 Gurken', '3 Tomaten']],
            ['Coca Cola 2 Liter', ['2 Liter Coca Cola']],
            ['eine Packung Butter und eine Gurke', ['1 Packung Butter', 'Gurke']],
            // Nothing known in it, or belonging together: left as it was said.
            ['Nivea Soft', ['Nivea Soft']],
            ['Reis mit Gemüse', ['Reis mit Gemüse']],
        ];
    }
}
