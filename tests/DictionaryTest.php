<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\App;
use Foliore\Dictionary\DefinitionHtml;
use Foliore\Dictionary\DictZip;
use Foliore\Dictionary\StarDict;
use Foliore\Http\Response;
use Foliore\Security\Sessions;

/**
 * Dictionaries in the StarDict format (the one KOReader reads): words are
 * found by halves in the sorted index, in either letter case, and through
 * their other forms; definitions are read from the chunked .dict.dz.
 * Settings › Dictionaries adds them from the catalog on GitHub, the reader
 * looks words up, and devices take their files.
 */
final class DictionaryTest extends TestCase
{
    private int $now = 1_800_000_000;
    /** @var array<string, string> what the fake GitHub serves, by file name */
    private array $served = [];
    /** @var list<string> */
    private array $asked = [];

    public function testDictionariesAreAddedFromTheCatalogAndLookedUp(): void
    {
        [$app, $call] = $this->installed();
        $this->publish('pt-pt', ['correr' => '<p>mover-se com <a href="bword://rapidez">rapidez</a></p><img src="x.png">', 'casa' => '<p>morada</p>'], ['correndo' => 'correr']);
        $this->publish('pt-en', ['correr' => '<p>to run</p>', 'saudade' => '<p>longing</p>'], ['correndo' => 'correr']);
        $this->publish('en-pt', ['run' => '<p>correr</p>']);
        $this->publish('en-en', ['run' => '<p>to move <span class="ipa" style="color:red">/ɹʌn/</span></p>', 'dog' => '<p>an animal</p>']);
        $this->publish('fr-en', ['maison' => '<p>house</p>', 'homme' => '<p>man</p>']);
        $this->publishCatalog();

        // Nothing until an administrator adds a language; the definitions start in the first account's language and English.
        $state = self::body($call('GET', 'dictionaries', null, ['catalog' => '1']));
        $this->assertSame([[], ['pt', 'en'], null, true], [$state['installed'], $state['definitions'], $state['catalogError'], $state['admin']]);
        $this->assertSame(['en-en', 'en-pt', 'fr-en', 'pt-en', 'pt-pt'], array_column($state['catalog'], 'id'));
        $missing = self::body($call('GET', 'dictionary/lookup', null, ['word' => 'casa', 'lang' => 'pt-BR']))['missing'];
        $this->assertSame(['pt', ['pt-en', 'pt-pt'], true], [$missing['words'], $missing['ids'], $missing['admin']]);
        $this->assertSame(strlen($this->served['pt-en.zip']) + strlen($this->served['pt-pt.zip']), $missing['size']);

        foreach (['pt-pt', 'pt-en', 'en-en', 'en-pt', 'fr-en'] as $id) {
            $added = $call('POST', 'dictionaries/install', ['id' => $id]);
            $this->assertSame(200, $added->status, $added->body);
        }
        $this->assertSame(['en-en', 'en-pt', 'fr-en', 'pt-en', 'pt-pt'], array_column(self::body($call('GET', 'dictionaries'))['installed'], 'id'));
        $dir = $app->config()->dataDir() . '/dictionaries';
        $this->assertTrue(is_file("$dir/pt-pt/pt-pt.idx.at") && is_file("$dir/pt-pt/pt-pt.syn.at"), 'indexed once, when added');
        $this->assertSame(['.lock', 'en-en', 'en-pt', 'fr-en', 'pt-en', 'pt-pt'], array_values(array_diff(scandir($dir), ['.', '..'])), 'nothing left behind');

        // A word of a Portuguese book: the reader's language first (pt-BR), its forms, and links to other words.
        $found = self::body($call('GET', 'dictionary/lookup', null, ['word' => '«Correndo,»', 'lang' => 'pt-BR']));
        $this->assertSame('Correndo', $found['word']);
        $this->assertSame(null, $found['missing']);
        $this->assertSame([['pt-pt', 'pt', 'correr'], ['pt-en', 'en', 'correr']], array_map(static fn (array $r): array => [$r['id'], $r['definitions'], $r['entries'][0]['word']], $found['results']));
        $this->assertSame('<p>mover-se com <a data-word="rapidez">rapidez</a></p>', $found['results'][0]['entries'][0]['html']);

        // English words in a Portuguese book are found in the English dictionaries when Portuguese has none.
        $english = self::body($call('GET', 'dictionary/lookup', null, ['word' => 'dog', 'lang' => 'pt']));
        $this->assertSame([['en-en', 'en']], array_map(static fn (array $r): array => [$r['id'], $r['words']], $english['results']));
        // A word of an English book: its English definitions first, then the reader's language.
        $run = self::body($call('GET', 'dictionary/lookup', null, ['word' => 'run', 'lang' => 'en-US']))['results'];
        $this->assertSame(['en-en', 'en-pt'], array_column($run, 'id'));
        $this->assertSame('<p>to move <span class="ipa">/ɹʌn/</span></p>', $run[0]['entries'][0]['html']);
        // An elided article and a curly apostrophe.
        $this->assertSame('homme', self::body($call('GET', 'dictionary/lookup', null, ['word' => 'l’homme', 'lang' => 'fr']))['results'][0]['entries'][0]['word']);
        // A book in a language with no dictionary: what could be added (here, nothing the catalog has).
        $german = self::body($call('GET', 'dictionary/lookup', null, ['word' => 'Haus', 'lang' => 'de']))['missing'];
        $this->assertSame(['de', [], 0], [$german['words'], $german['ids'], $german['size']]);

        // The order of the definitions follows Settings after the reader's own language.
        $this->assertSame(['en', 'pt'], self::body($call('POST', 'dictionaries/definitions', ['definitions' => ['en', 'pt', 'en']]))['definitions']);
        $this->assertSame(['pt-pt', 'pt-en'], array_column(self::body($call('GET', 'dictionary/lookup', null, ['word' => 'correr', 'lang' => 'pt']))['results'], 'id'));
        $this->assertSame('invalid_field', self::errorCode($call('POST', 'dictionaries/definitions', ['definitions' => ['xx']])));

        // A newer catalog marks what can be updated; updating replaces the files.
        $this->publish('fr-en', ['maison' => '<p>house, home</p>']);
        $this->publishCatalog();
        $this->now += 86_401;
        $state = self::body($call('GET', 'dictionaries', null, ['catalog' => '1']));
        $this->assertSame(['fr-en'], array_column(array_filter($state['installed'], static fn (array $d): bool => $d['update']), 'id'));
        $this->assertSame(200, $call('POST', 'dictionaries/install', ['id' => 'fr-en'])->status);
        $this->assertSame('<p>house, home</p>', self::body($call('GET', 'dictionary/lookup', null, ['word' => 'maison', 'lang' => 'fr']))['results'][0]['entries'][0]['html']);

        $this->assertSame(['en-en', 'en-pt', 'pt-en', 'pt-pt'], array_column(self::body($call('POST', 'dictionaries/remove', ['id' => 'fr-en']))['installed'], 'id'));
        $this->assertFalse(is_dir("$dir/fr-en"));
    }

