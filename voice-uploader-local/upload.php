<?php
/**
 * アップロード API
 *   ブラウザから（分割送信）:
 *     POST ?action=init    JSON {filename, size, lastModified, uploader} → {token, chunkSize}
 *     POST ?action=chunk&token=..&offset=..   本文 = ファイルの一部（生データ）
 *     POST ?action=finish  JSON {token} → 登録結果
 *     POST ?action=status&ids=1,2,3 → 現在の名前（番号振り直し後）
 *     POST ?action=notify JSON {ids:[1,2,3]} → まとめて Discord / Slack に通知
 *   iPhone ショートカット等から（一括送信）:
 *     POST multipart: file=音声, token=API トークン, uploader=名前（任意）
 */
require __DIR__ . '/app/bootstrap.php';

function notify_text(array $rows, string $uploader): string
{
    usort($rows, fn($a, $b) => [$a['rec_date'], $a['recorded_at']] <=> [$b['rec_date'], $b['recorded_at']]);
    $who = $uploader !== '' ? "{$uploader}さんが" : '';
    $lines = ["📥 {$who}録音を" . count($rows) . '件アップしました'];
    foreach ($rows as $r) {
        $lines[] = '・' . Recordings::describe($r);
    }
    if (cfg('site_url')) {
        $lines[] = rtrim((string)cfg('site_url'), '/') . '/list.php';
    }
    return implode("\n", $lines);
}

// ---- ショートカット用：一括送信 ----
if (isset($_FILES['file']) && api_token_ok()) {
    $f = $_FILES['file'];
    if ($f['error'] !== UPLOAD_ERR_OK) {
        json_out(['error' => 'アップロードエラー（コード ' . $f['error'] . '）。php.ini の upload_max_filesize を確認してください'], 400);
    }
    $tmp = data_dir('tmp') . '/' . bin2hex(random_bytes(8));
    move_uploaded_file($f['tmp_name'], $tmp);
    try {
        $r = Recordings::add($tmp, basename($f['name']), null, (string)($_POST['uploader'] ?? 'ショートカット'));
    } catch (Throwable $e) {
        @unlink($tmp);
        json_out(['error' => $e->getMessage()], 400);
    }
    if (empty($r['duplicate'])) {
        Notifier::send(notify_text([$r], (string)($_POST['uploader'] ?? '')));
    }
    header('Content-Type: text/plain; charset=utf-8');
    echo (!empty($r['duplicate']) ? '既にアップ済み: ' : '受け付けました: ') . $r['name']
        . "\n録音日時 " . date('Y/m/d H:i', (int)$r['recorded_at']) . "（{$r['time_source']}）";
    exit;
}

// ---- ブラウザから ----
start_session();
if (!role()) {
    json_out(['error' => 'ログインしてください'], 401);
}
check_csrf();
session_write_close(); // 分割送信を並行しても詰まらないように

$action = $_GET['action'] ?? '';
$tmpDir = data_dir('tmp');

function token_path(string $dir, string $token, string $suffix): string
{
    if (!preg_match('/^[0-9a-f]{32}$/', $token)) {
        json_out(['error' => '不正なトークン'], 400);
    }
    return "$dir/$token.$suffix";
}

switch ($action) {
    case 'init':
        $in = json_decode(file_get_contents('php://input'), true) ?: [];
        $name = basename((string)($in['filename'] ?? ''));
        $size = (int)($in['size'] ?? 0);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, cfg('allowed_ext'), true)) {
            json_out(['error' => "この形式（.$ext）は受け付けていません"], 400);
        }
        if ($size <= 0 || $size > cfg('max_upload_mb') * 1024 * 1024) {
            json_out(['error' => 'ファイルサイズが上限（' . cfg('max_upload_mb') . 'MB）を超えています'], 400);
        }
        // 途中でやめたアップロードの残りを掃除（CRON が無いのでここで）
        foreach (glob("$tmpDir/*") ?: [] as $f) {
            if (filemtime($f) < time() - 86400) {
                @unlink($f);
            }
        }
        $token = bin2hex(random_bytes(16));
        file_put_contents(token_path($tmpDir, $token, 'json'), json_encode([
            'filename' => $name, 'size' => $size,
            'lastModified' => isset($in['lastModified']) ? (int)floor($in['lastModified'] / 1000) : null,
            'uploader' => (string)($in['uploader'] ?? ''),
        ], JSON_UNESCAPED_UNICODE));
        touch(token_path($tmpDir, $token, 'part'));
        json_out(['token' => $token, 'chunkSize' => (int)cfg('chunk_bytes')]);

    case 'chunk':
        $token = (string)($_GET['token'] ?? '');
        $part = token_path($tmpDir, $token, 'part');
        $meta = json_decode((string)@file_get_contents(token_path($tmpDir, $token, 'json')), true);
        if (!$meta || !is_file($part)) {
            json_out(['error' => 'アップロードが見つかりません。やり直してください'], 404);
        }
        $offset = (int)($_GET['offset'] ?? -1);
        $data = file_get_contents('php://input');
        clearstatcache();
        $have = filesize($part);
        if ($offset + strlen($data) <= $have) {
            json_out(['received' => $have]); // 再送（既に受け取り済み）
        }
        if ($offset !== $have) {
            json_out(['error' => '順番が乱れました', 'received' => $have], 409);
        }
        if ($have + strlen($data) > $meta['size']) {
            json_out(['error' => 'サイズが合いません'], 400);
        }
        file_put_contents($part, $data, FILE_APPEND | LOCK_EX);
        json_out(['received' => $have + strlen($data)]);

    case 'finish':
        $in = json_decode(file_get_contents('php://input'), true) ?: [];
        $token = (string)($in['token'] ?? '');
        $part = token_path($tmpDir, $token, 'part');
        $metaFile = token_path($tmpDir, $token, 'json');
        $meta = json_decode((string)@file_get_contents($metaFile), true);
        clearstatcache();
        if (!$meta || !is_file($part) || filesize($part) !== $meta['size']) {
            json_out(['error' => 'ファイルが最後まで届いていません'], 400);
        }
        @unlink($metaFile);
        try {
            $r = Recordings::add($part, $meta['filename'], $meta['lastModified'], $meta['uploader']);
        } catch (Throwable $e) {
            @unlink($part);
            json_out(['error' => $e->getMessage()], 400);
        }
        json_out([
            'id' => (int)$r['id'], 'name' => $r['name'], 'duplicate' => !empty($r['duplicate']),
            'recordedAt' => date('Y/m/d H:i', (int)$r['recorded_at']), 'source' => $r['time_source'],
            'duration' => fmt_duration($r['duration'] ? (float)$r['duration'] : null),
        ]);

    case 'status':
        $ids = array_filter(array_map('intval', explode(',', (string)($_GET['ids'] ?? ''))));
        $out = [];
        foreach (array_slice($ids, 0, 100) as $id) {
            if ($r = Recordings::get($id)) {
                $out[] = ['id' => $id, 'name' => $r['deleted'] ? '(削除済み)' : $r['name']];
            }
        }
        json_out(['items' => $out]);

    case 'notify':
        $in = json_decode(file_get_contents('php://input'), true) ?: [];
        $rows = [];
        foreach (array_slice(array_map('intval', (array)($in['ids'] ?? [])), 0, 100) as $id) {
            $r = Recordings::get($id);
            if ($r && !$r['deleted']) {
                $rows[] = $r;
            }
        }
        if ($rows) {
            Notifier::send(notify_text($rows, $rows[0]['uploader']));
        }
        json_out(['ok' => true]);

    default:
        json_out(['error' => '不明な操作'], 400);
}
