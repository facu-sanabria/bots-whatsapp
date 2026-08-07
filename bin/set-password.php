<?php
/**
 * Cambia la contraseña del panel de un sitio.
 *
 *   php bin/set-password.php clientes/<slug>
 *   php bin/set-password.php clientes/<slug> --pass "la-contraseña"
 *
 * Pide la contraseña, la hashea y la escribe en includes/secrets.php.
 * La contraseña en sí nunca queda en disco ni se imprime: en el archivo solo
 * va el hash. Sin argumento --pass, se escribe en el momento (sin eco si la
 * terminal lo permite).
 */

declare(strict_types=1);

const LARGO_MINIMO = 8;

function abortar(string $msg): never
{
    fwrite(STDERR, "ERROR: $msg\n");
    exit(1);
}

/** Apaga el eco de la terminal si se puede. Devuelve true si lo logró. */
function ecoApagado(bool $apagar): bool
{
    $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
    $cmd  = $apagar ? 'stty -echo' : 'stty echo';
    @exec($cmd . ' 2>' . $null, $salida, $code);
    return $code === 0;
}

/** Lee una contraseña por teclado, ocultándola si la terminal lo permite. */
function leerPassword(string $prompt): string
{
    echo $prompt;
    $oculto = ecoApagado(true);
    if (!$oculto) {
        echo "\n  (ojo: esta terminal no oculta lo que escribís)\n  ";
    }

    $pass = fgets(STDIN);

    if ($oculto) {
        ecoApagado(false);
        echo "\n";
    }

    return rtrim((string) $pass, "\r\n");
}

/* --------------------------------------------------------------------------
 * Argumentos
 * ------------------------------------------------------------------------ */

$args = array_slice($argv, 1);
$pass = null;

foreach ($args as $i => $a) {
    if ($a === '--pass') {
        $pass = $args[$i + 1] ?? null;
        unset($args[$i], $args[$i + 1]);
        break;
    }
}
$args = array_values($args);

if (count($args) !== 1) {
    abortar("uso: php bin/set-password.php <carpeta-del-sitio> [--pass \"contraseña\"]");
}

/* --------------------------------------------------------------------------
 * Ubicar secrets.php
 * ------------------------------------------------------------------------ */

$destino = rtrim(str_replace('\\', '/', $args[0]), '/');

if (str_ends_with($destino, 'secrets.php')) {
    $secretsFile = $destino;
} elseif (is_dir($destino . '/includes')) {
    $secretsFile = $destino . '/includes/secrets.php';
} else {
    abortar("no encuentro includes/ en '$destino'. Pasá la carpeta del sitio, ej: clientes/mi-negocio");
}

// Si todavía no existe, arrancamos desde la plantilla versionada.
if (!is_file($secretsFile)) {
    $ejemplo = dirname($secretsFile) . '/secrets.example.php';
    if (!is_file($ejemplo)) {
        abortar("no existe $secretsFile ni secrets.example.php al lado.");
    }
    if (!copy($ejemplo, $secretsFile)) {
        abortar("no se pudo crear $secretsFile desde la plantilla.");
    }
    echo "Creado " . $secretsFile . " desde secrets.example.php (falta completar los DB_*).\n";
}

/* --------------------------------------------------------------------------
 * Contraseña
 * ------------------------------------------------------------------------ */

if ($pass === null) {
    $pass = leerPassword('Nueva contraseña del panel: ');
    if ($pass === '') abortar('contraseña vacía.');
    $confirma = leerPassword('Repetila: ');
    if ($pass !== $confirma) abortar('las dos contraseñas no coinciden.');
}

if (strlen($pass) < LARGO_MINIMO) {
    abortar('la contraseña tiene que tener al menos ' . LARGO_MINIMO . ' caracteres.');
}

$hash = password_hash($pass, PASSWORD_DEFAULT);

/* --------------------------------------------------------------------------
 * Escribir el hash
 * ------------------------------------------------------------------------ */

$contenido = (string) file_get_contents($secretsFile);
$linea     = "define('ADMIN_PASSWORD_HASH', " . var_export($hash, true) . ");";

$nuevo = preg_replace(
    "/define\(\s*'ADMIN_PASSWORD_HASH'\s*,.*?\);/s",
    // El hash lleva '$', que preg_replace interpreta como referencia: se escapa.
    str_replace('$', '\\$', $linea),
    $contenido,
    1,
    $reemplazos
);

if (!$reemplazos) {
    $nuevo = rtrim($contenido, "\n") . "\n\n/* Panel de administración. */\n" . $linea . "\n";
}

if (file_put_contents($secretsFile, $nuevo) === false) {
    abortar("no se pudo escribir $secretsFile");
}

// Releer para confirmar que el hash quedó bien escrito y verifica.
$check = (string) file_get_contents($secretsFile);
if (!preg_match("/define\(\s*'ADMIN_PASSWORD_HASH'\s*,\s*'([^']+)'\s*\);/", $check, $m)
    || !password_verify($pass, $m[1])) {
    abortar("el hash no quedó bien escrito en $secretsFile. Revisá el archivo.");
}

echo "\nOK. Contraseña actualizada en " . $secretsFile . "\n";
echo "El archivo guarda solo el hash; la contraseña no queda en disco.\n";
echo "Entrá al panel con ella en /admin.php\n";