    public function testTheDefinitionsChosenFollowWhatIsTicked(): void
    {
        [, $call] = $this->installed();
        $this->publish('pt-pt', ['casa' => '<p>morada</p>']);
        $this->publish('de-en', ['Haus' => '<p>house</p>']);
        $this->publish('de-de', ['Haus' => '<p>Gebäude</p>']);
        $this->publish('la-en', ['domus' => '<p>house</p>']);
        $this->publish('ar-fr', ['bayt' => '<p>maison</p>']);
        $this->publish('ar-it', ['bayt' => '<p>casa</p><p>dimora</p>']);
        $this->publishCatalog();
        $chosen = static fn ($response): array => self::body($response)['definitions'];

        // German with English definitions only: Portuguese stays chosen, for the next language.
        $this->assertSame(['pt', 'en'], $chosen($call('POST', 'dictionaries/install', ['id' => 'de-en'])));
        // German definitions ticked too: they join, after the others.
        $this->assertSame(['pt', 'en', 'de'], $chosen($call('POST', 'dictionaries/install', ['id' => 'de-de'])));
        // Their last dictionary taken out: so are they.
        $this->assertSame(['pt', 'en'], $chosen($call('POST', 'dictionaries/remove', ['id' => 'de-de'])));
        // The last dictionary taken out: the definitions stay for the next language.
        $this->assertSame(['pt', 'en'], $chosen($call('POST', 'dictionaries/remove', ['id' => 'de-en'])));

        // The reader offers what Settings would bring: the definitions chosen it has, else English, else its biggest.
        $this->assertSame(['pt'], $chosen($call('POST', 'dictionaries/definitions', ['definitions' => ['pt']])));
        $missing = static fn (string $lang): array => self::body($call('GET', 'dictionary/lookup', null, ['word' => 'x', 'lang' => $lang]))['missing']['ids'];
        $this->assertSame(['pt-pt'], $missing('pt'));
        $this->assertSame(['la-en'], $missing('la'));
        $this->assertSame(['ar-it'], $missing('ar'));
    }

