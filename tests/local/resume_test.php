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

namespace mod_exelearning\local;

use advanced_testcase;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/exelearning/lib.php');

/**
 * Tests for resuming where the learner left off (DEC-193-01): the package page they
 * last opened and the unfinished attempt they can continue.
 *
 * Attempts are produced through track::ingest(), the same pipeline the viewer uses, so
 * the tests cover what the server really stores rather than hand-written rows.
 *
 * @package    mod_exelearning
 * @category   test
 * @copyright  2026 ATE (Área de Tecnología Educativa)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_exelearning\local\resume
 * @covers     \mod_exelearning\local\track
 * @covers     \mod_exelearning\local\attempts
 */
final class resume_test extends advanced_testcase {
    /** @var string Objectid of the gradable iDevice on the fixture's first page. */
    private const FIRST = 'idevice-tf-0001';

    /** @var string Objectid of the gradable iDevice on the fixture's second page. */
    private const SECOND = 'idevice-guess-0002';

    /**
     * Creates a two-page activity (one gradable iDevice per page) with one student.
     *
     * @param array $record Extra generator fields.
     * @param array $courserecord Extra course fields.
     * @return array{0: \stdClass, 1: \stdClass, 2: \stdClass, 3: \stdClass, 4: \context_module}
     *         [instance, course, cm, student, context].
     */
    private function create_activity(array $record = [], array $courserecord = []): array {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course($courserecord);
        $instance = $this->getDataGenerator()->get_plugin_generator('mod_exelearning')->create_instance(
            ['course' => $course->id, 'packagefilepath' => 'research/fixtures/elpx/multipage-gradable.elpx'] + $record
        );
        $instance = $DB->get_record('exelearning', ['id' => $instance->id], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('exelearning', $instance->id, $course->id, false, MUST_EXIST);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');

        return [$instance, $course, $cm, $student, \context_module::instance($cm->id)];
    }

    /**
     * Builds the versioned cmi.suspend_data the package runtime writes.
     *
     * @param array $scores Map objectid => score (0..100).
     * @return string
     */
    private function suspend_data(array $scores): string {
        $payload = 'exe12/1';
        foreach ($scores as $objectid => $score) {
            // Flags 7: evaluable, completion required, completed. Weight 50, range 0..100.
            $payload .= "|{$objectid};7;1;1;{$score};50;0;100";
        }
        return $payload;
    }

    /**
     * Commits one visit's tracking data the way the viewer does.
     *
     * @param array $activity Output of {@see self::create_activity()}.
     * @param string $session Page-load session token.
     * @param array $scores Map objectid => score (0..100) the package has registered.
     * @param string $status cmi.core.lesson_status.
     * @param string[]|null $answered Objectids answered in the visit (default: all of them).
     * @param array $extra Other payload fields the viewer sends.
     * @return array Result of track::ingest().
     */
    private function commit(
        array $activity,
        string $session,
        array $scores,
        string $status,
        ?array $answered = null,
        array $extra = []
    ): array {
        [$instance, $course, $cm, $student] = $activity;
        return track::ingest($instance, $course, $cm, (int) $student->id, $extra + [
            'session'  => $session,
            'answered' => $answered ?? array_keys($scores),
            'cmi'      => [
                'cmi.core.score.raw'     => (string) (array_sum($scores) / max(1, count($scores))),
                'cmi.core.score.max'     => '100',
                'cmi.core.lesson_status' => $status,
                'cmi.suspend_data'       => $this->suspend_data($scores),
            ],
        ], false);
    }

    /**
     * A learner who has never opened the activity has nowhere to resume from.
     */
    public function test_nothing_to_resume_before_the_first_visit(): void {
        [$instance, , , $student, $context] = $this->create_activity();

        $this->assertNull(resume::location($instance, $context, (int) $student->id));
        $this->assertNull(resume::open_attempt($instance, (int) $student->id));
    }

    /**
     * The page the learner moved to is the page their next visit opens on.
     */
    public function test_location_is_remembered_per_learner(): void {
        [$instance, $course, , $student, $context] = $this->create_activity();
        $other = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($other->id, $course->id, 'student');

        $this->assertTrue(resume::save_location($instance, $context, (int) $student->id, 'html/page-2.html'));

        $this->assertSame('html/page-2.html', resume::location($instance, $context, (int) $student->id));
        $this->assertNull(resume::location($instance, $context, (int) $other->id));

        // Moving again replaces the position instead of adding a second row.
        $this->assertTrue(resume::save_location($instance, $context, (int) $student->id, 'index.html'));
        $this->assertSame('index.html', resume::location($instance, $context, (int) $student->id));
    }

    /**
     * The location comes from the browser: only an HTML page that exists in the package
     * is accepted, so it can never point outside the package.
     *
     * @dataProvider rejected_location_provider
     * @param string $location Client-supplied location.
     */
    public function test_location_must_be_a_page_of_the_package(string $location): void {
        global $DB;
        [$instance, , , $student, $context] = $this->create_activity();

        $this->assertFalse(resume::save_location($instance, $context, (int) $student->id, $location));
        $this->assertFalse($DB->record_exists('exelearning_resume', ['exelearningid' => $instance->id]));
    }

    /**
     * Locations that must not be stored.
     *
     * @return array<string, array{0: string}>
     */
    public static function rejected_location_provider(): array {
        return [
            'empty'                 => [''],
            'page not in package'   => ['html/page-9.html'],
            'path traversal'        => ['../../../../config.php'],
            'traversal to a page'   => ['html/../../index.html'],
            'absolute URL'          => ['https://evil.example/index.html'],
            'package file, no page' => ['content.xml'],
            'oversized'             => [str_repeat('a', 300) . '.html'],
        ];
    }

    /**
     * A stored page that the current package no longer has is forgotten: the visit opens
     * on the front page instead of a missing file.
     */
    public function test_location_missing_from_a_replaced_package_is_ignored(): void {
        [$instance, , , $student, $context] = $this->create_activity();
        resume::save_location($instance, $context, (int) $student->id, 'html/page-2.html');

        // The teacher uploads a new package: files are served from the next revision.
        $instance->revision++;

        $this->assertNull(resume::location($instance, $context, (int) $student->id));
    }

    /**
     * An attempt with an iDevice still unanswered is continued on the next visit, with
     * the session token and the state it was stored with.
     */
    public function test_unfinished_attempt_is_offered_for_resuming(): void {
        $activity = $this->create_activity();
        [$instance, , , $student] = $activity;
        $this->commit($activity, 'visit1', [self::FIRST => 80], 'incomplete');

        $open = resume::open_attempt($instance, (int) $student->id);

        $this->assertNotNull($open);
        $this->assertSame(1, $open->attempt);
        $this->assertSame('visit1', $open->sessiontoken);
        $this->assertSame([
            'cmi.suspend_data'       => $this->suspend_data([self::FIRST => 80]),
            'cmi.core.lesson_status' => 'incomplete',
        ], $open->cmi);
        // The results the server holds for the attempt, by stable objectid. They cross
        // JSON on their way to the tracker, so only their numeric value matters.
        $this->assertEquals([self::FIRST => ['scorepct' => 80, 'weighted' => 50, 'title' => '']], $open->itemscores);
    }

    /**
     * The package decides its status from the pages visited so far, so it reports the
     * attempt as passed once the first page is done. The attempt still has an iDevice
     * nobody answered: it stays open.
     */
    public function test_attempt_stays_open_until_every_idevice_is_answered(): void {
        $activity = $this->create_activity();
        [$instance, , , $student] = $activity;
        $this->commit($activity, 'visit1', [self::FIRST => 100], 'passed');

        $this->assertNotNull(resume::open_attempt($instance, (int) $student->id));
    }

    /**
     * Continuing with the stored session token writes to the same attempt, and once
     * every iDevice is answered and the package reports a final status the attempt is
     * finished: the next visit starts a new one.
     */
    public function test_resumed_visit_continues_the_attempt_until_it_is_finished(): void {
        global $DB;
        $activity = $this->create_activity();
        [$instance, , , $student] = $activity;
        $this->commit($activity, 'visit1', [self::FIRST => 100], 'incomplete');
        $open = resume::open_attempt($instance, (int) $student->id);

        // Second visit: the first result is restored, only the second iDevice is answered.
        $result = $this->commit(
            $activity,
            $open->sessiontoken,
            [self::FIRST => 100, self::SECOND => 50],
            'passed',
            [self::SECOND]
        );

        $this->assertSame(1, $result['attempt']);
        $this->assertSame(1, attempts::count_user_attempts($instance->id, (int) $student->id));
        $this->assertEqualsWithDelta(75.0, (float) $DB->get_field('exelearning_attempt', 'rawscore', [
            'exelearningid' => $instance->id, 'userid' => $student->id, 'attempt' => 1, 'itemnumber' => 0,
        ]), 0.0001);
        $this->assertNull(resume::open_attempt($instance, (int) $student->id));
    }

    /**
     * An attempt the package still reports as incomplete stays open even with every
     * iDevice answered: the learner is in the middle of one of them.
     */
    public function test_incomplete_status_keeps_the_attempt_open(): void {
        $activity = $this->create_activity();
        [$instance, , , $student] = $activity;
        $this->commit($activity, 'visit1', [self::FIRST => 100, self::SECOND => 20], 'incomplete');

        $this->assertNotNull(resume::open_attempt($instance, (int) $student->id));
    }

    /**
     * Only the latest attempt can be continued: once the learner starts a new one, the
     * state stored for it replaces the previous attempt's.
     */
    public function test_only_the_latest_attempt_is_resumed(): void {
        $activity = $this->create_activity();
        [$instance, , , $student] = $activity;
        $this->commit($activity, 'visit1', [self::FIRST => 40], 'incomplete');
        $this->commit($activity, 'visit2', [self::FIRST => 90], 'incomplete');

        $open = resume::open_attempt($instance, (int) $student->id);

        $this->assertSame(2, $open->attempt);
        $this->assertSame('visit2', $open->sessiontoken);
        $this->assertSame($this->suspend_data([self::FIRST => 90]), $open->cmi['cmi.suspend_data']);
    }

    /**
     * "Start a new attempt" closes the unfinished attempt for good: its results stay,
     * no later visit continues it, and the attempt the learner starts next is the one
     * that is continued from then on.
     */
    public function test_starting_a_new_attempt_stops_continuing_the_previous_one(): void {
        global $DB;
        $activity = $this->create_activity();
        [$instance, , , $student] = $activity;
        $this->commit($activity, 'visit1', [self::FIRST => 40], 'incomplete');

        $this->assertTrue(resume::forget_attempt($instance, (int) $student->id));

        $this->assertNull(resume::open_attempt($instance, (int) $student->id));
        $this->assertSame(2, $DB->count_records(
            'exelearning_attempt',
            ['exelearningid' => $instance->id, 'userid' => $student->id, 'attempt' => 1]
        ));

        $this->commit($activity, 'visit2', [self::SECOND => 70], 'incomplete');
        $open = resume::open_attempt($instance, (int) $student->id);
        $this->assertSame(2, $open->attempt);
        $this->assertSame('visit2', $open->sessiontoken);
    }

    /**
     * A learner who has used every attempt allowed cannot give up the one they are in:
     * no other could be started, so the unfinished one would be lost to them.
     */
    public function test_new_attempt_is_refused_when_none_is_left(): void {
        global $DB;
        $activity = $this->create_activity();
        [$instance, , , $student] = $activity;
        $DB->set_field('exelearning', 'maxattempt', 1, ['id' => $instance->id]);
        $instance->maxattempt = 1;
        $this->commit($activity, 'visit1', [self::FIRST => 40], 'incomplete');

        $this->assertFalse(resume::forget_attempt($instance, (int) $student->id));
        $this->assertSame(1, resume::open_attempt($instance, (int) $student->id)->attempt);
    }

    /**
     * Two viewers open on the same unfinished attempt share its session token. A commit
     * from the one that loaded first does not know what the other recorded since: those
     * results still count, in the attempt's score and on the next visit.
     */
    public function test_stale_viewer_keeps_the_results_recorded_since_it_loaded(): void {
        global $DB;
        $activity = $this->create_activity();
        [$instance, , , $student] = $activity;
        $this->commit($activity, 'visit1', [self::FIRST => 40], 'incomplete');
        // Both viewers continue the attempt. One answers the second iDevice...
        $this->commit($activity, 'visit1', [self::FIRST => 40, self::SECOND => 100], 'incomplete', [self::SECOND]);
        // ...then the other, where it still shows unanswered, improves the first one.
        $this->commit($activity, 'visit1', [self::FIRST => 80, self::SECOND => 0], 'incomplete', [self::FIRST]);
        // That viewer reported 40 as the attempt's score; the server says why it kept its own.
        $this->assertDebuggingCalled();

        $this->assertEqualsWithDelta(90.0, (float) $DB->get_field('exelearning_attempt', 'rawscore', [
            'exelearningid' => $instance->id, 'userid' => $student->id, 'attempt' => 1, 'itemnumber' => 0,
        ]), 0.001);
        $open = resume::open_attempt($instance, (int) $student->id);
        $this->assertEquals(
            [self::FIRST => 80, self::SECOND => 100],
            array_map(static fn(array $info) => $info['scorepct'], $open->itemscores)
        );
    }

    /**
     * Finishing is recorded when it happens. A gradable iDevice the teacher adds to the
     * package afterwards does not turn a finished attempt back into an unfinished one,
     * whose completed result a later visit could then lower.
     */
    public function test_finished_attempt_stays_finished_when_an_idevice_is_added(): void {
        global $DB;
        $activity = $this->create_activity();
        [$instance, , , $student] = $activity;
        $this->commit($activity, 'visit1', [self::FIRST => 100, self::SECOND => 100], 'passed');

        $DB->insert_record('exelearning_grade_item', (object) [
            'exelearningid' => $instance->id, 'itemnumber' => 99, 'objectid' => 'idevice-added-later',
            'idevicetype' => 'trueorfalse', 'name' => 'Added later', 'timecreated' => time(), 'timemodified' => time(),
        ]);

        $this->assertNull(resume::open_attempt($instance, (int) $student->id));
    }

    /**
     * A viewer left open on an earlier attempt can still commit. That does not take the
     * place of what the learner's latest attempt needs to be continued.
     */
    public function test_commit_on_an_earlier_attempt_keeps_the_latest_one_resumable(): void {
        $activity = $this->create_activity();
        [$instance, , , $student] = $activity;
        $this->commit($activity, 'visit1', [self::FIRST => 100, self::SECOND => 100], 'passed');
        $this->commit($activity, 'visit2', [self::FIRST => 50], 'incomplete');

        $this->commit($activity, 'visit1', [self::FIRST => 100, self::SECOND => 90], 'passed');

        $open = resume::open_attempt($instance, (int) $student->id);
        $this->assertSame(2, $open->attempt);
        $this->assertSame('visit2', $open->sessiontoken);
    }

    /**
     * What an attempt left behind describes the package it was made on. Once the teacher
     * replaces or edits the package, a visit starts a new attempt instead of handing the
     * old state to pages it was not made on.
     */
    public function test_attempt_is_not_continued_on_a_changed_package(): void {
        $activity = $this->create_activity();
        [$instance, , , $student] = $activity;
        $this->commit($activity, 'visit1', [self::FIRST => 40], 'incomplete');

        $this->replace_package($activity);

        $this->assertNull(resume::open_attempt($instance, (int) $student->id));
    }

    /**
     * Stores another package for the activity, as an upload or a save in the editor does.
     *
     * @param array $activity Output of {@see self::create_activity()}.
     * @return void
     */
    private function replace_package(array $activity): void {
        [$instance, , , , $context] = $activity;
        get_file_storage()->create_file_from_string([
            'contextid' => $context->id, 'component' => 'mod_exelearning', 'filearea' => 'package',
            'itemid' => (int) $instance->revision + 1, 'filepath' => '/', 'filename' => 'replaced.elpx',
        ], 'another package');
    }

    /**
     * Saving the activity's settings, or a plugin upgrade that refreshes the runtime,
     * moves the activity to a new revision of the same package. The unfinished attempts
     * were made on that package: they are still continued.
     */
    public function test_attempt_is_continued_on_a_new_revision_of_the_same_package(): void {
        global $DB;
        $activity = $this->create_activity();
        [$instance, , , $student] = $activity;
        $this->commit($activity, 'visit1', [self::FIRST => 40], 'incomplete');

        $DB->set_field('exelearning', 'revision', $instance->revision + 1, ['id' => $instance->id]);
        $instance = $DB->get_record('exelearning', ['id' => $instance->id], '*', MUST_EXIST);

        $this->assertSame(1, resume::open_attempt($instance, (int) $student->id)->attempt);
    }

    /**
     * A viewer left open while the teacher replaces the package keeps sending what it
     * holds from the old one. That state is the old package's: the attempt is not
     * continued with it on the new one.
     */
    public function test_viewer_left_open_on_a_replaced_package_does_not_make_the_attempt_resumable(): void {
        $activity = $this->create_activity();
        [$instance, , , $student] = $activity;
        $package = resume::package_hash($instance);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $package);
        $this->commit($activity, 'visit1', [self::FIRST => 40], 'incomplete', null, ['package' => $package]);
        $this->assertSame(1, resume::open_attempt($instance, (int) $student->id)->attempt);

        $this->replace_package($activity);
        // The page is still open on the old package and the learner answers in it.
        $scores = [self::FIRST => 40, self::SECOND => 70];
        $this->commit($activity, 'visit1', $scores, 'incomplete', null, ['package' => $package]);

        $this->assertNull(resume::open_attempt($instance, (int) $student->id));
    }

