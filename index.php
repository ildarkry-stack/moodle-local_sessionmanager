<?php
// This file is part of Moodle - https://moodle.org/.
//
// This program is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License, version 3 or later.
// See LICENSE for details.

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_sessionmanager\schedule;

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
$issues = [];
$categoryid = optional_param('categoryid', 0, PARAM_INT);
$subcategories = optional_param('subcategories', 0, PARAM_BOOL);
$review = optional_param('review', 0, PARAM_BOOL);
$page = max(0, optional_param('page', 0, PARAM_INT));

if ($action && data_submitted()) {
    require_sesskey();
    try {
        if ($action === 'apply') {
            $saved = $SESSION->local_sessionmanager_preview ?? null;
            $token = required_param('token', PARAM_ALPHANUM);
            if (!$saved || !hash_equals($saved['token'], $token)) {
                throw new moodle_exception('stale', schedule::COMPONENT);
            }
            unset($SESSION->local_sessionmanager_preview);
            [$cohortids, $courseids, $mapping] = $saved['spec'];
            [$categoryid, $subcategories] = $saved['scope'] ?? [0, false];
            $zone = new DateTimeZone($saved['timezone']);
            foreach ($saved['spec'][3] as $cohortid => $stages) {
                foreach ($stages as $stage => [$open, $close]) {
                    $entered["open_{$cohortid}_{$stage}"] = substr(schedule::format_time($open, $zone), 0, 16);
                    $entered["close_{$cohortid}_{$stage}"] = substr(schedule::format_time($close, $zone), 0, 16);
                }
            }
            $batch = schedule::apply($saved['spec'], $saved['rows'], $saved['timezone']);
            if ($batch) {
                redirect(new moodle_url($logurl, ['batch' => $batch]), $t('applied'));
            }
            redirect($url, $t('nochanges'));
        }
        if ($action === 'preview') {
            unset($SESSION->local_sessionmanager_preview);
            $windows = [];
            foreach ($courseids as $courseid) {
                foreach (schedule::STAGES as $stage => $unused) {
                    $mapping[$courseid][$stage] = required_param("quiz_{$courseid}_{$stage}", PARAM_INT);
                }
            }
            foreach ($cohortids as $cohortid) {
                foreach (schedule::STAGES as $stage => $unused) {
                    foreach (['open', 'close'] as $field) {
                        $name = "{$field}_{$cohortid}_{$stage}";
                        $entered[$name] = required_param($name, PARAM_RAW_TRIMMED);
                    }
                }
            }
            if (!isset($zones[$zoneid])) {
                throw new moodle_exception('badzone', schedule::COMPONENT);
            }
            foreach ($cohortids as $cohortid) {
                foreach (schedule::STAGES as $stage => $unused) {
                    $windows[$cohortid][$stage] = [
                        schedule::parse_time($entered["open_{$cohortid}_{$stage}"], $zone),
                        schedule::parse_time($entered["close_{$cohortid}_{$stage}"], $zone),
                    ];
                }
            }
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
                'scope' => [$categoryid, $subcategories],
            ];
            redirect(new moodle_url($url, ['review' => 1]));
        }
    } catch (moodle_exception $e) {
        $error = $e->getMessage();
    }
}

if ($review && ($saved = $SESSION->local_sessionmanager_preview ?? null)) {
    [$cohortids, $courseids, $mapping, $windows] = $saved['spec'];
    [$categoryid, $subcategories] = $saved['scope'] ?? [0, false];
    $zone = new DateTimeZone($saved['timezone']);
    $rows = $saved['rows'];
    $token = $saved['token'];
    foreach ($windows as $cohortid => $stages) {
        foreach ($stages as $stage => [$open, $close]) {
            $entered["open_{$cohortid}_{$stage}"] = substr(schedule::format_time($open, $zone), 0, 16);
            $entered["close_{$cohortid}_{$stage}"] = substr(schedule::format_time($close, $zone), 0, 16);
        }
    }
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

$startform = static function (string $step) use ($url, $categoryid, $subcategories): void {
    echo html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out_omit_querystring()]);
    foreach (['action' => $step, 'sesskey' => sesskey()] as $name => $value) {
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
    }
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
    $table->head = array_map($t, ['course', 'cohort', 'group', 'quiz', 'baseclose', 'previous', 'newwindow', 'personal']);
    $pagesize = 30;
    $page = min($page, intdiv(count($rows) - 1, $pagesize));
    echo html_writer::tag('p', $t('previewtotal', count($rows)));
    $window = static fn(int $open, int $close) => schedule::format_time($open, $zone) . ' → ' . schedule::format_time($close, $zone);
    foreach (array_slice($rows, $page * $pagesize, $pagesize) as $row) {
        $table->data[] = [
            s($row['course']),
            s($cohorts[$row['cohortid']]->name ?? '#' . $row['cohortid']),
            s($row['group']) . ' (#' . $row['groupid'] . ', ' . $t('members', $row['members']) . ')',
            s($row['quiz']) . ' — ' . $t('stage' . $row['stage']),
            s(schedule::format_time($row['baseclose'], $zone)),
            $row['oldopen'] === null ? '—' : s($window($row['oldopen'], $row['oldclose'])),
            s($window($row['open'], $row['close'])),
            $row['personal'],
        ];
    }
    echo html_writer::div(html_writer::table($table), 'table-responsive');
    echo $OUTPUT->paging_bar(count($rows), $page, $pagesize, new moodle_url($url, ['review' => 1]));
    echo html_writer::tag('p', $t('previewnote'));
    $startform('apply');
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'token', 'value' => $token]);
    $endform($t('apply'));
}