    public function testADownloadThatIsNotTheCatalogsIsRefused(): void
    {
        [$app, $call] = $this->installed();
        $this->publish('pt-pt', ['casa' => '<p>morada</p>']);
        $this->publishCatalog();
        $this->served['pt-pt.zip'] .= 'x';
        $this->assertSame('dictionary_damaged', self::errorCode($call('POST', 'dictionaries/install', ['id' => 'pt-pt'])));
        $this->assertSame('dictionary_not_found', self::errorCode($call('POST', 'dictionaries/install', ['id' => 'xx-yy'])));

        // A ZIP that would write outside its folder: those entries are never unpacked.
        $this->publish('pt-pt', ['casa' => '<p>morada</p>']);
        $source = new \ZipArchive();
        $whole = $this->temporaryDir() . '/whole.zip';
        file_put_contents($whole, $this->served['pt-pt.zip']);
        $source->open($whole);
        $source->addFromString('../escaped.txt', 'no');
        $source->addFromString('res/../../escaped.txt', 'no');
        $source->close();
        $this->served['pt-pt.zip'] = (string) file_get_contents($whole);
        $this->entries['pt-pt'] = ['size' => strlen($this->served['pt-pt.zip']), 'sha256' => hash('sha256', $this->served['pt-pt.zip'])] + $this->entries['pt-pt'];
        $this->publishCatalog();
        $this->now += 86_401;
        $this->assertSame(200, $call('POST', 'dictionaries/install', ['id' => 'pt-pt'])->status);
        $dir = $app->config()->dataDir();
        $this->assertFalse(is_file("$dir/escaped.txt") || is_file("$dir/dictionaries/escaped.txt"));

        // GitHub without the catalog: the list it gave last is used; with none, Settings says so and lists what is here.
        $this->served = [];
        $this->now += 86_401;
        $state = self::body($call('GET', 'dictionaries', null, ['catalog' => '1', 'refresh' => '1']));
        $this->assertSame([['pt-pt'], null, 1], [array_column($state['installed'], 'id'), $state['catalogError'], count($state['catalog'])]);
        $app->instanceSettings()->delete('dictionaries.catalog');
        $state = self::body($call('GET', 'dictionaries', null, ['catalog' => '1']));
        $this->assertSame([['pt-pt'], 'dictionaries_unavailable', null], [array_column($state['installed'], 'id'), $state['catalogError'], $state['catalog']]);
    }

