<?php
/**
 * Operaciones de negocio sobre reservas (crear / cancelar / consultar),
 * bloqueos por rango y configuración del recurso.
 */

require_once __DIR__ . '/motor.php';
require_once __DIR__ . '/mail.php';

/** Trae una reserva con el nombre del recurso. */
function getReservaCompleta(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare(
        "SELECT r.*, TIME_FORMAT(r.hora, '%H:%i') AS hora, rec.nombre AS recurso_nombre
         FROM reservas r JOIN recursos rec ON rec.id = r.recurso_id
         WHERE r.id = :id"
    );
    $stmt->execute([':id' => $id]);
    return $stmt->fetch() ?: null;
}

/**
 * Crea una reserva desde el flujo público. $d con claves:
 *   recurso_id, nombre, email, telefono, fecha, hora, notas
 * Devuelve ['ok'=>bool, 'reserva'?=>array, 'error'?=>string].
 */
function crearReserva(array $d): array
{
    $pdo = getDB();

    $recursoId = (int) ($d['recurso_id'] ?? 0);
    $recurso   = getRecurso($recursoId);
    if (!$recurso) return ['ok' => false, 'error' => 'Recurso inexistente.'];

    $nombre = trim((string) ($d['nombre'] ?? ''));
    $email  = trim((string) ($d['email'] ?? ''));
    $tel    = preg_replace('/\D/', '', (string) ($d['telefono'] ?? ''));
    $fecha  = (string) ($d['fecha'] ?? '');
    $hora   = (string) ($d['hora'] ?? '');

    // Por WhatsApp el teléfono ya se conoce y el email no: pedirlo en medio de
    // la conversación hace abandonar. Qué campos son obligatorios lo decide
    // cfg('formulario_campos'); si igual llega un email, se valida.
    $campos    = (array) cfg('formulario_campos', ['nombre', 'telefono', 'email']);
    $pideEmail = in_array('email', $campos, true);

    if ($nombre === '')                       return ['ok' => false, 'error' => 'El nombre es obligatorio.'];
    if (($pideEmail || $email !== '') && !validarEmail($email)) {
        return ['ok' => false, 'error' => 'Email inválido.'];
    }
    if (!validarTelefono($tel))               return ['ok' => false, 'error' => 'Teléfono inválido (solo números, entre 8 y 15 dígitos).'];
    if (!validarFecha($fecha))                return ['ok' => false, 'error' => 'Fecha inválida.'];
    if (!validarHora($hora, getSlotsRecurso($recurso))) return ['ok' => false, 'error' => 'Horario inválido.'];
    if ($fecha < date('Y-m-d') || !recursoAtiendeDiaSemana($recurso, $fecha) || cierraPorFeriado($fecha)) {
        return ['ok' => false, 'error' => 'La fecha seleccionada no es válida para este recurso.'];
    }

    try {
        $pdo->beginTransaction();

        $disponibles = getSlotsDisponibles($recursoId, $fecha);
        if (!in_array(substr($hora, 0, 5), $disponibles, true)) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Ese horario ya no está disponible. Elegí otro.'];
        }

        $codigo = generarCodigoReserva($pdo);

        $stmt = $pdo->prepare(
            "INSERT INTO reservas
               (recurso_id, cliente_nombre, cliente_email, telefono, fecha, hora, notas, codigo_reserva)
             VALUES (:r,:n,:em,:tel,:f,:h,:not,:cod)"
        );
        $stmt->execute([
            ':r'   => $recursoId,
            ':n'   => $nombre,
            // Sin email se guarda NULL, no cadena vacía: así "no dejó email" y
            // "dejó un email vacío" no son dos cosas distintas en la base.
            ':em'  => $email !== '' ? $email : null,
            ':tel' => $tel,
            ':f'   => $fecha,
            ':h'   => $hora,
            ':not' => ($d['notas'] ?? '') !== '' ? trim((string) $d['notas']) : null,
            ':cod' => $codigo,
        ]);
        // lastInsertId() hay que leerlo antes del commit y antes de cualquier
        // otra consulta: es por conexión y lo pisa el INSERT siguiente.
        $id = (int) $pdo->lastInsertId();

        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        // 23000 es la violación de índice único en MySQL: dos personas
        // eligieron el mismo horario en el mismo momento y el índice
        // reservas_slot_activo_uq frenó a la segunda.
        if ($e->getCode() === '23000') {
            return ['ok' => false, 'error' => 'Ese horario acaba de ser reservado. Elegí otro.'];
        }
        error_log('crearReserva: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'No se pudo registrar la reserva. Intentá de nuevo.'];
    }

    $reserva = getReservaCompleta($pdo, $id);
    enviarEmailConfirmacion($reserva);
    return ['ok' => true, 'reserva' => $reserva];
}

