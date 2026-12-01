<?php
// This file is part of Moodle - https://moodle.org/.
// Licensed under the GNU General Public License, version 3 or later.

define('AJAX_SCRIPT', true);
require_once(__DIR__ . '/../../config.php');

use local_sessionmanager\cohort_picker;

require_login();
require_capability('moodle/site:config', context_system::instance());
require_sesskey();

$query = core_text::substr(optional_param('q', '', PARAM_TEXT), 0, 255);
$page = optional_param('page', 0, PARAM_INT);
[$records, $total, $page] = cohort_picker::search($query, $page);
$cohorts = [];
foreach ($records as $record) {
    $cohorts[] = [
        'id' => (int) $record->id,
        'name' => $record->name,
        'idnumber' => $record->idnumber,
    ];
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode([
    'cohorts' => $cohorts,
    'more' => ($page + 1) * cohort_picker::PAGE_SIZE < $total,
], JSON_THROW_ON_ERROR);
