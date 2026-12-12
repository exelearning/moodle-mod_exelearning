<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * mod_exelearning activity view.
 *
 * Renders the extracted eXeLearning v4 package inside an iframe pointing to the
 * `index.html` served via `pluginfile.php`, preserving the package's native
 * sidebar (technique inherited from mod_exeweb, AN-001).
 *
 * @package    mod_exelearning
 * @copyright  2026 ATE (Área de Tecnología Educativa)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/mod/exelearning/lib.php');
require_once($CFG->libdir . '/completionlib.php');

$id = required_param('id', PARAM_INT);  // Course module id.
$mode = optional_param('mode', 'grading', PARAM_ALPHA); // Grading | preview.

$cm = get_coursemodule_from_id('exelearning', $id, 0, false, MUST_EXIST);
$course = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
$exelearning = $DB->get_record('exelearning', ['id' => $cm->instance], '*', MUST_EXIST);

require_course_login($course, true, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/exelearning:view', $context);

// Preview/test mode is ONLY for users with management capability (DEC-0-06).
// A student without permission who changes the URL to ?mode=preview falls back to grading.
$canpreview = has_capability('moodle/course:manageactivities', $context);
if ($mode === 'preview' && !$canpreview) {
    $mode = 'grading';
}
if (!in_array($mode, ['grading', 'preview'], true)) {
    $mode = 'grading';
}

// Whether to show the teacher preview/grading toggle banner (DEC-0-06). Shown to
// anyone who can manage the activity; capability still gates the preview mode
// itself, so a student can never reach preview regardless.
$showpreviewtoggle = $canpreview;

$pageurlparams = ['id' => $cm->id];
if ($mode !== 'grading') {
    $pageurlparams['mode'] = $mode;
}
$PAGE->set_url('/mod/exelearning/view.php', $pageurlparams);
$PAGE->set_title(format_string($exelearning->name));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_context($context);

// Initialise the embedded editor AMD only when the "Edit" button is going to be
// shown (manager + editor installed). The listener responds to clicks on
// [data-action="mod_exelearning/editor-open"].
$showeditorbutton = $canpreview && exelearning_embedded_editor_enabled();
if ($showeditorbutton) {
    $PAGE->requires->js_call_amd('mod_exelearning/editor_modal', 'init', []);
}

// The "Start a new attempt" link (DEC-193-01): stop continuing the unfinished attempt,
// then come back on a clean URL so a reload or the Back button cannot start another.
// The link is not offered to a learner with no attempts left, and the action refuses
// them too. It comes before the view is logged: the redirect logs it once.
if (optional_param('newattempt', false, PARAM_BOOL)) {
    require_sesskey();
    if (has_capability('mod/exelearning:savetrack', $context) && !isguestuser()) {
        \mod_exelearning\local\resume::forget_attempt($exelearning, (int) $USER->id);
    }
    redirect(new moodle_url('/mod/exelearning/view.php', ['id' => $cm->id]));
}

exelearning_view($exelearning, $course, $cm, $context);

\mod_exelearning\local\package_manager::refresh_runtime($context->id, $exelearning);
// Self-heal for programmatic uploads (e.g. the Moodle Playground `addModule`) that
// stored the ELPX without extracting it or scanning its grade items. It only acts
// when something is missing and runs under the package lock; null means no content.
$mainfile = \mod_exelearning\local\package_manager::self_heal($context->id, $exelearning);

// The activity header rendered by header() already shows the activity name and
// description on every supported Moodle version, so they are not printed again.
echo $OUTPUT->header();

// Preview mode banner + toggle links (DEC-0-06).
if ($showpreviewtoggle) {
    if ($mode === 'preview') {
        $exiturl = new moodle_url('/mod/exelearning/view.php', ['id' => $cm->id]);
        echo html_writer::start_div('alert alert-warning d-flex justify-content-between align-items-center mb-3');
        echo html_writer::tag(
            'div',
            html_writer::tag('strong', get_string('previewmode', 'mod_exelearning')) . ' ' .
            get_string('previewmode_desc', 'mod_exelearning')
        );
        echo html_writer::link(
            $exiturl->out(false),
            get_string('previewmode_exit', 'mod_exelearning'),
            ['class' => 'btn btn-sm btn-outline-secondary']
        );
        echo html_writer::end_div();
    } else {
        $previewurl = new moodle_url(
            '/mod/exelearning/view.php',
            ['id' => $cm->id, 'mode' => 'preview']
        );
        echo html_writer::div(
            html_writer::link(
                $previewurl->out(false),
                get_string('previewmode_enter', 'mod_exelearning'),
                ['class' => 'btn btn-sm btn-outline-secondary']
            ),
            'mb-3'
        );
    }
}

// Edit with eXeLearning button: opens the embedded editor in an overlay/modal
// (managed by amd/src/editor_modal.js). Only for managers when an editor is
// installed. The data-* attributes must match EXACTLY what editor_modal.js::init()/open()
// reads.
if ($showeditorbutton) {
    $editorurl = new moodle_url(
        '/mod/exelearning/editor/index.php',
        ['id' => $cm->id, 'sesskey' => sesskey()]
    );
    $editorsaveurl = new moodle_url('/mod/exelearning/editor/save.php');
    $editorpackageurl = exelearning_get_package_url($exelearning, $context);
    echo html_writer::div(
        html_writer::tag(
            'button',
            '<i class="fa fa-pencil mr-1" aria-hidden="true"></i> '
                    . get_string('editwitheditor', 'mod_exelearning'),
            [
                        'type' => 'button',
                        'class' => 'btn btn-sm btn-primary',
                        'data-action' => 'mod_exelearning/editor-open',
                        'data-cmid' => $cm->id,
                        'data-editorurl' => $editorurl->out(false),
                        'data-packageurl' => $editorpackageurl ? $editorpackageurl->out(false) : '',
                        'data-saveurl' => $editorsaveurl->out(false),
                        'data-sesskey' => sesskey(),
                        'data-activityname' => format_string($exelearning->name),
                ]
        ),
        // Right-aligned per issue #13 #6.
        'd-flex justify-content-end mb-3'
    );
}

if (!$mainfile) {
    // Create-from-scratch (issue #13 #1, DEC-13-03): an activity may be created
    // with no uploaded package. Rather than erroring, guide the teacher to author
    // it in place with the embedded editor (the "Edit with eXeLearning" button is
    // already rendered above when available). Only fall back to the hard error for
    // students, who should never reach an unauthored activity.
    if ($showeditorbutton) {
        echo $OUTPUT->notification(
            get_string('nocontentyet', 'mod_exelearning'),
            \core\output\notification::NOTIFY_INFO
        );
    } else if ($canpreview) {
        echo $OUTPUT->notification(
            get_string('nocontentyetupload', 'mod_exelearning'),
            \core\output\notification::NOTIFY_WARNING
        );
    } else {
        echo $OUTPUT->notification(
            get_string('packagenotfound', 'mod_exelearning'),
            \core\output\notification::NOTIFY_ERROR
        );
    }
} else {
    // An eXeLearning SCORM/IMS export has no website menu until it is saved from the
    // editor (exelearning issue 2477): tell whoever can do that.
    $lmsexportwarning = exelearning_lms_export_warning($exelearning, $context);
    if ($lmsexportwarning !== null) {
        echo $OUTPUT->notification($lmsexportwarning, \core\output\notification::NOTIFY_WARNING);
    }
    // Pick up where the learner left off (DEC-193-01). Only for a learner whose work is
    // tracked: a preview leaves no trace (DEC-0-06) and the guest account is shared.
    $resumes = ($mode === 'grading') && has_capability('mod/exelearning:savetrack', $context) && !isguestuser();
    // Their latest attempt, while it is unfinished: this visit continues it.
    $openattempt = $resumes ? \mod_exelearning\local\resume::open_attempt($exelearning, (int) $USER->id) : null;
    // The package page they last opened. A deep link from the gradebook names an iDevice
    // instead and lands on the front page (see below).
    $ideviceid = optional_param('idevice', '', PARAM_RAW_TRIMMED);
    $storedpage = $resumes ? \mod_exelearning\local\resume::location($exelearning, $context, (int) $USER->id) : null;
    $startpage = ($ideviceid === '' ? $storedpage : null) ?? 'index.html';
    $startdir = dirname($startpage);
    $iframeurl = moodle_url::make_pluginfile_url(
        $context->id,
        'mod_exelearning',
        'content',
        (int) $exelearning->revision,
        ($startdir === '.') ? '/' : '/' . $startdir . '/',
        basename($startpage)
    );
    // Make the in-package teacher-layer selector available via the package's own URL
    // parameter (eXeLearning core hides teacher content by default and exposes a
    // selector to show it with ?exe-teacher=1; see upstream exelearning#1772). This
    // replaces the former CSS injection that hid the selector (mod_exeweb parity): the
    // plugin no longer mutates the package. The per-activity teachermodevisible setting
    // alone controls it — when on, the selector is offered to every viewer; no role gate.
    if (!empty($exelearning->teachermodevisible)) {
        $iframeurl->param('exe-teacher', '1');
    }
    // Deep-link from the gradebook (issue #13 #4, DEC-13-02): grade.php maps a
    // clicked grade item's itemnumber to its iDevice objectid and forwards it
    // here. Exported iDevices render as <article id="<odeIdeviceId>">, so a URL
    // fragment scrolls straight to the activity natively on single-page packages
    // (multi-page packages land on the front page — best effort).
    if ($ideviceid !== '' && preg_match('/^[A-Za-z0-9_-]+$/', $ideviceid)) {
        $iframeurl->set_anchor($ideviceid);
    }
    // List of detected grade items (for quick feedback to the teacher).
    $items = $DB->get_records(
        'exelearning_grade_item',
        ['exelearningid' => $exelearning->id, 'deleted' => 0],
        'itemnumber ASC'
    );
    if ($exelearning->gradeenabled && has_capability('mod/exelearning:viewreport', $context) && !empty($items)) {
        echo html_writer::start_div('alert alert-info mb-3');
        echo html_writer::tag('strong', get_string('detecteditems', 'mod_exelearning')) . ' ';
        // Translated iDevice names, not content.xml type slugs (PR 163 review).
        echo \mod_exelearning\local\idevice_types::detected_items_summary($items);
        echo html_writer::end_div();
    }
    // Participation summary + report link (DEC-0-11 option B, Assignment-style):
    // an at-a-glance "how many have attempted" for the teacher without opening
    // the report. Respects separate groups. Skipped when the activity is not graded (DEC-13-07).
    if ($exelearning->gradeenabled && has_capability('mod/exelearning:viewreport', $context)) {
        // Users visible to this teacher (respects separate groups).
        $currentgroup = groups_get_activity_group($cm, true);
        $enrolled = get_enrolled_users(
            $context,
            'mod/exelearning:savetrack',
            (int) $currentgroup,
            'u.id'
        );
        $userids = array_keys($enrolled);
        $summary = \mod_exelearning\local\attempts::participation_summary(
            $exelearning->id,
            $userids,
            (int) ($exelearning->grademethod ?? \mod_exelearning\local\attempts::GRADE_HIGHEST)
        );

        $reporturl = new moodle_url('/mod/exelearning/report.php', ['id' => $cm->id]);
        echo html_writer::start_div('alert alert-info d-flex justify-content-between align-items-center mb-3');
        if ($summary['meanpercent'] === null) {
            $text = get_string(
                'participation_summary',
                'mod_exelearning',
                (object) ['attempted' => $summary['attempted'], 'total' => $summary['total']]
            );
        } else {
            $text = get_string(
                'participation_summary_mean',
                'mod_exelearning',
                (object) [
                        'attempted' => $summary['attempted'],
                        'total'     => $summary['total'],
                        'graded'    => $summary['graded'],
                        'mean'      => format_float($summary['meanpercent'], 1),
                ]
            );
        }
        echo html_writer::tag('span', $text);
        echo html_writer::link(
            $reporturl,
            get_string('viewattemptsreport', 'mod_exelearning'),
            ['class' => 'btn btn-sm btn-outline-primary']
        );
        echo html_writer::end_div();
    }
    // Attempt summary for the student (DEC-0-07 phase 2). Skipped when the activity
    // is not graded (DEC-13-07).
    if ($exelearning->gradeenabled && !$canpreview) {
        $myattempts = $DB->get_records('exelearning_attempt', [
            'exelearningid' => $exelearning->id,
            'userid'        => $USER->id,
            'itemnumber'    => 0,
        ], 'attempt ASC');
        // Count through the same function that ENFORCES the cap, not by counting the
        // list above: count_user_attempts() excludes ungraded-period attempts
        // (DEC-124-03), so counting rows here would show the learner "1 of 1 used" while
        // the server still lets them attempt. $myattempts stays unfiltered for the review
        // list below, which legitimately shows every attempt they made.
        $used = \mod_exelearning\local\attempts::count_user_attempts($exelearning->id, $USER->id);
        $maxattempt = (int) ($exelearning->maxattempt ?? 0);
        if ($used > 0 || $maxattempt > 0) {
            $label = ($maxattempt > 0)
                    ? get_string(
                        'attemptsofmax',
                        'mod_exelearning',
                        (object) ['used' => $used, 'max' => $maxattempt]
                    )
                    : get_string('attemptsused', 'mod_exelearning', $used);

            // Enrich with grading method + reported grade (DEC-0-11 option C
            // refined: the useful parts of SCORM without its full table).
            $extras = [];
            if ($used > 0) {
                $grademethod = (int) ($exelearning->grademethod
                        ?? \mod_exelearning\local\attempts::GRADE_HIGHEST);
                $methodlabel = get_string(
                    \mod_exelearning\local\attempts::grademethod_stringkey($grademethod),
                    'mod_exelearning'
                );
                $extras[] = get_string('grademethod', 'mod_exelearning') . ': ' . $methodlabel;

                $grademax = (float) ($exelearning->grademax ?? 100);
                $scaled = \mod_exelearning\local\attempts::aggregate_scaled(
                    $exelearning->id,
                    $USER->id,
                    0,
                    $grademethod
                );
                if ($scaled !== null) {
                    $extras[] = get_string('reportedgrade', 'mod_exelearning') . ': '
                            . format_float($scaled * $grademax, 2) . ' / ' . format_float($grademax, 2);
                }
            }
            if ($extras) {
                $label .= ' · ' . implode(' · ', $extras);
            }

            $class = ($maxattempt > 0 && $used >= $maxattempt)
                    ? 'alert alert-warning mb-3' : 'alert alert-secondary mb-3';
            echo html_writer::div($label, $class);
        }
        // Review of previous attempts, according to reviewmode.
        // Shared with the get_user_attempts web service (SEC-002).
        $canreview = \mod_exelearning\local\attempts::can_review($exelearning, $cm, $course, (int) $USER->id);
        if ($canreview && $used > 0) {
            $list = [];
            foreach ($myattempts as $ma) {
                $list[] = get_string('report_attempt', 'mod_exelearning') . ' ' . $ma->attempt
                        . ': ' . format_float((float) $ma->rawscore, 2)
                        . ' / ' . format_float((float) $ma->maxscore, 2);
            }
            echo html_writer::tag(
                'details',
                html_writer::tag('summary', get_string('attempts', 'mod_exelearning'))
                    . html_writer::alist($list),
                ['class' => 'mb-3']
            );
        }
    }
    // Tell the learner this visit continues their attempt: the package shows its
    // activities unanswered again (an iDevice cannot redraw earlier answers), so nothing
    // on screen says the earlier results still count. A new attempt stays one click away
    // while they have attempts left.
    if ($openattempt) {
        $notice = get_string('resumeattempt', 'mod_exelearning', $openattempt->attempt);
        if (\mod_exelearning\local\resume::can_start_new_attempt($exelearning, (int) $USER->id)) {
            $notice .= ' ' . html_writer::link(
                new moodle_url('/mod/exelearning/view.php', ['id' => $cm->id, 'newattempt' => 1, 'sesskey' => sesskey()]),
                get_string('resumeattempt_new', 'mod_exelearning')
            );
        }
        echo html_writer::div($notice, 'alert alert-info mb-3');
    }
    // SCORM 1.2 shim: injects window.API into the parent window of the iframe.
    // pipwerks SCORM (used by eXeLearning v4 iDevices) calls `findAPI()`,
    // walking `window.parent` looking for an `API` object with `LMSInitialize`.
    // If not found, the iDevice shows "This page is not part of a SCORM package".
    // Minimal viable implementation: buffers CMI pairs and sends them to
    // track.php on LMSCommit/LMSFinish.
    // One token groups all the commits of an attempt (DEC-0-07): a new one per page
    // load, or the stored one when this visit continues an unfinished attempt, so its
    // commits land on that attempt and are not charged as another one (DEC-193-01).
    $sessiontoken = $openattempt
        ? $openattempt->sessiontoken
        : \mod_exelearning\local\resume::issue_token((int) $exelearning->id, (int) $USER->id);
    $resumeconfig = [];
    if ($resumes) {
        $resumeconfig = [
            'contentbase' => moodle_url::make_pluginfile_url(
                $context->id,
                'mod_exelearning',
                'content',
                (int) $exelearning->revision,
                '/',
                ''
            )->out(false),
            // The page the server remembers, which is not always the one this visit opens
            // on: the tracker reports every page that is not this one.
            'location' => $storedpage ?? 'index.html',
            'package'  => \mod_exelearning\local\resume::package_hash($exelearning),
        ] + ($openattempt ? ['cmi' => $openattempt->cmi, 'itemscores' => $openattempt->itemscores] : []);
    }

    // The tracker logic is a single source of truth in js/scorm_tracker.js, also
    // unit-tested with Vitest (tests/js/scorm_tracker.test.js). It is injected inline
    // (not as an AMD module) so window.API is defined synchronously before the package
    // iframe's pipwerks findAPI() runs — an async AMD load would race the SCO and break
    // grading. The config (cmid, track URL, attempt token, sesskey, what the visit resumes)
    // is built by tracking_endpoint, which keeps the session key out of the URL (SEC-04),
    // and passed as JSON to the createScormApi() factory instead of string-substituted
    // placeholders.
    $scormcfg = json_encode(
        \mod_exelearning\local\tracking_endpoint::scorm_config(
            (int) $cm->id,
            $mode,
            $sessiontoken,
            $resumeconfig
        ),
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
    );
    $trackerjs = file_get_contents(__DIR__ . '/js/scorm_tracker.js');
    $bootjs = "\n(function () { window.API = window.exeScormTracker.createScormApi($scormcfg).api; })();";
    echo html_writer::tag('script', $trackerjs . $bootjs);

    // Fullscreen control (issue #13 #6, DEC-13-03): a right-aligned button above the
    // player. The iframe already advertises allow="fullscreen"; amd/src/fullscreen.js
    // drives the Fullscreen API on it (and falls back to vendor-prefixed methods).
    echo html_writer::div(
        html_writer::tag(
            'button',
            '<i class="fa fa-expand mr-1" aria-hidden="true"></i> '
                    . get_string('fullscreen', 'mod_exelearning'),
            [
                    'type' => 'button',
                    'class' => 'btn btn-sm btn-outline-secondary',
                    'id' => 'exelearning-fullscreen-toggle',
                    'data-target' => 'exelearningobject',
                    'aria-pressed' => 'false',
            ]
        ),
        'exelearning-toolbar d-flex justify-content-end mb-2'
    );
    $PAGE->requires->js_call_amd('mod_exelearning/fullscreen', 'init', ['exelearningobject']);

    // Package iframe. Sandbox policy documented in AN-008:
    // allow-scripts: eXeLearning v4 uses jQuery + iDevice JS.
    // allow-same-origin: relative paths to pluginfile.php/.../content/<rev>/.
    // allow-popups: interactive-video, hidden-image, etc.
    // allow-forms: quick-questions, form, scrambled-list, etc.
    // allow-popups-to-escape-sandbox: popups load without restrictions.
    // allow-downloads: <a download> links and the download-source-file iDevice's
    // "Download .elpx" button, which rebuilds the package in the browser and saves it.
    // Without it Chrome/Firefox silently drop every download the frame starts
    // (exelearning/exelearning#2488). Same-origin script can already trigger
    // downloads through the parent, so this grants no new capability.
    // Explicitly BLOCKED (not included):
    // allow-top-navigation: a malicious package must not change the parent URL.
    // allow-modals: no alert/confirm/prompt, they are UX interruptions.
    echo html_writer::tag('iframe', '', [
        'src'    => $iframeurl->out(false),
        'name'   => 'exelearningobject',
        'id'     => 'exelearningobject',
        'title'  => format_string($exelearning->name),
        'width'  => '100%',
        'height' => '650',
        'allow'  => 'fullscreen',
        'sandbox' => 'allow-scripts allow-same-origin allow-popups allow-forms allow-popups-to-escape-sandbox allow-downloads',
        'style'  => 'border: 1px solid var(--bs-border-color, #dee2e6); border-radius: .5rem;',
    ]);

    // Teacher-only content is hidden by default inside the eXeLearning package and
    // revealed via the ?exe-teacher=1 URL parameter appended to the iframe src above
    // when the teachermodevisible setting is on. The plugin no longer injects CSS into
    // the package to hide the teacher-layer selector (mod_exeweb parity retired).
}

echo $OUTPUT->footer();
