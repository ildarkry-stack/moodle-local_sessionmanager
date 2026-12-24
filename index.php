<?php
// This file is part of Moodle - https://moodle.org/.
//
// This program is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License, version 3 or later.
// See LICENSE for details.

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_sessionmanager\interface_view;
use local_sessionmanager\coverage;
use local_sessionmanager\schedule;
use local_sessionmanager\apply_queue;
use local_sessionmanager\readiness;
use local_sessionmanager\cohort_preset;
use local_sessionmanager\cohort_picker;
use local_sessionmanager\csv_import;
use local_sessionmanager\terms;
use local_sessionmanager\form\schedule_form;

admin_externalpage_setup('local_sessionmanager');
$PAGE->requires->js(new moodle_url('/local/sessionmanager/js/cohort_picker.js'));
$PAGE->requires->js(new moodle_url('/local/sessionmanager/js/single_picker.js'));
$url = new moodle_url('/local/sessionmanager/index.php');
$t = static fn(string $key, mixed $a = null) => get_string($key, schedule::COMPONENT, $a);
$action = optional_param('action', '', PARAM_ALPHA);
$cohortids = optional_param_array('cohorts', [], PARAM_INT);
$courseids = optional_param_array('courses', [], PARAM_INT);
$cohortids = array_values(array_unique($cohortids));
$courseids = array_values(array_unique($courseids));
if ($action === 'preview') {
    $groupslist = optional_param('cohortslist', '', PARAM_SEQUENCE);
    $courseslist = optional_param('courseslist', '', PARAM_SEQUENCE);
    if ($groupslist !== '') {
        $cohortids = array_values(array_unique(array_map('intval', explode(',', $groupslist))));
    }
    if ($courseslist !== '') {
        $courseids = array_values(array_unique(array_map('intval', explode(',', $courseslist))));
    }
}
$rows = [];
$error = '';
$zones = core_date::get_list_of_timezones();
unset($zones[99]);
$sitezone = core_date::get_server_timezone();
$zones[$sitezone] ??= $sitezone;
$zoneid = optional_param('zone', $sitezone, PARAM_RAW_TRIMMED);
$zone = new DateTimeZone(isset($zones[$zoneid]) ? $zoneid : $sitezone);
$term = optional_param('term', 0, PARAM_INT);
$termoptions = [0 => $t('termcurrent') . ' · ' . terms::label(terms::period(time())), -1 => $t('termall')];
$termoptions += terms::options();
if (!isset($termoptions[$term])) {
    throw new moodle_exception('termerror', schedule::COMPONENT);
}
$mapping = [];
$entered = [];
$focusstage = optional_param('focusstage', 1, PARAM_INT);
$enabled = [isset(schedule::STAGES[$focusstage]) ? $focusstage : 1];
$restore = [];
$issues = [];
$categoryid = optional_param('categoryid', 0, PARAM_INT);
$subcategories = optional_param('subcategories', 0, PARAM_BOOL);
$review = optional_param('review', 0, PARAM_BOOL);
$page = max(0, optional_param('page', 0, PARAM_INT));
$presetid = optional_param('presetid', 0, PARAM_INT);
$activepreset = max(0, optional_param('activepreset', 0, PARAM_INT));
$shared = optional_param('shared', (int)(bool)$activepreset, PARAM_BOOL);
$reviewkey = optional_param('reviewkey', '', PARAM_ALPHANUM);
$editname = null;
$deleteid = 0;
$presetname = '';
$notice = '';
$success = '';
$query = optional_param('cohortquery', '', PARAM_TEXT);
$grouppage = max(0, optional_param('grouppage', 0, PARAM_INT));
$selectiontoken = optional_param('selection', '', PARAM_ALPHANUM);
$selection = readiness::selection($selectiontoken);
if ($selection && !$action && !$review) {
    [$cohortids, $courseids, $categoryid, $subcategories, $activepreset] = $selection['scope'];
    $term = $selection['term'] ?? 0;
    $shared = $selection['shared'] ?? (bool)$activepreset;
}

