<?php
/**
 * Preset del rubro "canchas de futbol" para el bot de WhatsApp.
 * Valores por defecto. negocio.php los pisa (array_replace_recursive).
 * Devuelve un array; lo consume perfil.php.
 */
return [
    'rubro' => 'canchas-futbol',
    'labels' => [
        'recurso'        => 'cancha',
        'recurso_plural' => 'canchas',
        'cliente'        => 'cliente',
        'cliente_plural' => 'clientes',
        'reserva'        => 'reserva',
        'reserva_plural' => 'reservas',
    ],
    'slot' => [
        'intervalo_minutos' => 60,
    ],
    'pago' => [
        'modo'        => 'senia',   // 'senia' | 'total' | 'ninguno'
        'senia_monto' => 0,
    ],
    'cancelacion' => [
        'habilitada'    => true,
        'ventana_horas' => 2,
    ],
    'feriados' => [
        // Las canchas abren los feriados (a diferencia de un consultorio).
        'cierra' => false,
    ],
    // Por WhatsApp el teléfono ya viene con el mensaje y el email no se pide:
    // cada dato extra que hay que tipear es gente que abandona la conversación.
    'formulario_campos' => ['nombre'],
    'admin_campos'      => ['telefono', 'fecha', 'hora', 'recurso', 'estado'],

    'bot' => [
        // Cuánto dura una conversación a medias antes de empezar de cero.
        // Si alguien abandona y vuelve a los dos días, retomar un turno que ya
        // no existe es peor que arrancar de nuevo.
        'sesion_expira_minutos' => 30,
        // Cuántos días para adelante se ofrecen al elegir fecha.
        'dias_a_ofrecer'        => 7,
        // Máximo de opciones por lista de WhatsApp (el límite de Meta es 10).
        'max_opciones'          => 10,
        // Teléfonos del dueño, con código de país y sin signos. Reciben aviso
        // de cada reserva nueva.
        'avisar_a'              => [],
    ],

    'branding' => [
        'color_primario'   => '#2e7d32',
        'color_secundario' => '#1b5e20',
        'logo'             => '',
        'emoji'            => '⚽',
    ],
];
