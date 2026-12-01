<?php
// This file is part of Moodle - https://moodle.org/.
//
// This program is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License, version 3 or later.
// See LICENSE for details.

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_sessionmanager\schedule;
use local_sessionmanager\cohort_preset;
use local_sessionmanager\form\schedule_form;

admin_externalpage_setup('local_sessionmanager');
$url = new moodle_url('/local/sessionmanager/index.php');
$logurl = new moodle_url('/local/sessionmanager/history.php');
$t = static fn(string $key, mixed $a = null) => get_string($key, schedule::COMPONENT, $a);
$action = optional_param('action', '', PARAM_ALPHA);
$cohortids = optional_param_array('cohorts', [], PARAM_INT);
$courseids = optional_param_array('courses', [], PARAM_INT);
$cohortids = array_values(array_unique($cohortids));
$courseids = array_values(array_unique($courseids));
$rows = [];
$error = '';
$zones = core_date::get_list_of_timezones();
unset($zones[99]);
$sitezone = core_date::get_server_timezone();
$zones[$sitezone] ??= $sitezone;
$zoneid = optional_param('zone', $sitezone, PARAM_RAW_TRIMMED);
$zone = new DateTimeZone(isset($zones[$zoneid]) ? $zoneid : $sitezone);
$mapping = [];
$entered = [];
$enabled = [1];
$restore = [];
$issues = [];
$categoryid = optional_param('categoryid', 0, PARAM_INT);
$subcategories = optional_param('subcategories', 0, PARAM_BOOL);
$review = optional_param('review', 0, PARAM_BOOL);
$page = max(0, optional_param('page', 0, PARAM_INT));
$presetid = optional_param('presetid', 0, PARAM_INT);
$activepreset = max(0, optional_param('activepreset', 0, PARAM_INT));
$presetname = '';
$notice = '';

