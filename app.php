<?php
declare(strict_types=1);

$config = require __DIR__ . '/config.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.gc_maxlifetime', '86400');
    $requestHost = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    $requestHostName = strtolower((string) (parse_url('http://' . $requestHost, PHP_URL_HOST) ?: 'localhost'));
    $isLocalRequest = in_array($requestHostName, ['localhost', '127.0.0.1', '::1'], true);
    $forwardedProtocol = strtolower(trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
    $secureSession = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || $forwardedProtocol === 'https' || !$isLocalRequest;
    session_set_cookie_params([
        'httponly' => true,
        'secure' => $secureSession,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function db(): PDO
{
    static $pdo;
    global $config;

    if (!$pdo) {
        $pdo = app_connect_database($config);
    }

    return $pdo;
}

function app_connect_database(array $config): PDO
{
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];
    if (!empty($config['database_url'])) {
        $parts = parse_url((string) $config['database_url']);
        if (!is_array($parts) || empty($parts['host']) || empty($parts['path'])) {
            throw new RuntimeException('DATABASE_URL is not a valid PostgreSQL connection URL.');
        }
        parse_str((string) ($parts['query'] ?? ''), $query);
        $sslMode = (string) ($query['sslmode'] ?? 'require');
        $database = rawurldecode(ltrim((string) $parts['path'], '/'));
        $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s;sslmode=%s', $parts['host'], (int) ($parts['port'] ?? 5432), $database, $sslMode);
        $options[PDO::ATTR_EMULATE_PREPARES] = true;
        return new AssetTrackPdo($dsn, rawurldecode((string) ($parts['user'] ?? '')), rawurldecode((string) ($parts['pass'] ?? '')), $options);
    }

    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $config['db_host'], $config['db_port'], $config['db_name']);
    return new PDO($dsn, $config['db_user'], $config['db_password'], $options);
}

final class AssetTrackPdo extends PDO
{
    private ?string $lastInsertedTable = null;

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->rememberInsertTable($query);
        return parent::prepare(app_postgres_sql($query), $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->rememberInsertTable($query);
        $query = app_postgres_sql($query);
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    public function exec(string $statement): int|false
    {
        $this->rememberInsertTable($statement);
        return parent::exec(app_postgres_sql($statement));
    }

    public function lastInsertId(?string $name = null): string|false
    {
        if ($name === null && $this->lastInsertedTable !== null) $name = $this->lastInsertedTable . '_id_seq';
        return parent::lastInsertId($name);
    }

    private function rememberInsertTable(string $sql): void
    {
        if (preg_match('/^\s*INSERT\s+(?:IGNORE\s+)?INTO\s+["`]?([a-zA-Z_][a-zA-Z0-9_]*)/i', $sql, $match)) {
            $this->lastInsertedTable = strtolower($match[1]);
        }
    }
}

function app_postgres_sql(string $sql): string
{
    if (stripos($sql, 'FROM asset_handover_requests h') !== false) {
        $sql = preg_replace('/\bFOR UPDATE\s*;?\s*$/i', 'FOR UPDATE OF h, a, oldp, newp', $sql) ?? $sql;
    } elseif (stripos($sql, 'FROM stocktake_sessions s LEFT JOIN users u') !== false) {
        $sql = preg_replace('/\bFOR UPDATE\s*;?\s*$/i', 'FOR UPDATE OF s', $sql) ?? $sql;
    }
    $sql = preg_replace_callback('/"((?:[^"]|"")*)"/', static fn(array $m): string => "'" . str_replace("'", "''", str_replace('""', '"', $m[1])) . "'", $sql) ?? $sql;
    $sql = preg_replace('/`([^`]+)`/', '"$1"', $sql) ?? $sql;
    $sql = preg_replace('/\bINSERT\s+IGNORE\s+INTO\b/i', 'INSERT INTO', $sql, -1, $ignoreCount) ?? $sql;
    if ($ignoreCount > 0 && !preg_match('/\bON\s+CONFLICT\b/i', $sql)) $sql = rtrim(rtrim($sql), ';') . ' ON CONFLICT DO NOTHING';
    if (preg_match('/\bINSERT\s+INTO\s+(app_settings|google_signup_requests)\b/i', $sql, $insertMatch)
        && preg_match('/\bON\s+DUPLICATE\s+KEY\s+UPDATE\s+(.+)$/is', $sql, $updateMatch)) {
        $conflictColumn = strtolower($insertMatch[1]) === 'app_settings' ? 'setting_key' : 'email';
        $updates = preg_replace('/\bVALUES\(\s*([a-z_][a-z0-9_]*)\s*\)/i', 'EXCLUDED.$1', $updateMatch[1]) ?? $updateMatch[1];
        $sql = preg_replace('/\bON\s+DUPLICATE\s+KEY\s+UPDATE\s+.+$/is', 'ON CONFLICT (' . $conflictColumn . ') DO UPDATE SET ' . $updates, $sql) ?? $sql;
    }
    $sql = preg_replace('/\bCAST\(([^()]+)\s+AS\s+UNSIGNED\)/i', 'CAST($1 AS BIGINT)', $sql) ?? $sql;
    $sql = preg_replace('/\bYEAR\(([^()]+)\)/i', 'EXTRACT(YEAR FROM $1)::int', $sql) ?? $sql;
    $sql = preg_replace('/\bCURDATE\(\)/i', 'CURRENT_DATE', $sql) ?? $sql;
    $sql = preg_replace('/\bDATE_ADD\(\s*CURRENT_DATE\s*,\s*INTERVAL\s+(\d+)\s+DAY\s*\)/i', '(CURRENT_DATE + INTERVAL \'$1 days\')', $sql) ?? $sql;
    $sql = preg_replace('/\bDATE_SUB\(\s*NOW\(\)\s*,\s*INTERVAL\s+(\d+)\s+DAY\s*\)/i', '(CURRENT_TIMESTAMP - INTERVAL \'$1 days\')', $sql) ?? $sql;
    $sql = preg_replace('/\bLPAD\(\s*([a-z_][a-z0-9_.]*)\s*,/i', 'LPAD(($1)::text,', $sql) ?? $sql;
    $sql = preg_replace('/\bLIKE\b/i', 'ILIKE', $sql) ?? $sql;
    return app_postgres_functions($sql);
}

function app_postgres_functions(string $sql): string
{
    foreach (['IF', 'CONCAT', 'DATEDIFF'] as $function) {
        $offset = 0;
        while (($start = stripos($sql, $function . '(', $offset)) !== false) {
            $open = $start + strlen($function);
            $depth = 0;
            $quote = null;
            $end = null;
            for ($i = $open; $i < strlen($sql); $i++) {
                $char = $sql[$i];
                if ($quote !== null) {
                    if ($char === $quote && ($sql[$i - 1] ?? '') !== '\\') $quote = null;
                    continue;
                }
                if ($char === "'" || $char === '"') { $quote = $char; continue; }
                if ($char === '(') $depth++;
                if ($char === ')' && --$depth === 0) { $end = $i; break; }
            }
            if ($end === null) break;
            $inside = substr($sql, $open + 1, $end - $open - 1);
            $args = [];
            $argStart = 0;
            $innerDepth = 0;
            $quote = null;
            for ($i = 0; $i < strlen($inside); $i++) {
                $char = $inside[$i];
                if ($quote !== null) { if ($char === $quote && ($inside[$i - 1] ?? '') !== '\\') $quote = null; continue; }
                if ($char === "'" || $char === '"') { $quote = $char; continue; }
                if ($char === '(') $innerDepth++;
                elseif ($char === ')') $innerDepth--;
                elseif ($char === ',' && $innerDepth === 0) { $args[] = trim(substr($inside, $argStart, $i - $argStart)); $argStart = $i + 1; }
            }
            $args[] = trim(substr($inside, $argStart));
            if ($function === 'CONCAT') {
                $replacement = '(' . implode(' || ', $args) . ')';
            } elseif ($function === 'DATEDIFF' && count($args) === 2) {
                $replacement = '(CAST(' . $args[0] . ' AS date) - CAST(' . $args[1] . ' AS date))';
            } else {
                $replacement = count($args) === 3 ? '(CASE WHEN ' . $args[0] . ' THEN ' . $args[1] . ' ELSE ' . $args[2] . ' END)' : $function . '(' . $inside . ')';
            }
            $sql = substr($sql, 0, $start) . $replacement . substr($sql, $end + 1);
            $offset = $start + strlen($replacement);
        }
    }
    return $sql;
}

function e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function app_query_key(): string
{
    global $config;
    return hash('sha256', (string) ($config['query_encryption_key'] ?? ''), true);
}

function app_encrypt_query(array $params): string
{
    unset($params['x']);
    if (strlen((string) json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) > 12000) {
        throw new InvalidArgumentException('The query is too large.');
    }
    $nonce = random_bytes(12);
    $tag = '';
    $plain = json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', app_query_key(), OPENSSL_RAW_DATA, $nonce, $tag, 'assettrack-query-v1', 16);
    if ($cipher === false) {
        throw new RuntimeException('Unable to protect the query.');
    }
    return rtrim(strtr(base64_encode($nonce . $tag . $cipher), '+/', '-_'), '=');
}

function app_decrypt_query(string $token): array
{
    if ($token === '' || strlen($token) > 24000 || !preg_match('/^[A-Za-z0-9_-]+$/', $token)) {
        throw new InvalidArgumentException('Invalid query token.');
    }
    $binary = base64_decode(strtr($token, '-_', '+/') . str_repeat('=', (4 - strlen($token) % 4) % 4), true);
    if ($binary === false || strlen($binary) < 29) {
        throw new InvalidArgumentException('Invalid query token.');
    }
    $plain = openssl_decrypt(substr($binary, 28), 'aes-256-gcm', app_query_key(), OPENSSL_RAW_DATA, substr($binary, 0, 12), substr($binary, 12, 16), 'assettrack-query-v1');
    $params = $plain === false ? null : json_decode($plain, true);
    if (!is_array($params) || strlen($plain) > 12000) {
        throw new InvalidArgumentException('Invalid query token.');
    }
    return $params;
}

function app_query_url(array $params): string
{
    return 'index.php?x=' . rawurlencode(app_encrypt_query($params));
}

function encrypt_internal_links_output(string $html): string
{
    $html = preg_replace_callback('/\b(href|action)=((["\']))([^"\']*index\.php\?[^"\']*)\3/i', static function (array $match): string {
        $url = html_entity_decode($match[4], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (!preg_match('~^(?:\./)?index\.php\?([^#]*)(#.*)?$~i', $url, $parts)) return $match[0];
        $params = [];
        parse_str($parts[1], $params);
        if (!$params || isset($params['x'])) return $match[0];
        try { $sealed = app_query_url($params) . ($parts[2] ?? ''); } catch (Throwable $error) { return $match[0]; }
        $rewritten = $match[1] . '=' . $match[3] . e($sealed) . $match[3];
        if (strtolower($match[1]) === 'href' && str_contains($match[0], 'index.php?')) {
            $routePage = is_scalar($params['page'] ?? null) ? (string) ($params['page'] ?? 'dashboard') : 'dashboard';
            $routeReport = is_scalar($params['report'] ?? null) ? (string) ($params['report'] ?? '') : '';
            $rewritten .= ' data-route-page="' . e($routePage) . '" data-route-report="' . e($routeReport) . '"';
        }
        return $rewritten;
    }, $html) ?? $html;

    return preg_replace_callback('/<form\b(?=[^>]*\bmethod\s*=\s*(["\'])?get\1?)[^>]*>/i', static function (array $match): string {
        if (preg_match('/\baction\s*=/i', $match[0])) return $match[0];
        return substr($match[0], 0, -1) . ' action="index.php">';
    }, $html) ?? $html;
}

function public_asset_url(string $filename): string
{
    $filename = basename($filename);
    $scriptDirectory = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/.');
    $assetDirectory = __DIR__;
    if (!is_file($assetDirectory . DIRECTORY_SEPARATOR . $filename)
        && is_file(__DIR__ . DIRECTORY_SEPARATOR . 'asset_tracking' . DIRECTORY_SEPARATOR . $filename)) {
        $assetDirectory .= DIRECTORY_SEPARATOR . 'asset_tracking';
        $assetPath = ($scriptDirectory === '' ? '' : $scriptDirectory) . '/asset_tracking/' . rawurlencode($filename);
    } else {
        $assetPath = ($scriptDirectory === '' ? '' : $scriptDirectory) . '/' . rawurlencode($filename);
    }

    $mtime = @filemtime($assetDirectory . DIRECTORY_SEPARATOR . $filename);
    return $assetPath . ($mtime === false ? '' : '?v=' . $mtime);
}

function google_auth_callback_uri(): string
{
    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    if (!preg_match('/^[a-zA-Z0-9.\-:\[\]]+$/', $host)) $host = 'localhost';
    $hostName = strtolower((string) (parse_url('http://' . $host, PHP_URL_HOST) ?: 'localhost'));
    $isLocal = in_array($hostName, ['localhost', '127.0.0.1', '::1'], true);
    $isHttps = !empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off';
    $scheme = $isLocal ? ($isHttps ? 'https' : 'http') : 'https';
    $scriptDirectory = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/.');
    return $scheme . '://' . $host . ($scriptDirectory === '' ? '' : $scriptDirectory) . '/google_auth.php?action=callback';
}

function redirect(string $url): void
{
    $rowReturn = (string) ($_SERVER['HTTP_X_ASSETTRACK_ROW_RETURN'] ?? '');
    if ($rowReturn !== '' && str_starts_with($rowReturn, '/') && !str_starts_with($rowReturn, '//')) {
        $returnPath = parse_url($rowReturn, PHP_URL_PATH) ?: '';
        $targetPath = parse_url($url, PHP_URL_PATH) ?: '';
        if ($targetPath !== '' && !str_starts_with($targetPath, '/')) {
            $targetPath = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? ''))), '/') . '/' . $targetPath;
        }
        $returnQuery = [];
        $targetQuery = [];
        parse_str((string) parse_url($rowReturn, PHP_URL_QUERY), $returnQuery);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $targetQuery);
        $returnPage = $returnQuery['page'] ?? 'dashboard';
        $targetPage = $targetQuery['page'] ?? 'dashboard';
        if ($returnPath === $targetPath && $returnPage === $targetPage) {
            $url = $rowReturn;
        }
    }
    $redirectPath = (string) (parse_url($url, PHP_URL_PATH) ?: '');
    $redirectQuery = (string) (parse_url($url, PHP_URL_QUERY) ?: '');
    if ($redirectQuery !== '' && preg_match('~(?:^|/)index\.php$~i', $redirectPath)) {
        $redirectParams = [];
        parse_str($redirectQuery, $redirectParams);
        if ($redirectParams && !isset($redirectParams['x'])) $url = app_query_url($redirectParams);
    }
    header('Location: ' . $url);
    exit;
}

