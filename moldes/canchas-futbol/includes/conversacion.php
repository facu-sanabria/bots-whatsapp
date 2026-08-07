<?php
/**
 * La conversación del bot: en qué paso va cada teléfono y qué contesta.
 *
 * NO habla con WhatsApp ni con la red. Recibe un mensaje ya parseado y
 * devuelve una lista de respuestas abstractas; quien las manda es wa.php (en
 * producción) o bin/simular-conversacion.php (para probar). Gracias a eso todo
 * el guion se puede correr y testear desde la consola, sin Meta y sin teléfono.
 *
 * Cada respuesta es uno de estos:
 *   ['tipo' => 'texto',   'texto' => '...']
 *   ['tipo' => 'botones', 'texto' => '...', 'opciones' => [['id'=>..,'titulo'=>..], ...]]   máx. 3
 *   ['tipo' => 'lista',   'texto' => '...', 'boton' => 'Ver', 'opciones' => [...]]          máx. 10
 */

require_once __DIR__ . '/reservas.php';
require_once __DIR__ . '/guion.php';
require_once __DIR__ . '/intencion.php';

/* --------------------------------------------------------------------------
 * Constructores de respuesta
 * ------------------------------------------------------------------------ */

function msgTexto(string $texto): array
{
    return ['tipo' => 'texto', 'texto' => $texto];
}

function msgBotones(string $texto, array $opciones): array
{
    // WhatsApp no acepta más de 3 botones. Si hay más, va como lista.
    if (count($opciones) > 3) {
        return msgLista($texto, 'Ver opciones', $opciones);
    }
    return ['tipo' => 'botones', 'texto' => $texto, 'opciones' => array_values($opciones)];
}

function msgLista(string $texto, string $boton, array $opciones): array
{
    $max = (int) cfg('bot.max_opciones', 10);
    return [
        'tipo'     => 'lista',
        'texto'    => $texto,
        'boton'    => $boton,
        'opciones' => array_slice(array_values($opciones), 0, $max),
    ];
}

/** Una opción de botón o de lista. */
function opcion(string $id, string $titulo, string $descripcion = ''): array
{
    $o = ['id' => $id, 'titulo' => $titulo];
    if ($descripcion !== '') $o['descripcion'] = $descripcion;
    return $o;
}

/* --------------------------------------------------------------------------
 * Sesión
 * ------------------------------------------------------------------------ */

/**
 * Trae la sesión del teléfono. Si venció, la devuelve en blanco: retomar un
 * turno a medias de hace dos días es peor que arrancar de nuevo.
 * El nombre sí se conserva — no tiene sentido preguntarlo cada vez.
 */
function sesionDe(string $telefono): array
{
    $pdo = getDB();
    $st  = $pdo->prepare('SELECT paso, datos, nombre, actualizado FROM bot_sesiones WHERE telefono = :t');
    $st->execute([':t' => $telefono]);
    $fila = $st->fetch();

    if (!$fila) {
        return ['paso' => 'inicio', 'datos' => [], 'nombre' => null, 'vencida' => false];
    }

    $minutos = (int) cfg('bot.sesion_expira_minutos', 30);
    $vencida = (time() - strtotime((string) $fila['actualizado'])) > $minutos * 60;

    return [
        'paso'    => $vencida ? 'inicio' : (string) $fila['paso'],
        'datos'   => $vencida ? [] : (json_decode((string) ($fila['datos'] ?? '{}'), true) ?: []),
        'nombre'  => $fila['nombre'] !== null ? (string) $fila['nombre'] : null,
        'vencida' => $vencida,
    ];
}

function guardarSesion(string $telefono, string $paso, array $datos, ?string $nombre = null): void
{
    $pdo = getDB();
    $st  = $pdo->prepare(
        'INSERT INTO bot_sesiones (telefono, paso, datos, nombre)
         VALUES (:t, :p, :d, :n)
         ON DUPLICATE KEY UPDATE paso = VALUES(paso), datos = VALUES(datos),
                                 nombre = COALESCE(VALUES(nombre), nombre)'
    );
    $st->execute([
        ':t' => $telefono,
        ':p' => $paso,
        ':d' => json_encode($datos, JSON_UNESCAPED_UNICODE),
        ':n' => $nombre,
    ]);
}

function limpiarSesion(string $telefono): void
{
    // Se guarda el nombre y se borra el resto: la próxima vez arranca limpio
    // pero sin volver a preguntar cómo se llama.
    guardarSesion($telefono, 'inicio', []);
}

/* --------------------------------------------------------------------------
 * Pantallas
 * ------------------------------------------------------------------------ */

