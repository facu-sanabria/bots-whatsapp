<?php
/**
 * Panel de administración del negocio. ÚNICO panel y ÚNICA contraseña:
 * quien entra gestiona todos los recursos, eligiéndolos en la barra de arriba.
 * La contraseña se valida contra ADMIN_PASSWORD_HASH (includes/secrets.php).
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/panel_render.php';

iniciarSesion();

$flash = null;
$errorMsg = null;

/* ============================================================
 * Manejo de acciones POST
 * ============================================================ */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = $_POST['accion'] ?? '';

    if ($accion === 'login') {
        $login = loginAdmin((string) ($_POST['password'] ?? ''));
        if ($login['ok']) {
            header('Location: admin.php');
            exit;
        }
        // El mensaje no distingue "contraseña incorrecta" de "usuario que no
        // existe" —hay un solo usuario— pero sí avisa del bloqueo, porque si
        // no el dueño que se equivocó cinco veces cree que se rompió el panel.
        $errorMsg = $login['espera'] > 0
            ? 'Demasiados intentos fallidos. Probá de nuevo en ' . $login['espera'] . ' minuto' . ($login['espera'] === 1 ? '' : 's') . '.'
            : 'Contraseña incorrecta.';
    }
    elseif ($accion === 'logout') {
        cerrarSesion();
        header('Location: admin.php');
        exit;
    }
    else {
        requerirAdmin();
        if (!verificarCsrf($_POST['csrf'] ?? null)) {
            $errorMsg = 'Token de seguridad inválido. Recargá la página.';
        } else {
            $target = (int) ($_POST['recurso_target'] ?? 0);
            if (!getRecurso($target)) {
                $errorMsg = ucfirst(etiqueta('recurso')) . ' inválida.';
            } else {
                $res = procesarPostPanel($target, $accion, $_POST);
                $flash = $res['flash'];
                $errorMsg = $res['error'];
            }
        }
    }

    // Patrón PRG para acciones de la grilla.
    if (in_array($accion, ['bloquear_horario', 'desbloquear_horario', 'desbloquear_dia', 'cancelar_reserva', 'reserva_manual', 'cancelar_busqueda'], true)
        && empty($errorMsg) && isset($_POST['volver'])) {
        $_SESSION['flash'] = $flash;
        header('Location: ' . $_POST['volver']);
        exit;
    }
}

if (!empty($_SESSION['flash'])) {
    $flash = $_SESSION['flash'];
    unset($_SESSION['flash']);
}

$negocio  = (string) cfg('identidad.nombre', 'Reservas');
$brandCss = brandingCss();

/* ============================================================
 * Vista de LOGIN
 * ============================================================ */
if (!esAdmin()):
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Panel · <?= e($negocio) ?></title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="assets/css/styles.css">
  <style><?= $brandCss ?></style>
</head>
<body class="login-body">
  <div class="login-box card">
    <?= marcaHtml('login-logo') ?>
    <h1>Panel de administración</h1>
    <p class="muted"><?= e($negocio) ?></p>

    <?php if ($errorMsg): ?><div class="alert alert-error"><?= e($errorMsg) ?></div><?php endif; ?>

    <form method="post" class="form">
      <input type="hidden" name="accion" value="login">
      <div class="field">
        <label for="password">Contraseña</label>
        <input type="password" id="password" name="password" required autocomplete="current-password" autofocus>
      </div>
      <button type="submit" class="btn btn-primary btn-block">Ingresar</button>
    </form>
    <p class="login-foot"><a href="index.php">← Volver al sitio</a></p>
  </div>
</body>
</html>
<?php
    exit;
endif;

/* ============================================================
 * Panel autenticado
 * ============================================================ */
$recursos = getRecursos();

$selected   = (int) ($_GET['recurso'] ?? ($recursos[0]['id'] ?? 0));
$recursoSel = getRecurso($selected);
if (!$recursoSel && !empty($recursos)) {
    $selected   = (int) $recursos[0]['id'];
    $recursoSel = getRecurso($selected);
}

