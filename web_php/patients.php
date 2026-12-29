<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/lib/Helpers.php';
require_once __DIR__ . '/lib/Importer.php';
require_once __DIR__ . '/lib/DxStats.php';
require_once __DIR__ . '/lib/XlsxWriter.php';

require_login();
$pdo = get_db();

// Fusión manual de dos pacientes
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'merge') {
    verify_csrf();
    $keepId = (int)($_POST['keep_id'] ?? 0);
    $mergeId = (int)($_POST['merge_id'] ?? 0);
    if ($keepId > 0 && $mergeId > 0 && $keepId !== $mergeId) {
        $chk = $pdo->prepare('SELECT COUNT(*) FROM patients WHERE id IN (?, ?)');
        $chk->execute([$keepId, $mergeId]);
        if ((int)$chk->fetchColumn() === 2) {
            Importer::mergePatients($pdo, $keepId, $mergeId);
            set_flash('success', "Pacientes fusionados correctamente en el perfil #$keepId.");
        } else {
            set_flash('error', 'Alguno de los IDs de paciente no existe.');
        }
    } else {
        set_flash('error', 'Selecciona dos IDs de pacientes válidos y distintos.');
    }
    header('Location: patients.php?repeats=1');
    exit;
}

$q = trim((string)($_GET['q'] ?? ''));
$year = trim((string)($_GET['year'] ?? ''));
$month = trim((string)($_GET['month'] ?? ''));
$monthTo = trim((string)($_GET['month_to'] ?? ''));
$alertFilter = trim((string)($_GET['alert'] ?? ''));
$onlyRepeats = !empty($_GET['repeats']);
$ageMin = (isset($_GET['age_min']) && trim((string)$_GET['age_min']) !== '' && is_numeric($_GET['age_min']))
    ? (string)max(0, (int)$_GET['age_min']) : '';
$ageMax = (isset($_GET['age_max']) && trim((string)$_GET['age_max']) !== '' && is_numeric($_GET['age_max']))
    ? (string)max(0, (int)$_GET['age_max']) : '';
$losMin = (isset($_GET['los_min']) && trim((string)$_GET['los_min']) !== '' && is_numeric($_GET['los_min']))
    ? (string)max(0, (int)$_GET['los_min']) : '';
$losMax = (isset($_GET['los_max']) && trim((string)$_GET['los_max']) !== '' && is_numeric($_GET['los_max']))
    ? (string)max(0, (int)$_GET['los_max']) : '';
$originService = trim((string)($_GET['origin_service'] ?? ''));
$hasAlta = trim((string)($_GET['has_alta'] ?? ''));
$therapy = trim((string)($_GET['therapy'] ?? ''));
$extraEpFilters = [
    'age_min' => $ageMin,
    'age_max' => $ageMax,
    'los_min' => $losMin,
    'los_max' => $losMax,
    'origin_service' => $originService,
    'has_alta' => $hasAlta,
    'therapy' => $therapy,
];
$hasExtraEpFilters = ($ageMin !== '' || $ageMax !== '' || $losMin !== '' || $losMax !== '' || $originService !== '' || $hasAlta !== '' || $therapy !== '');
$pidsRaw = trim((string)($_GET['pids'] ?? ''));
$pidFilter = [];
if ($pidsRaw !== '') {
    foreach (explode(',', $pidsRaw) as $pPart) {
        $pInt = (int)trim($pPart);
        if ($pInt > 0) {
            $pidFilter[$pInt] = $pInt;
        }
    }
}
$sortMode = (string)($_GET['sort'] ?? 'episodes_desc');
if (!in_array($sortMode, ['episodes_desc', 'admission_desc', 'admission_asc', 'los_desc', 'name_asc'], true)) {
    $sortMode = 'episodes_desc';
}

$yearsAvail = $pdo->query('SELECT DISTINCT year FROM episodes WHERE year IS NOT NULL ORDER BY year DESC')->fetchAll(PDO::FETCH_COLUMN);
$ruleRows = $pdo->query('SELECT category_name, color, is_cardiac_surgery FROM keyword_rules ORDER BY is_cardiac_surgery DESC, category_name ASC')->fetchAll();
$categoryColors = [];
foreach ($ruleRows as $rr) {
    $categoryColors[$rr['category_name']] = $rr['color'] ?: '#2563eb';
}

$yearFilterActive = ($year !== '' && ctype_digit($year));
$mFromValid = ($month !== '' && ctype_digit($month) && (int)$month >= 1 && (int)$month <= 12);
$mToValid = ($monthTo !== '' && ctype_digit($monthTo) && (int)$monthTo >= 1 && (int)$monthTo <= 12);
$epFilterActive = $yearFilterActive || $mFromValid || $mToValid || $hasExtraEpFilters;