function pantallaMenu(): array
{
    return msgBotones(texto('menu_titulo'), [
        opcion('menu:reservar', texto('menu_reservar')),
        opcion('menu:ver',      texto('menu_ver')),
        opcion('menu:cancelar', texto('menu_cancelar')),
    ]);
}

/**
 * Elegir recurso. Con una sola cancha no se pregunta: se sigue de largo, que
 * es lo que haría el dueño por teléfono.
 */
function pantallaRecurso(string $telefono, array $datos): array
{
    $recursos = getRecursos();

    if (!$recursos) {
        limpiarSesion($telefono);
        return [msgTexto(texto('sin_recursos', [
            'recurso_plural' => etiqueta('recurso', true),
        ]))];
    }

    if (count($recursos) === 1) {
        $datos['recurso_id']     = (int) $recursos[0]['id'];
        $datos['recurso_nombre'] = (string) $recursos[0]['nombre'];
        return pantallaDia($telefono, $datos);
    }

    $opciones = [];
    foreach ($recursos as $r) {
        $opciones[] = opcion(
            'r:' . $r['id'],
            (string) $r['nombre'],
            substr((string) $r['hora_inicio'], 0, 5) . ' a ' . substr((string) $r['hora_fin'], 0, 5)
        );
    }

    guardarSesion($telefono, 'recurso', $datos);
    return [msgLista(
        texto('elegir_recurso', ['recurso' => etiqueta('recurso')]),
        ucfirst(etiqueta('recurso_plural')),
        $opciones
    )];
}

/** Los próximos días que tengan al menos un horario libre. */
function pantallaDia(string $telefono, array $datos): array
{
    $recursoId = (int) $datos['recurso_id'];
    $dias      = (int) cfg('bot.dias_a_ofrecer', 7);
    $hoy       = date('Y-m-d');

    $opciones = [];
    for ($i = 0; $i < $dias * 2 && count($opciones) < (int) cfg('bot.max_opciones', 10); $i++) {
        $fecha = date('Y-m-d', strtotime("+$i day"));
        if (!getSlotsDisponibles($recursoId, $fecha)) continue;

        if ($fecha === $hoy)                                        $titulo = texto('dia_hoy');
        elseif ($fecha === date('Y-m-d', strtotime('+1 day')))      $titulo = texto('dia_manana');
        else                                                        $titulo = fechaCorta($fecha);

        $opciones[] = opcion('d:' . $fecha, $titulo);
    }

    if (!$opciones) {
        limpiarSesion($telefono);
        return [msgTexto(texto('sin_dias', ['dias' => $dias]))];
    }

    guardarSesion($telefono, 'dia', $datos);
    return [msgLista(texto('elegir_dia'), 'Ver días', $opciones)];
}

function pantallaHora(string $telefono, array $datos): array
{
    $slots = getSlotsDisponibles((int) $datos['recurso_id'], (string) $datos['fecha']);

    if (!$slots) {
        guardarSesion($telefono, 'dia', $datos);
        $r = pantallaDia($telefono, $datos);
        array_unshift($r, msgTexto(texto('sin_horas')));
        return $r;
    }

    $opciones = [];
    foreach ($slots as $h) {
        $opciones[] = opcion('h:' . $h, $h . ' hs');
    }

    guardarSesion($telefono, 'hora', $datos);
    return [msgLista(
        texto('elegir_hora', ['dia' => fechaCorta((string) $datos['fecha'])]),
        'Ver horarios',
        $opciones
    )];
}

function pantallaConfirmar(string $telefono, array $datos, ?string $nombre): array
{
    $cfgRec = getConfiguracionRecurso((int) $datos['recurso_id']);
    $precio = (float) ($cfgRec['precio'] ?? 0);

    guardarSesion($telefono, 'confirmar', $datos, $nombre);

    return [msgBotones(
        texto('confirmar', [
            'recurso' => $datos['recurso_nombre'],
            'dia'     => fechaCorta((string) $datos['fecha']),
            'hora'    => substr((string) $datos['hora'], 0, 5),
            'nombre'  => (string) $nombre,
            'precio'  => textoPrecio($precio),
        ]),
        [
            opcion('si', texto('confirmar_si')),
            opcion('no', texto('confirmar_no')),
        ]
    )];
}

/** "Sábado 9 de agosto" — sin el año, que en un chat sobra. */
function fechaCorta(string $fecha): string
{
    $largo = fechaLegible($fecha);
    return preg_replace('/ de \d{4}$/', '', $largo);
}

