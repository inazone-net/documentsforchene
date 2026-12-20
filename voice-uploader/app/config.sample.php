<?php
// このファイルを config.php という名前でコピーして、値を書き換えてください。
// config.php は秘密情報を含むので、GitHub にはコミットしません（.gitignore 済み）。

return [
    // ---- ログイン ----
    // 団員用パスワード（アップロードのみ）
    'upload_password' => 'ここを団員用パスワードに',
    // 管理者用パスワード（一覧・録音日時の修正・削除もできる）
    'admin_password'  => 'ここを管理者用パスワードに',
    // iPhoneショートカット等からアップロードするときのトークン（空なら無効）
    // 例: bin2hex(random_bytes(16)) で作った長い文字列
    'api_token'       => '',

    // ---- アップロード ----
    'max_upload_mb'   => 500,            // 1ファイルの上限
    'chunk_bytes'     => 2 * 1024 * 1024, // 分割アップロードの1回分（php.ini の post_max_size より小さく）
    'allowed_ext'     => ['m4a', 'mp4', 'aac', 'mp3', 'wav', '3gp', 'ogg', 'opus', 'flac', 'amr'],

    // アップロード後、この分数だけ待ってから Google に送る
    // （同じ日の録音がまとめてアップされるのを待ち、番号の振り直しを減らすため）
    'settle_minutes'  => 10,

    // Google に送った後、さくら上の音声ファイルを残す日数（0 = すぐ消す、-1 = 消さない）
    'keep_local_days' => 30,

    // ---- Google Apps Script ----
    // GAS を「ウェブアプリ」としてデプロイした URL（https://script.google.com/macros/s/xxxx/exec）
    'gas_url'         => '',
    // GAS のスクリプトプロパティ SECRET と同じ値
    'gas_secret'      => '',

    // ---- Gemini API（分析）----
    // Google AI Studio で発行した API キー。空なら分析はせず、Drive 保存と通知だけ行う
    'gemini_api_key'  => '',
    // モデル名。'gemini-flash-latest' は常に最新の Flash を指す別名
    'gemini_model'    => 'gemini-flash-latest',
    // 分析指示（プロンプト）のファイル
    'prompt_file'     => __DIR__ . '/prompt.txt',

    // ---- 通知（Discord / Slack の Webhook URL）----
    // Discord: https://discord.com/api/webhooks/... / Slack: https://hooks.slack.com/services/...
    'webhook_url'     => '',
    // 通知に付けるサイトのURL（一覧へのリンク用。空でも可）
    'site_url'        => '',

    // ---- その他 ----
    'timezone'        => 'Asia/Tokyo',
    // 録音・データベースの保存先。初期値はこのフォルダ内の data/（.htaccess で外から見えないようにしてある）。
    // より安全にしたい場合は、公開フォルダの外（例: '/home/アカウント名/voice-data'）を指定してもよい。
    'data_dir'        => __DIR__ . '/../data',
];
