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
    // Filtrar encabezados, antecedentes y líneas administrativas que no son diagnósticos
    if (preg_match('/^(?:[IVX\d]+[\.\-\)\s]*)?(?:MOTIVO DE INTERNACION|MOTIVO DE INGRESO|MOTIVO DE CONSULTA|ESTADO INICIAL AL INGRESO|ENFERMEDAD ACTUAL|FUENTE DE LA HISTORIA|NIEGA ANTECEDENTES|ANTECEDENTES?\b|DIAGNOSTIC[OA]\(?S?\)?(?:\s+(?:DE|AL|UTI|UCI).*)?|IMPRESION DIAGNOSTICA)/', $clean)) {
        return null;
    }
    if (preg_match('/^(DIAS DE INTERNACION|SERVICIO QUE REALIZARA SEGUIMIENTO|FECHA DE (INGRESO|EGRESO|ALTA|DEFUNCION)|CONDICION DE EGRESO|SERVICIO DE PROCEDENCIA|IMPLANTES DENTALES)\b/', $clean)) {
        return null;
    }
    if (preg_match('/^(NINGUNO|NINGUNA|NO REFIERE|SIN ANTECEDENTES|(PO|P\.?\s*O\.?|POSTOPERATORIO|POSOPERADO|POST\s+OPER(?:ATORIO|TORIO|ADO))\s+(INMEDIATO|MEDIATO|TARDIO|ALEJADO)?\s*(?:TIPO\s+)?DE?)$/', $clean)) {
        return null;
    }

    // Quitar prefijo PO / Postoperatorio (incluyendo PO.MEDIATO sin espacio y variantes ortográficas)
    $s = preg_replace('/^(?:P\.?\s*O\.?[\s.:-]*|POSTOPERATORIO\b[\s.:-]*|POSOPERAT[OI]RIO\b[\s.:-]*|POSOPERADO\b[\s.:-]*|POST\s*OPER(?:ATORIO|TORIO|ADO)\b[\s.:]*)(?:(?:INMEDIAT[OA]|MEDIAT[OA]|TARDIO|ALEJADO)\b[\s.:-]*)?(?:TIPO\b\s*)?(?:DE\b\s+)?/u', '', $clean) ?? $clean;
    $s = preg_replace('/\bHIPOFISIARIO\b/u', 'HIPOFISARIO', $s) ?? $s;
    $s = preg_replace('/\s+(?:POR|SECUNDARIO\s+A|DE|A|MAS)$/u', '', trim($s, " .:,;-\t\n\r¿?")) ?? $s;
    $s = trim($s, " .:,;-\t\n\r¿?");
    if ($s === '' || mb_strlen($s, 'UTF-8') < 3) {
        return null;
    }

    // Agrupación de patologías principales y sinónimos clínicos
    $umbrellas = [
        '/\b(TRAUMATISMO\s+(CRANEO\s*ENCEFALICO|ENCEFALO\s*CRANEANO)|TCE|TEC)\b/' => 'TRAUMATISMO CRANEOENCEFALICO',
        '/\b(TUMOR\s+(?:HIPOFISARIO|SELAR)|MACROADENOMA\s+DE\s+HIPOFISIS|RESECCION\s+ENDOSCOPICA\s+(?:DE\s+)?TUMOR\s+(?:HIPOFISARIO|SELAR)|RESECCION\s+ENDOSCOPICA\s+TRANSESFENOIDAL\s+DE\s+TUMOR\s+(?:HIPOFISARIO|SELAR))\b/' => 'TUMOR HIPOFISARIO / SELAR',
        '/\b(REVASCULARIZACION\s+MIOCARDICA|REVACULARIZACION\s+MIOCARDICA|BY\s*PASS\s+AORTO\s*CORONARIO|BYPASS\s+CORONARIO|PUENTE(?:S)?\s+(?:ARTERIAL|VENOSO|AORTO\s*CORONARIO)|ARTERIA\s+MAMARIA\s+INTERNA.*(?:DESCENDENTE|CORONARIA|VENA\s+SAFENA)|PUENTE\s+VENOSO\s+SECUENCIAL)\b/' => 'REVASCULARIZACION MIOCARDICA / BYPASS CORONARIO',
        '/\b((REEMPLAZO|RECAMBIO|CAMBIO)\s+(?:DE\s+)?(?:VALVULA|VALVULAR)\s+AORTIC[OA]|REEMPLAZO\s+VALVULAR\s+AORTICO|PROTESIS\s+.*AORTIC[OA])\b/' => 'REEMPLAZO DE VALVULA AORTICA',
        '/\b((REEMPLAZO|RECAMBIO|CAMBIO)\s+(?:DE\s+)?(?:VALVULA|VALVULAR)\s+MITRAL|REEMPLAZO\s+(?:VALVULAR\s+)?MITRAL|PROTESIS\s+.*MITRAL)\b/' => 'REEMPLAZO DE VALVULA MITRAL',
        '/\b(PLASTIA\s+(?:VALVULAR\s+)?TRICUSPIDE[AO]?|PLASTIA\s+MITRAL|PLASTIA\s+VALVULAR)\b/' => 'PLASTIA VALVULAR',
        '/\b((REEMPLAZO|RECAMBIO|CAMBIO)\s+VALVULAR)\b/' => 'REEMPLAZO VALVULAR',
        '/\bESTENOSIS\s+(?:DE\s+VALVULA\s+|VALVULAR\s+)?AORTICA\b/' => 'ESTENOSIS AORTICA',
        '/\bINSUFICIENCIA\s+(?:DE\s+VALVULA\s+|VALVULAR\s+)?MITRAL\b/' => 'INSUFICIENCIA MITRAL',
        '/\b(ABDOMEN\s+AGUDO(\s+QUIRURGICO)?|PERFORACION\s+(DE\s+VISCERA\s+HUECA|INTESTINAL))\b/' => 'ABDOMEN AGUDO QUIRURGICO',
        '/\bCELULITIS\s+CERVICAL\b/' => 'CELULITIS CERVICAL',
        '/\bBACTERIEMIA\b/' => 'BACTERIEMIA',
        '/\b(CANDIDIASIS\s+ORAL|MUGUET(\s+ORAL)?)\b/' => 'CANDIDIASIS ORAL',
        '/\bCANDIDIASIS\b/' => 'CANDIDIASIS',
        '/\bBACTERIURIA\s+ASINTOMATICA\b/' => 'BACTERIURIA ASINTOMATICA',
        '/\bARTROSIS\b/' => 'ARTROSIS',
        '/\bENFERMEDAD\s+DE\s+CHAGAS\b/' => 'ENFERMEDAD DE CHAGAS',
        '/\b(NEUMONIA\s+(?:INTRAHOSPITALARIA|NOSOCOMIAL|ASOCIADA\s+AL?\s+(?:VENTILADOR|ATENCION)))\b/' => 'NEUMONIA INTRAHOSPITALARIA / NOSOCOMIAL',
        '/\b(NEUMONITIS|NEUMONIA)\s+POR\s+BRONCOASPIRACION\b/' => 'NEUMONITIS POR BRONCOASPIRACION',
        '/\bNEUMONIA\s+ADQUIRIDA\s+EN\s+LA\s+COMUNIDAD\b/' => 'NEUMONIA ADQUIRIDA EN LA COMUNIDAD',
        '/\bHIPERTENSION\s+ARTERIAL(\s+SISTEMICA)?\b/' => 'HIPERTENSION ARTERIAL',
        '/\bCETOACIDOSIS\s+DIABETICA\b/' => 'CETOACIDOSIS DIABETICA',
        '/\bDIABETES\s+MELLITUS\s+TIPO\s*(1|I)\b/' => 'DIABETES MELLITUS TIPO 1',
        '/\bDIABETES\s+MELLITUS\s+TIPO\s*(2|II)\b/' => 'DIABETES MELLITUS TIPO 2',
        '/\bDIABETES\s+MELLITUS\b/' => 'DIABETES MELLITUS',
        '/\b(INJURIA|LESION)\s+RENAL\s+AGUDA\b/' => 'INJURIA RENAL AGUDA',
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
        '/\b(SHOCK|CHOQUE)\s+MIXTO\b/' => 'SHOCK MIXTO',
        '/\b((SHOCK|CHOQUE|SINDROME)\s+VASOPLEJICO|(SHOCK|CHOQUE)\s+DISTRIBUTIVO)\b/' => 'SHOCK DISTRIBUTIVO / VASOPLEJICO',
        '/\b(INFARTO\s+AGUDO\s+DE\s+MIOCARDIO|IAMCEST|IAMSEST)\b/' => 'INFARTO AGUDO DE MIOCARDIO',
        '/\bHEMATOMA\s+SUBDURAL\b/' => 'HEMATOMA SUBDURAL',
        '/\bHEMATOMA\s+EPIDURAL\b/' => 'HEMATOMA EPIDURAL',
        '/\bHEMORRAGIA\s+SUBARACNOIDEA\b/' => 'HEMORRAGIA SUBARACNOIDEA',
        '/\b(ACV|EVENTO\s+CEREBROVASCULAR|ACCIDENTE\s+CEREBROVASCULAR|ECV)\s+HEMORRAGICO\b/' => 'ACV HEMORRAGICO',
        '/\b(ACV|EVENTO\s+CEREBROVASCULAR|ACCIDENTE\s+CEREBROVASCULAR|ECV)\s+I[SZ]QUEMICO\b/' => 'ACV ISQUEMICO',
        '/\bPANCREATITIS\s+AGUDA\b/' => 'PANCREATITIS AGUDA',
        '/\bOBESIDAD\b/' => 'OBESIDAD',
        '/\bACIDOSIS\b/' => 'ACIDOSIS',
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

function is_secondary_dx(string $dxNorm): bool
{
    return (bool)preg_match('/^(ARTROSIS|ENFERMEDAD DE CHAGAS|BACTERIURIA ASINTOMATICA|ANEMIA|TROMBOCITOPENIA|BICITOPENIA|POLIGLOBULIA|ACIDOSIS|ALCALOSIS|TRASTORNO HIDROELECTROLITICO|TRASTORNO ACIDO BASE|HIPOTIROIDISMO|OBESIDAD|SOBREPESO|DISLIPIDEMIA|OSTEOPOROSIS|GASTRITIS|GLAUCOMA|HIPERPLASIA PROSTATICA|PREDIABETES|DESNUTRICION|ARTRITIS REUMATOIDE|PORTADORA DE MARCAPASO|PACIENTE ANTICOAGULADO|FEVI |PRESBICIA|HIPOACUSIA|SINUSITIS)/', $dxNorm);
}

function dx_priority_rank(string $dxNorm): int
{
    $rules = [
        10 => '/\b(REVASCULARIZACION|BYPASS|REEMPLAZO|PLASTIA VALVULAR|CIRUGIA CARDIACA|VALVULAR COMBINAD|DISECCION AORTICA|CIERRE DE COMUNICACION|FALLOT)\b/',
        15 => '/\b(SHOCK|CHOQUE|PARO CARDIORRESPIRATORIO)\b/',
        20 => '/\b(ABDOMEN AGUDO|PERFORACION|PERITONITIS|ISQUEMIA MESENTERICA|INFARTO AGUDO DE MIOCARDIO|TROMBOEMBOLISMO PULMONAR|EDEMA AGUDO DE PULMON)\b/',
        25 => '/\b(ACV|HEMORRAGIA SUBARACNOIDEA|HEMORRAGIA INTRAPARENQUIMATOSA|HEMATOMA SUBDURAL|HEMATOMA EPIDURAL|TRAUMATISMO CRANEOENCEFALICO|POLITRAUMATISMO|CRANEOTOMIA|TUMOR CEREBRAL|DISTRES RESPIRATORIO|INSUFICIENCIA RESPIRATORIA AGUDA)\b/',
        30 => '/\b(CELULITIS|SEPSIS|NEUMONIA|NEUMONITIS|COLANGITIS|MENINGITIS|PANCREATITIS|HEMORRAGIA DIGESTIVA)\b/',
        35 => '/\b(BACTERIEMIA|PIELONEFRITIS|INJURIA RENAL AGUDA)\b/',
        40 => '/\b(CETOACIDOSIS DIABETICA|ESTADO HIPEROSMOLAR|CRISIS HIPERTENSIVA|PREECLAMPSIA|ECLAMPSIA)\b/',
        50 => '/\b(INSUFICIENCIA CARDIACA|FIBRILACION AURICULAR|ESTENOSIS AORTICA|INSUFICIENCIA MITRAL|INSUFICIENCIA TRICUSPIDE|CARDIOPATIA ISQUEMICA|EPOC|ASMA)\b/',
        60 => '/\b(CANDIDIASIS|INFECCION URINARIA)\b/',
        70 => '/\b(ENFERMEDAD RENAL CRONICA|INSUFICIENCIA RESPIRATORIA CRONICA|HIPERTENSION ARTERIAL|DIABETES MELLITUS)\b/',
        85 => '/\b(ANEMIA|TROMBOCITOPENIA|BICITOPENIA|POLIGLOBULIA)\b/',
        90 => '/\b(ACIDOSIS|ALCALOSIS|TRASTORNO HIDROELECTROLITICO|TRASTORNO ACIDO BASE)\b/',
        95 => '/\b(ARTROSIS|CHAGAS|BACTERIURIA ASINTOMATICA|HIPOTIROIDISMO|OBESIDAD|SOBREPESO|DISLIPIDEMIA|OSTEOPOROSIS|GASTRITIS|GLAUCOMA|HIPERPLASIA|PREDIABETES|DESNUTRICION|ARTRITIS|MARCAPASO|ANTICOAGULADO)\b/',
    ];
    foreach ($rules as $rank => $rx) {
        if (preg_match($rx, $dxNorm)) {
            return $rank;
        }
    }
    return is_secondary_dx($dxNorm) ? 92 : 45;
}

function expand_search_synonyms(string $query): array
{
    $q = norm_lower($query);
    if ($q === '') {
        return ['raw_query' => '', 'terms' => [], 'include_postop' => false, 'mode' => 'none'];
    }
    $terms = [$q];
    $includePostop = false;
    $mode = 'generic';

    if (preg_match('/^(po|p\.?o\.?|posoperatorio|postoperatorio|post\s*operatorio|posoperado|post\s*operado|post\s*opertorio|postquirurgico|posquirurgico|post)$/', $q)) {
        $includePostop = true;
        $mode = 'postop';
        $terms = array_merge($terms, ['postoperatorio', 'post operatorio', 'posoperatorio', 'post opertorio', 'posoperado', 'post operado', 'po inmediato', 'po mediato', 'p.o.', 'postquirurgico', 'posquirurgico']);
    }
    if (preg_match('/(revascul|revacul|bypass|by\s*pass|aortocoronario|puente|mamaria|safena)/', $q)) {
        $mode = 'cabg';
        $terms = array_merge($terms, ['revascularizacion', 'revacularizacion', 'bypass', 'by pass', 'aortocoronario', 'aorto coronario', 'puente', 'mamaria', 'safena', 'lima a iva']);
    }
    if (preg_match('/(reemplazo\s*valvular|reemplazos\s*valvulares|cambio\s*valvular|recambio\s*valvular|protesis\s*valvular)/', $q)) {
        $mode = 'valve';
        $terms = array_merge($terms, ['reemplazo valvular', 'reemplazo de valvula', 'recambio valvular', 'recambio de valvula', 'cambio valvular', 'protesis valvular', 'protesis mecanica', 'protesis biologica', 'valvula aortica', 'valvula mitral', 'plastia tricuspide', 'plastia mitral']);
    }
    if (preg_match('/\b(shock|choque|vasoplejic[oa]?|vasoplejia)\b/', $q)) {
        if ($mode === 'generic') {
            $mode = 'shock';
        }
        $terms = array_merge($terms, ['shock', 'choque']);
    }
    if (preg_match('/(candidiasis|muguet|candida)/', $q)) {
        $terms = array_merge($terms, ['candidiasis', 'muguet', 'candida']);
    }
    if (preg_match('/(intrahospitalaria|nosocomial|broncoaspiracion|neumonitis)/', $q)) {
        $terms = array_merge($terms, ['neumonia intrahospitalaria', 'neumonia nosocomial', 'asociada al ventilador', 'broncoaspiracion', 'neumonitis']);
    }
    return [
        'raw_query' => $q,
        'terms' => array_values(array_unique($terms)),
        'include_postop' => $includePostop,
        'mode' => $mode,
    ];
}

function strip_negated_shock_phrases(string $low): string
{
    return (string)preg_replace(
        '/\b(?:sin(?:\s+(?:datos|signos|evidencia|requerimiento|criterios)\s+de)?|niega|descarta(?:do|r)?|no\s+(?:presenta|cursa\s+con|hay)|libre\s+de)\s+(?:estado\s+de\s+)?(?:shock|choque)(?:\s+(?:cardiogenic[oa]|septic[oa]|hipovolemic[oa]|hemorragic[oa]|distributiv[oa]|vasoplejic[oa]|anafilactic[oa]|neurogenic[oa]|obstructiv[oa]|mixt[oa]))?\b/u',
        ' ',
        $low
    );
}

function classify_shock_hierarchy(string $text): array
{
    $low = strip_negated_shock_phrases(norm_lower($text));
    $hasClinicalShock = (bool)preg_match(
        '/\bshock\b|\bestado\s+de\s+choque\b|\bchoque\s+(?:septic[oa]|cardiogenic[oa]|hipovolemic[oa]|hemorragic[oa]|distributiv[oa]|vasoplejic[oa]|anafilactic[oa]|neurogenic[oa]|obstructiv[oa]|mixt[oa])\b|\b(?:sindrome\s+)?vasoplejic[oa]\b/',
        $low
    );
    if (!$hasClinicalShock) {
        return ['matched' => false, 'main' => [], 'distributivo_subs' => [], 'is_mixto' => false, 'unspecified' => false];
    }

    $main = [];
    $distSubs = [];

    if (preg_match('/(?:shock|choque)[^.;\n]{0,45}\bcardiogenic[oa]\b|\bcardiogenic[oa]\b[^.;\n]{0,20}(?:shock|choque)/', $low)) {
        $main['Shock Cardiogénico'] = true;
    }
    if (preg_match('/(?:shock|choque)[^.;\n]{0,45}\bhipovolemic[oa]\b|(?:shock|choque)[^.;\n]{0,30}\bhemorragic[oa]\b|\bhemorragic[oa]\b[^.;\n]{0,20}(?:shock|choque)/', $low)) {
        $main['Shock Hipovolémico'] = true;
    }

    if (preg_match('/(?:shock|choque)[^.;\n]{0,45}\bseptic[oa]\b/', $low)) {
        $distSubs['Shock Séptico'] = true;
    }
    if (preg_match('/(?:shock|choque)[^.;\n]{0,45}\bvasoplejic[oa]\b|\b(?:sindrome\s+)?vasoplejic[oa]\b/', $low)) {
        $distSubs['Shock Vasopléjico'] = true;
    }
    if (preg_match('/(?:shock|choque)[^.;\n]{0,45}\banafilactic[oa]\b/', $low)) {
        $distSubs['Shock Anafiláctico'] = true;
    }
    if (preg_match('/(?:shock|choque)[^.;\n]{0,45}\bneurogenic[oa]\b/', $low)) {
        $distSubs['Shock Neurogénico'] = true;
    }

    $explicitDistributive = (bool)preg_match('/(?:shock|choque)[^.;\n]{0,45}\bdistributiv[oa]\b/', $low);
    if ($distSubs || $explicitDistributive) {
        $main['Shock Distributivo'] = true;
        if (!$distSubs && $explicitDistributive) {
            $distSubs['Distributivo (Otro / No esp.)'] = true;
        }
    }

    if (preg_match('/(?:shock|choque)[^.;\n]{0,45}\bobstructiv[oa]\b/', $low)) {
        $main['Shock Obstructivo'] = true;
    }

    $isMixto = (bool)preg_match('/(?:shock|choque)[^.;\n]{0,30}\bmixt[oa]\b/', $low);
    $unspecified = false;
    if (!$main) {
        $unspecified = true;
        $main[$isMixto ? 'Shock Mixto (Sin subtipo)' : 'Shock (No especificado)'] = true;
    }

    return [
        'matched' => true,
        'main' => array_keys($main),
        'distributivo_subs' => array_keys($distSubs),
        'is_mixto' => $isMixto,
        'unspecified' => $unspecified,
    ];
}

function classify_shock_types(string $text): array
{
    $h = classify_shock_hierarchy($text);
    if (!$h['matched']) {
        return [];
    }
    $out = [];
    foreach ($h['main'] as $m) {
        if ($m === 'Shock Distributivo') {
            foreach ($h['distributivo_subs'] as $sub) {
                $out[] = $sub;
            }
        } else {
            $out[] = $m;
        }
    }
    return $out;
}

function therapy_filter_options(): array
{
    return [
        'vasoactives' => 'Con Vasoactivos',
        'antibiotics' => 'Con Antibióticos',
        'sedoanalgesia' => 'Con Sedoanalgesia',
        'vent_any' => 'Con Ventilación Mecánica (VMI / VMNI / CNAF)',
        'vent_vmi' => 'Ventilación Mecánica Invasiva (VMI)',
        'vent_vmni' => 'VMNI / CPAP / BiPAP',
        'vent_cnaf' => 'Cánula Nasal Alto Flujo (CNAF)',
    ];
}

function origin_service_options(): array
{
    return [
        'Salas de Internación',
        'Emergencias',
        'Quirófano',
        'Angiografía / Hemodinamia',
        'Otra Institución',
    ];
}

function normalize_origin_service(?string $raw): string
{
    $low = norm_lower((string)$raw);
    if ($low === '') {
        return 'Otro / No especificado';
    }
    if (preg_match('/\b(angiograf|hemodinamia|cateterismo|angioplastia|sala\s+de\s+hemodinamia)\b/', $low)) {
        return 'Angiografía / Hemodinamia';
    }
    if (preg_match('/\b(quirofano|centro\s+quirurgico|sala\s+de\s+operaciones|anestesiologia|recuperacion|postquirurgic|posquirurgic|cirugia\s+cardiovascular|cirugia\s+cardiaca|postoperad)\b/', $low)) {
        return 'Quirófano';
    }
    if (preg_match('/\b(emergencia|emergencias|urgencia|urgencias|guardia|shock\s+room)\b/', $low)) {
        return 'Emergencias';
    }
    if (preg_match('/\b(otro\s+(?:hospital|centro|establecimiento)|otra\s+institucion|derivad[oa]\s+de|referid[oa]\s+de|transferid[oa]\s+de|clinica\b|hospital\b|caja\s+(?:nacional|bancaria|petrolera|cns|cordes|cossmil)|cns\b|seguro\s+social)\b/', $low)) {
        return 'Otra Institución';
    }
    if (preg_match('/\b(piso|sala|internacion|hospitalizacion|planta|medicina\s+interna|cirugia|cardiologia|neurocirugia|traumatologia|nefrologia|pabellon|cuidados\s+intermedios|ucim)\b/', $low)) {
        return 'Salas de Internación';
    }
    return 'Otro / No especificado';
}

function clinical_text_matches_kw(string $rawText, array $kwInfo): bool
{
    $terms = $kwInfo['terms'] ?? [];
    if (!$terms) {
        return false;
    }
    $low = norm_lower($rawText);
    $mode = (string)($kwInfo['mode'] ?? 'generic');
    $rawQuery = (string)($kwInfo['raw_query'] ?? '');

    if ($mode === 'shock') {
        $low = strip_negated_shock_phrases($low);
        if (preg_match('/^(shock|choque)$/', $rawQuery)) {
            return (bool)preg_match(
                '/\bshock\b|\bestado\s+de\s+choque\b|\bchoque\s+(?:septic[oa]|cardiogenic[oa]|hipovolemic[oa]|hemorragic[oa]|distributiv[oa]|vasoplejic[oa]|anafilactic[oa]|neurogenic[oa]|obstructiv[oa]|mixt[oa])\b/',
                $low
            );
        }
    }

    foreach ($terms as $t) {
        if ($t !== '' && str_contains($low, $t)) {
            return true;
        }
    }
    return false;
}

function identity_matches_kw(string $canonicalName, string $documentId, array $kwInfo): bool
{
    $rawQuery = trim((string)($kwInfo['raw_query'] ?? ''));
    if ($rawQuery === '') {
        return false;
    }
    $idText = norm_lower($canonicalName . ' ' . $documentId);
    return str_contains($idText, $rawQuery);
}

function episode_effective_age(array $ep): ?int
{
    if (isset($ep['age_at_admission']) && $ep['age_at_admission'] !== '' && $ep['age_at_admission'] !== null) {
        return (int)$ep['age_at_admission'];
    }
    if (!empty($ep['birth_year_est']) && !empty($ep['year'])) {
        return max(0, (int)$ep['year'] - (int)$ep['birth_year_est']);
    }
    return null;
}

function episode_matches_extra_filters(array $ep, array $filters): bool
{
    $ageMin = ($filters['age_min'] ?? '') !== '' ? (int)$filters['age_min'] : null;
    $ageMax = ($filters['age_max'] ?? '') !== '' ? (int)$filters['age_max'] : null;
    if ($ageMin !== null || $ageMax !== null) {
        $age = episode_effective_age($ep);
        if ($age === null) {
            return false;
        }
        if ($ageMin !== null && $age < $ageMin) {
            return false;
        }
        if ($ageMax !== null && $age > $ageMax) {
            return false;
        }
    }

    $losMin = ($filters['los_min'] ?? '') !== '' ? (int)$filters['los_min'] : null;
    $losMax = ($filters['los_max'] ?? '') !== '' ? (int)$filters['los_max'] : null;
    if ($losMin !== null || $losMax !== null) {
        $los = compute_episode_los_days($ep['admission_date'] ?? null, $ep['discharge_date'] ?? null, $ep['los_days'] ?? null);
        if ($los === null) {
            return false;
        }
        if ($losMin !== null && $los < $losMin) {
            return false;
        }
        if ($losMax !== null && $los > $losMax) {
            return false;
        }
    }

    $originFilter = trim((string)($filters['origin_service'] ?? ''));
    if ($originFilter !== '') {
        if (normalize_origin_service($ep['origin_service'] ?? null) !== $originFilter) {
            return false;
        }
    }

    $hasAltaFilter = trim((string)($filters['has_alta'] ?? ''));
    if ($hasAltaFilter === 'formal' && empty($ep['has_formal_alta'])) {
        return false;
    }
    if ($hasAltaFilter === 'pending' && !empty($ep['has_formal_alta'])) {
        return false;
    }

    $therapyFilter = trim((string)($filters['therapy'] ?? ''));
    if ($therapyFilter !== '') {
        $vMode = (string)($ep['ventilation_mode'] ?? '');
        $matchTherapy = match ($therapyFilter) {
            'vasoactives' => !empty($ep['has_vasoactives']),
            'antibiotics' => !empty($ep['has_antibiotics']),
            'sedoanalgesia' => !empty($ep['has_sedoanalgesia']),
            'vent_any' => !empty($ep['has_mechanical_vent']),
            'vent_vmi' => str_starts_with($vMode, 'VMI'),
            'vent_vmni' => str_starts_with($vMode, 'VMNI'),
            'vent_cnaf' => str_contains($vMode, 'CNAF'),
            default => true,
        };
        if (!$matchTherapy) {
            return false;
        }
    }

    return true;
}

function classify_valve_attributes(string $text): array
{
    $low = norm_lower($text);
    $isReplacement = (bool)preg_match('/\b(reemplazo|recambio|cambio)\s+(?:de\s+)?valvul|\b(reemplazo|recambio|cambio)\s+(?:valvular\s+)?(aortic|mitral|tricusp)|\bprotesis\s+(mecanica|biologica|valvular|on-?x|braile)|\btavi\b/', $low);
    $isPlastia = (bool)preg_match('/\bplastia\s+(?:de\s+)?(?:valvula\s+|valvular\s+)?(tricuspide|mitral|aortic|de\s+vega)?\b/', $low);

    $type = 'No especificado';
    if (preg_match('/\b(biologic[oa]|bioprotesis|braile|edwards|perimount|mitroflow|trifecta|hancock)\b/', $low)) {
        $type = 'Biológica';
    } elseif (preg_match('/\b(mecanic[oa]|on-?x|onx|st\.?\s*jude|sorin|carbomedics|ats)\b/', $low)) {
        $type = 'Mecánica';
    }

    // Posición específica de reemplazos vs plastias
    $repPos = [];
    if (preg_match('/(reemplazo|recambio|cambio|protesis|tavi)[^.;\n]{0,70}\baortic[oa]\b|\baortic[oa]\b[^.;\n]{0,30}(protesis|mecanic|biologic|on-?x|braile)/', $low)) {
        $repPos[] = 'Aórtica';
    }
    if (preg_match('/(reemplazo|recambio|cambio|protesis)[^.;\n]{0,70}\bmitral\b|\bmitral\b[^.;\n]{0,30}(protesis|mecanic|biologic|on-?x|braile)/', $low)) {
        $repPos[] = 'Mitral';
    }
    if (preg_match('/(reemplazo|recambio|cambio|protesis)[^.;\n]{0,70}\btricuspide[ao]?\b/', $low)) {
        $repPos[] = 'Tricúspide';
    }
    if ($isReplacement && !$repPos) {
        if (preg_match('/\baortic[oa]\b/', $low)) $repPos[] = 'Aórtica';
        if (preg_match('/\bmitral\b/', $low)) $repPos[] = 'Mitral';
        if (preg_match('/\btricuspide[ao]?\b/', $low) && !$isPlastia) $repPos[] = 'Tricúspide';
    }
    $repPosition = count($repPos) > 1
        ? ('Combinado (' . implode(' + ', $repPos) . ')')
        : ($repPos[0] ?? 'No especificada');

    $plastiaPos = [];
    if (preg_match('/plastia[^.;\n]{0,50}tricuspide|plastia\s+de\s+vega/', $low)) $plastiaPos[] = 'Plastia Tricúspide';
    if (preg_match('/plastia[^.;\n]{0,50}mitral/', $low)) $plastiaPos[] = 'Plastia Mitral';
    if (preg_match('/plastia[^.;\n]{0,50}aortic/', $low)) $plastiaPos[] = 'Plastia Aórtica';
    if ($isPlastia && !$plastiaPos) $plastiaPos[] = 'Plastia Valvular (Otra)';

    return [
        'is_replacement' => $isReplacement,
        'is_plastia' => $isPlastia,
        'type' => $type,
        'position' => $repPosition,
        'plastia_labels' => $plastiaPos,
    ];
}

function extract_stent_count(string $text): string
{
    $low = norm_lower($text);
    if (preg_match('/\b(3|tres|4|cuatro|5|cinco)\s+stents?\b/', $low)) {
        return '3+ stents';
    }
    if (preg_match('/\b(2|dos)\s+stents?\b/', $low)) {
        return '2 stents';
    }
    if (preg_match('/\b(1|un)\s+stent\b/', $low)) {
        return '1 stent';
    }
    $stentMentions = preg_match_all('/\bstent\b/', $low);
    if ($stentMentions >= 3) return '3+ stents';
    if ($stentMentions === 2) return '2 stents';
    // Detectar mención de 2 arterias coronarias tratadas con angioplastia/stent
    $arteries = 0;
    if (preg_match('/coronaria\s+derecha/', $low)) $arteries++;
    if (preg_match('/descendente\s+anterior/', $low)) $arteries++;
    if (preg_match('/circunfleja/', $low)) $arteries++;
    if (preg_match('/tronco\s+coronario/', $low)) $arteries++;
    if ($arteries >= 3) return '3+ stents';
    if ($arteries === 2) return '2 stents';
    if ($stentMentions === 1 || $arteries === 1) return '1 stent';
    return 'No especificado';
}

function extract_cabg_bridges(string $text): string
{
    $low = norm_lower($text);
    if (preg_match('/\b(3|tres)\s+puentes?\b|\btrivascular\b|\btrivaso\b|\b3\s*vasos?\b/', $low)) {
        return '3 puentes / Trivascular';
    }
    if (preg_match('/\b(2|dos)\s+puentes?\b|\bbivascular\b|\bbivaso\b|\b2\s*vasos?\b/', $low)) {
        return '2 puentes / Bivascular';
    }
    if (preg_match('/\b(1|un|uno)\s+puente\b|\bmonovaso\b|\bmonovascular\b|\b1\s*vaso\b/', $low)) {
        return '1 puente / Monovaso';
    }
    // Contar menciones anatómicas distintas de injertos (mamaria + safena + secuencial)
    $graftHits = 0;
    if (preg_match('/\b(mamaria|lima|arteria\s+descendente\s+anterior|iva)\b/', $low)) $graftHits++;
    if (preg_match('/\b(safena|vena|venos[oa])\b/', $low)) $graftHits++;
    if (str_contains($low, 'secuencial') || str_contains($low, 'puentes')) $graftHits = max($graftHits, 2);
    if ($graftHits >= 3) return '3 puentes / Trivascular';
    if ($graftHits === 2) return '2 puentes / Bivascular';
    if ($graftHits === 1) return '1 puente / Monovaso';
    return 'No especificado';
}

function compute_median(array $nums): float
{
    if (!$nums) {
        return 0.0;
    }
    sort($nums, SORT_NUMERIC);
    $n = count($nums);
    $mid = intdiv($n, 2);
    if ($n % 2 === 1) {
        return round((float)$nums[$mid], 1);
    }
    return round(($nums[$mid - 1] + $nums[$mid]) / 2.0, 1);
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

function format_date_es(?string $isoDate): string
{
    $norm = normalize_db_date($isoDate);
    if ($norm === null) {
        return '—';
    }
    return substr($norm, 8, 2) . '/' . substr($norm, 5, 2) . '/' . substr($norm, 0, 4);
}

function diff_days_abs(?string $dateA, ?string $dateB): ?int
{
    $a = normalize_db_date($dateA);
    $b = normalize_db_date($dateB);
    if ($a === null || $b === null) {
        return null;
    }
    $da = DateTimeImmutable::createFromFormat('!Y-m-d', $a);
    $db = DateTimeImmutable::createFromFormat('!Y-m-d', $b);
    if (!$da || !$db) {
        return null;
    }
    return abs((int)$da->diff($db)->format('%r%a'));
}

/**
 * Extrae una fecha válida (YYYY-MM-DD) desde el nombre de un archivo clínico
 * (ej. "NOTA DE ADMISIÓN A UCI 01.12.26.docx" -> "2026-12-01").
 */
function extract_date_from_filename(?string $filename): ?string
{
    if ($filename === null || trim($filename) === '') {
        return null;
    }
    $base = basename($filename);
    // YYYY-MM-DD o YYYY.MM.DD
    if (preg_match('/(?<!\d)(20[2-3]\d)[.\-_ ](0?[1-9]|1[0-2])[.\-_ ](0?[1-9]|[12]\d|3[01])(?!\d)/', $base, $m)) {
        $y = (int)$m[1];
        $mo = (int)$m[2];
        $d = (int)$m[3];
        if (checkdate($mo, $d, $y)) {
            return sprintf('%04d-%02d-%02d', $y, $mo, $d);
        }
    }
    // DD.MM.YY o DD.MM.YYYY
    if (preg_match('/(?<!\d)(0?[1-9]|[12]\d|3[01])[.\-_ ](0?[1-9]|1[0-2])[.\-_ ]((?:20)?[2-3]\d)(?!\d)/', $base, $m)) {
        $d = (int)$m[1];
        $mo = (int)$m[2];
        $y = (int)$m[3];
        if ($y < 100) {
            $y += 2000;
        }
        if ($y >= 2020 && $y <= 2035 && checkdate($mo, $d, $y)) {
            return sprintf('%04d-%02d-%02d', $y, $mo, $d);
        }
    }
    return null;
}

/**
 * Resuelve de forma segura la ruta local de un documento registrado en BD,
 * restringiendo estrictamente el acceso a carpetas permitidas del proyecto.
 */
function resolve_local_source_doc_path(?string $relPath): ?string
{
    if ($relPath === null) {
        return null;
    }
    $cleanRel = str_replace(['\\', "\0"], ['/', ''], trim($relPath));
    $cleanRel = ltrim($cleanRel, '/');
    if ($cleanRel === '' || str_contains($cleanRel, '..')) {
        return null;
    }

    $projectRoot = dirname(__DIR__, 3); // c:/xampp/htdocs/proyectoPao
    $allowedRoots = [];
    foreach (['todo', 'todo 2', '2024'] as $sub) {
        $rp = realpath($projectRoot . DIRECTORY_SEPARATOR . $sub);
        if ($rp !== false && is_dir($rp)) {
            $allowedRoots[] = rtrim($rp, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        }
    }
    if (!$allowedRoots) {
        return null;
    }

    $relOs = str_replace('/', DIRECTORY_SEPARATOR, $cleanRel);
    foreach ($allowedRoots as $root) {
        $cand = realpath($root . $relOs);
        if ($cand !== false && is_file($cand) && str_starts_with(strtolower($cand), strtolower($root))) {
            return $cand;
        }
    }
    return null;
}

/**
 * Analiza fechas de ingreso/alta, estancia, respaldo documental, discrepancias en nombres de archivo
 * y posibles episodios duplicados/solapados del mismo paciente (100% SQLite y MySQL compatible).
 */
function analyze_episode_date_control(array $ep, array $docs, array $siblings = [], array $siblingDocsById = []): array
{
    $epId = (int)($ep['id'] ?? 0);
    $adm = normalize_db_date($ep['admission_date'] ?? null);
    $dis = normalize_db_date($ep['discharge_date'] ?? null);
    $los = compute_episode_los_days($adm, $dis, $ep['los_days'] ?? null);

    $missingAdm = ($adm === null);
    $missingDis = ($dis === null);
    $missingAny = ($missingAdm || $missingDis);
    $inverted = ($adm !== null && $dis !== null && $dis < $adm);
    $status = (string)($ep['stay_status'] ?? 'SIN_NOTA_ALTA');
    $noFormalAlta = empty($ep['has_formal_alta']) || $status === 'SIN_NOTA_ALTA';
    $needsReview = !empty($ep['needs_review']);
    $reviewReasons = trim((string)($ep['review_reasons'] ?? ''));

    $nAdm = 0;
    $nAlta = 0;
    $nDef = 0;
    $nEvo = 0;
    $nInd = 0;
    $nInf = 0;
    $admDocDates = [];
    $altaDocDates = [];
    $allDocDates = [];
    $myFilenames = [];
    $fnDateMismatches = [];

    foreach ($docs as $d) {
        $role = strtoupper(trim((string)($d['doc_role'] ?? '')));
        $dd = normalize_db_date($d['doc_date'] ?? null);
        $fname = (string)($d['filename'] ?? '');
        $fnameNorm = norm_lower(basename($fname));
        if ($fnameNorm !== '') {
            $myFilenames[$fnameNorm] = $fname;
        }
        $fnDate = extract_date_from_filename($fname);
        if ($fnDate !== null && $dd !== null && $fnDate !== $dd) {
            $fnDiff = diff_days_abs($fnDate, $dd) ?? 0;
            $fnDateMismatches[] = [
                'doc_id' => (int)($d['id'] ?? 0),
                'filename' => $fname,
                'role' => $role,
                'fn_date' => $fnDate,
                'doc_date' => $dd,
                'diff_days' => $fnDiff,
            ];
        } elseif ($fnDate !== null && $dd === null && $adm !== null && $fnDate !== $adm && $role === 'ADMISION') {
            $fnDiff = diff_days_abs($fnDate, $adm) ?? 0;
            $fnDateMismatches[] = [
                'doc_id' => (int)($d['id'] ?? 0),
                'filename' => $fname,
                'role' => $role,
                'fn_date' => $fnDate,
                'doc_date' => null,
                'diff_days' => $fnDiff,
            ];
        }

        if ($dd !== null) {
            $allDocDates[] = $dd;
        }
        switch ($role) {
            case 'ADMISION':
                $nAdm++;
                if ($dd !== null) $admDocDates[] = $dd;
                break;
            case 'ALTA':
                $nAlta++;
                if ($dd !== null) $altaDocDates[] = $dd;
                break;
            case 'DEFUNCION':
                $nDef++;
                if ($dd !== null) $altaDocDates[] = $dd;
                break;
            case 'EVOLUCION':
                $nEvo++;
                break;
            case 'INDICACION':
                $nInd++;
                break;
            default:
                $nInf++;
                break;
        }
    }

    sort($allDocDates);
    sort($admDocDates);
    sort($altaDocDates);
    $minAll = $allDocDates ? $allDocDates[0] : null;
    $maxAll = $allDocDates ? $allDocDates[count($allDocDates) - 1] : null;
    $minAdmDoc = $admDocDates ? $admDocDates[0] : null;
    $maxAltaDoc = $altaDocDates ? $altaDocDates[count($altaDocDates) - 1] : null;

    $missingDocAdm = ($nAdm === 0);
    $missingDocAlta = ($nAlta === 0 && $nDef === 0);

    $admDiff = diff_days_abs($adm, $minAll);
    $disDiff = diff_days_abs($dis, $maxAll);
    $admRoleDiff = diff_days_abs($adm, $minAdmDoc);
    $disRoleDiff = diff_days_abs($dis, $maxAltaDoc);

    // No duplicar el motivo genérico "Sin nota formal de alta..." dentro de discrepancia de fechas
    $revReasonsWithoutNoAlta = trim((string)preg_replace('/sin\s+nota\s+formal\s+de\s+alta[^;]*/iu', '', $reviewReasons));
    $revDateReason = $needsReview && $revReasonsWithoutNoAlta !== ''
        && (bool)preg_match('/fecha|estancia|egreso|ingreso|alta|evoluci[oó]n/i', $revReasonsWithoutNoAlta);

    $hasFnMismatch = !empty($fnDateMismatches);

    // Detectar episodios hermanos sospechosos (solapados, misma carpeta, archivo repetido o cercanos)
    $possibleDuplicates = [];
    $myFolders = trim((string)($ep['folder_paths'] ?? ''));
    foreach ($siblings as $sib) {
        $sibId = (int)($sib['id'] ?? 0);
        if ($sibId === 0 || $sibId === $epId) {
            continue;
        }
        $sAdm = normalize_db_date($sib['admission_date'] ?? null);
        $sDis = normalize_db_date($sib['discharge_date'] ?? null);
        $sStatus = (string)($sib['stay_status'] ?? 'SIN_NOTA_ALTA');
        $sNoFormal = empty($sib['has_formal_alta']) || $sStatus === 'SIN_NOTA_ALTA';
        $sFolders = trim((string)($sib['folder_paths'] ?? ''));

        $sameFolder = ($myFolders !== '' && $sFolders !== '' && $myFolders === $sFolders);

        // Brecha entre el fin de uno y el inicio del otro (negativo = solapados)
        $gapDays = null;
        $aStart = $adm ?? $dis;
        $aEnd = $dis ?? $adm;
        $bStart = $sAdm ?? $sDis;
        $bEnd = $sDis ?? $sAdm;
        if ($aStart && $aEnd && $bStart && $bEnd) {
            $dA1 = DateTimeImmutable::createFromFormat('!Y-m-d', $aStart);
            $dA2 = DateTimeImmutable::createFromFormat('!Y-m-d', $aEnd);
            $dB1 = DateTimeImmutable::createFromFormat('!Y-m-d', $bStart);
            $dB2 = DateTimeImmutable::createFromFormat('!Y-m-d', $bEnd);
            if ($dA1 && $dA2 && $dB1 && $dB2) {
                if ($dA2 < $dB1) {
                    $gapDays = (int)$dA2->diff($dB1)->format('%r%a');
                } elseif ($dB2 < $dA1) {
                    $gapDays = (int)$dB2->diff($dA1)->format('%r%a');
                } else {
                    $gapDays = -1 * (int)min($dA2, $dB2)->diff(max($dA1, $dB1))->days;
                }
            }
        }

        // Archivos con el mismo nombre exacto en ambos episodios (excluyendo genéricos DD.MM.YY.docx muy cortos)
        $sharedFiles = [];
        foreach (($siblingDocsById[$sibId] ?? []) as $sd) {
            $sfName = (string)($sd['filename'] ?? '');
            $sfNorm = norm_lower(basename($sfName));
            if ($sfNorm !== '' && isset($myFilenames[$sfNorm]) && mb_strlen($sfNorm, 'UTF-8') >= 14) {
                $sharedFiles[$sfNorm] = $sfName;
            }
        }
        $sharedFilesList = array_values($sharedFiles);

        // Detectar error probable de año (mismo mes/día con 1 año de diferencia)
        $sameMonthDayDiffYear = ($aStart && $bStart && substr($aStart, 5, 5) === substr($bStart, 5, 5) && substr($aStart, 0, 4) !== substr($bStart, 0, 4));

        $dupReasons = [];
        if ($gapDays !== null && $gapDays < 0) {
            $dupReasons[] = 'Fechas solapadas';
        } elseif ($gapDays !== null && $gapDays === 0) {
            $dupReasons[] = 'Mismo día de egreso / ingreso';
        } elseif ($gapDays !== null && $gapDays <= 15) {
            $dupReasons[] = 'Muy cercano (' . $gapDays . 'd de diferencia)';
        }
        if ($sameFolder) {
            $dupReasons[] = 'Misma carpeta origen';
        }
        if ($sharedFilesList) {
            $dupReasons[] = 'Comparte nombre de archivo (' . $sharedFilesList[0] . ')';
        }
        if ($sameMonthDayDiffYear && ($noFormalAlta || $sNoFormal)) {
            $dupReasons[] = 'Mismo día/mes en distinto año (posible error de año)';
        }
        if (!$dupReasons && ($noFormalAlta !== $sNoFormal) && $gapDays !== null && $gapDays <= 45) {
            $dupReasons[] = 'Otro episodio del paciente a ' . $gapDays . 'd (uno sin nota de alta)';
        }

        if ($dupReasons) {
            $possibleDuplicates[] = [
                'id' => $sibId,
                'episode_sequence' => (int)($sib['episode_sequence'] ?? 1),
                'admission_date' => $sAdm,
                'discharge_date' => $sDis,
                'los_days' => compute_episode_los_days($sAdm, $sDis, $sib['los_days'] ?? null),
                'stay_status' => $sStatus,
                'has_formal_alta' => !$sNoFormal,
                'folder_paths' => $sFolders,
                'gap_days' => $gapDays,
                'same_folder' => $sameFolder,
                'shared_files' => $sharedFilesList,
                'reasons' => $dupReasons,
            ];
        }
    }
    $hasPossibleDup = !empty($possibleDuplicates);

    $admAlert = null;
    if ($missingAdm) {
        $admAlert = 'Falta fecha de ingreso';
    } elseif ($admDiff !== null && $admDiff > 2) {
        $admAlert = '1er doc.: ' . format_date_es($minAll) . ' (dif. ' . $admDiff . 'd)';
    } elseif ($admRoleDiff !== null && $admRoleDiff > 1) {
        $admAlert = 'Doc. Adm.: ' . format_date_es($minAdmDoc) . ' (dif. ' . $admRoleDiff . 'd)';
    } elseif ($hasFnMismatch) {
        foreach ($fnDateMismatches as $fm) {
            if ($fm['role'] === 'ADMISION') {
                $admAlert = 'Nombre archivo: ' . format_date_es($fm['fn_date']) . ' ≠ ' . format_date_es($fm['doc_date'] ?? $adm);
                break;
            }
        }
    }

    $disAlert = null;
    if ($missingDis) {
        $disAlert = 'Falta fecha de alta/egreso';
    } elseif ($inverted) {
        $disAlert = 'Alta anterior al ingreso';
    } elseif ($disDiff !== null && $disDiff > 2) {
        $disAlert = 'Últ. doc.: ' . format_date_es($maxAll) . ' (dif. ' . $disDiff . 'd)';
    } elseif ($disRoleDiff !== null && $disRoleDiff > 1) {
        $disAlert = 'Doc. Alta: ' . format_date_es($maxAltaDoc) . ' (dif. ' . $disRoleDiff . 'd)';
    } elseif ($hasFnMismatch) {
        foreach ($fnDateMismatches as $fm) {
            if ($fm['role'] === 'ALTA' || $fm['role'] === 'DEFUNCION') {
                $disAlert = 'Nombre archivo: ' . format_date_es($fm['fn_date']) . ' ≠ ' . format_date_es($fm['doc_date'] ?? $dis);
                break;
            }
        }
    }

    $dateMismatch = $inverted
        || ($admDiff !== null && $admDiff > 2)
        || ($disDiff !== null && $disDiff > 2)
        || ($admRoleDiff !== null && $admRoleDiff > 1)
        || ($disRoleDiff !== null && $disRoleDiff > 1)
        || $revDateReason
        || $hasFnMismatch;

    $isPending = ($missingAny || $inverted || $noFormalAlta || $dateMismatch || $hasPossibleDup);
    $isComplete = (!$isPending && !$missingDocAdm && !$missingDocAlta && !$needsReview);

    // Alertas legibles en español para la vista de detalle
    $alerts = [];
    if ($inverted) {
        $alerts[] = ['level' => 'error', 'text' => 'La fecha de alta/egreso (' . format_date_es($dis) . ') es anterior a la fecha de ingreso (' . format_date_es($adm) . ').'];
    }
    if ($missingAdm) {
        $alerts[] = ['level' => 'error', 'text' => 'Falta la fecha de ingreso del paciente.'];
    }
    if ($missingDis) {
        $alerts[] = ['level' => 'error', 'text' => 'Falta la fecha de alta/egreso del paciente.'];
    }
    if ($noFormalAlta) {
        $alerts[] = ['level' => 'warn', 'text' => 'Sin Nota de Alta ni Defunción formal en el sistema (estado: ' . stay_status_badge($status)[0] . '). Verifica si corresponde completar el alta, fusionar con otro ingreso o eliminar si es un borrador.'];
    }
    foreach ($possibleDuplicates as $pd) {
        [$sLbl] = stay_status_badge($pd['stay_status']);
        $alerts[] = [
            'level' => 'warn',
            'text' => 'Posible ingreso relacionado / duplicado: Episodio #' . $pd['id']
                . ' (' . format_date_es($pd['admission_date']) . ' → ' . format_date_es($pd['discharge_date'])
                . ', ' . $sLbl . ') — ' . implode(' · ', $pd['reasons']) . '.',
        ];
    }
    foreach ($fnDateMismatches as $fm) {
        $alerts[] = [
            'level' => 'warn',
            'text' => 'El archivo "' . $fm['filename'] . '" tiene fecha ' . format_date_es($fm['fn_date'])
                . ' en su nombre, pero la fecha registrada es ' . format_date_es($fm['doc_date'] ?? $adm) . '.',
        ];
    }
    if ($admDiff !== null && $admDiff > 2) {
        $alerts[] = ['level' => 'info', 'text' => 'El primer documento tiene fecha ' . format_date_es($minAll) . ' (diferencia de ' . $admDiff . ' días respecto al ingreso ' . format_date_es($adm) . ').'];
    } elseif ($admRoleDiff !== null && $admRoleDiff > 1) {
        $alerts[] = ['level' => 'info', 'text' => 'La nota de admisión tiene fecha ' . format_date_es($minAdmDoc) . ' (diferencia de ' . $admRoleDiff . ' días respecto al ingreso ' . format_date_es($adm) . ').'];
    }
    if ($disDiff !== null && $disDiff > 2) {
        $alerts[] = ['level' => 'info', 'text' => 'El último documento tiene fecha ' . format_date_es($maxAll) . ' (diferencia de ' . $disDiff . ' días respecto al alta ' . format_date_es($dis) . ').'];
    } elseif ($disRoleDiff !== null && $disRoleDiff > 1) {
        $alerts[] = ['level' => 'info', 'text' => 'La nota de alta/defunción tiene fecha ' . format_date_es($maxAltaDoc) . ' (diferencia de ' . $disRoleDiff . ' días respecto al alta ' . format_date_es($dis) . ').'];
    }
    if ($revDateReason) {
        $alerts[] = ['level' => 'warn', 'text' => 'Revisión pendiente por fechas/estancia: ' . $revReasonsWithoutNoAlta];
    }

    // Fechas sugeridas para botones rápidos (deduplicadas)
    $suggestedAdm = [];
    $addSug = static function (array &$bucket, ?string $date, string $label) use ($adm, $dis): void {
        if ($date === null || isset($bucket[$date])) {
            return;
        }
        $bucket[$date] = ['date' => $date, 'label' => $label];
    };
    if ($minAdmDoc !== null && $minAdmDoc !== $adm) $addSug($suggestedAdm, $minAdmDoc, 'Doc. Admisión');
    foreach ($fnDateMismatches as $fm) {
        if ($fm['role'] === 'ADMISION' && $fm['fn_date'] !== $adm) {
            $addSug($suggestedAdm, $fm['fn_date'], 'Nombre archivo Adm.');
        }
    }
    if ($minAll !== null && $minAll !== $adm) $addSug($suggestedAdm, $minAll, '1er documento');

    $suggestedDis = [];
    if ($maxAltaDoc !== null && $maxAltaDoc !== $dis) $addSug($suggestedDis, $maxAltaDoc, 'Doc. Alta/Def.');
    foreach ($fnDateMismatches as $fm) {
        if (($fm['role'] === 'ALTA' || $fm['role'] === 'DEFUNCION') && $fm['fn_date'] !== $dis) {
            $addSug($suggestedDis, $fm['fn_date'], 'Nombre archivo Alta');
        }
    }
    if ($maxAll !== null && $maxAll !== $dis) $addSug($suggestedDis, $maxAll, 'Último documento');

    $flags = [];
    if ($inverted) {
        $flags[] = ['key' => 'inverted', 'label' => 'Fechas invertidas', 'class' => 'badge-red'];
    }
    if ($missingAdm) {
        $flags[] = ['key' => 'missing_adm', 'label' => 'Falta Ingreso', 'class' => 'badge-red'];
    }
    if ($missingDis) {
        $flags[] = ['key' => 'missing_dis', 'label' => 'Falta Alta', 'class' => 'badge-red'];
    }
    if ($noFormalAlta) {
        $flags[] = ['key' => 'no_formal_alta', 'label' => 'Sin Nota Alta', 'class' => 'badge-amber'];
    }
    if ($hasPossibleDup) {
        $flags[] = ['key' => 'possible_dup', 'label' => 'Posible dup./rel.', 'class' => 'badge-red'];
    }
    if ($hasFnMismatch) {
        $flags[] = ['key' => 'fn_mismatch', 'label' => 'Dif. nombre arch.', 'class' => 'badge-purple'];
    }
    if ($revDateReason && !$noFormalAlta) {
        $flags[] = ['key' => 'rev_date', 'label' => 'Estancia estimada', 'class' => 'badge-amber'];
    }
    if (!$inverted && (($admDiff !== null && $admDiff > 2) || ($disDiff !== null && $disDiff > 2) || ($admRoleDiff !== null && $admRoleDiff > 1) || ($disRoleDiff !== null && $disRoleDiff > 1))) {
        $flags[] = ['key' => 'date_mismatch', 'label' => 'Dif. fechas/docs', 'class' => 'badge-purple'];
    }
    if ($needsReview) {
        $flags[] = ['key' => 'needs_review', 'label' => 'En Revisión', 'class' => 'badge-blue'];
    }
    if ($missingDocAdm) {
        $flags[] = ['key' => 'missing_doc_adm', 'label' => 'Sin doc. Adm.', 'class' => 'badge-slate'];
    }
    if ($missingDocAlta && !$noFormalAlta) {
        $flags[] = ['key' => 'missing_doc_alta', 'label' => 'Sin doc. Alta', 'class' => 'badge-slate'];
    }

    // Prioridad de ordenamiento (menor = más urgente)
    $priority = 90;
    if ($inverted || $missingAny) {
        $priority = 10;
    } elseif ($noFormalAlta && $hasPossibleDup) {
        $priority = 15;
    } elseif ($noFormalAlta && $adm === $dis) {
        $priority = 20;
    } elseif ($noFormalAlta) {
        $priority = 25;
    } elseif ($hasPossibleDup) {
        $priority = 28;
    } elseif ($revDateReason) {
        $priority = 30;
    } elseif ($dateMismatch) {
        $priority = 40;
    } elseif ($needsReview) {
        $priority = 50;
    } elseif ($missingDocAlta || $missingDocAdm) {
        $priority = 65;
    }

    return [
        'adm_date' => $adm,
        'dis_date' => $dis,
        'los_days' => $los,
        'missing_adm' => $missingAdm,
        'missing_dis' => $missingDis,
        'missing_any' => $missingAny,
        'inverted' => $inverted,
        'no_formal_alta' => $noFormalAlta,
        'needs_review' => $needsReview,
        'rev_date_reason' => $revDateReason,
        'has_fn_mismatch' => $hasFnMismatch,
        'fn_date_mismatches' => $fnDateMismatches,
        'has_possible_dup' => $hasPossibleDup,
        'possible_duplicates' => $possibleDuplicates,
        'alerts' => $alerts,
        'suggested_adm' => array_values($suggestedAdm),
        'suggested_dis' => array_values($suggestedDis),
        'n_adm' => $nAdm,
        'n_alta' => $nAlta,
        'n_def' => $nDef,
        'n_evo' => $nEvo,
        'n_ind' => $nInd,
        'n_inf' => $nInf,
        'total_docs' => count($docs),
        'missing_doc_adm' => $missingDocAdm,
        'missing_doc_alta' => $missingDocAlta,
        'min_doc_date' => $minAll,
        'max_doc_date' => $maxAll,
        'min_adm_doc_date' => $minAdmDoc,
        'max_alta_doc_date' => $maxAltaDoc,
        'adm_diff_days' => $admDiff,
        'dis_diff_days' => $disDiff,
        'adm_role_diff_days' => $admRoleDiff,
        'dis_role_diff_days' => $disRoleDiff,
        'adm_alert' => $admAlert,
        'dis_alert' => $disAlert,
        'date_mismatch' => $dateMismatch,
        'is_pending' => $isPending,
        'is_complete' => $isComplete,
        'flags' => $flags,
        'priority' => $priority,
    ];
}

/**
 * Calcula los días entre el fin de un episodio y el inicio del siguiente.
 * Un valor negativo indica solapamiento en días.
 */
function compute_episodes_gap_days(array $ctrlA, array $ctrlB): ?int
{
    $aStart = $ctrlA['adm_date'] ?? $ctrlA['dis_date'] ?? null;
    $aEnd = $ctrlA['dis_date'] ?? $ctrlA['adm_date'] ?? null;
    $bStart = $ctrlB['adm_date'] ?? $ctrlB['dis_date'] ?? null;
    $bEnd = $ctrlB['dis_date'] ?? $ctrlB['adm_date'] ?? null;
    if (!$aStart || !$aEnd || !$bStart || !$bEnd) {
        return null;
    }
    $dA1 = DateTimeImmutable::createFromFormat('!Y-m-d', $aStart);
    $dA2 = DateTimeImmutable::createFromFormat('!Y-m-d', $aEnd);
    $dB1 = DateTimeImmutable::createFromFormat('!Y-m-d', $bStart);
    $dB2 = DateTimeImmutable::createFromFormat('!Y-m-d', $bEnd);
    if (!$dA1 || !$dA2 || !$dB1 || !$dB2) {
        return null;
    }
    if ($dA2 < $dB1) {
        return (int)$dA2->diff($dB1)->format('%r%a');
    }
    if ($dB2 < $dA1) {
        return (int)$dB2->diff($dA1)->format('%r%a');
    }
    // Solapamiento inclusivo (ej. 24..29 vs 09..29 -> solapado 5d)
    $ovStart = $dA1 > $dB1 ? $dA1 : $dB1;
    $ovEnd = $dA2 < $dB2 ? $dA2 : $dB2;
    return -1 * max(0, (int)$ovStart->diff($ovEnd)->days);
}

/**
 * Evalúa la completitud visual de un episodio en 3 niveles (COMPLETO / PARCIAL / INCOMPLETO)
 * con checklist de 5 hitos para mostrar en la línea de tiempo y mapa de ingresos.
 */
function compute_episode_completeness(array $ctrl, array $ep): array
{
    $hasAdm = !$ctrl['missing_adm'];
    $hasDis = !$ctrl['missing_dis'] && !$ctrl['inverted'];
    $hasFormal = !$ctrl['no_formal_alta'];
    $hasDocAdm = !$ctrl['missing_doc_adm'];
    $hasDocAlta = !$ctrl['missing_doc_alta'];
    $coherent = !$ctrl['inverted'] && !$ctrl['date_mismatch'] && !$ctrl['has_possible_dup'];

    $cohNote = 'Sin solapamientos ni discrepancias detectadas';
    if (!$coherent) {
        $reasons = [];
        if ($ctrl['inverted']) $reasons[] = 'fechas invertidas';
        if ($ctrl['has_possible_dup']) $reasons[] = 'posible duplicado/solapado';
        if ($ctrl['has_fn_mismatch']) $reasons[] = 'fecha distinta en nombre de archivo';
        if ($ctrl['adm_diff_days'] !== null && $ctrl['adm_diff_days'] > 2) $reasons[] = 'ingreso difiere del 1er doc.';
        if ($ctrl['dis_diff_days'] !== null && $ctrl['dis_diff_days'] > 2) $reasons[] = 'alta difiere del últ. doc.';
        if ($ctrl['rev_date_reason']) $reasons[] = 'estancia estimada en revisión';
        $cohNote = $reasons ? implode(' · ', $reasons) : 'Requiere revisar coherencia';
    }

    $checks = [
        [
            'key' => 'adm',
            'label' => 'Ingreso',
            'state' => $hasAdm ? 'ok' : 'err',
            'title' => $hasAdm ? ('Fecha de ingreso: ' . format_date_es($ctrl['adm_date'])) : 'Falta fecha de ingreso',
        ],
        [
            'key' => 'doc_adm',
            'label' => 'Doc. Adm.',
            'state' => $hasDocAdm ? 'ok' : 'warn',
            'title' => $hasDocAdm ? ($ctrl['n_adm'] . ' doc(s). de Admisión') : 'Sin documento con rol ADMISION',
        ],
        [
            'key' => 'alta',
            'label' => 'Alta formal',
            'state' => ($hasDis && $hasFormal) ? 'ok' : 'err',
            'title' => ($hasDis && $hasFormal)
                ? ('Alta/egreso formal: ' . format_date_es($ctrl['dis_date']))
                : ($ctrl['inverted'] ? 'Fecha de alta anterior al ingreso' : (!$hasDis ? 'Falta fecha de alta/egreso' : 'Sin nota formal de alta ni defunción')),
        ],
        [
            'key' => 'doc_alta',
            'label' => 'Doc. Alta/Def.',
            'state' => $hasDocAlta ? 'ok' : ($hasFormal ? 'warn' : 'err'),
            'title' => $hasDocAlta
                ? (($ctrl['n_alta'] + $ctrl['n_def']) . ' doc(s). de Alta/Defunción')
                : 'Sin documento con rol ALTA o DEFUNCION',
        ],
        [
            'key' => 'coherence',
            'label' => 'Sin solap./dif.',
            'state' => $coherent ? 'ok' : 'warn',
            'title' => $cohNote,
        ],
    ];

    if (!$hasAdm || !$hasDis || !$hasFormal) {
        $level = 'INCOMPLETO';
        $label = 'Incompleto';
        $badge = 'badge-red';
        $barClass = 'is-incomplete';
    } elseif (!$hasDocAdm || !$hasDocAlta || !$coherent) {
        $level = 'PARCIAL';
        $label = 'Parcial';
        $badge = 'badge-amber';
        $barClass = 'is-partial';
    } else {
        $level = 'COMPLETO';
        $label = 'Completo';
        $badge = 'badge-green';
        $barClass = 'is-complete';
    }

    $okCount = 0;
    foreach ($checks as $ch) {
        if ($ch['state'] === 'ok') {
            $okCount++;
        }
    }

    return [
        'level' => $level,
        'label' => $label,
        'badge_class' => $badge,
        'bar_class' => $barClass,
        'score' => $okCount,
        'max_score' => count($checks),
        'checks' => $checks,
    ];
}
