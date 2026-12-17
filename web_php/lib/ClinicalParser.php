<?php
/**
 * Parser clínico determinístico en PHP puro (espejo de extractor_local/clinical_parser.php)
 * para procesar subidas directas en cPanel de 1 paciente o lotes .zip mensuales.
 */

require_once __DIR__ . '/Helpers.php';
require_once __DIR__ . '/DocxReader.php';
require_once __DIR__ . '/PdfReader.php';

class ClinicalParser
{
    private const FEMALE_NAMES = [
        'MARIA','ANA','ERICA','ERIKA','ROSA','JUANA','BERTHA','BERTA','ANTONIA','OLGA','LUCIA',
        'TERESA','VIRGINIA','CARMEN','MARCELINA','KARINA','PATRICIA','CELINE','MAURA','ELIANA',
        'DAMIANA','ALBINA','BLANCA','CYNTHIA','CINTHIA','TANIA','MELVY','FLORA','MIRNA',
        'CATALINA','GENOVEVA','JUSTINA','INES','ISABEL','CELINDA','JULIA','LUCILA','GREGORIA',
        'DUNIA','LEONOR','TEOFILA','AIDEE','LOURDES','ASTERIA','RITA','NELLY','REBECA','SILVIA',
        'ELENA','PAOLA','CLAUDIA','MARTHA','SOFIA','LAURA','MONICA','SONIA','VERONICA',
    ];

    private const MALE_NAMES = [
        'JUAN','JOSE','CARLOS','LUIS','JORGE','PEDRO','REMIGIO','EVARISTO','RICARDO','RODRIGO',
        'HUMBERTO','ASTERIO','RONALDO','WALKER','RAMIRO','WILSON','ALBERTO','MARIO','FERNANDO',
        'ALVARO','JOHHANES','BENJAMIN','GABINO','MARTIN','SILVERIO','FROILAN','PASTOR','ISIDORO',
        'MARCELO','ALBANO','ISAAC','FREDDY','ZENON','HECTOR','ABEL','ABELARDO','ALEJANDRO',
        'VICTOR','MIGUEL','ANGEL','DANIEL','DAVID','EDUARDO','RAUL','OSCAR','SERGIO','ROBERTO',
    ];

    public static function extractDate(string $text, ?int $defaultYear = null): ?string
    {
        if (!preg_match('/\b(\d{1,2})\s*[.\/\-\s]{1,2}\s*(\d{1,2})\s*[.\/\-\s]{1,2}\s*(\d{2,4})\b/', $text, $m)) {
            return null;
        }
        $d = (int)$m[1];
        $mo = (int)$m[2];
        $yRaw = $m[3];
        $y = strlen($yRaw) === 2 ? (2000 + (int)$yRaw) : (int)$yRaw;
        if ($defaultYear !== null && abs($y - $defaultYear) > 3) {
            return null;
        }
        if ($y < 2018 || $y > 2030 || !checkdate($mo, $d, $y)) {
            return null;
        }
        return sprintf('%04d-%02d-%02d', $y, $mo, $d);
    }

    public static function classifyRole(string $filename, string $firstLines): string
    {
        $fn = norm_upper($filename);
        $head = norm_upper($firstLines);
        if (str_contains($fn, 'DEFUN') || str_contains($fn, 'OBITO') || str_contains($fn, 'FALLEC')
            || str_contains($head, 'NOTA DE DEFUNCION') || str_contains($head, 'PARO Y DEFUNCION')
            || str_contains($head, 'NOTA DE OBITO') || str_contains($head, 'CERTIFICADO DE DEFUNCION')
            || str_contains($head, 'CERTIFICADO MEDICO DE DEFUNCION') || str_contains($head, 'DIAGNOSTICOS DE DEFUNCION')) {
            return 'DEFUNCION';
        }
        if (str_contains($fn, 'ALTA') || str_contains($fn, 'EPICRISIS') || str_contains($fn, 'EGRESO')
            || preg_match('/\b(NOTA\s+DE\s+ALTA|RESUMEN\s+DE\s+ALTA|INFORME\s+DE\s+ALTA|EVOLUCION\s+[YDE]+\s+ALTA|INDICACIONES\s+(?:DE\s+)?ALTA|ALTA\s+(?:DE\s+(?:SALAS\s+DE\s+)?|POR\s+)?U\.?[CT]\.?I\.?|NOTA\s+DE\s+EGRESO|EGRESO\s+DE\s+U[CT]I|EPICRISIS|CONDICIONES\s+DE\s+ALTA|NOTA\s+DE\s+TRASLADO)\b/', $head)) {
            return 'ALTA';
        }
        if (str_contains($fn, 'INFORME') || str_contains($fn, 'CERTIFICADO') || str_contains($fn, 'CONSENTIMIENTO')
            || str_starts_with($head, 'INFORME') || str_starts_with($head, 'CERTIFICADO')) {
            return 'INFORME';
        }
        if (str_contains($fn, 'ADMISION') || str_contains($fn, 'ADMI') || str_contains($fn, 'INGRESO')
            || preg_match('/\bAD\b/', $fn)
            || str_contains($head, 'NOTA DE ADMISION') || str_contains($head, 'ADMISION A UCI')
            || str_contains($head, 'ADMISION A UTI') || str_contains($head, 'NOTA DE INGRESO')) {
            return 'ADMISION';
        }
        return 'EVOLUCION';
    }

