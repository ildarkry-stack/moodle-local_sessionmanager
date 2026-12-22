<?php
// This file is part of Moodle - https://moodle.org/.
// Licensed under the GNU General Public License, version 3 or later.

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_sessionmanager\interface_view;
use local_sessionmanager\cohort_picker;

use local_sessionmanager\schedule;
use local_sessionmanager\terms;

admin_externalpage_setup('local_sessionmanager');
require_capability('moodle/site:config', context_system::instance());
$id = optional_param('id', 0, PARAM_INT);
$q = optional_param('q', '', PARAM_TEXT);
$page = optional_param('page', 0, PARAM_INT);
$base = '/local/sessionmanager/terms.php';
$url = new moodle_url($base, ['id' => $id]);
$PAGE->set_url($url);
$PAGE->requires->js(new moodle_url('/local/sessionmanager/js/terms.js'));
$t = static fn($key, $arg = null) => get_string($key, schedule::COMPONENT, $arg);
$options = [0 => $t('termunset')];
$options += terms::options();
$active = terms::period(time());
if (!$id && data_submitted()) {
    require_sesskey();
    $autumn = required_param('autumn', PARAM_RAW_TRIMMED);
    $spring = required_param('spring', PARAM_RAW_TRIMMED);
    if (!terms::valid($autumn, $spring)) {
        throw new moodle_exception('perioderror', schedule::COMPONENT);
    }
    schedule::with_write_lock(static function () use ($autumn, $spring) {
        set_config('boundaries', "$autumn,$spring", schedule::COMPONENT);
    });
    redirect($url, get_string('changessaved'));
}
if ($id) {
    $group = $DB->get_record('cohort', ['id' => $id], '*', MUST_EXIST);
}
if ($id && data_submitted()) {
    require_sesskey();
    $start = required_param('start', PARAM_INT);
    $anchor = required_param('anchor', PARAM_INT);
    $revision = required_param('revision', PARAM_INT);
    $moves = optional_param_array('move', [], PARAM_INT);
    $recalc = optional_param('recalc', 0, PARAM_BOOL);
    $reset = optional_param_array('resetauto', [], PARAM_INT);
    if ($start < 1 || $start > 99 || !isset($options[$anchor]) || !optional_param('complete', false, PARAM_BOOL)) {
        throw new moodle_exception('perioderror', schedule::COMPONENT);
    }
    $ids = [$id];
    schedule::with_write_lock(static function () use (
        $id, $ids, $revision, $moves, $start, $anchor, $options, $recalc, $reset
    ) {
        $states = terms::load($ids);
        $old = $states[$id] ?? terms::EMPTYDATA;
        if ($old['revision'] !== $revision) {
            throw new moodle_exception('stale', schedule::COMPONENT);
        }
        $instances = schedule::instances([$id]);
        $data = $old;
        $data['start'] = $start;
        $data['anchor'] = $anchor;
        foreach ($instances as $instance) {
            $cid = (int)$instance->courseid;
            $value = $moves[$cid] ?? null;
            if (!isset($options[$value])) {
                throw new moodle_exception('stale', schedule::COMPONENT);
            }
            if (isset($reset[$cid])) {
                unset($data['manual'][$cid], $data['courses'][$cid]);
            } else if ($value !== ($old['courses'][$cid] ?? 0)) {
                $data['manual'][$cid] = true;
                $data['courses'][$cid] = $value;
            } else if ($recalc && empty($data['manual'][$cid])) {
                unset($data['courses'][$cid]);
            }
        }
        $data = terms::fill($data, $instances);
        if ($data !== $old) {
            terms::save($id, $data);
        }
    });
    redirect($url, get_string('changessaved'), null, \core\output\notification::NOTIFY_SUCCESS);
}
echo $OUTPUT->header();
echo interface_view::open('terms', $t('termboard'));
if (!$id) {
    [$groups, $count, $page] = cohort_picker::search($q, $page);
    [$autumn, $spring] = terms::boundaries();
    echo '<form method="post" class="lsm-box lsm-calendar"><input type="hidden" name="sesskey" value="' . sesskey() . '">';
    echo $OUTPUT->heading($t('globalperiods') . ' · ' . terms::label($active), 4);
    echo html_writer::tag('p', $t('periodhelp'));
    foreach (['autumn' => $autumn, 'spring' => $spring] as $field => $value) {
        echo '<label>' . $t($field) . ' <input required class="form-control" name="' . $field .
            '" value="' . s($value) . '" maxlength="5"></label>';
    }
    echo '<div><button class="btn btn-primary">' . get_string('savechanges') . '</button></div></form>';
    echo '<form method="get" class="my-3 d-flex gap-2"><input class="form-control" name="q" value="' . s($q) .
        '" aria-label="' . s($t('cohortsearch')) . '" placeholder="' . s($t('cohortsearch')) . '">' .
        '<button class="btn btn-primary">' . get_string('search') . '</button></form>';
    $groupids = array_keys($groups);
    $counts = terms::overview(schedule::instances($groupids), terms::load($groupids), $active);
    $table = new html_table();
    $table->head = [$t('cohort'), terms::label($active), $t('termunset'), $t('totalcourses')];
    foreach ($groups as $g) {
        $countrow = $counts[$g->id] ?? ['active' => 0, 'missing' => 0, 'total' => 0];
        $link = new moodle_url($base, ['id' => $g->id]);
        $table->data[] = [
            html_writer::link($link, s(cohort_picker::label($g))),
            $countrow['active'],
            $countrow['missing'] ? html_writer::link($link, (string)$countrow['missing'],
                ['class' => 'badge bg-warning text-dark']) : '0',
            $countrow['total'],
        ];
    }
    echo $groups ? html_writer::div(html_writer::table($table), 'table-responsive') :
        $OUTPUT->notification($t('cohortnomatches'), 'info');
    echo $OUTPUT->paging_bar($count, $page, cohort_picker::PAGE_SIZE, new moodle_url($base, ['q' => $q]));
} else {
    $state = terms::load([$id])[$id] ?? terms::EMPTYDATA;
    echo html_writer::link(new moodle_url($base), $t('selectcohorts'), ['class' => 'btn btn-secondary mb-3']);
    echo $OUTPUT->heading(s(cohort_picker::label($group)) . ' · ' . $options[$active], 3);
    echo '<form method="post" action="' . $url->out() . '"><input type="hidden" name="sesskey" value="' . sesskey() .
        '"><input type="hidden" name="revision" value="' . $state['revision'] . '">';
    echo '<div class="border rounded p-3 mb-3"><label>' . $t('startnumber') .
        '<input type="number" class="form-control" min="1" max="99" name="start" value="' . $state['start'] . '"></label> ';
    echo html_writer::label($t('startperiod'), 'menuanchor') . ' ' .
        html_writer::select([0 => $t('firstperiod')] + $options, 'anchor', $state['anchor'], false);
    echo '<br>';
    echo '<label><input type="checkbox" name="recalc" value="1"> ' . $t('termrecalc') . '</label></div>';
    $dates = [];
    foreach (schedule::instances([$id]) as $instance) {
        $dates[$instance->courseid] ??= $instance->timecreated;
    }
    $courses = $dates ? $DB->get_records_list('course', 'id', array_keys($dates), 'fullname', 'id,fullname') : [];
    $columns = [0 => [], $active => []];
    $columns[$active - 1] = [];
    $columns[$active + 1] = [];
    foreach ($courses as $course) {
        $columns[$state['courses'][$course->id] ?? 0][] = $course;
    }
    krsort($columns);
    // Keep active, assigned and recent periods handy. Full history remains available on request.
    $allperiods = optional_param('allperiods', false, PARAM_BOOL);
    $choices = $allperiods ? $options : array_intersect_key($options, $columns + array_flip(range($active - 12, $active + 2)));
    echo html_writer::link(new moodle_url($base, ['id' => $id, 'allperiods' => (int)!$allperiods]),
        $t($allperiods ? 'recentperiods' : 'allperiods'), ['class' => 'btn btn-secondary mb-2']);

    echo '<input id="termsearch" class="form-control mb-3" type="search" aria-label="' . s($t('find_courses')) .
        '" placeholder="' . s($t('find_courses')) . '"><div class="row">';
    foreach ($columns as $n => $list) {
        $style = $n && $active === $n ? 'border-primary' : '';
        echo '<div class="col-12 col-lg-6 mb-3"><section data-sem="' . $n . '" class="border rounded p-3 h-100 ' .
            $style . '"><h4>' . terms::label($n) . ' · <span>' . count($list) . '</span></h4>';
        foreach ($list as $course) {
            $cid = $course->id;
            echo '<div class="card p-2 mb-2" draggable="true" data-subject><strong>' . s($course->fullname) .
                '</strong><small>#' . $cid . ' · ' . userdate($dates[$cid], '%d.%m.%Y', core_date::get_server_timezone()) .
                '</small>' . html_writer::select($choices, "move[$cid]", $n, false, ['aria-label' => $course->fullname]);
            if (!empty($state['manual'][$cid])) {
                echo '<label><input type="checkbox" name="resetauto[' . $cid . ']" value="1"> ' . $t('termreset') . '</label>';
            }
            echo '</div>';
        }
        echo '</section></div>';
    }
    echo '</div><input type="hidden" name="complete" value="1"><button class="btn btn-primary mb-3">' .
        get_string('savechanges') . '</button></form>';
    echo $OUTPUT->heading($t('termhistory'), 4);
    foreach ($DB->get_records(terms::TABLE, ['cohortid' => $id], 'id DESC', '*', 0, 10) as $row) {
        $snapshot = terms::upgrade(json_decode($row->payload, true));
        echo '<details><summary>#' . $row->id . ' · ' . userdate($row->timecreated) . '</summary>';
        foreach ($snapshot['courses'] as $cid => $n) {
            echo html_writer::div(s($courses[$cid]->fullname ?? "#$cid") . ' · ' . terms::label($n));
        }
        echo '</details>';
    }
}
echo html_writer::end_div() . $OUTPUT->footer();
