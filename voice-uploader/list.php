<?php
require __DIR__ . '/app/bootstrap.php';
start_session();
if (role() !== 'admin') {
    header('Location: ./');
    exit;
}

$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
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
                $msg = '録音日時を変更し、番号を振り直しました（Drive 上の名前は次回の定期実行で変わります）';
                break;
            case 'retry':
                db()->prepare("UPDATE recordings SET attempts = 0, last_error = NULL,
                    status = CASE WHEN drive_file_id IS NULL THEN 'uploaded' ELSE 'stored' END WHERE id = ?")
                    ->execute([$id]);
                $msg = 'もう一度処理します（次回の定期実行時）';
                break;
            case 'reanalyze':
                db()->prepare("UPDATE recordings SET status = 'stored', attempts = 0, last_error = NULL
                    WHERE id = ? AND drive_file_id IS NOT NULL AND local_path IS NOT NULL")->execute([$id]);
                $msg = '次回の定期実行で分析し直します（ドキュメントには新しい分析が追記されます）';
                break;
            case 'delete':
                Recordings::delete($id);
                $msg = '削除しました（Drive 上のファイルはゴミ箱へ移動）';
                break;
        }
    } catch (Throwable $e) {
        $msg = 'エラー: ' . $e->getMessage();
    }
}

$rows = db()->query('SELECT * FROM recordings WHERE deleted = 0 ORDER BY rec_date DESC, recorded_at')->fetchAll();
$statusLabel = ['uploaded' => '送信待ち', 'stored' => 'Drive保存済', 'done' => '完了', 'error' => 'エラー'];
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

<div class="card">
<?php if (!$rows): ?>
  <p class="note">まだ録音はありません。</p>
<?php endif ?>
<table>
  <tr><th>名前 / 録音日時</th><th>状態</th></tr>
  <?php foreach ($rows as $r): ?>
  <tr>
    <td>
      <strong><?= h($r['name']) ?></strong>
      <?php if ($r['drive_file_id']): ?>
        <a href="https://drive.google.com/file/d/<?= h($r['drive_file_id']) ?>/view" target="_blank" rel="noopener">Drive</a>
      <?php endif ?>
      <div class="note">
        <?= date('Y/m/d H:i:s', (int)$r['recorded_at']) ?>（<?= h($r['time_source']) ?>）・<?= fmt_duration($r['duration'] ? (float)$r['duration'] : null) ?><br>
        元: <?= h($r['original_name']) ?><?= $r['uploader'] !== '' ? ' ・ ' . h($r['uploader']) : '' ?>
      </div>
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
        <form method="post" style="display:inline" onsubmit="return confirm('<?= h($r['name']) ?> を削除しますか？')">
          <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
          <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
          <button class="danger" name="do" value="delete">削除</button>
        </form>
        <?php if ($r['status'] === 'done' && $r['local_path']): ?>
        <form method="post" style="display:inline">
          <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
          <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
          <button class="sub-btn" name="do" value="reanalyze">分析し直す</button>
        </form>
        <?php endif ?>
      </details>
    </td>
    <td>
      <span class="tag <?= h($r['status']) ?>"><?= h($statusLabel[$r['status']] ?? $r['status']) ?></span>
      <?php if ($r['last_error']): ?>
        <div class="err note"><?= h(mb_substr($r['last_error'], 0, 200)) ?></div>
        <form method="post">
          <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
          <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
          <button class="sub-btn" name="do" value="retry">再試行</button>
        </form>
      <?php endif ?>
    </td>
  </tr>
  <?php endforeach ?>
</table>
</div>
</body>
</html>
