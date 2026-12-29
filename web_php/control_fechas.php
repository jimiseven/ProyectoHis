<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/lib/Helpers.php';
require_once __DIR__ . '/lib/Importer.php';
require_once __DIR__ . '/lib/PatientMatcher.php';
require_once __DIR__ . '/lib/XlsxWriter.php';

require_login();
$pdo = get_db();

$allowedViews = [
    'pending',
    'no_formal_alta',
    'possible_dup',
    'missing_dates',
    'date_mismatch',
    'missing_doc_adm',
    'missing_doc_alta',
    'needs_review',
    'complete',
    'all',
];
$allowedSorts = ['priority', 'adm_desc', 'adm_asc', 'dis_desc', 'dis_asc', 'los_desc', 'name_asc'];
$stayOptions = [
    'ALTA_UCI' => 'Alta UCI',
    'ALTA_SOLICITADA' => 'Alta Solicitada',
    'DEFUNCION' => 'Defunción',
    'TRASLADO' => 'Traslado',
    'INTERNADO_EN_CURSO' => 'En curso',
    'SIN_NOTA_ALTA' => 'Sin Nota Alta',
];
$formalStatuses = ['ALTA_UCI', 'ALTA_SOLICITADA', 'DEFUNCION', 'TRASLADO'];

$buildRedirect = static function (array $src, ?int $focusEpId = null) use ($allowedViews, $allowedSorts): string {
    $qOut = [];
    $epQ = (int)($src['ep'] ?? 0);
    if ($epQ > 0) {
        $qOut['ep'] = (string)$epQ;
        return 'control_fechas.php?' . http_build_query($qOut);
    }
    $v = (string)($src['view'] ?? 'pending');
    if (in_array($v, $allowedViews, true) && $v !== 'pending') {
        $qOut['view'] = $v;
    }
    $y = trim((string)($src['year'] ?? ''));
    if ($y !== '' && ctype_digit($y)) {
        $qOut['year'] = $y;
    }
    $m = trim((string)($src['month'] ?? ''));
    if ($m !== '' && ctype_digit($m) && (int)$m >= 1 && (int)$m <= 12) {
        $qOut['month'] = $m;
    }
    $st = trim((string)($src['status'] ?? ''));
    if ($st !== '') {
        $qOut['status'] = normalize_stay_status($st);
    }
    $qq = trim((string)($src['q'] ?? ''));
    if ($qq !== '') {
        $qOut['q'] = $qq;
    }
    $s = (string)($src['sort'] ?? 'priority');
    if (in_array($s, $allowedSorts, true) && $s !== 'priority') {
        $qOut['sort'] = $s;
    }
    $pp = (string)($src['per_page'] ?? '50');
    if (in_array($pp, ['50', '100', 'all'], true) && $pp !== '50') {
        $qOut['per_page'] = $pp;
    }
    $pg = (int)($src['page'] ?? 1);
    if ($pg > 1) {
        $qOut['page'] = (string)$pg;
    }
    $qs = http_build_query($qOut);
    $url = 'control_fechas.php' . ($qs !== '' ? '?' . $qs : '');
    if ($focusEpId !== null && $focusEpId > 0) {
        $url .= '#ep-' . $focusEpId;
    }
    return $url;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    $epId = (int)($_POST['episode_id'] ?? 0);
    $backState = [
        'view' => $_POST['back_view'] ?? 'pending',
        'year' => $_POST['back_year'] ?? '',
        'month' => $_POST['back_month'] ?? '',
        'status' => $_POST['back_status'] ?? '',
        'q' => $_POST['back_q'] ?? '',
        'sort' => $_POST['back_sort'] ?? 'priority',
        'per_page' => $_POST['back_per_page'] ?? '50',
        'page' => $_POST['back_page'] ?? '1',
        'ep' => $_POST['back_ep'] ?? '',
    ];

    if ($action === 'merge_episode') {
        $keepId = (int)($_POST['keep_episode_id'] ?? 0);
        $dropId = (int)($_POST['drop_episode_id'] ?? 0);
        try {
            $res = Importer::mergeEpisodes($pdo, $keepId, $dropId);
            set_flash(
                'success',
                "Episodio #$dropId fusionado dentro de #$keepId (docs. movidos: {$res['docs_moved']}, omitidos por duplicado: {$res['docs_skipped']}, diagnósticos añadidos: {$res['dx_moved']}). Reingresos recalculados."
            );
            header('Location: control_fechas.php?ep=' . $keepId);
            exit;
        } catch (Throwable $e) {
            set_flash('error', 'No se pudo fusionar: ' . $e->getMessage());
            header('Location: ' . $buildRedirect($backState, $dropId ?: $keepId));
            exit;
        }
    }

    if ($action === 'delete_episode') {
        try {
            $res = Importer::deleteEpisode($pdo, $epId);
            set_flash(
                'success',
                "Episodio #$epId eliminado correctamente. Secuencia de reingresos recalculada (quedan {$res['remaining_episodes']} episodios para este paciente)."
            );
            if ($res['remaining_episodes'] > 0) {
                header('Location: patient_detail.php?id=' . $res['patient_id']);
            } else {
                $backState['ep'] = '';
                header('Location: ' . $buildRedirect($backState));
            }
            exit;
        } catch (Throwable $e) {
            set_flash('error', 'No se pudo eliminar: ' . $e->getMessage());
            header('Location: ' . $buildRedirect($backState, $epId));
            exit;
        }
    }

    $stEp = $pdo->prepare('SELECT * FROM episodes WHERE id = ?');
    $stEp->execute([$epId]);
    $epRow = $stEp->fetch();
    if (!$epRow) {
        set_flash('error', 'Episodio no encontrado.');
        header('Location: ' . $buildRedirect($backState));
        exit;
    }

    if ($action === 'approve') {
        $pdo->prepare("UPDATE episodes SET needs_review = 0, review_reasons = '', updated_at = CURRENT_TIMESTAMP WHERE id = ?")
            ->execute([$epId]);
        set_flash('success', "Episodio #$epId marcado como verificado.");
        header('Location: ' . $buildRedirect($backState, $epId));
        exit;
    }

    if ($action === 'save_dates' || $action === 'save_and_verify') {
        $rawAdm = trim((string)($_POST['admission_date'] ?? ''));
        $rawDis = trim((string)($_POST['discharge_date'] ?? ''));
        $admDate = $rawAdm === '' ? null : normalize_db_date($rawAdm);
        $disDate = $rawDis === '' ? null : normalize_db_date($rawDis);

        if ($rawAdm !== '' && $admDate === null) {
            set_flash('error', "Fecha de ingreso inválida en el episodio #$epId.");
            header('Location: ' . $buildRedirect($backState, $epId));
            exit;
        }
        if ($rawDis !== '' && $disDate === null) {
            set_flash('error', "Fecha de alta/egreso inválida en el episodio #$epId.");
            header('Location: ' . $buildRedirect($backState, $epId));
            exit;
        }
        if ($admDate !== null && $disDate !== null && $disDate < $admDate) {
            set_flash('error', 'La fecha de alta (' . format_date_es($disDate) . ') no puede ser anterior al ingreso (' . format_date_es($admDate) . ').');
            header('Location: ' . $buildRedirect($backState, $epId));
            exit;
        }

        $newStatus = normalize_stay_status($_POST['stay_status'] ?? $epRow['stay_status']);
        $los = ($admDate !== null && $disDate !== null)
            ? compute_episode_los_days($admDate, $disDate, null)
            : null;

        $admY = $admDate ? (int)substr($admDate, 0, 4) : ($epRow['admission_year'] ?? $epRow['year']);
        $admM = $admDate ? (int)substr($admDate, 5, 2) : ($epRow['admission_month'] ?? $epRow['month']);
        $disY = $disDate ? (int)substr($disDate, 0, 4) : null;
        $disM = $disDate ? (int)substr($disDate, 5, 2) : null;
        $axisY = $disY ?? $admY;
        $axisM = $disM ?? $admM;
        $hasFormal = in_array($newStatus, $formalStatuses, true) ? 1 : 0;

        $markReviewed = ($action === 'save_and_verify') || !empty($_POST['mark_reviewed']);
        $needsReview = $markReviewed ? 0 : (int)$epRow['needs_review'];
        $reviewReasons = $markReviewed ? '' : (string)($epRow['review_reasons'] ?? '');

        $upd = $pdo->prepare(
            'UPDATE episodes
             SET year = ?, month = ?, admission_year = ?, admission_month = ?, discharge_year = ?, discharge_month = ?,
                 admission_date = ?, discharge_date = ?, los_days = ?, stay_status = ?, has_formal_alta = ?,
                 needs_review = ?, review_reasons = ?, updated_at = CURRENT_TIMESTAMP
             WHERE id = ?'
        );
        $upd->execute([
            $axisY,
            $axisM,
            $admY,
            $admM,
            $disY,
            $disM,
            $admDate,
            $disDate,
            $los,
            $newStatus,
            $hasFormal,
            $needsReview,
            $reviewReasons,
            $epId,
        ]);

        PatientMatcher::recalculateReadmissionsForPatient($pdo, (int)$epRow['patient_id']);

        $losTxt = $los !== null ? $los . ' ' . ($los === 1 ? 'día' : 'días') : 'sin calcular';
        $msg = 'Episodio #' . $epId . ' guardado: '
            . format_date_es($admDate) . ' → ' . format_date_es($disDate)
            . ' (' . $losTxt . ' · ' . ($stayOptions[$newStatus] ?? $newStatus) . ').';
        if ($markReviewed) {
            $msg .= ' Marcado como verificado.';
        }
        set_flash('success', $msg);
        header('Location: ' . $buildRedirect($backState, $epId));
        exit;
    }

    header('Location: ' . $buildRedirect($backState));
    exit;
}

