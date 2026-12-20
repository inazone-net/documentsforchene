<?php
// このファイルを config.php という名前でコピーして、値を書き換えてください。
// config.php は秘密情報を含むので、GitHub にはコミットしません（.gitignore 済み）。

return [
    // ---- ログイン ----
    // 団員用パスワード（アップロード・一覧・ダウンロード）
    'upload_password' => 'ここを団員用パスワードに',
    // 管理者用パスワード（上に加えて、録音日時の修正・削除もできる）
    'admin_password'  => 'ここを管理者用パスワードに',
    // iPhoneショートカット等からアップロードするときのトークン（空なら無効）
    'api_token'       => '',

    // ---- アップロード ----
    'max_upload_mb'   => 500,             // 1ファイルの上限
    'chunk_bytes'     => 2 * 1024 * 1024, // 分割アップロードの1回分（php.ini の post_max_size より小さく）
    'allowed_ext'     => ['m4a', 'mp4', 'aac', 'mp3', 'wav', '3gp', 'ogg', 'opus', 'flac', 'amr'],

    // ---- 通知（任意。Discord / Slack の Webhook URL。空なら通知しない）----
    'webhook_url'     => '',
    // 通知に付けるサイトのURL（例: https://example.com/voice/ 。空でも可）
    'site_url'        => '',

    // ---- その他 ----
    'timezone'        => 'Asia/Tokyo',
    // 録音・データベースの保存先。初期値はこのフォルダ内の data/（.htaccess で外から見えないようにしてある）。
    // より安全にしたい場合は、公開フォルダの外（例: '/home/アカウント名/voice-data'）を指定してもよい。
    'data_dir'        => __DIR__ . '/../data',
];
