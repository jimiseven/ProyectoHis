<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/lib/Helpers.php';

require_login();
$pdo = get_db();

$allowedViews = [
    'repeats_alert',
    'repeats_overlap',
    'repeats_all',
    'single_incomplete',
    'all_patients',
];
$view = (string)($_GET['view'] ?? 'repeats_alert');
if (!in_array($view, $allowedViews, true)) {
    $view = 'repeats_alert';
}
$year = trim((string)($_GET['year'] ?? ''));
if ($year !== '' && !ctype_digit($year)) {
    $year = '';
}
$q = trim((string)($_GET['q'] ?? ''));
$qLow = norm_lower($q);
$sort = (string)($_GET['sort'] ?? 'urgency');
if (!in_array($sort, ['urgency', 'episodes_desc', 'name_asc'], true)) {
    $sort = 'urgency';
}
$perPageRaw = (string)($_GET['per_page'] ?? '30');
if (!in_array($perPageRaw, ['30', '60', 'all'], true)) {
    $perPageRaw = '30';
}
$page = max(1, (int)($_GET['page'] ?? 1));

$yearsAvail = $pdo->query('SELECT DISTINCT year FROM episodes WHERE year IS NOT NULL ORDER BY year DESC')->fetchAll(PDO::FETCH_COLUMN);

$allEpisodes = $pdo->query(
    'SELECT e.*, p.canonical_name, p.document_id, p.sex
     FROM episodes e
     JOIN patients p ON p.id = e.patient_id
     ORDER BY e.patient_id ASC, e.admission_date ASC, e.id ASC'
)->fetchAll();

$docsByEp = [];
foreach ($pdo->query('SELECT id, episode_id, filename, rel_path, doc_role, doc_date FROM episode_documents ORDER BY doc_date ASC, id ASC') as $d) {
    $docsByEp[(int)$d['episode_id']][] = $d;
}

$epsByPat = [];
foreach ($allEpisodes as $ep) {
    $epsByPat[(int)$ep['patient_id']][] = $ep;
}

$counts = [
    'repeat_patients' => 0,
    'repeat_with_alert' => 0,
    'repeat_with_incomplete' => 0,
    'repeat_with_overlap' => 0,
    'repeat_ep_complete' => 0,
    'repeat_ep_partial' => 0,
    'repeat_ep_incomplete' => 0,
    'single_incomplete' => 0,
    'total_patients' => 0,
];