if ($action && data_submitted()) {
    require_sesskey();
    try {
        $presetop = optional_param('presetop', '', PARAM_ALPHA);
        if (in_array($action, ['courses', 'cohorts', 'preview', 'importdates', 'copydates'], true) &&
                !optional_param('formcomplete', 0, PARAM_BOOL)) {
            throw new moodle_exception('truncatedform', schedule::COMPONENT);
        }
        if ($action === 'cohorts' && in_array($presetop, ['save', 'import'], true)) {
            $presetname = optional_param($presetop === 'import' ? 'importpresetname' : 'presetname', '', PARAM_TEXT);
            $ids = $presetop === 'import' ? csv_import::cohorts(csv_import::uploaded('presetfile')) : $cohortids;
            $newid = cohort_preset::create($presetname, $ids);
            unset($SESSION->local_sessionmanager_preview);
            redirect(new moodle_url($url, [
                'term' => $term, 'presetid' => $newid, 'categoryid' => $categoryid, 'subcategories' => (int) $subcategories,
            ]), $t('presetsaved'));
        }
        if ($action === 'cohorts' && $presetop === 'update') {
            $editname = optional_param('editname', '', PARAM_TEXT);
            cohort_preset::update($activepreset, $editname, $cohortids);
            unset($SESSION->local_sessionmanager_preview);
            redirect(new moodle_url($url, [
                'presetid' => $activepreset, 'term' => $term, 'categoryid' => $categoryid, 'subcategories' => (int) $subcategories,
            ]), $t('presetupdated'));
        }
        if ($action === 'cohorts' && $presetop === 'delete') {
            cohort_preset::delete($presetid);
            unset($SESSION->local_sessionmanager_preview);
            redirect(new moodle_url($url, [
                'term' => $term, 'categoryid' => $categoryid, 'subcategories' => (int) $subcategories,
            ]), $t('presetdeleted'));
        }
        if ($action === 'cohorts' && $presetop === 'confirmdelete') {
            cohort_preset::load($presetid);
            $deleteid = $presetid;
        }
        if ($action === 'cohorts' && $presetop === 'load') {
            [$cohortids, $missing] = cohort_preset::load($presetid);
            $activepreset = $presetid;
            $shared = true;
            $notice = $missing ? $t('presetremoved', $missing) : '';
            unset($SESSION->local_sessionmanager_preview);
        }
        if ($action === 'cohorts' && optional_param('cohortop', '', PARAM_ALPHA) === 'addpage') {
            $query = optional_param('visiblequery', '', PARAM_TEXT);
            $grouppage = optional_param('visiblepage', 0, PARAM_INT);
            [$visible] = cohort_picker::search($query, $grouppage);
            $cohortids = array_values(array_unique(array_merge($cohortids, array_map('intval', array_keys($visible)))));
        }
        if ($action === 'copydates') {
            $source = required_param('sourcebatch', PARAM_INT);
            $offset = required_param('offsetdays', PARAM_INT);
            $batch = $DB->get_record(schedule::BATCH, ['id' => $source, 'timerolledback' => 0]);
            if (!$batch || !$cohortids || !$courseids || $DB->record_exists_select(apply_queue::JOB,
                    'batchid = ? AND status <> ?', [$source, apply_queue::COMPLETE])) {
                throw new moodle_exception('badtemplate', schedule::COMPONENT);
            }
            $zone = new DateTimeZone($batch->timezone);
            $changes = $DB->get_records(schedule::CHANGE, ['batchid' => $source], 'id',
                'id,cohortid,stage,newopen,newclose');
            $restore = coverage::shift($changes, $cohortids, $offset, $zone);
            $shared = false;
            unset($SESSION->local_sessionmanager_preview);
            $success = $t('copiedtemplate', $source);
        }
        if ($action === 'importdates') {
            if (!$cohortids || !$courseids) {
                throw new moodle_exception('noplans', schedule::COMPONENT);
            }
            if (!isset($zones[$zoneid])) {
                throw new moodle_exception('badzone', schedule::COMPONENT);
            }
            $restore = csv_import::windows(csv_import::uploaded('datesfile'), $cohortids, (bool) $shared, $zone);
            unset($SESSION->local_sessionmanager_preview);
            $success = $t('importdatesready');
        }
        if ($action === 'apply') {
            $saved = $SESSION->local_sessionmanager_preview ?? null;
            $token = required_param('token', PARAM_ALPHANUM);
            if (!$saved || !hash_equals($saved['token'], $token)) {
                throw new moodle_exception('stale', schedule::COMPONENT);
            }
            unset($SESSION->local_sessionmanager_preview);
            [$cohortids, $courseids, $mapping] = $saved['spec'];
            [$categoryid, $subcategories, $activepreset] = ($saved['scope'] ?? []) + [0, false, 0];
            $shared = $saved['shared'] ?? (bool)$activepreset;
            $zone = new DateTimeZone($saved['timezone']);
            $restore = $saved['spec'][3];
            $jobid = apply_queue::enqueue($saved['spec'], $saved['rows'], $saved['timezone']);
            redirect(new moodle_url('/local/sessionmanager/queue.php', ['job' => $jobid]), $t('queue_submitted'));
        }
        if ($action === 'preview') {
            unset($SESSION->local_sessionmanager_preview);
            $windows = [];
            $enabled = array_filter(array_keys(schedule::STAGES), static fn($stage) =>
                optional_param('enable_' . $stage, 0, PARAM_BOOL));
            if (!$enabled) {
                throw new moodle_exception('nostages', schedule::COMPONENT);
            }
            if (!isset($zones[$zoneid])) {
                throw new moodle_exception('badzone', schedule::COMPONENT);
            }
            $packed = optional_param('quizchoices', '', PARAM_RAW);
            $choices = $packed === '' ? $_POST : json_decode($packed, true);
            if (!is_array($choices)) {
                throw new moodle_exception('incompletechoices', schedule::COMPONENT);
            }
            $datetargets = schedule_form::date_targets($cohortids, (bool) $shared);
            foreach ($enabled as $stage) {
                $mapping['idnumbers'][$stage] = optional_param('target_' . $stage, '', PARAM_TEXT);
                foreach ($courseids as $courseid) {
                    $field = "quiz_{$courseid}_{$stage}";
                    if (!isset($choices[$field]) || !is_string($choices[$field]) || !preg_match('/^-?[0-9]+$/D', $choices[$field])) {
                        throw new moodle_exception('incompletechoices', schedule::COMPONENT);
                    }
                    $mapping[$courseid][$stage] = (int) $choices[$field];
                }
                foreach ($datetargets as $cohortid) {
                    foreach (['open', 'close'] as $field) {
                        $entered["{$field}_{$cohortid}_{$stage}"] = required_param_array("{$field}_{$cohortid}_{$stage}", PARAM_INT);
                    }
                    $windows[$cohortid][$stage] = [
                        schedule_form::submitted_time("open_{$cohortid}_{$stage}", $zone),
                        schedule_form::submitted_time("close_{$cohortid}_{$stage}", $zone),
                    ];
                }
            }
            $windows = schedule_form::expand_windows($windows, $cohortids, (bool) $shared);
            $mapping['term'] = $term;
            $spec = [$cohortids, $courseids, $mapping, $windows];
            try {
                $rows = schedule::plan(...$spec);
            } catch (moodle_exception $e) {
                $issues = schedule::course_issues(...$spec);
                throw $e;
            }
            $token = bin2hex(random_bytes(24));
            $SESSION->local_sessionmanager_preview = [
                'token' => $token, 'spec' => $spec, 'rows' => $rows, 'timezone' => $zone->getName(),
                'shared' => $shared, 'scope' => [$categoryid, $subcategories, $activepreset],
            ];
            redirect(new moodle_url($url, ['review' => 1, 'reviewkey' => hash('sha256', $token)]));
        }
    } catch (moodle_exception $e) {
        $error = $e->getMessage();
    }
}

