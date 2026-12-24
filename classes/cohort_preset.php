<?php
// This file is part of Moodle - https://moodle.org/.
// Licensed under the GNU General Public License, version 3 or later.

namespace local_sessionmanager;

/**
 * Stores reusable selections of global cohorts.
 */
final class cohort_preset {
    public const TABLE = 'local_sessionmanager_preset';
    public const NAME_LENGTH = 100;

    /** Return the shared presets sorted by name. */
    public static function options(): array {
        global $DB;
        require_capability('moodle/site:config', \context_system::instance());
        return $DB->get_records_menu(self::TABLE, null, 'name ASC, id ASC', 'id, name');
    }

    /** Save a new named selection. Existing presets require a distinct name. */
    public static function create(string $name, array $cohortids): int {
        global $DB;
        require_capability('moodle/site:config', \context_system::instance());
        return self::store($name, $cohortids, 0);
    }

    /** Replace a saved selection without changing its ID. */
    public static function update(int $id, string $name, array $cohortids): void {
        self::record($id);
        self::store($name, $cohortids, $id);
    }

    /** Remove only the saved selection. */
    public static function delete(int $id): void {
        global $DB;
        self::record($id);
        $DB->delete_records(self::TABLE, ['id' => $id]);
    }

    /** Validate the entire selection before writing it. */
    private static function store(string $name, array $cohortids, int $id): int {
        global $DB;
        $name = trim($name);
        if ($name === '' || \core_text::strlen($name) > self::NAME_LENGTH) {
            throw new \moodle_exception('presetbadname', schedule::COMPONENT, '', self::NAME_LENGTH);
        }
        $ids = array_values(array_unique(array_map('intval', $cohortids)));
        sort($ids, SORT_NUMERIC);
        if (!$ids) {
            throw new \moodle_exception('presetnogroups', schedule::COMPONENT);
        }
        if (self::existing_cohorts($ids) !== $ids) {
            throw new \moodle_exception('presetstale', schedule::COMPONENT);
        }
        $key = hash('sha256', \core_text::strtolower($name));
        if ($DB->record_exists_select(self::TABLE, 'namekey = ? AND id <> ?', [$key, $id])) {
            throw new \moodle_exception('presetduplicate', schedule::COMPONENT);
        }
        try {
            $record = [
                'name' => $name, 'namekey' => $key, 'cohortids' => json_encode($ids, JSON_THROW_ON_ERROR),
            ];
            if ($id) {
                $record['id'] = $id;
                $DB->update_record(self::TABLE, $record);
                return $id;
            }
            return (int) $DB->insert_record(self::TABLE, $record);
        } catch (\dml_write_exception $e) {
            if ($DB->record_exists_select(self::TABLE, 'namekey = ? AND id <> ?', [$key, $id])) {
                throw new \moodle_exception('presetduplicate', schedule::COMPONENT);
            }
            throw $e;
        }
    }

    /** Return the current cohort IDs and the number removed from Moodle since saving. */
    public static function load(int $id): array {
        $preset = self::record($id);
        $stored = json_decode($preset->cohortids, true, 512, JSON_THROW_ON_ERROR);
        $current = self::existing_cohorts($stored);
        return [$current, count($stored) - count($current)];
    }

    /** Check access and resolve the shared preset. */
    private static function record(int $id): \stdClass {
        global $DB;
        require_capability('moodle/site:config', \context_system::instance());
        $preset = $DB->get_record(self::TABLE, ['id' => $id]);
        if (!$preset) {
            throw new \moodle_exception('presetmissing', schedule::COMPONENT);
        }
        return $preset;
    }

    /** Keep only live cohort IDs, in the order supplied. */
    private static function existing_cohorts(array $ids): array {
        global $DB;
        if (!$ids) {
            return [];
        }
        $records = $DB->get_records_list('cohort', 'id', $ids, '', 'id');
        return array_values(array_intersect($ids, array_keys($records)));
    }
}