    /**
     * The number of a deleted attempt goes to the learner's next one. What the deleted
     * attempt held is not the new attempt's: an iDevice left unanswered in it counts 0,
     * not the result it had before.
     */
    public function test_attempt_that_takes_the_number_of_a_deleted_one_does_not_inherit_its_results(): void {
        global $DB;
        $activity = $this->create_activity();
        [$instance, , , $student] = $activity;
        $this->commit($activity, 'visit1', [self::FIRST => 100, self::SECOND => 100], 'incomplete');
        // The teacher deletes it in the attempts report.
        $DB->delete_records('exelearning_attempt', ['exelearningid' => $instance->id, 'userid' => $student->id]);

        // The next visit answers the first iDevice wrong; the second only carries its load seed.
        $this->commit($activity, 'visit2', [self::FIRST => 0, self::SECOND => 0], 'incomplete', [self::FIRST]);

        $this->assertEqualsWithDelta(0.0, (float) $DB->get_field('exelearning_attempt', 'rawscore', [
            'exelearningid' => $instance->id, 'userid' => $student->id, 'attempt' => 1, 'itemnumber' => 0,
        ]), 0.001);
        $this->assertEquals(
            [self::FIRST => 0, self::SECOND => 0],
            array_map(
                static fn(array $info) => $info['scorepct'],
                resume::open_attempt($instance, (int) $student->id)->itemscores
            )
        );
    }

