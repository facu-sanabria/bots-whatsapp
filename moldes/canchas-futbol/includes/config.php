<?php
/**
 * Constantes globales del molde. Los datos del negocio viven en negocio.php
 * (ver perfil.php). Este archivo solo expone constantes que el motor de slots
 * necesita, derivadas del perfil.
 */
require_once __DIR__ . '/perfil.php';

// Intervalo de cada slot (minutos). Sale del preset/negocio.
define('INTERVALO_MINUTOS', (int) cfg('slot.intervalo_minutos', 60));

// Horarios por defecto si un recurso no define los suyos.
define('HORA_INICIO', (string) cfg('horario_default.inicio', '09:00'));
define('HORA_FIN',    (string) cfg('horario_default.fin', '23:00'));

// Días a mostrar (calendario legacy).
define('DIAS_DISPONIBLES', (int) cfg('dias_disponibles', 14));

// Precio por defecto si el recurso no tiene configuración propia.
define('PRECIO_DEFAULT', (float) cfg('pago.precio_default', 0));

// Zona horaria.
date_default_timezone_set((string) cfg('timezone', 'America/Argentina/Buenos_Aires'));