/**
 * Cancela una reserva. $por = 'cliente' | 'negocio'.
 */
function cancelarReserva(int $reservaId, string $por): array
{
    $pdo = getDB();
    $reserva = getReservaCompleta($pdo, $reservaId);

    if (!$reserva)                       return ['ok' => false, 'error' => 'Reserva inexistente.'];
    if ($reserva['estado'] !== 'activo') return ['ok' => false, 'error' => 'La reserva ya estaba cancelada.'];

    $stmt = $pdo->prepare(
        "UPDATE reservas SET estado='cancelado', cancelado_por=:p WHERE id=:id AND estado='activo'"
    );
    $stmt->execute([':p' => $por, ':id' => $reservaId]);

    if ($stmt->rowCount() === 0) {
        return ['ok' => false, 'error' => 'No se pudo cancelar la reserva.'];
    }

    if ($por === 'cliente') {
        enviarEmailCancelacionCliente($reserva);
    } else {
        enviarEmailCancelacionNegocio($reserva);
    }

    return ['ok' => true];
}

/**
 * Busca la primera reserva activa (futura) por código de reserva.
 */
function buscarReservasActivasPorCodigo(string $codigo): ?array
{
    $pdo = getDB();
    $stmt = $pdo->prepare(
        "SELECT r.id, r.fecha, TIME_FORMAT(r.hora, '%H:%i') AS hora, r.codigo_reserva, r.notas,
                rec.nombre AS recurso_nombre
         FROM reservas r JOIN recursos rec ON rec.id = r.recurso_id
         WHERE r.codigo_reserva = :c AND r.estado='activo'
           AND TIMESTAMP(r.fecha, r.hora) >= NOW()
         ORDER BY r.fecha, r.hora LIMIT 1"
    );
    $stmt->execute([':c' => $codigo]);
    return $stmt->fetch() ?: null;
}

/* --------------------------------------------------------------------------
 * Bloqueos de día / horario (puntuales)
 * ------------------------------------------------------------------------ */

function bloquearDiaCompleto(int $recursoId, string $fecha): int
{
    $pdo = getDB();
    $stmt = $pdo->prepare(
        "SELECT 1 FROM bloqueos WHERE recurso_id=:m AND fecha=:f AND tipo='dia_completo'"
    );
    $stmt->execute([':m' => $recursoId, ':f' => $fecha]);
    if (!$stmt->fetchColumn()) {
        $pdo->prepare(
            "INSERT INTO bloqueos (recurso_id, fecha, tipo) VALUES (:m,:f,'dia_completo')"
        )->execute([':m' => $recursoId, ':f' => $fecha]);
    }

    $stmt = $pdo->prepare(
        "SELECT id FROM reservas WHERE recurso_id=:m AND fecha=:f AND estado='activo'"
    );
    $stmt->execute([':m' => $recursoId, ':f' => $fecha]);
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $id) {
        cancelarReserva((int) $id, 'negocio');
    }
    return count($ids);
}

function desbloquearDia(int $recursoId, string $fecha): void
{
    getDB()->prepare(
        "DELETE FROM bloqueos WHERE recurso_id=:m AND fecha=:f AND tipo='dia_completo'"
    )->execute([':m' => $recursoId, ':f' => $fecha]);
}

