<?php

declare(strict_types=1);

namespace App\Services;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use ZipArchive;

/**
 * Read-only previews of Word and Excel files, which browsers cannot display themselves.
 *
 * Extracts text and tables only (no pictures, signatures or exact layout) and returns plain
 * data; the view escapes it. Files are untrusted: part sizes, rows and cells are capped and
 * XML with a DOCTYPE is refused.
 */
final class OfficePreviewService
{
    private const MAX_PART_BYTES = 20 * 1024 * 1024;
    private const MAX_BLOCKS = 2000;
    private const MAX_WORD_CELLS = 10000;
    private const MAX_SHEETS = 10;
    private const MAX_ROWS = 300;
    private const MAX_COLUMNS = 40;

    private const REL_NS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /** Built-in Excel number formats that are dates or times. */
    private const DATE_FORMATS = [14, 15, 16, 17, 18, 19, 20, 21, 22, 45, 46, 47];

    /**
     * Paragraphs, headings, list items and tables of a DOCX, or null if it cannot be read.
     *
     * @return array{blocks: list<array{type: string, text?: string, rows?: list<list<string>>}>, truncated: bool}|null
     */
    public function word(string $path): ?array
    {
        return $this->withZip($path, function (ZipArchive $zip): ?array {
            $xpath = $this->part($zip, 'word/document.xml');
            if ($xpath === null) {
                return null;
            }

            $nodes = $xpath->query(
                '//*[local-name()="body"]//*[(local-name()="p" or local-name()="tbl")'
                . ' and not(ancestor::*[local-name()="p" or local-name()="tbl"])]'
            );
            $blocks = [];
            $cells = 0;
            foreach ($nodes ?: [] as $node) {
                if (count($blocks) >= self::MAX_BLOCKS || $cells >= self::MAX_WORD_CELLS) {
                    return ['blocks' => $blocks, 'truncated' => true];
                }
                if ($node->localName === 'tbl') {
                    $rows = $this->tableRows($xpath, $node);
                    $cells += array_sum(array_map('count', $rows));
                    $blocks[] = ['type' => 'table', 'rows' => $rows];
                    continue;
                }

                $text = $this->wordText($xpath, $node);
                if (trim($text) === '') {
                    continue;
                }
                $style = (string) $xpath->evaluate('string(./*[local-name()="pPr"]/*[local-name()="pStyle"]/@*[local-name()="val"])', $node);
                $isList = (bool) $xpath->evaluate('boolean(./*[local-name()="pPr"]/*[local-name()="numPr"])', $node);
                $blocks[] = [
                    'type' => preg_match('/^(heading|title)/i', $style) === 1 ? 'heading' : ($isList ? 'item' : 'text'),
                    'text' => $text,
                ];
            }

            return ['blocks' => $blocks, 'truncated' => false];
        });
    }

    /**
     * Visible sheets of an XLSX as rows of displayed values, or null if it cannot be read.
     *
     * @return array{sheets: list<array{name: string, rows: list<list<string>>}>, truncated: bool}|null
     */
    public function excel(string $path): ?array
    {
        return $this->withZip($path, function (ZipArchive $zip): ?array {
            $workbook = $this->part($zip, 'xl/workbook.xml');
            $rels = $this->part($zip, 'xl/_rels/workbook.xml.rels');
            if ($workbook === null || $rels === null) {
                return null;
            }

            $targets = [];
            foreach ($rels->query('//*[local-name()="Relationship"]') ?: [] as $rel) {
                $target = $rel->getAttribute('Target');
                $targets[$rel->getAttribute('Id')] = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/' . $target;
            }
            $shared = [];
            $strings = $this->part($zip, 'xl/sharedStrings.xml');
            if ($strings !== null) {
                foreach ($strings->query('//*[local-name()="si"]') ?: [] as $item) {
                    $shared[] = $this->richText($strings, $item);
                }
            }
            $dateStyles = $this->dateStyles($zip);
            $date1904 = in_array($workbook->evaluate('string(//*[local-name()="workbookPr"]/@date1904)'), ['1', 'true'], true);

            $sheets = [];
            $truncated = false;
            foreach ($workbook->query('//*[local-name()="sheet"][not(@state) or @state="visible"]') ?: [] as $sheet) {
                if (count($sheets) >= self::MAX_SHEETS) {
                    $truncated = true;
                    break;
                }
                $xpath = $this->part($zip, $targets[$sheet->getAttributeNS(self::REL_NS, 'id')] ?? '');
                if ($xpath === null) {
                    $truncated = true;
                    continue;
                }
                [$rows, $cut] = $this->sheetRows($xpath, $shared, $dateStyles, $date1904);
                $truncated = $truncated || $cut;
                $sheets[] = ['name' => $sheet->getAttribute('name'), 'rows' => $rows];
            }

            return ['sheets' => $sheets, 'truncated' => $truncated];
        });
    }

