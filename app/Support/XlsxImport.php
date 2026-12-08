<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;
use SimpleXMLElement;
use ZipArchive;

final class XlsxImport
{
    private const LIMIT = 2_000_000;

    /** @param list<string> $header */
    public static function csvStream(string $path, array $header): mixed
    {
        if (! class_exists(ZipArchive::class)) {
            throw ValidationException::withMessages(['file' => 'XLSX yüklemek için sunucuda PHP ZIP uzantısı etkin olmalıdır. CSV dosyası yükleyebilirsiniz.']);
        }

        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            self::invalid();
        }

        try {
            $workbook = self::xml($zip, 'xl/workbook.xml');
            $workbook->registerXPathNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            if (count($workbook->xpath('/s:workbook/s:sheets/s:sheet') ?: []) !== 1) {
                self::invalid();
            }

            $relations = self::xml($zip, 'xl/_rels/workbook.xml.rels');
            $relations->registerXPathNamespace('r', 'http://schemas.openxmlformats.org/package/2006/relationships');
            $sheets = $relations->xpath('/r:Relationships/r:Relationship[@Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet"]') ?: [];
            if (count($sheets) !== 1 || (string) $sheets[0]['TargetMode'] === 'External') {
                self::invalid();
            }
            $target = (string) $sheets[0]['Target'];
            if (! preg_match('~^(?:/xl/)?worksheets/sheet[0-9]+\.xml$~D', $target)) {
                self::invalid();
            }
            $sheet = self::xml($zip, 'xl/'.preg_replace('~^/xl/~', '', $target));
            $sheet->registerXPathNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $shared = [];
            if ($zip->locateName('xl/sharedStrings.xml') !== false) {
                $strings = self::xml($zip, 'xl/sharedStrings.xml');
                foreach ($strings->children('http://schemas.openxmlformats.org/spreadsheetml/2006/main')->si as $value) {
                    $shared[] = self::text($value);
                }
            }

            $stream = fopen('php://temp', 'w+b');
            $count = 0;
            try {
                foreach ($sheet->xpath('/s:worksheet/s:sheetData/s:row') ?: [] as $row) {
                    $values = array_fill(0, count($header), '');
                    foreach ($row->children('http://schemas.openxmlformats.org/spreadsheetml/2006/main')->c as $cell) {
                        $content = $cell->children('http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                        if (isset($content->f)) {
                            self::invalid();
                        }
                        $value = match ((string) $cell->attributes()['t']) {
                            's' => $shared[(string) $content->v] ?? self::invalid(),
                            'inlineStr' => self::text($content->is),
                            default => (string) $content->v,
                        };
                        if ($value === '') {
                            continue;
                        }
                        if (! preg_match('/^([A-Z])[0-9]+$/D', (string) $cell->attributes()['r'], $reference)) {
                            self::invalid();
                        }
                        $column = ord($reference[1]) - ord('A');
                        if ($column >= count($header)) {
                            self::invalid();
                        }
                        $values[$column] = $value;
                    }
                    if (! array_filter($values, static fn (string $value): bool => trim($value) !== '')) {
                        continue;
                    }
                    if ($count++ >= 101) {
                        throw ValidationException::withMessages(['file' => 'Bir dosyada en fazla 100 kayıt yükleyin.']);
                    }
                    fputcsv($stream, $values, ';', '"', '');
                }
                rewind($stream);

                return $stream;
            } catch (\Throwable $exception) {
                fclose($stream);
                throw $exception;
            }
        } finally {
            $zip->close();
        }
    }

    private static function xml(ZipArchive $zip, string $name): SimpleXMLElement
    {
        $stat = $zip->statName($name);
        if ($stat === false || $stat['size'] > self::LIMIT) {
            self::invalid();
        }
        $xml = $zip->getFromName($name, self::LIMIT + 1);
        if ($xml === false || ! mb_check_encoding($xml, 'UTF-8') || str_contains($xml, "\0") || preg_match('/<!DOCTYPE/i', $xml)) {
            self::invalid();
        }
        $document = @simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET);
        if ($document === false) {
            self::invalid();
        }

        return $document;
    }

    private static function text(SimpleXMLElement $value): string
    {
        $parts = $value->children('http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $text = (string) $parts->t;
        foreach ($parts->r as $run) {
            $text .= (string) $run->children('http://schemas.openxmlformats.org/spreadsheetml/2006/main')->t;
        }

        return $text;
    }

    private static function invalid(): never
    {
        throw ValidationException::withMessages(['file' => 'Şablon başlıklarıyla hazırlanmış, tek çalışma sayfalı ve formülsüz bir XLSX dosyası yükleyin.']);
    }
}
