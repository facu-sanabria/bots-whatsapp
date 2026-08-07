/* ============================================================
 * Panel admin / gestión — alta manual de reserva + detalle de celda
 * ============================================================ */
(function () {
  'use strict';
  const $ = (s, c = document) => c.querySelector(s);

  /* ---------- modal de reserva manual ---------- */
  const modal = $('#reservaModal');
  if (modal) {
    document.querySelectorAll('.js-reserva').forEach(b => {
      b.addEventListener('click', () => {
        $('#reservaFecha').value = b.dataset.fecha;
        $('#reservaHora').value = b.dataset.hora;
        $('#reservaInfo').textContent = b.dataset.fecha + ' a las ' + b.dataset.hora + ' hs.';
        modal.hidden = false;
        const n = modal.querySelector('input[name=nombre]');
        if (n) n.focus();
      });
    });
    $('#reservaCancel').addEventListener('click', () => { modal.hidden = true; });
    modal.addEventListener('click', e => { if (e.target.id === 'reservaModal') modal.hidden = true; });

    const tel = modal.querySelector('input[name=telefono]');
    if (tel) tel.addEventListener('input', () => { tel.value = tel.value.replace(/\D/g, '').slice(0, 15); });
  }

  /* ---------- "Ver más ⋯" en las celdas del calendario ---------- */
  document.addEventListener('click', e => {
    const btn = e.target.closest('.js-vermas');
    if (!btn) return;
    const box = btn.closest('.cell-box');
    const det = box && box.querySelector('.cell-detalle');
    if (det) {
      det.hidden = !det.hidden;
      box.classList.toggle('abierto', !det.hidden);
    }
  });
})();
