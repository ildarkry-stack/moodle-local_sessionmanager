<?php
// This file is part of Moodle - https://moodle.org/.
//
// This program is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License, version 3 or later.
// See LICENSE for details.

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $ADMIN->add('localplugins', new admin_externalpage(
        'local_sessionmanager',
        get_string('pluginname', 'local_sessionmanager'),
        new moodle_url('/local/sessionmanager/index.php'),
        'moodle/site:config'
    ));
    $ADMIN->add('localplugins', new admin_externalpage(
        'local_sessionmanager_statistics',
        get_string('session_statistics', 'local_sessionmanager'),
        new moodle_url('/local/sessionmanager/statistics.php'),
        'moodle/site:config'
    ));
    $ADMIN->add('localplugins', new admin_externalpage(
        'local_sessionmanager_queue',
        get_string('queue_title', 'local_sessionmanager'),
        new moodle_url('/local/sessionmanager/queue.php'),
        'moodle/site:config'
    ));
}
