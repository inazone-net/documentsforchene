<?php
declare(strict_types=1);

$configFile = __DIR__ . '/config.php';
if (!is_file($configFile)) {
    http_response_code(500);
    exit('app/config.php がありません。config.sample.php をコピーして作成してください。');
}
$GLOBALS['CFG'] = require $configFile;
date_default_timezone_set(cfg('timezone'));

// 公開フォルダに置いたとき、app/ や data/ を外から見えなくしているのは .htaccess。
// FTP で隠しファイルが送られなかった場合などに録音が丸見えにならないよう、無ければ止める。
if (PHP_SAPI !== 'cli' && !is_file(dirname(__DIR__) . '/.htaccess')) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    exit("安全のため停止しています: このフォルダに .htaccess がありません。\n"
        . "「.」で始まるファイルも含めてアップロードしてください（FTP ソフトの「隠しファイルを表示」を有効に）。");
}

require_once __DIR__ . '/Mp4Meta.php';
require_once __DIR__ . '/Recordings.php';
require_once __DIR__ . '/Google.php';
require_once __DIR__ . '/Notifier.php';

function cfg(string $key, mixed $default = null): mixed
{
    return $GLOBALS['CFG'][$key] ?? $default;
}

function data_dir(string $sub = ''): string
{
    $base = rtrim(cfg('data_dir'), '/');
    $dir = $base . ($sub !== '' ? '/' . $sub : '');
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    if (!is_file("$base/.htaccess")) {
        // 保存データを外から開けないように（アップロード時に抜けていても自動で作る）
        file_put_contents("$base/.htaccess", "Require all denied\n");
    }
    return $dir;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo) {
        return $pdo;
    }
    $pdo = new PDO('sqlite:' . data_dir() . '/voice.sqlite');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA busy_timeout = 10000');
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec(<<<SQL
        CREATE TABLE IF NOT EXISTS recordings (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            original_name TEXT NOT NULL,
            ext           TEXT NOT NULL,
            size          INTEGER NOT NULL,
            sha1          TEXT NOT NULL,
            recorded_at   INTEGER NOT NULL,   -- 録音日時（Unix時刻）
            time_source   TEXT NOT NULL,      -- 録音日時をどこから得たか
            duration      REAL,               -- 秒
            rec_date      TEXT NOT NULL,      -- yyyymmdd
            name          TEXT NOT NULL,      -- yyyymmdd_N.ext
            uploader      TEXT NOT NULL DEFAULT '',
            created_at    INTEGER NOT NULL,
            local_path    TEXT,               -- さくら上の保存先（削除済みなら NULL）
            status        TEXT NOT NULL DEFAULT 'uploaded', -- uploaded → stored → done / error
            drive_file_id TEXT,
            drive_name    TEXT,               -- Drive 上の現在の名前
            doc_heading   TEXT,               -- 分析ドキュメント上の見出し
            analyzed_at   INTEGER,
            attempts      INTEGER NOT NULL DEFAULT 0,
            last_error    TEXT,
            deleted       INTEGER NOT NULL DEFAULT 0
        )
    SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_rec_date ON recordings(rec_date)');
    return $pdo;
}

// ---------------- 認証 ----------------

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name('voiceup');
    session_set_cookie_params([
        'lifetime' => 60 * 60 * 24 * 60,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    ini_set('session.gc_maxlifetime', (string)(60 * 60 * 24 * 60));
    session_save_path(data_dir('sessions'));
    session_start();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
}

function login(string $password): ?string
{
    $role = null;
    if (cfg('admin_password') !== '' && hash_equals((string)cfg('admin_password'), $password)) {
        $role = 'admin';
    } elseif (cfg('upload_password') !== '' && hash_equals((string)cfg('upload_password'), $password)) {
        $role = 'member';
    }
    if ($role) {
        session_regenerate_id(true);
        $_SESSION['role'] = $role;
    }
    return $role;
}

function role(): ?string
{
    return $_SESSION['role'] ?? null;
}

function check_csrf(): void
{
    $t = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf'] ?? '');
    if (!is_string($t) || !hash_equals($_SESSION['csrf'] ?? '', $t)) {
        json_out(['error' => '画面を再読み込みしてください（CSRF）'], 403);
    }
}

function api_token_ok(): bool
{
    $token = (string)cfg('api_token', '');
    $given = $_SERVER['HTTP_X_API_TOKEN'] ?? ($_POST['token'] ?? ($_GET['token'] ?? ''));
    return $token !== '' && is_string($given) && hash_equals($token, $given);
}

// ---------------- 出力 ----------------

function json_out(array $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function fmt_duration(?float $sec): string
{
    if (!$sec) {
        return '-';
    }
    $sec = (int)round($sec);
    return $sec >= 3600
        ? sprintf('%d:%02d:%02d', intdiv($sec, 3600), intdiv($sec % 3600, 60), $sec % 60)
        : sprintf('%d:%02d', intdiv($sec, 60), $sec % 60);
}
