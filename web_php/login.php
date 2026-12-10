<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/lib/Helpers.php';

if (current_user()) {
    header('Location: index.php');
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    $pdo = get_db();
    $st = $pdo->prepare('SELECT * FROM users WHERE username = ? LIMIT 1');
    $st->execute([$username]);
    $u = $st->fetch();

    if ($u && password_verify($password, $u['password_hash'])) {
        session_regenerate_id(true);
        $_SESSION['uci_user'] = [
            'id' => $u['id'],
            'username' => $u['username'],
            'full_name' => $u['full_name'],
            'role' => $u['role'],
        ];
        header('Location: index.php');
        exit;
    }
    $error = 'Usuario o contraseña incorrectos.';
}

$pageTitle = 'Iniciar Sesión - UCI';
require __DIR__ . '/includes/header.php';
?>
<div class="login-box card">
  <h1 style="margin-top:0;font-size:1.3rem;">Acceso al Sistema UCI</h1>
  <p class="sub">Estadísticas clínicas, reingresos y gestión de expedientes.</p>
  <?php if ($error): ?>
    <div class="alert alert-error"><?= h($error) ?></div>
  <?php endif; ?>
  <form method="post">
    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
    <div class="field" style="margin-bottom:12px;">
      <label for="username">Usuario</label>
      <input type="text" id="username" name="username" required autofocus value="<?= h($_POST['username'] ?? 'admin') ?>">
    </div>
    <div class="field" style="margin-bottom:16px;">
      <label for="password">Contraseña</label>
      <input type="password" id="password" name="password" required>
    </div>
    <button type="submit" class="btn" style="width:100%;justify-content:center;">Ingresar</button>
  </form>
  <p class="sub" style="margin-top:14px;">Acceso inicial por defecto: <code>admin</code> / <code>uci2026</code></p>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