if (!$action && !$review && $presetid > 0) {
    try {
        [$cohortids, $missing] = cohort_preset::load($presetid);
        $activepreset = $presetid;
        $shared = true;
        $notice = $missing ? $t('presetremoved', $missing) : '';
    } catch (moodle_exception $e) {
        $error = $e->getMessage();
    }
}

if ($review) {
    $saved = $SESSION->local_sessionmanager_preview ?? null;
    if (!$saved || !hash_equals(hash('sha256', $saved['token']), $reviewkey)) {
        redirect($url, $t('stale'), null, \core\output\notification::NOTIFY_WARNING);
    }
    [$cohortids, $courseids, $mapping, $windows] = $saved['spec'];
    [$categoryid, $subcategories, $activepreset] = ($saved['scope'] ?? []) + [0, false, 0];
    $shared = $saved['shared'] ?? (bool)$activepreset;
    $zone = new DateTimeZone($saved['timezone']);
    $rows = $saved['rows'];
    $token = $saved['token'];
    $restore = $windows;
}

$categories = [0 => get_string('all')] + core_course_category::make_categories_list('', 0, ' / ');
$scope = [];
if ($categoryid && !isset($categories[$categoryid])) {
    // A deleted category must not silently expand the selection to every course.
    $scope = [-1];
    $notice = $t('stale');
} else if ($categoryid) {
    $category = core_course_category::get($categoryid, MUST_EXIST, true);
    $scope = [$categoryid];
    if ($subcategories) {
        $scope = array_merge($scope, array_map('intval', $category->get_all_children_ids()));
    }
}
$cohorts = $cohortids ? $DB->get_records_list('cohort', 'id', $cohortids, 'name, id', 'id,name,idnumber') : [];
$cohortids = array_values(array_intersect($cohortids, array_keys($cohorts)));
[$cohortresults, $cohortcount, $grouppage] = cohort_picker::search($query, $grouppage);
$term = $mapping['term'] ?? $term;
$alllinks = schedule::instances($cohortids);
$states = terms::load($cohortids);
$instances = terms::filter($alllinks, $term, $states);
$unassigned = [];
foreach ($alllinks as $link) {
    if (empty($states[$link->customint1]['courses'][$link->courseid])) {
        $unassigned[$link->customint1][$link->courseid] = true;
    }
}
$courselinks = [];
foreach ($instances as $instance) {
    $courselinks[$instance->courseid][$instance->customint1] = $cohorts[$instance->customint1]->name .
        (isset($instance->semester) ? ' · ' . terms::label($instance->semester) : '');
}
$courses = $courselinks ? $DB->get_records_list('course', 'id', array_keys($courselinks), 'fullname, id', 'id,fullname,category') : [];
if ($scope) {
    $courses = array_filter($courses, static fn($course) => in_array((int) $course->category, $scope, true));
}
$courseids = array_values(array_intersect($courseids, array_keys($courses)));
if ($courseids && !$review && $action === 'courses' && data_submitted()) {
    $selectiontoken = bin2hex(random_bytes(24));
    $selection = [
        'shared' => $shared, 'term' => $term, 'token' => $selectiontoken, 'scope' => [$cohortids, $courseids, $categoryid, $subcategories, $activepreset],
    ];
    $SESSION->local_sessionmanager_readiness = $selection;
}

