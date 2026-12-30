<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/lib/Helpers.php';
require_once __DIR__ . '/lib/ClinicalParser.php';
require_once __DIR__ . '/lib/Importer.php';

require_login();
$pdo = get_db();
$user = current_user();
$activeTab = $_POST['tab'] ?? ($_GET['tab'] ?? 'single');
$previewEpisode = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        $postMax = ini_get('post_max_size') ?: '8M';
        set_flash('error', "El archivo enviado supera el límite post_max_size ($postMax) de tu servidor PHP en cPanel. Usa el botón de subida por lotes en esta misma pestaña.");
        header('Location: import.php?tab=' . urlencode((string)$activeTab));
        exit;
    }
    verify_csrf();
    $action = $_POST['action'] ?? '';

    // 1. Previsualizar 1 solo paciente desde archivos .docx / .pdf
    if ($action === 'preview_single') {
        $activeTab = 'single';
        $folderName = trim((string)($_POST['patient_folder_name'] ?? 'PACIENTE NUEVO'));
        $year = !empty($_POST['year']) ? (int)$_POST['year'] : (int)date('Y');
        $month = !empty($_POST['month']) ? (int)$_POST['month'] : (int)date('n');

        $parsedDocs = [];
        if (!empty($_FILES['patient_files']['tmp_name'][0])) {
            foreach ($_FILES['patient_files']['tmp_name'] as $idx => $tmp) {
                if (!$tmp || !is_uploaded_file($tmp)) continue;
                $fname = $_FILES['patient_files']['name'][$idx];
                $ext = strtolower(pathinfo($fname, PATHINFO_EXTENSION));
                if (!in_array($ext, ['docx', 'pdf'], true)) continue;
                $bytes = file_get_contents($tmp);
                $parsedDocs[] = ClinicalParser::parseDocument($fname, $bytes, $year, $month);
            }
        }
        if (!$parsedDocs) {
            set_flash('error', 'Sube al menos un archivo .docx o .pdf válido del paciente.');
        } else {
            $epKey = sprintf('%04d/%02d/%s', $year, $month, clean_folder_patient_name($folderName) ?: norm_upper($folderName));
            $previewEpisode = ClinicalParser::buildEpisodePayload($epKey, $folderName, $parsedDocs, $year, $month);
        }
    }

    // 2. Confirmar y guardar 1 paciente editado desde vista previa
    if ($action === 'save_single') {
        $activeTab = 'single';
        $admDx = array_values(array_filter(array_map('trim', preg_split('/\R/', (string)($_POST['admission_dx'] ?? '')) ?: [])));
        $disDx = array_values(array_filter(array_map('trim', preg_split('/\R/', (string)($_POST['discharge_dx'] ?? '')) ?: [])));
        $admDate = normalize_db_date($_POST['admission_date'] ?? null);
        $disDate = normalize_db_date($_POST['discharge_date'] ?? null);
        $los = ($_POST['los_days'] !== '') ? max(1, (int)$_POST['los_days']) : null;
        if ($los === null && $admDate && $disDate) {
            $los = compute_episode_los_days($admDate, $disDate, null);
        }

        $ep = [
            'episode_key' => trim((string)$_POST['episode_key']),
            'year' => $admDate ? (int)substr($admDate, 0, 4) : (int)($_POST['year'] ?: date('Y')),
            'month' => $admDate ? (int)substr($admDate, 5, 2) : (int)($_POST['month'] ?: date('n')),
            'folder_paths' => [trim((string)$_POST['episode_key'])],
            'patient_name' => trim((string)$_POST['patient_name']),
            'patient_name_folder' => trim((string)$_POST['patient_name']),
            'document_id' => trim((string)($_POST['document_id'] ?? '')) ?: null,
            'age_years' => ($_POST['age_years'] !== '') ? (int)$_POST['age_years'] : null,
            'sex' => $_POST['sex'] ?? 'UNKNOWN',
            'origin_service' => trim((string)($_POST['origin_service'] ?? '')) ?: null,
            'is_postoperative' => !empty($_POST['is_postoperative']),
            'admission_date' => $admDate,
            'discharge_date' => $disDate,
            'los_days' => $los,
            'stay_status' => $_POST['stay_status'] ?? 'ALTA_UCI',
            'primary_diagnosis' => $disDx[0] ?? ($admDx[0] ?? null),
            'admission_diagnoses' => $admDx,
            'discharge_diagnoses' => $disDx,
            'needs_review' => false,
            'review_reasons' => [],
            'documents' => json_decode((string)($_POST['documents_json'] ?? '[]'), true) ?: [],
            'clinical_excerpt' => (string)($_POST['clinical_excerpt'] ?? ''),
        ];
        $res = Importer::importEpisodes($pdo, [$ep], $ep['patient_name'], 'PACIENTE_INDIVIDUAL', $user['username']);
        set_flash('success', "Paciente guardado correctamente (importados: {$res['imported']}, actualizados: {$res['updated']}).");
        header('Location: patients.php?q=' . urlencode($ep['patient_name']));
        exit;
    }

    // 3. Importar Lote JSON (archivo o texto pegado)
    if ($action === 'import_json') {
        $activeTab = 'json';
        @set_time_limit(300);
        $rawJson = '';
        $srcName = 'json_manual.json';
        $uploadErr = $_FILES['json_file']['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($uploadErr !== UPLOAD_ERR_NO_FILE && $uploadErr !== UPLOAD_ERR_OK) {
            $maxUpload = ini_get('upload_max_filesize') ?: 'el límite del servidor';
            set_flash('error', "Error al subir el archivo JSON (código $uploadErr). Verifica que no supere upload_max_filesize ($maxUpload) en php.ini/cPanel.");
        } elseif (!empty($_FILES['json_file']['tmp_name']) && is_uploaded_file($_FILES['json_file']['tmp_name'])) {
            $rawJson = file_get_contents($_FILES['json_file']['tmp_name']) ?: '';
            $srcName = $_FILES['json_file']['name'];
        } elseif (!empty($_POST['json_text'])) {
            $rawJson = trim((string)$_POST['json_text']);
        }
        if ($rawJson !== '') {
            $data = json_decode($rawJson, true);
            if (!is_array($data)) {
                set_flash('error', 'El JSON no tiene un formato válido.');
            } else {
                $episodes = $data['episodes'] ?? (isset($data[0]) ? $data : [$data]);
                $res = Importer::importEpisodes($pdo, $episodes, $srcName, 'JSON_LOTE', $user['username']);
                set_flash('success', "Lote JSON procesado: {$res['imported']} nuevos episodios, {$res['updated']} actualizados ({$res['patients_touched']} pacientes).");
                header('Location: index.php');
                exit;
            }
        } elseif ($uploadErr === UPLOAD_ERR_NO_FILE) {
            set_flash('error', 'Selecciona un archivo .json o pega el contenido JSON.');
        }
    }
}

