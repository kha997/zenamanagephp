<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;
use XMLReader;
use ZipArchive;

/**
 * OWN-2026-024 S0.45 — reads the first sheet of an .xlsx file, or a .csv file, as rows of trimmed text.
 *
 * Only what an import needs, with the PHP extensions the app already uses. A small crafted file must not exhaust the memory or
 * the time, so everything is bounded: the bytes of each part, the attributes of a tag, the rows, columns and characters kept, and
 * a DOCTYPE is refused. Dates come back as `Y-m-d`, formulas as their stored result.
 */
final class ImportFileReader
{
    private const MAX_PART_BYTES = 10 * 1024 * 1024;

    private const MAX_COLUMNS = 50;

    /** Excel's own limit for one cell. */
    private const MAX_CELL_CHARACTERS = 32767;

    /** All kept cells together: a short shared text can be used by many cells. */
    private const MAX_KEPT_BYTES = 10 * 1024 * 1024;

    /** What a cell with a failed formula reads as, whatever the error was. */
    public const FORMULA_ERROR = '#VALUE!';

    /** Rows read, blank ones included. */
    private const MAX_READ_ROWS = 20000;

    /** For reading one Excel file; a request has 30. */
    private const MAX_SECONDS = 10.0;

    private static float $deadline = 0.0;

    private const BLANKS = '[\s\x{00A0}\x{FEFF}]';

    /** Built-in number formats that show a date (ECMA-376 18.8.30, with the East Asian ones). */
    private const DATE_FORMATS = [14, 15, 16, 17, 22, 27, 28, 29, 30, 31, 34, 35, 36, 50, 51, 52, 53, 54, 57, 58];

    /**
     * @return array<int, list<string>> the filled rows by their number in the file (the first row is 1)
     */
    public static function rows(string $path, string $extension, int $maxRows, float $seconds = self::MAX_SECONDS): array
    {
        return match (strtolower($extension)) {
            'csv' => self::csv($path, $maxRows),
            'xlsx' => self::xlsx($path, $maxRows, $seconds),
            default => throw new ImportFileRejected('Chỉ nhận tệp .xlsx hoặc .csv. Tệp .xls cũ: hãy mở bằng Excel và lưu lại thành .xlsx.'),
        };
    }

    /** @return array<int, list<string>> */
    private static function csv(string $path, int $maxRows): array
    {
        $content = (string) file_get_contents($path, false, null, 0, self::MAX_PART_BYTES + 1);
        if (strlen($content) > self::MAX_PART_BYTES) {
            throw new ImportFileRejected('Tệp quá lớn.');
        }
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;
        if (!mb_check_encoding($content, 'UTF-8') || str_contains($content, "\0")) {
            throw new ImportFileRejected('Không đọc được chữ trong tệp. Hãy lưu lại bằng Excel theo kiểu "CSV UTF-8" hoặc .xlsx.');
        }
        $content = str_replace(["\r\n", "\r"], "\n", $content);
        $offset = 0;
        $number = 0;
        if (preg_match('/^"?sep=([,;\t])"?\n/i', $content, $m) === 1) { // Excel's own hint, on a line of its own
            [$delimiter, $offset, $number] = [$m[1], strlen($m[0]), 1];
        } else {
            $delimiter = self::delimiter(substr($content, 0, strcspn($content, "\n")));
        }

        $rows = [];
        $kept = 0;
        for ($length = strlen($content); $offset < $length;) {
            if (++$number > self::MAX_READ_ROWS) {
                throw self::tooManyRows($maxRows);
            }
            self::add($rows, $kept, $number, self::csvRecord($content, $offset, $delimiter), $maxRows);
        }

        return $rows;
    }

    /**
     * One record from $offset on, which moves behind it. (fgetcsv builds the whole record before its columns can be counted.).
     *
     * @return list<string>
     */
    private static function csvRecord(string $content, int &$offset, string $delimiter): array
    {
        $cells = [];
        do {
            if (count($cells) >= self::MAX_COLUMNS) {
                throw self::tooManyColumns();
            }
            $offset += strspn($content, $delimiter === "\t" ? ' ' : " \t", $offset);
            $cell = '';
            if (($content[$offset] ?? '') === '"') {
                if (preg_match('/\G"([^"]*+(?:""[^"]*+)*+)"/', $content, $m, 0, $offset) !== 1) {
                    throw new ImportFileRejected('Tệp CSV có dấu ngoặc kép (") mở mà không đóng.');
                }
                $offset += strlen($m[0]);
                $cell = str_replace('""', '"', $m[1]);
            }
            $plain = strcspn($content, $delimiter . "\n", $offset);
            $cells[] = self::clean($cell . substr($content, $offset, $plain));
            $offset += $plain;
            $end = $content[$offset] ?? '';
            $offset++;
        } while ($end === $delimiter);

        return $cells;
    }

