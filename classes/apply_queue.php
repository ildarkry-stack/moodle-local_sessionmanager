<?php
// This file is part of Moodle - https://moodle.org/.
// Licensed under the GNU General Public License, version 3 or later.

namespace local_sessionmanager;

use core\exception\moodle_exception;
use core\session\manager as session_manager;

/**
 * Persist and execute approved schedules in bounded, transactional parts.
 */
final class apply_queue {
    public const JOB = 'local_sessionmanager_job';
    public const PART = 'local_sessionmanager_part';
    public const SKIP = 'local_sessionmanager_skip';
    public const PARTIAL = 'partial';
    public const WAITING = 'waiting';
    public const COMPLETE = 'complete';
    public const FAILED = 'failed';
    public const CANCELLED = 'cancelled';
    public const GROUPS_PER_PART = 20;

    /** Prepare a persistent queue from an already approved preview. */
    public static function enqueue(array $spec, array $rows, string $timezone): int {
        global $DB, $USER;
        require_capability('moodle/site:config', \context_system::instance());
        if (!$rows) {
            throw new moodle_exception('stale', schedule::COMPONENT);
        }
        $bycourse = [];
        foreach ($rows as $row) {
            $bycourse[$row['courseid']][] = $row;
        }
        return schedule::with_write_lock(function () use ($DB, $USER, $spec, $bycourse, $timezone): int {
            $now = time();
            $jobid = (int) $DB->insert_record(self::JOB, [
                'requester' => $USER->id, 'status' => self::WAITING, 'timezone' => $timezone,
                'total' => 0, 'completed' => 0, 'batchid' => 0, 'timecreated' => $now, 'timemodified' => $now,
            ]);
            $total = 0;
            foreach ($bycourse as $courseid => $courserows) {
                $ids = array_values(array_unique(array_column($courserows, 'cohortid')));
                foreach (array_chunk($ids, self::GROUPS_PER_PART) as $chunk) {
                    $keys = array_flip($chunk);
                    $partrows = array_values(array_filter($courserows, static fn($row) => isset($keys[$row['cohortid']])));
                    $mapping = array_intersect_key($spec[2], [$courseid => true, 'idnumbers' => true, 'term' => true]);
                    $partspec = [$chunk, [(int) $courseid], $mapping, array_intersect_key($spec[3], $keys)];
                    $DB->insert_record(self::PART, [
                        'jobid' => $jobid, 'partnumber' => ++$total, 'courseid' => $courseid,
                        'payload' => json_encode([$partspec, $partrows], JSON_THROW_ON_ERROR),
                    ]);
                }
            }
            $DB->set_field(self::JOB, 'total', $total, ['id' => $jobid]);
            return $jobid;
        });
    }

