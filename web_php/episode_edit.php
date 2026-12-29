<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/lib/Helpers.php';
require_once __DIR__ . '/lib/Importer.php';
require_once __DIR__ . '/lib/PatientMatcher.php';

require_login();
$pdo = get_db();
$id = (int)($_GET['id'] ?? 0);

$returnAllowed = ['control_fechas.php', 'review.php', 'patient_detail.php', 'index.php'];
$returnTo = (string)($_GET['return'] ?? $_POST['return_to'] ?? '');
if (!in_array($returnTo, $returnAllowed, true)) {
    $returnTo = '';
}

$st = $pdo->prepare('SELECT e.*, p.canonical_name, p.sex FROM episodes e JOIN patients p ON p.id = e.patient_id WHERE e.id = ?');
$st->execute([$id]);
$ep = $st->fetch();
if (!$ep) {
    set_flash('error', 'Episodio no encontrado.');
    header('Location: index.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $admDate = normalize_db_date($_POST['admission_date'] ?? null);
    $disDate = normalize_db_date($_POST['discharge_date'] ?? null);
    $los = ($_POST['los_days'] !== '') ? max(1, (int)$_POST['los_days']) : null;
    if ($los === null && $admDate && $disDate) {
        $los = compute_episode_los_days($admDate, $disDate, null);
    }

    $admDx = array_values(array_filter(array_map('trim', preg_split('/\R/', (string)($_POST['admission_dx'] ?? '')) ?: [])));
    $disDx = array_values(array_filter(array_map('trim', preg_split('/\R/', (string)($_POST['discharge_dx'] ?? '')) ?: [])));
    $primaryDx = clip_str((string)($_POST['primary_diagnosis'] ?? ''), 500) ?? clip_str($disDx[0] ?? ($admDx[0] ?? null), 500);

    $newStatus = normalize_stay_status($_POST['stay_status'] ?? $ep['stay_status']);
    $admY = $admDate ? (int)substr($admDate, 0, 4) : ($ep['admission_year'] ?? $ep['year']);
    $admM = $admDate ? (int)substr($admDate, 5, 2) : ($ep['admission_month'] ?? $ep['month']);
    $disY = $disDate ? (int)substr($disDate, 0, 4) : null;
    $disM = $disDate ? (int)substr($disDate, 5, 2) : null;
    $axisY = $disY ?? $admY;
    $axisM = $disM ?? $admM;
    $hasFormal = in_array($newStatus, ['ALTA_UCI', 'ALTA_SOLICITADA', 'DEFUNCION', 'TRASLADO'], true) ? 1 : 0;

    $upd = $pdo->prepare(
        'UPDATE episodes SET year=?, month=?, admission_year=?, admission_month=?, discharge_year=?, discharge_month=?, age_at_admission=?, admission_date=?, discharge_date=?, los_days=?, stay_status=?, has_formal_alta=?, is_postoperative=?, origin_service=?, primary_diagnosis=?, needs_review=?, review_reasons=? WHERE id=?'
    );
    $upd->execute([
        $axisY,
        $axisM,
        $admY,
        $admM,
        $disY,
        $disM,
        $_POST['age_at_admission'] !== '' ? (int)$_POST['age_at_admission'] : null,
        $admDate,
        $disDate,
        $los,
        $newStatus,
        $hasFormal,
        !empty($_POST['is_postoperative']) ? 1 : 0,
        clip_str((string)($_POST['origin_service'] ?? ''), 120),
        $primaryDx,
        !empty($_POST['mark_reviewed']) ? 0 : (int)$ep['needs_review'],
        !empty($_POST['mark_reviewed']) ? '' : $ep['review_reasons'],
        $id,
    ]);

    $pdo->prepare('DELETE FROM diagnoses WHERE episode_id = ?')->execute([$id]);
    $dxIns = $pdo->prepare('INSERT INTO diagnoses (episode_id, phase, raw_text, matched_categories, matched_keywords) VALUES (?, ?, ?, ?, ?)');
    foreach ($admDx as $d) $dxIns->execute([$id, 'ADMISSION', clip_str($d, 580) ?? '', '', '']);
    foreach ($disDx as $d) $dxIns->execute([$id, 'DISCHARGE', clip_str($d, 580) ?? '', '', '']);

    Importer::reclassifyAllEpisodes($pdo);
    PatientMatcher::recalculateReadmissionsForPatient($pdo, (int)$ep['patient_id']);

    set_flash('success', 'Episodio actualizado y reclasificado.');
    if ($returnTo === 'control_fechas.php') {
        header('Location: control_fechas.php?ep=' . $id . '#ep-' . $id);
    } elseif ($returnTo === 'review.php' || $returnTo === 'index.php') {
        header('Location: ' . $returnTo);
    } else {
        header('Location: patient_detail.php?id=' . (int)$ep['patient_id']);
    }
    exit;
}

$dxStmt = $pdo->prepare('SELECT phase, raw_text FROM diagnoses WHERE episode_id = ? ORDER BY id ASC');
$dxStmt->execute([$id]);
$admLines = [];
$disLines = [];
foreach ($dxStmt->fetchAll() as $row) {
    if ($row['phase'] === 'ADMISSION') $admLines[] = $row['raw_text'];
    else $disLines[] = $row['raw_text'];
}

$pageTitle = 'Editar Episodio - ' . $ep['canonical_name'];
require __DIR__ . '/includes/header.php';
?>
<div class="page-head">
  <div>
    <h1>Editar Episodio: <a href="patient_detail.php?id=<?= (int)$ep['patient_id'] ?>"><?= h($ep['canonical_name']) ?></a></h1>
    <div class="sub">Clave: <code><?= h($ep['episode_key']) ?></code></div>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap;">
    <a href="control_fechas.php?ep=<?= (int)$ep['id'] ?>" class="btn btn-secondary">← Control Ingreso / Alta</a>
    <a href="review.php" class="btn btn-secondary">← Ir a Revisión</a>
  </div>
</div>

<?php if ($ep['needs_review'] && $ep['review_reasons']): ?>
  <div class="alert alert-info"><strong>Pendiente de revisión:</strong> <?= h($ep['review_reasons']) ?></div>
<?php endif; ?>

<div class="card">
  <form method="post">
    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
    <input type="hidden" name="return_to" value="<?= h($returnTo) ?>">
    <div class="filters" style="margin-bottom:14px;">
      <div class="field">
        <label>Edad al ingreso</label>
        <input type="number" name="age_at_admission" value="<?= h((string)$ep['age_at_admission']) ?>">
      </div>
      <div class="field">
        <label>Fecha de Ingreso</label>
        <input type="date" name="admission_date" value="<?= h($ep['admission_date']) ?>">
      </div>
      <div class="field">
        <label>Fecha de Egreso / Defunción</label>
        <input type="date" name="discharge_date" value="<?= h($ep['discharge_date']) ?>">
      </div>
      <div class="field">
        <label>Días de Estancia</label>
        <input type="number" name="los_days" value="<?= h((string)$ep['los_days']) ?>">
      </div>
      <div class="field">
        <label>Condición de Egreso</label>
        <select name="stay_status">
          <?php foreach (['ALTA_UCI'=>'Alta UCI','ALTA_SOLICITADA'=>'Alta Solicitada','DEFUNCION'=>'Defunción','TRASLADO'=>'Traslado','INTERNADO_EN_CURSO'=>'En curso','SIN_NOTA_ALTA'=>'Sin Nota Alta'] as $k=>$v): ?>
            <option value="<?= $k ?>" <?= $ep['stay_status'] === $k ? 'selected' : '' ?>><?= h($v) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field" style="min-width:200px;">
        <label>Servicio de Procedencia</label>
        <input type="text" name="origin_service" value="<?= h($ep['origin_service']) ?>">
      </div>
    </div>

    <div class="field" style="margin-bottom:12px;">
      <label>Diagnóstico Principal (resumen)</label>
      <input type="text" name="primary_diagnosis" value="<?= h($ep['primary_diagnosis']) ?>">
    </div>

    <div class="grid-2" style="margin-bottom:12px;">
      <div class="field">
        <label>Diagnósticos de Ingreso (uno por línea)</label>
        <textarea name="admission_dx" rows="6"><?= h(implode("\n", $admLines)) ?></textarea>
      </div>
      <div class="field">
        <label>Diagnósticos de Egreso / Defunción (uno por línea)</label>
        <textarea name="discharge_dx" rows="6"><?= h(implode("\n", $disLines)) ?></textarea>
      </div>
    </div>

    <div style="display:flex;gap:18px;flex-wrap:wrap;margin-bottom:16px;">
      <label><input type="checkbox" name="is_postoperative" value="1" <?= $ep['is_postoperative'] ? 'checked' : '' ?>> Postoperatorio / Postprocedimiento</label>
      <label><input type="checkbox" name="mark_reviewed" value="1" checked> Marcar como verificado (quitar de Cola de Revisión)</label>
    </div>

    <button type="submit" class="btn btn-success">Guardar Cambios</button>
    <a href="patient_detail.php?id=<?= (int)$ep['patient_id'] ?>" class="btn btn-secondary">Cancelar</a>
  </form>
</div>

<?php if ($ep['clinical_excerpt']): ?>
<div class="card">
  <h3>Extracto del Documento Original (para verificar sin abrir Word)</h3>
  <pre class="excerpt"><?= h($ep['clinical_excerpt']) ?></pre>
</div>
<?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
