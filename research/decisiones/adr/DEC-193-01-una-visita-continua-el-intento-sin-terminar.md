---
id: DEC-193-01
title: "Una visita continúa el intento sin terminar y vuelve a la página donde se quedó"
status: Proposed
date: 2026-12-06
tracking_issue: 193
deciders:
  - erseco
  - claude-code
sources:
  - REPO-001
  - REPO-004
  - REPO-005
related:
  adrs: [DEC-0-06, DEC-0-07, DEC-5-01, DEC-105-01, DEC-105-02, DEC-124-03, DEC-126-01]
ai_assistance:
  tool: claude-code
  model: claude-fable-5-2
---

# DEC-193-01: Una visita continúa el intento sin terminar y vuelve a la página donde se quedó

## Contexto

[[DEC-0-07]] fijó «un intento por carga de página»: `view.php` genera un token de sesión
nuevo en cada visita y `resolve_attempt_number()` abre un intento por token. El visor,
además, abre siempre la portada del paquete.

Con un paquete de varias páginas que no se termina de una sentada eso tiene tres efectos:

1. cada visita en la que se responde algo es un intento distinto, y cada uno cuenta como 0
   los iDevices que no se respondieron en esa visita;
2. con `maxattempt` activo, volver a la actividad gasta un intento;
3. hay que buscar a mano la página donde se dejó.

Es la diferencia funcional que quedaba frente a mod_exescorm (REPO-001), que hereda de
mod_scorm (REPO-004) la reanudación: guarda `cmi.suspend_data` y la posición por intento
y los devuelve al volver.

El runtime de eXeLearning (REPO-005) que el plugin instala en todos los paquetes
([[DEC-105-01]], [[DEC-105-02]]) ya sabe restaurarse: en `LMSInitialize` lee
`cmi.suspend_data` y `cmi.core.lesson_status`, y lo hace en cada cambio de página dentro
de una misma visita. Lo único que faltaba era que el visor se los devolviera al volver.

## Problema

Hay que decidir cuándo una visita continúa un intento y cuándo empieza otro, sin reabrir
resultados ya cerrados, y qué hay que guardar para que el paquete y el servidor queden
como estaban.

## Decisión

Una tabla nueva, `exelearning_resume`, con una fila por actividad y alumno
(`classes/local/resume.php`). Guarda dos cosas independientes, sólo para quien tiene
`mod/exelearning:savetrack` en modo calificación; la vista previa ([[DEC-0-06]]) y la
cuenta de invitado ni la leen ni la escriben.

**La página.** El tracker informa de la ruta del iframe dentro del paquete en cada
`load`. El servidor la guarda sólo si es una página del paquete (la portada o una bajo
`html/`) que existe en su revisión actual, y la siguiente visita abre el iframe ahí.
El tracker recibe la página que el servidor recuerda, así que informa también de la
página en que se abre una visita cuando es otra, y reintenta unas pocas veces la posición
que el servidor no llegó a guardar.
Cualquier otro `.html` del paquete (un recurso adjunto, la plantilla de un iDevice) se
abriría sin el menú. Funciona también con la calificación apagada. Un enlace del libro
de calificaciones a un iDevice sigue abriendo la portada.

**El intento.** Una visita continúa el **último** intento del alumno mientras no esté
**terminado**. Está terminado cuando su estado es final (`passed`, `failed`,
`completed`) **y** todos los iDevices calificables no eliminados tienen fila en ese
intento. Un intento terminado no se reabre nunca: que está terminado se anota en el envío
que lo termina, que descarta el estado del paquete, y no se vuelve a calcular después.

Tampoco se continúa un intento si la actividad ya no sirve el paquete con el que se
produjo su estado. El paquete se identifica por el hash de contenido del archivo
guardado. Cada envío dice con qué paquete trabaja su visor y el estado se guarda con ese
nombre: un visor que sigue abierto mientras el docente sustituye el paquete no puede hacer
que el intento se continúe en el nuevo.

Para continuarlo, el visor reutiliza su token de sesión (los envíos caen en el mismo
intento y no cuentan para `maxattempt`) y arranca el tracker con lo que ese intento dejó:
`cmi.suspend_data`, `cmi.core.lesson_status` y los resultados por `objectid`
([[DEC-5-01]]). `track::ingest()` guarda ese estado dentro de su bloqueo en cada envío.
Si los resultados no se conocen por `objectid`, el intento no se reanuda.

