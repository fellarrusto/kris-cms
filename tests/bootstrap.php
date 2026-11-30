<?php
declare(strict_types=1);

/**
 * Bootstrap dei test: autoload, helper di costruzione entita e rendering,
 * e copia isolata del progetto per i test di pagina.
 *
 * Regola: i test non devono MAI leggere o scrivere data/. Usano le fixture
 * congelate in tests/fixtures/, cosi modificare i contenuti del sito non
 * rompe la suite.
 */

define('KRIS_ROOT', dirname(__DIR__));
define('KRIS_TESTS', __DIR__);

/** Cartella da copiare in un sito di prova: i template vengono da tests/theme (il tema della 1.x, legato alle fixture), non dal sito demo. */
function siteSource(string $folder): string
{
    return $folder === 'template' ? KRIS_TESTS . '/theme' : KRIS_ROOT . '/' . $folder;
}

require_once KRIS_ROOT . '/kris/bootstrap.php';

use Kris\Entity\Entity;
use Kris\Template\TemplateEngine;

/** Entita costruita al volo, senza toccare il filesystem. */
/**
 * Un contenuto del formato 2 costruito a mano da campi scritti come nel
 * formato 1 ({name, type, value}): plain è un testo condiviso, un valore per
 * lingua un campo localizzato, array un elenco.
 */
function makeEntity(array $fields, int $id = 0, string $name = 'test'): Entity
{
    [$values, $defs] = entityParts($fields);
    return new Entity($name, $id, $values, $defs);
}

/** @return array{0: array, 1: array} valori e definizioni per nome */
function entityParts(array $fields): array
{
    $values = [];
    $defs = [];
    foreach ($fields as $f) {
        $name = $f['name'];
        if ($f['type'] === 'array') {
            $of = [];
            $items = [];
            foreach ($f['value'] as $child) {
                [$v, $d] = entityParts($child['data'] ?? []);
                $of += $d;
                $items[] = ['id' => $child['id']] + (!empty($child['hidden']) ? ['hidden' => true] : []) + ['values' => $v];
            }
            $defs[$name] = ['name' => $name, 'type' => 'list', 'of' => array_values($of)];
            $values[$name] = $items;
            continue;
        }
        $localized = is_array($f['value']);
        $type = ['plain' => 'text', 'image' => 'media'][$f['type']] ?? $f['type'];
        $defs[$name] = ['name' => $name, 'type' => $type, 'localized' => $localized];
        $one = fn($v) => $type === 'boolean' ? $v === '1' : $v;
        $values[$name] = $localized ? array_map($one, $f['value']) : $one($f['value']);
    }
    return [$values, $defs];
}

function fieldPlain(string $name, string $value): array
{
    return ['name' => $name, 'type' => 'plain', 'value' => $value];
}

function fieldText(string $name, array $translations): array
{
    return ['name' => $name, 'type' => 'text', 'value' => $translations];
}

/** Rende un template al volo (senza file) contro un'entita costruita a mano. */
function renderTemplate(string $html, Entity $entity, string $lang = 'it'): string
{
    return (new TemplateEngine($lang))->render($html, $entity);
}

/**
 * I documenti del formato 1 delle fixture (contenuti, schema, due lingue,
 * pagine della repo) convertiti nel formato 2 dalla migrazione 0009.
 * $prepare cambia i documenti del formato 1 prima della conversione.
 *
 * @return array{schema: array, content: array, settings: array}
 */
function format2Fixture(?callable $prepare = null, array $templates = []): array
{
    $files = [
        'k_data' => json_decode((string) file_get_contents(KRIS_TESTS . '/fixtures/k_data.json'), true),
        'k_model' => json_decode((string) file_get_contents(KRIS_TESTS . '/fixtures/k_model.json'), true),
        'cms_settings' => ['languages' => ['it', 'en']],
        'allowed_pages' => json_decode((string) file_get_contents(KRIS_TESTS . '/fixtures/allowed_pages.json'), true),
        'seo' => null,
    ];
    if ($prepare !== null) $files = $prepare($files);
    $files['templates'] = $templates;
    return ((require KRIS_ROOT . '/kris/migrations/0009_formato_2.php')['up'])($files);
}

