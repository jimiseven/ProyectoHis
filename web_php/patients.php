<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/lib/Helpers.php';
require_once __DIR__ . '/lib/Importer.php';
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
$epFilterActive = $yearFilterActive || $mFromValid || $mToValid;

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

$sql = "
    SELECT p.id AS p_id, p.canonical_name, p.document_id, p.sex, p.birth_year_est,
           e.id AS ep_id, e.year, e.month, e.admission_date, e.discharge_date, e.los_days,
           e.stay_status, e.is_cardiac_surgery, e.age_at_admission, e.primary_diagnosis, e.categories_cache
    FROM patients p
    $joinType episodes e ON $epJoinCond
    ORDER BY p.id ASC, COALESCE(e.admission_date, '1900-01-01') ASC, e.id ASC
";
$st = $pdo->prepare($sql);
$st->execute($sqlParams);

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
            'categories' => [],
            'dx_texts' => [],
            'last_primary_dx' => null,
        ];
    }

    if ($r['ep_id'] === null) {
        continue;
    }

    $g = &$grouped[$pid];
    $g['total_episodes']++;

    if ($r['age_at_admission'] !== null) {
        $g['age'] = (int)$r['age_at_admission'];
    } elseif ($g['age'] === null && $g['birth_year_est'] !== null && $r['year'] !== null) {
        $g['age'] = max(0, (int)$r['year'] - $g['birth_year_est']);
    }

    $epLosDays = compute_episode_los_days($r['admission_date'] ?? null, $r['discharge_date'] ?? null, $r['los_days'] ?? null);
    $ym = ($r['year'] && $r['month']) ? sprintf('%04d-%02d', (int)$r['year'], (int)$r['month']) : null;
    $epSortDate = !empty($r['admission_date']) ? (string)$r['admission_date'] : ($ym ? $ym . '-01' : '0000-00-00');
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
    unset($g);
}

$qNorm = $q !== '' ? norm_lower($q) : '';
$patients = [];
foreach ($grouped as $p) {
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
    if ($alertFilter !== '' && !in_array($alertFilter, ['DEFUNCION', 'CARDIAC'], true) && !in_array($alertFilter, $cats, true)) {
        continue;
    }
    if ($qNorm !== '') {
        $haystack = norm_lower(
            $p['canonical_name'] . ' ' . ($p['document_id'] ?? '') . ' ' . implode(' ', $p['dx_texts']) . ' ' . implode(' ', $cats)
        );
        if (!str_contains($haystack, $qNorm)) {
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
        'Alertas / Categorías',
        'Último Diagnóstico Principal',
    ];
    $exportRows = [];
    foreach ($patients as $idx => $p) {
        $lastAdm = $p['last_admission'] ?: ($p['last_admission_ym'] ?: '');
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
            $p['alerts_text'],
            $p['last_primary_dx'] ?: '',
        ];
    }

    $fileSuffix = ($yearFilterActive ? '_' . $year : '_todos')
        . ($mFromValid ? '_m' . $month : '')
        . ($mToValid ? '-' . $monthTo : '')
        . '_' . $sortMode;
    if ($exportMode === 'xlsx') {
        XlsxWriter::download(
            'reporte_pacientes_uci' . $fileSuffix . '.xlsx',
            $headers,
            $exportRows,
            [6, 12, 36, 15, 10, 8, 12, 13, 15, 15, 22, 19, 11, 42, 46]
        );
    }

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="reporte_pacientes_uci' . $fileSuffix . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $headers);
    foreach ($exportRows as $er) {
        fputcsv($out, $er);
    }
    fclose($out);
    exit;
}

$exportBase = $_GET;
unset($exportBase['export']);
$xlsxUrl = 'patients.php?' . http_build_query(array_merge($exportBase, ['export' => 'xlsx']));
$csvUrl = 'patients.php?' . http_build_query(array_merge($exportBase, ['export' => 'csv']));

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
    <a class="btn btn-secondary" href="<?= h($csvUrl) ?>">Exportar CSV</a>
    <a class="btn" href="import.php?tab=single">+ Nuevo Paciente</a>
  </div>
</div>

<div class="card">
  <form method="get" class="filters">
    <div class="field" style="min-width:240px;">
      <label>Buscar por nombre, CI/HCL o diagnóstico</label>
      <input type="text" name="q" value="<?= h($q) ?>" placeholder="ej. Olga Vela, Salazar, valvular...">
    </div>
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
      <label>Alerta / Categoría</label>
      <select name="alert">
        <option value="">Todas</option>
        <option value="DEFUNCION" <?= $alertFilter === 'DEFUNCION' ? 'selected' : '' ?>>Fallecido</option>
        <option value="CARDIAC" <?= $alertFilter === 'CARDIAC' ? 'selected' : '' ?>>Cirugía Cardíaca</option>
        <?php foreach ($ruleRows as $rr): ?>
          <option value="<?= h($rr['category_name']) ?>" <?= $alertFilter === $rr['category_name'] ? 'selected' : '' ?>><?= h($rr['category_name']) ?></option>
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
    <button type="submit" class="btn">Filtrar</button>
    <a href="patients.php" class="btn btn-secondary">Ver Todos</a>
  </form>
</div>

<div class="card">
  <h3>Listado de Pacientes (<?= count($patients) ?>)</h3>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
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
          <tr><td colspan="10" class="sub">No hay pacientes que coincidan con los filtros seleccionados.</td></tr>
        <?php else: ?>
          <?php foreach ($patients as $p): ?>
            <tr>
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
<?php require __DIR__ . '/includes/footer.php'; ?>
