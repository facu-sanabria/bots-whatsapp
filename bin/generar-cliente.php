<?php
/**
 * Generador de bots de WhatsApp por cliente.
 *
 *   php bin/generar-cliente.php <spec.json> [--force]
 *
 * Copia moldes/<rubro>/ a clientes/<slug>/, escribe includes/negocio.php y
 * setup.sql (con los recursos y sus contraseñas hasheadas) y deja el sitio
 * listo para subir. No modifica el molde.
 *
 * Devuelve por stdout un JSON con la ruta generada y las contraseñas de los
 * recursos. Esas contraseñas NO se guardan en ningún archivo: se muestran una
 * sola vez, acá.
 */

declare(strict_types=1);

const RAIZ = __DIR__ . '/..';

/* --------------------------------------------------------------------------
 * Helpers
 * ------------------------------------------------------------------------ */

function abortar(string $msg): never
{
    fwrite(STDERR, "ERROR: $msg\n");
    exit(1);
}

function ruta(string ...$partes): string
{
    return str_replace('\\', '/', implode('/', $partes));
}

/** Copia recursiva excluyendo lo que no va en una copia de cliente. */
function copiarArbol(string $origen, string $destino, array $excluir): void
{
    if (!is_dir($destino) && !mkdir($destino, 0777, true) && !is_dir($destino)) {
        abortar("No se pudo crear $destino");
    }

    foreach (scandir($origen) as $item) {
        if ($item === '.' || $item === '..') continue;
        if (in_array($item, $excluir, true)) continue;

        $src = ruta($origen, $item);
        $dst = ruta($destino, $item);

        if (is_dir($src)) {
            copiarArbol($src, $dst, $excluir);
        } elseif (!copy($src, $dst)) {
            abortar("No se pudo copiar $src");
        }
    }
}

/**
 * Saca las claves que empiezan con "_". JSON no admite comentarios, así que el
 * spec de ejemplo se documenta con claves "_comentario_algo" que no tienen que
 * terminar en negocio.php.
 */
function sinComentarios(array $datos): array
{
    $out = [];
    foreach ($datos as $k => $v) {
        if (is_string($k) && str_starts_with($k, '_')) continue;
        $out[$k] = is_array($v) ? sinComentarios($v) : $v;
    }
    return $out;
}

/** Exporta un array PHP con indentación legible (var_export escapa las comillas). */
function exportar(array $datos, int $nivel = 1): string
{
    $ind  = str_repeat('    ', $nivel);
    $out  = "[\n";
    foreach ($datos as $k => $v) {
        $clave = is_int($k) ? '' : var_export((string) $k, true) . ' => ';
        if (is_array($v)) {
            $out .= $ind . $clave . exportar($v, $nivel + 1) . ",\n";
        } elseif (is_bool($v)) {
            $out .= $ind . $clave . ($v ? 'true' : 'false') . ",\n";
        } elseif (is_int($v) || is_float($v)) {
            $out .= $ind . $clave . $v . ",\n";
        } else {
            $out .= $ind . $clave . var_export((string) $v, true) . ",\n";
        }
    }
    return $out . str_repeat('    ', $nivel - 1) . ']';
}

/** Cadena aleatoria larga, para tokens que lee una máquina y nadie tipea. */
function passwordAleatoria(): string
{
    $abc = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $out = '';
    for ($i = 0; $i < 10; $i++) {
        $out .= $abc[random_int(0, strlen($abc) - 1)];
    }
    return $out;
}

/**
 * La contraseña del panel: la tipea el dueño de la cancha, muchas veces
 * dictada por teléfono. Sale del nombre del negocio más cuatro dígitos —
 * "belaustegui-4821"— para que se recuerde y se dicte sin deletrear.
 *
 * Los cuatro dígitos no son decoración: sin ellos la contraseña se deduce del
 * nombre del negocio, que está en Google Maps, y la URL del panel es siempre
 * /admin.php. Con el freno de intentos del panel (5 cada 15 minutos), agotar
 * 10.000 combinaciones lleva semanas.
 */
