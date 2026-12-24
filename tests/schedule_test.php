<?php
// This file is part of Moodle - https://moodle.org/.
//
// This program is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License, version 3 or later.
// See LICENSE for details.

namespace local_sessionmanager;

use DateTimeZone;
use advanced_testcase;
use moodle_exception;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Exercises native quiz overrides against Moodle data.
 *
 */
#[CoversClass(schedule::class)]
final class schedule_test extends advanced_testcase {
    /** Prepare two independent cohorts synchronised into each selected course. */
    private function fixture(int $coursecount = 1): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/cohort/lib.php');
        require_once($CFG->dirroot . '/group/lib.php');
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        $enabled = explode(',', $CFG->enrol_plugins_enabled);
        $enabled[] = 'cohort';
        set_config('enrol_plugins_enabled', implode(',', array_unique($enabled)));
        $generator = $this->getDataGenerator();
        $students = [$generator->create_user(), $generator->create_user(), $generator->create_user()];
        $cohorts = [$generator->create_cohort(), $generator->create_cohort()];
        $courses = $groups = $quizzes = $windows = [];
        $now = time();
        foreach ($cohorts as $index => $cohort) {
            cohort_add_member($cohort->id, $students[$index]->id);
            foreach (schedule::STAGES as $stage => $unused) {
                $open = $now + 3600 * ($stage + $index * 5);
                $windows[$cohort->id][$stage] = [$open, $open + 1800];
            }
        }
        for ($i = 0; $i < $coursecount; $i++) {
            $course = $generator->create_course(['enablecompletion' => 1]);
            $courses[] = (int) $course->id;
            foreach ($cohorts as $cohort) {
                $group = $generator->create_group(['courseid' => $course->id]);
                enrol_get_plugin('cohort')->add_instance($course, [
                    'status' => ENROL_INSTANCE_ENABLED, 'customint1' => $cohort->id, 'customint2' => $group->id,
                    'roleid' => $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST),
                ]);
                $groups[$course->id][$cohort->id] = $group;
            }
            $generator->enrol_user($students[2]->id, $course->id, 'student');
            foreach (['Итоговый тест', 'ИТОГОВЫЙ ТЕСТ. ПЕРЕСДАЧА 1', 'Итоговый тест — Пересдача 2'] as $index => $name) {
                $quizzes[$course->id][$index + 1] = $generator->create_module('quiz', [
                    'course' => $course->id, 'name' => $name,
                    'timeopen' => $now - 7200, 'timeclose' => $now - 3600,
                    'attempts' => 2, 'timelimit' => 600,
                ]);
            }
        }
        $spec = [array_map('intval', array_column($cohorts, 'id')), $courses, [], $windows];
        return [$spec, $groups, $quizzes, $students];
    }

    public function test_mixed_assignment_and_quiz_group_dates_and_rollback(): void {
        global $DB;
        [$spec, $groups, $quizzes, $students] = $this->fixture();
        [[$first, $second], [$courseid], , $windows] = $spec;
        $activity = $this->getDataGenerator()->create_module('assign', [
            'course' => $courseid, 'name' => 'Письменная работа',
            'allowsubmissionsfromdate' => time() - 7200, 'duedate' => time() - 3600, 'cutoffdate' => time() - 600,
        ]);
        $spec[2][$courseid][1] = -(int) $activity->id;
        $base = $DB->get_record('assign', ['id' => $activity->id], '*', MUST_EXIST);
        $personal = $DB->insert_record('assign_overrides', [
            'assignid' => $activity->id, 'userid' => $students[0]->id, 'duedate' => time() + 86400,
        ]);
        $plan = schedule::plan(...$spec);
        $this->assertCount(6, $plan);
        $batch = schedule::apply($spec, $plan, 'UTC');
        $this->assertSame(4, $DB->count_records('quiz_overrides'));
        $coverage = iterator_to_array(coverage::rows(-1, 1, 0), false);
        $this->assertCount(2, $coverage);
        foreach ($coverage as $entry) {
            $this->assertSame('dated', $entry['state']);
            $this->assertSame($activity->name, $entry['quiz']);
        }
        foreach ([$first, $second] as $cohortid) {
            $groupid = $groups[$courseid][$cohortid]->id;
            $override = $DB->get_record('assign_overrides', ['assignid' => $activity->id, 'groupid' => $groupid], '*', MUST_EXIST);
            $this->assertSame($windows[$cohortid][1][0], (int) $override->allowsubmissionsfromdate);
            $this->assertSame($windows[$cohortid][1][1], (int) $override->duedate);
            $this->assertSame((int) $override->duedate, (int) $override->cutoffdate);
            $this->assertTrue($DB->record_exists('event', [
                'modulename' => 'assign', 'instance' => $activity->id, 'groupid' => $groupid,
            ]));
        }
        $this->assertEquals($base, $DB->get_record('assign', ['id' => $activity->id]));
        $changed = $spec;
        $changed[3][$first][1][1] += 60;
        $update = schedule::apply($changed, schedule::plan(...$changed), 'UTC');
        schedule::rollback($update);
        $this->assertSame($windows[$first][1][1], (int) $DB->get_field('assign_overrides', 'duedate',
            ['assignid' => $activity->id, 'groupid' => $groups[$courseid][$first]->id]));
        schedule::rollback($batch);
        $this->assertSame(0, $DB->count_records('quiz_overrides'));
        $this->assertSame(1, $DB->count_records('assign_overrides'));
        $this->assertTrue($DB->record_exists('assign_overrides', ['id' => $personal]));
    }

    public function test_default_exam_matches_coursework_in_another_course(): void {
        global $DB;
        [$spec, , $quizzes] = $this->fixture(2);
        [, [$quizcourse, $written]] = $spec;
        $DB->set_field('quiz', 'name', 'Practice', ['id' => $quizzes[$written][1]->id]);
        $assignment = $this->getDataGenerator()->create_module('assign', [
            'course' => $written, 'name' => 'Письменная работа по дисциплине', 'idnumber' => 'coursework',
        ]);
        rebuild_course_cache($written);
        foreach ($spec[3] as $id => $dates) {
            $spec[3][$id] = [1 => $dates[1]];
        }
        $spec[2]['idnumbers'][1] = 'exam';
        $activities = schedule::activities($written);
        $this->assertSame(-(int) $assignment->id, schedule::match_quiz($activities, 1));
        $this->assertSame(0, schedule::match_quiz($activities, 1, 'custom'));
        $this->assertSame(0, schedule::match_quiz([-(int) $assignment->id => $activities[-(int) $assignment->id]], 2));
        $plan = schedule::plan(...$spec);
        $this->assertCount(4, $plan);
        $batch = schedule::apply($spec, $plan, 'UTC');
        $this->assertSame(2, $DB->count_records('assign_overrides', ['assignid' => $assignment->id]));
        $this->assertSame(2, $DB->count_records('quiz_overrides', ['quiz' => $quizzes[$quizcourse][1]->id]));
        schedule::rollback($batch);
        $this->assertSame(0, $DB->count_records('assign_overrides'));
        $this->assertSame(0, $DB->count_records('quiz_overrides'));
    }

    public function test_assignment_only_automatic_match_and_foreign_override(): void {
        global $DB;
        [$spec, $groups] = $this->fixture();
        [[$first], [$courseid]] = $spec;
        $activity = $this->getDataGenerator()->create_module('assign', [
            'course' => $courseid, 'name' => 'Курсовая работа', 'idnumber' => 'writtenexam',
        ]);
        $spec[2]['idnumbers'][1] = 'writtenexam';
        foreach ($spec[3] as $id => $dates) {
            $spec[3][$id] = [1 => $dates[1]];
        }
        $activities = schedule::activities($courseid);
        $this->assertSame(0, schedule::match_quiz($activities, 1, 'writtenexam'));
        $examcm = $activities[schedule::match_quiz(schedule::quizzes($courseid), 1)];
        $DB->set_field('quiz', 'name', 'Practice quiz', ['id' => $examcm->instance]);
        rebuild_course_cache($courseid);
        $activities = schedule::activities($courseid);
        $this->assertSame(-(int) $activity->id, schedule::match_quiz($activities, 1, 'writtenexam'));
        $plan = schedule::plan(...$spec);
        $this->assertSame((int) $activity->id, $plan[0]['assignid']);
        $DB->insert_record('assign_overrides', [
            'assignid' => $activity->id, 'groupid' => $groups[$courseid][$first]->id, 'duedate' => time() + 900,
        ]);
        $this->expectException(\moodle_exception::class);
        schedule::plan(...$spec);
    }

    public function test_schedule_across_courses_and_rollback_preserves_personal_override(): void {
        global $DB;
        [$spec, $groups, $quizzes, $students] = $this->fixture(2);
        [$cohortids, $courses, , $windows] = $spec;
        $firstquiz = $quizzes[$courses[0]][1];
        $settings = \mod_quiz\quiz_settings::create($firstquiz->id);
        $personalid = $settings->get_override_manager()->save_override([
            'userid' => $students[0]->id, 'attempts' => 3,
        ]);
        $personal = $DB->get_record('quiz_overrides', ['id' => $personalid], '*', MUST_EXIST);
        $base = $DB->get_record('quiz', ['id' => $firstquiz->id], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('quiz', $firstquiz->id, $courses[0], false, MUST_EXIST);
        $gradeitem = $DB->get_record('grade_items', [
            'itemmodule' => 'quiz', 'iteminstance' => $firstquiz->id, 'courseid' => $courses[0],
        ], '*', MUST_EXIST);
        $sink = $this->redirectEvents();
        $plan = schedule::plan(...$spec);
        $this->assertCount(12, $plan);
        $this->assertSame(1, $plan[0]['personal']);
        $batch = schedule::apply($spec, $plan, 'Europe/Moscow');
        $this->assertGreaterThan(0, $batch);
        $groupid = $groups[$courses[0]][$cohortids[0]]->id;
        $group = $DB->get_record('quiz_overrides', ['quiz' => $firstquiz->id, 'groupid' => $groupid], '*', MUST_EXIST);
        $this->assertSame($windows[$cohortids[0]][1][0], (int) $group->timeopen);
        $this->assertNull($group->attempts);
        $this->assertNull($group->timelimit);
        $this->assertTrue($DB->record_exists('event', [
            'modulename' => 'quiz', 'instance' => $firstquiz->id, 'groupid' => $groupid,
        ]));
        $this->assertContains('\\mod_quiz\\event\\group_override_created', array_column($sink->get_events(), 'eventname'));
        $this->assertEquals($base, $DB->get_record('quiz', ['id' => $firstquiz->id]));
        $this->assertEquals($cm, get_coursemodule_from_instance('quiz', $firstquiz->id, $courses[0], false, MUST_EXIST));
        $this->assertEquals($gradeitem, $DB->get_record('grade_items', ['id' => $gradeitem->id]));
        $this->assertEquals($personal, $DB->get_record('quiz_overrides', ['id' => $personalid]));
        foreach ($students as $index => $student) {
            $effective = quiz_update_effective_access(clone $base, $student->id);
            $expected = $index < 2 ? $windows[$cohortids[$index]][1][1] : (int) $base->timeclose;
            $this->assertSame($expected, (int) $effective->timeclose);
            $this->assertSame($index === 0 ? 3 : 2, (int) $effective->attempts);
        }

        $changed = $spec;
        $changed[3][$cohortids[0]][1][1] += 60;
        $update = schedule::apply($changed, schedule::plan(...$changed), 'Europe/Moscow');
        $this->assertSame($changed[3][$cohortids[0]][1][1], (int) $DB->get_field('quiz_overrides', 'timeclose', ['id' => $group->id]));
        schedule::rollback($update);
        $this->assertEquals($group, $DB->get_record('quiz_overrides', ['id' => $group->id]));
        schedule::rollback($batch);
        $this->assertSame(1, $DB->count_records('quiz_overrides'));
        $this->assertEquals($personal, $DB->get_record('quiz_overrides', ['id' => $personalid]));
        $this->assertFalse($DB->record_exists('event', [
            'modulename' => 'quiz', 'instance' => $firstquiz->id, 'groupid' => $groupid,
        ]));
        $sink->close();
    }

    public function test_statistics_scope_intersects_cohort_and_selected_student(): void {
        [$spec, , , $students] = $this->fixture(2);
        [[$first, $second], $courseids] = $spec;
        $userid = (int) $students[0]->id;
        $courses = session_report::scoped_courses(0, false, $first, 0);
        $this->assertEqualsCanonicalizing($courseids, array_keys($courses));
        $bygroup = session_report::administration($courses, '', 0, 1, $first);
        $this->assertSame(1, $bygroup['enrolled']);
        $this->assertSame(2, $bygroup['rowcount']);
        $this->assertCount(1, $bygroup['rows']);
        $this->assertSame($userid, (int) $bygroup['rows'][0]['user']->id);
        $byuser = session_report::administration($courses, '', 1, 1, 0, $userid);
        $this->assertSame(1, $byuser['enrolled']);
        $this->assertSame($userid, (int) $byuser['rows'][0]['user']->id);
        $this->assertSame([], session_report::scoped_courses(0, false, $second, $userid));
        $empty = session_report::administration($courses, '', 0, 50, $second, $userid);
        $this->assertSame(0, $empty['enrolled']);
        $this->assertSame([], $empty['rows']);
    }

    public function test_cron_queue_preserves_one_journal_across_courses(): void {
        global $DB;
        [$spec] = $this->fixture(2);
        $id = apply_queue::enqueue($spec, schedule::plan(...$spec), 'UTC');
        $this->assertSame(0, $DB->count_records('quiz_overrides'));
        $this->assertSame(2, $DB->count_records(apply_queue::PART, ['jobid' => $id]));
        $this->assertTrue(apply_queue::process_next());
        $job = $DB->get_record(apply_queue::JOB, ['id' => $id], '*', MUST_EXIST);
        $batchid = (int) $job->batchid;
        $this->assertSame(1, (int) $job->completed);
        $this->assertSame(6, $DB->count_records(schedule::CHANGE, ['batchid' => $batchid]));
        try {
            schedule::rollback($batchid);
            $this->fail('A running package could be rolled back.');
        } catch (\moodle_exception $e) {
            $this->assertSame('queue_rollback_busy', $e->errorcode);
        }
        $task = \core\task\manager::get_scheduled_task(\local_sessionmanager\task\apply_schedules::class);
        $this->assertInstanceOf(\local_sessionmanager\task\apply_schedules::class, $task);
        $task->execute();
        $job = $DB->get_record(apply_queue::JOB, ['id' => $id], '*', MUST_EXIST);
        $this->assertSame(apply_queue::COMPLETE, $job->status);
        $this->assertSame(2, (int) $job->completed);
        $this->assertSame(0, (int) $job->requester);
        $this->assertSame($batchid, (int) $job->batchid);
        $this->assertSame(12, $DB->count_records(schedule::CHANGE, ['batchid' => $batchid]));
        $this->assertFalse(apply_queue::process_next());
        schedule::rollback($batchid);
        $this->assertSame(0, $DB->count_records('quiz_overrides'));
    }

    public function test_queue_skips_conflicting_course_and_continues_in_same_batch(): void {
        global $DB;
        [$spec, , $quizzes] = $this->fixture(3);
        $id = apply_queue::enqueue($spec, schedule::plan(...$spec), 'UTC');
        $this->assertTrue(apply_queue::process_next());
        $lastcourse = $spec[1][1];
        $DB->set_field('quiz', 'timeclose', 0, ['id' => $quizzes[$lastcourse][1]->id]);
        $this->assertTrue(apply_queue::process_next());
        $job = $DB->get_record(apply_queue::JOB, ['id' => $id], '*', MUST_EXIST);
        $this->assertSame(apply_queue::WAITING, $job->status);
        $this->assertSame(2, (int) $job->completed);
        $skip = $DB->get_record(apply_queue::SKIP, ['jobid' => $id, 'courseid' => $lastcourse], '*', MUST_EXIST);
        $this->assertSame(1, (int) $skip->parts);
        $this->assertStringContainsString(get_string('conflict_base', schedule::COMPONENT), $skip->reason);
        $this->assertStringContainsString($quizzes[$lastcourse][1]->name, $skip->reason);
        $this->assertTrue(apply_queue::process_next());
        $job = $DB->get_record(apply_queue::JOB, ['id' => $id], '*', MUST_EXIST);
        $this->assertSame(apply_queue::PARTIAL, $job->status);
        $this->assertSame(3, (int) $job->completed);
        $this->assertFalse($DB->record_exists(schedule::CHANGE, ['courseid' => $lastcourse, 'batchid' => $job->batchid]));
        $this->assertSame(0, $DB->count_records(apply_queue::PART, ['jobid' => $id]));
        $this->assertSame(12, $DB->count_records('quiz_overrides'));
        schedule::rollback((int) $job->batchid);
        $this->assertSame(0, $DB->count_records('quiz_overrides'));
    }

    public function test_cancelling_queue_discards_pending_parts(): void {
        global $DB;
        [$spec] = $this->fixture();
        $id = apply_queue::enqueue($spec, schedule::plan(...$spec), 'UTC');
        apply_queue::cancel($id);
        $this->assertSame(apply_queue::CANCELLED, $DB->get_field(apply_queue::JOB, 'status', ['id' => $id]));
        $this->assertSame(0, $DB->count_records(apply_queue::PART, ['jobid' => $id]));
        $this->assertFalse(apply_queue::process_next());
        $this->assertSame(0, $DB->count_records('quiz_overrides'));
    }

    public function test_queue_refuses_to_run_after_requester_loses_permission(): void {
        global $DB;
        [$spec, , , $students] = $this->fixture();
        $id = apply_queue::enqueue($spec, schedule::plan(...$spec), 'UTC');
        $DB->set_field(apply_queue::JOB, 'requester', $students[0]->id, ['id' => $id]);
        $this->assertTrue(apply_queue::process_next());
        $this->assertSame(apply_queue::FAILED, $DB->get_field(apply_queue::JOB, 'status', ['id' => $id]));
        $this->assertSame(0, $DB->count_records('quiz_overrides'));
    }

    public function test_ambiguous_names_require_manual_mapping(): void {
        global $DB;
        [$spec, , $quizzes] = $this->fixture();
        $courseid = $spec[1][0];
        $duplicate = $this->getDataGenerator()->create_module('quiz', [
            'course' => $courseid, 'name' => 'Итоговый тест!',
        ]);
        try {
            schedule::plan(...$spec);
            $this->fail('Ambiguous match was accepted');
        } catch (moodle_exception $e) {
            $this->assertSame('badmatch', $e->errorcode);
        }
        $spec[2][$courseid][1] = (int) $quizzes[$courseid][1]->id;
        $this->assertCount(6, schedule::plan(...$spec));
        $this->assertFalse($DB->record_exists('quiz_overrides', ['quiz' => $duplicate->id]));
    }

    public function test_automatic_match_uses_idnumber_and_rejects_conflicts(): void {
        $quizzes = [
            1 => (object) ['idnumber' => 'exam', 'name' => 'Контроль знаний'],
            2 => (object) ['idnumber' => '', 'name' => 'Пересдача'],
        ];
        $this->assertSame(1, schedule::match_quiz($quizzes, 1));
        $quizzes[2]->name = 'Итоговый тест';
        $this->assertSame(0, schedule::match_quiz($quizzes, 1));
        $quizzes[2]->idnumber = 'exam';
        $this->assertSame(0, schedule::match_quiz($quizzes, 1));
        $quizzes[1]->idnumber = '';
        $this->assertSame(2, schedule::match_quiz($quizzes, 1));
    }

    public function test_readiness_lists_each_blocked_course(): void {
        global $DB;
        [$spec] = $this->fixture(2);
        foreach ($spec[1] as $courseid) {
            $DB->set_field('enrol', 'customint2', 0, ['enrol' => 'cohort', 'courseid' => $courseid]);
        }
        $this->assertSame($spec[1], array_keys(schedule::course_issues(...$spec)));
        $this->assertFalse($DB->record_exists('quiz_overrides', []));
    }

    public function test_readiness_reports_missing_local_group_and_accepts_quiz_without_closing(): void {
        global $DB;
        [$spec, , $quizzes] = $this->fixture(2);
        [$cohortids, $courseids] = $spec;
        $this->assertSame(array_fill_keys($courseids, null), readiness::inspect($cohortids, $courseids, 1));
        [$first, $second] = $courseids;
        $DB->set_field('enrol', 'customint2', 0, ['enrol' => 'cohort', 'courseid' => $first, 'customint1' => $cohortids[0]]);
        $DB->set_field('quiz', 'timeclose', 0, ['id' => $quizzes[$second][1]->id]);
        $issues = readiness::inspect($cohortids, $courseids, 1);
        $this->assertSame('readiness_no_group', $issues[$first]['code']);
        $this->assertStringContainsString('/enrol/instances.php?id=' . $first, $issues[$first]['link']);
        $this->assertStringNotContainsString('group #0', $issues[$first]['message']);
        $this->assertNull($issues[$second]);
        $this->assertSame(0, $DB->count_records('quiz_overrides'));
    }

    public function test_exam_only_ignores_disabled_resits(): void {
        global $DB;
        [$spec, , $quizzes] = $this->fixture();
        $courseid = $spec[1][0];
        foreach ($spec[3] as &$windows) {
            unset($windows[2], $windows[3]);
        }
        unset($windows);
        $DB->set_field('quiz', 'timeclose', 0, ['id' => $quizzes[$courseid][2]->id]);
        $plan = schedule::plan(...$spec);
        $this->assertCount(2, $plan);
        $this->assertSame([1, 1], array_column($plan, 'stage'));
        schedule::apply($spec, $plan, 'UTC');
        $this->assertFalse($DB->record_exists('quiz_overrides', ['quiz' => $quizzes[$courseid][2]->id]));
    }

    public function test_schedule_form_renders_native_date_controls(): void {
        global $PAGE;
        [$spec] = $this->fixture();
        $courseid = $spec[1][0];
        $cohortid = $spec[0][0];
        $url = new \moodle_url('/local/sessionmanager/index.php');
        $PAGE->set_url($url);
        $PAGE->set_context(\context_system::instance());
        $form = new \local_sessionmanager\form\schedule_form($url, [
            'categoryid' => 0, 'subcategories' => false, 'zones' => ['UTC' => 'UTC'],
            'courses' => [$courseid => get_course($courseid)], 'cohorts' => [$cohortid => (object) ['name' => 'Cohort']],
            'quizzes' => [$courseid => schedule::quizzes($courseid)],
        ]);
        $form->set_data(['enable_1' => 1, 'target_1' => 'exam']);
        $html = $form->render();
        $this->assertStringContainsString('name="open_' . $cohortid . '_1[day]"', $html);
        $this->assertStringContainsString('name="enable_2"', $html);
        $this->assertStringContainsString('name="target_1"', $html);
    }

    public function test_saved_preset_has_one_date_pair_per_stage_and_uses_it_for_all_groups(): void {
        global $PAGE;
        [$spec] = $this->fixture();
        $courseid = $spec[1][0];
        [$first, $second] = $spec[0];
        $url = new \moodle_url('/local/sessionmanager/index.php');
        $PAGE->set_url($url);
        $PAGE->set_context(\context_system::instance());
        $form = new \local_sessionmanager\form\schedule_form($url, [
            'categoryid' => 0, 'subcategories' => false, 'zones' => ['UTC' => 'UTC'], 'activepreset' => 1,
            'courses' => [$courseid => get_course($courseid)],
            'cohorts' => [$first => (object) ['name' => 'First'], $second => (object) ['name' => 'Second']],
            'quizzes' => [$courseid => schedule::quizzes($courseid)],
        ]);
        $html = $form->render();
        foreach (array_keys(schedule::STAGES) as $stage) {
            $this->assertSame(1, substr_count($html, 'name="open_0_' . $stage . '[day]"'));
            $this->assertSame(1, substr_count($html, 'name="close_0_' . $stage . '[day]"'));
            $this->assertStringNotContainsString('name="open_' . $first . '_' . $stage . '[day]"', $html);
            $this->assertStringNotContainsString('name="open_' . $second . '_' . $stage . '[day]"', $html);
        }
        $window = $spec[3][$first][1];
        $spec[3] = \local_sessionmanager\form\schedule_form::expand_windows([0 => [1 => $window]], $spec[0], true);
        $plan = schedule::plan(...$spec);
        $this->assertSame([$first, $second], array_column($plan, 'cohortid'));
        $this->assertSame([$window[0], $window[0]], array_column($plan, 'open'));
        $this->assertSame([$window[1], $window[1]], array_column($plan, 'close'));
    }

    public function test_membership_overlap_blocks_entire_plan(): void {
        [$spec, , , $students] = $this->fixture();
        cohort_add_member($spec[0][1], $students[0]->id);
        $this->expectExceptionMessage(explode('MARKER', get_string('overlap', schedule::COMPONENT, 'MARKER'))[0]);
        schedule::plan(...$spec);
    }

    public function test_membership_drift_rejected(): void {
        [$spec, $groups, , $students] = $this->fixture();
        $group = $groups[$spec[1][0]][$spec[0][0]];
        groups_add_member($group->id, $students[2]->id);
        $this->expectExceptionMessage(explode('MARKER', get_string('badmembers', schedule::COMPONENT, 'MARKER'))[0]);
        schedule::plan(...$spec);
    }

    public function test_open_base_quizzes_accept_group_dates_and_preserve_inherited_dates_on_rollback(): void {
        global $DB;
        [$spec, $groups, $quizzes, $students] = $this->fixture();
        [[$first, $second], [$courseid], , $windows] = $spec;
        [$baseopen] = $windows[$first][1];
        [, $baseclose] = $windows[$second][1];
        $exam = $quizzes[$courseid][1];
        $resit = $quizzes[$courseid][2];
        $DB->update_record('quiz', (object) ['id' => $exam->id, 'timeopen' => $baseopen, 'timeclose' => $baseclose]);
        $DB->set_field('quiz', 'timeclose', 0, ['id' => $resit->id]);
        $base = $DB->get_record('quiz', ['id' => $exam->id], '*', MUST_EXIST);
        $jobid = apply_queue::enqueue($spec, schedule::plan(...$spec), 'UTC');
        $this->assertTrue(apply_queue::process_next());
        $job = $DB->get_record(apply_queue::JOB, ['id' => $jobid], '*', MUST_EXIST);
        $this->assertSame(apply_queue::COMPLETE, $job->status);
        $batch = (int) $job->batchid;
        $this->assertEquals($base, $DB->get_record('quiz', ['id' => $exam->id]));
        $this->assertSame(0, (int) $DB->get_field('quiz', 'timeclose', ['id' => $resit->id]));
        $this->assertSame(2, $DB->count_records('quiz_overrides', ['quiz' => $resit->id]));
        $firstgroup = ['quiz' => $exam->id, 'groupid' => $groups[$courseid][$first]->id];
        $secondgroup = ['quiz' => $exam->id, 'groupid' => $groups[$courseid][$second]->id];
        $firstoverride = $DB->get_record('quiz_overrides', $firstgroup, '*', MUST_EXIST);
        $secondoverride = $DB->get_record('quiz_overrides', $secondgroup, '*', MUST_EXIST);
        $this->assertNull($firstoverride->timeopen);
        $this->assertNull($secondoverride->timeclose);
        foreach ([$windows[$first][1], $windows[$second][1], [$baseopen, $baseclose]] as $index => $expected) {
            $effective = quiz_update_effective_access(clone $base, $students[$index]->id);
            $this->assertSame($expected, [(int) $effective->timeopen, (int) $effective->timeclose]);
        }

        $spec[3][$first][1][0] += 60;
        $spec[3][$second][1][1] += 60;
        $update = schedule::apply($spec, schedule::plan(...$spec), 'UTC');
        schedule::rollback($update);
        $this->assertEquals($firstoverride, $DB->get_record('quiz_overrides', $firstgroup));
        $this->assertEquals($secondoverride, $DB->get_record('quiz_overrides', $secondgroup));
        schedule::rollback($batch);
        $this->assertSame(0, $DB->count_records('quiz_overrides'));
    }

    public function test_group_window_identical_to_base_is_reported_in_preview(): void {
        global $DB;
        [$spec, , $quizzes] = $this->fixture();
        [[$first], [$courseid], , $windows] = $spec;
        [$open, $close] = $windows[$first][1];
        $DB->update_record('quiz', (object) [
            'id' => $quizzes[$courseid][1]->id, 'timeopen' => $open, 'timeclose' => $close,
        ]);
        $this->expectExceptionMessage(explode('MARKER', get_string('samebasedates', schedule::COMPONENT, 'MARKER'))[0]);
        schedule::plan(...$spec);
    }

    public function test_teacher_preview_is_ignored_and_ongoing_student_attempt_blocks_apply(): void {
        global $DB, $USER;
        [$spec, , $quizzes, $students] = $this->fixture();
        $preview = schedule::plan(...$spec);
        $course = $spec[1][0];
        $quiz = $quizzes[$course][1];
        $context = \context_course::instance($course);
        $questiongenerator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $questiongenerator->create_question_category(['contextid' => $context->id]);
        $question = $questiongenerator->create_question('truefalse', null, ['category' => $category->id]);
        quiz_add_quiz_question($question->id, $quiz);
        \mod_quiz\quiz_settings::create($quiz->id)->get_grade_calculator()->recompute_quiz_sumgrades();
        $teacherquiz = \mod_quiz\quiz_settings::create($quiz->id, $USER->id);
        $teacherpreview = quiz_prepare_and_start_new_attempt($teacherquiz, 1, null);
        $this->assertSame(1, (int) $teacherpreview->preview);
        $this->assertSame('inprogress', $teacherpreview->state);
        $this->assertSame($preview, schedule::plan(...$spec));

        $this->setUser($students[0]);
        $attempt = $this->getDataGenerator()->get_plugin_generator('mod_quiz')->create_attempt($quiz->id, $students[0]->id);
        $this->assertSame(0, (int) $attempt->preview);
        $this->assertSame('inprogress', $attempt->state);
        $this->setAdminUser();
        try {
            schedule::apply($spec, $preview, 'UTC');
            $this->fail('A quiz with an ongoing attempt was accepted');
        } catch (moodle_exception $e) {
            $this->assertSame('openattempts', $e->errorcode);
        }
        $this->assertFalse($DB->record_exists('quiz_overrides', []));
        $this->assertEquals($attempt->timecheckstate, $DB->get_field('quiz_attempts', 'timecheckstate', ['id' => $attempt->id]));
    }

    public function test_foreign_override_blocks_apply_after_preview(): void {
        [$spec, $groups, $quizzes] = $this->fixture();
        $plan = schedule::plan(...$spec);
        $course = $spec[1][0];
        $quiz = $quizzes[$course][1];
        $settings = \mod_quiz\quiz_settings::create($quiz->id);
        $settings->get_override_manager()->save_override([
            'groupid' => $groups[$course][$spec[0][0]]->id, 'timeclose' => time() + 1800,
        ]);
        $this->expectExceptionMessage(explode('MARKER', get_string('foreignoverride', schedule::COMPONENT, 'MARKER'))[0]);
        schedule::apply($spec, $plan, 'UTC');
    }

    public function test_rollback_refuses_externally_edited_override_atomically(): void {
        global $DB;
        [$spec] = $this->fixture();
        $batch = schedule::apply($spec, schedule::plan(...$spec), 'UTC');
        $changes = $DB->get_records(schedule::CHANGE, ['batchid' => $batch], 'id ASC', '*', 0, 1);
        $first = reset($changes);
        $DB->set_field('quiz_overrides', 'attempts', 4, ['id' => $first->overrideid]);
        try {
            schedule::rollback($batch);
            $this->fail('Externally edited override was accepted for rollback');
        } catch (moodle_exception $e) {
            $this->assertSame('rollbackconflict', $e->errorcode);
        }
        $this->assertSame(6, $DB->count_records('quiz_overrides'));
        $this->assertSame(0, (int) $DB->get_field(schedule::BATCH, 'timerolledback', ['id' => $batch]));
        $this->assertSame(4, (int) $DB->get_field('quiz_overrides', 'attempts', ['id' => $first->overrideid]));
    }

    public function test_date_conversion_and_dst(): void {
        $moscow = new DateTimeZone('Europe/Moscow');
        $this->assertSame(schedule::parse_time('2027-01-15 06:00', new DateTimeZone('UTC')),
            schedule::parse_time('2027-01-15 09:00', $moscow));
        $berlin = new DateTimeZone('Europe/Berlin');
        foreach (['2027-02-30 09:00', '2027-03-28 02:30', '2027-10-31 02:30'] as $bad) {
            try {
                schedule::parse_time($bad, $berlin);
                $this->fail('Invalid local date was accepted: ' . $bad);
            } catch (moodle_exception $e) {
                $this->assertSame('baddate', $e->errorcode);
            }
        }
    }

    /** Each shared course must receive overrides only for its intended cohort. */
    public function test_term_queue_isolates_shared_courses(): void {
        global $DB;
        [$spec, $groups, $quizzes] = $this->fixture(2);
        [$ids, $courses] = $spec;
        foreach ($ids as $i => $id) {
            terms::save($id, ['courses' => [$courses[$i] => 4052, $courses[1 - $i] => 4051]] + terms::EMPTYDATA);
        }
        $spec[2]['term'] = 4052;
        $rows = schedule::plan(...$spec);
        $this->assertCount(6, $rows);
        apply_queue::enqueue($spec, $rows, 'UTC');
        apply_queue::process_next();
        apply_queue::process_next();
        foreach ($courses as $i => $course) {
            foreach ($quizzes[$course] as $quiz) {
                foreach ($ids as $j => $id) {
                    $this->assertSame($i === $j, $DB->record_exists('quiz_overrides',
                        ['quiz' => $quiz->id, 'groupid' => $groups[$course][$id]->id]));
                }
            }
        }
    }

    /** Moving a course after confirmation must stop the pending part. */
    public function test_term_queue_rechecks_assignments(): void {
        global $DB;
        [$spec, $groups, $quizzes] = $this->fixture();
        $course = $spec[1][0];
        foreach ($spec[0] as $id) {
            terms::save($id, ['courses' => [$course => 4052]] + terms::EMPTYDATA);
        }
        $spec[2]['term'] = 4052;
        $jobid = apply_queue::enqueue($spec, schedule::plan(...$spec), 'UTC');
        terms::save($spec[0][0], ['courses' => [$course => 4051]] + terms::EMPTYDATA);
        apply_queue::process_next();
        $this->assertSame(apply_queue::PARTIAL, $DB->get_field(apply_queue::JOB, 'status', ['id' => $jobid]));
        $this->assertTrue($DB->record_exists(apply_queue::SKIP, ['jobid' => $jobid, 'courseid' => $course]));
        foreach ($quizzes[$course] as $quiz) {
            $this->assertFalse($DB->record_exists('quiz_overrides', ['quiz' => $quiz->id]));
        }
    }

    /** Summary must track the actual writes, including inherited opening dates. */
    public function test_preview_summary_after_repeated_application(): void {
        [$spec] = $this->fixture();
        $rows = schedule::plan(...$spec);
        $this->assertSame(6, schedule::summary($rows)['newrows']);
        schedule::apply($spec, $rows, 'UTC');
        $this->assertSame(6, schedule::summary(schedule::plan(...$spec))['unchangedrows']);
        $spec[3][$spec[0][0]][1][1] += 60;
        $summary = schedule::summary(schedule::plan(...$spec));
        $this->assertSame(1, $summary['updatedrows']);
        $this->assertSame(5, $summary['unchangedrows']);
    }

    /** Coverage must follow actual dates, active terms and rollback without joining unrelated groups. */
    public function test_live_coverage_and_export(): void {
        [$spec] = $this->fixture(2);
        [$ids, $courses] = $spec;
        $cat = (int)get_course($courses[0])->category;
        foreach ($ids as $i => $gid) {
            terms::save($gid, ['courses' => [$courses[$i] => 4052, $courses[1 - $i] => 4051]] + terms::EMPTYDATA);
        }
        $spec[2]['term'] = 4052;
        $read = static fn() => iterator_to_array(coverage::rows(4052, 0, $cat), false);
        $before = $read();
        $this->assertCount(6, $before);
        $this->assertSame(['missingdates' => 6], array_count_values(array_column($before, 'state')));
        $batch = schedule::apply($spec, schedule::plan(...$spec), 'UTC');
        $after = $read();
        $this->assertSame(['dated' => 6], array_count_values(array_column($after, 'state')));
        $this->assertCount(2, iterator_to_array(coverage::rows(4052, 1, 0), false));
        $this->assertSame(['missingdates' => 2], array_count_values(array_column(
            iterator_to_array(coverage::rows(4051, 1, 0), false), 'state')));
        schedule::rollback($batch);
        $this->assertSame($before, $read());
        $path = \core\dataformat::write_data('coverage', 'excel', ['Group', 'Course'],
            array_map(static fn($r) => [$r['cohort'], $r['course']], $after));
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path));
        $this->assertNotFalse($zip->locateName('xl/worksheets/sheet1.xml'));
        $zip->close();
    }

    /** Calendar day offsets keep wall times when daylight saving changes. */
    public function test_template_offset_and_conflict(): void {
        $zone = new DateTimeZone('Europe/Berlin');
        $open = new \DateTimeImmutable('2038-03-26 09:00', $zone);
        $row = (object)['cohortid' => 5, 'stage' => 1, 'newopen' => $open->getTimestamp(),
            'newclose' => $open->modify('+3 hours')->getTimestamp()];
        $result = coverage::shift([$row], [5], 7, $zone);
        $this->assertSame($open->modify('+7 days')->getTimestamp(), $result[5][1][0]);
        $other = clone $row;
        $other->newclose += 300;
        $this->expectException(moodle_exception::class);
        coverage::shift([$row, $other], [5], 7, $zone);
    }

    /** Group dates may inherit one side only. */
    public function test_coverage_classification(): void {
        $quiz = (object)['timeopen' => 10, 'timeclose' => 90];
        $this->assertSame(['missingdates', 0, 0], coverage::window($quiz, [(object)['attempts' => 3]], 50));
        $this->assertSame(['dated', 10, 70], coverage::window($quiz, [(object)['timeclose' => 70]], 50));
        $this->assertSame(['expired', 10, 50], coverage::window($quiz, [(object)['timeclose' => 50]], 50));
        $this->assertSame(['invaliddates', 100, 90], coverage::window($quiz, [(object)['timeopen' => 100]], 50));
    }
}