// Cargar todos los episodios y documentos en memoria (100% SQLite y MySQL compatible)
$allEpisodes = $pdo->query(
    'SELECT e.*, p.canonical_name, p.document_id, p.sex
     FROM episodes e
     JOIN patients p ON p.id = e.patient_id'
)->fetchAll();

$docsByEp = [];
foreach ($pdo->query('SELECT id, episode_id, filename, rel_path, doc_role, doc_date FROM episode_documents ORDER BY doc_date ASC, id ASC') as $docRow) {
    $docsByEp[(int)$docRow['episode_id']][] = $docRow;
}

$episodesByPatient = [];
foreach ($allEpisodes as $epRow) {
    $episodesByPatient[(int)$epRow['patient_id']][] = $epRow;
}

$counts = [
    'total' => 0,
    'pending' => 0,
    'no_formal_alta' => 0,
    'possible_dup' => 0,
    'missing_dates' => 0,
    'date_mismatch' => 0,
    'missing_doc_adm' => 0,
    'missing_doc_alta' => 0,
    'needs_review' => 0,
    'complete' => 0,
];

$allAnalyzed = [];
$pendingQueue = [];
foreach ($allEpisodes as $ep) {
    $epId = (int)$ep['id'];
    $pid = (int)$ep['patient_id'];
    $docs = $docsByEp[$epId] ?? [];
    $siblings = $episodesByPatient[$pid] ?? [];
    $ctrl = analyze_episode_date_control($ep, $docs, $siblings, $docsByEp);

    $counts['total']++;
    if ($ctrl['is_pending']) {
        $counts['pending']++;
        $pendingQueue[] = ['id' => $epId, 'priority' => $ctrl['priority'], 'date' => $ctrl['dis_date'] ?: ($ctrl['adm_date'] ?? ''), 'name' => (string)$ep['canonical_name']];
    }
    if ($ctrl['no_formal_alta']) $counts['no_formal_alta']++;
    if ($ctrl['has_possible_dup']) $counts['possible_dup']++;
    if ($ctrl['missing_any']) $counts['missing_dates']++;
    if ($ctrl['date_mismatch']) $counts['date_mismatch']++;
    if ($ctrl['missing_doc_adm']) $counts['missing_doc_adm']++;
    if ($ctrl['missing_doc_alta']) $counts['missing_doc_alta']++;
    if ($ctrl['needs_review']) $counts['needs_review']++;
    if ($ctrl['is_complete']) $counts['complete']++;

    $ep['_ctrl'] = $ctrl;
    $ep['_docs'] = $docs;
    $allAnalyzed[$epId] = $ep;
}

usort($pendingQueue, static function (array $a, array $b): int {
    return ($a['priority'] <=> $b['priority'])
        ?: strcmp($b['date'], $a['date'])
        ?: strcmp($a['name'], $b['name']);
});

