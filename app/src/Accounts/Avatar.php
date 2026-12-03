<?php

declare(strict_types=1);

namespace Foliore\Accounts;

use Foliore\Epub\CoverImage;
use PDO;

/**
 * An account's photo: a square JPEG, 256 pixels wide, kept in the main
 * database next to the account (migration 011). It is not part of the
 * library and is not encrypted; administrators see it in Settings > Accounts.
 */
final class Avatar
{
    public const SIZE = 256;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * The middle square of a picture, as the JPEG that is kept; null when gd
     * cannot read it. Drawing it again also drops whatever else the file
     * carried, such as where a photo was taken.
     */
    public static function render(string $bytes): ?string
    {
        $image = CoverImage::decode($bytes);
        if ($image === null) {
            return null;
        }
        try {
            $width = imagesx($image);
            $height = imagesy($image);
            $side = min($width, $height);
            $canvas = imagecreatetruecolor(self::SIZE, self::SIZE);
            // JPEG has no transparency: transparent areas become white.
            imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
            imagealphablending($canvas, true);
            imagecopyresampled($canvas, $image, 0, 0, intdiv($width - $side, 2), intdiv($height - $side, 2), self::SIZE, self::SIZE, $side, $side);
            ob_start();
            imagejpeg($canvas, null, 86);
            $jpeg = (string) ob_get_clean();
            imagedestroy($canvas);
            return $jpeg === '' ? null : $jpeg;
        } finally {
            imagedestroy($image);
        }
    }

    /** Keeps the photo and returns its version, which goes in its address. */
    public function save(string $userId, string $jpeg, int $now): int
    {
        // A second photo within the same second still needs a new address.
        $version = max($now, ($this->version($userId) ?? 0) + 1);
        $statement = $this->pdo->prepare('INSERT INTO user_avatars (user_id, image, updated_at) VALUES (?, ?, ?)
            ON CONFLICT (user_id) DO UPDATE SET image = excluded.image, updated_at = excluded.updated_at');
        $statement->bindValue(1, $userId);
        $statement->bindValue(2, $jpeg, PDO::PARAM_LOB);
        $statement->bindValue(3, $version, PDO::PARAM_INT);
        $statement->execute();
        return $version;
    }

    public function delete(string $userId): void
    {
        $this->pdo->prepare('DELETE FROM user_avatars WHERE user_id = ?')->execute([$userId]);
    }

    public function image(string $userId): ?string
    {
        return $this->imageWithVersion($userId)['image'] ?? null;
    }

    /** @return array{image: string, version: int}|null */
    public function imageWithVersion(string $userId): ?array
    {
        $statement = $this->pdo->prepare('SELECT image, updated_at FROM user_avatars WHERE user_id = ?');
        $statement->execute([$userId]);
        $row = $statement->fetch();
        if ($row === false) {
            return null;
        }
        $image = $row['image'];
        if (is_resource($image)) {
            $image = stream_get_contents($image);
        }
        return is_string($image) && $image !== '' ? ['image' => $image, 'version' => (int) $row['updated_at']] : null;
    }

    public function version(string $userId): ?int
    {
        $statement = $this->pdo->prepare('SELECT updated_at FROM user_avatars WHERE user_id = ?');
        $statement->execute([$userId]);
        $version = $statement->fetchColumn();
        return $version === false ? null : (int) $version;
    }

    /** @return array<string, int> user_id => updated_at */
    public function versions(): array
    {
        $versions = [];
        foreach ($this->pdo->query('SELECT user_id, updated_at FROM user_avatars') as $row) {
            $versions[(string) $row['user_id']] = (int) $row['updated_at'];
        }
        return $versions;
    }

    /** Where the page gets the photo; the version makes a changed photo a new address. */
    public static function url(string $userId, ?int $version): ?string
    {
        return $version === null ? null : 'index.php?api=profile/avatar&id=' . rawurlencode($userId) . '&v=' . $version;
    }
}