    private static function cleanAndValidatePatientName(?string $raw): ?string
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }
        $cand = preg_replace('/[-–—]+/u', ' ', $raw) ?? $raw;
        $cand = trim((string)(preg_replace('/\s+/u', ' ', $cand) ?? $cand), " .:-_\"'“”()");
        if ($cand === '' || preg_match('/\d/', $cand)) {
            return null;
        }
        $up = norm_upper($cand);
        $parts = preg_split(
            '/\s+\b(?:DE\s+\d+\s*ANOS|CON\s+(?:EL\s+)?DIAGNOSTIC|INTERNAD[OA]|TRANSFERID[OA]|'
            . 'DERIVAD[OA]|TRASLADAD[OA]|INGRESA|CON\s+ANTECEDENT|CON\s+HISTORIA|PORTADOR|'
            . 'QUIEN\s+CURSA|DE\s+SEXO|SEXO|MASCULIN|FEMENIN|PROCEDENTE|CAJA\s+BANCARIA|'
            . 'CAJA\s+NACIONAL|SEGURO)\b/u',
            $up,
            2
        );
        $up = trim((string)($parts[0] ?? $up), " .:-");

        while (true) {
            $newUp = trim((string)preg_replace(
                '/^(?:PACIENTE|NOMBRES?(?:\s+Y\s+APELLIDOS?)?|APELLIDOS?|DE|DEL|SR\.?|SRA\.?|SRTA\.?|DON|DONA|N\.?N\.?)\s+/u',
                '',
                $up
            ), " .:-");
            if ($newUp === $up) {
                break;
            }
            $up = $newUp;
        }

        $tokens = array_values(array_filter(explode(' ', $up), static fn(string $t): bool => mb_strlen($t, 'UTF-8') >= 2 || in_array($t, ['Y', 'DE'], true)));
        if (count($tokens) < 2 || count($tokens) > 7) {
            return null;
        }
        if (in_array($tokens[0], ['EN', 'CON', 'QUE', 'SIN', 'POR', 'PARA', 'DESDE', 'HACIA', 'SOBRE', 'AL', 'EL', 'LA', 'LOS', 'LAS', 'UN', 'UNA', 'DE', 'DEL', 'ES', 'SE'], true)) {
            return null;
        }
        if (preg_match('/\b(DERIVAD[OA]|TRANSFERID[OA]|REFERID[OA]|TRASLADAD[OA]|CAJA\s+(?:BANCARIA|NACIONAL|PETROLERA|CNS|CORDES|COSSMIL)|SEGURO\s+SOCIAL|CIUDAD\s+DE|HOSPITAL|CLINICA|QUIROFANO|POSTCIRUGIA|POSCIRUGIA|POSTOPERATORIO|POSOPERATORIO|TOLERA|DIETA|BLANDA|HIPOGRASA|EVOLUCION|DIAGNOSTIC\w*|INGRESA|EGRESA|ACTUALMENTE|ESTABLE|HEMODINAMIC\w*|VENTILAD[OA]|INTUBAD[OA]|EXTUBAD[OA]|FALLEC\w*|OBITO|MASCULIN[OA]|FEMENIN[OA]|CONSCIENTE|ORIENTAD[OA]|ANOS|MESES|SERVICIO|TERAPIA|INTENSIVA|UTI|UCI|PISO|SALA|CURSA|PRESENTA|REFIERE|CUADRO|CLINIC[OA]|HISTORIA|IDENTIFICACION)\b/u', $up)) {
            return null;
        }
        return $up;
    }

    private static function namesShareToken(?string $nameA, ?string $nameB): bool
    {
        if (!$nameA || !$nameB) {
            return false;
        }
        $stop = ['DE', 'LA', 'DEL', 'LOS', 'LAS', 'Y'];
        $ta = array_values(array_filter(explode(' ', norm_upper($nameA)), static fn(string $t): bool => strlen($t) >= 2 && !in_array($t, $stop, true)));
        $tb = array_values(array_filter(explode(' ', norm_upper($nameB)), static fn(string $t): bool => strlen($t) >= 2 && !in_array($t, $stop, true)));
        if (!$ta || !$tb) {
            return false;
        }
        if (array_intersect($ta, $tb)) {
            return true;
        }
        foreach ($ta as $a) {
            if (strlen($a) >= 4) {
                foreach ($tb as $b) {
                    if (strlen($b) >= 4 && (substr($a, 0, 4) === substr($b, 0, 4) || str_contains($b, $a) || str_contains($a, $b))) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    public static function parseDocument(string $filename, string $bytes, ?int $folderYear = null, ?int $folderMonth = null): array
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $text = '';
        if ($ext === 'docx') {
            $text = DocxReader::readFromBytes($bytes);
        } elseif ($ext === 'pdf') {
            $text = PdfReader::readFromBytes($bytes);
        }

        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $text) ?: []), fn($l) => $l !== ''));
        $roleHeadLines = implode("\n", array_slice($lines, 0, 15));
        $dateHeadLines = implode("\n", array_slice($lines, 0, 8));
        $role = self::classifyRole($filename, $roleHeadLines);

        $fnDate = self::extractDate($filename, $folderYear);
        $txtDate = self::extractDate($dateHeadLines, $folderYear);
        $docDate = $fnDate ?: $txtDate;
        if ($fnDate && $txtDate) {
            $docDate = $fnDate;
            $fnY = (int)substr($fnDate, 0, 4);
            $txY = (int)substr($txtDate, 0, 4);
            if ($folderYear && $folderMonth) {
                $fnM = (int)substr($fnDate, 5, 2);
                $txM = (int)substr($txtDate, 5, 2);
                $fnOk = ($fnY === $folderYear && $fnM === $folderMonth) || ($folderMonth === 1 && $fnY === $folderYear - 1 && $fnM === 12);
                $txOk = ($txY === $folderYear && $txM === $folderMonth) || ($folderMonth === 1 && $txY === $folderYear - 1 && $txM === 12);
                if ($fnOk && !$txOk) {
                    $docDate = $fnDate;
                } elseif ($txOk && !$fnOk) {
                    $docDate = $txtDate;
                } elseif ($fnY === $folderYear && $txY !== $folderYear) {
                    $docDate = $fnDate;
                } elseif ($txY === $folderYear && $fnY !== $folderYear) {
                    $docDate = $txtDate;
                }
            }
        }

        $headBlock = implode(' ', array_slice($lines, 0, 30));
        $name = null;
        $age = null;
        $origin = null;
        $dayOfStay = null;
        $docId = null;

        $namePatterns = [
            '/(?:Nombre(?:\s+y\s+apellido)?s?|Apellidos?\s+y\s+nombres?)\s*:?\s+([A-ZÁÉÍÓÚÑÜa-záéíóúñü\s\-]{4,75}?)(?:\s+de\s+(\d{1,3})\s*a[ñn]os|,|\.|;|\s+cursa|\s+ingresa|\s+con\s+C\.?I\.?|\s+edad|\s+sexo|\s+H\.?C\.?|$)/iu',
            '/(?:IDENTIFICACI[OÓ]N\s+(?:DEL\s+)?PACIENTE\s*:?\s*)?(?:Paciente|Nombre)\s*:?\s+([A-ZÁÉÍÓÚÑÜa-záéíóúñü\s\-]{4,75}?)(?:\s+de\s+(\d{1,3})\s*a[ñn]os|,|\.|;|\s+cursa|\s+ingresa|\s+procedente|\s+derivad|\s+con\s+(?:C\.?I\.?|H\.?C\.?)|\s+sexo|\s+edad|$)/iu',
        ];
        foreach ($namePatterns as $rx) {
            if (preg_match_all($rx, $headBlock, $allMatches, PREG_SET_ORDER)) {
                foreach ($allMatches as $mp) {
                    $candUp = self::cleanAndValidatePatientName($mp[1] ?? '');
                    if ($candUp !== null && $name === null) {
                        $name = $candUp;
                    }
                    if ($age === null && !empty($mp[2]) && (int)$mp[2] > 0 && (int)$mp[2] <= 115) {
                        $age = (int)$mp[2];
                    }
                }
            }
            if ($name !== null) {
                break;
            }
        }
        if ($name === null) {
            $maxLines = min(20, count($lines) - 1);
            for ($i = 0; $i < $maxLines; $i++) {
                if (preg_match('/^(?:IDENTIFICACI[OÓ]N\s+(?:DEL\s+)?PACIENTE|PACIENTE|NOMBRE(?:\s+COMPLETO|\s+Y\s+APELLIDOS?)?)\s*:?$/iu', $lines[$i])) {
                    $candUp = self::cleanAndValidatePatientName($lines[$i + 1]);
                    if ($candUp !== null) {
                        $name = $candUp;
                        break;
                    }
                }
            }
        }
        if ($age === null && preg_match('/\b(?:de|edad\s*:?)\s+(\d{1,3})\s*a[ñn]os\b/iu', $headBlock, $ma) && (int)$ma[1] <= 115) {
            $age = (int)$ma[1];
        }
        if (preg_match('/(?:procedente|ingresa|transferid[oa]|derivad[oa]|trasladad[oa])\s+(?:del?\s+servicio\s+de\s+|desde\s+(?:el\s+servicio\s+de\s+)?|de\s+(?:salas\s+de\s+)?|de\s+)([A-ZÁÉÍÓÚÑa-záéíóúñ0-9\/\s\-]{3,55}?)(?:\s+con\s+los|\s+en\s+su|\s+para\s+|\.|,|;|$)/iu', $headBlock, $mo)) {
            $origin = trim(preg_replace('/\s+/', ' ', $mo[1]) ?? $mo[1], " .:-");
        } elseif (preg_match('/\b(postoperatorio|posoperatorio|post\s+operad[oa])\b.{0,35}\b(?:cirugia|quirofano)\b/iu', $headBlock)) {
            $origin = 'Quirófano';
        }
        if (preg_match('/cursa\s+(?:su\s+)?(\d{1,3})(?:ro|do|to|vo|mo|no|°|º)?\s+d[ií]a\s+de\s+internaci[oó]n/iu', $headBlock, $md)) {
            $dayOfStay = (int)$md[1];
        }
        if (preg_match('/(?:H\.?\s*C\.?\s*L\.?|HISTORIA\s+CL[IÍ]NICA|N[°º]?\s*HISTORIA|\bC\.?\s*I\.?)\s*:?\s*([0-9]{4,12}(?:\s*[A-Z]{1,3})?)\b/iu', $headBlock, $mi)) {
            $docId = strtoupper(preg_replace('/\s+/', '', $mi[1]) ?? $mi[1]);
        }

        $sex = self::inferSex($name, mb_substr($text, 0, 2500, 'UTF-8'));
        $diagnoses = self::extractDiagnoses($lines);
        $low = norm_lower($text);
        $lowFn = norm_lower($filename);
        $lowNoRiskDeath = (string)preg_replace('/\b(?:riesgo(?:\s+inminente|\s+elevado|\s+alto)?\s+de|posibilidad\s+de|escenario\s+de|probable|eventual)\s+fallecimiento\b/', ' ', $low);
        $lowCleanAlta = (string)preg_replace('/\b(?:sin\s+(?:criterio|criterios|posibilidad)\s+de|no\s+(?:amerita|candidato\s+a|en\s+condiciones\s+de)|probable|posible|pendiente\s+(?:de\s+)?|evaluar(?:\s+para)?|valorar(?:\s+para)?|futuro|eventual)\s+(?:su\s+)?(?:alta|traslado|egreso)\b|\b(?:fibrilacion\s+auricular\s+(?:con|de)|hemorragia\s+digestiva|obstruccion\s+intestinal)\s+alta\b/', ' ', $low);
        $altaBodyRx = '/\b((?:dad[oa]|se\s+(?:decide|indica|otorga|autoriza|da))\s+(?:su\s+)?alta(?:\s+(?:medica|hospitalaria|de\s+(?:salas\s+de\s+)?u\.?[ct]\.?i\.?|por\s+u\.?[ct]\.?i\.?|por\s+terapia\s+intensiva|por\s+unidad\s+de\s+cuidados\s+intensivos))?|alta\s+(?:medica|hospitalaria|de\s+(?:salas\s+de\s+)?u\.?[ct]\.?i\.?|por\s+u\.?[ct]\.?i\.?|por\s+terapia\s+intensiva|por\s+unidad\s+de\s+cuidados\s+intensivos|u\.?c\.?i\.?|u\.?t\.?i\.?)|es\s+trasladad[oa]\s+a\s+(?:pisos?|salas?(?:\s+generales|\s+comunes)?|domicilio|servicio\s+de)|se\s+traslada\s+a\s+(?:pisos?|salas?(?:\s+generales|\s+comunes)?|domicilio)|(?:pasa|paso|egresa)\s+a\s+(?:pisos?|salas?(?:\s+generales|\s+comunes)?|hospitalizacion|terapia\s+intermedia|ucim|domicilio)|indicaciones\s+(?:de\s+)?alta\s+de\s+u\.?[ct]\.?i\.?|nota\s+de\s+alta|resumen\s+de\s+egreso|condiciones\s+de\s+alta)\b/';

        return [
            'filename' => $filename,
            'md5' => md5($bytes),
            'role' => $role,
            'doc_date' => $docDate,
            'text' => $text,
            'patient_name' => $name,
            'age_years' => $age,
            'sex' => $sex,
            'origin_service' => $origin,
            'document_id' => $docId,
            'day_of_stay' => $dayOfStay,
            'is_postoperative' => (bool)preg_match('/\b(postoperatorio|post operatorio|posoperatorio|post opertorio|posoperado|post operado|posquirurgico|postquirurgico|quirofano|po inmediato|po mediato|p\.o\.?\s*(?:inmediato|mediato|alejado)?|post angioplastia|cirugia cardiaca)\b/', substr($low, 0, 3500)),
            'diagnoses' => $diagnoses,
            'declared_death' => ($role === 'DEFUNCION') || (bool)preg_match('/\b(se declara defuncion|certificado de defuncion|paciente fallece|fallecio|nota de defuncion|parada cardiorrespiratoria irreversible|se constata(?:\s+su)?\s+fallecimiento|fallecimiento\s+a\s+(?:las\s+|horas)|diagnosticos?\s+de\s+defuncion)\b/', $lowNoRiskDeath),
            'declared_alta_solicitada' => (bool)preg_match('/\b(alta solicitada|alta voluntaria|alta a solicitud|retiro voluntario)\b/', $lowFn . ' ' . $low),
            'declared_alta' => ($role === 'ALTA') || ($role !== 'ADMISION' && (bool)preg_match($altaBodyRx, $lowCleanAlta)),
        ];
    }

    public static function inferSex(?string $name, string $text): string
    {
        $low = norm_lower($text);
        if (preg_match('/\b(sexo\s*:?\s*femenino|paciente\s+mujer|femenina|cesarea|cesareas|histerectomia|puerperio|embarazo|dada de alta|algica|taquipneica|orientada|hipertensa)\b/', $low)) {
            return 'F';
        }
        if (preg_match('/\b(sexo\s*:?\s*masculino|paciente\s+varon|masculino|hiperplasia prostatica|dado de alta|algico|taquipneico|orientado|hipertenso)\b/', $low)) {
            return 'M';
        }
        if ($name) {
            foreach (explode(' ', norm_upper($name)) as $tok) {
                if (in_array($tok, self::FEMALE_NAMES, true)) return 'F';
                if (in_array($tok, self::MALE_NAMES, true)) return 'M';
            }
        }
        return 'UNKNOWN';
    }

    private static function isDiagHeader(string $up): bool
    {
        if (mb_strlen($up, 'UTF-8') > 90) {
            return false;
        }
        return (bool)preg_match('/^(?:(?:[IVX]+|\d+)\s*[\.\-\)]+\s*)?(?:DIAGNOSTIC[OA](?:\(S\)|S)?(?:\s+[A-Z0-9\.\(\)\/\- ]{0,60})?|IMPRESION\s+DIAGNOSTICA)\s*:?$/', $up)
            || (bool)preg_match('/DIAGNOSTIC[OA](?:\(S\)|S)?\s*(?:ACTUAL\w*|DE\s+INGRESO|DE\s+EGRESO|UTI\s+EGRESO|CLINICOS|DEFINITIVOS)?(?:\s*\([^)]*\))?\s*[\.:]?$/', $up)
            || str_contains($up, 'SIGUIENTES DIAGNOSTICOS');
    }

    private static function extractDiagnoses(array $lines): array
    {
        $diagnoses = [];
        $capturing = false;
        foreach ($lines as $ln) {
            $up = norm_upper($ln);
            if (!$capturing) {
                if (self::isDiagHeader($up)) {
                    $capturing = true;
                    if (str_contains($ln, ':')) {
                        $tail = trim(explode(':', $ln, 2)[1]);
                        if (strlen($tail) > 3 && !preg_match('/^(DE|ACTUALES|UTI|UCI)$/', norm_upper($tail))) {
                            $diagnoses[] = $tail;
                        }
                    }
                }
            } else {
                if (self::isDiagHeader($up)) {
                    continue;
                }
                if (preg_match('/^(?:(?:[IVX]+|\d+)\s*[\.\-\)]+\s*)?(?:PROBLEMAS\s+ACTIVOS|PROBLEMAS\s+ESPECIFICOS|LABORATORIO|EXAMENES|GASOMETRIA|ELECTROCARDIOGRAMA|REVISION\s+POR\s+SISTEMAS|PLAN\b|INDICACIONES|CONDUCTA|TRATAMIENTO|MEDICACION|DR\.|DRA\.|EVOLUCION|RESUMEN|INTERCONSULTA|MOTIVO\s+DE\s+INTERNACION|ESTADO\s+INICIAL|DIAS\s+DE\s+INTERNACION)/', $up)) {
                    break;
                }
                if (mb_strlen($ln, 'UTF-8') > 500 && !preg_match('/^(\d+[\.\)\-]|[•●\-*])/', $ln)) {
                    break;
                }
                if (preg_match('/^(?:PACIENTE\s+(?:CON|QUE|DE)|SE\s+DECLARA|SE\s+REALIZA|ACTUALMENTE|AL\s+MOMENTO)\b/', $up) && mb_strlen($ln, 'UTF-8') > 100) {
                    break;
                }
                $cleaned = trim(preg_replace('/^(?:\d+[\.\)\-\s]+|[•●\-*]+\s*)/u', '', $ln) ?? $ln);
                $cleaned = preg_replace('/\s+/', ' ', $cleaned) ?? $cleaned;
                if (mb_strlen($cleaned, 'UTF-8') >= 3) {
                    $diagnoses[] = $cleaned;
                }
                if (count($diagnoses) >= 20) {
                    break;
                }
            }
        }
        return array_values(array_unique($diagnoses));
    }

    private static function extractSplitDiagnoses(string $text): array
    {
        $admDx = [];
        $disDx = [];
        $mode = null;
        foreach (preg_split('/\R/', $text) ?: [] as $rawLn) {
            $ln = trim($rawLn);
            if ($ln === '') continue;
            $up = norm_upper($ln);
            if (self::isDiagHeader($up)) {
                if (preg_match('/\b(EGRESO|ALTA|DEFUNCION|FINALES)\b/', $up)) {
                    $mode = 'DIS';
                } elseif (preg_match('/\b(INGRESO|ADMISION)\b/', $up)) {
                    $mode = 'ADM';
                } else {
                    $mode = null;
                }
                continue;
            }
            if ($mode !== null) {
                if (preg_match('/^(?:(?:[IVX]+|\d+)\s*[\.\-\)]+\s*)?(?:PROBLEMAS\s+ACTIVOS|PROBLEMAS\s+ESPECIFICOS|LABORATORIO|EXAMENES|GASOMETRIA|ELECTROCARDIOGRAMA|REVISION\s+POR\s+SISTEMAS|PLAN\b|INDICACIONES|CONDUCTA|TRATAMIENTO|MEDICACION|DR\.|DRA\.|EVOLUCION|RESUMEN|INTERCONSULTA|MOTIVO\s+DE\s+INTERNACION|ESTADO\s+INICIAL|DIAS\s+DE\s+INTERNACION|SERVICIO\s+QUE\s+REALIZARA)/', $up)) {
                    $mode = null;
                    continue;
                }
                if (mb_strlen($ln, 'UTF-8') > 500 && !preg_match('/^(\d+[\.\)\-]|[•●\-*])/', $ln)) {
                    $mode = null;
                    continue;
                }
                if (preg_match('/^(?:PACIENTE\s+(?:CON|QUE|DE)|SE\s+DECLARA|SE\s+REALIZA|ACTUALMENTE|AL\s+MOMENTO)\b/', $up) && mb_strlen($ln, 'UTF-8') > 100) {
                    $mode = null;
                    continue;
                }
                $cleaned = trim(preg_replace('/^(?:\d+[\.\)\-\s]+|[•●\-*]+\s*)/u', '', $ln) ?? $ln);
                $cleaned = trim((string)(preg_replace('/\s+/', ' ', $cleaned) ?? $cleaned));
                if (mb_strlen($cleaned, 'UTF-8') >= 3) {
                    if ($mode === 'DIS' && count($disDx) < 20 && !in_array($cleaned, $disDx, true)) {
                        $disDx[] = $cleaned;
                    } elseif ($mode === 'ADM' && count($admDx) < 20 && !in_array($cleaned, $admDx, true)) {
                        $admDx[] = $cleaned;
                    }
                }
            }
        }
        return [$admDx, $disDx];
    }

    public static function extractDocTherapies(string $text): array
    {
        $low = norm_lower($text);
        $cleanLow = (string)preg_replace(
            '/\b(?:sin\s+(?:requerimiento\s+de\s+|necesidad\s+de\s+|apoyo\s+de\s+|soporte\s+de\s+|uso\s+de\s+)?|no\s+(?:requiere|requirio|recibe|recibio|usa|utiliza|presenta|precisa)\s+|niega\s+|libre\s+de\s+|destete\s+de\s+|se\s+(?:suspende|retira|descontinua)\s+)(?:[a-z]+\s+){0,2}(?:vasoactivos?|vasopresores?|aminas|noradrenalina|norepinefrina|adrenalina|epinefrina|dobutamina|dopamina|vasopresina|milrinona|nitroglicerina|nitroprusiato|fenilefrina|levosimendan|antibioticos?|sedoanalgesia|sedacion|ventilacion\s+mecanica(?:\s+invasiva|\s+no\s+invasiva)?|vmi|vmni|cpap|bipap|iot|tot)\b/',
            ' ',
            $low
        );

        $vasoRules = [
            'Noradrenalina' => '/\b(?:noradrenalina|norepinefrina)\b/',
            'Adrenalina' => '/\b(?:adrenalina|epinefrina)\b/',
            'Dobutamina' => '/\bdobutamina\b/',
            'Dopamina' => '/\bdopamina\b/',
            'Vasopresina' => '/\bvasopresina\b/',
            'Milrinona' => '/\bmilrinona\b/',
            'Nitroglicerina' => '/\bnitroglicerina\b/',
            'Nitroprusiato' => '/\bnitroprusiato\b/',
            'Fenilefrina' => '/\bfenilefrina\b/',
            'Levosimendán' => '/\blevosimendan\b/',
        ];
        $abxRules = [
            'Meropenem' => '/\bmeropenem\b/',
            'Vancomicina' => '/\bvancomicina\b/',
            'Piperacilina/Tazobactam' => '/\b(?:piperacilina|piperalizina|piperacina)(?:\s*[\/+\-y]?\s*tazobactam)?\b/',
            'Ceftriaxona' => '/\bceftriaxona\b/',
            'Cefazolina' => '/\bcefazolina\b/',
            'Cefepime' => '/\bcefepim[ea]?\b/',
            'Ceftazidima' => '/\bceftazidima\b/',
            'Cefotaxima' => '/\bcefotaxima\b/',
            'Amikacina' => '/\bamikacina\b/',
            'Gentamicina' => '/\bgentamicina\b/',
            'Imipenem' => '/\bimipenem\b/',
            'Ertapenem' => '/\bertapenem\b/',
            'Linezolid' => '/\blinezolid\b/',
            'Colistina' => '/\bcolistin[a]?\b/',
            'Tigeciclina' => '/\btigeciclina\b/',
            'Amoxicilina/Sulbactam' => '/\bamoxicilina(?:\s*[+\-\/–—]*\s*(?:sulbactam|acido\s+clavulanico))?\b/',
            'Ampicilina/Sulbactam' => '/\b(?:ampicilina\s*[+\-\/–—]*\s*sulbactam|sultamicilina)\b/',
            'Metronidazol' => '/\b(?:metronidazol|metronac)\b/',
            'Clindamicina' => '/\bclindamicina\b/',
            'Ciprofloxacina' => '/\bciprofloxacina\b/',
            'Levofloxacina' => '/\blevofloxacina\b/',
            'Azitromicina' => '/\bazitromicina\b/',
            'TMP/SMX' => '/\b(?:cotrimoxazol|trimetoprim|bactrim)\b/',
            'Fluconazol' => '/\bfluconazol\b/',
            'Anfotericina B' => '/\banfotericina\b/',
            'Caspofungina' => '/\bcaspofungina\b/',
            'Aciclovir' => '/\baciclovir\b/',
        ];
        $sedoRules = [
            'Fentanilo' => '/\b(?:fentanyl|fentanilo|fentanil)\b/',
            'Midazolam' => '/\b(?:midazolam|midazolan)\b/',
            'Propofol' => '/\bpropofol\b/',
            'Dexmedetomidina' => '/\b(?:dexmedetomidina|precedex)\b/',
            'Morfina' => '/\bmorfina\b/',
            'Remifentanilo' => '/\bremifentanil[oa]?\b/',
            'Ketamina' => '/\bketamina\b/',
            'Tramadol' => '/\btramadol\b/',
            'Rocuronio' => '/\b(?:rocuronio|esmeron)\b/',
            'Atracurio' => '/\batracurio\b/',
            'Vecuronio' => '/\bvecuronio\b/',
            'Haloperidol' => '/\bhaloperidol\b/',
        ];

        $vaso = [];
        foreach ($vasoRules as $name => $rx) if (preg_match($rx, $cleanLow)) $vaso[] = $name;
        $abx = [];
        foreach ($abxRules as $name => $rx) if (preg_match($rx, $cleanLow)) $abx[] = $name;
        $sedo = [];
        foreach ($sedoRules as $name => $rx) if (preg_match($rx, $cleanLow)) $sedo[] = $name;

        $ventTier = 0;
        $ventLabel = 'Aire Ambiente / Sin soporte';
        if (preg_match('/\b(ventilacion\s+mecanica(?:\s+invasiva)?|vmi\b|modo\s+(?:vcv|pcv|psv|simv|prvc|asistido\s+controlado)|tubo\s+orotraqueal|\btot\b|\biot\b|intubaci[oó]n\s+orotraqueal|tubo\s+en\s+t|peep\s*:?\s*\d+|asistencia\s+respiratoria\s+mecanica|con\s+ventilador\s+mecanico|bajo\s+ventilacion\s+mecanica)\b/', $cleanLow)) {
            $ventTier = 4;
            $ventLabel = 'VMI (Ventilación Mecánica Invasiva)';
        } elseif (preg_match('/\b(vmni|cpap|bipap|ventilacion\s+(?:no\s+invasiva|mecanica\s+no\s+invasiva))\b/', $cleanLow)) {
            $ventTier = 3;
            $ventLabel = 'VMNI / CPAP / BiPAP';
        } elseif (preg_match('/\b(canula\s+nasal\s+de\s+alto\s+flujo|\bcnaf\b|oxigeno\s+de\s+alto\s+flujo)\b/', $cleanLow)) {
            $ventTier = 2;
            $ventLabel = 'Alto Flujo (CNAF)';
        } elseif (preg_match('/\b(puntas\s+nasales|canula\s+nasal|mascarilla\s+(?:simple|con\s+reservorio|de\s+reservorio|venturi)|tienda\s+de\s+traqueostomia|oxigeno\s+suplementario|o2\s+por)\b/', $cleanLow)) {
            $ventTier = 1;
            $ventLabel = 'Oxigenoterapia Convencional';
        }

        return [
            'vasoactives' => $vaso,
            'antibiotics' => $abx,
            'sedoanalgesia' => $sedo,
            'vent_tier' => $ventTier,
            'vent_label' => $ventLabel,
        ];
    }

    public static function buildEpisodePayload(string $episodeKey, string $folderPatientName, array $parsedDocs, ?int $year = null, ?int $month = null): array
    {
        usort($parsedDocs, function ($a, $b) {
            $da = $a['doc_date'] ?? '9999-99-99';
            $db = $b['doc_date'] ?? '9999-99-99';
            if ($da !== $db) return strcmp($da, $db);
            return ($a['role'] === 'ADMISION' ? 0 : 1) <=> ($b['role'] === 'ADMISION' ? 0 : 1);
        });

        $admDoc = null;
        $closeDoc = null;
        $defDocs = array_values(array_filter($parsedDocs, fn($d) => $d['role'] === 'DEFUNCION' || $d['declared_death']));
        $altaDocs = array_values(array_filter($parsedDocs, fn($d) => $d['role'] === 'ALTA' || $d['declared_alta']));
        $admDocs = array_values(array_filter($parsedDocs, fn($d) => $d['role'] === 'ADMISION'));
        $infDocs = array_values(array_filter($parsedDocs, fn($d) => $d['role'] === 'INFORME'));
        $evoDocs = array_values(array_filter($parsedDocs, fn($d) => $d['role'] === 'EVOLUCION'));

        $admDoc = $admDocs[0] ?? ($parsedDocs[0] ?? null);
        if ($defDocs) $closeDoc = end($defDocs);
        elseif ($altaDocs) $closeDoc = end($altaDocs);
        elseif ($evoDocs) $closeDoc = end($evoDocs);
        else $closeDoc = end($parsedDocs) ?: null;

        $folderCleanOk = self::cleanAndValidatePatientName($folderPatientName) ?? $folderPatientName;
        $candidateNames = [];
        foreach (array_merge([$admDoc, $closeDoc], $parsedDocs) as $d) {
            if ($d && !empty($d['patient_name'])) {
                $candidateNames[] = $d['patient_name'];
            }
        }
        $patientName = null;
        if ($folderCleanOk && count(explode(' ', $folderCleanOk)) >= 2) {
            foreach ($candidateNames as $cn) {
                if (self::namesShareToken($cn, $folderCleanOk)) {
                    $patientName = $cn;
                    break;
                }
            }
            if ($patientName === null) {
                $patientName = $folderCleanOk;
            }
        } else {
            $patientName = $candidateNames[0] ?? $folderPatientName;
        }
        $age = null;
        $docId = null;
        $origin = null;
        $sex = 'UNKNOWN';
        foreach (array_merge([$admDoc, $closeDoc], $parsedDocs) as $d) {
            if (!$d) continue;
            if ($age === null && $d['age_years']) $age = $d['age_years'];
            if ($origin === null && $d['origin_service']) $origin = $d['origin_service'];
            if ($sex === 'UNKNOWN' && $d['sex'] !== 'UNKNOWN') $sex = $d['sex'];
        }
        foreach (array_merge($infDocs, $parsedDocs) as $d) {
            if ($d && !empty($d['document_id'])) {
                $docId = $d['document_id'];
                break;
            }
        }
        if ($sex === 'UNKNOWN') $sex = self::inferSex($patientName, '');

        $reasons = [];
        if ($defDocs) $stayStatus = 'DEFUNCION';
        elseif (array_filter($parsedDocs, fn($d) => $d['declared_alta_solicitada'])) $stayStatus = 'ALTA_SOLICITADA';
        elseif ($altaDocs) $stayStatus = 'ALTA_UCI';
        else {
            $stayStatus = 'SIN_NOTA_ALTA';
            $reasons[] = 'Sin nota formal de alta o defunción (reconstruido desde evoluciones)';
        }

        $dates = array_values(array_filter(array_column($parsedDocs, 'doc_date')));
        $admDate = ($admDoc && $admDoc['doc_date']) ? $admDoc['doc_date'] : ($dates ? min($dates) : null);
        $disDate = ($closeDoc && $closeDoc['doc_date']) ? $closeDoc['doc_date'] : ($dates ? max($dates) : null);

        $los = null;
        if ($admDate && $disDate) {
            $diff = (int)((strtotime($disDate) - strtotime($admDate)) / 86400);
            if ($diff >= 0) {
                $los = max(1, $diff);
            } else {
                $reasons[] = 'Fecha de egreso anterior a admisión';
            }
        }
        if ($closeDoc && $closeDoc['day_of_stay'] && ($los === null || (!$admDocs && $closeDoc['day_of_stay'] > (int)$los))) {
            $los = (int)$closeDoc['day_of_stay'];
        }
        if (!$admDate || !$disDate) {
            $reasons[] = 'Falta fecha de ingreso o egreso';
        }

        $admDx = $admDoc ? $admDoc['diagnoses'] : [];
        if (!$admDx) {
            foreach ($parsedDocs as $d) {
                if ($d['diagnoses']) { $admDx = $d['diagnoses']; break; }
            }
        }
        $disDx = $closeDoc ? $closeDoc['diagnoses'] : [];
        if ($closeDoc && in_array($closeDoc['role'], ['ALTA', 'DEFUNCION'], true) && !empty($closeDoc['text'])) {
            [$splitAdm, $splitDis] = self::extractSplitDiagnoses($closeDoc['text']);
            if ($splitDis) {
                $disDx = $splitDis;
            }
            if ($splitAdm && (!$admDx || $closeDoc === $admDoc)) {
                $admDx = $splitAdm;
            }
        }
        if (!$disDx) {
            foreach (array_reverse($parsedDocs) as $d) {
                if ($d['diagnoses']) { $disDx = $d['diagnoses']; break; }
            }
        }

        $vasoDays = [];
        $abxDays = [];
        $sedoDays = [];
        $bestVentTier = 0;
        $bestVentLabel = 'Aire Ambiente / Sin soporte';
        $indicationsCount = 0;
        foreach ($parsedDocs as $idxD => $d) {
            if (($d['role'] ?? '') === 'INDICACION') {
                $indicationsCount++;
            }
            if (empty($d['text'])) {
                continue;
            }
            $th = self::extractDocTherapies($d['text']);
            $dk = !empty($d['doc_date']) ? $d['doc_date'] : ('doc_' . $idxD);
            foreach ($th['vasoactives'] as $drug) $vasoDays[$drug][$dk] = true;
            foreach ($th['antibiotics'] as $drug) $abxDays[$drug][$dk] = true;
            foreach ($th['sedoanalgesia'] as $drug) $sedoDays[$drug][$dk] = true;
            if ($th['vent_tier'] > $bestVentTier) {
                $bestVentTier = $th['vent_tier'];
                $bestVentLabel = $th['vent_label'];
            }
        }
        $fmtList = static function (array $map): ?string {
            if (!$map) return null;
            uksort($map, static fn($a, $b) => count($map[$b]) <=> count($map[$a]) ?: strcmp($a, $b));
            return implode(', ', array_keys($map));
        };
        $fmtDays = static function (array $map): string {
            uksort($map, static fn($a, $b) => count($map[$b]) <=> count($map[$a]) ?: strcmp($a, $b));
            $out = [];
            foreach (array_slice($map, 0, 8, true) as $k => $dset) {
                $out[] = $k . ' (' . count($dset) . 'd)';
            }
            return implode(', ', $out);
        };
        $thSummaryParts = [];
        if ($vasoDays) $thSummaryParts[] = 'Vasoactivos: ' . $fmtDays($vasoDays);
        if ($abxDays) $thSummaryParts[] = 'Antibióticos: ' . $fmtDays($abxDays);
        if ($sedoDays) $thSummaryParts[] = 'Sedoanalgesia: ' . $fmtDays($sedoDays);
        if ($bestVentTier >= 2) $thSummaryParts[] = 'Soporte: ' . $bestVentLabel;

        $postopRx = '/\b(p\.?o\.?|po\.?|posoperatorio|postoperatorio|post\s+operatorio|posoperado|post\s+operado|post\s+opertorio|reemplazo|recambio|plastia|revascularizacion|bypass|by\s+pass|puente\s+(?:arterial|venoso|aortocoronario)|craneotomia|craniectomia)\b/i';
        $admHasPostop = (bool)array_filter($admDx, fn($x) => preg_match($postopRx, norm_lower((string)$x)));
        $isPostop = (bool)array_filter($parsedDocs, fn($d) => $d['is_postoperative']);
        if (!$admHasPostop) {
            $admSeen = array_flip(array_map('norm_upper', $admDx));
            $promoted = [];
            foreach ($parsedDocs as $d) {
                if ($d === $admDoc) continue;
                foreach ($d['diagnoses'] as $dxLine) {
                    if (preg_match($postopRx, norm_lower($dxLine)) && !isset($admSeen[norm_upper($dxLine)])) {
                        $promoted[] = $dxLine;
                        $admSeen[norm_upper($dxLine)] = true;
                    }
                }
            }
            if ($promoted) {
                $isPostop = true;
                $admDx = array_merge($promoted, $admDx);
            }
        }
        if (!$admDx && !$disDx) {
            $reasons[] = 'No se detectaron diagnósticos estructurados';
        }

        $excerpts = [];
        if ($admDoc && $admDoc['text']) {
            $excerpts[] = '=== ' . $admDoc['filename'] . " ===\n" . mb_substr($admDoc['text'], 0, 1800, 'UTF-8');
        }
        if ($closeDoc && $closeDoc !== $admDoc && $closeDoc['text']) {
            $excerpts[] = '=== ' . $closeDoc['filename'] . " ===\n" . mb_substr($closeDoc['text'], 0, 1800, 'UTF-8');
        }

        $admYear = $admDate ? (int)substr($admDate, 0, 4) : $year;
        $admMonth = $admDate ? (int)substr($admDate, 5, 2) : $month;
        $disYear = $disDate ? (int)substr($disDate, 0, 4) : null;
        $disMonth = $disDate ? (int)substr($disDate, 5, 2) : null;
        $axisYear = $disYear ?? $admYear;
        $axisMonth = $disMonth ?? $admMonth;
        $hasFormalAlta = (bool)($defDocs || $altaDocs || array_filter($parsedDocs, fn($d) => $d['declared_alta_solicitada']));

        return [
            'episode_key' => $episodeKey,
            'year' => $axisYear,
            'month' => $axisMonth,
            'admission_year' => $admYear,
            'admission_month' => $admMonth,
            'discharge_year' => $disYear,
            'discharge_month' => $disMonth,
            'folder_paths' => [$episodeKey],
            'patient_name' => $patientName,
            'patient_name_folder' => $folderPatientName,
            'document_id' => $docId,
            'age_years' => $age,
            'sex' => $sex,
            'origin_service' => $origin,
            'is_postoperative' => $isPostop,
            'admission_date' => $admDate,
            'discharge_date' => $disDate,
            'los_days' => $los,
            'stay_status' => $stayStatus,
            'has_formal_alta' => $hasFormalAlta,
            'has_vasoactives' => !empty($vasoDays),
            'vasoactives_list' => clip_str($fmtList($vasoDays), 390),
            'has_antibiotics' => !empty($abxDays),
            'antibiotics_list' => clip_str($fmtList($abxDays), 490),
            'has_sedoanalgesia' => !empty($sedoDays),
            'sedoanalgesia_list' => clip_str($fmtList($sedoDays), 390),
            'has_mechanical_vent' => $bestVentTier >= 2,
            'ventilation_mode' => $bestVentLabel,
            'indications_count' => $indicationsCount,
            'therapies_summary' => $thSummaryParts ? implode(' | ', $thSummaryParts) : null,
            'primary_diagnosis' => $disDx[0] ?? ($admDx[0] ?? null),
            'admission_diagnoses' => $admDx,
            'discharge_diagnoses' => $disDx,
            'needs_review' => count($reasons) > 0,
            'review_reasons' => $reasons,
            'duplicate_files_skipped' => 0,
            'documents' => array_map(fn($d) => [
                'filename' => $d['filename'],
                'rel_path' => $d['filename'],
                'role' => $d['role'],
                'doc_date' => $d['doc_date'],
                'md5' => $d['md5'],
            ], $parsedDocs),
            'clinical_excerpt' => implode("\n\n", $excerpts),
        ];
    }
}
