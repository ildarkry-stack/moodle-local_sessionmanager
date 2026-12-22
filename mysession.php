<?php
// This file is part of Moodle - https://moodle.org/.
// Licensed under the GNU General Public License, version 3 or later.

require_once(__DIR__ . '/../../config.php');

use local_sessionmanager\report_view;
use local_sessionmanager\schedule;
use local_sessionmanager\terms;
use local_sessionmanager\session_report;

require_login(null, false);
if (isguestuser()) {
    throw new moodle_exception('noguest');
}
$t = static fn(string $key) => get_string($key, schedule::COMPONENT);
$PAGE->set_url(new moodle_url('/local/sessionmanager/mysession.php'));
$PAGE->set_context(context_system::instance());
$PAGE->set_pagelayout('standard');
$PAGE->set_title($t('my_session'));
$PAGE->set_heading($t('my_session'));
$all = optional_param('courses', 0, PARAM_BOOL);
$rows = $all ? [] : session_report::student();

echo $OUTPUT->header();
echo $OUTPUT->heading($t('my_session'));
$base = '/local/sessionmanager/mysession.php';
echo html_writer::div(html_writer::link(new moodle_url($base), $t('my_session'),
    ['class' => 'btn ' . (!$all ? 'btn-primary' : 'btn-outline-primary')]) . ' ' .
    html_writer::link(new moodle_url($base, ['courses' => 1]), $t('myterms'),
    ['class' => 'btn ' . ($all ? 'btn-primary' : 'btn-outline-primary')]), 'mb-3');
if ($all) {
    $courses = enrol_get_my_courses('visible', 'fullname ASC');
} else {
    $courses = array_column($rows, 'course');
}
$sections = terms::student($courses);
if (!$sections) {
    echo $OUTPUT->notification($t($all ? 'emptyterms' : 'my_session_empty'), 'info');
    echo $OUTPUT->footer();
    return;
}
if (!$all) {
    $counts = array_count_values(array_column($rows, 'state'));
    $passed = $counts['passed'] ?? 0;
    echo report_view::totals([
        'my_courses_count' => count($rows),
        'my_passed_count' => $passed,
        'my_open_count' => count($rows) - $passed,
        'my_failed_count' => $counts['failed'] ?? 0,
    ]);
    echo html_writer::tag('p', $t('my_session_notes'));

}
$indexed = [];
foreach ($rows as $item) {
    $indexed[$item['course']->id] = $item;
}
$active = terms::period(time());
foreach ($sections as $key => $section) {
    $numbers = array_keys($section['numbers']);
    $label = $key ? terms::label($key) : $t('othercourses');
    if ($key && count($numbers) === 1 && $numbers[0]) {
        $label = get_string('termnumber', schedule::COMPONENT, $numbers[0]) . ' · ' . $label;
    }
    echo '<details class="card p-3 mb-3"' . ($key === $active ? ' open' : '') . '><summary class="h5">' .
        s($label) . ' (' . count($section['courses']) . ')</summary>';
    if ($all) {
        foreach ($section['courses'] as $course) {
            echo html_writer::div(html_writer::link(new moodle_url('/course/view.php', ['id' => $course->id]),
                s($course->fullname)), 'py-2 border-top');
        }
        echo '</details>';
        continue;
    }
    $table = new html_table();
    $table->head = array_map($t, ['course', 'result_status', 'stage1', 'stage2', 'stage3']);
    foreach ($section['courses'] as $entry) {
        $row = $indexed[$entry->id];
        $course = $row['course'];
        $cells = [
            html_writer::link(new moodle_url('/course/view.php', ['id' => $course->id]), s($course->fullname)),
            report_view::status($row['state']),
        ];
        foreach (array_keys(schedule::STAGES) as $stage) {
            if (!isset($row['stages'][$stage])) {
                $cells[] = '—';
                continue;
            }
            $quiz = $row['stages'][$stage];
            $test = html_writer::link(new moodle_url('/mod/quiz/view.php', ['id' => $quiz['cmid']]), s($quiz['name']));
            $dates = get_string('my_window', schedule::COMPONENT, (object) [
                'open' => $quiz['opens'] ? userdate($quiz['opens']) : '—',
                'close' => $quiz['closes'] ? userdate($quiz['closes']) : '—',
            ]);
            $cells[] = $test . html_writer::div(s($dates), 'small text-muted my-1') . report_view::status($quiz['status']);
        }
        $table->data[] = $cells;
    }
    echo html_writer::div(html_writer::table($table), 'table-responsive');
    echo '</details>';
}
echo $OUTPUT->footer();
