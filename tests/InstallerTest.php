<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\Accounts\Accounts;
use Foliore\Config;
use Foliore\Install\DataFolder;
use Foliore\Install\InstallError;
use Foliore\Install\Installer;
use Foliore\Security\Passwords;
use Foliore\Security\Vault;
use Foliore\Storage\Database;
use Foliore\Storage\Migrator;
use Foliore\Storage\Settings;

final class InstallerTest extends TestCase
{
    public function testDataFolderProblems(): void
    {
        $root = $this->temporarySite();
        $this->assertSame('data_dir_contains_app', DataFolder::problem($root, $root));
        $this->assertSame('data_dir_contains_app', DataFolder::problem($root, dirname($root)));
        $this->assertSame('data_dir_inside_app', DataFolder::problem($root, "$root/app/data"));
        $this->assertSame('data_dir_inside_app', DataFolder::problem($root, "$root/assets"));
        file_put_contents("$root/notes.txt", 'x');
        $this->assertSame('data_dir_not_folder', DataFolder::problem($root, "$root/notes.txt"));
        mkdir("$root/photos");
        file_put_contents("$root/photos/cat.jpg", 'x');
        $this->assertSame('data_dir_not_empty', DataFolder::problem($root, "$root/photos"));
        $this->assertSame(null, DataFolder::problem($root, "$root/data"));
        $this->assertSame(null, DataFolder::problem($root, dirname($root) . '/foliore-data-' . basename($root)));
    }

    public function testResolveAndProbeUrl(): void
    {
        $root = '/srv/www/foliore';
        $this->assertSame('/srv/www/foliore/data', DataFolder::resolve($root, ''));
        $this->assertSame('/srv/www/foliore/my data', DataFolder::resolve($root, ' my data '));
        $this->assertSame('/srv/www/private', DataFolder::resolve($root, '../private'));
        $this->assertSame('/var/lib/foliore', DataFolder::resolve($root, '/var/lib/foliore'));
        $this->assertSame('my%20data/probe.txt', DataFolder::probeUrl($root, '/srv/www/foliore/my data'));
        $this->assertSame(null, DataFolder::probeUrl($root, '/srv/www/private'));
    }

    public function testPrepareWritesProtectionFiles(): void
    {
        $root = $this->temporarySite();
        $result = (new Installer($root))->prepare('');
        $this->assertSame("$root/data", $result['dataDir']);
        $this->assertSame('data/probe.txt', $result['probeUrl']);
        $this->assertFalse($result['existingLibrary']);
        $this->assertSame(DataFolder::HTACCESS, file_get_contents("$root/data/.htaccess"));
        $this->assertTrue(is_file("$root/data/web.config"));
        $this->assertTrue(is_file("$root/data/index.html"));
        $this->assertSame(DataFolder::PROBE_TEXT . "\n", file_get_contents("$root/data/probe.txt"));
        foreach (['blobs', 'tmp', 'backups'] as $child) {
            $this->assertTrue(is_dir("$root/data/$child"), "$child exists");
        }
        // Preparing again is harmless.
        (new Installer($root))->prepare('data');
    }

    public function testFinishWritesConfigLast(): void
    {
        $root = $this->temporarySite();
        $result = (new Installer($root))->finish(['password' => 'a long password', 'dataDir' => '', 'language' => 'pt-BR', 'theme' => 'dark']);
        $config = $result['config'];
        $this->assertTrue(Vault::parseRecoveryKey((string) $result['recoveryKey']) !== null, 'a new library gets a recovery key');
        $this->assertTrue(is_file("$root/config.php"));
        $loaded = Config::load($root);
        $this->assertSame('data', $loaded->get('data_dir'), 'a folder inside the site is stored relative, so the site can move');
        $this->assertSame("$root/data", $loaded->dataDir());
        $this->assertSame(32, strlen($loaded->secretKey()));
        $this->assertSame($config->get('secret_key'), $loaded->get('secret_key'));
        $pdo = Database::open($loaded->databasePath());
        $settings = new Settings($pdo);
        $admin = (new Accounts($pdo))->only();
        $this->assertSame('admin', $admin->username, 'the first account is "admin" unless named');
        $this->assertTrue($admin->isAdmin() && $admin->ownsMainLibrary());
        $this->assertSame($admin->id, $result['account']->id);
        $this->assertTrue(Passwords::verify('a long password', $admin->passwordHash));
        $this->assertSame(null, $settings->get('password_hash'), 'the password lives with the account only');
        $this->assertSame($result['key']->publicKey, Vault::unlockWithPassword($settings, 'a long password')->publicKey);
        $this->assertSame('pt-BR', $settings->get('language'));
        $this->assertSame('dark', $settings->get('theme'));
        $this->assertTrue(preg_match('/^web-[0-9a-f-]{36}$/', (string) $settings->get('device_id')) === 1);
        $this->assertFalse(is_file("$root/.install.lock"));
        $this->assertThrows(InstallError::class, static fn () => (new Installer($root))->prepare(''), 'already_installed');
    }

