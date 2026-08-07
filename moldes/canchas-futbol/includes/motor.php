<?php
/**
 * Motor de reservas: slots, días hábiles, calendario, feriados, configuración
 * por recurso y validaciones.
 *
 * Es el corazón compartido: lo usan por igual la conversación de WhatsApp
 * (includes/conversacion.php) y el panel del dueño. No imprime HTML ni sabe
 * nada de WhatsApp — así se puede probar entero desde la consola.
 *
 * Portado de paginas-negocios/moldes/canchas-futbol/includes/funciones.php.
 * Los dos proyectos son independientes: un arreglo acá no viaja solo al otro.
 */
/**
 * Lógica reutilizable: slots, días hábiles, calendario, feriados,
 * configuración por recurso, validaciones, helpers.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';

/* --------------------------------------------------------------------------
 * Helpers de salida
 * ------------------------------------------------------------------------ */

/** Escapa texto para HTML. */
function e(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

/** Devuelve una respuesta JSON y corta la ejecución. */
function jsonResponse($data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

/* --------------------------------------------------------------------------
 * Validaciones
 * ------------------------------------------------------------------------ */

/** Email válido. */
function validarEmail(string $email): bool
{
    return (bool) filter_var($email, FILTER_VALIDATE_EMAIL);
}

/** Teléfono: solo números, entre 8 y 15 dígitos. */
function validarTelefono(string $tel): bool
{
    return (bool) preg_match('/^\d{8,15}$/', $tel);
}

/** Fecha en formato Y-m-d real. */
function validarFecha(string $fecha): bool
{
    $d = DateTime::createFromFormat('Y-m-d', $fecha);
    return $d && $d->format('Y-m-d') === $fecha;
}

/** Hora H:i válida dentro de un conjunto de slots (por defecto, los globales). */
function validarHora(string $hora, ?array $slots = null): bool
{
    $slots = $slots ?? getSlotsBase();
    return in_array(substr($hora, 0, 5), $slots, true);
}

/* --------------------------------------------------------------------------
 * Feriados fijos (inamovibles) de Argentina
 * ------------------------------------------------------------------------ */

/** Mapa MM-DD => nombre de los feriados nacionales fijos (no trasladables). */
function feriadosFijos(): array
{
    return [
        '01-01' => 'Año Nuevo',
        '03-24' => 'Día de la Memoria',
        '04-02' => 'Día del Veterano y los Caídos en Malvinas',
        '05-01' => 'Día del Trabajador',
        '05-25' => 'Día de la Revolución de Mayo',
        '06-20' => 'Día de la Bandera',
        '07-09' => 'Día de la Independencia',
        '08-17' => 'Paso a la Inmortalidad del Gral. San Martín',
        '10-12' => 'Día del Respeto a la Diversidad Cultural',
        '11-20' => 'Día de la Soberanía Nacional',
        '12-08' => 'Inmaculada Concepción de María',
        '12-25' => 'Navidad',
    ];
}

/** True si la fecha (Y-m-d) es un feriado fijo argentino. */
function es_feriado(string $fecha): bool
{
    return array_key_exists(substr($fecha, 5, 5), feriadosFijos());
}

/**
 * True si el negocio NO atiende ese día por ser feriado.
 * Depende del rubro: un consultorio cierra, una cancha de fútbol no.
 * Se controla con cfg('feriados.cierra').
 */
function cierraPorFeriado(string $fecha): bool
{
    return (bool) cfg('feriados.cierra', true) && es_feriado($fecha);
}

/** Nombre del feriado, o null si no lo es. */
function nombreFeriado(string $fecha): ?string
{
    return feriadosFijos()[substr($fecha, 5, 5)] ?? null;
}

/* --------------------------------------------------------------------------
 * Recursos
 * ------------------------------------------------------------------------ */

/** Lista de todos los recursos ordenados por id. */
function getRecursos(): array
{
    return getDB()->query(
        "SELECT id, nombre, tipo, categoria, dias,
                TIME_FORMAT(hora_inicio, '%H:%i') AS hora_inicio,
                TIME_FORMAT(hora_fin, '%H:%i')    AS hora_fin
         FROM recursos ORDER BY id"
    )->fetchAll();
}

function getRecurso(int $id): ?array
{
    $stmt = getDB()->prepare(
        "SELECT id, nombre, tipo, categoria, dias,
                TIME_FORMAT(hora_inicio, '%H:%i') AS hora_inicio,
                TIME_FORMAT(hora_fin, '%H:%i')    AS hora_fin
         FROM recursos WHERE id = :id"
    );
    $stmt->execute([':id' => $id]);
    $m = $stmt->fetch();
    return $m ?: null;
}

/** Días de atención (ISO 1=Lun..7=Dom) de un recurso. */
function diasRecurso(array $recurso): array
{
    $raw = $recurso['dias'] ?? '1,2,3,4,5';
    return array_values(array_filter(array_map('intval', explode(',', $raw))));
}

/** True si el recurso atiende ese día de la semana (sin contar feriados). */
function recursoAtiendeDiaSemana(array $recurso, string $fecha): bool
{
    $dow = (int) (new DateTime($fecha))->format('N');
    return in_array($dow, diasRecurso($recurso), true);
}

/* --------------------------------------------------------------------------
 * Slots y días hábiles
 * ------------------------------------------------------------------------ */

/** Slots base GLOBALES (config.php). Usado por formularios genéricos legacy. */
function getSlotsBase(): array
{
    return construirSlots(HORA_INICIO, HORA_FIN);
}

/** Slots base de un recurso según su hora_inicio/hora_fin. */
function getSlotsRecurso(array $recurso): array
{
    return construirSlots(
        $recurso['hora_inicio'] ?? HORA_INICIO,
        $recurso['hora_fin'] ?? HORA_FIN
    );
}

/** Genera ["HH:MM", ...] entre $inicio y $fin (exclusivo) cada INTERVALO_MINUTOS. */
function construirSlots(string $inicio, string $fin): array
{
    $slots = [];
    $t   = strtotime($inicio);
    $f   = strtotime($fin);
    $paso = INTERVALO_MINUTOS * 60;
    for (; $t < $f; $t += $paso) {
        $slots[] = date('H:i', $t);
    }
    return $slots;
}

/**
 * True si la fecha cae dentro de un bloqueo de período (vacaciones, licencia).
 */
function diaEnRangoBloqueado(int $recursoId, string $fecha): bool
{
    $stmt = getDB()->prepare(
        "SELECT 1 FROM bloqueos_rango
         WHERE recurso_id = :m AND :f BETWEEN fecha_inicio AND fecha_fin LIMIT 1"
    );
    $stmt->execute([':m' => $recursoId, ':f' => $fecha]);
    return (bool) $stmt->fetchColumn();
}

/**
 * Slots realmente disponibles para un recurso en una fecha:
 * respeta día de atención, feriados, bloqueos de día/horario/rango y reservas activas.
 *
 * @return string[] horas libres "H:i"
 */
function getSlotsDisponibles(int $recursoId, string $fecha): array
{
    $recurso = getRecurso($recursoId);
    if (!$recurso) {
        return [];
    }

    // No atiende ese día de la semana, o es feriado fijo.
    if (!recursoAtiendeDiaSemana($recurso, $fecha) || cierraPorFeriado($fecha)) {
        return [];
    }

    $pdo = getDB();

    // Día bloqueado por completo o dentro de un rango bloqueado.
    $stmt = $pdo->prepare(
        "SELECT 1 FROM bloqueos
         WHERE recurso_id = :m AND fecha = :f AND tipo = 'dia_completo' LIMIT 1"
    );
    $stmt->execute([':m' => $recursoId, ':f' => $fecha]);
    if ($stmt->fetchColumn() || diaEnRangoBloqueado($recursoId, $fecha)) {
        return [];
    }

    $slots = getSlotsRecurso($recurso);

    // Reservas ocupadas (activas).
    $stmt = $pdo->prepare(
        "SELECT TIME_FORMAT(hora, '%H:%i') AS h
         FROM reservas
         WHERE recurso_id = :m AND fecha = :f AND estado = 'activo'"
    );
    $stmt->execute([':m' => $recursoId, ':f' => $fecha]);
    $ocupados = $stmt->fetchAll(PDO::FETCH_COLUMN);

    // Horarios bloqueados.
    $stmt = $pdo->prepare(
        "SELECT TIME_FORMAT(hora_inicio, '%H:%i') AS h
         FROM bloqueos
         WHERE recurso_id = :m AND fecha = :f AND tipo = 'horario'"
    );
    $stmt->execute([':m' => $recursoId, ':f' => $fecha]);
    $bloqueados = $stmt->fetchAll(PDO::FETCH_COLUMN);

    $noDisponibles = array_merge($ocupados, $bloqueados);

    // Si la fecha es hoy, descartar horas ya pasadas.
    if ($fecha === date('Y-m-d')) {
        $ahora = date('H:i');
        $slots = array_filter($slots, fn($h) => $h > $ahora);
    }

    return array_values(array_filter($slots, fn($h) => !in_array($h, $noDisponibles, true)));
}

/**
 * Próximos N días hábiles según los días de atención del recurso, desde hoy.
 * (Se mantiene para compatibilidad; el front nuevo usa el calendario mensual.)
 *
 * @return array<int,array{fecha:string,etiqueta:string}>
 */
function getDiasHabiles(int $recursoId, int $cantidad = DIAS_DISPONIBLES): array
{
    $recurso = getRecurso($recursoId);
    if (!$recurso) {
        return [];
    }
    $dias = [];
    $cursor = new DateTime('today');
    $nombres = [1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo'];
    $meses   = [1 => 'ene', 2 => 'feb', 3 => 'mar', 4 => 'abr', 5 => 'may', 6 => 'jun', 7 => 'jul', 8 => 'ago', 9 => 'sep', 10 => 'oct', 11 => 'nov', 12 => 'dic'];
    $guard = 0;
    while (count($dias) < $cantidad && $guard < 120) {
        $guard++;
        $f = $cursor->format('Y-m-d');
        if (recursoAtiendeDiaSemana($recurso, $f) && !cierraPorFeriado($f)) {
            $dow = (int) $cursor->format('N');
            $dias[] = [
                'fecha'    => $f,
                'etiqueta' => $nombres[$dow] . ' ' . $cursor->format('j') . ' ' . $meses[(int) $cursor->format('n')],
            ];
        }
        $cursor->modify('+1 day');
    }
    return $dias;
}

/* --------------------------------------------------------------------------
 * Calendario mensual con disponibilidad
 * ------------------------------------------------------------------------ */

/**
 * Devuelve la estructura de un mes para el calendario del cliente.
 * Cada día trae su estado de color:
 *   'verde' = hay al menos una reserva libre
 *   'rojo'  = día laborable pero sin reservas libres (todo ocupado/bloqueado)
 *   'gris'  = no laborable (fin de semana, feriado, pasado, fuera de atención)
 *
 * @return array{anio:int,mes:int,nombre_mes:string,dias:array,offset:int}
 */
function calendarioMes(int $recursoId, int $anio, int $mes): array
{
    $recurso = getRecurso($recursoId);
    $meses = [1 => 'Enero', 2 => 'Febrero', 3 => 'Marzo', 4 => 'Abril', 5 => 'Mayo', 6 => 'Junio', 7 => 'Julio', 8 => 'Agosto', 9 => 'Septiembre', 10 => 'Octubre', 11 => 'Noviembre', 12 => 'Diciembre'];

    $primero   = new DateTime(sprintf('%04d-%02d-01', $anio, $mes));
    $diasEnMes = (int) $primero->format('t');
    $offset    = (int) $primero->format('N') - 1; // 0=Lun ... 6=Dom (huecos previos)
    $hoy       = date('Y-m-d');

    $dias = [];
    for ($d = 1; $d <= $diasEnMes; $d++) {
        $fecha = sprintf('%04d-%02d-%02d', $anio, $mes, $d);
        $estado = 'gris';
        $libres = 0;
        $feriado = cierraPorFeriado($fecha);

        if ($fecha >= $hoy && $recurso && recursoAtiendeDiaSemana($recurso, $fecha) && !$feriado) {
            $libres = count(getSlotsDisponibles($recursoId, $fecha));
            $estado = $libres > 0 ? 'verde' : 'rojo';
        }

        $dias[] = [
            'dia'     => $d,
            'fecha'   => $fecha,
            'estado'  => $estado,
            'libres'  => $libres,
            'feriado' => $feriado ? nombreFeriado($fecha) : null,
        ];
    }

    return [
        'anio'       => $anio,
        'mes'        => $mes,
        'nombre_mes' => $meses[$mes] . ' ' . $anio,
        'offset'     => $offset,
        'dias'       => $dias,
    ];
}

/* --------------------------------------------------------------------------
 * Configuración por recurso (precio, MercadoPago)
 * ------------------------------------------------------------------------ */

/**
 * Configuración de un recurso. Si no existe fila, devuelve valores por defecto.
 */
function getConfiguracionRecurso(int $recursoId): array
{
    $stmt = getDB()->prepare(
        "SELECT titulo, precio, mp_access_token, pagos_online_activos
         FROM configuracion_recurso WHERE recurso_id = :m"
    );
    $stmt->execute([':m' => $recursoId]);
    $row = $stmt->fetch();
    return [
        'titulo'               => $row['titulo'] ?? '',
        'precio'               => $row ? (float) $row['precio'] : (float) PRECIO_DEFAULT,
        'mp_access_token'      => $row['mp_access_token'] ?? '',
        'pagos_online_activos' => $row ? (bool) $row['pagos_online_activos'] : false,
    ];
}

/** Formatea un precio en pesos: $80.000 */
function formatoPrecio(float $monto): string
{
    return '$' . number_format($monto, 0, ',', '.');
}

/* --------------------------------------------------------------------------
 * Código de reserva
 * ------------------------------------------------------------------------ */

/**
 * Genera un código único RES-00001 (incremental con padding de 5 dígitos).
 * Reintenta ante colisión por la restricción UNIQUE.
 */
function generarCodigoReserva(PDO $pdo): string
{
    for ($intento = 0; $intento < 10; $intento++) {
        $max = (int) $pdo->query("SELECT COALESCE(MAX(id), 0) FROM reservas")->fetchColumn();
        $codigo = 'RES-' . str_pad((string) ($max + 1 + $intento), 5, '0', STR_PAD_LEFT);
        $stmt = $pdo->prepare('SELECT 1 FROM reservas WHERE codigo_reserva = :c');
        $stmt->execute([':c' => $codigo]);
        if (!$stmt->fetchColumn()) return $codigo;
    }
    return 'RES-' . str_pad((string) random_int(10000, 99999), 5, '0', STR_PAD_LEFT);
}

/* --------------------------------------------------------------------------
 * Formato de fechas legibles
 * ------------------------------------------------------------------------ */

function fechaLegible(string $fecha): string
{
    $nombres = [1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo'];
    $meses   = [1 => 'enero', 2 => 'febrero', 3 => 'marzo', 4 => 'abril', 5 => 'mayo', 6 => 'junio', 7 => 'julio', 8 => 'agosto', 9 => 'septiembre', 10 => 'octubre', 11 => 'noviembre', 12 => 'diciembre'];
    $d = new DateTime($fecha);
    return $nombres[(int) $d->format('N')] . ' ' . $d->format('j') . ' de ' . $meses[(int) $d->format('n')] . ' de ' . $d->format('Y');
}

function horaLegible(string $hora): string
{
    return substr($hora, 0, 5) . ' hs';
}