function desbloquearHorario(int $recursoId, string $fecha, string $hora): void
{
    getDB()->prepare(
        "DELETE FROM bloqueos WHERE recurso_id=:m AND fecha=:f AND tipo='horario' AND hora_inicio=:h"
    )->execute([':m' => $recursoId, ':f' => $fecha, ':h' => $hora]);
}

function listarBloqueos(int $recursoId): array
{
    $stmt = getDB()->prepare(
        "SELECT id, fecha, TIME_FORMAT(hora_inicio, '%H:%i') AS hora, tipo
         FROM bloqueos
         WHERE recurso_id = :m AND fecha >= CURRENT_DATE
         ORDER BY fecha, tipo DESC, hora_inicio"
    );
    $stmt->execute([':m' => $recursoId]);
    return $stmt->fetchAll();
}

function bloquearHorario(int $recursoId, string $fecha, string $hora): array
{
    $recurso = getRecurso($recursoId);
    if (!$recurso || !validarHora($hora, getSlotsRecurso($recurso))) {
        return ['ok' => false, 'error' => 'Horario inválido.'];
    }

    $pdo = getDB();
    $stmt = $pdo->prepare(
        "SELECT id FROM reservas WHERE recurso_id=:m AND fecha=:f AND hora=:h AND estado='activo'"
    );
    $stmt->execute([':m' => $recursoId, ':f' => $fecha, ':h' => $hora]);
    if ($rid = $stmt->fetchColumn()) {
        cancelarReserva((int) $rid, 'negocio');
    }

    $stmt = $pdo->prepare(
        "SELECT 1 FROM bloqueos WHERE recurso_id=:m AND fecha=:f AND tipo='horario' AND hora_inicio=:h"
    );
    $stmt->execute([':m' => $recursoId, ':f' => $fecha, ':h' => $hora]);
    if (!$stmt->fetchColumn()) {
        $fin = date('H:i', strtotime($hora) + INTERVALO_MINUTOS * 60);
        $pdo->prepare(
            "INSERT INTO bloqueos (recurso_id, fecha, hora_inicio, hora_fin, tipo)
             VALUES (:m,:f,:hi,:hf,'horario')"
        )->execute([':m' => $recursoId, ':f' => $fecha, ':hi' => $hora, ':hf' => $fin]);
    }

    return ['ok' => true];
}

/* --------------------------------------------------------------------------
 * Bloqueos por rango (vacaciones / cierres)
 * ------------------------------------------------------------------------ */

/**
 * Bloquea un período completo. Cancela y notifica las reservas activas del rango.
 * Devuelve ['ok'=>bool, 'cancelados'=>int, 'error'?=>string].
 */
function bloquearRango(int $recursoId, string $desde, string $hasta, string $motivo = ''): array
{
    if (!validarFecha($desde) || !validarFecha($hasta)) {
        return ['ok' => false, 'error' => 'Fechas inválidas.'];
    }
    if ($hasta < $desde) {
        return ['ok' => false, 'error' => 'La fecha "Hasta" debe ser igual o posterior a "Desde".'];
    }

    $pdo = getDB();
    $pdo->prepare(
        "INSERT INTO bloqueos_rango (recurso_id, fecha_inicio, fecha_fin, motivo)
         VALUES (:m,:d,:h,:mot)"
    )->execute([
        ':m' => $recursoId, ':d' => $desde, ':h' => $hasta,
        ':mot' => trim($motivo) !== '' ? trim($motivo) : null,
    ]);

    // Cancelar reservas activas dentro del rango.
    $stmt = $pdo->prepare(
        "SELECT id FROM reservas
         WHERE recurso_id=:m AND estado='activo' AND fecha BETWEEN :d AND :h"
    );
    $stmt->execute([':m' => $recursoId, ':d' => $desde, ':h' => $hasta]);
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $id) {
        cancelarReserva((int) $id, 'negocio');
    }

    return ['ok' => true, 'cancelados' => count($ids)];
}

