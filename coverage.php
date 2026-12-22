<?php
// This file is part of Moodle - https://moodle.org/.
// Licensed under the GNU General Public License, version 3 or later.

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_sessionmanager\coverage;
use local_sessionmanager\interface_view;
use local_sessionmanager\report_view;
use local_sessionmanager\schedule;
use local_sessionmanager\terms;

admin_externalpage_setup('local_sessionmanager');
require_capability('moodle/site:config', context_system::instance());
$t = static fn($key, $arg = null) => get_string($key, schedule::COMPONENT, $arg);
$base = '/local/sessionmanager/coverage.php';
$zone = new DateTimeZone(core_date::get_server_timezone());
$today = new DateTimeImmutable('today', $zone);
$period = optional_param('period', terms::period(time()), PARAM_INT);
$category = optional_param('categoryid', 0, PARAM_INT);
$stage = optional_param('stage', 1, PARAM_INT);
$state = optional_param('state', '', PARAM_ALPHA);
$query = trim(optional_param('q', '', PARAM_TEXT));
$month = optional_param('month', $today->format('Y-m'), PARAM_RAW_TRIMMED);
$day = optional_param('day', 0, PARAM_INT);
$page = max(0, optional_param('page', 0, PARAM_INT));
$categories = [0 => get_string('all')] + core_course_category::make_categories_list('', 0, ' / ');
$periods = [-1 => $t('termall'), 0 => $t('termunset')] + terms::options();
$stages = [0 => get_string('all'), 1 => $t('stage1'), 2 => $t('stage2'), 3 => $t('stage3')];
$statuses = ['' => get_string('all'), 'review' => $t('reviewitems'), 'issues' => $t('onlyissues')];
foreach (coverage::STATES as $key) {
    $statuses[$key] = $t($key);
}
if (!isset($periods[$period], $categories[$category], $stages[$stage], $statuses[$state]) ||
        !preg_match('/^(19|20)\d\d-(0[1-9]|1[0-2])$/D', $month)) {
    throw new moodle_exception('stale', schedule::COMPONENT);
}
$first = new DateTimeImmutable($month . '-01', $zone);
$days = (int)$first->format('t');
if ($day < 0 || $day > $days) {
    throw new moodle_exception('stale', schedule::COMPONENT);
}
$params = ['period' => $period, 'categoryid' => $category, 'stage' => $stage,
    'state' => $state, 'q' => $query, 'month' => $month, 'day' => $day];
$url = new moodle_url($base, $params);
$PAGE->set_url($url, ['page' => $page]);
$PAGE->set_title($t('navcoverage'));
$head = array_map($t, ['category', 'termfilter', 'cohort', 'course', 'quiz', 'status', 'open', 'close']);
$format = static fn($time) => $time ? schedule::format_time($time, $zone) : '';
$values = static fn($r) => [
    html_entity_decode(strip_tags($categories[$r['category']] ?? ''), ENT_QUOTES, 'UTF-8'),
    terms::label($r['period']), $r['cohort'] . ' #' . $r['gid'], $r['course'] . ' #' . $r['cid'],
    $stages[$r['stage']] . ' · ' . $r['quiz'], $statuses[$r['state']], $format($r['open']), $format($r['close']),
];
$faculties = $calendar = [];
$total = $missing = $other = $dated = 0;
$rows = coverage::rows($period, $stage, $category, $query);
$filtered = static function () use ($rows, &$faculties, &$calendar, &$total, &$missing, &$other, &$dated,
        $first, $state, $day, $days): Generator {
    $starts = [];
    for ($i = 1; $i <= $days + 1; $i++) {
        $starts[$i] = $first->modify('+' . ($i - 1) . ' days')->getTimestamp();
    }
    foreach ($rows as $r) {
        $total++;
        $status = $r['state'];
        $key = $r['faculty'];
        $faculties[$key] ??= ['dated' => 0, 'missingdates' => 0, 'reviewitems' => 0];
        $bucket = in_array($status, ['dated', 'missingdates'], true) ? $status : 'reviewitems';
        $faculties[$key][$bucket]++;
        $dated += (int)($status === 'dated');
        $missing += (int)($status === 'missingdates');
        $other += (int)($bucket === 'reviewitems');
        if ($state === 'review' && $bucket !== 'reviewitems') {
            continue;
        }
        if ($state !== 'review' && $state !== '' && ($state === 'issues' ? $status === 'dated' : $status !== $state)) {
            continue;
        }
        $include = !$day;
        if (in_array($status, ['dated', 'expired'], true) && $r['close'] > $starts[1] && $r['open'] < $starts[$days + 1]) {
            for ($i = 1; $i <= $days; $i++) {
                if ($r['open'] < $starts[$i + 1] && $r['close'] > $starts[$i]) {
                    $calendar[$i][$r['stage']] = ($calendar[$i][$r['stage']] ?? 0) + 1;
                    $include = $include || $i === $day;
                }
            }
        }
        if ($include) {
            yield $r;
        }
    }
};
if (optional_param('download', 0, PARAM_BOOL)) {
    require_sesskey();
    $export = static function () use ($filtered, $values): Generator {
        foreach ($filtered() as $row) {
            yield array_map(static fn($v) => preg_match('/^\s*[=+@-]/u', $v) ? "'" . $v : $v, $values($row));
        }
    };
    \core\dataformat::download_data('session-coverage-' . $period, 'excel', $head, $export());
    exit;
}
$limit = 40;
$shown = [];
$count = 0;
foreach ($filtered() as $item) {
    if ($count >= $page * $limit && count($shown) < $limit) {
        $shown[] = $item;
    }
    $count++;
}
if (!$shown && $page) {
    redirect($url);
}
echo $OUTPUT->header();
echo interface_view::open('coverage', $t('navcoverage'));
echo html_writer::tag('p', $t('coveragehelp'));
echo html_writer::start_tag('form', ['method' => 'get', 'action' => (new moodle_url($base))->out(false),
    'class' => 'lsm-box lsm-filters']);
