<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/lib/Helpers.php';

require_login();
$pdo = get_db();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'approve') {
    verify_csrf();
    $epId = (int)($_POST['episode_id'] ?? 0);
    $pdo->prepare("UPDATE episodes SET needs_review = 0, review_reasons = '' WHERE id = ?")->execute([$epId]);
    set_flash('success', 'Episodio marcado como verificado.');
    header('Location: review.php');
    exit;
}

$rows = $pdo->query("
    SELECT e.*, p.canonical_name
    FROM episodes e
    JOIN patients p ON p.id = e.patient_id
    WHERE e.needs_review = 1
    ORDER BY e.year DESC, e.month DESC, p.canonical_name ASC
")->fetchAll();

$pageTitle = 'Cola de Revisión Manual - UCI';
require __DIR__ . '/includes/header.php';
?>
<div class="page-head">
  <div>
    <h1>Cola de Revisión Manual (<?= count($rows) ?>)</h1>
    <div class="sub">Casos donde faltó la Nota de Alta formal, faltó alguna fecha o hubo ambigüedad para verificar con un clic.</div>
  </div>
  <a href="control_fechas.php" class="btn">Control Ingreso / Alta →</a>
</div>

<div class="card">
  <?php if (!$rows): ?>
    <p class="sub">¡Todo verificado! No quedan episodios pendientes de revisión.</p>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Paciente</th>
            <th>Año / Mes</th>
            <th>Ingreso</th>
            <th>Alta / Egreso</th>
            <th>Estancia</th>
            <th>Estado</th>
            <th>Motivo de Revisión</th>
            <th>Acciones</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($rows as $r):
              [$stLbl, $stCls] = stay_status_badge($r['stay_status']);
              $epLos = compute_episode_los_days($r['admission_date'] ?? null, $r['discharge_date'] ?? null, $r['los_days'] ?? null);
              $noFormalAlta = empty($r['has_formal_alta']) || $r['stay_status'] === 'SIN_NOTA_ALTA';
          ?>
            <tr>
              <td><a href="patient_detail.php?id=<?= (int)$r['patient_id'] ?>"><strong><?= h($r['canonical_name']) ?></strong></a></td>
              <td><?= (int)$r['year'] ?> / <?= h(month_name_es((int)$r['month'])) ?></td>
              <td style="white-space:nowrap;">
                <?php if (!empty($r['admission_date'])): ?>
                  <strong><?= h(format_date_es($r['admission_date'])) ?></strong>
                <?php else: ?>
                  <span class="badge badge-red">Falta</span>
                <?php endif; ?>
              </td>
              <td style="white-space:nowrap;">
                <?php if (!empty($r['discharge_date'])): ?>
                  <strong><?= h(format_date_es($r['discharge_date'])) ?></strong>
                <?php else: ?>
                  <span class="badge badge-red">Falta</span>
                <?php endif; ?>
                <?php if ($noFormalAlta): ?>
                  <div class="sub" style="font-size:0.74rem;color:var(--warning);font-weight:600;">Sin nota alta</div>
                <?php endif; ?>
              </td>
              <td style="white-space:nowrap;"><?= $epLos !== null ? $epLos . 'd' : '—' ?></td>
              <td><span class="badge <?= h($stCls) ?>"><?= h($stLbl) ?></span></td>
              <td><?= h($r['review_reasons']) ?></td>
              <td style="white-space:nowrap;">
                <a class="btn btn-sm" href="control_fechas.php?ep=<?= (int)$r['id'] ?>">Controlar</a>
                <a class="btn btn-secondary btn-sm" href="episode_edit.php?id=<?= (int)$r['id'] ?>&return=review.php">Editar</a>
                <form method="post" style="display:inline;">
                  <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                  <input type="hidden" name="action" value="approve">
                  <input type="hidden" name="episode_id" value="<?= (int)$r['id'] ?>">
                  <button type="submit" class="btn btn-secondary btn-sm">Aprobar</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
