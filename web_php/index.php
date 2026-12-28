<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/lib/Helpers.php';
require_once __DIR__ . '/lib/DxStats.php';
require_once __DIR__ . '/lib/XlsxWriter.php';

require_login();
$pdo = get_db();

$built = build_dashboard_filters($_GET);
$f = $built['filters'];
$year = $f['year'];
$month = $f['month'];
$monthTo = $f['month_to'];
$status = $f['status'];
$sex = $f['sex'];
$category = $f['category'];
$kw = $f['kw'];
$cardiacOnly = $f['cardiac'];
$clinicalGroup = $f['clinical_group'];
$ageMin = $f['age_min'];
$ageMax = $f['age_max'];
$losMin = $f['los_min'];
$losMax = $f['los_max'];
$originService = $f['origin_service'];
$therapy = $f['therapy'];
$hasAlta = $f['has_alta'];
$kwInfo = $built['kw_info'];
$whereSql = $built['whereSql'];
$params = $built['params'];

$episodes = fetch_filtered_episodes($pdo, $whereSql, $params, $kwInfo, $f);
$filterMeta = describe_active_filters($f, $_GET, 'index.php');
$filterSummary = $filterMeta['summary'];
$filterChips = $filterMeta['chips'];

// Exportar Excel (.xlsx) o CSV si se solicita (respetando todos los filtros y sinónimos)
$exportMode = $_GET['export'] ?? '';
if ($exportMode === 'xlsx' || $exportMode === 'csv') {
    $headers = ['Año','Mes','Paciente','CI/HCL','Sexo','Edad','Ingreso','Egreso','Estancia (días)','Estado','Nota Alta Formal','Reingreso','Secuencia','Días desde alta previa','Cirugía Cardíaca','Postoperatorio','Diagnóstico Principal','Categorías','Palabras Clave','Soporte Ventilatorio','Vasoactivos','Antibióticos','Sedoanalgesia','Hojas Indicaciones'];
    $exportRows = [];
    foreach ($episodes as $r) {
        $calcLos = compute_episode_los_days($r['admission_date'] ?? null, $r['discharge_date'] ?? null, $r['los_days'] ?? null);
        $exportRows[] = [
            $r['year'] !== null ? (int)$r['year'] : '',
            $r['month'] !== null ? (int)$r['month'] : '',
            $r['canonical_name'],
            $r['document_id'] ?: '',
            $r['sex'],
            $r['age_at_admission'] !== null ? (int)$r['age_at_admission'] : '',
            $r['admission_date'] ?: '',
            $r['discharge_date'] ?: '',
            $calcLos !== null ? $calcLos : '',
            $r['stay_status'],
            !empty($r['has_formal_alta']) ? 'SI' : 'NO',
            $r['is_readmission'] ? 'SI' : 'NO',
            (int)$r['episode_sequence'],
            $r['days_since_prev_discharge'] !== null ? (int)$r['days_since_prev_discharge'] : '',
            $r['is_cardiac_surgery'] ? 'SI' : 'NO',
            $r['is_postoperative'] ? 'SI' : 'NO',
            $r['primary_diagnosis'] ?: '',
            $r['categories_cache'] ?: '',
            $r['keywords_cache'] ?: '',
            $r['ventilation_mode'] ?: '',
            $r['vasoactives_list'] ?: '',
            $r['antibiotics_list'] ?: '',
            $r['sedoanalgesia_list'] ?: '',
            (int)($r['indications_count'] ?? 0),
        ];
    }
    if ($exportMode === 'xlsx') {
        $banner = 'REPORTE DE EPISODIOS UCI — Filtros: ' . $filterSummary . ' (' . count($exportRows) . ' registros)';
        $fileTag = $year !== '' ? '_' . $year : '_todos';
        XlsxWriter::download(
            'episodios_uci' . $fileTag . '.xlsx',
            $headers,
            $exportRows,
            [8, 7, 34, 14, 9, 8, 13, 13, 15, 16, 14, 11, 10, 18, 16, 14, 46, 30, 30, 28, 28, 34, 28, 14],
            $banner
        );
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="estadisticas_uci.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $headers, ';');
    foreach ($exportRows as $er) {
        fputcsv($out, $er, ';');
    }
    fclose($out);
    exit;
}

// Totales globales y totales reales por año (siempre sobre toda la base para denominadores reales)
$allEpRows = $pdo->query('SELECT id, patient_id, year, month, stay_status, is_postoperative, is_cardiac_surgery, los_days, admission_date, discharge_date FROM episodes')->fetchAll();
$globalUniquePatientsMap = [];
$globalTotalEpisodes = count($allEpRows);
$globalSurgicalCount = 0;
$globalCardiacCount = 0;
$yearRealTotals = [];

foreach ($allEpRows as $ge) {
    $gPid = (int)$ge['patient_id'];
    $globalUniquePatientsMap[$gPid] = true;
    $isSurg = !empty($ge['is_postoperative']) || !empty($ge['is_cardiac_surgery']);
    if ($isSurg) {
        $globalSurgicalCount++;
    }
    if (!empty($ge['is_cardiac_surgery'])) {
        $globalCardiacCount++;
    }
    $yKey = $ge['year'] ? (string)(int)$ge['year'] : 'Sin año';
    if (!isset($yearRealTotals[$yKey])) {
        $yearRealTotals[$yKey] = ['episodes' => 0, 'patients' => [], 'surgical' => 0, 'cardiac' => 0];
    }
    $yearRealTotals[$yKey]['episodes']++;
    $yearRealTotals[$yKey]['patients'][$gPid] = true;
    if ($isSurg) {
        $yearRealTotals[$yKey]['surgical']++;
    }
    if (!empty($ge['is_cardiac_surgery'])) {
        $yearRealTotals[$yKey]['cardiac']++;
    }
}
$globalUniquePatients = count($globalUniquePatientsMap);
$globalSurgicalPct = $globalTotalEpisodes > 0 ? round(($globalSurgicalCount / $globalTotalEpisodes) * 100, 1) : 0.0;

// Desglose por año sobre los episodios filtrados (Resumen Anual obedece filtros activos)
$yearBuckets = [];
foreach ($episodes as $fe) {
    $fPid = (int)$fe['patient_id'];
    $isSurg = !empty($fe['is_postoperative']) || !empty($fe['is_cardiac_surgery']);
    $yKey = $fe['year'] ? (string)(int)$fe['year'] : 'Sin año';
    if (!isset($yearBuckets[$yKey])) {
        $yearBuckets[$yKey] = [
            'year' => $yKey,
            'episodes' => 0,
            'patients' => [],
            'alta_piso' => 0,
            'traslado' => 0,
            'defuncion' => 0,
            'sin_alta' => 0,
            'los' => [],
            'surgical' => 0,
            'cardiac' => 0,
        ];
    }
    $yb = &$yearBuckets[$yKey];
    $yb['episodes']++;
    $yb['patients'][$fPid] = true;
    if (in_array($fe['stay_status'], ['ALTA_UCI', 'ALTA_SOLICITADA'], true)) {
        $yb['alta_piso']++;
    } elseif ($fe['stay_status'] === 'TRASLADO') {
        $yb['traslado']++;
    } elseif ($fe['stay_status'] === 'DEFUNCION') {
        $yb['defuncion']++;
    } else {
        $yb['sin_alta']++;
    }
    $fLos = compute_episode_los_days($fe['admission_date'] ?? null, $fe['discharge_date'] ?? null, $fe['los_days'] ?? null);
    if ($fLos !== null) {
        $yb['los'][] = $fLos;
    }
    if ($isSurg) {
        $yb['surgical']++;
    }
    if (!empty($fe['is_cardiac_surgery'])) {
        $yb['cardiac']++;
    }
    unset($yb);
}
krsort($yearBuckets, SORT_NATURAL);

// Calcular KPIs y distribuciones en PHP para compatibilidad exacta MySQL/SQLite
$totalEpisodes = count($episodes);
$uniquePatients = [];
$readmissions = 0;
$deaths = 0;
$cardiacCount = 0;
$postopCount = 0;
$pendingAltaCount = 0;
$losList = [];
$ages = [];
$monthlyCounts = [];
$monthlyUniquePatients = [];
$catCounts = [];

foreach ($episodes as $ep) {
    $uniquePatients[$ep['patient_id']] = true;
    if ($ep['is_readmission']) $readmissions++;
    if ($ep['stay_status'] === 'DEFUNCION') $deaths++;
    if ($ep['is_cardiac_surgery']) $cardiacCount++;
    if ($ep['is_postoperative']) $postopCount++;
    if (empty($ep['has_formal_alta']) || $ep['stay_status'] === 'SIN_NOTA_ALTA') $pendingAltaCount++;
    $epLos = compute_episode_los_days($ep['admission_date'] ?? null, $ep['discharge_date'] ?? null, $ep['los_days'] ?? null);
    if ($epLos !== null) $losList[] = $epLos;
    if ($ep['age_at_admission'] !== null) $ages[] = (int)$ep['age_at_admission'];

    if ($ep['year'] && $ep['month']) {
        $ym = sprintf('%04d-%02d', $ep['year'], $ep['month']);
        $monthlyCounts[$ym] = ($monthlyCounts[$ym] ?? 0) + 1;
        $monthlyUniquePatients[$ym][$ep['patient_id']] = true;
    }
    if (!empty($ep['categories_cache'])) {
        foreach (explode(',', $ep['categories_cache']) as $c) {
            $c = trim($c);
            if ($c !== '') $catCounts[$c] = ($catCounts[$c] ?? 0) + 1;
        }
    }
}

$dxStats = compute_diagnosis_stats($pdo, $episodes, $whereSql, $params, $kwInfo, false, $clinicalGroup, $category);
$rankedDx = $dxStats['ranked_dx'];
$monthDxPatients = $dxStats['month_dx_patients'];
$monthUndiagnosed = $dxStats['month_undiagnosed'];

ksort($monthlyCounts);
arsort($catCounts);

$yearsAvail = $pdo->query('SELECT DISTINCT year FROM episodes WHERE year IS NOT NULL ORDER BY year DESC')->fetchAll(PDO::FETCH_COLUMN);
$catsAvail = $pdo->query('SELECT category_name FROM keyword_rules ORDER BY is_cardiac_surgery DESC, category_name ASC')->fetchAll(PDO::FETCH_COLUMN);

$patientNamesMap = $dxStats['patient_names'] ?? [];
$categoryPatientsMap = $dxStats['category_patients'] ?? [];
$uniqueCount = count($uniquePatients);
$rangeTopDx = array_slice($rankedDx, 0, 3);
$monthlyMeta = [];
foreach ($monthlyCounts as $ym => $epCnt) {
    [$yPart, $mPart] = explode('-', $ym);
    $mPatCount = count($monthlyUniquePatients[$ym] ?? []);
    $mYearReal = $yearRealTotals[$yPart] ?? null;
    $mYearEp = $mYearReal ? (int)$mYearReal['episodes'] : 0;
    $monthlyMeta[] = [
        'ym' => $ym,
        'year' => (int)$yPart,
        'month' => (int)$mPart,
        'label' => month_name_es((int)$mPart) . ' ' . $yPart,
        'episodes' => $epCnt,
        'patients' => $mPatCount,
        'allPids' => array_values(array_map('intval', array_keys($monthlyUniquePatients[$ym] ?? []))),
        'pctAllPatients' => $globalUniquePatients > 0 ? round(($mPatCount / $globalUniquePatients) * 100, 1) : 0.0,
        'pctYearEpisodes' => $mYearEp > 0 ? round(($epCnt / $mYearEp) * 100, 1) : 0.0,
        'topDx' => build_top_dx_for_month_map($monthDxPatients[$ym] ?? [], $mPatCount, 3, $patientNamesMap),
        'allDx' => build_top_dx_for_month_map($monthDxPatients[$ym] ?? [], $mPatCount, 50, $patientNamesMap),
        'missingPatients' => array_values($monthUndiagnosed[$ym] ?? []),
    ];
}
$catChartSlice = array_slice($catCounts, 0, 10, true);
$catChartMeta = [];
foreach ($catChartSlice as $catLabel => $catCnt) {
    $cPids = array_values(array_map('intval', $categoryPatientsMap[$catLabel] ?? []));
    $cPatList = [];
    foreach ($cPids as $cpId) {
        $cPatList[] = ['id' => $cpId, 'name' => $patientNamesMap[$cpId] ?? ('Paciente #' . $cpId)];
    }
    $catChartMeta[] = [
        'name' => $catLabel,
        'count' => (int)$catCnt,
        'pids' => $cPids,
        'patients_list' => $cPatList,
    ];
}
$reportQuery = $_GET;
unset($reportQuery['export']);
$reportQueryStr = http_build_query($reportQuery);
$avgLos = $losList ? round(array_sum($losList) / count($losList), 1) : 0;
$medLos = compute_median($losList);
$avgAge = $ages ? round(array_sum($ages) / count($ages), 1) : 0;
$mortPct = $totalEpisodes ? round(($deaths / $totalEpisodes) * 100, 1) : 0;
$readmPct = $totalEpisodes ? round(($readmissions / $totalEpisodes) * 100, 1) : 0;
$patPctOfAll = $globalUniquePatients > 0 ? round(($uniqueCount / $globalUniquePatients) * 100, 1) : 0.0;
$refYear = ($year !== '' && isset($yearRealTotals[(string)$year])) ? (string)$year : (string)($yearsAvail[0] ?? date('Y'));
$refYearTotal = isset($yearRealTotals[$refYear]) ? (int)$yearRealTotals[$refYear]['episodes'] : 0;
$refYearPatients = isset($yearRealTotals[$refYear]) ? count($yearRealTotals[$refYear]['patients']) : 0;
$patPctOfYear = $refYearPatients > 0 ? round(($uniqueCount / $refYearPatients) * 100, 1) : 0.0;
$cardiacPctFiltered = $totalEpisodes > 0 ? round(($cardiacCount / $totalEpisodes) * 100, 1) : 0.0;
$cardiacPctOfYear = $refYearTotal > 0 ? round(($cardiacCount / $refYearTotal) * 100, 1) : 0.0;
$cardiacPctOfAll = $globalTotalEpisodes > 0 ? round(($cardiacCount / $globalTotalEpisodes) * 100, 1) : 0.0;

$subStatLink = static function (array $pids) use ($year, $month, $monthTo): string {
    if (!$pids) {
        return '';
    }
    $q = ['pids' => implode(',', $pids)];
    if ($year !== '') $q['year'] = $year;
    if ($month !== '') $q['month'] = $month;
    if ($monthTo !== '') $q['month_to'] = $monthTo;
    return 'patients.php?' . http_build_query($q);
};

$pageTitle = 'Dashboard Estadístico - UCI';
$wideContainer = true;
require __DIR__ . '/includes/header.php';
?>
<div class="page-head" style="margin-bottom:12px;flex-wrap:wrap;gap:12px;">
  <div style="flex:1;min-width:320px;">
    <h1>Dashboard Estadístico UCI <span class="badge badge-blue" style="vertical-align:middle;">v2 · Control por Notas de Alta</span></h1>
    <div class="sub">Contabilización mensual y diagnósticos priorizados según Nota de Alta / Defunción (respaldo Admisión) + Indicaciones y Soporte Vital.</div>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap;flex-shrink:0;justify-content:flex-end;">
    <?php
      $ctrlNavQ = [];
      if ($year !== '') $ctrlNavQ['year'] = $year;
      if ($month !== '' && $monthTo === '') $ctrlNavQ['month'] = $month;
      $ctrlNavUrl = 'control_fechas.php' . ($ctrlNavQ ? '?' . http_build_query($ctrlNavQ) : '');
    ?>
    <a class="btn btn-secondary btn-sm" style="white-space:nowrap;" href="<?= h($ctrlNavUrl) ?>">Control Altas<?= $pendingAltaCount > 0 ? ' (' . $pendingAltaCount . ')' : '' ?></a>
    <a class="btn btn-success btn-sm" style="white-space:nowrap;" href="?<?= h(http_build_query(array_merge($_GET, ['export' => 'xlsx']))) ?>">Exportar Excel (.xlsx)</a>
    <a class="btn btn-sm" style="white-space:nowrap;" href="import.php">+ Subir Pacientes / Lote</a>
  </div>
</div>

<?php
$periodMode = ($monthTo !== '') ? 'range' : (($month !== '') ? 'single' : 'all');
$advOpen = ($status !== '' || $category !== '' || $sex !== '' || $ageMin !== '' || $ageMax !== '' || $losMin !== '' || $losMax !== '' || $originService !== '' || $therapy !== '' || $hasAlta !== '');
?>
<div class="card filter-strip-card" id="dashFilterCard">
  <div class="filter-strip-bar">
    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
      <strong style="font-size:0.9rem;">Filtros</strong>
      <?php if ($filterChips): ?>
        <?php foreach ($filterChips as $ch): ?>
          <span class="chip"><?= h($ch['label']) ?> <a href="<?= h($ch['url']) ?>" title="Quitar filtro">×</a></span>
        <?php endforeach; ?>
      <?php else: ?>
        <span class="sub" style="font-size:0.82rem;">Todos los registros (sin filtros)</span>
      <?php endif; ?>
    </div>
    <button type="button" class="btn btn-secondary btn-sm" id="toggleFiltersBtn" onclick="toggleFiltersDrawer()">▲ Minimizar filtros</button>
  </div>

  <div id="dashFilterBody">
    <form method="get" id="dashFilterForm">
      <div class="filter-row-compact">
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
          <label>Periodo</label>
          <select id="dashPeriodMode" onchange="togglePeriodMode('dash', this.value)">
            <option value="all" <?= $periodMode === 'all' ? 'selected' : '' ?>>Todo el año</option>
            <option value="single" <?= $periodMode === 'single' ? 'selected' : '' ?>>Un mes</option>
            <option value="range" <?= $periodMode === 'range' ? 'selected' : '' ?>>Rango meses</option>
          </select>
        </div>
        <div class="field" id="dashMonthWrap" style="<?= $periodMode === 'all' ? 'display:none;' : '' ?>">
          <label id="dashMonthLbl"><?= $periodMode === 'range' ? 'Desde mes' : 'Mes' ?></label>
          <select name="month" id="dashMonth">
            <option value="">Todos</option>
            <?php for ($m = 1; $m <= 12; $m++): ?>
              <option value="<?= $m ?>" <?= (string)$month === (string)$m ? 'selected' : '' ?>><?= h(month_name_es($m)) ?></option>
            <?php endfor; ?>
          </select>
        </div>
        <div class="field" id="dashMonthToWrap" style="<?= $periodMode === 'range' ? '' : 'display:none;' ?>">
          <label>Hasta mes</label>
          <select name="month_to" id="dashMonthTo">
            <option value="">—</option>
            <?php for ($m = 1; $m <= 12; $m++): ?>
              <option value="<?= $m ?>" <?= (string)$monthTo === (string)$m ? 'selected' : '' ?>><?= h(month_name_es($m)) ?></option>
            <?php endfor; ?>
          </select>
        </div>
        <div class="field" style="min-width:190px;flex:1;">
          <label>Buscar palabra clave / paciente</label>
          <input type="text" name="kw" placeholder="ej. revascularizacion, shock, candidiasis..." value="<?= h($kw) ?>">
        </div>
        <div class="field" style="min-width:185px;">
          <label>Grupo Clínico / Quirúrgico</label>
          <select name="clinical_group">
            <option value="">Todos</option>
            <option value="cardiac" <?= $clinicalGroup === 'cardiac' ? 'selected' : '' ?>>Solo Cirugía Cardíaca</option>
            <option value="neuro_surg" <?= $clinicalGroup === 'neuro_surg' ? 'selected' : '' ?>>Neurológicos — Quirúrgicos</option>
            <option value="neuro_nonsurg" <?= $clinicalGroup === 'neuro_nonsurg' ? 'selected' : '' ?>>Neurológicos — No Quirúrgicos</option>
            <option value="neuro_all" <?= $clinicalGroup === 'neuro_all' ? 'selected' : '' ?>>Neurológicos — Todos</option>
            <option value="surgical_all" <?= $clinicalGroup === 'surgical_all' ? 'selected' : '' ?>>Todos los Quirúrgicos / Postop.</option>
          </select>
        </div>
        <button type="button" class="btn btn-secondary btn-sm" id="toggleAdvFilterBtn" style="height:33px;" onclick="toggleAdvFiltersBox()">⚙ Avanzados</button>
        <button type="submit" class="btn btn-sm" style="height:33px;">Aplicar Filtros</button>
        <a href="index.php" class="btn btn-secondary btn-sm" style="height:33px;">Limpiar</a>
      </div>

      <div id="advFilterBox" style="margin-top:8px;padding-top:8px;border-top:1px dashed var(--border);<?= $advOpen ? '' : 'display:none;' ?>">
        <div class="filters">
          <div class="field">
            <label>Estado Egreso</label>
            <select name="status">
              <option value="">Todos</option>
              <?php foreach (['ALTA_UCI'=>'Alta UCI','ALTA_SOLICITADA'=>'Alta Solicitada','DEFUNCION'=>'Defunción','TRASLADO'=>'Traslado','INTERNADO_EN_CURSO'=>'En curso','SIN_NOTA_ALTA'=>'Sin Nota Alta'] as $k=>$lbl): ?>
                <option value="<?= $k ?>" <?= $status === $k ? 'selected' : '' ?>><?= h($lbl) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="field">
            <label>Categoría</label>
            <select name="category">
              <option value="">Todas</option>
              <?php foreach ($catsAvail as $c): ?>
                <option value="<?= h($c) ?>" <?= $category === $c ? 'selected' : '' ?>><?= h($c) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="field">
            <label>Sexo</label>
            <select name="sex">
              <option value="">Todos</option>
              <option value="F" <?= $sex === 'F' ? 'selected' : '' ?>>Femenino</option>
              <option value="M" <?= $sex === 'M' ? 'selected' : '' ?>>Masculino</option>
            </select>
          </div>
          <div class="field" style="min-width:95px;">
            <label>Edad mín.</label>
            <input type="number" name="age_min" min="0" max="120" value="<?= h($ageMin) ?>" placeholder="Ej. 18">
          </div>
          <div class="field" style="min-width:95px;">
            <label>Edad máx.</label>
            <input type="number" name="age_max" min="0" max="120" value="<?= h($ageMax) ?>" placeholder="Ej. 85">
          </div>
          <div class="field" style="min-width:105px;">
            <label>Estadía mín. (d)</label>
            <input type="number" name="los_min" min="0" max="365" value="<?= h($losMin) ?>" placeholder="Ej. 1">
          </div>
          <div class="field" style="min-width:105px;">
            <label>Estadía máx. (d)</label>
            <input type="number" name="los_max" min="0" max="365" value="<?= h($losMax) ?>" placeholder="Ej. 30">
          </div>
          <div class="field" style="min-width:185px;">
            <label>Procedencia</label>
            <select name="origin_service">
              <option value="">Todas</option>
              <?php foreach (origin_service_options() as $origOpt): ?>
                <option value="<?= h($origOpt) ?>" <?= $originService === $origOpt ? 'selected' : '' ?>><?= h($origOpt) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="field" style="min-width:170px;">
            <label>Control Nota de Alta</label>
            <select name="has_alta">
              <option value="">Todos</option>
              <option value="formal" <?= $hasAlta === 'formal' ? 'selected' : '' ?>>Solo con Alta/Def. formal</option>
              <option value="pending" <?= $hasAlta === 'pending' ? 'selected' : '' ?>>Sin Nota de Alta formal</option>
            </select>
          </div>
          <div class="field" style="min-width:210px;">
            <label>Soporte / Terapias (Indicaciones)</label>
            <select name="therapy">
              <option value="">Todos</option>
              <?php foreach (therapy_filter_options() as $thK => $thLbl): ?>
                <option value="<?= h($thK) ?>" <?= $therapy === $thK ? 'selected' : '' ?>><?= h($thLbl) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
      </div>
    </form>
  </div>
</div>

<div class="kpi-grid-top">
  <div class="kpi">
    <div class="label">Pacientes / Episodios</div>
    <div class="val"><?= $uniqueCount ?> <span style="font-size:0.9rem;color:var(--muted);">pac. (<?= $totalEpisodes ?> ing.)</span></div>
    <div class="hint"><?= $patPctOfAll ?>% del total histórico (<?= $globalUniquePatients ?> pac.)<?= ($month !== '' || $monthTo !== '') && $refYearPatients > 0 ? ' · ' . $patPctOfYear . '% de ' . h($refYear) : '' ?></div>
  </div>
  <div class="kpi">
    <div class="label">Reingresos (Repetidos)</div>
    <div class="val"><?= $readmissions ?> <span style="font-size:0.9rem;color:var(--muted);">(<?= $readmPct ?>%)</span></div>
    <div class="hint"><a href="patients.php?repeats=1">Ver pacientes repetidos</a></div>
  </div>
  <div class="kpi">
    <div class="label">Defunciones UCI</div>
    <div class="val" style="color:var(--danger);"><?= $deaths ?> <span style="font-size:0.9rem;color:var(--muted);">(<?= $mortPct ?>%)</span></div>
    <div class="hint">Sobre episodios filtrados</div>
  </div>
  <div class="kpi">
    <div class="label">Estancia UCI (Prom. / Mediana)</div>
    <div class="val"><?= $avgLos ?> <span style="font-size:0.9rem;color:var(--muted);">d (med: <?= $medLos ?>d)</span></div>
    <div class="hint">Edad promedio: <?= $avgAge ?> años</div>
  </div>
  <div class="kpi">
    <div class="label">Cirugía Cardíaca</div>
    <div class="val" style="color:var(--danger);"><?= $cardiacCount ?> <span style="font-size:0.9rem;color:var(--muted);">(<?= $cardiacPctFiltered ?>%)</span></div>
    <div class="hint"><?= ($year !== '' && $refYearTotal > 0) ? ($cardiacPctOfYear . '% de ' . h($refYear) . ' · ') : '' ?><?= $cardiacPctOfAll ?>% total (<?= $globalTotalEpisodes ?> ing.) · <?= $postopCount ?> postop.</div>
  </div>
</div>

<div class="dashboard-split" id="dashboardSplit">
<div class="dashboard-left">

<?php
$isCardiacCtx = ($cardiacOnly || $clinicalGroup === 'cardiac' || stripos($category, 'CARDIACA') !== false);
$showValveCard = $totalEpisodes > 0 && ($dxStats['valve_stats']['total'] ?? 0) > 0 && ($kwInfo['mode'] === 'valve' || $isCardiacCtx);
$showPlastiaCard = $totalEpisodes > 0 && ($dxStats['plastia_stats']['total'] ?? 0) > 0 && ($kwInfo['mode'] === 'valve' || $isCardiacCtx || preg_match('/plastia/i', $kw));
$showCabgCard = $totalEpisodes > 0 && ($dxStats['cabg_stats']['total'] ?? 0) > 0 && ($kwInfo['mode'] === 'cabg' || $isCardiacCtx);
$showAngioCard = $totalEpisodes > 0 && ($dxStats['angio_stats']['total'] ?? 0) > 0 && ($kwInfo['mode'] === 'cabg' || $isCardiacCtx || preg_match('/stent|angioplast|coronari/i', $kw));
$showShockCard = $totalEpisodes > 0 && ($dxStats['shock_stats']['total'] ?? 0) > 0 && ($kwInfo['mode'] === 'shock' || preg_match('/\b(shock|choque|vasoplej)\b/i', $kw));
$hasSubStats = ($showShockCard || $showValveCard || $showPlastiaCard || $showCabgCard || $showAngioCard);
?>
<?php if ($hasSubStats): ?>
<details class="card collapsible-card" id="subStatsDrawer" open>
  <summary>
    <span>Sub-estadísticas Especializadas</span>
    <span class="summary-hint">clic para minimizar / expandir</span>
  </summary>
  <div class="grid-2">
    <?php if ($showShockCard): $sAllHref = $subStatLink($dxStats['shock_stats']['pids']); ?>
    <div class="card" style="margin-bottom:0;">
      <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:6px;">
        <h3 style="margin:0;">Sub-estadística: Tipos de Shock (<?= (int)$dxStats['shock_stats']['total'] ?>)</h3>
        <?php if ($sAllHref): ?><a class="btn btn-secondary btn-sm" href="<?= h($sAllHref) ?>">Ver historias</a><?php endif; ?>
      </div>
      <ul class="shock-hierarchy">
        <?php foreach (($dxStats['shock_stats']['hierarchy'] ?? []) as $mItem):
          $mHref = !empty($mItem['pids']) ? $subStatLink($mItem['pids']) : '';
        ?>
          <li>
            <?= h($mItem['label']) ?>: <strong><?= (int)$mItem['count'] ?></strong>
            <?php if ($mHref): ?> <a href="<?= h($mHref) ?>" class="sub">(ver)</a><?php endif; ?>
            <?php if (!empty($mItem['subtypes'])): ?>
              <ul class="shock-sublist">
                <?php foreach ($mItem['subtypes'] as $sItem):
                  $sHref = !empty($sItem['pids']) ? $subStatLink($sItem['pids']) : '';
                ?>
                  <li><?= h($sItem['label']) ?>: <strong><?= (int)$sItem['count'] ?></strong><?php if ($sHref): ?> <a href="<?= h($sHref) ?>" class="sub">(ver)</a><?php endif; ?></li>
                <?php endforeach; ?>
              </ul>
            <?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    </div>
    <?php endif; ?>
    <?php if ($showValveCard): $vAllHref = $subStatLink($dxStats['valve_stats']['pids']); ?>
    <div class="card" style="margin-bottom:0;">
      <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:6px;">
        <h3 style="margin:0;">Reemplazos Valvulares (<?= (int)$dxStats['valve_stats']['total'] ?>)</h3>
        <?php if ($vAllHref): ?><a class="btn btn-secondary btn-sm" href="<?= h($vAllHref) ?>">Ver historias</a><?php endif; ?>
      </div>
      <div class="grid-2">
        <div>
          <strong>Tipo de Prótesis</strong>
          <ul style="margin:6px 0;">
            <?php foreach ($dxStats['valve_stats']['by_type'] as $vt => $vItem): $href = $subStatLink($vItem['pids']); ?>
              <li><?= h($vt) ?>: <strong><?= (int)$vItem['count'] ?></strong><?php if ($href): ?> <a href="<?= h($href) ?>" class="sub">(ver)</a><?php endif; ?></li>
            <?php endforeach; ?>
          </ul>
        </div>
        <div>
          <strong>Posición Valvular</strong>
          <ul style="margin:6px 0;">
            <?php foreach ($dxStats['valve_stats']['by_position'] as $vp => $vItem): $href = $subStatLink($vItem['pids']); ?>
              <li><?= h($vp) ?>: <strong><?= (int)$vItem['count'] ?></strong><?php if ($href): ?> <a href="<?= h($href) ?>" class="sub">(ver)</a><?php endif; ?></li>
            <?php endforeach; ?>
          </ul>
        </div>
      </div>
    </div>
    <?php endif; ?>
    <?php if ($showPlastiaCard): $pAllHref = $subStatLink($dxStats['plastia_stats']['pids']); ?>
    <div class="card" style="margin-bottom:0;">
      <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:6px;">
        <h3 style="margin:0;">Plastias Valvulares (<?= (int)$dxStats['plastia_stats']['total'] ?>)</h3>
        <?php if ($pAllHref): ?><a class="btn btn-secondary btn-sm" href="<?= h($pAllHref) ?>">Ver historias</a><?php endif; ?>
      </div>
      <ul style="margin:6px 0;">
        <?php foreach ($dxStats['plastia_stats']['by_type'] as $pt => $pItem): $href = $subStatLink($pItem['pids']); ?>
          <li><?= h($pt) ?>: <strong><?= (int)$pItem['count'] ?></strong><?php if ($href): ?> <a href="<?= h($href) ?>" class="sub">(ver)</a><?php endif; ?></li>
        <?php endforeach; ?>
      </ul>
    </div>
    <?php endif; ?>
    <?php if ($showCabgCard): $cAllHref = $subStatLink($dxStats['cabg_stats']['pids']); ?>
    <div class="card" style="margin-bottom:0;">
      <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:6px;">
        <h3 style="margin:0;">Revascularización / Puentes (<?= (int)$dxStats['cabg_stats']['total'] ?>)</h3>
        <?php if ($cAllHref): ?><a class="btn btn-secondary btn-sm" href="<?= h($cAllHref) ?>">Ver historias</a><?php endif; ?>
      </div>
      <ul style="margin:6px 0;">
        <?php foreach ($dxStats['cabg_stats']['by_bridges'] as $cb => $cItem): $href = $subStatLink($cItem['pids']); ?>
          <li><?= h($cb) ?>: <strong><?= (int)$cItem['count'] ?></strong><?php if ($href): ?> <a href="<?= h($href) ?>" class="sub">(ver)</a><?php endif; ?></li>
        <?php endforeach; ?>
      </ul>
    </div>
    <?php endif; ?>
    <?php if ($showAngioCard): $aAllHref = $subStatLink($dxStats['angio_stats']['pids']); ?>
    <div class="card" style="margin-bottom:0;">
      <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:6px;">
        <h3 style="margin:0;">Angioplastias Coronarias / Stents (<?= (int)$dxStats['angio_stats']['total'] ?>)</h3>
        <?php if ($aAllHref): ?><a class="btn btn-secondary btn-sm" href="<?= h($aAllHref) ?>">Ver historias</a><?php endif; ?>
      </div>
      <ul style="margin:6px 0;">
        <?php foreach ($dxStats['angio_stats']['by_stents'] as $as => $aItem): $href = $subStatLink($aItem['pids']); ?>
          <li><?= h($as) ?>: <strong><?= (int)$aItem['count'] ?></strong><?php if ($href): ?> <a href="<?= h($href) ?>" class="sub">(ver)</a><?php endif; ?></li>
        <?php endforeach; ?>
      </ul>
    </div>
    <?php endif; ?>
  </div>
</details>
<?php endif; ?>

<div class="card" style="margin-bottom:0;">
  <div class="tabs" style="margin-bottom:12px;">
    <button type="button" class="tab-btn active" id="tabBtnOverview" onclick="switchDashTab('overview')">Resumen Anual y Gráficas</button>
    <?php if ($totalEpisodes > 0): ?>
      <button type="button" class="tab-btn" id="tabBtnTopDx" onclick="switchDashTab('topdx')">Top 10 Diagnósticos (<?= count($rankedDx) ?>)</button>
    <?php endif; ?>
  </div>

  <div class="tab-panel active" id="tabPanelOverview">
    <details class="collapsible-section" id="secResumenAnual" open>
      <summary>
        <span>Resumen Anual de Ingresos, Egresos, Estancia y Quirúrgicos<?= $filterChips ? ' (según filtros)' : '' ?></span>
        <span class="summary-hint">minimizar / expandir</span>
      </summary>
      <div class="sub" style="margin-bottom:8px;">
        <?php if ($filterChips): ?>
          Mostrando <strong><?= $totalEpisodes ?></strong> ingresos filtrados (<?= $uniqueCount ?> pacientes únicos) frente a <?= $globalTotalEpisodes ?> históricos.
        <?php else: ?>
          Comparativa por año sobre toda la base (<?= $globalTotalEpisodes ?> ingresos · <?= $globalUniquePatients ?> pacientes únicos · <?= $globalSurgicalPct ?>% quirúrgicos globales).
        <?php endif; ?>
      </div>
      <div class="table-wrap">
        <table class="table-compact">
          <thead>
            <tr>
              <th>Año</th>
              <th>Ingresos<?= $filterChips ? ' (% real)' : '' ?></th>
              <th>Pacientes</th>
              <th>Alta UCI</th>
              <th>Trasl.</th>
              <th>Fallec.</th>
              <th>En Curso</th>
              <th>Estancia</th>
              <th>Quirúrgicos</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$yearBuckets): ?>
              <tr><td colspan="9" class="sub">Sin datos anuales para los filtros seleccionados.</td></tr>
            <?php else: ?>
              <?php foreach ($yearBuckets as $yb):
                $yKey = (string)$yb['year'];
                $yReal = $yearRealTotals[$yKey] ?? ['episodes' => $yb['episodes'], 'patients' => $yb['patients'], 'surgical' => $yb['surgical'], 'cardiac' => $yb['cardiac']];
                $yRealEp = (int)$yReal['episodes'];
                $yRealPat = count($yReal['patients']);
                $yPac = count($yb['patients']);
                $yEpPctYear = $yRealEp > 0 ? round(($yb['episodes'] / $yRealEp) * 100, 1) : 0;
                $yPacPct = $filterChips
                  ? ($yRealPat > 0 ? round(($yPac / $yRealPat) * 100, 1) : 0)
                  : ($globalUniquePatients > 0 ? round(($yPac / $globalUniquePatients) * 100, 1) : 0);
                $yMortPct = $yb['episodes'] > 0 ? round(($yb['defuncion'] / $yb['episodes']) * 100, 1) : 0;
                $yAvgLos = $yb['los'] ? round(array_sum($yb['los']) / count($yb['los']), 1) : 0;
                $yMedLos = compute_median($yb['los']);
                $ySurgPctReal = $yRealEp > 0 ? round(($yb['surgical'] / $yRealEp) * 100, 1) : 0;
                $ySurgPctFilt = $yb['episodes'] > 0 ? round(($yb['surgical'] / $yb['episodes']) * 100, 1) : 0;
                $ySurgPctAll = $globalTotalEpisodes > 0 ? round(($yb['surgical'] / $globalTotalEpisodes) * 100, 1) : 0;
              ?>
                <tr>
                  <td><strong><?= h($yb['year']) ?></strong></td>
                  <td><strong><?= (int)$yb['episodes'] ?></strong><?php if ($filterChips): ?> <span class="sub">(<?= $yEpPctYear ?>% de <?= $yRealEp ?>)</span><?php endif; ?></td>
                  <td><?= $yPac ?> (<?= $yPacPct ?>%<?= $filterChips ? ' de ' . $yRealPat : '' ?>)</td>
                  <td><?= (int)$yb['alta_piso'] ?></td>
                  <td><?= (int)$yb['traslado'] ?></td>
                  <td>
                    <span style="color:var(--danger);font-weight:600;"><?= (int)$yb['defuncion'] ?></span> (<?= $yMortPct ?>%)
                    <div class="micro-bar-track"><div class="micro-bar-fill" style="width:<?= min(100, max(0, $yMortPct)) ?>%;background:var(--danger);"></div></div>
                  </td>
                  <td><?= (int)$yb['sin_alta'] ?></td>
                  <td><?= $yAvgLos ?>d / <?= $yMedLos ?>d</td>
                  <td>
                    <?= (int)$yb['surgical'] ?> (<?= $filterChips ? $ySurgPctFilt . '% filt. · ' . $ySurgPctReal . '% año' : $ySurgPctReal . '% año · ' . $ySurgPctAll . '% global' ?>)<?php if ($yb['cardiac'] > 0): ?> <span class="badge badge-red"><?= (int)$yb['cardiac'] ?> card.</span><?php endif; ?>
                    <div class="micro-bar-track"><div class="micro-bar-fill" style="width:<?= min(100, max(0, $ySurgPctFilt)) ?>%;background:var(--primary);"></div></div>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </details>

    <?php if ($totalEpisodes > 0 && !empty($dxStats['therapy_stats'])): $thS = $dxStats['therapy_stats']; ?>
    <details class="collapsible-section" id="secTerapiasAltas" <?= ($therapy !== '' || $hasAlta !== '') ? 'open' : '' ?>>
      <summary>
        <span>Control de Notas de Alta y Soporte Vital / Indicaciones (<?= (int)$thS['formal_alta']['count'] ?> con alta formal · <?= $pendingAltaCount ?> sin nota alta · <?= (int)$thS['vasoactives']['count'] ?> vasoactivos · <?= (int)$thS['antibiotics']['count'] ?> antibióticos · <?= (int)$thS['ventilation']['count'] ?> VM)</span>
        <span class="summary-hint">clic para expandir / minimizar</span>
      </summary>
      <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin:4px 0 10px;padding:8px 10px;border:1px solid var(--border);border-radius:8px;background:var(--bg);">
        <span class="sub" style="margin:0;font-size:0.82rem;">Revisa y edita manualmente la fecha exacta de <strong>ingreso</strong> y <strong>alta</strong> de los pacientes pendientes o con discrepancias documentales.</span>
        <a class="btn btn-sm" href="<?= h($ctrlNavUrl) ?>">Abrir Control Ingreso / Alta →</a>
      </div>
      <div class="grid-2" style="gap:10px;margin-top:6px;">
        <div>
          <strong>Vasoactivos (<?= (int)$thS['vasoactives']['count'] ?> pac.)</strong>
          <?php if ($thS['vasoactives']['pids']): ?> <a href="<?= h($subStatLink($thS['vasoactives']['pids'])) ?>" class="sub">(ver todos)</a><?php endif; ?>
          <ul style="margin:4px 0;">
            <?php foreach (array_slice($thS['vasoactives']['by_drug'], 0, 5, true) as $dName => $dIt): ?>
              <li><?= h($dName) ?>: <strong><?= (int)$dIt['count'] ?></strong> <a href="<?= h($subStatLink($dIt['pids'])) ?>" class="sub">(ver)</a></li>
            <?php endforeach; ?>
          </ul>
          <strong>Sedoanalgesia (<?= (int)$thS['sedoanalgesia']['count'] ?> pac.)</strong>
          <?php if ($thS['sedoanalgesia']['pids']): ?> <a href="<?= h($subStatLink($thS['sedoanalgesia']['pids'])) ?>" class="sub">(ver todos)</a><?php endif; ?>
          <ul style="margin:4px 0;">
            <?php foreach (array_slice($thS['sedoanalgesia']['by_drug'], 0, 5, true) as $dName => $dIt): ?>
              <li><?= h($dName) ?>: <strong><?= (int)$dIt['count'] ?></strong> <a href="<?= h($subStatLink($dIt['pids'])) ?>" class="sub">(ver)</a></li>
            <?php endforeach; ?>
          </ul>
        </div>
        <div>
          <strong>Antibióticos (<?= (int)$thS['antibiotics']['count'] ?> pac.)</strong>
          <?php if ($thS['antibiotics']['pids']): ?> <a href="<?= h($subStatLink($thS['antibiotics']['pids'])) ?>" class="sub">(ver todos)</a><?php endif; ?>
          <ul style="margin:4px 0;">
            <?php foreach (array_slice($thS['antibiotics']['by_drug'], 0, 6, true) as $dName => $dIt): ?>
              <li><?= h($dName) ?>: <strong><?= (int)$dIt['count'] ?></strong> <a href="<?= h($subStatLink($dIt['pids'])) ?>" class="sub">(ver)</a></li>
            <?php endforeach; ?>
          </ul>
          <strong>Soporte Ventilatorio / O₂</strong>
          <ul style="margin:4px 0;">
            <?php foreach ($thS['ventilation']['by_mode'] as $vName => $vIt): ?>
              <li><?= h($vName) ?>: <strong><?= (int)$vIt['count'] ?></strong> <a href="<?= h($subStatLink($vIt['pids'])) ?>" class="sub">(ver)</a></li>
            <?php endforeach; ?>
          </ul>
        </div>
      </div>
    </details>
    <?php endif; ?>

    <?php if ($totalEpisodes > 0): ?>
    <details class="collapsible-section" id="secChartMonthly" open>
      <summary>
        <span>Ingresos y Patologías Principales por Mes</span>
        <span class="summary-hint">minimizar / expandir</span>
      </summary>
      <div class="sub" style="margin-bottom:8px;">
        Pasa el cursor o <strong>haz clic en una barra</strong> para ver e inspeccionar las historias de los pacientes de ese mes (<strong>1 patología principal por paciente</strong>).
        <?php if ($rangeTopDx): ?>
          <br><strong>Top 3 del rango actual (<?= $uniqueCount ?> pac.):</strong>
          <?php foreach ($rangeTopDx as $idx => $td):
            $tdHref = 'dx_report.php?' . http_build_query(array_merge($reportQuery, ['dx' => $td['dx']]));
          ?>
            <?= $idx > 0 ? ' · ' : '' ?><a href="<?= h($tdHref) ?>"><?= ($idx + 1) ?>. <?= h(mb_strlen($td['dx'], 'UTF-8') > 42 ? mb_substr($td['dx'], 0, 39, 'UTF-8') . '...' : $td['dx']) ?></a> (<?= (int)$td['patients'] ?> pac.)
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
      <canvas id="chartMonthly" height="115"></canvas>
      <div id="monthBarInspector" class="bar-inspector">
        <span class="sub">Haz clic en cualquier barra del gráfico para listar las patologías de ese mes y abrir la historia clínica de cada paciente.</span>
      </div>
    </details>

    <details class="collapsible-section" id="secChartCats" open>
      <summary>
        <span>Distribución por Categoría Clínica</span>
        <span class="summary-hint">minimizar / expandir</span>
      </summary>
      <div class="sub" style="margin-bottom:8px;">Haz clic en cualquier barra para ver y abrir las historias de los pacientes incluidos en esa categoría.</div>
      <canvas id="chartCats" height="125"></canvas>
      <div id="catBarInspector" class="bar-inspector">
        <span class="sub">Haz clic en una barra de categoría para inspeccionar sus pacientes.</span>
      </div>
    </details>
    <?php endif; ?>
  </div>

  <?php if ($totalEpisodes > 0): ?>
  <div class="tab-panel" id="tabPanelTopDx">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:10px;">
      <div>
        <h3 style="margin:0;">Principales Diagnósticos (Top 10 por Paciente)</h3>
        <div class="sub">Agrupados por patología principal a partir de los 3 primeros diagnósticos de admisión (máx. 1 por mes y paciente cuando registra diagnóstico).</div>
      </div>
      <a class="btn btn-secondary btn-sm" href="dx_report.php<?= $reportQueryStr !== '' ? '?' . h($reportQueryStr) : '' ?>">
        Ver Informe Completo (<?= count($rankedDx) ?> dx · <?= (int)$dxStats['patients_with_dx_count'] ?> pac.)
      </a>
    </div>
    <div class="table-wrap">
      <table class="table-compact" id="topDxTable">
        <thead>
          <tr>
            <th style="width:45px;">#</th>
            <th>Diagnóstico</th>
            <th style="width:110px;">Pacientes</th>
            <th style="width:90px;">% Pac.</th>
            <th style="width:110px;">Mes-Pac.</th>
            <th style="width:130px;">Detalle</th>
          </tr>
        </thead>
        <tbody>
          <?php if (!$rankedDx): ?>
            <tr><td colspan="6" class="sub">Sin diagnósticos registrados para el rango seleccionado.</td></tr>
          <?php else: ?>
            <?php foreach (array_slice($rankedDx, 0, 10) as $idx => $item):
              $dxHref = 'dx_report.php?' . http_build_query(array_merge($reportQuery, ['dx' => $item['dx']]));
            ?>
              <tr>
                <td><?= $idx + 1 ?></td>
                <td><?= h($item['dx']) ?></td>
                <td><strong><?= (int)$item['patients'] ?></strong></td>
                <td><?= h((string)$item['pct']) ?>%</td>
                <td><?= (int)$item['patient_months'] ?></td>
                <td><a class="btn btn-secondary btn-sm" href="<?= h($dxHref) ?>">Ver pacientes</a></td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
  <?php endif; ?>