$joinType = $epFilterActive ? 'INNER JOIN' : 'LEFT JOIN';
$sqlParams = [];
$epJoinCond = 'e.patient_id = p.id';
if ($yearFilterActive) {
    $epJoinCond .= ' AND e.year = ?';
    $sqlParams[] = (int)$year;
}
if ($mFromValid && $mToValid) {
    $mFrom = (int)$month;
    $mTo = (int)$monthTo;
    $epJoinCond .= $mFrom <= $mTo ? ' AND e.month BETWEEN ? AND ?' : ' AND (e.month >= ? OR e.month <= ?)';
    $sqlParams[] = $mFrom;
    $sqlParams[] = $mTo;
} elseif ($mFromValid) {
    $epJoinCond .= ' AND e.month = ?';
    $sqlParams[] = (int)$month;
} elseif ($mToValid) {
    $epJoinCond .= ' AND e.month <= ?';
    $sqlParams[] = (int)$monthTo;
}

$periodParts = [];
if ($yearFilterActive) $periodParts[] = 'Año ' . $year;
if ($mFromValid && $mToValid) {
    $periodParts[] = month_name_es((int)$month) . ' a ' . month_name_es((int)$monthTo);
} elseif ($mFromValid) {
    $periodParts[] = month_name_es((int)$month);
} elseif ($mToValid) {
    $periodParts[] = 'Hasta ' . month_name_es((int)$monthTo);
}
$periodLabel = $periodParts ? implode(' · ', $periodParts) : 'Todos';

$wherePidSql = '';
if ($pidFilter) {
    $pidList = array_values($pidFilter);
    $wherePidSql = 'WHERE p.id IN (' . implode(',', array_fill(0, count($pidList), '?')) . ')';
    $sqlParams = array_merge($sqlParams, $pidList);
}

$sql = "
    SELECT p.id AS p_id, p.canonical_name, p.document_id, p.sex, p.birth_year_est,
           e.id AS ep_id, e.year, e.month, e.admission_date, e.discharge_date, e.los_days,
           e.stay_status, e.is_cardiac_surgery, e.is_postoperative, e.age_at_admission, e.origin_service,
           e.has_formal_alta, e.needs_review, e.review_reasons, e.folder_paths, e.episode_sequence,
           e.has_vasoactives, e.vasoactives_list, e.has_antibiotics, e.antibiotics_list,
           e.has_sedoanalgesia, e.sedoanalgesia_list, e.has_mechanical_vent, e.ventilation_mode, e.therapies_summary,
           e.primary_diagnosis, e.categories_cache, e.keywords_cache, e.clinical_excerpt
    FROM patients p
    $joinType episodes e ON $epJoinCond
    $wherePidSql
    ORDER BY p.id ASC, COALESCE(e.discharge_date, e.admission_date, '1900-01-01') ASC, e.id ASC
";
$st = $pdo->prepare($sql);
$st->execute($sqlParams);

$allEpDocs = [];
foreach ($pdo->query('SELECT id, episode_id, filename, rel_path, doc_role, doc_date FROM episode_documents ORDER BY doc_date ASC, id ASC') as $dRow) {
    $allEpDocs[(int)$dRow['episode_id']][] = $dRow;
}

$allEpDx = [];
if ($q !== '') {
    foreach ($pdo->query('SELECT episode_id, raw_text FROM diagnoses') as $dr) {
        $allEpDx[(int)$dr['episode_id']][] = (string)$dr['raw_text'];
    }
}

