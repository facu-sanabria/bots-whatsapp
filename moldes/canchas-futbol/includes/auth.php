<?php
/**
 * Sesión y autenticación del panel de administración.
 *
 * Hay UN solo panel con UNA sola contraseña, compartida por todo el negocio.
 * La contraseña no vive acá: en `includes/secrets.php` (no versionado) se
 * guarda `ADMIN_PASSWORD_HASH`, el hash bcrypt. Ver `secrets.example.php`.
 */

require_once __DIR__ . '/motor.php';

function iniciarSesion(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
}

/* --------------------------------------------------------------------------
 * Freno a los intentos de login
 *
 * La contraseña del panel la tipea el dueño de la cancha, así que es corta y
 * memorable a propósito. Eso solo es defendible si probar contraseñas a mano
 * no rinde: sin freno, el nombre del negocio está en Google Maps y la URL del
 * panel es siempre /admin.php.
 *
 * El contador va por IP y en la base, no en la sesión: una sesión la descarta
 * el atacante borrando la cookie.
 * ------------------------------------------------------------------------ */

const LOGIN_MAX_INTENTOS = 5;
const LOGIN_ESPERA_MIN   = 15;

/** Minutos que faltan para poder volver a probar. 0 = puede intentar. */
function loginEsperaRestante(string $ip): int
{
    $st = getDB()->prepare(
        'SELECT intentos, TIMESTAMPDIFF(MINUTE, ultimo, NOW()) AS pasados
         FROM admin_intentos WHERE ip = :ip'
    );
    $st->execute([':ip' => $ip]);
    $fila = $st->fetch();
    if (!$fila) return 0;

    if ((int) $fila['pasados'] >= LOGIN_ESPERA_MIN) return 0;   // la ventana venció
    if ((int) $fila['intentos'] < LOGIN_MAX_INTENTOS) return 0;

    return max(1, LOGIN_ESPERA_MIN - (int) $fila['pasados']);
}

/** Suma un intento fallido. Si la ventana venció, arranca de cero. */
function loginRegistrarFallo(string $ip): void
{
    getDB()->prepare(
        'INSERT INTO admin_intentos (ip, intentos) VALUES (:ip, 1)
         ON DUPLICATE KEY UPDATE
            intentos = IF(TIMESTAMPDIFF(MINUTE, ultimo, NOW()) >= ' . LOGIN_ESPERA_MIN . ', 1, intentos + 1),
            ultimo   = NOW()'
    )->execute([':ip' => $ip]);
}

function loginLimpiarIntentos(string $ip): void
{
    getDB()->prepare('DELETE FROM admin_intentos WHERE ip = :ip')->execute([':ip' => $ip]);
}

/** La IP de quien está intentando entrar. */
function loginIp(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? 'desconocida'), 0, 45);
}

/**
 * Verifica la contraseña del panel contra el hash de secrets.php.
 * Devuelve ['ok'=>bool, 'espera'=>int] — 'espera' son los minutos que faltan
 * cuando el intento se rechazó por demasiados fallos.
 */
function loginAdmin(string $password): array
{
    $ip = loginIp();

    $espera = loginEsperaRestante($ip);
    if ($espera > 0) {
        return ['ok' => false, 'espera' => $espera];
    }

    $hash = defined('ADMIN_PASSWORD_HASH') ? (string) ADMIN_PASSWORD_HASH : '';

    // Sin hash configurado el panel queda cerrado: nunca se entra "por defecto".
    if ($hash === '' || !password_verify($password, $hash)) {
        loginRegistrarFallo($ip);
        return ['ok' => false, 'espera' => 0];
    }

    loginLimpiarIntentos($ip);
    iniciarSesion();
    session_regenerate_id(true);
    $_SESSION['admin'] = true;
    return ['ok' => true, 'espera' => 0];
}

function esAdmin(): bool
{
    iniciarSesion();
    return !empty($_SESSION['admin']);
}

/** Corta la ejecución y redirige al login si no hay sesión. */
function requerirAdmin(): void
{
    if (!esAdmin()) {
        header('Location: admin.php');
        exit;
    }
}

function cerrarSesion(): void
{
    iniciarSesion();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}

/* --------- CSRF simple para formularios del admin --------- */

function csrfToken(): string
{
    iniciarSesion();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function verificarCsrf(?string $token): bool
{
    iniciarSesion();
    return !empty($_SESSION['csrf']) && is_string($token) && hash_equals($_SESSION['csrf'], $token);
}
