# Checklist de datos para generar un bot

Cada fila = una clave del `spec.json`. Preguntá junto todo lo que falte.

## Obligatorios

| Dato | Clave | Notas |
|---|---|---|
| Slug | `slug` | minúsculas/números/guiones. Es el nombre de la carpeta. |
| Rubro | `rubro` | Nombre del molde. Hoy: `canchas-futbol`. |
| Nombre del negocio | `identidad.nombre` | El bot lo usa para presentarse. |
| Recursos | `recursos[]` | Al menos uno. Ver abajo. |

### Recursos (canchas / peluqueros / estaciones)

Por cada uno: `nombre` (obligatorio), `dias` (ISO `1`=Lun … `7`=Dom, default
`1,2,3,4,5,6,7`), `hora_inicio` / `hora_fin` (`HH:MM`, default `09:00`–`23:00`),
`precio` (default `pago.precio_default`).

Preguntas útiles: *¿cuántas canchas y cómo se llaman? ¿todas abren el mismo
horario? ¿todas valen lo mismo?*

**El nombre importa más que en la página web**: es lo que el cliente va a leer en
una lista de WhatsApp, y se corta a 24 caracteres. "Cancha 1 (F5) techada" no
entra.

## Opcionales (si faltan, quedan vacíos o caen al preset)

| Dato | Clave | Default |
|---|---|---|
| Dirección | `identidad.direccion` | vacío |
| Teléfono | `identidad.telefono` | vacío. **Es a dónde deriva el bot** cuando algo se le escapa: sin esto, no tiene a quién mandar al cliente. |
| Email | `identidad.email` | vacío |
| Google Maps | `identidad.maps` | vacío |
| Dominio | `identidad.sitio_url` | vacío. Va en los emails. |
| Avisos al dueño | `bot.avisar_a[]` | vacío. Teléfonos que reciben aviso de cada reserva nueva, con código de país y sin signos: `5491155550000`. |
| Duración de la sesión | `bot.sesion_expira_minutos` | 30 |
| Días que ofrece | `bot.dias_a_ofrecer` | 7 |
| Textos del bot | `guion.<clave>` | los del molde. Ver `moldes/<rubro>/GUION.md`. |
| Logo | `branding.logo` | ruta a un archivo local. Solo se usa en el panel del dueño. |
| Color primario / secundario | `branding.color_primario` / `_secundario` | verde del preset. Solo el panel. |
| Duración del turno | `slot.intervalo_minutos` | 60 |
| Modo de pago | `pago.modo` | `senia` \| `total` \| `ninguno` |
| Monto de la seña | `pago.senia_monto` | 0 |
| Precio por defecto | `pago.precio_default` | 0 |
| Cancelación por el bot | `cancelacion.habilitada` + `ventana_horas` | sí, 2 hs |
| Contraseña del panel | `admin_password` | si no viene, el generador crea una aleatoria y la devuelve una sola vez |

## Lo que NO se pregunta al armar el spec

- **Token y App Secret de WhatsApp:** van en `includes/secrets.php` al conectar
  el bot, no en el spec. Ver `deploy-steps.md`.
- **API key de Anthropic:** ídem. Y es opcional — sin ella el bot anda con el
  menú.
- **Credenciales de la base y del SMTP:** solo en el paso de conexión, y van a
  `includes/secrets.php`, que está en `.gitignore`.
- **La contraseña del panel:** la genera el generador, salvo que el usuario pida
  una específica (`admin_password`). En disco solo queda su hash.

## Lo que sí conviene avisar antes de vender

- **El bot necesita un número de WhatsApp aparte.** Un número registrado en el
  Cloud API deja de andar en la app normal: si el negocio convierte el número por
  el que ya lo escriben, se queda sin WhatsApp en el celular. Necesita una
  segunda línea.
- **El dueño igual recibe un panel web** para ver y bloquear turnos, aunque haya
  comprado solo el bot.