$grouped = [];
while ($r = $st->fetch()) {
    $pid = (int)$r['p_id'];
    if (!isset($grouped[$pid])) {
        $grouped[$pid] = [
            'id' => $pid,
            'canonical_name' => $r['canonical_name'],
            'document_id' => $r['document_id'],
            'sex' => $r['sex'] ?: 'UNKNOWN',
            'birth_year_est' => $r['birth_year_est'] !== null ? (int)$r['birth_year_est'] : null,
            'total_episodes' => 0,
            'age' => null,
            'last_admission' => null,
            'last_admission_ym' => null,
            'last_admission_sort' => '0000-00-00',
            'last_discharge' => null,
            'last_los_days' => null,
            'total_los_days' => null,
            'has_death' => false,
            'is_cardiac' => false,
            'is_postop' => false,
            'categories' => [],
            'dx_texts' => [],
            'last_primary_dx' => null,
            'has_formal_alta' => false,
            'has_vaso' => false,
            'has_abx' => false,
            'has_sedo' => false,
            'has_vmi' => false,
            'vaso_items' => [],
            'abx_items' => [],
            'sedo_items' => [],
            'vent_modes' => [],
            'ep_rows' => [],
        ];
    }

    if ($r['ep_id'] === null) {
        continue;
    }
    if ($hasExtraEpFilters && !episode_matches_extra_filters($r, $extraEpFilters)) {
        continue;
    }

    $g = &$grouped[$pid];
    $g['total_episodes']++;
    $g['ep_rows'][] = [
        'id' => (int)$r['ep_id'],
        'admission_date' => $r['admission_date'],
        'discharge_date' => $r['discharge_date'],
        'los_days' => $r['los_days'],
        'stay_status' => $r['stay_status'],
        'has_formal_alta' => $r['has_formal_alta'],
        'needs_review' => $r['needs_review'],
        'review_reasons' => $r['review_reasons'],
        'folder_paths' => $r['folder_paths'],
        'episode_sequence' => $r['episode_sequence'],
    ];

    if ($r['age_at_admission'] !== null) {
        $g['age'] = (int)$r['age_at_admission'];
    } elseif ($g['age'] === null && $g['birth_year_est'] !== null && $r['year'] !== null) {
        $g['age'] = max(0, (int)$r['year'] - $g['birth_year_est']);
    }

    $epLosDays = compute_episode_los_days($r['admission_date'] ?? null, $r['discharge_date'] ?? null, $r['los_days'] ?? null);
    $ym = ($r['year'] && $r['month']) ? sprintf('%04d-%02d', (int)$r['year'], (int)$r['month']) : null;
    $epSortDate = !empty($r['discharge_date']) ? (string)$r['discharge_date'] : (!empty($r['admission_date']) ? (string)$r['admission_date'] : ($ym ? $ym . '-01' : '0000-00-00'));
    if ($g['total_episodes'] === 1 || strcmp($epSortDate, $g['last_admission_sort']) >= 0) {
        $g['last_admission_sort'] = $epSortDate;
        $g['last_admission'] = $r['admission_date'] ?: null;
        $g['last_admission_ym'] = $ym;
        $g['last_discharge'] = $r['discharge_date'] ?: null;
        $g['last_los_days'] = $epLosDays;
        if (!empty($r['primary_diagnosis'])) {
            $g['last_primary_dx'] = $r['primary_diagnosis'];
        }
    }
    if (!empty($r['has_formal_alta'])) $g['has_formal_alta'] = true;
    if (!empty($r['has_vasoactives'])) $g['has_vaso'] = true;
    if (!empty($r['has_antibiotics'])) $g['has_abx'] = true;
    if (!empty($r['has_sedoanalgesia'])) $g['has_sedo'] = true;
    if (!empty($r['has_mechanical_vent'])) $g['has_vmi'] = true;
    foreach (explode(',', (string)($r['vasoactives_list'] ?? '')) as $vi) { $vi = trim($vi); if ($vi !== '') $g['vaso_items'][$vi] = true; }
    foreach (explode(',', (string)($r['antibiotics_list'] ?? '')) as $ai) { $ai = trim($ai); if ($ai !== '') $g['abx_items'][$ai] = true; }
    foreach (explode(',', (string)($r['sedoanalgesia_list'] ?? '')) as $si) { $si = trim($si); if ($si !== '') $g['sedo_items'][$si] = true; }
    if (!empty($r['ventilation_mode'])) $g['vent_modes'][(string)$r['ventilation_mode']] = true;

    if ($epLosDays !== null) {
        $g['total_los_days'] = ($g['total_los_days'] ?? 0) + $epLosDays;
    }
    if ($r['stay_status'] === 'DEFUNCION') {
        $g['has_death'] = true;
    }
    if (!empty($r['is_cardiac_surgery'])) {
        $g['is_cardiac'] = true;
        $g['categories']['Cirugía Cardíaca'] = true;
    }
    if (!empty($r['is_postoperative'])) {
        $g['is_postop'] = true;
    }
    if (!empty($r['categories_cache'])) {
        foreach (explode(',', (string)$r['categories_cache']) as $cat) {
            $cat = trim($cat);
            if ($cat !== '') {
                $g['categories'][$cat] = true;
            }
        }
    }
    if (!empty($r['primary_diagnosis'])) {
        $g['dx_texts'][] = (string)$r['primary_diagnosis'];
    }
    if (!empty($r['keywords_cache'])) {
        $g['dx_texts'][] = (string)$r['keywords_cache'];
    }
    if (!empty($r['therapies_summary'])) {
        $g['dx_texts'][] = (string)$r['therapies_summary'];
    }
    if ($q !== '') {
        foreach ($allEpDx[(int)$r['ep_id']] ?? [] as $dTxt) {
            $g['dx_texts'][] = $dTxt;
        }
        if (!empty($r['clinical_excerpt'])) {
            $g['dx_texts'][] = mb_substr((string)$r['clinical_excerpt'], 0, 3500, 'UTF-8');
        }
    }
    unset($g);
}

