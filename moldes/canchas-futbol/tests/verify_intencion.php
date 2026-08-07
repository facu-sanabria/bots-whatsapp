<?php
/**
 * La capa de IA, sin red.
 *
 * Lo que se verifica acá no es que el modelo entienda —eso se prueba hablándole—
 * sino que NADA de lo que devuelva pueda saltarse al motor: una cancha que no
 * existe, una fecha pasada, una hora ocupada. El transporte se reemplaza por una
 * función que devuelve lo que queramos, incluida basura.
 */
define('DB_HOST', getenv('TDB_HOST') ?: '127.0.0.1');
define('DB_PORT', getenv('TDB_PORT') ?: '3306');
define('DB_NAME', getenv('TDB_NAME') ?: '');
define('DB_USER', getenv('TDB_USER') ?: 'root');
define('DB_PASS', getenv('TDB_PASS') ?: '');
define('ANTHROPIC_API_KEY', 'clave-de-prueba');

require __DIR__ . '/../includes/conversacion.php';

$fallos = 0;

function check(bool $cond, string $msg): void {
    global $fallos;
    if (!$cond) { fwrite(STDERR, "FAIL: $msg\n"); $fallos++; return; }
    echo "ok: $msg\n";
}
function textoDe(array $rs): string {
    return implode("\n", array_map(fn($r) => (string) $r['texto'], $rs));
}
function opcionesDe(array $rs): array {
    $o = [];
    foreach ($rs as $r) { foreach ($r['opciones'] ?? [] as $x) $o[] = $x; }
    return $o;
}
/** Hace que la IA "responda" lo que le pasemos. */
function iaResponde(?array $datos): void {
    iaTransporte(fn(string $m, string $p) => $datos);
}

/* --------------------------------------------------------------------------
 * Semilla
 * ------------------------------------------------------------------------ */

