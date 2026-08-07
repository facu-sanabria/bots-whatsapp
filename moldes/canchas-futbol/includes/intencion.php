<?php
/**
 * La capa de IA: traduce un mensaje libre a parámetros.
 *
 * Entra sólo cuando el cliente escribe algo que el menú no cubre
 * ("tenés cancha el viernes a las 9?"). Devuelve un JSON con la intención y,
 * si los menciona, el recurso / la fecha / la hora / el código.
 *
 * REGLA DURA: acá NO se decide disponibilidad. Este archivo traduce lenguaje a
 * parámetros y nada más. Quién tiene lugar lo sigue decidiendo el motor, y
 * conversacion.php valida contra getSlotsDisponibles() antes de confirmar
 * cualquier cosa. Un modelo que "recuerde" que el viernes hay lugar y se lo
 * prometa al cliente es exactamente el error que este diseño evita.
 *
 * Sin ANTHROPIC_API_KEY configurada devuelve null y el bot cae al menú: la IA
 * es una mejora, no un requisito para que el bot funcione.
 */

require_once __DIR__ . '/motor.php';

/** Modelo de clasificación: barato y rápido, que es lo que pide esta tarea. */
const IA_MODELO      = 'claude-haiku-4-5';
const IA_MAX_TOKENS  = 256;
const IA_TIMEOUT     = 12;

/**
 * Interpreta un mensaje libre.
 *
 * @param string $mensaje Lo que escribió el cliente.
 * @param string $paso    En qué paso de la conversación está.
 * @return array|null     ['intencion'=>..., 'recurso_id'=>..., 'fecha'=>..., 'hora'=>..., 'codigo'=>...]
 *                        o null si la IA no está configurada o falló.
 */
function interpretarMensaje(string $mensaje, string $paso = 'menu'): ?array
{
    $mensaje = trim($mensaje);
    if ($mensaje === '' || mb_strlen($mensaje) > 400) return null;
    if (!defined('ANTHROPIC_API_KEY') || ANTHROPIC_API_KEY === '') return null;

    $pedir     = iaTransporte();
    $respuesta = $pedir($mensaje, $paso);
    if (!is_array($respuesta)) return null;

    return normalizarIntencion($respuesta);
}

/**
 * El transporte: la función que efectivamente consulta al modelo.
 * Pasarle una callable la reemplaza — es lo que hacen los tests, para verificar
 * las validaciones sin salir a la red.
 */
function iaTransporte(?callable $nuevo = null): callable
{
    static $t = null;
    if ($nuevo !== null) $t = $nuevo;
    if ($t === null)     $t = 'iaPedirPorCurl';
    return $t;
}

/**
 * El contexto que se le pasa al modelo: qué recursos existen y qué día es hoy.
 * Los nombres de las canchas van porque el cliente escribe "la 2" o "la techada";
 * la fecha va porque "el viernes" no significa nada sin saber qué día es hoy.
 *
 * NO se le pasa disponibilidad, a propósito.
 */
function iaContexto(): string
{
    $lineas = ['Hoy es ' . strtolower(fechaLegible(date('Y-m-d'))) . '.'];

    $recursos = getRecursos();
    if ($recursos) {
        $lineas[] = ucfirst(etiqueta('recurso_plural')) . ' del negocio:';
        foreach ($recursos as $r) {
            $lineas[] = '- id ' . (int) $r['id'] . ': ' . $r['nombre']
                . ' (' . substr((string) $r['hora_inicio'], 0, 5) . ' a ' . substr((string) $r['hora_fin'], 0, 5) . ')';
        }
    }

    return implode("\n", $lineas);
}

/** El esquema de la respuesta. Todo string y todo obligatorio: '' = no lo dijo. */
function iaEsquema(): array
{
    return [
        'type' => 'object',
        'properties' => [
            'intencion' => [
                'type' => 'string',
                'enum' => ['reservar', 'consultar', 'cancelar', 'hablar_humano', 'otro'],
                'description' => 'Qué quiere hacer. "otro" si no se entiende o no tiene que ver con turnos.',
            ],
            'recurso_id' => [
                'type' => 'string',
                'description' => 'El id de la cancha que nombró, o "" si no nombró ninguna.',
            ],
            'fecha' => [
                'type' => 'string',
                'description' => 'La fecha que pidió en formato AAAA-MM-DD, o "" si no dijo ninguna. Resolver "hoy", "mañana" y los días de la semana contra la fecha de hoy. Nunca una fecha pasada.',
            ],
            'hora' => [
                'type' => 'string',
                'description' => 'La hora que pidió en formato HH:MM de 24 horas, o "" si no dijo ninguna. "a las 9" de noche es 21:00.',
            ],
            'codigo' => [
                'type' => 'string',
                'description' => 'El código de reserva que mencionó (tipo RES-00042), o "" si no mencionó ninguno.',
            ],
        ],
        'required' => ['intencion', 'recurso_id', 'fecha', 'hora', 'codigo'],
        'additionalProperties' => false,
    ];
}

