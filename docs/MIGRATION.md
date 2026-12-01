# Migrating to eXeLearning (`mod_exelearning`)

A guide for **Moodle administrators** and **teachers** moving existing content into
the eXeLearning activity. It covers the four usual starting points, states which data
moves across and which does not, and ends with a feasibility study for a command-line
migration tool.

| You have… | Path | Automated? |
|---|---|---|
| `mod_exeweb` activities | [Site migration tool](#2-site-migration-tool-mod_exeweb-and-mod_exescorm) | Yes |
| `mod_exescorm` activities | [Site migration tool](#2-site-migration-tool-mod_exeweb-and-mod_exescorm) | Yes, when an editable source is recoverable |
| Core SCORM activities (`mod_scorm`) | [Manual](#3-core-scorm-activities-mod_scorm) | No |
| Legacy `.elp` projects or ELP files in File resources | [Manual](#4-legacy-elp-projects-and-elp-files-in-resources) | No |

The behaviour described here is defined by `classes/local/migration/` and
`admin/migrate.php`; the design records are DEC-13-05 and DEC-13-12 under
`research/decisiones/adr/`.

## 1. Before you start

1. **Back up first.** The migration tool never deletes or modifies the original
   activities, but it creates new activities in every affected course. Take a full
   site backup (database and `moodledata`) or, at minimum, course backups of the
   courses involved.
2. **Use a supported version.** `mod_exelearning` supports Moodle 4.5–5.2 and PHP 8.1
   or later (see `version.php`).
3. **Only eXeLearning v4 (ODE 2.0) content is accepted.** A package is importable
   only if it carries a `content.xml` at its root (an `.elpx`, an eXeLearning content
   `.zip` or an IMS export) or embeds exactly one `.elpx`. Legacy `.elp` projects
   (`contentv3.xml`) and source-less SCORM or web exports cannot be imported as they
   are; see section 4.
4. **Try it on a staging copy** of the site when you have many activities: the run is
   site-wide and cannot be limited to one course.

## 2. Site migration tool (`mod_exeweb` and `mod_exescorm`)

The tool appears only when `mod_exeweb` or `mod_exescorm` is installed, under
**Site administration > Plugins > Activity modules > Migrate to eXeLearning**
(`/mod/exelearning/admin/migrate.php`). It requires the system-level capability
`mod/exelearning:migrate` (managers by default).

### How a run works

1. **Pre-migration check.** For each installed plugin the page shows the total number
   of activities and how many are already migrated, ready or blocked, with a table of
   the blocked activities and the reason. The check only reads the package's ZIP
   directory: nothing is created or extracted. It is effectively a dry run.
2. **Migrate.** The *Migrate … activities* button processes every activity of that
   plugin across all courses and shows a result table per activity.
3. **Verify, then retire.** Check the new activities. Only then hide or delete the
   originals and, once nothing depends on them, uninstall the old plugin.

The run is **idempotent**: each migrated activity is recorded in
`exelearning_migration`, so running the tool again skips it (*Already migrated*). An
activity that fails halfway is rolled back (the half-created activity is deleted) and
can be retried. Each step fires an event (*Migration run started*, *Activity
migrated*, *Activity skipped during migration*, *Activity migration failed*) visible in
the site logs.

### Result statuses

| Status | Meaning | What to do |
|---|---|---|
| Migrated | A new eXeLearning activity was created next to the original. | Verify it. |
| Already migrated | A previous run migrated it. | Nothing. |
| Skipped (no eXeLearning content.xml source to import) | No v4 source could be found: legacy `.elp`, source-less SCORM/web export, missing or corrupt package. | Migrate manually (section 4) or keep the original. |
| Skipped (multiple embedded .elpx files) | The SCORM zip embeds more than one `.elpx`; the tool will not guess. | Extract the right `.elpx` and create the activity manually. |
| Skipped (externally hosted or synchronized package) | `mod_exescorm` types *external*, *AICC URL* or *localsync* (kept in sync with a URL). | Download the package and create the activity manually. |
| Error | Creation, extraction or grade copy failed; the partial activity was removed. | Read the message, fix the cause and run again. |

### What is kept and what is not

| Data | `mod_exeweb` | `mod_exescorm` |
|---|---|---|
| Content (the `.elpx` source, editable in the embedded editor) | Kept | Kept when recoverable |
| Name | Kept, with a ` (migrated)` suffix | Same |
| Description (intro) | Kept | Kept |
| Course section, visibility, group mode, grouping, forced language | Kept | Kept |
| Access restrictions (availability) | Kept | Kept |
| Completion rules (view, expected date, pass grade) | Kept when course completion is enabled | Same; a grade-item completion rule survives only for the overall item |
| ID number | **Not copied** (the original keeps it in the same course) | Same |
| Grade model | Per-iDevice (`mod_exeweb` has no grades) | Single overall grade |
| Grade settings | Max 100, min 0, pass 0, method *highest* | Same; review grade to pass afterwards |
| Students' grades | — (none exist) | **Final grade per user copied** to the overall item, rescaled to 0–100 when the source maximum differs |
| Grade feedback, grade history, locks and overrides as such | — | **Not copied**; only the final value is written as a raw grade |
| Attempts and SCORM tracking data (`cmi.*`, per-attempt scores, time spent) | — | **Not copied**; the attempts report of the new activity starts empty |
| Users' completion state | **Not copied**; Moodle recomputes it from the new activity's rules | Same (a copied passing grade may mark the activity complete) |
| Logs, events and other plugins' data linked to the original course module | Stay with the original | Same |

Because the original activity keeps its ID number, attempts and logs, keep it (hidden
if you prefer) until you no longer need that history. Removing the old plugin deletes
its data.

## 3. Core SCORM activities (`mod_scorm`)

The site tool does not read core SCORM activities. If the SCORM package was exported
by eXeLearning with its editable source, you can recover it manually:

1. In the SCORM activity, download the package (or get the original export).
2. Look inside the zip for an `.elpx` file (eXeLearning v4 SCORM exports can embed
   the project when *editable export* is enabled). If there is one, extract it.
3. Add an eXeLearning activity and upload that `.elpx`.

A SCORM package with no `.elpx` and no root `content.xml` has no editable source:
open the original project in eXeLearning instead, or keep the SCORM activity.

Nothing else is transferred: grades, attempts and completion stay with the SCORM
activity. If students must keep their grade, keep the old activity visible in the
gradebook or copy the grades by hand (grader report or grade import).

## 4. Legacy `.elp` projects and ELP files in resources

Older eXeLearning versions (2.x and earlier) saved `.elp` projects in a format this
plugin does not accept (DEC-16-01: only ODE 2.0 v4). Teachers often uploaded them as
File resources (`mod_resource`) or kept them on their computers.

1. Open the `.elp` in the current eXeLearning editor (desktop or online), which
   imports legacy projects.
2. Review the result: some old iDevices may convert differently. Then save it as
   `.elpx`.
3. Add an eXeLearning activity in the course and upload the `.elpx`. Hide or delete
   the old resource when you are done.

The same applies to activities skipped as *no source* by the site tool: if a teacher
still has the project, convert it and upload it to a new activity.

## 5. Checklist after migrating

- Open a few migrated activities as a teacher and as a student; check navigation,
  media and interactive iDevices.
- For former `mod_exescorm` activities, compare a sample of grades in the gradebook
  and set the **grade to pass** again if the original had one.
- Check completion rules and access restrictions that point to the old activity:
  restrictions in *other* activities still reference the original course module.
- Tell teachers that the new activity has a ` (migrated)` suffix and can be renamed.
- Hide the originals, wait for the term to end if you need their attempts, then
  delete them and uninstall the old plugin.

## 6. Feasibility study: a command-line migration tool

Large sites need to migrate without a browser request that may time out, and to keep
an auditable report. A CLI (`cli/migrate.php`) was deferred in DEC-13-12; this section
records what it would take.

### Proposed interface

```text
php mod/exelearning/cli/migrate.php --source=exeweb|exescorm
        [--dry-run] [--execute] [--course=ID[,ID…]] [--report=path.csv]
```

- `--dry-run` (default when `--execute` is missing): print the preflight.
- `--execute`: run the migration.
- `--course`: limit to some courses, for pilots and staged rollouts.
- `--report`: CSV with course, activity, source cmid, target cmid, status, message.

### What already exists

| Need | Current support | Effort |
|---|---|---|
| Dry run | `migration_service::preflight()` classifies without creating or extracting anything | Low: format its output |
| Execution | `migration_service::migrate_all()` / `migrate_one()`, idempotent with rollback | Low: call it with a CLI progress reporter |
| Incompatibility report | `migration_result` carries course, name, status and error message | Low: write it as CSV |
| Per-course filter | `source_query::build()` lists all activities site-wide | Medium: add an optional course filter and tests |
| Audit trail | Events and the `exelearning_migration` table already record each migration | None |
| Backup before running | Not provided | See below |

### Backup before migration

Running a Moodle course backup per affected course from inside the tool is possible
(`backup_controller`), but slow and storage-heavy on large sites, and it duplicates what
operators already do. The recommended approach is to require a site backup as a
documented prerequisite, and at most offer an optional `--backup-courses=dir` that
backs up only the courses with migratable activities. The migration itself is
non-destructive, so the backup protects against problems with the new activities,
not loss of the originals.

### Grades and attempts need validation first

- **Grades.** The current copy writes each user's final grade, rescaled to 0–100, as
  a raw grade. Before relying on it unattended, validate on real data: grade overrides
  and locks in the source, scales instead of points, hidden grades, users no longer
  enrolled, and courses whose category aggregation depends on the old item.
- **Attempts.** Copying SCORM tracks (`exescorm_scoes_track` or core SCORM tracks) into
  `exelearning_attempt` is **not recommended yet**. The models differ: SCORM records
  per-SCO `cmi.*` values, while eXeLearning records per-attempt and per-iDevice scores
  with its own grade method. A mapping would need a written specification, fixtures
  from real packages and PHPUnit tests that compare gradebook results before and after.
- **Core `mod_scorm` sources** could reuse the same probe (`package_probe`) as a
  third source handler, with no grade copy until the validation above is done.

### Recommendation

Build the CLI as a thin wrapper over `migration_service` (dry run, execute, course
filter, CSV report), with PHPUnit coverage for the new filter and the report format.
Keep the site backup as a prerequisite rather than an internal step. Keep attempt
migration out of scope until the grade-copy validation is done and a mapping is agreed.