    public function testMembersReadAndDevicesTakeTheFiles(): void
    {
        [$app, $call, $cookies, $csrf] = $this->installed();
        $this->publish('pt-pt', ['casa' => '<p>morada</p>'], ['casas' => 'casa']);
        $this->publishCatalog();
        $this->assertSame(200, $call('POST', 'dictionaries/install', ['id' => 'pt-pt'])->status);

        // A member looks words up and sees what is here, but adds and removes nothing.
        $created = $this->request($app, 'POST', 'users/create', ['username' => 'ana', 'password' => 'temporary pass', 'role' => 'member'], $cookies, $csrf);
        $this->assertSame(200, $created->status, $created->body);
        $signedIn = $this->request($app, 'POST', 'auth/login', ['username' => 'ana', 'password' => 'temporary pass', 'newPassword' => 'ana own password']);
        $member = [Sessions::COOKIE => (string) self::cookieValue($signedIn, Sessions::COOKIE)];
        $memberCsrf = ['X-Foliore-CSRF' => self::body($signedIn)['csrf']];
        $this->assertSame('casa', self::body($this->request($app, 'GET', 'dictionary/lookup', null, $member, [], '203.0.113.7', ['word' => 'casas', 'lang' => 'pt']))['results'][0]['entries'][0]['word']);
        $state = self::body($this->request($app, 'GET', 'dictionaries', null, $member, [], '203.0.113.7', ['catalog' => '1']));
        $this->assertSame([['pt-pt'], null, false], [array_column($state['installed'], 'id'), $state['catalog'], $state['admin']]);
        foreach (['dictionaries/install', 'dictionaries/remove', 'dictionaries/definitions'] as $route) {
            $this->assertSame('admin_only', self::errorCode($this->request($app, 'POST', $route, ['id' => 'pt-pt', 'definitions' => []], $member, $memberCsrf)), $route);
        }

        // A device lists the dictionaries and takes their files as they are, for KOReader.
        $token = self::body($this->request($app, 'POST', 'auth/device', ['username' => 'admin', 'password' => 'correct horse battery', 'name' => 'Kindle']))['token'];
        $device = fn (string $route, array $query = [], array $headers = []): Response => $this->request($app, 'GET', $route, null, [], $headers + ['Authorization' => 'Bearer ' . $token], '198.51.100.30', $query);
        $list = self::body($device('device/dictionaries'))['dictionaries'];
        $this->assertSame(['pt-pt', 'pt', 'pt'], [$list[0]['id'], $list[0]['words'], $list[0]['definitions']]);
        $this->assertSame(['pt-pt.ifo', 'pt-pt.idx', 'pt-pt.syn', 'pt-pt.dict.dz', 'pt-pt.css'], array_column($list[0]['files'], 'name'));
        $file = $device('device/dictionary-file', ['id' => 'pt-pt', 'file' => 'pt-pt.idx']);
        $this->assertSame(200, $file->status);
        $dir = $app->config()->dataDir() . '/dictionaries/pt-pt';
        $this->assertSame((string) file_get_contents("$dir/pt-pt.idx"), $file->output());
        $this->assertSame(304, $device('device/dictionary-file', ['id' => 'pt-pt', 'file' => 'pt-pt.idx'], ['If-None-Match' => $file->headers['ETag']])->status);
        foreach (['pt-pt.idx.at', 'dictionary.json', '../pt-pt/pt-pt.ifo', ''] as $name) {
            $this->assertSame(404, $device('device/dictionary-file', ['id' => 'pt-pt', 'file' => $name])->status, $name);
        }
        $this->assertSame(200, $device('dictionary/lookup', ['word' => 'casa', 'lang' => 'pt'])->status);
        $this->assertSame('not_for_devices', self::errorCode($this->request($app, 'POST', 'dictionaries/remove', ['id' => 'pt-pt'], [], ['Authorization' => 'Bearer ' . $token], '198.51.100.30')));
    }

