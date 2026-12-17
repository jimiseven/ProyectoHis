<?php
/**
 * Pruebas automatizadas end-to-end del backend PHP (SQLite temporal).
 */

declare(strict_types=1);

$baseDir = dirname(__DIR__);
require_once $baseDir . '/config/database.php';
require_once $baseDir . '/lib/Helpers.php';
require_once $baseDir . '/lib/ClinicalParser.php';
require_once $baseDir . '/lib/Importer.php';
require_once $baseDir . '/lib/DxStats.php';
require_once $baseDir . '/lib/XlsxWriter.php';

// Usar una BD SQLite temporal para no ensuciar la BD de producción/pruebas
$tmpDb = sys_get_temp_dir() . '/uci_test_' . bin2hex(random_bytes(4)) . '.sqlite';
$pdo = new PDO('sqlite:' . $tmpDb, null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('PRAGMA foreign_keys = ON');
init_sqlite_schema($pdo);

// Monkey-patch db_driver behavior via temp config? No: PatientMatcher calls db_driver() which checks config.
// Aseguramos que sin config.php db_driver() retorne 'sqlite'.
assert(db_driver() === 'sqlite', 'Expected sqlite driver in test env');

// 1. Verificar usuario admin / uci2026
$u = $pdo->query("SELECT * FROM users WHERE username = 'admin'")->fetch();
assert($u && password_verify('uci2026', $u['password_hash']), 'Admin password hash check failed');

// 2. Importar lote_2024.json real
$jsonPath = dirname($baseDir) . '/lote_2024.json';
assert(file_exists($jsonPath), "Missing $jsonPath");
$payload = json_decode(file_get_contents($jsonPath), true);
$res = Importer::importEpisodes($pdo, $payload['episodes'], 'lote_2024.json', 'JSON_LOTE', 'admin');
echo "Import 2024 result: imported={$res['imported']}, updated={$res['updated']}, patients={$res['patients_touched']}\n";
assert($res['imported'] === 138, "Expected 138 episodes, got {$res['imported']}");

$epCount = (int)$pdo->query('SELECT COUNT(*) FROM episodes')->fetchColumn();
$patCount = (int)$pdo->query('SELECT COUNT(*) FROM patients')->fetchColumn();
$readmCount = (int)$pdo->query('SELECT COUNT(*) FROM episodes WHERE is_readmission = 1')->fetchColumn();
$cardCount = (int)$pdo->query('SELECT COUNT(*) FROM episodes WHERE is_cardiac_surgery = 1')->fetchColumn();
$deathCount = (int)$pdo->query("SELECT COUNT(*) FROM episodes WHERE stay_status = 'DEFUNCION'")->fetchColumn();
echo "DB totals -> episodes=$epCount, patients=$patCount, readmissions=$readmCount, cardiac=$cardCount, deaths=$deathCount\n";
assert($epCount === 138);
assert($readmCount >= 4);
assert($cardCount >= 25);
assert($deathCount === 10);

// 3. Verificar lectura PHP nativa de .docx real
$sampleDocx = dirname($baseDir, 2) . '/2024/EVOLUCIONES/2. FEBRERO/ALTAS/TERESA VARGAS HIDALGO/NOTA DE ADMISIÓN A UCI 26.02.24.docx';
if (file_exists($sampleDocx)) {
    $parsed = ClinicalParser::parseDocument(basename($sampleDocx), file_get_contents($sampleDocx), 2024, 2);
    echo "PHP DocxReader -> name={$parsed['patient_name']}, age={$parsed['age_years']}, role={$parsed['role']}, dx=" . count($parsed['diagnoses']) . "\n";
    assert($parsed['role'] === 'ADMISION');
    assert(!empty($parsed['diagnoses']));
}

// 4. Verificar lectura PHP nativa de PDF de texto real
$samplePdf = dirname($baseDir, 2) . '/NOTA DE ADMISION A UCI 19.08.23.docx.pdf';
if (file_exists($samplePdf)) {
    $parsedPdf = ClinicalParser::parseDocument(basename($samplePdf), file_get_contents($samplePdf), 2023, 8);
    echo "PHP PdfReader -> name={$parsedPdf['patient_name']}, age={$parsedPdf['age_years']}, sex={$parsedPdf['sex']}, role={$parsedPdf['role']}, dx=" . count($parsedPdf['diagnoses']) . "\n";
    assert(str_contains((string)$parsedPdf['patient_name'], 'ERICA'));
    assert($parsedPdf['age_years'] === 56);
    assert($parsedPdf['sex'] === 'F');
    assert(count($parsedPdf['diagnoses']) >= 4);
}

// 5. Probar reclasificación por palabras clave
$reclass = Importer::reclassifyAllEpisodes($pdo);
assert($reclass === 138);
echo "Reclassified episodes: $reclass\n";

// 6. Verificar observaciones clínicas (prioridad, secundarios, sinónimos, subtipos, pre->postop, neurológicos)
assert(normalize_dx_stat_label('ANTECEDENTES ALERGICO: Ninguno') === null);
assert(normalize_dx_stat_label('MUGUET ORAL') === 'CANDIDIASIS ORAL');
assert(normalize_dx_stat_label('CHOQUE SEPTICO A FOCO PULMONAR') === 'SHOCK SEPTICO');
assert(normalize_dx_stat_label('PO. INMEDIATO DE BYPASS AORTO CORONARIO') === 'REVASCULARIZACION MIOCARDICA / BYPASS CORONARIO');
assert(is_secondary_dx('ARTROSIS') === true);
assert(is_secondary_dx('ENFERMEDAD DE CHAGAS') === true);
assert(is_secondary_dx('BACTERIURIA ASINTOMATICA') === true);
assert(is_secondary_dx('SHOCK SEPTICO') === false);

// Orden de prioridad en empates (Abdomen agudo < Celulitis cervical < Bacteremia < Cetoacidosis < Candidiasis < Anemia < Acidosis)
assert(dx_priority_rank('ABDOMEN AGUDO QUIRURGICO') < dx_priority_rank('CELULITIS CERVICAL'));
assert(dx_priority_rank('CELULITIS CERVICAL') < dx_priority_rank('BACTERIEMIA'));
assert(dx_priority_rank('BACTERIEMIA') < dx_priority_rank('CETOACIDOSIS DIABETICA'));
assert(dx_priority_rank('CETOACIDOSIS DIABETICA') < dx_priority_rank('CANDIDIASIS ORAL'));
assert(dx_priority_rank('CANDIDIASIS ORAL') < dx_priority_rank('ANEMIA'));
assert(dx_priority_rank('ANEMIA') < dx_priority_rank('ACIDOSIS'));

// Sinónimos y subtipos
$synCabg = expand_search_synonyms('puentes');
assert(in_array('revascularizacion', $synCabg['terms'], true));
$synCand = expand_search_synonyms('candidiasis');
assert(in_array('muguet', $synCand['terms'], true));
$synPo = expand_search_synonyms('post opertorio');
assert($synPo['include_postop'] === true);
assert(classify_valve_attributes('PROTESIS MECANICA ON-X AORTICA')['type'] === 'Mecánica');
assert(classify_valve_attributes('PROTESIS BIOLOGICA BRAILE MITRAL')['position'] === 'Mitral');
$vPlastiaOnly = classify_valve_attributes('PLASTIA DE VALVULA TRICUSPIDE');
assert($vPlastiaOnly['is_plastia'] === true && $vPlastiaOnly['is_replacement'] === false && in_array('Plastia Tricúspide', $vPlastiaOnly['plastia_labels'], true));
$vCombo = classify_valve_attributes('REEMPLAZO DE VALVULA AORTICA PROTESIS MECANICA + REEMPLAZO VALVULAR MITRAL');
assert($vCombo['is_replacement'] === true && str_contains($vCombo['position'], 'Combinado'));
assert(extract_cabg_bridges('PUENTE MAMARIA A DESCENDENTE ANTERIOR Y PUENTE VENOSO A OBTUSA MARGINAL') === '2 puentes / Bivascular');
assert(extract_stent_count('ANGIOPLASTIA CORONARIA CON IMPLANTE DE 2 STENTS MEDICADOS') === '2 stents');
// Nuevas reglas correcciones2.pdf: PO.MEDIATO sin espacio, TEC, tumor hipofisario, shock, filtro estricto neuro
assert(normalize_dx_stat_label('PO.MEDIATO DE CRANEOTOMIA MAS EVACUACION DE HEMATOMA') === normalize_dx_stat_label('PO. INMEDIATO DE CRANEOTOMIA MAS EVACUACION DE HEMATOMA'));
assert(normalize_dx_stat_label('TEC MODERADO') === 'TRAUMATISMO CRANEOENCEFALICO');
assert(normalize_dx_stat_label('RESECCION ENDOSCOPICA DE TUMOR HIPOFISIARIO POR VIA TRANSESFENOIDAL por:') === 'TUMOR HIPOFISARIO / SELAR');
assert(classify_shock_types('CHOQUE SEPTICO A FOCO PULMONAR') === ['Shock Séptico']);
assert(dx_matches_clinical_filter('INSUFICIENCIA RESPIRATORIA AGUDA', 'INSUFICIENCIA RESPIRATORIA AGUDA DE ORIGEN NEUROGENICO', 'neuro_surg', '') === false);
assert(dx_matches_clinical_filter('TUMOR HIPOFISARIO / SELAR', 'MACROADENOMA DE HIPOFISIS', 'neuro_surg', '') === true);

// Casos sintéticos: cirugía valvular múltiple + plastia, angioplastia con 2 stents, neuroquirúrgico con comorbilidad cardiaca
$synth = [[
    'episode_key' => '2026/05/TEST_VALV_MULTI',
    'year' => 2026,
    'month' => 5,
    'patient_name' => 'PACIENTE PRUEBA VALVULAR',
    'age_years' => 60,
    'sex' => 'F',
    'is_postoperative' => true,
    'admission_date' => '2026-05-10',
    'discharge_date' => '2026-05-10',
    'los_days' => 0,
    'stay_status' => 'ALTA_UCI',
    'primary_diagnosis' => 'PO INMEDIATO DE REEMPLAZO DE VALVULA AORTICA',
    'admission_diagnoses' => [
        'PO INMEDIATO DE PLASTIA TRICUSPIDE',
        'REEMPLAZO DE VALVULA AORTICA PROTESIS MECANICA ON-X',
        'REEMPLAZO DE VALVULA MITRAL',
        'ARTROSIS',
    ],
    'discharge_diagnoses' => ['NEUMONIA INTRAHOSPITALARIA', 'MUGUET ORAL'],
], [
    'episode_key' => '2026/05/TEST_STENTS',
    'year' => 2026,
    'month' => 5,
    'patient_name' => 'PACIENTE PRUEBA STENT',
    'age_years' => 65,
    'sex' => 'M',
    'is_postoperative' => false,
    'is_cardiac_surgery' => true,
    'admission_date' => '2026-05-12',
    'discharge_date' => '2026-05-14',
    'los_days' => 2,
    'stay_status' => 'ALTA_UCI',
    'primary_diagnosis' => 'INFARTO AGUDO DE MIOCARDIO CON ANGIOPLASTIA CORONARIA 2 STENTS',
    'admission_diagnoses' => [
        'INFARTO AGUDO DE MIOCARDIO',
        'ANGIOPLASTIA CORONARIA CON IMPLANTE DE 2 STENTS',
    ],
    'discharge_diagnoses' => [],
], [
    'episode_key' => '2026/05/TEST_NEURO_SURG',
    'year' => 2026,
    'month' => 5,
    'patient_name' => 'PACIENTE PRUEBA NEURO QX',
    'age_years' => 52,
    'sex' => 'M',
    'is_postoperative' => true,
    'is_cardiac_surgery' => false,
    'admission_date' => '2026-05-15',
    'discharge_date' => '2026-05-18',
    'los_days' => 3,
    'stay_status' => 'ALTA_UCI',
    'primary_diagnosis' => 'PO CRANEOTOMIA POR HEMATOMA SUBDURAL AGUDO',
    'admission_diagnoses' => [
        'PO CRANEOTOMIA POR HEMATOMA SUBDURAL AGUDO',
        'INSUFICIENCIA CARDIACA',
        'SHOCK SEPTICO A FOCO PULMONAR',
    ],
    'discharge_diagnoses' => [],
]];
Importer::importEpisodes($pdo, $synth, 'test_obs', 'JSON_MANUAL', 'admin');
$b2026 = build_dashboard_filters(['year' => '2026', 'month' => '5']);
$eps2026 = fetch_filtered_episodes($pdo, $b2026['whereSql'], $b2026['params'], $b2026['kw_info']);
assert(count($eps2026) === 3);
$valvEp = null;
foreach ($eps2026 as $eRow) {
    if (($eRow['episode_key'] ?? '') === '2026/05/TEST_VALV_MULTI') {
        $valvEp = $eRow;
        break;
    }
}
assert($valvEp !== null);
assert(compute_episode_los_days($valvEp['admission_date'], $valvEp['discharge_date'], $valvEp['los_days']) === 1);
$st2026 = compute_diagnosis_stats($pdo, $eps2026, $b2026['whereSql'], $b2026['params'], $b2026['kw_info']);
// En sub-estadísticas cardíacas: reemplazo vs plastia separados + angioplastia stents + links pids
assert(($st2026['valve_stats']['by_type']['Mecánica']['count'] ?? 0) === 1);
assert(!empty($st2026['valve_stats']['by_type']['Mecánica']['pids']));
assert(($st2026['plastia_stats']['total'] ?? 0) === 1);
assert(($st2026['angio_stats']['total'] ?? 0) === 1 && ($st2026['angio_stats']['by_stents']['2 stents']['count'] ?? 0) === 1);
// Sub-estadística Shock y pacientes asociados en barras mensuales
assert(($st2026['shock_stats']['total'] ?? 0) === 1 && ($st2026['shock_stats']['by_type']['Shock Séptico']['count'] ?? 0) === 1);
$mTop = build_top_dx_for_month_map($st2026['month_dx_patients']['2026-05'] ?? [], 3, 10, $st2026['patient_names'] ?? []);
assert(!empty($mTop) && !empty($mTop[0]['patients_list'][0]['id']));
// Filtro neuroquirúrgico estricto omite diagnósticos cardiológicos o shock no neurológicos
$bNeuro = build_dashboard_filters(['year' => '2026', 'month' => '5', 'clinical_group' => 'neuro_surg']);
$epsNeuro = fetch_filtered_episodes($pdo, $bNeuro['whereSql'], $bNeuro['params'], $bNeuro['kw_info']);
$stNeuro = compute_diagnosis_stats($pdo, $epsNeuro, $bNeuro['whereSql'], $bNeuro['params'], $bNeuro['kw_info'], false, 'neuro_surg');
$neuroDxNames = array_column($stNeuro['ranked_dx'], 'dx');
assert(in_array('HEMATOMA SUBDURAL', $neuroDxNames, true));
assert(!in_array('INSUFICIENCIA CARDIACA', $neuroDxNames, true));
assert(!in_array('SHOCK SEPTICO', $neuroDxNames, true));
// Búsqueda por candidiasis encuentra muguet oral en diagnoses
$bCand = build_dashboard_filters(['kw' => 'candidiasis']);
$epsCand = fetch_filtered_episodes($pdo, $bCand['whereSql'], $bCand['params'], $bCand['kw_info']);
assert(count($epsCand) >= 1);

// 7. Jerarquía Shock (4 tipos + subtipos Distributivo) y negación
$shMix = classify_shock_hierarchy('SHOCK MIXTO (CARDIOGENICO + VASOPLEJICO + SEPTICO)');
assert($shMix['matched'] === true);
assert(in_array('Shock Cardiogénico', $shMix['main'], true));
assert(in_array('Shock Distributivo', $shMix['main'], true));
assert(in_array('Shock Séptico', $shMix['distributivo_subs'], true));
assert(in_array('Shock Vasopléjico', $shMix['distributivo_subs'], true));
$shNeg = classify_shock_hierarchy('Sin signos de shock cardiogénico al examen.');
assert($shNeg['matched'] === false);

// Normalización Procedencia (Dr. Mamani)
assert(normalize_origin_service('Piso 4B Medicina Interna') === 'Salas de Internación');
assert(normalize_origin_service('Emergencias Adultos') === 'Emergencias');
assert(normalize_origin_service('Quirófano Central') === 'Quirófano');
assert(normalize_origin_service('Sala de Hemodinamia y Angiografía') === 'Angiografía / Hemodinamia');
assert(normalize_origin_service('Derivado de Hospital Obrero CNS') === 'Otra Institución');

// 8. Regresión Observación 3: apellido CHOQUE vs kw=shock + tooltip estricto en Abril 2026 + filtros Mamani
$shockObsCases = [[
    'episode_key' => '2026/04/TERESA_CHOQUE_NO_SHOCK',
    'year' => 2026,
    'month' => 4,
    'patient_name' => 'TERESA BAUTISTA CHOQUE',
    'age_years' => 64,
    'sex' => 'F',
    'origin_service' => 'Piso 3',
    'is_postoperative' => true,
    'is_cardiac_surgery' => true,
    'admission_date' => '2026-04-02',
    'discharge_date' => '2026-04-07',
    'los_days' => 5,
    'stay_status' => 'ALTA_UCI',
    'primary_diagnosis' => 'PO REEMPLAZO DE VALVULA MITRAL',
    'admission_diagnoses' => ['PO REEMPLAZO DE VALVULA MITRAL', 'INJURIA RENAL AGUDA'],
    'discharge_diagnoses' => [],
    'clinical_excerpt' => 'Paciente TERESA BAUTISTA CHOQUE en postoperatorio estable.',
], [
    'episode_key' => '2026/04/PACIENTE_REAL_SHOCK',
    'year' => 2026,
    'month' => 4,
    'patient_name' => 'JUAN CARLOS SHOCK CARDIO',
    'age_years' => 70,
    'sex' => 'M',
    'origin_service' => 'Quirófano Central',
    'is_postoperative' => true,
    'is_cardiac_surgery' => true,
    'admission_date' => '2026-04-10',
    'discharge_date' => '2026-04-15',
    'los_days' => 5,
    'stay_status' => 'ALTA_UCI',
    'primary_diagnosis' => 'SHOCK CARDIOGENICO',
    'admission_diagnoses' => ['REEMPLAZO DE VALVULA MITRAL', 'INJURIA RENAL AGUDA', 'SHOCK CARDIOGENICO'],
    'discharge_diagnoses' => [],
    'clinical_excerpt' => 'Paciente cursa con shock cardiogenico severo y shock vasoplejico.',
]];
Importer::importEpisodes($pdo, $shockObsCases, 'test_obs_new', 'JSON_MANUAL', 'admin');

$bShockApr = build_dashboard_filters(['year' => '2026', 'month' => '4', 'kw' => 'shock']);
$epsShockApr = fetch_filtered_episodes($pdo, $bShockApr['whereSql'], $bShockApr['params'], $bShockApr['kw_info'], $bShockApr['filters']);
assert(count($epsShockApr) === 1, 'Apellido CHOQUE no debe coincidir con kw=shock');
assert($epsShockApr[0]['canonical_name'] === 'JUAN CARLOS SHOCK CARDIO');

$stShockApr = compute_diagnosis_stats($pdo, $epsShockApr, $bShockApr['whereSql'], $bShockApr['params'], $bShockApr['kw_info']);
$aprDxLabels = array_column($stShockApr['ranked_dx'], 'dx');
assert(in_array('SHOCK CARDIOGENICO', $aprDxLabels, true));
assert(!in_array('REEMPLAZO DE VALVULA MITRAL', $aprDxLabels, true), 'Tooltip/Top10 de kw=shock NO debe filtrar REEMPLAZO DE VALVULA MITRAL');
assert(!in_array('INJURIA RENAL AGUDA', $aprDxLabels, true), 'Tooltip/Top10 de kw=shock NO debe filtrar INJURIA RENAL AGUDA');
assert(!empty($stShockApr['shock_stats']['hierarchy']) && count($stShockApr['shock_stats']['hierarchy']) >= 4);

// Búsqueda explícita del apellido "choque" sí debe encontrar a TERESA BAUTISTA CHOQUE
$bSurname = build_dashboard_filters(['year' => '2026', 'month' => '4', 'kw' => 'choque']);
$epsSurname = fetch_filtered_episodes($pdo, $bSurname['whereSql'], $bSurname['params'], $bSurname['kw_info'], $bSurname['filters']);
$surnamesFound = array_column($epsSurname, 'canonical_name');
assert(in_array('TERESA BAUTISTA CHOQUE', $surnamesFound, true));

// Filtros Dr. Mamani: age_min/max, los_min/max, origin_service
$bMamani = build_dashboard_filters(['year' => '2026', 'month' => '4', 'age_min' => '68', 'los_min' => '4', 'origin_service' => 'Quirófano']);
$epsMamani = fetch_filtered_episodes($pdo, $bMamani['whereSql'], $bMamani['params'], $bMamani['kw_info'], $bMamani['filters']);
assert(count($epsMamani) === 1 && $epsMamani[0]['canonical_name'] === 'JUAN CARLOS SHOCK CARDIO');

// 9. Validación OOXML estricta de XlsxWriter (<autoFilter> ANTES de <mergeCells>)
$tmpXlsx = sys_get_temp_dir() . '/uci_test_' . bin2hex(random_bytes(4)) . '.xlsx';
XlsxWriter::writeToFile(
    $tmpXlsx,
    ['#', 'Paciente', 'Diagnóstico'],
    [[1, 'PACIENTE UNO', 'SHOCK SEPTICO']],
    [6, 30, 40],
    'BANNER PRUEBA'
);
assert(file_exists($tmpXlsx) && filesize($tmpXlsx) > 500);
$z = new ZipArchive();
assert($z->open($tmpXlsx) === true);
$sheetXml = (string)$z->getFromName('xl/worksheets/sheet1.xml');
$stylesXml = (string)$z->getFromName('xl/styles.xml');
$wbXml = (string)$z->getFromName('xl/workbook.xml');
$z->close();
@unlink($tmpXlsx);
$afPos = strpos($sheetXml, '<autoFilter ');
$mcPos = strpos($sheetXml, '<mergeCells ');
assert($afPos !== false && $mcPos !== false && $afPos < $mcPos, 'OOXML invalido: autoFilter debe ir antes de mergeCells');
assert(str_contains($sheetXml, '<dimension ') && str_contains($sheetXml, '<sheetFormatPr '));
assert(str_contains($stylesXml, '<cellStyles ') && str_contains($wbXml, '<bookViews>'));

// 10. Pruebas v2: Control por Nota de Alta, migración SQLite legacy, prioridad DISCHARGE y filtros de terapias
$v2Cases = [[
    'episode_key' => '2025/12/TEST_V2_ALTA_ENE',
    'year' => 2025,
    'month' => 12,
    'patient_name' => 'ROBERTO ALTA ENERO',
    'age_years' => 61,
    'sex' => 'M',
    'origin_service' => 'Emergencias',
    'is_postoperative' => false,
    'admission_date' => '2025-12-28',
    'discharge_date' => '2026-01-05',
    'los_days' => 8,
    'stay_status' => 'ALTA_UCI',
    'has_formal_alta' => true,
    'primary_diagnosis' => 'SEPSIS ABDOMINAL RESUELTA',
    'admission_diagnoses' => ['INSUFICIENCIA RESPIRATORIA AGUDA'],
    'discharge_diagnoses' => ['SEPSIS ABDOMINAL RESUELTA', 'NEUMONIA INTRAHOSPITALARIA'],
    'has_vasoactives' => true,
    'vasoactives_list' => 'Noradrenalina',
    'has_antibiotics' => true,
    'antibiotics_list' => 'Meropenem, Vancomicina',
    'has_sedoanalgesia' => true,
    'sedoanalgesia_list' => 'Fentanilo',
    'has_mechanical_vent' => true,
    'ventilation_mode' => 'VMI (Ventilación Mecánica Invasiva)',
    'indications_count' => 4,
    'therapies_summary' => 'VMI | Vasoactivos: Noradrenalina | ATB: Meropenem, Vancomicina | Sedo: Fentanilo',
], [
    'episode_key' => '2026/01/TEST_V2_SIN_ALTA',
    'year' => 2026,
    'month' => 1,
    'patient_name' => 'SOFIA PENDIENTE ALTA',
    'age_years' => 48,
    'sex' => 'F',
    'origin_service' => 'Salas de Internación',
    'admission_date' => '2026-01-10',
    'discharge_date' => null,
    'los_days' => 2,
    'stay_status' => 'SIN_ALTA_REGISTRADA',
    'has_formal_alta' => false,
    'primary_diagnosis' => 'CRISIS HIPERTENSIVA',
    'admission_diagnoses' => ['CRISIS HIPERTENSIVA'],
    'discharge_diagnoses' => [],
]];
Importer::importEpisodes($pdo, $v2Cases, 'test_v2', 'JSON_MANUAL', 'admin');

// A1: Alta en 2026-01-05 contabiliza el episodio en year=2026, month=1
$epV2Alta = $pdo->query("SELECT year, month, admission_year, admission_month, discharge_year, discharge_month, has_formal_alta, has_vasoactives FROM episodes WHERE episode_key='2025/12/TEST_V2_ALTA_ENE'")->fetch();
assert((int)$epV2Alta['year'] === 2026 && (int)$epV2Alta['month'] === 1, 'Alta de enero debe contabilizarse en 2026-01');
assert((int)$epV2Alta['admission_year'] === 2025 && (int)$epV2Alta['admission_month'] === 12);
assert((int)$epV2Alta['discharge_year'] === 2026 && (int)$epV2Alta['discharge_month'] === 1);
assert((int)$epV2Alta['has_formal_alta'] === 1 && (int)$epV2Alta['has_vasoactives'] === 1);

// A2: Diagnóstico de Alta prevalece sobre Admisión en stats de 2026-01
$bJan26 = build_dashboard_filters(['year' => '2026', 'month' => '1', 'has_alta' => 'formal', 'therapy' => 'vasoactives']);
$epsJan26 = fetch_filtered_episodes($pdo, $bJan26['whereSql'], $bJan26['params'], $bJan26['kw_info'], $bJan26['filters']);
assert(count($epsJan26) === 1 && $epsJan26[0]['canonical_name'] === 'ROBERTO ALTA ENERO');
$stJan26 = compute_diagnosis_stats($pdo, $epsJan26, $bJan26['whereSql'], $bJan26['params'], $bJan26['kw_info']);
$janDxNames = array_column($stJan26['ranked_dx'], 'dx');
assert(in_array('SEPSIS ABDOMINAL', $janDxNames, true) || in_array('SEPSIS', $janDxNames, true), 'Debe tomar diagnostico de DISCHARGE');
assert(!in_array('INSUFICIENCIA RESPIRATORIA AGUDA', $janDxNames, true), 'Admision no debe sobreescribir cuando existe Nota de Alta');
assert(($stJan26['therapy_stats']['formal_alta']['count'] ?? 0) === 1);
assert(($stJan26['therapy_stats']['vasoactives']['count'] ?? 0) === 1);
assert(($stJan26['therapy_stats']['antibiotics']['count'] ?? 0) === 1);
assert(($stJan26['therapy_stats']['ventilation']['count'] ?? 0) === 1);

// Filtro sin nota de alta formal
$bPend = build_dashboard_filters(['year' => '2026', 'month' => '1', 'has_alta' => 'pending']);
$epsPend = fetch_filtered_episodes($pdo, $bPend['whereSql'], $bPend['params'], $bPend['kw_info'], $bPend['filters']);
assert(count($epsPend) === 1 && $epsPend[0]['canonical_name'] === 'SOFIA PENDIENTE ALTA');

// A3: PHP ClinicalParser::extractDocTherapies con negación clínica y detección positiva
$thPhpNeg = ClinicalParser::extractDocTherapies('Paciente sin requerimiento de vasoactivos, sin ventilacion mecanica.');
assert(empty($thPhpNeg['vasoactives']) && (int)$thPhpNeg['vent_tier'] !== 4);
$thPhpPos = ClinicalParser::extractDocTherapies('VMI ACV, Noradrenalina BIC, Meropenem 1g EV, Fentanilo perfusion.');
assert(in_array('Noradrenalina', $thPhpPos['vasoactives'], true));
assert(in_array('Meropenem', $thPhpPos['antibiotics'], true));
assert(in_array('Fentanilo', $thPhpPos['sedoanalgesia'], true));
assert((int)$thPhpPos['vent_tier'] === 4);

// Migración automática de esquema SQLite v1 -> v2
$legacyDb = sys_get_temp_dir() . '/uci_legacy_' . bin2hex(random_bytes(4)) . '.sqlite';
$legacyPdo = new PDO('sqlite:' . $legacyDb);
$legacyPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$legacyPdo->exec('CREATE TABLE patients (id INTEGER PRIMARY KEY AUTOINCREMENT, normalized_name TEXT UNIQUE, canonical_name TEXT, phonetic_key TEXT, document_id TEXT)');
$legacyPdo->exec('CREATE TABLE episodes (id INTEGER PRIMARY KEY AUTOINCREMENT, episode_key TEXT UNIQUE, patient_id INTEGER, year INTEGER, month INTEGER, stay_status TEXT, is_cardiac_surgery INTEGER DEFAULT 0, is_readmission INTEGER DEFAULT 0, needs_review INTEGER DEFAULT 0, admission_date TEXT, batch_id INTEGER)');
$legacyPdo->exec('CREATE TABLE diagnoses (id INTEGER PRIMARY KEY AUTOINCREMENT, episode_id INTEGER, phase TEXT, normalized_dx TEXT, category TEXT)');
$legacyPdo->exec('CREATE TABLE episode_documents (id INTEGER PRIMARY KEY AUTOINCREMENT, episode_id INTEGER, file_md5 TEXT)');
ensure_sqlite_indexes($legacyPdo);
$colsLegacy = array_column($legacyPdo->query('PRAGMA table_info(episodes)')->fetchAll(), 'name');
assert(in_array('has_formal_alta', $colsLegacy, true) && in_array('has_vasoactives', $colsLegacy, true) && in_array('therapies_summary', $colsLegacy, true));
$legacyPdo = null;
@unlink($legacyDb);

@unlink($tmpDb);
echo "ALL PHP E2E TESTS PASSED!\n";