    /** Excel writes `;` where the comma is the decimal sign, as with Vietnamese settings. */
    private static function delimiter(string $header): string
    {
        $counts = [',' => substr_count($header, ','), ';' => substr_count($header, ';'), "\t" => substr_count($header, "\t")];
        arsort($counts);

        return (string) array_key_first($counts);
    }

    /** @return array<int, list<string>> */
    private static function xlsx(string $path, int $maxRows, float $seconds): array
    {
        self::$deadline = microtime(true) + $seconds;
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw self::unreadable();
        }

        try {
            [$sheet, $from1904] = self::firstSheet($zip);
            $strings = self::sharedStrings(self::part($zip, 'xl/sharedStrings.xml', false));
            $styles = self::styles(self::part($zip, 'xl/styles.xml', false));

            return self::sheetRows(self::part($zip, $sheet), $strings, $styles, $from1904, $maxRows);
        } finally {
            $zip->close();
        }
    }

    private static function tooManyRows(int $maxRows): ImportFileRejected
    {
        return new ImportFileRejected("Tệp có quá nhiều dòng. Mỗi lần nhập tối đa {$maxRows} dòng.");
    }

    private static function tooManyColumns(): ImportFileRejected
    {
        return new ImportFileRejected('Tệp có quá nhiều cột (tối đa ' . self::MAX_COLUMNS . ').');
    }

    /** Without the blanks around it. The length is checked first, and neither pattern can backtrack over a long run of blanks. */
    private static function clean(string $cell): string
    {
        if (strlen($cell) > 4 * self::MAX_CELL_CHARACTERS || mb_strlen($cell) > self::MAX_CELL_CHARACTERS) {
            throw new ImportFileRejected('Tệp có một ô quá dài.');
        }

        return preg_replace(['/^' . self::BLANKS . '++/u', '/(?<!' . self::BLANKS . ')' . self::BLANKS . '++$/Du'], '', $cell) ?? throw self::unreadable();
    }

    private static function unreadable(): ImportFileRejected
    {
        return new ImportFileRejected('Không đọc được tệp Excel. Hãy mở bằng Excel và lưu lại thành .xlsx.');
    }

    private static function part(ZipArchive $zip, string $name, bool $required = true): string
    {
        // Read one byte past the limit: the size a zip declares is not trusted.
        $content = $zip->getFromName($name, self::MAX_PART_BYTES + 1);
        if ($content === false) {
            if ($required) {
                throw self::unreadable();
            }

            return '';
        }
        if (strlen($content) > self::MAX_PART_BYTES) {
            throw new ImportFileRejected('Tệp quá lớn.');
        }

        return $content;
    }

    /**
     * Calls back for every element; the callback may move the reader on. Broken XML and a DOCTYPE are refused.
     *
     * @param callable(XMLReader): void $visit
     * @param-immediately-invoked-callable $visit
     */
    private static function each(string $xml, callable $visit): void
    {
        if ($xml === '') {
            return;
        }
        // Reading a tag takes the square of its attributes, and a prefix is looked up in all namespaces around it. Only `<` and the
        // `=` of each attribute are kept here: 200 attributes in one tag, or 200 namespaces in one part, is no spreadsheet.
        // A DOCTYPE is refused before it is read: its declarations alone can take minutes.
        // Comments and processing instructions pile up in the parser's own memory.
        $marks = mb_check_encoding($xml, 'UTF-8') && !str_contains($xml, "\0") ? preg_replace('/[^<=]++|=(?!\s*+["\'])/', '', $xml) : null;
        if ($marks === null || preg_match('/(?:^|<)[^<]{200}/', $marks) !== 0 || substr_count($xml, 'xmlns') > 200 || str_contains($xml, '<!DOCTYPE')
            || substr_count($xml, '<!--') > 100 || substr_count($xml, '<?') > 100) {
            throw self::unreadable();
        }
        unset($marks);
        $before = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $reader = new XMLReader();

        try {
            if (!$reader->XML($xml, 'UTF-8', LIBXML_NONET)) {
                throw self::unreadable();
            }
            while (self::next($reader)) {
                if ($reader->nodeType === XMLReader::DOC_TYPE) {
                    throw self::unreadable();
                }
                if ($reader->nodeType === XMLReader::ELEMENT) {
                    $visit($reader);
                }
            }
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($before);
        }
    }

    /**
     * Every step through a part goes through here: the parser keeps each error until the end, so reading stops at the first one,
     * and whatever a file is made of, it is not read for longer than the time it was given.
     *
     * @phpstan-impure
     */
    private static function next(XMLReader $r): bool
    {
        $more = $r->read();
        $error = libxml_get_last_error();
        if ($error !== false) {
            if ($error->level >= LIBXML_ERR_ERROR) {
                throw self::unreadable();
            }
            libxml_clear_errors(); // a warning is not kept
        }
        if (microtime(true) > self::$deadline) {
            throw new ImportFileRejected('Tệp mất quá nhiều thời gian để đọc. Hãy chia thành nhiều tệp nhỏ hơn.');
        }

        return $more;
    }

    /** @return array{0: string, 1: bool} the first visible sheet's part, and whether dates count from 1904 */
    private static function firstSheet(ZipArchive $zip): array
    {
        $id = null;
        $from1904 = false;
        self::each(self::part($zip, 'xl/workbook.xml'), static function (XMLReader $r) use (&$id, &$from1904): void {
            if ($r->localName === 'workbookPr') {
                $from1904 = in_array($r->getAttribute('date1904'), ['1', 'true'], true);
            } elseif ($r->localName === 'sheet' && $id === null && !in_array($r->getAttribute('state'), ['hidden', 'veryHidden'], true)) {
                $id = $r->getAttributeNs('id', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships')
                    ?? $r->getAttributeNs('id', 'http://purl.oclc.org/ooxml/officeDocument/relationships');
            }
        });
        $target = null;
        self::each(self::part($zip, 'xl/_rels/workbook.xml.rels'), static function (XMLReader $r) use ($id, &$target): void {
            if ($r->localName === 'Relationship' && $id !== null && $r->getAttribute('Id') === $id) {
                $target = $r->getAttribute('Target');
            }
        });
        if ($target === null) {
            throw self::unreadable();
        }

        return [str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/' . $target, $from1904];
    }

    /** @return list<string> */
    private static function sharedStrings(string $xml): array
    {
        $strings = [];
        self::each($xml, static function (XMLReader $r) use (&$strings): void {
            if ($r->localName === 'si') {
                $strings[] = self::clean(self::text($r)); // once, not for each cell that uses it
            }
        });

        return $strings;
    }

    /** The text of a `si` or `is` element: every `t` inside it, without the phonetic hints (`rPh`). */
    private static function text(XMLReader $r): string
    {
        if ($r->isEmptyElement) {
            return '';
        }
        $end = $r->depth;
        $text = '';
        $phonetic = null;
        while (self::next($r) && $r->depth > $end) {
            if ($r->nodeType === XMLReader::ELEMENT && $r->localName === 'rPh' && !$r->isEmptyElement) {
                $phonetic = $r->depth;
            } elseif ($r->nodeType === XMLReader::END_ELEMENT && $phonetic === $r->depth) {
                $phonetic = null;
            } elseif ($phonetic === null && self::isText($r)) {
                $text .= $r->value;
            }
        }

        return $text;
    }

    private static function isText(XMLReader $r): bool
    {
        return in_array($r->nodeType, [XMLReader::TEXT, XMLReader::CDATA, XMLReader::SIGNIFICANT_WHITESPACE], true);
    }

    /** @return array<int, int> the cell styles that show a date (0), or a number filled up with zeros to so many digits */
    private static function styles(string $xml): array
    {
        $formats = array_fill_keys(self::DATE_FORMATS, 0);
        $styles = [];
        $index = 0;
        $inCellFormats = false;
        self::each($xml, static function (XMLReader $r) use (&$formats, &$styles, &$index, &$inCellFormats): void {
            if ($r->localName === 'numFmt') {
                // Quoted text, escaped characters and [colours] do not make a date format.
                $code = preg_replace('/"[^"]*"|\\\\.|\[[^\]]*\]|_./', '', mb_substr((string) $r->getAttribute('formatCode'), 0, 255)) ?? ''; // Excel's limit
                if (preg_match('/[dy]/i', $code) === 1) {
                    $formats[(int) $r->getAttribute('numFmtId')] = 0;
                } elseif (preg_match('/^0{2,20}$/', $code) === 1) { // a phone number or a code
                    $formats[(int) $r->getAttribute('numFmtId')] = strlen($code);
                }
            } elseif ($r->localName === 'cellXfs') {
                $inCellFormats = true;
            } elseif ($r->localName === 'cellStyles' || $r->localName === 'dxfs') {
                $inCellFormats = false;
            } elseif ($r->localName === 'xf' && $inCellFormats) {
                if (isset($formats[(int) $r->getAttribute('numFmtId')])) {
                    $styles[$index] = $formats[(int) $r->getAttribute('numFmtId')];
                }
                $index++;
            }
        });

        return $styles;
    }

    /**
     * @param list<string> $strings
     * @param array<int, int> $styles
     * @return array<int, list<string>>
     */
    private static function sheetRows(string $xml, array $strings, array $styles, bool $from1904, int $maxRows): array
    {
        $rows = [];
        $kept = 0;
        $read = 0;
        $number = 0;
        /** @var array<int, string> $cells */
        $cells = [];
        $column = 0;
        $flush = static function () use (&$rows, &$kept, &$number, &$cells, $maxRows): void {
            if ($cells !== []) {
                $row = [];
                for ($i = 0, $last = max(array_keys($cells)); $i <= $last; $i++) {
                    $row[] = $cells[$i] ?? '';
                }
                if (isset($rows[$number])) { // two rows with one number
                    throw self::unreadable();
                }
                self::add($rows, $kept, $number, $row, $maxRows);
            }
            $cells = [];
        };

        self::each($xml, static function (XMLReader $r) use (&$number, &$read, &$cells, &$column, $flush, $maxRows, $strings, $styles, $from1904): void {
            if ($r->localName === 'row') {
                $flush();
                if (++$read > self::MAX_READ_ROWS) {
                    throw self::tooManyRows($maxRows);
                }
                $number = (int) ($r->getAttribute('r') ?? $number + 1);
                $column = 0;
            } elseif ($r->localName === 'c') {
                $column = self::columnIndex($r->getAttribute('r')) ?? $column;
                $value = self::cell($r, $strings, $styles, $from1904);
                if ($value !== '') {
                    if ($column >= self::MAX_COLUMNS) {
                        throw self::tooManyColumns();
                    }
                    $cells[$column] = $value;
                }
                $column++;
            }
        });
        $flush();

        return $rows;
    }

    private static function columnIndex(?string $reference): ?int
    {
        if ($reference === null || preg_match('/^([A-Z]{1,3})\d+$/', $reference, $m) !== 1) {
            return null;
        }
        $index = 0;
        foreach (str_split($m[1]) as $letter) {
            $index = $index * 26 + ord($letter) - 64;
        }

        return $index - 1;
    }

    /**
     * @param list<string> $strings
     * @param array<int, int> $styles
     */
    private static function cell(XMLReader $r, array $strings, array $styles, bool $from1904): string
    {
        $type = $r->getAttribute('t') ?? 'n';
        $style = (int) $r->getAttribute('s');
        if ($r->isEmptyElement) {
            return '';
        }
        $end = $r->depth;
        $value = '';
        $in = '';
        while (self::next($r) && $r->depth > $end) {
            if ($r->nodeType === XMLReader::ELEMENT) {
                $in = $r->localName;
                if ($in === 'is') {
                    $value = self::text($r);
                }
            } elseif ($in === 'v' && self::isText($r)) {
                $value .= $r->value;
            }
        }
        if ($value === '') {
            return '';
        }

        return match ($type) {
            's' => $strings[(int) $value] ?? throw self::unreadable(),
            'e' => self::FORMULA_ERROR,
            'd' => self::clean(mb_substr($value, 0, 10)),
            'n' => is_numeric($value) ? self::number((float) $value, $styles[$style] ?? null, $from1904) : self::clean($value),
            default => self::clean($value), // inlineStr, str (formula text), b
        };
    }

    private static function number(float $value, ?int $style, bool $from1904): string
    {
        if ($style === 0 && $value >= 1 && $value < 2958466) { // up to 9999-12-31
            return (new DateTimeImmutable($from1904 ? '1904-01-01' : '1899-12-30'))->modify('+' . (int) $value . ' days')->format('Y-m-d');
        }

        return floor($value) === $value && abs($value) < 1e15 ? str_pad(sprintf('%.0f', $value), $value < 0 ? 0 : (int) $style, '0', STR_PAD_LEFT) : (string) $value;
    }

    /**
     * @param array<int, list<string>> $rows
     * @param int $kept the bytes of all kept cells so far
     * @param list<string> $cells without blanks around them
     */
    private static function add(array &$rows, int &$kept, int $number, array $cells, int $maxRows): void
    {
        $bytes = 0;
        foreach ($cells as $cell) {
            $bytes += strlen($cell);
        }
        if ($bytes === 0) {
            return;
        }
        $kept += $bytes;
        if ($kept > self::MAX_KEPT_BYTES) {
            throw new ImportFileRejected('Tệp quá lớn.');
        }
        if (count($rows) > $maxRows) { // the header does not count
            throw self::tooManyRows($maxRows);
        }
        $rows[$number] = $cells;
    }
}