    /**
     * A learner who asked for a new attempt gets one, even when another viewer still
     * open on the attempt they gave up commits to it afterwards.
     */
    public function test_attempt_given_up_stays_given_up_when_another_viewer_commits_to_it(): void {
        $activity = $this->create_activity();
        [$instance, , , $student] = $activity;
        $this->commit($activity, 'visit1', [self::FIRST => 40], 'incomplete');
        $this->assertTrue(resume::forget_attempt($instance, (int) $student->id));

        $this->commit($activity, 'visit1', [self::FIRST => 40, self::SECOND => 70], 'incomplete', [self::SECOND]);

        $this->assertNull(resume::open_attempt($instance, (int) $student->id));
        // The attempt they start next is continued as any other.
        $this->commit($activity, 'visit2', [self::FIRST => 10], 'incomplete');
        $this->assertSame(2, resume::open_attempt($instance, (int) $student->id)->attempt);
    }

    /**
     * When a teacher deletes the attempt a learner gave up, the learner's next attempt
     * takes its number, and it is continued like any other.
     */
    public function test_attempt_taking_the_number_of_a_deleted_one_is_continued(): void {
        global $DB;
        $activity = $this->create_activity();
        [$instance, , , $student] = $activity;
        $this->commit($activity, 'visit1', [self::FIRST => 40], 'incomplete');
        $this->assertTrue(resume::forget_attempt($instance, (int) $student->id));
        // The teacher deletes attempt 1 in the attempts report.
        attempts::delete_attempt($instance, (int) $student->id, 1);

        $this->commit($activity, 'visit2', [self::FIRST => 10], 'incomplete');

        $open = resume::open_attempt($instance, (int) $student->id);
        $this->assertSame(1, $open->attempt);
        $this->assertSame('visit2', $open->sessiontoken);
    }