$patientCards = [];
foreach ($epsByPat as $pid => $epList) {
    $counts['total_patients']++;
    $epCount = count($epList);
    $isRepeat = ($epCount >= 2);
    $enrichedEps = [];
    $compCnt = 0;
    $partCnt = 0;
    $incCnt = 0;
    $hasOverlap = false;
    $hasDupOrMismatch = false;
    $firstPendingEpId = null;
    $searchBlob = norm_lower((string)$epList[0]['canonical_name'] . ' ' . (string)($epList[0]['document_id'] ?? '') . ' #' . $pid);
    $matchesYear = ($year === '');

    foreach ($epList as $ep) {
        $epId = (int)$ep['id'];
        $ctrl = analyze_episode_date_control($ep, $docsByEp[$epId] ?? [], $epList, $docsByEp);
        $comp = compute_episode_completeness($ctrl, $ep);
        $ep['_ctrl'] = $ctrl;
        $ep['_comp'] = $comp;
        $enrichedEps[] = $ep;

        if ($comp['level'] === 'COMPLETO') $compCnt++;
        elseif ($comp['level'] === 'PARCIAL') $partCnt++;
        else {
            $incCnt++;
            if ($firstPendingEpId === null) $firstPendingEpId = $epId;
        }
        if ($ctrl['is_pending']) {
            $hasDupOrMismatch = true;
            if ($firstPendingEpId === null) $firstPendingEpId = $epId;
        }
        foreach ($ctrl['possible_duplicates'] as $pd) {
            if ($pd['gap_days'] !== null && $pd['gap_days'] < 0) {
                $hasOverlap = true;
            }
        }
        $searchBlob .= ' #' . $epId . ' ' . norm_lower((string)($ep['folder_paths'] ?? '') . ' ' . ($ctrl['adm_date'] ?? '') . ' ' . ($ctrl['dis_date'] ?? ''));
        if ($year !== '') {
            $yInt = (int)$year;
            if ((int)($ep['year'] ?? 0) === $yInt || (int)($ep['admission_year'] ?? 0) === $yInt || (int)($ep['discharge_year'] ?? 0) === $yInt) {
                $matchesYear = true;
            }
        }
    }

    if ($isRepeat) {
        $counts['repeat_patients']++;
        if ($incCnt > 0 || $partCnt > 0 || $hasOverlap || $hasDupOrMismatch) {
            $counts['repeat_with_alert']++;
        }
        if ($incCnt > 0) $counts['repeat_with_incomplete']++;
        if ($hasOverlap) $counts['repeat_with_overlap']++;
        $counts['repeat_ep_complete'] += $compCnt;
        $counts['repeat_ep_partial'] += $partCnt;
        $counts['repeat_ep_incomplete'] += $incCnt;
    } elseif ($incCnt > 0) {
        $counts['single_incomplete']++;
    }

    $matchView = match ($view) {
        'repeats_alert' => ($isRepeat && ($incCnt > 0 || $hasOverlap || $hasDupOrMismatch)),
        'repeats_overlap' => ($isRepeat && $hasOverlap),
        'repeats_all' => $isRepeat,
        'single_incomplete' => ($incCnt > 0),
        default => true,
    };
    if (!$matchView || !$matchesYear) {
        continue;
    }
    if ($qLow !== '' && !str_contains($searchBlob, $qLow)) {
        continue;
    }

    $urgency = 90;
    if ($incCnt > 0 && $hasOverlap) $urgency = 10;
    elseif ($incCnt > 0) $urgency = 20;
    elseif ($hasOverlap) $urgency = 30;
    elseif ($hasDupOrMismatch) $urgency = 40;
    elseif ($partCnt > 0) $urgency = 50;

    $patientCards[] = [
        'patient_id' => $pid,
        'name' => (string)$epList[0]['canonical_name'],
        'document_id' => (string)($epList[0]['document_id'] ?? ''),
        'sex' => (string)($epList[0]['sex'] ?? 'UNKNOWN'),
        'episodes' => $enrichedEps,
        'ep_count' => $epCount,
        'complete_cnt' => $compCnt,
        'partial_cnt' => $partCnt,
        'incomplete_cnt' => $incCnt,
        'has_overlap' => $hasOverlap,
        'first_pending_ep' => $firstPendingEpId ?: (int)$enrichedEps[0]['id'],
        'urgency' => $urgency,
    ];
}

usort($patientCards, static function (array $a, array $b) use ($sort): int {
    return match ($sort) {
        'episodes_desc' => ($b['ep_count'] <=> $a['ep_count']) ?: strcmp($a['name'], $b['name']),
        'name_asc' => strcmp($a['name'], $b['name']),
        default => ($a['urgency'] <=> $b['urgency'])
            ?: ($b['incomplete_cnt'] <=> $a['incomplete_cnt'])
            ?: ($b['ep_count'] <=> $a['ep_count'])
            ?: strcmp($a['name'], $b['name']),
    };
});

$viewLabels = [
    'repeats_alert' => 'Repetidos con incompletos / alertas / solapamientos',
    'repeats_overlap' => 'Repetidos con fechas solapadas',
    'repeats_all' => 'Todos los repetidos (≥ 2 ingresos)',
    'single_incomplete' => 'Todos los pacientes con ingreso incompleto',
    'all_patients' => 'Todos los pacientes',
];

