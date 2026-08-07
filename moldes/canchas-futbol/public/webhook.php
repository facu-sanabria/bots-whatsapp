<?php
/**
 * El endpoint que llama Meta. Es lo único de este proyecto expuesto a internet
 * sin contraseña, así que hace tres cosas antes de mirar el contenido:
 * verifica la firma, descarta los reenvíos y contesta 200 rápido.
 *
 * Dar de alta en developers.facebook.com → tu app → WhatsApp → Configuración:
 *   URL de devolución de llamada: https://<dominio>/webhook.php
 *   Token de verificación:        el WA_VERIFY_TOKEN de includes/secrets.php
 *   Campos:                       messages
 */

require_once __DIR__ . '/../includes/wa.php';

/* --------------------------------------------------------------------------
 * GET: el apretón de manos de alta del webhook
 * ------------------------------------------------------------------------ */

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $modo    = (string) ($_GET['hub_mode'] ?? '');
    $token   = (string) ($_GET['hub_verify_token'] ?? '');
    $desafio = (string) ($_GET['hub_challenge'] ?? '');

    $esperado = defined('WA_VERIFY_TOKEN') ? WA_VERIFY_TOKEN : '';
    if ($modo === 'subscribe' && $esperado !== '' && hash_equals($esperado, $token)) {
        header('Content-Type: text/plain');
        echo $desafio;
        exit;
    }

    http_response_code(403);
    exit;
}

/* --------------------------------------------------------------------------
 * POST: un mensaje entrante
 * ------------------------------------------------------------------------ */

$crudo = (string) file_get_contents('php://input');

if (!waFirmaValida($crudo, $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? null)) {
    http_response_code(403);
    exit;
}

// A Meta se le contesta 200 enseguida y se sigue trabajando: si tarda, da el
// mensaje por fallido y lo reenvía. La respuesta al cliente sale por la API,
// no por este request.
http_response_code(200);
header('Content-Type: text/plain');
echo 'ok';

if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
} else {
    // En php-fpm no hace falta; en otros SAPI se vacía el buffer a mano.
    if (ob_get_level() > 0) ob_end_flush();
    flush();
}

$cuerpo = json_decode($crudo, true);
if (!is_array($cuerpo)) exit;

$entrada = waParsearEntrada($cuerpo);
if (!$entrada) exit;   // era un aviso de "entregado" o "leído", no un mensaje

try {
    if (!waMensajeNuevo($entrada['id'], $entrada['telefono'])) {
        exit;          // reenvío de Meta: ya se atendió
    }

    $respuestas = procesarMensaje($entrada['telefono'], [
        'texto'  => $entrada['texto'],
        'opcion' => $entrada['opcion'],
    ]);

    waEnviarRespuestas($entrada['telefono'], $respuestas);
} catch (Throwable $e) {
    // El cliente ya recibió su 200; lo único que queda es dejar rastro.
    error_log('webhook: ' . $e->getMessage());
}
