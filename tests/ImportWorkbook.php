<?php

namespace Tests;

use Illuminate\Http\UploadedFile;
use RuntimeException;
use ZipArchive;

final class ImportWorkbook
{
    public static function update(string $template, array $values): UploadedFile
    {
        $header = str_getcsv(ltrim($template, "\xEF\xBB\xBF"), ';', '"', '');
        $sheet = '';
        foreach ([$header, $values] as $index => $row) {
            $number = $index + 1;
            $sheet .= '<row r="'.$number.'">';
            foreach ($row as $column => $value) {
                if ($value === null) {
                    continue;
                }
                $ref = chr(65 + $column).$number;
                $sheet .= is_int($value)
                    ? '<c r="'.$ref.'"><v>'.$value.'</v></c>'
                    : '<c r="'.$ref.'" t="inlineStr"><is><t>'.htmlspecialchars($value, ENT_XML1, 'UTF-8').'</t></is></c>';
            }
            $sheet .= '</row>';
        }

        $path = tempnam(sys_get_temp_dir(), 'ysm-import');
        try {
            $zip = new ZipArchive;
            if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Could not create test workbook.');
            }
            $zip->addFromString('xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheets><sheet name="Kayıtlar" sheetId="1"/></sheets></workbook>');
            $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
            $zip->addFromString('xl/worksheets/sheet1.xml', '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$sheet.'</sheetData></worksheet>');
            $zip->close();

            return UploadedFile::fake()->createWithContent('guncelleme.xlsx', file_get_contents($path));
        } finally {
            unlink($path);
        }
    }
}