// =========================================================================
// MODO ENFOCADO: control_fechas.php?ep=<ID>
// =========================================================================
$focusEpId = (int)($_GET['ep'] ?? 0);
if ($focusEpId > 0) {
    if (!isset($allAnalyzed[$focusEpId])) {
        set_flash('error', "Episodio #$focusEpId no encontrado.");
        header('Location: control_fechas.php');
        exit;
    }
    $ep = $allAnalyzed[$focusEpId];
    $c = $ep['_ctrl'];
    $docs = $ep['_docs'];
    $pid = (int)$ep['patient_id'];

    // Navegación anterior/siguiente dentro de los pendientes
    $prevPendingId = null;
    $nextPendingId = null;
    $pendingIds = array_column($pendingQueue, 'id');
    $pos = array_search($focusEpId, $pendingIds, true);
    if ($pos !== false) {
        if ($pos > 0) $prevPendingId = (int)$pendingIds[$pos - 1];
        if ($pos < count($pendingIds) - 1) $nextPendingId = (int)$pendingIds[$pos + 1];
    } elseif ($pendingIds) {
        $nextPendingId = (int)$pendingIds[0];
    }

    // Todos los episodios del mismo paciente ordenados cronológicamente
    $patientEps = $episodesByPatient[$pid] ?? [];
    usort($patientEps, static function (array $a, array $b): int {
        $ka = $a['admission_date'] ?: sprintf('%04d-%02d-01', (int)($a['year'] ?? 9999), (int)($a['month'] ?? 12));
        $kb = $b['admission_date'] ?: sprintf('%04d-%02d-01', (int)($b['year'] ?? 9999), (int)($b['month'] ?? 12));
        return strcmp($ka, $kb) ?: ((int)$a['id'] <=> (int)$b['id']);
    });
    $suspectById = [];
    foreach ($c['possible_duplicates'] as $pd) {
        $suspectById[(int)$pd['id']] = $pd;
    }

    [$stLbl, $stCls] = stay_status_badge((string)$ep['stay_status']);
    $admStageCls = $c['missing_adm'] ? 'is-err' : ($c['adm_alert'] ? 'is-warn' : 'is-ok');
    $disStageCls = ($c['missing_dis'] || $c['inverted']) ? 'is-err' : (($c['no_formal_alta'] || $c['dis_alert']) ? 'is-warn' : 'is-ok');

    $pageTitle = 'Control Ingreso/Alta #' . $focusEpId . ' - ' . $ep['canonical_name'];
    $wideContainer = true;
    require __DIR__ . '/includes/header.php';
    ?>
    <div class="page-head" style="margin-bottom:12px;">
      <div>
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
          <h1 style="margin:0;">Control de Ingreso y Alta: <a href="patient_detail.php?id=<?= $pid ?>"><?= h($ep['canonical_name']) ?></a></h1>
          <span class="badge badge-gray">Episodio #<?= $focusEpId ?></span>
          <span class="badge <?= h($stCls) ?>"><?= h($stLbl) ?></span>
          <?php if (!empty($ep['is_readmission'])): ?><span class="badge badge-purple">Reingreso #<?= (int)$ep['episode_sequence'] ?></span><?php endif; ?>
        </div>
        <div class="sub">
          CI/HCL: <strong><?= h($ep['document_id'] ?: 'No registrado') ?></strong> ·
          Edad: <strong><?= $ep['age_at_admission'] !== null ? (int)$ep['age_at_admission'] . ' años' : '—' ?></strong> ·
          Sexo: <strong><?= h($ep['sex']) ?></strong> ·
          Carpeta: <code><?= h($ep['folder_paths'] ?: '—') ?></code> ·
          Últ. actualización: <strong><?= h($ep['updated_at'] ?: '—') ?></strong>
        </div>
      </div>
      <div style="display:flex;gap:6px;flex-wrap:wrap;">
        <?php if ($prevPendingId): ?><a class="btn btn-secondary btn-sm" href="control_fechas.php?ep=<?= $prevPendingId ?>">← Anterior pendiente</a><?php endif; ?>
        <?php if ($nextPendingId): ?><a class="btn btn-secondary btn-sm" href="control_fechas.php?ep=<?= $nextPendingId ?>">Siguiente pendiente →</a><?php endif; ?>
        <a class="btn btn-secondary btn-sm" href="control_fechas.php">← Lista de Control (<?= $counts['pending'] ?>)</a>
      </div>
    </div>

    <div class="cf-focus-timeline">
      <div class="cf-stage <?= $admStageCls ?>">
        <div class="cf-stage-lbl">Ingreso registrado en el sistema</div>
        <div class="cf-stage-val"><?= $c['adm_date'] ? h(format_date_es($c['adm_date'])) : 'FALTA FECHA' ?></div>
        <div class="cf-stage-sub">
          <?= $c['n_adm'] > 0 ? $c['n_adm'] . ' doc(s). de Admisión' : 'Sin documento de Admisión' ?>
          <?php if ($c['min_adm_doc_date']): ?> · Doc. Adm.: <strong><?= h(format_date_es($c['min_adm_doc_date'])) ?></strong><?php endif; ?>
        </div>
      </div>
      <div class="cf-stage-mid">
        <div class="cf-stage-lbl">Estancia</div>
        <div class="cf-stage-val" id="focusLosCard"><?= $c['los_days'] !== null ? (int)$c['los_days'] . 'd' : '—' ?></div>
        <div class="cf-stage-sub" id="focusLosSub"><?= $c['inverted'] ? 'Fechas invertidas' : ($c['no_formal_alta'] ? 'Sin alta formal' : 'Cierre formal OK') ?></div>
      </div>
      <div class="cf-stage <?= $disStageCls ?>">
        <div class="cf-stage-lbl">Alta / Egreso registrado</div>
        <div class="cf-stage-val"><?= $c['dis_date'] ? h(format_date_es($c['dis_date'])) : 'FALTA FECHA' ?></div>
        <div class="cf-stage-sub">
          <?= ($c['n_alta'] + $c['n_def']) > 0 ? ($c['n_alta'] + $c['n_def']) . ' doc(s). Alta/Def.' : 'Sin documento de Alta/Def.' ?>
          <?php if ($c['max_alta_doc_date']): ?> · Doc. Alta: <strong><?= h(format_date_es($c['max_alta_doc_date'])) ?></strong><?php endif; ?>
        </div>
      </div>
    </div>

    <?php if ($c['alerts']): ?>
      <div class="cf-alerts">
        <?php foreach ($c['alerts'] as $al): ?>
          <div class="cf-alert-item <?= h($al['level']) ?>">
            <strong><?= $al['level'] === 'error' ? 'Error:' : ($al['level'] === 'warn' ? 'Atención:' : 'Referencia:') ?></strong>
            <?= h($al['text']) ?>
          </div>
        <?php endforeach; ?>
      </div>
    <?php else: ?>
      <div class="alert alert-success">Sin alertas detectadas en las fechas ni en los documentos de este episodio.</div>
    <?php endif; ?>

    <div class="card">
      <h2 style="margin:0 0 12px;font-size:1.1rem;">Editar y Confirmar Ingreso / Alta</h2>
      <form method="post" id="focusEditForm">
        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
        <input type="hidden" name="episode_id" value="<?= $focusEpId ?>">
        <input type="hidden" name="back_ep" value="<?= $focusEpId ?>">

        <div class="cf-form-grid">
          <div class="field">
            <label for="focusAdm">Fecha de Ingreso</label>
            <input type="date" id="focusAdm" name="admission_date" value="<?= h($c['adm_date'] ?? '') ?>"
                   class="<?= $c['missing_adm'] ? 'cf-input-missing' : ($c['adm_alert'] ? 'cf-input-warn' : '') ?>">
            <div class="cf-meta-note">Actual: <strong><?= h(format_date_es($c['adm_date'])) ?></strong></div>
            <?php if ($c['suggested_adm']): ?>
              <div class="cf-sug-wrap">
                <?php foreach ($c['suggested_adm'] as $sg): ?>
                  <button type="button" class="btn btn-secondary btn-sm" onclick="setFocusDate('adm', '<?= h($sg['date']) ?>')">
                    Usar <?= h($sg['label']) ?>: <?= h(format_date_es($sg['date'])) ?>
                  </button>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
          </div>

          <div class="field">
            <label for="focusDis">Fecha de Alta / Egreso / Defunción</label>
            <input type="date" id="focusDis" name="discharge_date" value="<?= h($c['dis_date'] ?? '') ?>"
                   class="<?= ($c['missing_dis'] || $c['inverted']) ? 'cf-input-missing' : (($c['no_formal_alta'] || $c['dis_alert']) ? 'cf-input-warn' : '') ?>">
            <div class="cf-meta-note">Actual: <strong><?= h(format_date_es($c['dis_date'])) ?></strong></div>
            <?php if ($c['suggested_dis']): ?>
              <div class="cf-sug-wrap">
                <?php foreach ($c['suggested_dis'] as $sg): ?>
                  <button type="button" class="btn btn-secondary btn-sm" onclick="setFocusDate('dis', '<?= h($sg['date']) ?>')">
                    Usar <?= h($sg['label']) ?>: <?= h(format_date_es($sg['date'])) ?>
                  </button>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
          </div>

          <div class="field">
            <label for="focusStatus">Condición de Egreso</label>
            <select id="focusStatus" name="stay_status">
              <?php foreach ($stayOptions as $sk => $sl): ?>
                <option value="<?= h($sk) ?>" <?= (string)$ep['stay_status'] === $sk ? 'selected' : '' ?>><?= h($sl) ?></option>
              <?php endforeach; ?>
            </select>
            <div class="cf-meta-note" id="focusAltaHint">
              <?= $c['no_formal_alta'] ? '<span class="cf-meta-warn">Actualmente SIN cierre formal</span>' : 'Actualmente con Alta/Defunción formal' ?>
            </div>
          </div>

          <div class="field">
            <label>Diagnóstico Principal</label>
            <div style="font-size:0.86rem;padding:8px 10px;border:1px solid var(--border);border-radius:7px;background:var(--bg);min-height:40px;">
              <?= h($ep['primary_diagnosis'] ?: 'Sin diagnóstico registrado') ?>
            </div>
            <?php if (!empty($ep['review_reasons'])): ?>
              <div class="cf-meta-note cf-meta-warn">Motivo revisión: <?= h($ep['review_reasons']) ?></div>
            <?php endif; ?>
          </div>
        </div>

        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-top:16px;padding-top:12px;border-top:1px solid var(--border);">
          <button type="submit" name="action" value="save_dates" class="btn">Guardar cambios</button>
          <?php if ($c['needs_review']): ?>
            <button type="submit" name="action" value="save_and_verify" class="btn btn-success">Guardar y Verificar (quitar de Revisión)</button>
            <button type="submit" name="action" value="approve" class="btn btn-secondary">Solo aprobar (sin cambiar fechas)</button>
          <?php endif; ?>
          <a class="btn btn-secondary" href="episode_edit.php?id=<?= $focusEpId ?>&return=control_fechas.php">Editar diagnósticos y ficha completa →</a>
        </div>
      </form>
    </div>

    <div class="card">
      <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:10px;">
        <h2 style="margin:0;font-size:1.1rem;">Todos los ingresos de este paciente (<?= count($patientEps) ?>)</h2>
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
          <span class="sub">Si un mismo ingreso quedó dividido en dos episodios, puedes fusionarlos aquí o eliminar el borrador duplicado.</span>
          <?php if (count($patientEps) >= 2): ?>
            <a class="btn btn-secondary btn-sm" href="mapa_ingresos.php?view=repeats_all&q=<?= h(urlencode('#' . $pid)) ?>">Ver en Mapa Visual</a>
          <?php endif; ?>
        </div>
      </div>
      <?php
      $timelineEpisodes = [];
      foreach ($patientEps as $peTmp) {
          $peTmpId = (int)$peTmp['id'];
          $peTmpCtrl = $allAnalyzed[$peTmpId]['_ctrl'];
          $peTmp['_ctrl'] = $peTmpCtrl;
          $peTmp['_comp'] = compute_episode_completeness($peTmpCtrl, $peTmp);
          $timelineEpisodes[] = $peTmp;
      }
      $timelineCurrentEpId = $focusEpId;
      $timelineCompact = false;
      require __DIR__ . '/includes/patient_timeline.php';
      ?>
      <div class="cf-sib-list">
        <?php foreach ($patientEps as $pe):
            $peId = (int)$pe['id'];
            $isCur = ($peId === $focusEpId);
            $sus = $suspectById[$peId] ?? null;
            [$peLbl, $peCls] = stay_status_badge((string)$pe['stay_status']);
            $peLos = compute_episode_los_days($pe['admission_date'] ?? null, $pe['discharge_date'] ?? null, $pe['los_days'] ?? null);
            $peDocs = $docsByEp[$peId] ?? [];
        ?>
          <div class="cf-sib-card <?= $isCur ? 'is-current' : ($sus ? 'is-suspect' : '') ?>">
            <div style="min-width:260px;flex:1;">
              <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                <strong>Episodio #<?= $peId ?></strong>
                <span class="badge <?= h($peCls) ?>"><?= h($peLbl) ?></span>
                <?php if ($isCur): ?><span class="badge badge-blue">Actual</span><?php endif; ?>
                <?php if ($sus): ?><span class="badge badge-amber">Relacionado / posible duplicado</span><?php endif; ?>
              </div>
              <div style="margin-top:4px;font-size:0.9rem;">
                Ingreso: <strong><?= h(format_date_es($pe['admission_date'] ?? null)) ?></strong> →
                Alta / Egreso: <strong><?= h(format_date_es($pe['discharge_date'] ?? null)) ?></strong>
                (<strong><?= $peLos !== null ? $peLos . 'd' : '—' ?></strong>) ·
                <?= count($peDocs) ?> archivo(s)
              </div>
              <div class="cf-meta-note">Carpeta: <code><?= h($pe['folder_paths'] ?: '—') ?></code></div>
              <?php if ($sus): ?>
                <div class="cf-meta-note cf-meta-warn" style="margin-top:3px;"><?= h(implode(' · ', $sus['reasons'])) ?></div>
              <?php endif; ?>
            </div>
            <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
              <?php if (!$isCur): ?>
                <a class="btn btn-secondary btn-sm" href="control_fechas.php?ep=<?= $peId ?>">Abrir control</a>
                <form method="post" onsubmit="return confirm('¿Fusionar el episodio #<?= $focusEpId ?> dentro del episodio #<?= $peId ?>? Se conservarán las fechas y el estado formal de #<?= $peId ?>, se moverán los documentos/diagnósticos no duplicados y se eliminará #<?= $focusEpId ?>.');">
                  <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                  <input type="hidden" name="action" value="merge_episode">
                  <input type="hidden" name="keep_episode_id" value="<?= $peId ?>">
                  <input type="hidden" name="drop_episode_id" value="<?= $focusEpId ?>">
                  <input type="hidden" name="back_ep" value="<?= $focusEpId ?>">
                  <button type="submit" class="btn btn-sm">Fusionar #<?= $focusEpId ?> dentro de #<?= $peId ?></button>
                </form>
              <?php endif; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>

      <div style="margin-top:12px;padding-top:10px;border-top:1px dashed var(--border);display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;">
        <span class="sub" style="font-size:0.82rem;">¿Este episodio #<?= $focusEpId ?> es un borrador obsoleto o registro erróneo que no debe contarse?</span>
        <form method="post" onsubmit="return confirm('¿Eliminar definitivamente el episodio #<?= $focusEpId ?> de <?= h($ep['canonical_name']) ?>? Se borrarán sus vínculos de documentos/diagnósticos y se recalcularán los reingresos del paciente.');">
          <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
          <input type="hidden" name="action" value="delete_episode">
          <input type="hidden" name="episode_id" value="<?= $focusEpId ?>">
          <input type="hidden" name="back_ep" value="">
          <button type="submit" class="btn btn-danger btn-sm">Eliminar episodio #<?= $focusEpId ?></button>
        </form>
      </div>
    </div>

    <div class="card">
      <h2 style="margin:0 0 10px;font-size:1.1rem;">Documentos vinculados (<?= count($docs) ?>)</h2>
      <?php if (!$docs): ?>
        <p class="sub" style="margin:0;">No hay documentos asociados a este episodio.</p>
      <?php else: ?>
        <div class="table-wrap">
          <table class="table-compact">
            <thead>
              <tr>
                <th>Rol</th>
                <th>Fecha en BD</th>
                <th>Fecha en nombre de archivo</th>
                <th>Archivo / Ruta</th>
                <th style="width:175px;">Inspeccionar original</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($docs as $doc):
                  $docId = (int)$doc['id'];
                  $fnDate = extract_date_from_filename($doc['filename'] ?? null);
                  $docDate = normalize_db_date($doc['doc_date'] ?? null);
                  $isDiff = ($fnDate !== null && (($docDate !== null && $fnDate !== $docDate) || ($docDate === null && $doc['doc_role'] === 'ADMISION' && $c['adm_date'] !== null && $fnDate !== $c['adm_date'])));
                  $localExists = resolve_local_source_doc_path($doc['rel_path'] ?? null) !== null;
              ?>
                <tr>
                  <td><span class="badge badge-gray"><?= h($doc['doc_role']) ?></span></td>
                  <td style="white-space:nowrap;"><strong><?= h($docDate ? format_date_es($docDate) : 's/f') ?></strong></td>
                  <td style="white-space:nowrap;">
                    <?php if ($fnDate): ?>
                      <span class="<?= $isDiff ? 'badge badge-amber' : '' ?>"><?= h(format_date_es($fnDate)) ?><?= $isDiff ? ' ≠' : '' ?></span>
                    <?php else: ?>
                      <span class="sub">—</span>
                    <?php endif; ?>
                  </td>
                  <td>
                    <div><strong><?= h($doc['filename']) ?></strong></div>
                    <div class="cf-meta-note"><code><?= h($doc['rel_path'] ?: '') ?></code></div>
                  </td>
                  <td style="white-space:nowrap;">
                    <?php if ($localExists): ?>
                      <button type="button" class="btn btn-sm" onclick="openDocPreview(<?= $docId ?>)">Ver texto</button>
                      <a class="btn btn-secondary btn-sm" href="doc_preview.php?doc_id=<?= $docId ?>&download=1">Descargar</a>
                    <?php else: ?>
                      <span class="sub" style="font-size:0.78rem;">No disponible en servidor</span>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>

    <?php if (!empty($ep['clinical_excerpt'])): ?>
      <div class="card">
        <h2 style="margin:0 0 8px;font-size:1.05rem;">Extracto clínico guardado en base de datos</h2>
        <pre class="excerpt" id="focusExcerpt" style="max-height:360px;"><?= h($ep['clinical_excerpt']) ?></pre>
      </div>
    <?php endif; ?>

    <div class="cf-modal-backdrop" id="docPreviewModal" onclick="if (event.target === this) closeDocPreview();">
      <div class="cf-modal">
        <div class="cf-modal-head">
          <div>
            <strong id="docModalTitle">Vista previa del documento</strong>
            <div class="sub" id="docModalMeta" style="font-size:0.8rem;"></div>
          </div>
          <div style="display:flex;gap:6px;">
            <a class="btn btn-secondary btn-sm" id="docModalDownload" href="#" style="display:none;">Descargar original</a>
            <button type="button" class="btn btn-secondary btn-sm" onclick="closeDocPreview()">Cerrar ×</button>
          </div>
        </div>
        <div class="cf-modal-body">
          <div id="docModalDates" style="display:flex;flex-wrap:wrap;gap:5px;margin-bottom:6px;"></div>
          <pre class="cf-modal-pre" id="docModalText">Cargando...</pre>
        </div>
      </div>
    </div>

    <script>
    const focusFormalStatuses = <?= json_encode($formalStatuses) ?>;
    function setFocusDate(role, isoDate) {
      var el = document.getElementById(role === 'adm' ? 'focusAdm' : 'focusDis');
      if (!el) return;
      el.value = isoDate;
      updateFocusPreview();
      el.focus();
    }
    function updateFocusPreview() {
      var adm = document.getElementById('focusAdm').value;
      var dis = document.getElementById('focusDis').value;
      var st = document.getElementById('focusStatus').value;
      var losEl = document.getElementById('focusLosCard');
      var subEl = document.getElementById('focusLosSub');
      var hintEl = document.getElementById('focusAltaHint');
      var isFormal = focusFormalStatuses.indexOf(st) !== -1;

      if (hintEl) {
        hintEl.innerHTML = isFormal
          ? '<span style="color:var(--success);font-weight:600;">Se guardará CON Alta/Defunción formal</span>'
          : '<span class="cf-meta-warn">Se guardará SIN cierre formal</span>';
      }
      if (adm && dis) {
        var d1 = new Date(adm + 'T00:00:00');
        var d2 = new Date(dis + 'T00:00:00');
        var diffDays = Math.round((d2 - d1) / 86400000);
        if (diffDays < 0) {
          losEl.textContent = 'ERR';
          subEl.textContent = 'Alta anterior al ingreso';
        } else {
          losEl.textContent = Math.max(1, diffDays) + 'd';
          subEl.textContent = isFormal ? 'Alta formal (pend. guardar)' : 'Sin alta formal (pend. guardar)';
        }
      } else {
        losEl.textContent = '—';
        subEl.textContent = 'Fecha pendiente';
      }
    }
    ['focusAdm', 'focusDis', 'focusStatus'].forEach(function (id) {
      var el = document.getElementById(id);
      if (el) el.addEventListener('change', updateFocusPreview);
    });

    function escapeHtml(s) {
      return s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }
    function highlightDatesHtml(raw) {
      var esc = escapeHtml(raw || '');
      return esc.replace(/(?<!\d)((?:0?[1-9]|[12]\d|3[01])[\/.\-](?:0?[1-9]|1[0-2])[\/.\-](?:20)?[2-3]\d)(?!\d)/g, '<mark class="cf-hl-date">$1</mark>');
    }
    var excEl = document.getElementById('focusExcerpt');
    if (excEl) {
      excEl.innerHTML = highlightDatesHtml(excEl.textContent);
    }

    function openDocPreview(docId) {
      var modal = document.getElementById('docPreviewModal');
      var title = document.getElementById('docModalTitle');
      var meta = document.getElementById('docModalMeta');
      var textEl = document.getElementById('docModalText');
      var datesEl = document.getElementById('docModalDates');
      var dlEl = document.getElementById('docModalDownload');
      modal.classList.add('open');
      title.textContent = 'Cargando documento...';
      meta.textContent = '';
      datesEl.innerHTML = '';
      dlEl.style.display = 'none';
      textEl.textContent = 'Leyendo archivo original...';

      fetch('doc_preview.php?doc_id=' + encodeURIComponent(docId))
        .then(function (r) { return r.json(); })
        .then(function (data) {
          title.textContent = data.filename || 'Documento';
          if (data.download_url) {
            dlEl.href = data.download_url;
            dlEl.style.display = '';
          }
          if (!data.ok) {
            meta.textContent = '';
            textEl.textContent = data.error || 'No se pudo leer el archivo.';
            return;
          }
          meta.textContent = 'Rol: ' + data.doc_role
            + ' · Fecha en BD: ' + (data.doc_date || 's/f')
            + (data.filename_date ? ' · Fecha en archivo: ' + data.filename_date : '');
          if (data.dates_found && data.dates_found.length) {
            var lbl = document.createElement('span');
            lbl.className = 'sub';
            lbl.style.fontSize = '0.78rem';
            lbl.textContent = 'Fechas detectadas en el texto:';
            datesEl.appendChild(lbl);
            data.dates_found.forEach(function (dt) {
              var b = document.createElement('span');
              b.className = 'badge badge-amber';
              b.textContent = dt;
              datesEl.appendChild(b);
            });
          }
          textEl.innerHTML = highlightDatesHtml(data.text || '(sin texto extraíble)');
        })
        .catch(function () {
          title.textContent = 'Error';
          textEl.textContent = 'No se pudo consultar el documento.';
        });
    }
    function closeDocPreview() {
      document.getElementById('docPreviewModal').classList.remove('open');
    }
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') closeDocPreview();
    });
    </script>
    <?php
    require __DIR__ . '/includes/footer.php';
    exit;
}

