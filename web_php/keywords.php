<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/lib/Helpers.php';
require_once __DIR__ . '/lib/Importer.php';

require_login();
$pdo = get_db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    if ($action === 'save_rule') {
        $id = !empty($_POST['id']) ? (int)$_POST['id'] : 0;
        $name = clip_str((string)$_POST['category_name'], 120) ?? '';
        $isCardiac = !empty($_POST['is_cardiac_surgery']) ? 1 : 0;
        $color = clip_str((string)($_POST['color'] ?? '#2563eb'), 20) ?? '#2563eb';
        $kws = trim((string)$_POST['keywords_text']);
        if ($name === '' || $kws === '') {
            set_flash('error', 'El nombre de la categoría y las palabras clave son obligatorios.');
            header('Location: keywords.php');
            exit;
        }
        $dup = $pdo->prepare('SELECT id FROM keyword_rules WHERE category_name = ? AND id <> ? LIMIT 1');
        $dup->execute([$name, $id]);
        if ($dup->fetch()) {
            set_flash('error', "Ya existe una categoría llamada \"$name\".");
            header('Location: keywords.php');
            exit;
        }
        if ($id > 0) {
            $pdo->prepare('UPDATE keyword_rules SET category_name=?, is_cardiac_surgery=?, color=?, keywords_text=? WHERE id=?')
                ->execute([$name, $isCardiac, $color, $kws, $id]);
        } else {
            $pdo->prepare('INSERT INTO keyword_rules (category_name, is_cardiac_surgery, color, keywords_text) VALUES (?, ?, ?, ?)')
                ->execute([$name, $isCardiac, $color, $kws]);
        }
        $n = Importer::reclassifyAllEpisodes($pdo);
        set_flash('success', "Regla guardada y $n episodios reclasificados.");
        header('Location: keywords.php');
        exit;
    }
    if ($action === 'reclassify') {
        $n = Importer::reclassifyAllEpisodes($pdo);
        set_flash('success', "Se reclasificaron $n episodios con las palabras clave actuales.");
        header('Location: keywords.php');
        exit;
    }
}

$rules = $pdo->query('SELECT * FROM keyword_rules ORDER BY is_cardiac_surgery DESC, category_name ASC')->fetchAll();

$pageTitle = 'Palabras Clave y Categorías - UCI';
require __DIR__ . '/includes/header.php';
?>
<div class="page-head">
  <div>
    <h1>Diccionario de Palabras Clave y Categorías</h1>
    <div class="sub">Define las palabras clave que ordenan automáticamente los diagnósticos y activan filtros como Cirugía Cardíaca.</div>
  </div>
  <form method="post">
    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
    <input type="hidden" name="action" value="reclassify">
    <button type="submit" class="btn btn-success">Re-clasificar toda la base</button>
  </form>
</div>

<div class="card">
  <h3>Agregar Nueva Categoría</h3>
  <form method="post" class="filters">
    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
    <input type="hidden" name="action" value="save_rule">
    <div class="field" style="min-width:220px;">
      <label>Nombre Categoría</label>
      <input type="text" name="category_name" required placeholder="ej. Toxicología">
    </div>
    <div class="field" style="min-width:420px;flex:1;">
      <label>Palabras clave (separadas por coma)</label>
      <input type="text" name="keywords_text" required placeholder="ej. intoxicacion, organofosforado, sobredosis">
    </div>
    <label style="padding:8px 4px;font-weight:600;font-size:0.86rem;">
      <input type="checkbox" name="is_cardiac_surgery" value="1"> Marca Cirugía Cardíaca
    </label>
    <button type="submit" class="btn">Agregar Categoría</button>
  </form>
</div>

<?php foreach ($rules as $r): ?>
<div class="card">
  <form method="post">
    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
    <input type="hidden" name="action" value="save_rule">
    <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
    <div style="display:flex;gap:12px;align-items:center;flex-wrap:wrap;margin-bottom:8px;">
      <input type="text" name="category_name" value="<?= h($r['category_name']) ?>" style="font-weight:700;min-width:240px;" required>
      <input type="text" name="color" value="<?= h($r['color']) ?>" style="width:90px;">
      <label style="font-size:0.86rem;font-weight:600;">
        <input type="checkbox" name="is_cardiac_surgery" value="1" <?= $r['is_cardiac_surgery'] ? 'checked' : '' ?>> Es Cirugía Cardíaca
      </label>
      <button type="submit" class="btn btn-secondary btn-sm">Guardar y Re-clasificar</button>
    </div>
    <textarea name="keywords_text" rows="2"><?= h($r['keywords_text']) ?></textarea>
  </form>
</div>
<?php endforeach; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