    public function testDefinitionsKeepTextAndLinksToOtherWordsOnly(): void
    {
        $html = '<section class="mw-parser-output" lang="pt"><h4>Substantivo</h4><p><b>sau.<u>da</u>.de</b>, <i>feminino</i></p>'
            . '<ol><li onclick="x()"><a title="memória" href="bword://mem%C3%B3ria">memória</a> e <a href="https://example.org">lá</a></li>'
            . '<li><span style="color:navy">(Sentimento)</span> <img src="res/x.png"><script>alert(1)</script></li></ol>'
            . '<h2>Tradução</h2><table><tr><td colspan="2" style="x">a</td><td rowspan="evil">b</td></tr></table>'
            . '<a href="bword://&quot;><script>">x</a><p><br></p></section>';
        $this->assertSame('<div><h4>Substantivo</h4><p><b>sau.<u>da</u>.de</b>, <i>feminino</i></p>'
            . '<ol><li><a data-word="memória">memória</a> e lá</li><li>(Sentimento) </li></ol>'
            . '<h4>Tradução</h4><table><tr><td colspan="2">a</td><td>b</td></tr></table>'
            . '<a data-word="&quot;&gt;&lt;script&gt;">x</a></div>', DefinitionHtml::clean($html));
        $this->assertSame("a &lt;b&gt;<br>\nc", DefinitionHtml::clean("a <b>\nc", 'm'));
    }
    public function testAWordIsFoundInEitherCaseAndThroughItsForms(): void
    {
        $dir = $this->dictionary('pt-pt', [
            'Pitanga' => '<p>município do Paraná</p>',
            'casa' => '<p>construção onde se mora</p>',
            'correr' => '<p>mover-se com rapidez</p>',
            'monotonia' => '<p>qualidade do que é monótono</p>',
            'pitanga' => '<p>fruto da pitangueira</p>',
            'água' => '<p>líquido</p>',
        ], ['correndo' => 'correr', 'casas' => 'casa', 'corremos' => 'correr']);
        $dictionary = new StarDict($dir, 'pt-pt');
        $this->assertFalse($dictionary->indexed());

        $this->assertSame(['correr'], self::words($dictionary->lookup('correndo')));
        $this->assertSame(['casa'], self::words($dictionary->lookup('Casas')));
        $this->assertSame(['monotonia'], self::words($dictionary->lookup('MONOTONIA')));
        // The same writing comes first.
        $this->assertSame(['pitanga', 'Pitanga'], self::words($dictionary->lookup('pitanga')));
        $this->assertSame(['Pitanga', 'pitanga'], self::words($dictionary->lookup('Pitanga')));
        $this->assertSame(['água'], self::words($dictionary->lookup('Água')));
        $this->assertSame([], $dictionary->lookup('saudade'));
        $this->assertSame([], $dictionary->lookup(''));
        $this->assertSame('<p>mover-se com rapidez</p>', $dictionary->lookup('correr')[0]['definition']);
        $this->assertTrue($dictionary->indexed(), 'the lookup indexes are written beside the dictionary');
        $this->assertSame('Test', $dictionary->info['bookname']);
    }

    public function testDefinitionsAcrossChunksAreWhole(): void
    {
        $words = [];
        for ($i = 0; $i < 400; $i++) {
            $words[sprintf('word%03d', $i)] = '<p>' . str_repeat("definition $i ", 20) . '</p>';
        }
        // Small chunks: most definitions start in one chunk and end in the next.
        $dir = $this->dictionary('en-en', $words, [], 1000);
        $dictionary = new StarDict($dir, 'en-en');
        foreach ([0, 1, 199, 200, 398, 399] as $i) {
            $found = $dictionary->lookup(sprintf('word%03d', $i));
            $this->assertSame($words[sprintf('word%03d', $i)], $found[0]['definition'] ?? null, "word $i");
        }
    }

    public function testADictZipIsAlsoPlainGzip(): void
    {
        $path = $this->temporaryDir() . '/x.dict.dz';
        $text = str_repeat('abcdefghij', 5000);
        DictZip::write($path, $text, 4096);
        $this->assertSame($text, gzdecode((string) file_get_contents($path)));
        $this->assertSame(substr($text, 4096 * 3 - 2, 9), (new DictZip($path))->read(4096 * 3 - 2, 9), 'a read across two chunks');
    }

    /** @param list<array{word: string}> $found */
    private static function words(array $found): array
    {
        return array_map(static fn (array $entry): string => $entry['word'], $found);
    }

