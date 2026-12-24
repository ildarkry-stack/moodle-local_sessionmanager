<?php
// This file is part of Moodle - https://moodle.org/.
// Licensed under the GNU General Public License, version 3 or later.

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_sessionmanager\interface_view;
use local_sessionmanager\apply_queue;
use local_sessionmanager\schedule;

admin_externalpage_setup('local_sessionmanager_queue');
require_capability('moodle/site:config', context_system::instance());
$url = new moodle_url('/local/sessionmanager/queue.php');
$history = new moodle_url('/local/sessionmanager/history.php');
$jobid = optional_param('job', 0, PARAM_INT);
$page = max(0, optional_param('page', 0, PARAM_INT));
$t = static fn(string $key, mixed $a = null) => get_string($key, schedule::COMPONENT, $a);
$joburl = new moodle_url($url, $jobid ? ['job' => $jobid] : ['page' => $page]);
$PAGE->set_url($joburl);
if ($jobid && data_submitted() && optional_param('stop', false, PARAM_BOOL)) {
    require_sesskey();
    apply_queue::cancel($jobid);
    redirect($joburl);
}
$job = $jobid ? $DB->get_record(apply_queue::JOB, ['id' => $jobid], '*', MUST_EXIST) : null;
$progress = static fn(stdClass $job) => $t('queue_progress', (object) [
    'completed' => (int) $job->completed, 'total' => (int) $job->total,
]);

echo $OUTPUT->header();
echo interface_view::open('queue', $t('queue_title'));
if ($job) {
    echo html_writer::link($url, $t('queue_title'), ['class' => 'btn btn-secondary mb-3']);
    echo $OUTPUT->heading($t('queue_job_number', (int) $job->id), 3);
    echo html_writer::tag('p', $t('queue_status_' . $job->status) . ' — ' . $progress($job));
    echo html_writer::tag('progress', '', ['max' => max(1, (int)$job->total), 'value' => (int)$job->completed,
        'aria-label' => $t('queue_progress_title'), 'class' => 'w-100 mb-3']);
    if ($job->status === apply_queue::WAITING) {
        echo html_writer::tag('p', $t('queue_waiting_note'));
        echo html_writer::link($joburl, $t('queue_refresh'), ['class' => 'btn btn-secondary me-2']);
        echo html_writer::start_tag('details', ['class' => 'mt-3']);
        echo html_writer::tag('summary', $t('queue_stop'));
        echo html_writer::tag('p', $t('stopnotice'));
        echo $OUTPUT->single_button(new moodle_url($joburl, ['stop' => 1]), $t('confirmstop'), 'post');
        echo html_writer::end_tag('details');
    }
    if ($job->status === apply_queue::FAILED) {
        $course = $DB->get_field('course', 'fullname', ['id' => $job->errorcourse]) ?: '#' . $job->errorcourse;
        echo $OUTPUT->notification(s($course . ' — ' . $job->errormessage), 'error');
        echo html_writer::tag('p', $t('queue_recovery'));
        echo html_writer::link(new moodle_url('/course/view.php', ['id' => $job->errorcourse]), s($course),
            ['class' => 'btn btn-secondary me-2']);
        echo html_writer::link(new moodle_url('/local/sessionmanager/index.php'), $t('queue_repreview'),
            ['class' => 'btn btn-primary']);
    }
    $sql = "SELECT sk.*, c.fullname,
                   (SELECT COUNT(1) FROM {" . schedule::CHANGE . "} ch
                     WHERE ch.batchid = :batchid AND ch.courseid = sk.courseid) AS changes
              FROM {" . apply_queue::SKIP . "} sk
         LEFT JOIN {course} c ON c.id = sk.courseid
             WHERE sk.jobid = :jobid
          ORDER BY sk.id";
    $skips = $DB->get_records_sql($sql, ['batchid' => $job->batchid, 'jobid' => $job->id]);
    if ($skips) {
        echo $OUTPUT->heading($t('queue_skipped_courses', count($skips)), 3);
        $table = new html_table();
        $table->head = [get_string('course'), $t('queue_skip_reason'), $t('queue_skip_parts'), $t('queue_prior_changes')];
        foreach ($skips as $skip) {
            $course = $skip->fullname === null ? '#' . (int) $skip->courseid :
                html_writer::link(new moodle_url('/course/view.php', ['id' => $skip->courseid]), s($skip->fullname));
            $table->data[] = [$course, s($skip->reason), (int) $skip->parts, (int) $skip->changes];
        }
        echo html_writer::div(html_writer::table($table), 'table-responsive');
    }
    if ($job->batchid) {
        echo html_writer::div(html_writer::link(new moodle_url($history, ['batch' => $job->batchid]), $t('queue_changes')), 'mt-3');
    }
} else {
    $count = $DB->count_records(apply_queue::JOB);
    if (!$count) {
        echo $OUTPUT->notification($t('queue_empty'), 'info');
    } else {
        $pagesize = 30;
        $page = min($page, intdiv($count - 1, $pagesize));
        $table = new html_table();
        $table->head = array_map($t, ['queue_job', 'queue_created', 'status', 'queue_progress_title']);
        foreach ($DB->get_records(apply_queue::JOB, null, 'id DESC', '*', $page * $pagesize, $pagesize) as $entry) {
            $table->data[] = [
                html_writer::link(new moodle_url($url, ['job' => $entry->id]), '#' . $entry->id),
                s(userdate($entry->timecreated)),
                $t('queue_status_' . $entry->status),
                $progress($entry),
            ];
        }
        echo html_writer::div(html_writer::table($table), 'table-responsive');
        echo $OUTPUT->paging_bar($count, $page, $pagesize, $url);
    }
}
echo html_writer::end_div() . $OUTPUT->footer();
