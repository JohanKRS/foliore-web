<?php

declare(strict_types=1);

namespace Foliore\Install;

use Foliore\Config;
use Foliore\Paths;
use Foliore\Security\Passwords;
use Foliore\Security\SecretBox;
use Foliore\Storage\Database;
use Foliore\Storage\Migrator;
use Foliore\Storage\Settings;
use Foliore\Version;
use PDO;

/**
 * First run: checks the server, prepares the data folder, creates the
 * database, saves the password and finally writes config.php. config.php is
 * written last, so an interrupted install simply runs again.
 *
 * Reinstalling over an existing data folder keeps the library: that is how a
 * forgotten password is reset (delete config.php, open the site again).
 */
final class Installer
{
    public const LANGUAGES = ['en', 'pt-BR', 'es', 'fr', 'de', 'it', 'ja', 'zh-CN'];
    public const THEMES = ['system', 'light', 'dark'];

    public function __construct(private readonly string $root)
    {
    }

    public function isInstalled(): bool
    {
        return is_file($this->root . '/' . Config::FILE);
    }

    /** @return array{dataDir: string, probeUrl: string|null, existingLibrary: bool} */
    public function prepare(string $requestedDataDir): array
    {
        $this->assertNotInstalled();
        $dir = DataFolder::resolve($this->root, $requestedDataDir);
        $problem = DataFolder::problem($this->root, $dir);
        if ($problem !== null) {
            throw new InstallError($problem);
        }
        try {
            DataFolder::prepare($dir);
        } catch (\RuntimeException $error) {
            throw new InstallError($error->getMessage());
        }
        return [
            'dataDir' => $dir,
            'probeUrl' => DataFolder::probeUrl($this->root, $dir),
            'existingLibrary' => is_file($dir . '/foliore.sqlite'),
        ];
    }

    /**
     * @param array{password: string, dataDir?: string, language?: string, theme?: string} $input
     * @return Config the configuration that was written
     */
    public function finish(array $input): Config
    {
        $lock = fopen($this->root . '/.install.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new InstallError('install_locked');
        }
        try {
            $this->assertNotInstalled();
            $problem = Passwords::problem($input['password']);
            if ($problem !== null) {
                throw new InstallError($problem);
            }
            $language = in_array($input['language'] ?? '', self::LANGUAGES, true) ? $input['language'] : 'en';
            $theme = in_array($input['theme'] ?? '', self::THEMES, true) ? $input['theme'] : 'system';
            $prepared = $this->prepare($input['dataDir'] ?? '');
            $dir = $prepared['dataDir'];

            $secretKey = SecretBox::generateKey();
            $pdo = Database::open($dir . '/foliore.sqlite');
            (new Migrator($pdo, $this->root . '/app/migrations', $dir . '/backups'))->migrate();
            $settings = new Settings($pdo);
            Database::transaction($pdo, static function (PDO $pdo) use ($settings, $input, $language, $theme): void {
                $settings->set('password_hash', Passwords::hash($input['password']));
                if ($settings->get('device_id') === null) {
                    $settings->set('device_id', 'web-' . self::uuid());
                }
                $settings->set('language', $language);
                $settings->set('theme', $theme);
                $settings->set('installed_version', Version::VERSION);
                // A new key cannot open secrets sealed by a previous installation.
                $pdo->exec("DELETE FROM settings WHERE key LIKE 'secret.%'");
                // A reset password signs out every browser.
                $pdo->exec('DELETE FROM sessions');
            });
            @chmod($dir . '/foliore.sqlite', 0640);

            $values = [
                'data_dir' => DataFolder::isUnderWebRoot($this->root, $dir)
                    ? ltrim(substr($dir, strlen(rtrim(Paths::normalize($this->root), '/'))), '/')
                    : $dir,
                'secret_key' => base64_encode($secretKey),
                'installed_at' => gmdate('c'),
            ];
            Paths::writeAtomic($this->root . '/' . Config::FILE, Config::render($values), 0640);
            return Config::fromArray($this->root, $values);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
            @unlink($this->root . '/.install.lock');
        }
    }

    private function assertNotInstalled(): void
    {
        if ($this->isInstalled()) {
            throw new InstallError('already_installed');
        }
    }

    public static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
