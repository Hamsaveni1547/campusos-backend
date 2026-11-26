<?php

namespace App\Modules\Academics\Support;

use Smalot\PdfParser\Parser;

/**
 * Text of a typed PDF, page by page, with each piece of text and its position (for tables).
 */
final class PdfText
{
    /**
     * @return list<array{text: string, items: list<array{0: float, 1: float, 2: string}>}>
     */
    public static function pages(string $contents): array
    {
        $document = (new Parser)->parseContent($contents);

        return array_map(fn ($page) => [
            'text' => (string) $page->getText(),
            'items' => array_values(array_filter(array_map(
                fn (array $d) => [(float) ($d[0][4] ?? 0), (float) ($d[0][5] ?? 0), trim((string) ($d[1] ?? ''))],
                $page->getDataTm()
            ), fn (array $i) => $i[2] !== '')),
        ], $document->getPages());
    }
}
