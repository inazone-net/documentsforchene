<?php
/**
 * Google 側との通信。
 *  - Google Apps Script（ウェブアプリ）: Drive への保存先作成・名前変更・分析結果のドキュメント追記
 *  - Gemini API: 音声の分析
 */
final class Google
{
    private const GEMINI_DEFAULT = 'https://generativelanguage.googleapis.com';

    private static function base(): string
    {
        return (string)cfg('gemini_base', self::GEMINI_DEFAULT); // テスト用に差し替え可能
    }

    /** GAS ウェブアプリを呼ぶ */
    public static function gas(string $action, array $params = []): array
    {
        $url = (string)cfg('gas_url');
        if ($url === '') {
            throw new RuntimeException('gas_url が設定されていません');
        }
        $body = json_encode(['secret' => cfg('gas_secret'), 'action' => $action] + $params, JSON_UNESCAPED_UNICODE);
        // GAS は 302 で結果のURLへ転送するので、転送先は GET で取りに行く（curl の既定動作）
        [$code, $res] = self::http('POST', $url, ['Content-Type: application/json'], $body, 120, true);
        $json = json_decode($res, true);
        if (!is_array($json)) {
            throw new RuntimeException("GAS の応答が不正です (HTTP $code): " . mb_substr(strip_tags($res), 0, 200));
        }
        if (!empty($json['error'])) {
            throw new RuntimeException('GAS: ' . $json['error']);
        }
        return $json;
    }

