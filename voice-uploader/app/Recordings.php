<?php
/**
 * 録音の登録・録音日時の判定・番号の振り直し。
 */
final class Recordings
{
    /**
     * 録音日時を判定する。優先順:
     *   1. ファイル内のメタデータ（iPhone ボイスメモ・多くの Android 録音アプリ）
     *   2. ファイル名に含まれる日時（例: Recording_20261212_143000.m4a）
     *   3. ブラウザから送られたファイルの更新日時
     *   4. アップロードした時刻
     * @return array{at:int, source:string, duration:?float}
     */
    public static function detectTime(string $path, string $originalName, ?int $clientMtime): array
    {
        $meta = Mp4Meta::read($path);
        $best = $meta->bestTime();
        if ($best) {
            return ['at' => $best[0], 'source' => $best[1], 'duration' => $meta->duration];
        }
        $t = self::timeFromFilename($originalName);
        if ($t !== null) {
            return ['at' => $t, 'source' => 'ファイル名', 'duration' => $meta->duration];
        }
        if ($clientMtime !== null && Mp4Meta::plausible($clientMtime)) {
            return ['at' => $clientMtime, 'source' => 'ファイル更新日時', 'duration' => $meta->duration];
        }
        return ['at' => time(), 'source' => 'アップロード時刻', 'duration' => $meta->duration];
    }

    public static function timeFromFilename(string $name): ?int
    {
        // 2026-12-12 14.30.00 / 20261212_143000 / 2026_12_12-14_30 など
        if (preg_match('/(20\d{2})[-_.]?(\d{2})[-_.]?(\d{2})(?:[ _T-]*(\d{2})[-_.:h]?(\d{2})(?:[-_.:m]?(\d{2}))?)?/', $name, $m)) {
            [$y, $mo, $d] = [(int)$m[1], (int)$m[2], (int)$m[3]];
            $hh = isset($m[4]) && $m[4] !== '' ? (int)$m[4] : 0;
            $mi = isset($m[5]) && $m[5] !== '' ? (int)$m[5] : 0;
            $ss = isset($m[6]) && $m[6] !== '' ? (int)$m[6] : 0;
            if (checkdate($mo, $d, $y) && $hh < 24 && $mi < 60 && $ss < 60) {
                $t = mktime($hh, $mi, $ss, $mo, $d, $y);
                return Mp4Meta::plausible($t) ? $t : null;
            }
        }
        return null;
    }

    /**
     * アップロード済みファイルを登録し、その日の番号を振り直す。
     * @return array 登録したレコード（重複なら既存レコードに duplicate=true を付けて返す）
     */
    public static function add(string $tmpPath, string $originalName, ?int $clientMtime, string $uploader): array
    {
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (!in_array($ext, cfg('allowed_ext'), true)) {
            throw new RuntimeException("この形式（.$ext）は受け付けていません");
        }
        $sha1 = sha1_file($tmpPath);
        $dup = db()->prepare('SELECT * FROM recordings WHERE sha1 = ? AND deleted = 0');
        $dup->execute([$sha1]);
        if ($row = $dup->fetch()) {
            @unlink($tmpPath);
            return $row + ['duplicate' => true];
        }

        $time = self::detectTime($tmpPath, $originalName, $clientMtime);
        $recDate = date('Ymd', $time['at']);

        $pdo = db();
        $pdo->beginTransaction();
        try {
            $ins = $pdo->prepare('INSERT INTO recordings
                (original_name, ext, size, sha1, recorded_at, time_source, duration, rec_date, name, uploader, created_at)
                VALUES (?,?,?,?,?,?,?,?,?,?,?)');
            $ins->execute([
                $originalName, $ext, filesize($tmpPath), $sha1, $time['at'], $time['source'],
                $time['duration'], $recDate, '', mb_substr($uploader, 0, 40), time(),
            ]);
            $id = (int)$pdo->lastInsertId();
            $dest = data_dir('audio') . "/$id.$ext";
            if (!rename($tmpPath, $dest)) {
                throw new RuntimeException('ファイルの保存に失敗しました');
            }
            $pdo->prepare('UPDATE recordings SET local_path = ? WHERE id = ?')->execute([$dest, $id]);
            self::renumberDay($recDate);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return self::get($id);
    }

    /** その日の録音を録音日時の早い順に _1, _2, ... と付け直す */
    public static function renumberDay(string $recDate): void
    {
        $st = db()->prepare('SELECT id, ext, name FROM recordings
            WHERE rec_date = ? AND deleted = 0 ORDER BY recorded_at, id');
        $st->execute([$recDate]);
        $up = db()->prepare('UPDATE recordings SET name = ? WHERE id = ?');
        $n = 0;
        foreach ($st->fetchAll() as $r) {
            $n++;
            $name = sprintf('%s_%d.%s', $recDate, $n, $r['ext']);
            if ($name !== $r['name']) {
                $up->execute([$name, $r['id']]);
            }
        }
    }

    public static function get(int $id): ?array
    {
        $st = db()->prepare('SELECT * FROM recordings WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    /** 録音日時を手で直す（管理画面） */
    public static function setTime(int $id, int $at): void
    {
        $r = self::get($id);
        if (!$r || $r['deleted']) {
            throw new RuntimeException('見つかりません');
        }
        $newDate = date('Ymd', $at);
        db()->prepare("UPDATE recordings SET recorded_at = ?, rec_date = ?, time_source = '手入力' WHERE id = ?")
            ->execute([$at, $newDate, $id]);
        self::renumberDay($newDate);
        if ($newDate !== $r['rec_date']) {
            self::renumberDay($r['rec_date']);
        }
    }

    /** 削除（Drive 側はゴミ箱へ。ワーカーではなくその場で GAS を呼ぶ） */
    public static function delete(int $id): void
    {
        $r = self::get($id);
        if (!$r || $r['deleted']) {
            return;
        }
        if ($r['drive_file_id'] && cfg('gas_url')) {
            Google::gas('trash', ['fileId' => $r['drive_file_id']]);
        }
        if ($r['local_path']) {
            @unlink($r['local_path']);
        }
        db()->prepare('UPDATE recordings SET deleted = 1, local_path = NULL WHERE id = ?')->execute([$id]);
        self::renumberDay($r['rec_date']);
    }

    /** 分析ドキュメント上の見出し */
    public static function heading(array $r): string
    {
        $parts = ['録音 ' . date('Y/m/d H:i', (int)$r['recorded_at'])];
        if ($r['duration']) {
            $parts[] = '長さ ' . fmt_duration((float)$r['duration']);
        }
        if ($r['uploader'] !== '') {
            $parts[] = 'アップ: ' . $r['uploader'];
        }
        return $r['name'] . '（' . implode('・', $parts) . '）';
    }
}