/** Scrive nel sito i documenti del formato 2 (data/schema.json, content.json, settings.json). */
function writeFormat2(string $root, array $docs): void
{
    if (!is_dir("{$root}/data")) mkdir("{$root}/data", 0777, true);
    foreach (['schema', 'content', 'settings'] as $doc) {
        file_put_contents("{$root}/data/{$doc}.json", json_encode($docs[$doc], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    \Kris\Store\Site::forget();
}

/**
 * Copia isolata del progetto con le fixture al posto di data/.
 * Creata una volta per esecuzione e riusata da tutti i test di pagina.
 */
function projectSandbox(): string
{
    static $dir = null;
    if ($dir !== null) return $dir;

    $dir = sys_get_temp_dir() . '/kris-tests-' . getmypid();
    if (is_dir($dir)) rrmdir($dir);
    mkdir($dir, 0777, true);

    foreach (['index.php', 'sitemap.php'] as $stub) {
        copy(KRIS_ROOT . '/' . $stub, $dir . '/' . $stub);
    }
    foreach (['kris', 'template', 'config'] as $folder) {
        rcopy(siteSource($folder), $dir . '/' . $folder);
    }
    rcopy(KRIS_TESTS . '/fixtures', $dir . '/data');
    // Le fixture sono un sito della 1.x: pagine e SEO stanno in config/
    foreach (['allowed_pages', 'seo'] as $name) rename("{$dir}/data/{$name}.json", "{$dir}/config/{$name}.json");

    register_shutdown_function(fn() => rrmdir($dir));
    return $dir;
}

/**
 * Rende una pagina pubblica come farebbe una richiesta HTTP, in un processo
 * separato: un errore fatale nella pagina non deve uccidere la suite.
 *
 * @return array{output: string, status: int, fatal: ?string}
 */
/** Output di uno script pubblico della sandbox (per esempio sitemap.php). */
function runScript(string $sandbox, string $script, array $query = []): string
{
    return renderPage($query, $sandbox, $script)['output'];
}

/**
 * Come renderPage, ma segue i redirect verso il sito (al massimo 5) come un
 * browser: dalla 2.0 index.php?page=… porta con un 301 all'indirizzo leggibile.
 * 'redirects' elenca i passaggi fatti, [stato, indirizzo].
 */
function renderPage(array $query, ?string $sandbox = null, string $script = 'index.php', bool $asAdmin = false, array $cookies = []): array
{
    $redirects = [];
    $original = $GLOBALS['KRIS_TEST_REQUEST_URI'] ?? null;
    $uri = $original;
    for ($hop = 0; ; $hop++) {
        $GLOBALS['KRIS_TEST_REQUEST_URI'] = $uri;
        $page = renderOnce($query, $sandbox, $script, $asAdmin, $cookies);
        $GLOBALS['KRIS_TEST_REQUEST_URI'] = $original;
        $location = $page['location'];
        if ($hop >= 5 || !in_array($page['status'], [301, 302], true) || $location === null || !str_starts_with($location, '/')) break;
        $redirects[] = [$page['status'], $location];
        $uri = $location;
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $script = 'index.php';
    }
    return $page + ['redirects' => $redirects];
}

/** Una sola richiesta, senza seguire i redirect. */
function renderOnce(array $query, ?string $sandbox = null, string $script = 'index.php', bool $asAdmin = false, array $cookies = []): array
{
    $sandbox ??= projectSandbox();
    $harness = KRIS_TESTS . '/harness/render.php';

    $cmd = phpCommand($harness);

    // I parametri passano dall'environment: su Windows escapeshellarg()
    // sostituisce i '%' con spazi e corromperebbe i valori urlencoded.
    $env = getenv();
    $env['KRIS_QUERY'] = http_build_query($query);
    $env['KRIS_SCRIPT'] = $script;
    $env['KRIS_REQUEST_URI'] = $GLOBALS['KRIS_TEST_REQUEST_URI'] ?? '';
    $env['KRIS_ACCEPT_LANGUAGE'] = $GLOBALS['KRIS_TEST_ACCEPT_LANGUAGE'] ?? '';
    $env['KRIS_USER_AGENT'] = $GLOBALS['KRIS_TEST_USER_AGENT'] ?? '';
    $env['KRIS_TEST_ADMIN'] = $asAdmin ? '1' : '0';
    $env['KRIS_COOKIES'] = http_build_query($cookies);

    $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = proc_open($cmd, $descriptors, $pipes, $sandbox, $env);
    if (!is_resource($proc)) {
        throw new RuntimeException('impossibile avviare il processo di rendering');
    }
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    foreach ($pipes as $p) fclose($p);
    proc_close($proc);

    $fatal = null;
    if (preg_match('/(PHP )?Fatal error:.*/', $stderr, $m)) {
        $fatal = trim($m[0]);
    }

    // L'harness stampa lo stato come prima riga: "KRIS-STATUS: 200"
    $status = 200;
    if (preg_match('/^KRIS-STATUS: (\d+)\n/', $stdout, $m)) {
        $status = (int) $m[1];
        $stdout = substr($stdout, strlen($m[0]));
    }

    $location = null;
    if (preg_match('/^KRIS-LOCATION: (.*)\n/', $stdout, $m)) {
        $location = $m[1];
        $stdout = substr($stdout, strlen($m[0]));
    }

    return ['output' => $stdout, 'status' => $status, 'fatal' => $fatal, 'location' => $location];
}

/**
 * Comando per eseguire uno script PHP in un processo separato con le stesse
 * estensioni di aggiornamento del processo dei test, anche se sono state
 * caricate con -d extension=... invece che dal php.ini.
 */
function phpCommand(string $script): string
{
    $cmd = escapeshellarg(PHP_BINARY);
    foreach (['sodium' => 'sodium', 'zip' => 'zip'] as $ext => $name) {
        if (extension_loaded($ext) && !kris_ext_in_ini($ext)) {
            $cmd .= ' -d extension=' . $name;
        }
    }
    return $cmd . ' ' . escapeshellarg($script);
}

/** Vero se l'estensione e gia attivata dal php.ini (ripeterla darebbe un avviso). */
function kris_ext_in_ini(string $ext): bool
{
    static $cache = [];
    if (!isset($cache[$ext])) {
        $out = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg("echo extension_loaded('{$ext}') ? 1 : 0;"));
        $cache[$ext] = trim((string) $out) === '1';
    }
    return $cache[$ext];
}

/** Confronto con un golden file; con --update-snapshots lo riscrive. */
function assertMatchesSnapshot(string $name, string $actual): void
{
    $file = KRIS_TESTS . '/snapshots/' . $name . '.html';
    // ?v= viene dalla data di modifica del file (Assets::version): cambia a ogni checkout, non fa parte della pagina
    $actual = (string) preg_replace('#(\.(?:css|js))\?v=[0-9a-z]+#', '$1', $actual);

    if (!empty($GLOBALS['kris_update_snapshots']) || !file_exists($file)) {
        if (!is_dir(dirname($file))) mkdir(dirname($file), 0777, true);
        file_put_contents($file, $actual);
        if (empty($GLOBALS['kris_update_snapshots'])) {
            fail("snapshot '{$name}' non esisteva ed e stato creato: rilancia la suite per confrontarlo");
        }
        return;
    }

    // I fine riga vengono normalizzati: su Windows git converte i file in
    // CRLF al checkout, e senza questo ogni snapshot fallirebbe per un
    // motivo che non ha niente a che vedere con la pagina.
    $normalize = fn(string $s): string => str_replace("\r\n", "\n", $s);

    $expected = $normalize(file_get_contents($file));
    $actual   = $normalize($actual);
    if ($expected === $actual) return;

    // Prima riga che differisce, per un messaggio leggibile.
    $e = explode("\n", $expected);
    $a = explode("\n", $actual);
    $line = 0;
    while ($line < max(count($e), count($a)) && ($e[$line] ?? null) === ($a[$line] ?? null)) $line++;

    fail(sprintf(
        "snapshot '%s' diverso alla riga %d\n   atteso:   %s\n   ottenuto: %s",
        $name,
        $line + 1,
        var_export(trim($e[$line] ?? '(fine file)'), true),
        var_export(trim($a[$line] ?? '(fine file)'), true)
    ));
}

// --- utility filesystem -------------------------------------------------

function rcopy(string $src, string $dst): void
{
    if (!is_dir($dst)) mkdir($dst, 0777, true);
    foreach (scandir($src) as $item) {
        if ($item === '.' || $item === '..') continue;
        $from = $src . '/' . $item;
        $to   = $dst . '/' . $item;
        is_dir($from) ? rcopy($from, $to) : copy($from, $to);
    }
}

function rrmdir(string $dir): void
{
    if (!is_dir($dir)) return;
    foreach (scandir($dir) as $item) {
        if ($item === '.' || $item === '..') continue;
        $path = $dir . '/' . $item;
        is_dir($path) ? rrmdir($path) : @unlink($path);
    }
    @rmdir($dir);
}
