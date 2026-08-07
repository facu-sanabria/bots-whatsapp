<?php
/**
 * El transporte de WhatsApp, sin red: firma, idempotencia, parseo de lo que
 * manda Meta y armado de los payloads.
 *
 * Es lo que no se puede probar desde el simulador y lo que más caro sale que
 * falle en producción: un webhook sin firma es una puerta abierta, y sin
 * idempotencia un reintento de Meta duplica la reserva.
 */
define('DB_HOST', getenv('TDB_HOST') ?: '127.0.0.1');
define('DB_PORT', getenv('TDB_PORT') ?: '3306');
define('DB_NAME', getenv('TDB_NAME') ?: '');
define('DB_USER', getenv('TDB_USER') ?: 'root');
define('DB_PASS', getenv('TDB_PASS') ?: '');

define('WA_TOKEN', 'token-de-prueba');
define('WA_PHONE_NUMBER_ID', '123456');
define('WA_VERIFY_TOKEN', 'verificacion-de-prueba');
define('WA_APP_SECRET', 'secreto-de-prueba');

require __DIR__ . '/../includes/wa.php';

$fallos = 0;

function check(bool $cond, string $msg): void {
    global $fallos;
    if (!$cond) { fwrite(STDERR, "FAIL: $msg\n"); $fallos++; return; }
    echo "ok: $msg\n";
}

/* --------------------------------------------------------------------------
 * 1. Firma
 * ------------------------------------------------------------------------ */

echo "\n-- firma --\n";

$cuerpo = '{"hola":"mundo"}';
$buena  = 'sha256=' . hash_hmac('sha256', $cuerpo, WA_APP_SECRET);

check(waFirmaValida($cuerpo, $buena), 'acepta la firma correcta');
check(!waFirmaValida($cuerpo, 'sha256=' . str_repeat('0', 64)), 'rechaza una firma falsa');
check(!waFirmaValida($cuerpo, null), 'rechaza cuando no viene firma');
check(!waFirmaValida($cuerpo, 'md5=loquesea'), 'rechaza otro algoritmo');
check(!waFirmaValida($cuerpo . ' ', $buena), 'rechaza si el cuerpo fue alterado');

/* --------------------------------------------------------------------------
 * 2. Parseo de lo que manda Meta
 * ------------------------------------------------------------------------ */

echo "\n-- parseo --\n";

function sobreMeta(array $mensaje): array {
    return ['entry' => [['changes' => [['value' => ['messages' => [$mensaje]]]]]]];
}

$e = waParsearEntrada(sobreMeta([
    'id' => 'wamid.AAA', 'from' => '5491133334444', 'type' => 'text',
    'text' => ['body' => 'hola'],
]));
check($e !== null && $e['texto'] === 'hola', 'lee un mensaje de texto');
check($e['telefono'] === '5491133334444', 'saca el teléfono');

$e = waParsearEntrada(sobreMeta([
    'id' => 'wamid.BBB', 'from' => '+54 9 11 3333-4444', 'type' => 'interactive',
    'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'menu:reservar', 'title' => 'Reservar']],
]));
check($e['opcion'] === 'menu:reservar', 'lee el botón que tocaron');
check($e['telefono'] === '5491133334444', 'normaliza el teléfono con signos');

$e = waParsearEntrada(sobreMeta([
    'id' => 'wamid.CCC', 'from' => '549113333', 'type' => 'interactive',
    'interactive' => ['type' => 'list_reply', 'list_reply' => ['id' => 'd:2026-08-10', 'title' => 'Lunes 10']],
]));
check($e['opcion'] === 'd:2026-08-10', 'lee la fila de lista que eligieron');

$e = waParsearEntrada(sobreMeta([
    'id' => 'wamid.DDD', 'from' => '549113333', 'type' => 'audio',
    'audio' => ['id' => 'x'],
]));
check($e !== null && $e['texto'] === '', 'un audio entra como mensaje vacío, no rompe');

// Los avisos de entregado/leído llegan por el mismo webhook.
check(waParsearEntrada(['entry' => [['changes' => [['value' => ['statuses' => [['status' => 'delivered']]]]]]]]) === null,
    'ignora los avisos de estado');
