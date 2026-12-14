---
id: DEC-194-01
title: "La migración desde mod_exescorm trae el historial de intentos cuando reproduce la nota copiada"
status: Proposed
date: 2026-12-06
tracking_issue: 194
deciders:
  - erseco
  - claude-code
sources:
  - REPO-001
  - REPO-004
related:
  adrs: [DEC-13-05, DEC-13-12, DEC-0-07, DEC-0-08, DEC-193-01]
ai_assistance:
  tool: claude-code
  model: claude-fable-5-2
---

# DEC-194-01: La migración desde mod_exescorm trae el historial de intentos cuando reproduce la nota copiada

## Contexto

La herramienta de migración ([[DEC-13-05]], [[DEC-13-12]]) crea una actividad nueva por
cada actividad de mod_exescorm (REPO-001) y copia la nota final de cada alumno al ítem
global ([[DEC-0-08]]). No copiaba ningún intento: `docs/MIGRATION.md` lo dejaba como «no
recomendado todavía» y pedía, antes de hacerlo, una especificación escrita del mapeo,
datos de paquetes reales y pruebas que compararan el libro de calificaciones antes y
después.

Copiar sólo la nota tiene dos efectos:

1. el informe de intentos de la actividad nueva empieza vacío;
2. la nota copiada no tiene intentos detrás. `mod_exelearning` calcula la nota a partir
   de los intentos ([[DEC-0-07]]), así que el primer intento que el alumno haga en la
   actividad nueva es el único que cuenta y su puntuación sustituye a la nota copiada
   (con «nota más alta», un 90 copiado pasa a 20 si el intento nuevo saca 20).

## Problema

Los modelos no coinciden. mod_exescorm, copia de mod_scorm (REPO-004), guarda una fila
por elemento `cmi.*`, SCO e intento en `exescorm_scoes_track` y calcula la nota con dos
ajustes (`grademethod` para puntuar un intento y `whatgrade` para elegir entre
intentos). `mod_exelearning` guarda una fila por intento e ítem en `exelearning_attempt`
y un único método de calificación. Hay que decidir qué se traduce, cómo, y qué se hace
cuando la traducción no da la misma nota.

## Decisión

`attempt_history_migrator` se ejecuta después de copiar las notas finales y crea un
intento global (`itemnumber` 0) por cada intento SCORM:

| mod_exescorm | mod_exelearning |
|---|---|
| Número de intento | El mismo número |
| `cmi.core.score.raw` | Puntuación del intento, llevada a la escala 0–100 igual que la nota final |
| Método «Objetos de aprendizaje»: intento completado o aprobado | 100; si no, 0 |
| `cmi.core.lesson_status` | Estado; lo que no sea `passed`, `failed`, `completed` o `incomplete` pasa a `incomplete` |
| `x.start.time` y última escritura del intento | Fechas del intento |
| `whatgrade` (más alta, media, primero, último) | `grademethod` de la actividad nueva |

Reglas:

- **La nota copiada manda y no cambia nunca.** El historial de un alumno se migra sólo
  si, calculado con el método de la actividad nueva, da la nota que se copió. No hay
  tolerancia: se compara con lo que daría el intento único con la nota copiada, y el
  historial se queda sólo si no se aleja más de la nota que él. Un intento guarda su
  puntuación como fracción con cinco decimales, así que una nota sobre 100 se recalcula
  con tres: una nota copiada de 33,33333 pasa a 33,333 en el primer recálculo, con
  historial o sin él. Si no, sus intentos SCORM se quedan en el origen.
- **Una nota copiada siempre tiene un intento detrás.** Al alumno cuyo historial no se
  migra se le crea un único intento de partida: el número 1, con la nota copiada, con
  la fecha en que se copió y sin token. Nada dice cómo terminó, así que su estado es
  `incomplete` y no completa la actividad por sí solo. Vale igual para una nota puesta
  en el libro de calificaciones a quien no hizo ningún intento.
- No se migran los intentos sin puntuación; mod_exescorm tampoco los cuenta en la media.
- Sólo paquetes con un SCO (lo que exporta eXeLearning) y elementos SCORM 1.2. En
  cualquier otro caso cada alumno conserva su nota final como único intento.
- Los intentos migrados no llevan token de sesión: nada puede escribir en ellos ni
  continuarlos ([[DEC-193-01]]). El siguiente intento del alumno se numera a continuación.
- La actividad nueva se crea oculta y se muestra, si el origen lo está, cuando ya tiene
  contenido, notas e intentos. Así un alumno no puede responder en ella mientras se
  migra. Quien pueda ver actividades ocultas y ya tenga intentos en ella se deja como
  está: sus intentos SCORM ocuparían los mismos números. Ocultarla no impide responder
  a quien ve lo oculto, así que la comprobación y la inserción de cada alumno van bajo
  el mismo bloqueo que su registro (`attempts::lock_user()`): un envío entra antes, y
  se conserva, o después, numerado tras el historial. Sin él, un envío entre la lectura
  y la inserción duplicaba el número del intento, la migración fallaba y la
  compensación borraba la actividad con ese envío. Además la actividad no registra nada
  hasta publicarse (`exelearning.migrating`, que `publish()` pone a 0 en su
  transacción): un envío anterior a la copia de notas quedaba bajo la nota copiada con
  un intento que no la daba, y sin su historial. El envío se responde `migrating` y el
  visor lo reenvía.
