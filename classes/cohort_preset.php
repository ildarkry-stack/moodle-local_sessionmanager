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
        if ($DB->record_exists(self::TABLE, ['namekey' => $key])) {
            throw new \moodle_exception('presetduplicate', schedule::COMPONENT);
        }
        try {
            return (int) $DB->insert_record(self::TABLE, [
                'name' => $name, 'namekey' => $key, 'cohortids' => json_encode($ids, JSON_THROW_ON_ERROR),
            ]);
        } catch (\dml_write_exception $e) {
            if ($DB->record_exists(self::TABLE, ['namekey' => $key])) {
                throw new \moodle_exception('presetduplicate', schedule::COMPONENT);
            }
            throw $e;
        }
    }

    /** Return the current cohort IDs and the number removed from Moodle since saving. */
    public static function load(int $id): array {
        global $DB;
        require_capability('moodle/site:config', \context_system::instance());
        $preset = $DB->get_record(self::TABLE, ['id' => $id]);
        if (!$preset) {
            throw new \moodle_exception('presetmissing', schedule::COMPONENT);
        }
        $stored = json_decode($preset->cohortids, true, 512, JSON_THROW_ON_ERROR);
        $current = self::existing_cohorts($stored);
        return [$current, count($stored) - count($current)];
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