// =========================================================================
// MODO TABLA GENERAL: control_fechas.php
// =========================================================================
$view = (string)($_GET['view'] ?? 'pending');
if (!in_array($view, $allowedViews, true)) {
    $view = 'pending';
}
$year = trim((string)($_GET['year'] ?? ''));
if ($year !== '' && !ctype_digit($year)) {
    $year = '';
}
$month = trim((string)($_GET['month'] ?? ''));
if ($month !== '' && (!ctype_digit($month) || (int)$month < 1 || (int)$month > 12)) {
    $month = '';
}
$statusFilter = trim((string)($_GET['status'] ?? ''));
if ($statusFilter !== '' && !array_key_exists($statusFilter, $stayOptions)) {
    $statusFilter = '';
}
$q = trim((string)($_GET['q'] ?? ''));
$qLow = norm_lower($q);
$sort = (string)($_GET['sort'] ?? 'priority');
if (!in_array($sort, $allowedSorts, true)) {
    $sort = 'priority';
}
$perPageRaw = (string)($_GET['per_page'] ?? '50');
if (!in_array($perPageRaw, ['50', '100', 'all'], true)) {
    $perPageRaw = '50';
}
$page = max(1, (int)($_GET['page'] ?? 1));

$yearsAvail = $pdo->query('SELECT DISTINCT year FROM episodes WHERE year IS NOT NULL ORDER BY year DESC')->fetchAll(PDO::FETCH_COLUMN);

