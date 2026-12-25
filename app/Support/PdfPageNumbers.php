<?php

namespace App\Support;

use Dompdf\Dompdf;
use Dompdf\Frame;

/**
 * Page numbers in a table of contents: dompdf cannot look ahead, so the places marked with
 * data-page-of="id" are remembered while the pages are drawn and filled in at the end, with the page
 * the element with that id is on.
 */
class PdfPageNumbers
{
    /** @var array<string, int> */
    private array $pages = [];

    /** @var list<array{of: string, page: int, right: float, top: float, size: float}> */
    private array $places = [];

    private function __construct(private readonly Dompdf $dompdf) {}

    /**
     * Before render().
     */
    public static function watch(Dompdf $dompdf): self
    {
        $numbers = new self($dompdf);

        $dompdf->setCallbacks([['event' => 'begin_frame', 'f' => function (Frame $frame) use ($numbers): void {
            $node = $frame->get_node();

            if (! $node instanceof \DOMElement) {
                return;
            }

            $page = (int) $numbers->dompdf->getCanvas()->get_page_number();

            if (($id = $node->getAttribute('id')) !== '') {
                $numbers->pages[$id] ??= $page;
            }

            if (($of = $node->getAttribute('data-page-of')) !== '') {
                $box = $frame->get_content_box();
                $numbers->places[] = ['of' => $of, 'page' => $page, 'right' => (float) $box['x'] + (float) $box['w'], 'top' => (float) $box['y'], 'size' => (float) $frame->get_style()->font_size];
            }
        }]]);

        return $numbers;
    }

    /**
     * After render(): the numbers, right-aligned, and the running number at the foot of every page but
     * the first.
     */
    public function write(): void
    {
        $canvas = $this->dompdf->getCanvas();
        $metrics = $this->dompdf->getFontMetrics();
        $font = $metrics->getFont('Helvetica');

        $canvas->page_script(function (int $pageNumber) use ($canvas, $metrics, $font): void {
            foreach ($this->places as $place) {
                if ($place['page'] === $pageNumber && isset($this->pages[$place['of']])) {
                    $text = (string) $this->pages[$place['of']];
                    $canvas->text($place['right'] - $metrics->getTextWidth($text, $font, $place['size']), $place['top'] + $place['size'] * 0.3, $text, $font, $place['size'], [0.11, 0.11, 0.12]);
                }
            }

            if ($pageNumber > 1) {
                $text = (string) $pageNumber;
                $canvas->text($canvas->get_width() - 45 - $metrics->getTextWidth($text, $font, 8), $canvas->get_height() - 41, $text, $font, 8, [0.55, 0.55, 0.57]);
            }
        });
    }
}