    /**
     * ファイルを Google ドライブに保存する。
     * GAS が作った「再開可能アップロード」の URL に、さくらから直接送る（GAS の 50MB 制限を避けるため）。
     * @return array{id:string, name:string}
     */
    public static function uploadToDrive(string $path, string $name, string $mime): array
    {
        $size = filesize($path);
        $session = self::gas('createUpload', ['name' => $name, 'mimeType' => $mime, 'size' => $size]);
        $fp = fopen($path, 'rb');
        $ch = curl_init($session['uploadUrl']);
        curl_setopt_array($ch, [
            CURLOPT_UPLOAD => true,          // PUT でファイルを流し込む（メモリに全部載せない）
            CURLOPT_INFILE => $fp,
            CURLOPT_INFILESIZE => $size,
            CURLOPT_HTTPHEADER => ["Content-Type: $mime", 'Expect:'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 1800,
        ]);
        $res = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        fclose($fp);
        $json = is_string($res) ? json_decode($res, true) : null;
        if (($code !== 200 && $code !== 201) || empty($json['id'])) {
            throw new RuntimeException("Drive へのアップロード失敗 (HTTP $code) $err " . mb_substr((string)$res, 0, 300));
        }
        return ['id' => $json['id'], 'name' => $json['name'] ?? $name];
    }

    /** Gemini に音声を渡して、prompt の指示どおりに分析した文章を返す */
    public static function analyze(string $path, string $mime, string $prompt, string $displayName): string
    {
        $key = (string)cfg('gemini_api_key');
        $size = filesize($path);

        // 1) Files API に再開可能アップロードを開始
        [$code, $res, $headers] = self::http('POST', self::base() . '/upload/v1beta/files', [
            "x-goog-api-key: $key",
            'X-Goog-Upload-Protocol: resumable',
            'X-Goog-Upload-Command: start',
            "X-Goog-Upload-Header-Content-Length: $size",
            "X-Goog-Upload-Header-Content-Type: $mime",
            'Content-Type: application/json',
        ], json_encode(['file' => ['display_name' => $displayName]]), 60, false, true);
        $uploadUrl = $headers['x-goog-upload-url'] ?? null;
        if (!$uploadUrl) {
            throw new RuntimeException("Gemini アップロード開始失敗 (HTTP $code): " . mb_substr($res, 0, 300));
        }

        // 2) 本体を送る（POST だが中身はファイルから流し込む）
        $fp = fopen($path, 'rb');
        $ch = curl_init($uploadUrl);
        curl_setopt_array($ch, [
            CURLOPT_UPLOAD => true,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_INFILE => $fp,
            CURLOPT_INFILESIZE => $size,
            CURLOPT_HTTPHEADER => [
                "Content-Length: $size", 'X-Goog-Upload-Offset: 0',
                'X-Goog-Upload-Command: upload, finalize', 'Expect:',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 1800,
        ]);
        $res = (string)curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        fclose($fp);
        $file = json_decode($res, true)['file'] ?? null;
        if ($code !== 200 || !$file) {
            throw new RuntimeException("Gemini アップロード失敗 (HTTP $code): " . mb_substr($res, 0, 300));
        }

        try {
            // 3) 処理完了（ACTIVE）を待つ
            $deadline = time() + 300;
            while (($file['state'] ?? 'ACTIVE') === 'PROCESSING' && time() < $deadline) {
                sleep(5);
                [, $res] = self::http('GET', self::base() . '/v1beta/' . $file['name'], ["x-goog-api-key: $key"]);
                $file = json_decode($res, true) ?: $file;
            }
            if (($file['state'] ?? '') === 'FAILED') {
                throw new RuntimeException('Gemini がファイルを処理できませんでした');
            }

            // 4) 分析
            $model = (string)cfg('gemini_model', 'gemini-flash-latest');
            $req = [
                'contents' => [[
                    'role' => 'user',
                    'parts' => [
                        ['file_data' => ['mime_type' => $mime, 'file_uri' => $file['uri']]],
                        ['text' => $prompt],
                    ],
                ]],
            ];
            [$code, $res] = self::http('POST', self::base() . "/v1beta/models/$model:generateContent",
                ["x-goog-api-key: $key", 'Content-Type: application/json'],
                json_encode($req, JSON_UNESCAPED_UNICODE), 600);
            $json = json_decode($res, true);
            $text = '';
            foreach ($json['candidates'][0]['content']['parts'] ?? [] as $p) {
                $text .= $p['text'] ?? '';
            }
            if ($code !== 200 || trim($text) === '') {
                $msg = $json['error']['message'] ?? ($json['candidates'][0]['finishReason'] ?? mb_substr($res, 0, 300));
                throw new RuntimeException("Gemini 分析失敗 (HTTP $code): $msg");
            }
            return trim($text);
        } finally {
            // Gemini 側のコピーは使い終わったら消す（放っておいても48時間で消える）
            try {
                self::http('DELETE', self::base() . '/v1beta/' . $file['name'], ["x-goog-api-key: $key"]);
            } catch (Throwable $e) {
            }
        }
    }

    /** @return array{0:int,1:string,2?:array<string,string>} */
    public static function http(string $method, string $url, array $headers = [], ?string $body = null,
                                int $timeout = 60, bool $follow = false, bool $wantHeaders = false): array
    {
        $ch = curl_init($url);
        $respHeaders = [];
        if ($method === 'POST') {
            // CUSTOMREQUEST だと転送後も POST のままになり GAS の結果取得に失敗するため、通常の POST にする
            curl_setopt($ch, CURLOPT_POST, true);
        } elseif ($method !== 'GET') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        }
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_FOLLOWLOCATION => $follow,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$respHeaders) {
                if (str_contains($line, ':')) {
                    [$k, $v] = explode(':', $line, 2);
                    $respHeaders[strtolower(trim($k))] = trim($v);
                }
                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $res = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($res === false) {
            throw new RuntimeException("通信エラー: $err");
        }
        return $wantHeaders ? [$code, (string)$res, $respHeaders] : [$code, (string)$res];
    }

    public static function mimeFor(string $ext): string
    {
        return [
            'm4a' => 'audio/mp4', 'mp4' => 'audio/mp4', 'aac' => 'audio/aac', 'mp3' => 'audio/mp3',
            'wav' => 'audio/wav', '3gp' => 'audio/3gpp', 'ogg' => 'audio/ogg', 'opus' => 'audio/ogg',
            'flac' => 'audio/flac', 'amr' => 'audio/amr',
        ][$ext] ?? 'application/octet-stream';
    }
}
