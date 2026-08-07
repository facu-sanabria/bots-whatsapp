<?php
// Verifica el resolver perfil.php: cfg(), etiqueta() y precedencia negocio>preset.
require __DIR__ . '/../includes/perfil.php';

function check(bool $cond, string $msg): void {
    if (!$cond) { fwrite(STDERR, "FAIL: $msg\n"); exit(1); }
    echo "ok: $msg\n";
}

// Etiquetas del preset
check(etiqueta('recurso') === 'cancha', 'etiqueta recurso = cancha');
check(etiqueta('recurso', true) === 'canchas', 'etiqueta recurso plural = canchas');

// cfg() por ruta con puntos
check(cfg('slot.intervalo_minutos') === 60, 'slot.intervalo_minutos = 60');
check(cfg('pago.modo') === 'senia', 'pago.modo = senia');

// default cuando la clave no existe
check(cfg('clave.inexistente', 'x') === 'x', 'default de clave inexistente');

// precedencia: negocio.php debe pisar al preset
check(cfg('identidad.nombre') === 'NOMBRE DEL NEGOCIO', 'identidad viene de negocio.php');

// Propio del bot: por WhatsApp no se pide email, y la sesión tiene vencimiento.
check(cfg('formulario_campos') === ['nombre'], 'formulario_campos sin email');
check(cfg('bot.sesion_expira_minutos') === 30, 'bot.sesion_expira_minutos = 30');

echo "OK perfil\n";
