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
        foreach (self::resolved($content, ['cohort']) as $row => [$id]) {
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
        $stages = array_flip(schedule::STAGE_IDNUMBERS);
        $rows = self::resolved($content, ['cohort', 'stage', 'open', 'close'], $shared);
        foreach ($rows as $row => [$target, $stage, $opens, $closes]) {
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

    /** Resolve references in bounded chunks while preserving CSV line numbers and order. */
    private static function resolved(string $content, array $fields, bool $shared = false): \Generator {
        $chunk = [];
        foreach (self::records($content, $fields) as $line => $values) {
            $chunk[$line] = $values;
            if (count($chunk) === 250) {
                yield from self::resolve_chunk($chunk, $shared);
                $chunk = [];
            }
        }
        if ($chunk) {
            yield from self::resolve_chunk($chunk, $shared);
        }
    }

    /** At most two queries per chunk. Only exact, unambiguous ID numbers are accepted. */
    private static function resolve_chunk(array $chunk, bool $shared): \Generator {
        global $DB;
        $lookups = [];
        $matches = [];
        if (!$shared) {
            foreach ($chunk as [$ref]) {
                if (preg_match('/^#([1-9][0-9]*)$/D', $ref, $parts)) {
                    $lookups['id'][$ref] = (int)$parts[1];
                } else if ($ref !== '') {
                    $lookups['idnumber'][$ref] = $ref;
                }
            }
            foreach ($lookups as $field => $values) {
                $records = $DB->get_records_list('cohort', $field, array_values($values), '', 'id,idnumber');
                foreach ($records as $record) {
                    $ref = $field === 'id' ? '#' . $record->id : (string)$record->idnumber;
                    if (isset($values[$ref])) {
                        $matches[$ref][] = (int)$record->id;
                    }
                }
            }
        }
        foreach ($chunk as $line => $values) {
            $ref = $values[0];
            $values[0] = $shared ? ($ref === 'set' ? 0 : null) :
                (count($matches[$ref] ?? []) === 1 ? $matches[$ref][0] : null);
            yield $line => $values;
        }
    }
}
