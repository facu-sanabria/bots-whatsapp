<?php
/**
 * Guiones completos de conversación contra el motor real, sin red.
 * Credenciales por ENV (no se commitean). Requiere una DB scratch con
 * setup.template.sql ya importado.
 */
define('DB_HOST', getenv('TDB_HOST') ?: '127.0.0.1');
define('DB_PORT', getenv('TDB_PORT') ?: '3306');
define('DB_NAME', getenv('TDB_NAME') ?: '');
define('DB_USER', getenv('TDB_USER') ?: 'root');
define('DB_PASS', getenv('TDB_PASS') ?: '');

// Config de cliente para la prueba: una seña cargada y un dueño a quien avisar.
// El molde no los trae, y son justo las dos cosas que cambian lo que dice el bot.
define('PERFIL_EXTRA', [
    'pago' => ['modo' => 'senia', 'senia_monto' => 10000],
    'bot'  => ['avisar_a' => ['5491155550000']],
]);

require __DIR__ . '/../includes/conversacion.php';

$fallos = 0;

function check(bool $cond, string $msg): void {
    global $fallos;
    if (!$cond) { fwrite(STDERR, "FAIL: $msg\n"); $fallos++; return; }
    echo "ok: $msg\n";
}

/** Todo el texto de una tanda de respuestas, junto. */
function textoDe(array $respuestas): string {
    return implode("\n", array_map(fn($r) => (string) $r['texto'], $respuestas));
}

/** Las opciones ofrecidas en una tanda. */
function opcionesDe(array $respuestas): array {
    $out = [];
    foreach ($respuestas as $r) {
        foreach ($r['opciones'] ?? [] as $o) $out[] = $o;
    }
    return $out;
}

/** Busca la primera opción cuyo id empieza con $prefijo. */
function primeraOpcion(array $respuestas, string $prefijo): ?array {
    foreach (opcionesDe($respuestas) as $o) {
        if (str_starts_with((string) $o['id'], $prefijo)) return $o;
    }
    return null;
}

/* --------------------------------------------------------------------------
 * Semilla
 * ------------------------------------------------------------------------ */