function flash(string $key, ?string $message = null): ?string
{
    if ($message !== null) {
        $_SESSION['flash'][$key] = $message;
        return null;
    }

    $value = $_SESSION['flash'][$key] ?? null;
    unset($_SESSION['flash'][$key]);
    return $value;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

function verify_csrf(): void
{
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals(csrf_token(), $token)) {
        http_response_code(400);
        exit('Invalid request token. Please go back, refresh the page, and try again.');
    }
}

function current_user(): ?array
{
    if (empty($_SESSION['user']) || !is_array($_SESSION['user'])) {
        return null;
    }

    $allowedDurations = array_keys(session_timeout_options());
    $timeoutMinutes = (int) app_setting('session_timeout_minutes', '480');
    if (!in_array($timeoutMinutes, $allowedDurations, true)) {
        $timeoutMinutes = 480;
    }

    $now = time();
    $lastActivity = filter_var($_SESSION['last_activity'] ?? null, FILTER_VALIDATE_INT);
    if ($lastActivity !== false && $lastActivity !== null && $now - $lastActivity >= $timeoutMinutes * 60) {
        $_SESSION = ['session_expired' => true];
        session_regenerate_id(true);
        return null;
    }

    $_SESSION['last_activity'] = $now;
    return $_SESSION['user'];
}

