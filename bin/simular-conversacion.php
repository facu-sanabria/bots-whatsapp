<?php
/**
 * Corre la conversación del bot por consola, sin Meta y sin teléfono.
 *
 *   php bin/simular-conversacion.php clientes/<slug> [telefono]
 *
 * Es la forma de afinar el guion: cambiar una frase y verla en dos segundos,
 * en vez de subir al hosting y escribirle al número. Todo lo que se prueba acá
 * es exactamente lo que va a pasar en WhatsApp, porque conversacion.php no
 * sabe por dónde salen sus respuestas.
 *
 * Se escribe texto libre, o el número de una opción para "tocar" ese botón.
 * "salir" termina; "reset" borra la sesión y arranca de cero.
 */

declare(strict_types=1);

$carpeta  = $argv[1] ?? '';
$telefono = preg_replace('/\D/', '', (string) ($argv[2] ?? '5491100000000'));

if ($carpeta === '' || !is_dir($carpeta)) {
    fwrite(STDERR, "uso: php bin/simular-conversacion.php clientes/<slug> [telefono]\n");
    exit(1);
}

require rtrim($carpeta, '/\\') . '/includes/conversacion.php';

/* --------------------------------------------------------------------------
 * Presentación
 * ------------------------------------------------------------------------ */

const GRIS  = "\033[90m";
const VERDE = "\033[32m";
const CIAN  = "\033[36m";
const FIN   = "\033[0m";

/** Dibuja las respuestas del bot y devuelve las opciones ofrecidas. */
function mostrar(array $respuestas): array
{
    $opciones = [];

    foreach ($respuestas as $r) {
        // Un mensaje con 'para' va a otro número (el aviso al dueño).
        if (isset($r['para'])) {
            echo GRIS . "\n  [aviso a {$r['para']}]\n";
            foreach (explode("\n", (string) $r['texto']) as $linea) {
                echo "  $linea\n";
            }
            echo FIN;
            continue;
        }

        echo VERDE . "\n  bot" . FIN . "\n";
        foreach (explode("\n", (string) $r['texto']) as $linea) {
            echo "  $linea\n";
        }

        foreach ($r['opciones'] ?? [] as $o) {
            $opciones[] = $o;
            $n = count($opciones);
            $desc = isset($o['descripcion']) ? GRIS . ' — ' . $o['descripcion'] . FIN : '';
            echo CIAN . "   [$n] " . FIN . $o['titulo'] . $desc . "\n";
        }
    }

    return $opciones;
}

/* --------------------------------------------------------------------------
 * Bucle
 * ------------------------------------------------------------------------ */

echo GRIS . "Simulador de " . cfg('identidad.nombre', 'el bot')
    . " — teléfono $telefono\n"
    . "Escribí un mensaje, o el número de una opción. 'reset' reinicia, 'salir' termina.\n" . FIN;

$opciones = mostrar(procesarMensaje($telefono, ['texto' => 'hola']));

while (true) {
    echo "\n" . CIAN . "  vos" . FIN . " > ";
    $linea = fgets(STDIN);
    if ($linea === false) break;
    $linea = trim($linea);

    if ($linea === 'salir') break;
    if ($linea === 'reset') {
        limpiarSesion($telefono);
        getDB()->prepare('DELETE FROM bot_sesiones WHERE telefono = :t')->execute([':t' => $telefono]);
        echo GRIS . "  (sesión borrada)\n" . FIN;
        $opciones = mostrar(procesarMensaje($telefono, ['texto' => 'hola']));
        continue;
    }

    // Un número solo se toma como "tocó esa opción".
    $entrada = ['texto' => $linea, 'opcion' => ''];
    if (preg_match('/^\d+$/', $linea)) {
        $i = (int) $linea - 1;
        if (isset($opciones[$i])) {
            $entrada = ['texto' => $opciones[$i]['titulo'], 'opcion' => $opciones[$i]['id']];
        }
    }

    $opciones = mostrar(procesarMensaje($telefono, $entrada));
}

echo GRIS . "\nchau\n" . FIN;
