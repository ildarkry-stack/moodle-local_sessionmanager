<?php
// This file is part of Moodle - https://moodle.org/.
// Licensed under the GNU General Public License, version 3 or later.

namespace local_sessionmanager;

/**
 * Read-only validation of uploaded cohort lists and session windows.
 */
final class csv_import {
    public const MAX_BYTES = 1048576;

    /** Read a genuine PHP upload without saving it to Moodle. */
    public static function uploaded(string $field): string {
        $file = $_FILES[$field] ?? [];
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name']) ||
                $file['size'] > self::MAX_BYTES) {
            throw new \moodle_exception('importfile', schedule::COMPONENT);
        }
        $content = file_get_contents($file['tmp_name'], false, null, 0, self::MAX_BYTES + 1);
        if ($content === false) {
            throw new \moodle_exception('importfile', schedule::COMPONENT);
        }
        return $content;
    }

    /** Resolve cohort references before saving a preset. */
    public static function cohorts(string $content): array {
        $ids = [];
        foreach (self::records($content, ['cohort']) as $row => [$reference]) {
            $id = self::resolve_cohort($reference);
            if (!$id || isset($ids[$id])) {
                throw new \moodle_exception('importcohortrow', schedule::COMPONENT, '', $row);
            }
            $ids[$id] = $id;
        }
        return array_values($ids);
    }

    /** Validate a complete grid of active stages for the selected cohort scope. */
    public static function windows(string $content, array $cohortids, bool $shared, \DateTimeZone $zone): array {
        $targets = $shared ? [0] : $cohortids;
        $windows = [];
        $knownrefs = [];
        $stages = array_flip(schedule::STAGE_IDNUMBERS);
        foreach (self::records($content, ['cohort', 'stage', 'open', 'close']) as $row => [$reference, $stage, $opens, $closes]) {
            $target = $shared ? ($reference === 'set' ? 0 : null) :
                ($knownrefs[$reference] ??= self::resolve_cohort($reference));
            if (!in_array($target, $targets, true) || !isset($stages[$stage]) || isset($windows[$target][$stages[$stage]])) {
                throw new \moodle_exception('importschedulerow', schedule::COMPONENT, '', $row);
            }
            try {
                $open = schedule::parse_time($opens, $zone);
                $close = schedule::parse_time($closes, $zone);
            } catch (\moodle_exception $e) {
                throw new \moodle_exception('importdaterow', schedule::COMPONENT, '', $row);
            }
            if ($close <= $open || $close <= time()) {
                throw new \moodle_exception('importdaterow', schedule::COMPONENT, '', $row);
            }
            $windows[$target][$stages[$stage]] = [$open, $close];
        }
        $enabled = array_keys(array_replace(...array_values($windows)));
        foreach ($targets as $target) {
            if (count($windows[$target] ?? []) !== count($enabled)) {
                throw new \moodle_exception('importgrid', schedule::COMPONENT);
            }
            ksort($windows[$target]);
        }
        return $shared ? array_fill_keys($cohortids, $windows[0]) : $windows;
    }

    /** Parse UTF-8 CSV files. The header selects comma or semicolon. */
    private static function records(string $content, array $fields): \Generator {
        if (strlen($content) > self::MAX_BYTES || !preg_match('//u', $content) || str_contains($content, "\0")) {
            throw new \moodle_exception('importfile', schedule::COMPONENT);
        }
        $content = str_starts_with($content, "\xEF\xBB\xBF") ? substr($content, 3) : $content;
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $content);
        rewind($stream);
        try {
            $first = fgets($stream);
            $delimiter = $first !== false && str_contains($first, ';') ? ';' : ',';
            rewind($stream);
            $header = fgetcsv($stream, 0, $delimiter, '"', '');
            if (!$header || array_map('trim', $header) !== $fields) {
                throw new \moodle_exception('importheader', schedule::COMPONENT, '', implode(';', $fields));
            }
            $number = 1;
            $found = false;
            while (($row = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
                $number++;
                if ($row === [null]) {
                    continue;
                }
                if (count($row) !== count($fields)) {
                    throw new \moodle_exception('importcolumns', schedule::COMPONENT, '', $number);
                }
                $found = true;
                yield $number => array_map('trim', $row);
            }
            if (!$found) {
                throw new \moodle_exception('importempty', schedule::COMPONENT);
            }
        } finally {
            fclose($stream);
        }
    }

    /** Resolve an exact Moodle ID number or explicit internal ID (#123). */
    private static function resolve_cohort(string $reference): ?int {
        global $DB;
        if ($reference === '') {
            return null;
        }
        if (preg_match('/^#([1-9][0-9]*)$/D', $reference, $match)) {
            return $DB->record_exists('cohort', ['id' => (int) $match[1]]) ? (int) $match[1] : null;
        }
        $matches = $DB->get_records('cohort', ['idnumber' => $reference], 'id ASC', 'id,idnumber');
        $matches = array_filter($matches, static fn($record) => $record->idnumber === $reference);
        return count($matches) === 1 ? (int) key($matches) : null;
    }
}
