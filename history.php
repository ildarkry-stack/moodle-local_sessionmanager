<?php
// This file is part of Moodle - https://moodle.org/.
//
// This program is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License, version 3 or later.
// See LICENSE for details.

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_sessionmanager\interface_view;
use local_sessionmanager\schedule;
use local_sessionmanager\apply_queue;

admin_externalpage_setup('local_sessionmanager');
$id = optional_param('batch', 0, PARAM_INT);
$page = max(0, optional_param('page', 0, PARAM_INT));
$url = new moodle_url('/local/sessionmanager/history.php');
$courseid = optional_param('filtercourse', 0, PARAM_INT);
$cohortid = optional_param('filtercohort', 0, PARAM_INT);
$status = optional_param('status', '', PARAM_ALPHA);
$conditions = [];
$params = [];
foreach (['courseid' => $courseid, 'cohortid' => $cohortid] as $field => $value) {
    if ($value > 0) {
        $conditions[] = "ch.$field = :$field";
        $params[$field] = $value;
    }
}
$sizes = [10 => '10', 20 => '20', 50 => '50', 100 => '100', 1000 => '1000', 0 => get_string('all')];
$pagesize = optional_param('perpage', 20, PARAM_INT);
if (!isset($sizes[$pagesize])) {
    $pagesize = 20;
}
$scope = ['filtercourse' => $courseid, 'filtercohort' => $cohortid, 'perpage' => $pagesize, 'status' => $status];
$listurl = new moodle_url($url, $scope);
$filterurl = new moodle_url($listurl, $id ? ['batch' => $id] : []);
$PAGE->set_url($filterurl, ['page' => $page]);
$t = static fn(string $key, mixed $a = null) => get_string($key, schedule::COMPONENT, $a);
$error = '';
if ($id && data_submitted() && optional_param('rollback', 0, PARAM_BOOL)) {
    require_sesskey();
    try {
        schedule::rollback($id);
        redirect(new moodle_url($url, ['batch' => $id]), $t('rolledback'));
    } catch (moodle_exception $e) {
        $error = $e->getMessage();
    }
}
$batch = $id ? $DB->get_record(schedule::BATCH, ['id' => $id], '*', MUST_EXIST) : null;
$changehead = array_map($t, ['course', 'cohort', 'group', 'quiz', 'previous', 'newwindow']);
$changerows = [];
if ($batch) {
    $zone = new DateTimeZone($batch->timezone);
    $time = static fn(?int $value) => $value === null ? $t('inheriteddate') : schedule::format_time($value, $zone);
    $download = optional_param('download', 0, PARAM_BOOL);
    $where = 'ch.batchid = :batchid';
    $params['batchid'] = $id;
    if ($conditions) {
        $where .= ' AND ' . implode(' AND ', $conditions);
    }
    $count = $DB->count_records_sql('SELECT COUNT(1) FROM {' . schedule::CHANGE . '} ch WHERE ' . $where, $params);
    $page = $pagesize ? min($page, intdiv(max(0, $count - 1), $pagesize)) : 0;
    $sql = 'SELECT ch.*, c.fullname AS coursename, h.name AS cohortname, g.name AS groupname, COALESCE(a.name, q.name) AS quizname
              FROM {' . schedule::CHANGE . '} ch
         LEFT JOIN {course} c ON c.id = ch.courseid
         LEFT JOIN {cohort} h ON h.id = ch.cohortid
         LEFT JOIN {groups} g ON g.id = ch.groupid
         LEFT JOIN {quiz} q ON q.id = ch.quizid
         LEFT JOIN {assign} a ON a.id = ch.assignid
             WHERE ' . $where . ' ORDER BY ch.id';
    if ($download) {
        require_sesskey();
        require_once($CFG->libdir . '/csvlib.class.php');
        $export = new csv_export_writer('semicolon', '"', 'text/csv; charset=UTF-8', true);
        $export->set_filename('sessionmanager-' . $id);
        $export->add_data($changehead);
    }
    $changes = $DB->get_recordset_sql($sql, $params, $download ? 0 : $page * $pagesize, $download ? 0 : $pagesize);
    try {
        foreach ($changes as $change) {
            $row = [
                $change->coursename . ' #' . $change->courseid,
                $change->cohortname . ' #' . $change->cohortid,
                $change->groupname . ' #' . $change->groupid,
                ($change->assignid ? get_string('modulename', 'assign') . ' · ' : '') . $change->quizname . ' #' .
                    ($change->assignid ?: $change->quizid),
                $change->oldopen === null && $change->oldclose === null
                    ? '' : $time($change->oldopen) . ' → ' . $time($change->oldclose),
                $time($change->newopen) . ' → ' . $time($change->newclose),
            ];
            if ($download) {
                $export->add_data($row);
            } else {
                $changerows[] = $row;
            }
        }
    } finally {
        $changes->close();
    }
    if ($download) {
        $export->download_file();
    }
}

echo $OUTPUT->header();
echo interface_view::open('history', $t('history'));
if ($error !== '') {
    echo $OUTPUT->notification(s($error), 'error');
}

