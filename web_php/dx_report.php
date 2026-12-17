<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/lib/Helpers.php';
require_once __DIR__ . '/lib/DxStats.php';

require_login();
$pdo = get_db();

$built = build_dashboard_filters($_GET);
$f = $built['filters'];
$kwInfo = $built['kw_info'];
$whereSql = $built['whereSql'];
$params = $built['params'];
$includeSecondary = !empty($_GET['include_secondary']);

$episodes = fetch_filtered_episodes($pdo, $whereSql, $params, $kwInfo, $f);
$dxStats = compute_diagnosis_stats($pdo, $episodes, $whereSql, $params, $kwInfo, $includeSecondary, (string)($f['clinical_group'] ?? ''), (string)($f['category'] ?? ''));

$selectedDx = trim((string)($_GET['dx'] ?? ''));
$selectedDxNorm = $selectedDx !== '' ? (normalize_dx_stat_label($selectedDx) ?? norm_upper($selectedDx)) : '';
$sortMode = (string)($_GET['sort'] ?? 'grouped_date');
if (!in_array($sortMode, ['grouped_date', 'date_asc', 'date_desc', 'name_asc'], true)) {
    $sortMode = 'grouped_date';
}

$rankedDx = $dxStats['ranked_dx'];
$patientsList = $dxStats['patients_list'];
if ($selectedDxNorm !== '') {
    $patientsList = array_values(array_filter(
        $patientsList,
        static fn(array $p): bool => in_array($selectedDxNorm, $p['diagnoses'], true)
    ));
}

foreach ($patientsList as &$p) {
    if ($selectedDxNorm !== '' && isset($p['dx_dates'][$selectedDxNorm])) {
        $p['eff_sort_date'] = $p['dx_dates'][$selectedDxNorm]['sort_date'];
        $p['eff_ym'] = $p['dx_dates'][$selectedDxNorm]['ym'];
        $p['eff_adm_date'] = $p['dx_dates'][$selectedDxNorm]['adm_date'];
    } else {
        $p['eff_sort_date'] = $p['sort_date'];
        $p['eff_ym'] = $p['first_ym'];
        $p['eff_adm_date'] = $p['first_admission_date'];
    }
}
unset($p);

usort($patientsList, static function (array $a, array $b) use ($sortMode): int {
    return match ($sortMode) {
        'date_desc' => strcmp($b['eff_sort_date'], $a['eff_sort_date']) ?: strcmp($a['canonical_name'], $b['canonical_name']),
        'name_asc' => strcmp($a['canonical_name'], $b['canonical_name']),
        default => strcmp($a['eff_sort_date'], $b['eff_sort_date']) ?: strcmp($a['canonical_name'], $b['canonical_name']),
    };
});

$formatYmLabel = static function (string $ym): string {
    if (!preg_match('/^(\d{4})-(\d{2})$/', $ym, $m)) {
        return 'Sin fecha de ingreso';
    }
    return month_name_es((int)$m[2]) . ' ' . $m[1];
};

$groupedPatients = [];
if ($sortMode === 'grouped_date') {
    foreach ($patientsList as $p) {
        $groupedPatients[$p['eff_ym']][] = $p;
    }
    ksort($groupedPatients);
}

$baseQuery = $_GET;
unset($baseQuery['export'], $baseQuery['dx']);
$backUrl = 'index.php' . ($baseQuery ? '?' . http_build_query($baseQuery) : '');
$allDxUrl = 'dx_report.php' . ($baseQuery ? '?' . http_build_query($baseQuery) : '');

$exportType = $_GET['export'] ?? '';
if ($exportType === 'csv_dx') {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="informe_diagnosticos_sin_repetir.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['#', 'Diagnóstico', 'Pacientes únicos', '% sobre pacientes', 'Mes-Paciente (1 por mes/pac.)'], ';');
    foreach ($rankedDx as $idx => $item) {
        fputcsv($out, [$idx + 1, $item['dx'], $item['patients'], $item['pct'] . '%', $item['patient_months']], ';');
    }
    fclose($out);
    exit;
}

if ($exportType === 'csv_patients') {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="informe_pacientes_diagnosticos_sin_repetir.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['ID Paciente', 'Paciente', 'CI/HCL', 'Sexo', 'Fecha(s) de Ingreso', 'Meses en rango', 'Diagnósticos (1 por mes/paciente)'], ';');
    foreach ($patientsList as $p) {
        $parts = [];
        foreach ($p['by_month'] as $ym => $dxArr) {
            $parts[] = "[$ym] " . implode(' | ', $dxArr);
        }
        fputcsv($out, [
            $p['patient_id'],
            $p['canonical_name'],
            $p['document_id'] ?: '',
            $p['sex'],
            implode(', ', $p['admission_dates']),
            implode(', ', $p['months']),
            implode(' ; ', $parts),
        ], ';');
    }
    fclose($out);
    exit;
}

$filterMeta = describe_active_filters($f, $_GET, 'dx_report.php');
$filterDesc = [$filterMeta['summary']];

