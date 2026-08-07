<?php
/**
 * Render compartido del panel (admin.php).
 * Genera la vista semanal, bloqueos, configuración, buscador, estadísticas
 * e historial para un recurso dado, y procesa las acciones POST del panel.
 *
 * $ctx (contexto de render) acepta:
 *   'base'    => 'admin.php'   (página destino de forms/links)
 *   'hidden'  => HTML de inputs ocultos extra (ej: recurso_target en secretaría)
 *   'qs'      => query string extra para los links (ej: '&recurso=5')
 *   'sel'     => id del recurso seleccionado (secretaría) o null (admin)
 */

require_once __DIR__ . '/reservas.php';
require_once __DIR__ . '/panel_ui.php';

/**
 * Procesa una acción POST del panel para un recurso ya resuelto.
 * Devuelve ['flash'=>?string, 'error'=>?string].
 */
function procesarPostPanel(int $recursoId, string $accion, array $post): array
{
    $flash = null;
    $error = null;
    $pdo   = getDB();
    $lReserva = etiqueta('reserva');
    $lCliente = etiqueta('cliente');

    switch ($accion) {
        case 'cancelar_reserva':
            $rid = (int) ($post['reserva_id'] ?? 0);
            $st = $pdo->prepare('SELECT recurso_id FROM reservas WHERE id = :id');
            $st->execute([':id' => $rid]);
            if ((int) $st->fetchColumn() === $recursoId) {
                $r = cancelarReserva($rid, 'negocio');
                $flash = $r['ok'] ? ucfirst($lReserva) . " cancelada. Se notificó al $lCliente por email." : $r['error'];
            } else {
                $error = 'Esa ' . $lReserva . ' no pertenece a la ' . etiqueta('recurso') . ' seleccionada.';
            }
            break;

        case 'cancelar_busqueda':
            // Cancelación desde el buscador (gestor autorizado, cualquier recurso).
            $rid = (int) ($post['reserva_id'] ?? 0);
            $r = cancelarReserva($rid, 'negocio');
            $flash = $r['ok'] ? ucfirst($lReserva) . " cancelada. Se notificó al $lCliente por email." : null;
            $error = $r['ok'] ? null : $r['error'];
            break;

        case 'bloquear_dia':
            $fecha = (string) ($post['fecha'] ?? '');
            if (validarFecha($fecha)) {
                $n = bloquearDiaCompleto($recursoId, $fecha);
                $flash = 'Día bloqueado. ' . ($n > 0
                    ? "Se cancelaron $n " . etiqueta('reserva', true) . " y se avisó a los " . etiqueta('cliente', true) . '.'
                    : 'No había ' . etiqueta('reserva', true) . ' agendadas.');
            } else { $error = 'Fecha inválida.'; }
            break;

        case 'bloquear_horario':
            $fecha = (string) ($post['fecha'] ?? '');
            $hora  = (string) ($post['hora'] ?? '');
            if (validarFecha($fecha)) {
                $r = bloquearHorario($recursoId, $fecha, $hora);
                $flash = $r['ok'] ? 'Horario bloqueado.' : null;
                $error = $r['ok'] ? null : $r['error'];
            } else { $error = 'Fecha inválida.'; }
            break;

        case 'desbloquear_dia':
            $fecha = (string) ($post['fecha'] ?? '');
            if (validarFecha($fecha)) { desbloquearDia($recursoId, $fecha); $flash = 'Día reabierto.'; }
            else { $error = 'Fecha inválida.'; }
            break;

        case 'desbloquear_horario':
            $fecha = (string) ($post['fecha'] ?? '');
            $hora  = (string) ($post['hora'] ?? '');
            if (validarFecha($fecha)) { desbloquearHorario($recursoId, $fecha, $hora); $flash = 'Horario reabierto.'; }
            else { $error = 'Fecha inválida.'; }
            break;

        case 'bloquear_rango':
            $desde  = (string) ($post['desde'] ?? '');
            $hasta  = (string) ($post['hasta'] ?? '');
            $motivo = (string) ($post['motivo'] ?? '');
            $r = bloquearRango($recursoId, $desde, $hasta, $motivo);
            if ($r['ok']) {
                $flash = 'Período bloqueado.' . ($r['cancelados'] > 0
                    ? " Se cancelaron {$r['cancelados']} " . etiqueta('reserva', true) . ' y se avisó a los ' . etiqueta('cliente', true) . '.'
                    : '');
            } else { $error = $r['error']; }
            break;

        case 'eliminar_rango':
            $rangoId = (int) ($post['rango_id'] ?? 0);
            eliminarRango($recursoId, $rangoId);
            $flash = 'Período desbloqueado.';
            break;

        case 'reserva_manual':
            $r = crearReserva([
                'recurso_id' => $recursoId,
                'fecha'      => $post['fecha'] ?? '',
                'hora'       => $post['hora'] ?? '',
                'nombre'     => $post['nombre'] ?? '',
                'email'      => $post['email'] ?? '',
                'telefono'   => $post['telefono'] ?? '',
                'notas'      => $post['notas'] ?? '',
            ]);
            $flash = $r['ok'] ? ucfirst($lReserva) . ' cargada. Se envió la confirmación por email.' : null;
            $error = $r['ok'] ? null : $r['error'];
            break;

        case 'guardar_config':
            guardarConfiguracionRecurso($recursoId, [
                'titulo'               => $post['titulo'] ?? '',
                'precio'               => $post['precio'] ?? PRECIO_DEFAULT,
                'mp_access_token'      => $post['mp_access_token'] ?? '',
                'pagos_online_activos' => isset($post['pagos_online_activos']),
            ]);
            $flash = 'Configuración guardada.';
            break;
    }

    return ['flash' => $flash, 'error' => $error];
}

