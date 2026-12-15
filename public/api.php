<?php

/**
 * Grapheus module API, called by the module's own pages inside OpenEMR.
 * Signed-in OpenEMR session + CSRF token on every call; Grapheus keys stay on
 * the server.
 *
 *   Scribe (clinicians):  state, connect, disconnect, start, segment, alive, finish, visits, status, redo, clear, apply
 *   Pre-visit brief:      brief, brief-prefs, brief-teach
 *   Assistant (by role):  assistant-state, assistant-connect, assistant-chat, assistant-find-patient,
 *                         assistant-apply, assistant-undo, assistant-doc-target, assistant-add-document,
 *                         assistant-connection-save, assistant-connection-delete
 *
 * @package   Grapheus
 * @copyright Copyright (c) 2026 Exetazo Health
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require_once dirname(__FILE__, 5) . "/globals.php";
require_once dirname(__DIR__) . '/src/Compat.php';

use Exetazo\Grapheus\Applier;
use Exetazo\Grapheus\Assistant;
use Exetazo\Grapheus\Chart;
use Exetazo\Grapheus\Client;
use Exetazo\Grapheus\Compat;
use Exetazo\Grapheus\Connections;
use Exetazo\Grapheus\Documents;
use Exetazo\Grapheus\Http;
use Exetazo\Grapheus\Orders;
use Exetazo\Grapheus\Quality;
use Exetazo\Grapheus\Store;
use Exetazo\Grapheus\Val;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Core\ModulesClassLoader;
use Symfony\Component\HttpFoundation\File\UploadedFile;

(new ModulesClassLoader(Compat::fileroot()))->registerNamespaceIfNotExists('Exetazo\\Grapheus\\', dirname(__DIR__) . '/src');

$request = Compat::request();
if (!Compat::csrfValid(Val::str($request->headers->get('X-CSRF-Token')))) {
    Http::json(403, ['ok' => false, 'error' => 'Your OpenEMR session expired. Reload the page.']);
}
$action = Val::str($request->query->get('action'));
$role = Assistant::role();
if (!str_starts_with($action, 'assistant') && !AclMain::aclCheckCore('encounters', 'notes', '', 'write') && !AclMain::aclCheckCore('encounters', 'notes_a', '', 'write')) {
    Http::json(403, ['ok' => false, 'error' => 'You do not have permission to write encounter notes.']);
}

$userId = Val::int(Compat::get('authUserID', 0));
$userName = Val::str(Compat::get('authUser', ''));
$groupName = Val::str(Compat::get('authProvider', 'Default'));
$authorized = Val::int(Compat::get('userauthorized', 0));
$pid = Val::int(Compat::get('pid', 0));
$encounter = Val::int(Compat::get('encounter', 0));

// Long uploads must not hold the session lock (the rest of OpenEMR would wait).
Compat::releaseSession();

$body = [];
if ($request->getMethod() === 'POST' && $action !== 'segment') {
    $body = Val::map(json_decode((string) $request->getContent(), true));
}

$conn = Store::key($userId);
$client = $conn !== null ? new Client(Store::server(), $conn['key']) : null;
$needClient = static function () use ($client): Client {
    if ($client === null) {
        Http::json(401, ['ok' => false, 'code' => 'connect', 'error' => 'Connect your Grapheus account first.']);
    }
    return $client;
};
$practiceClient = static function (): ?Client {
    $practice = Store::practiceKey();
    return $practice !== null ? new Client(Store::server(), $practice['key']) : null;
};
$adminOnly = static function () use ($role): void {
    if ($role !== 'admin') {
        Http::json(403, ['ok' => false, 'error' => 'Only an administrator can do that.']);
    }
};
$acceptKey = static function (string $key): string {
    if (preg_match('/^sxk_[A-Za-z0-9_-]{30,}$/', $key) !== 1) {
        Http::json(400, ['ok' => false, 'error' => 'That is not a Grapheus key.']);
    }
    $test = (new Client(Store::server(), $key))->call('GET', '/api/me', null, null, 15);
    if (($test['body']['ok'] ?? false) !== true) {
        Http::json(400, ['ok' => false, 'error' => 'Grapheus did not accept the key.']);
    }
    return Val::str(Val::map($test['body']['user'] ?? null)['email'] ?? '');
};
$patientName = static function (int $pid): string {
    if ($pid <= 0) {
        return '';
    }
    $p = Val::map(getPatientData($pid, 'fname, lname'));
    return trim(Val::str($p['fname'] ?? '') . ' ' . Val::str($p['lname'] ?? ''));
};

switch ($action) {
    case 'state':
        $account = null;
        if ($client !== null) {
            $r = $client->call('GET', '/api/me', null, null, 15);
            if ($r['status'] === 401) {
                Store::forget($userId);
                $client = null;
            } elseif (($r['body']['ok'] ?? false) === true) {
                $access = Val::map($r['body']['access'] ?? null);
                $account = ['email' => Val::str(Val::map($r['body']['user'] ?? null)['email'] ?? ''), 'plan' => Val::str($access['planLabel'] ?? ''), 'access' => $access];
            }
        }
        Http::json(200, ['ok' => true, 'connected' => $client !== null, 'account' => $account, 'server' => Store::server(),
            'pid' => $pid, 'encounter' => $encounter, 'patientName' => $patientName($pid), 'links' => array_values(Store::linksFor($pid, $encounter))]);

    case 'connect':
        $key = Val::str($body['key'] ?? '');
        $email = $acceptKey($key);
        Store::saveKey($userId, $key, $email);
        Http::json(200, ['ok' => true]);

    case 'disconnect':
        $client?->call('POST', '/api/ext/disconnect', [], null, 15);
        Store::forget($userId);
        Http::json(200, ['ok' => true]);

    case 'start':
        if ($pid <= 0 || $encounter <= 0) {
            Http::json(400, ['ok' => false, 'error' => 'Open the patient and the encounter first.']);
        }
        $r = $needClient()->call('POST', '/api/visits/start', [
            'label' => $patientName($pid),
            'mode' => Val::str($body['mode'] ?? '') === 'telehealth' ? 'telehealth' : 'in_person',
            'patientType' => Val::str($body['patientType'] ?? '') === 'new' ? 'new' : 'established',
            // Where Grapheus is open. Who the person is comes from their own Grapheus account.
            'meta' => ['app' => 'emr'],
            // The same id the pre-visit brief is saved under: the note uses this chart's brief by itself.
            'patientId' => Chart::patientKey($pid),
        ], null, 20);
        $visitId = Val::str($r['body']['id'] ?? '');
        if (($r['body']['ok'] ?? false) === true && $visitId !== '') {
            Store::link($visitId, $pid, $encounter, $userId);
        }
        Http::relay($r);

    // Pre-visit brief from the open chart: problems, medications, allergies and the recent notes are
    // read here, plus the questions typed for this patient. Saved under the chart's id, so the
    // recording of this patient's visit uses it without anyone matching them.
    case 'brief':
        if ($pid <= 0) {
            Http::json(400, ['ok' => false, 'error' => 'Open the patient first.']);
        }
        if (Val::int($body['pid'] ?? 0) > 0 && Val::int($body['pid'] ?? 0) !== $pid) {
            Http::json(409, ['ok' => false, 'error' => 'Another chart is open now. Reload this page.']);
        }
        Http::relay($needClient()->call('POST', '/api/brief', Chart::briefBody($pid, Val::ints($body['notes'] ?? [])) + [
            'label' => $patientName($pid),
            'patientId' => Chart::patientKey($pid),
            'questions' => array_slice(Val::strings($body['questions'] ?? []), 0, 10),
            'extra' => Val::str($body['extra'] ?? '', 4000),
            'viewer' => ['name' => $userName],
            'extensionVersion' => 'openemr-module',
        ], null, 180));

    case 'brief-prefs':
        Http::relay($request->getMethod() === 'POST'
            ? $needClient()->call('POST', '/api/brief/prefs', ['layout' => Val::str($body['layout'] ?? '', 2000), 'lessons' => Val::maps($body['lessons'] ?? [])], null, 20)
            : $needClient()->call('GET', '/api/brief/prefs', null, null, 20));

    case 'brief-teach':
        Http::relay($needClient()->call('POST', '/api/brief/teach', ['text' => Val::str($body['text'] ?? '', 400)], null, 20));

    case 'segment':
        $visit = Val::str($request->query->get('visit'));
        $link = Store::linkOf($visit);
        if ($link === null || Val::int($link['user_id'] ?? 0) !== $userId) {
            Http::json(404, ['ok' => false, 'error' => 'Unknown recording.']);
        }
        $type = Val::str($request->headers->get('Content-Type', 'audio/webm'));
        $path = '/api/visits/segment?id=' . rawurlencode($visit) . '&seq=' . Val::int($request->query->get('seq'));
        Http::relay($needClient()->call('POST', $path, (string) $request->getContent(), $type, 600));

    case 'finish':
        Http::relay($needClient()->call('POST', '/api/visits/finish', [
            'id' => Val::str($body['visit'] ?? ''), 'pausedSecs' => Val::int($body['pausedSecs'] ?? 0), 'prepMin' => Val::int($body['prepMin'] ?? 0),
            'tz' => Val::str($body['tz'] ?? '', 60), 'reason' => Val::str($body['reason'] ?? 'stopped', 60), 'patientType' => Val::str($body['patientType'] ?? '', 20),
        ], null, 60));

    // The recorder window is still open (paused): keeps a long pause from ending the visit as
    // abandoned, and keeps this OpenEMR session alive.
    case 'alive':
        // paused: true while the clinician holds the recording (waiting for the patient): Grapheus keeps the visit for hours
        $alive = ['id' => Val::str($body['visit'] ?? '')];
        if (array_key_exists('paused', $body)) {
            $alive['paused'] = (bool) $body['paused'];
        }
        Http::relay($needClient()->call('POST', '/api/visits/alive', $alive, null, 15));

    // What the clinician adds to a recording before the note is written: typed exam findings and thoughts, and the
    // chart notes they pick (any author, e.g. the therapists' notes) as prior notes for history and diagnoses.
    case 'context':
        $visit = Val::str($body['visit'] ?? '');
        $link = Store::linkOf($visit);
        if ($link === null || Val::int($link['user_id'] ?? 0) !== $userId || Val::int($link['pid'] ?? 0) !== $pid) {
            Http::json(404, ['ok' => false, 'error' => 'That recording is not for the patient open here.']);
        }
        $prior = array_map(static fn(array $n): string => $n['label'] . ' (' . $n['date'] . ($n['who'] !== '' ? ', ' . $n['who'] : '') . ")\n" . $n['text'],
            Val::ints($body['notes'] ?? []) ? Chart::notes($pid, Val::ints($body['notes'] ?? [])) : []);
        Http::relay($needClient()->call('POST', '/api/visits/notes', ['id' => $visit, 'context' => [
            'prior' => $prior,
            'thoughts' => array_slice(Val::strings($body['thoughts'] ?? []), 0, 8),
        ]], null, 20));

    // Learn how this clinician writes from their own latest signed notes (after they sign one Grapheus drafted):
    // what they re-ordered or re-typed shapes the next drafts. Grapheus keeps form only, never patient facts.
    case 'style-learn':
        // the note that was signed names its own visit: the session's encounter is whichever note was opened last,
        // which is another note when two are open in tabs (found in the 2026-12-14 live test)
        $signedForm = Val::int($body['form'] ?? 0);
        if ($signedForm > 0) {
            $f = sqlQuery("SELECT pid, encounter FROM forms WHERE id = ? AND deleted = 0", [$signedForm]);
            if ($f) {
                $pid = (int) $f['pid'];
                $encounter = (int) $f['encounter'];
            }
        }
        if ($encounter <= 0 || !Store::linksFor($pid, $encounter)) {
            Http::json(200, ['ok' => true, 'skipped' => 'This visit had no Grapheus recording.']);
        }
        $notes = Chart::signedBy($userId, 8);
        if (!$notes) {
            Http::json(200, ['ok' => true, 'skipped' => 'No signed notes yet.']);
        }
        Http::relay($needClient()->call('POST', '/api/style/learn', ['notes' => $notes], null, 120));

    // Write the note again from the transcript the visit already has (a wrong note, a Problem,
    // or one stuck on Writing). Nothing in the chart changes.
    case 'redo':
        Http::relay($needClient()->call('POST', '/api/visits/redo', ['id' => Val::str($body['visit'] ?? '')], null, 30));

    // Delete the draft and its transcript from Grapheus now. What was already added to the chart stays.
    case 'clear':
        Http::relay($needClient()->call('POST', '/api/visits/clear', ['id' => Val::str($body['visit'] ?? '')], null, 30));

    case 'visits':
        $r = $needClient()->call('GET', '/api/visits', null, null, 20);
        $links = Store::linksFor($pid, $encounter);
        $visits = [];
        foreach (Val::maps($r['body']['visits'] ?? null) as $v) {
            $id = Val::str($v['id'] ?? '');
            $v['thisEncounter'] = isset($links[$id]);
            $v['appliedAt'] = $links[$id]['applied_at'] ?? null;
            $visits[] = $v;
        }
        $r['body']['visits'] = $visits;
        Http::relay($r);

    case 'status':
        Http::relay($needClient()->call('GET', '/api/visits/status?id=' . rawurlencode(Val::str($request->query->get('visit'))), null, null, 30));

    case 'apply':
        if ($pid <= 0 || $encounter <= 0) {
            Http::json(400, ['ok' => false, 'error' => 'Open the patient and the encounter first.']);
        }
        $visit = Val::str($body['visit'] ?? '');
        // The page says which patient and encounter it was showing. If the session has moved to
        // another patient since (a second tab), adding now would chart on the wrong patient.
        $shownPid = Val::int($body['pid'] ?? 0);
        $shownEncounter = Val::int($body['encounter'] ?? 0);
        if (($shownPid > 0 && $shownPid !== $pid) || ($shownEncounter > 0 && $shownEncounter !== $encounter)) {
            Http::json(409, ['ok' => false, 'code' => 'moved', 'error' => 'Nothing was added: a different patient or encounter is open in OpenEMR now than when this page loaded. Reload this page and check the patient.']);
        }
        $link = Store::linkOf($visit);
        if ($link !== null && (Val::int($link['pid'] ?? 0) !== $pid || Val::int($link['encounter'] ?? 0) !== $encounter)) {
            Http::json(409, ['ok' => false, 'error' => 'This draft was recorded in a different patient or encounter. Open that encounter to add it.']);
        }
        if ($link !== null && Val::str($link['applied_at'] ?? '') !== '') {
            Http::json(409, ['ok' => false, 'error' => 'This draft was already added to a chart on ' . Val::str($link['applied_at']) . '.']);
        }
        // The draft must belong to this clinician's Grapheus account and be ready.
        $check = $needClient()->call('GET', '/api/visits/status?id=' . rawurlencode($visit), null, null, 30);
        if (($check['body']['ok'] ?? false) !== true || Val::str(Val::map($check['body']['visit'] ?? null)['status'] ?? '') !== 'ready') {
            Http::json(400, ['ok' => false, 'error' => 'That draft is not ready or not yours.']);
        }
        // One request at a time may add a draft: a double click or a second tab must not chart it twice.
        $token = Store::claimApply($visit, $pid, $encounter, $userId);
        if ($token === null) {
            Http::json(409, ['ok' => false, 'error' => 'This draft is already being added to a chart, or was added a moment ago. Open the encounter to check.']);
        }
        try {
            $summary = (new Applier($pid, $encounter, $userId, $userName, $groupName, $authorized))->apply($body);
        } catch (\RuntimeException $e) {
            Store::releaseApply($visit, $token, $link === null);
            Http::json(500, ['ok' => false, 'error' => 'Nothing was added: ' . $e->getMessage()]);
        } catch (\Throwable $e) {
            // The transaction was rolled back. Say so plainly instead of a blank server error.
            Store::releaseApply($visit, $token, $link === null);
            error_log('Grapheus apply failed: ' . $e::class);   // never the message: it can carry chart text
            Http::json(500, ['ok' => false, 'error' => 'Nothing was added: OpenEMR could not save the items. Try again; if it repeats, tell your administrator.']);
        }
        Store::markApplied($visit, $pid, $encounter, $userId, $summary);
        Http::json(200, ['ok' => true, 'summary' => $summary]);

    // Quality measures for the open patient: what is documented, and documenting one as done.
    // Works with or without a visit, so it can be used before, during and after one.
    case 'quality':
        if ($pid <= 0) {
            Http::json(400, ['ok' => false, 'error' => 'Open the patient first.']);
        }
        Http::json(200, ['ok' => true, 'pid' => $pid, 'measures' => Quality::forPatient($pid)]);

    case 'quality-save':
    case 'quality-void':
        if ($pid <= 0 || Val::int($body['pid'] ?? 0) !== $pid) {
            Http::json(409, ['ok' => false, 'code' => 'moved', 'error' => 'Nothing was saved: a different patient is open in OpenEMR now. Reload this page and check the patient.']);
        }
        if ($action === 'quality-void') {
            Quality::void($pid, Val::int($body['doc'] ?? 0));
        } else {
            $saved = Quality::save($pid, $encounter, $userId, $body);
            if (!$saved['ok']) {
                Http::json(400, $saved);
            }
        }
        Http::json(200, ['ok' => true, 'measures' => Quality::forPatient($pid)]);

    // The private checklist beside the note. One tap on a suggested test puts it on the lab
    // order the clinician will open (Orders::add). Where this OpenEMR has no lab ordering set
    // up, and for every other kind of item, the tap makes a message on the patient's chart
    // assigned to this clinician instead. Nothing is ever sent to a lab or pharmacy.
    case 'consider-task':
    case 'consider-mark':
        $visit = Val::str($body['visit'] ?? '');
        $kind = Val::str($body['kind'] ?? '');
        $index = Val::int($body['index'] ?? -1);
        $mark = $action === 'consider-task' ? 'done' : Val::str($body['action'] ?? '');
        if (!in_array($kind, ['diagnoses', 'tests', 'conditions', 'preventive', 'specialty', 'quality'], true) || !in_array($mark, ['done', 'skip', ''], true)) {
            Http::json(400, ['ok' => false, 'error' => 'Pick an item from the list.']);
        }
        if ($action === 'consider-task') {
            if ($pid <= 0) {
                Http::json(400, ['ok' => false, 'error' => 'Open the patient first.']);
            }
            $shownPid = Val::int($body['pid'] ?? 0);
            $link = Store::linkOf($visit);
            if (($shownPid > 0 && $shownPid !== $pid) || ($link !== null && Val::int($link['pid'] ?? 0) !== $pid)) {
                Http::json(409, ['ok' => false, 'code' => 'moved', 'error' => 'Nothing was added: a different patient is open in OpenEMR now. Reload this page and check the patient.']);
            }
            // The words of the task come from Grapheus itself, never from the page.
            $check = $needClient()->call('GET', '/api/visits/status?id=' . rawurlencode($visit), null, null, 30);
            $v = Val::map($check['body']['visit'] ?? null);
            $item = Val::map(Val::map(Val::map(Val::map($v['result'] ?? null)['consider'] ?? null)[$kind] ?? null)[$index] ?? null);
            if (($check['body']['ok'] ?? false) !== true || $item === []) {
                Http::json(400, ['ok' => false, 'error' => 'That item was not found. Reload the draft.']);
            }
            if (Val::str(Val::map($v['considerActions'] ?? null)[$kind . ':' . $index] ?? '') === 'done') {
                Http::json(409, ['ok' => false, 'error' => 'This item was already added.']);
            }
            if ($kind === 'tests') {
                try {
                    $placed = Orders::add($pid, $encounter, $userId, $authorized, Val::str($item['test'] ?? ''), Val::str($item['reason'] ?? ''), $visit);
                } catch (\Throwable $e) {
                    error_log('Grapheus order failed: ' . $e::class);
                    $placed = ['how' => 'none'];
                }
                if ($placed['how'] !== 'none') {
                    $r = $needClient()->call('POST', '/api/visits/consider', ['id' => $visit, 'kind' => $kind, 'index' => $index, 'action' => 'done'], null, 30);
                    Http::json(200, ['ok' => true, 'placed' => $placed['how'], 'order' => $placed['order'] ?? 0, 'name' => $placed['name'] ?? '', 'already' => $placed['already'] ?? false,
                        'considerActions' => ($r['body']['ok'] ?? false) === true ? Val::map($r['body']['considerActions'] ?? null) : [$kind . ':' . $index => 'done']]);
                }
            }
            $line = static fn (string ...$parts): string => implode(' - ', array_values(array_filter(array_map('trim', $parts), static fn ($x) => $x !== '')));
            $text = match ($kind) {
                'tests' => 'Consider ordering: ' . $line(Val::str($item['test'] ?? ''), Val::str($item['reason'] ?? ''), Val::str($item['cost'] ?? '') !== '' ? Val::str($item['cost']) . ' cost to the patient' : '', Val::str($item['value'] ?? '')),
                'conditions' => 'Follow up: ' . $line(Val::str($item['condition'] ?? ''), 'Testing: ' . Val::str($item['testing'] ?? ''), 'Medication: ' . Val::str($item['medication'] ?? '')),
                'preventive' => 'Preventive care: ' . $line(Val::str($item['name'] ?? ''), Val::str($item['why'] ?? '')),
                'quality' => 'Quality measure: ' . $line(Val::str($item['name'] ?? ''), Val::str($item['why'] ?? '')),
                'specialty' => 'Reminder: ' . $line(Val::str($item['item'] ?? ''), Val::str($item['why'] ?? '')),
                default => 'Possible diagnosis to evaluate: ' . $line(Val::str($item['diagnosis'] ?? '') . (Val::str($item['icd10'] ?? '') !== '' ? ' (' . Val::str($item['icd10']) . ')' : ''), Val::str($item['why'] ?? ''), 'To confirm or exclude: ' . Val::str($item['confirm'] ?? '')),
            };
            $text = mb_substr($text . "\n(Suggested by Grapheus from the visit; not an order. Review before acting.)", 0, 1500);
            foreach (['/pnotes.inc.php', '/pnotes.inc'] as $lib) {
                if (is_file(Compat::fileroot() . '/library' . $lib)) {
                    require_once Compat::fileroot() . '/library' . $lib;
                    break;
                }
            }
            if (!function_exists('addPnote')) {
                Http::json(500, ['ok' => false, 'error' => 'Nothing was added: this OpenEMR has no patient messages.']);
            }
            try {
                $noteId = addPnote($pid, $text, (string) $authorized, '1', $kind === 'tests' ? 'New Orders' : 'Chart Note', $userName);
            } catch (\Throwable $e) {
                error_log('Grapheus task failed: ' . $e::class);
                Http::json(500, ['ok' => false, 'error' => 'Nothing was added: OpenEMR could not save the task.']);
            }
        }
        $r = $needClient()->call('POST', '/api/visits/consider', ['id' => $visit, 'kind' => $kind, 'index' => $index, 'action' => $mark], null, 30);
        $done = ($r['body']['ok'] ?? false) === true;
        if ($action === 'consider-task') {
            Http::json(200, ['ok' => true, 'placed' => 'task', 'task' => Val::int($noteId ?? 0), 'considerActions' => $done ? Val::map($r['body']['considerActions'] ?? null) : [$kind . ':' . $index => 'done']]);
        }
        Http::relay($r);

    // ------------------------------------------------------------ Grapheus Assistant
    case 'assistant-state':
        $practice = Store::practiceKey();
        Http::json(200, ['ok' => true, 'role' => $role, 'practiceConnected' => $practice !== null, 'practiceEmail' => $practice['email'] ?? '',
            'server' => Store::server(), 'documents' => Documents::allowed(), 'connections' => Connections::listPublic(),
            'scribe' => ['chart_open' => $pid > 0, 'encounter' => $encounter, 'offer_record' => $role === 'admin' || $role === 'clinician'],
            'self_update' => false]);

    case 'assistant-connect':
        $adminOnly();
        $key = Val::str($body['key'] ?? '');
        $email = $acceptKey($key);
        Store::savePracticeKey($key, $email);
        Http::json(200, ['ok' => true]);

    case 'assistant-chat':
        $pc = $practiceClient();
        if ($pc === null) {
            Http::json(401, ['ok' => false, 'code' => 'connect', 'error' => "An administrator needs to connect the practice's Grapheus account first."]);
        }
        $messages = Val::maps($body['messages'] ?? null);
        $snapshot = Assistant::snapshot($role, $userName, $pid, $encounter);
        $carry = [];
        for ($step = 0; $step < 3; $step++) {
            $r = $pc->call('POST', '/api/setup/chat', [
                'emr' => 'openemr', 'messages' => $messages, 'snapshot' => $snapshot,
            ], null, 180);
            if (($r['body']['ok'] ?? false) !== true) {
                if ($step === 0) {
                    Http::relay($r);
                }
                break;
            }
            $carry = $r['body'];
            $calls = [];
            $rest = [];
            foreach (Val::maps($r['body']['changes'] ?? null) as $c) {
                if (Val::str($c['op'] ?? '') === 'call_connection') {
                    $calls[] = $c;
                    continue;
                }
                $c['allowed'] = Assistant::allowed(Val::str($c['op'] ?? ''), $role);
                $rest[] = $c;
            }
            $carry['changes'] = $rest;
            if ($calls === []) {
                break;
            }
            $results = [];
            foreach ($calls as $c) {
                $results[] = Connections::use(Val::map($c['args'] ?? null));
            }
            $said = Val::str($r['body']['reply'] ?? '');
            $messages[] = ['role' => 'assistant', 'content' => $said !== '' ? $said : 'Using a saved connection.'];
            $messages[] = ['role' => 'user', 'content' => "CONNECTION RESULTS (no secrets in this text):\n" . (string) json_encode($results)
                . "\n\nAnswer from these results. Do not ask for a password, API key, or token. If a portal has no API, say the saved login is ready and what to look up. Repeat any setup changes that still need approval."];
            $snapshot = Assistant::snapshot($role, $userName, $pid, $encounter);
        }
        Http::json(200, $carry);

    case 'assistant-connection-save':
        Http::json(200, Connections::save($body, $userId));

    case 'assistant-connection-delete':
        Http::json(200, Connections::delete(Val::int($body['id'] ?? 0)));

    case 'assistant-find-patient':
        if (!Assistant::allowed('create_appointment', $role)) {
            Http::json(403, ['ok' => false, 'error' => 'Your role cannot schedule.']);
        }
        Http::json(200, ['ok' => true, 'patients' => Assistant::findPatients(Val::str($body['name'] ?? ''), Val::str($body['dob'] ?? ''))]);

    case 'assistant-apply':
        $results = [];
        $applied = 0;
        foreach (array_slice(Val::maps($body['changes'] ?? null), 0, 300) as $c) {
            $chosen = Val::int($c['pid'] ?? 0);
            try {
                $res = Assistant::apply(Val::str($c['op'] ?? ''), Val::map($c['args'] ?? null), $role, $userId, $chosen > 0 ? $chosen : null);
            } catch (\RuntimeException $e) {
                $res = ['ok' => false, 'error' => $e->getMessage()];
            }
            $applied += $res['ok'] ? 1 : 0;
            $results[] = $res;
        }
        $requestId = Val::int($body['requestId'] ?? 0);
        if ($requestId > 0) {
            $practiceClient()?->call('POST', '/api/setup/applied', ['requestId' => $requestId, 'applied' => $applied], null, 15);
        }
        Http::json(200, ['ok' => true, 'results' => $results, 'applied' => $applied]);

    case 'assistant-undo':
        Http::json(200, Assistant::undo(Val::int($body['logId'] ?? 0), $role));

    // The paperclip: a file into the chart that is open in OpenEMR right now (never another one).
    case 'assistant-doc-target':
        if (!Documents::allowed()) {
            Http::json(403, ['ok' => false, 'error' => 'Your OpenEMR role cannot add documents to a chart.']);
        }
        $cats = Documents::categories();
        Http::json(200, ['ok' => true, 'patient' => Documents::patient($pid), 'categories' => $cats, 'category' => Documents::defaultCategory($cats)]);

    case 'assistant-add-document':
        if (!Documents::allowed()) {
            Http::json(403, ['ok' => false, 'error' => 'Your OpenEMR role cannot add documents to a chart.']);
        }
        if ($pid <= 0 || Val::int($request->request->get('pid')) !== $pid) {
            Http::json(409, ['ok' => false, 'error' => 'A different chart is open in OpenEMR now. Check which patient is open, then attach the file again.']);
        }
        $file = $request->files->get('file');
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            Http::json(400, ['ok' => false, 'error' => 'The file did not arrive. Try again, or try a smaller file (15 MB at most).']);
        }
        Http::json(200, Documents::add($pid, $userId, Val::int($request->request->get('category')), $file->getPathname(), $file->getClientOriginalName(), (int) $file->getSize()));

    default:
        Http::json(404, ['ok' => false, 'error' => 'Unknown action.']);
}