/* --------------------------------------------------------------------------
 * Acciones
 * ------------------------------------------------------------------------ */

function accionReservar(string $telefono, array $datos, ?string $nombre): array
{
    $r = crearReserva([
        'recurso_id' => (int) $datos['recurso_id'],
        'nombre'     => (string) $nombre,
        'telefono'   => $telefono,
        'fecha'      => (string) $datos['fecha'],
        'hora'       => (string) $datos['hora'],
        'notas'      => 'Reservado por WhatsApp',
    ]);

    if (!$r['ok']) {
        // El horario se ocupó entre que lo eligió y confirmó: se vuelve a
        // ofrecer el día en vez de dejarlo en un error sin salida.
        limpiarSesion($telefono);
        $datosLimpio = ['recurso_id' => $datos['recurso_id'], 'recurso_nombre' => $datos['recurso_nombre']];
        $respuestas  = [msgTexto(texto('ocupado'))];
        return array_merge($respuestas, pantallaDia($telefono, $datosLimpio));
    }

    limpiarSesion($telefono);
    $reserva = $r['reserva'];

    $respuestas = [msgTexto(texto('reservado', [
        'nombre'  => (string) $nombre,
        'recurso' => (string) $reserva['recurso_nombre'],
        'dia'     => fechaCorta((string) $reserva['fecha']),
        'hora'    => substr((string) $reserva['hora'], 0, 5),
        'codigo'  => (string) $reserva['codigo_reserva'],
    ]))];

    // Avisos al dueño: se devuelven como respuestas dirigidas, para que el
    // transporte las mande a otro número.
    foreach ((array) cfg('bot.avisar_a', []) as $destino) {
        $destino = preg_replace('/\D/', '', (string) $destino);
        if ($destino === '') continue;
        $respuestas[] = [
            'tipo'  => 'texto',
            'para'  => $destino,
            'texto' => texto('aviso_dueno', [
                'recurso'  => (string) $reserva['recurso_nombre'],
                'dia'      => fechaCorta((string) $reserva['fecha']),
                'hora'     => substr((string) $reserva['hora'], 0, 5),
                'nombre'   => (string) $nombre,
                'telefono' => $telefono,
                'codigo'   => (string) $reserva['codigo_reserva'],
            ]),
        ];
    }

    return $respuestas;
}

function accionMostrarTurno(string $telefono, string $codigo, bool $paraCancelar): array
{
    $reserva = buscarReservasActivasPorCodigo(strtoupper(trim($codigo)));

    if (!$reserva) {
        return [msgTexto(texto('no_encontrado'))];
    }

    $resumen = texto('tu_turno', [
        'recurso' => (string) $reserva['recurso_nombre'],
        'dia'     => fechaCorta((string) $reserva['fecha']),
        'hora'    => substr((string) $reserva['hora'], 0, 5),
        'codigo'  => (string) $reserva['codigo_reserva'],
    ]);

    if (!$paraCancelar) {
        limpiarSesion($telefono);
        return [msgTexto($resumen)];
    }

    guardarSesion($telefono, 'cancelar_confirmar', ['reserva_id' => (int) $reserva['id']]);
    return [
        msgTexto($resumen),
        msgBotones(texto('cancelar_pregunta'), [
            opcion('si', texto('cancelar_si')),
            opcion('no', texto('cancelar_no')),
        ]),
    ];
}

function accionCancelar(string $telefono, int $reservaId): array
{
    limpiarSesion($telefono);

    // La ventana de cancelación la define el negocio: cancelar media hora
    // antes le deja la cancha vacía.
    $horas = (int) cfg('cancelacion.ventana_horas', 0);
    if (cfg('cancelacion.habilitada', true) !== true) {
        return [msgTexto(texto('derivar', [
            'negocio'  => (string) cfg('identidad.nombre', ''),
            'telefono' => (string) cfg('identidad.telefono', ''),
        ]))];
    }

    $reserva = getReservaCompleta(getDB(), $reservaId);
    if ($reserva && $horas > 0) {
        $cuando = strtotime($reserva['fecha'] . ' ' . $reserva['hora']);
        if ($cuando - time() < $horas * 3600) {
            return [msgTexto(texto('cancelar_tarde', ['horas' => $horas]))];
        }
    }

    $r = cancelarReserva($reservaId, 'cliente');
    return [msgTexto($r['ok'] ? texto('cancelado') : texto('error_reserva'))];
}

/* --------------------------------------------------------------------------
 * La rama de IA
 *
 * Se intenta sólo cuando el cliente escribió texto libre en vez de tocar una
 * opción. Si no hay API key, o el modelo no entendió, devuelve null y el
 * despachador sigue con el menú de siempre.
 * ------------------------------------------------------------------------ */