$pageTitle = 'Subir / Importar Pacientes - UCI';
require __DIR__ . '/includes/header.php';
?>
<div class="page-head">
  <div>
    <h1>Subir o Importar Información Clínica</h1>
    <div class="sub">Elige subir un solo paciente directo, un lote mensual .zip de varios pacientes o un JSON masivo.</div>
  </div>
</div>

<div class="card">
  <div class="tabs">
    <button type="button" class="tab-btn <?= $activeTab === 'single' ? 'active' : '' ?>" onclick="switchTab('single', this)">1. Un Solo Paciente (.docx / .pdf)</button>
    <button type="button" class="tab-btn <?= $activeTab === 'zip' ? 'active' : '' ?>" onclick="switchTab('zip', this)">2. Varios Pacientes / Mes (.zip)</button>
    <button type="button" class="tab-btn <?= $activeTab === 'json' ? 'active' : '' ?>" onclick="switchTab('json', this)">3. Subir Lote JSON (Masivo / .doc)</button>
  </div>

  <!-- TAB 1: UN SOLO PACIENTE -->
  <div id="tab-single" class="tab-panel <?= $activeTab === 'single' ? 'active' : '' ?>">
    <?php if (!$previewEpisode): ?>
      <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
        <input type="hidden" name="action" value="preview_single">
        <div class="filters" style="margin-bottom:12px;">
          <div class="field" style="min-width:240px;">
            <label>Nombre del Paciente / Carpeta</label>
            <input type="text" name="patient_folder_name" required placeholder="ej. ERICA ZEBALLOS MONTEQUIN">
          </div>
          <div class="field">
            <label>Año</label>
            <input type="number" name="year" value="<?= (int)date('Y') ?>" min="2020" max="2035">
          </div>
          <div class="field">
            <label>Mes</label>
            <select name="month">
              <?php for ($m=1;$m<=12;$m++): ?>
                <option value="<?= $m ?>" <?= $m === (int)date('n') ? 'selected' : '' ?>><?= h(month_name_es($m)) ?></option>
              <?php endfor; ?>
            </select>
          </div>
        </div>
        <div class="field" style="margin-bottom:14px;">
          <label>Archivos del paciente (.docx o .pdf — Admisión, Alta/Defunción, Evoluciones)</label>
          <input type="file" name="patient_files[]" multiple accept=".docx,.pdf" required>
        </div>
        <button type="submit" class="btn">Analizar y Previsualizar</button>
      </form>
    <?php else: ?>
      <h3>Vista Previa Editable (confirma los datos antes de guardar)</h3>
      <form method="post">
        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
        <input type="hidden" name="action" value="save_single">
        <input type="hidden" name="episode_key" value="<?= h($previewEpisode['episode_key']) ?>">
        <input type="hidden" name="year" value="<?= (int)$previewEpisode['year'] ?>">
        <input type="hidden" name="month" value="<?= (int)$previewEpisode['month'] ?>">
        <input type="hidden" name="documents_json" value="<?= h(json_encode($previewEpisode['documents'])) ?>">
        <input type="hidden" name="clinical_excerpt" value="<?= h($previewEpisode['clinical_excerpt']) ?>">

        <div class="filters" style="margin-bottom:12px;">
          <div class="field" style="min-width:260px;">
            <label>Nombre Completo</label>
            <input type="text" name="patient_name" required value="<?= h($previewEpisode['patient_name']) ?>">
          </div>
          <div class="field">
            <label>CI / HCL</label>
            <input type="text" name="document_id" value="<?= h($previewEpisode['document_id']) ?>">
          </div>
          <div class="field">
            <label>Edad</label>
            <input type="number" name="age_years" value="<?= h((string)$previewEpisode['age_years']) ?>">
          </div>
          <div class="field">
            <label>Sexo</label>
            <select name="sex">
              <?php foreach (['F'=>'Femenino','M'=>'Masculino','UNKNOWN'=>'No especificado'] as $k=>$v): ?>
                <option value="<?= $k ?>" <?= $previewEpisode['sex'] === $k ? 'selected' : '' ?>><?= h($v) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="field">
            <label>Ingreso</label>
            <input type="date" name="admission_date" value="<?= h($previewEpisode['admission_date']) ?>">
          </div>
          <div class="field">
            <label>Egreso / Defunción</label>
            <input type="date" name="discharge_date" value="<?= h($previewEpisode['discharge_date']) ?>">
          </div>
          <div class="field">
            <label>Días estancia</label>
            <input type="number" name="los_days" value="<?= h((string)$previewEpisode['los_days']) ?>">
          </div>
          <div class="field">
            <label>Condición Egreso</label>
            <select name="stay_status">
              <?php foreach (['ALTA_UCI'=>'Alta UCI','ALTA_SOLICITADA'=>'Alta Solicitada','DEFUNCION'=>'Defunción','TRASLADO'=>'Traslado','SIN_NOTA_ALTA'=>'Sin Nota Alta'] as $k=>$v): ?>
                <option value="<?= $k ?>" <?= $previewEpisode['stay_status'] === $k ? 'selected' : '' ?>><?= h($v) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
        <div class="grid-2" style="margin-bottom:12px;">
          <div class="field">
            <label>Diagnósticos de Ingreso (uno por línea)</label>
            <textarea name="admission_dx" rows="5"><?= h(implode("\n", $previewEpisode['admission_diagnoses'])) ?></textarea>
          </div>
          <div class="field">
            <label>Diagnósticos de Egreso / Defunción (uno por línea)</label>
            <textarea name="discharge_dx" rows="5"><?= h(implode("\n", $previewEpisode['discharge_diagnoses'])) ?></textarea>
          </div>
        </div>
        <div style="margin-bottom:12px;">
          <label><input type="checkbox" name="is_postoperative" value="1" <?= $previewEpisode['is_postoperative'] ? 'checked' : '' ?>> Ingreso Postoperatorio / Postprocedimiento</label>
        </div>
        <button type="submit" class="btn btn-success">Confirmar y Guardar Paciente</button>
        <a href="import.php?tab=single" class="btn btn-secondary">Cancelar</a>
      </form>
      <?php if ($previewEpisode['clinical_excerpt']): ?>
        <h4 style="margin-top:16px;">Extracto detectado</h4>
        <pre class="excerpt"><?= h($previewEpisode['clinical_excerpt']) ?></pre>
      <?php endif; ?>
    <?php endif; ?>
  </div>

  <!-- TAB 2: LOTE MENSUAL ZIP VIA AJAX -->
  <div id="tab-zip" class="tab-panel <?= $activeTab === 'zip' ? 'active' : '' ?>">
    <p class="sub">Sube un archivo <code>.zip</code> con carpetas de varios pacientes (por ejemplo, un mes completo en <code>.docx</code> o <code>.pdf</code>). El servidor lo procesará por lotes de 5 pacientes para evitar límites de tiempo de cPanel.</p>
    <div class="filters" style="margin-bottom:12px;">
      <div class="field" style="min-width:260px;">
        <label>Archivo .ZIP mensual / lote</label>
        <input type="file" id="zipFileInput" accept=".zip">
      </div>
      <div class="field">
        <label>Año por defecto (si no figura en ruta)</label>
        <input type="number" id="zipYear" value="<?= (int)date('Y') ?>">
      </div>
      <button type="button" class="btn" id="btnStartZip" onclick="startZipBatch()">Iniciar Procesamiento por Lotes</button>
    </div>
    <div id="zipStatusBox" style="display:none;">
      <div id="zipStatusText" style="font-weight:600;">Preparando...</div>
      <div class="progress-bar"><div class="progress-fill" id="zipProgressFill"></div></div>
      <pre class="excerpt" id="zipLog" style="max-height:200px;"></pre>
    </div>
  </div>

  <!-- TAB 3: SUBIR LOTE JSON -->
  <div id="tab-json" class="tab-panel <?= $activeTab === 'json' ? 'active' : '' ?>">
    <p class="sub">Ideal para subir los históricos completos (<code>lote_2023_2026.json</code>, etc.) generados con el script local. Se procesa por fragmentos pequeños vía AJAX para evitar límites de subida (<code>post_max_size</code>) y tiempo de ejecución en cPanel.</p>
    <form method="post" enctype="multipart/form-data" id="jsonUploadForm" onsubmit="return startJsonBatch(event)">
      <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="action" value="import_json">
      <div class="field" style="margin-bottom:12px;">
        <label>Seleccionar archivo .json generado</label>
        <input type="file" name="json_file" id="jsonFileInput" accept=".json,application/json">
      </div>
      <div class="field" style="margin-bottom:14px;">
        <label>O pega aquí el JSON directamente (opcional)</label>
        <textarea name="json_text" id="jsonTextInput" rows="5" placeholder='{"episodes": [...]}'></textarea>
      </div>
      <button type="submit" class="btn btn-success" id="btnStartJson">Importar Lote JSON a la Base de Datos</button>
    </form>
    <div id="jsonStatusBox" style="display:none;margin-top:14px;">
      <div id="jsonStatusText" style="font-weight:600;margin-bottom:6px;">Preparando archivo JSON...</div>
      <div class="progress-bar"><div class="progress-fill" id="jsonProgressFill"></div></div>
      <pre class="excerpt" id="jsonLog" style="max-height:200px;margin-top:8px;"></pre>
    </div>
  </div>