Como el token se comparte, puede haber dos visores abiertos sobre el mismo intento. Cada
envío se combina con los resultados que el intento ya tiene guardados: vale el dato del
envío para los iDevices respondidos en esa visita y el guardado para los demás. Un visor
nombra en cada envío todos los iDevices respondidos en él, así que el que sigue abierto
reenvía sus respuestas antiguas: cada una viaja con la hora en que se dio (`answeredat`,
reloj del navegador) y vale la guardada si es posterior. El `cmi.suspend_data` de un visor
no sabe lo que registró el otro, así que el guardado puede ir por detrás de los
resultados: para un resultado que el servidor tiene, el tracker ignora lo que el paquete
escribe antes de que el alumno toque la página, que es el paquete restaurando su estado y
no una respuesta. Un envío de un visor que sigue abierto en un intento anterior no
sustituye el estado del último. Un envío que crea un intento no hereda nada: el número de
un intento borrado se vuelve a dar.
Guardar el estado es accesorio: si falla, el envío se registra y califica igual.

El alumno ve un aviso («Está continuando el intento N») con el enlace «Empezar un intento
nuevo» mientras le queden intentos. El enlace es una acción con `sesskey` que borra el
estado guardado (el intento y sus resultados se quedan), anota el intento como abandonado
(su número en negativo) para que un visor que siga abierto en él no lo vuelva a hacer
continuable, y redirige a la URL limpia. La
acción se niega, igual que el enlace se oculta, si al alumno no le quedan intentos.

No se construye un índice del lado de Moodle: el paquete trae su propio menú y
`AGENTS.md` pide conservarlo.

## Alternativas descartadas

- **Terminado = estado final, sin más** (lo que hace mod_scorm con un solo SCO). El
  paquete decide su estado con las páginas abiertas hasta el momento, así que informa
  «passed» tras la primera página de un paquete largo. La regla elegida es la que
  mod_scorm aplica a un paquete con varios SCO: incompleto hasta que estén todos.
- **Continuar siempre el último intento.** Reabriría intentos completados, y una visita
  posterior podría bajar una nota ya cerrada.
- **Guardar sólo el `cmi.suspend_data` versionado (`exe12/`).** Era el primer diseño. La
  prueba en navegador con `superelpx.elpx` mostró que sus iDevices escriben el formato
  heredado, que nombra posiciones locales de cada página. Devolverlo tal cual en otra
  página atribuiría un resultado al iDevice que ocupe esa posición. Por eso se guardan
  también los resultados por `objectid`: el tracker los usa como base para distinguir una
  entrada ganada en otra página de una respuesta en ésta.
- **Calcular «terminado» en cada visita.** Era el primer diseño. La revisión de código
  mostró que, si el docente añade un iDevice calificable al paquete, un intento
  completado vuelve a parecer abierto y una visita posterior puede bajar su nota.
- **Continuar un intento tras cambiar el paquete.** El formato heredado nombra posiciones
  de página: en el paquete nuevo pueden corresponder a otros iDevices.
- **Atar el estado a la revisión de la actividad.** Era el primer diseño. La revisión
  también sube al guardar los ajustes o al refrescar el runtime tras actualizar el plugin,
  con el mismo paquete, y todos los intentos a medias dejaban de continuarse. Además el
  servidor anotaba su revisión actual, no la del visor que enviaba.
- **Que un visor envíe sólo lo respondido desde su último envío confirmado.** Evitaría
  reenviar respuestas antiguas, pero un intento creado por un visor ya abierto (el docente
  borra el intento mientras tanto) se quedaría sin las filas de lo respondido antes.
- **Recalcular la nota global sólo con lo que trae cada envío.** Con dos visores sobre
  el mismo intento, el que cargó primero borraría de la nota lo que el otro respondió
  después.
- **Columnas nuevas en `exelearning_attempt`.** La posición existe aunque no haya intento
  (actividad sin calificar, [[DEC-126-01]]) y el estado es del alumno, no de cada intento.