</div>
</div><!-- /.dashboard-left -->

<div class="dashboard-right">
<div class="card">
  <div class="report-banner" style="margin-bottom:8px;padding:8px 10px;">
    <div style="min-width:190px;flex:1;">
      <h3 style="margin:0;font-size:0.98rem;">Pacientes Filtrados (<?= $totalEpisodes ?> ing. · <?= $uniqueCount ?> pac.)</h3>
      <div class="sub" style="font-size:0.78rem;"><?= h($filterSummary) ?> · <?= min($totalEpisodes, 200) ?>/<?= $totalEpisodes ?></div>
    </div>
    <div style="display:flex;gap:5px;flex-wrap:wrap;align-items:center;">
      <button type="button" class="btn btn-secondary btn-sm" id="toggleExpandListBtn" onclick="toggleExpandRightList()">⤢ Ampliar</button>
      <a class="btn btn-success btn-sm" href="?<?= h(http_build_query(array_merge($_GET, ['export' => 'xlsx']))) ?>">Excel</a>
    </div>
  </div>
  <?php if ($totalEpisodes === 0): ?>
    <p class="sub">No hay episodios cargados con estos filtros. Ve a <a href="import.php">Subir / Importar</a> para cargar tu lote.</p>
  <?php else: ?>
    <div style="display:flex;gap:8px;align-items:center;margin-bottom:8px;">
      <input type="text" id="quickEpFilter" placeholder="Filtrar rápido en esta lista por nombre o diagnóstico..." style="width:100%;padding:6px 10px;font-size:0.84rem;">
    </div>
    <div class="split-table-wrap">
      <table class="table-compact" id="episodesRightTable">
        <thead>
          <tr>
            <th class="col-num" style="width:48px;">#</th>
            <th style="width:168px;">Paciente</th>
            <th style="width:108px;">Ingreso / Alta</th>
            <th>Diagnóstico Principal</th>
            <th style="width:52px;">Ficha</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach (array_slice($episodes, 0, 200) as $epIdx => $ep): [$stLabel, $stCls] = stay_status_badge($ep['stay_status']);
            $epLos = compute_episode_los_days($ep['admission_date'] ?? null, $ep['discharge_date'] ?? null, $ep['los_days'] ?? null);
          ?>
            <tr>
              <td class="sub col-num"><?= $epIdx + 1 ?></td>
              <td>
                <a href="patient_detail.php?id=<?= (int)$ep['patient_id'] ?>"><strong><?= h($ep['canonical_name']) ?></strong></a>
                <div class="sub" style="font-size:0.74rem;margin-top:2px;">
                  <?= $ep['age_at_admission'] ? (int)$ep['age_at_admission'] . 'a' : '—' ?> / <?= h($ep['sex']) ?>
                  <span class="badge <?= h($stCls) ?>"><?= h($stLabel) ?></span>
                  <?php if ($ep['is_readmission']): ?><span class="badge badge-purple">Reing. #<?= (int)$ep['episode_sequence'] ?></span><?php endif; ?>
                  <?php if ($ep['is_cardiac_surgery']): ?><span class="badge badge-red">Card.</span><?php endif; ?>
                  <?php if (!empty($ep['has_vasoactives'])): ?><span class="badge badge-amber">Vaso.</span><?php endif; ?>
                  <?php if (!empty($ep['has_mechanical_vent'])): ?><span class="badge badge-blue">VM</span><?php endif; ?>
                  <?php if ($ep['needs_review']): ?><span class="badge badge-amber">Rev.</span><?php endif; ?>
                </div>
              </td>
              <td>
                <?php
                  $admMissing = empty($ep['admission_date']);
                  $disMissing = empty($ep['discharge_date']);
                  $epNoAlta = empty($ep['has_formal_alta']) || $ep['stay_status'] === 'SIN_NOTA_ALTA';
                ?>
                <div class="cf-dash-date<?= $admMissing ? ' is-missing' : '' ?>"><span class="cf-inline-lbl">Ing:</span><?= $admMissing ? 'FALTA' : h(format_date_es($ep['admission_date'])) ?></div>
                <div class="cf-dash-date<?= $disMissing ? ' is-missing' : ($epNoAlta ? ' is-pending' : '') ?>"><span class="cf-inline-lbl">Alta:</span><?= $disMissing ? 'FALTA' : h(format_date_es($ep['discharge_date'])) ?></div>
                <?php if ($epNoAlta): ?><div class="cf-dash-date is-pending" style="font-size:0.7rem;">Sin nota alta</div><?php endif; ?>
                <?php if ($epLos !== null): ?><div class="sub" style="font-size:0.73rem;"><strong><?= $epLos ?>d</strong></div><?php endif; ?>
              </td>
              <td>
                <div style="font-size:0.79rem;line-height:1.3;"><?= h($ep['primary_diagnosis'] ?: 'Sin diagnóstico') ?></div>
                <?php if (!empty($ep['categories_cache'])): ?><div class="sub" style="font-size:0.72rem;margin-top:2px;"><?= h($ep['categories_cache']) ?></div><?php endif; ?>
                <?php if (!empty($ep['therapies_summary'])): ?><div class="sub" style="font-size:0.7rem;margin-top:2px;"><?= h(mb_substr((string)$ep['therapies_summary'], 0, 95, 'UTF-8')) ?></div><?php endif; ?>
              </td>
              <td><a class="btn btn-secondary btn-sm" style="padding:4px 7px;font-size:0.75rem;" href="episode_edit.php?id=<?= (int)$ep['id'] ?>">Ver</a></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>
