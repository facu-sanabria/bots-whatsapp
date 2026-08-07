<?php
/**
 * Resuelve la configuración del negocio.
 * Mezcla preset.php (defaults del rubro) con negocio.php (específico del cliente);
 * negocio.php tiene prioridad. Expone cfg() y etiqueta().
 */

function perfil(): array
{
    static $p = null;
    if ($p === null) {
        $preset  = require __DIR__ . '/preset.php';
        $negFile = __DIR__ . '/negocio.php';
        $negocio = file_exists($negFile) ? (require $negFile) : [];
        $p = array_replace_recursive($preset, is_array($negocio) ? $negocio : []);

        // Gancho para los tests: permite probar configuraciones de cliente
        // (una seña, los teléfonos del dueño) sin escribir un negocio.php.
        // En producción nunca está definida.
        if (defined('PERFIL_EXTRA') && is_array(PERFIL_EXTRA)) {
            $p = array_replace_recursive($p, PERFIL_EXTRA);
        }
    }
    return $p;
}

/**
 * Lee un valor por ruta con puntos: cfg('pago.modo').
 * Devuelve $default si la ruta no existe.
 */
function cfg(string $ruta, $default = null)
{
    $nodo = perfil();
    foreach (explode('.', $ruta) as $k) {
        if (!is_array($nodo) || !array_key_exists($k, $nodo)) {
            return $default;
        }
        $nodo = $nodo[$k];
    }
    return $nodo;
}

/**
 * Devuelve la etiqueta de vocabulario del rubro. etiqueta('recurso') => 'cancha'.
 * $plural busca la clave '<clave>_plural'.
 */
function etiqueta(string $clave, bool $plural = false): string
{
    $key = $plural ? $clave . '_plural' : $clave;
    return (string) cfg('labels.' . $key, $clave);
}
