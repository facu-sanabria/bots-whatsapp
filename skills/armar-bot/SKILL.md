---
name: armar-bot
description: Genera el bot de WhatsApp que toma turnos de un cliente nuevo, a partir de un molde por rubro. Usar cuando el usuario pida "hacé el bot de <negocio>", "generá el bot de WhatsApp para <cliente>", "quiero un bot que tome turnos para <local>", "adaptá el molde de canchas a <negocio>", o pase los datos de un negocio (canchas, horarios, seña, teléfonos) para vender/entregar un bot. También para regenerar o actualizar un bot ya creado, o para afinar su guion de conversación.
---

# Armar bot (generar un cliente nuevo)

Convierte los datos de un negocio en un bot de WhatsApp propio bajo
`C:\bots-whatsapp\clientes\<slug>\`, copiado del molde de su rubro.

**No edites el código del molde ni de la copia a mano.** Todo sale de un
`spec.json` + el generador. Si el negocio necesita algo que el molde no soporta,
decilo y proponé cambiar el **molde** (trabajo aparte), no parchear la copia.

Este proyecto es **independiente de `C:\paginas-negocios\`**: son dos productos
que se venden por separado —la página web de reservas *o* el bot de WhatsApp—.
El motor de reservas es una copia; un arreglo acá no viaja solo al otro lado.

## Flujo

1. **Leé lo que el usuario ya dio.** Nombre, dirección, teléfono, canchas,
   horarios, seña, colores, logo.

2. **Completá lo que falte** con `references/inputs-checklist.md`. Preguntá solo
   lo que falta y en un solo mensaje: no interrogues de a un dato por vez. Lo
   opcional se puede dejar vacío; lo obligatorio (slug, rubro, nombre, al menos
   un recurso) no.

3. **Elegí el molde.** `ls C:\bots-whatsapp\moldes\`. Hoy existe
   `canchas-futbol` (slot fijo, seña, sin campos médicos). Si el rubro pedido no
   tiene molde, decilo: crear un molde nuevo es otro trabajo.

4. **Escribí el spec** en `C:\bots-whatsapp\clientes\<slug>.spec.json`, tomando
   `C:\bots-whatsapp\bin\spec.ejemplo.json` como base. El slug: minúsculas,
   números y guiones (ej. `cancha-el-potrero`). Las claves `_comentario_*` del
   ejemplo son documentación: el generador las descarta, no hace falta borrarlas.

5. **Mostrale el spec al usuario y esperá el OK** antes de generar. Es más barato
   corregir el JSON que la carpeta.

6. **Generá:**
   ```
   php C:/bots-whatsapp/bin/generar-cliente.php C:/bots-whatsapp/clientes/<slug>.spec.json
   ```
   Devuelve JSON con la ruta y **la contraseña del panel** (una sola para todo el
   negocio). Se muestra una sola vez: pasásela al usuario en tu respuesta. En
   disco solo queda su hash, en `includes/secrets.php`, que no se versiona.
   Si el usuario quiere elegir la contraseña él:
   `php bin/set-password.php clientes/<slug>`.
   Para regenerar un cliente existente: `--force` (pisa la carpeta; avisá antes,
   porque se pierden los cambios hechos a mano en esa copia).

7. **Verificá** (ver "Verificación" abajo) y reportá qué quedó listo y qué falta.

8. **Conectar WhatsApp: solo si el usuario lo pide.** Seguí
   `references/deploy-steps.md`. Si faltan credenciales de Meta, dejá el bot
   listo para conectar y decí exactamente qué falta. No inventes credenciales ni
   las guardes en el repo.

## El guion no se reinventa por cliente

El molde ya trae la conversación terminada: el flujo, los textos, los pasos y la
capa de IA. **No la rediseñes ni escribas una máquina de estados nueva para un
cliente.** Leé `moldes/<rubro>/GUION.md` antes de tocar nada de la conversación.

Lo que cambia de un cliente a otro sale del spec, no del código:

- `identidad.nombre` — aparece en el saludo.
- `identidad.telefono` — a dónde deriva cuando algo se escapa del bot.
- `pago.modo` / `pago.senia_monto` — si el bot dice un precio, y si habla de seña.
- `cancelacion.ventana_horas` — hasta cuándo deja cancelar solo.
- `bot.avisar_a[]` — los teléfonos del dueño que reciben aviso de cada reserva.
- `bot.sesion_expira_minutos`, `bot.dias_a_ofrecer` — cuánto dura una
  conversación a medias y cuántos días para adelante ofrece.
- `guion.<clave>` — pisa cualquier texto suelto, sin bifurcar el molde.

Si el usuario quiere cambiar cómo habla el bot, la respuesta casi siempre es una
clave en `guion`, no código.

## Afinar el guion

Cuando el usuario pida cambios en cómo conversa el bot, **probalo en el
simulador** antes de tocar nada:

```
php -c moldes/<rubro>/php-local.ini bin/simular-conversacion.php clientes/<slug>
```

Corre la conversación entera por consola, sin Meta ni teléfono. Cambiar una
frase y verla toma dos segundos; probarla en WhatsApp toma diez minutos. Mostrale
al usuario la conversación tal como quedó, no solo el texto que cambiaste.

## Verificación

Antes de decir que está listo:

```
php -l C:/bots-whatsapp/clientes/<slug>/includes/negocio.php
```
- El árbol tiene `public/`, `includes/`, `templates/`, `setup.sql`.
- `negocio.php` refleja lo que pidió el usuario (nombre, seña, cancelación,
  teléfonos a avisar).
- `setup.sql` tiene un `INSERT INTO recursos` por cada recurso del spec.
- Probalo de verdad: creá una base, corré el `setup.sql`, completá los `DB_*` de
  `clientes/<slug>/includes/secrets.php` (gitignoreado) y conversá con el bot:
  ```
  mysql -u root -e "CREATE DATABASE <slug>_test"
  mysql -u root <slug>_test < clientes/<slug>/setup.sql
  php -c moldes/<rubro>/php-local.ini bin/simular-conversacion.php clientes/<slug>
  ```
  Reservá un turno de punta a punta y borralo después. Es la verificación que más
  rápido muestra un horario, un precio o un texto mal cargado.
- El panel del dueño abre:
  ```
  php -c moldes/<rubro>/php-local.ini -S localhost:8020 -t clientes/<slug>/public
  ```

## Reglas

- **Nunca commitear credenciales.** Todas viven en `includes/secrets.php`, que
  está en `.gitignore`: base de datos, token y App Secret de WhatsApp, API key de
  Anthropic, hash de la contraseña del panel y cuenta SMTP. Lo versionado es
  `secrets.example.php`, con placeholders. `clientes/*/setup.sql` también está
  ignorado, y `clientes/demo-*/` entero.
- El repositorio está pensado para ser **público**: antes de commitear, que no
  entre ninguna credencial real ni siquiera en un comando de ejemplo dentro de la
  documentación.
- **El número de WhatsApp es del cliente, no tuyo.** Un número registrado en el
  Cloud API deja de funcionar en la app normal de WhatsApp: el negocio necesita
  una línea aparte. Decilo antes de vender, no después.
- Un cliente = una carpeta = una base de datos. No hay multi-tenant.
- La IA es opcional. Sin `ANTHROPIC_API_KEY` el bot funciona igual, solo que con
  el menú. No la presentes como un requisito.
