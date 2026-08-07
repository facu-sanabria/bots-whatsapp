<?php
/**
 * Conexión a MySQL / MariaDB (PDO).
 *
 * MySQL y no PostgreSQL porque el hosting compartido donde van los clientes
 * (Hostinger) solo ofrece MySQL; Postgres ahí exige un VPS.
 *
 * Las credenciales viven en `secrets.php`, que NO se versiona.
 * Ver `secrets.example.php` para la plantilla.
 */

// Credenciales reales (archivo ignorado por git).
$__secrets = __DIR__ . '/secrets.php';
if (is_file($__secrets)) {
    require_once $__secrets;
}

// Defaults para que el código no rompa si falta secrets.php: la conexión va a
// fallar con un mensaje claro, que es lo correcto (mejor que arrancar a medias).
if (!defined('DB_HOST')) define('DB_HOST', 'localhost');
if (!defined('DB_PORT')) define('DB_PORT', '3306');
if (!defined('DB_NAME')) define('DB_NAME', '');
if (!defined('DB_USER')) define('DB_USER', '');
if (!defined('DB_PASS')) define('DB_PASS', '');

/**
 * Devuelve una única instancia PDO conectada a MySQL.
 * Usa prepared statements y lanza excepciones ante errores.
 */
function getDB(): PDO
{
    static $pdo = null;

    if ($pdo === null) {
        if (DB_NAME === '' || DB_USER === '') {
            http_response_code(500);
            error_log('Faltan credenciales: copiá includes/secrets.example.php a includes/secrets.php y completalo.');
            die('El sitio todavía no está configurado. Falta includes/secrets.php.');
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            DB_HOST,
            DB_PORT,
            DB_NAME
        );

        try {
            $pdo = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
            // Sin esto MySQL acepta en silencio una fecha inválida guardando
            // '0000-00-00', y una reserva rota entra igual a la base.
            $pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");
        } catch (PDOException $e) {
            // No exponer credenciales ni detalles internos al usuario final.
            http_response_code(500);
            error_log('Error de conexión a la base de datos: ' . $e->getMessage());
            die('No se pudo conectar a la base de datos. Intentá más tarde.');
        }
    }

    return $pdo;
}