/** Rangos bloqueados vigentes (que terminan hoy o después). */
function listarRangos(int $recursoId): array
{
    $stmt = getDB()->prepare(
        "SELECT id, DATE_FORMAT(fecha_inicio, '%Y-%m-%d') AS fecha_inicio,
                DATE_FORMAT(fecha_fin, '%Y-%m-%d') AS fecha_fin, motivo
         FROM bloqueos_rango
         WHERE recurso_id = :m AND fecha_fin >= CURRENT_DATE
         ORDER BY fecha_inicio"
    );
    $stmt->execute([':m' => $recursoId]);
    return $stmt->fetchAll();
}

function eliminarRango(int $recursoId, int $rangoId): void
{
    getDB()->prepare(
        "DELETE FROM bloqueos_rango WHERE id=:id AND recurso_id=:m"
    )->execute([':id' => $rangoId, ':m' => $recursoId]);
}

/* --------------------------------------------------------------------------
 * Configuración del recurso
 * ------------------------------------------------------------------------ */

/**
 * Guarda (UPSERT) la configuración del recurso. Los pagos online solo quedan
 * activos si hay un Access Token cargado.
 */
function guardarConfiguracionRecurso(int $recursoId, array $d): array
{
    $titulo = trim((string) ($d['titulo'] ?? ''));
    $precio = (float) ($d['precio'] ?? PRECIO_DEFAULT);
    if ($precio < 0) $precio = 0;
    $token  = trim((string) ($d['mp_access_token'] ?? ''));
    $pagos  = !empty($d['pagos_online_activos']) && $token !== '';

    $pdo = getDB();
    $stmt = $pdo->prepare(
        "INSERT INTO configuracion_recurso
            (recurso_id, titulo, precio, mp_access_token, pagos_online_activos)
         VALUES (:m,:t,:p,:tok,:pa)
         ON DUPLICATE KEY UPDATE
            titulo               = VALUES(titulo),
            precio               = VALUES(precio),
            mp_access_token      = VALUES(mp_access_token),
            pagos_online_activos = VALUES(pagos_online_activos)"
    );
    $stmt->execute([
        ':m'   => $recursoId,
        ':t'   => $titulo !== '' ? $titulo : null,
        ':p'   => $precio,
        ':tok' => $token !== '' ? $token : null,
        // En MySQL el booleano es un TINYINT: la cadena 'true' se guardaría
        // como 0 y los pagos quedarían apagados sin decir nada.
        ':pa'  => $pagos ? 1 : 0,
    ]);
    return ['ok' => true, 'pagos_online_activos' => $pagos];
}

/* --------------------------------------------------------------------------
 * Estadísticas
 * ------------------------------------------------------------------------ */

function estadisticasRecurso(int $recursoId): array
{
    $pdo = getDB();
    $sql = function (string $where) use ($pdo, $recursoId) {
        $st = $pdo->prepare("SELECT COUNT(*) FROM reservas WHERE recurso_id = :m AND $where");
        $st->execute([':m' => $recursoId]);
        return (int) $st->fetchColumn();
    };

    return [
        // La semana arranca el lunes: WEEKDAY() devuelve 0 para lunes, así que
        // restarlo cae siempre en el lunes de la semana en curso.
        'hoy'             => $sql("estado='activo' AND fecha = CURRENT_DATE"),
        'semana'          => $sql("estado='activo' AND fecha >= CURRENT_DATE - INTERVAL WEEKDAY(CURRENT_DATE) DAY AND fecha < CURRENT_DATE - INTERVAL WEEKDAY(CURRENT_DATE) DAY + INTERVAL 7 DAY"),
        'mes'             => $sql("estado='activo' AND YEAR(fecha) = YEAR(CURRENT_DATE) AND MONTH(fecha) = MONTH(CURRENT_DATE)"),
        'mes_cancelados'  => $sql("estado='cancelado' AND YEAR(fecha) = YEAR(CURRENT_DATE) AND MONTH(fecha) = MONTH(CURRENT_DATE)"),
        'total_activos'   => $sql("estado='activo'"),
        'total_historico' => $sql("1=1"),
    ];
}