    /**
     * Commits what a viewer holds the way the tracker does: the results by objectid, the
     * iDevices answered in the viewer and when each of those got its result.
     *
     * @param array $activity Output of {@see self::create_activity()}.
     * @param array $scores Map objectid => score (0..100) the viewer holds.
     * @param array $answeredat Map objectid => time (ms) of each answer given in the viewer.
     * @return array Result of track::ingest().
     */
    private function commit_timed(array $activity, array $scores, array $answeredat): array {
        [$instance, $course, $cm, $student] = $activity;
        return track::ingest($instance, $course, $cm, (int) $student->id, [
            'session'    => 'visit1',
            'itemscores' => array_map(
                static fn($score) => ['scorepct' => $score, 'weighted' => 50, 'title' => ''],
                $scores
            ),
            'answered'   => array_keys($answeredat),
            'answeredat' => $answeredat,
            'cmi'        => [
                'cmi.core.score.raw'     => (string) (array_sum($scores) / max(1, count($scores))),
                'cmi.core.score.max'     => '100',
                'cmi.core.lesson_status' => 'incomplete',
                'cmi.suspend_data'       => $this->suspend_data($scores),
            ],
        ], false);
    }

    /**
     * A viewer names, with every commit, all the iDevices answered in it. One left open
     * while another viewer improves an answer must not bring the earlier result back
     * when it commits again: the later answer is the one that counts.
     */
    public function test_viewer_left_open_does_not_bring_back_an_answer_replaced_since(): void {
        global $DB;
        $activity = $this->create_activity();
        [$instance, , , $student] = $activity;
        $overall = fn() => (float) $DB->get_field('exelearning_attempt', 'rawscore', [
            'exelearningid' => $instance->id, 'userid' => $student->id, 'attempt' => 1, 'itemnumber' => 0,
        ]);
        // One viewer answers the first iDevice and stays open.
        $this->commit_timed($activity, [self::FIRST => 40, self::SECOND => 0], [self::FIRST => 1000]);
        // Another, continuing the attempt, answers it again and does better.
        $this->commit_timed($activity, [self::FIRST => 90, self::SECOND => 0], [self::FIRST => 3000]);
        // Back in the first, the learner answers the second iDevice. The commit still
        // names the first one, with the result it has there.
        $this->commit_timed(
            $activity,
            [self::FIRST => 40, self::SECOND => 50],
            [self::FIRST => 1000, self::SECOND => 5000]
        );
        // That viewer reported 45 as the attempt's score; the server says why it kept its own.
        $this->assertDebuggingCalled();

        $this->assertEqualsWithDelta(70.0, $overall(), 0.001);
        $this->assertEquals(
            [self::FIRST => 90, self::SECOND => 50],
            array_map(
                static fn(array $info) => $info['scorepct'],
                resume::open_attempt($instance, (int) $student->id)->itemscores
            )
        );

        // Answering the first iDevice again there is a later answer: it replaces the other.
        $this->commit_timed(
            $activity,
            [self::FIRST => 20, self::SECOND => 50],
            [self::FIRST => 7000, self::SECOND => 5000]
        );
        $this->assertEqualsWithDelta(35.0, $overall(), 0.001);
    }