if ($action && data_submitted()) {
    require_sesskey();
    try {
        if ($action === 'cohorts' && optional_param('presetop', '', PARAM_ALPHA) === 'save') {
            $presetname = optional_param('presetname', '', PARAM_TEXT);
            $newid = cohort_preset::create($presetname, $cohortids);
            unset($SESSION->local_sessionmanager_preview);
            redirect(new moodle_url($url, [
                'presetid' => $newid, 'categoryid' => $categoryid, 'subcategories' => (int) $subcategories,
            ]), $t('presetsaved'));
        }
        if ($action === 'cohorts' && optional_param('presetop', '', PARAM_ALPHA) === 'load') {
            [$cohortids, $missing] = cohort_preset::load($presetid);
            $activepreset = $presetid;
            $notice = $missing ? $t('presetremoved', $missing) : '';
            unset($SESSION->local_sessionmanager_preview);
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
            $zone = new DateTimeZone($saved['timezone']);
            $restore = $saved['spec'][3];
            $batch = schedule::apply($saved['spec'], $saved['rows'], $saved['timezone']);
            if ($batch) {
                redirect(new moodle_url($logurl, ['batch' => $batch]), $t('applied'));
            }
            redirect($url, $t('nochanges'));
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
            $datetargets = schedule_form::date_targets($cohortids, (bool) $activepreset);
            foreach ($enabled as $stage) {
                $mapping['idnumbers'][$stage] = optional_param('target_' . $stage, '', PARAM_TEXT);
                foreach ($courseids as $courseid) {
                    $mapping[$courseid][$stage] = required_param("quiz_{$courseid}_{$stage}", PARAM_INT);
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
            $windows = schedule_form::expand_windows($windows, $cohortids, (bool) $activepreset);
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
                'scope' => [$categoryid, $subcategories, $activepreset],
            ];
            redirect(new moodle_url($url, ['review' => 1]));
        }
    } catch (moodle_exception $e) {
        $error = $e->getMessage();
    }
}

if (!$action && !$review && $presetid > 0) {
    try {
        [$cohortids, $missing] = cohort_preset::load($presetid);
        $activepreset = $presetid;
        $notice = $missing ? $t('presetremoved', $missing) : '';
    } catch (moodle_exception $e) {
        $error = $e->getMessage();
    }
}

if ($review && ($saved = $SESSION->local_sessionmanager_preview ?? null)) {
    [$cohortids, $courseids, $mapping, $windows] = $saved['spec'];
    [$categoryid, $subcategories, $activepreset] = ($saved['scope'] ?? []) + [0, false, 0];
    $zone = new DateTimeZone($saved['timezone']);
    $rows = $saved['rows'];
    $token = $saved['token'];
    $restore = $windows;
}

$categories = [0 => get_string('all')] + core_course_category::make_categories_list('', 0, ' / ');
$scope = [];
if (isset($categories[$categoryid]) && $categoryid) {
    $category = core_course_category::get($categoryid, MUST_EXIST, true);
    $scope = [$categoryid];
    if ($subcategories) {
        $scope = array_merge($scope, array_map('intval', $category->get_all_children_ids()));
    }
}
$cohorts = $DB->get_records('cohort', null, 'name, id', 'id,name,idnumber');
$cohortids = array_values(array_intersect($cohortids, array_keys($cohorts)));
$instances = schedule::instances($cohortids);
$courselinks = [];
foreach ($instances as $instance) {
    $courselinks[$instance->courseid][$instance->customint1] = $cohorts[$instance->customint1]->name;
}
$courses = $courselinks ? $DB->get_records_list('course', 'id', array_keys($courselinks), 'fullname, id', 'id,fullname,category') : [];
if ($scope) {
    $courses = array_filter($courses, static fn($course) => in_array((int) $course->category, $scope, true));
}
$courseids = array_values(array_intersect($courseids, array_keys($courses)));

$startform = static function (string $step) use ($url, $categoryid, $subcategories, $activepreset): void {
    echo html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out_omit_querystring()]);
    foreach (['action' => $step, 'sesskey' => sesskey()] as $name => $value) {
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
    }
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'activepreset', 'value' => $activepreset]);
    if ($step !== 'cohorts') {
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
$check = static function (string $name, int $id, string $label, bool $checked): void {
    $attrs = ['name' => $name . '[]', 'value' => $id, 'type' => 'checkbox', 'class' => 'form-check-input',
        'id' => $name . '-' . $id];
    if ($checked) {
        $attrs['checked'] = 'checked';
    }
    echo html_writer::div(html_writer::empty_tag('input', $attrs) .
        html_writer::label(s($label), $attrs['id'], false, ['class' => 'form-check-label']), 'form-check');
};
$endform = static function (string $label): void {
    echo html_writer::tag('button', $label, ['type' => 'submit', 'class' => 'btn btn-primary my-3']);
    echo html_writer::end_tag('form');
};

echo $OUTPUT->header();
echo $OUTPUT->heading($t('pluginname'));
echo html_writer::link($logurl, $t('history'));
if ($error !== '') {
    echo $OUTPUT->notification(s($error), 'error');
}
if ($notice !== '') {
    echo $OUTPUT->notification(s($notice), 'warning');
}
if ($issues) {
    echo $OUTPUT->heading($t('readiness'), 3);
    $issuesreport = new html_table();
    $issuesreport->head = [$t('course'), $t('issue')];
    foreach ($issues as $courseid => $issue) {
        $issuesreport->data[] = [s($courses[$courseid]->fullname ?? '#' . $courseid), s($issue)];
    }
    echo html_writer::table($issuesreport);
}
if ($rows) {
    echo $OUTPUT->heading($t('preview'), 3);
    echo html_writer::tag('p', s($t('timezone') . ' — ' . $zone->getName()));
    $table = new html_table();
    $headings = ['course', 'cohort', 'group', 'quiz', 'baseclose', 'previous'];
    if (!$activepreset) {
        $headings[] = 'newwindow';
    }
    $headings[] = 'personal';
    $table->head = array_map($t, $headings);
    $pagesize = 30;
    $page = min($page, intdiv(count($rows) - 1, $pagesize));
    echo html_writer::tag('p', $t('previewtotal', count($rows)));
    $window = static fn(int $open, int $close) => schedule::format_time($open, $zone) . ' → ' . schedule::format_time($close, $zone);
    if ($activepreset && $restore) {
        echo $OUTPUT->heading($t('sharedwindow'), 4);
        foreach (reset($restore) as $stage => [$open, $close]) {
            echo html_writer::tag('p', $t('stage' . $stage) . ' — ' . s($window($open, $close)));
        }
    }
    foreach (array_slice($rows, $page * $pagesize, $pagesize) as $row) {
        $cells = [
            s($row['course']),
            s($cohorts[$row['cohortid']]->name ?? '#' . $row['cohortid']),
            s($row['group']) . ' (#' . $row['groupid'] . ', ' . $t('members', $row['members']) . ')',
            s($row['quiz']) . ' — ' . $t('stage' . $row['stage']),
            s(schedule::format_time($row['baseclose'], $zone)),
            $row['oldopen'] === null ? '—' : s($window($row['oldopen'], $row['oldclose'])),
        ];
        if (!$activepreset) {
            $cells[] = s($window($row['open'], $row['close']));
        }
        $cells[] = $row['personal'];
        $table->data[] = $cells;
    }
    echo html_writer::div(html_writer::table($table), 'table-responsive');
    echo $OUTPUT->paging_bar(count($rows), $page, $pagesize, new moodle_url($url, ['review' => 1]));
    echo html_writer::tag('p', $t('previewnote'));
    $startform('apply');
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'token', 'value' => $token]);
    $endform($t('apply'));
}

