<?php

/**
 * The Assistant's paperclip: add a file to the chart of the patient open in OpenEMR.
 *
 * Only the chart that is open: the person already opened it, so OpenEMR (and any rules the site has about who may see
 * which chart) already let them in. The file becomes an ordinary OpenEMR document under the label the person picks.
 * Where the EMR has its own "Grapheus Documents" reader (Archway's interface/archway/grapheus_docs_lib.php), the new
 * file is offered to it exactly as that EMR's own upload does, and the answer carries the link to have Grapheus read it.
 *
 * @package   Grapheus
 * @copyright Copyright (c) 2026 Exetazo Health
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Exetazo\Grapheus;

use OpenEMR\Common\Acl\AclMain;

final class Documents
{
    public const MAX_BYTES = 15 * 1048576;
    private const TYPES = '#^(application/pdf|image/(png|jpeg|gif|tiff|webp|heic)|text/plain|application/rtf|application/msword|'
        . 'application/vnd\.openxmlformats-officedocument\.wordprocessingml\.document)$#';
    private const READER = '/interface/archway/grapheus_docs_lib.php';

    public static function allowed(): bool
    {
        return AclMain::aclCheckCore('patients', 'docs', '', 'write') || AclMain::aclCheckCore('patients', 'docs', '', 'addonly');
    }

    /** @return array{pid: int, name: string, dob: string}|null */
    public static function patient(int $pid): ?array
    {
        $p = $pid > 0 ? Db::one("SELECT pid, fname, lname, DOB FROM patient_data WHERE pid = ?", [$pid]) : null;
        return $p === null ? null : ['pid' => Val::int($p['pid']), 'name' => trim(Val::str($p['fname']) . ' ' . Val::str($p['lname'])), 'dob' => Val::str($p['DOB'])];
    }

    /** Document labels this person may file under. @return list<array{id: int, name: string}> */
    public static function categories(): array
    {
        $out = [];
        foreach (Db::all("SELECT id, name, aco_spec FROM categories WHERE parent > 0 ORDER BY name") as $c) {
            $spec = Val::str($c['aco_spec'] ?? '');
            if ($spec !== '' && method_exists(AclMain::class, 'aclCheckAcoSpec') && !AclMain::aclCheckAcoSpec($spec)) {
                continue;
            }
            $out[] = ['id' => Val::int($c['id']), 'name' => Val::str($c['name'])];
        }
        return $out;
    }

    /** @param list<array{id: int, name: string}> $cats */
    public static function defaultCategory(array $cats): int
    {
        foreach (['Medical Record', 'Medical Records', 'Outside Records'] as $want) {
            foreach ($cats as $c) {
                if (strcasecmp($c['name'], $want) === 0) {
                    return $c['id'];
                }
            }
        }
        return $cats[0]['id'] ?? 0;
    }

    /** @return array{ok: bool, error?: string, id?: int, name?: string, label?: string, read?: string} */
    public static function add(int $pid, int $userId, int $category, string $tmp, string $name, int $size): array
    {
        if ($size <= 0 || $size > self::MAX_BYTES || !is_uploaded_file($tmp)) {
            return ['ok' => false, 'error' => 'The file must be under 15 MB.'];
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($tmp);
        if (preg_match(self::TYPES, $mime) !== 1) {
            return ['ok' => false, 'error' => 'Grapheus can add PDFs, pictures, Word documents and text files.'];
        }
        $label = '';
        foreach (self::categories() as $c) {
            if ($c['id'] === $category) {
                $label = $c['name'];
            }
        }
        if ($label === '') {
            return ['ok' => false, 'error' => 'Choose a label for the document.'];
        }
        $name = mb_substr(trim((string) preg_replace('/[\x00-\x1f\x7f\/\\\\]+/u', ' ', basename($name))), 0, 200);
        $name = $name !== '' ? $name : 'document';
        $data = (string) file_get_contents($tmp);
        require_once Compat::fileroot() . '/library/classes/Document.class.php';
        $doc = new \Document();
        $err = $doc->createDocument((string) $pid, $category, $name, $mime, $data, '', 1, $userId, $tmp);
        $id = Val::int($doc->get_id());
        if ((string) $err !== '' || $id <= 0) {
            error_log('Grapheus: adding a document failed');
            return ['ok' => false, 'error' => 'OpenEMR could not save the document. Nothing was added.'];
        }
        $out = ['ok' => true, 'id' => $id, 'name' => $name, 'label' => $label];
        $reader = Compat::fileroot() . self::READER;
        if (is_file($reader)) {
            try {
                require_once $reader;
                if (function_exists('gd_offer')) {
                    call_user_func('gd_offer', $id, $userId);
                }
                $out['read'] = Compat::webroot() . '/interface/archway/grapheus_docs.php?doc=' . $id;
            } catch (\Throwable $e) {
                error_log('Grapheus: offering the document to Grapheus Documents failed: ' . $e::class);
            }
        }
        return $out;
    }
}