function passwordAmigable(string $nombreNegocio): string
{
    // Palabras que no distinguen a un negocio de otro.
    $genericas = ['complejo', 'club', 'centro', 'cancha', 'canchas', 'futbol',
                  'predio', 'polideportivo', 'deportivo', 'el', 'la', 'los',
                  'las', 'de', 'del', 'y'];

    $limpio = strtr(
        mb_strtolower(trim($nombreNegocio)),
        ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n', 'ü' => 'u']
    );
    $palabras = preg_split('/[^a-z0-9]+/', $limpio, -1, PREG_SPLIT_NO_EMPTY) ?: [];

    // La más larga y no genérica: en "Predio Don José" la que identifica al
    // negocio es "jose", no "don"; tomar la primera daría lo segundo.
    $propias = array_filter($palabras, fn($p) => !in_array($p, $genericas, true) && strlen($p) >= 3);
    // Si el nombre era todo palabras genéricas ("La Cancha"), se usa la más
    // larga igual: "cancha" se recuerda, "la" no.
    $candidatas = $propias ?: array_filter($palabras, fn($p) => strlen($p) >= 3);

    $base = 'panel';
    foreach ($candidatas as $p) {
        if (strlen($p) > strlen($base) || $base === 'panel') $base = $p;
    }

    return substr($base, 0, 14) . '-' . str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
}

/** HH:MM de 00:00 a 23:59, más 24:00 como cierre a medianoche. */
function validarHora(string $h): bool
{
    return $h === '24:00' || (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $h);
}

/* --------------------------------------------------------------------------
 * 1. Leer y validar el spec
 * ------------------------------------------------------------------------ */

$args  = array_slice($argv, 1);
$force = in_array('--force', $args, true);
$args  = array_values(array_filter($args, fn($a) => $a !== '--force'));

if (count($args) !== 1) {
    abortar("uso: php bin/generar-cliente.php <spec.json> [--force]");
}

$specFile = $args[0];
if (!is_file($specFile)) abortar("no existe el spec: $specFile");

$spec = json_decode((string) file_get_contents($specFile), true);
if (!is_array($spec)) abortar("el spec no es JSON válido: " . json_last_error_msg());
$spec = sinComentarios($spec);

$slug  = (string) ($spec['slug'] ?? '');
$rubro = (string) ($spec['rubro'] ?? '');

if (!preg_match('/^[a-z0-9-]+$/', $slug)) {
    abortar("slug inválido ('$slug'): solo minúsculas, números y guiones.");
}

$molde = ruta(RAIZ, 'moldes', $rubro);
if (!is_dir($molde)) {
    $disponibles = implode(', ', array_diff(scandir(ruta(RAIZ, 'moldes')), ['.', '..']));
    abortar("no existe el molde '$rubro'. Disponibles: $disponibles");
}

$destino = ruta(RAIZ, 'clientes', $slug);
if (is_dir($destino) && !$force) {
    abortar("clientes/$slug ya existe. Usá --force para sobrescribirlo.");
}

$recursos = $spec['recursos'] ?? [];
if (!is_array($recursos) || count($recursos) === 0) {
    abortar("el spec no trae recursos (canchas / peluqueros / estaciones).");
}

$modo = (string) ($spec['pago']['modo'] ?? 'ninguno');
if (!in_array($modo, ['senia', 'total', 'ninguno'], true)) {
    abortar("pago.modo inválido ('$modo'): senia | total | ninguno.");
}

foreach ($recursos as $i => $r) {
    if (trim((string) ($r['nombre'] ?? '')) === '') abortar("recurso #$i sin nombre.");
    foreach (['hora_inicio', 'hora_fin'] as $campo) {
        $h = (string) ($r[$campo] ?? '');
        if ($h !== '' && !validarHora($h)) abortar("recurso '{$r['nombre']}': $campo inválida ('$h'), formato HH:MM.");
    }
    if (!empty($r['hora_inicio']) && !empty($r['hora_fin']) && $r['hora_fin'] <= $r['hora_inicio']) {
        abortar("recurso '{$r['nombre']}': hora_fin debe ser posterior a hora_inicio.");
    }
}

/* --------------------------------------------------------------------------
 * 2. Copiar el molde
 * ------------------------------------------------------------------------ */

// tests/ y los archivos de prueba local no van en la copia del cliente.
copiarArbol($molde, $destino, ['tests', 'setup.sql.orig', 'setup.template.sql', 'GUION.md']);

/* --------------------------------------------------------------------------
 * 3. Logo
 *
 * El bot no tiene sitio público, así que la única imagen que se usa es el logo
 * del panel del dueño.
 * ------------------------------------------------------------------------ */