function intentarConIA(string $telefono, string $txt, string $paso, array $datos, ?string $nombre): ?array
{
    if ($txt === '') return null;

    $ia = interpretarMensaje($txt, $paso);
    if ($ia === null || $ia['intencion'] === 'otro') return null;

    if ($ia['intencion'] === 'hablar_humano') {
        limpiarSesion($telefono);
        return [msgTexto(texto('derivar', [
            'negocio'  => (string) cfg('identidad.nombre', ''),
            'telefono' => (string) cfg('identidad.telefono', ''),
        ]))];
    }

    if ($ia['intencion'] === 'consultar' || $ia['intencion'] === 'cancelar') {
        $esCancelar = $ia['intencion'] === 'cancelar';
        if ($ia['codigo'] !== null) {
            return accionMostrarTurno($telefono, $ia['codigo'], $esCancelar);
        }
        guardarSesion($telefono, 'codigo', ['accion' => $esCancelar ? 'cancelar' : 'ver']);
        return [msgTexto(texto('pedir_codigo'))];
    }

    /* --- reservar: se avanza hasta donde alcancen los datos --- */

    if ($ia['recurso_id'] !== null) {
        $r = getRecurso($ia['recurso_id']);
        if ($r) {
            $datos['recurso_id']     = (int) $r['id'];
            $datos['recurso_nombre'] = (string) $r['nombre'];
        }
    }
    if (empty($datos['recurso_id'])) {
        return pantallaRecurso($telefono, $datos);
    }

    if ($ia['fecha'] !== null) $datos['fecha'] = $ia['fecha'];
    if (empty($datos['fecha'])) {
        return pantallaDia($telefono, $datos);
    }

    if ($ia['hora'] === null) {
        return pantallaHora($telefono, $datos);
    }

    // Acá está el punto del diseño: la hora la propuso el modelo, así que se
    // pregunta al motor si de verdad está libre antes de ofrecérsela a nadie.
    if (!in_array($ia['hora'], getSlotsDisponibles((int) $datos['recurso_id'], (string) $datos['fecha']), true)) {
        $r = pantallaHora($telefono, $datos);
        array_unshift($r, msgTexto(texto('ocupado')));
        return $r;
    }

    $datos['hora'] = $ia['hora'];
    if ($nombre === null || $nombre === '') {
        guardarSesion($telefono, 'nombre', $datos);
        return [msgTexto(texto('pedir_nombre'))];
    }
    return pantallaConfirmar($telefono, $datos, $nombre);
}

/* --------------------------------------------------------------------------
 * El despachador
 * ------------------------------------------------------------------------ */

/**
 * Procesa un mensaje entrante y devuelve las respuestas a mandar.
 *
 * $entrada = ['texto' => 'lo que escribió', 'opcion' => 'id del botón/lista']
 * El id de opción manda: si el cliente tocó un botón, no hace falta interpretar
 * nada.
 */
