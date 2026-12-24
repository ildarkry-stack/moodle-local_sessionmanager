<?php
// This file is part of Moodle - https://moodle.org/.
// Licensed under the GNU General Public License, version 3 or later.

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_sessionmanager\interface_view;
use local_sessionmanager\report_view;
use local_sessionmanager\schedule;
use local_sessionmanager\session_report;

admin_externalpage_setup('local_sessionmanager_statistics');
require_capability('moodle/site:config', context_system::instance());
$url = new moodle_url('/local/sessionmanager/statistics.php');
$t = static fn(string $key, mixed $a = null) => get_string($key, schedule::COMPONENT, $a);
$categoryid = optional_param('categoryid', 0, PARAM_INT);
$children = optional_param('subcategories', false, PARAM_BOOL);
$filter = optional_param('outcome', '', PARAM_ALPHA);
$page = max(0, optional_param('page', 0, PARAM_INT));
$filters = ['' => get_string('all'), 'resat' => $t('report_resat')];
foreach (session_report::STATES as $state) {
    $filters[$state] = $t('result_' . $state);
}
if (!isset($filters[$filter])) {
    $filter = '';
}
$cohortid = max(0, optional_param('cohortid', 0, PARAM_INT));
$search = trim(optional_param('student', '', PARAM_TEXT));
$userid = 0;
$candidates = [];
if ($search !== '') {
    if (preg_match('/^#?([0-9]+)$/D', $search, $matches)) {
        $where = 'id = ?';
        $args = [(int) $matches[1]];
    } else {
        $like = '%' . $DB->sql_like_escape($search) . '%';
        $where = $DB->sql_like($DB->sql_fullname('firstname', 'lastname'), '?', false) . ' OR ' .
            $DB->sql_like($DB->sql_fullname('lastname', 'firstname'), '?', false) . ' OR ' .
            $DB->sql_like('username', '?', false);
        $args = [$like, $like, $like];
    }
    $candidates = $DB->get_records_select('user', "deleted = 0 AND id <> ? AND ($where)",
        array_merge([guest_user()->id], $args), 'lastname, firstname, id',
        'id,firstname,lastname,firstnamephonetic,lastnamephonetic,middlename,alternatename,username', 0, 51);
    if (count($candidates) === 1) {
        $userid = (int) array_key_first($candidates);
    }
}
$params = ['categoryid' => $categoryid, 'subcategories' => (int) $children, 'outcome' => $filter];
$params['cohortid'] = $cohortid;
$params['student'] = $userid ? '#' . $userid : $search;
$reporturl = new moodle_url($url, $params);
$PAGE->set_url($reporturl, ['page' => $page]);
$PAGE->set_title($t('session_statistics'));

echo $OUTPUT->header();
echo interface_view::open('statistics', $t('session_statistics'));
echo html_writer::start_tag('form', ['method' => 'get', 'action' => $url->out_omit_querystring(), 'class' => 'card card-body my-3']);
echo html_writer::label($t('category'), 'menucategoryid');
echo html_writer::select(core_course_category::make_categories_list(), 'categoryid', $categoryid, [0 => $t('pick_report_category')],
    ['class' => 'form-select']);
$attrs = ['name' => 'subcategories', 'value' => 1, 'type' => 'checkbox', 'id' => 'subcategories', 'class' => 'form-check-input'];
echo html_writer::div(html_writer::empty_tag('input', $attrs + ($children ? ['checked' => 'checked'] : [])) . ' ' .
    html_writer::label($t('subcategories'), 'subcategories', false, ['class' => 'form-check-label']), 'form-check my-2');
