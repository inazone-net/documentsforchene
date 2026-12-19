<?php
/**
 * Discord / Slack の Webhook に通知する。URL で自動判別。
 */
final class Notifier
{
    public static function send(string $text): void
    {
        $url = (string)cfg('webhook_url');
        if ($url === '') {
            return;
        }
        $isSlack = str_contains($url, 'hooks.slack.com');
        // Discord は1通2000文字まで、Slack は長すぎると折りたたまれるので分割して送る
        $limit = $isSlack ? 3500 : 1900;
        foreach (array_slice(self::split($text, $limit), 0, 5) as $i => $chunk) {
            $payload = $isSlack ? ['text' => $chunk] : ['content' => $chunk, 'username' => '練習録音'];
            if ($i > 0) {
                usleep(600000); // Discord の連投制限よけ
            }
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 15,
            ]);
            $res = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            if ($res === false || $code >= 300) {
                error_log("通知失敗 HTTP $code: $res"); // 通知に失敗してもアップロードは成功扱い
            }
        }
    }

    /** @return string[] */
    private static function split(string $text, int $limit): array
    {
        $out = [];
        $buf = '';
        foreach (preg_split('/(?<=\n)/u', $text) as $line) {
            while (mb_strlen($line) > $limit) { // 1行が長すぎる場合
                $out[] = $buf . mb_substr($line, 0, $limit - mb_strlen($buf));
                $line = mb_substr($line, $limit - mb_strlen($buf));
                $buf = '';
            }
            if (mb_strlen($buf . $line) > $limit) {
                $out[] = $buf;
                $buf = '';
            }
            $buf .= $line;
        }
        if (trim($buf) !== '') {
            $out[] = $buf;
        }
        return $out;
    }
}