    /**
     * Remembering where the learner left off is an extra. When it cannot be stored (here
     * the database refuses the text the package sent), the answer is still recorded and
     * the commit runs to its end: the attempt's events are fired.
     */
    public function test_commit_succeeds_when_the_state_cannot_be_stored(): void {
        [$instance, $course, $cm, $student] = $this->create_activity();
        $events = $this->redirectEvents();

        $result = track::ingest($instance, $course, $cm, (int) $student->id, [
            'session'    => 'visit1',
            'itemscores' => [self::FIRST => ['scorepct' => 40, 'weighted' => 100, 'title' => 'Quiz']],
            'answered'   => [self::FIRST],
            'cmi'        => [
                'cmi.core.score.raw'     => '40',
                'cmi.core.score.max'     => '100',
                'cmi.core.lesson_status' => 'incomplete',
                // Not valid UTF-8: no database stores it in a text column.
                'cmi.suspend_data'       => "1. \"Quiz\xC3\x28\"; score: 40%; weighted: 100%",
            ],
        ], false);

        $this->assertTrue($result['ok']);
        $this->assertDebuggingCalled();
        $this->assertSame(1, \mod_exelearning\local\attempts::count_user_attempts((int) $instance->id, (int) $student->id));
        $started = array_filter($events->get_events(), static fn($e) => $e instanceof \mod_exelearning\event\attempt_started);
        $this->assertCount(1, $started);
    }

    /**
     * Only the pages the package's own menu leads to are remembered. Another HTML file
     * of the package (an attached resource, an iDevice template) would reopen with no
     * menu and no way back to the content.
     */
    public function test_html_file_that_is_not_a_page_is_not_remembered(): void {
        [$instance, , , $student, $context] = $this->create_activity();
        get_file_storage()->create_file_from_string([
            'contextid' => $context->id, 'component' => 'mod_exelearning', 'filearea' => 'content',
            'itemid' => (int) $instance->revision, 'filepath' => '/resources/', 'filename' => 'widget.html',
        ], '<html></html>');

        $this->assertFalse(resume::save_location($instance, $context, (int) $student->id, 'resources/widget.html'));
        $this->assertNull(resume::location($instance, $context, (int) $student->id));
    }

    /**
     * Deleting the attempt (from the report, a course reset, a privacy request) leaves
     * nothing to continue, whichever path deleted it.
     */
    public function test_deleted_attempt_is_not_resumed(): void {
        global $DB;
        $activity = $this->create_activity();
        [$instance, , , $student] = $activity;
        $this->commit($activity, 'visit1', [self::FIRST => 40], 'incomplete');

        $DB->delete_records('exelearning_attempt', ['exelearningid' => $instance->id, 'userid' => $student->id]);

        $this->assertNull(resume::open_attempt($instance, (int) $student->id));
    }

    /**
     * A package exported by an older eXeLearning writes the legacy cmi.suspend_data,
     * which names page-local slots. The viewer resolves them to objectids while the page
     * is loaded and sends that map, so the attempt is resumed with both: the payload for
     * the package, the map to say which iDevice owns each entry.
     */
    public function test_legacy_attempt_is_resumed_with_its_results_by_objectid(): void {
        [$instance, $course, $cm, $student] = $this->create_activity();
        $legacy = '2. "Quiz"; score: 40%; weighted: 100%';
        track::ingest($instance, $course, $cm, (int) $student->id, [
            'session'    => 'visit1',
            'itemscores' => [
                self::SECOND    => ['scorepct' => 40, 'weighted' => 100, 'title' => 'Quiz'],
                'not-a-idevice' => ['scorepct' => 100, 'weighted' => 100, 'title' => 'Injected'],
            ],
            'answered'   => [self::SECOND],
            'cmi'        => [
                'cmi.core.score.raw'     => '40',
                'cmi.core.score.max'     => '100',
                'cmi.core.lesson_status' => 'incomplete',
                'cmi.suspend_data'       => $legacy,
            ],
        ], false);

        $open = resume::open_attempt($instance, (int) $student->id);

        $this->assertSame($legacy, $open->cmi['cmi.suspend_data']);
        // Only iDevices of this activity are kept: the map goes back into the grade.
        $this->assertEquals([self::SECOND => ['scorepct' => 40, 'weighted' => 100, 'title' => 'Quiz']], $open->itemscores);
    }

    /**
     * Commits one legacy visit whose result for the first iDevice carries the given title.
     *
     * @param array $activity Output of {@see self::create_activity()}.
     * @param string $title Title the browser sent with the result.
     */
    private function commit_titled(array $activity, string $title): void {
        [$instance, $course, $cm, $student] = $activity;
        track::ingest($instance, $course, $cm, (int) $student->id, [
            'session'    => 'visit1',
            'itemscores' => [self::FIRST => ['scorepct' => 40, 'weighted' => 100, 'title' => $title]],
            'answered'   => [self::FIRST],
            'cmi'        => [
                'cmi.core.score.raw'     => '40',
                'cmi.core.score.max'     => '100',
                'cmi.core.lesson_status' => 'incomplete',
                'cmi.suspend_data'       => '1. "Quiz"; score: 40%; weighted: 100%',
            ],
        ], false);
    }