$enriched = [];
foreach ($allAnalyzed as $epId => $ep) {
    $ctrl = $ep['_ctrl'];
    $matchView = match ($view) {
        'pending' => $ctrl['is_pending'],
        'no_formal_alta' => $ctrl['no_formal_alta'],
        'possible_dup' => $ctrl['has_possible_dup'],
        'missing_dates' => $ctrl['missing_any'],
        'date_mismatch' => $ctrl['date_mismatch'],
        'missing_doc_adm' => $ctrl['missing_doc_adm'],
        'missing_doc_alta' => $ctrl['missing_doc_alta'],
        'needs_review' => $ctrl['needs_review'],
        'complete' => $ctrl['is_complete'],
        default => true,
    };
    if (!$matchView) {
        continue;
    }
    if ($year !== '') {
        $yInt = (int)$year;
        $matchY = ((int)($ep['year'] ?? 0) === $yInt)
            || ((int)($ep['admission_year'] ?? 0) === $yInt)
            || ((int)($ep['discharge_year'] ?? 0) === $yInt);
        if (!$matchY) {
            continue;
        }
    }
    if ($month !== '') {
        $mInt = (int)$month;
        $matchM = ((int)($ep['month'] ?? 0) === $mInt)
            || ((int)($ep['admission_month'] ?? 0) === $mInt)
            || ((int)($ep['discharge_month'] ?? 0) === $mInt);
        if (!$matchM) {
            continue;
        }
    }
    if ($statusFilter !== '' && (string)$ep['stay_status'] !== $statusFilter) {
        continue;
    }
    if ($qLow !== '') {
        $hay = norm_lower(
            (string)$ep['canonical_name'] . ' '
            . (string)($ep['document_id'] ?? '') . ' '
            . (string)($ep['primary_diagnosis'] ?? '') . ' '
            . (string)($ep['folder_paths'] ?? '') . ' '
            . (string)($ep['review_reasons'] ?? '') . ' '
            . ($ctrl['adm_date'] ?? '') . ' '
            . format_date_es($ctrl['adm_date']) . ' '
            . ($ctrl['dis_date'] ?? '') . ' '
            . format_date_es($ctrl['dis_date']) . ' '
            . '#' . $epId
        );
        if (!str_contains($hay, $qLow)) {
            continue;
        }
    }
    $enriched[] = $ep;
}