$tab    = $_GET['tab'] ?? 'semana';
$offset = (int) ($_GET['w'] ?? 0);
$csrf   = csrfToken();

$qs     = '&recurso=' . $selected;
$hidden = '<input type="hidden" name="recurso_target" value="' . (int) $selected . '">';
$ctx    = ['base' => 'admin.php', 'hidden' => $hidden, 'qs' => $qs, 'sel' => $selected];
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Panel · <?= e($negocio) ?></title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="assets/css/styles.css">
  <style><?= $brandCss ?></style>
</head>
<body class="admin-body">

<header class="admin-header">
  <div class="container header-inner">
    <div class="brand">
      <?= marcaHtml('brand-logo small') ?>
      <div>
        <strong><?= e($negocio) ?></strong>
        <span class="muted block">Panel de administración</span>
      </div>
    </div>
    <form method="post" class="logout-form">
      <input type="hidden" name="accion" value="logout">
      <button type="submit" class="btn btn-ghost btn-sm">Cerrar sesión</button>
    </form>
  </div>
</header>

<main class="container admin-main">

  <?php if ($flash): ?><div class="alert alert-ok"><?= e($flash) ?></div><?php endif; ?>
  <?php if ($errorMsg): ?><div class="alert alert-error"><?= e($errorMsg) ?></div><?php endif; ?>

  <!-- Barra de recursos -->
  <div class="recurso-bar">
    <?php foreach ($recursos as $r): ?>
      <a href="?recurso=<?= (int) $r['id'] ?>&tab=<?= e($tab) ?>" class="<?= $selected === (int) $r['id'] ? 'active' : '' ?>"><?= e($r['nombre']) ?></a>
    <?php endforeach; ?>
  </div>

  <?php if (!$recursoSel): ?>
    <section class="card"><p class="muted">No hay <?= e(etiqueta('recurso', true)) ?> cargadas.</p></section>
  <?php else: ?>

  <h2 style="color:var(--brand);margin-bottom:4px;">Gestionando: <?= e($recursoSel['nombre']) ?></h2>

  <nav class="tabs">
    <a class="tab <?= $tab === 'semana' ? 'active' : '' ?>" href="?recurso=<?= $selected ?>&tab=semana">Vista semanal</a>
    <a class="tab <?= $tab === 'buscar' ? 'active' : '' ?>" href="?recurso=<?= $selected ?>&tab=buscar">Buscar <?= e(etiqueta('reserva', true)) ?></a>
    <a class="tab <?= $tab === 'bloqueos' ? 'active' : '' ?>" href="?recurso=<?= $selected ?>&tab=bloqueos">Bloqueos</a>
    <a class="tab <?= $tab === 'config' ? 'active' : '' ?>" href="?recurso=<?= $selected ?>&tab=config">Configuración</a>
    <a class="tab <?= $tab === 'estadisticas' ? 'active' : '' ?>" href="?recurso=<?= $selected ?>&tab=estadisticas">Estadísticas</a>
    <a class="tab <?= $tab === 'historial' ? 'active' : '' ?>" href="?recurso=<?= $selected ?>&tab=historial">Historial</a>
  </nav>

  <?php
    switch ($tab) {
        case 'buscar':       renderBuscador($csrf, $ctx); break;
        case 'bloqueos':     renderBloqueos($selected, $csrf, $ctx); break;
        case 'config':       renderConfig($selected, $csrf, $ctx); break;
        case 'estadisticas': renderEstadisticas($selected, $recursoSel['nombre']); break;
        case 'historial':    renderHistorial($selected); break;
        default:             renderSemana($selected, $offset, $csrf, $ctx);
    }
  ?>

  <?php endif; ?>

</main>

<div class="toast" id="toast" hidden></div>
<script>
  window.PANEL_CSRF = <?= json_encode($csrf) ?>;
  window.PANEL_HIDDEN = <?= json_encode($hidden) ?>;
</script>
<script src="assets/js/admin.js"></script>
</body>
</html>