    /**
     * @param list<string> $shared
     * @param array<int, bool> $dateStyles
     * @return array{0: list<list<string>>, 1: bool} [rows, truncated]
     */
    private function sheetRows(DOMXPath $xpath, array $shared, array $dateStyles, bool $date1904): array
    {
        $rows = [];
        $truncated = false;
        $width = 0;
        foreach ($xpath->query('//*[local-name()="sheetData"]/*[local-name()="row"]') ?: [] as $row) {
            if (count($rows) >= self::MAX_ROWS) {
                $truncated = true;
                break;
            }
            $cells = [];
            $next = 0;
            foreach ($xpath->query('./*[local-name()="c"]', $row) ?: [] as $cell) {
                $column = $this->columnIndex($cell->getAttribute('r')) ?? $next;
                $next = $column + 1;
                $value = $this->cellValue($xpath, $cell, $shared, $dateStyles, $date1904);
                if ($value === '') {
                    continue;
                }
                if ($column >= self::MAX_COLUMNS) {
                    $truncated = true;
                    continue;
                }
                $cells[$column] = $value;
            }
            if ($cells !== []) {
                $width = max($width, max(array_keys($cells)) + 1);
                $rows[] = $cells;
            }
        }

        // Fill the gaps so every row has the same number of columns.
        $filled = array_map(
            static fn (array $cells): array => array_values(array_replace(array_fill(0, $width, ''), $cells)),
            $rows
        );

        return [$filled, $truncated];
    }

    /**
     * @param list<string> $shared
     * @param array<int, bool> $dateStyles
     */
    private function cellValue(DOMXPath $xpath, DOMElement $cell, array $shared, array $dateStyles, bool $date1904): string
    {
        $type = $cell->getAttribute('t');
        if ($type === 'inlineStr') {
            return $this->richText($xpath, $cell);
        }
        $raw = (string) $xpath->evaluate('string(./*[local-name()="v"])', $cell);
        if ($raw === '') {
            return '';
        }
        if ($type === 's') {
            return $shared[(int) $raw] ?? '';
        }
        if ($type === 'b') {
            return $raw === '1' ? 'TRUE' : 'FALSE';
        }
        if (($type === '' || $type === 'n') && is_numeric($raw)) {
            return isset($dateStyles[(int) $cell->getAttribute('s')])
                ? $this->excelDate((float) $raw, $date1904)
                : (string) round((float) $raw, 10);
        }

        return $raw;
    }

    /**
     * Excel stores dates as a number of days; the fraction is the time of day.
     */
    private function excelDate(float $serial, bool $date1904): string
    {
        if ($serial < 0 || $serial > 2958466) {
            return (string) $serial;
        }
        $seconds = (int) round(($serial - ($date1904 ? 24107 : 25569)) * 86400);
        if ($serial < 1) {
            return gmdate('H:i', $seconds);
        }

        return gmdate($seconds % 86400 === 0 ? 'j M Y' : 'j M Y H:i', $seconds);
    }

