<?php

namespace App\Support\Drives;

use Illuminate\Support\Facades\Process;
use Throwable;
use ZipArchive;

/**
 * Reads the text of a document for the search: PDF (with pdftotext from poppler-utils, if the
 * server has it), Word, Excel, PowerPoint, OpenDocument and plain text files. Scanned PDFs without
 * a text layer have no text – paperless does the OCR for those.
 */
class DriveFileText
{
    public const MAX_BYTES = 20 * 1024 * 1024;

    private const MAX_CHARS = 400000;

    private const PLAIN = ['txt', 'md', 'csv', 'html', 'htm'];

    /** Which parts of the archive hold the text. */
    private const ARCHIVES = [
        'docx' => '#^word/(document|header\d*|footer\d*|footnotes)\.xml$#',
        'xlsx' => '#^xl/(sharedStrings|worksheets/sheet\d+)\.xml$#',
        'pptx' => '#^ppt/slides/slide\d+\.xml$#',
        'odt' => '#^content\.xml$#',
        'ods' => '#^content\.xml$#',
        'odp' => '#^content\.xml$#',
    ];

    private static ?bool $pdf = null;

    public static function supports(string $name): bool
    {
        $extension = self::extension($name);

        return in_array($extension, self::PLAIN, true) || isset(self::ARCHIVES[$extension]) || ($extension === 'pdf' && self::readsPdf());
    }

    public static function readsPdf(): bool
    {
        return self::$pdf ??= (bool) rescue(fn () => Process::timeout(5)->run([self::pdfBinary(), '-v'])->successful(), false, false);
    }

    /**
     * The text of the local file, or null if there is none.
     */
    public static function extract(string $localPath, string $name): ?string
    {
        $extension = self::extension($name);

        $text = match (true) {
            $extension === 'pdf' => self::pdf($localPath),
            isset(self::ARCHIVES[$extension]) => self::archive($localPath, $extension),
            default => self::plain($localPath, $extension),
        };

        $text = trim((string) preg_replace('/[\s\x00-\x1F\x7F]+/u', ' ', mb_scrub((string) $text, 'UTF-8')));

        return $text === '' ? null : mb_substr($text, 0, self::MAX_CHARS);
    }

    private static function pdf(string $path): string
    {
        $result = Process::timeout(60)->run([self::pdfBinary(), '-q', '-enc', 'UTF-8', '-l', '300', $path, '-']);

        return $result->successful() ? $result->output() : '';
    }

    private static function archive(string $path, string $extension): string
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return '';
        }

        $text = '';

        try {
            for ($index = 0; $index < $zip->numFiles && strlen($text) < self::MAX_CHARS * 2; $index++) {
                $part = $zip->statIndex($index);

                // The unpacked size is checked too, so a small archive cannot fill the memory.
                if ($part === false || ! preg_match(self::ARCHIVES[$extension], $part['name']) || $part['size'] > self::MAX_BYTES) {
                    continue;
                }

                $text .= ' '.self::xmlText((string) $zip->getFromIndex($index), str_contains($part['name'], 'worksheets/'));
            }
        } catch (Throwable) {
            return $text;
        } finally {
            $zip->close();
        }

        return $text;
    }

    /**
     * Words may be split over several runs, so only the ends of paragraphs and cells become spaces.
     * Sheets only contribute text written directly into cells; the numbers there are positions in
     * the shared texts.
     */
    private static function xmlText(string $xml, bool $sheet): string
    {
        if ($sheet) {
            preg_match_all('#<is>(.*?)</is>#s', $xml, $matches);
            $xml = implode('</si>', $matches[1]);
        }

        $xml = (string) preg_replace('#</(w:p|w:tc|si|a:p|text:p|text:h)>|<(w:tab|w:br|text:s|text:tab|text:line-break)\b[^>]*/>#', ' ', $xml);

        return html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private static function plain(string $path, string $extension): string
    {
        $text = (string) file_get_contents($path, length: 3 * 1024 * 1024);

        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }

        return match ($extension) {
            'html', 'htm' => html_entity_decode(strip_tags((string) preg_replace('#<(script|style)\b.*?</\1>|(?=<)#si', ' ', $text)), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            default => $text,
        };
    }

    private static function extension(string $name): string
    {
        return mb_strtolower(pathinfo($name, PATHINFO_EXTENSION));
    }

    private static function pdfBinary(): string
    {
        return (string) (config('services.pdftotext.binary') ?: 'pdftotext');
    }
}
