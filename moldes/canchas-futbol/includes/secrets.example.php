<?php
/**
 * PLANTILLA DE CREDENCIALES.
 *
 * Copiar este archivo a `secrets.php` (misma carpeta) y completar los valores.
 * `secrets.php` está en .gitignore: NUNCA se sube al repositorio.
 *
 *     cp includes/secrets.example.php includes/secrets.php
 *
 * Si `secrets.php` no existe, el bot no puede conectarse a la base y el panel
 * queda cerrado. Es el comportamiento buscado: sin credenciales, nada funciona.
 */

/* ---------------- Base de datos (MySQL / MariaDB) ----------------
 * El hosting compartido de Hostinger solo ofrece MySQL. En su panel, tanto el
 * nombre de la base como el del usuario vienen con un prefijo (uXXXXXX_): hay
 * que copiarlos tal cual figuran ahí.
 */
define('DB_HOST', 'localhost');
define('DB_PORT', '3306');
define('DB_NAME', 'CAMBIAR_DB_NAME');
define('DB_USER', 'CAMBIAR_DB_USER');
define('DB_PASS', 'CAMBIAR_DB_PASS');

/* ---------------- Panel de administración ----------------
 * Se guarda el HASH de la contraseña, nunca la contraseña en texto plano:
 * así, si alguien llega a leer este archivo (backup, soporte del hosting,
 * un .zip por mail), no se lleva una contraseña usable.
 *
 * Para ponerla o cambiarla, sin tocar este archivo a mano:
 *
 *   php bin/set-password.php <carpeta-del-sitio>
 *
 * Te la pide por teclado y escribe el hash acá abajo.
 */
define('ADMIN_PASSWORD_HASH', '');

/* ---------------- WhatsApp Cloud API ----------------
 * Se sacan de developers.facebook.com → tu app → WhatsApp.
 *
 * WA_TOKEN            token de acceso permanente del usuario de sistema.
 *                     El token temporal de la consola dura 24 h: sirve para
 *                     probar, no para dejar un cliente andando.
 * WA_PHONE_NUMBER_ID  el ID del número (NO el número en sí).
 * WA_VERIFY_TOKEN     lo inventás vos. Meta lo repite al dar de alta el
 *                     webhook y hay que devolverlo igual.
 * WA_APP_SECRET       "Clave secreta de la aplicación". Con esto se verifica
 *                     que cada POST venga de verdad de Meta: sin verificar la
 *                     firma, cualquiera que descubra la URL del webhook puede
 *                     simular mensajes y reservar a nombre de otro.
 *
 * Con estos vacíos el bot no manda ni recibe, pero el panel y el simulador
 * por consola funcionan igual.
 */
define('WA_TOKEN', '');
define('WA_PHONE_NUMBER_ID', '');
define('WA_VERIFY_TOKEN', '');
define('WA_APP_SECRET', '');

/* ---------------- IA para mensajes libres (opcional) ----------------
 * Solo se usa cuando el cliente escribe algo que el menú no cubre.
 * Si queda vacío, el bot funciona igual: cae al menú y pide elegir una opción.
 */
define('ANTHROPIC_API_KEY', '');

/* ---------------- Email (SMTP) ----------------
 * MAIL_PASS es una "Contraseña de aplicación" de Gmail, no la de la cuenta.
 * Opcional: por WhatsApp la confirmación ya va por el chat. Si el cliente
 * igual deja su email, se le manda también por ahí.
 */
define('MAIL_USER', '');
define('MAIL_PASS', '');
