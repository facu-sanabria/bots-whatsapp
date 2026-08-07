<?php
/**
 * Cliente del WhatsApp Cloud API.
 *
 * Traduce las respuestas abstractas de conversacion.php al formato de Meta y
 * las manda. También parsea lo que llega del webhook.
 *
 * Todo lo que toca la red pasa por waTransporte(), que se puede reemplazar en
 * los tests: así se verifica el armado de los mensajes sin mandar nada.
 */

require_once __DIR__ . '/conversacion.php';

/* --------------------------------------------------------------------------
 * Límites de la API. No son sugerencias: Meta rechaza el mensaje entero.
 * ------------------------------------------------------------------------ */

const WA_MAX_CUERPO      = 1024;
const WA_MAX_BOTON       = 20;   // título de un botón
const WA_MAX_FILA        = 24;   // título de una fila de lista
const WA_MAX_DESCRIPCION = 72;
const WA_MAX_BOTONES     = 3;
const WA_MAX_FILAS       = 10;

/** Recorta sin cortar a la mitad de una palabra cuando se puede. */
function waRecortar(string $s, int $max): string
{
    $s = trim(preg_replace('/\s+/u', ' ', $s));
    if (mb_strlen($s) <= $max) return $s;

    $corte = mb_substr($s, 0, $max - 1);
    $ultimo = mb_strrpos($corte, ' ');
    if ($ultimo !== false && $ultimo > $max * 0.6) {
        $corte = mb_substr($corte, 0, $ultimo);
    }
    return $corte . '…';
}

/* --------------------------------------------------------------------------
 * Armado de mensajes
 * ------------------------------------------------------------------------ */

/**
 * Convierte una respuesta abstracta al JSON que espera Meta.
 * $destino es el teléfono, en formato internacional sin signos.
 */
function waPayload(string $destino, array $respuesta): array
{
    $base = [
        'messaging_product' => 'whatsapp',
        'recipient_type'    => 'individual',
        'to'                => $destino,
    ];

    $cuerpo = waRecortar((string) ($respuesta['texto'] ?? ''), WA_MAX_CUERPO);
    $tipo   = (string) ($respuesta['tipo'] ?? 'texto');
    $ops    = $respuesta['opciones'] ?? [];

    if ($tipo === 'botones' && $ops) {
        $botones = [];
        foreach (array_slice($ops, 0, WA_MAX_BOTONES) as $o) {
            $botones[] = [
                'type'  => 'reply',
                'reply' => [
                    'id'    => (string) $o['id'],
                    'title' => waRecortar((string) $o['titulo'], WA_MAX_BOTON),
                ],
            ];
        }
        return $base + [
            'type'        => 'interactive',
            'interactive' => [
                'type'   => 'button',
                'body'   => ['text' => $cuerpo],
                'action' => ['buttons' => $botones],
            ],
        ];
    }

    if ($tipo === 'lista' && $ops) {
        $filas = [];
        foreach (array_slice($ops, 0, WA_MAX_FILAS) as $o) {
            $fila = [
                'id'    => (string) $o['id'],
                'title' => waRecortar((string) $o['titulo'], WA_MAX_FILA),
            ];
            if (($o['descripcion'] ?? '') !== '') {
                $fila['description'] = waRecortar((string) $o['descripcion'], WA_MAX_DESCRIPCION);
            }
            $filas[] = $fila;
        }
        return $base + [
            'type'        => 'interactive',
            'interactive' => [
                'type'   => 'list',
                'body'   => ['text' => $cuerpo],
                'action' => [
                    'button'   => waRecortar((string) ($respuesta['boton'] ?? 'Ver'), WA_MAX_BOTON),
                    'sections' => [['rows' => $filas]],
                ],
            ],
        ];
    }

    return $base + [
        'type' => 'text',
        'text' => ['preview_url' => false, 'body' => $cuerpo],
    ];
}

/* --------------------------------------------------------------------------
 * Envío
 * ------------------------------------------------------------------------ */

/**
 * El transporte: la función que efectivamente manda el payload.
 * Pasarle una callable la reemplaza — es lo que hacen los tests.
 */
function waTransporte(?callable $nuevo = null): callable
{
    static $t = null;
    if ($nuevo !== null) $t = $nuevo;
    if ($t === null)     $t = 'waEnviarPorCurl';
    return $t;
}

