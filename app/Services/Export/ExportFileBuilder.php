<?php

namespace App\Services\Export;

/**
 * كاتب موحّد لكل صيغ تصدير الجداول في المنصة (Reports + Exports):
 * pdf / docx / xlsx / csv / json / html / md / txt / xml.
 *
 * بيعيد استخدام الكُتّاب الموجودين (PdfWriter / SpreadsheetWriter /
 * CsvWriter / JsonWriter / ReportDocumentWriter) بدل ما يكتب منطق جديد،
 * فكل صفحة (Reports / Exports) بتطلّع نفس الملف بنفس الشكل، وبنفس
 * القائمة اللي ExportMenu في الفرونت بيعرضها. $rtl = true لما لغة الملف عربي.
 */
final class ExportFileBuilder
{
    public const FORMATS = ['pdf', 'docx', 'xlsx', 'csv', 'json', 'html', 'md', 'txt', 'xml'];

    public static function supports(string $format): bool
    {
        return in_array($format, self::FORMATS, true);
    }

    public static function mime(string $format): string
    {
        return [
            'pdf'  => 'application/pdf',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'csv'  => 'text/csv; charset=utf-8',
            'json' => 'application/json; charset=utf-8',
        ][$format] ?? ReportDocumentWriter::mime($format);
    }

    /**
     * @param string[] $header
     * @param array<int,array<int,mixed>> $rows
     */
    public static function write(string $format, string $path, string $title, array $header, array $rows, bool $rtl = false): void
    {
        $header = array_values($header);
        $rows = array_map('array_values', array_values($rows));

        switch ($format) {
            case 'csv':
                CsvWriter::writeTable($path, $header, $rows);
                return;

            case 'xlsx':
                SpreadsheetWriter::write($path, $header, $rows, $rtl);
                return;

            case 'pdf':
                PdfWriter::writeTable($path, $title, $header, $rows, $rtl);
                return;

            case 'json':
                $objects = [];
                foreach ($rows as $row) {
                    $obj = [];
                    foreach ($header as $i => $label) {
                        $key = trim((string) $label) !== '' ? (string) $label : 'column_' . ($i + 1);
                        $obj[$key] = $row[$i] ?? null;
                    }
                    $objects[] = $obj;
                }
                JsonWriter::write($path, $objects);
                return;

            case 'docx':
            case 'html':
            case 'md':
            case 'txt':
            case 'xml':
                $meta = [
                    ExportLocalizer::text('Generated At') => date('Y-m-d H:i'),
                ];
                $sections = [[
                    'title'  => ExportLocalizer::recordsLabel(count($rows)),
                    'header' => $header,
                    'rows'   => $rows,
                ]];
                ReportDocumentWriter::write($format, $path, $title, $meta, $sections, $rtl);
                return;
        }

        throw new \InvalidArgumentException("Unsupported export format [{$format}].");
    }

    /**
     * ملف واحد فيه أكتر من جدول (تصدير مجمّع): $tables = [['title','header','rows'], ...].
     * csv = أقسام ورا بعض، xlsx = شيت لكل جدول، pdf/docx/html/md/txt/xml = قسم لكل جدول،
     * json = كائن مفاتيحه عناوين الجداول. جدول واحد بس = نفس write() بالظبط.
     *
     * @param array<int,array{title:string,header:array,rows:array}> $tables
     */
    public static function writeMulti(string $format, string $path, string $title, array $tables, bool $rtl = false): void
    {
        $tables = array_values(array_map(fn ($t) => [
            'title'  => (string) ($t['title'] ?? ''),
            'header' => array_values($t['header'] ?? []),
            'rows'   => array_map('array_values', array_values($t['rows'] ?? [])),
        ], $tables));

        if (count($tables) === 1) {
            self::write($format, $path, $tables[0]['title'] ?: $title, $tables[0]['header'], $tables[0]['rows'], $rtl);
            return;
        }

        switch ($format) {
            case 'csv':
                CsvWriter::writeSections($path, $tables);
                return;

            case 'xlsx':
                SpreadsheetWriter::writeSheets($path, array_map(fn ($t) => [
                    'name' => $t['title'], 'header' => $t['header'], 'rows' => $t['rows'],
                ], $tables), $rtl);
                return;

            case 'pdf':
                PdfWriter::writeReport($path, $title, [ExportLocalizer::text('Generated At') => date('Y-m-d H:i')], $tables, null, $rtl);
                return;

            case 'json':
                $out = [];
                foreach ($tables as $i => $t) {
                    $objects = [];
                    foreach ($t['rows'] as $row) {
                        $obj = [];
                        foreach ($t['header'] as $c => $label) {
                            $key = trim((string) $label) !== '' ? (string) $label : 'column_' . ($c + 1);
                            $obj[$key] = $row[$c] ?? null;
                        }
                        $objects[] = $obj;
                    }
                    $key = $t['title'] !== '' ? $t['title'] : 'table_' . ($i + 1);
                    while (array_key_exists($key, $out)) {
                        $key .= ' (' . ($i + 1) . ')';
                    }
                    $out[$key] = $objects;
                }
                JsonWriter::write($path, $out);
                return;

            case 'docx':
            case 'html':
            case 'md':
            case 'txt':
            case 'xml':
                ReportDocumentWriter::write($format, $path, $title, [ExportLocalizer::text('Generated At') => date('Y-m-d H:i')], $tables, $rtl);
                return;
        }

        throw new \InvalidArgumentException("Unsupported export format [{$format}].");
    }
}