$startform = static function (string $step) use ($url, $term, $categoryid, $subcategories, $activepreset, $shared): void {
    $attributes = ['method' => 'post', 'action' => $url->out_omit_querystring()];
    if ($step === 'cohorts' || $step === 'importdates') {
        $attributes['enctype'] = 'multipart/form-data';
    }
    echo html_writer::start_tag('form', $attributes);
    foreach (['action' => $step, 'sesskey' => sesskey()] as $name => $value) {
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
    }
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'activepreset', 'value' => $activepreset]);
    if (in_array($step, ['importdates', 'apply'], true)) {
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'shared', 'value' => (int)$shared]);
    }
    if ($step !== 'cohorts') {
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'term', 'value' => $term]);
        foreach (['categoryid' => $categoryid, 'subcategories' => (int) $subcategories] as $name => $value) {
            echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
        }
    }
};
$carry = static function (string $name, array $ids): void {
    foreach ($ids as $id) {
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name . '[]', 'value' => $id]);
    }
};
$check = static function (string $name, int $id, string $label, bool $checked, array $metadata = []): void {
    $attrs = ['name' => $name . '[]', 'value' => $id, 'type' => 'checkbox', 'class' => 'form-check-input',
        'id' => $name . '-' . $id];
    if ($checked) {
        $attrs['checked'] = 'checked';
    }
    echo html_writer::div(html_writer::empty_tag('input', $attrs + $metadata) .
        html_writer::label(s($label), $attrs['id'], false, ['class' => 'form-check-label']), 'form-check');
};
$endform = static function (string $label): void {
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'formcomplete', 'value' => 1]);
    echo html_writer::tag('button', $label, ['type' => 'submit', 'class' => 'btn btn-primary my-3']);
    echo html_writer::end_tag('form');
};
$singlepicker = static function (
    string $name,
    string $title,
    string $placeholder,
    array $options,
    int $selected,
    string $emptyoption = ''
) use ($t): string {
    $selectid = 'menu' . $name;
    $inputid = 'sessionmanager-input-' . $name;
    $resultsid = 'sessionmanager-results-' . $name;
    $label = html_writer::label($title, $selectid, false, ['class' => 'fw-bold', 'data-picker-label' => '']);
    $select = html_writer::select($options, $name, $selected, $emptyoption === '' ? false : [0 => $emptyoption],
        ['class' => 'form-select', 'data-picker-select' => '']);
    $input = html_writer::empty_tag('input', [
        'id' => $inputid, 'type' => 'search', 'class' => 'form-control d-none', 'placeholder' => $placeholder,
        'autocomplete' => 'off', 'aria-controls' => $resultsid, 'data-picker-input' => '',
    ]);
    $list = html_writer::tag('ul', '', [
        'class' => 'list-group overflow-auto mb-2', 'style' => 'max-height: 18rem', 'data-picker-options' => '',
        'aria-label' => $title,
    ]);
    $status = html_writer::tag('p', '', ['class' => 'mb-2', 'data-picker-status' => '', 'role' => 'status']);
    $more = html_writer::tag('button', $t('pickermore'), [
        'class' => 'btn btn-link d-none', 'type' => 'button', 'data-picker-more' => '',
    ]);
    $results = html_writer::div($list . $status . $more, 'd-none mt-1', ['id' => $resultsid, 'data-picker-results' => '']);
    return html_writer::div($label . $select . $input . $results, '', [
        'data-single-picker' => '', 'data-empty-text' => $t('pickernomatches'),
        'data-placeholder-option' => $emptyoption === '' ? '' : '0',
    ]);
};
$multiplepicker = static function (string $kind, string $label, string $placeholder, string $more, string $value = '') use (
    $t, $OUTPUT
): void {
    $inputid = 'sessionmanager-' . $kind . '-input';
    $resultsid = 'sessionmanager-' . $kind . '-results';
    echo html_writer::start_div('border rounded p-3 my-3 d-none', ['data-cohort-interactive' => '']);
    if ($kind === 'course') {
        echo $OUTPUT->heading($t('chosen_courses'), 4);
        echo html_writer::div(
            html_writer::tag('button', $t('select_all_courses'), [
                'class' => 'btn btn-outline-secondary btn-sm', 'type' => 'button', 'data-picker-select-all' => '',
            ]) . html_writer::tag('button', $t('clear_courses'), [
                'class' => 'btn btn-outline-secondary btn-sm', 'type' => 'button', 'data-picker-clear' => '',
            ]),
            'd-flex flex-wrap gap-2 mb-2'
        );
    } else {
        echo html_writer::tag('h4', $t('cohortselection'), ['class' => 'visually-hidden sr-only']);
    }
    echo html_writer::tag('ul', '', [
        'class' => 'list-unstyled overflow-auto mb-2', 'style' => 'max-height: 12rem', 'data-cohort-chosen' => '',
    ]);
    echo html_writer::label($label, $inputid, false, ['class' => 'fw-bold']);
    echo html_writer::empty_tag('input', [
        'id' => $inputid, 'type' => 'search', 'class' => 'form-control', 'placeholder' => $placeholder,
        'value' => $value, 'maxlength' => 255, 'autocomplete' => 'off',
        'aria-controls' => $resultsid, 'data-cohort-input' => '',
    ]);
    echo html_writer::start_div('d-none mt-1', ['id' => $resultsid, 'data-cohort-results' => '']);
    echo html_writer::tag('ul', '', [
        'class' => 'list-group overflow-auto mb-2', 'style' => 'max-height: 18rem', 'data-cohort-options' => '',
        'aria-label' => $label,
    ]);
    echo html_writer::tag('p', '', ['class' => 'mb-2', 'data-cohort-status' => '', 'role' => 'status']);
    echo html_writer::tag('button', $more, [
        'type' => 'button', 'class' => 'btn btn-link d-none', 'data-cohort-more' => '',
    ]);
    echo html_writer::end_div();
    echo html_writer::end_div();
};