$kwInfoP = expand_search_synonyms($q);
$patients = [];
foreach ($grouped as $p) {
    if ($epFilterActive && $p['total_episodes'] === 0) {
        continue;
    }
    $cats = array_keys($p['categories']);
    if ($onlyRepeats && $p['total_episodes'] < 2) {
        continue;
    }
    if ($alertFilter === 'DEFUNCION' && !$p['has_death']) {
        continue;
    }
    if ($alertFilter === 'CARDIAC' && !$p['is_cardiac']) {
        continue;
    }
    if ($alertFilter === 'NEURO_SURG' && (!in_array('Neurológico / Neuroquirúrgico', $cats, true) || !$p['is_postop'])) {
        continue;
    }
    if ($alertFilter === 'NEURO_NONSURG' && (!in_array('Neurológico / Neuroquirúrgico', $cats, true) || $p['is_postop'])) {
        continue;
    }
    if ($alertFilter !== '' && !in_array($alertFilter, ['DEFUNCION', 'CARDIAC', 'NEURO_SURG', 'NEURO_NONSURG'], true) && !in_array($alertFilter, $cats, true)) {
        continue;
    }
    if (!empty($kwInfoP['terms'])) {
        $matchedKw = !empty($kwInfoP['include_postop']) && $p['is_postop'];
        if (!$matchedKw) {
            $matchedKw = identity_matches_kw((string)$p['canonical_name'], (string)($p['document_id'] ?? ''), $kwInfoP);
        }
        if (!$matchedKw) {
            $clinicalTextP = implode(' ', $p['dx_texts']) . ' ' . implode(' ', $cats);
            $matchedKw = clinical_text_matches_kw($clinicalTextP, $kwInfoP);
        }
        if (!$matchedKw) {
            continue;
        }
    }

    $alertsList = [];
    if ($p['has_death']) {
        $alertsList[] = 'Fallecido';
    }
    foreach ($cats as $c) {
        $alertsList[] = $c;
    }
    $p['categories_list'] = $cats;
    $p['alerts_text'] = implode(' | ', $alertsList);
    $patients[] = $p;
}

usort($patients, static function (array $a, array $b) use ($sortMode): int {
    return match ($sortMode) {
        'admission_desc' => strcmp($b['last_admission_sort'], $a['last_admission_sort']) ?: strcmp($a['canonical_name'], $b['canonical_name']),
        'admission_asc' => strcmp(
            $a['last_admission_sort'] === '0000-00-00' ? '9999-12-31' : $a['last_admission_sort'],
            $b['last_admission_sort'] === '0000-00-00' ? '9999-12-31' : $b['last_admission_sort']
        ) ?: strcmp($a['canonical_name'], $b['canonical_name']),
        'los_desc' => (($b['total_los_days'] ?? -1) <=> ($a['total_los_days'] ?? -1)) ?: strcmp($a['canonical_name'], $b['canonical_name']),
        'name_asc' => strcmp($a['canonical_name'], $b['canonical_name']),
        default => ($b['total_episodes'] <=> $a['total_episodes'])
            ?: strcmp($b['last_admission_sort'], $a['last_admission_sort'])
            ?: strcmp($a['canonical_name'], $b['canonical_name']),
    };
});

$filterMeta = describe_active_filters([
    'year' => $year,
    'month' => $month,
    'month_to' => $monthTo,
    'q' => $q,
    'alert' => $alertFilter,
    'repeats' => $onlyRepeats,
    'age_min' => $ageMin,
    'age_max' => $ageMax,
    'los_min' => $losMin,
    'los_max' => $losMax,
    'origin_service' => $originService,
    'has_alta' => $hasAlta,
    'therapy' => $therapy,
], $_GET, 'patients.php');
$filterSummary = $filterMeta['summary'];
$filterChips = $filterMeta['chips'];
if ($pidFilter) {
    $noPidsGet = $_GET;
    unset($noPidsGet['pids'], $noPidsGet['export']);
    $noPidsUrl = 'patients.php' . ($noPidsGet ? '?' . http_build_query($noPidsGet) : '');
    $chipLbl = 'Subgrupo seleccionado (' . count($pidFilter) . ' pac.)';
    array_unshift($filterChips, ['label' => $chipLbl, 'url' => $noPidsUrl]);
    $filterSummary = $chipLbl . ($filterSummary !== 'Todos los registros (sin filtros)' ? ' · ' . $filterSummary : '');
}

