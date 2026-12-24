<?php
// This file is part of Moodle - https://moodle.org/.
// Licensed under the GNU General Public License, version 3 or later.

defined('MOODLE_INTERNAL') || die();

/**
 * Upgrade plugin tables, preserving existing batch history.
 *
 * @param int $oldversion Previously installed version.
 * @return bool
 */
function xmldb_local_sessionmanager_upgrade(int $oldversion): bool {
    global $DB;

    if ($oldversion < 2026120103) {
        $manager = $DB->get_manager();
        $table = new xmldb_table('local_sessionmanager_preset');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('name', XMLDB_TYPE_CHAR, '100', null, XMLDB_NOTNULL);
        $table->add_field('namekey', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL);
        $table->add_field('cohortids', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('namekeyuniq', XMLDB_INDEX_UNIQUE, ['namekey']);
        if (!$manager->table_exists($table)) {
            $manager->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026120103, 'local', 'sessionmanager');
    }
    if ($oldversion < 2026120109) {
        $manager = $DB->get_manager();
        $table = new xmldb_table('local_sessionmanager_change');
        $field = new xmldb_field('stage', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '0', 'quizid');
        if (!$manager->field_exists($table, $field)) {
            $manager->add_field($table, $field);
        }
        $index = new xmldb_index('coursestageidx', XMLDB_INDEX_NOTUNIQUE, ['courseid', 'stage']);
        if (!$manager->index_exists($table, $index)) {
            $manager->add_index($table, $index);
        }
        upgrade_plugin_savepoint(true, 2026120109, 'local', 'sessionmanager');
    }
    if ($oldversion < 2026120110) {
        $manager = $DB->get_manager();
        $job = new xmldb_table('local_sessionmanager_job');
        $job->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $job->add_field('requester', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $job->add_field('status', XMLDB_TYPE_CHAR, '16', null, XMLDB_NOTNULL);
        $job->add_field('timezone', XMLDB_TYPE_CHAR, '100', null, XMLDB_NOTNULL);
        foreach (['total', 'completed', 'batchid', 'errorcourse'] as $field) {
            $job->add_field($field, XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        }
        $job->add_field('errormessage', XMLDB_TYPE_TEXT);
        $job->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $job->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $job->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $job->add_index('statusidx', XMLDB_INDEX_NOTUNIQUE, ['status', 'id']);
        $job->add_index('batchidx', XMLDB_INDEX_NOTUNIQUE, ['batchid']);
        $job->add_index('requesteridx', XMLDB_INDEX_NOTUNIQUE, ['requester']);
        if (!$manager->table_exists($job)) {
            $manager->create_table($job);
        }
        $part = new xmldb_table('local_sessionmanager_part');
        $part->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        foreach (['jobid', 'partnumber', 'courseid'] as $field) {
            $part->add_field($field, XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        }
        $part->add_field('payload', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL);
        $part->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $part->add_key('jobfk', XMLDB_KEY_FOREIGN, ['jobid'], 'local_sessionmanager_job', ['id']);
        $part->add_index('jobpartuniq', XMLDB_INDEX_UNIQUE, ['jobid', 'partnumber']);
        if (!$manager->table_exists($part)) {
            $manager->create_table($part);
        }
        upgrade_plugin_savepoint(true, 2026120110, 'local', 'sessionmanager');
    }
    if ($oldversion < 2026122201) {
        $manager = $DB->get_manager();
        $table = new xmldb_table('local_sessionmanager_term');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('cohortid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('payload', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('cohortrev', XMLDB_INDEX_NOTUNIQUE, ['cohortid', 'id']);
        if (!$manager->table_exists($table)) {
            $manager->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026122201, 'local', 'sessionmanager');
    }
    if ($oldversion < 2026122500) {
        $manager = $DB->get_manager();
        $table = new xmldb_table('local_sessionmanager_change');
        $assignid = new xmldb_field('assignid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'quizid');
        $oldcutoff = new xmldb_field('oldcutoff', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'assignid');
        foreach ([$assignid, $oldcutoff] as $field) {
            if (!$manager->field_exists($table, $field)) {
                $manager->add_field($table, $field);
            }
        }
        upgrade_plugin_savepoint(true, 2026122500, 'local', 'sessionmanager');
    }
    if ($oldversion < 2026122503) {
        $manager = $DB->get_manager();
        $table = new xmldb_table('local_sessionmanager_skip');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        foreach (['jobid', 'courseid', 'parts'] as $name) {
            $table->add_field($name, XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        }
        $table->add_field('reason', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('jobfk', XMLDB_KEY_FOREIGN, ['jobid'], 'local_sessionmanager_job', ['id']);
        $table->add_index('jobcourseuniq', XMLDB_INDEX_UNIQUE, ['jobid', 'courseid']);
        if (!$manager->table_exists($table)) {
            $manager->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026122503, 'local', 'sessionmanager');
    }
    return true;
}
