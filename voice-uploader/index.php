<?php
require __DIR__ . '/app/bootstrap.php';
start_session();

$loginError = '';
if (($_POST['do'] ?? '') === 'login') {
    if (!login((string)($_POST['password'] ?? ''))) {
        $loginError = 'パスワードが違います';
        usleep(800000);
    } else {
        header('Location: ./');
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf" content="<?= h($_SESSION['csrf']) ?>">
<meta name="robots" content="noindex,nofollow">
<title>練習録音アップロード</title>
<link rel="stylesheet" href="style.css">
</head>
<body>
<h1>練習録音アップロード</h1>
<p class="sub">ボイスメモなどで録音したファイルを送ると、録音日時順に「yyyymmdd_1.m4a」の形で名前を付けて保存・分析します。</p>

<?php if (!role()): ?>
  <form class="card" method="post">
    <input type="hidden" name="do" value="login">
    <label for="pw">パスワード</label>
    <input type="password" id="pw" name="password" autocomplete="current-password" required>
    <?php if ($loginError): ?><p class="err"><?= h($loginError) ?></p><?php endif ?>
    <p><button type="submit">ログイン</button></p>
  </form>
<?php else: ?>
  <nav>
    <?php if (role() === 'admin'): ?><a href="list.php">一覧・修正</a><?php endif ?>
    <a href="logout.php">ログアウト</a>
  </nav>

  <div class="card">
    <label for="uploader">あなたの名前（任意・この端末に記憶します）</label>
    <input type="text" id="uploader" maxlength="40" placeholder="例: 山田（テノール）">
  </div>

  <div class="card">
    <label class="drop" id="drop">
      🎙️ ここをタップして録音ファイルを選ぶ<br><span class="note">複数まとめて選べます</span>
      <input type="file" id="files" multiple accept="audio/*,.m4a,.mp4,.aac,.mp3,.wav,.3gp,.ogg,.opus,.flac,.amr">
    </label>
    <div id="list" style="margin-top:12px"></div>
  </div>

  <details class="card">
    <summary>iPhone のボイスメモからファイルを選ぶには</summary>
    <ol class="note">
      <li>ボイスメモで録音を開き「…」→「共有」→「"ファイル"に保存」</li>
      <li>この画面で上の枠をタップ →「ファイルを選択」→ 保存した録音を選ぶ</li>
    </ol>
    <p class="note">Android は録音アプリの保存先（例: 「Recordings」「Voice Recorder」フォルダ）から選んでください。<br>
    録音日時はファイルの中の情報から読み取ります。読み取れない場合はファイル名・ファイルの日時を使います。</p>
  </details>

<script src="app.js"></script>
<?php endif ?>
</body>
</html>