foreach (['period' => ['termfilter', $periods], 'categoryid' => ['category', $categories],
        'stage' => ['coverstage', $stages], 'state' => ['status', $statuses]] as $field => [$label, $options]) {
    echo html_writer::div(html_writer::label($t($label), 'menu' . $field) .
        html_writer::select($options, $field, $params[$field], false, ['class' => 'form-select']));
}
foreach (['q' => ['cohortsearch', 'search'], 'month' => ['covermonth', 'month']] as $field => [$label, $type]) {
    echo html_writer::div(html_writer::label($t($label), 'coverage' . $field) .
        html_writer::empty_tag('input', ['type' => $type, 'name' => $field, 'id' => 'coverage' . $field,
            'class' => 'form-control', 'value' => $params[$field]]));
}
echo html_writer::tag('button', $t('checknow'), ['class' => 'btn btn-primary', 'type' => 'submit']);
echo html_writer::end_tag('form');
echo report_view::totals(['covercount' => $total, 'dated' => $dated, 'missingdates' => $missing, 'reviewitems' => $other]);
if ($faculties) {
    $summary = new html_table();
    $summary->head = array_map($t, ['category', 'dated', 'missingdates', 'reviewitems']);
    foreach ($faculties as $key => $numbers) {
        $cells = [s(html_entity_decode(strip_tags($categories[$key] ?? '#' . $key), ENT_QUOTES, 'UTF-8'))];
        foreach ($numbers as $bucket => $number) {
            $filter = ['categoryid' => $key, 'day' => 0, 'state' => $bucket === 'reviewitems' ? 'review' : $bucket];
            $cells[] = html_writer::link(new moodle_url($url, $filter), (string)$number);
        }
        $summary->data[] = $cells;
    }
    echo html_writer::div(html_writer::table($summary), 'table-responsive');
}
echo '<details class="my-3"' . ($day ? ' open' : '') . '><summary>' . $t('covermonth') . ' · ' . s($month) . '</summary>';
echo html_writer::tag('p', $t('calendarhelp', s($zone->getName())));
echo html_writer::start_div('lsm-month');
foreach (explode('|', $t('weeklabels')) as $weekday) {
    echo html_writer::tag('strong', $weekday);
}
echo str_repeat('<span></span>', (int)$first->format('N') - 1);
for ($i = 1; $i <= $days; $i++) {
    $label = html_writer::tag('strong', (string)$i);
    foreach ($calendar[$i] ?? [] as $n => $quantity) {
        $label .= html_writer::div($t('shortstage' . $n) . ' ' . $quantity, 'lsm-stage-' . $n);
    }
    echo isset($calendar[$i]) ? html_writer::link(new moodle_url($url, ['day' => $i], 'results'), $label,
        ['class' => $day === $i ? 'lsm-day selected' : 'lsm-day']) : html_writer::div($label, 'lsm-day');
}
echo html_writer::end_div() . '</details>';
echo html_writer::tag('h3', $t('coverresults', $count) . ($day ? ' · ' . s($month) . '-' . $day : ''), ['id' => 'results']);
if ($day) {
    echo html_writer::link(new moodle_url($url, ['day' => 0]), $t('resetday'), ['class' => 'btn btn-secondary me-2']);
}
if ($count) {
    echo html_writer::link(new moodle_url($url, ['download' => 1, 'sesskey' => sesskey()]), $t('coverexport'),
        ['class' => 'btn btn-outline-primary my-2']);
    $table = new html_table();
    $table->head = $head;
    foreach ($shown as $item) {
        $cells = array_map('s', $values($item));
        $cells[2] = html_writer::link(new moodle_url('/local/sessionmanager/terms.php', ['id' => $item['gid']]), $cells[2]);
        $cells[3] = html_writer::link(new moodle_url('/course/view.php', ['id' => $item['cid']]), $cells[3]);
        if ($item['state'] === 'missingdates' && $item['period']) {
            $cells[5] = html_writer::link(new moodle_url('/local/sessionmanager/index.php',
                ['term' => $item['period'], 'cohorts[0]' => $item['gid'], 'courses[0]' => $item['cid'],
                    'focusstage' => $item['stage']], 'schedule-configuration'), $cells[5]);
        }
        $table->data[] = $cells;
    }
    echo html_writer::div(html_writer::table($table), 'table-responsive');
    echo $OUTPUT->paging_bar($count, $page, $limit, $url);
}
echo html_writer::end_div() . $OUTPUT->footer();
