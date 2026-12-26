<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ResponseCompressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_page_is_compressed_when_the_browser_can_read_it(): void
    {
        $packed = $this->get(route('login'), ['Accept-Encoding' => 'gzip, br'])->assertOk()->assertHeader('Content-Encoding', 'gzip');

        $page = (string) gzdecode($packed->getContent());
        $this->assertStringContainsString('</html>', $page);
        // Livewire adds its script at the very end; without it nobody could sign in.
        $this->assertMatchesRegularExpression('#<script[^>]+livewire[^>]*\.js#', $page);
        $this->assertLessThan(strlen($page) / 2, strlen($packed->getContent()));
        $this->assertSame((string) strlen($packed->getContent()), $packed->headers->get('Content-Length'));
        $this->assertStringContainsString('Accept-Encoding', implode(',', $packed->headers->all('vary')));
    }

    public function test_a_browser_that_cannot_read_it_gets_the_plain_page(): void
    {
        $this->assertStringContainsString('</html>', $this->get(route('login'))->assertOk()->assertHeaderMissing('Content-Encoding')->getContent());
    }

    public function test_data_is_compressed_but_short_answers_and_files_are_not(): void
    {
        Route::get('test-json', fn () => response()->json(array_fill(0, 500, 'Wert')));
        Route::get('test-short', fn () => 'kurz');
        Route::get('test-file', fn () => response(str_repeat('x', 5000), 200, ['Content-Type' => 'application/pdf']));
        $headers = ['Accept-Encoding' => 'gzip'];

        $this->assertCount(500, json_decode((string) gzdecode($this->get('test-json', $headers)->assertHeader('Content-Encoding', 'gzip')->getContent())));
        $this->get('test-short', $headers)->assertHeaderMissing('Content-Encoding')->assertContent('kurz');
        $this->get('test-file', $headers)->assertHeaderMissing('Content-Encoding');
    }
}