$exportMode = $_GET['export'] ?? '';
if ($exportMode === 'xlsx' || $exportMode === 'csv') {
    $headers = [
        '#',
        'ID Paciente',
        'Nombre',
        'CI / HCL',
        'Sexo',
        'Edad',
        'Periodo Filtro',
        'N° Ingresos',
        'Último Ingreso',
        'Último Egreso',
        'Días Estadía UTI (Total)',
        'Días Último Ingreso',
        'Fallecido',
        'Nota Alta Formal',
        'Soporte Ventilatorio',
        'Vasoactivos',
        'Antibióticos',
        'Sedoanalgesia',
        'Alertas / Categorías',
        'Último Diagnóstico Principal',
    ];
    $exportRows = [];
    foreach ($patients as $idx => $p) {
        $lastAdm = $p['last_admission'] ?: ($p['last_admission_ym'] ?: '');
        $ventStr = $p['vent_modes'] ? implode(' / ', array_keys($p['vent_modes'])) : ($p['has_vmi'] ? 'VMI' : '');
        $exportRows[] = [
            $idx + 1,
            $p['id'],
            $p['canonical_name'],
            $p['document_id'] ?: '',
            $p['sex'],
            $p['age'] !== null ? $p['age'] : '',
            $periodLabel,
            $p['total_episodes'],
            $lastAdm,
            $p['last_discharge'] ?: '',
            $p['total_los_days'] !== null ? $p['total_los_days'] : '',
            $p['last_los_days'] !== null ? $p['last_los_days'] : '',
            $p['has_death'] ? 'SI' : 'NO',
            $p['has_formal_alta'] ? 'SI' : 'Pendiente',
            $ventStr,
            implode(', ', array_keys($p['vaso_items'])),
            implode(', ', array_keys($p['abx_items'])),
            implode(', ', array_keys($p['sedo_items'])),
            $p['alerts_text'],
            $p['last_primary_dx'] ?: '',
        ];
    }

    $fileSuffix = ($yearFilterActive ? '_' . $year : '_todos')
        . ($mFromValid ? '_m' . $month : '')
        . ($mToValid ? '-' . $monthTo : '')
        . '_' . $sortMode;
    if ($exportMode === 'xlsx') {
        $banner = 'REPORTE DE PACIENTES UCI — Filtros: ' . $filterSummary . ' (' . count($exportRows) . ' pacientes)';
        XlsxWriter::download(
            'reporte_pacientes_uci' . $fileSuffix . '.xlsx',
            $headers,
            $exportRows,
            [6, 12, 36, 15, 10, 8, 12, 13, 15, 15, 22, 19, 11, 15, 24, 28, 30, 26, 42, 46],
            $banner
        );
    }

    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="reporte_pacientes_uci' . $fileSuffix . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $headers, ';');
    foreach ($exportRows as $er) {
        fputcsv($out, $er, ';');
    }
    fclose($out);
    exit;
}

$exportBase = $_GET;
unset($exportBase['export']);
$xlsxUrl = 'patients.php?' . http_build_query(array_merge($exportBase, ['export' => 'xlsx']));

$pageTitle = 'Pacientes & Reingresos - UCI';
require __DIR__ . '/includes/header.php';
?>
<div class="page-head">
  <div>
    <h1>Pacientes y Seguimiento de Reingresos</h1>
    <div class="sub">Reporte de pacientes con edad, estadía en UTI, último ingreso/egreso y alertas clínicas<?= $epFilterActive ? ' (' . h($periodLabel) . ')' : '' ?>.</div>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap;">
    <a class="btn btn-success" href="<?= h($xlsxUrl) ?>">Exportar Excel (.xlsx)</a>
    <a class="btn" href="import.php?tab=single">+ Nuevo Paciente</a>
  </div>
</div>

