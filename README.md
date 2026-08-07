# bots-whatsapp

Generador de bots de WhatsApp que toman turnos, derivados de un molde por rubro.

- `moldes/<rubro>/` — plantilla generalizada por rubro (hoy `canchas-futbol`).
- `clientes/<slug>/` — bot generado por la skill `armar-bot`, uno por venta.
- `bin/generar-cliente.php` — el generador (copia el molde, escribe la config y
  el `setup.sql`).
- `bin/simular-conversacion.php` — corre el bot entero por consola, sin Meta ni
  teléfono. Es la forma de probar y afinar el guion.
- `skills/armar-bot/` — la skill de Claude Code que orquesta todo.

Corre sobre **PHP 8 + MySQL/MariaDB** en hosting compartido: el Cloud API de
WhatsApp es un webhook, no necesita un proceso corriendo ni un VPS.

## Relación con `paginas-negocios`

Son dos proyectos **independientes** y dos productos que se venden por separado:
el negocio compra la página web de reservas *o* el bot de WhatsApp.

El motor de reservas (`includes/motor.php`, `includes/reservas.php`) se copió de
allá como punto de partida y desde entonces cada proyecto evoluciona solo. Un
arreglo en el motor **no viaja solo** al otro repositorio: hay que llevarlo a
mano. Es el precio de que tocar el bot no pueda romper las páginas.

Lo que sí se mantiene igual es el **esquema de la base**. Las tablas `recursos`,
`reservas`, `bloqueos`, `bloqueos_rango` y `configuracion_recurso` son idénticas
a las de `paginas-negocios`, así que un negocio que compre los dos productos
puede apuntarlos a una sola base: un turno tomado por WhatsApp desaparece del
sitio web en el acto, sin riesgo de sobreturno.

## Cómo conversa el bot

Híbrido. Por defecto, menú con los botones y listas nativos de WhatsApp: es
instantáneo, no cuesta nada y no puede ofrecer un horario que no existe. Cuando
el cliente escribe algo libre que el menú no cubre, entra una capa de IA que
**solo traduce lenguaje a parámetros**: la disponibilidad la sigue decidiendo el
motor, y todo lo que proponga la IA se valida antes de confirmar. Sin API key
configurada, el bot cae al menú y sigue funcionando.

Ver `moldes/canchas-futbol/GUION.md`.

## Cómo probarlo

Sin WhatsApp, que es como se trabaja el 90% del tiempo:

```bash
# la conversación entera por consola
php -c moldes/<rubro>/php-local.ini bin/simular-conversacion.php clientes/<slug>

# los tests (necesitan un MySQL local)
cd moldes/<rubro>
bash tests/verify_schema.sh        # las tablas y el índice antisobreturno
bash tests/verify_reservas.sh      # el motor: doble reserva, cancelar, email opcional
bash tests/verify_conversacion.sh  # los guiones completos, punta a punta
bash tests/verify_whatsapp.sh      # firma, idempotencia, parseo y payloads
bash tests/verify_intencion.sh     # que la IA no pueda saltarse al motor
php  -c php-local.ini tests/verify_perfil.php
```

En Windows, si el cliente `mysql` no está en el PATH:
`MYSQL_BIN="C:/xampp/mysql/bin/mysql.exe" bash tests/...`

## Conectarlo a WhatsApp

1. Crear una app en [developers.facebook.com](https://developers.facebook.com)
   y agregarle el producto **WhatsApp**. Da un **número de prueba gratis**:
   alcanza para armar el demo y mostrárselo a un cliente sin registrar ningún
   número real.
2. Completar en `includes/secrets.php` del cliente: `WA_TOKEN`,
   `WA_PHONE_NUMBER_ID` y `WA_APP_SECRET` (la "Clave secreta de la aplicación").
   `WA_VERIFY_TOKEN` ya viene generado.
3. Dar de alta el webhook en `https://<dominio>/webhook.php`, con ese
   `WA_VERIFY_TOKEN`, y suscribirlo al campo **messages**.

El token temporal de la consola de Meta dura 24 h: sirve para probar, no para
dejar un cliente andando. Para eso hace falta un token permanente de usuario de
sistema.

**Sin `WA_APP_SECRET` el webhook rechaza todo**, a propósito: es lo que
distingue un mensaje de Meta de cualquiera que haya descubierto la URL.

## Credenciales

**Este repositorio es público. Ninguna credencial vive acá dentro.**

Todo lo secreto de un bot va en `includes/secrets.php`, que está en
`.gitignore` y nunca se commitea:

| Qué | Constante |
|---|---|
| Base de datos | `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS` |
| WhatsApp Cloud API | `WA_TOKEN`, `WA_PHONE_NUMBER_ID`, `WA_VERIFY_TOKEN`, `WA_APP_SECRET` |
| IA para mensajes libres (opcional) | `ANTHROPIC_API_KEY` |
| Contraseña del panel (**hash**) | `ADMIN_PASSWORD_HASH` |
| Cuenta SMTP (opcional) | `MAIL_USER`, `MAIL_PASS` |

Lo versionado es la plantilla `includes/secrets.example.php`, con placeholders.

```bash
cp includes/secrets.example.php includes/secrets.php
# completar los valores
php bin/set-password.php clientes/<slug>   # contraseña del panel, hasheada
```

También está ignorado `clientes/*/setup.sql`, que lleva el esquema con los datos
del cliente.