    /**
     * Cell style indexes that format a number as a date or time.
     *
     * @return array<int, bool>
     */
    private function dateStyles(ZipArchive $zip): array
    {
        $xpath = $this->part($zip, 'xl/styles.xml');
        if ($xpath === null) {
            return [];
        }

        $dateFormats = array_fill_keys(self::DATE_FORMATS, true);
        foreach ($xpath->query('//*[local-name()="numFmts"]/*[local-name()="numFmt"]') ?: [] as $format) {
            // Ignore quoted text, escaped characters and [colour]/[locale] parts.
            $code = preg_replace('/"[^"]*"|\\\\.|\[[^\]]*\]/', '', $format->getAttribute('formatCode')) ?? '';
            if (preg_match('/[ymdhs]/i', $code) === 1) {
                $dateFormats[(int) $format->getAttribute('numFmtId')] = true;
            }
        }

        $styles = [];
        foreach ($xpath->query('//*[local-name()="cellXfs"]/*[local-name()="xf"]') ?: [] as $i => $xf) {
            if (isset($dateFormats[(int) $xf->getAttribute('numFmtId')])) {
                $styles[(int) $i] = true;
            }
        }

        return $styles;
    }

    /**
     * "C7" → 2; null when the reference is missing.
     */
    private function columnIndex(string $reference): ?int
    {
        if (preg_match('/^([A-Z]{1,3})\d+$/', $reference, $m) !== 1) {
            return null;
        }
        $index = 0;
        foreach (str_split($m[1]) as $letter) {
            $index = $index * 26 + ord($letter) - 64;
        }

        return $index - 1;
    }

    /**
     * Text of a shared or inline string, without phonetic hints.
     */
    private function richText(DOMXPath $xpath, DOMNode $node): string
    {
        $text = '';
        foreach ($xpath->query('.//*[local-name()="t"][not(ancestor::*[local-name()="rPh"])]', $node) ?: [] as $t) {
            $text .= $t->textContent;
        }

        return $text;
    }

    /**
     * @return list<list<string>>
     */
    private function tableRows(DOMXPath $xpath, DOMNode $table): array
    {
        $rows = [];
        foreach ($xpath->query('./*[local-name()="tr"]', $table) ?: [] as $tr) {
            $row = [];
            foreach ($xpath->query('./*[local-name()="tc"]', $tr) ?: [] as $tc) {
                $lines = [];
                foreach ($xpath->query('.//*[local-name()="p"][not(ancestor::*[local-name()="txbxContent"])]', $tc) ?: [] as $p) {
                    $lines[] = $this->wordText($xpath, $p);
                }
                $row[] = trim(implode("\n", $lines));
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Text of a Word paragraph, with tabs and line breaks. Deleted tracked changes are left out.
     */
    private function wordText(DOMXPath $xpath, DOMNode $paragraph): string
    {
        $runs = $xpath->query(
            './/*[local-name()="t" or local-name()="br" or (local-name()="tab" and parent::*[local-name()="r"])]'
            . '[not(ancestor::*[local-name()="Fallback"])]',
            $paragraph
        );
        $text = '';
        foreach ($runs ?: [] as $run) {
            $text .= match ($run->localName) {
                'br' => "\n",
                'tab' => "\t",
                default => $run->textContent,
            };
        }

        return $text;
    }

    /**
     * @param callable(ZipArchive): ?array<string, mixed> $read
     * @return array<string, mixed>|null
     */
    private function withZip(string $path, callable $read): ?array
    {
        if (!class_exists(ZipArchive::class) || !class_exists(DOMDocument::class)) {
            return null;
        }
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return null;
        }
        try {
            return $read($zip);
        } finally {
            $zip->close();
        }
    }

    /**
     * An XML file inside the package, or null when missing, too large or malformed.
     */
    private function part(ZipArchive $zip, string $name): ?DOMXPath
    {
        $stat = $name === '' ? false : $zip->statName($name);
        if ($stat === false || $stat['size'] > self::MAX_PART_BYTES) {
            return null;
        }
        $xml = $zip->getFromName($name, self::MAX_PART_BYTES);
        if (!is_string($xml) || $xml === '' || stripos($xml, '<!DOCTYPE') !== false) {
            return null;
        }
        $dom = new DOMDocument();
        if (!$dom->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return null;
        }

        return new DOMXPath($dom);
    }
}
