<?php
// This file is part of Moodle - https://moodle.org/.
// Licensed under the GNU General Public License, version 3 or later.

namespace local_sessionmanager\task;

use local_sessionmanager\apply_queue;
use local_sessionmanager\schedule;

/**
 * Apply the next few approved schedule parts in Moodle cron.
 */
final class apply_schedules extends \core\task\scheduled_task {
    public function get_name(): string {
        return get_string('task_apply_schedules', schedule::COMPONENT);
    }

    public function execute(): void {
        $deadline = microtime(true) + 10;
        for ($count = 0; $count < 5 && microtime(true) < $deadline; $count++) {
            if (!apply_queue::process_next()) {
                return;
            }
        }
    }
}
