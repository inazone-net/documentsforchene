<?php
require __DIR__ . '/app/bootstrap.php';
start_session();
if (!role()) {
    header('Location: ./');
    exit;
}
$isAdmin = role() === 'admin';

$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $isAdmin) {
    check_csrf();
    $id = (int)($_POST['id'] ?? 0);
    try {
        switch ($_POST['do'] ?? '') {
            case 'time':
                $t = strtotime((string)$_POST['recorded_at']);
                if (!$t) {
                    throw new RuntimeException('日時が読めません');
                }
                Recordings::setTime($id, $t);
                $msg = '録音日時を変更し、番号を振り直しました';
                break;
            case 'delete':
                Recordings::delete($id);
                $msg = '削除しました（同じ日の番号は振り直しました）';
                break;
        }
    } catch (Throwable $e) {
        $msg = 'エラー: ' . $e->getMessage();
    }
}

$days = [];
foreach (db()->query('SELECT * FROM recordings WHERE deleted = 0 ORDER BY rec_date DESC, recorded_at') as $r) {
    $days[$r['rec_date']][] = $r;
}
$canZip = class_exists('ZipArchive');
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>録音一覧</title>
<link rel="stylesheet" href="style.css">
</head>
<body>
<h1>録音一覧</h1>
<nav><a href="./">アップロード</a><a href="logout.php">ログアウト</a></nav>
<?php if ($msg): ?><p class="card"><?= h($msg) ?></p><?php endif ?>
<?php if (!$days): ?><p class="card note">まだ録音はありません。</p><?php endif ?>

<?php foreach ($days as $date => $rows): ?>
<div class="card">
  <h2 style="font-size:1.05em;margin:0 0 8px">
    <?= h(substr($date, 0, 4) . '/' . substr($date, 4, 2) . '/' . substr($date, 6, 2)) ?>
    <span class="note">（<?= count($rows) ?>件）</span>
    <?php if ($canZip && count($rows) > 1): ?>
      <a class="note" style="float:right" href="download.php?date=<?= h($date) ?>">まとめてダウンロード</a>
    <?php endif ?>
  </h2>
  <?php foreach ($rows as $r): ?>
  <div class="item">
    <div><strong><?= h($r['name']) ?></strong>
      <a class="note" href="download.php?id=<?= (int)$r['id'] ?>">ダウンロード</a></div>
    <div class="note">
      録音 <?= date('H:i:s', (int)$r['recorded_at']) ?>（<?= h($r['time_source']) ?>）・<?= fmt_duration($r['duration'] ? (float)$r['duration'] : null) ?>
      <?= $r['uploader'] !== '' ? '・' . h($r['uploader']) : '' ?><br>
      元: <?= h($r['original_name']) ?>
    </div>
    <audio controls preload="none" style="width:100%;margin-top:4px" src="download.php?id=<?= (int)$r['id'] ?>&amp;play=1"></audio>
    <?php if ($isAdmin): ?>
    <details>
      <summary>修正・削除</summary>
      <form method="post" style="margin:8px 0">
        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
        <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
        <input type="hidden" name="do" value="time">
        <label>録音日時を直す</label>
        <input type="datetime-local" name="recorded_at" step="1" value="<?= date('Y-m-d\TH:i:s', (int)$r['recorded_at']) ?>">
        <p><button class="sub-btn">日時を保存して番号を振り直す</button></p>
      </form>
      <form method="post" onsubmit="return confirm('<?= h($r['name']) ?> を削除しますか？（元に戻せません）')">
        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
        <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
        <button class="danger" name="do" value="delete">削除</button>
      </form>
    </details>
    <?php endif ?>
  </div>
  <?php endforeach ?>
</div>
<?php endforeach ?>
</body>
</html>
