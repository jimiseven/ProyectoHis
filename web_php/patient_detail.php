<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/lib/Helpers.php';

require_login();
$pdo = get_db();
$id = (int)($_GET['id'] ?? 0);

$st = $pdo->prepare('SELECT * FROM patients WHERE id = ?');
$st->execute([$id]);
$patient = $st->fetch();
if (!$patient) {
    set_flash('error', 'Paciente no encontrado.');
    header('Location: patients.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $newName = clip_str(norm_upper((string)$_POST['canonical_name']), 180) ?? $patient['canonical_name'];
    $newKey = clip_str(phonetic_key($newName), 180) ?? $newName;
    $upd = $pdo->prepare('UPDATE patients SET canonical_name = ?, phonetic_key = ?, document_id = ?, sex = ?, notes = ? WHERE id = ?');
    $upd->execute([
        $newName,
        $newKey,
        clip_str((string)($_POST['document_id'] ?? ''), 50),
        normalize_sex($_POST['sex'] ?? 'UNKNOWN'),
        trim((string)($_POST['notes'] ?? '')) ?: null,
        $id,
    ]);
    set_flash('success', 'Datos del paciente actualizados.');
    header("Location: patient_detail.php?id=$id");
    exit;
}

$epStmt = $pdo->prepare('SELECT * FROM episodes WHERE patient_id = ? ORDER BY episode_sequence ASC, admission_date ASC, id ASC');
$epStmt->execute([$id]);
$episodes = $epStmt->fetchAll();

$dxStmt = $pdo->prepare('SELECT * FROM diagnoses WHERE episode_id = ? ORDER BY phase ASC, id ASC');
$docStmt = $pdo->prepare('SELECT * FROM episode_documents WHERE episode_id = ? ORDER BY doc_date ASC, id ASC');

$docsByEpId = [];
$timelineEpisodes = [];
foreach ($episodes as $epItem) {
    $epItemId = (int)$epItem['id'];
    $docStmt->execute([$epItemId]);
    $docsByEpId[$epItemId] = $docStmt->fetchAll();
}
foreach ($episodes as $epItem) {
    $epItemId = (int)$epItem['id'];
    $tCtrl = analyze_episode_date_control($epItem, $docsByEpId[$epItemId] ?? [], $episodes, $docsByEpId);
    $tComp = compute_episode_completeness($tCtrl, $epItem);
    $epItem['_ctrl'] = $tCtrl;
    $epItem['_comp'] = $tComp;
    $timelineEpisodes[] = $epItem;
}

$pageTitle = 'Ficha de Paciente - ' . $patient['canonical_name'];
require __DIR__ . '/includes/header.php';
?>
<div class="page-head">
  <div>
    <h1><?= h($patient['canonical_name']) ?> <span class="badge badge-gray">ID #<?= (int)$patient['id'] ?></span></h1>
    <div class="sub">
      CI/HCL: <strong><?= h($patient['document_id'] ?: 'No registrado') ?></strong> ·
      Sexo: <strong><?= h($patient['sex']) ?></strong> ·
      Total ingresos en UCI: <strong><?= count($episodes) ?></strong>
    </div>
  </div>
  <a href="patients.php" class="btn btn-secondary">← Volver a Pacientes</a>
</div>

<div class="card">
  <h3>Datos del Paciente</h3>
  <form method="post" class="filters">
    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
    <div class="field" style="min-width:260px;">
      <label>Nombre Canónico</label>
      <input type="text" name="canonical_name" value="<?= h($patient['canonical_name']) ?>" required>
    </div>
    <div class="field">
      <label>CI / Historia Clínica</label>
      <input type="text" name="document_id" value="<?= h($patient['document_id']) ?>">
    </div>
    <div class="field">
      <label>Sexo</label>
      <select name="sex">
        <?php foreach (['F'=>'Femenino','M'=>'Masculino','UNKNOWN'=>'Desconocido'] as $k=>$v): ?>
          <option value="<?= $k ?>" <?= $patient['sex'] === $k ? 'selected' : '' ?>><?= h($v) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="field" style="min-width:260px;">
      <label>Notas</label>
      <input type="text" name="notes" value="<?= h($patient['notes']) ?>" placeholder="Observaciones clínicas...">
    </div>
    <button type="submit" class="btn">Guardar Ficha</button>
  </form>
</div>

<?php if ($timelineEpisodes): ?>
<div class="card" id="mapa-ingresos">
  <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:10px;">
    <h2 style="margin:0;font-size:1.15rem;">Línea de Tiempo y Completitud de Ingresos (<?= count($timelineEpisodes) ?>)</h2>
    <a class="btn btn-secondary btn-sm" href="mapa_ingresos.php?view=all_patients&q=<?= h(urlencode('#' . $id)) ?>">Ver en Mapa Visual</a>
  </div>
  <?php
  $timelineCurrentEpId = 0;
  $timelineCompact = false;
  require __DIR__ . '/includes/patient_timeline.php';
  ?>
</div>
<?php endif; ?>

<h2>Historial Cronológico de Internaciones (<?= count($episodes) ?>)</h2>
<?php foreach ($episodes as $ep):
    [$stLabel, $stCls] = stay_status_badge($ep['stay_status']);
    $dxStmt->execute([$ep['id']]);
    $dxs = $dxStmt->fetchAll();
    $docs = $docsByEpId[(int)$ep['id']] ?? [];
?>
<div class="card">
  <div style="display:flex;justify-content:space-between;align-items:start;flex-wrap:wrap;gap:10px;margin-bottom:10px;">
    <div>
      <h3 style="margin:0;">
        Ingreso #<?= (int)$ep['episode_sequence'] ?>
        <?php if ($ep['is_readmission']): ?>
          <span class="badge badge-purple">Reingreso<?= $ep['days_since_prev_discharge'] !== null ? ' (' . (int)$ep['days_since_prev_discharge'] . ' días después del alta previa)' : '' ?></span>
        <?php endif; ?>
        <span class="badge <?= h($stCls) ?>"><?= h($stLabel) ?></span>
        <?php if ($ep['is_cardiac_surgery']): ?><span class="badge badge-red">Cirugía Cardíaca</span><?php endif; ?>
        <?php if ($ep['needs_review']): ?><span class="badge badge-amber">Requiere Revisión</span><?php endif; ?>
      </h3>
      <div class="sub">
        Ingreso: <strong><?= h($ep['admission_date'] ?: '—') ?></strong> ·
        Egreso: <strong><?= h($ep['discharge_date'] ?: '—') ?></strong> ·
        <?php $epLos = compute_episode_los_days($ep['admission_date'] ?? null, $ep['discharge_date'] ?? null, $ep['los_days'] ?? null); ?>
        Estancia: <strong><?= $epLos !== null ? $epLos . ' días' : '—' ?></strong> ·
        Edad: <strong><?= $ep['age_at_admission'] ? (int)$ep['age_at_admission'] . ' años' : '—' ?></strong> ·
        Procedencia: <strong><?= h($ep['origin_service'] ?: '—') ?></strong>
      </div>
      <div class="sub">Carpetas origen: <code><?= h($ep['folder_paths']) ?></code></div>
    </div>
    <a class="btn btn-secondary btn-sm" href="episode_edit.php?id=<?= (int)$ep['id'] ?>">Editar Episodio</a>
  </div>

  <?php if ($ep['needs_review'] && $ep['review_reasons']): ?>
    <div class="alert alert-info"><strong>Motivo de revisión:</strong> <?= h($ep['review_reasons']) ?></div>
  <?php endif; ?>

  <div class="grid-2">
    <div>
      <h4>Diagnósticos de Egreso / Nota de Alta</h4>
      <ul>
        <?php $hasDis = false; foreach ($dxs as $d): if ($d['phase'] !== 'DISCHARGE') continue; $hasDis = true; ?>
          <li><?= h($d['raw_text']) ?> <?php if ($d['matched_categories']): ?><span class="badge badge-gray"><?= h($d['matched_categories']) ?></span><?php endif; ?></li>
        <?php endforeach; if (!$hasDis): ?><li class="sub">Sin diagnósticos de egreso registrados</li><?php endif; ?>
      </ul>
    </div>
    <div>
      <h4>Diagnósticos de Ingreso (Admisión)</h4>
      <ul>
        <?php $hasAdm = false; foreach ($dxs as $d): if ($d['phase'] !== 'ADMISSION') continue; $hasAdm = true; ?>
          <li><?= h($d['raw_text']) ?> <?php if ($d['matched_categories']): ?><span class="badge badge-gray"><?= h($d['matched_categories']) ?></span><?php endif; ?></li>
        <?php endforeach; if (!$hasAdm): ?><li class="sub">Sin diagnósticos de ingreso registrados</li><?php endif; ?>
      </ul>
    </div>
  </div>

  <?php if (!empty($ep['has_vasoactives']) || !empty($ep['has_antibiotics']) || !empty($ep['has_sedoanalgesia']) || !empty($ep['ventilation_mode']) || !empty($ep['indications_count'])): ?>
  <div class="filter-box" style="margin-top:10px;">
    <div class="filter-box-title">Terapias e Indicaciones Registradas (<?= (int)($ep['indications_count'] ?? 0) ?> hojas de indicaciones)</div>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:8px;font-size:0.86rem;">
      <div><strong>Soporte Ventilatorio:</strong> <?= h($ep['ventilation_mode'] ?: 'No registrado') ?></div>
      <div><strong>Vasoactivos:</strong> <?= h($ep['vasoactives_list'] ?: 'Ninguno') ?></div>
      <div><strong>Antibióticos:</strong> <?= h($ep['antibiotics_list'] ?: 'Ninguno') ?></div>
      <div><strong>Sedoanalgesia:</strong> <?= h($ep['sedoanalgesia_list'] ?: 'Ninguno') ?></div>
    </div>
    <?php if (!empty($ep['therapies_summary'])): ?>
      <div class="sub" style="margin-top:6px;font-size:0.8rem;"><?= h($ep['therapies_summary']) ?></div>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <?php if ($docs): ?>
    <details style="margin-top:10px;">
      <summary style="cursor:pointer;font-weight:600;color:var(--text);">Archivos vinculados (<?= count($docs) ?>, duplicados omitidos: <?= (int)$ep['duplicate_files_skipped'] ?>)</summary>
      <ul style="font-size:0.85rem;">
        <?php foreach ($docs as $doc): ?>
          <li><span class="badge badge-gray"><?= h($doc['doc_role']) ?></span> <?= h($doc['doc_date'] ?: 's/f') ?> — <code><?= h($doc['rel_path'] ?: $doc['filename']) ?></code></li>
        <?php endforeach; ?>
      </ul>
    </details>
  <?php endif; ?>

  <?php if ($ep['clinical_excerpt']): ?>
    <details style="margin-top:8px;">
      <summary style="cursor:pointer;font-weight:600;color:var(--text);">Ver extracto clínico de admisión / alta</summary>
      <pre class="excerpt" style="margin-top:8px;"><?= h($ep['clinical_excerpt']) ?></pre>
    </details>
  <?php endif; ?>
</div>
<?php endforeach; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