function session_timeout_options(): array
{
    return [
        15 => '15 minutes',
        30 => '30 minutes',
        60 => '1 hour',
        120 => '2 hours',
        240 => '4 hours',
        480 => '8 hours',
        720 => '12 hours',
        1440 => '24 hours',
    ];
}

function require_auth(): void
{
    $user = current_user();
    if (!$user) {
        redirect('login.php');
    }
    $stmt = db()->prepare(
        'SELECT u.id, u.name, u.email, u.is_active, r.id AS role_id, r.name AS role_name
         FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = :id'
    );
    $stmt->execute(['id' => $user['id']]);
    $freshUser = $stmt->fetch();
    if (!$freshUser || (int) $freshUser['is_active'] !== 1) {
        $_SESSION = [];
        session_destroy();
        redirect('login.php');
    }
    $permissions = db()->prepare(
        'SELECT p.privilege_key FROM role_privileges rp
         JOIN privileges p ON p.id = rp.privilege_id WHERE rp.role_id = :role_id'
    );
    $permissions->execute(['role_id' => $freshUser['role_id']]);
    $_SESSION['user'] = [
        'id' => (int) $freshUser['id'],
        'name' => $freshUser['name'],
        'email' => $freshUser['email'],
        'role_id' => (int) $freshUser['role_id'],
        'role' => $freshUser['role_name'],
        'privileges' => $permissions->fetchAll(PDO::FETCH_COLUMN),
    ];
}

function has_privilege(string $privilege): bool
{
    return in_array($privilege, current_user()['privileges'] ?? [], true);
}

function can_approve_own_requests(): bool
{
    return has_privilege('roles.manage');
}

function app_setting(string $key, string $default = ''): string
{
    static $settings = [];
    if (!array_key_exists($key, $settings)) {
        $stmt = db()->prepare('SELECT setting_value FROM app_settings WHERE setting_key=:key');
        $stmt->execute(['key' => $key]);
        $value = $stmt->fetchColumn();
        $settings[$key] = $value === false ? $default : (string) $value;
    }
    return $settings[$key];
}

function asset_optional_field_labels(): array
{
    return [
        'serial_number' => 'Serial number',
        'person_id' => 'Assigned person',
        'purchase_date' => 'Purchase date',
        'supplier_name' => 'Supplier',
        'purchase_order' => 'Purchase order / invoice reference',
        'purchase_cost' => 'Purchase cost',
        'warranty_expiry' => 'Warranty expiry',
        'useful_life_months' => 'Useful life (months)',
        'notes' => 'Notes',
    ];
}

function asset_required_field_keys(): array
{
    $decoded = json_decode(app_setting('asset_required_fields', '[]'), true);
    if (!is_array($decoded)) {
        return [];
    }
    return array_values(array_intersect(array_keys(asset_optional_field_labels()), $decoded));
}

function require_privilege(string $privilege): void
{
    if (!has_privilege($privilege)) {
        http_response_code(403);
        exit('You do not have permission to perform this action.');
    }
}

function audit(PDO $pdo, string $entity, int $entityId, string $action, string $summary, array $details = []): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO audit_log (actor_id, entity_type, entity_id, action, summary, details_json)
         VALUES (:actor_id, :entity_type, :entity_id, :action, :summary, :details_json)'
    );
    $stmt->execute([
        'actor_id' => current_user()['id'] ?? null,
        'entity_type' => $entity,
        'entity_id' => $entityId,
        'action' => $action,
        'summary' => $summary,
        'details_json' => json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
    ]);
}