usort($enriched, static function (array $a, array $b) use ($sort): int {
    $ca = $a['_ctrl'];
    $cb = $b['_ctrl'];
    $admA = $ca['adm_date'] ?? '';
    $admB = $cb['adm_date'] ?? '';
    $disA = $ca['dis_date'] ?? '';
    $disB = $cb['dis_date'] ?? '';
    $nameCmp = strcmp((string)$a['canonical_name'], (string)$b['canonical_name']);

    return match ($sort) {
        'adm_desc' => strcmp($admB, $admA) ?: $nameCmp,
        'adm_asc' => strcmp($admA === '' ? '9999-99-99' : $admA, $admB === '' ? '9999-99-99' : $admB) ?: $nameCmp,
        'dis_desc' => strcmp($disB, $disA) ?: $nameCmp,
        'dis_asc' => strcmp($disA === '' ? '9999-99-99' : $disA, $disB === '' ? '9999-99-99' : $disB) ?: $nameCmp,
        'los_desc' => (($cb['los_days'] ?? -1) <=> ($ca['los_days'] ?? -1)) ?: $nameCmp,
        'name_asc' => $nameCmp ?: strcmp($admB, $admA),
        default => ($ca['priority'] <=> $cb['priority'])
            ?: strcmp($disB ?: $admB, $disA ?: $admA)
            ?: $nameCmp,
    };
});

$viewLabels = [
    'pending' => 'Por controlar (alta / fechas / dif. / duplicados)',
    'no_formal_alta' => 'Sin Nota de Alta formal',
    'possible_dup' => 'Posible ingreso duplicado / relacionado',
    'missing_dates' => 'Falta fecha de Ingreso o Alta',
    'date_mismatch' => 'Discrepancia de fechas / nombre archivo',
    'missing_doc_adm' => 'Sin documento de Admisión',
    'missing_doc_alta' => 'Sin documento de Alta / Defunción',
    'needs_review' => 'Cola de Revisión Manual',
    'complete' => 'Completos (Ingreso, Alta formal y docs. OK)',
    'all' => 'Todos los episodios',
];

if (($_GET['export'] ?? '') === 'xlsx') {
    $headers = [
        'ID', 'Paciente', 'CI/HCL', 'Sexo', 'Edad', 'Sec.', 'Reingreso',
        'Fecha Ingreso', 'Fecha Alta / Egreso', 'Estancia (días)', 'Condición Egreso',
        'Nota Alta Formal', 'En Revisión', 'Posible Dup.', 'Dif. Nombre Arch.',
        'Docs Admisión', 'Docs Alta/Def.', 'Docs Evolución', 'Docs Indicaciones',
        '1er Doc.', 'Últ. Doc.', 'Alertas', 'Motivo Revisión', 'Diagnóstico Principal',
        'Carpetas Origen', 'Últ. Actualización',
    ];
    $rowsXlsx = [];
    foreach ($enriched as $r) {
        $c = $r['_ctrl'];
        $flagTxt = implode('; ', array_map(static fn(array $fl): string => $fl['label'], $c['flags']));
        $rowsXlsx[] = [
            (int)$r['id'],
            $r['canonical_name'],
            $r['document_id'] ?: '',
            $r['sex'],
            $r['age_at_admission'] !== null ? (int)$r['age_at_admission'] : '',
            (int)$r['episode_sequence'],
            !empty($r['is_readmission']) ? 'SI' : 'NO',
            $c['adm_date'] ?: 'FALTA',
            $c['dis_date'] ?: 'FALTA',
            $c['los_days'] !== null ? (int)$c['los_days'] : '',
            $stayOptions[$r['stay_status']] ?? $r['stay_status'],
            !empty($r['has_formal_alta']) ? 'SI' : 'NO',
            !empty($r['needs_review']) ? 'SI' : 'NO',
            $c['has_possible_dup'] ? 'SI' : 'NO',
            $c['has_fn_mismatch'] ? 'SI' : 'NO',
            (int)$c['n_adm'],
            (int)($c['n_alta'] + $c['n_def']),
            (int)$c['n_evo'],
            (int)$c['n_ind'],
            $c['min_doc_date'] ?: '',
            $c['max_doc_date'] ?: '',
            $flagTxt,
            $r['review_reasons'] ?: '',
            $r['primary_diagnosis'] ?: '',
            $r['folder_paths'] ?: '',
            $r['updated_at'] ?: '',
        ];
    }
    $banner = 'CONTROL DE INGRESO Y ALTA UCI — Vista: ' . ($viewLabels[$view] ?? $view) . ' (' . count($rowsXlsx) . ' registros)';
    XlsxWriter::download(
        'control_ingreso_alta_uci_' . $view . '.xlsx',
        $headers,
        $rowsXlsx,
        [8, 32, 13, 8, 7, 6, 10, 14, 15, 13, 16, 13, 11, 11, 13, 11, 11, 11, 12, 12, 12, 30, 34, 38, 34, 19],
        $banner
    );
}