$branding = $spec['branding'] ?? [];
$imgDir   = ruta($destino, 'public', 'assets', 'img');

$src = (string) ($branding['logo'] ?? '');
if ($src === '') {
    unset($branding['logo']);
} else {
    if (!is_file($src)) abortar("no se encontró la imagen de logo: $src");
    if (!is_dir($imgDir) && !mkdir($imgDir, 0777, true) && !is_dir($imgDir)) {
        abortar("No se pudo crear $imgDir");
    }
    $ext         = strtolower(pathinfo($src, PATHINFO_EXTENSION)) ?: 'png';
    $destino_img = ruta($imgDir, "logo.$ext");
    // Al regenerar un cliente, el spec suele apuntar a la imagen que ya está
    // dentro de su propia carpeta: copiar un archivo sobre sí mismo lo deja en
    // cero bytes.
    if (realpath($src) !== realpath($destino_img)) {
        if (!copy($src, $destino_img)) abortar("no se pudo copiar la imagen de logo.");
    }
    $branding['logo'] = "assets/img/logo.$ext";   // ruta relativa a public/
}

/* --------------------------------------------------------------------------
 * 4. includes/negocio.php
 * ------------------------------------------------------------------------ */

$negocio = [];
foreach (['identidad', 'pago', 'cancelacion', 'slot', 'bot', 'guion', 'feriados', 'formulario_campos', 'admin_campos'] as $clave) {
    if (!empty($spec[$clave])) $negocio[$clave] = $spec[$clave];
}
if (!empty($branding)) $negocio['branding'] = $branding;
if (isset($spec['secretaria_password'])) $negocio['secretaria_password'] = (string) $spec['secretaria_password'];

$fecha  = date('Y-m-d');
$php    = "<?php\n"
    . "/**\n"
    . " * Configuración del negocio: {$slug}\n"
    . " * Generado por bin/generar-cliente.php el {$fecha}. Pisa a preset.php.\n"
    . " * Se puede editar a mano; lo no definido cae al preset del rubro.\n"
    . " */\n"
    . "return " . exportar($negocio) . ";\n";

if (file_put_contents(ruta($destino, 'includes', 'negocio.php'), $php) === false) {
    abortar("no se pudo escribir includes/negocio.php");
}

/* --------------------------------------------------------------------------
 * 5. setup.sql (esquema + recursos con contraseña hasheada)
 * ------------------------------------------------------------------------ */

$esquema = (string) file_get_contents(ruta($molde, 'setup.template.sql'));
$precioDefault = (float) ($spec['pago']['precio_default'] ?? 0);

$sql  = $esquema;
$sql .= "\n-- ===== Recursos de {$slug} (generado el {$fecha}) =====\n";

foreach ($recursos as $r) {
    $nombre = trim((string) $r['nombre']);
    $dias   = (string) ($r['dias'] ?? '1,2,3,4,5,6,7');
    $desde  = (string) ($r['hora_inicio'] ?? '09:00');
    $hasta  = (string) ($r['hora_fin'] ?? '23:00');
    $precio = (float) ($r['precio'] ?? $precioDefault);

    // MySQL además interpreta la barra invertida dentro de una cadena.
    $q = fn(string $s): string => "'" . str_replace(['\\', "'"], ['\\\\', "''"], $s) . "'";

    // ON DUPLICATE KEY hace que correr setup.sql dos veces actualice en lugar
    // de duplicar los recursos.
    $sql .= "INSERT INTO recursos (nombre, dias, hora_inicio, hora_fin) VALUES\n"
         .  "  ({$q($nombre)}, {$q($dias)}, {$q($desde)}, {$q($hasta)})\n"
         .  "  ON DUPLICATE KEY UPDATE dias = VALUES(dias), hora_inicio = VALUES(hora_inicio), hora_fin = VALUES(hora_fin);\n"
         .  "INSERT INTO configuracion_recurso (recurso_id, titulo, precio)\n"
         .  "  SELECT id, {$q($nombre)}, {$precio} FROM recursos WHERE nombre = {$q($nombre)}\n"
         .  "  ON DUPLICATE KEY UPDATE precio = VALUES(precio);\n\n";
}

if (file_put_contents(ruta($destino, 'setup.sql'), $sql) === false) {
    abortar("no se pudo escribir setup.sql");
}