function audit_details(?string $encoded): string
{
    if (!$encoded) {
        return '';
    }
    $details = json_decode($encoded, true);
    if (!is_array($details)) {
        return '';
    }
    return e(json_encode($details, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

function asset_history_details(string $encoded, array $peopleById = [], array $locationsById = []): string
{
    $details = json_decode($encoded, true);
    if (!is_array($details)) return '<p class="muted">No additional details were recorded.</p>';

    $labels = [
        'before' => 'Previous details', 'after' => 'Updated details', 'request' => 'Requested changes',
        'reason' => 'Reason', 'review_note' => 'Reviewer note', 'decision_note' => 'Reviewer note',
        'notes' => 'Notes', 'status' => 'Asset status', 'person_id' => 'Assigned to',
        'location_id' => 'Location', 'old_person_id' => 'Previous assignee', 'new_person_id' => 'New assignee',
        'old_location_id' => 'Previous location', 'new_location_id' => 'New location',
        'serial_number' => 'Serial number', 'category' => 'Category', 'name' => 'Asset name',
        'supplier_name' => 'Supplier', 'purchase_order' => 'Purchase order / invoice',
        'purchase_cost' => 'Purchase cost', 'purchase_date' => 'Purchase date',
        'warranty_expiry' => 'Warranty expiry', 'useful_life_months' => 'Useful life',
        'issue' => 'Issue', 'vendor' => 'Service provider', 'completion_notes' => 'Completion notes',
        'cost' => 'Cost', 'department_name' => 'Department', 'department_id' => 'Department',
        'requested_by' => 'Requested by user ID', 'approved_by' => 'Approved by user ID',
        'reviewer_id' => 'Reviewer user ID', 'approved_at' => 'Approved at', 'created_by' => 'Created by user ID',
    ];
    $format = static function ($key, $value) use (&$format, $labels, $peopleById, $locationsById): string {
        $label = $labels[$key] ?? ucwords(str_replace('_', ' ', (string) $key));
        if (is_array($value)) {
            $inner = '';
            foreach ($value as $childKey => $childValue) $inner .= $format($childKey, $childValue);
            return '<section class="asset-history-change-group"><h4>' . e($label) . '</h4>' . $inner . '</section>';
        }
        if (in_array($key, ['person_id', 'old_person_id', 'new_person_id'], true)) {
            $value = (int) $value > 0 ? ($peopleById[(int) $value] ?? 'Person record #' . (int) $value) : 'Not assigned';
        } elseif (in_array($key, ['location_id', 'old_location_id', 'new_location_id'], true)) {
            $value = (int) $value > 0 ? ($locationsById[(int) $value] ?? 'Location record #' . (int) $value) : 'Not set';
        } elseif ($key === 'useful_life_months' && $value !== '' && $value !== null) {
            $value = $value . ' months';
        } elseif ($value === null || $value === '') {
            $value = 'Not provided';
        } elseif ($key === 'status' && is_string($value)) {
            $value = ucwords(str_replace('_', ' ', $value));
        }
        return '<div class="asset-history-change"><dt>' . e($label) . '</dt><dd>' . nl2br(e((string) $value)) . '</dd></div>';
    };

    $html = '';
    foreach ($details as $key => $value) {
        if (in_array($key, ['asset_id', 'request_id', 'transfer_id', 'maintenance_id'], true)) continue;
        $html .= $format($key, $value);
    }
    return $html !== '' ? '<dl class="asset-history-changes">' . $html . '</dl>' : '<p class="muted">No additional details were recorded.</p>';
}

function schema_upgrade_error(PDOException $exception): bool
{
    return $exception->getCode() === '42S02'
        || (isset($exception->errorInfo[1]) && in_array((int) $exception->errorInfo[1], [1054, 1146], true));
}

function pagination_state(int $total, string $key, int $perPage = 25): array
{
    $totalPages = max(1, (int) ceil($total / $perPage));
    $rawPage = $_GET[$key] ?? 1;
    $requestedPage = is_scalar($rawPage) ? filter_var($rawPage, FILTER_VALIDATE_INT) : false;
    $page = min($totalPages, max(1, $requestedPage === false ? 1 : $requestedPage));

    return [
        'page' => $page,
        'per_page' => $perPage,
        'offset' => ($page - 1) * $perPage,
        'total' => $total,
        'total_pages' => $totalPages,
        'first' => $total > 0 ? (($page - 1) * $perPage) + 1 : 0,
        'last' => min($page * $perPage, $total),
    ];
}

function pagination_controls(array $state, string $key, string $label = 'records'): void
{
    $query = [];
    foreach ($_GET as $name => $value) {
        if (is_string($name) && (is_string($value) || is_numeric($value))) {
            $query[$name] = (string) $value;
        }
    }
    ?>
    <nav class="pagination" aria-label="Pagination">
        <span class="pagination-summary">Showing <?= e($state['first']) ?>–<?= e($state['last']) ?> of <?= e($state['total']) ?> <?= e($label) ?></span>
        <div class="pagination-actions">
            <?php foreach ([
                ['page' => max(1, $state['page'] - 1), 'text' => 'Previous', 'disabled' => $state['page'] <= 1],
                ['page' => min($state['total_pages'], $state['page'] + 1), 'text' => 'Next', 'disabled' => $state['page'] >= $state['total_pages']],
            ] as $link): ?>
                <?php if ($link['disabled']): ?><span class="pagination-button disabled" aria-disabled="true"><?= e($link['text']) ?></span>
                <?php else:
                    $linkQuery = $query;
                    $linkQuery[$key] = (string) $link['page'];
                    $url = 'index.php?' . http_build_query($linkQuery);
                    ?><a class="pagination-button" href="<?= e($url) ?>" data-ajax-link><?= e($link['text']) ?></a>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
    </nav>
    <?php
}

function render_custodian_dashboard(PDO $pdo, int $personId, bool $standalone = true): void
{
    $assetStmt = $pdo->prepare('SELECT a.id, a.asset_tag, a.name, a.category, a.status, l.name AS location_name, transfer.id AS pending_transfer_id, transfer.reason AS pending_transfer_reason, transfer.initiated_at AS pending_transfer_at, destination.name AS pending_destination FROM assets a JOIN locations l ON l.id=a.location_id LEFT JOIN department_asset_transfers transfer ON transfer.id=(SELECT dt.id FROM department_asset_transfers dt WHERE dt.asset_id=a.id AND dt.status="Pending" ORDER BY dt.initiated_at DESC LIMIT 1) LEFT JOIN departments destination ON destination.id=transfer.destination_department_id WHERE a.person_id=:person_id ORDER BY a.status, a.asset_tag');
    $assetStmt->execute(['person_id' => $personId]);
    $myAssets = $assetStmt->fetchAll();
    $receivingDepartments = $pdo->query('SELECT d.id, d.name, l.name AS location_name FROM departments d LEFT JOIN locations l ON l.id=d.location_id WHERE d.is_active=1 AND d.can_receive_retirement_requests=1 ORDER BY l.name, d.name')->fetchAll();
    $incomingStmt = $pdo->prepare('SELECT t.id, t.asset_id, t.reason, t.asset_status_at_initiation, t.initiated_at, a.asset_tag, a.name AS asset_name, a.status AS current_asset_status, sender.name AS sender_name, d.name AS destination_name FROM department_asset_transfers t JOIN assets a ON a.id=t.asset_id JOIN people sender ON sender.id=t.from_person_id JOIN departments d ON d.id=t.destination_department_id WHERE t.destination_department_id=(SELECT p.department_id FROM people p WHERE p.id=:person_id) AND t.status="Pending" ORDER BY t.initiated_at');
    $incomingStmt->execute(['person_id' => $personId]);
    $incomingDepartmentTransfers = $incomingStmt->fetchAll();
    $incomingStmt = $pdo->prepare('SELECT h.id, h.reason, h.created_at, a.asset_tag, a.name AS asset_name, fromp.name AS from_name FROM asset_handover_requests h JOIN assets a ON a.id=h.asset_id JOIN people fromp ON fromp.id=h.from_person_id WHERE h.to_person_id=:person_id AND h.status="Pending" ORDER BY h.created_at DESC');
    $incomingStmt->execute(['person_id' => $personId]);
    $incomingHandovers = $incomingStmt->fetchAll();
    $outgoingStmt = $pdo->prepare('SELECT h.id, h.created_at, a.asset_tag, a.name AS asset_name, top.name AS to_name FROM asset_handover_requests h JOIN assets a ON a.id=h.asset_id JOIN people top ON top.id=h.to_person_id WHERE h.from_person_id=:person_id AND h.status="Pending" ORDER BY h.created_at DESC');
    $outgoingStmt->execute(['person_id' => $personId]);
    $outgoingHandovers = $outgoingStmt->fetchAll();
    $targetStmt = $pdo->prepare('SELECT p.id, p.name FROM people p JOIN users u ON u.id=p.user_id JOIN people sender ON sender.id=:sender_person_id WHERE p.is_active=1 AND u.is_active=1 AND p.id<>:person_id AND p.department_id IS NOT NULL AND p.department_id=sender.department_id ORDER BY p.name');
    $targetStmt->execute(['person_id' => $personId, 'sender_person_id' => $personId]);
    $handoverTargets = $targetStmt->fetchAll();
    $outgoingTransfersStmt = $pdo->prepare('SELECT t.id, t.initiated_at, t.reason, a.asset_tag, a.name AS asset_name, a.status AS current_asset_status, d.name AS destination_name FROM department_asset_transfers t JOIN assets a ON a.id=t.asset_id JOIN departments d ON d.id=t.destination_department_id WHERE t.from_person_id=:person_id AND t.status="Pending" ORDER BY t.initiated_at DESC');
    $outgoingTransfersStmt->execute(['person_id' => $personId]);
    $outgoingDepartmentTransfers = $outgoingTransfersStmt->fetchAll();
    $canManageAssigned = has_privilege('assets.custodian');
    ?>
    <?php if ($standalone): ?><section class="dashboard-hero custodian-dashboard-hero"><div class="hero-copy"><span class="eyebrow">YOUR WORKSPACE</span><h1>My equipment</h1><p>See the equipment assigned to you, send an item to a receiving department, or respond to colleague handovers.</p></div><div class="custodian-summary"><strong><?= e(count($myAssets)) ?></strong><span>asset<?= count($myAssets) === 1 ? '' : 's' ?> assigned to you</span></div></section><?php endif; ?>
    <?php if ($incomingDepartmentTransfers): ?><section class="panel incoming-handovers-panel department-transfer-inbox"><div class="panel-head"><div><h2>Assets sent to your department</h2><span class="panel-caption">Only requests addressed to your linked department appear here. Accept receipt to record custody at this location.</span></div><span class="badge pending"><?= e(count($incomingDepartmentTransfers)) ?> awaiting receipt</span></div><div class="table-wrap"><table><thead><tr><th>Transfer note</th><th>Asset / current status</th><th>Sent by</th><th>Reason</th><th>Initiated</th><th>Receipt</th></tr></thead><tbody><?php foreach ($incomingDepartmentTransfers as $transfer): ?><tr><td><a href="index.php?page=asset_transfer_note&amp;id=<?= e($transfer['id']) ?>"><strong>TRF-<?= e(date('Y', strtotime($transfer['initiated_at']))) ?>-<?= e(str_pad((string) $transfer['id'], 6, '0', STR_PAD_LEFT)) ?></strong></a></td><td><strong><?= e($transfer['asset_tag']) ?></strong><br><?= e($transfer['asset_name']) ?><br><span class="badge"><?= e($transfer['current_asset_status']) ?></span></td><td><?= e($transfer['sender_name']) ?></td><td><?= e($transfer['reason']) ?></td><td><?= e($transfer['initiated_at']) ?></td><td><form method="post" class="handover-response-form"><?= csrf_field() ?><input type="hidden" name="action" value="respond_department_asset_transfer"><input type="hidden" name="transfer_id" value="<?= e($transfer['id']) ?>"><input name="response_note" maxlength="1000" required placeholder="Required receipt decision note" aria-label="Required receipt note for <?= e($transfer['asset_tag']) ?>"><div class="form-actions"><button type="submit" name="decision" value="Accepted">Accept receipt</button><button type="submit" class="button secondary" name="decision" value="Declined">Decline</button></div></form></td></tr><?php endforeach; ?></tbody></table></div></section><?php endif; ?>
    <?php if ($incomingHandovers): ?><section class="panel incoming-handovers-panel"><div class="panel-head"><div><h2>Handover requests for you</h2><span class="panel-caption">Accept to confirm custody and add the change to assignment history.</span></div><span class="badge pending"><?= e(count($incomingHandovers)) ?> waiting</span></div><div class="table-wrap"><table><thead><tr><th>Asset</th><th>From</th><th>Reason</th><th>Requested</th><th>Your response</th></tr></thead><tbody><?php foreach ($incomingHandovers as $handover): ?><tr><td><strong><?= e($handover['asset_tag']) ?></strong><br><?= e($handover['asset_name']) ?></td><td><?= e($handover['from_name']) ?></td><td><?= e($handover['reason']) ?></td><td><?= e($handover['created_at']) ?></td><td><form method="post" class="handover-response-form"><?= csrf_field() ?><input type="hidden" name="action" value="respond_asset_handover"><input type="hidden" name="return_page" value="dashboard"><input type="hidden" name="request_id" value="<?= e($handover['id']) ?>"><input name="response_note" maxlength="1000" required placeholder="Required acceptance or decline note" aria-label="Required handover response note for <?= e($handover['asset_tag']) ?>"><div class="form-actions"><button type="submit" name="decision" value="Accepted">Accept</button><button type="submit" class="button secondary" name="decision" value="Declined">Decline</button></div></form></td></tr><?php endforeach; ?></tbody></table></div></section><?php endif; ?>
    <section class="panel my-equipment-panel"><div class="panel-head"><div><h2>Equipment assigned to me</h2><span class="panel-caption">Sending an item to a department creates a transfer note. It stays assigned to you until receipt is accepted.</span></div></div><?php if (!$myAssets): ?><div class="panel-body"><p class="muted">No assets are currently assigned to your People record. Contact an administrator if this looks wrong.</p></div><?php else: ?><div class="table-wrap"><table><thead><tr><th>Asset</th><th>Location</th><th>Status</th><?php if ($canManageAssigned): ?><th>Actions</th><?php endif; ?></tr></thead><tbody><?php foreach ($myAssets as $asset): ?><tr><td><strong><?= e($asset['asset_tag']) ?></strong><br><?= e($asset['name']) ?><br><span class="muted"><?= e($asset['category']) ?></span></td><td><?= e($asset['location_name']) ?></td><td><span class="badge <?= e(strtolower(str_replace(' ', '-', $asset['status']))) ?>"><?= e($asset['status']) ?></span></td><?php if ($canManageAssigned): ?><td><details class="custodian-asset-actions"><summary>Manage asset</summary><div class="custodian-action-stack"><?php if (!in_array($asset['status'], ['Retired', 'Bad'], true)): ?><?php if ($asset['pending_transfer_id']): ?><div class="pending-retirement-card"><div class="pending-retirement-heading"><strong>Sent to <?= e($asset['pending_destination']) ?></strong><span class="badge pending">Awaiting receipt</span></div><p><?= e($asset['pending_transfer_reason']) ?></p><small class="muted">Transfer note TRF-<?= e(date('Y', strtotime($asset['pending_transfer_at']))) ?>-<?= e(str_pad((string) $asset['pending_transfer_id'], 6, '0', STR_PAD_LEFT)) ?> · initiated <?= e($asset['pending_transfer_at']) ?></small><button type="button" class="button secondary" data-open-recall-dialog="department-transfer-recall-dialog" data-transfer-id="<?= e($asset['pending_transfer_id']) ?>" data-asset-id="<?= e($asset['id']) ?>">Recall transfer</button></div><?php else: ?><?php if ($receivingDepartments): ?><form method="post" class="custodian-action-form retirement-request-form department-transfer-form"><?= csrf_field() ?><input type="hidden" name="action" value="create_department_asset_transfer"><input type="hidden" name="asset_id" value="<?= e($asset['id']) ?>"><input type="hidden" name="return_page" value="dashboard"><label>Department receiving this asset<select name="department_id" required data-searchable-select data-search-placeholder="Search departments"><option value="">Choose a department</option><?php foreach ($receivingDepartments as $destination): ?><option value="<?= e($destination['id']) ?>"><?= e($destination['name'] . ($destination['location_name'] ? ' · ' . $destination['location_name'] : '')) ?></option><?php endforeach; ?></select></label><label>Reason for sending<textarea name="reason" required maxlength="2000" placeholder="Describe the fault, damage, or why this item needs assessment"></textarea></label><button type="submit">Create transfer note</button><small class="muted">The receiving department will see this request and confirm when the asset arrives.</small></form><?php else: ?><p class="muted">No active departments are enabled to receive assets. Contact an administrator.</p><?php endif; ?><?php endif; ?><?php endif; ?><?php if (!$asset['pending_transfer_id'] && !in_array($asset['status'], ['Retired', 'Bad'], true)): ?><details class="colleague-handover-details"><summary>Hand over to a colleague</summary><?php if ($handoverTargets): ?><form method="post" class="custodian-action-form"><?= csrf_field() ?><input type="hidden" name="action" value="create_asset_handover"><input type="hidden" name="return_page" value="dashboard"><input type="hidden" name="asset_id" value="<?= e($asset['id']) ?>"><label>Colleague<select name="to_person_id" required data-searchable-select data-search-placeholder="Search linked people"><option value="">Choose a person</option><?php foreach ($handoverTargets as $target): ?><option value="<?= e($target['id']) ?>"><?= e($target['name']) ?></option><?php endforeach; ?></select></label><label>Reason<input name="reason" required maxlength="1000" placeholder="Reason for handover"></label><button type="submit" class="button secondary">Send colleague handover</button></form><?php else: ?><p class="muted">No other active linked colleagues are assigned to your department. Set their department on the People page and link their account in Settings.</p><?php endif; ?></details><?php endif; ?></div></details></td><?php endif; ?></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
    <?php if ($outgoingDepartmentTransfers): ?><section class="panel outgoing-handovers-panel"><div class="panel-head"><div><h2>Waiting for department receipt</h2><span class="panel-caption">These assets remain assigned to you until an authorized person accepts receipt.</span></div></div><div class="table-wrap"><table><thead><tr><th>Transfer note</th><th>Asset</th><th>Destination</th><th>Reason</th><th>Initiated</th><th>Current status</th></tr></thead><tbody><?php foreach ($outgoingDepartmentTransfers as $transfer): ?><tr><td><a href="index.php?page=asset_transfer_note&amp;id=<?= e($transfer['id']) ?>">TRF-<?= e(date('Y', strtotime($transfer['initiated_at']))) ?>-<?= e(str_pad((string) $transfer['id'], 6, '0', STR_PAD_LEFT)) ?></a></td><td><strong><?= e($transfer['asset_tag']) ?></strong><br><?= e($transfer['asset_name']) ?></td><td><?= e($transfer['destination_name']) ?></td><td><?= e($transfer['reason']) ?></td><td><?= e($transfer['initiated_at']) ?></td><td><?= e($transfer['current_asset_status']) ?> · Awaiting receipt</td></tr><?php endforeach; ?></tbody></table></div></section><?php endif; ?>
    <?php if ($outgoingDepartmentTransfers): ?><dialog class="recall-dialog" id="department-transfer-recall-dialog" aria-labelledby="department-transfer-recall-title"><form method="post" class="recall-dialog-form"><?= csrf_field() ?><input type="hidden" name="action" value="recall_department_asset_transfer"><input type="hidden" name="return_page" value="dashboard"><input type="hidden" name="asset_id"><input type="hidden" name="transfer_id"><div class="recall-dialog-mark" aria-hidden="true">↩</div><span class="eyebrow">PENDING DEPARTMENT TRANSFER</span><h2 id="department-transfer-recall-title">Recall this transfer?</h2><p>You can recall it only while the receiving department has not accepted or declined. The asset will stay assigned to you.</p><label>Reason for recall <span aria-hidden="true">*</span><textarea name="recall_note" required minlength="3" maxlength="1000" placeholder="Explain why you are recalling the transfer."></textarea></label><div class="recall-dialog-actions"><button type="button" class="button secondary" data-close-recall-dialog>Keep transfer</button><button type="submit" class="button danger">Recall transfer</button></div></form></dialog><?php endif; ?><?php if ($outgoingHandovers): ?><section class="panel outgoing-handovers-panel"><div class="panel-head"><div><h2>Waiting for colleague acceptance</h2><span class="panel-caption">The asset remains assigned to you until the recipient accepts.</span></div></div><div class="table-wrap"><table><thead><tr><th>Asset</th><th>Sent to</th><th>Requested</th><th>Status</th></tr></thead><tbody><?php foreach ($outgoingHandovers as $handover): ?><tr><td><strong><?= e($handover['asset_tag']) ?></strong><br><?= e($handover['asset_name']) ?></td><td><?= e($handover['to_name']) ?></td><td><?= e($handover['created_at']) ?></td><td><span class="badge pending">Awaiting acceptance</span></td></tr><?php endforeach; ?></tbody></table></div></section><?php endif; ?>
    <?php
}

function menu_icon(string $name): string
{
    $paths = [
        'dashboard' => '<path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-6v-7h-4v7H4a1 1 0 0 1-1-1z"/>',
        'assets' => '<rect x="4" y="4" width="6" height="6" rx="1"/><rect x="14" y="4" width="6" height="6" rx="1"/><rect x="4" y="14" width="6" height="6" rx="1"/><rect x="14" y="14" width="6" height="6" rx="1"/>',
        'add' => '<path d="M12 5v14M5 12h14"/>',
        'stocktake' => '<path d="M8 4h8l2 2h2v14H4V6h2z"/><path d="M8 11h8M8 15h8"/>',
        'reports' => '<path d="M4 19V5M4 19h17"/><path d="M8 16v-5M13 16V7M18 16v-8"/>',
        'warranty' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'maintenance' => '<path d="M14 7a5 5 0 0 0-6.6 6.6L3 18l3 3 4.4-4.4A5 5 0 0 0 17 10l-3 3-3-3z"/><path d="m14 4 6 6"/>',
        'assignment' => '<path d="M7 7h13l-3-3M17 17H4l3 3"/>',
        'check' => '<path d="m5 12 4 4L19 6"/>',
        'location' => '<path d="M20 10c0 5-8 11-8 11S4 15 4 10a8 8 0 1 1 16 0Z"/><circle cx="12" cy="10" r="2.5"/>',
        'people' => '<path d="M16 20v-1.5a4.5 4.5 0 0 0-4.5-4.5h-3A4.5 4.5 0 0 0 4 18.5V20"/><circle cx="10" cy="7" r="3.5"/><path d="M16 4.2a3.5 3.5 0 0 1 0 6.8M20 20v-1.5a4.5 4.5 0 0 0-3-4.25"/>',
        'audit' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3.5 2"/>',
        'user' => '<circle cx="12" cy="8" r="3.5"/><path d="M5 20a7 7 0 0 1 14 0z"/>',
        'roles' => '<path d="M12 3 20 6v5c0 5-3.5 8-8 10-4.5-2-8-5-8-10V6z"/><path d="m9 12 2 2 4-4"/>',
        'categories' => '<path d="M4 4h7v7H4zM13 4h7v7h-7zM4 13h7v7H4zM13 13h7v7h-7z"/>',
        'settings' => '<path d="M4 7h9M17 7h3M4 17h3M11 17h9"/><circle cx="15" cy="7" r="2"/><circle cx="9" cy="17" r="2"/>',
    ];
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($paths[$name] ?? $paths['assets']) . '</svg>';
}

function page_header(string $title): void
{
    global $hasDepartmentApprovalScope;
    $user = current_user();
    $success = flash('success');
    $error = flash('error');
    $currentPage = (string) ($_GET['page'] ?? 'dashboard');
    $currentReport = (string) ($_GET['report'] ?? '');
    $isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
        && strtolower((string) $_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
    $isActive = static function (array $pages) use ($currentPage): bool {
        return in_array($currentPage, $pages, true);
    };
    $canAccessAnyReport = has_privilege('reports.assets') || has_privilege('reports.warranties')
        || has_privilege('reports.maintenance') || has_privilege('reports.assignments')
        || has_privilege('reports.stocktakes') || has_privilege('reports.department_transfers');
    $GLOBALS['assettrack_query_buffer_level'] = ob_get_level();
    ob_start('encrypt_internal_links_output');
    ?>
    <?php if (!$isAjax): ?>
    <!doctype html>
    <html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <link rel="icon" type="image/png" href="<?= e(public_asset_url('favicon.png')) ?>">
        <title><?= e($title) ?> · AssetTrack</title>
        <link rel="stylesheet" href="<?= e(public_asset_url('style.css')) ?>">
    </head>
    <body>
    <dialog class="app-preloader" id="app-preloader" aria-hidden="true" role="status" aria-live="polite" aria-label="Loading AssetTrack">
        <div class="preloader-card">
            <span class="preloader-brand"><span class="preloader-spinner" aria-hidden="true"></span><span class="preloader-mark">A</span></span>
            <strong>Loading AssetTrack</strong>
            <span class="preloader-message">Preparing your workspace</span>
            <span class="preloader-track" aria-hidden="true"><span></span></span>
            <span class="preloader-footnote">Just a moment</span>
        </div>
    </dialog>
    <header class="topbar">
        <?php if ($user): ?><button type="button" class="sidebar-toggle" aria-label="Open menu" aria-controls="app-sidebar" aria-expanded="false">☰</button><?php endif; ?>
        <a class="brand" href="index.php" aria-label="AssetTrack home"><span class="brand-mark" aria-hidden="true">A</span><span class="brand-name">AssetTrack</span></a>
        <?php if ($user): ?>
            <div class="user-menu"><div class="user-identity"><span class="user-avatar" aria-hidden="true"><?= e(strtoupper(substr((string) $user['name'], 0, 1))) ?></span><span class="user-details"><strong><?= e($user['name']) ?></strong><small><?= e($user['role']) ?></small></span></div>
                <form method="post" action="logout.php" class="signout-form"><?= csrf_field() ?><button type="submit" class="signout-button"><span class="signout-icon" aria-hidden="true">↗</span><span>Sign out</span></button></form>
            </div>
        <?php endif; ?>
    </header>
    <?php if ($user): ?>
        <button type="button" class="sidebar-backdrop" aria-label="Close menu" tabindex="-1"></button>
        <aside class="sidebar" id="app-sidebar" aria-label="Application menu">
            <div class="sidebar-heading">Workspace</div>
            <div class="sidebar-search-area">
                <label class="sr-only" for="menu-search">Search pages, labels, or actions</label>
                <input id="menu-search" class="menu-search" type="search" placeholder="Search pages, labels, actions..." autocomplete="off" aria-controls="menu-search-results" aria-expanded="false">
                <p class="menu-empty" id="menu-empty" role="status" hidden>No matching pages or labels. Try another term.</p>
                <div class="menu-search-results" id="menu-search-results" role="listbox" aria-label="Search results" hidden></div>
            </div>
            <nav class="side-nav" id="menu-results" aria-label="Main navigation">
                <a data-menu-item data-page-title="Dashboard" data-search-terms="home overview summary start" data-found-in="Workspace" href="index.php" <?= $isActive(['dashboard']) ? 'aria-current="page"' : '' ?>><span class="menu-symbol"><?= menu_icon('dashboard') ?></span><span class="menu-copy"><span>Dashboard</span><small class="menu-found" hidden></small></span></a>
                <?php if (has_privilege('assets.view')): ?>
                    <a data-menu-item data-page-title="Assets" data-search-terms="asset register inventory equipment laptop computer device details records stock" data-found-in="Inventory" href="index.php?page=assets" <?= $isActive(['assets', 'asset', 'asset_assignment', 'asset_maintenance_request', 'asset_purchase_request', 'asset_disposal', 'asset_maintenance_history', 'asset_request_history', 'asset_condition_review', 'asset_category_request']) ? 'aria-current="page"' : '' ?>><span class="menu-symbol"><?= menu_icon('assets') ?></span><span class="menu-copy"><span>Assets</span><small class="menu-found" hidden></small></span></a>
                <?php endif; ?>
                <?php if (has_privilege('assets.manage')): ?><a data-menu-item data-page-title="Add asset" data-search-terms="new create register equipment laptop asset tag" data-found-in="Inventory" href="index.php?page=asset_form" <?= $isActive(['asset_form']) ? 'aria-current="page"' : '' ?>><span class="menu-symbol"><?= menu_icon('add') ?></span><span class="menu-copy"><span>Add asset</span><small class="menu-found" hidden></small></span></a><?php endif; ?>
                <?php if (has_privilege('assets.stocktake')): ?><a data-menu-item data-page-title="Stocktakes" data-search-terms="inventory count scan verification missing asset physical check" data-found-in="Inventory" href="index.php?page=stocktakes" <?= $isActive(['stocktakes']) ? 'aria-current="page"' : '' ?>><span class="menu-symbol"><?= menu_icon('stocktake') ?></span><span class="menu-copy"><span>Stocktakes</span><small class="menu-found" hidden></small></span></a><?php endif; ?>
                <?php if ($canAccessAnyReport): ?><details class="menu-group" data-menu-group <?= $currentPage === 'report' ? 'open' : '' ?>><summary class="menu-group-summary"><span class="menu-symbol"><?= menu_icon('reports') ?></span><span>Reports</span><svg class="menu-group-chevron" viewBox="0 0 24 24" aria-hidden="true"><path d="m7 10 5 5 5-5"/></svg></summary><div class="menu-group-items">
                    <?php if (has_privilege('reports.assets')): ?><a class="report-nav-item" data-menu-item data-page-title="Complete asset register" data-search-terms="asset report inventory equipment serial number category status location assigned person supplier warranty export csv" data-found-in="Reports" href="index.php?page=report&amp;report=assets" <?= $currentPage === 'report' && $currentReport === 'assets' ? 'aria-current="page"' : '' ?>><span class="menu-symbol"><?= menu_icon('assets') ?></span><span class="menu-copy"><span>Asset register report</span><small class="menu-found" hidden></small></span></a><?php endif; ?>
                    <?php if (has_privilege('reports.warranties')): ?><a class="report-nav-item" data-menu-item data-page-title="Warranty expiry" data-search-terms="warranty expiry expired expiring upcoming days remaining report export csv" data-found-in="Reports" href="index.php?page=report&amp;report=warranties" <?= $currentPage === 'report' && $currentReport === 'warranties' ? 'aria-current="page"' : '' ?>><span class="menu-symbol"><?= menu_icon('warranty') ?></span><span class="menu-copy"><span>Warranty report</span><small class="menu-found" hidden></small></span></a><?php endif; ?>
                    <?php if (has_privilege('reports.maintenance')): ?><a class="report-nav-item" data-menu-item data-page-title="Maintenance history report" data-search-terms="maintenance service repair issue vendor provider cost opened completed report export csv" data-found-in="Reports" href="index.php?page=report&amp;report=maintenance" <?= $currentPage === 'report' && $currentReport === 'maintenance' ? 'aria-current="page"' : '' ?>><span class="menu-symbol"><?= menu_icon('maintenance') ?></span><span class="menu-copy"><span>Maintenance report</span><small class="menu-found" hidden></small></span></a><?php endif; ?>
                    <?php if (has_privilege('reports.assignments')): ?><a class="report-nav-item" data-menu-item data-page-title="Assignment history report" data-search-terms="assignment handover custody movement previous new person location report export csv" data-found-in="Reports" href="index.php?page=report&amp;report=assignments" <?= $currentPage === 'report' && $currentReport === 'assignments' ? 'aria-current="page"' : '' ?>><span class="menu-symbol"><?= menu_icon('assignment') ?></span><span class="menu-copy"><span>Assignment report</span><small class="menu-found" hidden></small></span></a><?php endif; ?>
                    <?php if (has_privilege('reports.stocktakes')): ?><a class="report-nav-item" data-menu-item data-page-title="Stocktake results" data-search-terms="stocktake verification checked expected observed location count snapshot report export csv" data-found-in="Reports" href="index.php?page=report&amp;report=stocktakes" <?= $currentPage === 'report' && $currentReport === 'stocktakes' ? 'aria-current="page"' : '' ?>><span class="menu-symbol"><?= menu_icon('check') ?></span><span class="menu-copy"><span>Stocktake report</span><small class="menu-found" hidden></small></span></a><?php endif; ?>
                    <?php if (has_privilege('reports.department_transfers')): ?><a class="report-nav-item" data-menu-item data-page-title="Department asset transfers" data-search-terms="transfer note department intake receipt repair damaged faulty assessment sent received report export csv" data-found-in="Reports" href="index.php?page=report&amp;report=department_transfers" <?= $currentPage === 'report' && $currentReport === 'department_transfers' ? 'aria-current="page"' : '' ?>><span class="menu-symbol"><?= menu_icon('assignment') ?></span><span class="menu-copy"><span>Department transfer report</span><small class="menu-found" hidden></small></span></a><?php endif; ?>
                </div></details><?php endif; ?>
                <a data-menu-item data-page-title="Locations and departments" data-search-terms="location office site branch building room department outlet division team where assets are" data-found-in="Organization" href="index.php?page=locations" <?= $isActive(['locations']) ? 'aria-current="page"' : '' ?>><span class="menu-symbol"><?= menu_icon('location') ?></span><span class="menu-copy"><span>Locations</span><small class="menu-found" hidden></small></span></a>
                <a data-menu-item data-page-title="People" data-search-terms="person assignee employee staff user assigned to" data-found-in="Organization" href="index.php?page=people" <?= $isActive(['people']) ? 'aria-current="page"' : '' ?>><span class="menu-symbol"><?= menu_icon('people') ?></span><span class="menu-copy"><span>People</span><small class="menu-found" hidden></small></span></a>
                <?php if (has_privilege('audit.view')): ?><a data-menu-item data-page-title="Audit log" data-search-terms="audit history activity changes who changed record trail" data-found-in="Activity" href="index.php?page=audit" <?= $isActive(['audit']) ? 'aria-current="page"' : '' ?>><span class="menu-symbol"><?= menu_icon('audit') ?></span><span class="menu-copy"><span>Audit log</span><small class="menu-found" hidden></small></span></a><?php endif; ?>
                <?php if (has_privilege('assets.bad_approve') || has_privilege('assets.bad_request') || has_privilege('locations.approve') || has_privilege('locations.manage') || has_privilege('assets.lifecycle_request') || has_privilege('assets.assignment_request') || has_privilege('assets.maintenance_request') || has_privilege('assets.purchase_request') || has_privilege('assets.disposal_request') || has_privilege('assets.lifecycle_approve') || has_privilege('assets.category_request') || has_privilege('assets.category_approve') || has_privilege('departments.request') || has_privilege('departments.approve') || has_privilege('people.approve') || ($hasDepartmentApprovalScope ?? false)): ?><a data-menu-item data-page-title="Approvals" data-search-terms="approval review category correction department outlet bad damaged broken unusable location creation activation move change request" data-found-in="Reviews" href="index.php?page=approvals" <?= $isActive(['approvals']) ? 'aria-current="page"' : '' ?>><span class="menu-symbol"><?= menu_icon('check') ?></span><span class="menu-copy"><span>Approvals</span><small class="menu-found" hidden></small></span></a><?php endif; ?>
                <?php if (has_privilege('users.manage')): ?><a data-menu-item data-page-title="Users" data-search-terms="user account login access account management" data-found-in="Access management" href="index.php?page=users" <?= $isActive(['users']) ? 'aria-current="page"' : '' ?>><span class="menu-symbol"><?= menu_icon('people') ?></span><span class="menu-copy"><span>Users</span><small class="menu-found" hidden></small></span></a><?php endif; ?>
                <?php if (has_privilege('roles.manage')): ?><a data-menu-item data-page-title="Roles and privileges" data-search-terms="role roles permissions permission privilege authorization access control" data-found-in="Access management" href="index.php?page=roles" <?= $isActive(['roles']) ? 'aria-current="page"' : '' ?>><span class="menu-symbol"><?= menu_icon('roles') ?></span><span class="menu-copy"><span>Roles &amp; privileges</span><small class="menu-found" hidden></small></span></a><?php endif; ?>
                <?php if (has_privilege('settings.manage')): ?><a data-menu-item data-page-title="Asset categories" data-search-terms="category categories classification equipment type create manage" data-found-in="Configuration" href="index.php?page=categories" <?= $isActive(['categories']) ? 'aria-current="page"' : '' ?>><span class="menu-symbol"><?= menu_icon('categories') ?></span><span class="menu-copy"><span>Asset categories</span><small class="menu-found" hidden></small></span></a><a data-menu-item data-page-title="Settings" data-search-terms="configuration configure asset tag prefix prefixes sequence numbering" data-found-in="Configuration" href="index.php?page=settings" <?= $isActive(['settings']) ? 'aria-current="page"' : '' ?>><span class="menu-symbol"><?= menu_icon('settings') ?></span><span class="menu-copy"><span>Settings</span><small class="menu-found" hidden></small></span></a><?php endif; ?>
            </nav>
        </aside>
    <?php endif; ?>
    <?php endif; ?>
    <main class="main-content" data-route-page="<?= e($currentPage) ?>" data-route-report="<?= e($currentReport) ?>" data-page-title="<?= e($title) ?>" data-toast-success="<?= e($success ?? '') ?>" data-toast-error="<?= e($error ?? '') ?>"><div class="container">
    <?php
}

function page_footer(): void
{
    $isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
        && strtolower((string) $_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
    ?>
    </div></main>
    <?php if (!$isAjax): ?>
    <footer class="footer">AssetTrack · Simple, self-hosted asset records</footer>
    <script src="<?= e(public_asset_url('app.js')) ?>" defer></script>
    </body>
    </html>
    <?php endif; ?>
    <?php
    $bufferLevel = (int) ($GLOBALS['assettrack_query_buffer_level'] ?? 0);
    if (ob_get_level() > $bufferLevel) ob_end_flush();
}