$totalMatched = count($enriched);
$perPage = $perPageRaw === 'all' ? max(1, $totalMatched) : (int)$perPageRaw;
$totalPages = max(1, (int)ceil($totalMatched / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;
$pageRows = array_slice($enriched, $offset, $perPage);

$currentState = [
    'view' => $view,
    'year' => $year,
    'month' => $month,
    'status' => $statusFilter,
    'q' => $q,
    'sort' => $sort,
    'per_page' => $perPageRaw,
    'page' => $page,
    'ep' => '',
];

$kpiLink = static function (string $targetView) use ($currentState, $buildRedirect): string {
    $st = $currentState;
    $st['view'] = $targetView;
    $st['page'] = 1;
    return $buildRedirect($st);
};

$pageLink = static function (int $p) use ($currentState, $buildRedirect): string {
    $st = $currentState;
    $st['page'] = $p;
    return $buildRedirect($st);
};

$exportQuery = $currentState;
unset($exportQuery['page'], $exportQuery['ep']);
$exportQuery['export'] = 'xlsx';

$pageTitle = 'Control de Ingreso y Alta - UCI';
$wideContainer = true;
require __DIR__ . '/includes/header.php';
?>
<div class="page-head" style="margin-bottom:12px;">
  <div>
    <h1>Control de Ingreso y Alta <span class="badge badge-amber" style="vertical-align:middle;"><?= $totalMatched ?> mostrados</span></h1>
    <div class="sub">Controla cuándo ingresó y salió cada paciente, detecta fechas distintas en nombres de archivo e ingresos duplicados o solapados, y corrige, fusiona o verifica.</div>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap;">
    <a class="btn" href="mapa_ingresos.php">Mapa Visual (Repetidos)</a>
    <a class="btn btn-success" href="control_fechas.php?<?= h(http_build_query($exportQuery)) ?>">Exportar Excel (.xlsx)</a>
    <a class="btn btn-secondary" href="review.php">Cola de Revisión (<?= $counts['needs_review'] ?>)</a>
    <a class="btn btn-secondary" href="index.php">← Dashboard</a>
  </div>
</div>

<div class="cf-kpi-grid">
  <a class="cf-kpi<?= $view === 'pending' ? ' active' : '' ?>" href="<?= h($kpiLink('pending')) ?>">
    <div class="label">Por Controlar</div>
    <div class="val" style="color:var(--warning);"><?= $counts['pending'] ?></div>
    <div class="hint">Alta, fechas, dif. arch. o dup.</div>
  </a>
  <a class="cf-kpi<?= $view === 'no_formal_alta' ? ' active' : '' ?>" href="<?= h($kpiLink('no_formal_alta')) ?>">
    <div class="label">Sin Nota de Alta</div>
    <div class="val" style="color:var(--danger);"><?= $counts['no_formal_alta'] ?></div>
    <div class="hint">Reconstruidos / sin cierre formal</div>
  </a>
  <a class="cf-kpi<?= $view === 'possible_dup' ? ' active' : '' ?>" href="<?= h($kpiLink('possible_dup')) ?>">
    <div class="label">Posible Dup. / Rel.</div>
    <div class="val" style="color:#b45309;"><?= $counts['possible_dup'] ?></div>
    <div class="hint">Solapados, misma carpeta o archivo</div>
  </a>
  <a class="cf-kpi<?= $view === 'date_mismatch' ? ' active' : '' ?>" href="<?= h($kpiLink('date_mismatch')) ?>">
    <div class="label">Dif. Fechas / Arch.</div>
    <div class="val"><?= $counts['date_mismatch'] ?></div>
    <div class="hint">Docs., nombre archivo o estimada</div>
  </a>
  <a class="cf-kpi<?= $view === 'missing_doc_alta' ? ' active' : '' ?>" href="<?= h($kpiLink('missing_doc_alta')) ?>">
    <div class="label">Sin Doc. Alta / Def.</div>
    <div class="val"><?= $counts['missing_doc_alta'] ?></div>
    <div class="hint">Sin ALTA/DEF (Adm: <?= $counts['missing_doc_adm'] ?> sin doc)</div>
  </a>
  <a class="cf-kpi<?= $view === 'all' ? ' active' : '' ?>" href="<?= h($kpiLink('all')) ?>">
    <div class="label">Todos los Episodios</div>
    <div class="val"><?= $counts['total'] ?></div>
    <div class="hint"><?= $counts['complete'] ?> completos y OK</div>
  </a>
</div>

<div class="card filter-strip-card" style="margin-bottom:12px;">
  <form method="get" class="filter-row-compact" style="margin-top:0;">
    <div class="field" style="min-width:235px;">
      <label>Vista de control</label>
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
    <div class="field" style="min-width:120px;">
      <label>Mes (ing./alta)</label>
      <select name="month">
        <option value="">Todos</option>
        <?php for ($m = 1; $m <= 12; $m++): ?>
          <option value="<?= $m ?>" <?= (string)$month === (string)$m ? 'selected' : '' ?>><?= h(month_name_es($m)) ?></option>
        <?php endfor; ?>
      </select>
    </div>
    <div class="field" style="min-width:145px;">
      <label>Condición Egreso</label>
      <select name="status">
        <option value="">Todas</option>
        <?php foreach ($stayOptions as $sk => $sl): ?>
          <option value="<?= h($sk) ?>" <?= $statusFilter === $sk ? 'selected' : '' ?>><?= h($sl) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="field" style="min-width:200px;flex:1;">
      <label>Buscar paciente / CI / fecha / carpeta</label>
      <input type="text" name="q" value="<?= h($q) ?>" placeholder="ej. Puma, 20/11/2026, #579...">
    </div>
    <div class="field" style="min-width:155px;">
      <label>Ordenar por</label>
      <select name="sort">
        <option value="priority" <?= $sort === 'priority' ? 'selected' : '' ?>>Urgencia (pendientes 1°)</option>
        <option value="adm_desc" <?= $sort === 'adm_desc' ? 'selected' : '' ?>>Ingreso más reciente</option>
        <option value="adm_asc" <?= $sort === 'adm_asc' ? 'selected' : '' ?>>Ingreso más antiguo</option>
        <option value="dis_desc" <?= $sort === 'dis_desc' ? 'selected' : '' ?>>Alta más reciente</option>
        <option value="dis_asc" <?= $sort === 'dis_asc' ? 'selected' : '' ?>>Alta más antigua</option>
        <option value="los_desc" <?= $sort === 'los_desc' ? 'selected' : '' ?>>Mayor estancia</option>
        <option value="name_asc" <?= $sort === 'name_asc' ? 'selected' : '' ?>>Paciente A–Z</option>
      </select>
    </div>
    <div class="field" style="min-width:85px;">
      <label>Mostrar</label>
      <select name="per_page">
        <option value="50" <?= $perPageRaw === '50' ? 'selected' : '' ?>>50</option>
        <option value="100" <?= $perPageRaw === '100' ? 'selected' : '' ?>>100</option>
        <option value="all" <?= $perPageRaw === 'all' ? 'selected' : '' ?>>Todos</option>
      </select>
    </div>
    <button type="submit" class="btn btn-sm" style="height:33px;">Filtrar</button>
    <a href="control_fechas.php" class="btn btn-secondary btn-sm" style="height:33px;">Limpiar</a>
  </form>
  <div class="sub" style="margin-top:8px;font-size:0.8rem;">
    Vista actual: <strong><?= h($viewLabels[$view] ?? $view) ?></strong> ·
    Mostrando <?= $totalMatched > 0 ? ($offset + 1) . '–' . min($totalMatched, $offset + count($pageRows)) : '0' ?> de <?= $totalMatched ?> registros.
    Usa <strong>Controlar</strong> para abrir la vista completa con detección de episodios duplicados, lectura de documentos Word/PDF y fusión.
  </div>
</div>

<div class="card">
  <?php if (!$pageRows): ?>
    <p class="sub" style="margin:0;">
      No hay episodios que coincidan con este filtro.
      <?php if ($view !== 'all'): ?>
        <a href="<?= h($kpiLink('all')) ?>">Ver todos los episodios (<?= $counts['total'] ?>)</a>.
      <?php endif; ?>
    </p>
  <?php else: ?>
    <div class="table-wrap">
      <table class="table-compact cf-table" id="controlFechasTable">
        <thead>
          <tr>
            <th style="min-width:225px;">Paciente / Episodio</th>
            <th style="width:162px;">Fecha de Ingreso</th>
            <th style="width:162px;">Fecha de Alta / Egreso</th>
            <th style="width:70px;text-align:center;">Estancia</th>
            <th style="width:155px;">Condición Egreso</th>
            <th style="min-width:225px;">Respaldo / Alertas</th>
            <th style="width:162px;">Acciones</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($pageRows as $row):
              $epId = (int)$row['id'];
              $c = $row['_ctrl'];
              $formId = 'epForm-' . $epId;
              [$stLbl, $stCls] = stay_status_badge((string)$row['stay_status']);
              $admClass = 'cf-date-input' . ($c['missing_adm'] ? ' cf-input-missing' : ($c['adm_alert'] ? ' cf-input-warn' : ''));
              $disClass = 'cf-date-input' . (($c['missing_dis'] || $c['inverted']) ? ' cf-input-missing' : (($c['no_formal_alta'] || $c['dis_alert']) ? ' cf-input-warn' : ''));
          ?>
            <tr id="ep-<?= $epId ?>" data-ep-id="<?= $epId ?>">
              <td>
                <a href="patient_detail.php?id=<?= (int)$row['patient_id'] ?>"><strong><?= h($row['canonical_name']) ?></strong></a>
                <div class="cf-meta-note">
                  #<?= $epId ?> · Ing. #<?= (int)$row['episode_sequence'] ?>
                  <?php if ($row['document_id']): ?> · CI/HCL: <strong><?= h($row['document_id']) ?></strong><?php endif; ?>
                  <?php if ($row['age_at_admission'] !== null): ?> · <?= (int)$row['age_at_admission'] ?>a<?php endif; ?>
                  / <?= h($row['sex']) ?>
                </div>
                <div style="display:flex;flex-wrap:wrap;gap:4px;margin-top:4px;">
                  <?php if (!empty($row['is_readmission'])): ?><span class="badge badge-purple">Reingreso</span><?php endif; ?>
                  <?php foreach (array_slice($c['flags'], 0, 5) as $fl): ?>
                    <span class="badge <?= h($fl['class']) ?>"><?= h($fl['label']) ?></span>
                  <?php endforeach; ?>
                </div>
                <?php if ($c['has_possible_dup']): $firstPd = $c['possible_duplicates'][0]; ?>
                  <div class="cf-meta-note cf-meta-err" style="margin-top:4px;">
                    Rel. con <a href="control_fechas.php?ep=<?= (int)$firstPd['id'] ?>">#<?= (int)$firstPd['id'] ?></a> (<?= h(format_date_es($firstPd['admission_date'])) ?> → <?= h(format_date_es($firstPd['discharge_date'])) ?>)
                  </div>
                <?php endif; ?>
                <?php if (!empty($row['review_reasons'])): ?>
                  <div class="cf-meta-note cf-meta-warn" style="margin-top:3px;"><?= h($row['review_reasons']) ?></div>
                <?php endif; ?>
              </td>

              <td>
                <input type="date" name="admission_date" form="<?= $formId ?>" class="<?= $admClass ?>"
                       value="<?= h($c['adm_date'] ?? '') ?>" data-role="adm" data-ep="<?= $epId ?>">
                <div class="cf-meta-note">
                  <?php if ($c['adm_date']): ?>
                    Actual: <strong><?= h(format_date_es($c['adm_date'])) ?></strong>
                  <?php else: ?>
                    <span class="cf-meta-err">Sin fecha de ingreso</span>
                  <?php endif; ?>
                </div>
                <?php if ($c['adm_alert'] && !$c['missing_adm']): ?>
                  <div class="cf-meta-note cf-meta-warn"><?= h($c['adm_alert']) ?></div>
                <?php endif; ?>
              </td>

              <td>
                <input type="date" name="discharge_date" form="<?= $formId ?>" class="<?= $disClass ?>"
                       value="<?= h($c['dis_date'] ?? '') ?>" data-role="dis" data-ep="<?= $epId ?>">
                <div class="cf-meta-note">
                  <?php if ($c['dis_date']): ?>
                    Actual: <strong><?= h(format_date_es($c['dis_date'])) ?></strong>
                  <?php else: ?>
                    <span class="cf-meta-err">Sin fecha de alta/egreso</span>
                  <?php endif; ?>
                </div>
                <?php if ($c['dis_alert'] && !$c['missing_dis']): ?>
                  <div class="cf-meta-note <?= $c['inverted'] ? 'cf-meta-err' : 'cf-meta-warn' ?>"><?= h($c['dis_alert']) ?></div>
                <?php endif; ?>
              </td>

              <td class="cf-los-cell">
                <div class="cf-los-val" id="losVal-<?= $epId ?>">
                  <?= $c['los_days'] !== null ? (int)$c['los_days'] . 'd' : '—' ?>
                </div>
                <div class="cf-meta-note" id="losHint-<?= $epId ?>">
                  <?= $c['inverted'] ? '<span class="cf-meta-err">Inv.</span>' : ($c['adm_date'] && $c['dis_date'] ? 'auto' : 'pend.') ?>
                </div>
              </td>

              <td>
                <select name="stay_status" form="<?= $formId ?>" class="cf-status-sel" data-role="status" data-ep="<?= $epId ?>">
                  <?php foreach ($stayOptions as $sk => $sl): ?>
                    <option value="<?= h($sk) ?>" <?= (string)$row['stay_status'] === $sk ? 'selected' : '' ?>><?= h($sl) ?></option>
                  <?php endforeach; ?>
                </select>
                <div style="margin-top:4px;">
                  <span class="badge <?= h($stCls) ?>"><?= h($stLbl) ?></span>
                  <span class="cf-meta-note<?= $c['no_formal_alta'] ? ' cf-meta-warn' : '' ?>" style="display:block;">
                    <?= $c['no_formal_alta'] ? 'Sin cierre formal' : 'Alta formal OK' ?>
                  </span>
                </div>
              </td>

              <td>
                <div class="cf-doc-grid">
                  <span class="cf-doc-chip <?= $c['n_adm'] > 0 ? 'is-ok' : 'is-missing' ?>">Adm: <?= $c['n_adm'] ?></span>
                  <span class="cf-doc-chip <?= ($c['n_alta'] + $c['n_def']) > 0 ? 'is-ok' : 'is-missing' ?>">Alta/Def: <?= $c['n_alta'] + $c['n_def'] ?></span>
                  <span class="cf-doc-chip">Evo: <?= $c['n_evo'] ?></span>
                  <span class="cf-doc-chip">Ind: <?= $c['n_ind'] ?></span>
                </div>
                <div class="cf-meta-note">
                  Docs.: <strong><?= h(format_date_es($c['min_doc_date'])) ?></strong> → <strong><?= h(format_date_es($c['max_doc_date'])) ?></strong>
                </div>
                <?php if ($c['has_fn_mismatch']): $fm0 = $c['fn_date_mismatches'][0]; ?>
                  <div class="cf-meta-note cf-meta-warn">
                    Arch.: <?= h(format_date_es($fm0['fn_date'])) ?> ≠ BD <?= h(format_date_es($fm0['doc_date'] ?? $c['adm_date'])) ?>
                  </div>
                <?php endif; ?>
              </td>

              <td>
                <form id="<?= $formId ?>" method="post">
                  <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                  <input type="hidden" name="episode_id" value="<?= $epId ?>">
                  <input type="hidden" name="back_view" value="<?= h($view) ?>">
                  <input type="hidden" name="back_year" value="<?= h($year) ?>">
                  <input type="hidden" name="back_month" value="<?= h($month) ?>">
                  <input type="hidden" name="back_status" value="<?= h($statusFilter) ?>">
                  <input type="hidden" name="back_q" value="<?= h($q) ?>">
                  <input type="hidden" name="back_sort" value="<?= h($sort) ?>">
                  <input type="hidden" name="back_per_page" value="<?= h($perPageRaw) ?>">
                  <input type="hidden" name="back_page" value="<?= (int)$page ?>">
                  <input type="hidden" name="back_ep" value="">
                  <div class="cf-actions">
                    <a class="btn btn-sm" style="justify-content:center;" href="control_fechas.php?ep=<?= $epId ?>">Controlar / Ver docs.</a>
                    <div class="cf-actions-row">
                      <button type="submit" name="action" value="save_dates" class="btn btn-secondary btn-sm" style="flex:1;justify-content:center;padding:4px 6px;font-size:0.76rem;">Guardar</button>
                      <?php if ($c['needs_review']): ?>
                        <button type="submit" name="action" value="save_and_verify" class="btn btn-success btn-sm" style="flex:1;justify-content:center;padding:4px 6px;font-size:0.76rem;">Guardar+OK</button>
                      <?php else: ?>
                        <a class="btn btn-secondary btn-sm" style="flex:1;justify-content:center;padding:4px 6px;font-size:0.76rem;" href="episode_edit.php?id=<?= $epId ?>&return=control_fechas.php">Ficha</a>
                      <?php endif; ?>
                    </div>
                  </div>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <?php if ($totalPages > 1): ?>
      <div class="cf-pager">
        <div class="sub">Página <strong><?= $page ?></strong> de <strong><?= $totalPages ?></strong> (<?= $totalMatched ?> registros)</div>
        <div style="display:flex;gap:6px;flex-wrap:wrap;">
          <?php if ($page > 1): ?>
            <a class="btn btn-secondary btn-sm" href="<?= h($pageLink(1)) ?>">« Primera</a>
            <a class="btn btn-secondary btn-sm" href="<?= h($pageLink($page - 1)) ?>">‹ Anterior</a>
          <?php endif; ?>
          <?php if ($page < $totalPages): ?>
            <a class="btn btn-secondary btn-sm" href="<?= h($pageLink($page + 1)) ?>">Siguiente ›</a>
            <a class="btn btn-secondary btn-sm" href="<?= h($pageLink($totalPages)) ?>">Última »</a>
          <?php endif; ?>
        </div>
      </div>
    <?php endif; ?>
  <?php endif; ?>
</div>

<script>
function recalcRowLos(epId) {
  var admIn = document.querySelector('input[data-role="adm"][data-ep="' + epId + '"]');
  var disIn = document.querySelector('input[data-role="dis"][data-ep="' + epId + '"]');
  var losEl = document.getElementById('losVal-' + epId);
  var hintEl = document.getElementById('losHint-' + epId);
  var tr = document.querySelector('tr[data-ep-id="' + epId + '"]');
  if (tr) tr.classList.add('cf-row-dirty');
  if (!admIn || !disIn || !losEl || !hintEl) return;

  var adm = admIn.value;
  var dis = disIn.value;
  admIn.classList.toggle('cf-input-missing', !adm);
  disIn.classList.toggle('cf-input-missing', !dis);

  if (adm && dis) {
    var d1 = new Date(adm + 'T00:00:00');
    var d2 = new Date(dis + 'T00:00:00');
    var diffDays = Math.round((d2 - d1) / 86400000);
    if (diffDays < 0) {
      losEl.textContent = 'ERR';
      hintEl.innerHTML = '<span class="cf-meta-err">Alta &lt; Ing.</span>';
      disIn.classList.add('cf-input-missing');
    } else {
      losEl.textContent = Math.max(1, diffDays) + 'd';
      hintEl.textContent = 'sin guardar';
    }
  } else {
    losEl.textContent = '—';
    hintEl.textContent = 'pend.';
  }
}

document.addEventListener('change', function (evt) {
  var el = evt.target;
  if (!el || !el.dataset || !el.dataset.ep) return;
  var epId = el.dataset.ep;
  if (el.dataset.role === 'adm' || el.dataset.role === 'dis') {
    recalcRowLos(epId);
  } else if (el.dataset.role === 'status') {
    var tr = document.querySelector('tr[data-ep-id="' + epId + '"]');
    if (tr) tr.classList.add('cf-row-dirty');
  }
});

if (window.location.hash && window.location.hash.indexOf('#ep-') === 0) {
  var targetRow = document.querySelector(window.location.hash);
  if (targetRow) {
    targetRow.classList.add('cf-row-focused');
  }
}
</script>
<?php require __DIR__ . '/includes/footer.php'; ?>
