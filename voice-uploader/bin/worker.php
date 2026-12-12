<?php
/**
 * 定期実行（さくらの CRON で5分ごとなど）するスクリプト。
 *   1. 番号が変わったファイルを Drive 上でも名前変更
 *   2. 落ち着いた（settle_minutes 経過した）録音を Google ドライブへ保存 → 通知
 *   3. Gemini で分析 → Google ドキュメントに追記 → 通知
 *   4. 古いファイルの掃除
 *
 * 使い方: php /home/アカウント名/voice-uploader/bin/worker.php
 */
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

// 二重起動防止
$lock = fopen(data_dir() . '/worker.lock', 'c');
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}

const MAX_ATTEMPTS = 3;

function logmsg(string $s): void
{
    echo date('[Y-m-d H:i:s] ') . $s . "\n";
}

function fail(array $r, Throwable $e, string $what): void
{
    $attempts = (int)$r['attempts'] + 1;
    $status = $attempts >= MAX_ATTEMPTS ? 'error' : $r['status'];
    db()->prepare('UPDATE recordings SET attempts = ?, last_error = ?, status = ? WHERE id = ?')
        ->execute([$attempts, $e->getMessage(), $status, $r['id']]);
    logmsg("#{$r['id']} $what 失敗 ($attempts 回目): " . $e->getMessage());
    if ($status === 'error') {
        Notifier::send("⚠️ {$r['name']} の{$what}に失敗しました（{$attempts}回試行）\n" . mb_substr($e->getMessage(), 0, 500));
    }
}

$gasReady = cfg('gas_url') !== '' && cfg('gas_secret') !== '';
if (!$gasReady) {
    logmsg('gas_url / gas_secret が未設定のため、Google への送信はしません');
}

// ---- 1. Drive 上の名前を番号の振り直しに合わせる ----
if ($gasReady) {
    $rows = db()->query("SELECT * FROM recordings WHERE deleted = 0 AND drive_file_id IS NOT NULL
        AND (drive_name IS NULL OR drive_name <> name)")->fetchAll();
    foreach ($rows as $r) {
        try {
            $heading = $r['doc_heading'] ? Recordings::heading($r) : null;
            Google::gas('rename', [
                'fileId' => $r['drive_file_id'], 'newName' => $r['name'],
                'recordId' => (int)$r['id'], 'heading' => $heading,
            ]);
            db()->prepare('UPDATE recordings SET drive_name = ?, doc_heading = COALESCE(?, doc_heading) WHERE id = ?')
                ->execute([$r['name'], $heading, $r['id']]);
            logmsg("#{$r['id']} 名前変更 {$r['drive_name']} → {$r['name']}");
        } catch (Throwable $e) {
            logmsg("#{$r['id']} 名前変更失敗: " . $e->getMessage());
        }
    }
}

// ---- 2. Google ドライブへ保存 ----
if ($gasReady) {
    $st = db()->prepare("SELECT * FROM recordings WHERE deleted = 0 AND status = 'uploaded'
        AND created_at <= ? ORDER BY recorded_at");
    $st->execute([time() - 60 * (int)cfg('settle_minutes', 10)]);
    foreach ($st->fetchAll() as $r) {
        try {
            $file = Google::uploadToDrive($r['local_path'], $r['name'], Google::mimeFor($r['ext']));
            db()->prepare("UPDATE recordings SET status = 'stored', drive_file_id = ?, drive_name = ?,
                attempts = 0, last_error = NULL WHERE id = ?")->execute([$file['id'], $r['name'], $r['id']]);
            logmsg("#{$r['id']} Drive 保存 {$r['name']}");
            Notifier::send(sprintf("📥 保存しました: **%s**\n%s　元のファイル名: %s",
                $r['name'], mb_substr(Recordings::heading($r), mb_strlen($r['name'])), $r['original_name']));
        } catch (Throwable $e) {
            fail($r, $e, 'Drive保存');
        }
    }
}

// ---- 3. 分析（無料枠の回数制限があるので1回の実行で1件だけ）----
$prompt = is_file((string)cfg('prompt_file')) ? trim((string)file_get_contents(cfg('prompt_file'))) : '';
if ($gasReady && cfg('gemini_api_key') !== '' && $prompt !== '') {
    $r = db()->query("SELECT * FROM recordings WHERE deleted = 0 AND status = 'stored'
        ORDER BY recorded_at LIMIT 1")->fetch();
    if ($r) {
        try {
            if (!$r['local_path'] || !is_file($r['local_path'])) {
                throw new RuntimeException('さくら上の音声ファイルがありません');
            }
            logmsg("#{$r['id']} 分析開始 {$r['name']}");
            $text = Google::analyze($r['local_path'], Google::mimeFor($r['ext']), $prompt, $r['name']);
            $heading = Recordings::heading($r);
            $res = Google::gas('appendAnalysis', [
                'recordId' => (int)$r['id'], 'heading' => $heading,
                'fileId' => $r['drive_file_id'], 'text' => $text,
            ]);
            db()->prepare("UPDATE recordings SET status = 'done', doc_heading = ?, analyzed_at = ?,
                attempts = 0, last_error = NULL WHERE id = ?")->execute([$heading, time(), $r['id']]);
            logmsg("#{$r['id']} 分析完了");
            Notifier::send("📝 分析しました: **{$heading}**\nドキュメント: {$res['docUrl']}\n\n" . mb_substr($text, 0, 6000));
        } catch (Throwable $e) {
            fail($r, $e, '分析');
        }
    }
} elseif ($gasReady) {
    // 分析しない設定なら、保存済みのものはそのまま完了扱い
    db()->exec("UPDATE recordings SET status = 'done' WHERE status = 'stored'");
}

// ---- 4. 掃除 ----
$keep = (int)cfg('keep_local_days', 30);
if ($keep >= 0) {
    $st = db()->prepare("SELECT id, local_path FROM recordings WHERE status = 'done'
        AND local_path IS NOT NULL AND COALESCE(analyzed_at, created_at) <= ?");
    $st->execute([time() - $keep * 86400]);
    foreach ($st->fetchAll() as $r) {
        @unlink($r['local_path']);
        db()->prepare('UPDATE recordings SET local_path = NULL WHERE id = ?')->execute([$r['id']]);
    }
}
foreach (glob(data_dir('tmp') . '/*') ?: [] as $f) {
    if (filemtime($f) < time() - 86400) {
        @unlink($f);
    }
}