    /**
     * The tracker tells a result carried over from another page by its exact title, so
     * the title goes back to the learner's page whole, however long the browser sent it.
     */
    public function test_stored_result_titles_are_kept_whole(): void {
        $activity = $this->create_activity();
        [$instance, , , $student] = $activity;
        $this->commit_titled($activity, str_repeat('é', 300));

        $open = resume::open_attempt($instance, (int) $student->id);

        $this->assertSame(str_repeat('é', 300), $open->itemscores[self::FIRST]['title']);
    }

    /**
     * Results far larger than a real package's are not stored: the attempt is recorded
     * and graded as usual, and the next visit starts a new one.
     */
    public function test_oversized_results_are_not_stored(): void {
        global $DB;
        $activity = $this->create_activity();
        [$instance, , , $student] = $activity;
        $this->commit_titled($activity, str_repeat('a', 1100000));

        $this->assertNull(resume::open_attempt($instance, (int) $student->id));
        $this->assertNull($DB->get_field('exelearning_resume', 'itemscores', ['exelearningid' => $instance->id]));
        $this->assertSame(1, \mod_exelearning\local\attempts::count_user_attempts((int) $instance->id, (int) $student->id));
    }

    /**
     * Without results by objectid there is nothing safe to hand back: a legacy payload
     * alone cannot say which iDevice earned each entry on another page load, so the next
     * visit starts a new attempt, as every visit used to.
     */
    public function test_attempt_without_results_by_objectid_is_not_resumed(): void {
        [$instance, $course, $cm, $student] = $this->create_activity();
        track::ingest($instance, $course, $cm, (int) $student->id, [
            'session' => 'visit1',
            'cmi'     => [
                'cmi.core.score.raw'     => '40',
                'cmi.core.score.max'     => '100',
                'cmi.core.lesson_status' => 'incomplete',
                'cmi.suspend_data'       => '2. "Quiz"; score: 40%; weighted: 100%.',
            ],
        ], false);

        $this->assertNull(resume::open_attempt($instance, (int) $student->id));
    }

    /**
     * An activity that is not graded records no attempts, so there is none to continue;
     * the position is still remembered.
     */
    public function test_ungraded_activity_remembers_the_page_only(): void {
        $activity = $this->create_activity(['gradeenabled' => 0]);
        [$instance, , , $student, $context] = $activity;
        $this->commit($activity, 'visit1', [self::FIRST => 80], 'incomplete');
        resume::save_location($instance, $context, (int) $student->id, 'html/page-2.html');

        $this->assertNull(resume::open_attempt($instance, (int) $student->id));
        $this->assertSame('html/page-2.html', resume::location($instance, $context, (int) $student->id));
    }

    /**
     * Saving the state of an attempt keeps the page the learner is on, and the other
     * way round: both live in the learner's single row.
     */
    public function test_location_and_state_share_one_row(): void {
        global $DB;
        $activity = $this->create_activity();
        [$instance, , , $student, $context] = $activity;
        resume::save_location($instance, $context, (int) $student->id, 'html/page-2.html');
        $this->commit($activity, 'visit1', [self::SECOND => 60], 'incomplete');
        resume::save_location($instance, $context, (int) $student->id, 'index.html');

        $this->assertSame(1, $DB->count_records('exelearning_resume', ['exelearningid' => $instance->id]));
        $this->assertSame('index.html', resume::location($instance, $context, (int) $student->id));
        $this->assertNotNull(resume::open_attempt($instance, (int) $student->id));
    }

    /**
     * A viewer still open on an attempt the teacher deleted cannot record it again: its
     * commit is refused, and nothing comes back to the attempts or the gradebook. A
     * fresh viewer starts a new attempt, which takes the number the deleted one left.
     */
    public function test_viewer_left_open_on_a_deleted_attempt_does_not_record_it_again(): void {
        global $DB;
        $activity = $this->create_activity();
        [$instance, , , $student] = $activity;
        $key = ['exelearningid' => $instance->id, 'userid' => $student->id];
        $this->commit($activity, 'visit1', [self::FIRST => 40], 'incomplete');
        attempts::delete_attempt($instance, (int) $student->id, 1);

        $result = $this->commit($activity, 'visit1', [self::FIRST => 40, self::SECOND => 70], 'incomplete', [self::SECOND]);

        $this->assertFalse($result['ok']);
        $this->assertSame('attemptdeleted', $result['error']);
        $this->assertSame(0, $DB->count_records('exelearning_attempt', $key));
        $this->assertNull(resume::open_attempt($instance, (int) $student->id));

        $this->assertTrue($this->commit($activity, 'visit2', [self::FIRST => 10], 'incomplete')['ok']);
        $this->assertSame([1], array_map('intval', $DB->get_fieldset_select(
            'exelearning_attempt',
            'DISTINCT attempt',
            'exelearningid = ? AND userid = ?',
            [$instance->id, $student->id]
        )));
        $this->assertSame('visit2', resume::open_attempt($instance, (int) $student->id)->sessiontoken);
    }

    /**
     * Deleting an attempt and giving one up take the learner's tracking lock, like a
     * commit: neither goes ahead while a commit of that learner may be writing. Without
     * the lock nothing changes, and the teacher or learner is told to try again.
     */
    public function test_attempt_lifecycle_waits_for_the_learners_tracking(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/exelearning/tests/fixtures/refusing_lock_factory.php');
        $activity = $this->create_activity();
        [$instance, , , $student] = $activity;
        $this->commit($activity, 'visit1', [self::FIRST => 40], 'incomplete');
        $CFG->lock_factory = '\\mod_exelearning\\fixtures\\refusing_lock_factory';

        $changes = [
            fn() => attempts::delete_attempt($instance, (int) $student->id, 1),
            fn() => resume::forget_attempt($instance, (int) $student->id),
        ];
        foreach ($changes as $change) {
            try {
                $change();
                $this->fail('Nothing changes without the lock');
            } catch (\moodle_exception $e) {
                $this->assertSame('locktimeout', $e->errorcode);
            }
        }

        $this->assertTrue($DB->record_exists('exelearning_attempt', ['exelearningid' => $instance->id, 'attempt' => 1]));
        $this->assertSame(1, resume::open_attempt($instance, (int) $student->id)->attempt);
    }