$pdo = getDB();
$pdo->exec("INSERT INTO recursos (id, nombre, dias, hora_inicio, hora_fin)
            VALUES (1,'Cancha 1','1,2,3,4,5,6,7','09:00','23:00')");
$pdo->exec("INSERT INTO configuracion_recurso (recurso_id, titulo, precio) VALUES (1,'Cancha 1',45000)");

$MANANA = date('Y-m-d', strtotime('+1 day'));
$AYER   = date('Y-m-d', strtotime('-1 day'));

/* --------------------------------------------------------------------------
 * 1. Lo que el modelo devuelve se valida, no se cree
 * ------------------------------------------------------------------------ */

echo "\n-- validación de lo que responde el modelo --\n";

iaResponde(['intencion' => 'reservar', 'recurso_id' => '99', 'fecha' => '', 'hora' => '', 'codigo' => '']);
$r = interpretarMensaje('quiero la cancha 99', 'menu');
check($r['recurso_id'] === null, 'una cancha inexistente se descarta');

iaResponde(['intencion' => 'reservar', 'recurso_id' => '1', 'fecha' => $AYER, 'hora' => '', 'codigo' => '']);
$r = interpretarMensaje('para ayer', 'menu');
check($r['fecha'] === null, 'una fecha pasada se descarta');
check($r['recurso_id'] === 1, 'una cancha que sí existe se conserva');

iaResponde(['intencion' => 'reservar', 'recurso_id' => '', 'fecha' => '', 'hora' => '25:99', 'codigo' => '']);
$r = interpretarMensaje('a las 25', 'menu');
check($r['hora'] === null, 'una hora imposible se descarta');

iaResponde(['intencion' => 'volar', 'recurso_id' => '', 'fecha' => '', 'hora' => '', 'codigo' => '']);
$r = interpretarMensaje('cualquiera', 'menu');
check($r['intencion'] === 'otro', 'una intención inventada cae en "otro"');

iaResponde(['intencion' => 'consultar', 'recurso_id' => '', 'fecha' => '', 'hora' => '', 'codigo' => 'no-es-un-codigo']);
$r = interpretarMensaje('mi turno', 'menu');
check($r['codigo'] === null, 'un código con formato inválido se descarta');

/* --------------------------------------------------------------------------
 * 2. El camino feliz: un mensaje libre completo llega a la confirmación
 * ------------------------------------------------------------------------ */

echo "\n-- mensaje libre completo --\n";

$TEL = '5491122223333';
$pdo->prepare('INSERT INTO bot_sesiones (telefono, paso, datos, nombre) VALUES (:t, :p, :d, :n)')
    ->execute([':t' => $TEL, ':p' => 'menu', ':d' => '{}', ':n' => 'Marcela']);

iaResponde(['intencion' => 'reservar', 'recurso_id' => '1', 'fecha' => $MANANA, 'hora' => '15:00', 'codigo' => '']);
$r = procesarMensaje($TEL, ['texto' => 'tenés cancha mañana a las 3 de la tarde?']);
$txt = textoDe($r);
check(str_contains($txt, 'Te confirmo'), 'con cancha, día y hora salta directo a confirmar');
check(str_contains($txt, '15:00'), 'usa la hora que pidió');
check(str_contains($txt, 'Marcela'), 'usa el nombre que ya sabía');

/* --------------------------------------------------------------------------
 * 3. La regla dura: la IA no puede prometer un horario ocupado
 * ------------------------------------------------------------------------ */

echo "\n-- el motor manda sobre la IA --\n";

// Se ocupa el horario por afuera del bot.
crearReserva([
    'recurso_id' => 1, 'nombre' => 'Otro', 'telefono' => '5491100000000',
    'fecha' => $MANANA, 'hora' => '18:00',
]);
check(!in_array('18:00', getSlotsDisponibles(1, $MANANA), true), 'el horario quedó ocupado');

$pdo->prepare('UPDATE bot_sesiones SET paso = "menu", datos = "{}" WHERE telefono = :t')->execute([':t' => $TEL]);
iaResponde(['intencion' => 'reservar', 'recurso_id' => '1', 'fecha' => $MANANA, 'hora' => '18:00', 'codigo' => '']);
$r = procesarMensaje($TEL, ['texto' => 'mañana a las 6 de la tarde']);
$txt = textoDe($r);
check(!str_contains($txt, 'Te confirmo'), 'NO confirma un horario ocupado aunque la IA lo proponga');
check(str_contains($txt, 'ganaron de mano'), 'avisa que ese horario ya no está');
check(count(opcionesDe($r)) > 0, 'y ofrece los horarios que sí están libres');

/* --------------------------------------------------------------------------
 * 4. Datos parciales: avanza hasta donde alcanza
 * ------------------------------------------------------------------------ */

echo "\n-- datos parciales --\n";

$pdo->prepare('UPDATE bot_sesiones SET paso = "menu", datos = "{}" WHERE telefono = :t')->execute([':t' => $TEL]);
iaResponde(['intencion' => 'reservar', 'recurso_id' => '1', 'fecha' => $MANANA, 'hora' => '', 'codigo' => '']);
$r = procesarMensaje($TEL, ['texto' => 'quiero reservar para mañana']);
check(str_contains(textoDe($r), 'Horarios libres'), 'con día pero sin hora, pregunta la hora');

$pdo->prepare('UPDATE bot_sesiones SET paso = "menu", datos = "{}" WHERE telefono = :t')->execute([':t' => $TEL]);
iaResponde(['intencion' => 'cancelar', 'recurso_id' => '', 'fecha' => '', 'hora' => '', 'codigo' => '']);
$r = procesarMensaje($TEL, ['texto' => 'quiero cancelar mi turno']);
check(str_contains(textoDe($r), 'código'), 'para cancelar sin código, lo pide');

$pdo->prepare('UPDATE bot_sesiones SET paso = "menu", datos = "{}" WHERE telefono = :t')->execute([':t' => $TEL]);
iaResponde(['intencion' => 'hablar_humano', 'recurso_id' => '', 'fecha' => '', 'hora' => '', 'codigo' => '']);
$r = procesarMensaje($TEL, ['texto' => 'necesito hablar con alguien']);
check(str_contains(textoDe($r), 'directamente'), 'deriva al negocio cuando piden una persona');

/* --------------------------------------------------------------------------
 * 5. Degrada sin romper
 * ------------------------------------------------------------------------ */

echo "\n-- cuando la IA no está o falla --\n";

$pdo->prepare('UPDATE bot_sesiones SET paso = "menu", datos = "{}" WHERE telefono = :t')->execute([':t' => $TEL]);
iaResponde(null);   // el modelo no contestó
$r = procesarMensaje($TEL, ['texto' => 'blablabla']);
check(str_contains(textoDe($r), 'No te seguí'), 'si la IA falla, cae al menú');
check(count(opcionesDe($r)) === 3, 'y ofrece las opciones de siempre');

$pdo->prepare('UPDATE bot_sesiones SET paso = "menu", datos = "{}" WHERE telefono = :t')->execute([':t' => $TEL]);
iaResponde(['intencion' => 'otro', 'recurso_id' => '', 'fecha' => '', 'hora' => '', 'codigo' => '']);
$r = procesarMensaje($TEL, ['texto' => 'hola qué tal todo bien']);
check(count(opcionesDe($r)) === 3, 'si la IA no entiende, también cae al menú');

// Tocar un botón nunca gasta una llamada a la IA.
$llamadas = 0;
iaTransporte(function (string $m, string $p) use (&$llamadas) { $llamadas++; return null; });
procesarMensaje($TEL, ['texto' => 'Reservar', 'opcion' => 'menu:reservar']);
check($llamadas === 0, 'tocar una opción no llama a la IA');

echo $fallos === 0 ? "\nOK intencion\n" : "\n$fallos FALLOS\n";
exit($fallos === 0 ? 0 : 1);
