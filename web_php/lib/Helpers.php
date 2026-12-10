<?php
/**
 * Utilidades comunes: sanitización, normalización ASCII/fonética, fechas y mensajes flash.
 */

function h(?string $val): string
{
    return htmlspecialchars((string)$val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function strip_accents_utf8(string $text): string
{
    $map = [
        'Á'=>'A','É'=>'E','Í'=>'I','Ó'=>'O','Ú'=>'U','Ü'=>'U','Ñ'=>'N',
        'á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ü'=>'u','ñ'=>'n',
        'À'=>'A','È'=>'E','Ì'=>'I','Ò'=>'O','Ù'=>'U',
        'à'=>'a','è'=>'e','ì'=>'i','ò'=>'o','ù'=>'u',
    ];
    return strtr($text, $map);
}

function norm_upper(string $text): string
{
    $s = mb_strtoupper(strip_accents_utf8($text), 'UTF-8');
    $s = preg_replace('/\s+/', ' ', $s) ?? $s;
    return trim($s);
}

function norm_lower(string $text): string
{
    $s = mb_strtolower(strip_accents_utf8($text), 'UTF-8');
    $s = preg_replace('/\s+/', ' ', $s) ?? $s;
    return trim($s);
}

function clean_folder_patient_name(string $folderName): string
{
    $s = norm_upper($folderName);
    $s = preg_replace('/^\d+[\.\-\s_]+/', '', $s) ?? $s;
    $s = preg_replace('/\s*-\s*COPIA(\s*\(\d+\))?$/', '', $s) ?? $s;
    $s = preg_replace('/\b(ALTA|ALTAS|UCI|UTI|DEFUNCION|DEFUNCIONES)\b/', ' ', $s) ?? $s;
    $s = preg_replace('/\d{1,2}[.\/-]\d{1,2}[.\/-]\d{2,4}/', ' ', $s) ?? $s;
    $s = preg_replace('/[^A-Z\s]/', ' ', $s) ?? $s;
    $s = preg_replace('/\s+/', ' ', $s) ?? $s;
    return trim($s);
}

function phonetic_tokens(string $name): array
{
    $stop = ['DE', 'DEL', 'LA', 'LAS', 'LOS', 'Y', 'E', 'SAN', 'SANTA'];
    $s = norm_upper($name);
    $s = preg_replace('/[^A-Z\s]/', ' ', $s) ?? $s;
    $parts = preg_split('/\s+/', trim($s)) ?: [];
    $tokens = [];
    foreach ($parts as $tok) {
        if (strlen($tok) <= 1 || in_array($tok, $stop, true)) {
            continue;
        }
        $t = preg_replace('/QU/', 'K', $tok) ?? $tok;
        $t = preg_replace('/[CKQ]+/', 'K', $t) ?? $t;
        $t = preg_replace('/[SZ]+/', 'S', $t) ?? $t;
        $t = preg_replace('/[VB]+/', 'B', $t) ?? $t;
        $t = preg_replace('/[YI]+/', 'I', $t) ?? $t;
        $t = str_replace('H', '', $t);
        if ($t !== '') {
            $tokens[$t] = true;
        }
    }
    $list = array_keys($tokens);
    sort($list);
    return $list;
}

function phonetic_key(string $name): string
{
    return implode(' ', phonetic_tokens($name));
}

function set_flash(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function consume_flashes(): array
{
    $list = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $list;
}

function month_name_es(?int $m): string
{
    $names = [
        1=>'Enero',2=>'Febrero',3=>'Marzo',4=>'Abril',5=>'Mayo',6=>'Junio',
        7=>'Julio',8=>'Agosto',9=>'Septiembre',10=>'Octubre',11=>'Noviembre',12=>'Diciembre'
    ];
    return $m && isset($names[$m]) ? $names[$m] : 'Sin mes';
}

function stay_status_badge(string $status): array
{
    return match ($status) {
        'ALTA_UCI' => ['Alta UCI', 'badge-green'],
        'ALTA_SOLICITADA' => ['Alta Solicitada', 'badge-blue'],
        'DEFUNCION' => ['Defunción', 'badge-red'],
        'TRASLADO' => ['Traslado', 'badge-purple'],
        'INTERNADO_EN_CURSO' => ['En curso', 'badge-amber'],
        default => ['Sin Nota Alta', 'badge-amber'],
    };
}

function clip_str(?string $val, int $maxLen): ?string
{
    if ($val === null) {
        return null;
    }
    $s = trim($val);
    if ($s === '') {
        return null;
    }
    return mb_strlen($s, 'UTF-8') > $maxLen ? mb_substr($s, 0, $maxLen, 'UTF-8') : $s;
}

function normalize_db_date(mixed $val): ?string
{
    if (!is_string($val)) {
        return null;
    }
    $s = trim($val);
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m)) {
        return null;
    }
    return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? $s : null;
}

function normalize_sex(mixed $val): string
{
    $s = strtoupper(trim((string)$val));
    return in_array($s, ['M', 'F', 'UNKNOWN'], true) ? $s : 'UNKNOWN';
}

function normalize_stay_status(mixed $val): string
{
    $s = strtoupper(trim((string)$val));
    $allowed = ['ALTA_UCI', 'ALTA_SOLICITADA', 'DEFUNCION', 'TRASLADO', 'INTERNADO_EN_CURSO', 'SIN_NOTA_ALTA'];
    return in_array($s, $allowed, true) ? $s : 'SIN_NOTA_ALTA';
}

function normalize_dx_stat_label(?string $rawDx): ?string
{
    if ($rawDx === null) {
        return null;
    }
    $clean = rtrim(norm_upper($rawDx), " .:,;-\t\n\r");
    if ($clean === '' || mb_strlen($clean, 'UTF-8') < 3) {
        return null;
    }
    if (preg_match('/^([IVX]+[\.\-\s]*)?(MOTIVO DE INTERNACION|MOTIVO DE CONSULTA|ESTADO INICIAL AL INGRESO|ENFERMEDAD ACTUAL|ANTECEDENTES(\s+(PATOLOGICOS|QUIRURGICOS|ALERGICOS|FAMILIARES))?|DIAGNOSTICO\(?S\)?(\s+(DE|AL)\s+(INGRESO|EGRESO|ADMISION|ALTA|UTI|UCI).*)?)(\s+(EN|A|DE)\s+(UTI|UCI))?$/', $clean)) {
        return null;
    }
    if (preg_match('/^(DIAS DE INTERNACION|SERVICIO QUE REALIZARA SEGUIMIENTO|FECHA DE (INGRESO|EGRESO|ALTA|DEFUNCION)|CONDICION DE EGRESO|SERVICIO DE PROCEDENCIA)\b/', $clean)) {
        return null;
    }
    if (preg_match('/^(NINGUNO|NINGUNA|NO REFIERE|SIN ANTECEDENTES|(PO|P\.?\s*O\.?|POSTOPERATORIO|POSOPERADO)\s+(INMEDIATO|MEDIATO|TARDIO|ALEJADO)?\s*DE?)$/', $clean)) {
        return null;
    }

    // Quitar prefijo PO / Postoperatorio para agrupar por la patología/cirugía principal
    $s = preg_replace('/^(P\.?\s*O\.?|POSTOPERATORIO|POSOPERADO)\s+(INMEDIATO|MEDIATO|TARDIO|ALEJADO)?\s*(DE\s+)?/u', '', $clean) ?? $clean;
    $s = trim($s, " .:,;-\t\n\r¿?");
    if ($s === '' || mb_strlen($s, 'UTF-8') < 3) {
        return null;
    }

    // Agrupación de patologías principales (unifica leve/moderado/grave/estadios/scores)
    $umbrellas = [
        '/\b(TRAUMATISMO\s+(CRANEO\s*ENCEFALICO|ENCEFALO\s*CRANEANO)|TCE)\b/' => 'TRAUMATISMO CRANEOENCEFALICO',
        '/\bHIPERTENSION\s+ARTERIAL(\s+SISTEMICA)?\b/' => 'HIPERTENSION ARTERIAL',
        '/\bCETOACIDOSIS\s+DIABETICA\b/' => 'CETOACIDOSIS DIABETICA',
        '/\bDIABETES\s+MELLITUS\s+TIPO\s*(1|I)\b/' => 'DIABETES MELLITUS TIPO 1',
        '/\bDIABETES\s+MELLITUS\s+TIPO\s*(2|II)\b/' => 'DIABETES MELLITUS TIPO 2',
        '/\bDIABETES\s+MELLITUS\b/' => 'DIABETES MELLITUS',
        '/\bINJURIA\s+RENAL\s+AGUDA\b/' => 'INJURIA RENAL AGUDA',
        '/\bENFERMEDAD\s+RENAL\s+CRONICA\b/' => 'ENFERMEDAD RENAL CRONICA',
        '/\bINSUFICIENCIA\s+CARDIACA\b/' => 'INSUFICIENCIA CARDIACA',
        '/\b(FIBRILACION\s+AURICULAR|FA\s+DE\s+(ALTA|ADECUADA|BAJA)\s+RESPUESTA)\b/' => 'FIBRILACION AURICULAR',
        '/\bANEMIA\b/' => 'ANEMIA',
        '/\bTROMBOCITOPENIA\b/' => 'TROMBOCITOPENIA',
        '/\bSINDROME\s+DE\s+DISTRES+S?\s+RESPIRATORIO(\s+AGUDO)?\b/' => 'SINDROME DE DISTRES RESPIRATORIO AGUDO',
        '/\bINSUFICIENCIA\s+RESPIRATORIA\s+AGUDA\b/' => 'INSUFICIENCIA RESPIRATORIA AGUDA',
        '/\bINSUFICIENCIA\s+RESPIRATORIA\s+CRONICA\b/' => 'INSUFICIENCIA RESPIRATORIA CRONICA',
        '/\b(SHOCK|CHOQUE)\s+SEPTICO\b/' => 'SHOCK SEPTICO',
        '/\b(SHOCK|CHOQUE)\s+HIPOVOLEMICO\b/' => 'SHOCK HIPOVOLEMICO',
        '/\b(SHOCK|CHOQUE)\s+CARDIOGENICO\b/' => 'SHOCK CARDIOGENICO',
        '/\b(INFARTO\s+AGUDO\s+DE\s+MIOCARDIO|IAMCEST|IAMSEST)\b/' => 'INFARTO AGUDO DE MIOCARDIO',
        '/\b((REEMPLAZO|CAMBIO)\s+(DE\s+)?VALVULA\s+AORTICA|REEMPLAZO\s+VALVULAR\s+AORTICO)\b/' => 'REEMPLAZO DE VALVULA AORTICA',
        '/\b((REEMPLAZO|CAMBIO)\s+(DE\s+)?VALVULA\s+MITRAL|REEMPLAZO\s+(VALVULAR\s+)?MITRAL)\b/' => 'REEMPLAZO DE VALVULA MITRAL',
        '/\bESTENOSIS\s+AORTICA\b/' => 'ESTENOSIS AORTICA',
        '/\bHEMATOMA\s+SUBDURAL\b/' => 'HEMATOMA SUBDURAL',
        '/\bHEMATOMA\s+EPIDURAL\b/' => 'HEMATOMA EPIDURAL',
        '/\bHEMORRAGIA\s+SUBARACNOIDEA\b/' => 'HEMORRAGIA SUBARACNOIDEA',
        '/\b(ACV|EVENTO\s+CEREBROVASCULAR|ACCIDENTE\s+CEREBROVASCULAR|ECV)\s+HEMORRAGICO\b/' => 'ACV HEMORRAGICO',
        '/\b(ACV|EVENTO\s+CEREBROVASCULAR|ACCIDENTE\s+CEREBROVASCULAR|ECV)\s+I[SZ]QUEMICO\b/' => 'ACV ISQUEMICO',
        '/\bPANCREATITIS\s+AGUDA\b/' => 'PANCREATITIS AGUDA',
        '/\bOBESIDAD\b/' => 'OBESIDAD',
    ];
    foreach ($umbrellas as $rx => $target) {
        if (preg_match($rx, $s)) {
            return $target;
        }
    }

    // Limpieza genérica de severidad, escalas y estado de control para otras patologías
    $s = preg_replace('/\bMORTALIDAD\b.*$/u', '', $s) ?? $s;
    $s = preg_replace('/\b(SCORE\s+SOFA|ESCALA\s+DE\s+NIHSS|BISAP|RAM?SON|PAFI|FISHER|PSI\s+RIESGO)\b.*$/u', '', $s) ?? $s;
    $s = preg_replace('/\b(KDIGO|NYHA|CF|CLASE\s+FUNCIONAL|CLASE|ESTADIO|GRADO)\s*[0-9IVX]+\b/u', '', $s) ?? $s;
    $s = preg_replace('/\b(LEVE|MODERAD[OA]|GRAVE|SEVER[OA]|NO CONTROLAD[OA]|MAL CONTROLAD[OA]|CONTROLAD[OA]|DESCOMPENSAD[OA]|COMPENSAD[OA]|RESUELT[OA]|EN TRATAMIENTO)\b/u', '', $s) ?? $s;
    $s = preg_replace('/\s+/u', ' ', trim($s, " .:,;-\t\n\r¿?")) ?? $s;
    return $s !== '' && mb_strlen($s, 'UTF-8') >= 3 ? $s : null;
}

function compute_episode_los_days(?string $admDate, ?string $disDate, mixed $storedLos = null): ?int
{
    $adm = normalize_db_date($admDate);
    $dis = normalize_db_date($disDate);
    if ($adm !== null && $dis !== null) {
        $d1 = DateTimeImmutable::createFromFormat('!Y-m-d', $adm);
        $d2 = DateTimeImmutable::createFromFormat('!Y-m-d', $dis);
        if ($d1 && $d2 && $d2 >= $d1) {
            return max(1, (int)$d1->diff($d2)->days);
        }
        return null;
    }
    if ($storedLos !== null && $storedLos !== '') {
        $n = (int)$storedLos;
        return $n >= 0 ? max(1, $n) : null;
    }
    return null;
}
