<?php
// This file is part of Moodle - https://moodle.org/.
// Licensed under the GNU General Public License, version 3 or later.

namespace local_sessionmanager;

/** Group submission dates for existing Moodle assignments. */
final class assignment_dates {
    /** Read the original assignment without applying the current user's dates. */
    public static function settings(\cm_info|\stdClass $cm, \stdClass $course): \stdClass {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/assign/lib.php');
        require_once($CFG->dirroot . '/mod/assign/locallib.php');
        $context = \context_module::instance($cm->id);
        require_capability('mod/assign:manageoverrides', $context);
        $activity = $DB->get_record('assign', ['id' => $cm->instance, 'course' => $course->id], '*', MUST_EXIST);
        $activity->timeopen = (int) $activity->allowsubmissionsfromdate;
        $activity->timeclose = (int) $activity->duedate;
        $activity->api = new \assign($context, $cm, $course);
        return $activity;
    }

    /** Keep the previous cutoff for rollback. Extend an earlier enabled cutoff to the new deadline. */
    public static function snapshot(\stdClass $activity, ?\stdClass $before, int $close): array {
        $base = (int) $activity->cutoffdate;
        return [
            'assignid' => (int) $activity->id,
            'basecutoff' => $base,
            'cutoff' => $base && $base < $close ? $close : null,
            'oldcutoff' => isset($before->cutoffdate) ? (int) $before->cutoffdate : null,
            'oldopen' => isset($before->allowsubmissionsfromdate) ? (int) $before->allowsubmissionsfromdate : null,
            'oldclose' => isset($before->duedate) ? (int) $before->duedate : null,
        ];
    }

    /** Recheck the confirmation immediately before the group write. */
    public static function apply(array $row): \stdClass {
        global $DB;
        $course = get_course($row['courseid']);
        $cm = get_coursemodule_from_instance('assign', $row['assignid'], $course->id, false, MUST_EXIST);
        $activity = self::settings($cm, $course);
        $current = $DB->get_records('assign_overrides', ['assignid' => $activity->id, 'groupid' => $row['groupid']]);
        $before = reset($current);
        if ($activity->timeopen !== $row['baseopen'] || $activity->timeclose !== $row['baseclose'] ||
                (int) $activity->cutoffdate !== $row['basecutoff'] || count($current) > 1 ||
                (int) ($before->id ?? 0) !== $row['overrideid'] ||
                ($before && schedule::fingerprint($before) !== $row['current'])) {
            throw new \moodle_exception('stale', schedule::COMPONENT);
        }
        return self::save($activity, $row['overrideid'], $row['groupid'], $row['open'], $row['close'], $row['cutoff']);
    }

    /** Follow mod_assign's group override editor, including calendar, cache and events. */
    public static function save(\stdClass $activity, int $id, int $groupid, int $open, int $close, ?int $cutoff): \stdClass {
        global $DB;
        $data = (object) [
            'assignid' => $activity->id, 'groupid' => $groupid, 'userid' => null,
            'allowsubmissionsfromdate' => $open, 'duedate' => $close, 'cutoffdate' => $cutoff,
        ];
        if ($id) {
            $data->id = $id;
            $DB->update_record('assign_overrides', $data);
            $eventclass = \mod_assign\event\group_override_updated::class;
        } else {
            $data->sortorder = 1 + (int) $DB->get_field_sql(
                'SELECT MAX(sortorder) FROM {assign_overrides} WHERE assignid = ? AND groupid IS NOT NULL',
                [$activity->id]
            );
            $data->id = $DB->insert_record('assign_overrides', $data);
            $eventclass = \mod_assign\event\group_override_created::class;
        }
        \cache::make('mod_assign', 'overrides')->delete("{$activity->id}_g_{$groupid}");
        $saved = $DB->get_record('assign_overrides', ['id' => $data->id], '*', MUST_EXIST);
        $event = $eventclass::create([
            'context' => $activity->api->get_context(), 'objectid' => $saved->id,
            'other' => ['assignid' => $activity->id, 'groupid' => $groupid],
        ]);
        $event->trigger();
        assign_update_events($activity->api, $saved);
        return $saved;
    }
}