/** El envío real contra la API de Meta. */
function waEnviarPorCurl(array $payload): array
{
    if (!defined('WA_TOKEN') || WA_TOKEN === '' || WA_PHONE_NUMBER_ID === '') {
        error_log('WhatsApp sin configurar (WA_TOKEN / WA_PHONE_NUMBER_ID). Mensaje NO enviado.');
        return ['ok' => false, 'error' => 'sin credenciales'];
    }

    $url = 'https://graph.facebook.com/v21.0/' . WA_PHONE_NUMBER_ID . '/messages';
    $ch  = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . WA_TOKEN,
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
    ]);

    $respuesta = curl_exec($ch);
    $codigo    = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error     = curl_error($ch);
    curl_close($ch);

    if ($respuesta === false || $codigo >= 300) {
        // El cuerpo de la respuesta trae el motivo real (plantilla no aprobada,
        // ventana de 24 h cerrada, número mal formado). Sin loguearlo, un bot
        // que no contesta no da ninguna pista.
        error_log('WhatsApp API ' . $codigo . ': ' . ($error ?: (string) $respuesta));
        return ['ok' => false, 'error' => $error ?: (string) $respuesta, 'codigo' => $codigo];
    }

    return ['ok' => true, 'respuesta' => json_decode((string) $respuesta, true)];
}

/**
 * Manda una tanda de respuestas. Las que traen 'para' van a ese número
 * (el aviso al dueño); el resto, a quien escribió.
 */
function waEnviarRespuestas(string $telefono, array $respuestas): array
{
    $enviar    = waTransporte();
    $resultados = [];

    foreach ($respuestas as $r) {
        $destino = (string) ($r['para'] ?? $telefono);
        $resultados[] = $enviar(waPayload($destino, $r));
    }

    return $resultados;
}

/* --------------------------------------------------------------------------
 * Entrada
 * ------------------------------------------------------------------------ */

/**
 * Verifica que el POST venga de Meta y no de cualquiera que descubrió la URL.
 * Sin esto, un tercero puede simular mensajes y reservar a nombre de otro.
 */
function waFirmaValida(string $cuerpoCrudo, ?string $cabecera): bool
{
    if (!defined('WA_APP_SECRET') || WA_APP_SECRET === '') {
        error_log('WA_APP_SECRET vacío: el webhook rechaza todo hasta configurarlo.');
        return false;
    }
    if (!$cabecera || !str_starts_with($cabecera, 'sha256=')) {
        return false;
    }

    $esperada = 'sha256=' . hash_hmac('sha256', $cuerpoCrudo, WA_APP_SECRET);
    // hash_equals y no ==: comparar en tiempo constante evita filtrar la firma
    // a fuerza de medir cuánto tarda en fallar.
    return hash_equals($esperada, $cabecera);
}

/**
 * Saca de lo que manda Meta lo único que importa: quién escribió, qué dijo y
 * qué opción tocó. Devuelve null si el evento no es un mensaje de una persona
 * (los avisos de "entregado" y "leído" llegan por el mismo webhook).
 */
function waParsearEntrada(array $cuerpo): ?array
{
    $valor   = $cuerpo['entry'][0]['changes'][0]['value'] ?? null;
    $mensaje = $valor['messages'][0] ?? null;
    if (!$mensaje) return null;

    $entrada = [
        'id'       => (string) ($mensaje['id'] ?? ''),
        'telefono' => preg_replace('/\D/', '', (string) ($mensaje['from'] ?? '')),
        'texto'    => '',
        'opcion'   => '',
    ];
    if ($entrada['id'] === '' || $entrada['telefono'] === '') return null;

    switch ((string) ($mensaje['type'] ?? '')) {
        case 'text':
            $entrada['texto'] = (string) ($mensaje['text']['body'] ?? '');
            break;

        case 'interactive':
            $i = $mensaje['interactive'] ?? [];
            $r = $i['button_reply'] ?? $i['list_reply'] ?? [];
            $entrada['opcion'] = (string) ($r['id'] ?? '');
            $entrada['texto']  = (string) ($r['title'] ?? '');
            break;

        case 'button':   // respuesta a una plantilla
            $entrada['texto'] = (string) ($mensaje['button']['text'] ?? '');
            break;

        default:
            // Audio, imagen, ubicación, sticker: el bot no los entiende, pero
            // tiene que contestar algo en vez de quedarse mudo.
            $entrada['texto'] = '';
    }

    return $entrada;
}

/**
 * Marca un mensaje como atendido. Devuelve false si ya lo estaba.
 *
 * Meta reenvía el mismo mensaje si no recibe un 200 a tiempo. Sin esto, un
 * reintento vuelve a correr la conversación y puede crear la reserva dos veces.
 * Se apoya en la clave primaria: si el INSERT choca, ya se atendió.
 */
function waMensajeNuevo(string $waMessageId, string $telefono): bool
{
    try {
        $st = getDB()->prepare(
            'INSERT INTO bot_mensajes (wa_message_id, telefono) VALUES (:i, :t)'
        );
        $st->execute([':i' => $waMessageId, ':t' => $telefono]);
        return true;
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') return false;   // duplicado: ya atendido
        throw $e;
    }
}
