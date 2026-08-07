<?php
/**
 * Todo lo que el bot dice, en un solo lugar.
 *
 * El guion se corrige muchas más veces que la máquina de estados: separarlo
 * permite retocar una frase sin tocar la lógica, y que un cliente pise un texto
 * desde su negocio.php sin bifurcar el molde.
 *
 * Cada texto se pide con texto('clave', ['variable' => 'valor']). Las variables
 * se escriben {asi} y se reemplazan al vuelo.
 *
 * Reglas del guion — ver GUION.md:
 *   - Tuteo rioplatense, como atiende el dueño de la cancha.
 *   - Mensajes cortos: en el celular, cuatro líneas ya es un scroll.
 *   - Nunca dos preguntas en un mismo mensaje.
 *   - Sin emojis decorativos. Uno solo, y solo cuando marca un estado.
 */

require_once __DIR__ . '/perfil.php';

/**
 * Los textos por defecto del molde.
 * cfg('guion.<clave>') los pisa: así un cliente cambia el saludo sin tocar
 * este archivo.
 */
function guionBase(): array
{
    return [
        /* ---------- Entrada ---------- */
        'bienvenida' =>
            "Hola! Soy el asistente de {negocio}.\n" .
            "Puedo tomarte un turno, mostrarte el que ya tenés o cancelarlo.",

        'menu_titulo'    => '¿Qué querés hacer?',
        'menu_reservar'  => 'Reservar un turno',
        'menu_ver'       => 'Ver mi turno',
        'menu_cancelar'  => 'Cancelar un turno',

        /* ---------- Elegir recurso ---------- */
        'elegir_recurso'      => '¿Qué {recurso} querés?',
        'elegir_recurso_una'  => 'Tenemos una sola {recurso}: {nombre}.',
        'sin_recursos'        => 'Ahora mismo no hay {recurso_plural} cargadas. Escribinos y lo vemos.',

        /* ---------- Elegir día ---------- */
        'elegir_dia'      => '¿Para qué día?',
        'dia_hoy'         => 'Hoy',
        'dia_manana'      => 'Mañana',
        'sin_dias'        => 'No me quedan días con lugar en los próximos {dias} días. Probá más adelante o escribinos.',

        /* ---------- Elegir hora ---------- */
        'elegir_hora'     => 'Horarios libres para el {dia}:',
        'sin_horas'       => 'Ese día ya está completo. ¿Probamos otro?',
        'mas_horarios'    => 'Ver más horarios',

        /* ---------- Nombre ---------- */
        'pedir_nombre'    => '¿A nombre de quién lo pongo?',
        'nombre_corto'    => 'Necesito un nombre para anotarlo. ¿Cómo te llamás?',

        /* ---------- Confirmar ---------- */
        'confirmar' =>
            "Te confirmo:\n" .
            "{recurso} · {dia} · {hora}\n" .
            "A nombre de {nombre}\n" .
            "{precio}",
        'confirmar_si'    => 'Confirmar',
        'confirmar_no'    => 'Cambiar algo',

        'precio_senia'    => 'Sale {total}. Se abona {senia} de seña.',
        'precio_total'    => 'Sale {total}.',
        'precio_ninguno'  => '',

        /* ---------- Resultado ---------- */
        'reservado' =>
            "✅ Listo, {nombre}. Turno confirmado.\n\n" .
            "{recurso}\n{dia} a las {hora}\n" .
            "Código: {codigo}\n\n" .
            "Mostrá el código al llegar.",

        'ocupado'         => 'Justo te ganaron de mano ese horario. ¿Elegimos otro?',
        'error_reserva'   => 'No pude registrar el turno. Probá de nuevo en un minuto.',

        /* ---------- Ver / cancelar ---------- */
        'pedir_codigo'    => 'Pasame el código del turno (te llegó cuando reservaste, tipo RES-00042).',
        'no_encontrado'   => 'No encuentro un turno activo con ese código. Fijate que esté bien escrito.',
        'tu_turno' =>
            "Tu turno:\n" .
            "{recurso}\n{dia} a las {hora}\n" .
            "Código: {codigo}",
        'cancelar_pregunta' => '¿Cancelo este turno? No se puede deshacer.',
        'cancelar_si'     => 'Sí, cancelar',
        'cancelar_no'     => 'No, dejalo',
        'cancelado'       => 'Turno cancelado. Cuando quieras sacás otro.',
        'cancelar_tarde'  => 'Ese turno ya no se puede cancelar por acá: faltan menos de {horas} horas. Escribinos y lo vemos.',
        'no_cancelado'    => 'Lo dejo como está.',

        /* ---------- Salidas ---------- */
        'no_entiendo'     => 'No te seguí. Elegí una de las opciones y seguimos.',
        'reiniciar'       => 'Volvemos a empezar.',
        'sesion_vencida'  => 'Pasó un rato y perdí el hilo, así que arranco de nuevo.',
        'derivar' =>
            "Para eso es mejor que hables con {negocio} directamente:\n{telefono}",
        'despedida'       => 'Listo. Cualquier cosa escribime.',

        /* ---------- Aviso al dueño ---------- */
        'aviso_dueno' =>
            "Turno nuevo por WhatsApp\n" .
            "{recurso} · {dia} {hora}\n" .
            "{nombre} · {telefono}\n" .
            "Código: {codigo}",
    ];
}

/**
 * Devuelve un texto del guion con las variables reemplazadas.
 * cfg('guion.<clave>') gana sobre el default del molde.
 */
function texto(string $clave, array $vars = []): string
{
    $base = guionBase();
    $t    = (string) cfg('guion.' . $clave, $base[$clave] ?? '');

    if ($t === '' || !$vars) return trim($t);

    $buscar    = array_map(static fn($k) => '{' . $k . '}', array_keys($vars));
    $reemplazo = array_map(static fn($v) => (string) $v, array_values($vars));

    // Una línea que quedó vacía porque su variable vino vacía (el precio cuando
    // el negocio no cobra seña) no tiene que dejar un renglón en blanco.
    $salida = str_replace($buscar, $reemplazo, $t);
    return trim(preg_replace("/\n{3,}/", "\n\n", $salida));
}

/**
 * La línea de precio según cómo cobre el negocio.
 * Devuelve '' si no cobra nada, y entonces no se muestra.
 */
function textoPrecio(float $total): string
{
    if ($total <= 0) return '';

    $modo  = (string) cfg('pago.modo', 'ninguno');
    $senia = (float) cfg('pago.senia_monto', 0);

    if ($modo === 'senia' && $senia > 0) {
        return texto('precio_senia', [
            'total' => formatoPrecio($total),
            'senia' => formatoPrecio($senia),
        ]);
    }
    // 'senia' sin monto cargado cae acá a propósito: el negocio cobra algo,
    // así que callar el precio es peor que mostrar el total.
    if ($modo === 'total' || $modo === 'senia') {
        return texto('precio_total', ['total' => formatoPrecio($total)]);
    }
    return texto('precio_ninguno');
}
