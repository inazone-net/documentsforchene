<?php
// 公開フォルダ（例: ~/www/voice/）から本体（例: ~/voice-uploader-local/）を読み込む。
// 置き場所を変えた場合は、下のパスを書き換えてください。
$appDir = __DIR__ . '/../../voice-uploader-local';
if (!is_dir($appDir)) {
    $appDir = __DIR__ . '/..'; // 開発時（リポジトリのまま動かす場合）
}
require $appDir . '/app/bootstrap.php';