    public function testFinishRejectsWeakPasswordAndUnknownValues(): void
    {
        $root = $this->temporarySite();
        $this->assertThrows(InstallError::class, static fn () => (new Installer($root))->finish(['password' => 'short']), 'password_too_short');
        $this->assertFalse(is_file("$root/config.php"));
        (new Installer($root))->finish(['password' => 'a long password', 'language' => 'xx', 'theme' => 'neon']);
        $settings = new Settings(Database::open(Config::load($root)->databasePath()));
        $this->assertSame('en', $settings->get('language'));
        $this->assertSame('system', $settings->get('theme'));
    }

    public function testDataFolderOutsideTheSiteIsStoredAbsolute(): void
    {
        $root = $this->temporarySite();
        $outside = $this->temporaryDir() . '/library';
        (new Installer($root))->finish(['password' => 'a long password', 'dataDir' => $outside]);
        $this->assertSame($outside, Config::load($root)->get('data_dir'));
        $this->assertTrue(is_file("$outside/foliore.sqlite"));
    }

    public function testConfigFolderFromTheEnvironment(): void
    {
        // The Docker image keeps config.php and the library in its volume, apart from the code.
        $root = $this->temporarySite();
        $volume = $this->temporaryDir();
        putenv(Config::DIRECTORY_VARIABLE . '=' . $volume . '/');
        try {
            $this->assertSame($volume, Config::directory($root));
            $this->assertSame("$volume/data", Config::defaultDataDir($root));
            $installer = new Installer($root);
            $this->assertFalse($installer->isInstalled());
            $installer->finish(['password' => 'a long password', 'dataDir' => '']);
            $this->assertTrue(is_file("$volume/config.php"));
            $this->assertFalse(is_file("$root/config.php"), 'nothing is written next to the code');
            $this->assertFalse(file_exists("$volume/.install.lock"));
            $this->assertTrue($installer->isInstalled());
            $config = Config::load($root);
            $this->assertTrue($config->installed());
            $this->assertSame("$volume/data", $config->dataDir());
            $this->assertTrue(is_file("$volume/data/foliore.sqlite"));
        } finally {
            putenv(Config::DIRECTORY_VARIABLE);
        }
        $this->assertSame($root, Config::directory($root));
        $this->assertSame('data', Config::defaultDataDir($root));
        $this->assertFalse(Config::load($root)->installed());
    }

    public function testReinstallKeepsLibraryAndResetsPassword(): void
    {
        $root = $this->temporarySite();
        (new Installer($root))->finish(['password' => 'first password', 'username' => 'Johan']);
        $pdo = Database::open("$root/data/foliore.sqlite");
        $settings = new Settings($pdo);
        $deviceId = $settings->get('device_id');
        $settings->set('secret.drive_refresh_token', 'v1:sealed');
        $pdo->exec("INSERT INTO sessions (id_hash, csrf_token, created_at, last_seen_at, expires_at) VALUES ('h', 'c', 1, 1, 9999999999)");
        unset($pdo, $settings);

        unlink("$root/config.php"); // what a person does after forgetting the password
        $prepared = (new Installer($root))->prepare('data');
        $this->assertTrue($prepared['existingLibrary']);
        (new Installer($root))->finish(['password' => 'second password', 'dataDir' => 'data', 'username' => 'johan']);

        $pdo = Database::open("$root/data/foliore.sqlite");
        $settings = new Settings($pdo);
        $this->assertSame($deviceId, $settings->get('device_id'), 'the sync identity survives');
        $owner = (new Accounts($pdo))->owner();
        $this->assertSame(1, (new Accounts($pdo))->count(), 'the first account is reset, not duplicated');
        $this->assertSame('johan', $owner->username);
        $this->assertTrue(Passwords::verify('second password', $owner->passwordHash));
        $this->assertSame(null, $settings->get('secret.drive_refresh_token'), 'secrets sealed with the old key are dropped');
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM sessions')->fetchColumn());
    }

    public function testMigratorBacksUpBeforeUpgrading(): void
    {
        $dir = $this->temporaryDir();
        mkdir("$dir/migrations");
        file_put_contents("$dir/migrations/001_first.sql", 'CREATE TABLE a (x INTEGER);');
        $pdo = Database::open("$dir/db.sqlite");
        $migrator = new Migrator($pdo, "$dir/migrations", "$dir/backups");
        $this->assertSame(1, $migrator->migrate());
        $this->assertFalse(is_dir("$dir/backups"), 'a new database needs no backup');
        $this->assertSame(0, $migrator->migrate());

        file_put_contents("$dir/migrations/002_second.sql", 'CREATE TABLE b (y INTEGER);');
        file_put_contents("$dir/migrations/notes.sql", 'DROP TABLE a;');
        $this->assertSame(1, $migrator->migrate());
        $this->assertSame(2, $migrator->currentVersion());
        $backups = glob("$dir/backups/foliore-v001-*.sqlite") ?: [];
        $this->assertSame(1, count($backups));
        $this->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'a'")->fetchColumn(), 'files that do not follow NNN_name.sql are ignored');
    }

    public function testRealMigrationsApply(): void
    {
        $pdo = Database::open($this->temporaryDir() . '/db.sqlite');
        $migrator = new Migrator($pdo, dirname(__DIR__) . '/app/migrations');
        $migrator->migrate();
        $this->assertSame($migrator->latestVersion(), $migrator->currentVersion());
        $this->assertSame('ok', $pdo->query('PRAGMA integrity_check')->fetchColumn());
    }
}