$pageTitle = 'Informe de Diagnósticos y Pacientes - UCI';
require __DIR__ . '/includes/header.php';
?>
<div class="page-head">
  <div>
    <h1>Informe Completo de Diagnósticos (Sin Repetir)</h1>
    <div class="sub">
      <?= h(implode(' · ', $filterDesc)) ?>
      <?php if ($selectedDxNorm !== ''): ?>
        <br><strong>Filtrado por diagnóstico:</strong> <?= h($selectedDxNorm) ?>
      <?php endif; ?>
    </div>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap;">
    <a class="btn btn-secondary" href="<?= h($backUrl) ?>">← Volver al Dashboard</a>
    <a class="btn btn-secondary" href="?<?= h(http_build_query(array_merge($_GET, ['export' => 'csv_dx']))) ?>">CSV Diagnósticos</a>
    <a class="btn btn-secondary" href="?<?= h(http_build_query(array_merge($_GET, ['export' => 'csv_patients']))) ?>">CSV Pacientes</a>
    <button type="button" class="btn" onclick="window.print()">Imprimir / PDF</button>
  </div>
</div>

<div class="kpi-grid">
  <div class="kpi">
    <div class="label">Diagnósticos Distintos</div>
    <div class="val"><?= count($rankedDx) ?></div>
    <div class="hint">Sin repetir en el rango</div>
  </div>
  <div class="kpi">
    <div class="label">Pacientes Considerados</div>
    <div class="val"><?= (int)$dxStats['patients_with_dx_count'] ?></div>
    <div class="hint">De <?= (int)$dxStats['total_unique_patients'] ?> únicos (solo con diagnóstico)</div>
  </div>
  <div class="kpi">
    <div class="label">Registros Mes-Paciente</div>
    <div class="val"><?= (int)$dxStats['total_patient_month_dx'] ?></div>
    <div class="hint">Máx. 1 por diagnóstico/mes/paciente</div>
  </div>
</div>

<?php if ($selectedDxNorm !== ''): ?>
  <div class="alert alert-info" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;">
    <span>Mostrando <strong><?= count($patientsList) ?></strong> paciente(s) únicos con el diagnóstico <strong><?= h($selectedDxNorm) ?></strong>.</span>
    <a class="btn btn-secondary btn-sm" href="<?= h($allDxUrl) ?>">Quitar filtro de diagnóstico</a>
  </div>
<?php endif; ?>

