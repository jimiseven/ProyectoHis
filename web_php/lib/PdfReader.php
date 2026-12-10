<?php
/**
 * Lector en PHP puro para PDFs con capa de texto (sin Composer).
 * Soporta flujos FlateDecode, texto clásico (...) Tj / TJ y fuentes CID con hex <...> + ToUnicode CMap
 * (como los PDFs exportados desde Google Docs y Microsoft Word).
 */

class PdfReader
{
    public static function readFromPath(string $filePath): string
    {
        $raw = @file_get_contents($filePath);
        if ($raw === false) {
            return '';
        }
        return self::readFromBytes($raw);
    }

    public static function readFromBytes(string $raw): string
    {
        if (!str_starts_with(ltrim($raw), '%PDF')) {
            return '';
        }

        // Indexar todos los objetos N 0 obj ... endobj
        $objects = [];
        if (preg_match_all('/(\d+)\s+\d+\s+obj\b(.*?)endobj/s', $raw, $objMatches, PREG_SET_ORDER)) {
            foreach ($objMatches as $m) {
                $objects[(int)$m[1]] = $m[2];
            }
        }

        // Construir CMaps por objeto ToUnicode
        $cmapsByObj = [];
        foreach ($objects as $oid => $body) {
            $stream = self::extractStream($body);
            if ($stream !== '' && (str_contains($stream, 'beginbfchar') || str_contains($stream, 'beginbfrange'))) {
                $cmapsByObj[$oid] = self::parseCMap($stream);
            }
        }

        // Mapear fuentes (obj_id -> cmap_table) y páginas (/Font << /F4 4 0 R >> -> /F4 => cmap_table)
        $fontCmaps = [];
        foreach ($objects as $oid => $body) {
            if (preg_match('/\/ToUnicode\s+(\d+)\s+\d+\s+R/', $body, $fm)) {
                $cmapId = (int)$fm[1];
                if (isset($cmapsByObj[$cmapId])) {
                    $fontCmaps[$oid] = $cmapsByObj[$cmapId];
                }
            }
        }

        $contentToFonts = [];
        $globalCmap = [];
        foreach ($cmapsByObj as $tbl) {
            $globalCmap += $tbl;
        }

        foreach ($objects as $body) {
            if (str_contains($body, '/Type /Page') || str_contains($body, '/Type/Page')) {
                $pageFonts = [];
                if (preg_match_all('/\/(F\d+)\s+(\d+)\s+\d+\s+R/', $body, $pf, PREG_SET_ORDER)) {
                    foreach ($pf as $p) {
                        $fid = (int)$p[2];
                        if (isset($fontCmaps[$fid])) {
                            $pageFonts['/' . $p[1]] = $fontCmaps[$fid];
                        }
                    }
                }
                if (preg_match('/\/Contents\s+(\d+)\s+\d+\s+R/', $body, $cm)) {
                    $contentToFonts[(int)$cm[1]] = $pageFonts;
                } elseif (preg_match('/\/Contents\s*\[(.*?)\]/s', $body, $cmArr)) {
                    if (preg_match_all('/(\d+)\s+\d+\s+R/', $cmArr[1], $cids)) {
                        foreach ($cids[1] as $cid) {
                            $contentToFonts[(int)$cid] = $pageFonts;
                        }
                    }
                }
            }
        }

        // Extraer texto de todos los flujos con operadores BT...ET
        $chunks = [];
        foreach ($objects as $oid => $body) {
            $stream = self::extractStream($body);
            if ($stream !== '' && str_contains($stream, 'BT') && (str_contains($stream, 'Tj') || str_contains($stream, 'TJ'))) {
                $fonts = $contentToFonts[$oid] ?? [];
                $extracted = self::extractTextOperators($stream, $fonts, $globalCmap);
                if ($extracted !== '') {
                    $chunks[] = $extracted;
                }
            }
        }

        $joined = trim(implode("\n", $chunks));
        if ($joined === '') {
            return '';
        }
        $joined = preg_replace("/\r\n|\r/", "\n", $joined) ?? $joined;
        $joined = preg_replace('/[ \t]+/', ' ', $joined) ?? $joined;
        $joined = preg_replace('/ *\n */', "\n", $joined) ?? $joined;
        $joined = preg_replace(
            '/\s+(?=(?:[IVX]+\s*[\.\-]+\s*[A-Z]|ANTECEDENTES|MEDICACION|VACUNAS|FUENTE|MOTIVO|ENFERMEDAD|DIAGNOSTICOS|PROBLEMAS|LABORATORIOS|REVISION|PLAN:|●|\d+\.\s+[A-Z]))/u',
            "\n",
            $joined
        ) ?? $joined;
        return trim($joined);
    }

    private static function extractStream(string $objBody): string
    {
        if (!preg_match('/^(.*?)stream\r?\n(.*?)\r?\nendstream/s', $objBody, $m)) {
            return '';
        }
        $dict = $m[1];
        $stream = $m[2];
        if (stripos($dict, '/FlateDecode') !== false && function_exists('gzuncompress')) {
            $dec = @gzuncompress($stream);
            if ($dec === false) {
                $dec = @gzinflate($stream);
            }
            if ($dec !== false) {
                return $dec;
            }
        }
        return $stream;
    }