check(waParsearEntrada(['cualquier' => 'cosa']) === null, 'ignora un cuerpo desconocido');

/* --------------------------------------------------------------------------
 * 3. Idempotencia
 * ------------------------------------------------------------------------ */

echo "\n-- idempotencia --\n";

check(waMensajeNuevo('wamid.UNICO', '549111') === true, 'el primer mensaje se atiende');
check(waMensajeNuevo('wamid.UNICO', '549111') === false, 'el reenvío de Meta se descarta');
check(waMensajeNuevo('wamid.OTRO', '549111') === true, 'otro mensaje sí se atiende');

/* --------------------------------------------------------------------------
 * 4. Armado de payloads
 * ------------------------------------------------------------------------ */

echo "\n-- payloads --\n";

$p = waPayload('549111', msgTexto('hola'));
check($p['type'] === 'text' && $p['text']['body'] === 'hola', 'texto simple');
check($p['to'] === '549111', 'va al destinatario correcto');

$p = waPayload('549111', msgBotones('¿Qué hacés?', [
    opcion('si', 'Confirmar'), opcion('no', 'Cambiar'),
]));
check($p['interactive']['type'] === 'button', 'dos opciones van como botones');
check(count($p['interactive']['action']['buttons']) === 2, 'manda los dos botones');
check($p['interactive']['action']['buttons'][0]['reply']['id'] === 'si', 'conserva el id del botón');

// Más de 3 opciones no pueden ser botones: msgBotones las pasa a lista.
$muchas = [];
for ($i = 1; $i <= 5; $i++) $muchas[] = opcion("o:$i", "Opción $i");
$p = waPayload('549111', msgBotones('Elegí', $muchas));
check($p['interactive']['type'] === 'list', 'con más de 3 opciones usa una lista');

// Una lista no puede pasar de 10 filas.
$veinte = [];
for ($i = 1; $i <= 20; $i++) $veinte[] = opcion("o:$i", "Opción $i");
$p = waPayload('549111', msgLista('Elegí', 'Ver', $veinte));
check(count($p['interactive']['action']['sections'][0]['rows']) === 10, 'la lista se corta en 10 filas');

// Los títulos largos se recortan o Meta rechaza el mensaje entero.
$p = waPayload('549111', msgLista('Elegí', 'Ver', [
    opcion('x', 'Cancha de fútbol 5 techada con césped sintético nuevo',
                'Una descripción bastante larga que también hay que recortar porque supera el límite de setenta y dos caracteres'),
]));
$fila = $p['interactive']['action']['sections'][0]['rows'][0];
check(mb_strlen($fila['title']) <= WA_MAX_FILA, 'recorta el título de la fila');
check(mb_strlen($fila['description']) <= WA_MAX_DESCRIPCION, 'recorta la descripción');

$p = waPayload('549111', msgBotones('x', [opcion('a', 'Un título de botón larguísimo que no entra')]));
check(mb_strlen($p['interactive']['action']['buttons'][0]['reply']['title']) <= WA_MAX_BOTON, 'recorta el título del botón');

$p = waPayload('549111', msgTexto(str_repeat('a', 2000)));
check(mb_strlen($p['text']['body']) <= WA_MAX_CUERPO, 'recorta un cuerpo demasiado largo');

/* --------------------------------------------------------------------------
 * 5. Envío: a quién le llega cada cosa
 * ------------------------------------------------------------------------ */

echo "\n-- envío --\n";

$enviados = [];
waTransporte(function (array $payload) use (&$enviados): array {
    $enviados[] = $payload;
    return ['ok' => true];
});

waEnviarRespuestas('549111', [
    msgTexto('para el cliente'),
    ['tipo' => 'texto', 'para' => '549999', 'texto' => 'para el dueño'],
]);

check(count($enviados) === 2, 'manda las dos respuestas');
check($enviados[0]['to'] === '549111', 'la respuesta va a quien escribió');
check($enviados[1]['to'] === '549999', 'el aviso va al dueño, no al cliente');

echo $fallos === 0 ? "\nOK whatsapp\n" : "\n$fallos FALLOS\n";
exit($fallos === 0 ? 0 : 1);
