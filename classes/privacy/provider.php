<?php
// This file is part of Moodle - https://moodle.org/.
//
// This program is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License, version 3 or later.
// See LICENSE for details.

namespace local_sessionmanager\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use local_sessionmanager\apply_queue;
use local_sessionmanager\schedule;

/**
 * The queue stores the requesting administrator until the job finishes.
 */
final class provider implements
        \core_privacy\local\metadata\provider,
        \core_privacy\local\request\plugin\provider,
        \core_privacy\local\request\core_userlist_provider {
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table(apply_queue::JOB, [
            'requester' => 'privacy:metadata:queue:requester',
            'timecreated' => 'privacy:metadata:queue:timecreated',
        ], 'privacy:metadata:queue');
        return $collection;
    }

    public static function get_contexts_for_userid(int $userid): contextlist {
        global $DB;
        $contexts = new contextlist();
        if ($userid > 0 && $DB->record_exists(apply_queue::JOB, ['requester' => $userid])) {
            $contexts->add_system_context();
        }
        return $contexts;
    }

    public static function get_users_in_context(userlist $userlist): void {
        if ($userlist->get_context() instanceof \context_system) {
            $userlist->add_from_sql('requester', 'SELECT DISTINCT requester FROM {' . apply_queue::JOB . '} WHERE requester > 0', []);
        }
    }

    public static function export_user_data(approved_contextlist $contextlist): void {
        global $DB;
        foreach ($contextlist->get_contexts() as $context) {
            if ($context instanceof \context_system) {
                $jobs = $DB->get_records(apply_queue::JOB, ['requester' => $contextlist->get_user()->id],
                    'id ASC', 'id,timecreated,status,total,completed');
                if ($jobs) {
                    writer::with_context($context)->export_data(
                        [get_string('queue_title', schedule::COMPONENT)], (object) ['jobs' => array_values($jobs)]
                    );
                }
            }
        }
    }

    public static function delete_data_for_all_users_in_context(\context $context): void {
        if ($context instanceof \context_system) {
            apply_queue::erase_requesters();
        }
    }

    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        foreach ($contextlist->get_contexts() as $context) {
            if ($context instanceof \context_system) {
                apply_queue::erase_requesters([(int) $contextlist->get_user()->id]);
            }
        }
    }

    public static function delete_data_for_users(approved_userlist $userlist): void {
        if ($userlist->get_context() instanceof \context_system) {
            apply_queue::erase_requesters($userlist->get_userids());
        }
    }
}
