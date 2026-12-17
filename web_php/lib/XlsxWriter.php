<?php
/**
 * Generador ligero de archivos Excel (.xlsx) nativos usando ZipArchive sin dependencias externas.
 */

class XlsxWriter
{
    public static function writeToFile(string $destPath, array $headers, array $rows, array $colWidths = [], string $bannerTitle = ''): void
    {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('La extensión ZipArchive de PHP no está disponible para exportar .xlsx');
        }

        $zip = new ZipArchive();
        if ($zip->open($destPath, ZipArchive::OVERWRITE | ZipArchive::CREATE) !== true) {
            throw new RuntimeException('No se pudo inicializar el paquete .xlsx');
        }

        $zip->addFromString('[Content_Types].xml', self::contentTypesXml());
        $zip->addFromString('_rels/.rels', self::relsXml());
        $zip->addFromString('xl/workbook.xml', self::workbookXml());
        $zip->addFromString('xl/_rels/workbook.xml.rels', self::workbookRelsXml());
        $zip->addFromString('xl/styles.xml', self::stylesXml());
        $zip->addFromString('xl/worksheets/sheet1.xml', self::sheetXml($headers, $rows, $colWidths, $bannerTitle));
        $zip->close();
    }

    public static function download(string $filename, array $headers, array $rows, array $colWidths = [], string $bannerTitle = ''): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'uci_xlsx_');
        if ($tmpFile === false) {
            throw new RuntimeException('No se pudo crear el archivo temporal para Excel');
        }

        try {
            self::writeToFile($tmpFile, $headers, $rows, $colWidths, $bannerTitle);
        } catch (Throwable $e) {
            @unlink($tmpFile);
            throw $e;
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) ?: 'reporte.xlsx';
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $safeName . '"');
        header('Content-Length: ' . filesize($tmpFile));
        header('Cache-Control: max-age=0');
        header('Pragma: public');
        readfile($tmpFile);
        @unlink($tmpFile);
        exit;
    }

    private static function cleanXmlText(mixed $val): string
    {
        $s = (string)$val;
        // Eliminar caracteres de control no válidos en XML 1.0
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $s) ?? '';
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function colLetter(int $index): string
    {
        $letter = '';
        $n = $index;
        while ($n >= 0) {
            $letter = chr(65 + ($n % 26)) . $letter;
            $n = intdiv($n, 26) - 1;
        }
        return $letter;
    }

    private static function sheetXml(array $headers, array $rows, array $colWidths, string $bannerTitle = ''): string
    {
        $colCount = max(1, count($headers));
        $hasBanner = trim($bannerTitle) !== '';
        $headerRowNum = $hasBanner ? 2 : 1;
        $rowCount = $headerRowNum + count($rows);
        $lastCol = self::colLetter($colCount - 1);

        $colsXml = '<cols>';
        for ($c = 0; $c < $colCount; $c++) {
            $w = $colWidths[$c] ?? 16;
            $idx = $c + 1;
            $colsXml .= '<col min="' . $idx . '" max="' . $idx . '" width="' . $w . '" customWidth="1"/>';
        }
        $colsXml .= '</cols>';

        $sheetData = '<sheetData>';
        if ($hasBanner) {
            $sheetData .= '<row r="1" ht="24" customHeight="1">'
                . '<c r="A1" s="2" t="inlineStr"><is><t>' . self::cleanXmlText($bannerTitle) . '</t></is></c>'
                . '</row>';
        }
        $sheetData .= '<row r="' . $headerRowNum . '" ht="22" customHeight="1">';
        foreach ($headers as $cIdx => $hVal) {
            $ref = self::colLetter($cIdx) . $headerRowNum;
            $sheetData .= '<c r="' . $ref . '" s="1" t="inlineStr"><is><t>' . self::cleanXmlText($hVal) . '</t></is></c>';
        }
        $sheetData .= '</row>';

        $rNum = $headerRowNum + 1;
        foreach ($rows as $row) {
            $sheetData .= '<row r="' . $rNum . '">';
            foreach (array_values($row) as $cIdx => $val) {
                $ref = self::colLetter($cIdx) . $rNum;
                if (is_int($val) || is_float($val)) {
                    $sheetData .= '<c r="' . $ref . '" s="0" t="n"><v>' . $val . '</v></c>';
                } else {
                    $sheetData .= '<c r="' . $ref . '" s="0" t="inlineStr"><is><t>' . self::cleanXmlText($val ?? '') . '</t></is></c>';
                }
            }
            $sheetData .= '</row>';
            $rNum++;
        }
        $sheetData .= '</sheetData>';

        $mergeXml = ($hasBanner && $colCount > 1)
            ? '<mergeCells count="1"><mergeCell ref="A1:' . $lastCol . '1"/></mergeCells>'
            : '';
        $freezeSplit = $headerRowNum;
        $freezeCell = 'A' . ($headerRowNum + 1);

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<dimension ref="A1:' . $lastCol . max(1, $rowCount) . '"/>'
            . '<sheetViews><sheetView workbookViewId="0">'
            . '<pane ySplit="' . $freezeSplit . '" topLeftCell="' . $freezeCell . '" activePane="bottomLeft" state="frozen"/>'
            . '</sheetView></sheetViews>'
            . '<sheetFormatPr defaultRowHeight="15"/>'
            . $colsXml
            . $sheetData
            . '<autoFilter ref="A' . $headerRowNum . ':' . $lastCol . max($headerRowNum, $rowCount) . '"/>'
            . $mergeXml
            . '</worksheet>';
    }

    private static function stylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="3">'
            . '<font><sz val="11"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="11"/><color rgb="FF0F172A"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="12"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            . '</fonts>'
            . '<fills count="4">'
            . '<fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFDBEAFE"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF1E293B"/></patternFill></fill>'
            . '</fills>'
            . '<borders count="2">'
            . '<border><left/><right/><top/><bottom/><diagonal/></border>'
            . '<border><left/><right/><top/><bottom style="thin"><color rgb="FF93C5FD"/></bottom><diagonal/></border>'
            . '</borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="3">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"/>'
            . '<xf numFmtId="0" fontId="2" fillId="3" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'
            . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';
    }

    private static function contentTypesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-officedocument.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '</Types>';
    }

    private static function relsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';
    }

    private static function workbookXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<bookViews><workbookView xWindow="0" yWindow="0" windowWidth="24000" windowHeight="14000"/></bookViews>'
            . '<sheets><sheet name="Pacientes UCI" sheetId="1" r:id="rId1"/></sheets>'
            . '</workbook>';
    }

    private static function workbookRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>';
    }
}
