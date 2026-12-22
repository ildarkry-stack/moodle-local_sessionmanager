<?php
// This file is part of Moodle - https://moodle.org/.
// Licensed under the GNU General Public License, version 3 or later.

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_sessionmanager\interface_view;
use local_sessionmanager\readiness;
use local_sessionmanager\schedule;

admin_externalpage_setup('local_sessionmanager');
$t = static fn(string $key, mixed $a = null) => get_string($key, schedule::COMPONENT, $a);
$token = required_param('selection', PARAM_ALPHANUM);
$selection = readiness::selection($token);
$back = new moodle_url('/local/sessionmanager/index.php', ['selection' => $token], 'schedule-configuration');
$stage = optional_param('stage', 1, PARAM_INT);
if ($stage !== 0 && !isset(schedule::STAGES[$stage])) {
    $stage = 1;
}
$page = max(0, optional_param('page', 0, PARAM_INT));
$url = new moodle_url('/local/sessionmanager/readiness.php', ['selection' => $token, 'stage' => $stage]);
$PAGE->set_url($url, ['page' => $page]);
$PAGE->set_title($t('readiness_before_dates'));

echo $OUTPUT->header();
echo interface_view::open('readiness', $t('readiness_before_dates'));
echo html_writer::link($back, $t('readiness_continue'), ['class' => 'btn btn-primary mb-3']);
if (!$selection) {
    echo $OUTPUT->notification($t('readiness_selection_expired'), 'warning');
    echo html_writer::end_div() . $OUTPUT->footer();
    return;
}
[$cohortids, $courseids] = $selection['scope'];
$total = count($courseids);
$pagesize = readiness::PAGE_SIZE;
$page = min($page, intdiv(max(0, $total - 1), $pagesize));
$visible = array_slice($courseids, $page * $pagesize, $pagesize);
$courses = $DB->get_records_list('course', 'id', $visible, '', 'id,fullname');
$results = readiness::inspect($cohortids, $visible, $stage, $selection['term'] ?? -1);

echo html_writer::tag('p', $t('readiness_before_note'));
echo html_writer::start_tag('form', ['method' => 'get', 'action' => $url->out_omit_querystring(), 'class' => 'mb-3']);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'selection', 'value' => $token]);
$options = [0 => $t('readiness_all_stages')];
foreach (array_keys(schedule::STAGES) as $number) {
    $options[$number] = $t('stage' . $number);
}
echo html_writer::label($t('readiness_stage'), 'menustage');
echo html_writer::div(html_writer::select($options, 'stage', $stage, false, ['class' => 'form-select w-auto']) .
    html_writer::tag('button', $t('readiness_run'), ['type' => 'submit', 'class' => 'btn btn-secondary']), 'd-flex flex-wrap gap-2');
echo html_writer::end_tag('form');

$table = new html_table();
$table->head = array_map($t, ['course', 'status', 'issue']);
foreach ($results as $courseid => $issue) {
    $name = s($courses[$courseid]->fullname ?? '#' . $courseid);
    if (!$issue) {
        $table->data[] = [$name, html_writer::span($t('readiness_ready'), 'badge bg-success'), '—'];
        continue;
    }
    $detail = s($issue['message']);
    if ($issue['link']) {
        $detail .= html_writer::div(html_writer::link(new moodle_url($issue['link']), $t('readiness_settings')), 'mt-1');
    } else if ($issue['code'] === 'badmatch') {
        $detail .= html_writer::div(html_writer::link($back, $t('readiness_map_manually')), 'mt-1');
    }
    $table->data[] = [$name, html_writer::span($t('readiness_blocked'), 'badge bg-warning text-dark'), $detail];
}
echo html_writer::div(html_writer::table($table), 'table-responsive');
echo $OUTPUT->paging_bar($total, $page, $pagesize, $url);
echo html_writer::end_div() . $OUTPUT->footer();
