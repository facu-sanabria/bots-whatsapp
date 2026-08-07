# Guion del bot de canchas

Contrato de conversación. **Esto no se reinventa por cliente**: lo que cambia
por cliente son los datos y, si hace falta, alguna frase suelta desde
`guion` en su `negocio.php`. Si un cliente necesita otro flujo, se discute
cambiar el molde.

Todos los textos viven en `includes/guion.php`. La lógica, en
`includes/conversacion.php`. Están separados a propósito: el guion se corrige
muchas más veces que la máquina de estados.

## Cómo probarlo

```
php -c moldes/<rubro>/php-local.ini bin/simular-conversacion.php clientes/<slug>
```

Corre la conversación entera por consola, sin Meta ni teléfono. Se escribe
texto libre o el número de una opción. `reset` arranca de cero, `salir`
termina. **Cambiar una frase y verla acá toma dos segundos**; probarla en
WhatsApp toma diez minutos. Afinar el guion se hace acá.

Los guiones automáticos están en `tests/verify_conversacion.sh`.

## Cómo habla

- **Tuteo rioplatense**, como atiende el dueño de la cancha. "Reservá", no
  "Reserve usted".
- **Mensajes cortos.** En el celular, cuatro líneas ya es un scroll. Si un
  mensaje no entra en una pantalla, va partido en dos.
- **Una pregunta por mensaje.** Nunca "¿qué día y a qué hora?".
- **Sin emojis decorativos.** Uno solo, y solo cuando marca un estado: el ✅ de
  la confirmación. Un bot lleno de emojis se lee como spam.
- **Nada de disculpas ni de relleno.** "No encuentro un turno con ese código"
  alcanza; "¡Ups! Lo sentimos muchísimo" no agrega nada.
- **El error dice qué hacer.** No "código inválido", sino "fijate que esté bien
  escrito".

## El flujo

```
inicio → menu ─┬─ reservar → recurso → dia → hora → [nombre] → confirmar → ✅
               ├─ ver      → codigo  → muestra el turno
               └─ cancelar → codigo  → cancelar_confirmar → cancelado
```

Decisiones que ya están tomadas y conviene no deshacer:

- **Con una sola cancha no se pregunta cuál.** Se sigue de largo, que es lo que
  haría el dueño por teléfono.
- **El nombre se pregunta una sola vez.** Queda guardado contra el teléfono y
  no se vuelve a pedir nunca, ni en conversaciones nuevas.
- **No se pide email.** El teléfono ya viene con el mensaje. Cada dato extra
  que hay que tipear es gente que abandona.
- **"hola", "menu", "volver" reinician desde cualquier paso.** Es la salida de
  emergencia cuando alguien se pierde.
- **La sesión vence** (30 min por defecto). Retomar un turno a medias de hace
  dos días es peor que arrancar de nuevo, y el bot lo dice antes de hacerlo.
- **El horario se revalida al confirmar.** Entre que el cliente lo eligió y
  apretó Confirmar, otro pudo tomarlo: en ese caso el bot lo dice y vuelve a
  ofrecer días, no tira un error sin salida.
- **Cancelar siempre pide confirmación**, y respeta la ventana de horas del
  negocio.

## La capa de IA

El bot es **híbrido**: menú por defecto, IA solo cuando el cliente escribe algo
que el menú no cubre. Tocar un botón nunca gasta una llamada al modelo.

`includes/intencion.php` recibe el mensaje libre y devuelve un JSON con la
intención y, si los mencionó, la cancha, la fecha, la hora o el código. Con eso
la conversación avanza hasta donde alcancen los datos: "tenés cancha mañana a
las 3?" salta directo a la confirmación.

**La regla que no se toca: la IA nunca decide disponibilidad.** Traduce lenguaje
a parámetros y nada más. Todo lo que propone se valida antes de usarse — la
cancha tiene que existir, la fecha no puede ser pasada, la hora tiene que ser
una hora, y sobre todo **el horario se consulta contra el motor antes de
ofrecérselo a nadie**. Si el modelo propone las 18:00 y las 18:00 están tomadas,
el bot dice que se las ganaron de mano y ofrece las libres.

Sin `ANTHROPIC_API_KEY` configurada la capa devuelve `null` y el bot cae al
menú. La IA es una mejora, no un requisito: el bot funciona igual sin ella.

Detalles del modelo:

- `claude-haiku-4-5` — es una clasificación corta, no hace falta más.
- Salida estructurada (`output_config.format`), así que la respuesta viene como
  JSON válido sin pedirlo por prompt ni parsearlo a mano.
- **Sin `effort`**: Haiku 4.5 lo rechaza. Va solo `format`.
- HTTP directo por curl y no el SDK de PHP: el molde se despliega copiando la
  carpeta al hosting, sin `composer install`.

Los tests (`tests/verify_intencion.sh`) reemplazan el transporte por una función
que devuelve lo que se quiera —incluida basura— y verifican que nada de eso se
salte al motor.

## Los límites de WhatsApp

No son sugerencias, son límites de la API:

| Elemento | Máximo |
|---|---|
| Botones | 3 |
| Filas de una lista | 10 |
| Título de una opción | 24 caracteres |
| Descripción de una opción | 72 caracteres |

`msgBotones()` pasa solo a lista si le dan más de 3 opciones, así que no hace
falta acordarse. Lo que sí hay que cuidar es el **largo de los títulos**: un
nombre de cancha muy largo se corta.

## Escribir un texto nuevo

1. Agregarlo a `guionBase()` en `includes/guion.php`.
2. Usarlo con `texto('clave', ['variable' => 'valor'])`. Las variables se
   escriben `{asi}`.
3. Si la variable puede venir vacía —el precio cuando el negocio no cobra—,
   `texto()` ya limpia el renglón en blanco que queda.
4. Agregar el caso a `tests/verify_conversacion.php`.

## Lo que cambia por cliente

Del `spec.json`, vía `negocio.php`:

| Clave | Qué es |
|---|---|
| `identidad.nombre` | aparece en el saludo |
| `identidad.telefono` | a dónde deriva cuando algo se escapa del bot |
| `pago.modo` / `pago.senia_monto` | si muestra precio, y si habla de seña |
| `cancelacion.ventana_horas` | hasta cuándo deja cancelar solo |
| `bot.sesion_expira_minutos` | cuánto dura una conversación a medias |
| `bot.dias_a_ofrecer` | cuántos días para adelante ofrece |
| `bot.avisar_a[]` | teléfonos del dueño que reciben cada reserva nueva |
| `guion.<clave>` | pisa cualquier texto suelto |