<div class="card">
  <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:10px;">
    <div>
      <h3 style="margin:0;">1. Todas las Patologías / Diagnósticos Tomados en Cuenta (<?= count($rankedDx) ?>)</h3>
      <div class="sub">Prioriza los diagnósticos de la Nota de Alta / Egreso (respaldo de Admisión) agrupados por patología principal (máx. 1 por mes/paciente).</div>
    </div>
    <input type="text" id="filterDxInput" placeholder="Filtrar diagnóstico en esta lista..." style="max-width:280px;" oninput="filterDxRows(this.value)">
    <?php
      $secToggleParams = $_GET;
      if ($includeSecondary) {
          unset($secToggleParams['include_secondary']);
      } else {
          $secToggleParams['include_secondary'] = '1';
      }
    ?>
    <a class="btn btn-secondary btn-sm" href="dx_report.php?<?= h(http_build_query($secToggleParams)) ?>">
      <?= $includeSecondary ? 'Ocultar Secundarios (Artrosis/Chagas/etc.)' : 'Incluir Secundarios' ?>
    </a>
  </div>
  <div class="table-wrap" style="max-height:420px;overflow:auto;">
    <table id="dxTable" class="table-compact">
      <thead>
        <tr>
          <th style="width:45px;">#</th>
          <th>Diagnóstico</th>
          <th style="width:110px;">Pacientes</th>
          <th style="width:90px;">% Pac.</th>
          <th style="width:110px;">Mes-Pac.</th>
          <th style="width:130px;">Acción</th>
        </tr>
      </thead>
      <tbody>
        <?php if (!$rankedDx): ?>
          <tr><td colspan="6" class="sub">Sin diagnósticos registrados en este rango.</td></tr>
        <?php else: ?>
          <?php foreach ($rankedDx as $idx => $item):
            $rowUrl = 'dx_report.php?' . http_build_query(array_merge($baseQuery, ['dx' => $item['dx']]));
            $isActiveDx = ($selectedDxNorm === $item['dx']);
          ?>
            <tr data-dx="<?= h(mb_strtolower($item['dx'], 'UTF-8')) ?>" <?= $isActiveDx ? 'class="row-highlight"' : '' ?>>
              <td><?= $idx + 1 ?></td>
              <td><?= h($item['dx']) ?></td>
              <td><strong><?= (int)$item['patients'] ?></strong></td>
              <td><?= h((string)$item['pct']) ?>%</td>
              <td><?= (int)$item['patient_months'] ?></td>
              <td><a class="btn btn-secondary btn-sm" href="<?= h($rowUrl) ?>">Ver pacientes</a></td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="card">
  <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:10px;">
    <div>
      <h3 style="margin:0;">2. Pacientes Tomados en Cuenta — Sin Repetir (<?= count($patientsList) ?>)</h3>
      <div class="sub">Cada paciente aparece una sola vez con sus patologías principales consideradas (priorizando Nota de Alta / Egreso, máximo 1 vez por mes por paciente).</div>
    </div>
    <form method="get" style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
      <?php foreach ($_GET as $gk => $gv): if ($gk === 'sort' || $gk === 'export' || is_array($gv)) continue; ?>
        <input type="hidden" name="<?= h((string)$gk) ?>" value="<?= h((string)$gv) ?>">
      <?php endforeach; ?>
      <label for="sortPatients" style="font-size:0.85rem;font-weight:600;">Agrupar / Ordenar:</label>
      <select id="sortPatients" name="sort" onchange="this.form.submit()">
        <option value="grouped_date" <?= $sortMode === 'grouped_date' ? 'selected' : '' ?>>Agrupado por Mes y Fecha de Ingreso</option>
        <option value="date_asc" <?= $sortMode === 'date_asc' ? 'selected' : '' ?>>Fecha de Ingreso (Más antiguo → Reciente)</option>
        <option value="date_desc" <?= $sortMode === 'date_desc' ? 'selected' : '' ?>>Fecha de Ingreso (Más reciente → Antiguo)</option>
        <option value="name_asc" <?= $sortMode === 'name_asc' ? 'selected' : '' ?>>Alfabético por Paciente (A–Z)</option>
      </select>
    </form>
  </div>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th style="width:45px;">#</th>
          <th>Paciente</th>
          <th style="width:110px;">CI / HCL</th>
          <th style="width:70px;">Sexo</th>
          <th style="width:140px;">Fecha de Ingreso</th>
          <th>Diagnósticos Considerados (1 por mes / paciente)</th>
        </tr>
      </thead>
      <tbody>
        <?php if (!$patientsList): ?>
          <tr><td colspan="6" class="sub">No hay pacientes con diagnósticos para mostrar con este filtro.</td></tr>
        <?php else: ?>
          <?php
            $groupsToRender = ($sortMode === 'grouped_date') ? $groupedPatients : ['' => $patientsList];
            $rowNum = 0;
            foreach ($groupsToRender as $ymKey => $groupRows):
          ?>
            <?php if ($sortMode === 'grouped_date'): ?>
              <tr class="row-group">
                <td colspan="6">
                  <?= h($formatYmLabel((string)$ymKey)) ?>
                  <span class="badge badge-blue" style="margin-left:6px;"><?= count($groupRows) ?> paciente<?= count($groupRows) === 1 ? '' : 's' ?></span>
                </td>
              </tr>
            <?php endif; ?>
            <?php foreach ($groupRows as $p): $rowNum++; ?>
              <tr>
                <td><?= $rowNum ?></td>
                <td><a href="patient_detail.php?id=<?= (int)$p['patient_id'] ?>"><strong><?= h($p['canonical_name']) ?></strong></a></td>
                <td><?= h($p['document_id'] ?: '—') ?></td>
                <td><?= h($p['sex']) ?></td>
                <td>
                  <?php if ($p['admission_dates']): ?>
                    <strong><?= h($p['eff_adm_date'] ?: $p['admission_dates'][0]) ?></strong>
                    <?php if (count($p['admission_dates']) > 1): ?>
                      <div class="sub"><?= h(implode(', ', $p['admission_dates'])) ?></div>
                    <?php endif; ?>
                  <?php else: ?>
                    <span class="sub">Sin fecha (<?= h(implode(', ', $p['months'])) ?>)</span>
                  <?php endif; ?>
                </td>
                <td>
                  <?php foreach ($p['by_month'] as $ym => $dxArr): ?>
                    <div style="margin-bottom:4px;">
                      <span class="badge badge-gray"><?= h($ym) ?></span>
                      <?php $dxTotal = count($dxArr); foreach ($dxArr as $dxIdx => $dxTxt): ?>
                        <?php if ($selectedDxNorm !== '' && $selectedDxNorm === $dxTxt): ?>
                          <strong><?= h($dxTxt) ?></strong>
                        <?php else: ?>
                          <?= h($dxTxt) ?>
                        <?php endif; ?>
                        <?= $dxIdx < $dxTotal - 1 ? ' · ' : '' ?>
                      <?php endforeach; ?>
                    </div>
                  <?php endforeach; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<script>
function filterDxRows(term) {
  const q = term.trim().toLowerCase();
  document.querySelectorAll('#dxTable tbody tr[data-dx]').forEach(tr => {
    tr.style.display = !q || tr.getAttribute('data-dx').includes(q) ? '' : 'none';
  });
}
</script>
<?php require __DIR__ . '/includes/footer.php'; ?>
