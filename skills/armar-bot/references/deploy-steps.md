# Conectar un bot a WhatsApp

Es **opcional** y siempre necesita credenciales del dueño. Si falta alguna, hacé
todo lo demás y decí exactamente qué quedó pendiente. Nunca inventes credenciales
ni las escribas en un archivo versionado.

## 1. Base de datos

El motor es **MySQL/MariaDB**: el hosting compartido de Hostinger solo ofrece
MySQL, y Postgres ahí obliga a un VPS.

1. Crear una base vacía en el hosting (hPanel → Bases de datos MySQL). Anotá el
   nombre y el usuario **con el prefijo** que Hostinger les agrega (`uXXXXXX_`).
2. Correr el `setup.sql` del cliente:
   ```
   mysql -h <host> -u <user> -p <db> < clientes/<slug>/setup.sql
   ```
   O desde hPanel → phpMyAdmin → Importar. Es idempotente: correrlo dos veces
   actualiza en lugar de duplicar.
3. Completar en `clientes/<slug>/includes/secrets.php`: `DB_HOST` (`localhost` en
   Hostinger), `DB_PORT` (`3306`), `DB_NAME`, `DB_USER`, `DB_PASS`.
   **Ese archivo está en `.gitignore`: no lo commitees.**

## 2. Subir los archivos

- Subir toda la carpeta `clientes/<slug>/`.
- **El dominio tiene que apuntar a `public/`**, no a la raíz. `includes/` y
  `templates/` tienen `.htaccess` que bloquea el acceso directo, pero igual no
  deben quedar bajo el docroot.
- PHP 8 con `pdo_mysql` y `curl` habilitados (en Hostinger vienen activos).
- El webhook necesita **HTTPS**: Meta no acepta `http://`.

## 3. La app de Meta

1. Crear una app en [developers.facebook.com](https://developers.facebook.com) y
   agregarle el producto **WhatsApp**.
2. Meta da un **número de prueba gratis**. Alcanza para el demo y para
   mostrárselo a un cliente sin registrar ningún número real.
3. Copiar a `includes/secrets.php`:
   - `WA_PHONE_NUMBER_ID` — el **ID** del número, no el número.
   - `WA_TOKEN` — el token de acceso.
   - `WA_APP_SECRET` — "Clave secreta de la aplicación", en Configuración →
     Básica.
   - `WA_VERIFY_TOKEN` — ya viene generado por el generador; no hace falta
     tocarlo, solo copiarlo al paso siguiente.

> El token temporal de la consola **dura 24 horas**. Sirve para probar, no para
> dejar un cliente andando: para eso hace falta un token permanente de usuario de
> sistema (Business Settings → Usuarios del sistema).

## 4. Dar de alta el webhook

En la app de Meta → WhatsApp → Configuración → Webhooks:

- **URL de devolución de llamada:** `https://<dominio>/webhook.php`
- **Token de verificación:** el `WA_VERIFY_TOKEN` de `secrets.php`
- **Campos:** suscribir `messages`

Meta hace un GET de verificación en el momento. Si falla:

- Revisá que `WA_VERIFY_TOKEN` sea idéntico de los dos lados.
- Revisá que la URL sea HTTPS y responda públicamente.

**Sin `WA_APP_SECRET` el webhook rechaza todos los POST**, a propósito: es lo
único que distingue un mensaje de Meta de cualquiera que descubra la URL. Si el
alta funciona pero el bot no contesta nada, ese es el primer lugar donde mirar.

## 5. IA para mensajes libres (opcional)

`ANTHROPIC_API_KEY` en `secrets.php`. Sin ella, el bot funciona con el menú y
nada más — no es un requisito.

Definir de quién es la key: una tuya para todos los clientes (vos pagás y
cobrás), o una por cliente (paga él). Cambia dónde vive y quién recibe la factura.

## 6. Email (opcional)

`MAIL_USER` y `MAIL_PASS` en `secrets.php`. `MAIL_PASS` es una **App Password**
de Gmail, no la contraseña de la cuenta, con verificación en dos pasos activada.

Por WhatsApp la confirmación ya va por el chat, así que esto es un extra. Si
falta, las reservas se crean igual.

## 7. Entrega al dueño

- El número de WhatsApp del bot.
- URL del panel (`/admin.php`) y **la contraseña** que devolvió el generador. Es
  la única que existe: quien entra gestiona todas las canchas.
- Cómo cambiarla: `php bin/set-password.php clientes/<slug>`.
- Recordarle que el número del bot **no sirve como WhatsApp normal**.

## Checklist final

- [ ] El GET de verificación del webhook devuelve el desafío.
- [ ] Escribiéndole al número, el bot saluda y ofrece el menú.
- [ ] Se puede reservar un turno de punta a punta y llega el código `RES-…`.
- [ ] Con el código se puede consultar y cancelar.
- [ ] El dueño recibe el aviso de la reserva nueva (si se cargó `bot.avisar_a`).
- [ ] El login del panel funciona con la contraseña entregada.
- [ ] La grilla semanal muestra la reserva de prueba.
- [ ] Borrar la reserva de prueba antes de entregar.