- La migración reclama el origen (`exelearning_migration`) antes de mostrar la
  actividad, en la misma transacción: si otra ejecución lo reclamó antes, esta falla
  con su actividad aún oculta, y una actividad que no se pudo mostrar no deja el
  origen marcado como migrado.
- La actividad de origen no se toca.

## Alternativas descartadas

- **Dejar sin intentos al alumno cuyo historial no se migra.** Fue la primera versión.
  Su nota copiada duraba hasta su siguiente intento, que al ser el único la sustituía
  con cualquier método de calificación: el problema que este cambio quería resolver
  seguía en pie para ellos.
- **Dar a ese intento el estado `completed`.** Con la regla de finalización por estado
  completaría la actividad a alumnos de los que no se sabe si la terminaron.
- **Aceptar el historial con una tolerancia de redondeo.** mod_exescorm redondea la media
  a un entero (33 donde los intentos dan 33,33) y toma como «último intento» el último
  completado o aprobado. Con tolerancia, esos alumnos tendrían historial, pero su nota
  cambiaría hasta medio punto en el siguiente recálculo sin que hayan hecho nada, y
  podría cruzar la nota de aprobado. Se prefiere que una migración no mueva ninguna nota.
- **Una tolerancia pequeña (0,01) para absorber redondeos de coma flotante.** Fue la
  primera versión. Dejaba pasar medias que mod_exescorm había redondeado a un entero
  cercano: 49,99667 donde la nota copiada es 50. El primer recálculo publicaba 49,99667,
  por debajo de una nota de aprobado de 50.
- **Dejar visible la actividad mientras se migra.** Fue la primera versión. Un alumno
  que respondía en ella en ese rato se quedaba con la nota copiada sin intentos que la
  respaldaran, y si su envío caía justo antes de insertar el historial, la migración de
  esa actividad fallaba y se borraba con su respuesta.
- **Imitar esas dos reglas de mod_exescorm en el cálculo de la actividad nueva.** Sería
  cambiar cómo califica el plugin para todas las actividades por una peculiaridad del
  origen.
- **Migrar el detalle por iDevice.** `cmi.suspend_data` de los paquetes reales nombra
  posiciones locales de cada página, no el `objectid` del iDevice ([[DEC-193-01]]), así
  que no se puede atribuir con seguridad.
- **Copiar los `cmi.*` en bruto.** La actividad nueva no tiene dónde guardarlos ni los
  usa; siguen en el origen, que no se borra.
- **Mantener «nota más alta» en la actividad nueva.** Con otro `whatgrade` en el origen,
  el historial no reproduciría la nota y no se migraría casi nunca.

## Consecuencias

- La actividad migrada hereda el método de calificación entre intentos del origen, en
  vez de quedar siempre en «nota más alta».
- Los intentos posteriores del alumno se califican junto con los migrados.
- Los intentos migrados cuentan para `maxattempt` si se fija un límite después.
- Quedan sin historial, con la nota intacta y guardada como único intento: las notas
  modificadas o puestas a mano en el libro de calificaciones, las medias con decimales,
  los «último intento» cuyo último intento no se completó y los paquetes con varios SCO.
  Su siguiente intento se califica junto con ese. Con «nota más alta» la nota copiada
  se mantiene salvo que la superen y con «primer intento» se mantiene siempre; con
  «media» cuenta como un intento aunque venga de varios; con «último intento» el
  intento nuevo la sustituye, que es lo que significa ese método.
- Ese intento cuenta como uno para `maxattempt`, haya hecho el alumno varios intentos en
  el origen o ninguno.
- «Último intento» en la actividad nueva es el más reciente, esté terminado o no;
  mod_exescorm conservaba la nota del último completado. La nota de un alumno puede
  bajar mientras tiene un intento a medias.
- La fecha de un intento migrado es la última vez que se escribió su puntuación o su
  estado, no su último guardado de cualquier otro dato.
- Las actividades ya migradas con una versión anterior no se revisan: la herramienta las
  salta como «ya migradas».
- El mismo código serviría para cualquier módulo con una tabla `<módulo>_scoes_track`,
  pero mod_scorm movió su seguimiento a otras tablas en Moodle 4.3: necesitaría su
  propio lector.

## Verificación

- Datos reales: con mod_exescorm instalado junto al plugin en Moodle 5.0, tres alumnos
  hicieron siete intentos en un navegador sobre una exportación SCORM 1.2 de eXeLearning.
  Lo que mod_exescorm guardó, y las notas que publicó con cinco configuraciones de
  calificación, están en `tests/fixtures/migration/exescorm-attempts.json`. La migración
  real dio las mismas notas en las cinco, antes y después de recalcular.
- `tests/local/migration/attempt_history_migrator_test.php`: el mapeo, cada método de
  calificación, el cambio de escala, los casos en que la nota queda como único intento
  (y qué deja de ella un intento posterior con cada método), la reproducción de los
  datos reales y un intento posterior calificado junto a los migrados.
- `tests/local/migration/migration_service_test.php`: la migración completa de una
  actividad de mod_exescorm trae la nota, el método y los intentos.