    private static function parseCMap(string $cmap): array
    {
        $map = [];
        if (preg_match_all('/beginbfchar(.*?)endbfchar/s', $cmap, $blocks)) {
            foreach ($blocks[1] as $blk) {
                if (preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>/', $blk, $pairs, PREG_SET_ORDER)) {
                    foreach ($pairs as $p) {
                        $map[strtoupper(str_pad($p[1], 4, '0', STR_PAD_LEFT))] = self::hexToUtf8($p[2]);
                    }
                }
            }
        }
        if (preg_match_all('/beginbfrange(.*?)endbfrange/s', $cmap, $rBlocks)) {
            foreach ($rBlocks[1] as $blk) {
                if (preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>/', $blk, $ranges, PREG_SET_ORDER)) {
                    foreach ($ranges as $r) {
                        $start = hexdec($r[1]);
                        $end = hexdec($r[2]);
                        $dst = hexdec($r[3]);
                        for ($c = $start; $c <= $end && ($c - $start) < 512; $c++) {
                            $srcHex = strtoupper(sprintf('%04X', $c));
                            $dstHex = sprintf('%04X', $dst + ($c - $start));
                            $map[$srcHex] = self::hexToUtf8($dstHex);
                        }
                    }
                }
            }
        }
        return $map;
    }

    private static function hexToUtf8(string $hex): string
    {
        $hex = str_pad($hex, 4, '0', STR_PAD_LEFT);
        $bin = @hex2bin($hex);
        if ($bin === false) {
            return '';
        }
        return @mb_convert_encoding($bin, 'UTF-8', 'UTF-16BE') ?: '';
    }

    private static function extractTextOperators(string $stream, array $pageFonts, array $globalCmap): string
    {
        $out = [];
        $activeFont = null;
        if (preg_match_all('/BT(.*?)ET/s', $stream, $blocks)) {
            foreach ($blocks[1] as $block) {
                if (preg_match('/(\/F\d+)\s+[\d.]+\s+Tf/', $block, $fm)) {
                    $activeFont = $fm[1];
                }
                $cmap = ($activeFont && isset($pageFonts[$activeFont])) ? $pageFonts[$activeFont] : $globalCmap;
                $lineParts = [];

                // Capturar (...) Tj, <hex> Tj, y [...] TJ
                if (preg_match_all('/(\/F\d+)\s+[\d.]+\s+Tf|\[(.*?)\]\s*TJ|(\((?:\\\\.|[^\\\\)])*\))\s*Tj|<([0-9A-Fa-f]+)>\s*Tj/s', $block, $ops, PREG_SET_ORDER)) {
                    foreach ($ops as $op) {
                        if (!empty($op[1])) {
                            $activeFont = $op[1];
                            $cmap = $pageFonts[$activeFont] ?? $globalCmap;
                        } elseif (!empty($op[2])) {
                            if (preg_match_all('/(\((?:\\\\.|[^\\\\)])*\))|<([0-9A-Fa-f]+)>/s', $op[2], $subs, PREG_SET_ORDER)) {
                                foreach ($subs as $sub) {
                                    if (!empty($sub[1])) {
                                        $lineParts[] = self::decodePdfString(substr($sub[1], 1, -1));
                                    } elseif (!empty($sub[2])) {
                                        $lineParts[] = self::decodeHexCids($sub[2], $cmap);
                                    }
                                }
                            }
                        } elseif (!empty($op[3])) {
                            $lineParts[] = self::decodePdfString(substr($op[3], 1, -1));
                        } elseif (!empty($op[4])) {
                            $lineParts[] = self::decodeHexCids($op[4], $cmap);
                        }
                    }
                }
                $txt = trim(implode('', $lineParts));
                if ($txt !== '') {
                    $out[] = $txt;
                }
            }
        }
        return implode(' ', $out);
    }

    private static function decodeHexCids(string $hex, array $cmap): string
    {
        $hex = strtoupper($hex);
        $len = strlen($hex);
        $res = '';
        $step = ($len >= 4 && $len % 4 === 0) ? 4 : 2;
        for ($i = 0; $i < $len; $i += $step) {
            $chunk = str_pad(substr($hex, $i, $step), 4, '0', STR_PAD_LEFT);
            if (isset($cmap[$chunk])) {
                $res .= $cmap[$chunk];
            }
        }
        return $res;
    }

    private static function decodePdfString(string $s): string
    {
        $s = str_replace(['\\(', '\\)', '\\\\', '\\n', '\\r', '\\t'], ['(', ')', '\\', "\n", "\r", "\t"], $s);
        $s = preg_replace_callback('/\\\\([0-7]{1,3})/', static fn($m) => chr(octdec($m[1])), $s) ?? $s;
        if (!mb_check_encoding($s, 'UTF-8')) {
            $converted = @mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
            if ($converted !== false) {
                $s = $converted;
            }
        }
        return $s;
    }
}
