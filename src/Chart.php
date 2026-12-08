<?php

/**
 * The chart, read for a pre-visit brief: the problem list, medications, allergies and the
 * patient's most recent visit notes (SOAP forms and layout-based forms, as Archway writes them).
 * Read inside the EMR as the signed-in user; only what the brief needs leaves for Grapheus.
 *
 * @package   Grapheus
 * @copyright Copyright (c) 2026 Exetazo Health
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Exetazo\Grapheus;

final class Chart
{
    public const NOTES_MAX = 8;
    public const NOTE_CHARS = 60000;

    /** The patient id Grapheus keeps with a brief and a recording, so the two match by themselves. */
    public static function patientKey(int $pid): string
    {
        return $pid > 0 ? 'emr:' . $pid : '';
    }

    /** @return array<string, mixed> the /api/brief body for this chart (without questions) */
    public static function briefBody(int $pid): array
    {
        $lists = [];
        foreach (['medical_problem' => 'problems', 'medication' => 'meds', 'allergy' => 'allergies'] as $type => $key) {
            $rows = Db::all(
                "SELECT `title`, `diagnosis`, `begdate` FROM `lists` WHERE `pid` = ? AND `type` = ? AND `activity` = 1 " .
                "AND (`enddate` IS NULL OR `enddate` = '' OR `enddate` >= CURDATE()) ORDER BY `begdate` DESC LIMIT 60",
                [$pid, $type]
            );
            $lists[$key] = array_map(static fn(array $r): string => trim(Val::str($r['title']) . (Val::str($r['diagnosis']) !== '' ? ' [' . Val::str($r['diagnosis']) . ']' : '')), $rows);
        }
        foreach (Db::all("SELECT `drug`, `dosage`, `size`, `unit`, `route` FROM `prescriptions` WHERE `patient_id` = ? AND `active` = 1 ORDER BY `date_added` DESC LIMIT 40", [$pid]) as $r) {
            $line = trim(preg_replace('/\s+/', ' ', Val::str($r['drug']) . ' ' . Val::str($r['size']) . ' ' . Val::str($r['unit']) . ' ' . Val::str($r['dosage'])) ?? '');
            if ($line !== '' && !in_array(strtolower($line), array_map('strtolower', $lists['meds']), true)) {
                $lists['meds'][] = $line;
            }
        }
        return [
            'since' => self::notes($pid),
            'meds' => implode('; ', $lists['meds']),
            'problems' => implode('; ', $lists['problems']),
            'allergies' => implode('; ', $lists['allergies']) ?: '',
            'reason' => self::nextReason($pid),
        ];
    }

    /** @return list<array{label: string, date: string, who: string, text: string}> newest first */
    public static function notes(int $pid): array
    {
        $out = [];
        $forms = Db::all(
            "SELECT f.`form_id`, f.`formdir`, f.`form_name`, f.`date`, f.`user`, fe.`date` AS `visit_date` FROM `forms` f " .
            "LEFT JOIN `form_encounter` fe ON fe.`encounter` = f.`encounter` AND fe.`pid` = f.`pid` " .
            "WHERE f.`pid` = ? AND f.`deleted` = 0 AND (f.`formdir` = 'soap' OR f.`formdir` LIKE 'LBF%') " .
            "ORDER BY COALESCE(fe.`date`, f.`date`) DESC, f.`id` DESC LIMIT 30",
            [$pid]
        );
        foreach ($forms as $f) {
            $text = Val::str($f['formdir']) === 'soap' ? self::soap(Val::int($f['form_id'])) : self::lbf(Val::str($f['formdir']), Val::int($f['form_id']));
            if (mb_strlen($text) < 40) {
                continue;
            }
            $out[] = ['label' => Val::str($f['form_name'], 180), 'date' => substr(Val::str($f['visit_date']) ?: Val::str($f['date']), 0, 10),
                'who' => Val::str($f['user'], 80), 'text' => mb_substr($text, 0, self::NOTE_CHARS)];
            if (count($out) >= self::NOTES_MAX) {
                break;
            }
        }
        return $out;
    }

    private static function soap(int $id): string
    {
        $r = Db::one("SELECT `subjective`, `objective`, `assessment`, `plan` FROM `form_soap` WHERE `id` = ?", [$id]);
        if ($r === null) {
            return '';
        }
        $parts = [];
        foreach (['subjective' => 'Subjective', 'objective' => 'Objective', 'assessment' => 'Assessment', 'plan' => 'Plan'] as $k => $label) {
            if (trim(Val::str($r[$k])) !== '') {
                $parts[] = $label . ': ' . trim(Val::str($r[$k]));
            }
        }
        return implode("\n\n", $parts);
    }

    /** a layout-based form as "Field: value" lines, in the layout's order */
    private static function lbf(string $formdir, int $id): string
    {
        $rows = Db::all(
            "SELECT d.`field_value`, COALESCE(NULLIF(lo.`title`, ''), d.`field_id`) AS `title` FROM `lbf_data` d " .
            "LEFT JOIN `layout_options` lo ON lo.`form_id` = ? AND lo.`field_id` = d.`field_id` " .
            "WHERE d.`form_id` = ? ORDER BY lo.`group_id`, lo.`seq`",
            [$formdir, $id]
        );
        $lines = [];
        foreach ($rows as $r) {
            $v = trim(strip_tags(Val::str($r['field_value'])));
            if ($v !== '' && !preg_match('/^(0|1|on|off|yes|no)$/i', $v)) {
                $lines[] = trim(Val::str($r['title'])) . ': ' . $v;
            }
        }
        return implode("\n", $lines);
    }

    /** the reason on the patient's next appointment today or later, if any */
    private static function nextReason(int $pid): string
    {
        $r = Db::one("SELECT `pc_hometext`, `pc_title` FROM `openemr_postcalendar_events` WHERE `pc_pid` = ? AND `pc_eventDate` >= CURDATE() ORDER BY `pc_eventDate`, `pc_startTime` LIMIT 1", [(string) $pid]);
        return $r === null ? '' : mb_substr(trim(Val::str($r['pc_hometext']) ?: Val::str($r['pc_title'])), 0, 80);
    }
}
