<?php
class Photos {
    public const MAX = 6;
    public const MAX_BYTES = 2097152;
    private const PATH_RE = '~^img/arenas/\d+/[0-9a-f]{32}\.(png|jpg)$~';

    private static function bad(string $msg): never {
        throw new ApiError('bad_upload', $msg);
    }

    /** Returns 'jpg' or 'png'. The extension comes from the detected type, never the client name. */
    public static function validate(string $tmpPath, int $size): string {
        if ($size < 1 || $size > self::MAX_BYTES) {
            self::bad('Photo must be between 1 byte and 2 MB');
        }
        if (!is_file($tmpPath) || filesize($tmpPath) !== $size) {
            self::bad('Upload could not be read');
        }
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($tmpPath);
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png'][$mime] ?? null;
        if ($ext === null) {
            self::bad('Only JPG and PNG photos are allowed');
        }
        $info = @getimagesize($tmpPath);
        if ($info === false || ($info['mime'] ?? '') !== $mime) {
            self::bad('This file is not a valid image');
        }
        [$w, $h] = $info;
        if ($w < 200 || $h < 150 || $w > 6000 || $h > 6000) {
            self::bad('Photo must be at least 200x150 and at most 6000x6000 pixels');
        }
        // getimagesize only reads the header, so also require the end marker (rejects truncated files)
        // Phone cameras (Samsung, Pixel) append metadata after the JPEG end marker, so search a wider tail for JPEGs
        $span = $ext === 'jpg' ? min(65536, $size) : min(64, $size);
        $fh = fopen($tmpPath, 'rb');
        fseek($fh, -$span, SEEK_END);
        $tail = (string)fread($fh, $span);
        fclose($fh);
        if (($ext === 'png' && !str_contains($tail, 'IEND')) || ($ext === 'jpg' && !str_contains($tail, "\xFF\xD9"))) {
            self::bad('This image is incomplete or damaged');
        }
        return $ext;
    }

    public static function store(PDO $pdo, int $ownerId, int $arenaId, string $tmpPath, string $ext, string $publicRoot, callable $move): array {
        if (!in_array($ext, ['jpg', 'png'], true)) {
            self::bad('Unsupported photo type');
        }
        Owner::requireArena($pdo, $ownerId, $arenaId);
        $pdo->beginTransaction();
        $dest = null;
        try {
            // lock the arena row so two parallel uploads cannot pass the limit together
            $pdo->prepare('SELECT id FROM arenas WHERE id = ? AND owner_id = ? FOR UPDATE')->execute([$arenaId, $ownerId]);
            $st = $pdo->prepare('SELECT COUNT(*) FROM arena_photos WHERE arena_id = ?');
            $st->execute([$arenaId]);
            if ((int)$st->fetchColumn() >= self::MAX) {
                throw new ApiError('too_many_photos', 'An arena can have up to ' . self::MAX . ' photos', 409);
            }
            $dir = rtrim($publicRoot, "/\\") . "/img/arenas/$arenaId";
            if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new RuntimeException('Cannot create photo folder');
            }
            $name = bin2hex(random_bytes(16)) . '.' . $ext;
            $dest = "$dir/$name";
            if (!$move($tmpPath, $dest)) {
                $dest = null;
                self::bad('Could not save the photo');
            }
            $path = "img/arenas/$arenaId/$name";
            $pdo->prepare('INSERT INTO arena_photos (arena_id, path) VALUES (?, ?)')->execute([$arenaId, $path]);
            $id = (int)$pdo->lastInsertId();
            $pdo->commit();
            return ['id' => $id, 'path' => $path];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($dest !== null && is_file($dest)) {
                @unlink($dest);
            }
            throw $e;
        }
    }

    public static function delete(PDO $pdo, int $ownerId, int $photoId, string $publicRoot): void {
        $st = $pdo->prepare('SELECT p.id, p.path FROM arena_photos p JOIN arenas a ON a.id = p.arena_id
            WHERE p.id = ? AND a.owner_id = ?');
        $st->execute([$photoId, $ownerId]);
        $p = $st->fetch(PDO::FETCH_ASSOC);
        if (!$p) {
            throw new ApiError('forbidden', 'This photo is not yours', 403);
        }
        $pdo->prepare('DELETE FROM arena_photos WHERE id = ?')->execute([$photoId]);
        if (preg_match(self::PATH_RE, (string)$p['path'])) {
            $file = rtrim($publicRoot, "/\\") . '/' . $p['path'];
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }
}
