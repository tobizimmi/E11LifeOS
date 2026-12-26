<?php

namespace Tests\Unit;

use App\Support\Unit;
use Tests\TestCase;

class UnitTest extends TestCase
{
    public function test_the_unit_of_a_label_moves_into_the_field_and_stays_for_screen_readers(): void
    {
        $this->assertSame('Kaufpreis<span class="sr-only"> (€)</span>', Unit::label('Kaufpreis (€)'));
        $this->assertSame('Rendite<span class="sr-only"> (% p. a.)</span>', Unit::label('Rendite (% p. a.)'));
        $this->assertSame('€', Unit::of('Kaufpreis (€)'));
        $this->assertSame('m²', Unit::of('Wohnfläche (m²)'));
    }

    public function test_other_brackets_stay_visible_and_the_label_is_escaped(): void
    {
        $this->assertSame('Einzug (optional)', Unit::label('Einzug (optional)'));
        $this->assertSame('&lt;b&gt;', Unit::label('<b>'));
        $this->assertNull(Unit::of('Einzug (optional)'));
    }

    public function test_a_field_with_a_unit_shows_it_once(): void
    {
        $html = $this->blade('<x-input-label unit value="Preis (€)" /><x-text-input unit="€" name="price" />');

        $html->assertSee('<span class="e11-unit" data-unit="€"><input', false)->assertDontSee('unit="1"', false);
        $this->blade('<x-text-input name="price" />')->assertDontSee('e11-unit');
    }
}