$startform('cohorts');
$scopeattrs = ['name' => 'subcategories', 'value' => 1, 'type' => 'checkbox', 'id' => 'subcategories'];
if ($subcategories) {
    $scopeattrs['checked'] = 'checked';
}
echo html_writer::div(
    html_writer::div(html_writer::label($t('category'), 'menucategoryid'), 'col-md-4 col-form-label') .
    html_writer::div(
        html_writer::select($categories, 'categoryid', $categoryid, false, ['class' => 'form-select w-auto']) .
        html_writer::div(html_writer::empty_tag('input', $scopeattrs + ['class' => 'form-check-input']) . ' ' .
            html_writer::label($t('subcategories'), 'subcategories', false, ['class' => 'form-check-label']), 'form-check mt-2'),
        'col-md-8'
    ),
    'row my-4'
);
echo $OUTPUT->heading($t('selectcohorts'), 3);
$presets = cohort_preset::options();
if ($presets) {
    echo html_writer::label($t('savedpresets'), 'menupresetid');
    echo html_writer::div(
        html_writer::select(array_map('s', $presets), 'presetid', $presetid ?: $activepreset, [0 => $t('selectpreset')],
            ['class' => 'form-select w-auto']) .
        html_writer::tag('button', $t('loadpreset'), [
            'type' => 'submit', 'name' => 'presetop', 'value' => 'load', 'class' => 'btn btn-secondary',
        ]),
        'd-flex flex-wrap gap-2 mb-3'
    );
}
foreach ($cohorts as $cohort) {
    $label = $cohort->name . ' (#' . $cohort->id . ($cohort->idnumber ? ', ' . $cohort->idnumber : '') . ')';
    $check('cohorts', (int) $cohort->id, $label, in_array((int) $cohort->id, $cohortids, true));
}
echo html_writer::start_tag('details', ['class' => 'mt-3'] + ($presetname !== '' ? ['open' => 'open'] : []));
echo html_writer::tag('summary', $t('savepreset'));
echo html_writer::label($t('presetname'), 'presetname', false, ['class' => 'mt-2']);
echo html_writer::div(
    html_writer::empty_tag('input', [
        'type' => 'text', 'name' => 'presetname', 'id' => 'presetname', 'value' => $presetname,
        'maxlength' => cohort_preset::NAME_LENGTH, 'class' => 'form-control w-auto',
    ]) .
    html_writer::tag('button', $t('savepreset'), [
        'type' => 'submit', 'name' => 'presetop', 'value' => 'save', 'class' => 'btn btn-secondary',
    ]),
    'd-flex flex-wrap gap-2'
);
echo html_writer::end_tag('details');
$endform($t('findcourses'));

if ($cohortids) {
    echo $OUTPUT->heading($t('selectcourses'), 3);
    if (!$courses) {
        echo $OUTPUT->notification($t('nocourses'), 'warning');
    } else {
        $startform('courses');
        $carry('cohorts', $cohortids);
        foreach ($courses as $course) {
            $label = $course->fullname . ' (#' . $course->id . ') — ' . implode(', ', $courselinks[$course->id]);
            $check('courses', (int) $course->id, $label, !$courseids || in_array((int) $course->id, $courseids, true));
        }
        $endform($t('configure'));
    }
}

if ($courseids) {
    $selectedcourses = array_intersect_key($courses, array_flip($courseids));
    $selectedcohorts = array_intersect_key($cohorts, array_flip($cohortids));
    $quizzes = [];
    foreach ($courseids as $courseid) {
        $quizzes[$courseid] = schedule::quizzes($courseid);
    }
    $form = new schedule_form($url, [
        'categoryid' => $categoryid, 'subcategories' => $subcategories, 'zones' => $zones,
        'activepreset' => $activepreset,
        'courses' => $selectedcourses, 'cohorts' => $selectedcohorts, 'quizzes' => $quizzes,
    ]);
    if ($restore) {
        $enabled = array_keys(reset($restore));
        $formwindows = $activepreset ? [0 => reset($restore)] : $restore;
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
        foreach (schedule_form::date_targets(array_keys($selectedcohorts), (bool) $activepreset) as $cohortid) {
            $defaults["open_{$cohortid}_{$stage}"] ??= strtotime($tomorrow->format('Y-m-d') . ' 00:00 UTC');
            $defaults["close_{$cohortid}_{$stage}"] ??= strtotime($tomorrow->format('Y-m-d') . ' 23:59 UTC');
        }
        foreach ($courseids as $courseid) {
            $defaults["quiz_{$courseid}_{$stage}"] = $mapping[$courseid][$stage] ?? 0;
        }
    }
    echo $OUTPUT->heading($t('configure'), 3);
    echo html_writer::tag('p', $activepreset ? $t('shareddatehelp') : $t('datehelp'));
    $form->set_data($defaults);
    $form->display();
}
echo $OUTPUT->footer();