- **`cmi.core.lesson_location`.** El runtime no lo escribe; la página la conoce el visor.
- **No limpiar nada al borrar un intento.** Se descartó tras las revisiones. El estado
  se valida contra `exelearning_attempt` cada vez que se lee, pero el marcador de un
  intento abandonado haría ignorar al siguiente intento que reciba su número, y un visor
  abierto en el intento borrado lo volvería a registrar con todo lo que tiene. Borrar un
  intento desde el informe quita su estado y su marcador, deja la página recordada y
  revoca sus tokens de sesión (`revokedtokens`), bajo el mismo bloqueo por alumno que el
  registro. Un registro que no consigue el bloqueo no escribe nada y responde
  `locktimeout` para que el visor lo reenvíe. La lista guarda los 20 últimos tokens y
  cuenta todos; el token que emite `view.php` lleva esa cuenta, y uno sin intento emitido
  antes de una revocación que ya no está en la lista se rechaza también. Los otros tres caminos (reinicio del curso, privacidad, borrado de la
  actividad) borran la fila entera.

## Consecuencias

- Revisa [[DEC-0-07]]: el intento sigue siendo «uno por token de sesión», pero el token
  ya no es uno por carga de página.
- Volver a una actividad a medias no gasta un intento de `maxattempt`.
- Sólo se recuperan los resultados. Los iDevices no redibujan las respuestas anteriores:
  se muestran sin responder y el aviso lo explica. Es un límite del paquete.
- Un intento con iDevices calificables sin responder queda abierto indefinidamente; el
  alumno puede cerrarlo con «Empezar un intento nuevo».
- Si el docente sustituye o edita el paquete, los intentos a medias no se continúan: la
  siguiente visita empieza otro, que cuenta para `maxattempt`.
- Un intento registrado con la calificación apagada no se continúa en uno calificable
  ([[DEC-124-03]]).
- `exelearning_resume` son datos personales: se declara, exporta y borra en el proveedor
  de privacidad, entra en la copia de seguridad con datos de usuario y se borra en el
  reinicio del curso y al eliminar la actividad.
- El servicio web `save_track` (aplicación móvil) no cambia.
- Limitación aceptada (2026-12-14): los envíos no llevan un orden que el servidor pueda
  comprobar. Con dos visores sobre el mismo intento, un envío del que se cargó antes,
  procesado cuando el otro ya lo había terminado, devuelve el intento a `incomplete` y
  quita el completado de la actividad hasta que el alumno vuelva a terminarlo; las notas
  se conservan. Cuando cada carga de página tenía su intento esto no pasaba. Se resolverá
  en un cambio aparte, con identificador de visor, número de secuencia y revisión del
  intento, que también usará el relay del iframe sin origen (PR 80).
- El iframe sin origen de la PR 80 no deja al visor leer su ubicación, así que esa PR
  tendrá que enviar la página, y el estado con el que se continúa, por su relay. El
  dominio de contenido (PR 189) se cerró sin fusionar.

## Verificación

- `tests/local/resume_test.php`: página válida o no, intento abierto o terminado, último
  intento, intento borrado, formato heredado, «empezar un intento nuevo» y su límite, dos
  visores sobre el mismo intento (incluida una respuesta antigua reenviada), envío sobre
  un intento anterior o abandonado, intento que toma el número de uno borrado, paquete
  cambiado (también con un visor abierto), mismo paquete en otra revisión, iDevice añadido
  después de terminar y fallo al guardar el estado.
- `tests/js/scorm_tracker.test.js` y `tests/js/scorm-runtime-integration.test.js`: el
  tracker arranca con el estado guardado y el runtime real del paquete lo restaura.
- `tests/behat/mod_exelearning.feature`: el iframe se abre en la página guardada, el aviso
  y el enlace, y un intento terminado no se continúa.
- Privacidad, copia de seguridad, reinicio y borrado: `tests/privacy/provider_test.php`,
  `tests/backup_restore_test.php`, `tests/lib_helpers_test.php`, `tests/lib_test.php`.
- Comprobado a mano en Moodle 5.0 con `superelpx.elpx`: responder, salir, volver (misma
  página, mismo intento, resultados conservados) y empezar un intento nuevo.
