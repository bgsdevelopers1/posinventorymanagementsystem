<?php
/**
 * Cloudflare D1 HTTP REST API compatibility layer for mysqli_* functions.
 * Reads CF_ACCOUNT_ID, CF_D1_DATABASE_ID, and CF_API_TOKEN from environment
 * variables (or a local .env file).
 */

if (!defined('MYSQLI_ASSOC')) define('MYSQLI_ASSOC', 1);
if (!defined('MYSQLI_NUM'))   define('MYSQLI_NUM', 2);
if (!defined('MYSQLI_BOTH'))  define('MYSQLI_BOTH', 3);

class D1Result {
    /** @var array<int, array<string, mixed>> */
    public array $rows;
    public int $cursor = 0;

    public function __construct(array $rows) {
        $this->rows = $rows;
    }
}

class D1Connection {
    public string $accountId;
    public string $databaseId;
    public string $apiToken;
    public int $lastInsertId = 0;
    public string $lastError = '';
    private $curlHandle = null;

    public function __construct(string $accountId, string $databaseId, string $apiToken) {
        $this->accountId = $accountId;
        $this->databaseId = $databaseId;
        $this->apiToken = $apiToken;
    }

    public function query(string $sql) {
        // Translate MySQL NOW() calls to SQLite datetime('now')
        $sql = preg_replace('/\bNOW\s*\(\s*\)/i', "datetime('now')", $sql);

        $url = "https://api.cloudflare.com/client/v4/accounts/{$this->accountId}/d1/database/{$this->databaseId}/query";
        $payload = json_encode(['sql' => $sql], JSON_UNESCAPED_UNICODE);

        if ($this->curlHandle === null) {
            $this->curlHandle = curl_init();
        }

        $ch = $this->curlHandle;
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $this->apiToken,
                'Content-Type: application/json',
            ],
            CURLOPT_TIMEOUT => 30,
        ]);

        $response = curl_exec($ch);
        if ($response === false) {
            $this->lastError = 'cURL error: ' . curl_error($ch);
            error_log("[D1] {$this->lastError} | SQL: {$sql}");
            return false;
        }

        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $data = json_decode($response, true);

        if (!is_array($data) || empty($data['success']) || $httpCode >= 400) {
            $errMsg = $data['errors'][0]['message'] ?? "HTTP {$httpCode}";
            $this->lastError = "Cloudflare D1 error: {$errMsg}";
            error_log("[D1] {$this->lastError} | SQL: {$sql}");
            return false;
        }

        $firstResult = $data['result'][0] ?? [];
        if (isset($firstResult['meta']['last_row_id'])) {
            $this->lastInsertId = (int) $firstResult['meta']['last_row_id'];
        }

        $trimmed = ltrim($sql);
        if (preg_match('/^(SELECT|PRAGMA|WITH|EXPLAIN)\b/i', $trimmed)) {
            $rows = $firstResult['results'] ?? [];
            return new D1Result($rows);
        }

        return true;
    }
}

$GLOBALS['_d1_last_connect_error'] = '';

function d1_load_env(): void {
    $candidates = [
        __DIR__ . '/.env',
        dirname(__DIR__, 3) . '/.env',
    ];
    foreach ($candidates as $envPath) {
        if (!is_file($envPath)) {
            continue;
        }
        $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            continue;
        }
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) {
                continue;
            }
            [$name, $value] = explode('=', $line, 2);
            $name = trim($name);
            $value = trim($value, " \t\n\r\0\x0B\"'");
            if (getenv($name) === false) {
                putenv("{$name}={$value}");
                $_ENV[$name] = $value;
            }
        }
        break;
    }
}

function d1_env(string $key): string {
    $val = getenv($key);
    if ($val !== false && $val !== '') {
        return (string) $val;
    }
    if (!empty($_ENV[$key])) {
        return (string) $_ENV[$key];
    }
    if (!empty($_SERVER[$key])) {
        return (string) $_SERVER[$key];
    }
    return '';
}

if (!function_exists('mysqli_connect')) {
    function mysqli_connect($host = null, $user = null, $password = null, $database = null, $port = null, $socket = null) {
        d1_load_env();

        $accountId  = d1_env('CF_ACCOUNT_ID');
        $databaseId = d1_env('CF_D1_DATABASE_ID');
        $apiToken   = d1_env('CF_API_TOKEN');

        if ($accountId === '' || $databaseId === '' || $apiToken === '') {
            $GLOBALS['_d1_last_connect_error'] = 'Missing Cloudflare D1 credentials (CF_ACCOUNT_ID, CF_D1_DATABASE_ID, CF_API_TOKEN).';
            return false;
        }

        if (!function_exists('curl_init')) {
            $GLOBALS['_d1_last_connect_error'] = 'PHP cURL extension is required for Cloudflare D1.';
            return false;
        }

        $GLOBALS['_d1_last_connect_error'] = '';
        return new D1Connection($accountId, $databaseId, $apiToken);
    }
}

if (!function_exists('mysqli_connect_error')) {
    function mysqli_connect_error(): string {
        return (string) ($GLOBALS['_d1_last_connect_error'] ?? '');
    }
}

if (!function_exists('mysqli_query')) {
    function mysqli_query($conn, string $query) {
        if ($conn instanceof D1Connection) {
            return $conn->query($query);
        }
        return false;
    }
}

if (!function_exists('mysqli_fetch_array')) {
    function mysqli_fetch_array($result, int $mode = MYSQLI_BOTH) {
        if (!($result instanceof D1Result) || $result->cursor >= count($result->rows)) {
            return null;
        }
        $assoc = $result->rows[$result->cursor++];
        if ($mode === MYSQLI_ASSOC) {
            return $assoc;
        }
        $num = array_values($assoc);
        if ($mode === MYSQLI_NUM) {
            return $num;
        }
        return array_merge($assoc, $num);
    }
}

if (!function_exists('mysqli_num_rows')) {
    function mysqli_num_rows($result): int {
        if ($result instanceof D1Result) {
            return count($result->rows);
        }
        return 0;
    }
}

if (!function_exists('mysqli_insert_id')) {
    function mysqli_insert_id($conn): int {
        if ($conn instanceof D1Connection) {
            return $conn->lastInsertId;
        }
        return 0;
    }
}