$totalMatched = count($patientCards);
$perPage = $perPageRaw === 'all' ? max(1, $totalMatched) : (int)$perPageRaw;
$totalPages = max(1, (int)ceil($totalMatched / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;
$pageCards = array_slice($patientCards, $offset, $perPage);

$baseQ = ['view' => $view, 'year' => $year, 'q' => $q, 'sort' => $sort, 'per_page' => $perPageRaw];
$kpiUrl = static function (string $targetView) use ($baseQ): string {
    $params = array_filter(['view' => $targetView, 'year' => $baseQ['year'], 'q' => $baseQ['q'], 'sort' => $baseQ['sort'] !== 'urgency' ? $baseQ['sort'] : '']);
    return 'mapa_ingresos.php' . ($params ? '?' . http_build_query($params) : '');
};
$pageUrl = static function (int $p) use ($baseQ): string {
    $params = array_filter(array_merge($baseQ, ['page' => $p > 1 ? $p : '']));
    return 'mapa_ingresos.php' . ($params ? '?' . http_build_query($params) : '');
};

$pageTitle = 'Mapa Visual de Ingresos y Completitud - UCI';
$wideContainer = true;
require __DIR__ . '/includes/header.php';
?>
<div class="page-head" style="margin-bottom:12px;">
  <div>
    <h1>Mapa Visual de Ingresos y Completitud <span class="badge badge-purple" style="vertical-align:middle;"><?= $totalMatched ?> pacientes</span></h1>
    <div class="sub">Visualiza en línea de tiempo (secuencial o escala real Gantt) los ingresos de cada paciente, brechas entre estancias, solapamientos y si cada ingreso está completo.</div>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap;">
    <a class="btn btn-secondary" href="control_fechas.php">Control Ingreso / Alta</a>
    <a class="btn btn-secondary" href="patients.php?repeats=1">Lista de Repetidos</a>
    <a class="btn btn-secondary" href="index.php">← Dashboard</a>
  </div>
</div>

<div class="cf-kpi-grid">
  <a class="cf-kpi<?= $view === 'repeats_all' ? ' active' : '' ?>" href="<?= h($kpiUrl('repeats_all')) ?>">
    <div class="label">Pacientes Repetidos</div>
    <div class="val" style="color:var(--primary);"><?= $counts['repeat_patients'] ?></div>
    <div class="hint">Con ≥ 2 ingresos registrados</div>
  </a>
  <a class="cf-kpi<?= $view === 'single_incomplete' ? ' active' : '' ?>" href="<?= h($kpiUrl('single_incomplete')) ?>">
    <div class="label">Con Incompleto (rep.)</div>
    <div class="val" style="color:var(--danger);"><?= $counts['repeat_with_incomplete'] ?></div>
    <div class="hint">Total c/incompleto: <?= $counts['repeat_with_incomplete'] + $counts['single_incomplete'] ?> pac.</div>
  </a>
  <a class="cf-kpi<?= $view === 'repeats_overlap' ? ' active' : '' ?>" href="<?= h($kpiUrl('repeats_overlap')) ?>">
    <div class="label">Con Solapamiento</div>
    <div class="val" style="color:var(--warning);"><?= $counts['repeat_with_overlap'] ?></div>
    <div class="hint">Fechas cruzadas entre ingresos</div>
  </a>
  <div class="cf-kpi" style="cursor:default;">
    <div class="label">Ingresos Completos</div>
    <div class="val" style="color:var(--success);"><?= $counts['repeat_ep_complete'] ?></div>
    <div class="hint">Dentro de pacientes repetidos</div>
  </div>
  <div class="cf-kpi" style="cursor:default;">
    <div class="label">Ingresos Parciales</div>
    <div class="val" style="color:#d97706;"><?= $counts['repeat_ep_partial'] ?></div>
    <div class="hint">Falta doc. o hay dif./dup.</div>
  </div>
  <div class="cf-kpi" style="cursor:default;">
    <div class="label">Ingresos Incompletos</div>
    <div class="val" style="color:var(--danger);"><?= $counts['repeat_ep_incomplete'] ?></div>
    <div class="hint">Falta fecha o nota de alta</div>
  </div>
</div>

<div class="card filter-strip-card" style="margin-bottom:14px;">
  <form method="get" class="filter-row-compact" style="margin-top:0;">
    <div class="field" style="min-width:270px;">
      <label>Mostrar pacientes</label>
      <select name="view">
        <?php foreach ($viewLabels as $vk => $vl): ?>
          <option value="<?= h($vk) ?>" <?= $view === $vk ? 'selected' : '' ?>><?= h($vl) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="field" style="min-width:95px;">
      <label>Año</label>
      <select name="year">
        <option value="">Todos</option>
        <?php foreach ($yearsAvail as $yOpt): ?>
          <option value="<?= (int)$yOpt ?>" <?= (string)$year === (string)$yOpt ? 'selected' : '' ?>><?= (int)$yOpt ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="field" style="min-width:200px;flex:1;">
      <label>Buscar paciente / CI / #episodio</label>
      <input type="text" name="q" value="<?= h($q) ?>" placeholder="ej. Edith, Puma, #579...">
    </div>
    <div class="field" style="min-width:165px;">
      <label>Ordenar por</label>
      <select name="sort">
        <option value="urgency" <?= $sort === 'urgency' ? 'selected' : '' ?>>Urgentes primero</option>
        <option value="episodes_desc" <?= $sort === 'episodes_desc' ? 'selected' : '' ?>>Más ingresos primero</option>
        <option value="name_asc" <?= $sort === 'name_asc' ? 'selected' : '' ?>>Nombre A–Z</option>
      </select>
    </div>
    <div class="field" style="min-width:85px;">
      <label>Mostrar</label>
      <select name="per_page">
        <option value="30" <?= $perPageRaw === '30' ? 'selected' : '' ?>>30</option>
        <option value="60" <?= $perPageRaw === '60' ? 'selected' : '' ?>>60</option>
        <option value="all" <?= $perPageRaw === 'all' ? 'selected' : '' ?>>Todos</option>
      </select>
    </div>
    <button type="submit" class="btn btn-sm" style="height:33px;">Aplicar</button>
    <a href="mapa_ingresos.php" class="btn btn-secondary btn-sm" style="height:33px;">Limpiar</a>
  </form>
  <div class="sub" style="margin-top:8px;font-size:0.8rem;">
    Vista actual: <strong><?= h($viewLabels[$view] ?? $view) ?></strong> ·
    Mostrando <?= $totalMatched > 0 ? ($offset + 1) . '–' . min($totalMatched, $offset + count($pageCards)) : '0' ?> de <?= $totalMatched ?> pacientes.
  </div>
</div>

<?php if (!$pageCards): ?>
  <div class="card">
    <p class="sub" style="margin:0;">
      No hay pacientes que coincidan con este filtro.
      <a href="<?= h($kpiUrl('repeats_all')) ?>">Ver todos los pacientes repetidos (<?= $counts['repeat_patients'] ?>)</a>.
    </p>
  </div>
<?php else: ?>
  <?php foreach ($pageCards as $pc):
      $cardCls = 'mi-pat-card' . ($pc['incomplete_cnt'] > 0 ? ' has-incomplete' : ($pc['has_overlap'] ? ' has-overlap' : ''));
  ?>
    <section class="<?= $cardCls ?>">
      <div class="mi-pat-head">
        <div>
          <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
            <h2 style="margin:0;font-size:1.08rem;">
              <a href="patient_detail.php?id=<?= $pc['patient_id'] ?>#mapa-ingresos"><?= h($pc['name']) ?></a>
            </h2>
            <span class="badge badge-gray">Paciente #<?= $pc['patient_id'] ?></span>
            <span class="badge badge-purple"><?= $pc['ep_count'] ?> <?= $pc['ep_count'] === 1 ? 'ingreso' : 'ingresos' ?></span>
            <?php if ($pc['incomplete_cnt'] > 0): ?><span class="badge badge-red"><?= $pc['incomplete_cnt'] ?> incompleto(s)</span><?php endif; ?>
            <?php if ($pc['has_overlap']): ?><span class="badge badge-amber">Fechas solapadas</span><?php endif; ?>
          </div>
          <div class="sub" style="font-size:0.8rem;">
            CI/HCL: <strong><?= h($pc['document_id'] ?: 'No registrado') ?></strong> ·
            Sexo: <strong><?= h($pc['sex']) ?></strong> ·
            Completos: <strong><?= $pc['complete_cnt'] ?>/<?= $pc['ep_count'] ?></strong>
          </div>
        </div>
        <div style="display:flex;gap:6px;flex-wrap:wrap;">
          <a class="btn btn-sm" href="control_fechas.php?ep=<?= $pc['first_pending_ep'] ?>">Controlar #<?= $pc['first_pending_ep'] ?></a>
          <a class="btn btn-secondary btn-sm" href="patient_detail.php?id=<?= $pc['patient_id'] ?>#mapa-ingresos">Ver Ficha</a>
        </div>
      </div>

      <?php
      $timelineEpisodes = $pc['episodes'];
      $timelineCurrentEpId = 0;
      $timelineCompact = true;
      require __DIR__ . '/includes/patient_timeline.php';
      ?>
    </section>
  <?php endforeach; ?>

  <?php if ($totalPages > 1): ?>
    <div class="card" style="padding:10px 14px;">
      <div class="cf-pager" style="margin-top:0;padding-top:0;border-top:none;">
        <div class="sub">Página <strong><?= $page ?></strong> de <strong><?= $totalPages ?></strong> (<?= $totalMatched ?> pacientes)</div>
        <div style="display:flex;gap:6px;flex-wrap:wrap;">
          <?php if ($page > 1): ?>
            <a class="btn btn-secondary btn-sm" href="<?= h($pageUrl(1)) ?>">« Primera</a>
            <a class="btn btn-secondary btn-sm" href="<?= h($pageUrl($page - 1)) ?>">‹ Anterior</a>
          <?php endif; ?>
          <?php if ($page < $totalPages): ?>
            <a class="btn btn-secondary btn-sm" href="<?= h($pageUrl($page + 1)) ?>">Siguiente ›</a>
            <a class="btn btn-secondary btn-sm" href="<?= h($pageUrl($totalPages)) ?>">Última »</a>
          <?php endif; ?>
        </div>
      </div>
    </div>
  <?php endif; ?>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
