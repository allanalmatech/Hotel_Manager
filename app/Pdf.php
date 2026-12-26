<?php
declare(strict_types=1);

namespace Hms;

/**
 * Writes one report table as an A4 PDF with the fonts every PDF reader has built in, so nothing has to be installed.
 * Text outside Western European letters is written as the nearest plain letter.
 */
final class Pdf
{
    private const REGULAR = [278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556, 1015,
        667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556, 333,
        556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584];
    private const BOLD = [278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611, 975,
        722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556, 333,
        556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611, 611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584];
    private const MARGIN = 42;
    private const SIZE = 9;
    private const LEADING = 12;

    private float $width;
    private float $height;
    private float $y = 0;
    private array $pages = [];
    private string $page = '';

    private static function encode(string $text): string
    {
        $text = preg_replace('/\s+/u', ' ', $text) ?? '';
        $plain = @iconv('UTF-8', 'Windows-1252//TRANSLIT', $text);
        return $plain === false ? (string)preg_replace('/[^\x20-\x7E]/', '?', $text) : $plain;
    }

    private static function measure(string $text, bool $bold, float $size): float
    {
        $table = $bold ? self::BOLD : self::REGULAR;
        $sum = 0;
        foreach (unpack('C*', $text) ?: [] as $byte) {
            $sum += $table[$byte - 32] ?? 556;
        }
        return $sum * $size / 1000;
    }

    /** @return string[] lines that fit the width; a long word is cut */
    private static function wrap(string $text, float $width, bool $bold): array
    {
        $lines = [''];
        foreach (explode(' ', $text) as $word) {
            $last = count($lines) - 1;
            $joined = $lines[$last] === '' ? $word : $lines[$last] . ' ' . $word;
            if (self::measure($joined, $bold, self::SIZE) <= $width) {
                $lines[$last] = $joined;
                continue;
            }
            if ($lines[$last] !== '') {
                $lines[] = '';
            }
            foreach (str_split($word) as $letter) {
                if (self::measure(end($lines) . $letter, $bold, self::SIZE) > $width) {
                    $lines[] = '';
                }
                $lines[count($lines) - 1] .= $letter;
            }
        }
        return $lines;
    }