echo $OUTPUT->header();
echo interface_view::open('index', $t('pluginname'));
if ($error !== '') {
    echo $OUTPUT->notification(s($error), 'error');
}
if ($notice !== '') {
    echo $OUTPUT->notification(s($notice), 'warning');
}
if ($success !== '') {
    echo $OUTPUT->notification($success, 'success');
}
if ($issues) {
    echo $OUTPUT->heading($t('readiness'), 3);
    $issuesreport = new html_table();
    $issuesreport->head = [$t('course'), $t('issue')];
    foreach ($issues as $courseid => $issue) {
        $courseurl = new moodle_url('/course/view.php', ['id' => $courseid]);
        $coursename = s($courses[$courseid]->fullname ?? '#' . $courseid);
        $issuesreport->data[] = [html_writer::link($courseurl, $coursename), s($issue)];
    }
    echo html_writer::table($issuesreport);
}
if ($rows) {
    echo $OUTPUT->heading($t('preview'), 3);
    $summary = schedule::summary($rows);
    echo \local_sessionmanager\report_view::totals($summary);
    if ($term === -1) {
        echo $OUTPUT->notification($t('allwarning'), 'warning');
    }
    if ($courseids) {
        echo html_writer::link('#schedule-configuration', $t('editwindows'), ['class' => 'btn btn-secondary mb-2']);
    }
    echo html_writer::tag('p', s($t('timezone') . ' — ' . $zone->getName()));
    $table = new html_table();
    $headings = ['changeaction', 'course', 'cohort', 'group', 'quiz', 'baseclose', 'previous'];
    if (!$shared) {
        $headings[] = 'newwindow';
    }
    $headings[] = 'personal';
    $table->head = array_map($t, $headings);
    $pagesize = 30;
    $page = min($page, intdiv(count($rows) - 1, $pagesize));
    echo html_writer::tag('p', $t('previewtotal', count($rows)));
    $window = static fn(int $open, int $close) => schedule::format_time($open, $zone) . ' → ' . schedule::format_time($close, $zone);
    if ($shared && $restore) {
        echo $OUTPUT->heading($t('sharedwindow'), 4);
        foreach (reset($restore) as $stage => [$open, $close]) {
            echo html_writer::tag('p', $t('stage' . $stage) . ' — ' . s($window($open, $close)));
        }
    }
    foreach (array_slice($rows, $page * $pagesize, $pagesize) as $row) {
        $cells = [
            $t(schedule::operation($row)),
            s($row['course']) . (isset($row['semester']) ? ' · ' . terms::label($row["semester"]) : ''),
            s($cohorts[$row['cohortid']]->name ?? '#' . $row['cohortid']),
            s($row['group']) . ' (#' . $row['groupid'] . ', ' . $t('members', $row['members']) . ')',
            s($row['quiz']) . ' — ' . $t('stage' . $row['stage']),
            s(schedule::format_time($row['baseclose'], $zone)),
            $row['overrideid'] ? s($window($row['oldopen'] ?? $row['baseopen'], $row['oldclose'] ?? $row['baseclose'])) : '—',
        ];
        if (!$shared) {
            $cells[] = s($window($row['open'], $row['close']));
        }
        $cells[] = $row['personal'];
        $table->data[] = $cells;
    }
    echo html_writer::div(html_writer::table($table), 'table-responsive');
    echo $OUTPUT->paging_bar(count($rows), $page, $pagesize, new moodle_url($url, ['review' => 1, 'reviewkey' => hash('sha256', $token)]));
    echo html_writer::tag('p', $t('previewnote'));
    echo html_writer::tag('p', $t('queue_preview_note'));
    if ($summary['newrows'] + $summary['updatedrows'] > 0) {
        $startform('apply');
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'token', 'value' => $token]);
        $endform($t('queue_submit'));
    } else {
        echo $OUTPUT->notification($t('nothingtodo'), 'info');
    }
}

$presets = cohort_preset::options();
if ($deleteid && isset($presets[$deleteid])) {
    $deleteurl = new moodle_url($url, [
        'action' => 'cohorts', 'presetop' => 'delete', 'presetid' => $deleteid, 'formcomplete' => 1,
        'term' => $term, 'categoryid' => $categoryid, 'subcategories' => (int) $subcategories,
    ]);
    $confirm = new single_button($deleteurl, get_string('delete'), 'post');
    echo $OUTPUT->confirm($t('presetconfirmdelete', s($presets[$deleteid])), $confirm, $url);
    echo $OUTPUT->footer();
    exit;
}
$startform('cohorts');
echo html_writer::start_div('lsm-box');
echo $OUTPUT->heading($t('filterheading'), 3);
echo html_writer::start_div('lsm-filters');
echo html_writer::div(html_writer::label($t('termfilter'), 'menuterm') . ' ' .
    html_writer::select($termoptions, 'term', $term, false, ['class' => 'form-select']), 'lsm-field');
