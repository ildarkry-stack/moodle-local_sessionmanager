<?php
// This file is part of Moodle - https://moodle.org/.
// Licensed under the GNU General Public License, version 3 or later.

namespace local_sessionmanager;

use advanced_testcase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Regression checks for access and dashboard counting.
 */
#[CoversClass(session_report::class)]
final class session_report_test extends advanced_testcase {
    public function test_report_distinguishes_grades_hidden_results_and_ungraded_attempts(): void {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $item = (object) ['gradetype' => GRADE_TYPE_VALUE, 'gradepass' => 60, 'hidden' => 0, 'needsupdate' => 0];
        $grade = (object) ['finalgrade' => 60, 'hidden' => 0];
        $this->assertSame('passed', session_report::stage_state($item, $grade, [], true));
        $grade->hidden = 1;
        $this->assertSame('pending', session_report::stage_state($item, $grade, ['submitted' => 1], true));
        $this->assertSame('passed', session_report::stage_state($item, $grade, ['submitted' => 1], false));
        $grade->finalgrade = 25;
        $this->assertSame('failed', session_report::stage_state($item, $grade, ['submitted' => 1], false));
        $this->assertSame('notstarted', session_report::stage_state($item, null, [], false));
        $this->assertSame('inprogress', session_report::stage_state($item, null, ['active' => 1], false));
        $item->gradepass = 0;
        $this->assertSame('unclassified', session_report::stage_state($item, $grade, ['submitted' => 1], false));
        $this->assertSame('passed', session_report::course_state(['failed', 'passed']));
        $this->assertSame('pending', session_report::course_state(['failed', 'pending']));
    }

    public function test_category_filter_and_student_scope_with_gradebook_data(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/gradelib.php');
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $parent = $generator->create_category();
        $child = $generator->create_category(['parent' => $parent->id]);
        $outside = $generator->create_category();
        $course = $generator->create_course(['category' => $parent->id]);
        $childcourse = $generator->create_course(['category' => $child->id]);
        $othercourse = $generator->create_course(['category' => $outside->id]);
        $first = $generator->create_user();
        $second = $generator->create_user();
        $teacher = $generator->create_user();
        $generator->enrol_user($first->id, $course->id, 'student');
        $generator->enrol_user($first->id, $childcourse->id, 'student');
        $generator->enrol_user($second->id, $childcourse->id, 'student');
        $generator->enrol_user($teacher->id, $course->id, 'editingteacher');
        foreach ([$course, $childcourse, $othercourse] as $entry) {
            $quiz = $generator->create_module('quiz', ['course' => $entry->id, 'name' => 'Итоговый тест', 'grade' => 100]);
            $item = \grade_item::fetch(['courseid' => $entry->id, 'itemtype' => 'mod', 'itemmodule' => 'quiz',
                'iteminstance' => $quiz->id, 'itemnumber' => 0]);
            $item->gradepass = 60;
            $item->update();
            if ($entry->id === $course->id) {
                $item->update_final_grade($first->id, 80, 'test');
                grade_regrade_final_grades($course->id);
            }
        }
        $resit = $generator->create_module('quiz', ['course' => $childcourse->id, 'name' => 'Итоговый тест. ПЕРЕСДАЧА 1']);
        $questions = $generator->get_plugin_generator('core_question');
        $category = $questions->create_question_category(['contextid' => \context_course::instance($childcourse->id)->id]);
        $question = $questions->create_question('truefalse', null, ['category' => $category->id]);
        quiz_add_quiz_question($question->id, $resit);
        \mod_quiz\quiz_settings::create($resit->id)->get_grade_calculator()->recompute_quiz_sumgrades();
        $quizgenerator = $generator->get_plugin_generator('mod_quiz');
        $this->setUser($second);
        $attempt = $quizgenerator->create_attempt($resit->id, $second->id);
        $DB->update_record('quiz_attempts', (object) [
            'id' => $attempt->id, 'state' => 'finished', 'timefinish' => time(), 'preview' => 0,
        ]);
        $this->setUser($first);
        $preview = $quizgenerator->create_attempt($resit->id, $first->id);
        $DB->update_record('quiz_attempts', (object) [
            'id' => $preview->id, 'state' => 'finished', 'timefinish' => time(), 'preview' => 1,
        ]);
        $this->setAdminUser();
        $this->assertEquals($resit->id, session_report::targets($childcourse->id)[2]->instance);
        $this->assertTrue($DB->record_exists('quiz_attempts', [
            'id' => $attempt->id, 'userid' => $second->id, 'quiz' => $resit->id, 'state' => 'finished', 'preview' => 0,
        ]));
        $direct = session_report::administration(session_report::courses($parent->id, false), '', 0, 50);
        $this->assertSame(1, $direct['enrolled']);
        $this->assertSame(1, $direct['allpassed']);
        $expanded = session_report::administration(session_report::courses($parent->id, true), '', 0, 50);
        $this->assertSame(2, $expanded['courses']);
        $this->assertSame(2, $expanded['enrolled']);
        $this->assertSame(0, $expanded['allpassed']);
        $this->assertSame(3, $expanded['rowcount']);
        $this->assertSame(1, $expanded['resat']);
        $resat = session_report::administration(session_report::courses($parent->id, true), 'resat', 0, 50);
        $this->assertSame(1, $resat['rowcount']);
        $this->assertEquals($second->id, $resat['rows'][0]['user']->id);
        $this->assertSame([2 => 1], $resat['rows'][0]['resits']);

        $this->setUser($first);
        $personal = [];
        foreach (session_report::student() as $row) {
            $personal[$row['course']->id] = $row['state'];
        }
        $this->assertSame('passed', $personal[$course->id]);
        $this->assertSame('notstarted', $personal[$childcourse->id]);
        $this->assertArrayNotHasKey($othercourse->id, $personal);
        $this->expectException(\required_capability_exception::class);
        session_report::administration([$course], '', 0, 50);
    }
}