$table = new html_table();
$showfilters = static function () use ($url, $id, $courseid, $cohortid, $status, $pagesize, $sizes, $t, $DB): void {
    echo html_writer::start_tag('form', ['method' => 'get', 'action' => $url->out_omit_querystring(), 'class' => 'my-3']);
    if ($id) {
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'batch', 'value' => $id]);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'status', 'value' => $status]);
    }
    foreach ([
        'filtercourse' => ['course', 'courseid', 'course', 'fullname', $courseid],
        'filtercohort' => ['cohort', 'cohortid', 'cohort', 'name', $cohortid],
    ] as $field => [$label, $column, $sourcetable, $name, $selected]) {
        $options = [0 => get_string('all')];
        $sql = 'SELECT DISTINCT ch.' . $column . ' AS id, n.' . $name . ' AS label FROM {' . schedule::CHANGE .
            '} ch LEFT JOIN {' . $sourcetable . '} n ON n.id = ch.' . $column .
            ($id ? ' WHERE ch.batchid = ?' : '') . ' ORDER BY label, id';
        foreach ($DB->get_records_sql($sql, $id ? [$id] : []) as $entry) {
            $options[$entry->id] = s($entry->label . ' #' . $entry->id);
        }
        echo html_writer::label($t($label), 'menu' . $field);
        echo html_writer::select($options, $field, $selected, false, ['class' => 'form-select']);
    }
    if (!$id) {
        echo html_writer::label($t('status'), 'menustatus');
        echo html_writer::select(['' => get_string('all'), 'applied' => $t('applied'), 'rolledback' => $t('rolledback')],
            'status', $status, false, ['class' => 'form-select']);
    }
    echo html_writer::label($t('rowsperpage'), 'menuperpage');
    echo html_writer::select($sizes, 'perpage', $pagesize, false, ['class' => 'form-select']);
    echo html_writer::tag('button', $t('filter'), ['type' => 'submit', 'class' => 'btn btn-secondary mt-2']);
    echo html_writer::link(new moodle_url($url, $id ? ['batch' => $id, 'perpage' => $pagesize] : ['perpage' => $pagesize]),
        get_string('reset'), ['class' => 'btn btn-link mt-2']);
    echo html_writer::end_tag('form');
};
$showfilters();
if ($batch) {
    echo html_writer::div(html_writer::link($listurl, $t('history'), ['class' => 'btn btn-secondary mb-3']));
    echo $OUTPUT->heading($t('batch', $id), 3);
    $zone = new DateTimeZone($batch->timezone);
    $time = static fn(int $value) => s(schedule::format_time($value, $zone));
    echo html_writer::tag('p', s($batch->timezone) . ' — ' . $time($batch->timecreated));
    if ($batch->timerolledback) {
        echo html_writer::tag('p', $t('rolledback') . ' ' . $time($batch->timerolledback));
    }
    $table->head = $changehead;
    $table->data = array_map(static fn(array $row) => array_map('s', $row), $changerows);
    echo html_writer::link(new moodle_url($filterurl, ['download' => 1, 'sesskey' => sesskey()]), $t($conditions ? 'filteredcsv' : 'downloadcsv'), ['class' => 'btn btn-secondary mb-2']);
    echo html_writer::tag('p', $t('matchedchanges', $count));
    if ($pagesize) {
        echo $OUTPUT->paging_bar($count, $page, $pagesize, $filterurl);
    }
    echo $count ? html_writer::div(html_writer::table($table), 'table-responsive') : $OUTPUT->notification($t('nochangesfound'), 'info');
    if ($pagesize) {
        echo $OUTPUT->paging_bar($count, $page, $pagesize, $filterurl);
    }
    $activejob = $DB->get_field(apply_queue::JOB, 'id', ['batchid' => $id, 'status' => apply_queue::WAITING]);
    if ($activejob) {
        echo html_writer::tag('p', $t('queue_rollback_busy'));
        echo html_writer::link(new moodle_url('/local/sessionmanager/queue.php', ['job' => $activejob]), $t('queue_title'));
    } else if (!$batch->timerolledback) {
        echo html_writer::start_tag('details', ['class' => 'mt-3']);
        echo html_writer::tag('summary', $t('rollback'));
        echo html_writer::tag('p', $t('rollbacknote'));
        if ($conditions) {
            echo $OUTPUT->notification($t('entirebatchrollback'), 'warning');
        }
        echo $OUTPUT->single_button(new moodle_url($url, ['batch' => $id, 'rollback' => 1]), $t('confirmrollback', $id), 'post');
        echo html_writer::end_tag('details');
    }
} else {
    $filters = [];
    if ($conditions) {
        $filters[] = 'EXISTS (SELECT 1 FROM {' . schedule::CHANGE . '} ch WHERE ch.batchid = b.id AND ' .
            implode(' AND ', $conditions) . ')';
    }
    if ($status === 'applied' || $status === 'rolledback') {
        $filters[] = $status === 'applied' ? 'b.timerolledback = 0' : 'b.timerolledback > 0';
    }
    $from = ' FROM {' . schedule::BATCH . '} b' . ($filters ? ' WHERE ' . implode(' AND ', $filters) : '');
    $table->head = array_map($t, ['batchnumber', 'applied', 'rolledback']);
    $count = $DB->count_records_sql('SELECT COUNT(1)' . $from, $params);
    $page = $pagesize ? min($page, intdiv(max(0, $count - 1), $pagesize)) : 0;
    foreach ($DB->get_records_sql('SELECT b.*' . $from . ' ORDER BY b.id DESC', $params, $page * $pagesize, $pagesize) as $entry) {
        $zone = new DateTimeZone($entry->timezone);
        $table->data[] = [
            html_writer::link(new moodle_url($listurl, ['batch' => $entry->id]), '#' . $entry->id),
            s(schedule::format_time($entry->timecreated, $zone)),
            $entry->timerolledback ? s(schedule::format_time($entry->timerolledback, $zone)) : '—',
        ];
    }
    echo $count ? html_writer::table($table) : $OUTPUT->notification($t('nohistory'), 'info');
    if ($pagesize) {
        echo $OUTPUT->paging_bar($count, $page, $pagesize, $filterurl);
    }
}
echo html_writer::end_div() . $OUTPUT->footer();
