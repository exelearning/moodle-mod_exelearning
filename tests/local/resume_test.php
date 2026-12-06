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
     * @return array{0: \stdClass, 1: \stdClass, 2: \stdClass, 3: \stdClass, 4: \context_module}
     *         [instance, course, cm, student, context].
     */
    private function create_activity(array $record = []): array {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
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
     * @return array Result of track::ingest().
     */
    private function commit(array $activity, string $session, array $scores, string $status, ?array $answered = null): array {
        [$instance, $course, $cm, $student] = $activity;
        return track::ingest($instance, $course, $cm, (int) $student->id, [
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

        resume::forget_attempt((int) $instance->id, (int) $student->id);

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
     * The stored results go back into the learner's page on their next visit, and their
     * titles are whatever the browser sent: they are kept to a sane length.
     */
    public function test_stored_result_titles_are_bounded(): void {
        [$instance, $course, $cm, $student] = $this->create_activity();
        track::ingest($instance, $course, $cm, (int) $student->id, [
            'session'    => 'visit1',
            'itemscores' => [self::FIRST => ['scorepct' => 40, 'weighted' => 100, 'title' => str_repeat('é', 5000)]],
            'answered'   => [self::FIRST],
            'cmi'        => [
                'cmi.core.score.raw'     => '40',
                'cmi.core.score.max'     => '100',
                'cmi.core.lesson_status' => 'incomplete',
                'cmi.suspend_data'       => '1. "Quiz"; score: 40%; weighted: 100%',
            ],
        ], false);

        $open = resume::open_attempt($instance, (int) $student->id);

        $this->assertSame(str_repeat('é', 255), $open->itemscores[self::FIRST]['title']);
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
}