    /** Process the oldest waiting part, with the original administrator's current permissions. */
    public static function process_next(): bool {
        global $DB;
        if (!$DB->record_exists(self::JOB, ['status' => self::WAITING])) {
            return false;
        }
        $job = null;
        $part = null;
        try {
            return schedule::with_write_lock(function () use ($DB, &$job, &$part): bool {
                global $USER;
                $waiting = $DB->get_records(self::JOB, ['status' => self::WAITING], 'id ASC', '*', 0, 1);
                $job = reset($waiting) ?: null;
                if (!$job) {
                    return false;
                }
                $part = $DB->get_record(self::PART, [
                    'jobid' => $job->id, 'partnumber' => (int) $job->completed + 1,
                ], '*', MUST_EXIST);
                $requester = \core_user::get_user((int) $job->requester);
                if (!$requester || $requester->deleted || $requester->suspended || !$requester->confirmed) {
                    throw new moodle_exception('queue_requester_unavailable', schedule::COMPONENT);
                }
                $previous = clone $USER;
                try {
                    session_manager::set_user($requester);
                    [$spec, $preview] = json_decode($part->payload, true, 512, JSON_THROW_ON_ERROR);
                    $job->batchid = schedule::apply_confirmed($spec, $preview, $job->timezone, (int) $job->batchid);
                } finally {
                    session_manager::set_user($previous);
                }
                $job->completed = (int) $job->completed + 1;
                $job->timemodified = time();
                if ($job->completed === (int) $job->total) {
                    $job->status = $DB->record_exists(self::SKIP, ['jobid' => $job->id]) ? self::PARTIAL : self::COMPLETE;
                    $job->requester = 0;
                }
                $DB->update_record(self::JOB, $job);
                $DB->delete_records(self::PART, ['id' => $part->id]);
                return true;
            });
        } catch (moodle_exception $e) {
            $removed = $e instanceof \dml_missing_record_exception;
            if (!$job || !$part || (!$removed && $e->module !== schedule::COMPONENT &&
                    !($e instanceof \required_capability_exception))) {
                throw $e;
            }
            // The failed transaction has rolled back. Recheck the cursor under the same queue lock.
            $message = $removed ? get_string('stale', schedule::COMPONENT) : $e->getMessage();
            $courseconflict = $removed || ($e->module === schedule::COMPONENT && in_array($e->errorcode, [
                'stale', 'planconflict', 'readiness_no_group', 'readiness_no_sync', 'badsync', 'badmatch',
                'samebasedates', 'foreignoverride', 'noplans', 'badmembers', 'overlap', 'openattempts', 'badwindow',
            ], true));
            schedule::with_write_lock(function () use ($DB, $job, $part, $message, $courseconflict): void {
                $current = $DB->get_record(self::JOB, ['id' => $job->id, 'status' => self::WAITING]);
                if ($current && (int) $current->completed + 1 === (int) $part->partnumber) {
                    if ($courseconflict) {
                        self::skip_course($current, $part, $message);
                    } else {
                        self::finish($current, self::FAILED, (int) $part->courseid, $message);
                    }
                }
            });
            return true;
        }
    }

    /** Course parts are contiguous in enqueue order. Advance past the remaining parts of this course. */
    private static function skip_course(\stdClass $job, \stdClass $part, string $message): void {
        global $DB;
        $conditions = ['jobid' => $job->id, 'courseid' => $part->courseid];
        $count = $DB->count_records(self::PART, $conditions);
        $DB->insert_record(self::SKIP, $conditions + ['parts' => $count, 'reason' => $message]);
        $DB->delete_records(self::PART, $conditions);
        $job->completed += $count;
        $job->timemodified = time();
        if ((int) $job->completed === (int) $job->total) {
            $job->status = self::PARTIAL;
            $job->requester = 0;
        }
        $DB->update_record(self::JOB, $job);
    }

    /** Stop future course parts while retaining the journal of changes already applied. */
    public static function cancel(int $jobid): void {
        global $DB;
        require_capability('moodle/site:config', \context_system::instance());
        schedule::with_write_lock(function () use ($DB, $jobid): void {
            $job = $DB->get_record(self::JOB, ['id' => $jobid, 'status' => self::WAITING]);
            if ($job) {
                self::finish($job, self::CANCELLED);
            }
        });
    }

    /** Cancel jobs whose requester reference must be erased by the Privacy API. */
    public static function erase_requesters(?array $userids = null): void {
        global $DB;
        if ($userids === []) {
            return;
        }
        schedule::with_write_lock(function () use ($DB, $userids): void {
            $conditions = 'requester > 0';
            $params = [];
            if ($userids !== null) {
                [$in, $params] = $DB->get_in_or_equal($userids);
                $conditions = "requester $in";
            }
            foreach ($DB->get_records_select(self::JOB, $conditions, $params) as $job) {
                self::finish($job, self::CANCELLED);
            }
        });
    }

    /** Mark a waiting job terminal and discard its unprocessed previews. */
    private static function finish(\stdClass $job, string $status, int $courseid = 0, ?string $message = null): void {
        global $DB;
        $job->status = $status;
        $job->requester = 0;
        $job->errorcourse = $courseid;
        $job->errormessage = $message;
        $job->timemodified = time();
        $DB->update_record(self::JOB, $job);
        $DB->delete_records(self::PART, ['jobid' => $job->id]);
    }
}