    private function text(float $x, string $text, bool $bold = false, float $size = self::SIZE, float $grey = 0.1): void
    {
        $this->page .= sprintf("%.2F g BT /%s %.1F Tf %.2F %.2F Td (%s) Tj ET\n", $grey, $bold ? 'B' : 'R', $size, $x, $this->y, strtr($text, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']));
    }

    private function rule(float $grey, float $weight): void
    {
        $this->page .= sprintf("%.2F G %.2F w %.2F %.2F m %.2F %.2F l S\n", $grey, $weight, self::MARGIN, $this->y, $this->width - self::MARGIN, $this->y);
    }

    /** @param array $report from Reports, with cells already written as text */
    public static function render(array $report, string $business, string $made): string
    {
        return (new self())->build($report, self::encode($business), self::encode($made));
    }

    private function build(array $report, string $business, string $made): string
    {
        $columns = $report['columns'];
        [$this->width, $this->height] = count($columns) > 6 ? [841.89, 595.28] : [595.28, 841.89];
        $rows = array_map(static fn(array $row): array => ['cells' => array_map(self::encode(...), $row['cells']), 'style' => $row['style']], $report['rows']);

        // Number columns get the room they need. Text columns share the rest by the length of their content.
        $room = $this->width - 2 * self::MARGIN;
        $wanted = [];
        foreach ($columns as $index => [$label, $isNumber]) {
            $most = self::measure(self::encode($label), true, self::SIZE);
            foreach ($rows as $row) {
                if ($row['style'] !== 'head') {
                    $most = max($most, self::measure($row['cells'][$index] ?? '', $row['style'] === 'sum', self::SIZE));
                }
            }
            $wanted[$index] = $most + 10;
        }
        $fixed = $free = 0;
        foreach ($columns as $index => [, $isNumber]) {
            if ($isNumber) { $fixed += $wanted[$index]; } else { $free += $wanted[$index]; }
        }
        $widths = [];
        foreach ($columns as $index => [, $isNumber]) {
            $widths[$index] = $isNumber || $free === 0 ? $wanted[$index] : max(40, $wanted[$index] * ($room - $fixed) / $free);
        }

        $title = self::encode($report['title']);
        $start = function (bool $first) use ($title, $business, $report, $columns, $widths): void {
            $this->page = '';
            $this->y = $this->height - self::MARGIN - 8;
            if ($first) {
                $this->text(self::MARGIN, $business, true, 11, 0.35);
                $this->y -= 24;
                $this->text(self::MARGIN, $title, true, 18);
                $this->y -= 16;
                $this->text(self::MARGIN, self::encode($report['period']), false, 10, 0.35);
                $this->y -= 26;
            } else {
                $this->text(self::MARGIN, $business . ': ' . $title . ', ' . self::encode($report['period']), false, 9, 0.35);
                $this->y -= 24;
            }
            $x = self::MARGIN;
            foreach ($columns as $index => [$label, $isNumber]) {
                $label = self::encode($label);
                $this->text($isNumber ? $x + $widths[$index] - self::measure($label, true, self::SIZE) - 2 : $x, $label, true, self::SIZE, 0.35);
                $x += $widths[$index];
            }
            $this->y -= 5;
            $this->rule(0.2, 0.8);
            $this->y -= 13;
        };
        $start(true);
        foreach ($rows as $row) {
            $bold = $row['style'] !== '';
            $wrapped = [];
            foreach ($columns as $index => [, $isNumber]) {
                $cell = $row['cells'][$index] ?? '';
                $wrapped[$index] = $isNumber ? [$cell] : self::wrap($cell, $row['style'] === 'head' ? $room : $widths[$index] - 8, $bold);
            }
            $lines = max(array_map('count', $wrapped));
            if ($this->y - ($lines - 1) * self::LEADING < self::MARGIN + 26) {
                $this->pages[] = $this->page;
                $start(false);
            }
            if ($row['style'] === 'head') {
                $this->y -= 6;
            }
            $top = $this->y;
            $x = self::MARGIN;
            foreach ($columns as $index => [, $isNumber]) {
                foreach ($wrapped[$index] as $line => $text) {
                    $this->y = $top - $line * self::LEADING;
                    if ($text !== '') {
                        $this->text($isNumber ? $x + $widths[$index] - self::measure($text, $bold, self::SIZE) - 2 : $x, $text, $bold);
                    }
                }
                $x += $widths[$index];
            }
            $this->y = $top - ($lines - 1) * self::LEADING - 5;
            $this->rule($row['style'] === '' ? 0.85 : 0.4, $row['style'] === '' ? 0.4 : 0.8);
            $this->y -= 13;
        }
        foreach ($report['notes'] as $note) {
            foreach (self::wrap(self::encode($note), $room, false) as $line) {
                if ($this->y < self::MARGIN + 26) {
                    $this->pages[] = $this->page;
                    $start(false);
                }
                $this->text(self::MARGIN, $line, false, self::SIZE, 0.35);
                $this->y -= self::LEADING;
            }
        }
        $this->pages[] = $this->page;

        $objects = [1 => '<< /Type /Catalog /Pages 2 0 R >>', 3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>'];
        $kids = [];
        foreach ($this->pages as $index => $content) {
            $this->page = $content;
            $this->y = self::MARGIN - 8;
            $this->text(self::MARGIN, $made, false, 8, 0.45);
            $foot = 'Page ' . ($index + 1) . ' of ' . count($this->pages);
            $this->text($this->width - self::MARGIN - self::measure($foot, false, 8), $foot, false, 8, 0.45);
            $id = 5 + 2 * $index;
            $kids[] = "$id 0 R";
            $objects[$id] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /R 3 0 R /B 4 0 R >> >> /Contents %d 0 R >>', $this->width, $this->height, $id + 1);
            $stream = (string)gzcompress($this->page);
            $objects[$id + 1] = '<< /Length ' . strlen($stream) . " /Filter /FlateDecode >>\nstream\n$stream\nendstream";
        }
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
        ksort($objects);
        $file = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $places = '';
        foreach ($objects as $id => $body) {
            $places .= sprintf("%010d 00000 n \n", strlen($file));
            $file .= "$id 0 obj\n$body\nendobj\n";
        }
        $table = strlen($file);
        $count = count($objects) + 1;
        return $file . "xref\n0 $count\n0000000000 65535 f \n$places" . "trailer\n<< /Size $count /Root 1 0 R >>\nstartxref\n$table\n%%EOF\n";
    }
}
