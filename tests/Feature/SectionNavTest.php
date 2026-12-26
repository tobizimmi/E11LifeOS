<?php

namespace Tests\Feature;

use Tests\TestCase;

class SectionNavTest extends TestCase
{
    private const GROUPS = ['Kauf' => ['a' => ['🏠', 'Daten'], 'b' => ['💳', 'Kredit']], 'Miete' => ['c' => ['🔑', 'Mieter'], 'd' => ['💶', 'Kosten']], 'Ablage' => ['e' => ['🗂', 'Belege']]];

    public function test_a_large_area_shows_its_groups_and_only_the_sections_of_the_open_one(): void
    {
        $nav = $this->blade('<x-section-nav two-level label="Bereiche" active="d" :groups="$groups" />', ['groups' => self::GROUPS]);

        $nav->assertSeeInOrder(['Kauf', 'Miete', 'Ablage', 'Mieter', 'Kosten'])->assertDontSee('Kredit')->assertDontSee('Belege');
        // A main tab opens the first section of its group.
        $nav->assertSee("\$set('tab', 'a')", false)->assertSee("\$set('tab', 'e')", false);
    }

    public function test_a_group_with_one_section_has_no_second_row(): void
    {
        $this->blade('<x-section-nav two-level label="Bereiche" active="e" :groups="$groups" />', ['groups' => self::GROUPS])->assertSee('Ablage')->assertDontSee('Belege');
    }
}