    /**
     * When each answer was given comes from the learner's own device, whose clock may
     * run ahead. An answer is never taken as later than the server's own time, so a
     * clock set in the future cannot keep an answer over the ones given after it.
     */
    public function test_answer_time_from_a_clock_ahead_does_not_outlive_later_answers(): void {
        $activity = $this->create_activity();
        [$instance, , , $student] = $activity;
        $ahead = (time() + YEARSECS) * 1000;
        $this->commit_timed($activity, [self::FIRST => 40, self::SECOND => 0], [self::FIRST => $ahead]);
        $this->waitForSecond();

        $this->commit_timed($activity, [self::FIRST => 90, self::SECOND => 0], [self::FIRST => time() * 1000]);

        $this->assertSame(90, resume::open_attempt($instance, (int) $student->id)->itemscores[self::FIRST]['scorepct']);
    }

    /**
     * A location request is answered for what became of the position, so the viewer
     * sends again only what may still be taken: a page it stored needs no other try,
     * nor does one that is not a page of the package, nor a preview's or the guest's.
     */
    public function test_location_request_says_what_became_of_it(): void {
        global $DB;
        [$instance, , , $student, $context] = $this->create_activity();
        $store = fn(array $payload, bool $preview = false, ?int $userid = null) => tracking_endpoint::store_location(
            $instance,
            $context,
            $userid ?? (int) $student->id,
            $payload,
            $preview
        );

        $this->assertNull($store(['cmi' => []]));
        $this->assertNull($store(['location' => ['html/page-2.html']]));
        $this->assertSame('stored', $store(['location' => 'html/page-2.html']));
        $this->assertSame('invalid', $store(['location' => 'html/missing.html']));
        $this->assertSame('ignored', $store(['location' => 'index.html'], true));
        $this->assertSame('ignored', $store(['location' => 'index.html'], false, (int) guest_user()->id));
        $this->assertSame('html/page-2.html', resume::location($instance, $context, (int) $student->id));
        $this->assertSame(1, $DB->count_records('exelearning_resume', ['exelearningid' => $instance->id]));
    }

    /**
     * The activity with completion on passing grade, and what a commit can change.
     *
     * @return array Output of {@see self::create_activity()}, completion enabled.
     */
    private function create_tracked_activity(): array {
        return $this->create_activity(
            [
                'grademodel' => EXELEARNING_GRADEMODEL_OVERALL,
                'completion' => COMPLETION_TRACKING_AUTOMATIC,
                'completionusegrade' => 1,
            ],
            ['enablecompletion' => 1]
        );
    }

    /**
     * Everything a commit of the learner can write: attempts, resume state, grades and
     * completion.
     *
     * @param array $activity Output of {@see self::create_activity()}.
     * @return array
     */
    private function tracked_state(array $activity): array {
        global $DB;
        [$instance, , $cm, $student] = $activity;
        $key = ['exelearningid' => $instance->id, 'userid' => $student->id];
        return [
            'attempts' => array_values($DB->get_records(
                'exelearning_attempt',
                $key,
                'attempt, itemnumber',
                'id, attempt, itemnumber, rawscore, status, sessiontoken'
            )),
            'resume' => $DB->get_record('exelearning_resume', $key, 'attempt, suspenddata, itemscores, revokedtokens'),
            'grades' => array_values($DB->get_records_sql(
                'SELECT gi.itemnumber, gg.finalgrade
                   FROM {grade_items} gi
                   JOIN {grade_grades} gg ON gg.itemid = gi.id
                  WHERE gi.itemmodule = ? AND gi.iteminstance = ? AND gg.userid = ?
               ORDER BY gi.itemnumber',
                ['exelearning', $instance->id, $student->id]
            )),
            'completion' => $DB->get_field(
                'course_modules_completion',
                'completionstate',
                ['coursemoduleid' => $cm->id, 'userid' => $student->id]
            ),
        ];
    }

    /**
     * Whether the learner's tracking lock is free, without waiting for it.
     *
     * @param array $activity Output of {@see self::create_activity()}.
     * @return bool
     */
    private function lock_is_free(array $activity): bool {
        [$instance, , , $student] = $activity;
        $lock = \core\lock\lock_config::get_lock_factory('mod_exelearning')
            ->get_lock('ingest_' . $instance->id . '_' . $student->id, 0);
        if (!$lock) {
            return false;
        }
        $lock->release();
        return true;
    }

