<?php

namespace Tests\Unit;

use App\Support\RecipeNutrition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RecipeNutritionTest extends TestCase
{
    /**
     * @return array<string, array{0: mixed, 1: array<string, float|int>}>
     */
    public static function schemas(): array
    {
        return [
            'units and commas' => [['calories' => '450 kcal', 'proteinContent' => '20,5 g'], ['calories' => 450, 'protein' => 20.5]],
            'thousands separator' => [['calories' => '1.234 kcal'], ['calories' => 1234]],
            'kilojoules with calories' => [['calories' => '1884 kJ (450 kcal)'], ['calories' => 450]],
            'only kilojoules' => [['calories' => '1884 kJ'], ['calories' => 450]],
            'plain numbers' => [['calories' => 300, 'fatContent' => 12], ['calories' => 300, 'fat' => 12]],
            'per 100 g is not a serving' => [['calories' => '120 kcal', 'servingSize' => '100 g'], []],
            'placeholders' => [['calories' => '0', 'fatContent' => '0 g'], []],
            'nothing' => ['Nährwerte', []],
        ];
    }

    /**
     * @param  array<string, float|int>  $expected
     */
    #[DataProvider('schemas')]
    public function test_structured_data_is_read(mixed $schema, array $expected): void
    {
        $this->assertEquals($expected, RecipeNutrition::fromSchema($schema));
    }

    /**
     * @return array<string, array{0: string, 1: array<string, float|int>}>
     */
    public static function texts(): array
    {
        return [
            'label first' => ['Zutaten 200 g Mehl … Nährwerte pro Portion kcal 450 Eiweiß 20,5 g Fett 12 g Kohlenhydrate 60 g', ['calories' => 450, 'protein' => 20.5, 'carbs' => 60, 'fat' => 12]],
            'amount first' => ['Pro Portion: 450 kcal, 20 g Eiweiß, 12 g Fett, 60 g Kohlenhydrate, 7 g Ballaststoffe', ['calories' => 450, 'protein' => 20, 'carbs' => 60, 'fat' => 12, 'fiber' => 7]],
            'per 100 g only' => ['Nährwerte pro 100 g: 120 kcal, 5 g Eiweiß', []],
            'per 100 g with energy in kJ' => ['Nährwerte je 100 Gramm Brennwert 500 kJ / 120 kcal Fett 5 g Eiweiß 3 g', []],
            'heading and umlauts before' => ['Öl, Äpfel, Nüsse, Müsli Nährwertangaben je Portion Kalorien: 380 Kohlenhydrate: 45 g Eiweiß: 9 g', ['calories' => 380, 'protein' => 9, 'carbs' => 45]],
            'an advert' => ['Nur 200 kcal am Tag? Unser Tipp', []],
            'no values' => ['200 g Mehl und 3 Eier verrühren.', []],
        ];
    }

    /**
     * @param  array<string, float|int>  $expected
     */
    #[DataProvider('texts')]
    public function test_values_in_text_are_read_only_when_they_are_a_nutrition_table(string $text, array $expected): void
    {
        $this->assertEquals($expected, RecipeNutrition::fromText($text));
    }
}
