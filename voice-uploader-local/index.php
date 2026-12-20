<?php
/**
 * 録音を見せるページ（閲覧専用・パスワード不要）
 * 日付ごとに録音が並び、その場で再生・ダウンロードできる。
 */
require __DIR__ . '/app/bootstrap.php';

$days = [];
foreach (db()->query('SELECT * FROM recordings WHERE deleted = 0 ORDER BY rec_date DESC, recorded_at') as $r) {
    $days[$r['rec_date']][] = $r;
}
$canZip = class_exists('ZipArchive');
$title = (string)cfg('site_title', '練習録音');
$week = ['日', '月', '火', '水', '木', '金', '土'];
$openDays = 3; // 新しい順にこの日数ぶんは最初から開いておく

function fmt_day(string $ymd, array $week): string
{
    $t = mktime(0, 0, 0, (int)substr($ymd, 4, 2), (int)substr($ymd, 6, 2), (int)substr($ymd, 0, 4));
    return date('Y年n月j日', $t) . '（' . $week[(int)date('w', $t)] . '）';
}
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title><?= h($title) ?></title>
<link rel="stylesheet" href="style.css">
</head>
<body class="view">

<header class="hero">
  <h1><?= h($title) ?></h1>
  <p class="sub">練習の録音を日付ごとにまとめています。▶ で再生、続けて次の録音も流れます。</p>
  <a class="btn" href="send.php">＋ 録音を送る</a>
</header>

<?php if (!$days): ?>
  <p class="card note">まだ録音はありません。「録音を送る」から追加してください。</p>
<?php endif ?>

<?php $i = 0; $month = ''; ?>
<?php foreach ($days as $date => $rows): ?>
  <?php $m = substr($date, 0, 6); if ($m !== $month): $month = $m; ?>
    <h2 class="month"><?= (int)substr($m, 0, 4) ?>年<?= (int)substr($m, 4, 2) ?>月</h2>
  <?php endif ?>
  <?php $total = array_sum(array_map(fn($r) => (float)$r['duration'], $rows)); ?>
  <details class="card day" <?= $i++ < $openDays ? 'open' : '' ?>>
    <summary>
      <span class="day-title"><?= h(fmt_day($date, $week)) ?></span>
      <span class="note"><?= count($rows) ?>件<?= $total > 0 ? '・計 ' . fmt_duration($total) : '' ?></span>
    </summary>
    <ol class="tracks">
      <?php foreach ($rows as $r): ?>
      <li class="track">
        <div class="track-head">
          <span class="num"><?= h((string)preg_replace('/^\d{8}_(\d+)\..*$/', '$1', $r['name'])) ?></span>
          <span class="track-name"><?= h($r['name']) ?></span>
          <a class="dl" href="download.php?id=<?= (int)$r['id'] ?>" title="ダウンロード">⬇︎</a>
        </div>
        <div class="note">
          <?= date('H:i', (int)$r['recorded_at']) ?> 録音・<?= fmt_duration($r['duration'] ? (float)$r['duration'] : null) ?>
          <?= $r['uploader'] !== '' ? '・' . h($r['uploader']) : '' ?>
        </div>
        <audio controls preload="none" src="download.php?id=<?= (int)$r['id'] ?>&amp;play=1"></audio>
      </li>
      <?php endforeach ?>
    </ol>
    <?php if ($canZip && count($rows) > 1): ?>
      <p class="zip"><a href="download.php?date=<?= h($date) ?>">この日の録音をまとめてダウンロード（zip）</a></p>
    <?php endif ?>
  </details>
<?php endforeach ?>

<footer class="foot"><a href="admin.php">管理</a></footer>

<script>
// 1つ再生したら他は止め、終わったら同じ日の次の録音を続けて再生する
document.querySelectorAll('audio').forEach((a, _, all) => {
  a.addEventListener('play', () => all.forEach(b => { if (b !== a) b.pause(); }));
  a.addEventListener('ended', () => {
    const next = a.closest('.track').nextElementSibling;
    if (next) next.querySelector('audio').play();
  });
});
</script>
</body>
</html>