/** El pedido real a la API. Devuelve el array decodificado o null si algo falló. */
function iaPedirPorCurl(string $mensaje, string $paso): ?array
{
    $sistema = "Sos un clasificador dentro del bot de turnos de "
        . (string) cfg('identidad.nombre', 'un negocio') . ".\n"
        . "Tu única tarea es traducir lo que escribió el cliente a los campos del esquema.\n\n"
        . "NO decidís disponibilidad y NO contestás al cliente: otro sistema se encarga.\n"
        . "Nunca inventes una cancha, una fecha o una hora que el cliente no haya dicho: "
        . "si no lo dijo, el campo va vacío.\n\n"
        . iaContexto() . "\n\n"
        . "El cliente está en el paso '$paso' de la conversación.";

    $cuerpo = [
        'model'      => IA_MODELO,
        'max_tokens' => IA_MAX_TOKENS,
        'system'     => $sistema,
        'messages'   => [
            ['role' => 'user', 'content' => $mensaje],
        ],
        // Structured outputs: la respuesta viene como JSON válido contra el
        // esquema, sin tener que pedirlo por prompt ni parsear a mano.
        // Ojo: 'effort' NO va acá — Haiku 4.5 lo rechaza.
        'output_config' => [
            'format' => [
                'type'   => 'json_schema',
                'schema' => iaEsquema(),
            ],
        ],
    ];

    $ch = curl_init('https://api.anthropic.com/v1/messages');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => IA_TIMEOUT,
        CURLOPT_HTTPHEADER     => [
            'x-api-key: ' . ANTHROPIC_API_KEY,
            'anthropic-version: 2023-06-01',
            'content-type: application/json',
        ],
        CURLOPT_POSTFIELDS     => json_encode($cuerpo, JSON_UNESCAPED_UNICODE),
    ]);

    $crudo  = curl_exec($ch);
    $codigo = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error  = curl_error($ch);
    curl_close($ch);

    if ($crudo === false || $codigo >= 300) {
        // Que la IA falle no puede tumbar la conversación: se loguea y el bot
        // sigue con el menú.
        error_log('IA ' . $codigo . ': ' . ($error ?: (string) $crudo));
        return null;
    }

    $resp = json_decode((string) $crudo, true);
    if (!is_array($resp)) return null;

    // Una respuesta cortada por max_tokens deja el JSON a medias: se descarta.
    if (($resp['stop_reason'] ?? '') === 'max_tokens') {
        error_log('IA: respuesta cortada por max_tokens.');
        return null;
    }

    foreach ($resp['content'] ?? [] as $bloque) {
        if (($bloque['type'] ?? '') === 'text') {
            $datos = json_decode((string) $bloque['text'], true);
            return is_array($datos) ? $datos : null;
        }
    }
    return null;
}

/**
 * Limpia lo que devolvió el modelo y descarta lo que no resiste una validación.
 * Todo lo que sale de acá se vuelve a chequear contra el motor antes de usarse.
 */
function normalizarIntencion(array $datos): ?array
{
    $validas = ['reservar', 'consultar', 'cancelar', 'hablar_humano', 'otro'];
    $intencion = (string) ($datos['intencion'] ?? 'otro');
    if (!in_array($intencion, $validas, true)) $intencion = 'otro';

    $out = [
        'intencion'  => $intencion,
        'recurso_id' => null,
        'fecha'      => null,
        'hora'       => null,
        'codigo'     => null,
    ];

    // El recurso tiene que existir de verdad.
    $rid = (int) ($datos['recurso_id'] ?? 0);
    if ($rid > 0 && getRecurso($rid)) $out['recurso_id'] = $rid;

    // La fecha tiene que ser válida y no estar en el pasado.
    $fecha = (string) ($datos['fecha'] ?? '');
    if (validarFecha($fecha) && $fecha >= date('Y-m-d')) $out['fecha'] = $fecha;

    // La hora tiene que ser una hora de verdad. Que además esté libre lo decide
    // el motor, no esto.
    $hora = (string) ($datos['hora'] ?? '');
    if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $hora)) $out['hora'] = $hora;

    $codigo = strtoupper(trim((string) ($datos['codigo'] ?? '')));
    if (preg_match('/^[A-Z]{2,6}-?\d{3,8}$/', $codigo)) $out['codigo'] = $codigo;

    return $out;
}
