<?php

namespace App\Services\Cv;

use Smalot\PdfParser\Parser;
use ZipArchive;

/** Pulls readable text out of an uploaded CV, keeping its line breaks. */
class CvTextExtractor
{
    public function extract(string $path, string $extension): string
    {
        $text = match (strtolower($extension)) {
            'txt' => (string) file_get_contents($path),
            'pdf' => (new Parser)->parseFile($path)->getText(),
            'docx' => $this->docx($path),
            default => '',
        };

        return $this->clean($text);
    }

    private function docx(string $path): string
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            return '';
        }
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();

        // Word splits one word across several runs, so nothing may be added between runs.
        $xml = preg_replace(['/<w:tab\b[^>]*\/>/', '/<w:br\b[^>]*\/>/', '/<\/w:p>/'], ["\t", "\n", "\n"], $xml);

        return html_entity_decode(strip_tags((string) $xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /** Tidy spaces but keep lines: the line breaks are what separate one bullet from the next. */
    private function clean(string $text): string
    {
        $text = mb_convert_encoding($text, 'UTF-8', mb_detect_encoding($text, ['UTF-8', 'Windows-1252', 'ISO-8859-1'], true) ?: 'UTF-8');
        $text = str_replace(["\r\n", "\r", "\u{00A0}", "\u{200B}", "\0"], ["\n", "\n", ' ', '', ''], $text);
        $text = (string) preg_replace('/[ \t]+/u', ' ', $text);
        $text = (string) preg_replace('/ *\n */u', "\n", $text);

        return trim((string) preg_replace('/\n{3,}/', "\n\n", $text));
    }
}