/* ====================================================================== */

/** Vista semanal con reservas, bloqueos y botones de acción. */
function renderSemana(int $recursoId, int $offset, string $csrf, array $ctx): void
{
    $pdo     = getDB();
    $recurso = getRecurso($recursoId);
    $hidden  = $ctx['hidden'] ?? '';
    $base    = $ctx['base'] ?? 'admin.php';
    $qs      = $ctx['qs'] ?? '';

    $lunes = new DateTime('monday this week');
    if ($offset !== 0) $lunes->modify(($offset > 0 ? '+' : '-') . abs($offset) . ' week');

    $slots = getSlotsRecurso($recurso);

    $dias = [];
    $cursor = clone $lunes;
    for ($i = 0; $i < 7; $i++) { $dias[] = clone $cursor; $cursor->modify('+1 day'); }
    $desde = $lunes->format('Y-m-d');
    $hasta = $dias[6]->format('Y-m-d');

    $st = $pdo->prepare(
        "SELECT id, cliente_nombre, cliente_email, telefono, fecha,
                TIME_FORMAT(hora, '%H:%i') AS hora, notas, estado, cancelado_por, codigo_reserva
         FROM reservas WHERE recurso_id = :m AND fecha BETWEEN :d AND :h
         ORDER BY fecha, hora"
    );
    $st->execute([':m' => $recursoId, ':d' => $desde, ':h' => $hasta]);
    $reservasSemana = [];   // fecha => hora => reserva
    foreach ($st->fetchAll() as $r) {
        $reservasSemana[$r['fecha']][$r['hora']] = $r;
    }

    $st = $pdo->prepare(
        "SELECT fecha, TIME_FORMAT(hora_inicio, '%H:%i') AS hora_inicio, tipo
         FROM bloqueos WHERE recurso_id = :m AND fecha BETWEEN :d AND :h"
    );
    $st->execute([':m' => $recursoId, ':d' => $desde, ':h' => $hasta]);
    $bloqDia = []; $bloqHora = [];
    foreach ($st->fetchAll() as $b) {
        if ($b['tipo'] === 'dia_completo') $bloqDia[$b['fecha']] = true;
        else $bloqHora[$b['fecha']][$b['hora_inicio']] = true;
    }

    $nombresDia = [1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo'];
    $volverUrl  = $base . '?tab=semana&w=' . $offset . $qs;
    $lReserva   = etiqueta('reserva');
    ?>
  <section class="card">
    <div class="week-nav">
      <a class="btn btn-ghost btn-sm" href="<?= e($base) ?>?tab=semana&w=<?= $offset - 1 ?><?= e($qs) ?>">← Semana anterior</a>
      <h2>Semana del <?= e($lunes->format('d/m')) ?> al <?= e($dias[6]->format('d/m/Y')) ?></h2>
      <a class="btn btn-ghost btn-sm" href="<?= e($base) ?>?tab=semana&w=<?= $offset + 1 ?><?= e($qs) ?>">Semana siguiente →</a>
    </div>

    <div class="leyenda">
      <span><i class="dot ocupado"></i> Reservado</span>
      <span><i class="dot libre"></i> Libre</span>
      <span><i class="dot bloqueado"></i> Bloqueado</span>
      <span><i class="dot cancelado"></i> Cancelado</span>
    </div>
    <p class="muted small grid-hint">💡 Tocá un horario <strong>Libre</strong> para bloquearlo, un <strong>Bloqueado</strong> para reabrirlo, y <strong>＋</strong> para cargar una <?= e($lReserva) ?> a mano.</p>

    <div class="week-scroll">
      <table class="week-table">
        <thead>
          <tr>
            <th>Hora</th>
            <?php foreach ($dias as $d): ?>
              <th><?= e($nombresDia[(int) $d->format('N')]) ?><br><span class="muted small"><?= e($d->format('d/m')) ?></span></th>
            <?php endforeach; ?>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($slots as $hora): ?>
            <tr>
              <td class="hora-col"><?= e($hora) ?></td>
              <?php foreach ($dias as $d):
                $f = $d->format('Y-m-d');
                $atiende = recursoAtiendeDiaSemana($recurso, $f) && !cierraPorFeriado($f);
                $t = $reservasSemana[$f][$hora] ?? null;
                $esBloqDia  = !empty($bloqDia[$f]) || diaEnRangoBloqueado($recursoId, $f);
                $esBloqHora = !empty($bloqHora[$f][$hora]);
              ?>
                <td class="cell">
                  <?php if (!$atiende): ?>
                    <div class="cell-box bloqueado dia"><?= cierraPorFeriado($f) ? 'Feriado' : 'Cerrado' ?></div>
                  <?php elseif ($t && $t['estado'] === 'activo'): ?>
                    <div class="cell-box ocupado">
                      <div class="cell-compact">
                        <strong><?= e($t['cliente_nombre']) ?></strong>
                        <span class="muted small"><?= e($t['codigo_reserva']) ?></span>
                        <button type="button" class="btn-vermas js-vermas" title="Ver más">⋯</button>
                      </div>
                      <div class="cell-detalle" hidden>
                        <dl class="detalle-list">
                          <?php if ($t['telefono']): ?><div><dt>Teléfono</dt><dd><?= e($t['telefono']) ?></dd></div><?php endif; ?>
                          <?php if ($t['cliente_email']): ?><div><dt>Email</dt><dd><?= e($t['cliente_email']) ?></dd></div><?php endif; ?>
                          <?php if ($t['notas']): ?><div><dt>Notas</dt><dd><?= e($t['notas']) ?></dd></div><?php endif; ?>
                          <div><dt>Código</dt><dd><?= e($t['codigo_reserva']) ?></dd></div>
                        </dl>
                        <div class="cell-acciones">
                          <form method="post" onsubmit="return confirm('¿Cancelar esta <?= e($lReserva) ?>? Se enviará un email al <?= e(etiqueta('cliente')) ?>.');">
                            <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><?= $hidden ?>
                            <input type="hidden" name="accion" value="cancelar_reserva">
                            <input type="hidden" name="reserva_id" value="<?= (int) $t['id'] ?>">
                            <input type="hidden" name="volver" value="<?= e($volverUrl) ?>">
                            <button type="submit" class="btn btn-danger btn-xs">Cancelar <?= e($lReserva) ?></button>
                          </form>
                        </div>
                      </div>
                    </div>
                  <?php elseif ($t && $t['estado'] === 'cancelado'): ?>
                    <div class="cell-box cancelado">
                      <span class="tachado"><?= e($t['cliente_nombre']) ?></span>
                      <span class="muted small">Cancelado<?= $t['cancelado_por'] ? ' · ' . e($t['cancelado_por']) : '' ?></span>
                    </div>
                  <?php elseif ($esBloqDia): ?>
                    <div class="cell-box bloqueado dia">Día bloqueado</div>
                  <?php elseif ($esBloqHora): ?>
                    <form method="post" class="cell-form">
                      <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><?= $hidden ?>
                      <input type="hidden" name="accion" value="desbloquear_horario">
                      <input type="hidden" name="fecha" value="<?= e($f) ?>">
                      <input type="hidden" name="hora" value="<?= e($hora) ?>">
                      <input type="hidden" name="volver" value="<?= e($volverUrl) ?>">
                      <button type="submit" class="cell-box bloqueado cell-btn" title="Tocá para reabrir">🔒 Bloqueado</button>
                    </form>
                  <?php else: ?>
                    <div class="cell-compact">
                      <form method="post" class="cell-form">
                        <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><?= $hidden ?>
                        <input type="hidden" name="accion" value="bloquear_horario">
                        <input type="hidden" name="fecha" value="<?= e($f) ?>">
                        <input type="hidden" name="hora" value="<?= e($hora) ?>">
                        <input type="hidden" name="volver" value="<?= e($volverUrl) ?>">
                        <button type="submit" class="cell-box libre cell-btn" title="Tocá para bloquear">Libre</button>
                      </form>
                      <button type="button" class="btn-vermas js-reserva" title="Cargar <?= e($lReserva) ?>"
                        data-fecha="<?= e($f) ?>" data-hora="<?= e($hora) ?>">＋</button>
                    </div>
                  <?php endif; ?>
                </td>
              <?php endforeach; ?>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>

  <?php renderReservaModal($csrf, $ctx, $volverUrl); ?>
    <?php
}

/** Modal compartido para cargar una reserva a mano desde el panel. */
function renderReservaModal(string $csrf, array $ctx, string $volverUrl): void
{
    $hidden = $ctx['hidden'] ?? '';
    $lReserva = etiqueta('reserva');
    ?>
  <div class="modal" id="reservaModal" hidden>
    <div class="modal-box">
      <h3>Nueva <?= e($lReserva) ?></h3>
      <p class="muted small" id="reservaInfo"></p>
      <form method="post" class="form">
        <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><?= $hidden ?>
        <input type="hidden" name="accion" value="reserva_manual">
        <input type="hidden" name="fecha" id="reservaFecha">
        <input type="hidden" name="hora" id="reservaHora">
        <input type="hidden" name="volver" value="<?= e($volverUrl) ?>">
        <div class="field"><label>Nombre del <?= e(etiqueta('cliente')) ?></label><input type="text" name="nombre" required maxlength="150"></div>
        <div class="field"><label>Email</label><input type="email" name="email" required maxlength="150"></div>
        <div class="field"><label>Teléfono</label><input type="text" name="telefono" required inputmode="numeric" maxlength="15" pattern="\d{8,15}" placeholder="Solo números"></div>
        <div class="field"><label>Notas (opcional)</label><textarea name="notas" rows="2" maxlength="500"></textarea></div>
        <div class="modal-actions">
          <button type="button" class="btn btn-ghost" id="reservaCancel">Cancelar</button>
          <button type="submit" class="btn btn-primary">Cargar <?= e($lReserva) ?></button>
        </div>
      </form>
    </div>
  </div>
    <?php
}

/** Tab de bloqueos: día / horario / rango + listados. */
function renderBloqueos(int $recursoId, string $csrf, array $ctx): void
{
    $recurso = getRecurso($recursoId);
    $slots   = getSlotsRecurso($recurso);
    $hidden  = $ctx['hidden'] ?? '';
    $lRes    = etiqueta('reserva', true);
    $lCli    = etiqueta('cliente', true);
    ?>
  <div class="bloqueos-grid">
    <section class="card">
      <h2>Bloquear un día completo</h2>
      <p class="muted">Las <?= e($lRes) ?> de ese día se cancelarán y se avisará por email a cada <?= e(etiqueta('cliente')) ?>.</p>
      <form method="post" class="form" onsubmit="return confirm('¿Bloquear el día completo?');">
        <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><?= $hidden ?>
        <input type="hidden" name="accion" value="bloquear_dia">
        <div class="field"><label>Fecha</label><input type="date" name="fecha" min="<?= e(date('Y-m-d')) ?>" required></div>
        <button type="submit" class="btn btn-danger">Bloquear día</button>
      </form>
    </section>

    <section class="card">
      <h2>Bloquear un horario específico</h2>
      <p class="muted">Si hay una <?= e(etiqueta('reserva')) ?> en ese horario, se cancelará y se avisará al <?= e(etiqueta('cliente')) ?>.</p>
      <form method="post" class="form" onsubmit="return confirm('¿Bloquear este horario?');">
        <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><?= $hidden ?>
        <input type="hidden" name="accion" value="bloquear_horario">
        <div class="field"><label>Fecha</label><input type="date" name="fecha" min="<?= e(date('Y-m-d')) ?>" required></div>
        <div class="field"><label>Horario</label>
          <select name="hora" required>
            <?php foreach ($slots as $h): ?><option value="<?= e($h) ?>"><?= e($h) ?></option><?php endforeach; ?>
          </select>
        </div>
        <button type="submit" class="btn btn-danger">Bloquear horario</button>
      </form>
    </section>

    <section class="card">
      <h2>Bloquear período (cierre / mantenimiento)</h2>
      <p class="muted">Bloquea todos los días del rango. Se cancelan y avisan las <?= e($lRes) ?> existentes a los <?= e($lCli) ?>.</p>
      <form method="post" class="form" onsubmit="return confirm('¿Bloquear todo el período?');">
        <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><?= $hidden ?>
        <input type="hidden" name="accion" value="bloquear_rango">
        <div class="field"><label>Desde</label><input type="date" name="desde" min="<?= e(date('Y-m-d')) ?>" required></div>
        <div class="field"><label>Hasta</label><input type="date" name="hasta" min="<?= e(date('Y-m-d')) ?>" required></div>
        <div class="field"><label>Motivo (opcional)</label><input type="text" name="motivo" maxlength="150" placeholder="Mantenimiento, torneo…"></div>
        <button type="submit" class="btn btn-danger">Bloquear período completo</button>
      </form>
    </section>
  </div>

  <?php $bloqueos = listarBloqueos($recursoId); $rangos = listarRangos($recursoId); ?>
  <section class="card">
    <h2>Períodos bloqueados</h2>
    <?php if (!$rangos): ?>
      <p class="muted">No hay períodos bloqueados.</p>
    <?php else: ?>
      <ul class="bloq-list">
        <?php foreach ($rangos as $r): ?>
          <li class="bloq-item">
            <span class="bloq-desc">
              <span class="badge badge-cancelado">Período</span>
              <?= e((new DateTime($r['fecha_inicio']))->format('d/m/Y')) ?> → <?= e((new DateTime($r['fecha_fin']))->format('d/m/Y')) ?>
              <?php if ($r['motivo']): ?><span class="muted small">· <?= e($r['motivo']) ?></span><?php endif; ?>
            </span>
            <form method="post" class="bloq-form">
              <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><?= $hidden ?>
              <input type="hidden" name="accion" value="eliminar_rango">
              <input type="hidden" name="rango_id" value="<?= (int) $r['id'] ?>">
              <button type="submit" class="btn btn-ghost btn-sm">Eliminar</button>
            </form>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>

  <section class="card">
    <h2>Bloqueos vigentes (días y horarios)</h2>
    <?php if (!$bloqueos): ?>
      <p class="muted">No hay bloqueos puntuales activos.</p>
    <?php else: ?>
      <ul class="bloq-list">
        <?php foreach ($bloqueos as $b): ?>
          <li class="bloq-item">
            <span class="bloq-desc">
              <?php if ($b['tipo'] === 'dia_completo'): ?>
                <span class="badge badge-cancelado">Día completo</span> <?= e((new DateTime($b['fecha']))->format('d/m/Y')) ?>
              <?php else: ?>
                <span class="badge badge-ok">Horario</span> <?= e((new DateTime($b['fecha']))->format('d/m/Y')) ?> · <?= e($b['hora']) ?> hs
              <?php endif; ?>
            </span>
            <form method="post" class="bloq-form">
              <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><?= $hidden ?>
              <input type="hidden" name="accion" value="<?= $b['tipo'] === 'dia_completo' ? 'desbloquear_dia' : 'desbloquear_horario' ?>">
              <input type="hidden" name="fecha" value="<?= e($b['fecha']) ?>">
              <?php if ($b['tipo'] !== 'dia_completo'): ?><input type="hidden" name="hora" value="<?= e($b['hora']) ?>"><?php endif; ?>
              <button type="submit" class="btn btn-ghost btn-sm">Reabrir</button>
            </form>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>
    <?php
}

/** Tab de estadísticas. */
function renderEstadisticas(int $recursoId, string $nombre): void
{
    $stats = estadisticasRecurso($recursoId);
    ?>
  <section class="card">
    <h2>Estadísticas de <?= e($nombre) ?></h2>
    <div class="stats-grid">
      <div class="stat-card stat-hoy"><span class="stat-num"><?= (int) $stats['hoy'] ?></span><span class="stat-label">Hoy</span></div>
      <div class="stat-card stat-semana"><span class="stat-num"><?= (int) $stats['semana'] ?></span><span class="stat-label">Esta semana</span></div>
      <div class="stat-card stat-mes"><span class="stat-num"><?= (int) $stats['mes'] ?></span><span class="stat-label">Este mes</span></div>
    </div>
    <div class="stats-grid secundarias">
      <div class="stat-mini"><span class="stat-mini-num"><?= (int) $stats['mes_cancelados'] ?></span><span class="stat-mini-label">Canceladas este mes</span></div>
      <div class="stat-mini"><span class="stat-mini-num"><?= (int) $stats['total_activos'] ?></span><span class="stat-mini-label">Activas en total</span></div>
      <div class="stat-mini"><span class="stat-mini-num"><?= (int) $stats['total_historico'] ?></span><span class="stat-mini-label">Histórico (todas)</span></div>
    </div>
  </section>
    <?php
}

/** Tab de historial. */
function renderHistorial(int $recursoId): void
{
    $pdo = getDB();
    $st = $pdo->prepare(
        "SELECT cliente_nombre, telefono, fecha, TIME_FORMAT(hora, '%H:%i') AS hora,
                notas, estado, cancelado_por, codigo_reserva
         FROM reservas WHERE recurso_id = :m AND fecha < CURRENT_DATE
         ORDER BY fecha DESC, hora DESC LIMIT 300"
    );
    $st->execute([':m' => $recursoId]);
    $historial = $st->fetchAll();
    ?>
  <section class="card">
    <h2>Historial de <?= e(etiqueta('reserva', true)) ?> pasadas</h2>
    <?php if (!$historial): ?>
      <p class="muted">Todavía no hay <?= e(etiqueta('reserva', true)) ?> pasadas.</p>
    <?php else: ?>
      <div class="table-scroll">
        <table class="data-table">
          <thead><tr><th>Código</th><th>Fecha</th><th>Hora</th><th><?= e(ucfirst(etiqueta('cliente'))) ?></th><th>Teléfono</th><th>Estado</th></tr></thead>
          <tbody>
            <?php foreach ($historial as $t): ?>
              <tr class="<?= $t['estado'] === 'cancelado' ? 'row-cancelado' : '' ?>">
                <td><?= e($t['codigo_reserva']) ?></td>
                <td><?= e((new DateTime($t['fecha']))->format('d/m/Y')) ?></td>
                <td><?= e($t['hora']) ?></td>
                <td><?= e($t['cliente_nombre']) ?></td>
                <td><?= e($t['telefono']) ?></td>
                <td>
                  <?php if ($t['estado'] === 'cancelado'): ?>
                    <span class="badge badge-cancelado">Cancelada<?= $t['cancelado_por'] ? ' (' . e($t['cancelado_por']) . ')' : '' ?></span>
                  <?php else: ?>
                    <span class="badge badge-ok">Cumplida</span>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>
    <?php
}

/**
 * Tab buscador de reservas (server-side): por código, nombre o teléfono.
 * $ctx['sel'] agrega el recurso seleccionado a los links (secretaría).
 */
function renderBuscador(string $csrf, array $ctx): void
{
    $base   = $ctx['base'] ?? 'admin.php';
    $hidden = $ctx['hidden'] ?? '';
    $qs     = $ctx['qs'] ?? '';
    $sel    = $ctx['sel'] ?? null;
    $q      = trim((string) ($_GET['q'] ?? ''));
    $lRes   = etiqueta('reserva');
    $volver = $base . '?tab=buscar&q=' . urlencode($q) . $qs;

    $resultados = [];
    $corta = $q !== '' && mb_strlen($q) < 2;
    if ($q !== '' && !$corta) {
        $st = getDB()->prepare(
            "SELECT r.id, r.cliente_nombre, r.cliente_email, r.telefono, r.fecha,
                    TIME_FORMAT(r.hora, '%H:%i') AS hora, r.notas, r.estado, r.cancelado_por,
                    r.codigo_reserva, rec.nombre AS recurso_nombre
             FROM reservas r JOIN recursos rec ON rec.id = r.recurso_id
             -- Un placeholder por columna: MySQL, con prepares nativos, no
             -- admite repetir el mismo nombre en una consulta.
             WHERE r.codigo_reserva LIKE :q1
                OR r.cliente_nombre LIKE :q2
                OR r.telefono LIKE :q3
             ORDER BY r.fecha DESC, r.hora DESC LIMIT 100"
        );
        $like = '%' . $q . '%';
        $st->execute([':q1' => $like, ':q2' => $like, ':q3' => $like]);
        $resultados = $st->fetchAll();
    }
    ?>
  <section class="card">
    <h2>Buscar <?= e(etiqueta('reserva', true)) ?></h2>
    <p class="muted">Buscá por código de <?= e($lRes) ?>, nombre del <?= e(etiqueta('cliente')) ?> o teléfono (parcial).</p>
    <form class="buscador-form" method="get" action="<?= e($base) ?>">
      <input type="hidden" name="tab" value="buscar">
      <?php if ($sel !== null): ?><input type="hidden" name="recurso" value="<?= (int) $sel ?>"><?php endif; ?>
      <div class="field">
        <label for="buscarQ">Código, nombre o teléfono</label>
        <input type="text" id="buscarQ" name="q" value="<?= e($q) ?>" placeholder="Ej: RES-00007, García o 1122334455" autocomplete="off">
      </div>
      <button type="submit" class="btn btn-primary">Buscar</button>
    </form>

    <div class="consulta-result">
      <?php if ($corta): ?>
        <p class="err">Ingresá al menos 2 caracteres.</p>
      <?php elseif ($q === ''): ?>
        <p class="muted">Escribí algo para buscar.</p>
      <?php elseif (!$resultados): ?>
        <p class="muted">Sin resultados.</p>
      <?php else: ?>
        <div class="table-scroll">
          <table class="data-table">
            <thead><tr><th>Código</th><th>Fecha y hora</th><th><?= e(ucfirst(etiqueta('recurso'))) ?></th><th><?= e(ucfirst(etiqueta('cliente'))) ?></th><th>Contacto</th><th>Estado</th><th></th></tr></thead>
            <tbody>
              <?php foreach ($resultados as $t): ?>
                <tr class="<?= $t['estado'] === 'cancelado' ? 'row-cancelado' : '' ?>">
                  <td><?= e($t['codigo_reserva']) ?></td>
                  <td><?= e((new DateTime($t['fecha']))->format('d/m/Y')) ?> · <?= e($t['hora']) ?> hs</td>
                  <td><?= e($t['recurso_nombre']) ?></td>
                  <td><?= e($t['cliente_nombre']) ?></td>
                  <td><span class="muted small"><?= e($t['telefono']) ?><?= $t['cliente_email'] ? ' · ' . e($t['cliente_email']) : '' ?></span></td>
                  <td>
                    <?php if ($t['estado'] === 'cancelado'): ?>
                      <span class="badge badge-cancelado">Cancelada<?= $t['cancelado_por'] ? ' (' . e($t['cancelado_por']) . ')' : '' ?></span>
                    <?php else: ?>
                      <span class="badge badge-ok">Activa</span>
                    <?php endif; ?>
                  </td>
                  <td>
                    <?php if ($t['estado'] === 'activo'): ?>
                      <form method="post" style="margin:0" onsubmit="return confirm('¿Cancelar esta <?= e($lRes) ?>? Se avisará al <?= e(etiqueta('cliente')) ?>.');">
                        <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><?= $hidden ?>
                        <input type="hidden" name="accion" value="cancelar_busqueda">
                        <input type="hidden" name="reserva_id" value="<?= (int) $t['id'] ?>">
                        <input type="hidden" name="volver" value="<?= e($volver) ?>">
                        <button type="submit" class="btn btn-danger btn-xs">Cancelar</button>
                      </form>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>
  </section>
    <?php
}

/** Tab de configuración del recurso. */
function renderConfig(int $recursoId, string $csrf, array $ctx): void
{
    $cfg    = getConfiguracionRecurso($recursoId);
    $hidden = $ctx['hidden'] ?? '';
    ?>
  <section class="card config-form">
    <h2>Configuración de la <?= e(etiqueta('recurso')) ?></h2>
    <form method="post" class="form">
      <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><?= $hidden ?>
      <input type="hidden" name="accion" value="guardar_config">

      <div class="field">
        <label>Título público</label>
        <input type="text" name="titulo" maxlength="200" value="<?= e($cfg['titulo']) ?>" placeholder="Cancha 1 — césped sintético">
      </div>
      <div class="field">
        <label>Precio de la <?= e(etiqueta('reserva')) ?> (pesos)</label>
        <input type="number" name="precio" min="0" step="100" value="<?= e((string) (int) $cfg['precio']) ?>">
      </div>
      <div class="field">
        <label>Access Token de Mercado Pago</label>
        <input type="text" name="mp_access_token" maxlength="255" value="<?= e($cfg['mp_access_token']) ?>" placeholder="APP_USR-xxxx — configurar antes de activar pagos online">
      </div>
      <div class="field toggle-row">
        <input type="checkbox" name="pagos_online_activos" id="pagosToggle" <?= $cfg['pagos_online_activos'] ? 'checked' : '' ?>>
        <label for="pagosToggle">Activar pagos online (requiere Access Token cargado)</label>
      </div>
      <button type="submit" class="btn btn-primary">Guardar configuración</button>
    </form>
  </section>
    <?php
}