/* --------------------------------------------------------------------------
 * 5b. includes/secrets.php — credenciales, FUERA del repositorio
 * ------------------------------------------------------------------------ */

// Una sola contraseña por negocio, para el único panel de administración.
$adminPass = (string) ($spec['admin_password'] ?? '') !== ''
    ? (string) $spec['admin_password']
    : passwordAmigable((string) ($spec['identidad']['nombre'] ?? $slug));
$adminHash = password_hash($adminPass, PASSWORD_DEFAULT);

$secretsFile = ruta($destino, 'includes', 'secrets.php');
$secrets = "<?php\n"
    . "/**\n"
    . " * Credenciales de {$slug}. Generado el {$fecha}.\n"
    . " * ESTE ARCHIVO NO SE VERSIONA (.gitignore) y no se sube a GitHub.\n"
    . " * Para cambiar la contraseña del panel:\n"
    . " *   php bin/set-password.php clientes/{$slug}\n"
    . " */\n\n"
    . "/* Base de datos: completar con los datos del hosting. */\n"
    . "define('DB_HOST', 'localhost');\n"
    . "define('DB_PORT', '3306');\n"
    . "define('DB_NAME', 'CAMBIAR_DB_NAME');\n"
    . "define('DB_USER', 'CAMBIAR_DB_USER');\n"
    . "define('DB_PASS', 'CAMBIAR_DB_PASS');\n\n"
    . "/* Panel de administración: hash de la contraseña entregada al dueño. */\n"
    . "define('ADMIN_PASSWORD_HASH', " . var_export($adminHash, true) . ");\n\n"
    . "/* WhatsApp Cloud API: developers.facebook.com -> tu app -> WhatsApp.\n"
    . " * WA_VERIFY_TOKEN lo inventás vos; Meta lo repite al dar de alta el\n"
    . " * webhook. WA_APP_SECRET es lo que permite verificar que cada POST\n"
    . " * venga de verdad de Meta. */\n"
    . "define('WA_TOKEN', '');\n"
    . "define('WA_PHONE_NUMBER_ID', '');\n"
    . "define('WA_VERIFY_TOKEN', " . var_export(passwordAleatoria() . passwordAleatoria(), true) . ");\n"
    . "define('WA_APP_SECRET', '');\n\n"
    . "/* IA para mensajes libres. Vacío = el bot usa solo el menú. */\n"
    . "define('ANTHROPIC_API_KEY', '');\n\n"
    . "/* SMTP (App Password de Gmail). Vacíos = no se envían emails. */\n"
    . "define('MAIL_USER', '');\n"
    . "define('MAIL_PASS', '');\n";

if (file_put_contents($secretsFile, $secrets) === false) {
    abortar("no se pudo escribir includes/secrets.php");
}

/* --------------------------------------------------------------------------
 * 6. Reporte
 * ------------------------------------------------------------------------ */

$rutaFinal = str_replace('\\', '/', (string) realpath($destino));

echo json_encode([
    'ok'             => true,
    'slug'           => $slug,
    'rubro'          => $rubro,
    'ruta'           => $rutaFinal,
    'recursos'       => array_map(fn($r) => trim((string) $r['nombre']), $recursos),
    'panel_url'      => 'admin.php',
    'admin_password' => $adminPass,
    'aviso'          => 'Esta contraseña se muestra UNA sola vez: en disco solo queda su hash, en includes/secrets.php (fuera del repositorio).',
    'webhook_url'    => '<dominio>/webhook.php',
    'siguientes_pasos' => [
        'Crear la base de datos del cliente y correr: mysql -u <user> -p <db> < ' . ruta($rutaFinal, 'setup.sql'),
        'Completar DB_* en includes/secrets.php con los datos del hosting.',
        'Probar la conversación sin WhatsApp: php bin/simular-conversacion.php clientes/' . $slug,
        'Subir la carpeta al hosting y apuntar el dominio a public/.',
        'En Meta: completar WA_TOKEN y WA_PHONE_NUMBER_ID en secrets.php, y dar de alta el webhook en <dominio>/webhook.php con el WA_VERIFY_TOKEN que ya quedó generado ahí.',
        'Copiar la Clave secreta de la aplicación a WA_APP_SECRET: sin eso el webhook rechaza todo.',
    ],
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
