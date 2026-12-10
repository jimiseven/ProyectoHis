<?php
/**
 * Lector nativo en PHP puro para archivos .docx (ZipArchive + DOMDocument).
 * No requiere LibreOffice ni Composer en cPanel.
 */

class DocxReader
{
    public static function readFromPath(string $filePath): string
    {
        if (!class_exists('ZipArchive')) {
            return '';
        }
        $zip = new ZipArchive();
        if ($zip->open($filePath) !== true) {
            return '';
        }
        $text = self::readFromZip($zip);
        $zip->close();
        return $text;
    }

    public static function readFromBytes(string $bytes): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'docx_');
        if ($tmp === false) {
            return '';
        }
        file_put_contents($tmp, $bytes);
        $text = self::readFromPath($tmp);
        @unlink($tmp);
        return $text;
    }

    private static function readFromZip(ZipArchive $zip): string
    {
        $xmlNames = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if ($name && str_starts_with($name, 'word/') && str_ends_with($name, '.xml')) {
                if (str_contains($name, 'document') || str_contains($name, 'header') || str_contains($name, 'footer')) {
                    $xmlNames[] = $name;
                }
            }
        }
        usort($xmlNames, function (string $a, string $b): int {
            if ($a === 'word/document.xml') return -1;
            if ($b === 'word/document.xml') return 1;
            return strcmp($a, $b);
        });

        $paragraphs = [];
        foreach ($xmlNames as $xn) {
            $xml = $zip->getFromName($xn);
            if (!$xml) continue;
            $dom = new DOMDocument();
            libxml_use_internal_errors(true);
            $loaded = $dom->loadXML($xml);
            libxml_clear_errors();
            if (!$loaded) continue;

            $xpath = new DOMXPath($dom);
            $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
            foreach ($xpath->query('//w:p') as $p) {
                $line = '';
                foreach ($xpath->query('.//w:t', $p) as $t) {
                    $line .= $t->textContent;
                }
                $line = trim($line);
                if ($line !== '') {
                    $paragraphs[] = $line;
                }
            }
        }
        return implode("\n", $paragraphs);
    }
}