$pdo = getDB();
$pdo->exec("INSERT INTO recursos (id, nombre, dias, hora_inicio, hora_fin)
            VALUES (1,'Cancha 1','1,2,3,4,5,6,7','09:00','23:00'),
                   (2,'Cancha 2','1,2,3,4,5,6,7','09:00','23:00')");
$pdo->exec("INSERT INTO configuracion_recurso (recurso_id, titulo, precio)
            VALUES (1,'Cancha 1',45000), (2,'Cancha 2',45000)");

$TEL = '5491133334444';

/* --------------------------------------------------------------------------
 * 1. Reserva de punta a punta
 * ------------------------------------------------------------------------ */

echo "\n-- reservar --\n";

$r = procesarMensaje($TEL, ['texto' => 'hola']);
check(str_contains(textoDe($r), 'asistente'), 'saluda al empezar');
check(count(opcionesDe($r)) === 3, 'ofrece las tres opciones del menú');

$r = procesarMensaje($TEL, ['texto' => 'Reservar', 'opcion' => 'menu:reservar']);
$op = primeraOpcion($r, 'r:');
check($op !== null, 'con dos canchas, pregunta cuál');

$r = procesarMensaje($TEL, ['texto' => $op['titulo'], 'opcion' => $op['id']]);
$opDia = primeraOpcion($r, 'd:');
check($opDia !== null, 'ofrece días con lugar');

$r = procesarMensaje($TEL, ['texto' => $opDia['titulo'], 'opcion' => $opDia['id']]);
$opHora = primeraOpcion($r, 'h:');
check($opHora !== null, 'ofrece horarios libres');

$r = procesarMensaje($TEL, ['texto' => $opHora['titulo'], 'opcion' => $opHora['id']]);
check(str_contains(textoDe($r), 'nombre'), 'pide el nombre la primera vez');

$r = procesarMensaje($TEL, ['texto' => 'Facundo']);
check(str_contains(textoDe($r), 'Facundo'), 'muestra el resumen con el nombre');
check(str_contains(textoDe($r), '45.000'), 'muestra el precio del turno');
check(str_contains(textoDe($r), '10.000'), 'muestra cuánto es la seña');
check(count(opcionesDe($r)) === 2, 'ofrece confirmar o cambiar');

$r = procesarMensaje($TEL, ['texto' => 'Confirmar', 'opcion' => 'si']);
$txt = textoDe($r);
check(str_contains($txt, 'RES-'), 'devuelve el código de reserva');
check(str_contains($txt, 'Turno nuevo por WhatsApp'), 'avisa al dueño');

preg_match('/RES-\d+/', $txt, $m);
$codigo = $m[0] ?? '';
$fecha  = substr($opDia['id'], 2);
$hora   = substr($opHora['id'], 2);

/* --------------------------------------------------------------------------
 * 2. El horario reservado ya no se ofrece
 * ------------------------------------------------------------------------ */

echo "\n-- el slot queda tomado --\n";

check(!in_array($hora, getSlotsDisponibles(1, $fecha), true), "el slot $hora dejó de estar libre");

/* --------------------------------------------------------------------------
 * 3. El nombre se recuerda entre conversaciones
 * ------------------------------------------------------------------------ */

echo "\n-- vuelve el mismo cliente --\n";

$r = procesarMensaje($TEL, ['texto' => 'hola']);
$r = procesarMensaje($TEL, ['texto' => 'Reservar', 'opcion' => 'menu:reservar']);
$op = primeraOpcion($r, 'r:');
$r = procesarMensaje($TEL, ['texto' => '', 'opcion' => $op['id']]);
$opDia = primeraOpcion($r, 'd:');
$r = procesarMensaje($TEL, ['texto' => '', 'opcion' => $opDia['id']]);
$opHora = primeraOpcion($r, 'h:');
$r = procesarMensaje($TEL, ['texto' => '', 'opcion' => $opHora['id']]);
check(!str_contains(textoDe($r), 'nombre lo pongo'), 'no vuelve a preguntar el nombre');
check(str_contains(textoDe($r), 'Facundo'), 'usa el nombre que ya sabía');

// Se abandona: vuelve al menú.
procesarMensaje($TEL, ['texto' => 'Cambiar algo', 'opcion' => 'no']);

/* --------------------------------------------------------------------------
 * 4. Consultar el turno por código
 * ------------------------------------------------------------------------ */

echo "\n-- ver el turno --\n";

$r = procesarMensaje($TEL, ['texto' => 'hola']);
$r = procesarMensaje($TEL, ['texto' => 'Ver mi turno', 'opcion' => 'menu:ver']);
check(str_contains(textoDe($r), 'código'), 'pide el código');

$r = procesarMensaje($TEL, ['texto' => $codigo]);
check(str_contains(textoDe($r), $codigo), 'encuentra el turno por código');

$r = procesarMensaje($TEL, ['texto' => 'hola']);
$r = procesarMensaje($TEL, ['texto' => 'Ver mi turno', 'opcion' => 'menu:ver']);
$r = procesarMensaje($TEL, ['texto' => 'RES-99999']);
check(str_contains(textoDe($r), 'No encuentro'), 'código inexistente no rompe nada');

/* --------------------------------------------------------------------------
 * 5. Cancelar
 * ------------------------------------------------------------------------ */

echo "\n-- cancelar --\n";

$r = procesarMensaje($TEL, ['texto' => 'hola']);
$r = procesarMensaje($TEL, ['texto' => 'Cancelar', 'opcion' => 'menu:cancelar']);
$r = procesarMensaje($TEL, ['texto' => $codigo]);
check(count(opcionesDe($r)) === 2, 'pide confirmación antes de cancelar');

$r = procesarMensaje($TEL, ['texto' => 'No', 'opcion' => 'no']);
check(str_contains(textoDe($r), 'dejo como está'), 'se puede arrepentir');
check(buscarReservasActivasPorCodigo($codigo) !== null, 'el turno sigue vivo tras arrepentirse');

$r = procesarMensaje($TEL, ['texto' => 'hola']);
$r = procesarMensaje($TEL, ['texto' => 'Cancelar', 'opcion' => 'menu:cancelar']);
$r = procesarMensaje($TEL, ['texto' => $codigo]);
$r = procesarMensaje($TEL, ['texto' => 'Sí', 'opcion' => 'si']);
check(str_contains(textoDe($r), 'cancelado'), 'cancela cuando se confirma');
check(buscarReservasActivasPorCodigo($codigo) === null, 'el turno ya no aparece como activo');
check(in_array($hora, getSlotsDisponibles(1, $fecha), true), 'cancelar liberó el horario');

/* --------------------------------------------------------------------------
 * 6. Lo que no entiende
 * ------------------------------------------------------------------------ */

echo "\n-- mensajes sueltos --\n";

$OTRO = '5491199998888';
$r = procesarMensaje($OTRO, ['texto' => 'buenas, tenés cancha el viernes?']);
check(count(opcionesDe($r)) === 3, 'a un desconocido le muestra el menú');

$r = procesarMensaje($OTRO, ['texto' => 'cualquier cosa sin sentido']);
check(str_contains(textoDe($r), 'No te seguí'), 'no entiende, pero no se traba');
check(count(opcionesDe($r)) === 3, 'y vuelve a ofrecer el menú');

// "hola" desde cualquier paso reinicia.
procesarMensaje($OTRO, ['texto' => 'Reservar', 'opcion' => 'menu:reservar']);
$r = procesarMensaje($OTRO, ['texto' => 'hola']);
check(str_contains(textoDe($r), 'asistente'), '"hola" reinicia desde cualquier paso');

/* --------------------------------------------------------------------------
 * 7. Sesión vencida
 * ------------------------------------------------------------------------ */

echo "\n-- sesión vencida --\n";

procesarMensaje($OTRO, ['texto' => 'Reservar', 'opcion' => 'menu:reservar']);
$minutos = (int) cfg('bot.sesion_expira_minutos', 30);
$pdo->prepare('UPDATE bot_sesiones SET actualizado = DATE_SUB(NOW(), INTERVAL :m MINUTE) WHERE telefono = :t')
    ->execute([':m' => $minutos + 5, ':t' => $OTRO]);

$r = procesarMensaje($OTRO, ['texto' => 'la 1']);
check(str_contains(textoDe($r), 'perdí el hilo'), 'avisa que la sesión venció');
check(count(opcionesDe($r)) === 3, 'y arranca de nuevo desde el menú');

echo $fallos === 0 ? "\nOK conversacion\n" : "\n$fallos FALLOS\n";
exit($fallos === 0 ? 0 : 1);
