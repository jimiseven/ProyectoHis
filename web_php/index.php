<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/lib/Helpers.php';
require_once __DIR__ . '/lib/DxStats.php';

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
$whereSql = $built['whereSql'];
$params = $built['params'];

// Exportar CSV si se solicita
if (($_GET['export'] ?? '') === 'csv') {
    $st = $pdo->prepare("
        SELECT e.year, e.month, p.canonical_name, p.document_id, p.sex, e.age_at_admission,
               e.admission_date, e.discharge_date, e.los_days, e.stay_status,
               e.is_readmission, e.episode_sequence, e.days_since_prev_discharge,
               e.is_cardiac_surgery, e.is_postoperative, e.primary_diagnosis, e.categories_cache, e.keywords_cache
        FROM episodes e
        JOIN patients p ON p.id = e.patient_id
        WHERE $whereSql
        ORDER BY e.admission_date DESC, e.id DESC
    ");
    $st->execute($params);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="estadisticas_uci.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Año','Mes','Paciente','CI/HCL','Sexo','Edad','Ingreso','Egreso','Estancia (días)','Estado','Reingreso','Secuencia','Días desde alta previa','Cirugía Cardíaca','Postoperatorio','Diagnóstico Principal','Categorías','Palabras Clave']);
    while ($r = $st->fetch()) {
        $calcLos = compute_episode_los_days($r['admission_date'] ?? null, $r['discharge_date'] ?? null, $r['los_days'] ?? null);
        fputcsv($out, [
            $r['year'], $r['month'], $r['canonical_name'], $r['document_id'], $r['sex'], $r['age_at_admission'],
            $r['admission_date'], $r['discharge_date'], $calcLos, $r['stay_status'],
            $r['is_readmission'] ? 'SI' : 'NO', $r['episode_sequence'], $r['days_since_prev_discharge'],
            $r['is_cardiac_surgery'] ? 'SI' : 'NO', $r['is_postoperative'] ? 'SI' : 'NO',
            $r['primary_diagnosis'], $r['categories_cache'], $r['keywords_cache']
        ]);
    }
    fclose($out);
    exit;
}

$episodes = fetch_filtered_episodes($pdo, $whereSql, $params);

// Calcular KPIs y distribuciones en PHP para compatibilidad exacta MySQL/SQLite
$totalEpisodes = count($episodes);
$uniquePatients = [];
$readmissions = 0;
$deaths = 0;
$cardiacCount = 0;
$postopCount = 0;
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

$dxStats = compute_diagnosis_stats($pdo, $episodes, $whereSql, $params);
$rankedDx = $dxStats['ranked_dx'];
$monthDxPatients = $dxStats['month_dx_patients'];

ksort($monthlyCounts);
arsort($catCounts);

$uniqueCount = count($uniquePatients);
$rangeTopDx = array_slice($rankedDx, 0, 3);
$monthlyMeta = [];
foreach ($monthlyCounts as $ym => $epCnt) {
    [$yPart, $mPart] = explode('-', $ym);
    $mPatCount = count($monthlyUniquePatients[$ym] ?? []);
    $monthlyMeta[] = [
        'ym' => $ym,
        'label' => month_name_es((int)$mPart) . ' ' . $yPart,
        'episodes' => $epCnt,
        'patients' => $mPatCount,
        'topDx' => build_top_dx_for_month_map($monthDxPatients[$ym] ?? [], $mPatCount, 3),
    ];
}
$reportQuery = $_GET;
unset($reportQuery['export']);
$reportQueryStr = http_build_query($reportQuery);
$avgLos = $losList ? round(array_sum($losList) / count($losList), 1) : 0;
$avgAge = $ages ? round(array_sum($ages) / count($ages), 1) : 0;
$mortPct = $totalEpisodes ? round(($deaths / $totalEpisodes) * 100, 1) : 0;
$readmPct = $totalEpisodes ? round(($readmissions / $totalEpisodes) * 100, 1) : 0;

$yearsAvail = $pdo->query('SELECT DISTINCT year FROM episodes WHERE year IS NOT NULL ORDER BY year DESC')->fetchAll(PDO::FETCH_COLUMN);
$catsAvail = $pdo->query('SELECT category_name FROM keyword_rules ORDER BY is_cardiac_surgery DESC, category_name ASC')->fetchAll(PDO::FETCH_COLUMN);

$pageTitle = 'Dashboard Estadístico - UCI';
require __DIR__ . '/includes/header.php';
?>
<div class="page-head">
  <div>
    <h1>Dashboard Estadístico UCI</h1>
    <div class="sub">Resumen longitudinal de ingresos, estancia, mortalidad, diagnósticos y pacientes repetidos.</div>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap;">
    <a class="btn btn-secondary" href="?<?= h(http_build_query(array_merge($_GET, ['export' => 'csv']))) ?>">Exportar Tabla CSV</a>
    <a class="btn" href="import.php">+ Subir Pacientes / Lote</a>
  </div>
</div>

<div class="card">
  <form method="get" class="filters">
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
      <label>Mes (o Desde)</label>
      <select name="month">
        <option value="">Todos</option>
        <?php for ($m = 1; $m <= 12; $m++): ?>
          <option value="<?= $m ?>" <?= (string)$month === (string)$m ? 'selected' : '' ?>><?= h(month_name_es($m)) ?></option>
        <?php endfor; ?>
      </select>
    </div>
    <div class="field">
      <label>Mes Hasta (rango)</label>
      <select name="month_to">
        <option value="">Solo ese mes</option>
        <?php for ($m = 1; $m <= 12; $m++): ?>
          <option value="<?= $m ?>" <?= (string)$monthTo === (string)$m ? 'selected' : '' ?>><?= h(month_name_es($m)) ?></option>
        <?php endfor; ?>
      </select>
    </div>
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
    <div class="field" style="min-width:190px;">
      <label>Buscar palabra clave / paciente</label>
      <input type="text" name="kw" placeholder="ej. sepsis, valvular..." value="<?= h($kw) ?>">
    </div>
    <label style="display:flex;align-items:center;gap:6px;padding:8px 4px;font-weight:600;font-size:0.88rem;">
      <input type="checkbox" name="cardiac" value="1" <?= $cardiacOnly ? 'checked' : '' ?>> Solo Cirugía Cardíaca
    </label>
    <button type="submit" class="btn">Filtrar</button>
    <a href="index.php" class="btn btn-secondary">Limpiar</a>
  </form>
</div>

<div class="kpi-grid">
  <div class="kpi">
    <div class="label">Episodios (Ingresos)</div>
    <div class="val"><?= $totalEpisodes ?></div>
    <div class="hint"><?= $uniqueCount ?> pacientes únicos</div>
  </div>
  <div class="kpi">
    <div class="label">Reingresos (Repetidos)</div>
    <div class="val"><?= $readmissions ?> <span style="font-size:0.95rem;color:var(--muted);">(<?= $readmPct ?>%)</span></div>
    <div class="hint"><a href="patients.php?repeats=1">Ver pacientes repetidos</a></div>
  </div>
  <div class="kpi">
    <div class="label">Defunciones UCI</div>
    <div class="val" style="color:var(--danger);"><?= $deaths ?> <span style="font-size:0.95rem;color:var(--muted);">(<?= $mortPct ?>%)</span></div>
    <div class="hint">Sobre episodios filtrados</div>
  </div>
  <div class="kpi">
    <div class="label">Estancia Media</div>
    <div class="val"><?= $avgLos ?> <span style="font-size:0.95rem;color:var(--muted);">días</span></div>
    <div class="hint">Edad promedio: <?= $avgAge ?> años</div>
  </div>
  <div class="kpi">
    <div class="label">Cirugía Cardíaca</div>
    <div class="val" style="color:#dc2626;"><?= $cardiacCount ?></div>
    <div class="hint"><?= $postopCount ?> postoperatorios totales</div>
  </div>
</div>

<?php if ($totalEpisodes > 0): ?>
<div class="grid-2">
  <div class="card">
    <h3 style="margin-bottom:4px;">Ingresos y Diagnósticos por Mes</h3>
    <div class="sub" style="margin-bottom:10px;">
      Pasa el cursor sobre cada barra para ver las 3 patologías principales (top 3 de admisión por paciente) de ese mes.
      <?php if ($rangeTopDx): ?>
        <br><strong>Top 3 del rango actual (<?= $uniqueCount ?> pac.):</strong>
        <?php foreach ($rangeTopDx as $idx => $td): ?>
          <?= $idx > 0 ? ' · ' : '' ?><?= ($idx + 1) ?>. <?= h(mb_strlen($td['dx'], 'UTF-8') > 42 ? mb_substr($td['dx'], 0, 39, 'UTF-8') . '...' : $td['dx']) ?> (<?= (int)$td['patients'] ?> pac.)
        <?php endforeach; ?>
      <?php endif; ?>
    </div>
    <canvas id="chartMonthly" height="160"></canvas>
  </div>
  <div class="card">
    <h3>Distribución por Categoría Clínica</h3>
    <canvas id="chartCats" height="160"></canvas>
  </div>
</div>

<div class="card">
  <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:10px;">
    <div>
      <h3 style="margin:0;">Principales Diagnósticos (Top 10 por Paciente)</h3>
      <div class="sub">Agrupados por patología principal a partir de los 3 primeros diagnósticos de admisión (máx. 1 por mes y paciente cuando registra diagnóstico).</div>
    </div>
    <a class="btn btn-secondary" href="dx_report.php<?= $reportQueryStr !== '' ? '?' . h($reportQueryStr) : '' ?>">
      Ver Informe Completo (<?= count($rankedDx) ?> dx · <?= (int)$dxStats['patients_with_dx_count'] ?> pac.)
    </a>
  </div>
  <div class="table-wrap">
    <table>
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

<div class="card">
  <h3>Listado de Episodios (<?= $totalEpisodes ?>)</h3>
  <?php if ($totalEpisodes === 0): ?>
    <p class="sub">No hay episodios cargados con estos filtros. Ve a <a href="import.php">Subir / Importar</a> para cargar tu primer lote (por ejemplo <code>lote_2024.json</code>).</p>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Paciente</th>
            <th>Edad / Sexo</th>
            <th>Ingreso</th>
            <th>Egreso</th>
            <th>Días</th>
            <th>Estado</th>
            <th>Diagnóstico Principal</th>
            <th>Categorías</th>
            <th>Acciones</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach (array_slice($episodes, 0, 200) as $ep): [$stLabel, $stCls] = stay_status_badge($ep['stay_status']); ?>
            <tr>
              <td>
                <a href="patient_detail.php?id=<?= (int)$ep['patient_id'] ?>"><strong><?= h($ep['canonical_name']) ?></strong></a>
                <?php if ($ep['is_readmission']): ?><span class="badge badge-purple">Reingreso #<?= (int)$ep['episode_sequence'] ?></span><?php endif; ?>
                <?php if ($ep['is_cardiac_surgery']): ?><span class="badge badge-red">Cir. Cardíaca</span><?php endif; ?>
                <?php if ($ep['needs_review']): ?><span class="badge badge-amber">Revisar</span><?php endif; ?>
              </td>
              <td><?= $ep['age_at_admission'] ? (int)$ep['age_at_admission'] . 'a' : '—' ?> / <?= h($ep['sex']) ?></td>
              <td><?= h($ep['admission_date'] ?: '—') ?></td>
              <td><?= h($ep['discharge_date'] ?: '—') ?></td>
              <?php $epLos = compute_episode_los_days($ep['admission_date'] ?? null, $ep['discharge_date'] ?? null, $ep['los_days'] ?? null); ?>
              <td><?= $epLos !== null ? $epLos : '—' ?></td>
              <td><span class="badge <?= h($stCls) ?>"><?= h($stLabel) ?></span></td>
              <td style="max-width:300px;"><?= h($ep['primary_diagnosis'] ?: 'Sin diagnóstico') ?></td>
              <td style="max-width:200px;"><span class="sub"><?= h($ep['categories_cache']) ?></span></td>
              <td><a class="btn btn-secondary btn-sm" href="episode_edit.php?id=<?= (int)$ep['id'] ?>">Ver / Editar</a></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<?php if ($totalEpisodes > 0): ?>
<script>
const monthlyMeta = <?= json_encode($monthlyMeta, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
new Chart(document.getElementById('chartMonthly'), {
  type: 'bar',
  data: {
    labels: <?= json_encode(array_keys($monthlyCounts)) ?>,
    datasets: [{ label: 'Episodios', data: <?= json_encode(array_values($monthlyCounts)) ?>, backgroundColor: '#2563eb' }]
  },
  options: {
    interaction: { mode: 'index', intersect: false },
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
            return `Episodios: ${m.episodes} (${m.patients} pacientes únicos)`;
          },
          afterBody(items) {
            const idx = items[0]?.dataIndex ?? -1;
            const m = monthlyMeta[idx];
            if (!m || !m.topDx || !m.topDx.length) {
              return ['', 'Sin diagnósticos registrados en este mes'];
            }
            const lines = ['', 'Top 3 diagnósticos (por paciente):'];
            m.topDx.forEach((d, i) => {
              const name = d.dx.length > 52 ? d.dx.slice(0, 49) + '...' : d.dx;
              lines.push(`${i + 1}. ${name} — ${d.patients} pac. (${d.pct}%)`);
            });
            return lines;
          }
        }
      }
    },
    scales: { y: { beginAtZero: true, ticks: { precision: 0 } } }
  }
});
new Chart(document.getElementById('chartCats'), {
  type: 'bar',
  data: {
    labels: <?= json_encode(array_keys(array_slice($catCounts, 0, 10, true))) ?>,
    datasets: [{ label: 'Casos', data: <?= json_encode(array_values(array_slice($catCounts, 0, 10, true))) ?>, backgroundColor: '#0d9488' }]
  },
  options: { indexAxis: 'y', plugins: { legend: { display: false } }, scales: { x: { beginAtZero: true, ticks: { precision: 0 } } } }
});
</script>
<?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