<?php
$patPeriodMode = ($monthTo !== '') ? 'range' : (($month !== '') ? 'single' : 'all');
$patAdvOpen = ($onlyRepeats || $sortMode !== 'episodes_desc' || $hasExtraEpFilters);
?>
<div class="card">
  <form method="get">
    <?php if ($pidsRaw !== ''): ?><input type="hidden" name="pids" value="<?= h($pidsRaw) ?>"><?php endif; ?>
    <div class="filter-grid">
      <div class="filter-box">
        <div class="filter-box-title">1. Periodo de Tiempo</div>
        <div class="filters">
          <div class="field">
            <label>Año</label>
            <select name="year">
              <option value="">Todos</option>
              <?php foreach ($yearsAvail as $y): ?>
                <option value="<?= (int)$y ?>" <?= (string)$year === (string)$y ? 'selected' : '' ?>><?= (int)$y ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="field">
            <label>Tipo de periodo</label>
            <select id="patPeriodMode" onchange="togglePatPeriodMode(this.value)">
              <option value="all" <?= $patPeriodMode === 'all' ? 'selected' : '' ?>>Todo el año</option>
              <option value="single" <?= $patPeriodMode === 'single' ? 'selected' : '' ?>>Un mes específico</option>
              <option value="range" <?= $patPeriodMode === 'range' ? 'selected' : '' ?>>Rango de meses</option>
            </select>
          </div>
          <div class="field" id="patMonthWrap" style="<?= $patPeriodMode === 'all' ? 'display:none;' : '' ?>">
            <label id="patMonthLbl"><?= $patPeriodMode === 'range' ? 'Desde mes' : 'Mes' ?></label>
            <select name="month" id="patMonth">
              <option value="">Todos</option>
              <?php for ($m = 1; $m <= 12; $m++): ?>
                <option value="<?= $m ?>" <?= (string)$month === (string)$m ? 'selected' : '' ?>><?= h(month_name_es($m)) ?></option>
              <?php endfor; ?>
            </select>
          </div>
          <div class="field" id="patMonthToWrap" style="<?= $patPeriodMode === 'range' ? '' : 'display:none;' ?>">
            <label>Hasta mes</label>
            <select name="month_to" id="patMonthTo">
              <option value="">—</option>
              <?php for ($m = 1; $m <= 12; $m++): ?>
                <option value="<?= $m ?>" <?= (string)$monthTo === (string)$m ? 'selected' : '' ?>><?= h(month_name_es($m)) ?></option>
              <?php endfor; ?>
            </select>
          </div>
        </div>
      </div>

      <div class="filter-box">
        <div class="filter-box-title">2. Búsqueda y Alerta / Categoría</div>
        <div class="filters">
          <div class="field" style="min-width:210px;flex:1;">
            <label>Buscar por nombre, CI/HCL o diagnóstico</label>
            <input type="text" name="q" value="<?= h($q) ?>" placeholder="ej. Olga Vela, revascularizacion, shock...">
          </div>
          <div class="field" style="min-width:190px;">
            <label>Alerta / Categoría</label>
            <select name="alert">
              <option value="">Todas</option>
              <option value="DEFUNCION" <?= $alertFilter === 'DEFUNCION' ? 'selected' : '' ?>>Fallecido</option>
              <option value="CARDIAC" <?= $alertFilter === 'CARDIAC' ? 'selected' : '' ?>>Cirugía Cardíaca</option>
              <option value="NEURO_SURG" <?= $alertFilter === 'NEURO_SURG' ? 'selected' : '' ?>>Neurológico Quirúrgico</option>
              <option value="NEURO_NONSURG" <?= $alertFilter === 'NEURO_NONSURG' ? 'selected' : '' ?>>Neurológico No Quirúrgico</option>
              <?php foreach ($ruleRows as $rr): ?>
                <option value="<?= h($rr['category_name']) ?>" <?= $alertFilter === $rr['category_name'] ? 'selected' : '' ?>><?= h($rr['category_name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
      </div>
    </div>

    <details class="adv-filters" <?= $patAdvOpen ? 'open' : '' ?>>
      <summary>3. Filtros clínicos avanzados y orden (Edad, Estadía, Procedencia, Repetidos)</summary>
      <div class="filters">
        <div class="field" style="min-width:110px;">
          <label>Edad mínima</label>
          <input type="number" name="age_min" min="0" max="120" value="<?= h($ageMin) ?>" placeholder="Ej. 18">
        </div>
        <div class="field" style="min-width:110px;">
          <label>Edad máxima</label>
          <input type="number" name="age_max" min="0" max="120" value="<?= h($ageMax) ?>" placeholder="Ej. 85">
        </div>
        <div class="field" style="min-width:110px;">
          <label>Estadía mín. (días)</label>
          <input type="number" name="los_min" min="0" max="365" value="<?= h($losMin) ?>" placeholder="Ej. 1">
        </div>
        <div class="field" style="min-width:110px;">
          <label>Estadía máx. (días)</label>
          <input type="number" name="los_max" min="0" max="365" value="<?= h($losMax) ?>" placeholder="Ej. 30">
        </div>
        <div class="field" style="min-width:190px;">
          <label>Servicio de Procedencia</label>
          <select name="origin_service">
            <option value="">Todos</option>
            <?php foreach (origin_service_options() as $origOpt): ?>
              <option value="<?= h($origOpt) ?>" <?= $originService === $origOpt ? 'selected' : '' ?>><?= h($origOpt) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field" style="min-width:150px;">
          <label>Control de Alta</label>
          <select name="has_alta">
            <option value="">Todas</option>
            <option value="formal" <?= $hasAlta === 'formal' ? 'selected' : '' ?>>Con Nota de Alta</option>
            <option value="pending" <?= $hasAlta === 'pending' ? 'selected' : '' ?>>Sin Nota de Alta</option>
          </select>
        </div>
        <div class="field" style="min-width:190px;">
          <label>Terapia / Soporte UTI</label>
          <select name="therapy">
            <?php foreach (therapy_filter_options() as $thVal => $thLbl): ?>
              <option value="<?= h($thVal) ?>" <?= $therapy === $thVal ? 'selected' : '' ?>><?= h($thLbl) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field">
          <label>Ordenar reporte por</label>
          <select name="sort">
            <option value="episodes_desc" <?= $sortMode === 'episodes_desc' ? 'selected' : '' ?>>Más ingresos primero</option>
            <option value="admission_desc" <?= $sortMode === 'admission_desc' ? 'selected' : '' ?>>Último ingreso (Reciente → Antiguo)</option>
            <option value="admission_asc" <?= $sortMode === 'admission_asc' ? 'selected' : '' ?>>Último ingreso (Antiguo → Reciente)</option>
            <option value="los_desc" <?= $sortMode === 'los_desc' ? 'selected' : '' ?>>Mayor estadía en UTI</option>
            <option value="name_asc" <?= $sortMode === 'name_asc' ? 'selected' : '' ?>>Nombre (A–Z)</option>
          </select>
        </div>
        <label style="display:flex;align-items:center;gap:6px;padding:8px 4px;font-weight:600;font-size:0.9rem;">
          <input type="checkbox" name="repeats" value="1" <?= $onlyRepeats ? 'checked' : '' ?>> Solo Repetidos (≥ 2 ingresos)
        </label>
      </div>
    </details>

    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
      <button type="submit" class="btn">Aplicar Filtros</button>
      <a href="patients.php" class="btn btn-secondary">Ver Todos</a>
    </div>

    <?php if ($filterChips): ?>
      <div class="active-chips">
        <span class="sub" style="font-weight:600;margin-right:4px;">Filtros activos:</span>
        <?php foreach ($filterChips as $ch): ?>
          <span class="chip"><?= h($ch['label']) ?> <a href="<?= h($ch['url']) ?>" title="Quitar filtro">×</a></span>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </form>
</div>

<div class="card">
  <div class="report-banner">
    <div>
      <h3 style="margin:0;">Reporte de Pacientes — <?= h($filterSummary) ?> (<?= count($patients) ?>)</h3>
      <div class="sub">Resumen por paciente único en el periodo y filtros seleccionados.</div>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
      <a class="btn btn-secondary btn-sm" href="mapa_ingresos.php<?= $onlyRepeats ? '?view=repeats_all' : '' ?>">Mapa Visual (Ingresos)</a>
      <a class="btn btn-success btn-sm" href="<?= h($xlsxUrl) ?>">Exportar Excel (.xlsx)</a>
    </div>
  </div>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th style="width:42px;">#</th>
          <th>ID</th>
          <th>Nombre</th>
          <th>Sexo</th>
          <th>Edad</th>
          <th>Ingresos</th>
          <th>Último Ingreso</th>
          <th>Último Egreso</th>
          <th>Estadía UTI</th>
          <th>Alertas</th>
          <th>Acción</th>
        </tr>
      </thead>
      <tbody>
        <?php if (!$patients): ?>
          <tr><td colspan="11" class="sub">No hay pacientes que coincidan con los filtros seleccionados.</td></tr>
        <?php else: ?>
          <?php foreach ($patients as $pIdx => $p): ?>
            <tr>
              <td class="sub"><?= $pIdx + 1 ?></td>
              <td>#<?= (int)$p['id'] ?></td>
              <td>
                <strong><a href="patient_detail.php?id=<?= (int)$p['id'] ?>"><?= h($p['canonical_name']) ?></a></strong>
                <?php if (!empty($p['document_id'])): ?>
                  <div class="sub">CI/HCL: <?= h($p['document_id']) ?></div>
                <?php endif; ?>
              </td>
              <td><?= h($p['sex'] === 'UNKNOWN' ? '—' : $p['sex']) ?></td>
              <td><?= $p['age'] !== null ? (int)$p['age'] . 'a' : '—' ?></td>
              <td>
                <?php if ($p['total_episodes'] >= 2): ?>
                  <span class="badge badge-purple"><?= (int)$p['total_episodes'] ?> ingresos</span>
                <?php else: ?>
                  <?= (int)$p['total_episodes'] ?>
                <?php endif; ?>
                <?php if (!empty($p['ep_rows'])): ?>
                  <a class="tl-dots" href="patient_detail.php?id=<?= (int)$p['id'] ?>#mapa-ingresos" title="Ver línea de tiempo y completitud de ingresos">
                    <?php foreach ($p['ep_rows'] as $epMini):
                        $mCtrl = analyze_episode_date_control($epMini, $allEpDocs[(int)$epMini['id']] ?? [], $p['ep_rows'], $allEpDocs);
                        $mComp = compute_episode_completeness($mCtrl, $epMini);
                        $mTip = '#' . (int)$epMini['id'] . ' ' . $mComp['label'] . ' (' . format_date_es($mCtrl['adm_date']) . ' → ' . format_date_es($mCtrl['dis_date']) . ')';
                    ?>
                      <span class="tl-dot <?= h($mComp['bar_class']) ?>" title="<?= h($mTip) ?>"></span>
                    <?php endforeach; ?>
                  </a>
                <?php endif; ?>
              </td>
              <td><?= h($p['last_admission'] ?: ($p['last_admission_ym'] ?: '—')) ?></td>
              <td><?= h($p['last_discharge'] ?: '—') ?></td>
              <td>
                <?php if ($p['total_los_days'] !== null): ?>
                  <strong><?= (int)$p['total_los_days'] ?> d</strong>
                  <?php if ($p['total_episodes'] > 1 && $p['last_los_days'] !== null): ?>
                    <div class="sub">últ.: <?= (int)$p['last_los_days'] ?>d</div>
                  <?php endif; ?>
                <?php else: ?>
                  —
                <?php endif; ?>
              </td>
              <td style="max-width:260px;">
                <?php if ($p['has_death']): ?>
                  <span class="badge badge-red">Fallecido</span>
                <?php endif; ?>
                <?php if ($p['has_vaso']): ?>
                  <span class="badge badge-amber" title="<?= h(implode(', ', array_keys($p['vaso_items']))) ?>">Vaso.</span>
                <?php endif; ?>
                <?php if ($p['has_vmi']): ?>
                  <span class="badge badge-blue" title="<?= h(implode(' / ', array_keys($p['vent_modes']))) ?>">VMI</span>
                <?php endif; ?>
                <?php if ($p['has_abx']): ?>
                  <span class="badge badge-teal" title="<?= h(implode(', ', array_keys($p['abx_items']))) ?>">Abx</span>
                <?php endif; ?>
                <?php if ($p['has_sedo']): ?>
                  <span class="badge badge-purple" title="<?= h(implode(', ', array_keys($p['sedo_items']))) ?>">Sedo.</span>
                <?php endif; ?>
                <?php if (!$p['has_formal_alta'] && !$p['has_death']): ?>
                  <span class="badge badge-slate">Sin Alta</span>
                <?php endif; ?>
                <?php foreach ($p['categories_list'] as $catName):
                  $cHex = $categoryColors[$catName] ?? '#334155';
                ?>
                  <span class="badge" style="background:<?= h($cHex) ?>18;color:<?= h($cHex) ?>;border:1px solid <?= h($cHex) ?>40;"><?= h($catName) ?></span>
                <?php endforeach; ?>
              </td>
              <td><a class="btn btn-secondary btn-sm" href="patient_detail.php?id=<?= (int)$p['id'] ?>">Ver Ficha</a></td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="card">
  <h3>Fusionar Pacientes Duplicados</h3>
  <p class="sub">Si un mismo paciente quedó separado en dos IDs distintos (por un error de tipeo en su nombre), escribe ambos IDs para unir todos sus episodios en uno solo.</p>
  <form method="post" class="filters" onsubmit="return confirm('¿Confirmas fusionar ambos perfiles de paciente? Esta acción recalculará sus reingresos.');">
    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
    <input type="hidden" name="action" value="merge">
    <div class="field">
      <label>ID Principal (se conserva)</label>
      <input type="number" name="keep_id" required min="1">
    </div>
    <div class="field">
      <label>ID Duplicado (se fusiona y elimina)</label>
      <input type="number" name="merge_id" required min="1">
    </div>
    <button type="submit" class="btn btn-danger">Fusionar Pacientes</button>
  </form>
</div>
<script>
function togglePatPeriodMode(mode) {
  const mWrap = document.getElementById('patMonthWrap');
  const mToWrap = document.getElementById('patMonthToWrap');
  const mSel = document.getElementById('patMonth');
  const mToSel = document.getElementById('patMonthTo');
  const mLbl = document.getElementById('patMonthLbl');
  if (mode === 'all') {
    mWrap.style.display = 'none';
    mToWrap.style.display = 'none';
    mSel.value = '';
    mToSel.value = '';
  } else if (mode === 'single') {
    mWrap.style.display = '';
    mToWrap.style.display = 'none';
    mToSel.value = '';
    mLbl.textContent = 'Mes';
  } else {
    mWrap.style.display = '';
    mToWrap.style.display = '';
    mLbl.textContent = 'Desde mes';
  }
}
</script>
<?php require __DIR__ . '/includes/footer.php'; ?>
