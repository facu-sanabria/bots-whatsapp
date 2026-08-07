<?php
/**
 * Layout base para los emails. Recibe $titulo, $color (acento) y $cuerpo (HTML).
 * Devuelve el HTML completo del email.
 * La identidad y los colores salen del perfil del negocio (preset + negocio.php).
 */

require_once __DIR__ . '/../includes/motor.php';

function emailLayout(string $titulo, string $color, string $cuerpo): string
{
    $nombre    = e((string) cfg('identidad.nombre', ''));
    $direccion = e((string) cfg('identidad.direccion', ''));
    $telefono  = e((string) cfg('identidad.telefono', ''));
    $marca     = e((string) cfg('branding.color_primario', '#2e7d32'));

    // Línea de contacto: se arma solo con lo que el negocio tenga cargado.
    $contacto = implode(' · ', array_filter([$direccion, $telefono]));
    $pieDir   = $direccion !== '' ? $direccion . '<br>' : '';
    $pieTel   = $telefono !== '' ? 'Tel: ' . $telefono : '';

    return <<<HTML
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>{$titulo}</title>
</head>
<body style="margin:0;padding:0;background:#eef2f6;font-family:Arial,Helvetica,sans-serif;color:#1f2d3d;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#eef2f6;padding:24px 0;">
    <tr><td align="center">
      <table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;border-radius:14px;overflow:hidden;box-shadow:0 6px 18px rgba(31,45,61,.08);">

        <!-- Header -->
        <tr><td style="background:{$marca};padding:28px 32px;">
          <div style="color:#ffffff;font-size:20px;font-weight:700;letter-spacing:.3px;">{$nombre}</div>
          <div style="color:#e6f0e8;font-size:13px;margin-top:4px;">{$contacto}</div>
        </td></tr>

        <!-- Barra de acento -->
        <tr><td style="height:5px;background:{$color};font-size:0;line-height:0;">&nbsp;</td></tr>

        <!-- Cuerpo -->
        <tr><td style="padding:32px;">
          {$cuerpo}
        </td></tr>

        <!-- Footer -->
        <tr><td style="background:#f4f7fa;padding:20px 32px;border-top:1px solid #e3eaf1;">
          <div style="font-size:12px;color:#6b7c8f;line-height:1.6;">
            {$nombre}<br>
            {$pieDir}
            {$pieTel}
          </div>
          <div style="font-size:11px;color:#9aa9b8;margin-top:10px;">
            Este es un mensaje automático, por favor no respondas a este correo.
          </div>
        </td></tr>

      </table>
    </td></tr>
  </table>
</body>
</html>
HTML;
}

/** Tarjeta con los detalles de la reserva (reutilizada por los 3 emails). */
function emailDetalleReserva(array $r): string
{
    $marca   = e((string) cfg('branding.color_primario', '#2e7d32'));
    $recurso = e((string) ($r['recurso_nombre'] ?? ''));
    $fecha   = e(fechaLegible((string) $r['fecha']));
    $hora    = e(horaLegible((string) $r['hora']));
    $codigo  = e((string) ($r['codigo_reserva'] ?? ''));
    $lRec    = e(ucfirst(etiqueta('recurso')));

    $tel = e((string) ($r['telefono'] ?? ''));
    $filaTel = !empty($r['telefono'])
        ? "<tr><td style=\"padding:5px 0;color:#6b7c8f;\">Teléfono</td><td style=\"padding:5px 0;font-weight:600;\">{$tel}</td></tr>"
        : '';

    $notas = e((string) ($r['notas'] ?? ''));
    $filaNotas = !empty($r['notas'])
        ? "<tr><td style=\"padding:5px 0;color:#6b7c8f;\">Notas</td><td style=\"padding:5px 0;font-weight:600;\">{$notas}</td></tr>"
        : '';

    return <<<HTML
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f7fa;border:1px solid #e3eaf1;border-radius:10px;margin:18px 0;">
  <tr><td style="padding:18px 20px;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:14px;color:#1f2d3d;">
      <tr><td style="padding:5px 0;color:#6b7c8f;width:40%;">{$lRec}</td><td style="padding:5px 0;font-weight:600;">{$recurso}</td></tr>
      <tr><td style="padding:5px 0;color:#6b7c8f;">Fecha</td><td style="padding:5px 0;font-weight:600;">{$fecha}</td></tr>
      <tr><td style="padding:5px 0;color:#6b7c8f;">Hora</td><td style="padding:5px 0;font-weight:600;">{$hora}</td></tr>
      {$filaTel}
      {$filaNotas}
      <tr><td style="padding:5px 0;color:#6b7c8f;">Código</td><td style="padding:5px 0;"><span style="background:{$marca};color:#fff;padding:4px 10px;border-radius:6px;font-weight:700;letter-spacing:.5px;">{$codigo}</span></td></tr>
    </table>
  </td></tr>
</table>
HTML;
}
