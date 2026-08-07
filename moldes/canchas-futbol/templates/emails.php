<?php
/**
 * Generadores de los 3 emails del sistema.
 * Cada función devuelve ['asunto' => ..., 'html' => ...].
 * $r = fila de la reserva + 'recurso_nombre'.
 */

require_once __DIR__ . '/email_layout.php';

/* Email 1 — Confirmación de la reserva */
function emailConfirmacion(array $r): array
{
    $nombre  = e((string) ($r['cliente_nombre'] ?? ''));
    $url     = e((string) cfg('identidad.sitio_url', ''));
    $negocio = (string) cfg('identidad.nombre', '');
    $detalle = emailDetalleReserva($r);
    $marca   = e((string) cfg('branding.color_primario', '#2e7d32'));
    $lReserva = e(etiqueta('reserva'));

    $ventana = (int) cfg('cancelacion.ventana_horas', 0);
    $avisoCancelacion = cfg('cancelacion.habilitada', true)
        ? '<p style="margin:18px 0 0;font-size:14px;line-height:1.6;color:#52647a;">'
          . '¿Necesitás cancelar? Entrá a <a href="' . $url . '" style="color:' . $marca . ';font-weight:600;">' . $url . '</a> '
          . 'con tu código de ' . $lReserva . ($ventana > 0 ? ", hasta <strong>{$ventana} hs antes</strong>" : '') . '.</p>'
        : '';

    $cuerpo = <<<HTML
<h1 style="margin:0 0 12px;font-size:22px;color:{$marca};">¡Reserva confirmada!</h1>
<p style="margin:0 0 14px;font-size:15px;line-height:1.6;">Hola <strong>{$nombre}</strong>, tu {$lReserva} quedó registrada. Estos son los detalles:</p>
{$detalle}
<p style="margin:14px 0 6px;font-size:14px;line-height:1.6;background:#e8f5ee;border-left:4px solid #2e9e6b;padding:12px 14px;border-radius:6px;">
  📌 Guardá tu <strong>código</strong>: con él podés consultar o cancelar la {$lReserva}.
</p>
{$avisoCancelacion}
HTML;

    return [
        'asunto' => '✅ Reserva confirmada — ' . $negocio,
        'html'   => emailLayout('Reserva confirmada', '#2e9e6b', $cuerpo),
    ];
}

/* Email 2 — Cancelación hecha por el cliente */
function emailCancelacionCliente(array $r): array
{
    $nombre   = e((string) ($r['cliente_nombre'] ?? ''));
    $url      = e((string) cfg('identidad.sitio_url', ''));
    $negocio  = (string) cfg('identidad.nombre', '');
    $detalle  = emailDetalleReserva($r);
    $marca    = e((string) cfg('branding.color_primario', '#2e7d32'));
    $lReserva = e(etiqueta('reserva'));

    $cuerpo = <<<HTML
<h1 style="margin:0 0 12px;font-size:22px;color:{$marca};">Reserva cancelada</h1>
<p style="margin:0 0 14px;font-size:15px;line-height:1.6;">Hola <strong>{$nombre}</strong>, confirmamos que tu {$lReserva} fue cancelada.</p>
{$detalle}
<p style="margin:18px 0 0;font-size:14px;line-height:1.6;color:#52647a;">
  Cuando quieras podés reservar de nuevo en
  <a href="{$url}" style="color:{$marca};font-weight:600;">{$url}</a>. ¡Te esperamos!
</p>
HTML;

    return [
        'asunto' => '❌ Reserva cancelada — ' . $negocio,
        'html'   => emailLayout('Reserva cancelada', '#c0392b', $cuerpo),
    ];
}

/* Email 3 — Cancelación hecha por el negocio */
function emailCancelacionNegocio(array $r): array
{
    $nombre    = e((string) ($r['cliente_nombre'] ?? ''));
    $url       = e((string) cfg('identidad.sitio_url', ''));
    $negocio   = (string) cfg('identidad.nombre', '');
    $telefono  = (string) cfg('identidad.telefono', '');
    $direccion = e((string) cfg('identidad.direccion', ''));
    $detalle   = emailDetalleReserva($r);
    $marca     = e((string) cfg('branding.color_primario', '#2e7d32'));
    $lReserva  = e(etiqueta('reserva'));

    $contacto = $telefono !== ''
        ? 'Para reprogramar, escribinos al <strong>' . e($telefono) . '</strong> o entrá a '
        : 'Para reprogramar, entrá a ';

    $cuerpo = <<<HTML
<h1 style="margin:0 0 12px;font-size:22px;color:{$marca};">Tu reserva fue cancelada</h1>
<p style="margin:0 0 14px;font-size:15px;line-height:1.6;">
  Hola <strong>{$nombre}</strong>, tuvimos que cancelar la siguiente {$lReserva}.
  <strong>Disculpá las molestias.</strong>
</p>
{$detalle}
<p style="margin:14px 0 6px;font-size:14px;line-height:1.6;background:#fdeeee;border-left:4px solid #c0392b;padding:12px 14px;border-radius:6px;">
  {$contacto}<a href="{$url}" style="color:{$marca};font-weight:600;">{$url}</a>.
</p>
<p style="margin:18px 0 0;font-size:13px;line-height:1.6;color:#52647a;">{$direccion}</p>
HTML;

    return [
        'asunto' => '⚠️ Tu reserva fue cancelada — ' . $negocio,
        'html'   => emailLayout('Reserva cancelada por el negocio', '#e67e22', $cuerpo),
    ];
}
