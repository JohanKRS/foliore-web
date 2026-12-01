<?php

declare(strict_types=1);

namespace Foliore\Install;

use Foliore\Accounts\Account;
use Foliore\Accounts\Accounts;
use Foliore\Accounts\Libraries;
use Foliore\Config;
use Foliore\Paths;
use Foliore\Security\LibraryKey;
use Foliore\Security\Passwords;
use Foliore\Security\SecretBox;
use Foliore\Security\Vault;
use Foliore\Security\VaultError;
use Foliore\Storage\BlobStore;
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
 * forgotten password is reset (delete config.php, open the site again). The
 * books are encrypted with a key the old password unlocked, so keeping them
 * takes the recovery key shown at the first installation.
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
        return is_file(Config::path($this->root));
    }

    /** @return array{dataDir: string, probeUrl: string|null, existingLibrary: bool, needsRecoveryKey: bool} */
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
        $existing = is_file($dir . '/foliore.sqlite');
        return [
            'dataDir' => $dir,
            'probeUrl' => DataFolder::probeUrl($this->root, $dir),
            'existingLibrary' => $existing,
            'needsRecoveryKey' => $existing && self::hasEncryptedFiles($dir . '/foliore.sqlite'),
        ];
    }

    /** True when the existing database has book files locked with its library key. */
    private static function hasEncryptedFiles(string $database): bool
    {
        try {
            $pdo = Database::open($database);
            $vault = $pdo->query("SELECT COUNT(*) FROM settings WHERE key = 'vault.public_key'")->fetchColumn();
            $files = $pdo->query('SELECT COUNT(*) FROM blob')->fetchColumn();
            return (int) $vault > 0 && (int) $files > 0;
        } catch (\PDOException) {
            return false; // an older schema, before books were stored
        }
    }

    /**
     * Makes the first account, an administrator. Over an existing data folder
     * it resets the first account's password instead (keeping its library with
     * the recovery key) and makes it an administrator again; the other
     * accounts keep their libraries and passwords.
     *
     * @param array{password: string, username?: string, dataDir?: string, language?: string, theme?: string, recoveryKey?: string} $input
     * @return array{config: Config, account: Account, key: LibraryKey, recoveryKey: ?string} recoveryKey is set when a new one was made
     */
    public function finish(array $input): array
    {
        $lock = fopen(Config::directory($this->root) . '/.install.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new InstallError('install_locked');
        }
        try {
            $this->assertNotInstalled();
            $problem = Passwords::problem($input['password']);
            if ($problem !== null) {
                throw new InstallError($problem);
            }
            $username = Accounts::normalizeUsername($input['username'] ?? '');
            $username = $username === '' ? 'admin' : $username;
            $problem = Accounts::usernameProblem($username);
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
            $keepFiles = Vault::exists($settings) && (new BlobStore($pdo, $dir))->count() > 0;
            $now = time();
            $vault = Database::transaction($pdo, static function (PDO $pdo) use ($settings, $input, $language, $theme, $keepFiles, $username, $now): array {
                if ($keepFiles) {
                    $recovery = trim((string) ($input['recoveryKey'] ?? ''));
                    if ($recovery === '') {
                        throw new InstallError('recovery_key_required');
                    }
                    try {
                        $key = Vault::unlockWithRecovery($settings, $recovery);
                    } catch (VaultError) {
                        throw new InstallError('wrong_recovery_key');
                    }
                    Vault::setPassword($settings, $key, $input['password']);
                    $vault = ['key' => $key, 'recoveryKey' => null];
                } else {
                    $vault = Vault::create($settings, $input['password']);
                }
                $accounts = new Accounts($pdo);
                $owner = $accounts->owner();
                $other = $accounts->findByUsername($username);
                if ($other !== null && $other->id !== $owner?->id) {
                    throw new InstallError('username_taken');
                }
                $hash = Passwords::hash($input['password']);
                if ($owner === null) {
                    $owner = $accounts->insert(bin2hex(random_bytes(16)), $username, Account::ADMIN, '', $hash, Account::PASSWORD_SET, $now);
                } else {
                    $accounts->rename($owner->id, $username);
                    $accounts->setPassword($owner->id, $hash, Account::PASSWORD_SET);
                    $accounts->setRole($owner->id, Account::ADMIN);
                    $owner = $accounts->find($owner->id);
                }
                $vault['account'] = $owner;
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
                return $vault;
            });
            @chmod($dir . '/foliore.sqlite', 0640);
            // The other accounts' stored secrets were sealed with the previous installation's key too.
            (new Libraries($this->root, $dir))->each($pdo, static function (PDO $library) use ($pdo): void {
                if ($library !== $pdo) {
                    $library->exec("DELETE FROM settings WHERE key LIKE 'secret.%'");
                }
            });

            $values = [
                'data_dir' => DataFolder::isUnderWebRoot($this->root, $dir)
                    ? ltrim(substr($dir, strlen(rtrim(Paths::normalize($this->root), '/'))), '/')
                    : $dir,
                'secret_key' => base64_encode($secretKey),
                'installed_at' => gmdate('c'),
            ];
            Paths::writeAtomic(Config::path($this->root), Config::render($values), 0640);
            return [
                'config' => Config::fromArray($this->root, $values),
                'account' => $vault['account'],
                'key' => $vault['key'],
                'recoveryKey' => $vault['recoveryKey'],
            ];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
            @unlink(Config::directory($this->root) . '/.install.lock');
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