</div><!-- /.dashboard-right -->
</div><!-- /.dashboard-split -->

<script>
function togglePeriodMode(prefix, mode) {
  const mWrap = document.getElementById(prefix + 'MonthWrap');
  const mToWrap = document.getElementById(prefix + 'MonthToWrap');
  const mSel = document.getElementById(prefix + 'Month');
  const mToSel = document.getElementById(prefix + 'MonthTo');
  const mLbl = document.getElementById(prefix + 'MonthLbl');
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
function toggleFiltersDrawer(forceState) {
  const card = document.getElementById('dashFilterCard');
  const btn = document.getElementById('toggleFiltersBtn');
  if (!card || !btn) return;
  const collapse = typeof forceState === 'boolean' ? forceState : !card.classList.contains('is-collapsed');
  card.classList.toggle('is-collapsed', collapse);
  btn.textContent = collapse ? '▼ Mostrar filtros' : '▲ Minimizar filtros';
  try { localStorage.setItem('uci_filters_min', collapse ? '1' : '0'); } catch (e) {}
}
function toggleAdvFiltersBox() {
  const box = document.getElementById('advFilterBox');
  if (!box) return;
  box.style.display = (box.style.display === 'none' || !box.style.display) ? 'block' : 'none';
}
function toggleExpandRightList(forceExpand) {
  const split = document.getElementById('dashboardSplit');
  const btn = document.getElementById('toggleExpandListBtn');
  if (!split || !btn) return;
  const expand = typeof forceExpand === 'boolean' ? forceExpand : !split.classList.contains('list-expanded');
  split.classList.toggle('list-expanded', expand);
  btn.textContent = expand ? '⤡ Vista dividida' : '⤢ Ampliar';
}
function switchDashTab(tab) {
  const map = {
    overview: ['tabBtnOverview', 'tabPanelOverview'],
    topdx: ['tabBtnTopDx', 'tabPanelTopDx']
  };
  Object.keys(map).forEach(function (k) {
    const [bId, pId] = map[k];
    const b = document.getElementById(bId);
    const p = document.getElementById(pId);
    if (b) b.classList.toggle('active', k === tab);
    if (p) p.classList.toggle('active', k === tab);
  });
  if (tab === 'overview') {
    try {
      if (window.uciCharts) {
        window.uciCharts.forEach(function (c) { c && c.resize(); });
      }
    } catch (e) {}
  }
}
(function () {
  try {
    if (localStorage.getItem('uci_filters_min') === '1') {
      toggleFiltersDrawer(true);
    }
  } catch (e) {}
})();
</script>
<?php if ($totalEpisodes > 0): ?>
<script>
(function () {
  var qIn = document.getElementById('quickEpFilter');
  var tbl = document.getElementById('episodesRightTable');
  if (qIn && tbl) {
    qIn.addEventListener('input', function () {
      var term = qIn.value.trim().toLowerCase();
      tbl.querySelectorAll('tbody tr').forEach(function (tr) {
        tr.style.display = (!term || tr.textContent.toLowerCase().indexOf(term) !== -1) ? '' : 'none';
      });
    });
  }
})();
if (typeof Chart !== 'undefined') {
const monthlyMeta = <?= json_encode($monthlyMeta, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
const catChartMeta = <?= json_encode($catChartMeta, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;

function renderPatientPills(container, patientsList, maxItems) {
  const list = maxItems ? patientsList.slice(0, maxItems) : patientsList;
  list.forEach(function (p) {
    const a = document.createElement('a');
    a.className = 'bar-pat-pill';
    a.href = 'patient_detail.php?id=' + encodeURIComponent(p.id);
    a.textContent = p.name;
    container.appendChild(a);
  });
  if (maxItems && patientsList.length > maxItems) {
    const more = document.createElement('span');
    more.className = 'sub';
    more.style.marginLeft = '4px';
    more.textContent = '+' + (patientsList.length - maxItems) + ' más';
    container.appendChild(more);
  }
}

function showMonthInspector(idx) {
  const box = document.getElementById('monthBarInspector');
  const m = monthlyMeta[idx];
  if (!box || !m) return;
  box.innerHTML = '';

  const head = document.createElement('div');
  head.className = 'bar-inspector-head';
  const title = document.createElement('strong');
  title.textContent = m.label + ' — ' + m.episodes + ' ing. · ' + m.patients + ' pac.';
  head.appendChild(title);

  if (m.allPids && m.allPids.length) {
    const allLink = document.createElement('a');
    allLink.className = 'btn btn-secondary btn-sm';
    allLink.href = 'patients.php?pids=' + encodeURIComponent(m.allPids.join(',')) + '&year=' + encodeURIComponent(m.year) + '&month=' + encodeURIComponent(m.month);
    allLink.textContent = 'Ver los ' + m.patients + ' pac. en Lista';
    head.appendChild(allLink);
  }
  box.appendChild(head);

  const items = m.allDx || [];
  if (!items.length) {
    const empty = document.createElement('div');
    empty.className = 'sub';
    empty.textContent = 'Sin diagnósticos agrupados en este mes.';
    box.appendChild(empty);
    return;
  }

  items.forEach(function (d) {
    const row = document.createElement('div');
    row.className = 'bar-dx-row';
    const topLine = document.createElement('div');
    topLine.style.display = 'flex';
    topLine.style.justifyContent = 'space-between';
    topLine.style.gap = '6px';
    const dxTitle = document.createElement('span');
    dxTitle.innerHTML = '<strong>' + d.patients + ' pac. (' + d.pct + '%)</strong> — ';
    dxTitle.appendChild(document.createTextNode(d.dx));
    topLine.appendChild(dxTitle);

    if (d.pids && d.pids.length) {
      const grp = document.createElement('a');
      grp.className = 'sub';
      grp.style.whiteSpace = 'nowrap';
      grp.href = 'patients.php?pids=' + encodeURIComponent(d.pids.join(',')) + '&year=' + encodeURIComponent(m.year) + '&month=' + encodeURIComponent(m.month);
      grp.textContent = 'ver grupo';
      topLine.appendChild(grp);
    }
    row.appendChild(topLine);

    if (d.patients_list && d.patients_list.length) {
      const pillsWrap = document.createElement('div');
      renderPatientPills(pillsWrap, d.patients_list, 10);
      row.appendChild(pillsWrap);
    }
    box.appendChild(row);
  });
}

function showCatInspector(idx) {
  const box = document.getElementById('catBarInspector');
  const c = catChartMeta[idx];
  if (!box || !c) return;
  box.innerHTML = '';

  const head = document.createElement('div');
  head.className = 'bar-inspector-head';
  const title = document.createElement('strong');
  title.textContent = c.name + ' (' + c.patients_list.length + ' pac. únicos · ' + c.count + ' ing.)';
  head.appendChild(title);

  if (c.pids && c.pids.length) {
    const allLink = document.createElement('a');
    allLink.className = 'btn btn-secondary btn-sm';
    allLink.href = 'patients.php?pids=' + encodeURIComponent(c.pids.join(','));
    allLink.textContent = 'Abrir listado (' + c.pids.length + ')';
    head.appendChild(allLink);
  }
  box.appendChild(head);

  const pillsWrap = document.createElement('div');
  renderPatientPills(pillsWrap, c.patients_list || [], 20);
  box.appendChild(pillsWrap);
}

function getChartThemePalette() {
  const dark = document.documentElement.getAttribute('data-theme') === 'dark';
  return {
    tick: dark ? '#94a3b8' : '#475569',
    grid: dark ? '#1f2d45' : '#e2e8f0',
    barBlue: dark ? '#3b82f6' : '#2563eb',
    barTeal: dark ? '#14b8a6' : '#0d9488'
  };
}
const pal0 = getChartThemePalette();
const chartMonthly = new Chart(document.getElementById('chartMonthly'), {
  type: 'bar',
  data: {
    labels: <?= json_encode(array_keys($monthlyCounts)) ?>,
    datasets: [{ label: 'Episodios', data: <?= json_encode(array_values($monthlyCounts)) ?>, backgroundColor: pal0.barBlue }]
  },
  options: {
    interaction: { mode: 'index', intersect: false },
    onHover: function (evt, els) {
      if (evt && evt.native && evt.native.target) evt.native.target.style.cursor = els.length ? 'pointer' : 'default';
    },
    onClick: function (evt, els) {
      if (els && els.length) showMonthInspector(els[0].index);
    },
    plugins: {
      legend: { display: false },
      tooltip: {
        displayColors: false,
        padding: 12,
        callbacks: {
          title(items) {
            const idx = items[0]?.dataIndex ?? -1;
            const m = monthlyMeta[idx];
            return m ? `${m.label} (${m.ym})` : (items[0]?.label || '');
          },
          label(item) {
            const m = monthlyMeta[item.dataIndex];
            if (!m) return `Episodios: ${item.formattedValue}`;
            return `Episodios: ${m.episodes} (${m.patients} pac. únicos · ${m.pctAllPatients}% del total)`;
          },
          afterBody(items) {
            const idx = items[0]?.dataIndex ?? -1;
            const m = monthlyMeta[idx];
            if (!m) return [];
            const lines = [];
            if (m.topDx && m.topDx.length) {
              lines.push('', 'Patologías principales (clic para ver historias):');
              m.topDx.forEach((d, i) => {
                const name = d.dx.length > 52 ? d.dx.slice(0, 49) + '...' : d.dx;
                lines.push(`${i + 1}. ${name} — ${d.patients} pac. (${d.pct}%)`);
              });
            }
            if (m.missingPatients && m.missingPatients.length) {
              lines.push('', 'Sin diagnóstico estructurado:');
              m.missingPatients.slice(0, 3).forEach(pName => lines.push(`• ${pName}`));
            }
            if (!lines.length) {
              return ['', 'Sin diagnósticos registrados en este mes'];
            }
            return lines;
          }
        }
      }
    },
    scales: {
      x: { ticks: { color: pal0.tick }, grid: { color: pal0.grid } },
      y: { beginAtZero: true, ticks: { precision: 0, color: pal0.tick }, grid: { color: pal0.grid } }
    }
  }
});
const chartCats = new Chart(document.getElementById('chartCats'), {
  type: 'bar',
  data: {
    labels: <?= json_encode(array_keys($catChartSlice)) ?>,
    datasets: [{ label: 'Casos', data: <?= json_encode(array_values($catChartSlice)) ?>, backgroundColor: pal0.barTeal }]
  },
  options: {
    indexAxis: 'y',
    onHover: function (evt, els) {
      if (evt && evt.native && evt.native.target) evt.native.target.style.cursor = els.length ? 'pointer' : 'default';
    },
    onClick: function (evt, els) {
      if (els && els.length) showCatInspector(els[0].index);
    },
    plugins: { legend: { display: false } },
    scales: {
      x: { beginAtZero: true, ticks: { precision: 0, color: pal0.tick }, grid: { color: pal0.grid } },
      y: { ticks: { color: pal0.tick }, grid: { color: pal0.grid } }
    }
  }
});
window.uciCharts = [chartMonthly, chartCats];
window.onUciThemeChange = function () {
  const pal = getChartThemePalette();
  chartMonthly.data.datasets[0].backgroundColor = pal.barBlue;
  chartCats.data.datasets[0].backgroundColor = pal.barTeal;
  [chartMonthly, chartCats].forEach(c => {
    ['x', 'y'].forEach(ax => {
      if (c.options.scales[ax]) {
        c.options.scales[ax].ticks.color = pal.tick;
        c.options.scales[ax].grid.color = pal.grid;
      }
    });
    c.update();
  });
};
}
</script>
<?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
