<?php
// This file is part of Moodle - https://moodle.org/.
// Licensed under the GNU General Public License, version 3 or later.

namespace local_sessionmanager\task;

use local_sessionmanager\schedule;
use local_sessionmanager\terms;

/** Fill missing course mappings in bounded batches, without changing quiz dates. */
final class sync_terms extends \core\task\scheduled_task {
    public function get_name(): string {
        return get_string('termsync', schedule::COMPONENT);
    }

    public function execute(): void {
        global $DB;
        $cursor = (int)get_config(schedule::COMPONENT, 'termcursor');
        $until = microtime(true) + 8;
        do {
            $ids = $DB->get_fieldset_sql('SELECT DISTINCT customint1 FROM {enrol}
                                           WHERE customint1 > ? AND enrol = ? AND status = ? ORDER BY customint1', [$cursor, "cohort", ENROL_INSTANCE_ENABLED], 0, 25);
            if (!$ids) {
                $cursor = 0;
                break;
            }
            schedule::with_write_lock(static function () use ($ids) {
                $states = terms::load($ids);
                $links = [];
                foreach (schedule::instances($ids) as $instance) {
                    $links[$instance->customint1][] = $instance;
                }
                foreach ($ids as $id) {
                    $state = $states[$id] ?? terms::EMPTYDATA;
                    $new = terms::fill($state, $links[$id] ?? []);
                    if ($new !== $state || !empty($state["legacy"])) {
                        terms::save($id, $new);
                    }
                }
            });
            $cursor = (int)max($ids);
        } while (microtime(true) < $until);
        set_config('termcursor', $cursor, schedule::COMPONENT);
    }
}