$scopeattrs = ['name' => 'subcategories', 'value' => 1, 'type' => 'checkbox', 'id' => 'subcategories'];
if ($subcategories) {
    $scopeattrs['checked'] = 'checked';
}
echo html_writer::div(
    $singlepicker('categoryid', $t('category'), $t('findcategory'), $categories, $categoryid) .
    html_writer::div(html_writer::empty_tag('input', $scopeattrs + ['class' => 'form-check-input']) . ' ' .
        html_writer::label($t('subcategories'), 'subcategories', false, ['class' => 'form-check-label']), 'form-check mt-2'),
    'lsm-field'
);
echo html_writer::end_div() . html_writer::end_div();
echo html_writer::start_div('lsm-box');
echo $OUTPUT->heading($t('selectcohorts'), 3);
if ($presets) {
    echo html_writer::div(
        $singlepicker('presetid', $t('savedpresets'), $t('findpreset'), array_map('s', $presets), $presetid ?: $activepreset,
            $t('selectpreset')) .
        html_writer::tag('button', $t('loadpreset'), [
            'type' => 'submit', 'name' => 'presetop', 'value' => 'load', 'class' => 'btn btn-secondary mt-2',
        ]) . ' ' . html_writer::tag('button', $t('presetdelete'), [
            'type' => 'submit', 'name' => 'presetop', 'value' => 'confirmdelete', 'class' => 'btn btn-outline-danger mt-2',
        ]),
        'lsm-preset'
    );
}
echo html_writer::start_div('', [
    'data-sessionmanager-multiple' => '',
    'data-field' => 'cohorts[]',
    'data-endpoint' => (new moodle_url('/local/sessionmanager/cohort_search.php'))->out(false),
    'data-loading-text' => $t('cohortloading'),
    'data-error-text' => $t('cohortlookuperror'),
    'data-empty-text' => $t('cohortnomatches'),
    'data-added-text' => $t('cohortadded'),
    'data-add-text' => $t('cohortadd'),
    'data-remove-text' => $t('cohortremove'),
]);
echo html_writer::start_div('', ['data-cohort-fallback' => '']);
echo $OUTPUT->heading($t('selectedcohorts', count($cohortids)), 4);
if ($cohorts) {
    echo html_writer::start_div('', ['data-cohort-initial' => '']);
    foreach ($cohorts as $cohort) {
        $check('cohorts', (int) $cohort->id, cohort_picker::label($cohort), true);
    }
    echo html_writer::end_div();
} else {
    echo html_writer::tag('p', $t('noselectedcohorts'));
}
echo html_writer::label($t('cohortsearch'), 'cohortquery', false, ['class' => 'mt-3']);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'visiblequery', 'value' => $query]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'visiblepage', 'value' => $grouppage]);
echo html_writer::div(
    html_writer::empty_tag('input', [
        'name' => 'cohortquery', 'id' => 'cohortquery', 'type' => 'search', 'value' => $query,
        'class' => 'form-control w-auto', 'placeholder' => $t('cohortsearchhint'),
    ]) .
    html_writer::tag('button', $t('searchcohorts'), [
        'type' => 'submit', 'name' => 'grouppage', 'value' => 0, 'class' => 'btn btn-secondary',
    ]),
    'd-flex flex-wrap gap-2 mb-2'
);
if ($cohortresults) {
    $available = array_diff_key($cohortresults, $cohorts);
    if ($available) {
        foreach ($available as $cohort) {
            $check('cohorts', (int) $cohort->id, cohort_picker::label($cohort), false);
        }
        echo html_writer::div(html_writer::tag('button', $t('addmarked'), [
            'type' => 'submit', 'name' => 'grouppage', 'value' => $grouppage, 'class' => 'btn btn-secondary',
        ]) . html_writer::tag('button', $t('addpage'), [
            'type' => 'submit', 'name' => 'cohortop', 'value' => 'addpage', 'class' => 'btn btn-outline-secondary',
        ]), 'd-flex flex-wrap gap-2 mt-2');
    } else {
        echo html_writer::tag('p', $t('cohortpagealready'));
    }
    $pages = (int) ceil($cohortcount / cohort_picker::PAGE_SIZE);
    if ($pages > 1) {
        $pagination = ['type' => 'submit', 'name' => 'grouppage', 'class' => 'btn btn-outline-secondary'];
        $buttons = $grouppage > 0 ? html_writer::tag('button', $t('previousgroups'),
            $pagination + ['value' => $grouppage - 1]) : '';
        $buttons .= html_writer::span($t('cohortpage', (object) ['page' => $grouppage + 1, 'pages' => $pages]));
        if ($grouppage + 1 < $pages) {
            $buttons .= html_writer::tag('button', $t('nextgroups'), $pagination + ['value' => $grouppage + 1]);
        }
        echo html_writer::div($buttons, 'd-flex align-items-center gap-2 mt-2');
    }
} else {
    echo html_writer::tag('p', $t('cohortnomatches'));
}
echo html_writer::end_div();
$multiplepicker('cohort', $t('cohortsearch'), $t('cohortsearchtype'), $t('cohortmore'), $query);
echo html_writer::end_div();
if (isset($presets[$activepreset])) {
    echo html_writer::start_div('border rounded p-3 my-3');
    echo html_writer::tag('strong', $t('presetedit', s($presets[$activepreset])));
    echo html_writer::div($t('presetedithelp'), 'mb-2');
    echo html_writer::label($t('presetname'), 'editname');
    echo html_writer::div(html_writer::empty_tag('input', [
        'type' => 'text', 'name' => 'editname', 'id' => 'editname', 'value' => $editname ?? $presets[$activepreset],
        'maxlength' => cohort_preset::NAME_LENGTH, 'class' => 'form-control w-auto',
    ]) . html_writer::tag('button', $t('presetupdate'), [
        'type' => 'submit', 'name' => 'presetop', 'value' => 'update', 'class' => 'btn btn-primary',
    ]), 'd-flex flex-wrap gap-2');
    echo html_writer::end_div();
}
$importerror = $error !== '' && optional_param('presetop', '', PARAM_ALPHA) === 'import';
echo html_writer::start_div('lsm-tools');
echo html_writer::start_tag('details', ['class' => 'mt-3'] + ($presetname !== '' && !$importerror ? ['open' => 'open'] : []));
echo html_writer::tag('summary', $t('savepreset'));
echo html_writer::label($t('presetname'), 'presetname', false, ['class' => 'mt-2']);
echo html_writer::div(
    html_writer::empty_tag('input', [
        'type' => 'text', 'name' => 'presetname', 'id' => 'presetname', 'value' => $importerror ? '' : $presetname,
        'maxlength' => cohort_preset::NAME_LENGTH, 'class' => 'form-control w-auto',
    ]) .
    html_writer::tag('button', $t('savepreset'), [
        'type' => 'submit', 'name' => 'presetop', 'value' => 'save', 'class' => 'btn btn-secondary',
    ]),
    'd-flex flex-wrap gap-2'
);
echo html_writer::end_tag('details');
echo html_writer::start_tag('details', ['class' => 'mt-3'] + ($importerror ? ['open' => 'open'] : []));
echo html_writer::tag('summary', $t('importpreset'));
echo html_writer::tag('p', $t('importpresethelp'));
echo html_writer::link(new moodle_url('/local/sessionmanager/examples/cohorts.csv'), $t('csvsample'));
echo html_writer::div(html_writer::label($t('presetname'), 'importpresetname') .
    html_writer::empty_tag('input', [
        'type' => 'text', 'name' => 'importpresetname', 'id' => 'importpresetname', 'value' => $importerror ? $presetname : '',
        'maxlength' => cohort_preset::NAME_LENGTH, 'class' => 'form-control w-auto',
    ]), 'mb-2');
