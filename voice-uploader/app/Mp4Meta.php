<?php
/**
 * m4a / mp4 / 3gp（ISO BMFF 形式）のメタデータから録音日時と長さを読む。
 * ffmpeg が無いレンタルサーバーでも動くよう、PHP だけで箱（atom）を読む。
 */
final class Mp4Meta
{
    private const MP4_EPOCH_OFFSET = 2082844800; // 1904-01-01 から 1970-01-01 までの秒数

    /** @var resource */
    private $fp;
    private int $fileSize;
    /** QuickTime の mdta キー（meta/keys 箱。直後の ilst で使う） */
    private ?array $pendingKeys = null;

    /** 結果 */
    public ?int $creationTime = null;   // mvhd の作成日時（UTC の Unix 時刻）
    public ?string $dayTag = null;      // ©day / com.apple.quicktime.creationdate の文字列
    public ?float $duration = null;     // 秒

    public static function read(string $path): self
    {
        $m = new self();
        $fp = @fopen($path, 'rb');
        if (!$fp) {
            return $m;
        }
        $m->fp = $fp;
        $m->fileSize = filesize($path) ?: 0;
        try {
            $m->walk(0, $m->fileSize, 0, []);
        } catch (Throwable $e) {
            // 壊れたファイルでも、読めたところまでを使う
        }
        fclose($fp);
        return $m;
    }

    /**
     * 日時の候補を信頼度の高い順に返す。
     * @return array{0:int,1:string}|null [Unix時刻, 出どころ]
     */
    public function bestTime(): ?array
    {
        if ($this->dayTag !== null) {
            $t = self::parseDateString($this->dayTag);
            if ($t !== null && self::plausible($t)) {
                return [$t, 'メタデータ(日付タグ)'];
            }
        }
        if ($this->creationTime !== null && self::plausible($this->creationTime)) {
            return [$this->creationTime, 'メタデータ(作成日時)'];
        }
        return null;
    }

    public static function plausible(int $t): bool
    {
        return $t >= 1104537600 /* 2005-01-01 */ && $t <= time() + 86400;
    }

    public static function parseDateString(string $s): ?int
    {
        $s = trim($s);
        if ($s === '' || !preg_match('/^\d{4}-\d{2}-\d{2}/', $s)) {
            return null;
        }
        try {
            // 時差が書かれていなければ UTC とみなす（mp4 の慣習）
            $hasTz = (bool)preg_match('/(Z|[+-]\d{2}:?\d{2})$/', $s);
            $dt = new DateTimeImmutable($s, $hasTz ? null : new DateTimeZone('UTC'));
            return $dt->getTimestamp();
        } catch (Throwable $e) {
            return null;
        }
    }

    // ---------------------------------------------------------------

    private function walk(int $start, int $end, int $depth, array $path): void
    {
        if ($depth > 8) {
            return;
        }
        $pos = $start;
        while ($pos + 8 <= $end) {
            fseek($this->fp, $pos);
            $hdr = fread($this->fp, 8);
            if (strlen($hdr) < 8) {
                return;
            }
            $size = unpack('N', substr($hdr, 0, 4))[1];
            $type = substr($hdr, 4, 4);
            $hdrLen = 8;
            if ($size === 1) {
                $big = fread($this->fp, 8);
                $size = self::u64($big);
                $hdrLen = 16;
            } elseif ($size === 0) {
                $size = $end - $pos;
            }
            if ($size < $hdrLen || $pos + $size > $end + 8) {
                return; // 壊れている
            }
            $bodyStart = $pos + $hdrLen;
            $bodyEnd = min($pos + $size, $end);

            switch ($type) {
                case 'moov':
                case 'udta':
                case 'trak':
                case 'mdia':
                    $this->walk($bodyStart, $bodyEnd, $depth + 1, [...$path, $type]);
                    break;
                case 'meta':
                    // ISO の meta は version/flags の4バイトが先頭にあり、QuickTime の meta には無い
                    fseek($this->fp, $bodyStart);
                    $peek = fread($this->fp, 8);
                    $skip = (strlen($peek) === 8 && substr($peek, 4, 4) === 'hdlr') ? 0 : 4;
                    $this->walk($bodyStart + $skip, $bodyEnd, $depth + 1, [...$path, 'meta']);
                    break;
                case 'mvhd':
                    $this->readMvhd($bodyStart);
                    break;
                case 'keys':
                    $this->pendingKeys = $this->readKeys($bodyStart, $bodyEnd);
                    break;
                case 'ilst':
                    $this->readIlst($bodyStart, $bodyEnd, $this->pendingKeys ?? []);
                    break;
                case "\xA9day":
                    // QuickTime 形式の udta/©day（data 箱なし: 長さ2バイト+言語2バイト+文字列）
                    if (in_array('udta', $path, true) && !in_array('meta', $path, true)) {
                        fseek($this->fp, $bodyStart);
                        $raw = fread($this->fp, min(64, $bodyEnd - $bodyStart));
                        if (strlen($raw) > 4) {
                            $len = unpack('n', substr($raw, 0, 2))[1];
                            $this->dayTag ??= substr($raw, 4, $len);
                        }
                    }
                    break;
            }
            $pos += $size;
        }
    }

