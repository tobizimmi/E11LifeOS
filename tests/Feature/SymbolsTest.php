<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\User;
use App\Support\AppVersion;
use App\Support\Symbols;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\HtmlString;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SymbolsTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_emoji_points_to_an_existing_icon(): void
    {
        $symbols = require resource_path('icons/symbols.php');

        $this->assertSame([], array_diff($symbols['emojis'], array_keys($symbols['icons'])));
    }

    #[DataProvider('exchanged')]
    public function test_emojis_of_the_template_and_of_catalogues_become_icons(string $template): void
    {
        $html = Blade::render($template, ['row' => ['icon' => '🏠'], 'open' => false]);

        $this->assertStringContainsString('<svg class="e11-symbol"', $html);
        $this->assertStringContainsString('House', $html);
        $this->assertDoesNotMatchRegularExpression('/[\x{1F000}-\x{1FAFF}\x{E000}\x{E001}]/u', $html);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function exchanged(): array
    {
        return [
            'text' => ['<p>🏠 House</p>'],
            'tag with conditions' => ['<p @class(["a" => 2 > 1]) x-on:click="a > 1">🏠 House</p>'],
            'echo' => ['{{ $open ? "🔓" : "🔒" }} House'],
            'catalogue' => ['{{ $row["icon"] ?? "" }}{{ $row[\'icon\'] }} House'],
            'list in the template' => ['@foreach ([\'a\' => \'🏠 \'.__(\'House\')] as $key => $label)<b>{{ $label }}</b>@endforeach'],
        ];
    }

    public function test_chosen_emojis_attributes_and_lists_of_a_select_get_no_icon(): void
    {
        $own = '<b>Lists: 🏠</b>';
        $html = Blade::render('<p title="🏠">{{ $own }}</p>{{ $list->icon }}<select><option>🏠 House</option></select>{{ "✅ ".$own }}', ['own' => $own, 'list' => (object) ['icon' => '🛒']]);

        $this->assertStringContainsString('<p title="🏠">&lt;b&gt;Lists: 🏠&lt;/b&gt;</p>🛒', $html);
        $this->assertStringContainsString('<option>House</option>', $html);
        $this->assertSame(1, substr_count($html, '<svg'));
        $this->assertStringEndsWith('&lt;b&gt;Lists: 🏠&lt;/b&gt;', $html);
    }

    public function test_the_default_icon_of_a_page_is_a_line_icon_but_a_chosen_one_stays(): void
    {
        $this->assertStringContainsString('<svg', Symbols::chosen(Item::DEFAULT_PAGE_ICON));
        $this->assertSame('🏖️', Symbols::chosen('🏖️'));
        $this->assertSame('🛋️', Symbols::html(new HtmlString('🛋️')));
    }

    public function test_pdfs_keep_their_emojis(): void
    {
        Blade::setPath(resource_path('views/recipes/pdf.blade.php'));
        $this->assertSame('<p>🏠</p>', Symbols::compile('<p>🏠</p>'));

        Blade::setPath(resource_path('views/livewire/pdf/editor.blade.php'));
        $this->assertStringContainsString('<svg', Symbols::compile('<p>🏠</p>'));
    }

    public function test_every_template_can_be_exchanged(): void
    {
        foreach (File::allFiles(resource_path('views')) as $file) {
            Blade::setPath($file->getPathname());
            Symbols::compile($file->getContents());

            $this->assertSame(PREG_NO_ERROR, preg_last_error(), $file->getRelativePathname());
        }
    }

    public function test_an_open_app_can_ask_for_the_current_version(): void
    {
        $this->getJson(route('app-version'))->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson(route('app-version'))->assertOk()->assertExactJson(['version' => AppVersion::label()]);
    }
}