</div>

<script>
function switchTab(name, btn) {
  document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
  document.querySelectorAll('.tab-panel').forEach(p => p.classList.remove('active'));
  btn.classList.add('active');
  document.getElementById('tab-' + name).classList.add('active');
}

async function startZipBatch() {
  const input = document.getElementById('zipFileInput');
  if (!input.files.length) { alert('Selecciona un archivo .zip primero.'); return; }
  const btn = document.getElementById('btnStartZip');
  const box = document.getElementById('zipStatusBox');
  const txt = document.getElementById('zipStatusText');
  const fill = document.getElementById('zipProgressFill');
  const log = document.getElementById('zipLog');

  btn.disabled = true;
  box.style.display = 'block';
  log.textContent = '';
  txt.textContent = 'Subiendo archivo ZIP e inventariando pacientes...';
  fill.style.width = '5%';

  const fd = new FormData();
  fd.append('action', 'init');
  fd.append('csrf_token', <?= json_encode(csrf_token()) ?>);
  fd.append('default_year', document.getElementById('zipYear').value);
  fd.append('zip_file', input.files[0]);

  try {
    const r1 = await fetch('ajax_import.php', { method: 'POST', body: fd });
    const d1 = await r1.json();
    if (!d1.ok) throw new Error(d1.error || 'Error al abrir el ZIP');

    const total = d1.total_folders;
    log.textContent += `Carpetas de pacientes detectadas: ${total} (archivos .doc antiguos omitidos en web: ${d1.skipped_old_doc})\n`;
    let processed = 0;

    while (processed < total) {
      const fdStep = new FormData();
      fdStep.append('action', 'process');
      fdStep.append('csrf_token', <?= json_encode(csrf_token()) ?>);
      fdStep.append('job_id', d1.job_id);
      fdStep.append('offset', processed);
      fdStep.append('limit', 5);

      const r2 = await fetch('ajax_import.php', { method: 'POST', body: fdStep });
      const d2 = await r2.json();
      if (!d2.ok) throw new Error(d2.error || 'Error procesando lote');

      processed = d2.next_offset;
      const pct = total > 0 ? Math.min(100, Math.round((processed / total) * 100)) : 100;
      fill.style.width = pct + '%';
      txt.textContent = `Procesados ${processed} de ${total} pacientes (${pct}%)...`;
      log.textContent += `Lote guardado: +${d2.imported} nuevos, ${d2.updated} actualizados\n`;
      if (d2.done) break;
    }
    txt.textContent = '¡Importación completada! Puedes revisar el Dashboard.';
    fill.style.width = '100%';
  } catch (err) {
    txt.textContent = 'Error: ' + err.message;
  } finally {
    btn.disabled = false;
  }
}

