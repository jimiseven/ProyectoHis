<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../lib/Helpers.php';

$cfg = get_app_config();
$user = current_user();
$curPage = basename($_SERVER['PHP_SELF']);
$reviewCount = 0;
if ($user) {
    try {
        $reviewCount = (int)get_db()->query('SELECT COUNT(*) FROM episodes WHERE needs_review = 1')->fetchColumn();
    } catch (Throwable $e) {
        $reviewCount = 0;
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= h($pageTitle ?? $cfg['app_name']) ?></title>
  <link rel="stylesheet" href="assets/app.css">
  <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
</head>
<body>
<?php if ($user): ?>
<header class="topbar">
  <a class="brand" href="index.php">UCI Estadísticas &amp; Reingresos</a>
  <nav class="nav">
    <a href="index.php" class="<?= $curPage === 'index.php' ? 'active' : '' ?>">Dashboard</a>
    <a href="patients.php" class="<?= in_array($curPage, ['patients.php', 'patient_detail.php'], true) ? 'active' : '' ?>">Pacientes &amp; Reingresos</a>
    <a href="import.php" class="<?= $curPage === 'import.php' ? 'active' : '' ?>">Subir / Importar</a>
    <a href="review.php" class="<?= in_array($curPage, ['review.php', 'episode_edit.php'], true) ? 'active' : '' ?>">
      Revisión<?php if ($reviewCount > 0): ?><span class="nav-pill"><?= $reviewCount ?></span><?php endif; ?>
    </a>
    <a href="keywords.php" class="<?= $curPage === 'keywords.php' ? 'active' : '' ?>">Palabras Clave</a>
    <a href="logout.php">Salir (<?= h($user['username']) ?>)</a>
  </nav>
</header>
<?php endif; ?>
<main class="container">
<?php foreach (consume_flashes() as $fl): ?>
  <div class="alert alert-<?= $fl['type'] === 'error' ? 'error' : ($fl['type'] === 'info' ? 'info' : 'success') ?>">
    <?= h($fl['message']) ?>
  </div>
<?php endforeach; ?>