    /**
     * Writes a StarDict dictionary the way StarDict sorts it.
     *
     * @param array<string, string> $words
     * @param array<string, string> $forms form => headword
     */
    private function dictionary(string $name, array $words, array $forms = [], int $chunk = 58315, ?string $dir = null): string
    {
        $dir ??= $this->temporaryDir();
        $order = static function (string $a, string $b): int {
            $fold = static fn (string $s): string => strtr($s, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
            return strcmp($fold($a), $fold($b)) ?: strcmp($a, $b);
        };
        uksort($words, $order);
        $dict = '';
        $idx = '';
        $positions = [];
        foreach ($words as $word => $definition) {
            $positions[$word] = count($positions);
            $idx .= $word . "\0" . pack('NN', strlen($dict), strlen($definition));
            $dict .= $definition;
        }
        uksort($forms, $order);
        $syn = '';
        foreach ($forms as $form => $headword) {
            $syn .= $form . "\0" . pack('N', $positions[$headword]);
        }
        file_put_contents("$dir/$name.ifo", "StarDict's dict ifo file\nversion=3.0.0\nbookname=Test\nwordcount=" . count($words)
            . "\nsynwordcount=" . count($forms) . "\nidxfilesize=" . strlen($idx) . "\nsametypesequence=h\n");
        file_put_contents("$dir/$name.idx", $idx);
        if ($forms !== []) {
            file_put_contents("$dir/$name.syn", $syn);
        }
        DictZip::write("$dir/$name.dict.dz", $dict, $chunk);
        return $dir;
    }

    /**
     * An installed Foliore with a fake GitHub that serves $this->served.
     *
     * @return array{App, \Closure, array<string, string>, array<string, string>}
     */
    private function installed(): array
    {
        $app = new App($this->temporarySite(), fn (): int => $this->now);
        $app->updateFetch = function (string $url, ?string $saveTo): array {
            $this->asked[] = $url;
            $prefix = 'https://github.com/JohanKRS/foliore-web/releases/download/dictionaries/';
            $name = str_starts_with($url, $prefix) ? rawurldecode(substr($url, strlen($prefix))) : '';
            if (!isset($this->served[$name])) {
                return ['status' => 404, 'body' => 'Not Found'];
            }
            if ($saveTo !== null) {
                file_put_contents($saveTo, $this->served[$name]);
                return ['status' => 200];
            }
            return ['status' => 200, 'body' => $this->served[$name]];
        };
        $response = $this->request($app, 'POST', 'install/finish', [
            'password' => 'correct horse battery', 'passwordConfirm' => 'correct horse battery', 'dataDir' => '', 'language' => 'pt-BR', 'theme' => 'system',
        ]);
        $this->assertSame(200, $response->status, $response->body);
        $cookies = [Sessions::COOKIE => (string) self::cookieValue($response, Sessions::COOKIE)];
        $csrf = ['X-Foliore-CSRF' => self::body($response)['csrf']];
        $call = fn (string $method, string $route, ?array $body = null, array $query = []): Response
            => $this->request($app, $method, $route, $body, $cookies, $method === 'POST' ? $csrf : [], '203.0.113.7', $query);
        return [$app, $call, $cookies, $csrf];
    }

    /**
     * Puts dictionary $id on the fake GitHub, packed as tools/dictionaries/mirror.py packs it.
     *
     * @param array<string, string> $words
     * @param array<string, string> $forms
     */
    private function publish(string $id, array $words, array $forms = []): void
    {
        $dir = $this->dictionary($id, $words, $forms);
        file_put_contents("$dir/$id.css", 'p { margin: 0; }');
        $zip = $this->temporaryDir() . "/$id.zip";
        $archive = new \ZipArchive();
        $archive->open($zip, \ZipArchive::CREATE);
        foreach (scandir($dir) as $name) {
            if (is_file("$dir/$name")) {
                $archive->addFile("$dir/$name", $name);
            }
        }
        $archive->close();
        $this->served["$id.zip"] = (string) file_get_contents($zip);
        $this->entries[$id] = [
            'id' => $id, 'words' => explode('-', $id)[0], 'definitions' => explode('-', $id)[1], 'name' => "Wiktionary $id",
            'entries' => count($words), 'forms' => count($forms), 'bytes' => array_sum(array_map('filesize', glob("$dir/*"))),
            'size' => strlen($this->served["$id.zip"]), 'sha256' => hash('sha256', $this->served["$id.zip"]), 'date' => '2026-11-27',
        ];
    }

    /** @var array<string, array<string, mixed>> */
    private array $entries = [];

    private function publishCatalog(): void
    {
        $this->served['catalog.json'] = json_encode([
            'format' => 1,
            'source' => ['repository' => 'xxyzz/wiktionary_stardict', 'release' => '20261128'],
            'dictionaries' => array_values($this->entries) + [99 => ['id' => '../x', 'words' => '..', 'definitions' => 'x']],
        ], JSON_THROW_ON_ERROR);
    }
}