$cohorts = [0 => get_string('all')];
foreach ($DB->get_records('cohort', null, 'name, id', 'id,name,idnumber') as $cohort) {
    $cohorts[$cohort->id] = s($cohort->name . ' (#' . $cohort->id . ')');
}
echo html_writer::label($t('cohort'), 'menucohortid');
echo html_writer::select($cohorts, 'cohortid', $cohortid, false, ['class' => 'form-select']);
echo html_writer::label($t('studentlookup'), 'student', false, ['class' => 'mt-2']);
echo html_writer::empty_tag('input', [
    'type' => 'search', 'name' => 'student', 'id' => 'student', 'class' => 'form-control',
    'value' => $userid ? '#' . $userid : $search,
]);
if ($userid) {
    echo html_writer::div(s(fullname($candidates[$userid]) . ' (#' . $userid . ')'), 'form-text');
}
echo html_writer::label($t('result_status'), 'menuoutcome');
echo html_writer::select($filters, 'outcome', $filter, false, ['class' => 'form-select']);
echo html_writer::div(html_writer::tag('button', $t('show_statistics'), ['type' => 'submit', 'class' => 'btn btn-primary']), 'mt-3');
echo html_writer::link($url, get_string('reset'), ['class' => 'btn btn-link mt-2 align-self-start']);
echo html_writer::end_tag('form');

if ($search !== '' && !$userid) {
    echo $OUTPUT->notification($t($candidates ? 'pickstudent' : 'studentmissing'), 'info');
    $links = [];
    foreach (array_slice($candidates, 0, 50) as $candidate) {
        $links[] = html_writer::link(new moodle_url($reporturl, ['student' => '#' . $candidate->id]),
            s(fullname($candidate) . ' · ' . $candidate->username . ' (#' . $candidate->id . ')'));
    }
    if ($links) {
        echo html_writer::alist($links);
    }
} else if ($categoryid > 0 || $cohortid || $userid) {
    $courses = session_report::scoped_courses($categoryid, $children, $cohortid, $userid);
    $pagesize = 50;
    $report = session_report::administration($courses, $filter, $page, $pagesize, $cohortid, $userid);
    echo html_writer::tag('p', $t('report_scope_counts', (object) ['covered' => $report['courses'], 'total' => count($courses)]));
    echo report_view::totals([
        'report_students' => $report['enrolled'],
        'report_all_passed' => $report['allpassed'],
        'report_not_all_passed' => $report['enrolled'] - $report['allpassed'],
        'report_failed_students' => $report['failed'],
        'report_resat' => $report['resat'],
    ]);
    echo html_writer::tag('p', $t('report_notes'));
    if ($report['issues']) {
        echo html_writer::start_tag('details', ['class' => 'mb-3']);
        echo html_writer::tag('summary', $t('report_missing_quizzes', count($report['issues'])));
        $items = [];
        foreach ($report['issues'] as $issue) {
            $names = array_map(static fn($stage) => $t('stage' . $stage), $issue['stages']);
            $items[] = s($issue['course']->fullname) . ' — ' . implode(', ', $names);
        }
        echo html_writer::alist($items);
        echo html_writer::end_tag('details');
    }
    if ($report['rows']) {
        $table = new html_table();
        $table->head = array_map($t, ['report_student', 'course', 'result_status', 'stage2', 'stage3']);
        foreach ($report['rows'] as $row) {
            $table->data[] = [
                html_writer::link(new moodle_url($reporturl, ['student' => '#' . $row['user']->id]),
                    s(fullname($row['user']) . ' (#' . $row['user']->id . ')')),
                html_writer::link(new moodle_url('/course/view.php', ['id' => $row['course']->id]), s($row['course']->fullname)),
                report_view::status($row['state']),
                $row['resits'][2] ?? '—',
                $row['resits'][3] ?? '—',
            ];
        }
        echo html_writer::div(html_writer::table($table), 'table-responsive');
    } else {
        echo $OUTPUT->notification($t('report_empty'), 'info');
    }
    echo $OUTPUT->paging_bar($report['rowcount'], $page, $pagesize, $reporturl);
}
echo html_writer::end_div() . $OUTPUT->footer();