echo html_writer::div(html_writer::label($t('importpreset'), 'presetfile') .
    html_writer::empty_tag('input', [
        'type' => 'file', 'name' => 'presetfile', 'id' => 'presetfile', 'accept' => '.csv,text/csv', 'class' => 'form-control w-auto',
    ]), 'mb-2');
echo html_writer::tag('button', $t('importpreset'), [
    'type' => 'submit', 'name' => 'presetop', 'value' => 'import', 'class' => 'btn btn-secondary',
]);
echo html_writer::end_tag('details');
echo html_writer::end_div() . html_writer::end_div();
$endform($t('findcourses'));

if ($cohortids) {
    echo $OUTPUT->heading($t('selectcourses') . ' · ' . $termoptions[$term], 3);
    if ($term === -1) {
        echo $OUTPUT->notification($t('allwarning'), 'warning');
    } else if ($unassigned) {
        echo html_writer::start_tag('details', ['class' => 'my-2']);
        echo html_writer::tag('summary', $t('unassignedcount', array_sum(array_map('count', $unassigned))));
        echo html_writer::tag('p', $t('unassignedhelp'));
        foreach ($unassigned as $gid => $links) {
            echo html_writer::div(html_writer::link(new moodle_url('/local/sessionmanager/terms.php', ['id' => $gid]),
                s($cohorts[$gid]->name) . ' (' . count($links) . ')'));
        }
        echo html_writer::end_tag('details');
    }
    $targetids = $courseids ?: array_keys($courses);
    $covered = [];
    foreach ($targetids as $cid) {
        $covered += $courselinks[$cid];
    }
    $missinggroups = array_diff($cohortids, array_keys($covered));
    if ($missinggroups) {
        echo $OUTPUT->notification($t('termempty', s(implode(', ', array_map(
            static fn($id) => $cohorts[$id]->name, $missinggroups)))), 'warning');
    }
    if (!$courses) {
        echo $OUTPUT->notification($t('nocourses'), 'warning');
    } else {
        $startform('courses');
        $carry('cohorts', $cohortids);
        echo html_writer::start_div('', [
            'data-sessionmanager-multiple' => '', 'data-field' => 'courses[]',
            'data-loading-text' => $t('course_loading'), 'data-error-text' => $t('course_search_error'),
            'data-empty-text' => $t('course_no_matches'), 'data-added-text' => $t('course_added'),
            'data-add-text' => $t('cohortadd'), 'data-remove-text' => $t('cohortremove'),
        ]);
        echo html_writer::start_div('', ['data-cohort-fallback' => '']);
        echo html_writer::start_div('', ['data-cohort-initial' => '']);
        $defaultall = !$courseids && $action !== 'courses';
        foreach ($courses as $course) {
            $detail = '(#' . $course->id . ') — ' . implode(', ', $courselinks[$course->id]);
            $label = $course->fullname . ' ' . $detail;
            $check('courses', (int) $course->id, $label, $defaultall || in_array((int) $course->id, $courseids, true), [
                'data-option-name' => $course->fullname, 'data-option-detail' => $detail,
            ]);
        }
        echo html_writer::end_div();
        echo html_writer::end_div();
        $multiplepicker('course', $t('find_courses'), $t('course_search_hint'), $t('more_courses'));
        echo html_writer::end_div();
        echo html_writer::div(html_writer::label($t('datemode'), 'menushared') . ' ' .
            html_writer::select([0 => $t('pergroup'), 1 => $t('sharedgroups')], 'shared', (int)$shared, false,
                ['class' => 'form-select']), 'lsm-box mt-3');
        $endform($t('configure'));
    }
}

