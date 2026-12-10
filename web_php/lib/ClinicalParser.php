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
            || str_contains($head, 'NOTA DE DEFUNCION') || str_contains($head, 'PARO Y DEFUNCION')) {
            return 'DEFUNCION';
        }
        if (str_contains($fn, 'INFORME') || str_contains($fn, 'CERTIFICADO') || str_contains($fn, 'CONSENTIMIENTO')
            || str_starts_with($head, 'INFORME') || str_starts_with($head, 'CERTIFICADO')) {
            return 'INFORME';
        }
        if (str_contains($fn, 'ALTA') || str_contains($fn, 'EPICRISIS') || str_contains($fn, 'EGRESO')
            || str_contains($head, 'NOTA DE ALTA') || str_contains($head, 'EVOLUCION Y ALTA')
            || str_contains($head, 'ALTA DE UCI') || str_contains($head, 'ALTA UCI')) {
            return 'ALTA';
        }
        if (str_contains($fn, 'ADMISION') || str_contains($fn, 'ADMI') || str_contains($fn, 'INGRESO')
            || preg_match('/\bAD\b/', $fn)
            || str_contains($head, 'NOTA DE ADMISION') || str_contains($head, 'ADMISION A UCI')) {
            return 'ADMISION';
        }
        return 'EVOLUCION';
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
        $firstLines = implode("\n", array_slice($lines, 0, 4));
        $role = self::classifyRole($filename, $firstLines);

        $fnDate = self::extractDate($filename, $folderYear);
        $txtDate = self::extractDate($firstLines, $folderYear);
        $docDate = $txtDate ?: $fnDate;
        if ($fnDate && $txtDate && $folderYear && $folderMonth) {
            $fnM = (int)substr($fnDate, 5, 2);
            $fnY = (int)substr($fnDate, 0, 4);
            $txM = (int)substr($txtDate, 5, 2);
            $txY = (int)substr($txtDate, 0, 4);
            $fnOk = ($fnY === $folderYear && $fnM === $folderMonth) || ($folderMonth === 1 && $fnY === $folderYear - 1 && $fnM === 12);
            $txOk = ($txY === $folderYear && $txM === $folderMonth) || ($folderMonth === 1 && $txY === $folderYear - 1 && $txM === 12);
            if ($fnOk && !$txOk) {
                $docDate = $fnDate;
            }
        }

        $headBlock = implode(' ', array_slice($lines, 0, 25));
        $name = null;
        $age = null;
        $origin = null;
        $dayOfStay = null;
        $docId = null;

        if (preg_match('/(?:Paciente|Nombre(?:\s+y\s+apellido)?s?)\s*:?\s+([A-ZÁÉÍÓÚÑÜa-záéíóúñü\s]{4,70}?)(?:\s+de\s+(\d{1,3})\s*a[ñn]os|,|\s+cursa|\s+ingresa|\s+con\s+C\.?I\.?)/iu', $headBlock, $mp)) {
            $cand = trim(preg_replace('/\s+/', ' ', $mp[1]) ?? $mp[1], " .:-");
            $candUp = norm_upper($cand);
            if (count(explode(' ', $candUp)) >= 2 && !preg_match('/^(EN|CON|QUE|DEL|CURSA|INGRESA)\b/', $candUp)) {
                $name = $candUp;
            }
            if (!empty($mp[2]) && (int)$mp[2] > 0 && (int)$mp[2] <= 115) {
                $age = (int)$mp[2];
            }
        }
        if ($age === null && preg_match('/\bde\s+(\d{1,3})\s*a[ñn]os\b/iu', $headBlock, $ma) && (int)$ma[1] <= 115) {
            $age = (int)$ma[1];
        }
        if (preg_match('/(?:procedente|ingresa)\s+(?:del?\s+servicio\s+de\s+|desde\s+(?:el\s+servicio\s+de\s+)?|de\s+(?:salas\s+de\s+)?)([A-ZÁÉÍÓÚÑa-záéíóúñ\s]{3,45}?)(?:\s+con\s+los|\s+en\s+|\.|,|$)/iu', $headBlock, $mo)) {
            $origin = trim(preg_replace('/\s+/', ' ', $mo[1]) ?? $mo[1], " .:-");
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
            'is_postoperative' => (bool)preg_match('/\b(postoperatorio|post operatorio|posquirurgico|postquirurgico|quirofano|po inmediato|po mediato|post angioplastia|cirugia cardiaca)\b/', substr($low, 0, 2500)),
            'diagnoses' => $diagnoses,
            'declared_death' => ($role === 'DEFUNCION') || (bool)preg_match('/\b(se declara defuncion|certificado de defuncion|paciente fallece|fallecio|nota de defuncion|parada cardiorrespiratoria irreversible)\b/', $low),
            'declared_alta_solicitada' => (bool)preg_match('/\b(alta solicitada|alta voluntaria|alta a solicitud)\b/', $lowFn . ' ' . $low),
            'declared_alta' => ($role === 'ALTA') || (bool)preg_match('/\b(dada de alta de uci|dado de alta de uci|alta de uci|alta medica|alta hospitalaria)\b/', $low),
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

    private static function extractDiagnoses(array $lines): array
    {
        $diagnoses = [];
        $capturing = false;
        foreach ($lines as $ln) {
            $up = norm_upper($ln);
            if (!$capturing) {
                if (preg_match('/DIAGNOSTICOS?\s*(ACTUALES|DE\s+INGRESO|DE\s+EGRESO|CLINICOS|DEFINITIVOS)?\s*:?$/', $up)
                    || str_contains($up, 'SIGUIENTES DIAGNOSTICOS')
                    || preg_match('/^(?:[IVX]+\s*[\.\-]+\s*)?DIAGNOSTICOS?\b/', $up)) {
                    $capturing = true;
                    if (str_contains($ln, ':')) {
                        $tail = trim(explode(':', $ln, 2)[1]);
                        if (strlen($tail) > 3 && !preg_match('/^(DE|ACTUALES)$/', norm_upper($tail))) {
                            $diagnoses[] = $tail;
                        }
                    }
                }
            } else {
                if (preg_match('/^(?:[IVX]+\s*[\.\-]+\s*)?(?:PROBLEMAS\s+ACTIVOS|PROBLEMAS\s+ESPECIFICOS|LABORATORIO|EXAMENES|GASOMETRIA|ELECTROCARDIOGRAMA|REVISION\s+POR\s+SISTEMAS|PLAN\b|INDICACIONES|CONDUCTA|TRATAMIENTO|MEDICACION|DR\.|DRA\.|EVOLUCION|RESUMEN|INTERCONSULTA)/', $up)) {
                    break;
                }
                if (strlen($ln) > 220 && !preg_match('/^(\d+[\.\)\-]|[•●\-*])/', $ln)) {
                    break;
                }
                $cleaned = trim(preg_replace('/^(?:\d+[\.\)\-\s]+|[•●\-*]+\s*)/u', '', $ln) ?? $ln);
                $cleaned = preg_replace('/\s+/', ' ', $cleaned) ?? $cleaned;
                if (mb_strlen($cleaned, 'UTF-8') >= 3) {
                    $diagnoses[] = $cleaned;
                }
                if (count($diagnoses) >= 15) {
                    break;
                }
            }
        }
        return array_values(array_unique($diagnoses));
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

        $patientName = $folderPatientName;
        foreach (array_merge([$admDoc, $closeDoc], $parsedDocs) as $d) {
            if ($d && !empty($d['patient_name'])) {
                $patientName = $d['patient_name'];
                break;
            }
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
        if (!$disDx) {
            foreach (array_reverse($parsedDocs) as $d) {
                if ($d['diagnoses']) { $disDx = $d['diagnoses']; break; }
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

        return [
            'episode_key' => $episodeKey,
            'year' => $admDate ? (int)substr($admDate, 0, 4) : $year,
            'month' => $admDate ? (int)substr($admDate, 5, 2) : $month,
            'folder_paths' => [$episodeKey],
            'patient_name' => $patientName,
            'patient_name_folder' => $folderPatientName,
            'document_id' => $docId,
            'age_years' => $age,
            'sex' => $sex,
            'origin_service' => $origin,
            'is_postoperative' => (bool)array_filter($parsedDocs, fn($d) => $d['is_postoperative']),
            'admission_date' => $admDate,
            'discharge_date' => $disDate,
            'los_days' => $los,
            'stay_status' => $stayStatus,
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