async function startJsonBatch(e) {
  e.preventDefault();
  const fileInp = document.getElementById('jsonFileInput');
  const txtInp = document.getElementById('jsonTextInput');
  const btn = document.getElementById('btnStartJson');
  const box = document.getElementById('jsonStatusBox');
  const statusEl = document.getElementById('jsonStatusText');
  const fill = document.getElementById('jsonProgressFill');
  const log = document.getElementById('jsonLog');

  let rawJson = '';
  let srcName = 'json_manual.json';
  if (fileInp.files && fileInp.files.length) {
    srcName = fileInp.files[0].name;
    rawJson = await fileInp.files[0].text();
  } else if (txtInp.value.trim() !== '') {
    rawJson = txtInp.value.trim();
  } else {
    alert('Selecciona un archivo .json o pega el contenido JSON primero.');
    return false;
  }

  btn.disabled = true;
  box.style.display = 'block';
  log.textContent = '';
  fill.style.width = '3%';
  statusEl.textContent = 'Leyendo y validando estructura JSON...';

  try {
    const parsed = JSON.parse(rawJson);
    const episodes = Array.isArray(parsed)
      ? parsed
      : (Array.isArray(parsed.episodes) ? parsed.episodes : [parsed]);
    if (!episodes.length) throw new Error('El JSON no contiene episodios.');

    const total = episodes.length;
    const chunkSize = 20;
    let totalNew = 0;
    let totalUpd = 0;
    const csrf = <?= json_encode(csrf_token()) ?>;

    for (let i = 0; i < total; i += chunkSize) {
      const slice = episodes.slice(i, i + chunkSize);
      const fd = new FormData();
      fd.append('action', 'import_json_chunk');
      fd.append('csrf_token', csrf);
      fd.append('source_name', srcName);
      fd.append('episodes_json', JSON.stringify(slice));

      const resp = await fetch('ajax_import.php', {
        method: 'POST',
        body: fd,
        credentials: 'same-origin',
        headers: { 'X-CSRF-TOKEN': csrf }
      });
      const data = await resp.json();
      if (!resp.ok || !data.ok) {
        throw new Error(data.error || ('Error HTTP ' + resp.status));
      }
      totalNew += (data.imported || 0);
      totalUpd += (data.updated || 0);
      const done = Math.min(total, i + slice.length);
      const pct = Math.round((done / total) * 100);
      fill.style.width = pct + '%';
      statusEl.textContent = `Importando ${done} de ${total} episodios (${pct}%)...`;
      log.textContent += `Lote ${done}/${total}: +${data.imported} nuevos, ${data.updated} actualizados\n`;
      log.scrollTop = log.scrollHeight;
    }

    fill.style.width = '100%';
    statusEl.innerHTML = `¡Importación completada! ${totalNew} nuevos episodios, ${totalUpd} actualizados. <a class="btn btn-sm" style="margin-left:8px;" href="index.php">Ir al Dashboard</a>`;
  } catch (err) {
    statusEl.textContent = 'Error: ' + err.message;
  } finally {
    btn.disabled = false;
  }
  return false;
}
</script>
<?php require __DIR__ . '/includes/footer.php'; ?>
