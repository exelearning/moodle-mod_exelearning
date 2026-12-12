---
id: DEC-194-02
title: "Un proyecto .elp antiguo se rechaza explicando cómo convertirlo; el plugin no lo convierte"
status: Proposed
date: 2026-12-06
tracking_issue: 194
deciders:
  - erseco
  - claude-code
sources:
  - REPO-005
related:
  adrs: [DEC-16-01, DEC-13-03]
ai_assistance:
  tool: claude-code
  model: claude-fable-5-2
---

# DEC-194-02: Un proyecto .elp antiguo se rechaza explicando cómo convertirlo; el plugin no lo convierte

## Contexto

El plugin sólo acepta contenido de eXeLearning v4 ([[DEC-16-01]]): un `.elpx` o un `.zip`
con `content.xml` en la raíz. Los proyectos de eXeLearning 2.x (`.elp`) son también un
ZIP, con `contentv3.xml`. La incidencia 2729 de exelearning/exelearning pide que el
plugin los admita. Hoy el selector de archivos rechaza un `.elp` por la extensión, sin
más explicación, y un proyecto antiguo que llega al formulario dentro de un `.zip` recibe
el mensaje genérico «no es un paquete válido».

## Decisión

Se mantiene el requisito y se explica qué hacer, en dos sitios:

- un texto fijo bajo el campo del paquete en el formulario de la actividad, porque el
  selector rechaza el `.elp` antes de que el formulario pueda decir nada;
- un mensaje de error propio (`err_legacyelp`) cuando el archivo subido contiene
  `contentv3.xml` y no `content.xml` (`package_manager::upload_error()`).

Los dos dan los mismos pasos: abrir el proyecto en el eXeLearning actual (de escritorio
o en línea), guardarlo como `.elpx` y subir ese archivo.

## Alternativas descartadas

- **Convertir el `.elp` en el plugin.** La conversión es del editor (REPO-005), que ya
  importa proyectos antiguos y la mantiene; duplicarla aquí la dejaría desfasada.
- **Aceptar la extensión `.elp` en el selector para poder dar el mensaje.** Anunciaría
  como aceptado un tipo de archivo que siempre se rechaza.
- **Enlazar a un conversor de terceros.** Se deja fuera hasta que el equipo decida en la
  incidencia 2729 si lo recomienda.

## Consecuencias

- El profesorado sabe por qué se rechaza su archivo y cómo seguir.
- La herramienta de migración sigue saltándose las actividades cuyo paquete es un
  proyecto antiguo; `docs/MIGRATION.md` describe la conversión a mano.

## Verificación

- `tests/local/package_manager_test.php`: un proyecto antiguo, un ZIP cualquiera y un
  archivo que no es un ZIP reciben cada uno su motivo.
- `tests/behat/mod_exelearning_management.feature`: el formulario muestra el texto.
- Comprobado a mano en Moodle 5.0 subiendo un ZIP con `contentv3.xml`.