function procesarMensaje(string $telefono, array $entrada): array
{
    $sesion = sesionDe($telefono);
    $paso   = $sesion['paso'];
    $datos  = $sesion['datos'];
    $nombre = $sesion['nombre'];

    $opcionId = trim((string) ($entrada['opcion'] ?? ''));
    $txt      = trim((string) ($entrada['texto'] ?? ''));

    $previas = [];
    if ($sesion['vencida']) $previas[] = msgTexto(texto('sesion_vencida'));

    // Palabras que siempre vuelven al principio, en cualquier paso.
    if ($opcionId === '' && preg_match('/^(hola|menu|menú|inicio|empezar|volver|cancelar todo)$/i', $txt)) {
        limpiarSesion($telefono);
        guardarSesion($telefono, 'menu', []);
        return array_merge($previas, [
            msgTexto(texto('bienvenida', ['negocio' => (string) cfg('identidad.nombre', '')])),
            pantallaMenu(),
        ]);
    }

    switch ($paso) {

        case 'inicio':
            guardarSesion($telefono, 'menu', []);
            return array_merge($previas, [
                msgTexto(texto('bienvenida', ['negocio' => (string) cfg('identidad.nombre', '')])),
                pantallaMenu(),
            ]);

        case 'menu':
            if ($opcionId === 'menu:reservar') {
                return array_merge($previas, pantallaRecurso($telefono, []));
            }
            if ($opcionId === 'menu:ver' || $opcionId === 'menu:cancelar') {
                guardarSesion($telefono, 'codigo', ['accion' => $opcionId === 'menu:cancelar' ? 'cancelar' : 'ver']);
                return array_merge($previas, [msgTexto(texto('pedir_codigo'))]);
            }
            if ($opcionId === '') {
                $ia = intentarConIA($telefono, $txt, $paso, [], $nombre);
                if ($ia !== null) return array_merge($previas, $ia);
            }
            return array_merge($previas, [msgTexto(texto('no_entiendo')), pantallaMenu()]);

        case 'recurso':
            if (str_starts_with($opcionId, 'r:')) {
                $id = (int) substr($opcionId, 2);
                $r  = getRecurso($id);
                if ($r) {
                    $datos['recurso_id']     = $id;
                    $datos['recurso_nombre'] = (string) $r['nombre'];
                    return array_merge($previas, pantallaDia($telefono, $datos));
                }
            }
            if ($opcionId === '') {
                $ia = intentarConIA($telefono, $txt, $paso, $datos, $nombre);
                if ($ia !== null) return array_merge($previas, $ia);
            }
            return array_merge($previas, [msgTexto(texto('no_entiendo'))], pantallaRecurso($telefono, $datos));

        case 'dia':
            if (str_starts_with($opcionId, 'd:')) {
                $fecha = substr($opcionId, 2);
                if (validarFecha($fecha)) {
                    $datos['fecha'] = $fecha;
                    return array_merge($previas, pantallaHora($telefono, $datos));
                }
            }
            if ($opcionId === '') {
                $ia = intentarConIA($telefono, $txt, $paso, $datos, $nombre);
                if ($ia !== null) return array_merge($previas, $ia);
            }
            return array_merge($previas, [msgTexto(texto('no_entiendo'))], pantallaDia($telefono, $datos));

        case 'hora':
            if (str_starts_with($opcionId, 'h:')) {
                $hora = substr($opcionId, 2);
                // Se revalida contra el motor: el id vino del cliente y pudo
                // llegar tarde, con el horario ya tomado.
                if (in_array($hora, getSlotsDisponibles((int) $datos['recurso_id'], (string) $datos['fecha']), true)) {
                    $datos['hora'] = $hora;
                    if ($nombre === null || $nombre === '') {
                        guardarSesion($telefono, 'nombre', $datos);
                        return array_merge($previas, [msgTexto(texto('pedir_nombre'))]);
                    }
                    return array_merge($previas, pantallaConfirmar($telefono, $datos, $nombre));
                }
                return array_merge($previas, [msgTexto(texto('ocupado'))], pantallaHora($telefono, $datos));
            }
            if ($opcionId === '') {
                $ia = intentarConIA($telefono, $txt, $paso, $datos, $nombre);
                if ($ia !== null) return array_merge($previas, $ia);
            }
            return array_merge($previas, [msgTexto(texto('no_entiendo'))], pantallaHora($telefono, $datos));

        case 'nombre':
            if (mb_strlen($txt) < 2) {
                return array_merge($previas, [msgTexto(texto('nombre_corto'))]);
            }
            return array_merge($previas, pantallaConfirmar($telefono, $datos, mb_substr($txt, 0, 150)));

        case 'confirmar':
            if ($opcionId === 'si') {
                return array_merge($previas, accionReservar($telefono, $datos, $nombre));
            }
            if ($opcionId === 'no') {
                limpiarSesion($telefono);
                guardarSesion($telefono, 'menu', []);
                return array_merge($previas, [pantallaMenu()]);
            }
            return array_merge($previas, [msgTexto(texto('no_entiendo'))], pantallaConfirmar($telefono, $datos, $nombre));

        case 'codigo':
            if ($txt === '') {
                return array_merge($previas, [msgTexto(texto('pedir_codigo'))]);
            }
            return array_merge($previas, accionMostrarTurno(
                $telefono,
                $txt,
                ($datos['accion'] ?? 'ver') === 'cancelar'
            ));

        case 'cancelar_confirmar':
            if ($opcionId === 'si') {
                return array_merge($previas, accionCancelar($telefono, (int) $datos['reserva_id']));
            }
            if ($opcionId === 'no') {
                limpiarSesion($telefono);
                return array_merge($previas, [msgTexto(texto('no_cancelado'))]);
            }
            return array_merge($previas, [msgTexto(texto('no_entiendo'))]);
    }

    // Paso desconocido: se reinicia en vez de dejar la conversación trabada.
    limpiarSesion($telefono);
    guardarSesion($telefono, 'menu', []);
    return array_merge($previas, [msgTexto(texto('reiniciar')), pantallaMenu()]);
}