    private function readMvhd(int $at): void
    {
        fseek($this->fp, $at);
        $b = fread($this->fp, 32);
        if (strlen($b) < 20) {
            return;
        }
        $version = ord($b[0]);
        if ($version === 1) {
            $ctime = self::u64(substr($b, 4, 8));
            $timescale = unpack('N', substr($b, 20, 4))[1];
            $dur = self::u64(substr($b, 24, 8));
        } else {
            $ctime = unpack('N', substr($b, 4, 4))[1];
            $timescale = unpack('N', substr($b, 12, 4))[1];
            $dur = unpack('N', substr($b, 16, 4))[1];
        }
        if ($ctime > 0) {
            $this->creationTime = $ctime - self::MP4_EPOCH_OFFSET;
        }
        if ($timescale > 0) {
            $this->duration = $dur / $timescale;
        }
    }

    /** @return array<int,string> 1始まりのキー番号 => キー名 */
    private function readKeys(int $start, int $end): array
    {
        fseek($this->fp, $start);
        $b = fread($this->fp, min(65536, $end - $start));
        $keys = [];
        if (strlen($b) < 8) {
            return $keys;
        }
        $count = unpack('N', substr($b, 4, 4))[1];
        $p = 8;
        for ($i = 1; $i <= $count && $p + 8 <= strlen($b); $i++) {
            $sz = unpack('N', substr($b, $p, 4))[1];
            if ($sz < 8) {
                break;
            }
            $keys[$i] = substr($b, $p + 8, $sz - 8);
            $p += $sz;
        }
        return $keys;
    }

    private function readIlst(int $start, int $end, array $keys): void
    {
        $pos = $start;
        while ($pos + 8 <= $end) {
            fseek($this->fp, $pos);
            $hdr = fread($this->fp, 8);
            if (strlen($hdr) < 8) {
                return;
            }
            $size = unpack('N', substr($hdr, 0, 4))[1];
            $type = substr($hdr, 4, 4);
            if ($size < 8) {
                return;
            }
            $name = $type;
            if ($keys) {
                $idx = unpack('N', $type)[1];
                if (isset($keys[$idx])) {
                    $name = $keys[$idx];
                }
            }
            if ($name === "\xA9day" || $name === 'com.apple.quicktime.creationdate') {
                $val = $this->readDataBox($pos + 8, $pos + $size);
                if ($val !== null && $val !== '') {
                    // creationdate（時差付き）を優先
                    if ($name === 'com.apple.quicktime.creationdate' || $this->dayTag === null) {
                        $this->dayTag = $val;
                    }
                }
            }
            $pos += $size;
        }
    }

    private function readDataBox(int $start, int $end): ?string
    {
        fseek($this->fp, $start);
        $b = fread($this->fp, min(256, $end - $start));
        if (strlen($b) < 16 || substr($b, 4, 4) !== 'data') {
            return null;
        }
        $sz = unpack('N', substr($b, 0, 4))[1];
        return substr($b, 16, max(0, min($sz, strlen($b)) - 16));
    }

    private static function u64(string $b): int
    {
        $p = unpack('N2', $b);
        return ($p[1] << 32) | $p[2];
    }
}