echo $OUTPUT->heading($t('selectcohorts'), 3);
$startform('cohorts');
echo html_writer::label($t('category'), 'menucategoryid');
echo html_writer::select(array_map('s', $categories), 'categoryid', $categoryid, false, ['class' => 'form-select']);
$scopeattrs = ['name' => 'subcategories', 'value' => 1, 'type' => 'checkbox', 'id' => 'subcategories'];
if ($subcategories) {
    $scopeattrs['checked'] = 'checked';
}
echo html_writer::div(html_writer::empty_tag('input', $scopeattrs) . ' ' .
    html_writer::label($t('subcategories'), 'subcategories'), 'mb-2');
foreach ($cohorts as $cohort) {
    $label = $cohort->name . ' (#' . $cohort->id . ($cohort->idnumber ? ', ' . $cohort->idnumber : '') . ')';
    $check('cohorts', (int) $cohort->id, $label, in_array((int) $cohort->id, $cohortids, true));
}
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
    $startform('preview');
    $carry('cohorts', $cohortids);
    $carry('courses', $courseids);
    echo $OUTPUT->heading($t('configure'), 3);
    echo html_writer::tag('p', $t('datehelp'));
    echo html_writer::label($t('timezone'), 'menuzone');
    echo html_writer::select(array_map('s', $zones), 'zone', $zone->getName(), false, ['class' => 'form-select']);
    foreach ($cohortids as $cohortid) {
        echo $OUTPUT->heading(s($cohorts[$cohortid]->name) . " (#$cohortid)", 4);
        foreach (schedule::STAGES as $stage => $unused) {
            echo html_writer::start_tag('fieldset', ['class' => 'mb-2']);
            echo html_writer::tag('legend', $t('stage' . $stage), ['class' => 'h6']);
            foreach (['open', 'close'] as $field) {
                $id = "{$field}_{$cohortid}_{$stage}";
                echo html_writer::label($t($field), $id);
                echo html_writer::empty_tag('input', ['type' => 'text', 'name' => $id, 'id' => $id, 'required' => 'required',
                    'size' => 17, 'value' => $entered[$id] ?? '', 'placeholder' => '2027-01-15 09:00', 'class' => 'form-control']);
            }
            echo html_writer::end_tag('fieldset');
        }
    }
    foreach ($courseids as $courseid) {
        echo $OUTPUT->heading(s($courses[$courseid]->fullname), 4);
        $quizzes = schedule::quizzes($courseid);
        $options = [0 => $t('auto')];
        foreach ($quizzes as $cm) {
            $options[$cm->instance] = s($cm->name) . ' (#' . $cm->id . ($cm->idnumber ? ', ' . s($cm->idnumber) : '') . ')';
        }
        foreach (schedule::STAGES as $stage => $unused) {
            $name = "quiz_{$courseid}_{$stage}";
            $matched = schedule::match_quiz($quizzes, $stage);
            $stageoptions = $options;
            if ($matched) {
                $stageoptions[0] .= ' — ' . $options[$matched];
            }
            $selected = $mapping[$courseid][$stage] ?? 0;
            echo html_writer::label($t('stage' . $stage), 'menu' . $name);
            echo html_writer::select($stageoptions, $name, $selected, false, ['class' => 'form-select']);
        }
    }
    $endform($t('preview'));
}
echo $OUTPUT->footer();