    /**
     * A commit that cannot take the learner's lock, held by another operation, records
     * nothing: no attempt, resume state, grade, completion or event. The viewer is told
     * to send it again, and the same commit is recorded once the lock is free.
     */
    public function test_commit_waits_for_the_lock_another_operation_holds(): void {
        global $CFG;
        $CFG->lock_factory = '\\core\\lock\\file_lock_factory';
        $activity = $this->create_tracked_activity();
        [$instance, , , $student] = $activity;
        $before = $this->tracked_state($activity);
        $held = attempts::lock_user((int) $instance->id, (int) $student->id);
        $this->assertNotNull($held);
        $sink = $this->redirectEvents();
        try {
            $result = $this->commit($activity, 'visit1', [self::FIRST => 100, self::SECOND => 100], 'completed');
        } finally {
            $held->release();
        }

        $this->assertSame(['ok' => false, 'error' => 'locktimeout'], $result);
        $this->assertSame([], $sink->get_events());
        $this->assertEquals($before, $this->tracked_state($activity));

        $result = $this->commit($activity, 'visit1', [self::FIRST => 100, self::SECOND => 100], 'completed');

        $this->assertTrue($result['ok']);
        $this->assertSame(1, $result['attempt']);
        $after = $this->tracked_state($activity);
        $this->assertCount(3, $after['attempts']);
        $this->assertEqualsWithDelta(100.0, (float) $after['grades'][0]->finalgrade, 0.001);
        $this->assertNotFalse($after['resume']);
        $this->assertNotEmpty($after['grades']);
        $this->assertEquals(COMPLETION_COMPLETE, $after['completion']);
        $names = array_map(static fn($event) => $event->eventname, $sink->get_events());
        $this->assertContains('\\mod_exelearning\\event\\attempt_started', $names);
        $this->assertContains('\\mod_exelearning\\event\\attempt_completed', $names);
        $this->assertTrue($this->lock_is_free($activity));
    }

    /**
     * A commit that arrives while the teacher deletes its attempt waits for the
     * deletion, which holds the learner's lock, and writes nothing meanwhile. Sent
     * again afterwards it finds its attempt deleted, so the deletion stays.
     */
    public function test_commit_cannot_undo_a_deletion_holding_the_lock(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/exelearning/tests/fixtures/refusing_lock_factory.php');
        $activity = $this->create_activity();
        [$instance, , , $student] = $activity;
        $key = ['exelearningid' => $instance->id, 'userid' => $student->id];
        $this->commit($activity, 'visit1', [self::FIRST => 40], 'incomplete');
        $before = $this->tracked_state($activity);

        $CFG->lock_factory = '\\mod_exelearning\\fixtures\\refusing_lock_factory';
        $result = $this->commit($activity, 'visit1', [self::FIRST => 40, self::SECOND => 70], 'incomplete', [self::SECOND]);
        $this->assertSame(['ok' => false, 'error' => 'locktimeout'], $result);
        $this->assertEquals($before, $this->tracked_state($activity));

        $CFG->lock_factory = '\\core\\lock\\file_lock_factory';
        attempts::delete_attempt($instance, (int) $student->id, 1);
        $result = $this->commit($activity, 'visit1', [self::FIRST => 40, self::SECOND => 70], 'incomplete', [self::SECOND]);

        $this->assertSame('attemptdeleted', $result['error']);
        $this->assertSame(0, $DB->count_records('exelearning_attempt', $key));
    }

    /**
     * The learner's lock is released whichever way a commit ends: recorded, refused
     * for a deleted attempt or for the attempt limit, or failing with an exception.
     */
    public function test_commit_releases_the_lock_however_it_ends(): void {
        global $CFG;
        $CFG->lock_factory = '\\core\\lock\\file_lock_factory';
        $activity = $this->create_activity(['maxattempt' => 1]);
        [$instance, $course, $cm, $student] = $activity;

        $this->assertTrue($this->commit($activity, 'visit1', [self::FIRST => 40], 'incomplete')['ok']);
        $this->assertTrue($this->lock_is_free($activity));

        $this->assertSame('maxattemptsreached', $this->commit($activity, 'visit2', [self::FIRST => 40], 'incomplete')['error']);
        $this->assertTrue($this->lock_is_free($activity));

        attempts::delete_attempt($instance, (int) $student->id, 1);
        $this->assertSame('attemptdeleted', $this->commit($activity, 'visit1', [self::FIRST => 40], 'incomplete')['error']);
        $this->assertTrue($this->lock_is_free($activity));

        // A course module that no longer exists fails the commit after its writes.
        $gone = clone $cm;
        $gone->id = -1;
        try {
            $this->commit([$instance, $course, $gone, $student], 'visit3', [self::FIRST => 40], 'incomplete');
            $this->fail('The commit fails without its course module');
        } catch (\moodle_exception $e) {
            $this->assertTrue($this->lock_is_free($activity));
        }
    }

    /**
     * A viewer left open on a deleted attempt stays refused however many attempts are
     * deleted after it, though the server lists only the latest revoked tokens. A viewer
     * whose attempt is still there goes on recording, and a new one starts an attempt.
     * One opened before those deletions that never recorded anything is refused too:
     * the server cannot tell it from a viewer of a deleted attempt, and a reload fixes it.
     */
    public function test_viewer_of_a_deleted_attempt_stays_refused_after_many_more_deletions(): void {
        global $DB;
        $activity = $this->create_activity();
        [$instance, , , $student] = $activity;
        $userid = (int) $student->id;
        $issue = fn() => resume::issue_token((int) $instance->id, $userid);
        $old = $issue();
        $this->commit($activity, $old, [self::FIRST => 40], 'incomplete');
        attempts::delete_attempt($instance, $userid, 1);
        $live = $issue();
        $idle = $issue();
        $this->commit($activity, $live, [self::FIRST => 60], 'incomplete');

        for ($i = 0; $i < 21; $i++) {
            $this->commit($activity, $issue(), [self::FIRST => 10], 'incomplete');
            attempts::delete_attempt($instance, $userid, 2);
        }

        $result = $this->commit($activity, $old, [self::FIRST => 40, self::SECOND => 70], 'incomplete');
        $this->assertSame('attemptdeleted', $result['error']);
        $this->assertSame(0, $DB->count_records('exelearning_attempt', ['sessiontoken' => $old]));
        $this->assertSame('attemptdeleted', $this->commit($activity, $idle, [self::FIRST => 40], 'incomplete')['error']);
        $this->assertSame(1, $this->commit($activity, $live, [self::FIRST => 80], 'incomplete')['attempt']);
        $this->assertSame(2, $this->commit($activity, $issue(), [self::FIRST => 20], 'incomplete')['attempt']);
    }
}
