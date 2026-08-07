<?php
// Smoke test del backend de reservas. Credenciales por ENV (no se commitean).
// Requiere una DB scratch ya creada con setup.template.sql importado.
define('DB_HOST', getenv('TDB_HOST') ?: 'localhost');
define('DB_PORT', getenv('TDB_PORT') ?: '3306');
define('DB_NAME', getenv('TDB_NAME') ?: '');
define('DB_USER', getenv('TDB_USER') ?: 'root');
define('DB_PASS', getenv('TDB_PASS') ?: '');

require __DIR__ . '/../includes/reservas.php';

function check(bool $cond, string $msg): void {
    if (!$cond) { fwrite(STDERR, "FAIL: $msg\n"); exit(1); }
    echo "ok: $msg\n";
}

$pdo = getDB();

// Sembrar un recurso (cancha) que atiende todos los días, 09:00-23:00.
$pdo->exec(
    "INSERT INTO recursos (id, nombre, dias, hora_inicio, hora_fin)
     VALUES (1,'Cancha 1','1,2,3,4,5,6,7','09:00','23:00')"
);

// Elegir una fecha futura no feriado (mañana; si feriado, pasado mañana).
$fecha = date('Y-m-d', strtotime('+1 day'));
if (es_feriado($fecha)) $fecha = date('Y-m-d', strtotime('+2 day'));
$hora = '10:00';

// La cancha tiene ese slot libre antes de reservar.
$libresAntes = getSlotsDisponibles(1, $fecha);
check(in_array($hora, $libresAntes, true), "slot $hora libre antes de reservar");

// Crear reserva.
$r = crearReserva([
    'recurso_id' => 1, 'nombre' => 'Juan Tester',
    'email' => 'juan@example.com', 'telefono' => '1122334455',
    'fecha' => $fecha, 'hora' => $hora,
]);
check($r['ok'] === true, 'crearReserva ok');
check(isset($r['reserva']['codigo_reserva']) && str_starts_with($r['reserva']['codigo_reserva'], 'RES-'), 'codigo_reserva con prefijo RES-');
$id = (int) $r['reserva']['id'];

// El slot ya no está disponible.
$libresDespues = getSlotsDisponibles(1, $fecha);
check(!in_array($hora, $libresDespues, true), "slot $hora ocupado tras reservar");

// Doble reserva del mismo slot falla.
$r2 = crearReserva([
    'recurso_id' => 1, 'nombre' => 'Otro', 'email' => 'o@example.com',
    'telefono' => '1100000000', 'fecha' => $fecha, 'hora' => $hora,
]);
check($r2['ok'] === false, 'doble reserva del mismo slot rechazada');

// Cancelar libera el slot.
$c = cancelarReserva($id, 'cliente');
check($c['ok'] === true, 'cancelarReserva ok');
$libresFinal = getSlotsDisponibles(1, $fecha);
check(in_array($hora, $libresFinal, true), "slot $hora libre tras cancelar");

// Propio del bot: por WhatsApp no se pide email. Sin esto, cada reserva del bot
// moriría en "Email inválido".
$sinMail = crearReserva([
    'recurso_id' => 1, 'nombre' => 'Sin Mail',
    'telefono' => '1199887766', 'fecha' => $fecha, 'hora' => '11:00',
]);
check($sinMail['ok'] === true, 'reserva sin email aceptada');
check(($sinMail['reserva']['cliente_email'] ?? null) === null, 'la reserva queda sin email');

// Pero si lo mandan mal, se rechaza igual.
$mailRoto = crearReserva([
    'recurso_id' => 1, 'nombre' => 'Mail Roto', 'email' => 'esto-no-es-un-mail',
    'telefono' => '1199887766', 'fecha' => $fecha, 'hora' => '12:00',
]);
check($mailRoto['ok'] === false, 'email mal escrito sigue rechazado');

echo "OK reservas\n";
