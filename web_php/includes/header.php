<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../lib/Helpers.php';

$cfg = get_app_config();
$user = current_user();
$curPage = basename($_SERVER['PHP_SELF']);
$reviewCount = 0;
$datePendingCount = 0;
if ($user) {
    try {
        $hdrDb = get_db();
        $reviewCount = (int)$hdrDb->query('SELECT COUNT(*) FROM episodes WHERE needs_review = 1')->fetchColumn();
        $datePendingSql = db_driver() === 'sqlite'
            ? "SELECT COUNT(*) FROM episodes WHERE has_formal_alta = 0 OR admission_date IS NULL OR admission_date = '' OR discharge_date IS NULL OR discharge_date = ''"
            : "SELECT COUNT(*) FROM episodes WHERE has_formal_alta = 0 OR admission_date IS NULL OR discharge_date IS NULL";
        $datePendingCount = (int)$hdrDb->query($datePendingSql)->fetchColumn();
    } catch (Throwable $e) {
        $reviewCount = 0;
        $datePendingCount = 0;
    }
}
$initialDark = (($_COOKIE['uci_theme'] ?? '') === 'dark');
$cssVer = @filemtime(__DIR__ . '/../assets/app.css') ?: '20261210';
?>
<!DOCTYPE html>
<html lang="es"<?= $initialDark ? ' data-theme="dark"' : '' ?>>
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= h($pageTitle ?? $cfg['app_name']) ?></title>
  <link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Crect width='32' height='32' rx='6' fill='%231d4ed8'/%3E%3Cpath d='M16 7v18M7 16h18' stroke='%23fff' stroke-width='4' stroke-linecap='round'/%3E%3C/svg%3E">
  <script>
    (function () {
      try {
        var saved = localStorage.getItem('uci_theme');
        if (!saved) {
          var m = document.cookie.match(/(?:^|;\s*)uci_theme=(dark|light)/);
          if (m) saved = m[1];
        }
        if (saved === 'dark') {
          document.documentElement.setAttribute('data-theme', 'dark');
        } else if (saved === 'light') {
          document.documentElement.removeAttribute('data-theme');
        }
      } catch (e) {}
    })();
  </script>
  <link rel="stylesheet" href="assets/app.css?v=<?= h((string)$cssVer) ?>">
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
    <a href="control_fechas.php" class="<?= in_array($curPage, ['control_fechas.php', 'mapa_ingresos.php'], true) ? 'active' : '' ?>">
      Ingreso / Alta<?php if ($datePendingCount > 0): ?><span class="nav-pill nav-pill-amber"><?= $datePendingCount ?></span><?php endif; ?>
    </a>
    <a href="review.php" class="<?= in_array($curPage, ['review.php', 'episode_edit.php'], true) ? 'active' : '' ?>">
      Revisión<?php if ($reviewCount > 0): ?><span class="nav-pill"><?= $reviewCount ?></span><?php endif; ?>
    </a>
    <a href="keywords.php" class="<?= $curPage === 'keywords.php' ? 'active' : '' ?>">Palabras Clave</a>
    <button type="button" class="theme-btn" id="themeToggleBtn" onclick="window.toggleUciTheme()"><?= $initialDark ? '☀️ Modo Día' : '🌙 Modo Noche' ?></button>
    <a href="logout.php">Salir (<?= h($user['username']) ?>)</a>
  </nav>
</header>
<?php endif; ?>
<script>
window.syncThemeBtn = function () {
  var btn = document.getElementById('themeToggleBtn');
  if (!btn) return;
  var isDark = document.documentElement.getAttribute('data-theme') === 'dark';
  btn.textContent = isDark ? '☀️ Modo Día' : '🌙 Modo Noche';
};
window.toggleUciTheme = function () {
  var isDark = document.documentElement.getAttribute('data-theme') === 'dark';
  var next = isDark ? 'light' : 'dark';
  if (next === 'dark') {
    document.documentElement.setAttribute('data-theme', 'dark');
  } else {
    document.documentElement.removeAttribute('data-theme');
  }
  try { localStorage.setItem('uci_theme', next); } catch (e) {}
  try { document.cookie = 'uci_theme=' + next + ';path=/;max-age=31536000;SameSite=Lax'; } catch (e) {}
  window.syncThemeBtn();
  try {
    if (typeof window.onUciThemeChange === 'function') window.onUciThemeChange(next);
  } catch (e) {}
};
window.syncThemeBtn();
document.addEventListener('DOMContentLoaded', window.syncThemeBtn);
</script>
<main class="container<?= !empty($wideContainer) ? ' container-wide' : '' ?>">
<?php foreach (consume_flashes() as $fl): ?>
  <div class="alert alert-<?= $fl['type'] === 'error' ? 'error' : ($fl['type'] === 'info' ? 'info' : 'success') ?>">
    <?= h($fl['message']) ?>
  </div>
<?php endforeach; ?>