if ($courseids && $cohortids && empty($missinggroups)) {
    echo html_writer::tag('div', '', ['id' => 'schedule-configuration']);
    if ($selection && !$review && (!$action || $action === 'courses')) {
        echo html_writer::link(
            new moodle_url('/local/sessionmanager/readiness.php', ['selection' => $selectiontoken]),
            $t('readiness_before_dates'), ['class' => 'btn btn-outline-primary my-2']
        );
    }
    echo html_writer::start_tag('details', ['class' => 'my-3'] + ($action === 'copydates' ? ['open' => 'open'] : []));
    echo html_writer::tag('summary', $t('copytemplate'));
    echo html_writer::tag('p', $t('templatehelp'));
    echo html_writer::link(new moodle_url('/local/sessionmanager/history.php'), $t('history'),
        ['target' => '_blank', 'rel' => 'noopener']);
    $startform('copydates');
    $carry('cohorts', $cohortids);
    $carry('courses', $courseids);
    echo html_writer::start_div('lsm-filters mt-2');
    foreach (['sourcebatch' => [1, null], 'offsetdays' => [-3660, 3660]] as $field => [$min, $max]) {
        echo html_writer::div(html_writer::label($t($field), $field) . html_writer::empty_tag('input', [
            'name' => $field, 'id' => $field, 'type' => 'number', 'class' => 'form-control',
            'min' => $min, 'max' => $max, 'required' => 'required', 'value' => $action === 'copydates' ?
                optional_param($field, 0, PARAM_INT) : '',
        ]));
    }
    echo html_writer::end_div();
    $endform($t('filltemplate'));
    echo html_writer::end_tag('details');
    echo html_writer::start_tag('details', ['class' => 'my-3'] + ($action === 'importdates' ? ['open' => 'open'] : []));
    echo html_writer::tag('summary', $t('importdates'));
    echo html_writer::tag('p', $t($shared ? 'importsetdateshelp' : 'importcohortdateshelp'));
    echo html_writer::link(new moodle_url('/local/sessionmanager/examples/' . ($shared ? 'set-dates.csv' : 'cohort-dates.csv')),
        $t('csvsample'));
    $startform('importdates');
    $carry('cohorts', $cohortids);
    $carry('courses', $courseids);
    echo html_writer::label($t('timezone'), 'menuimportzone');
    echo html_writer::select(array_map('s', $zones), 'zone', $zone->getName(), false, ['class' => 'form-select w-auto',
        'id' => 'menuimportzone']);
    echo html_writer::label($t('importdates'), 'datesfile');
    echo html_writer::empty_tag('input', [
        'type' => 'file', 'name' => 'datesfile', 'id' => 'datesfile', 'accept' => '.csv,text/csv',
        'required' => 'required', 'class' => 'form-control w-auto',
    ]);
    $endform($t('importdates'));
    echo html_writer::end_tag('details');
    $selectedcourses = array_intersect_key($courses, array_flip($courseids));
    $selectedcohorts = array_intersect_key($cohorts, array_flip($cohortids));
    $quizzes = [];
    foreach ($courseids as $courseid) {
        $quizzes[$courseid] = schedule::activities($courseid);
    }
    $form = new schedule_form($url, [
        'categoryid' => $categoryid, 'subcategories' => $subcategories, 'zones' => $zones,
        'activepreset' => $activepreset, 'shared' => $shared,
        'term' => $term, 'courses' => $selectedcourses, 'cohorts' => $selectedcohorts, 'quizzes' => $quizzes,
    ]);
    if ($restore) {
        $enabled = array_keys(reset($restore));
        $formwindows = $shared ? [0 => reset($restore)] : $restore;
        foreach ($formwindows as $cohortid => $stages) {
            foreach ($stages as $stage => [$open, $close]) {
                $entered["open_{$cohortid}_{$stage}"] = strtotime(substr(schedule::format_time($open, $zone), 0, 16) . ' UTC');
                $entered["close_{$cohortid}_{$stage}"] = strtotime(substr(schedule::format_time($close, $zone), 0, 16) . ' UTC');
            }
        }
    }
    $defaults = ['zone' => $zone->getName()] + $entered;
    $tomorrow = new DateTimeImmutable('tomorrow', $zone);
    foreach (schedule::STAGE_IDNUMBERS as $stage => $idnumber) {
        $defaults['enable_' . $stage] = (int) in_array($stage, $enabled, true);
        $defaults['target_' . $stage] = $mapping['idnumbers'][$stage] ?? $idnumber;
        foreach (schedule_form::date_targets(array_keys($selectedcohorts), (bool) $shared) as $cohortid) {
            $defaults["open_{$cohortid}_{$stage}"] ??= strtotime($tomorrow->format('Y-m-d') . ' 00:00 UTC');
            $defaults["close_{$cohortid}_{$stage}"] ??= strtotime($tomorrow->format('Y-m-d') . ' 23:59 UTC');
        }
        foreach ($courseids as $courseid) {
            $defaults["quiz_{$courseid}_{$stage}"] = $mapping[$courseid][$stage] ?? 0;
        }
    }
    echo $OUTPUT->heading($t('configure'), 3);
    echo html_writer::tag('p', $shared ? $t('shareddatehelp') : $t('datehelp'));
    $form->set_data($defaults);
    $form->display();
}
echo html_writer::end_div() . $OUTPUT->footer();
