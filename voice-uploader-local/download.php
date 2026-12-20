<?php
/**
 * 録音のダウンロード・再生
 *   download.php?id=12          → 1ファイル（?play=1 ならブラウザで再生）
 *   download.php?date=20261212  → その日の録音をまとめて zip
 */
require __DIR__ . '/app/bootstrap.php';
start_session();
if (!role()) {
    http_response_code(401);
    exit('ログインしてください');
}
session_write_close();

if (isset($_GET['date'])) {
    $date = (string)$_GET['date'];
    if (!preg_match('/^\d{8}$/', $date) || !class_exists('ZipArchive')) {
        http_response_code(400);
        exit('まとめてダウンロードできません');
    }
    $st = db()->prepare('SELECT * FROM recordings WHERE rec_date = ? AND deleted = 0 ORDER BY recorded_at');
    $st->execute([$date]);
    $zipPath = data_dir('tmp') . '/' . bin2hex(random_bytes(8)) . '.zip';
    $zip = new ZipArchive();
    $zip->open($zipPath, ZipArchive::CREATE);
    foreach ($st->fetchAll() as $r) {
        if (is_file(Recordings::path($r))) {
            $zip->addFile(Recordings::path($r), $r['name']);
            $zip->setCompressionName($r['name'], ZipArchive::CM_STORE); // 音声は圧縮済みなのでそのまま
        }
    }
    $zip->close();
    if (!is_file($zipPath)) {
        http_response_code(404);
        exit('録音がありません');
    }
    header('Content-Type: application/zip');
    header('Content-Length: ' . filesize($zipPath));
    header("Content-Disposition: attachment; filename=\"$date.zip\"");
    readfile($zipPath);
    unlink($zipPath);
    exit;
}

$r = Recordings::get((int)($_GET['id'] ?? 0));
if (!$r || $r['deleted'] || !is_file(Recordings::path($r))) {
    http_response_code(404);
    exit('見つかりません');
}
$path = Recordings::path($r);
$size = filesize($path);
$start = 0;
$end = $size - 1;

// iPhone の Safari は再生時に一部分ずつ（Range）要求してくるので対応する
if (isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/', $_SERVER['HTTP_RANGE'], $m)) {
    if ($m[1] === '') {
        $start = max(0, $size - (int)$m[2]);
    } else {
        $start = (int)$m[1];
        $end = $m[2] === '' ? $end : min((int)$m[2], $end);
    }
    if ($start > $end) {
        http_response_code(416);
        header("Content-Range: bytes */$size");
        exit;
    }
    http_response_code(206);
    header("Content-Range: bytes $start-$end/$size");
}
header('Accept-Ranges: bytes');
header('Content-Type: ' . ([
    'm4a' => 'audio/mp4', 'mp4' => 'audio/mp4', 'aac' => 'audio/aac', 'mp3' => 'audio/mpeg',
    'wav' => 'audio/wav', '3gp' => 'audio/3gpp', 'ogg' => 'audio/ogg', 'opus' => 'audio/ogg',
    'flac' => 'audio/flac', 'amr' => 'audio/amr',
][$r['ext']] ?? 'application/octet-stream'));
header('Content-Length: ' . ($end - $start + 1));
header('Content-Disposition: ' . (isset($_GET['play']) ? 'inline' : 'attachment') . "; filename=\"{$r['name']}\"");

$fp = fopen($path, 'rb');
fseek($fp, $start);
$left = $end - $start + 1;
while ($left > 0 && !feof($fp)) {
    $buf = fread($fp, (int)min(1 << 20, $left));
    echo $buf;
    $left -= strlen($buf);
    flush();
}
fclose($fp);
