<?php
/**
 * Service: SpreadsheetWriter
 * Status: Active - Phase 13 (Data Analysis Portal — Excel export)
 *
 * Writes a genuine, Excel-openable .xlsx file (Office Open XML) using only
 * PHP's built-in `ZipArchive` extension (bundled with XAMPP/PHP by default)
 * — no Composer/PhpSpreadsheet dependency needed. Produces a single-sheet
 * workbook: header row + data rows, numeric values stored as real numbers,
 * everything else as inline strings so no shared-strings table is required.
 * @package UIP
 */

namespace App\Services\Export;

class SpreadsheetWriter
{
    /**
     * @param string $path absolute path to write the .xlsx file to
     * @param string[] $header
     * @param array<int,array<int,mixed>> $rows
     */
    public static function write(string $path, array $header, array $rows, bool $rtl = false): void
    {
        self::writeSheets($path, [['name' => 'Export', 'header' => $header, 'rows' => $rows]], $rtl);
    }

    /**
     * ملف Excel واحد بعدة شيتات (تصدير مجمّع): كل شيت = جدول (اسم + header + rows).
     * أسماء الشيتات بتتنضف (حد 31 حرف، من غير \ / ? * [ ] :) وبتتفرّد لو اتكررت.
     *
     * @param string $path absolute path to write the .xlsx file to
     * @param array<int,array{name:string,header:string[],rows:array<int,array<int,mixed>>}> $sheets
     */
    public static function writeSheets(string $path, array $sheets, bool $rtl = false): void
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('The PHP zip extension is required for Excel exports.');
        }
        if (!$sheets) {
            $sheets = [['name' => 'Export', 'header' => [], 'rows' => []]];
        }

        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Could not create the Excel file.');
        }

        $names = self::uniqueSheetNames(array_map(fn ($sh) => (string) ($sh['name'] ?? ''), $sheets));
        $count = count($sheets);

        $zip->addFromString('[Content_Types].xml', self::contentTypes($count));
        $zip->addFromString('_rels/.rels', self::rootRels());
        $zip->addFromString('xl/workbook.xml', self::workbook($names));
        $zip->addFromString('xl/_rels/workbook.xml.rels', self::workbookRels($count));
        foreach (array_values($sheets) as $i => $sh) {
            $zip->addFromString('xl/worksheets/sheet' . ($i + 1) . '.xml', self::sheet(array_values($sh['header'] ?? []), $sh['rows'] ?? [], $rtl));
        }
        $zip->close();
    }

    /** @param string[] $names @return string[] */
    private static function uniqueSheetNames(array $names): array
    {
        $out = [];
        $used = [];
        foreach ($names as $i => $name) {
            $clean = trim((string) preg_replace('~[\\\\/?*\[\]:]~u', ' ', $name));
            $clean = trim(mb_substr($clean, 0, 31));
            if ($clean === '') {
                $clean = 'Sheet' . ($i + 1);
            }
            $candidate = $clean;
            $n = 2;
            while (isset($used[mb_strtolower($candidate)])) {
                $suffix = ' (' . $n++ . ')';
                $candidate = mb_substr($clean, 0, 31 - mb_strlen($suffix)) . $suffix;
            }
            $used[mb_strtolower($candidate)] = true;
            $out[] = $candidate;
        }
        return $out;
    }

    private static function contentTypes(int $sheets = 1): string
    {
        $overrides = '';
        for ($i = 1; $i <= $sheets; $i++) {
            $overrides .= '<Override PartName="/xl/worksheets/sheet' . $i . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . $overrides
            . '</Types>';
    }

    private static function rootRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';
    }

    /** @param string[] $names */
    private static function workbook(array $names): string
    {
        $sheets = '';
        foreach ($names as $i => $name) {
            $sheets .= '<sheet name="' . self::escape($name) . '" sheetId="' . ($i + 1) . '" r:id="rId' . ($i + 1) . '"/>';
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets>' . $sheets . '</sheets>'
            . '</workbook>';
    }

    private static function workbookRels(int $sheets = 1): string
    {
        $rels = '';
        for ($i = 1; $i <= $sheets; $i++) {
            $rels .= '<Relationship Id="rId' . $i . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $i . '.xml"/>';
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . $rels
            . '</Relationships>';
    }

    /**
     * @param string[] $header
     * @param array<int,array<int,mixed>> $rows
     */
    private static function sheet(array $header, array $rows, bool $rtl = false): string
    {
        $allRows = array_merge([$header], $rows);
        $xmlRows = '';
        foreach ($allRows as $i => $row) {
            $rowNum = $i + 1;
            $cells = '';
            foreach (array_values($row) as $colIdx => $value) {
                $cells .= self::cellXml(self::columnLetter($colIdx) . $rowNum, $value);
            }
            $xmlRows .= '<row r="' . $rowNum . '">' . $cells . '</row>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . ($rtl ? '<sheetViews><sheetView rightToLeft="1" workbookViewId="0"/></sheetViews>' : '')
            . '<sheetData>' . $xmlRows . '</sheetData>'
            . '</worksheet>';
    }

    private static function cellXml(string $ref, $value): string
    {
        if ($value === null || $value === '') {
            return '<c r="' . $ref . '"/>';
        }

        // A genuinely numeric, non-leading-zero value is stored as a real
        // number so Excel treats it as such (sums, right-alignment, etc.).
        // Long digit strings (national IDs, phone numbers, card-like codes — 12+ digits) must stay TEXT:
        // Excel keeps only 15 significant digits and shows 2.9E+13, which silently corrupts the value.
        $isLongDigits = is_string($value) && preg_match('/^\d{12,}$/', $value);
        if (!$isLongDigits && is_numeric($value) && !preg_match('/^0[0-9]/', (string) $value)) {
            return '<c r="' . $ref . '"><v>' . self::escape((string) $value) . '</v></c>';
        }

        return '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">' . self::escape((string) $value) . '</t></is></c>';
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /** 0 -> A, 1 -> B, ... 25 -> Z, 26 -> AA ... */
    private static function columnLetter(int $index): string
    {
        $letter = '';
        $index++;
        while ($index > 0) {
            $mod = ($index - 1) % 26;
            $letter = chr(65 + $mod) . $letter;
            $index = intdiv($index - $mod, 26);
        }
        return $letter;
    }
}
