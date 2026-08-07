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

/** Verifica la contraseña del panel contra el hash de secrets.php. */
function loginAdmin(string $password): bool
{
    $hash = defined('ADMIN_PASSWORD_HASH') ? (string) ADMIN_PASSWORD_HASH : '';

    // Sin hash configurado el panel queda cerrado: nunca se entra "por defecto".
    if ($hash === '' || !password_verify($password, $hash)) {
        return false;
    }

    iniciarSesion();
    session_regenerate_id(true);
    $_SESSION['admin'] = true;
    return true;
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
