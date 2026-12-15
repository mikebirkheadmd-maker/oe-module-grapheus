<?php

/**
 * Practice connections for the Grapheus Assistant in any OpenEMR screen:
 * a payer portal (Availity, Optum), an API key, or an MCP.
 *
 * The secret is encrypted with OpenEMR's CryptoGen. It is never returned to
 * the browser or to the model. The assistant sees the name, kind, address
 * and username, and call_connection uses the secret only on this server.
 *
 * @package   Grapheus
 * @copyright Copyright (c) 2026 Exetazo Health
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Exetazo\Grapheus;

use OpenEMR\BC\ServiceContainer;

final class Connections
{
    public static function ensure(): void
    {
        Db::exec("CREATE TABLE IF NOT EXISTS `grapheus_connection` (
            `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `name` VARCHAR(80) NOT NULL,
            `kind` VARCHAR(12) NOT NULL,
            `url` VARCHAR(500) NOT NULL DEFAULT '',
            `username` VARCHAR(200) NOT NULL DEFAULT '',
            `secret_enc` TEXT NOT NULL,
            `header` VARCHAR(20) NOT NULL DEFAULT '',
            `note` VARCHAR(500) NOT NULL DEFAULT '',
            `created_by` BIGINT NOT NULL DEFAULT 0,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            UNIQUE KEY `grapheus_connection_name` (`name`)
        ) ENGINE = InnoDB");
    }

    /**
     * What the assistant and the menu may show. No secret.
     *
     * @return list<array<string, mixed>>
     */
    public static function listPublic(): array
    {
        self::ensure();
        $out = [];
        foreach (Db::all("SELECT id, name, kind, url, username, header, note, (secret_enc <> '') AS has_secret, updated_at FROM grapheus_connection ORDER BY name") as $r) {
            $out[] = [
                'id' => Val::int($r['id'] ?? 0),
                'name' => Val::str($r['name'] ?? ''),
                'kind' => Val::str($r['kind'] ?? ''),
                'url' => Val::str($r['url'] ?? ''),
                'username' => Val::str($r['username'] ?? ''),
                'header' => Val::str($r['header'] ?? ''),
                'note' => Val::str($r['note'] ?? ''),
                'has_secret' => Val::int($r['has_secret'] ?? 0) === 1,
                'updated_at' => Val::str($r['updated_at'] ?? ''),
            ];
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $in
     * @return array{ok: bool, error?: string}
     */
    public static function save(array $in, int $userId): array
    {
        self::ensure();
        $id = Val::int($in['id'] ?? 0);
        [$clean, $err] = self::clean($in, $id === 0);
        if ($err !== '') {
            return ['ok' => false, 'error' => $err];
        }
        $dup = Db::one("SELECT id FROM grapheus_connection WHERE name = ? AND id <> ?", [$clean['name'], $id]);
        if ($dup !== null) {
            return ['ok' => false, 'error' => 'A connection with that name already exists.'];
        }
        if ($id === 0) {
            Db::exec(
                "INSERT INTO grapheus_connection (name, kind, url, username, secret_enc, header, note, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())",
                [$clean['name'], $clean['kind'], $clean['url'], $clean['username'], self::encrypt($clean['secret']), $clean['header'], $clean['note'], $userId]
            );
            return ['ok' => true];
        }
        $row = Db::one("SELECT id, secret_enc FROM grapheus_connection WHERE id = ?", [$id]);
        if ($row === null) {
            return ['ok' => false, 'error' => 'That connection was not found.'];
        }
        $enc = trim($clean['secret']) === '' ? Val::str($row['secret_enc'] ?? '') : self::encrypt($clean['secret']);
        Db::exec(
            "UPDATE grapheus_connection SET name = ?, kind = ?, url = ?, username = ?, secret_enc = ?, header = ?, note = ?, updated_at = NOW() WHERE id = ?",
            [$clean['name'], $clean['kind'], $clean['url'], $clean['username'], $enc, $clean['header'], $clean['note'], $id]
        );
        return ['ok' => true];
    }

    /**
     * @return array{ok: bool, error?: string}
     */
    public static function delete(int $id): array
    {
        self::ensure();
        if (Db::one("SELECT id FROM grapheus_connection WHERE id = ?", [$id]) === null) {
            return ['ok' => false, 'error' => 'That connection was not found.'];
        }
        Db::exec("DELETE FROM grapheus_connection WHERE id = ?", [$id]);
        return ['ok' => true];
    }

    /**
     * Use a saved connection. The secret stays in this process.
     *
     * @param array<string, mixed> $in
     * @return array<string, mixed>
     */
    public static function use(array $in): array
    {
        self::ensure();
        $id = Val::int($in['id'] ?? 0);
        $name = Val::str($in['name'] ?? '');
        $row = $id > 0
            ? Db::one("SELECT * FROM grapheus_connection WHERE id = ?", [$id])
            : Db::one("SELECT * FROM grapheus_connection WHERE name = ?", [$name]);
        if ($row === null) {
            return ['error' => 'No saved connection with that name. Add it from the Grapheus menu → Connections. Do not ask for a password in the chat.'];
        }
        $secret = self::decrypt(Val::str($row['secret_enc'] ?? ''));
        if ($secret === '') {
            return ['error' => Val::str($row['name'] ?? '') . ' has no usable secret. Replace it under Connections.'];
        }
        $kind = Val::str($row['kind'] ?? '');
        if ($kind === 'portal') {
            return [
                'ready' => true,
                'kind' => 'portal',
                'name' => Val::str($row['name'] ?? ''),
                'url' => Val::str($row['url'] ?? ''),
                'username' => Val::str($row['username'] ?? ''),
                'secret_on_file' => true,
                'how' => 'The password stays on this server and is not in this result. Do not ask for it and do not claim you logged into the portal: there is no browser here. Tell the person the saved login is ready. If this place also has an API or an MCP, they can add that under Connections and you can pull the data.',
            ];
        }
        if ($kind === 'mcp') {
            return self::mcp($row, $secret, $in);
        }
        return self::api($row, $secret, $in);
    }

    /**
     * @param array<string, mixed> $in
     * @return array{0: array<string, string>, 1: string}
     */
    private static function clean(array $in, bool $creating): array
    {
        $kind = Val::str($in['kind'] ?? '');
        if (!in_array($kind, ['portal', 'api', 'mcp'], true)) {
            return [[], 'Pick a portal login, an API key, or an MCP.'];
        }
        $name = trim(Val::str($in['name'] ?? ''));
        if ($name === '' || strlen($name) > 80) {
            return [[], 'Give it a short name, such as Availity or Optum.'];
        }
        $url = self::https(Val::str($in['url'] ?? ''));
        if ($url === '') {
            return [[], 'The address must be an https URL, with no password in the address itself.'];
        }
        $username = substr(trim(Val::str($in['username'] ?? '')), 0, 200);
        $header = Val::str($in['header'] ?? '');
        if ($kind === 'portal') {
            $header = '';
            if ($username === '') {
                return [[], 'A portal login needs a username. The password is stored encrypted and is not shown again.'];
            }
        } elseif ($kind === 'mcp') {
            $header = 'bearer';
        } elseif (!in_array($header, ['bearer', 'x-api-key', 'basic'], true)) {
            return [[], 'Pick how the API expects the key: bearer, x-api-key, or basic.'];
        }
        if ($header === 'basic' && $username === '') {
            return [[], 'Basic auth needs a username.'];
        }
        $secret = Val::str($in['secret'] ?? '');
        if ($creating && trim($secret) === '') {
            return [[], 'A secret is required. It is not shown again, and it must not be pasted into the chat.'];
        }
        if (strlen($secret) > 8000) {
            return [[], 'That secret is too long.'];
        }
        return [[
            'name' => $name,
            'kind' => $kind,
            'url' => $url,
            'username' => $username,
            'header' => $header,
            'note' => substr(trim(Val::str($in['note'] ?? '')), 0, 500),
            'secret' => $secret,
        ], ''];
    }

    private static function https(string $url): string
    {
        $p = parse_url(trim($url));
        if (!is_array($p) || strtolower((string) ($p['scheme'] ?? '')) !== 'https' || empty($p['host'])) {
            return '';
        }
        if (isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment'])) {
            return '';
        }
        $host = strtolower((string) $p['host']);
        if (preg_match('/^[a-z0-9.-]+$/', $host) !== 1) {
            return '';
        }
        $path = (string) ($p['path'] ?? '');
        if ($path !== '' && (!str_starts_with($path, '/') || str_contains($path, '..'))) {
            return '';
        }
        $port = isset($p['port']) ? ':' . (int) $p['port'] : '';
        return 'https://' . $host . $port . rtrim($path, '/');
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $in
     * @return array<string, mixed>
     */
    private static function api(array $row, string $secret, array $in): array
    {
        $method = strtoupper(Val::str($in['method'] ?? 'GET'));
        if (!in_array($method, ['GET', 'POST'], true)) {
            return ['error' => 'method must be GET or POST.'];
        }
        $url = self::join(Val::str($row['url'] ?? ''), Val::str($in['path'] ?? '/'));
        if ($url === '') {
            return ['error' => 'That path is not allowed. It has to stay on the saved https address.'];
        }
        $headers = ['Accept: application/json, text/plain'];
        $header = Val::str($row['header'] ?? '');
        if ($header === 'basic') {
            $headers[] = 'Authorization: Basic ' . base64_encode(Val::str($row['username'] ?? '') . ':' . $secret);
        } elseif ($header === 'x-api-key') {
            $headers[] = 'X-API-Key: ' . $secret;
        } else {
            $headers[] = 'Authorization: Bearer ' . $secret;
        }
        $body = '';
        if ($method === 'POST') {
            $payload = $in['json'] ?? null;
            $body = is_string($payload) ? $payload : (string) json_encode(is_array($payload) ? $payload : new \stdClass());
            if (strlen($body) > 20000) {
                return ['error' => 'That request body is too large.'];
            }
            $headers[] = 'Content-Type: application/json';
        }
        $res = self::http($url, $method, $headers, $body);
        if (isset($res['error'])) {
            return $res;
        }
        return ['name' => Val::str($row['name'] ?? ''), 'url' => $url, 'status' => $res['status'], 'body' => self::redact($res['body'], $secret)];
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $in
     * @return array<string, mixed>
     */
    private static function mcp(array $row, string $secret, array $in): array
    {
        $mcp = Val::str($in['mcp'] ?? 'tools/list');
        if (!in_array($mcp, ['tools/list', 'tools/call'], true)) {
            return ['error' => 'mcp must be tools/list or tools/call.'];
        }
        $url = self::https(Val::str($row['url'] ?? ''));
        if ($url === '') {
            return ['error' => 'The saved MCP address is not a usable https URL.'];
        }
        $params = $mcp === 'tools/list'
            ? new \stdClass()
            : ['name' => Val::str($in['mcp_tool'] ?? ''), 'arguments' => is_array($in['mcp_args'] ?? null) ? $in['mcp_args'] : new \stdClass()];
        if ($mcp === 'tools/call' && ($params['name'] ?? '') === '') {
            return ['error' => 'tools/call needs mcp_tool.'];
        }
        $payload = (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $mcp, 'params' => $params]);
        $res = self::http($url, 'POST', ['Content-Type: application/json', 'Accept: application/json, text/event-stream', 'Authorization: Bearer ' . $secret], $payload);
        if (isset($res['error'])) {
            return $res;
        }
        return ['name' => Val::str($row['name'] ?? ''), 'status' => $res['status'], 'body' => self::redact($res['body'], $secret)];
    }

    private static function join(string $base, string $path): string
    {
        $base = self::https($base);
        $p = $base !== '' ? parse_url($base) : null;
        if (!is_array($p)) {
            return '';
        }
        $path = trim($path);
        if ($path === '') {
            $path = '/';
        }
        if (!str_starts_with($path, '/')) {
            $path = '/' . $path;
        }
        if (preg_match('#^/[A-Za-z0-9._~!$&\'()*+,;=:@%/-]*$#', $path) !== 1 || str_contains($path, '..')) {
            return '';
        }
        $basePath = (string) ($p['path'] ?? '');
        $port = isset($p['port']) ? ':' . (int) $p['port'] : '';
        return 'https://' . $p['host'] . $port . $basePath . ($path === '/' && $basePath !== '' ? '' : $path);
    }

    /**
     * @param list<string> $headers
     * @return array{status?: int, body?: string, error?: string}
     */
    private static function http(string $url, string $method, array $headers, string $body): array
    {
        if (!function_exists('curl_init')) {
            return ['error' => 'This server cannot make outbound calls.'];
        }
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_USERAGENT => 'Grapheus-OpenEMR',
        ];
        if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTPS')) {
            $opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
        }
        if ($body !== '' || $method === 'POST') {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($raw === false) {
            return ['error' => 'The call failed: ' . substr($err, 0, 200)];
        }
        return ['status' => $code, 'body' => (string) $raw];
    }

    private static function redact(string $body, string $secret): string
    {
        if ($secret !== '' && strlen($secret) >= 4) {
            $body = str_replace($secret, '[redacted]', $body);
        }
        return strlen($body) > 80000 ? substr($body, 0, 80000) . "\n[truncated]" : $body;
    }

    private static function encrypt(string $secret): string
    {
        return ServiceContainer::getCrypto()->encryptForDatabase($secret);
    }

    private static function decrypt(string $enc): string
    {
        if ($enc === '') {
            return '';
        }
        try {
            return ServiceContainer::getCrypto()->decryptFromDatabase($enc);
        } catch (\Throwable $e) {
            return '';
        }
    }
}
