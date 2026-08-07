<?php
/**
 * Helpers de presentación del panel del dueño (marca y colores).
 * El bot no los usa: la conversación de WhatsApp no dibuja HTML.
 */

require_once __DIR__ . '/motor.php';
/**
 * Marca del negocio para los headers: la imagen de cfg('branding.logo') si hay,
 * si no el emoji del rubro. $clases son las clases del contenedor.
 */
function marcaHtml(string $clases = 'brand-logo'): string
{
    $logo = (string) cfg('branding.logo', '');
    $alt  = e((string) cfg('identidad.nombre', ''));

    if ($logo !== '') {
        // .con-logo le pone fondo claro: un logo de color sobre el header
        // teñido con la marca se perdería.
        return '<div class="' . e($clases) . ' con-logo" aria-hidden="true">'
            . '<img class="brand-img" src="' . e($logo) . '" alt="' . $alt . '"></div>';
    }
    return '<div class="' . e($clases) . '" aria-hidden="true">'
        . e((string) cfg('branding.emoji', '⚽')) . '</div>';
}

/** Mezcla un color #rrggbb con blanco. $ratio 0 = igual, 1 = blanco. */
function aclararColor(string $hex, float $ratio): string
{
    $hex = ltrim(trim($hex), '#');
    if (strlen($hex) === 3) {
        $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
    }
    if (!preg_match('/^[0-9a-fA-F]{6}$/', $hex)) return '#ffffff';

    $out = '#';
    foreach ([0, 2, 4] as $i) {
        $c = hexdec(substr($hex, $i, 2));
        $out .= str_pad(dechex((int) round($c + (255 - $c) * $ratio)), 2, '0', STR_PAD_LEFT);
    }
    return $out;
}

/** Mezcla un color #rrggbb con negro. $ratio 0 = igual, 1 = negro. */
function oscurecerColor(string $hex, float $ratio): string
{
    $hex = ltrim(trim($hex), '#');
    if (strlen($hex) === 3) {
        $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
    }
    if (!preg_match('/^[0-9a-fA-F]{6}$/', $hex)) return '#000000';

    $out = '#';
    foreach ([0, 2, 4] as $i) {
        $c = hexdec(substr($hex, $i, 2));
        $out .= str_pad(dechex((int) round($c * (1 - $ratio))), 2, '0', STR_PAD_LEFT);
    }
    return $out;
}

/** Devuelve "r, g, b" de un #rrggbb, para usar dentro de rgba() en CSS. */
function rgbCanal(string $hex): string
{
    $hex = ltrim(trim($hex), '#');
    if (strlen($hex) === 3) {
        $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
    }
    if (!preg_match('/^[0-9a-fA-F]{6}$/', $hex)) return '0, 0, 0';

    return hexdec(substr($hex, 0, 2)) . ', ' . hexdec(substr($hex, 2, 2)) . ', ' . hexdec(substr($hex, 4, 2));
}

/**
 * CSS de marca para el <head>. Pisa las variables heredadas de la paleta base
 * (--azul, --celeste…) con los colores del negocio, así todo el sitio —botones,
 * acentos, fondos suaves— queda en la marca del cliente.
 *
 * El sitio público se apoya además en una paleta nocturna fija (--noche,
 * --cancha, --cal) que NO se rebrandea: es el escenario sobre el que la marca
 * del cliente entra como un solo acento. Un color de marca inundando todo es
 * justamente lo que hace que una página parezca una plantilla.
 */
function brandingCss(): string
{
    $primario   = (string) cfg('branding.color_primario', '#2e7d32');
    $secundario = (string) cfg('branding.color_secundario', '#1b5e20');

    return ':root{'
        . '--brand:' . e($primario) . ';'
        . '--brand-dark:' . e($secundario) . ';'
        . '--brand-rgb:' . e(rgbCanal($primario)) . ';'
        . '--brand-hondo:' . e(oscurecerColor($primario, 0.72)) . ';'
        // Un verde de marca claro no tiene contraste suficiente como texto
        // sobre blanco: --brand-fuerte es la versión legible, --brand-suave el
        // relleno de los estados "disponible".
        . '--brand-fuerte:' . e(oscurecerColor($primario, 0.42)) . ';'
        . '--brand-suave:' . e(aclararColor($primario, 0.84)) . ';'
        . '--brand-tenue:' . e(aclararColor($primario, 0.92)) . ';'
        . '--azul:var(--brand);--azul-claro:var(--brand-dark);'
        . '--celeste:var(--brand-dark);'
        . '--celeste-soft:' . e(aclararColor($primario, 0.86)) . ';'
        . '}';
}
