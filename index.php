<?php
/*
 * ============================================================================
 *  Filox File Manager 1.0 — file manager web per server Linux
 * ----------------------------------------------------------------------------
 *  Copyright (C) 2026 Nunzio Grieco — https://nunziogrieco.it
 *
 *  Filox File Manager è stato ideato, specificato e collaudato da Nunzio Grieco.
 *  Il codice è stato scritto con l'assistenza di un sistema di intelligenza
 *  artificiale (Claude, di Anthropic), sulla base dei requisiti, delle scelte
 *  e delle verifiche dell'autore.
 *
 *  Questo programma è software libero: puoi ridistribuirlo e/o modificarlo
 *  secondo i termini della GNU General Public License pubblicata dalla
 *  Free Software Foundation, versione 3 o (a tua scelta) successiva.
 *  È distribuito nella speranza che sia utile, ma SENZA ALCUNA GARANZIA,
 *  nemmeno la garanzia implicita di COMMERCIABILITÀ o IDONEITÀ A UNO SCOPO
 *  PARTICOLARE. Vedi il file LICENSE o https://www.gnu.org/licenses/gpl-3.0.html
 *
 *  Componenti di terzi caricati dal browser: editor Ace (https://ace.c9.io),
 *  Copyright (c) 2010 Ajax.org B.V., licenza BSD.
 * ----------------------------------------------------------------------------
 *  Installazione: copiare questo file come index.php in una cartella del
 *  server web (es. /var/www/html/filemanager/) e aprirla dal browser.
 *  Alla prima apertura viene creato "fm-config.php" accanto a questo file.
 *  Per aggiornare basta sostituire questo file: utenti e impostazioni restano.
 *  Requisiti: PHP 8.1+ con le estensioni zip, mbstring, fileinfo, posix.
 * ============================================================================
 */
declare(strict_types=1);

if (PHP_VERSION_ID < 80100) {
    http_response_code(500);
    exit('Filox richiede PHP 8.1 o superiore (versione attuale: ' . PHP_VERSION . ').');
}

const FM_VERSION = '1.0.0';
define('FM_APP_DIR', realpath(__DIR__) ?: __DIR__);
define('FM_CONFIG_FILE', FM_APP_DIR . '/fm-config.php');
define('FM_STATE_FILE', FM_APP_DIR . '/fm-state.php');
const FM_PART_PREFIX = '.fm-part-';
const FM_ACE_URL = 'https://cdnjs.cloudflare.com/ajax/libs/ace/1.32.2';
const FM_LIST_LIMIT = 20000;

ini_set('display_errors', '0');
error_reporting(E_ALL);
if (function_exists('mb_internal_encoding')) mb_internal_encoding('UTF-8');

final class FmError extends RuntimeException {}

final class FM
{
    public static ?array $cfg = null;
    public static array $roots = [];
    public static string $lang = 'it';
}

function fail(string $msg): never
{
    throw new FmError($msg);
}

/** Ultimo errore PHP tradotto in italiano (per messaggi comprensibili). */
function fm_why(): string
{
    $e = error_get_last();
    if (!$e) return '';
    $m = $e['message'];
    $map = [
        'Permission denied' => 'permesso negato',
        'No space left on device' => 'spazio su disco esaurito',
        'Directory not empty' => 'la cartella non è vuota',
        'No such file or directory' => 'elemento non trovato',
        'Operation not permitted' => 'operazione non consentita (solo il proprietario o root può farlo)',
        'Read-only file system' => 'il disco è in sola lettura',
        'File exists' => 'esiste già',
        'Disk quota exceeded' => 'quota disco superata',
    ];
    foreach ($map as $en => $it) {
        if (stripos($m, $en) !== false) return " ($it)";
    }
    return '';
}

/* ---------------------------------------------------------------- config -- */

function fm_default_config(): array
{
    return [
        'users' => [],                // nome => ['hash' => ..., 'readonly' => false]
        'roots' => [],                // etichetta => percorso assoluto
        'session_timeout' => 1800,    // secondi di inattività prima della disconnessione
        'max_login_attempts' => 5,    // tentativi errati prima del blocco
        'lockout_minutes' => 15,      // durata del blocco
        'upload_max_mb' => 0,         // dimensione massima per file caricato (0 = nessun limite)
        'upload_blocked_ext' => [],   // estensioni vietate in upload, es. ['exe','sh']
        'editor_max_mb' => 5,         // dimensione massima dei file aperti nell'editor
        'allowed_ips' => [],          // IP o reti ammesse, es. ['192.168.1.0/24'] (vuoto = tutti)
        'timezone' => 'Europe/Rome',
    ];
}

function fm_load_config(): ?array
{
    if (!is_file(FM_CONFIG_FILE)) return null;
    $c = @include FM_CONFIG_FILE;
    if (!is_array($c)) return null;
    return array_replace(fm_default_config(), $c);
}

function fm_save_config(array $c): void
{
    $php = "<?php\n// Configurazione di Filox File Manager, generata automaticamente.\n"
         . "// Si può modificare a mano (es. cartelle autorizzate in 'roots').\nreturn "
         . var_export($c, true) . ";\n";
    fm_atomic_write(FM_CONFIG_FILE, $php, 0600);
    if (function_exists('opcache_invalidate')) @opcache_invalidate(FM_CONFIG_FILE, true);
}

function fm_atomic_write(string $file, string $data, int $mode): void
{
    $tmp = dirname($file) . '/' . FM_PART_PREFIX . bin2hex(random_bytes(6));
    if (@file_put_contents($tmp, $data, LOCK_EX) !== strlen($data)) {
        @unlink($tmp);
        fail('Impossibile scrivere ' . basename($file) . fm_why() . '. La cartella ' . dirname($file)
            . ' deve essere scrivibile dall\'utente ' . fm_proc_user());
    }
    @chmod($tmp, $mode);
    if (!@rename($tmp, $file)) {
        @unlink($tmp);
        fail('Impossibile salvare ' . basename($file) . fm_why());
    }
}

/** Stato persistente (blocchi per tentativi di accesso falliti). */
function fm_state(callable $fn): mixed
{
    $s = [];
    $fh = @fopen(FM_STATE_FILE, 'c+');
    if (!$fh) return $fn($s);
    flock($fh, LOCK_EX);
    $raw = (string)stream_get_contents($fh);
    if (($p = strpos($raw, "\n")) !== false) {
        $s = json_decode(substr($raw, $p + 1), true) ?: [];
    }
    $res = $fn($s);
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, "<?php exit; ?>\n" . json_encode($s));
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    @chmod(FM_STATE_FILE, 0600);
    return $res;
}

function fm_client_ip(): string
{
    return (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
}

function fm_lock_remaining(): int
{
    $ip = fm_client_ip();
    return fm_state(function (array &$s) use ($ip) {
        $now = time();
        foreach ($s['fail'] ?? [] as $k => $v) {
            if (($v['until'] ?? 0) < $now && ($v['t'] ?? 0) < $now - 3600) unset($s['fail'][$k]);
        }
        $f = $s['fail'][$ip] ?? null;
        return ($f && $f['until'] > $now) ? $f['until'] - $now : 0;
    });
}

function fm_register_fail(): void
{
    $cfg = FM::$cfg;
    fm_state(function (array &$s) use ($cfg) {
        $ip = fm_client_ip();
        $now = time();
        $f = $s['fail'][$ip] ?? ['n' => 0, 't' => $now, 'until' => 0];
        if ($now - $f['t'] > 3600) $f = ['n' => 0, 't' => $now, 'until' => 0];
        $f['n']++;
        $f['t'] = $now;
        if ($f['n'] >= max(1, (int)$cfg['max_login_attempts'])) {
            $f['until'] = $now + 60 * max(1, (int)$cfg['lockout_minutes']);
            $f['n'] = 0;
        }
        $s['fail'][$ip] = $f;
    });
}

function fm_clear_fail(): void
{
    $ip = fm_client_ip();
    fm_state(function (array &$s) use ($ip) { unset($s['fail'][$ip]); });
}

function fm_ip_allowed(array $list): bool
{
    if (!$list) return true;
    $ip = fm_client_ip();
    $a = @inet_pton($ip);
    foreach ($list as $rule) {
        $rule = trim((string)$rule);
        if ($rule === '') continue;
        if (!str_contains($rule, '/')) {
            if ($rule === $ip) return true;
            continue;
        }
        [$net, $bits] = explode('/', $rule, 2);
        $b = @inet_pton($net);
        if ($a === false || $b === false || strlen($a) !== strlen($b)) continue;
        $bits = (int)$bits;
        $bytes = intdiv($bits, 8);
        $rem = $bits % 8;
        if (substr($a, 0, $bytes) !== substr($b, 0, $bytes)) continue;
        if ($rem) {
            $m = chr((0xFF << (8 - $rem)) & 0xFF);
            if (($a[$bytes] & $m) !== ($b[$bytes] & $m)) continue;
        }
        return true;
    }
    return false;
}

function fm_proc_user(): string
{
    if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
        $u = @posix_getpwuid(posix_geteuid());
        if ($u) return $u['name'];
    }
    return get_current_user();
}

/* --------------------------------------------------------------- session -- */

function fm_is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['SERVER_PORT'] ?? '') == '443')
        || (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
}

function fm_session_start(): void
{
    $path = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'))), '/') . '/';
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('FMSESSID');
    session_set_cookie_params([
        'lifetime' => 0, 'path' => $path, 'secure' => fm_is_https(),
        'httponly' => true, 'samesite' => 'Strict',
    ]);
    session_start();
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

function fm_pw_fingerprint(string $hash): string
{
    return substr(hash('sha256', $hash), 0, 16);
}

function fm_reset_session(): void
{
    $_SESSION = [];
    session_regenerate_id(true);
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

function fm_current_user(): ?string
{
    $cfg = FM::$cfg;
    $u = $_SESSION['user'] ?? null;
    if (!is_string($u) || !isset($cfg['users'][$u])) return null;
    if (time() - (int)($_SESSION['last'] ?? 0) > (int)$cfg['session_timeout']) {
        fm_reset_session();
        $_SESSION['expired'] = 1;
        return null;
    }
    if (($_SESSION['pwfp'] ?? '') !== fm_pw_fingerprint($cfg['users'][$u]['hash'])) {
        fm_reset_session();
        return null;
    }
    $_SESSION['last'] = time();
    return $u;
}

/* ----------------------------------------------------------------- paths -- */

function fm_roots(array $cfg): array
{
    $r = [];
    foreach ($cfg['roots'] as $label => $p) {
        $rp = realpath((string)$p);
        if ($rp !== false && is_dir($rp) && !fm_inside($rp, FM_APP_DIR)) {
            $label = str_replace('/', '-', (string)$label);
            $r[$label === '' ? basename($rp) : $label] = $rp;
        }
    }
    return $r;
}

/** Divide un percorso virtuale in segmenti, rifiutando "..". */
function fm_parts(string $v): array
{
    if (str_contains($v, "\0")) fail('Percorso non valido');
    $out = [];
    foreach (explode('/', str_replace('\\', '/', $v)) as $p) {
        if ($p === '' || $p === '.') continue;
        if ($p === '..') fail('Percorso non valido');
        $out[] = $p;
    }
    return $out;
}

function fm_multi(): bool
{
    return count(FM::$roots) > 1;
}

function fm_is_top(string $v): bool
{
    return fm_multi() && !fm_parts($v);
}

function fm_locate(string $v): array
{
    $parts = fm_parts($v);
    $roots = FM::$roots;
    if (!$roots) fail('Nessuna cartella autorizzata valida nella configurazione');
    if (!fm_multi()) {
        $label = array_key_first($roots);
        return [$roots[$label], $parts];
    }
    if (!$parts) return [null, []];
    $label = array_shift($parts);
    if (!isset($roots[$label])) fail('Cartella non trovata');
    return [$roots[$label], $parts];
}

function fm_inside(string $p, string $root): bool
{
    return $p === $root || str_starts_with($p, rtrim($root, '/') . '/');
}

function fm_is_app(string $p): bool
{
    return fm_inside($p, FM_APP_DIR);
}

/** Il percorso reale (già risolto) è dentro una cartella autorizzata? */
function fm_allowed_real(string $rp): bool
{
    if (fm_is_app($rp)) return false;
    foreach (FM::$roots as $r) {
        if (fm_inside($rp, $r)) return true;
    }
    return false;
}

/** Percorso esistente, risolto seguendo i collegamenti e verificato. */
function fm_path(string $v): string
{
    [$root, $parts] = fm_locate($v);
    if ($root === null) fail('Operazione non possibile in questa posizione');
    $abs = $root . ($parts ? '/' . implode('/', $parts) : '');
    $rp = realpath($abs);
    if ($rp === false) fail('Elemento non trovato: ' . ($parts ? end($parts) : '/'));
    if (!fm_allowed_real($rp)) fail('Accesso negato: il percorso porta fuori dalle cartelle autorizzate');
    return $rp;
}

function fm_dir(string $v): string
{
    $p = fm_path($v);
    if (!is_dir($p)) fail('Non è una cartella');
    return $p;
}

function fm_name(string $n): string
{
    if ($n === '' || $n === '.' || $n === '..' || strlen($n) > 255
        || preg_match('~[/\x00-\x1F\x7F]~', $n) || !mb_check_encoding($n, 'UTF-8')) {
        fail('Nome non valido: "' . mb_scrub($n) . '"');
    }
    if (str_starts_with($n, FM_PART_PREFIX)) fail('Nome riservato: ' . $n);
    return $n;
}

/**
 * Elemento indicato senza seguire l'ultimo collegamento simbolico
 * (per eliminare, rinominare, spostare il collegamento stesso).
 * Restituisce [cartella reale, nome, percorso].
 */
function fm_item(string $v, bool $mustExist = true): array
{
    $parts = fm_parts($v);
    if (!$parts || (fm_multi() && count($parts) < 2)) fail('Operazione non consentita sulla cartella principale');
    $name = fm_name(array_pop($parts));
    $parent = fm_dir('/' . implode('/', $parts));
    $abs = $parent . '/' . $name;
    if (fm_is_app($abs)) fail('Accesso negato');
    if ($mustExist && !fm_exists($abs)) fail('Elemento non trovato: ' . $name);
    return [$parent, $name, $abs];
}

function fm_exists(string $p): bool
{
    return file_exists($p) || is_link($p);
}

function fm_writable(string $dir): void
{
    if (!is_writable($dir)) {
        fail('Permessi insufficienti per scrivere in "' . basename($dir) . '". Il server web lavora come utente "'
            . fm_proc_user() . '": la cartella deve appartenere a questo utente o essere scrivibile da lui.');
    }
}

function fm_relpath(string $rel): string
{
    $segs = fm_parts($rel);
    if (!$segs || count($segs) > 64) fail('Percorso non valido');
    foreach ($segs as $s) fm_name($s);
    return implode('/', $segs);
}

function fm_join(string $vdir, string $name): string
{
    return rtrim($vdir, '/') . '/' . $name;
}

/* --------------------------------------------------------------- entries -- */

function fm_uname(int $uid): string
{
    static $c = [];
    if (!isset($c[$uid])) {
        $u = function_exists('posix_getpwuid') ? @posix_getpwuid($uid) : false;
        $c[$uid] = $u ? $u['name'] : (string)$uid;
    }
    return $c[$uid];
}

function fm_gname(int $gid): string
{
    static $c = [];
    if (!isset($c[$gid])) {
        $g = function_exists('posix_getgrgid') ? @posix_getgrgid($gid) : false;
        $c[$gid] = $g ? $g['name'] : (string)$gid;
    }
    return $c[$gid];
}

function fm_pstr(int $mode): string
{
    $s = '';
    foreach ([0400, 0200, 0100, 040, 020, 010, 04, 02, 01] as $i => $bit) {
        $s .= ($mode & $bit) ? 'rwx'[$i % 3] : '-';
    }
    return $s;
}

function fm_ext(string $name): string
{
    $p = strrpos($name, '.');
    return ($p === false || $p === 0) ? (str_starts_with($name, '.') ? strtolower(substr($name, 1)) : '') : strtolower(substr($name, $p + 1));
}

function fm_kind(string $name, bool $dir): string
{
    if ($dir) return 'dir';
    $e = fm_ext($name);
    static $map = null;
    if ($map === null) {
        $map = [];
        $groups = [
            'image' => 'jpg jpeg png gif webp bmp ico svg avif tif tiff',
            'pdf' => 'pdf',
            'archive' => 'zip rar 7z tar gz tgz bz2 xz zst',
            'audio' => 'mp3 wav ogg oga flac m4a aac opus',
            'video' => 'mp4 webm ogv mov mkv avi m4v',
            'code' => 'php phtml html htm css scss less js mjs cjs ts json xml sql sh bash py pl rb java c h cpp go rs vue twig tpl yml yaml ini conf htaccess env',
            'text' => 'txt md log csv tsv rtf',
            'doc' => 'doc docx odt xls xlsx ods ppt pptx odp',
        ];
        foreach ($groups as $k => $list) foreach (explode(' ', $list) as $x) $map[$x] = $k;
    }
    return $map[$e] ?? 'file';
}

function fm_entry(string $abs, string $name): ?array
{
    $isLink = is_link($abs);
    $l = @lstat($abs);
    if ($l === false) return null;
    $t = $isLink ? @stat($abs) : $l;
    $broken = $isLink && $t === false;
    $denied = false;
    if ($isLink && !$broken) {
        $rp = realpath($abs);
        $denied = ($rp === false || !fm_allowed_real($rp));
    }
    $st = $t ?: $l;
    $isDir = !$broken && is_dir($abs);
    return [
        'name' => $name,
        'dir' => $isDir,
        'link' => $isLink,
        'target' => $isLink ? (string)@readlink($abs) : null,
        'broken' => $broken,
        'denied' => $denied,
        'size' => $isDir ? null : (int)$st['size'],
        'mtime' => (int)$st['mtime'],
        'perms' => sprintf('%04o', $st['mode'] & 07777),
        'pstr' => fm_pstr((int)$st['mode']),
        'owner' => fm_uname((int)$st['uid']),
        'group' => fm_gname((int)$st['gid']),
        'kind' => $broken ? 'file' : fm_kind($name, $isDir),
        'ext' => $isDir ? '' : fm_ext($name),
        'w' => is_writable($abs),
    ];
}

function fm_has_subdir(string $d): bool
{
    $h = @opendir($d);
    if (!$h) return false;
    $i = 0;
    $found = false;
    while (($n = readdir($h)) !== false) {
        if ($n === '.' || $n === '..') continue;
        if (++$i > 3000) { $found = true; break; }
        $p = $d . '/' . $n;
        if (is_dir($p) && !fm_is_app($p)) { $found = true; break; }
    }
    closedir($h);
    return $found;
}

/* ------------------------------------------------------------ operations -- */

function fm_rm(string $p): void
{
    if (is_link($p) || !is_dir($p)) {
        if (!@unlink($p)) fail('Impossibile eliminare "' . basename($p) . '"' . fm_why());
        return;
    }
    $h = @opendir($p) ?: fail('Impossibile leggere la cartella "' . basename($p) . '"' . fm_why());
    $names = [];
    while (($n = readdir($h)) !== false) {
        if ($n !== '.' && $n !== '..') $names[] = $n;
    }
    closedir($h);
    foreach ($names as $n) fm_rm($p . '/' . $n);
    if (!@rmdir($p)) fail('Impossibile eliminare la cartella "' . basename($p) . '"' . fm_why());
}

function fm_tmp_in(string $dir, string $suffix = ''): string
{
    return $dir . '/' . FM_PART_PREFIX . bin2hex(random_bytes(8)) . $suffix;
}

function fm_copy_file(string $src, string $dst): void
{
    $tmp = fm_tmp_in(dirname($dst));
    if (!@copy($src, $tmp)) {
        $why = fm_why();
        @unlink($tmp);
        fail('Copia non riuscita: "' . basename($src) . '"' . $why);
    }
    @chmod($tmp, @fileperms($src) & 07777);
    if (is_dir($dst) && !is_link($dst)) fm_rm($dst);
    if (!@rename($tmp, $dst)) {
        $why = fm_why();
        @unlink($tmp);
        fail('Impossibile scrivere "' . basename($dst) . '"' . $why);
    }
}

/** Copia con sovrascrittura reale; le cartelle esistenti vengono unite. */
function fm_copy(string $src, string $dst, array &$st): void
{
    if (is_link($src)) { $st['links']++; return; }
    if (is_dir($src)) {
        if (fm_exists($dst) && (is_link($dst) || !is_dir($dst))) fm_rm($dst);
        if (!is_dir($dst) && !@mkdir($dst, @fileperms($src) & 0777)) {
            fail('Impossibile creare la cartella "' . basename($dst) . '"' . fm_why());
        }
        $h = @opendir($src) ?: fail('Impossibile leggere "' . basename($src) . '"' . fm_why());
        $names = [];
        while (($n = readdir($h)) !== false) {
            if ($n !== '.' && $n !== '..' && !str_starts_with($n, FM_PART_PREFIX)) $names[] = $n;
        }
        closedir($h);
        foreach ($names as $n) fm_copy($src . '/' . $n, $dst . '/' . $n, $st);
        return;
    }
    fm_copy_file($src, $dst);
    $st['files']++;
}

/** Spostamento con sovrascrittura reale; le cartelle esistenti vengono unite. */
function fm_move(string $src, string $dst, array &$st): void
{
    if (fm_exists($dst)) {
        if (is_dir($src) && !is_link($src) && is_dir($dst) && !is_link($dst)) {
            $h = @opendir($src) ?: fail('Impossibile leggere "' . basename($src) . '"' . fm_why());
            $names = [];
            while (($n = readdir($h)) !== false) {
                if ($n !== '.' && $n !== '..') $names[] = $n;
            }
            closedir($h);
            foreach ($names as $n) fm_move($src . '/' . $n, $dst . '/' . $n, $st);
            @rmdir($src);
            return;
        }
        fm_rm($dst);
    }
    if (@rename($src, $dst)) { $st['files']++; return; }
    // dischi diversi: copia e poi elimina l'originale
    $s = ['files' => 0, 'links' => 0];
    fm_copy($src, $dst, $s);
    fm_rm($src);
    $st['files'] += $s['files'];
    $st['links'] += $s['links'];
}

function fm_free_name(string $dir, string $name): string
{
    $dot = strrpos($name, '.');
    $base = ($dot === false || $dot === 0) ? $name : substr($name, 0, $dot);
    $ext = ($dot === false || $dot === 0) ? '' : substr($name, $dot);
    for ($i = 1; $i < 10000; $i++) {
        $n = $base . ' (' . $i . ')' . $ext;
        if (!fm_exists($dir . '/' . $n)) return $dir . '/' . $n;
    }
    fail('Impossibile trovare un nome libero per ' . $name);
}

function fm_octal(mixed $v): int
{
    $s = trim((string)$v);
    if (!preg_match('/^[0-7]{3,4}$/', $s)) fail('Permessi non validi: ' . $s . ' (usa ad esempio 644 o 755)');
    return octdec($s);
}

function fm_chmod_rec(string $p, int $dm, int $fm, array &$st): void
{
    if (!@chmod($p, $dm)) {
        $st['errors'][] = basename($p) . ': ' . (trim(fm_why(), ' ()') ?: 'non riuscito');
    } else {
        $st['n']++;
    }
    $h = @opendir($p);
    if (!$h) return;
    while (($n = readdir($h)) !== false) {
        if ($n === '.' || $n === '..') continue;
        $c = $p . '/' . $n;
        if (is_link($c)) continue;
        if (is_dir($c)) { fm_chmod_rec($c, $dm, $fm, $st); continue; }
        if (@chmod($c, $fm)) $st['n']++;
        else $st['errors'][] = $n . ': ' . (trim(fm_why(), ' ()') ?: 'non riuscito');
    }
    closedir($h);
}

/* ----------------------------------------------------------------- files -- */

function fm_ini_bytes(string $k): int
{
    $v = trim((string)ini_get($k));
    if ($v === '') return 0;
    $n = (int)$v;
    return match (strtolower(substr($v, -1))) {
        'g' => $n * 1073741824, 'm' => $n * 1048576, 'k' => $n * 1024, default => $n,
    };
}

function fm_chunk_size(): int
{
    $lims = array_filter([fm_ini_bytes('upload_max_filesize'), fm_ini_bytes('post_max_size')]);
    $lim = $lims ? min($lims) : 8388608;
    return (int)max(262144, min(8388608, (int)($lim * 0.8)));
}

function fm_mime(string $p): string
{
    $m = '';
    if (function_exists('finfo_open')) {
        $f = @finfo_open(FILEINFO_MIME_TYPE);
        if ($f) { $m = (string)@finfo_file($f, $p); finfo_close($f); }
    }
    $e = fm_ext($p);
    $over = ['svg' => 'image/svg+xml', 'css' => 'text/css', 'js' => 'text/javascript', 'json' => 'application/json',
             'mp4' => 'video/mp4', 'webm' => 'video/webm', 'mp3' => 'audio/mpeg', 'pdf' => 'application/pdf',
             'webp' => 'image/webp', 'avif' => 'image/avif'];
    return $over[$e] ?? ($m ?: 'application/octet-stream');
}

/** Invia un file al browser, con supporto per i download parziali (Range). */
function fm_send(string $p, string $name, bool $inline, ?string $forceMime = null): void
{
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    @set_time_limit(0);
    clearstatcache(true, $p);
    $size = (int)filesize($p);
    $mime = $forceMime ?? 'application/octet-stream';
    $start = 0;
    $end = $size - 1;
    $status = 200;
    if ($size > 0 && isset($_SERVER['HTTP_RANGE']) && preg_match('/^bytes=(\d*)-(\d*)$/', (string)$_SERVER['HTTP_RANGE'], $m)) {
        if ($m[1] === '' && $m[2] !== '') { $start = max(0, $size - (int)$m[2]); }
        else { $start = (int)$m[1]; if ($m[2] !== '') $end = min($end, (int)$m[2]); }
        if ($start > $end || $start >= $size) {
            header('HTTP/1.1 416 Range Not Satisfiable');
            header('Content-Range: bytes */' . $size);
            exit;
        }
        $status = 206;
    }
    while (ob_get_level()) ob_end_clean();
    http_response_code($status);
    $ascii = preg_replace('/[^\x20-\x7E]|["\\\\]/', '_', $name);
    header('Content-Type: ' . $mime);
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name));
    header('Content-Length: ' . ($end - $start + 1));
    header('Accept-Ranges: bytes');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-cache');
    if ($status === 206) header("Content-Range: bytes $start-$end/$size");
    $fh = @fopen($p, 'rb');
    if (!$fh) exit;
    fseek($fh, $start);
    $left = $end - $start + 1;
    while ($left > 0 && !feof($fh) && !connection_aborted()) {
        $buf = fread($fh, (int)min(1048576, $left));
        if ($buf === false || $buf === '') break;
        echo $buf;
        $left -= strlen($buf);
        flush();
    }
    fclose($fh);
}

function fm_is_binary(string $sample): bool
{
    return str_contains($sample, "\0");
}

/* ------------------------------------------------------------------- zip -- */

function fm_zip_need(): void
{
    if (!class_exists('ZipArchive')) fail('Estensione PHP "zip" non installata (su Debian/Ubuntu: apt install php-zip)');
}

function fm_zip_open(string $p): ZipArchive
{
    fm_zip_need();
    $z = new ZipArchive();
    $r = $z->open($p, ZipArchive::CHECKCONS);
    if ($r !== true) {
        $why = [ZipArchive::ER_NOZIP => 'non è un file ZIP', ZipArchive::ER_INCONS => 'archivio incoerente o danneggiato',
                ZipArchive::ER_CRC => 'errore di controllo CRC', ZipArchive::ER_READ => 'errore di lettura',
                ZipArchive::ER_OPEN => 'impossibile aprire il file', ZipArchive::ER_MEMORY => 'memoria insufficiente'][$r] ?? ('codice ' . $r);
        fail('Archivio danneggiato o non valido: ' . $why);
    }
    return $z;
}

function fm_zip_stream(ZipArchive $z, int $i)
{
    if (method_exists($z, 'getStreamIndex')) return $z->getStreamIndex($i);
    $n = $z->getNameIndex($i);
    return $n === false ? false : $z->getStream($n);
}

/**
 * Analizza l'archivio: voci valide, cartelle, voci pericolose (rifiutate),
 * collegamenti simbolici (saltati).
 */
function fm_zip_scan(ZipArchive $z): array
{
    $files = []; $dirs = []; $bad = []; $links = []; $total = 0;
    for ($i = 0; $i < $z->numFiles; $i++) {
        $st = $z->statIndex($i);
        if (!$st) { $bad[] = '(voce ' . $i . ' illeggibile)'; continue; }
        $raw = (string)$st['name'];
        $n = str_replace('\\', '/', $raw);
        if (!mb_check_encoding($n, 'UTF-8')) $n = mb_convert_encoding($n, 'UTF-8', 'CP850');
        if ($n === '') continue;
        if (str_contains($n, "\0") || $n[0] === '/' || preg_match('~^[A-Za-z]:~', $n)) { $bad[] = $raw; continue; }
        $isDir = str_ends_with($n, '/');
        $segs = [];
        $ok = true;
        foreach (explode('/', $n) as $s) {
            if ($s === '' || $s === '.') continue;
            if ($s === '..' || strlen($s) > 255 || preg_match('~[\x00-\x1F\x7F]~', $s) || str_starts_with($s, FM_PART_PREFIX)) { $ok = false; break; }
            $segs[] = $s;
        }
        if (!$ok) { $bad[] = $raw; continue; }
        if (!$segs) continue;
        $rel = implode('/', $segs);
        $os = 0; $attr = 0;
        if ($z->getExternalAttributesIndex($i, $os, $attr) && $os === ZipArchive::OPSYS_UNIX
            && (($attr >> 16) & 0170000) === 0120000) {
            $links[] = $rel;
            continue;
        }
        for ($k = 1; $k < count($segs); $k++) $dirs[implode('/', array_slice($segs, 0, $k))] = true;
        if ($isDir) {
            $dirs[$rel] = true;
        } else {
            $perm = ($os === ZipArchive::OPSYS_UNIX) ? (($attr >> 16) & 0777) : 0;
            $files[$rel] = ['i' => $i, 'size' => (int)$st['size'], 'crc' => (int)$st['crc'], 'mtime' => (int)$st['mtime'], 'perm' => $perm];
            $total += (int)$st['size'];
        }
    }
    foreach ($files as $rel => $f) {
        if (isset($dirs[$rel])) { $bad[] = $rel; unset($files[$rel]); }
    }
    ksort($dirs, SORT_STRING);
    return ['files' => $files, 'dirs' => $dirs, 'bad' => $bad, 'links' => $links, 'total' => $total];
}

function fm_under(string $rel, array $prefixes): bool
{
    foreach ($prefixes as $p => $_) {
        if ($rel === $p || str_starts_with($rel, $p . '/')) return true;
    }
    return false;
}

function fm_type_of(string $p): string
{
    if (is_link($p)) return (is_dir($p) ? 'link-dir' : 'link');
    return is_dir($p) ? 'dir' : 'file';
}

/** Conflitti tra il contenuto dell'archivio e quello che esiste già. */
function fm_zip_conflicts(string $dest, array $scan): array
{
    $c = [];
    foreach ($scan['dirs'] as $rel => $_) {
        $t = $dest . '/' . $rel;
        if (!fm_exists($t)) continue;
        if (is_link($t)) {
            $rp = realpath($t);
            if ($rp !== false && is_dir($rp) && fm_allowed_real($rp)) continue;
            $c[] = ['path' => $rel, 'existing' => 'link', 'incoming' => 'dir'];
        } elseif (!is_dir($t)) {
            $c[] = ['path' => $rel, 'existing' => 'file', 'incoming' => 'dir'];
        }
    }
    foreach ($scan['files'] as $rel => $f) {
        $t = $dest . '/' . $rel;
        if (!fm_exists($t)) continue;
        $type = fm_type_of($t);
        $c[] = ['path' => $rel, 'existing' => $type === 'dir' ? 'dir' : ($type === 'file' ? 'file' : 'link'),
                'incoming' => 'file', 'size' => is_file($t) ? filesize($t) : null, 'mtime' => @filemtime($t) ?: null,
                'newSize' => $f['size'], 'newMtime' => $f['mtime']];
    }
    return $c;
}

function fm_unzip(ZipArchive $z, array $scan, string $dest, array $res, string $default): array
{
    @set_time_limit(0);
    ignore_user_abort(true);
    $st = ['created' => 0, 'overwritten' => 0, 'skipped' => 0, 'dirs' => 0, 'errors' => []];
    $skip = [];
    $choice = fn(string $rel): string => (($res[$rel] ?? $default) === 'overwrite') ? 'overwrite' : 'skip';
    $umask = umask();

    foreach ($scan['dirs'] as $rel => $_) {
        if (fm_under($rel, $skip)) continue;
        $t = $dest . '/' . $rel;
        if (is_link($t)) {
            $rp = realpath($t);
            if ($rp !== false && is_dir($rp) && fm_allowed_real($rp)) continue;
            if ($choice($rel) !== 'overwrite') { $skip[$rel] = 1; $st['skipped']++; continue; }
            if (!@unlink($t)) { $st['errors'][] = $rel . ': impossibile sostituire il collegamento' . fm_why(); $skip[$rel] = 1; continue; }
        } elseif (fm_exists($t) && !is_dir($t)) {
            if ($choice($rel) !== 'overwrite') { $skip[$rel] = 1; $st['skipped']++; continue; }
            if (!@unlink($t)) { $st['errors'][] = $rel . ': impossibile sostituire il file' . fm_why(); $skip[$rel] = 1; continue; }
            $st['overwritten']++;
        }
        if (!is_dir($t)) {
            if (!@mkdir($t, 0777 & ~$umask)) { $st['errors'][] = $rel . ': impossibile creare la cartella' . fm_why(); $skip[$rel] = 1; continue; }
            $st['dirs']++;
        }
        $rp = realpath($t);
        if ($rp === false || !fm_allowed_real($rp)) { $st['errors'][] = $rel . ': percorso non consentito'; $skip[$rel] = 1; }
    }

    foreach ($scan['files'] as $rel => $f) {
        if (fm_under($rel, $skip)) { $st['skipped']++; continue; }
        $slash = strrpos($rel, '/');
        $parentRel = $slash === false ? '' : substr($rel, 0, $slash);
        $base = $slash === false ? $rel : substr($rel, $slash + 1);
        $pr = realpath($parentRel === '' ? $dest : $dest . '/' . $parentRel);
        if ($pr === false || !is_dir($pr) || !fm_allowed_real($pr)) { $st['errors'][] = $rel . ': cartella di destinazione non disponibile'; continue; }
        $t = $pr . '/' . $base;
        $exists = fm_exists($t);
        if ($exists && $choice($rel) !== 'overwrite') { $st['skipped']++; continue; }

        $in = fm_zip_stream($z, $f['i']);
        if (!$in) { $st['errors'][] = $rel . ': voce illeggibile'; continue; }
        $tmp = fm_tmp_in($pr);
        $out = @fopen($tmp, 'xb');
        if (!$out) { fclose($in); $st['errors'][] = $rel . ': impossibile scrivere' . fm_why(); continue; }
        $hc = hash_init('crc32b');
        $bytes = 0;
        $okw = true;
        while (!feof($in)) {
            $buf = @fread($in, 1048576);
            if ($buf === false) { $okw = false; break; }
            if ($buf === '') { if (feof($in)) break; continue; }
            $bytes += strlen($buf);
            if ($bytes > $f['size']) { $okw = false; break; }
            hash_update($hc, $buf);
            if (fwrite($out, $buf) !== strlen($buf)) { $okw = false; $st['errors'][] = $rel . ': scrittura non riuscita (disco pieno?)'; break; }
        }
        fclose($in);
        fclose($out);
        $crc = hash_final($hc);
        if (!$okw || $bytes !== $f['size'] || $crc !== sprintf('%08x', $f['crc'] & 0xFFFFFFFF)) {
            @unlink($tmp);
            if ($okw) $st['errors'][] = $rel . ': dati danneggiati nell\'archivio (file esistente non toccato)';
            elseif (!$st['errors'] || !str_starts_with((string)end($st['errors']), $rel)) $st['errors'][] = $rel . ': dati danneggiati nell\'archivio';
            continue;
        }
        $perm = $f['perm'] ? (($f['perm'] | 0600) & 0777 & ~$umask) : (0666 & ~$umask);
        @chmod($tmp, $perm);
        if ($exists && is_dir($t) && !is_link($t)) {
            try { fm_rm($t); } catch (FmError $e) { @unlink($tmp); $st['errors'][] = $rel . ': ' . $e->getMessage(); continue; }
        }
        if (!@rename($tmp, $t)) { $why = fm_why(); @unlink($tmp); $st['errors'][] = $rel . ': impossibile salvare' . $why; continue; }
        if ($f['mtime'] > 0) @touch($t, $f['mtime']);
        $exists ? $st['overwritten']++ : $st['created']++;
    }
    return $st;
}

function fm_zip_add(ZipArchive $z, string $abs, string $local, array &$st): void
{
    if (is_link($abs)) { $st['links']++; return; }
    if (fm_is_app($abs) || str_starts_with(basename($abs), FM_PART_PREFIX)) return;
    if (is_dir($abs)) {
        $z->addEmptyDir($local);
        $h = @opendir($abs);
        if (!$h) { $st['errors'][] = $local . ': cartella non leggibile'; return; }
        $names = [];
        while (($n = readdir($h)) !== false) {
            if ($n !== '.' && $n !== '..') $names[] = $n;
        }
        closedir($h);
        sort($names, SORT_STRING);
        foreach ($names as $n) fm_zip_add($z, $abs . '/' . $n, $local . '/' . $n, $st);
        return;
    }
    if (!is_readable($abs)) { $st['errors'][] = $local . ': file non leggibile'; return; }
    $z->addFile($abs, $local);
    $st['files']++;
}

function fm_zip_build(array $items, string $out): array
{
    fm_zip_need();
    @set_time_limit(0);
    $st = ['files' => 0, 'links' => 0, 'errors' => []];
    $z = new ZipArchive();
    if ($z->open($out, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) fail('Impossibile creare l\'archivio' . fm_why());
    foreach ($items as $v) {
        [, $name, $abs] = fm_item((string)$v);
        fm_zip_add($z, $abs, $name, $st);
    }
    if ($z->numFiles === 0) { $z->close(); @unlink($out); fail('Niente da comprimere (i collegamenti simbolici vengono esclusi)'); }
    if (!$z->close()) { @unlink($out); fail('Errore durante la creazione dell\'archivio' . fm_why()); }
    return $st;
}

/* ------------------------------------------------------------------ i18n -- */

/** Lingua preferita del browser: italiano se è la prima scelta, altrimenti inglese. */
function fm_accept_lang(): string
{
    foreach (explode(',', strtolower((string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''))) as $part) {
        $code = substr(trim($part), 0, 2);
        if ($code === 'it') return 'it';
        if (preg_match('/^[a-z]{2}$/', $code)) return 'en';
    }
    return 'en';
}

function fm_lang_resolve(?string $user): string
{
    if ($user !== null && FM::$cfg) {
        $l = FM::$cfg['users'][$user]['prefs']['lang'] ?? 'auto';
        if ($l === 'it' || $l === 'en') return $l;
    }
    $c = (string)($_COOKIE['fm_lang'] ?? '');
    if ($c === 'it' || $c === 'en') return $c;
    return fm_accept_lang();
}

/** Traduce un testo dell'interfaccia (chiave = testo italiano). */
function tr(string $s, mixed ...$args): string
{
    $t = FM::$lang === 'en' ? (fm_en_map()[$s] ?? $s) : $s;
    return $args ? vsprintf($t, $args) : $t;
}

/** Traduce un messaggio composto (errori del server) sostituendo i frammenti noti. */
function fm_tr_out(string $s): string
{
    return FM::$lang === 'en' ? strtr($s, fm_en_frag()) : $s;
}

function fm_tr_result(array $out): array
{
    if (FM::$lang !== 'en') return $out;
    foreach (['errors'] as $k) {
        if (isset($out[$k]) && is_array($out[$k])) $out[$k] = array_map(fn($x) => is_string($x) ? fm_tr_out($x) : $x, $out[$k]);
    }
    if (isset($out['rejected']) && is_array($out['rejected'])) {
        foreach ($out['rejected'] as &$r) { if (isset($r['why'])) $r['why'] = fm_tr_out((string)$r['why']); }
        unset($r);
    }
    return $out;
}

function fm_default_prefs(): array
{
    return ['lang' => 'auto', 'theme' => 'auto', 'tz' => '', 'clock' => '24', 'hidden' => true,
            'view' => 'list', 'edFont' => 14, 'edWrap' => false, 'favs' => []];
}

function fm_user_prefs(string $u): array
{
    return array_replace(fm_default_prefs(), (array)(FM::$cfg['users'][$u]['prefs'] ?? []));
}

function fm_en_map(): array
{
    static $m = null;
    if ($m !== null) return $m;
    $m = [
        // --- pagine di accesso e configurazione
        'Prima configurazione' => 'First-time setup',
        'Crea l\'amministratore e scegli la cartella da gestire.' => 'Create the administrator and choose the folder to manage.',
        'Accedi per gestire i file del server.' => 'Sign in to manage the server files.',
        'Accesso' => 'Sign in',
        'Accedi' => 'Sign in',
        'Nome utente' => 'Username',
        'Password' => 'Password',
        'Nome utente amministratore' => 'Administrator username',
        'Password (almeno 8 caratteri)' => 'Password (at least 8 characters)',
        'Ripeti la password' => 'Repeat the password',
        'Cartella da gestire' => 'Folder to manage',
        'Il file manager potrà vedere e modificare solo questa cartella e il suo contenuto. Il server web lavora come utente %s.' => 'The file manager will only be able to see and modify this folder and its contents. The web server runs as user %s.',
        'Crea amministratore e inizia' => 'Create administrator and start',
        'Sessione scaduta per inattività: accedi di nuovo.' => 'Session expired due to inactivity: please sign in again.',
        'Troppi tentativi non riusciti. Riprova tra %d minuti.' => 'Too many failed attempts. Try again in %d minutes.',
        'Sessione scaduta: riprova.' => 'Session expired: please try again.',
        'Nome utente o password non corretti.' => 'Incorrect username or password.',
        'Nome utente non valido: da 3 a 32 caratteri tra lettere, numeri, punto, trattino e trattino basso.' => 'Invalid username: 3 to 32 characters among letters, digits, dot, hyphen and underscore.',
        'La password deve avere almeno 8 caratteri.' => 'The password must be at least 8 characters long.',
        'Le due password non coincidono.' => 'The two passwords do not match.',
        'La cartella "%s" non esiste.' => 'The folder "%s" does not exist.',
        'La cartella da gestire non può essere quella del file manager.' => 'The folder to manage cannot be the file manager\'s own folder.',
        'La cartella del file manager non è scrivibile: vedi l\'indicazione qui sotto.' => 'The file manager folder is not writable: see the note below.',
        'La cartella %s non è scrivibile dall\'utente %s, quindi non posso salvare la configurazione. Sul server esegui:' => 'The folder %s is not writable by user %s, so the configuration cannot be saved. On the server run:',
        'poi ricarica questa pagina.' => 'then reload this page.',
        'Estensioni PHP mancanti: %s. Alcune funzioni non saranno disponibili finché non le installi.' => 'Missing PHP extensions: %s. Some features will not be available until you install them.',
        'Nessuna cartella disponibile' => 'No folder available',
        'Le cartelle autorizzate indicate in %s non esistono o non sono accessibili.' => 'The authorized folders listed in %s do not exist or are not accessible.',
        'Controlla la voce %s nel file %s.' => 'Check the %s entry in the file %s.',
        'Configurazione' => 'Configuration',
        'Accesso non consentito da questo indirizzo.' => 'Access not allowed from this address.',
        // --- barra degli strumenti e interfaccia (testi generati dal server)
        'Nuovo file' => 'New file',
        'Nuova cartella' => 'New folder',
        'Carica' => 'Upload',
        'Carica file o cartelle' => 'Upload files or folders',
        'Scarica' => 'Download',
        'Copia' => 'Copy',
        'Copia (Ctrl+C)' => 'Copy (Ctrl+C)',
        'Taglia' => 'Cut',
        'Taglia (Ctrl+X)' => 'Cut (Ctrl+X)',
        'Incolla' => 'Paste',
        'Incolla (Ctrl+V)' => 'Paste (Ctrl+V)',
        'Sposta' => 'Move',
        'Sposta in un\'altra cartella' => 'Move to another folder',
        'Rinomina' => 'Rename',
        'Rinomina (F2)' => 'Rename (F2)',
        'Modifica' => 'Edit',
        'Modifica nell\'editor' => 'Edit in the editor',
        'Anteprima' => 'Preview',
        'Comprimi' => 'Compress',
        'Comprimi in ZIP' => 'Compress to ZIP',
        'Estrai' => 'Extract',
        'Estrai archivio ZIP' => 'Extract ZIP archive',
        'Permessi' => 'Permissions',
        'Proprietà' => 'Properties',
        'Elimina' => 'Delete',
        'Elimina (Canc)' => 'Delete (Del)',
        'Cerca file e cartelle…' => 'Search files and folders…',
        'Mostra/nascondi cartelle' => 'Show/hide folders',
        'Account' => 'Account',
        'Cartella superiore (Backspace)' => 'Parent folder (Backspace)',
        'Aggiorna (F5)' => 'Refresh (F5)',
        'Seleziona tutto' => 'Select all',
        'Nome' => 'Name',
        'Dimensione' => 'Size',
        'Tipo' => 'Type',
        'Ultima modifica' => 'Last modified',
        'Proprietario' => 'Owner',
        'Rilascia qui per caricare' => 'Drop here to upload',
        'Operazione in corso…' => 'Working…',
        'Caricamento' => 'Uploading',
        'Annulla' => 'Cancel',
        'Filtra…' => 'Filter…',
        'Filtra l\'elenco' => 'Filter the list',
        'Aggiungi/togli dai preferiti' => 'Add to/remove from favorites',
        'Vista a elenco o a griglia' => 'List or grid view',
        'Ordina per' => 'Sort by',
        'Preferiti' => 'Favorites',
    ] + fm_en_frag();
    return $m;
}

/** Frammenti dei messaggi del server: usati solo per tradurre gli errori. */
function fm_en_frag(): array
{
    static $m = null;
    if ($m !== null) return $m;
    $m = [
        // --- messaggi di errore del server (frammenti)
        'Impossibile scrivere ' => 'Cannot write ',
        '. La cartella ' => '. The folder ',
        ' deve essere scrivibile dall\'utente ' => ' must be writable by user ',
        'Impossibile salvare ' => 'Cannot save ',
        'Percorso non valido' => 'Invalid path',
        'Nessuna cartella autorizzata valida nella configurazione' => 'No valid authorized folder in the configuration',
        'Cartella non trovata' => 'Folder not found',
        'Operazione non possibile in questa posizione' => 'Operation not possible here',
        'Elemento non trovato' => 'Item not found',
        'Accesso negato: il percorso porta fuori dalle cartelle autorizzate' => 'Access denied: the path leads outside the authorized folders',
        'Accesso negato' => 'Access denied',
        'Non è una cartella' => 'Not a folder',
        'Nome non valido: ' => 'Invalid name: ',
        'Nome riservato: ' => 'Reserved name: ',
        'Operazione non consentita sulla cartella principale' => 'Operation not allowed on the main folder',
        'Permessi insufficienti per scrivere in ' => 'Insufficient permissions to write in ',
        '. Il server web lavora come utente ' => '. The web server runs as user ',
        ': la cartella deve appartenere a questo utente o essere scrivibile da lui.' => ': the folder must belong to this user or be writable by it.',
        'Impossibile eliminare la cartella ' => 'Cannot delete the folder ',
        'Impossibile eliminare ' => 'Cannot delete ',
        'Impossibile leggere la cartella' => 'Cannot read the folder',
        'Impossibile leggere il file' => 'Cannot read the file',
        'Impossibile leggere ' => 'Cannot read ',
        'Copia non riuscita: ' => 'Copy failed: ',
        'Impossibile scrivere il file' => 'Cannot write the file',
        'Impossibile scrivere' => 'Cannot write',
        'Impossibile creare la cartella' => 'Cannot create the folder',
        'Impossibile creare il file' => 'Cannot create the file',
        'Impossibile trovare un nome libero per ' => 'Cannot find a free name for ',
        'Permessi non validi: ' => 'Invalid permissions: ',
        ' (usa ad esempio 644 o 755)' => ' (use for example 644 or 755)',
        'non riuscito' => 'failed',
        'Estensione PHP "zip" non installata (su Debian/Ubuntu: apt install php-zip)' => 'PHP "zip" extension not installed (on Debian/Ubuntu: apt install php-zip)',
        'non è un file ZIP' => 'not a ZIP file',
        'archivio incoerente o danneggiato' => 'inconsistent or damaged archive',
        'errore di controllo CRC' => 'CRC check error',
        'errore di lettura' => 'read error',
        'impossibile aprire il file' => 'cannot open the file',
        'memoria insufficiente' => 'out of memory',
        'Archivio danneggiato o non valido: ' => 'Damaged or invalid archive: ',
        ': impossibile sostituire il collegamento' => ': cannot replace the link',
        ': impossibile sostituire il file' => ': cannot replace the file',
        ': impossibile creare la cartella' => ': cannot create the folder',
        ': percorso non consentito' => ': path not allowed',
        ': cartella di destinazione non disponibile' => ': destination folder not available',
        ': voce illeggibile' => ': unreadable entry',
        ': impossibile scrivere' => ': cannot write',
        ': scrittura non riuscita (disco pieno?)' => ': write failed (disk full?)',
        'dati danneggiati nell\'archivio (file esistente non toccato)' => 'damaged data in the archive (existing file left untouched)',
        'dati danneggiati nell\'archivio' => 'damaged data in the archive',
        ': impossibile salvare' => ': cannot save',
        ': cartella non leggibile' => ': folder not readable',
        ': file non leggibile' => ': file not readable',
        'Impossibile creare l\'archivio' => 'Cannot create the archive',
        'Niente da comprimere (i collegamenti simbolici vengono esclusi)' => 'Nothing to compress (symbolic links are excluded)',
        'Errore durante la creazione dell\'archivio' => 'Error while creating the archive',
        'Scrivi cosa cercare' => 'Type something to search for',
        'supera il limite di ' => 'exceeds the limit of ',
        'tipo di file non consentito (.' => 'file type not allowed (.',
        'nome non valido' => 'invalid name',
        'esiste un file chiamato ' => 'there is a file named ',
        ' al posto della cartella' => ' where the folder should be',
        'esiste già una cartella con questo nome' => 'a folder with this name already exists',
        'Spazio su disco insufficiente: servono ' => 'Not enough disk space: needed ',
        ', liberi ' => ', free ',
        'Identificativo di caricamento non valido' => 'Invalid upload identifier',
        'Modalità non valida' => 'Invalid mode',
        'Dati di caricamento non validi' => 'Invalid upload data',
        'blocco troppo grande per la configurazione PHP' => 'chunk too large for the PHP configuration',
        'blocco troppo grande' => 'chunk too large',
        'trasferimento interrotto' => 'transfer interrupted',
        'manca la cartella temporanea di PHP' => 'the PHP temporary folder is missing',
        'impossibile scrivere sul disco temporaneo' => 'cannot write to the temporary disk',
        'nessun dato ricevuto' => 'no data received',
        'Caricamento non riuscito: ' => 'Upload failed: ',
        'Percorso non consentito: ' => 'Path not allowed: ',
        'Esiste un file chiamato ' => 'There is a file named ',
        'Caricamento fuori sequenza: riprova' => 'Upload out of sequence: try again',
        'Scrittura non riuscita (disco pieno?)' => 'Write failed (disk full?)',
        'Dimensione del file non corrispondente' => 'File size mismatch',
        'File incompleto: riprova' => 'Incomplete file: try again',
        'Esiste una cartella con lo stesso nome' => 'A folder with the same name exists',
        ' esiste già' => ' already exists',
        'Impossibile salvare il file' => 'Cannot save the file',
        'Non è un file' => 'Not a file',
        'File non leggibile (permessi insufficienti)' => 'File not readable (insufficient permissions)',
        'File troppo grande per l\'editor (' => 'File too large for the editor (',
        ', limite ' => ', limit ',
        '). Scaricalo per modificarlo.' => '). Download it to edit it.',
        'Questo non è un file di testo: non può essere aperto nell\'editor.' => 'This is not a text file: it cannot be opened in the editor.',
        'Il file è in sola lettura per l\'utente ' => 'The file is read-only for user ',
        'Salvataggio non riuscito' => 'Save failed',
        'Esiste già un elemento chiamato ' => 'There is already an item named ',
        'Impossibile rinominare' => 'Cannot rename',
        ' si trova già in questa cartella: scegli una destinazione diversa' => ' is already in this folder: choose a different destination',
        'Impossibile copiare o spostare la cartella ' => 'Cannot copy or move the folder ',
        ' dentro sé stessa' => ' into itself',
        ': collegamento non modificabile' => ': link cannot be modified',
        ': non consentito' => ': not allowed',
        ' — il proprietario è ' => ' — the owner is ',
        'Esiste una cartella chiamata ' => 'There is a folder named ',
        'Impossibile salvare l\'archivio' => 'Cannot save the archive',
        'Nessun elemento selezionato' => 'No item selected',
        'Archivio non trovato' => 'Archive not found',
        ': scegli un altro nome per la cartella' => ': choose another name for the folder',
        'Destinazione non consentita' => 'Destination not allowed',
        'Archivio rifiutato per sicurezza: contiene percorsi pericolosi che porterebbero fuori dalla cartella di destinazione (' => 'Archive rejected for security reasons: it contains dangerous paths that would lead outside the destination folder (',
        'L\'archivio è vuoto' => 'The archive is empty',
        'La password attuale non è corretta' => 'The current password is not correct',
        'La nuova password deve avere almeno 8 caratteri' => 'The new password must be at least 8 characters long',
        'Operazione sconosciuta: ' => 'Unknown operation: ',
        'Metodo non consentito' => 'Method not allowed',
        'Token di sicurezza non valido: ricarica la pagina' => 'Invalid security token: reload the page',
        'Il tuo utente è in sola lettura' => 'Your user is read-only',
        'Archivio non più disponibile: ripeti il download' => 'Archive no longer available: repeat the download',
        'Richiesta non valida' => 'Invalid request',
        'Errore interno: ' => 'Internal error: ',
        'Sessione scaduta' => 'Session expired',
        'I collegamenti simbolici non possono essere duplicati' => 'Symbolic links cannot be duplicated',
        // --- cause degli errori di sistema
        'permesso negato' => 'permission denied',
        'spazio su disco esaurito' => 'no space left on the disk',
        'la cartella non è vuota' => 'the folder is not empty',
        'elemento non trovato' => 'item not found',
        'operazione non consentita (solo il proprietario o root può farlo)' => 'operation not permitted (only the owner or root can do it)',
        'il disco è in sola lettura' => 'the disk is read-only',
        'esiste già' => 'already exists',
        'quota disco superata' => 'disk quota exceeded',
    ];
    return $m;
}

/* --------------------------------------------------------------- actions -- */

const FM_WRITE_ACTIONS = ['mkdir', 'mkfile', 'rename', 'delete', 'transfer', 'save', 'chmod',
                          'upload_check', 'upload', 'zip', 'unzip', 'duplicate'];

function fm_list(string $v): array
{
    if (fm_is_top($v)) {
        $out = [];
        foreach (FM::$roots as $label => $rp) {
            $e = fm_entry($rp, $label);
            if ($e) { $e['root'] = true; $out[] = $e; }
        }
        return ['path' => '/', 'entries' => $out, 'writable' => false, 'top' => true];
    }
    $d = fm_dir($v);
    $h = @opendir($d) ?: fail('Impossibile leggere la cartella' . fm_why());
    $out = [];
    $truncated = false;
    while (($n = readdir($h)) !== false) {
        if ($n === '.' || $n === '..' || str_starts_with($n, FM_PART_PREFIX)) continue;
        $abs = $d . '/' . $n;
        if (fm_is_app($abs)) continue;
        if (count($out) >= FM_LIST_LIMIT) { $truncated = true; break; }
        $e = fm_entry($abs, $n);
        if ($e) $out[] = $e;
    }
    closedir($h);
    $free = @disk_free_space($d);
    $total = @disk_total_space($d);
    return ['path' => '/' . implode('/', fm_parts($v)), 'entries' => $out, 'writable' => is_writable($d),
            'truncated' => $truncated, 'top' => false,
            'free' => $free === false ? null : (float)$free, 'total' => $total === false ? null : (float)$total];
}

function fm_tree(string $v): array
{
    $out = [];
    if (fm_is_top($v)) {
        foreach (FM::$roots as $label => $rp) $out[] = ['name' => $label, 'sub' => fm_has_subdir($rp)];
        return ['dirs' => $out];
    }
    $d = fm_dir($v);
    $h = @opendir($d);
    if (!$h) return ['dirs' => []];
    while (($n = readdir($h)) !== false) {
        if ($n === '.' || $n === '..' || str_starts_with($n, FM_PART_PREFIX)) continue;
        $p = $d . '/' . $n;
        if (!is_dir($p) || fm_is_app($p)) continue;
        if (is_link($p)) {
            $rp = realpath($p);
            if ($rp === false || !fm_allowed_real($rp)) continue;
        }
        $out[] = ['name' => $n, 'sub' => fm_has_subdir($p)];
        if (count($out) > 5000) break;
    }
    closedir($h);
    usort($out, fn($a, $b) => strnatcasecmp($a['name'], $b['name']));
    return ['dirs' => $out];
}

function fm_search(array $in): array
{
    @set_time_limit(60);
    $q = trim((string)($in['q'] ?? ''));
    if ($q === '') fail('Scrivi cosa cercare');
    $sub = !empty($in['sub']);
    $content = !empty($in['content']);
    $type = (string)($in['type'] ?? 'all');
    $v = (string)($in['path'] ?? '/');
    $limit = 500;
    $deadline = microtime(true) + 25;
    $glob = strpbrk($q, '*?') !== false;
    $rx = $glob ? '/^' . str_replace(['\*', '\?'], ['.*', '.'], preg_quote($q, '/')) . '$/iu' : null;

    $stack = [];
    if (fm_is_top($v)) {
        foreach (array_reverse(FM::$roots, true) as $label => $rp) $stack[] = [$rp, '/' . $label];
    } else {
        $stack[] = [fm_dir($v), '/' . implode('/', fm_parts($v))];
    }
    $res = [];
    $partial = false;
    while ($stack) {
        [$d, $vd] = array_pop($stack);
        $h = @opendir($d);
        if (!$h) continue;
        $subs = [];
        while (($n = readdir($h)) !== false) {
            if ($n === '.' || $n === '..' || str_starts_with($n, FM_PART_PREFIX)) continue;
            $abs = $d . '/' . $n;
            if (fm_is_app($abs)) continue;
            $isDir = is_dir($abs) && !is_link($abs);
            $nameHit = $rx ? (bool)preg_match($rx, $n) : (mb_stripos($n, $q) !== false);
            $hit = $nameHit;
            if (!$hit && $content && !$isDir && is_file($abs) && filesize($abs) <= 2097152 && is_readable($abs)) {
                $data = @file_get_contents($abs);
                if ($data !== false && !fm_is_binary(substr($data, 0, 4096)) && stripos($data, $q) !== false) $hit = true;
            }
            if ($hit && ($type === 'all' || ($type === 'dir') === $isDir)) {
                $e = fm_entry($abs, $n);
                if ($e) { $e['parent'] = $vd === '' ? '/' : $vd; $res[] = $e; }
                if (count($res) >= $limit) { $partial = true; break 2; }
            }
            if ($isDir && $sub) $subs[] = [$abs, rtrim($vd, '/') . '/' . $n];
            if (microtime(true) > $deadline) { $partial = true; break 2; }
        }
        closedir($h);
        foreach (array_reverse($subs) as $s) $stack[] = $s;
    }
    if (isset($h) && is_resource($h)) @closedir($h);
    return ['results' => $res, 'partial' => $partial];
}

function fm_dirsize(string $p): array
{
    @set_time_limit(60);
    $deadline = microtime(true) + 25;
    $size = 0; $files = 0; $dirs = 0; $partial = false;
    $stack = [$p];
    while ($stack) {
        $d = array_pop($stack);
        $h = @opendir($d);
        if (!$h) continue;
        while (($n = readdir($h)) !== false) {
            if ($n === '.' || $n === '..') continue;
            $c = $d . '/' . $n;
            $l = @lstat($c);
            if ($l === false) continue;
            if (($l['mode'] & 0170000) === 0040000) { $dirs++; $stack[] = $c; }
            else { $files++; $size += $l['size']; }
            if (microtime(true) > $deadline) { $partial = true; break 2; }
        }
        closedir($h);
    }
    return ['size' => $size, 'files' => $files, 'dirs' => $dirs, 'partial' => $partial];
}

function fm_upload_limits(string $rel, int $size): ?string
{
    $cfg = FM::$cfg;
    $max = (float)$cfg['upload_max_mb'];
    if ($max > 0 && $size > $max * 1048576) return 'supera il limite di ' . $max . ' MB';
    $ext = fm_ext(basename($rel));
    $blocked = array_map(fn($x) => strtolower(ltrim((string)$x, '.')), (array)$cfg['upload_blocked_ext']);
    if ($ext !== '' && in_array($ext, $blocked, true)) return 'tipo di file non consentito (.' . $ext . ')';
    return null;
}

function fm_upload_check(array $in): array
{
    $dest = fm_dir((string)($in['dest'] ?? ''));
    fm_writable($dest);
    $conf = []; $rej = []; $total = 0;
    foreach ((array)($in['files'] ?? []) as $f) {
        $relRaw = (string)($f['rel'] ?? '');
        try { $rel = fm_relpath($relRaw); } catch (FmError $e) { $rej[] = ['rel' => $relRaw, 'why' => 'nome non valido']; continue; }
        $size = (int)($f['size'] ?? 0);
        if ($why = fm_upload_limits($rel, $size)) { $rej[] = ['rel' => $rel, 'why' => $why]; continue; }
        $segs = explode('/', $rel);
        $cur = $dest;
        $blocked = null;
        foreach (array_slice($segs, 0, -1) as $s) {
            $cur .= '/' . $s;
            if (fm_exists($cur) && !is_dir($cur)) { $blocked = 'esiste un file chiamato "' . $s . '" al posto della cartella'; break; }
        }
        if ($blocked) { $rej[] = ['rel' => $rel, 'why' => $blocked]; continue; }
        $t = $dest . '/' . $rel;
        if (fm_exists($t)) {
            if (is_dir($t) && !is_link($t)) { $rej[] = ['rel' => $rel, 'why' => 'esiste già una cartella con questo nome']; continue; }
            $conf[] = ['path' => $rel, 'existing' => 'file', 'incoming' => 'file', 'size' => @filesize($t) ?: 0,
                       'mtime' => @filemtime($t) ?: null, 'newSize' => $size];
        }
        $total += $size;
    }
    $free = @disk_free_space($dest);
    if ($free !== false && $total > $free) fail('Spazio su disco insufficiente: servono ' . fm_human($total) . ', liberi ' . fm_human((int)$free));
    // pulizia di caricamenti interrotti da più di un giorno
    foreach ((array)@glob($dest . '/' . FM_PART_PREFIX . '*') as $old) {
        if (is_file($old) && filemtime($old) < time() - 86400) @unlink($old);
    }
    return ['conflicts' => $conf, 'rejected' => $rej, 'chunk' => fm_chunk_size()];
}

function fm_human(int $b): string
{
    $u = ['byte', 'KB', 'MB', 'GB', 'TB'];
    $i = 0;
    $f = (float)$b;
    while ($f >= 1024 && $i < 4) { $f /= 1024; $i++; }
    $en = FM::$lang === 'en';
    return ($i ? number_format($f, 1, $en ? '.' : ',', $en ? ',' : '.') : (string)$b) . ' ' . ($en && !$i ? 'bytes' : $u[$i]);
}

function fm_upload_chunk(): array
{
    $dest = fm_dir((string)($_POST['dest'] ?? ''));
    fm_writable($dest);
    $rel = fm_relpath((string)($_POST['rel'] ?? ''));
    $id = (string)($_POST['id'] ?? '');
    if (!preg_match('/^[a-f0-9]{16,64}$/', $id)) fail('Identificativo di caricamento non valido');
    $size = (int)($_POST['size'] ?? -1);
    $offset = (int)($_POST['offset'] ?? -1);
    $last = !empty($_POST['last']);
    $mode = (string)($_POST['mode'] ?? 'new');
    if (!in_array($mode, ['new', 'overwrite', 'rename'], true)) fail('Modalità non valida');
    if ($size < 0 || $offset < 0) fail('Dati di caricamento non validi');
    if ($why = fm_upload_limits($rel, $size)) fail(basename($rel) . ': ' . $why);

    $f = $_FILES['chunk'] ?? null;
    if (!$f || !is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $err = (int)($f['error'] ?? UPLOAD_ERR_NO_FILE);
        $msg = [UPLOAD_ERR_INI_SIZE => 'blocco troppo grande per la configurazione PHP',
                UPLOAD_ERR_FORM_SIZE => 'blocco troppo grande', UPLOAD_ERR_PARTIAL => 'trasferimento interrotto',
                UPLOAD_ERR_NO_TMP_DIR => 'manca la cartella temporanea di PHP',
                UPLOAD_ERR_CANT_WRITE => 'impossibile scrivere sul disco temporaneo',
                UPLOAD_ERR_NO_FILE => 'nessun dato ricevuto'][$err] ?? ('errore ' . $err);
        fail('Caricamento non riuscito: ' . $msg);
    }

    $segs = explode('/', $rel);
    $name = array_pop($segs);
    $dir = $dest;
    foreach ($segs as $s) {
        $next = $dir . '/' . $s;
        if (is_link($next)) {
            $rp = realpath($next);
            if ($rp === false || !is_dir($rp) || !fm_allowed_real($rp)) fail('Percorso non consentito: ' . $s);
            $next = $rp;
        } elseif (!file_exists($next)) {
            if (!@mkdir($next, 0777 & ~umask()) && !is_dir($next)) fail('Impossibile creare la cartella "' . $s . '"' . fm_why());
        } elseif (!is_dir($next)) {
            fail('Esiste un file chiamato "' . $s . '" al posto della cartella');
        }
        $dir = $next;
    }
    $part = $dir . '/' . FM_PART_PREFIX . $id;
    clearstatcache(true, $part);
    $cur = is_file($part) ? (int)filesize($part) : 0;
    if ($offset === 0 && $cur > 0 && $cur !== (int)$f['size']) { @unlink($part); $cur = 0; }
    if ($cur === $offset + (int)$f['size'] && $cur > 0) {
        // blocco già ricevuto (nuovo invio dopo un errore di rete): non va scritto due volte
    } elseif ($cur !== $offset) {
        fail('Caricamento fuori sequenza: riprova');
    } else {
        $src = @fopen($f['tmp_name'], 'rb');
        $dst = @fopen($part, 'ab');
        if (!$src || !$dst) fail('Impossibile scrivere il file' . fm_why());
        $copied = stream_copy_to_stream($src, $dst);
        fclose($src);
        fclose($dst);
        if ($copied === false || $copied !== (int)$f['size']) { @unlink($part); fail('Scrittura non riuscita (disco pieno?)'); }
    }
    clearstatcache(true, $part);
    $cur = (int)filesize($part);
    if ($cur > $size) { @unlink($part); fail('Dimensione del file non corrispondente'); }
    if (!$last) return ['received' => $cur];
    if ($cur !== $size) { @unlink($part); fail('File incompleto: riprova'); }

    $target = $dir . '/' . $name;
    $perm = 0666 & ~umask();
    if (fm_exists($target)) {
        if ($mode === 'overwrite') {
            if (is_dir($target) && !is_link($target)) { @unlink($part); fail('Esiste una cartella con lo stesso nome'); }
            if (!is_link($target)) $perm = @fileperms($target) & 07777 ?: $perm;
        } elseif ($mode === 'rename') {
            $target = fm_free_name($dir, $name);
        } else {
            @unlink($part);
            fail('"' . $name . '" esiste già');
        }
    }
    @chmod($part, $perm);
    if (!@rename($part, $target)) { $why = fm_why(); @unlink($part); fail('Impossibile salvare il file' . $why); }
    return ['done' => true, 'name' => basename($target)];
}

function fm_read(string $v): array
{
    $p = fm_path($v);
    if (!is_file($p)) fail('Non è un file');
    if (!is_readable($p)) fail('File non leggibile (permessi insufficienti)');
    $max = (float)FM::$cfg['editor_max_mb'] * 1048576;
    $size = (int)filesize($p);
    if ($size > $max) fail('File troppo grande per l\'editor (' . fm_human($size) . ', limite ' . fm_human((int)$max) . '). Scaricalo per modificarlo.');
    $data = (string)file_get_contents($p);
    if (fm_is_binary(substr($data, 0, 8192))) fail('Questo non è un file di testo: non può essere aperto nell\'editor.');
    $bom = str_starts_with($data, "\xEF\xBB\xBF");
    if ($bom) $data = substr($data, 3);
    $enc = 'UTF-8';
    if (!mb_check_encoding($data, 'UTF-8')) {
        $enc = 'Windows-1252';
        $data = mb_convert_encoding($data, 'UTF-8', 'Windows-1252');
    }
    clearstatcache(true, $p);
    return ['content' => $data, 'mtime' => filemtime($p), 'enc' => $enc, 'bom' => $bom,
            'writable' => is_writable($p) && empty(FM::$cfg['users'][$_SESSION['user'] ?? '']['readonly']), 'size' => $size];
}

function fm_save(array $in): array
{
    $p = fm_path((string)($in['path'] ?? ''));
    if (!is_file($p)) fail('Non è un file');
    clearstatcache(true, $p);
    if (empty($in['force']) && filemtime($p) !== (int)($in['mtime'] ?? 0)) return ['conflict' => true];
    if (!is_writable($p)) fail('Il file è in sola lettura per l\'utente "' . fm_proc_user() . '"');
    $content = (string)($in['content'] ?? '');
    $enc = (string)($in['enc'] ?? 'UTF-8');
    if ($enc !== 'UTF-8') $content = mb_convert_encoding($content, $enc, 'UTF-8');
    if (!empty($in['bom'])) $content = "\xEF\xBB\xBF" . $content;
    $dir = dirname($p);
    $sameOwner = function_exists('posix_geteuid') ? (fileowner($p) === posix_geteuid()) : true;
    if (is_writable($dir) && $sameOwner) {
        $tmp = fm_tmp_in($dir);
        if (@file_put_contents($tmp, $content, LOCK_EX) === strlen($content)) {
            @chmod($tmp, @fileperms($p) & 07777);
            if (!@rename($tmp, $p)) { @unlink($tmp); fail('Salvataggio non riuscito' . fm_why()); }
        } else {
            @unlink($tmp);
            fail('Salvataggio non riuscito' . fm_why());
        }
    } else {
        if (@file_put_contents($p, $content, LOCK_EX) !== strlen($content)) fail('Salvataggio non riuscito' . fm_why());
    }
    clearstatcache(true, $p);
    return ['mtime' => filemtime($p), 'size' => filesize($p)];
}

function fm_action(string $a, array $in, string $user): array
{
    $cfg = FM::$cfg;
    switch ($a) {
        case 'list':
            return fm_list((string)($in['path'] ?? '/'));

        case 'tree':
            return fm_tree((string)($in['path'] ?? '/'));

        case 'mkdir':
        case 'mkfile':
            $d = fm_dir((string)($in['path'] ?? ''));
            fm_writable($d);
            $name = fm_name(trim((string)($in['name'] ?? '')));
            $t = $d . '/' . $name;
            if (fm_exists($t)) fail('Esiste già un elemento chiamato "' . $name . '"');
            if ($a === 'mkdir') {
                if (!@mkdir($t, 0777 & ~umask())) fail('Impossibile creare la cartella' . fm_why());
            } else {
                if (@file_put_contents($t, '', LOCK_EX) === false) fail('Impossibile creare il file' . fm_why());
            }
            return ['name' => $name];

        case 'rename':
            [$par, $name, $abs] = fm_item((string)($in['path'] ?? ''));
            fm_writable($par);
            $new = fm_name(trim((string)($in['name'] ?? '')));
            if ($new === $name) return ['name' => $new];
            if (fm_exists($par . '/' . $new)) fail('Esiste già un elemento chiamato "' . $new . '"');
            if (!@rename($abs, $par . '/' . $new)) fail('Impossibile rinominare' . fm_why());
            return ['name' => $new];

        case 'delete':
            $done = 0; $errors = [];
            foreach ((array)($in['items'] ?? []) as $v) {
                try {
                    [$par, , $abs] = fm_item((string)$v);
                    fm_writable($par);
                    fm_rm($abs);
                    $done++;
                } catch (FmError $e) { $errors[] = basename((string)$v) . ': ' . $e->getMessage(); }
            }
            return ['done' => $done, 'errors' => $errors];

        case 'transfer':
            $mode = ($in['mode'] ?? '') === 'move' ? 'move' : 'copy';
            $dest = fm_dir((string)($in['dest'] ?? ''));
            fm_writable($dest);
            $plan = []; $conf = [];
            foreach ((array)($in['items'] ?? []) as $v) {
                [$par, $name, $abs] = fm_item((string)$v);
                if ($par === $dest) {
                    if ($mode === 'move') continue;
                    fail('"' . $name . '" si trova già in questa cartella: scegli una destinazione diversa');
                }
                if (is_dir($abs) && !is_link($abs)) {
                    $ra = realpath($abs);
                    if ($ra !== false && fm_inside($dest, $ra)) fail('Impossibile copiare o spostare la cartella "' . $name . '" dentro sé stessa');
                }
                if ($mode === 'move') fm_writable($par);
                $t = $dest . '/' . $name;
                if (fm_exists($t)) {
                    $conf[] = ['path' => $name, 'existing' => is_dir($t) && !is_link($t) ? 'dir' : 'file',
                               'incoming' => is_dir($abs) && !is_link($abs) ? 'dir' : 'file'];
                }
                $plan[] = [$abs, $t, $name];
            }
            if (!empty($in['check'])) return ['conflicts' => $conf];
            $res = (array)($in['res'] ?? []);
            $st = ['files' => 0, 'links' => 0];
            $done = 0; $skipped = 0; $errors = [];
            @set_time_limit(0);
            foreach ($plan as [$abs, $t, $name]) {
                if (fm_exists($t) && ($res[$name] ?? 'skip') !== 'overwrite') { $skipped++; continue; }
                try {
                    $mode === 'copy' ? fm_copy($abs, $t, $st) : fm_move($abs, $t, $st);
                    $done++;
                } catch (FmError $e) { $errors[] = $name . ': ' . $e->getMessage(); }
            }
            return ['done' => $done, 'skipped' => $skipped, 'links' => $st['links'], 'errors' => $errors];

        case 'read':
            return fm_read((string)($in['path'] ?? ''));

        case 'save':
            return fm_save($in);

        case 'chmod':
            $mode = fm_octal($in['mode'] ?? '');
            $rec = !empty($in['recursive']);
            $dm = $rec ? fm_octal($in['dirMode'] ?? '') : $mode;
            $fmode = $rec ? fm_octal($in['fileMode'] ?? '') : $mode;
            $st = ['n' => 0, 'errors' => []];
            foreach ((array)($in['items'] ?? []) as $v) {
                try {
                    [, $name, $abs] = fm_item((string)$v);
                    if (is_link($abs)) {
                        $rp = realpath($abs);
                        if ($rp === false || !fm_allowed_real($rp)) { $st['errors'][] = $name . ': collegamento non modificabile'; continue; }
                        $abs = $rp;
                    }
                    if ($rec && is_dir($abs)) { fm_chmod_rec($abs, $dm, $fmode, $st); continue; }
                    $m = is_dir($abs) ? ($rec ? $dm : $mode) : ($rec ? $fmode : $mode);
                    if (@chmod($abs, $m)) $st['n']++;
                    else {
                        $own = fm_uname((int)fileowner($abs));
                        $st['errors'][] = $name . ': non consentito' . fm_why() . ($own !== fm_proc_user() ? ' — il proprietario è "' . $own . '"' : '');
                    }
                } catch (FmError $e) { $st['errors'][] = basename((string)$v) . ': ' . $e->getMessage(); }
            }
            clearstatcache();
            return ['done' => $st['n'], 'errors' => array_slice($st['errors'], 0, 200)];

        case 'info':
            $v = (string)($in['path'] ?? '');
            [, $name, $abs] = fm_item($v);
            $e = fm_entry($abs, $name) ?: fail('Elemento non trovato');
            $e['abs'] = $abs;
            $e['real'] = $e['link'] ? (realpath($abs) ?: null) : null;
            $e['mime'] = (!$e['dir'] && !$e['broken']) ? fm_mime($abs) : null;
            $e['atime'] = @fileatime($abs) ?: null;
            return ['info' => $e];

        case 'dirsize':
            return fm_dirsize(fm_dir((string)($in['path'] ?? '')));

        case 'search':
            return fm_search($in);

        case 'upload_check':
            return fm_upload_check($in);

        case 'zip':
            $dest = fm_dir((string)($in['dest'] ?? ''));
            fm_writable($dest);
            $name = trim((string)($in['name'] ?? ''));
            if (!preg_match('/\.zip$/i', $name)) $name .= '.zip';
            $name = fm_name($name);
            $t = $dest . '/' . $name;
            if (fm_exists($t)) {
                if (is_dir($t) && !is_link($t)) fail('Esiste una cartella chiamata "' . $name . '"');
                if (empty($in['overwrite'])) return ['exists' => true, 'name' => $name];
            }
            $tmp = fm_tmp_in($dest, '.zip');
            $st = fm_zip_build((array)($in['items'] ?? []), $tmp);
            if (!@rename($tmp, $t)) { $why = fm_why(); @unlink($tmp); fail('Impossibile salvare l\'archivio' . $why); }
            return ['name' => $name, 'files' => $st['files'], 'links' => $st['links'], 'errors' => $st['errors']];

        case 'zipdownload':
            $items = (array)($in['items'] ?? []);
            if (!$items) fail('Nessun elemento selezionato');
            $token = bin2hex(random_bytes(16));
            $tmp = rtrim(sys_get_temp_dir(), '/') . '/fm-dl-' . $token . '.zip';
            $name = count($items) === 1 ? basename((string)$items[0]) . '.zip' : 'archivio-' . date('Ymd-His') . '.zip';
            $_SESSION['dl'][$token] = ['file' => $tmp, 'name' => $name, 't' => time()];
            session_write_close();
            $st = fm_zip_build($items, $tmp);
            return ['token' => $token, 'errors' => $st['errors'], 'links' => $st['links']];

        case 'zip_list':
            $p = fm_path((string)($in['path'] ?? ''));
            $z = fm_zip_open($p);
            $out = [];
            $n = $z->numFiles;
            for ($i = 0; $i < $n && $i < 5000; $i++) {
                $s = $z->statIndex($i);
                if (!$s) continue;
                $nm = (string)$s['name'];
                if (!mb_check_encoding($nm, 'UTF-8')) $nm = mb_convert_encoding($nm, 'UTF-8', 'CP850');
                $out[] = ['name' => $nm, 'size' => (int)$s['size'], 'csize' => (int)$s['comp_size'], 'mtime' => (int)$s['mtime'],
                          'dir' => str_ends_with($nm, '/')];
            }
            $z->close();
            return ['entries' => $out, 'total' => $n];

        case 'unzip':
            $p = fm_path((string)($in['path'] ?? ''));
            if (!is_file($p)) fail('Archivio non trovato');
            $dest = fm_dir((string)($in['dest'] ?? ''));
            fm_writable($dest);
            $folder = trim((string)($in['folder'] ?? ''));
            $target = $dest;
            if ($folder !== '') {
                $folder = fm_name($folder);
                $target = $dest . '/' . $folder;
                if (fm_exists($target) && !is_dir($target)) fail('Esiste un file chiamato "' . $folder . '": scegli un altro nome per la cartella');
                if (is_dir($target)) {
                    $rp = realpath($target);
                    if ($rp === false || !fm_allowed_real($rp)) fail('Destinazione non consentita');
                    $target = $rp;
                }
            }
            $z = fm_zip_open($p);
            $scan = fm_zip_scan($z);
            if ($scan['bad']) {
                $z->close();
                fail('Archivio rifiutato per sicurezza: contiene percorsi pericolosi che porterebbero fuori dalla cartella di destinazione ('
                    . implode(', ', array_map('mb_scrub', array_slice($scan['bad'], 0, 5))) . (count($scan['bad']) > 5 ? ', …' : '') . ')');
            }
            if (!$scan['files'] && !$scan['dirs']) { $z->close(); fail('L\'archivio è vuoto'); }
            $exists = is_dir($target);
            if (!empty($in['check'])) {
                $z->close();
                $free = @disk_free_space($dest);
                if ($free !== false && $scan['total'] > $free) fail('Spazio su disco insufficiente: servono ' . fm_human($scan['total']) . ', liberi ' . fm_human((int)$free));
                return ['conflicts' => $exists ? fm_zip_conflicts($target, $scan) : [], 'links' => $scan['links'],
                        'files' => count($scan['files']), 'dirs' => count($scan['dirs']), 'total' => $scan['total']];
            }
            if (!$exists) {
                if (!@mkdir($target, 0777 & ~umask())) { $z->close(); fail('Impossibile creare la cartella "' . $folder . '"' . fm_why()); }
                $target = realpath($target);
            }
            $res = [];
            foreach ((array)($in['res'] ?? []) as $k => $c) $res[(string)$k] = (string)$c;
            $st = fm_unzip($z, $scan, $target, $res, ($in['default'] ?? '') === 'overwrite' ? 'overwrite' : 'skip');
            $z->close();
            $st['links'] = count($scan['links']);
            $st['errors'] = array_slice($st['errors'], 0, 200);
            return $st;

        case 'duplicate':
            [$par, $name, $abs] = fm_item((string)($in['path'] ?? ''));
            fm_writable($par);
            if (is_link($abs)) fail('I collegamenti simbolici non possono essere duplicati');
            $new = fm_name(trim((string)($in['name'] ?? '')));
            $t = $par . '/' . $new;
            if (fm_exists($t)) fail('Esiste già un elemento chiamato "' . $new . '"');
            @set_time_limit(0);
            $st = ['files' => 0, 'links' => 0];
            fm_copy($abs, $t, $st);
            return ['name' => $new, 'links' => $st['links']];

        case 'hash':
            $p = fm_path((string)($in['path'] ?? ''));
            if (!is_file($p)) fail('Non è un file');
            $algo = in_array($in['algo'] ?? '', ['md5', 'sha1', 'sha256'], true) ? $in['algo'] : 'sha256';
            @set_time_limit(600);
            $h = @hash_file($algo, $p);
            if ($h === false) fail('Impossibile leggere il file' . fm_why());
            return ['hash' => $h, 'algo' => $algo];

        case 'prefs':
            $p = (array)($in['prefs'] ?? []);
            $o = fm_user_prefs($user);
            if (in_array($p['lang'] ?? null, ['auto', 'it', 'en'], true)) $o['lang'] = $p['lang'];
            if (in_array($p['theme'] ?? null, ['auto', 'light', 'dark'], true)) $o['theme'] = $p['theme'];
            if (array_key_exists('tz', $p)) {
                $tz = (string)$p['tz'];
                if ($tz === '' || in_array($tz, DateTimeZone::listIdentifiers(), true) || $tz === 'UTC') $o['tz'] = $tz;
            }
            if (in_array($p['clock'] ?? null, ['12', '24'], true)) $o['clock'] = $p['clock'];
            if (array_key_exists('hidden', $p)) $o['hidden'] = (bool)$p['hidden'];
            if (in_array($p['view'] ?? null, ['list', 'grid'], true)) $o['view'] = $p['view'];
            if (isset($p['edFont'])) $o['edFont'] = max(10, min(24, (int)$p['edFont']));
            if (array_key_exists('edWrap', $p)) $o['edWrap'] = (bool)$p['edWrap'];
            if (isset($p['favs']) && is_array($p['favs'])) {
                $favs = [];
                foreach ($p['favs'] as $f) {
                    $f = (string)$f;
                    if (strlen($f) > 2048) continue;
                    try { $parts = fm_parts($f); } catch (FmError) { continue; }
                    $favs[] = '/' . implode('/', $parts);
                }
                $o['favs'] = array_slice(array_values(array_unique($favs)), 0, 50);
            }
            $cfg = FM::$cfg;
            $cfg['users'][$user]['prefs'] = $o;
            fm_save_config($cfg);
            FM::$cfg = $cfg;
            return ['prefs' => $o];

        case 'passwd':
            $cur = (string)($in['current'] ?? '');
            $new = (string)($in['new'] ?? '');
            if (!password_verify($cur, $cfg['users'][$user]['hash'])) fail('La password attuale non è corretta');
            if (mb_strlen($new) < 8) fail('La nuova password deve avere almeno 8 caratteri');
            $cfg['users'][$user]['hash'] = password_hash($new, PASSWORD_DEFAULT);
            fm_save_config($cfg);
            FM::$cfg = $cfg;
            $_SESSION['pwfp'] = fm_pw_fingerprint($cfg['users'][$user]['hash']);
            return [];

        case 'logout':
            fm_reset_session();
            return [];

        case 'ping':
            return [];
    }
    fail('Operazione sconosciuta: ' . $a);
}

function fm_api(string $action, string $user): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
    try {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail('Metodo non consentito');
        $tok = (string)($_SERVER['HTTP_X_FM_TOKEN'] ?? ($_POST['token'] ?? ''));
        if (!hash_equals((string)$_SESSION['csrf'], $tok)) {
            http_response_code(403);
            fail('Token di sicurezza non valido: ricarica la pagina');
        }
        if (in_array($action, FM_WRITE_ACTIONS, true) && !empty(FM::$cfg['users'][$user]['readonly'])) {
            fail('Il tuo utente è in sola lettura');
        }
        if ($action === 'upload') {
            session_write_close();
            $out = fm_upload_chunk();
        } else {
            $in = json_decode((string)file_get_contents('php://input'), true);
            if (!is_array($in)) $in = [];
            if (!in_array($action, ['logout', 'passwd', 'zipdownload'], true)) session_write_close();
            $out = fm_action($action, $in, $user);
        }
        echo json_encode(['ok' => true] + fm_tr_result($out), $flags);
    } catch (FmError $e) {
        echo json_encode(['ok' => false, 'error' => fm_tr_out($e->getMessage())], $flags);
    } catch (Throwable $e) {
        error_log('Filox: ' . $e);
        echo json_encode(['ok' => false, 'error' => fm_tr_out('Errore interno: ') . $e->getMessage()], $flags);
    }
}

function fm_get(string $a): void
{
    try {
        if ($a === 'dltmp') {
            $t = (string)($_GET['t'] ?? '');
            $d = $_SESSION['dl'][$t] ?? null;
            unset($_SESSION['dl'][$t]);
            foreach ($_SESSION['dl'] ?? [] as $k => $x) {
                if (($x['t'] ?? 0) < time() - 3600) { @unlink($x['file']); unset($_SESSION['dl'][$k]); }
            }
            session_write_close();
            if (!$d || !is_file($d['file'])) fail('Archivio non più disponibile: ripeti il download');
            ignore_user_abort(true);
            fm_send($d['file'], $d['name'], false, 'application/zip');
            @unlink($d['file']);
            exit;
        }
        session_write_close();
        $p = fm_path((string)($_GET['p'] ?? ''));
        if (!is_file($p)) fail('Non è un file');
        if (!is_readable($p)) fail('File non leggibile (permessi insufficienti)');
        $name = basename($p);
        if ($a === 'dl') { fm_send($p, basename((string)($_GET['p'] ?? $name)), false); exit; }
        if ($a === 'thumb') { fm_thumb($p); exit; }
        if ($a === 'view') {
            $mime = fm_mime($p);
            $kind = fm_kind($name, false);
            if ($mime === 'application/pdf') {
                fm_send($p, $name, true, 'application/pdf');
            } elseif (in_array($kind, ['image', 'audio', 'video'], true) && preg_match('~^(image|audio|video)/~', $mime)) {
                header("Content-Security-Policy: default-src 'none'; img-src 'self' data:; media-src 'self'; style-src 'unsafe-inline'; sandbox");
                fm_send($p, $name, true, $mime);
            } elseif (str_starts_with($mime, 'text/') || in_array($kind, ['code', 'text'], true)) {
                header("Content-Security-Policy: default-src 'none'; sandbox");
                fm_send($p, $name, true, 'text/plain; charset=utf-8');
            } else {
                fm_send($p, $name, false);
            }
            exit;
        }
        fail('Richiesta non valida');
    } catch (FmError $e) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo fm_tr_out($e->getMessage());
    }
}

/** Miniatura per la vista a griglia (con GD se disponibile, altrimenti l'immagine se è piccola). */
function fm_thumb(string $p): void
{
    $mime = fm_mime($p);
    $size = (int)filesize($p);
    $cache = function (): void {
        header('Cache-Control: private, max-age=86400');
        header("Content-Security-Policy: default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox");
        header('X-Content-Type-Options: nosniff');
    };
    if (function_exists('imagecreatefromstring') && in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)
        && $size <= 30 * 1048576) {
        $info = @getimagesize($p);
        if ($info && $info[0] > 0 && $info[1] > 0 && $info[0] * $info[1] <= 25000000) {
            @ini_set('memory_limit', '256M');
            $src = @imagecreatefromstring((string)file_get_contents($p));
            if ($src) {
                $w = imagesx($src); $h = imagesy($src);
                $k = min(1, 320 / max($w, $h));
                $nw = max(1, (int)round($w * $k)); $nh = max(1, (int)round($h * $k));
                $dst = imagecreatetruecolor($nw, $nh);
                imagealphablending($dst, false);
                imagesavealpha($dst, true);
                imagefilledrectangle($dst, 0, 0, $nw, $nh, imagecolorallocatealpha($dst, 0, 0, 0, 127));
                imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
                while (ob_get_level()) ob_end_clean();
                $cache();
                if ($mime === 'image/jpeg') { header('Content-Type: image/jpeg'); imagejpeg($dst, null, 82); }
                else { header('Content-Type: image/png'); imagepng($dst, null, 6); }
                return;
            }
        }
    }
    if (str_starts_with($mime, 'image/') && $size <= 3 * 1048576) {
        $cache();
        fm_send($p, basename($p), true, $mime);
        return;
    }
    http_response_code(404);
}

/* ----------------------------------------------------------------- pages -- */

function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function fm_security_headers(): void
{
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' https://cdnjs.cloudflare.com; "
        . "style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; media-src 'self'; frame-src 'self'; "
        . "connect-src 'self'; font-src 'self' data:; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'self'");
    header('Cache-Control: no-store');
}

/** Script che applica subito il tema (evita il lampo bianco con il tema scuro). */
function fm_theme_script(string $theme): string
{
    $t = in_array($theme, ['light', 'dark'], true) ? $theme : 'auto';
    return '<script>(function(){var t=' . json_encode($t) . ';if(t==="auto"){try{t=matchMedia("(prefers-color-scheme: dark)").matches?"dark":"light"}catch(e){t="light"}}'
        . 'document.documentElement.setAttribute("data-theme",t);})();</script>';
}

function fm_shell(string $title, string $body): void
{
    fm_security_headers();
    header('Content-Type: text/html; charset=utf-8');
    $theme = (string)($_COOKIE['fm_theme'] ?? 'auto');
    echo '<!DOCTYPE html><html lang="' . FM::$lang . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="robots" content="noindex,nofollow"><title>' . h($title) . '</title>' . fm_theme_script($theme);
    fm_css();
    echo '</head><body class="auth-page">' . $body . '</body></html>';
}

function fm_auth_box(string $title, string $sub, string $inner, string $msg = '', string $type = 'err'): string
{
    $logo = '<svg viewBox="0 0 24 24" width="40" height="40" aria-hidden="true"><path fill="#e3a13a" d="M2 6a2 2 0 0 1 2-2h5l2 2h9a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2z"/><path fill="#f6c45e" d="M2 9h20v9a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2z"/></svg>';
    $base = strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?') ?: './';
    $langs = '<p class="auth-lang">'
        . (FM::$lang === 'it' ? '<b>Italiano</b>' : '<a href="' . h($base) . '?lang=it">Italiano</a>') . ' · '
        . (FM::$lang === 'en' ? '<b>English</b>' : '<a href="' . h($base) . '?lang=en">English</a>') . '</p>';
    return '<main class="auth-box">' . $logo . '<h1>' . h($title) . '</h1><p class="auth-sub">' . $sub . '</p>'
        . ($msg !== '' ? '<div class="auth-msg ' . $type . '">' . $msg . '</div>' : '') . $inner
        . $langs . '<p class="auth-foot">Filox File Manager ' . FM_VERSION . '</p></main>';
}

function fm_redirect_self(): never
{
    $u = strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?') ?: './';
    header('Location: ' . $u, true, 303);
    exit;
}

function fm_setup(): void
{
    $msg = '';
    $writable = is_writable(FM_APP_DIR);
    $defRoot = is_dir('/var/www') && !fm_inside('/var/www', FM_APP_DIR) ? '/var/www' : dirname(FM_APP_DIR);
    $vals = ['user' => 'admin', 'root' => $defRoot];
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['fm_setup'])) {
        $vals['user'] = trim((string)($_POST['user'] ?? ''));
        $vals['root'] = trim((string)($_POST['root'] ?? ''));
        $p1 = (string)($_POST['pass'] ?? '');
        $p2 = (string)($_POST['pass2'] ?? '');
        $rp = realpath($vals['root']);
        if (!hash_equals((string)$_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) $msg = h(tr('Sessione scaduta: riprova.'));
        elseif (!preg_match('/^[A-Za-z0-9._-]{3,32}$/', $vals['user'])) $msg = h(tr('Nome utente non valido: da 3 a 32 caratteri tra lettere, numeri, punto, trattino e trattino basso.'));
        elseif (mb_strlen($p1) < 8) $msg = h(tr('La password deve avere almeno 8 caratteri.'));
        elseif ($p1 !== $p2) $msg = h(tr('Le due password non coincidono.'));
        elseif ($rp === false || !is_dir($rp)) $msg = h(tr('La cartella "%s" non esiste.', $vals['root']));
        elseif (fm_inside($rp, FM_APP_DIR)) $msg = h(tr('La cartella da gestire non può essere quella del file manager.'));
        elseif (!$writable) $msg = h(tr('La cartella del file manager non è scrivibile: vedi l\'indicazione qui sotto.'));
        else {
            $cfg = fm_default_config();
            $cfg['users'][$vals['user']] = ['hash' => password_hash($p1, PASSWORD_DEFAULT), 'readonly' => false, 'prefs' => fm_default_prefs()];
            $label = basename($rp) ?: 'root';
            $cfg['roots'][$label] = $rp;
            try {
                fm_save_config($cfg);
                FM::$cfg = $cfg;
                session_regenerate_id(true);
                $_SESSION['user'] = $vals['user'];
                $_SESSION['last'] = time();
                $_SESSION['pwfp'] = fm_pw_fingerprint($cfg['users'][$vals['user']]['hash']);
                $_SESSION['csrf'] = bin2hex(random_bytes(32));
                fm_redirect_self();
            } catch (FmError $e) {
                $msg = h(fm_tr_out($e->getMessage()));
            }
        }
    }
    $warn = '';
    if (!$writable) {
        $warn = '<div class="auth-msg err">' . tr('La cartella %s non è scrivibile dall\'utente %s, quindi non posso salvare la configurazione. Sul server esegui:',
                '<code>' . h(FM_APP_DIR) . '</code>', '<b>' . h(fm_proc_user()) . '</b>')
            . '<pre>chown ' . h(fm_proc_user()) . ' ' . h(FM_APP_DIR) . '</pre>' . h(tr('poi ricarica questa pagina.')) . '</div>';
    }
    $missing = [];
    foreach (['zip' => 'ZipArchive', 'mbstring' => 'mb_strlen', 'fileinfo' => 'finfo_open', 'posix' => 'posix_getpwuid'] as $ext => $sym) {
        if (!class_exists($sym) && !function_exists($sym)) $missing[] = 'php-' . $ext;
    }
    if ($missing) {
        $warn .= '<div class="auth-msg warn">' . tr('Estensioni PHP mancanti: %s. Alcune funzioni non saranno disponibili finché non le installi.',
                '<b>' . h(implode(', ', $missing)) . '</b>') . '</div>';
    }
    $form = $warn . '<form method="post" class="auth-form" autocomplete="off">'
        . '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '"><input type="hidden" name="fm_setup" value="1">'
        . '<label>' . h(tr('Nome utente amministratore')) . '<input name="user" required value="' . h($vals['user']) . '"></label>'
        . '<label>' . h(tr('Password (almeno 8 caratteri)')) . '<input type="password" name="pass" required minlength="8" autocomplete="new-password"></label>'
        . '<label>' . h(tr('Ripeti la password')) . '<input type="password" name="pass2" required minlength="8" autocomplete="new-password"></label>'
        . '<label>' . h(tr('Cartella da gestire')) . '<input name="root" required value="' . h($vals['root']) . '"></label>'
        . '<p class="hint">' . tr('Il file manager potrà vedere e modificare solo questa cartella e il suo contenuto. Il server web lavora come utente %s.', '<b>' . h(fm_proc_user()) . '</b>')
        . '</p><button class="btn primary big" type="submit">' . h(tr('Crea amministratore e inizia')) . '</button></form>';
    fm_shell(tr('Prima configurazione') . ' — Filox', fm_auth_box(tr('Prima configurazione'), h(tr('Crea l\'amministratore e scegli la cartella da gestire.')), $form, $msg));
}

function fm_login(): void
{
    $msg = '';
    $type = 'err';
    if (!empty($_SESSION['expired'])) {
        unset($_SESSION['expired']);
        $msg = h(tr('Sessione scaduta per inattività: accedi di nuovo.'));
        $type = 'warn';
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['fm_login'])) {
        $wait = fm_lock_remaining();
        $u = trim((string)($_POST['user'] ?? ''));
        $p = (string)($_POST['pass'] ?? '');
        if ($wait > 0) {
            $msg = h(tr('Troppi tentativi non riusciti. Riprova tra %d minuti.', (int)ceil($wait / 60)));
        } elseif (!hash_equals((string)$_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
            $msg = h(tr('Sessione scaduta: riprova.'));
        } else {
            $cfg = FM::$cfg;
            $hash = $cfg['users'][$u]['hash'] ?? null;
            if ($hash !== null && password_verify($p, $hash)) {
                fm_clear_fail();
                if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
                    $cfg['users'][$u]['hash'] = $hash = password_hash($p, PASSWORD_DEFAULT);
                    try { fm_save_config($cfg); FM::$cfg = $cfg; } catch (FmError) {}
                }
                session_regenerate_id(true);
                $_SESSION['user'] = $u;
                $_SESSION['last'] = time();
                $_SESSION['pwfp'] = fm_pw_fingerprint($hash);
                $_SESSION['csrf'] = bin2hex(random_bytes(32));
                fm_redirect_self();
            }
            if ($hash === null) password_verify($p, '$2y$10$abcdefghijklmnopqrstuuJ0vG9i9cK8cW1o3qXh2bXzq5z5pQ7y6');
            fm_register_fail();
            $msg = h(tr('Nome utente o password non corretti.'));
        }
    }
    $form = '<form method="post" class="auth-form">'
        . '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '"><input type="hidden" name="fm_login" value="1">'
        . '<label>' . h(tr('Nome utente')) . '<input name="user" required autofocus autocomplete="username"></label>'
        . '<label>' . h(tr('Password')) . '<input type="password" name="pass" required autocomplete="current-password"></label>'
        . '<button class="btn primary big" type="submit">' . h(tr('Accedi')) . '</button></form>';
    fm_shell(tr('Accesso') . ' — Filox', fm_auth_box('Filox File Manager', h(tr('Accedi per gestire i file del server.')), $form, $msg, $type));
}

/* ------------------------------------------------------------------- css -- */

function fm_css(): void
{
?>
<style>
:root{--bg:#f3f5f8;--panel:#fff;--panel2:#fafbfc;--head:#f6f8fa;--hover:#f2f7fd;--line:#dfe4ea;--line2:#eef1f4;--line-d:#c9d1da;
  --tx:#1f2b37;--tx2:#5b6875;--tx3:#98a2ad;--blue:#1b5fa6;--blue-d:#144a82;--link:#1b5fa6;--blue-l:#e8f1fb;--blue-b:#cfe0f3;
  --sel:#d6e8fc;--sel-b:#8fbcef;--drop:#c9e0fb;--red:#c62f2f;--red-d:#a82424;--red-l:#fdecec;--red-b:#f3c2c2;--red-t:#8a1f1f;
  --green:#1e8a4c;--amber:#b7791f;--amber-l:#fff6e0;--amber-b:#f1dca6;--amber-t:#7a5210;--chip:#eef2f6;--input:#fff;
  --top:#1b5fa6;--overlay:rgba(20,32,48,.45);--busy:rgba(255,255,255,.55);--toast:#1f2b37;--r:6px;--sh:0 8px 28px rgba(16,32,56,.18);
  --checker1:#28313b;--checker2:#222a33;color-scheme:light}
:root[data-theme=dark]{--bg:#11161c;--panel:#181e26;--panel2:#1c232c;--head:#1f2731;--hover:#212a35;--line:#2b3440;--line2:#232b35;--line-d:#3a4553;
  --tx:#e1e7ee;--tx2:#9aa7b5;--tx3:#6c7886;--blue:#2f6fb8;--blue-d:#3b7fcc;--link:#6aa7ec;--blue-l:#1d2f44;--blue-b:#2c4a6b;
  --sel:#203d5c;--sel-b:#3d6c9c;--drop:#244a72;--red:#d64545;--red-d:#e05a5a;--red-l:#3a1e21;--red-b:#6a2c31;--red-t:#f2b8b8;
  --green:#3bb273;--amber:#e0a640;--amber-l:#352c1a;--amber-b:#5c4a22;--amber-t:#f0d49a;--chip:#26303b;--input:#141a21;
  --top:#15293f;--overlay:rgba(0,0,0,.6);--busy:rgba(0,0,0,.35);--toast:#0d1117;--sh:0 10px 30px rgba(0,0,0,.5);color-scheme:dark}
*{box-sizing:border-box}
[hidden]{display:none!important}
html,body{height:100%;margin:0}
body{font:14px/1.4 system-ui,-apple-system,"Segoe UI",Roboto,Ubuntu,"Helvetica Neue",Arial,sans-serif;color:var(--tx);background:var(--bg)}
button,input,select,textarea{font:inherit;color:inherit}
a{color:var(--link)}
code,pre,kbd{font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,"Liberation Mono",monospace}
.ic{width:18px;height:18px;flex:none;stroke:currentColor;fill:none;stroke-width:2;stroke-linecap:round;stroke-linejoin:round;vertical-align:middle}
.btn{display:inline-flex;align-items:center;gap:6px;border:1px solid var(--line-d);background:var(--panel);border-radius:var(--r);padding:7px 14px;cursor:pointer;white-space:nowrap;line-height:1.2;color:var(--tx)}
.btn:hover:not(:disabled){background:var(--hover);border-color:var(--tx3)}
.btn:disabled{opacity:.45;cursor:default}
.btn.primary{background:var(--blue);border-color:var(--blue);color:#fff}
.btn.primary:hover:not(:disabled){background:var(--blue-d)}
.btn.danger{background:var(--red);border-color:var(--red);color:#fff}
.btn.danger:hover:not(:disabled){background:var(--red-d)}
.btn.small{padding:4px 9px;font-size:13px}
.btn.big{padding:11px 18px;font-size:15px;width:100%;justify-content:center}
.btn.on{background:var(--blue-l);border-color:var(--sel-b);color:var(--link)}
.inp,select.inp{border:1px solid var(--line-d);border-radius:var(--r);padding:7px 10px;background:var(--input);min-width:0;color:var(--tx)}
.inp:focus,.auth-form input:focus{outline:2px solid var(--sel-b);border-color:var(--blue)}
.hint{color:var(--tx2);font-size:13px;margin:10px 0 0}
.hint.warn{color:var(--amber)}
.msg{margin:0 0 6px}
/* --- accesso --- */
.auth-page{display:flex;align-items:center;justify-content:center;min-height:100%;padding:20px;background:linear-gradient(160deg,var(--top) 0,var(--blue) 45%,var(--bg) 45.1%)}
.auth-box{background:var(--panel);border-radius:12px;box-shadow:var(--sh);padding:30px 32px;width:100%;max-width:420px;text-align:center}
.auth-box h1{margin:8px 0 4px;font-size:22px}
.auth-sub{color:var(--tx2);margin:0 0 18px}
.auth-form{text-align:left;display:flex;flex-direction:column;gap:12px}
.auth-form label{display:flex;flex-direction:column;gap:5px;font-weight:600;font-size:13px}
.auth-form input{border:1px solid var(--line-d);border-radius:var(--r);padding:10px 12px;font-weight:400;font-size:15px;background:var(--input)}
.auth-msg{border-radius:var(--r);padding:10px 12px;margin:0 0 14px;text-align:left;font-size:14px}
.auth-msg.err{background:var(--red-l);color:var(--red-t);border:1px solid var(--red-b)}
.auth-msg.warn{background:var(--amber-l);color:var(--amber-t);border:1px solid var(--amber-b)}
.auth-msg pre{background:var(--panel);padding:6px 8px;border-radius:4px;white-space:pre-wrap;word-break:break-all}
.auth-lang{margin:18px 0 0;font-size:13px;color:var(--tx2)}
.auth-lang a{text-decoration:none}
.auth-foot{color:var(--tx3);font-size:12px;margin:8px 0 0}
/* --- struttura --- */
.app{display:flex;flex-direction:column;height:100vh;height:100dvh;overflow:hidden}
.top{display:flex;align-items:center;gap:12px;background:var(--top);color:#fff;padding:0 14px;height:50px;flex:none}
.top .brand{display:flex;align-items:center;gap:8px;font-weight:700;font-size:17px;white-space:nowrap;letter-spacing:.2px}
.top .tbtn{background:transparent;border:0;color:#fff;padding:6px;border-radius:6px;cursor:pointer;display:none}
.top .tbtn:hover{background:rgba(255,255,255,.14)}
.top .srch{flex:1;max-width:420px;margin-left:auto;position:relative}
.top .srch input{width:100%;border:0;border-radius:18px;padding:7px 12px 7px 34px;background:rgba(255,255,255,.17);color:#fff}
.top .srch input::placeholder{color:#d7e6f6}
.top .srch input:focus{background:var(--input);color:var(--tx);outline:none}
.top .srch .ic{position:absolute;left:10px;top:8px;width:17px;height:17px;color:#d7e6f6;pointer-events:none}
.top .srch input:focus+.ic{color:var(--tx2)}
.umenu>button{display:flex;align-items:center;gap:6px;background:transparent;border:0;color:#fff;padding:6px 8px;border-radius:6px;cursor:pointer}
.umenu>button:hover{background:rgba(255,255,255,.14)}
.toolbar{display:flex;flex-wrap:wrap;gap:4px 10px;align-items:center;background:var(--panel);border-bottom:1px solid var(--line);padding:6px 10px;flex:none}
.toolbar .grp{display:flex;gap:2px;padding-right:10px;border-right:1px solid var(--line)}
.toolbar .grp:last-child{border-right:0;padding-right:0}
.toolbar button{display:flex;flex-direction:column;align-items:center;gap:2px;background:transparent;border:1px solid transparent;border-radius:var(--r);padding:5px 8px;min-width:62px;cursor:pointer;font-size:12px;color:var(--tx)}
.toolbar button .ic{width:20px;height:20px;color:var(--link)}
.toolbar button[data-act=delete] .ic{color:var(--red)}
.toolbar button:hover:not(:disabled){background:var(--blue-l);border-color:var(--blue-b)}
.toolbar button:disabled{opacity:.38;cursor:default}
.toolbar button small{font-size:11px;color:var(--tx2)}
.main{display:flex;flex:1;min-height:0}
.side{width:260px;flex:none;background:var(--panel);border-right:1px solid var(--line);overflow:auto;padding:8px 4px}
.side h3{font-size:11px;text-transform:uppercase;letter-spacing:.6px;color:var(--tx3);margin:4px 8px 4px;font-weight:700}
.favs{list-style:none;margin:0 0 10px;padding:0}
.favs li{display:flex;align-items:center;gap:6px;padding:4px 6px 4px 8px;border-radius:5px;cursor:pointer}
.favs li:hover{background:var(--hover)}
.favs li.active{background:var(--sel);font-weight:600}
.favs li .ic{width:15px;height:15px;color:var(--amber)}
.favs li span{flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.favs li button{background:transparent;border:0;color:var(--tx3);cursor:pointer;padding:1px;border-radius:4px;visibility:hidden}
.favs li:hover button{visibility:visible}
.favs li button:hover{color:var(--red)}
.files{flex:1;display:flex;flex-direction:column;min-width:0;background:var(--panel)}
.pathbar{display:flex;align-items:center;gap:8px;padding:7px 10px;border-bottom:1px solid var(--line);background:var(--panel2);flex:none}
.pathbar .btn{padding:5px 8px}
.pathbar .btn .ic{width:17px;height:17px}
.crumbs{display:flex;flex-wrap:wrap;align-items:center;gap:2px;min-width:0;flex:1}
.crumbs a{color:var(--link);text-decoration:none;padding:3px 6px;border-radius:4px;display:inline-flex;align-items:center;gap:4px;max-width:260px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.crumbs a:hover{background:var(--blue-l)}
.crumbs a:last-child{color:var(--tx);font-weight:600}
.crumbs .sep{color:var(--tx3)}
.crumbs .ic{width:16px;height:16px}
.abspath{color:var(--tx2);font:12px ui-monospace,Menlo,Consolas,monospace;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:28%}
.filter{position:relative;width:170px;flex:none}
.filter input{width:100%;padding:5px 26px 5px 28px;border-radius:16px;font-size:13px}
.filter .ic{position:absolute;left:8px;top:7px;width:15px;height:15px;color:var(--tx3);pointer-events:none}
.filter button{position:absolute;right:4px;top:4px;background:transparent;border:0;color:var(--tx3);cursor:pointer;padding:2px;border-radius:50%;display:flex}
.filter button .ic{position:static;width:14px;height:14px}
.filter.on input{border-color:var(--sel-b);background:var(--blue-l)}
#btn-fav.on .ic{fill:var(--amber);stroke:var(--amber)}
.sortsel{padding:4px 6px;font-size:13px}
.listwrap{flex:1;overflow:auto;position:relative}
table.list{width:100%;border-collapse:collapse;table-layout:fixed}
.list thead th{position:sticky;top:0;background:var(--head);border-bottom:1px solid var(--line);text-align:left;font-weight:600;font-size:13px;color:var(--tx2);padding:8px 8px;user-select:none;z-index:1;white-space:nowrap}
.list thead th[data-k]{cursor:pointer;overflow:hidden;text-overflow:ellipsis}
.list thead th[data-k]:hover{color:var(--tx)}
.list thead th.sorted{color:var(--link)}
.list thead th.sorted::after{content:" ▲";font-size:10px}
.list thead th.sorted[data-dir=desc]::after{content:" ▼"}
.list td{padding:5px 8px;border-bottom:1px solid var(--line2);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;cursor:default}
.list tbody tr:hover td{background:var(--hover)}
.list tbody tr.sel td{background:var(--sel)}
.list tbody tr.dim td{color:var(--tx3)}
.list tr.empty td,.grid .empty{text-align:center;color:var(--tx2);padding:40px;cursor:default;background:transparent!important}
.c-chk{width:36px;text-align:center}
.c-size{width:105px;text-align:right}.list th.c-size{text-align:right}
.c-type{width:160px;color:var(--tx2)}
.c-date{width:150px;color:var(--tx2)}
.c-perm{width:80px}
.c-own{width:150px;color:var(--tx2)}
.perm{font-family:ui-monospace,Menlo,Consolas,monospace;background:var(--chip);border-radius:4px;padding:1px 6px;font-size:12.5px}
.nm{display:flex;align-items:center;gap:8px;min-width:0}
.nm .t{overflow:hidden;text-overflow:ellipsis}
.nm .lnk .ic{width:14px;height:14px;color:var(--tx2)}
.fic{position:relative;width:24px;height:24px;flex:none;display:inline-block}
.fic svg{width:24px;height:24px;display:block}
.fic i{position:absolute;left:1px;bottom:3px;font:700 6.5px/1 system-ui,sans-serif;color:#fff;font-style:normal;letter-spacing:-.2px;width:16px;text-align:center;overflow:hidden}
.k-image{--k:#2e9d5b}.k-pdf{--k:#d93b3b}.k-archive{--k:#a7701c}.k-audio{--k:#c2418d}.k-video{--k:#7b4fd6}.k-code{--k:#2f74c0}.k-text{--k:#6b7785}.k-doc{--k:#178a8a}.k-file{--k:#8a96a3}
/* --- vista a griglia --- */
.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(132px,1fr));gap:10px;padding:12px}
.grid .empty{grid-column:1/-1}
.card{position:relative;border:1px solid transparent;border-radius:8px;padding:8px 6px 6px;cursor:default;display:flex;flex-direction:column;align-items:center;gap:6px;user-select:none}
.card:hover{background:var(--hover)}
.card.sel{background:var(--sel);border-color:var(--sel-b)}
.card.dim{opacity:.55}
.card .th{width:100%;height:96px;display:flex;align-items:center;justify-content:center;border-radius:6px;overflow:hidden}
.card .th img{max-width:100%;max-height:100%;object-fit:contain;border-radius:4px;background:repeating-conic-gradient(var(--line2) 0 25%,transparent 0 50%) 0 0/14px 14px}
.card .th .fic{width:64px;height:64px}
.card .th .fic svg{width:64px;height:64px}
.card .th .fic i{font-size:15px;left:3px;bottom:9px;width:44px}
.card .cn{font-size:13px;text-align:center;line-height:1.25;max-width:100%;overflow:hidden;text-overflow:ellipsis;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;word-break:break-word}
.card .cm{font-size:11.5px;color:var(--tx2)}
.card input{position:absolute;top:6px;left:6px;width:16px;height:16px;opacity:0;cursor:pointer}
.card:hover input,.card.sel input{opacity:1}
.card.drop-target{background:var(--drop)!important;outline:2px solid var(--blue);outline-offset:-2px}
.status{display:flex;gap:16px;align-items:center;border-top:1px solid var(--line);background:var(--panel2);padding:5px 12px;font-size:12.5px;color:var(--tx2);flex:none;min-height:30px;flex-wrap:wrap}
.status .clip{color:var(--link)}
.status .disk{margin-left:auto;display:flex;align-items:center;gap:8px}
.status .disk .bar{width:90px}
.drop-ov{position:absolute;inset:8px;border:3px dashed var(--blue);border-radius:12px;background:color-mix(in srgb,var(--blue-l) 90%,transparent);display:flex;align-items:center;justify-content:center;flex-direction:column;gap:8px;font-size:18px;color:var(--link);font-weight:600;pointer-events:none;z-index:5}
.drop-ov .ic{width:44px;height:44px}
#rows tr.drop-target td{background:var(--drop)!important;box-shadow:inset 0 2px 0 var(--blue),inset 0 -2px 0 var(--blue)}
#rows tr.drop-target td:first-child{box-shadow:inset 2px 2px 0 var(--blue),inset 0 -2px 0 var(--blue)}
#rows tr.drop-target td:last-child{box-shadow:inset -2px 2px 0 var(--blue),inset 0 -2px 0 var(--blue)}
.tn.drop-target,.crumbs a.drop-target{background:var(--drop);outline:2px solid var(--blue);outline-offset:-2px}
.drag-ghost{position:fixed;top:-200px;left:-200px;background:var(--blue);color:#fff;padding:6px 12px;border-radius:14px;font-weight:600;font-size:13px;white-space:nowrap;max-width:320px;overflow:hidden;text-overflow:ellipsis}
/* --- albero --- */
.tree,.tree ul{list-style:none;margin:0;padding:0}
.tree ul{padding-left:14px;display:none}
.tree li.open>ul{display:block}
.tn{display:flex;align-items:center;gap:4px;padding:3px 6px;border-radius:5px;cursor:pointer;white-space:nowrap;user-select:none}
.tn:hover{background:var(--hover)}
.tn.active{background:var(--sel);font-weight:600}
.tw{width:18px;height:18px;display:inline-flex;align-items:center;justify-content:center;border-radius:4px;color:var(--tx3);flex:none}
.tw .ic{width:14px;height:14px;transition:transform .12s}
.tree li.open>.tn .tw .ic{transform:rotate(90deg)}
.tw.leaf{visibility:hidden}
.tf{width:18px;height:18px;flex:none}
.tl{overflow:hidden;text-overflow:ellipsis}
/* --- menu --- */
.menu{position:fixed;z-index:60;background:var(--panel);border:1px solid var(--line-d);border-radius:8px;box-shadow:var(--sh);padding:5px;min-width:220px;max-height:calc(100vh - 20px);overflow:auto}
.menu button{display:flex;align-items:center;gap:10px;width:100%;background:transparent;border:0;padding:7px 10px;border-radius:5px;cursor:pointer;text-align:left;color:var(--tx)}
.menu button:hover:not(:disabled){background:var(--blue-l)}
.menu button:disabled{opacity:.4;cursor:default}
.menu button .ic{color:var(--link)}
.menu button[data-act=delete]{color:var(--red)}.menu button[data-act=delete] .ic{color:var(--red)}
.menu kbd{margin-left:auto;font-size:11px;color:var(--tx3);padding-left:14px}
.menu hr{border:0;border-top:1px solid var(--line);margin:4px 2px}
/* --- finestre --- */
.modal-ov{position:fixed;inset:0;background:var(--overlay);z-index:80;display:flex;align-items:center;justify-content:center;padding:16px}
.modal{background:var(--panel);border-radius:10px;box-shadow:var(--sh);width:100%;max-width:460px;max-height:calc(100vh - 32px);display:flex;flex-direction:column;border:1px solid var(--line)}
.modal.mid{max-width:620px}.modal.wide{max-width:900px}.modal.big{max-width:1200px;height:calc(100vh - 32px)}
.modal.editor{max-width:none;width:100%;height:100%;max-height:none;border-radius:8px}
.modal-ov:has(.modal.editor){padding:10px}
.modal-h{display:flex;align-items:center;gap:10px;padding:13px 16px;border-bottom:1px solid var(--line)}
.modal-h h2{margin:0;font-size:16px;flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.modal-h .x{background:transparent;border:0;cursor:pointer;padding:4px;border-radius:5px;color:var(--tx2)}
.modal-h .x:hover{background:var(--hover)}
.modal-b{padding:16px;overflow:auto;flex:1;min-height:0}
.modal.editor .modal-b,.modal.big .modal-b{padding:0;display:flex;flex-direction:column}
.modal-f{display:flex;justify-content:flex-end;gap:8px;padding:12px 16px;border-top:1px solid var(--line);flex-wrap:wrap}
.fld{display:flex;flex-direction:column;gap:6px;font-weight:600;font-size:13px}
.fld .inp{font-weight:400;font-size:14px;width:100%}
.fld+.fld{margin-top:12px}
.errs{max-height:260px;overflow:auto;margin:8px 0 0;padding-left:20px;font-size:13px}
.errs li{margin:2px 0}
.opt{display:flex;align-items:center;gap:8px;flex-wrap:wrap;padding:9px 10px;border:1px solid var(--line);border-radius:var(--r);margin-top:8px;cursor:pointer}
.opt:has(input:checked){border-color:var(--sel-b);background:var(--blue-l)}
.opt small{color:var(--tx2);font-family:ui-monospace,Menlo,Consolas,monospace;word-break:break-all}
.opt .inp{flex:1;min-width:160px}
.chk{display:inline-flex;align-items:center;gap:7px;cursor:pointer;user-select:none}
.tbl-scroll{max-height:55vh;overflow:auto;border:1px solid var(--line);border-radius:var(--r)}
.tbl{width:100%;border-collapse:collapse;font-size:13px}
.tbl th,.tbl td{padding:6px 8px;border-bottom:1px solid var(--line2);text-align:left;vertical-align:middle}
.tbl th{background:var(--head);position:sticky;top:0;font-weight:600;color:var(--tx2)}
.tbl .r{text-align:right;white-space:nowrap}
.tbl tr.warn td{background:var(--amber-l)}
.tbl td.p{max-width:340px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-family:ui-monospace,Menlo,Consolas,monospace;font-size:12.5px}
.tbl tbody tr.click{cursor:pointer}.tbl tbody tr.click:hover td{background:var(--hover)}
.cf-all{display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin:12px 0;padding:10px;background:var(--head);border-radius:var(--r)}
.cf-all span{font-weight:600;margin-right:4px}
.cf-list{max-height:48vh;overflow:auto;border:1px solid var(--line);border-radius:var(--r)}
.cf-list select{border:1px solid var(--line-d);border-radius:5px;padding:3px 6px;background:var(--input)}
.props{width:100%;border-collapse:collapse}
.props th{text-align:left;color:var(--tx2);font-weight:600;padding:6px 12px 6px 0;vertical-align:top;white-space:nowrap;width:1%}
.props td{padding:6px 0;word-break:break-all}
.props .hash{display:flex;gap:6px;flex-wrap:wrap;align-items:center}
.props .hash code{font-size:12px;background:var(--chip);padding:2px 6px;border-radius:4px;word-break:break-all}
.pt{border-collapse:collapse;margin:8px 0 12px}
.pt th,.pt td{padding:6px 14px;text-align:center;border-bottom:1px solid var(--line2)}
.pt tbody th{text-align:left;font-weight:600}
.pt thead th{color:var(--tx2);font-weight:600;font-size:13px}
.pt input{width:18px;height:18px;cursor:pointer}
.prow{display:flex;align-items:center;gap:14px;flex-wrap:wrap;margin:8px 0}
.prow label{display:flex;align-items:center;gap:8px}
.num{width:80px;font-family:ui-monospace,Menlo,Consolas,monospace;font-size:16px;text-align:center}
.pstr{font-family:ui-monospace,Menlo,Consolas,monospace;color:var(--tx2);font-size:15px}
.presets{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:12px}
.badge{font-size:12px;padding:2px 8px;border-radius:10px;background:var(--chip);color:var(--tx2)}
.badge.warn{background:var(--amber-l);color:var(--amber-t)}
.sp{flex:1}
.set-grid{display:grid;grid-template-columns:auto 1fr;gap:12px 16px;align-items:center}
.set-grid>label{font-weight:600;font-size:13px}
.set-grid .seg{display:inline-flex;border:1px solid var(--line-d);border-radius:var(--r);overflow:hidden;flex-wrap:wrap}
.set-grid .seg label{padding:6px 12px;cursor:pointer;border-right:1px solid var(--line-d);font-size:13px;background:var(--input)}
.set-grid .seg label:last-child{border-right:0}
.set-grid .seg input{display:none}
.set-grid .seg label:has(input:checked){background:var(--blue);color:#fff}
.set-grid h4{grid-column:1/-1;margin:8px 0 0;font-size:12px;text-transform:uppercase;letter-spacing:.6px;color:var(--tx3)}
/* --- editor --- */
.ed-bar{display:flex;align-items:center;gap:8px;flex-wrap:wrap;padding:8px 12px;border-bottom:1px solid var(--line);background:var(--panel2)}
.ed-info{font:12.5px ui-monospace,Menlo,Consolas,monospace;color:var(--tx2);word-break:break-all}
.ed-state{color:var(--amber);font-weight:600;font-size:13px}
.ed-area{flex:1;min-height:0;position:relative}
.ed-status{padding:3px 12px;font-size:12px;color:var(--tx2);border-top:1px solid var(--line);background:var(--panel2);min-height:22px}
.ed-area.plain{display:flex}
.ed-area.plain .gut{width:56px;flex:none;overflow:hidden;text-align:right;padding:8px 8px 8px 0;background:var(--head);color:var(--tx3);border-right:1px solid var(--line);font:13px/1.5 ui-monospace,Menlo,Consolas,monospace;white-space:pre}
.ed-area.plain textarea{flex:1;border:0;resize:none;padding:8px 10px;font:13px/1.5 ui-monospace,Menlo,Consolas,monospace;outline:none;tab-size:4;background:var(--panel)}
/* --- anteprime --- */
.pv-frame{border:0;width:100%;flex:1;background:#fff}
.pv-text{margin:0;padding:14px;overflow:auto;flex:1;font-size:13px;white-space:pre;background:var(--panel2)}
.pv-media{margin:auto;max-width:100%;max-height:100%}
.iv{display:flex;flex-direction:column;flex:1;min-height:0;background:#1e252d}
.iv-bar{display:flex;align-items:center;gap:6px;flex-wrap:wrap;padding:8px 10px;background:var(--panel);border-bottom:1px solid var(--line)}
.iv-name{font-weight:600;padding:0 6px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;max-width:40%}
.iv-pct{min-width:62px;text-align:center;font-size:13px;color:var(--tx2)}
.iv-stage{flex:1;overflow:auto;display:flex;min-height:0;padding:10px;background:repeating-conic-gradient(var(--checker1) 0 25%,var(--checker2) 0 50%) 0 0/20px 20px}
.iv-stage img{margin:auto;display:block;cursor:zoom-in}
.iv-stage img.fit{max-width:100%;max-height:100%;object-fit:contain}
.iv-stage img:not(.fit){cursor:zoom-out}
/* --- avvisi, attesa, upload --- */
#toasts{position:fixed;right:16px;bottom:16px;display:flex;flex-direction:column;gap:8px;z-index:120;max-width:min(440px,calc(100vw - 32px))}
.toast{display:flex;align-items:center;gap:10px;background:var(--toast);color:#fff;padding:10px 12px 10px 14px;border-radius:8px;box-shadow:var(--sh);font-size:14px;border-left:5px solid var(--green);animation:tin .18s ease-out}
.toast.err{border-left-color:#ff6b6b}.toast.warn{border-left-color:#f5b041}
.toast span{flex:1}
.toast .tx{background:transparent;border:0;color:#aab6c3;cursor:pointer;padding:2px}
.toast .btn{background:#fff;color:#1f2b37}
@keyframes tin{from{transform:translateY(8px);opacity:0}}
#busy{position:fixed;inset:0;z-index:110;background:var(--busy);display:flex;align-items:center;justify-content:center}
#busy .bx{background:var(--panel);border-radius:10px;box-shadow:var(--sh);padding:16px 22px;display:flex;align-items:center;gap:12px;font-weight:600}
.spin{width:22px;height:22px;border:3px solid var(--blue-b);border-top-color:var(--blue);border-radius:50%;animation:sp .8s linear infinite}
@keyframes sp{to{transform:rotate(360deg)}}
#upanel{position:fixed;right:16px;bottom:16px;width:min(420px,calc(100vw - 32px));background:var(--panel);border:1px solid var(--line-d);border-radius:10px;box-shadow:var(--sh);z-index:70;display:flex;flex-direction:column;max-height:60vh}
#upanel .uh{display:flex;align-items:center;gap:10px;padding:10px 12px;border-bottom:1px solid var(--line)}
#upanel .uh b{flex:1;font-size:14px}
#upanel .ul{overflow:auto;padding:4px 12px 10px}
.bar{height:6px;background:var(--chip);border-radius:3px;overflow:hidden}
.bar i{display:block;height:100%;width:0;background:var(--blue);transition:width .15s}
.bar.ok i{background:var(--green)}.bar.err i{background:var(--red)}.bar.hot i{background:var(--amber)}
#upanel .tot{padding:8px 12px 0}
.urow{padding:6px 0;border-bottom:1px solid var(--line2);font-size:13px}
.urow .un{display:flex;gap:8px;margin-bottom:4px}
.urow .un span:first-child{flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.urow .us{color:var(--tx2);white-space:nowrap}
.urow.err .us{color:var(--red);white-space:normal}
.pick{border:1px solid var(--line);border-radius:var(--r);padding:6px;max-height:50vh;overflow:auto;margin-top:10px}
.pick-cur{font-size:13px;color:var(--tx2);word-break:break-all}
.pick-cur b{color:var(--tx);font-family:ui-monospace,Menlo,Consolas,monospace}
.srch-form{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
.srch-form .inp{flex:1;min-width:200px}
.srch-opts{display:flex;gap:16px;flex-wrap:wrap;margin:10px 0}
.srch-res{margin-top:12px}
/* --- schermi piccoli --- */
@media (max-width:1250px){
  .toolbar button{min-width:0;padding:7px}
  .toolbar button span{display:none}
}
@media (max-width:1000px){
  .c-own,.c-type{display:none}
  .abspath{display:none}
}
@media (max-width:760px){
  .top .tbtn{display:inline-flex}
  .top .brand span{display:none}
  .umenu>button span{display:none}
  .side{position:fixed;top:50px;bottom:0;left:0;z-index:50;box-shadow:var(--sh);transform:translateX(-105%);transition:transform .18s;width:min(300px,85vw)}
  body.tree-open .side{transform:none}
  .c-perm,.c-date{display:none}
  .c-size{width:92px}
  .toolbar .grp{border-right:0;padding-right:0}
  .filter{width:110px}
  .pathbar{flex-wrap:wrap}
  .status .disk{margin-left:0}
  .modal-ov{padding:6px}.modal.big,.modal.editor{height:calc(100vh - 12px)}
  .set-grid{grid-template-columns:1fr}
}
</style>
<?php
}

/* ------------------------------------------------------------------- app -- */

function fm_icons(): void
{
?>
<svg width="0" height="0" style="position:absolute" aria-hidden="true"><defs>
<symbol id="i-x" viewBox="0 0 24 24"><path d="M18 6 6 18M6 6l12 12"/></symbol>
<symbol id="i-chev" viewBox="0 0 24 24"><path d="m9 6 6 6-6 6"/></symbol>
<symbol id="i-chev-l" viewBox="0 0 24 24"><path d="m15 6-6 6 6 6"/></symbol>
<symbol id="i-chev-d" viewBox="0 0 24 24"><path d="m6 9 6 6 6-6"/></symbol>
<symbol id="i-home" viewBox="0 0 24 24"><path d="M3 11l9-7 9 7v9a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z"/></symbol>
<symbol id="i-up" viewBox="0 0 24 24"><path d="M12 19V5M5 12l7-7 7 7"/></symbol>
<symbol id="i-refresh" viewBox="0 0 24 24"><path d="M21 12a9 9 0 1 1-2.6-6.4M21 4v5h-5"/></symbol>
<symbol id="i-search" viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></symbol>
<symbol id="i-newfile" viewBox="0 0 24 24"><path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"/><path d="M14 3v6h6M12 12v6M9 15h6"/></symbol>
<symbol id="i-newdir" viewBox="0 0 24 24"><path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><path d="M12 10v6M9 13h6"/></symbol>
<symbol id="i-folder" viewBox="0 0 24 24"><path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/></symbol>
<symbol id="i-upload" viewBox="0 0 24 24"><path d="M12 15V3M7 8l5-5 5 5M4 15v4a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-4"/></symbol>
<symbol id="i-download" viewBox="0 0 24 24"><path d="M12 3v12M7 10l5 5 5-5M4 15v4a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-4"/></symbol>
<symbol id="i-copy" viewBox="0 0 24 24"><rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15H4a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1h10a1 1 0 0 1 1 1v1"/></symbol>
<symbol id="i-cut" viewBox="0 0 24 24"><circle cx="6" cy="6" r="3"/><circle cx="6" cy="18" r="3"/><path d="M20 4 8.1 15.9M14.5 14.5 20 20M8.1 8.1 12 12"/></symbol>
<symbol id="i-paste" viewBox="0 0 24 24"><path d="M9 3h6v4H9z"/><path d="M9 5H6a1 1 0 0 0-1 1v14a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V6a1 1 0 0 0-1-1h-3"/></symbol>
<symbol id="i-rename" viewBox="0 0 24 24"><path d="M4 7V5h16v2M9 19h6M12 5v14"/></symbol>
<symbol id="i-edit" viewBox="0 0 24 24"><path d="M4 20h4L19 9l-4-4L4 16z"/><path d="m14 6 4 4"/></symbol>
<symbol id="i-eye" viewBox="0 0 24 24"><path d="M2 12s4-7 10-7 10 7 10 7-4 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></symbol>
<symbol id="i-zip" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="4" rx="1"/><path d="M5 8v11a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V8M10 12h4"/></symbol>
<symbol id="i-unzip" viewBox="0 0 24 24"><path d="M3 8l2-4h14l2 4M3 8v11a1 1 0 0 0 1 1h16a1 1 0 0 0 1-1V8z"/><path d="M12 11v6M9 14l3 3 3-3"/></symbol>
<symbol id="i-lock" viewBox="0 0 24 24"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></symbol>
<symbol id="i-info" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 11v6M12 7.5v.5"/></symbol>
<symbol id="i-trash" viewBox="0 0 24 24"><path d="M4 7h16M10 11v6M14 11v6M6 7l1 13a1 1 0 0 0 1 1h8a1 1 0 0 0 1-1l1-13M9 7V4h6v3"/></symbol>
<symbol id="i-checks" viewBox="0 0 24 24"><path d="m2 12 4 4 8-8M10 16l1 1 9-9"/></symbol>
<symbol id="i-menu" viewBox="0 0 24 24"><path d="M4 6h16M4 12h16M4 18h16"/></symbol>
<symbol id="i-user" viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></symbol>
<symbol id="i-logout" viewBox="0 0 24 24"><path d="M15 4h4a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1h-4M10 17l5-5-5-5M15 12H3"/></symbol>
<symbol id="i-key" viewBox="0 0 24 24"><circle cx="8" cy="15" r="4"/><path d="m11 12 9-9M17 6l3 3"/></symbol>
<symbol id="i-save" viewBox="0 0 24 24"><path d="M5 3h11l5 5v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z"/><path d="M7 3v5h8V3M7 21v-7h10v7"/></symbol>
<symbol id="i-link" viewBox="0 0 24 24"><path d="M10 14a4 4 0 0 0 6 0l3-3a4 4 0 0 0-6-6l-1 1M14 10a4 4 0 0 0-6 0l-3 3a4 4 0 0 0 6 6l1-1"/></symbol>
<symbol id="i-move" viewBox="0 0 24 24"><path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><path d="M9 13h6M13 10.5l2.5 2.5-2.5 2.5"/></symbol>
<symbol id="i-open" viewBox="0 0 24 24"><path d="M14 4h6v6M20 4l-9 9M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5"/></symbol>
<symbol id="i-star" viewBox="0 0 24 24"><path d="m12 3 2.8 5.7 6.2.9-4.5 4.4 1.1 6.2L12 17.3 6.4 20.2l1.1-6.2L3 9.6l6.2-.9z"/></symbol>
<symbol id="i-grid" viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></symbol>
<symbol id="i-list" viewBox="0 0 24 24"><path d="M8 6h13M8 12h13M8 18h13M3.5 6h.01M3.5 12h.01M3.5 18h.01"/></symbol>
<symbol id="i-gear" viewBox="0 0 24 24"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/></symbol>
<symbol id="i-dup" viewBox="0 0 24 24"><rect x="8" y="8" width="13" height="13" rx="2"/><path d="M4 16V5a1 1 0 0 1 1-1h11M14.5 11.5v6M11.5 14.5h6"/></symbol>
<symbol id="i-path" viewBox="0 0 24 24"><path d="M9 3h6v4H9z"/><path d="M9 5H6a1 1 0 0 0-1 1v14a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V6a1 1 0 0 0-1-1h-3M9 12h6M9 16h4"/></symbol>
<symbol id="i-filter" viewBox="0 0 24 24"><path d="M3 5h18l-7 8v6l-4 2v-8z"/></symbol>
<symbol id="t-folder" viewBox="0 0 24 24"><path fill="#e3a13a" d="M2 6a2 2 0 0 1 2-2h5l2 2h9a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2z"/><path fill="#f6c45e" d="M2 9h20v9a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2z"/></symbol>
<symbol id="t-page" viewBox="0 0 24 24"><path fill="#fff" stroke="#9aa5b1" stroke-width="1" d="M5.5 1.5h9l5 5v15a1 1 0 0 1-1 1h-13a1 1 0 0 1-1-1v-19a1 1 0 0 1 1-1z"/><path fill="#dfe4ea" stroke="#9aa5b1" stroke-width="1" stroke-linejoin="round" d="M14.5 1.5v5h5"/><rect x="1" y="12" width="17" height="8" rx="1.5" style="fill:var(--k,#8a96a3)"/></symbol>
</defs></svg>
<?php
}

function fm_app(string $user): void
{
    fm_security_headers();
    header('Content-Type: text/html; charset=utf-8');
    $roots = [];
    foreach (FM::$roots as $label => $abs) $roots[] = ['label' => $label, 'abs' => $abs];
    $prefs = fm_user_prefs($user);
    $boot = [
        'token' => $_SESSION['csrf'],
        'user' => $user,
        'readonly' => !empty(FM::$cfg['users'][$user]['readonly']),
        'roots' => $roots,
        'multi' => fm_multi(),
        'ace' => FM_ACE_URL,
        'proc' => fm_proc_user(),
        'version' => FM_VERSION,
        'lang' => FM::$lang,
        'prefs' => $prefs,
        'serverTz' => date_default_timezone_get(),
    ];
    $json = json_encode($boot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    $b = fn(string $act, string $icon, string $label, string $title = '') =>
        '<button data-act="' . $act . '" title="' . h(tr($title ?: $label)) . '"><svg class="ic"><use href="#i-' . $icon . '"/></svg><span>' . h(tr($label)) . '</span></button>';
?><!DOCTYPE html>
<html lang="<?= FM::$lang ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Filox File Manager</title>
<link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'%3E%3Cpath fill='%23e3a13a' d='M2 6a2 2 0 0 1 2-2h5l2 2h9a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2z'/%3E%3C/svg%3E">
<?= fm_theme_script($prefs['theme']) ?>
<?php fm_css(); ?>
</head>
<body>
<?php fm_icons(); ?>
<div class="app">
  <header class="top">
    <button class="tbtn" id="btn-tree" title="<?= h(tr('Mostra/nascondi cartelle')) ?>"><svg class="ic"><use href="#i-menu"/></svg></button>
    <div class="brand"><svg width="24" height="24"><use href="#t-folder"/></svg><span>Filox</span></div>
    <div class="srch"><input id="q" type="search" placeholder="<?= h(tr('Cerca file e cartelle…')) ?>" autocomplete="off"><svg class="ic"><use href="#i-search"/></svg></div>
    <div class="umenu"><button id="btn-user" title="<?= h(tr('Account')) ?>"><svg class="ic"><use href="#i-user"/></svg><span><?= h($user) ?></span><svg class="ic"><use href="#i-chev-d"/></svg></button></div>
  </header>
  <nav class="toolbar" id="toolbar">
    <div class="grp"><?= $b('newfile', 'newfile', 'Nuovo file') . $b('newdir', 'newdir', 'Nuova cartella') . $b('upload', 'upload', 'Carica', 'Carica file o cartelle') . $b('download', 'download', 'Scarica') ?></div>
    <div class="grp"><?= $b('copy', 'copy', 'Copia', 'Copia (Ctrl+C)') . $b('cut', 'cut', 'Taglia', 'Taglia (Ctrl+X)') ?>
      <button data-act="paste" title="<?= h(tr('Incolla (Ctrl+V)')) ?>"><svg class="ic"><use href="#i-paste"/></svg><span><?= h(tr('Incolla')) ?> <small id="paste-n"></small></span></button>
      <?= $b('moveto', 'move', 'Sposta', 'Sposta in un\'altra cartella') . $b('rename', 'rename', 'Rinomina', 'Rinomina (F2)') ?></div>
    <div class="grp"><?= $b('edit', 'edit', 'Modifica', 'Modifica nell\'editor') . $b('view', 'eye', 'Anteprima') ?></div>
    <div class="grp"><?= $b('zip', 'zip', 'Comprimi', 'Comprimi in ZIP') . $b('unzip', 'unzip', 'Estrai', 'Estrai archivio ZIP') ?></div>
    <div class="grp"><?= $b('perms', 'lock', 'Permessi') . $b('props', 'info', 'Proprietà') . $b('delete', 'trash', 'Elimina', 'Elimina (Canc)') ?></div>
  </nav>
  <div class="main">
    <aside class="side" id="side">
      <div id="fav-box" hidden><h3><?= h(tr('Preferiti')) ?></h3><ul class="favs" id="favs"></ul></div>
      <ul class="tree" id="tree"></ul>
    </aside>
    <section class="files">
      <div class="pathbar">
        <button class="btn" id="btn-up" title="<?= h(tr('Cartella superiore (Backspace)')) ?>"><svg class="ic"><use href="#i-up"/></svg></button>
        <div class="crumbs" id="crumbs"></div>
        <span class="abspath" id="abspath"></span>
        <div class="filter" id="filter-box"><svg class="ic"><use href="#i-filter"/></svg><input id="filter" class="inp" type="text" placeholder="<?= h(tr('Filtra…')) ?>" title="<?= h(tr('Filtra l\'elenco')) ?>" autocomplete="off" spellcheck="false"><button id="filter-x" hidden><svg class="ic"><use href="#i-x"/></svg></button></div>
        <select id="sortsel" class="inp sortsel" title="<?= h(tr('Ordina per')) ?>" hidden></select>
        <button class="btn" id="btn-fav" title="<?= h(tr('Aggiungi/togli dai preferiti')) ?>"><svg class="ic"><use href="#i-star"/></svg></button>
        <button class="btn" id="btn-view" title="<?= h(tr('Vista a elenco o a griglia')) ?>"><svg class="ic"><use href="#i-grid"/></svg></button>
        <button class="btn" id="btn-refresh" title="<?= h(tr('Aggiorna (F5)')) ?>"><svg class="ic"><use href="#i-refresh"/></svg></button>
      </div>
      <div class="listwrap" id="listwrap">
        <table class="list" id="list">
          <thead><tr>
            <th class="c-chk"><input type="checkbox" id="chk-all" title="<?= h(tr('Seleziona tutto')) ?>"></th>
            <th class="c-name" data-k="name"><?= h(tr('Nome')) ?></th>
            <th class="c-size" data-k="size"><?= h(tr('Dimensione')) ?></th>
            <th class="c-type" data-k="type"><?= h(tr('Tipo')) ?></th>
            <th class="c-date" data-k="mtime"><?= h(tr('Ultima modifica')) ?></th>
            <th class="c-perm" data-k="perms"><?= h(tr('Permessi')) ?></th>
            <th class="c-own" data-k="owner"><?= h(tr('Proprietario')) ?></th>
          </tr></thead>
          <tbody id="rows"></tbody>
        </table>
        <div class="grid" id="grid" hidden></div>
        <div class="drop-ov" id="drop" hidden><svg class="ic"><use href="#i-upload"/></svg><?= h(tr('Rilascia qui per caricare')) ?></div>
      </div>
      <div class="status"><span id="st-count"></span><span id="st-sel"></span><span class="clip" id="st-clip"></span><span class="disk" id="st-disk"></span></div>
    </section>
  </div>
</div>
<div class="menu" id="ctx" hidden></div>
<div id="toasts"></div>
<div id="busy" hidden><div class="bx"><div class="spin"></div><span id="busy-t"><?= h(tr('Operazione in corso…')) ?></span></div></div>
<div id="upanel" hidden><div class="uh"><b id="up-title"><?= h(tr('Caricamento')) ?></b><button class="btn small" id="up-btn"><?= h(tr('Annulla')) ?></button></div><div class="tot"><div class="bar"><i id="up-bar"></i></div></div><div class="ul" id="up-list"></div></div>
<input type="file" id="up-files" multiple hidden>
<input type="file" id="up-folder" multiple webkitdirectory hidden>
<script>window.FM_BOOT = <?= $json ?>;</script>
<?php fm_js(); ?>
</body>
</html>
<?php
}

function fm_js(): void
{
?>
<script>
(() => {
'use strict';
const B = window.FM_BOOT;
const P = B.prefs;
const EN = {"Cartelle":"Folders","Cartelle autorizzate":"Authorized folders","Cartella autorizzata":"Authorized folder","Cartella":"Folder","Collegamento interrotto":"Broken link","File {0}":"{0} file","File":"File","Copia negli appunti non riuscita":"Copy to clipboard failed","Connessione al server non riuscita":"Connection to the server failed","Risposta non valida dal server (HTTP {0})":"Invalid response from the server (HTTP {0})","Errore sconosciuto":"Unknown error","Sessione scaduta. Copia il testo non salvato prima di accedere di nuovo.":"Session expired. Copy any unsaved text before signing in again.","La sessione è scaduta per inattività.":"The session expired due to inactivity.","Accedi":"Sign in","Chiudi":"Close","Conferma":"Confirm","Annulla":"Cancel","Il nome non può contenere il carattere /":"The name cannot contain the / character","Operazione completata con errori":"Operation completed with errors","Problemi riscontrati ({0}):":"Problems found ({0}):","Nessuna cartella autorizzata disponibile":"No authorized folder available","Nessun elemento corrisponde al filtro.":"No item matches the filter.","Questa cartella è vuota. Trascina qui dei file per caricarli.":"This folder is empty. Drag files here to upload them.","Collegamento interrotto: {0}":"Broken link: {0}","Collegamento fuori dalle cartelle autorizzate: {0}":"Link outside the authorized folders: {0}","Collegamento a {0}":"Link to {0}","filtrati su {0}":"filtered out of {0}","Selezionati: {0}":"Selected: {0}","Spazio libero: {0} di {1}":"Free space: {0} of {1}","Spazio occupato: {0}%":"Space used: {0}%","Percorso completo: {0}":"Full path: {0}","La cartella contiene troppi elementi: vengono mostrati solo i primi 20.000.":"The folder contains too many items: only the first 20,000 are shown.","Togli dai preferiti":"Remove from favorites","Aggiunta ai preferiti: {0}":"Added to favorites: {0}","Tolta dai preferiti: {0}":"Removed from favorites: {0}","Apri":"Open","Invio":"Enter","Modifica":"Edit","Anteprima":"Preview","Mostra contenuto":"Show contents","Estrai…":"Extract…","Scarica come ZIP":"Download as ZIP","Scarica":"Download","Copia":"Copy","Taglia":"Cut","Incolla qui":"Paste here","Copia in…":"Copy to…","Sposta in…":"Move to…","Rinomina":"Rename","Duplica…":"Duplicate…","Aggiungi ai preferiti":"Add to favorites","Copia percorso":"Copy path","Comprimi in ZIP…":"Compress to ZIP…","Permessi…":"Permissions…","Proprietà":"Properties","Elimina":"Delete","Canc":"Del","Nuovo file":"New file","Nuova cartella":"New folder","Carica file…":"Upload files…","Carica cartella…":"Upload folder…","Seleziona tutto":"Select all","Aggiorna":"Refresh","Collegamento interrotto: la destinazione non esiste":"Broken link: the target does not exist","Il collegamento porta fuori dalle cartelle autorizzate":"The link leads outside the authorized folders","Preparazione dello ZIP da scaricare…":"Preparing the ZIP to download…","Alcuni elementi non sono stati inclusi nello ZIP.":"Some items were not included in the ZIP.","Collegamenti simbolici esclusi dallo ZIP: {0}":"Symbolic links excluded from the ZIP: {0}","Destinazione:":"Destination:","Scegli una cartella":"Choose a folder","Sovrascrivi":"Overwrite","Salta":"Skip","Sovrascrivi tutti":"Overwrite all","Salta tutti":"Skip all","Rinomina tutti":"Rename all","file":"file","cartella":"folder","collegamento":"link","Per tutti:":"For all:","Elemento":"Item","Esistente":"Existing","Nuovo":"New","Scelta":"Choice","Sono mostrati i primi {0} su {1}. Per gli altri:":"Showing the first {0} of {1}. For the others:","Le righe evidenziate sostituiscono una cartella con un file o viceversa: con «Sovrascrivi» l'elemento esistente viene eliminato.":"Highlighted rows replace a folder with a file or vice versa: with “Overwrite” the existing item is deleted.","Annulla tutto":"Cancel all","Procedi":"Proceed","Elementi già presenti nella destinazione":"Items already in the destination","Nella cartella {0} esistono già {1} elementi con lo stesso nome. Le cartelle sovrascritte vengono unite: i file con lo stesso nome vengono sostituiti, gli altri restano.":"The folder {0} already contains {1} items with the same name. Overwritten folders are merged: files with the same name are replaced, the others are kept.","Copia in corso…":"Copying…","Spostamento in corso…":"Moving…","saltati: {0}":"skipped: {0}","collegamenti simbolici non copiati: {0}":"symbolic links not copied: {0}","Dove vuoi estrarre {0}?":"Where do you want to extract {0}?","Nella cartella corrente":"In the current folder","In una cartella con questo nome:":"In a folder with this name:","In un'altra cartella:":"In another folder:","Scegli…":"Choose…","Se esistono già file con lo stesso nome potrai scegliere se sovrascriverli, saltarli o annullare. Non vengono mai create copie con numeri.":"If files with the same name already exist, you can choose to overwrite them, skip them or cancel. Numbered copies are never created.","Cartella di destinazione":"Destination folder","Scegli questa cartella":"Choose this folder","Estrai archivio ZIP":"Extract ZIP archive","Continua":"Continue","Scrivi un nome di cartella valido":"Enter a valid folder name","Analisi dell'archivio…":"Analyzing the archive…","Elementi già esistenti":"Items already existing","L'archivio contiene {0} file ({1}). {2} esistono già nella destinazione. Le cartelle già presenti vengono unite.":"The archive contains {0} files ({1}). {2} already exist in the destination. Existing folders are merged.","Estrazione annullata":"Extraction cancelled","Estrazione in corso…":"Extracting…","{0} file nuovi":"{0} new files","{0} sovrascritti":"{0} overwritten","{0} saltati":"{0} skipped","{0} cartelle create":"{0} folders created","Estrazione completata: {0}.":"Extraction completed: {0}.","Collegamenti simbolici ignorati per sicurezza: {0}.":"Symbolic links ignored for security: {0}.","Lettura dell'archivio…":"Reading the archive…","Contenuto di {0}":"Contents of {0}","{0} elementi (mostrati i primi {1})":"{0} items (showing the first {1})","Nome":"Name","Dimensione":"Size","Data":"Date","archivio":"archive","Comprimi in ZIP":"Compress to ZIP","Nome dell'archivio da creare":"Name of the archive to create","Comprimi":"Compress","Compressione in corso…":"Compressing…","Archivio già esistente":"Archive already exists","{0} esiste già in questa cartella. Vuoi sostituirlo?":"{0} already exists in this folder. Do you want to replace it?","Sostituisci":"Replace","Archivio {0} creato ({1} file)":"Archive {0} created ({1} files)","collegamenti simbolici esclusi: {0}":"symbolic links excluded: {0}"," - copia":" - copy","Duplica":"Duplicate","Nome della copia":"Name of the copy","Creata la copia {0}":"Copy {0} created","{0} — proprietario {1}, gruppo {2}":"{0} — owner {1}, group {2}","{0} elementi selezionati":"{0} items selected","Lettura":"Read","Scrittura":"Write","Esecuzione":"Execute","Proprietario":"Owner","Gruppo":"Group","Altri":"Others","Valore numerico":"Numeric value","Applica anche a tutto il contenuto delle cartelle":"Also apply to all the contents of the folders","Per le cartelle, «Esecuzione» significa poterle aprire. Valori tipici: 644 per i file, 755 per le cartelle. Proprietario e gruppo possono essere cambiati solo da root.":"For folders, “Execute” means being able to open them. Typical values: 644 for files, 755 for folders. Owner and group can only be changed by root.","Permessi":"Permissions","Applica":"Apply","Valori dei permessi non validi (es. 755 e 644)":"Invalid permission values (e.g. 755 and 644)","Valore numerico non valido (es. 644 o 755)":"Invalid numeric value (e.g. 644 or 755)","Modifica dei permessi…":"Changing permissions…","Permessi aggiornati: {0} elementi":"Permissions updated: {0} items","Percorso":"Path","Tipo":"Type","Collegamento a":"Link to","(interrotto)":"(broken)","(fuori dalle cartelle autorizzate)":"(outside the authorized folders)","Calcola":"Calculate","Ultima modifica":"Last modified","Ultimo accesso":"Last accessed","Scrivibile":"Writable","Sì":"Yes","No (il server lavora come utente «{0}»)":"No (the server runs as user “{0}”)","Checksum":"Checksum","Percorso copiato negli appunti":"Path copied to the clipboard","calcolo…":"calculating…","{0} — {1} file, {2} cartelle":"{0} — {1} files, {2} folders","(calcolo parziale: cartella molto grande)":"(partial result: very large folder)","Checksum copiato negli appunti":"Checksum copied to the clipboard","Nome, parte del nome o es. *.php":"Name, part of the name or e.g. *.php","Cerca":"Search","Anche nelle sottocartelle":"Include subfolders","Cerca anche dentro i file di testo":"Also search inside text files","Mostra":"Show","file e cartelle":"files and folders","solo file":"files only","solo cartelle":"folders only","Cerca in:":"Search in:","Ricerca in corso…":"Searching…","Nessun risultato.":"No results.","(ricerca interrotta: troppi risultati o cartelle troppo grandi, restringi la ricerca)":"(search stopped: too many results or folders too large, narrow the search)","Clicca un risultato per aprirne la cartella.":"Click a result to open its folder.","Modificato":"Modified","Password attuale":"Current password","Nuova password (almeno 8 caratteri)":"New password (at least 8 characters)","Ripeti la nuova password":"Repeat the new password","Cambia password":"Change password","Salva":"Save","La nuova password deve avere almeno 8 caratteri":"The new password must be at least 8 characters long","Le due password non coincidono":"The two passwords do not match","Password cambiata":"Password changed","Aspetto":"Appearance","Lingua":"Language","Automatica":"Automatic","Tema":"Theme","Automatico":"Automatic","Chiaro":"Light","Scuro":"Dark","Vista":"View","Elenco":"List","Griglia":"Grid","File nascosti":"Hidden files","Mostra i file che iniziano con il punto (es. .htaccess)":"Show files starting with a dot (e.g. .htaccess)","Data e ora":"Date and time","Fuso orario":"Time zone","Del browser ({0})":"Browser time zone ({0})","Formato ora":"Time format","24 ore":"24-hour","12 ore (AM/PM)":"12-hour (AM/PM)","Editor":"Editor","Dimensione del testo":"Text size","A capo automatico":"Word wrap","Attivo all'apertura dei file":"On when opening files","Le impostazioni valgono per il tuo utente su qualsiasi computer. Il fuso orario del server è {0}.":"Settings apply to your user on any computer. The server time zone is {0}.","Esempio: {0}":"Example: {0}","Impostazioni":"Settings","Impostazioni salvate":"Settings saved","Apertura del file…":"Opening the file…","Impossibile aprire nell'editor":"Cannot open in the editor","Vuoi scaricare il file?":"Do you want to download the file?","Caricamento dell'editor…":"Loading the editor…","Sola lettura":"Read-only","Il browser non ha potuto scaricare l'editor avanzato da internet":"The browser could not download the advanced editor from the internet","Editor semplice":"Basic editor","Vai alla riga":"Go to line","Modifiche non salvate":"Unsaved changes","File modificato da qualcun altro":"File modified by someone else","Dopo che lo hai aperto, il file è stato modificato da un altro programma o utente.":"After you opened it, the file was modified by another program or user.","Vuoi sovrascriverlo con la tua versione?":"Do you want to overwrite it with your version?","File salvato":"File saved","Riga {0}, colonna {1}":"Line {0}, column {1}","Ctrl+S per salvare":"Ctrl+S to save","Il file {0} contiene modifiche non salvate.":"The file {0} has unsaved changes.","Chiudi senza salvare":"Close without saving","Salva e chiudi":"Save and close","Cerca nel testo":"Find in text","Testo da cercare":"Text to find","Testo non trovato":"Text not found","Numero di riga":"Line number","Vai":"Go","Caricamento…":"Loading…","… (anteprima troncata)":"… (preview truncated)","Impossibile caricare l'anteprima.":"Cannot load the preview.","Precedente (←)":"Previous (←)","Successiva (→)":"Next (→)","Riduci":"Zoom out","Ingrandisci":"Zoom in","Adatta":"Fit","{0}  ({1} di {2})":"{0}  ({1} of {2})","errore":"error","Anteprima immagine":"Image preview","Attendi la fine del caricamento in corso":"Wait for the current upload to finish","Non puoi caricare file in questa cartella":"You cannot upload files to this folder","Controllo dei file…":"Checking the files…","Alcuni file non verranno caricati":"Some files will not be uploaded","File già presenti":"Files already present","{0} file esistono già in {1}. Scegli se sostituirli, caricarli con un nome nuovo (es. «foto (1).jpg») o saltarli.":"{0} files already exist in {1}. Choose whether to replace them, upload them with a new name (e.g. “photo (1).jpg”) or skip them.","Caricamento annullato":"Upload cancelled","Nessun file da caricare":"No files to upload","Blocco troppo grande per il server web (limite di upload)":"Chunk too large for the web server (upload limit)","Errore":"Error","Errore di rete":"Network error","Annullato":"Cancelled","in attesa":"waiting","Caricamento: {0} di {1}":"Uploading: {0} of {1}","annullato":"cancelled","fatto (salvato come {0})":"done (saved as {0})","sostituito":"replaced","fatto":"done","Caricamento interrotto: {0} di {1} caricati":"Upload stopped: {0} of {1} uploaded","Caricati {0} di {1} file":"Uploaded {0} of {1} files","{0} file non caricati: vedi il pannello di caricamento":"{0} files not uploaded: see the upload panel","Nome del nuovo file":"Name of the new file","nuovo-file.txt":"new-file.txt","Crea":"Create","File creato":"File created","Nome della nuova cartella":"Name of the new folder","nuova-cartella":"new-folder","Cartella creata":"Folder created","Carica una cartella…":"Upload a folder…","Copia qui":"Copy here","Sposta qui":"Move here","Nuovo nome":"New name","Rinominato":"Renamed","(cartella con tutto il contenuto)":"(folder with all its contents)","… e altri {0}":"… and {0} more","Vuoi eliminare definitivamente questo elemento?":"Do you want to permanently delete this item?","Vuoi eliminare definitivamente questi {0} elementi?":"Do you want to permanently delete these {0} items?","Conferma eliminazione":"Confirm deletion","Le cartelle vengono eliminate insieme a tutto il loro contenuto.":"Folders are deleted together with all their contents.","L'operazione non può essere annullata.":"This operation cannot be undone.","Eliminazione in corso…":"Deleting…","Eliminati: {0}":"Deleted: {0}","È in corso un caricamento: uscire comunque?":"An upload is in progress: sign out anyway?","Esci":"Sign out","Accesso in sola lettura":"Read-only access","{0} elemento":"{0} item","{0} elementi":"{0} items","{0} cartella":"{0} folder","{0} cartelle":"{0} folders","{0} file":"{0} files","{0} nascosto":"{0} hidden","{0} nascosti":"{0} hidden","{0} elemento copiato: apri la cartella di destinazione e premi Incolla":"{0} item copied: open the destination folder and press Paste","{0} elementi copiati: apri la cartella di destinazione e premi Incolla":"{0} items copied: open the destination folder and press Paste","{0} elemento tagliato: apri la cartella di destinazione e premi Incolla":"{0} item cut: open the destination folder and press Paste","{0} elementi tagliati: apri la cartella di destinazione e premi Incolla":"{0} items cut: open the destination folder and press Paste","{0} risultato":"{0} result","{0} risultati":"{0} results","{0} riga":"{0} line","{0} righe":"{0} lines","Copiato {0} elemento in «{1}»":"Copied {0} item to “{1}”","Copiati {0} elementi in «{1}»":"Copied {0} items to “{1}”","Spostato {0} elemento in «{1}»":"Moved {0} item to “{1}”","Spostati {0} elementi in «{1}»":"Moved {0} items to “{1}”","Script PHP":"PHP script","Pagina HTML":"HTML page","Foglio di stile CSS":"CSS stylesheet","JavaScript":"JavaScript","Dati JSON":"JSON data","Documento XML":"XML document","Documento di testo":"Text document","Markdown":"Markdown","File di log":"Log file","Dati CSV":"CSV data","Script SQL":"SQL script","Script shell":"Shell script","Script Python":"Python script","Archivio ZIP":"ZIP archive","Archivio GZ":"GZ archive","Archivio TGZ":"TGZ archive","Archivio TAR":"TAR archive","Archivio RAR":"RAR archive","Archivio 7-Zip":"7-Zip archive","Documento PDF":"PDF document","Immagine JPEG":"JPEG image","Immagine PNG":"PNG image","Immagine GIF":"GIF image","Immagine WebP":"WebP image","Immagine SVG":"SVG image","Icona":"Icon","Immagine BMP":"BMP image","Configurazione Apache":"Apache configuration","Configurazione":"Configuration","Configurazione YAML":"YAML configuration","Audio MP3":"MP3 audio","Audio WAV":"WAV audio","Video MP4":"MP4 video","Video WebM":"WebM video","Documento Word":"Word document","Foglio Excel":"Excel spreadsheet","Documento ODT":"ODT document","Foglio ODS":"ODS spreadsheet","Presentazione":"Presentation","Carattere":"Font"};
const $ = (s, el = document) => el.querySelector(s);
const $$ = (s, el = document) => Array.from(el.querySelectorAll(s));
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const ic = (n, c = '') => `<svg class="ic ${c}" aria-hidden="true"><use href="#i-${n}"/></svg>`;
/** Traduzione: la chiave è il testo italiano, {0} {1}… sono i valori. */
function T(s, ...a) {
  const t = (B.lang === 'en' && EN[s]) || s;
  return a.length ? t.replace(/\{(\d+)\}/g, (m, i) => (a[+i] ?? '')) : t;
}
const N = (n, one, many) => T(n === 1 ? one : many, n);
const LOCALE = B.lang === 'en' ? (/^en/i.test(navigator.language) ? navigator.language : 'en-GB') : 'it-IT';

const S = { cwd: '/', entries: [], view: [], top: false, writable: false, sel: new Set(), anchor: null, filter: '',
            free: null, total: null, sort: { k: 'name', d: 1 }, clip: null, editorDirty: false, editorOpen: false,
            uploading: false, expired: false, ed: null };

/* ---------- tema ---------- */
const MQ = window.matchMedia ? matchMedia('(prefers-color-scheme: dark)') : null;
const themeNow = () => P.theme === 'auto' ? (MQ && MQ.matches ? 'dark' : 'light') : P.theme;
function applyTheme() {
  const t = themeNow();
  document.documentElement.setAttribute('data-theme', t);
  if (S.ed && S.ed.setTheme) S.ed.setTheme(t === 'dark' ? 'ace/theme/tomorrow_night' : 'ace/theme/chrome');
}
if (MQ) { const f = () => { if (P.theme === 'auto') applyTheme(); }; MQ.addEventListener ? MQ.addEventListener('change', f) : MQ.addListener(f); }

/* ---------- percorsi e formati ---------- */
const join = (d, n) => (d === '/' ? '' : d) + '/' + n;
const parentOf = p => { const i = p.lastIndexOf('/'); return i <= 0 ? '/' : p.slice(0, i); };
const baseOf = p => p.slice(p.lastIndexOf('/') + 1);
const selPaths = () => S.view.filter(e => S.sel.has(e.name)).map(e => join(S.cwd, e.name));
const selEntries = () => S.view.filter(e => S.sel.has(e.name));
const byName = n => S.entries.find(e => e.name === n);
const hashOf = p => '#' + p.split('/').map(encodeURIComponent).join('/');
const pathFromHash = () => { try { return location.hash.slice(1).split('/').map(decodeURIComponent).join('/') || '/'; } catch (e) { return '/'; } };
const rootName = () => B.multi ? T('Cartelle') : B.roots[0].label;
const nameOfPath = p => p === '/' ? rootName() : baseOf(p);
function displayPath(v) {
  const parts = v.split('/').filter(Boolean);
  if (!B.multi) { const r = B.roots[0].abs; return parts.length ? (r === '/' ? '' : r) + '/' + parts.join('/') : r; }
  if (!parts.length) return T('Cartelle autorizzate');
  const r = B.roots.find(x => x.label === parts[0]);
  const rest = parts.slice(1);
  return r ? (rest.length ? (r.abs === '/' ? '' : r.abs) + '/' + rest.join('/') : r.abs) : v;
}
function fmtSize(b) {
  if (b == null) return '';
  const u = ['byte', 'KB', 'MB', 'GB', 'TB']; let i = 0, f = b;
  while (f >= 1024 && i < 4) { f /= 1024; i++; }
  return i ? f.toLocaleString(LOCALE, { maximumFractionDigits: 1 }) + ' ' + u[i] : b + ' ' + (B.lang === 'en' ? 'bytes' : 'byte');
}
let DTF = null;
function dateFmt() {
  if (!DTF) {
    const o = { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit', hour12: P.clock === '12' };
    if (P.tz) o.timeZone = P.tz;
    try { DTF = new Intl.DateTimeFormat(LOCALE, o); } catch (e) { delete o.timeZone; DTF = new Intl.DateTimeFormat(LOCALE, o); }
  }
  return DTF;
}
const fmtDate = t => t ? dateFmt().format(new Date(t * 1000)) : '';
const TYPES = { php: 'Script PHP', phtml: 'Script PHP', html: 'Pagina HTML', htm: 'Pagina HTML', css: 'Foglio di stile CSS',
  js: 'JavaScript', mjs: 'JavaScript', json: 'Dati JSON', xml: 'Documento XML', txt: 'Documento di testo', md: 'Markdown',
  log: 'File di log', csv: 'Dati CSV', sql: 'Script SQL', sh: 'Script shell', py: 'Script Python', zip: 'Archivio ZIP',
  gz: 'Archivio GZ', tgz: 'Archivio TGZ', tar: 'Archivio TAR', rar: 'Archivio RAR', '7z': 'Archivio 7-Zip', pdf: 'Documento PDF',
  jpg: 'Immagine JPEG', jpeg: 'Immagine JPEG', png: 'Immagine PNG', gif: 'Immagine GIF', webp: 'Immagine WebP', svg: 'Immagine SVG',
  ico: 'Icona', bmp: 'Immagine BMP', htaccess: 'Configurazione Apache', ini: 'Configurazione', conf: 'Configurazione',
  env: 'Configurazione', yml: 'Configurazione YAML', yaml: 'Configurazione YAML', mp3: 'Audio MP3', wav: 'Audio WAV',
  mp4: 'Video MP4', webm: 'Video WebM', doc: 'Documento Word', docx: 'Documento Word', xls: 'Foglio Excel', xlsx: 'Foglio Excel',
  odt: 'Documento ODT', ods: 'Foglio ODS', ppt: 'Presentazione', pptx: 'Presentazione', woff: 'Carattere', woff2: 'Carattere', ttf: 'Carattere' };
const typeOf = e => e.root ? T('Cartella autorizzata') : e.dir ? T('Cartella') : e.broken ? T('Collegamento interrotto')
  : (TYPES[e.ext] ? T(TYPES[e.ext]) : (e.ext ? T('File {0}', e.ext.toUpperCase()) : T('File')));
const NOEDIT = ['image', 'pdf', 'archive', 'audio', 'video', 'doc'];
const isEditable = e => e && !e.dir && !e.root && !e.broken && !e.denied && !NOEDIT.includes(e.kind);
const canPreview = e => e && !e.dir && !e.broken && !e.denied && ['image', 'pdf', 'audio', 'video', 'code', 'text'].includes(e.kind);
function fileIcon(e) {
  if (e.dir) return `<span class="fic"><svg><use href="#t-folder"/></svg></span>`;
  const lab = (e.ext || '').slice(0, 4).toUpperCase();
  return `<span class="fic k-${e.kind}"><svg><use href="#t-page"/></svg>${lab ? `<i>${esc(lab)}</i>` : ''}</span>`;
}
const randHex = n => Array.from(crypto.getRandomValues(new Uint8Array(n)), b => b.toString(16).padStart(2, '0')).join('');
function copyText(text) {
  if (navigator.clipboard && window.isSecureContext) return navigator.clipboard.writeText(text);
  const ta = document.createElement('textarea');
  ta.value = text; ta.style.cssText = 'position:fixed;top:-100px;opacity:0';
  document.body.append(ta); ta.select();
  let ok = false;
  try { ok = document.execCommand('copy'); } catch (e) {}
  ta.remove();
  return ok ? Promise.resolve() : Promise.reject(new Error(T('Copia negli appunti non riuscita')));
}

/* ---------- comunicazione col server ---------- */
async function api(action, data = {}) {
  let r;
  try {
    r = await fetch('?api=' + action, { method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-FM-Token': B.token }, body: JSON.stringify(data) });
  } catch (e) { throw new Error(T('Connessione al server non riuscita')); }
  if (r.status === 401) { sessionExpired(); throw new Error('Sessione scaduta'); }
  let j;
  try { j = await r.json(); } catch (e) { throw new Error(T('Risposta non valida dal server (HTTP {0})', r.status)); }
  if (!j.ok) throw new Error(j.error || T('Errore sconosciuto'));
  return j;
}
function sessionExpired() {
  if (S.expired) return;
  S.expired = true;
  toast(S.editorDirty ? T('Sessione scaduta. Copia il testo non salvato prima di accedere di nuovo.') : T('La sessione è scaduta per inattività.'),
    'warn', { sticky: true, action: { label: T('Accedi'), fn: () => { S.editorDirty = false; S.uploading = false; location.reload(); } } });
}
async function savePrefs(patch) {
  const r = await api('prefs', { prefs: patch });
  Object.assign(P, r.prefs);
  const path = location.pathname.replace(/[^/]*$/, '');
  const cookie = (k, v) => { document.cookie = `${k}=${v};path=${path};max-age=31536000;samesite=lax`; };
  cookie('fm_theme', P.theme);
  if (P.lang !== 'auto') cookie('fm_lang', P.lang);
  return P;
}

/* ---------- avvisi e attesa ---------- */
function toast(msg, type = 'ok', o = {}) {
  const t = document.createElement('div');
  t.className = 'toast ' + type;
  t.innerHTML = `<span>${esc(msg)}</span>`;
  if (o.action) { const b = document.createElement('button'); b.className = 'btn small'; b.textContent = o.action.label; b.onclick = o.action.fn; t.append(b); }
  const x = document.createElement('button'); x.className = 'tx'; x.innerHTML = ic('x'); x.title = T('Chiudi'); x.onclick = () => t.remove(); t.append(x);
  $('#toasts').append(t);
  if (!o.sticky) setTimeout(() => t.remove(), type === 'err' ? 9000 : 4500);
}
let busyN = 0, busyTimer = null;
function busy(on, text) {
  busyN = Math.max(0, busyN + (on ? 1 : -1));
  if (busyN > 0) {
    if (text) $('#busy-t').textContent = text;
    if (!busyTimer && $('#busy').hidden) busyTimer = setTimeout(() => { busyTimer = null; if (busyN > 0) $('#busy').hidden = false; }, 250);
  } else { clearTimeout(busyTimer); busyTimer = null; $('#busy').hidden = true; }
}
async function withBusy(text, fn) { busy(true, text); try { return await fn(); } finally { busy(false); } }
async function guard(fn) {
  try { return await fn(); }
  catch (e) { if (e && e.message !== 'Sessione scaduta') toast(e.message || String(e), 'err'); }
}

/* ---------- finestre ---------- */
function modal({ title, body, buttons = [], cls = '', onOpen, beforeClose, escClose = true, focus }) {
  return new Promise(resolve => {
    const ov = document.createElement('div');
    ov.className = 'modal-ov';
    const box = document.createElement('div');
    box.className = 'modal ' + cls;
    box.setAttribute('role', 'dialog');
    box.innerHTML = `<div class="modal-h"><h2>${esc(title)}</h2><button type="button" class="x" title="${esc(T('Chiudi'))}">${ic('x')}</button></div><div class="modal-b"></div><div class="modal-f"></div>`;
    const b = $('.modal-b', box);
    if (typeof body === 'string') b.innerHTML = body; else if (body) b.append(body);
    const f = $('.modal-f', box);
    let done = false;
    const ctx = { el: box, body: b };
    const close = async val => {
      if (done) return;
      if (beforeClose && (await beforeClose(val)) === false) return;
      done = true;
      document.removeEventListener('keydown', onKey, true);
      ov.remove();
      resolve(val);
    };
    ctx.close = close;
    for (const bt of buttons) {
      const el = document.createElement('button');
      el.type = 'button';
      el.className = 'btn ' + (bt.cls || '');
      el.innerHTML = bt.html || esc(bt.label);
      el.onclick = async () => {
        if (bt.onClick) {
          let r;
          try { r = await bt.onClick(ctx); } catch (e) { if (e.message !== 'Sessione scaduta') toast(e.message, 'err'); return; }
          if (r === false) return;
          if (r !== undefined) return close(r);
        }
        close(bt.value);
      };
      f.append(el);
    }
    if (!buttons.length) f.remove();
    function onKey(e) {
      if (ov !== $$('.modal-ov').pop()) return;
      if (e.key === 'Escape' && escClose) { e.preventDefault(); e.stopPropagation(); close(null); }
      else if (e.key === 'Enter' && !e.shiftKey && !e.isComposing && e.target.tagName !== 'TEXTAREA' && e.target.tagName !== 'BUTTON'
               && e.target.tagName !== 'SELECT' && !e.target.closest('.ace_editor,.ace_search')) {
        const p = buttons.length && $('.modal-f .btn.primary', box);
        if (p && !p.disabled) { e.preventDefault(); p.click(); }
      }
    }
    document.addEventListener('keydown', onKey, true);
    $('.modal-h .x', box).onclick = () => close(null);
    ov.append(box);
    document.body.append(ov);
    hideMenu();
    if (onOpen) onOpen(ctx);
    const fe = focus ? $(focus, box) : $('.modal-b input:not([type=checkbox]):not([type=radio]),.modal-b select,.modal-b textarea', box) || $('.modal-f .btn.primary', box);
    if (fe) setTimeout(() => fe.focus(), 30);
  });
}
const alertBox = (title, html) => modal({ title, body: `<div class="msg">${html}</div>`, buttons: [{ label: 'OK', cls: 'primary', value: true }] });
const confirmBox = (title, html, ok = T('Conferma'), danger = false) => modal({ title, body: `<div class="msg">${html}</div>`,
  buttons: [{ label: T('Annulla'), value: false }, { label: ok, cls: danger ? 'danger primary' : 'primary', value: true }] }).then(v => !!v);
function askText(title, label, value = '', ok = 'OK', selectStem = false) {
  return modal({
    title, body: `<label class="fld">${esc(label)}<input type="text" class="inp" spellcheck="false" autocomplete="off"></label>`,
    buttons: [{ label: T('Annulla'), value: null }, { label: ok, cls: 'primary', onClick: ({ body }) => {
      const i = $('input', body); const v = i.value.trim();
      if (!v) { i.focus(); return false; }
      if (v.includes('/')) { toast(T('Il nome non può contenere il carattere /'), 'err'); i.focus(); return false; }
      return v;
    } }],
    onOpen: ({ body }) => {
      const i = $('input', body); i.value = value;
      setTimeout(() => { i.focus(); const d = value.lastIndexOf('.'); if (selectStem && d > 0) i.setSelectionRange(0, d); else i.select(); }, 40);
    }
  });
}
function report(okMsg, r) {
  if (r && r.errors && r.errors.length) {
    alertBox(T('Operazione completata con errori'), `<p>${esc(okMsg)}</p><p><b>${esc(T('Problemi riscontrati ({0}):', r.errors.length))}</b></p><ul class="errs">${r.errors.map(x => `<li>${esc(x)}</li>`).join('')}</ul>`);
  } else toast(okMsg);
}

/* ---------- elenco file ---------- */
function visible() {
  const f = S.filter.trim().toLowerCase();
  return S.entries.filter(e => (P.hidden || e.root || !e.name.startsWith('.')) && (!f || e.name.toLowerCase().includes(f)));
}
function sorted() {
  const { k, d } = S.sort;
  const byN = (a, b) => a.name.localeCompare(b.name, LOCALE, { numeric: true, sensitivity: 'base' });
  return visible().sort((a, b) => {
    if (a.dir !== b.dir) return a.dir ? -1 : 1;
    let r = 0;
    if (k === 'size') r = (a.size || 0) - (b.size || 0);
    else if (k === 'mtime') r = a.mtime - b.mtime;
    else if (k === 'type') r = typeOf(a).localeCompare(typeOf(b), LOCALE);
    else if (k === 'perms') r = a.perms.localeCompare(b.perms);
    else if (k === 'owner') r = (a.owner + ':' + a.group).localeCompare(b.owner + ':' + b.group);
    return (r || byN(a, b)) * d;
  });
}
function emptyText() {
  if (S.top) return T('Nessuna cartella autorizzata disponibile');
  if (S.filter) return T('Nessun elemento corrisponde al filtro.');
  return T('Questa cartella è vuota. Trascina qui dei file per caricarli.');
}
function linkInfo(e) {
  if (!e.link) return '';
  const t = e.broken ? T('Collegamento interrotto: {0}', e.target) : e.denied ? T('Collegamento fuori dalle cartelle autorizzate: {0}', e.target) : T('Collegamento a {0}', e.target);
  return `<span class="lnk" title="${esc(t)}">${ic('link')}</span>`;
}
function renderList() {
  S.view = sorted();
  const names = new Set(S.view.map(e => e.name));
  for (const n of [...S.sel]) if (!names.has(n)) S.sel.delete(n);
  const grid = P.view === 'grid';
  $('#list').hidden = grid;
  $('#grid').hidden = !grid;
  const drag = S.top ? 'false' : 'true';
  if (grid) {
    $('#grid').innerHTML = S.view.length ? S.view.map(e => {
      const on = S.sel.has(e.name);
      const p = join(S.cwd, e.name);
      const th = e.kind === 'image' && !e.denied && !e.broken
        ? `<img loading="lazy" alt="" src="?a=thumb&amp;p=${esc(encodeURIComponent(p))}&amp;v=${e.mtime}">` : fileIcon(e);
      return `<div class="card${on ? ' sel' : ''}${e.denied || e.broken ? ' dim' : ''}" data-n="${esc(e.name)}" draggable="${drag}" title="${esc(e.name)}">`
        + `<input type="checkbox" tabindex="-1"${on ? ' checked' : ''}><div class="th">${th}</div>`
        + `<div class="cn">${esc(e.name)}${linkInfo(e)}</div><div class="cm">${e.dir ? esc(typeOf(e)) : fmtSize(e.size)}</div></div>`;
    }).join('') : `<div class="empty">${esc(emptyText())}</div>`;
    const ss = $('#sortsel');
    ss.hidden = false;
    ss.value = S.sort.k + ':' + S.sort.d;
  } else {
    $('#sortsel').hidden = true;
    $('#rows').innerHTML = S.view.length ? S.view.map(e => {
      const on = S.sel.has(e.name);
      return `<tr data-n="${esc(e.name)}" draggable="${drag}" class="${on ? 'sel' : ''}${e.denied || e.broken ? ' dim' : ''}">`
        + `<td class="c-chk"><input type="checkbox" tabindex="-1"${on ? ' checked' : ''}></td>`
        + `<td class="c-name"><span class="nm">${fileIcon(e)}<span class="t" title="${esc(e.name)}">${esc(e.name)}</span>${linkInfo(e)}</span></td>`
        + `<td class="c-size">${e.dir ? '' : fmtSize(e.size)}</td><td class="c-type">${esc(typeOf(e))}</td><td class="c-date">${fmtDate(e.mtime)}</td>`
        + `<td class="c-perm"><span class="perm" title="${esc(e.pstr)}">${esc(e.perms.slice(1))}</span></td>`
        + `<td class="c-own" title="${esc(e.owner + ':' + e.group)}">${esc(e.owner)}:${esc(e.group)}</td></tr>`;
    }).join('') : `<tr class="empty"><td colspan="7">${esc(emptyText())}</td></tr>`;
    $$('#list thead th[data-k]').forEach(th => { th.classList.toggle('sorted', th.dataset.k === S.sort.k); th.dataset.dir = S.sort.d > 0 ? 'asc' : 'desc'; });
  }
  $('#btn-view').innerHTML = ic(grid ? 'list' : 'grid');
  refreshSel();
}
function refreshSel() {
  $$('#listwrap [data-n]').forEach(el => {
    const on = S.sel.has(el.dataset.n);
    el.classList.toggle('sel', on);
    const cb = $('input[type=checkbox]', el); if (cb) cb.checked = on;
  });
  const all = $('#chk-all');
  all.checked = S.view.length > 0 && S.sel.size === S.view.length;
  all.indeterminate = S.sel.size > 0 && S.sel.size < S.view.length;
  const vis = S.view, d = vis.filter(e => e.dir).length, f = vis.length - d;
  const hid = S.entries.length - vis.length;
  const nf = B.lang === 'en' ? (f === 1 ? '1 file' : f + ' files') : f + ' file';
  let cnt = `${N(vis.length, '{0} elemento', '{0} elementi')} (${N(d, '{0} cartella', '{0} cartelle')}, ${nf})`;
  if (hid > 0) cnt += ' — ' + (S.filter ? T('filtrati su {0}', S.entries.length) : N(hid, '{0} nascosto', '{0} nascosti'));
  $('#st-count').textContent = cnt;
  const se = selEntries();
  const size = se.reduce((s, e) => s + (e.dir ? 0 : (e.size || 0)), 0);
  $('#st-sel').textContent = se.length ? T('Selezionati: {0}', se.length) + (size ? ' — ' + fmtSize(size) : '') : '';
  $('#st-clip').textContent = S.clip ? (S.clip.mode === 'copy' ? N(S.clip.items.length, '{0} elemento copiato: apri la cartella di destinazione e premi Incolla', '{0} elementi copiati: apri la cartella di destinazione e premi Incolla')
    : N(S.clip.items.length, '{0} elemento tagliato: apri la cartella di destinazione e premi Incolla', '{0} elementi tagliati: apri la cartella di destinazione e premi Incolla')) : '';
  const dk = $('#st-disk');
  if (S.total) {
    const used = 1 - S.free / S.total;
    dk.innerHTML = `<span>${esc(T('Spazio libero: {0} di {1}', fmtSize(S.free), fmtSize(S.total)))}</span><span class="bar${used > 0.9 ? ' hot' : ''}"><i style="width:${(used * 100).toFixed(1)}%"></i></span>`;
    dk.title = T('Spazio occupato: {0}%', (used * 100).toFixed(1));
  } else dk.innerHTML = '';
  updateToolbar();
}
function can(a) {
  const n = S.sel.size, es = selEntries(), one = n === 1 ? es[0] : null, ro = B.readonly;
  const w = S.writable && !ro && !S.top;
  const ok = es.every(e => !e.denied && !e.broken);
  switch (a) {
    case 'newfile': case 'newdir': case 'upload': case 'upfiles': case 'upfolder': return w;
    case 'download': return n > 0 && !S.top && ok;
    case 'copy': case 'copyto': return n > 0 && !S.top;
    case 'cut': case 'moveto': case 'delete': return n > 0 && !S.top && !ro;
    case 'rename': return n === 1 && !S.top && !ro;
    case 'duplicate': return !!one && !one.link && w;
    case 'paste': return !!S.clip && w;
    case 'open': return !!one && !one.denied && !one.broken;
    case 'edit': return isEditable(one);
    case 'view': return canPreview(one);
    case 'zip': return n > 0 && w && ok;
    case 'unzip': case 'zipview': return !!one && one.ext === 'zip' && !one.dir && ok && (a === 'zipview' || w);
    case 'perms': return n > 0 && !S.top && !ro;
    case 'props': case 'copypath': return !!one;
    case 'favadd': case 'favdel': return !!one && one.dir && !one.denied;
    case 'selall': return S.view.length > 0;
    default: return true;
  }
}
function updateToolbar() {
  $$('#toolbar [data-act]').forEach(b => { b.disabled = !can(b.dataset.act); });
  $('#paste-n').textContent = S.clip ? `(${S.clip.items.length})` : '';
  const favOk = !(B.multi && S.cwd === '/');
  $('#btn-fav').disabled = !favOk;
  $('#btn-fav').classList.toggle('on', P.favs.includes(S.cwd));
}
function renderCrumbs() {
  const parts = S.cwd.split('/').filter(Boolean);
  let html = `<a href="${hashOf('/')}" data-p="/">${ic('home')}${esc(rootName())}</a>`;
  let acc = '';
  for (const p of parts) { acc += '/' + p; html += `<span class="sep">/</span><a href="${esc(hashOf(acc))}" data-p="${esc(acc)}">${esc(p)}</a>`; }
  $('#crumbs').innerHTML = html;
  $('#btn-up').disabled = S.cwd === '/';
  $('#abspath').textContent = displayPath(S.cwd);
  $('#abspath').title = T('Percorso completo: {0}', displayPath(S.cwd));
  document.title = (parts.length ? parts[parts.length - 1] : rootName()) + ' — Filox';
}
function setFilter(v) {
  S.filter = v;
  $('#filter').value = v;
  $('#filter-x').hidden = !v;
  $('#filter-box').classList.toggle('on', !!v);
  renderList();
}
async function go(path, o = {}) {
  const r = await api('list', { path });
  const changed = r.path !== S.cwd;
  S.cwd = r.path; S.entries = r.entries; S.top = r.top; S.writable = r.writable;
  S.free = r.free ?? null; S.total = r.total ?? null;
  if (changed) { S.filter = ''; $('#filter').value = ''; $('#filter-x').hidden = true; $('#filter-box').classList.remove('on'); }
  const want = o.select ? [].concat(o.select) : [];
  S.sel = new Set(want.filter(n => S.entries.some(e => e.name === n)));
  S.anchor = null;
  renderCrumbs();
  renderList();
  renderFavs();
  if (!o.keepScroll) $('#listwrap').scrollTop = 0;
  if (r.truncated) toast(T('La cartella contiene troppi elementi: vengono mostrati solo i primi 20.000.'), 'warn');
  const h = hashOf(S.cwd);
  if (location.hash !== h) history[o.push === false ? 'replaceState' : 'pushState'](null, '', h);
  treeReveal(S.cwd);
  if (want.length) { const el = $('#listwrap .sel[data-n]'); if (el) el.scrollIntoView({ block: 'nearest' }); }
  document.body.classList.remove('tree-open');
}
const reload = sel => go(S.cwd, { select: sel ?? [...S.sel], keepScroll: true, push: false });

/* ---------- preferiti ---------- */
function renderFavs() {
  const ul = $('#favs');
  $('#fav-box').hidden = !P.favs.length;
  ul.innerHTML = P.favs.map((p, i) => `<li data-i="${i}" class="${p === S.cwd ? 'active' : ''}" title="${esc(displayPath(p))}">${ic('star')}<span>${esc(nameOfPath(p))}</span><button type="button" title="${esc(T('Togli dai preferiti'))}">${ic('x')}</button></li>`).join('');
  updateToolbar();
}
async function toggleFav(path, on) {
  const favs = P.favs.filter(p => p !== path);
  if (on) favs.push(path);
  await savePrefs({ favs });
  renderFavs();
  toast(on ? T('Aggiunta ai preferiti: {0}', nameOfPath(path)) : T('Tolta dai preferiti: {0}', nameOfPath(path)));
}

/* ---------- albero delle cartelle ---------- */
function treeNode(path, name, hasSub) {
  const li = document.createElement('li');
  li.dataset.p = path;
  li.innerHTML = `<div class="tn" title="${esc(name)}"><span class="tw${hasSub ? '' : ' leaf'}">${ic('chev')}</span><svg class="tf"><use href="#t-folder"/></svg><span class="tl">${esc(name)}</span></div><ul></ul>`;
  return li;
}
async function treeLoad(li) {
  const r = await api('tree', { path: li.dataset.p });
  const dirs = r.dirs.filter(d => P.hidden || !d.name.startsWith('.'));
  const ul = li.lastElementChild;
  ul.innerHTML = '';
  for (const d of dirs) ul.append(treeNode(join(li.dataset.p, d.name), d.name, d.sub));
  li.dataset.loaded = '1';
  $('.tw', li).classList.toggle('leaf', !dirs.length);
}
async function treeToggle(li, open) {
  if (open === undefined) open = !li.classList.contains('open');
  if (open && !li.dataset.loaded) await treeLoad(li);
  li.classList.toggle('open', open);
}
function treeRoots(ul) {
  ul.innerHTML = '';
  if (B.multi) B.roots.forEach(r => ul.append(treeNode('/' + r.label, r.label, true)));
  else ul.append(treeNode('/', B.roots[0].label, true));
}
const treeFind = (ul, p) => $$('li', ul).find(li => li.dataset.p === p);
function chainOf(path) {
  const parts = path.split('/').filter(Boolean);
  const out = B.multi ? [] : ['/'];
  let acc = '';
  for (const p of parts) { acc += '/' + p; out.push(acc); }
  return out;
}
async function treeOpenTo(ul, path) {
  const chain = chainOf(path);
  for (let i = 0; i < chain.length - 1; i++) {
    const li = treeFind(ul, chain[i]);
    if (!li) break;
    try { await treeToggle(li, true); } catch (e) { break; }
  }
  return treeFind(ul, chain[chain.length - 1]);
}
async function treeReveal(path) {
  const ul = $('#tree');
  const cur = await treeOpenTo(ul, path);
  $$('.tn.active', ul).forEach(x => x.classList.remove('active'));
  if (cur && path === S.cwd) { cur.firstElementChild.classList.add('active'); cur.firstElementChild.scrollIntoView({ block: 'nearest' }); }
}
async function treeRefresh(path) {
  const ul = $('#tree');
  const li = treeFind(ul, path);
  if (!li || !li.dataset.loaded) return;
  const open = li.classList.contains('open');
  const openKids = $$('li.open', li).map(x => x.dataset.p);
  try {
    await treeLoad(li);
    li.classList.toggle('open', open);
    for (const p of openKids) { const k = treeFind(ul, p); if (k) await treeToggle(k, true); }
    const a = treeFind(ul, S.cwd); if (a) a.firstElementChild.classList.add('active');
  } catch (e) { /* ignora */ }
}
async function treeRebuild() {
  treeRoots($('#tree'));
  await treeReveal(S.cwd);
}
function bindTree(ul, onPick) {
  ul.addEventListener('click', e => {
    const tn = e.target.closest('.tn'); if (!tn) return;
    const li = tn.parentElement;
    if (e.target.closest('.tw')) { guard(() => treeToggle(li)); return; }
    onPick(li);
  });
}

/* ---------- selezione e menu contestuale ---------- */
function selectRange(a, b) {
  const names = S.view.map(e => e.name);
  let i = names.indexOf(a), j = names.indexOf(b);
  if (i < 0) i = j;
  if (i > j) [i, j] = [j, i];
  for (let k = i; k <= j; k++) S.sel.add(names[k]);
}
function hideMenu() { const m = $('#ctx'); m.hidden = true; m.innerHTML = ''; }
function showMenu(x, y, items) {
  const m = $('#ctx');
  m.innerHTML = items.map(it => it === '-' ? '<hr>' : `<button type="button" data-act="${it[0]}"${can(it[0]) ? '' : ' disabled'}>${ic(it[1])}<span>${esc(it[2])}</span>${it[3] ? `<kbd>${it[3]}</kbd>` : ''}</button>`)
    .join('').replace(/^(<hr>)+|(<hr>)+$/g, '').replace(/(<hr>){2,}/g, '<hr>');
  m.hidden = false;
  const r = m.getBoundingClientRect();
  m.style.left = Math.max(4, Math.min(x, innerWidth - r.width - 4)) + 'px';
  m.style.top = Math.max(4, Math.min(y, innerHeight - r.height - 4)) + 'px';
}
function itemMenu() {
  const es = selEntries(), one = es.length === 1 ? es[0] : null;
  const L = [];
  if (one && one.dir) L.push(['open', 'open', T('Apri'), T('Invio')]);
  if (one && isEditable(one)) L.push(['edit', 'edit', T('Modifica')]);
  if (one && canPreview(one)) L.push(['view', 'eye', T('Anteprima')]);
  if (one && one.ext === 'zip' && !one.dir) L.push(['zipview', 'zip', T('Mostra contenuto')], ['unzip', 'unzip', T('Estrai…')]);
  L.push(['download', 'download', es.length > 1 || (one && one.dir) ? T('Scarica come ZIP') : T('Scarica')], '-');
  L.push(['copy', 'copy', T('Copia'), 'Ctrl+C'], ['cut', 'cut', T('Taglia'), 'Ctrl+X']);
  if (S.clip) L.push(['paste', 'paste', T('Incolla qui'), 'Ctrl+V']);
  L.push(['copyto', 'copy', T('Copia in…')], ['moveto', 'move', T('Sposta in…')], ['rename', 'rename', T('Rinomina'), 'F2']);
  if (one && !one.link) L.push(['duplicate', 'dup', T('Duplica…')]);
  L.push('-');
  if (one && one.dir) L.push(P.favs.includes(join(S.cwd, one.name)) ? ['favdel', 'star', T('Togli dai preferiti')] : ['favadd', 'star', T('Aggiungi ai preferiti')]);
  if (one) L.push(['copypath', 'path', T('Copia percorso')]);
  L.push(['zip', 'zip', T('Comprimi in ZIP…')], ['perms', 'lock', T('Permessi…')], ['props', 'info', T('Proprietà')], '-', ['delete', 'trash', T('Elimina'), T('Canc')]);
  return L;
}
const bgMenu = () => [['newfile', 'newfile', T('Nuovo file')], ['newdir', 'newdir', T('Nuova cartella')], '-', ['upfiles', 'upload', T('Carica file…')],
  ['upfolder', 'upload', T('Carica cartella…')], ['paste', 'paste', T('Incolla qui'), 'Ctrl+V'], '-', ['selall', 'checks', T('Seleziona tutto'), 'Ctrl+A'], ['refresh', 'refresh', T('Aggiorna'), 'F5']];

/* ---------- azioni ---------- */
function openEntry(e) {
  if (!e) return;
  const p = join(S.cwd, e.name);
  if (e.broken) return toast(T('Collegamento interrotto: la destinazione non esiste'), 'err');
  if (e.denied) return toast(T('Il collegamento porta fuori dalle cartelle autorizzate'), 'err');
  if (e.dir) return guard(() => go(p));
  if (['image', 'pdf', 'audio', 'video'].includes(e.kind)) return preview(e);
  if (e.ext === 'zip') return guard(() => zipView(p));
  if (isEditable(e)) return guard(() => openEditor(p));
  download([p]);
}
function download(paths) {
  if (!paths.length) return;
  if (paths.length === 1) {
    const e = byName(baseOf(paths[0]));
    if (e && !e.dir) return triggerDl('?a=dl&p=' + encodeURIComponent(paths[0]));
  }
  guard(() => withBusy(T('Preparazione dello ZIP da scaricare…'), async () => {
    const r = await api('zipdownload', { items: paths });
    triggerDl('?a=dltmp&t=' + encodeURIComponent(r.token));
    if (r.errors.length) report(T('Alcuni elementi non sono stati inclusi nello ZIP.'), r);
    else if (r.links) toast(T('Collegamenti simbolici esclusi dallo ZIP: {0}', r.links), 'warn');
  }));
}
function triggerDl(url) {
  const a = document.createElement('a');
  a.href = url; a.download = ''; a.style.display = 'none';
  document.body.append(a); a.click(); a.remove();
}
async function pickFolder(title, ok) {
  const body = document.createElement('div');
  body.innerHTML = `<div class="pick-cur">${esc(T('Destinazione:'))} <b class="pk"></b></div><ul class="tree pick"></ul>`;
  const ul = $('ul', body);
  let chosen = S.cwd;
  const setCur = p => {
    chosen = p;
    $('.pk', body).textContent = displayPath(p);
    $$('.tn', ul).forEach(x => x.classList.toggle('active', x.parentElement.dataset.p === p));
  };
  treeRoots(ul);
  bindTree(ul, li => { setCur(li.dataset.p); if (!li.classList.contains('open')) guard(() => treeToggle(li, true)); });
  return modal({ title, body, cls: 'mid',
    onOpen: async () => { setCur(S.cwd); await guard(() => treeOpenTo(ul, S.cwd)); setCur(S.cwd); const a = $('.tn.active', ul); if (a) a.scrollIntoView({ block: 'nearest' }); },
    buttons: [{ label: T('Annulla'), value: null }, { label: ok, cls: 'primary', onClick: () => {
      if (B.multi && chosen === '/') { toast(T('Scegli una cartella'), 'err'); return false; }
      return chosen;
    } }] });
}
function conflictDialog({ title, intro, items, choices }) {
  const LBL = { overwrite: T('Sovrascrivi'), skip: T('Salta'), rename: T('Rinomina') };
  const ALL = { overwrite: T('Sovrascrivi tutti'), skip: T('Salta tutti'), rename: T('Rinomina tutti') };
  const TL = { file: T('file'), dir: T('cartella'), link: T('collegamento') };
  const MAX = 300;
  const shown = items.slice(0, MAX);
  const def = it => it.existing === it.incoming ? 'overwrite' : 'skip';
  const desc = (t, s, m) => `${TL[t] || t}${s != null && t === 'file' ? ' · ' + fmtSize(s) : ''}${m ? ' · ' + fmtDate(m) : ''}`;
  const mixed = items.some(it => it.existing !== it.incoming);
  const body = document.createElement('div');
  body.innerHTML = `<p class="msg">${intro}</p>
    <div class="cf-all"><span>${esc(T('Per tutti:'))}</span>${choices.map(c => `<button type="button" class="btn small" data-all="${c}">${esc(ALL[c])}</button>`).join('')}</div>
    <div class="cf-list"><table class="tbl"><thead><tr><th>${esc(T('Elemento'))}</th><th>${esc(T('Esistente'))}</th><th>${esc(T('Nuovo'))}</th><th>${esc(T('Scelta'))}</th></tr></thead><tbody>
    ${shown.map((it, i) => `<tr class="${it.existing !== it.incoming ? 'warn' : ''}"><td class="p" title="${esc(it.path)}">${esc(it.path)}</td>
      <td>${desc(it.existing, it.size, it.mtime)}</td><td>${desc(it.incoming, it.newSize, it.newMtime)}</td>
      <td><select data-i="${i}">${choices.map(c => `<option value="${c}"${c === def(it) ? ' selected' : ''}>${esc(LBL[c])}</option>`).join('')}</select></td></tr>`).join('')}
    </tbody></table></div>
    ${items.length > MAX ? `<p class="hint">${esc(T('Sono mostrati i primi {0} su {1}. Per gli altri:', MAX, items.length))} <select class="cf-rest">${choices.map(c => `<option value="${c}">${esc(LBL[c])}</option>`).join('')}</select></p>` : ''}
    ${mixed ? `<p class="hint warn">${esc(T('Le righe evidenziate sostituiscono una cartella con un file o viceversa: con «Sovrascrivi» l\'elemento esistente viene eliminato.'))}</p>` : ''}`;
  body.addEventListener('click', e => {
    const b = e.target.closest('[data-all]'); if (!b) return;
    $$('select', body).forEach(s => { s.value = b.dataset.all; });
  });
  return modal({ title, body, cls: 'wide', buttons: [
    { label: T('Annulla tutto'), value: null },
    { label: T('Procedi'), cls: 'primary', onClick: () => {
      const res = {};
      $$('select[data-i]', body).forEach(s => { res[items[+s.dataset.i].path] = s.value; });
      const rest = $('.cf-rest', body);
      if (rest) items.slice(MAX).forEach(it => { res[it.path] = rest.value; });
      return { res };
    } }] });
}
async function transfer(mode, items, dest) {
  if (!items.length) return;
  const chk = await api('transfer', { mode, items, dest, check: true });
  let res = {};
  if (chk.conflicts.length) {
    const d = await conflictDialog({ title: T('Elementi già presenti nella destinazione'),
      intro: T('Nella cartella {0} esistono già {1} elementi con lo stesso nome. Le cartelle sovrascritte vengono unite: i file con lo stesso nome vengono sostituiti, gli altri restano.',
        `<b>${esc(displayPath(dest))}</b>`, chk.conflicts.length),
      items: chk.conflicts, choices: ['overwrite', 'skip'] });
    if (!d) return;
    res = d.res;
  }
  const r = await withBusy(mode === 'copy' ? T('Copia in corso…') : T('Spostamento in corso…'), () => api('transfer', { mode, items, dest, res }));
  if (mode === 'move' && S.clip && S.clip.mode === 'cut') S.clip = null;
  const one = r.done === 1;
  let msg = T(mode === 'copy' ? (one ? 'Copiato {0} elemento in «{1}»' : 'Copiati {0} elementi in «{1}»') : (one ? 'Spostato {0} elemento in «{1}»' : 'Spostati {0} elementi in «{1}»'), r.done, nameOfPath(dest));
  if (r.skipped) msg += ', ' + T('saltati: {0}', r.skipped);
  if (r.links) msg += ' — ' + T('collegamenti simbolici non copiati: {0}', r.links);
  report(msg, r);
  const src = parentOf(items[0]);
  if (mode === 'move') { const favs = P.favs.filter(f => !items.some(it => f === it || f.startsWith(it + '/'))); if (favs.length !== P.favs.length) await savePrefs({ favs }); }
  await reload(dest === S.cwd ? items.map(baseOf) : undefined);
  treeRefresh(dest);
  if (src !== dest) treeRefresh(src);
}
async function extract(path) {
  const stem = baseOf(path).replace(/\.zip$/i, '') || 'archivio';
  let other = S.cwd;
  const body = document.createElement('div');
  body.innerHTML = `<p class="msg">${T('Dove vuoi estrarre {0}?', `<b>${esc(baseOf(path))}</b>`)}</p>
    <label class="opt"><input type="radio" name="xd" value="here" checked> ${esc(T('Nella cartella corrente'))} <small>${esc(displayPath(S.cwd))}</small></label>
    <label class="opt"><input type="radio" name="xd" value="sub"> ${esc(T('In una cartella con questo nome:'))} <input type="text" class="inp x-sub" spellcheck="false"></label>
    <label class="opt"><input type="radio" name="xd" value="other"> ${esc(T('In un\'altra cartella:'))} <small class="x-oth">${esc(displayPath(other))}</small> <button type="button" class="btn small x-pick">${esc(T('Scegli…'))}</button></label>
    <p class="hint">${esc(T('Se esistono già file con lo stesso nome potrai scegliere se sovrascriverli, saltarli o annullare. Non vengono mai create copie con numeri.'))}</p>`;
  $('.x-sub', body).value = stem;
  $('.x-sub', body).addEventListener('focus', () => { $('input[value=sub]', body).checked = true; });
  $('.x-pick', body).addEventListener('click', async e => {
    e.preventDefault();
    const p = await pickFolder(T('Cartella di destinazione'), T('Scegli questa cartella'));
    if (p) { other = p; $('.x-oth', body).textContent = displayPath(p); $('input[value=other]', body).checked = true; }
  });
  const v = await modal({ title: T('Estrai archivio ZIP'), body, cls: 'mid', focus: '.modal-f .btn.primary', buttons: [
    { label: T('Annulla'), value: null },
    { label: T('Continua'), cls: 'primary', onClick: () => {
      const m = $('input[name=xd]:checked', body).value;
      if (m === 'sub') {
        const f = $('.x-sub', body).value.trim();
        if (!f || f.includes('/')) { toast(T('Scrivi un nome di cartella valido'), 'err'); return false; }
        return { dest: S.cwd, folder: f };
      }
      return { dest: m === 'other' ? other : S.cwd, folder: '' };
    } }] });
  if (!v) return;
  const q = { path, dest: v.dest, folder: v.folder };
  const chk = await withBusy(T('Analisi dell\'archivio…'), () => api('unzip', { ...q, check: true }));
  let res = {};
  if (chk.conflicts.length) {
    const d = await conflictDialog({ title: T('Elementi già esistenti'),
      intro: T('L\'archivio contiene {0} file ({1}). {2} esistono già nella destinazione. Le cartelle già presenti vengono unite.', chk.files, fmtSize(chk.total), `<b>${chk.conflicts.length}</b>`),
      items: chk.conflicts, choices: ['overwrite', 'skip'] });
    if (!d) { toast(T('Estrazione annullata'), 'warn'); return; }
    res = d.res;
  }
  const r = await withBusy(T('Estrazione in corso…'), () => api('unzip', { ...q, res, default: 'skip' }));
  const parts = [T('{0} file nuovi', r.created), T('{0} sovrascritti', r.overwritten), T('{0} saltati', r.skipped)];
  if (r.dirs) parts.push(T('{0} cartelle create', r.dirs));
  let msg = T('Estrazione completata: {0}.', parts.join(', '));
  if (r.links) msg += ' ' + T('Collegamenti simbolici ignorati per sicurezza: {0}.', r.links);
  report(msg, r);
  if (v.dest === S.cwd) await reload(v.folder ? [v.folder] : undefined);
  treeRefresh(v.dest);
}
async function zipView(path) {
  const r = await withBusy(T('Lettura dell\'archivio…'), () => api('zip_list', { path }));
  const rows = r.entries.map(x => `<tr><td>${x.dir ? '<svg class="tf" style="width:16px;height:16px;vertical-align:-3px"><use href="#t-folder"/></svg> ' : ''}${esc(x.name)}</td><td class="r">${x.dir ? '' : fmtSize(x.size)}</td><td class="r">${fmtDate(x.mtime)}</td></tr>`).join('');
  const v = await modal({ title: T('Contenuto di {0}', baseOf(path)), cls: 'wide',
    body: `<p class="hint" style="margin:0 0 10px">${esc(r.total > r.entries.length ? T('{0} elementi (mostrati i primi {1})', r.total, r.entries.length) : N(r.total, '{0} elemento', '{0} elementi'))}</p><div class="tbl-scroll"><table class="tbl"><thead><tr><th>${esc(T('Nome'))}</th><th class="r">${esc(T('Dimensione'))}</th><th class="r">${esc(T('Data'))}</th></tr></thead><tbody>${rows}</tbody></table></div>`,
    buttons: [{ label: T('Chiudi'), value: null }].concat(can('unzip') ? [{ label: T('Estrai…'), cls: 'primary', value: 'x' }] : []) });
  if (v === 'x') await guard(() => extract(path));
}
async function compress() {
  const items = selPaths();
  const es = selEntries();
  const def = (items.length === 1 ? (es[0].dir ? es[0].name : es[0].name.replace(/\.[^.]+$/, '')) : T('archivio')) + '.zip';
  const name = await askText(T('Comprimi in ZIP'), T('Nome dell\'archivio da creare'), def, T('Comprimi'), true);
  if (!name) return;
  let r = await withBusy(T('Compressione in corso…'), () => api('zip', { dest: S.cwd, items, name }));
  if (r.exists) {
    if (!await confirmBox(T('Archivio già esistente'), T('{0} esiste già in questa cartella. Vuoi sostituirlo?', `<b>${esc(r.name)}</b>`), T('Sostituisci'), true)) return;
    r = await withBusy(T('Compressione in corso…'), () => api('zip', { dest: S.cwd, items, name, overwrite: true }));
  }
  report(T('Archivio {0} creato ({1} file)', r.name, r.files) + (r.links ? ' — ' + T('collegamenti simbolici esclusi: {0}', r.links) : ''), r);
  await reload([r.name]);
}
async function duplicate() {
  const e = selEntries()[0];
  const d = e.dir ? -1 : e.name.lastIndexOf('.');
  const def = d > 0 ? e.name.slice(0, d) + T(' - copia') + e.name.slice(d) : e.name + T(' - copia');
  const n = await askText(T('Duplica'), T('Nome della copia'), def, T('Duplica'), !e.dir);
  if (!n) return;
  const r = await withBusy(T('Copia in corso…'), () => api('duplicate', { path: join(S.cwd, e.name), name: n }));
  toast(T('Creata la copia {0}', r.name) + (r.links ? ' — ' + T('collegamenti simbolici non copiati: {0}', r.links) : ''));
  await reload([r.name]);
  if (e.dir) treeRefresh(S.cwd);
}
async function permsDialog() {
  const es = selEntries();
  const first = es[0];
  const hasDir = es.some(e => e.dir);
  const body = document.createElement('div');
  body.innerHTML = `<p class="msg">${es.length === 1 ? T('{0} — proprietario {1}, gruppo {2}', `<b>${esc(first.name)}</b>`, `<b>${esc(first.owner)}</b>`, `<b>${esc(first.group)}</b>`) : T('{0} elementi selezionati', `<b>${es.length}</b>`)}</p>
    <div class="pm-main"><table class="pt"><thead><tr><th></th><th>${esc(T('Lettura'))}</th><th>${esc(T('Scrittura'))}</th><th>${esc(T('Esecuzione'))}</th></tr></thead><tbody>
    ${[[T('Proprietario'), 6], [T('Gruppo'), 3], [T('Altri'), 0]].map(([l, sh]) => `<tr><th>${esc(l)}</th>${[4, 2, 1].map(bt => `<td><input type="checkbox" data-bit="${bt << sh}"></td>`).join('')}</tr>`).join('')}
    </tbody></table>
    <div class="prow"><label>${esc(T('Valore numerico'))} <input class="inp num pm-num" maxlength="4" inputmode="numeric"></label><span class="pstr pm-str"></span></div>
    <div class="presets">${['644', '755', '775', '664', '600', '777'].map(p => `<button type="button" class="btn small" data-p="${p}">${p}</button>`).join('')}</div></div>
    ${hasDir ? `<label class="chk"><input type="checkbox" class="pm-rec"> ${esc(T('Applica anche a tutto il contenuto delle cartelle'))}</label>
    <div class="prow pm-recopts" hidden><label>${esc(T('Cartelle'))} <input class="inp num pm-d" value="755" maxlength="4"></label><label>${esc(T('File'))} <input class="inp num pm-f" value="644" maxlength="4"></label></div>` : ''}
    <p class="hint">${esc(T('Per le cartelle, «Esecuzione» significa poterle aprire. Valori tipici: 644 per i file, 755 per le cartelle. Proprietario e gruppo possono essere cambiati solo da root.'))}</p>`;
  let mode = parseInt(first.perms, 8) & 0o7777;
  const num = $('.pm-num', body);
  const pstr = m => [0o400, 0o200, 0o100, 0o40, 0o20, 0o10, 0o4, 0o2, 0o1].map((b, i) => (m & b) ? 'rwx'[i % 3] : '-').join('');
  const setMode = (m, fromNum) => {
    mode = m;
    $$('[data-bit]', body).forEach(c => { c.checked = !!(m & +c.dataset.bit); });
    if (!fromNum) num.value = (m & 0o7000 ? m.toString(8).padStart(4, '0') : (m & 0o777).toString(8).padStart(3, '0'));
    $('.pm-str', body).textContent = pstr(m);
  };
  setMode(mode);
  body.addEventListener('change', e => {
    if (e.target.matches('[data-bit]')) {
      let m = mode & 0o7000;
      $$('[data-bit]', body).forEach(c => { if (c.checked) m |= +c.dataset.bit; });
      setMode(m);
    }
    if (e.target.matches('.pm-rec')) {
      const on = e.target.checked;
      $('.pm-recopts', body).hidden = !on;
      $('.pm-main', body).hidden = on;
    }
  });
  num.addEventListener('input', () => { if (/^[0-7]{3,4}$/.test(num.value)) setMode(parseInt(num.value, 8), true); });
  body.addEventListener('click', e => { const b = e.target.closest('[data-p]'); if (b) setMode(parseInt(b.dataset.p, 8)); });
  const v = await modal({ title: T('Permessi'), body, cls: 'mid', focus: '.modal-f .btn.primary', buttons: [
    { label: T('Annulla'), value: null },
    { label: T('Applica'), cls: 'primary', onClick: () => {
      const rec = $('.pm-rec', body)?.checked;
      const ok = s => /^[0-7]{3,4}$/.test(s);
      if (rec) {
        const d = $('.pm-d', body).value.trim(), f = $('.pm-f', body).value.trim();
        if (!ok(d) || !ok(f)) { toast(T('Valori dei permessi non validi (es. 755 e 644)'), 'err'); return false; }
        return { mode: d, recursive: true, dirMode: d, fileMode: f };
      }
      if (!ok(num.value.trim())) { toast(T('Valore numerico non valido (es. 644 o 755)'), 'err'); return false; }
      return { mode: num.value.trim() };
    } }] });
  if (!v) return;
  const r = await withBusy(T('Modifica dei permessi…'), () => api('chmod', { items: selPaths(), ...v }));
  report(T('Permessi aggiornati: {0} elementi', r.done), r);
  await reload();
}
async function props() {
  const p = selPaths()[0];
  const { info: i } = await api('info', { path: p });
  const row = (k, v) => v === null || v === undefined || v === '' ? '' : `<tr><th>${esc(k)}</th><td>${v}</td></tr>`;
  const canHash = !i.dir && !i.broken && !i.denied;
  const body = `<table class="props">
    ${row(T('Nome'), esc(i.name))}${row(T('Percorso'), `<code>${esc(i.abs)}</code> <button type="button" class="btn small cp-path">${ic('path')} ${esc(T('Copia'))}</button>`)}${row(T('Tipo'), esc(typeOf(i)) + (i.mime ? ` <span class="badge">${esc(i.mime)}</span>` : ''))}
    ${i.link ? row(T('Collegamento a'), `<code>${esc(i.target)}</code>${i.broken ? ' ' + esc(T('(interrotto)')) : i.denied ? ' ' + esc(T('(fuori dalle cartelle autorizzate)')) : ''}`) : ''}
    ${i.dir ? row(T('Dimensione'), `<span class="ds">—</span> <button type="button" class="btn small ds-btn">${esc(T('Calcola'))}</button>`) : row(T('Dimensione'), `${fmtSize(i.size)}${i.size >= 1024 ? ` (${i.size.toLocaleString(LOCALE)} ${B.lang === 'en' ? 'bytes' : 'byte'})` : ''}`)}
    ${row(T('Ultima modifica'), fmtDate(i.mtime))}${row(T('Ultimo accesso'), fmtDate(i.atime))}
    ${row(T('Permessi'), `<span class="perm">${esc(i.perms)}</span> <code>${esc(i.pstr)}</code>`)}
    ${row(T('Proprietario'), esc(i.owner))}${row(T('Gruppo'), esc(i.group))}
    ${row(T('Scrivibile'), i.w ? T('Sì') : esc(T('No (il server lavora come utente «{0}»)', B.proc)))}
    ${canHash ? row(T('Checksum'), `<div class="hash"><button type="button" class="btn small" data-h="md5">MD5</button><button type="button" class="btn small" data-h="sha256">SHA-256</button></div><div class="hash hres"></div>`) : ''}</table>`;
  await modal({ title: T('Proprietà'), body, cls: 'mid', buttons: [{ label: T('Chiudi'), cls: 'primary', value: true }],
    onOpen: ({ body: b }) => {
      $('.cp-path', b).onclick = () => copyText(i.abs).then(() => toast(T('Percorso copiato negli appunti')), e => toast(e.message, 'err'));
      const btn = $('.ds-btn', b);
      if (btn) btn.onclick = () => guard(async () => {
        btn.disabled = true; $('.ds', b).textContent = T('calcolo…');
        const r = await api('dirsize', { path: p });
        $('.ds', b).textContent = T('{0} — {1} file, {2} cartelle', fmtSize(r.size), r.files, r.dirs) + (r.partial ? ' ' + T('(calcolo parziale: cartella molto grande)') : '');
        btn.remove();
      });
      $$('[data-h]', b).forEach(hb => { hb.onclick = () => guard(async () => {
        const out = $('.hres', b);
        out.innerHTML = `<span class="hint" style="margin:0">${esc(T('calcolo…'))}</span>`;
        $$('[data-h]', b).forEach(x => { x.disabled = true; });
        try {
          const r = await api('hash', { path: p, algo: hb.dataset.h });
          out.innerHTML = `<b>${r.algo.toUpperCase()}</b> <code>${esc(r.hash)}</code> <button type="button" class="btn small">${ic('path')} ${esc(T('Copia'))}</button>`;
          $('button', out).onclick = () => copyText(r.hash).then(() => toast(T('Checksum copiato negli appunti')), e => toast(e.message, 'err'));
        } catch (e) { out.innerHTML = ''; throw e; }
        finally { $$('[data-h]', b).forEach(x => { x.disabled = false; }); }
      }); });
    } });
}
async function searchDialog(initial = '') {
  const body = document.createElement('div');
  body.innerHTML = `<div class="srch-form"><input class="inp sq" type="search" placeholder="${esc(T('Nome, parte del nome o es. *.php'))}" spellcheck="false"><button type="button" class="btn primary sgo">${ic('search')} ${esc(T('Cerca'))}</button></div>
    <div class="srch-opts"><label class="chk"><input type="checkbox" class="s-sub" checked> ${esc(T('Anche nelle sottocartelle'))}</label>
    <label class="chk"><input type="checkbox" class="s-cnt"> ${esc(T('Cerca anche dentro i file di testo'))}</label>
    <label class="chk">${esc(T('Mostra'))} <select class="inp s-type"><option value="all">${esc(T('file e cartelle'))}</option><option value="file">${esc(T('solo file'))}</option><option value="dir">${esc(T('solo cartelle'))}</option></select></label></div>
    <div class="hint">${esc(T('Cerca in:'))} <code>${esc(displayPath(S.cwd))}</code></div><div class="srch-res"></div>`;
  $('.sq', body).value = initial;
  let results = [];
  const run = () => guard(async () => {
    const q = $('.sq', body).value.trim();
    if (!q) return;
    const out = $('.srch-res', body);
    out.innerHTML = `<div class="hint"><span class="spin" style="display:inline-block;width:14px;height:14px;border-width:2px;vertical-align:-2px"></span> ${esc(T('Ricerca in corso…'))}</div>`;
    const r = await api('search', { path: S.cwd, q, sub: $('.s-sub', body).checked, content: $('.s-cnt', body).checked, type: $('.s-type', body).value });
    results = r.results.filter(e => P.hidden || !e.name.startsWith('.'));
    if (!results.length) { out.innerHTML = `<p class="hint">${esc(T('Nessun risultato.'))}</p>`; return; }
    out.innerHTML = `<p class="hint">${esc(N(results.length, '{0} risultato', '{0} risultati'))}${r.partial ? ' ' + esc(T('(ricerca interrotta: troppi risultati o cartelle troppo grandi, restringi la ricerca)')) : ''}. ${esc(T('Clicca un risultato per aprirne la cartella.'))}</p>
      <div class="tbl-scroll"><table class="tbl"><thead><tr><th>${esc(T('Nome'))}</th><th>${esc(T('Cartella'))}</th><th class="r">${esc(T('Dimensione'))}</th><th class="r">${esc(T('Modificato'))}</th></tr></thead><tbody>
      ${results.map((e, i) => `<tr class="click" data-i="${i}"><td><span class="nm">${fileIcon(e)}<span class="t">${esc(e.name)}</span></span></td><td class="p">${esc(displayPath(e.parent))}</td><td class="r">${e.dir ? '' : fmtSize(e.size)}</td><td class="r">${fmtDate(e.mtime)}</td></tr>`).join('')}
      </tbody></table></div>`;
  });
  body.addEventListener('keydown', e => { if (e.key === 'Enter' && e.target.matches('.sq')) { e.preventDefault(); e.stopPropagation(); run(); } }, true);
  $('.sgo', body).onclick = run;
  let ctx;
  body.addEventListener('click', e => {
    const tr = e.target.closest('tr[data-i]'); if (!tr) return;
    const it = results[+tr.dataset.i];
    ctx.close(null);
    guard(() => go(it.parent, { select: it.name }));
  });
  const p = modal({ title: T('Cerca'), body, cls: 'wide', buttons: [{ label: T('Chiudi'), value: null }], onOpen: c => { ctx = c; } });
  if (initial) run();
  return p;
}
async function passwd() {
  const body = `<label class="fld">${esc(T('Password attuale'))}<input type="password" class="inp p0" autocomplete="current-password"></label>
    <label class="fld">${esc(T('Nuova password (almeno 8 caratteri)'))}<input type="password" class="inp p1" autocomplete="new-password"></label>
    <label class="fld">${esc(T('Ripeti la nuova password'))}<input type="password" class="inp p2" autocomplete="new-password"></label>`;
  const ok = await modal({ title: T('Cambia password'), body, buttons: [{ label: T('Annulla'), value: null }, { label: T('Salva'), cls: 'primary', onClick: async ({ body: b }) => {
    const p0 = $('.p0', b).value, p1 = $('.p1', b).value, p2 = $('.p2', b).value;
    if (p1.length < 8) { toast(T('La nuova password deve avere almeno 8 caratteri'), 'err'); return false; }
    if (p1 !== p2) { toast(T('Le due password non coincidono'), 'err'); return false; }
    await api('passwd', { current: p0, new: p1 });
    return true;
  } }] });
  if (ok) toast(T('Password cambiata'));
}
function tzList() {
  let list = [];
  try { list = Intl.supportedValuesOf('timeZone'); } catch (e) {}
  if (!list.length) list = ['UTC', 'Europe/London', 'Europe/Lisbon', 'Europe/Rome', 'Europe/Paris', 'Europe/Berlin', 'Europe/Madrid', 'Europe/Athens',
    'Europe/Moscow', 'Asia/Dubai', 'Asia/Kolkata', 'Asia/Shanghai', 'Asia/Tokyo', 'Australia/Sydney', 'America/New_York', 'America/Chicago',
    'America/Denver', 'America/Los_Angeles', 'America/Sao_Paulo'];
  if (!list.includes('UTC')) list.unshift('UTC');
  return list;
}
async function settings() {
  const browserTz = (() => { try { return Intl.DateTimeFormat().resolvedOptions().timeZone; } catch (e) { return ''; } })();
  const seg = (name, opts, cur) => `<div class="seg">${opts.map(([v, l]) => `<label><input type="radio" name="${name}" value="${v}"${String(cur) === String(v) ? ' checked' : ''}>${esc(l)}</label>`).join('')}</div>`;
  const now = Math.floor(Date.now() / 1000);
  const body = document.createElement('div');
  body.innerHTML = `<div class="set-grid">
    <h4>${esc(T('Aspetto'))}</h4>
    <label>${esc(T('Lingua'))}</label>${seg('lang', [['auto', T('Automatica')], ['it', 'Italiano'], ['en', 'English']], P.lang)}
    <label>${esc(T('Tema'))}</label>${seg('theme', [['auto', T('Automatico')], ['light', T('Chiaro')], ['dark', T('Scuro')]], P.theme)}
    <label>${esc(T('Vista'))}</label>${seg('view', [['list', T('Elenco')], ['grid', T('Griglia')]], P.view)}
    <label>${esc(T('File nascosti'))}</label><label class="chk"><input type="checkbox" class="s-hidden"${P.hidden ? ' checked' : ''}> ${esc(T('Mostra i file che iniziano con il punto (es. .htaccess)'))}</label>
    <h4>${esc(T('Data e ora'))}</h4>
    <label>${esc(T('Fuso orario'))}</label><select class="inp s-tz"><option value="">${esc(T('Del browser ({0})', browserTz || '?'))}</option>${tzList().map(z => `<option value="${esc(z)}"${z === P.tz ? ' selected' : ''}>${esc(z === 'UTC' ? 'UTC / GMT' : z)}</option>`).join('')}</select>
    <label>${esc(T('Formato ora'))}</label>${seg('clock', [['24', T('24 ore')], ['12', T('12 ore (AM/PM)')]], P.clock)}
    <label></label><span class="hint s-prev" style="margin:0"></span>
    <h4>${esc(T('Editor'))}</h4>
    <label>${esc(T('Dimensione del testo'))}</label><select class="inp s-font">${[10, 11, 12, 13, 14, 15, 16, 18, 20, 22, 24].map(n => `<option value="${n}"${n === +P.edFont ? ' selected' : ''}>${n} px</option>`).join('')}</select>
    <label>${esc(T('A capo automatico'))}</label><label class="chk"><input type="checkbox" class="s-wrap"${P.edWrap ? ' checked' : ''}> ${esc(T('Attivo all\'apertura dei file'))}</label>
    </div><p class="hint">${esc(T('Le impostazioni valgono per il tuo utente su qualsiasi computer. Il fuso orario del server è {0}.', B.serverTz))}</p>`;
  const val = n => $(`input[name=${n}]:checked`, body).value;
  const prev = () => {
    const o = { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit', hour12: val('clock') === '12' };
    const tz = $('.s-tz', body).value; if (tz) o.timeZone = tz;
    try { $('.s-prev', body).textContent = T('Esempio: {0}', new Intl.DateTimeFormat(LOCALE, o).format(new Date(now * 1000))); } catch (e) {}
  };
  body.addEventListener('change', prev);
  prev();
  const v = await modal({ title: T('Impostazioni'), body, cls: 'mid', focus: '.modal-f .btn.primary', buttons: [
    { label: T('Annulla'), value: null },
    { label: T('Salva'), cls: 'primary', onClick: () => ({ lang: val('lang'), theme: val('theme'), view: val('view'), hidden: $('.s-hidden', body).checked,
      tz: $('.s-tz', body).value, clock: val('clock'), edFont: +$('.s-font', body).value, edWrap: $('.s-wrap', body).checked }) }] });
  if (!v) return;
  const oldLang = B.lang, oldHidden = P.hidden;
  await savePrefs(v);
  const newLang = P.lang === 'auto' ? null : P.lang;
  if ((newLang && newLang !== oldLang) || (P.lang === 'auto' && oldLang !== ((navigator.language || '').toLowerCase().startsWith('it') ? 'it' : 'en'))) {
    if (P.lang === 'auto') document.cookie = `fm_lang=;path=${location.pathname.replace(/[^/]*$/, '')};max-age=0`;
    location.reload();
    return;
  }
  DTF = null;
  applyTheme();
  renderList();
  if (oldHidden !== P.hidden) treeRebuild();
  toast(T('Impostazioni salvate'));
}

/* ---------- editor ---------- */
const MODES = { php: 'php', phtml: 'php', html: 'html', htm: 'html', css: 'css', scss: 'scss', less: 'less', js: 'javascript', mjs: 'javascript',
  cjs: 'javascript', ts: 'typescript', json: 'json', xml: 'xml', svg: 'svg', sql: 'sql', sh: 'sh', bash: 'sh', py: 'python', md: 'markdown',
  ini: 'ini', conf: 'apache_conf', htaccess: 'apache_conf', htpasswd: 'text', yml: 'yaml', yaml: 'yaml', twig: 'twig', vue: 'html', tpl: 'html',
  txt: 'text', log: 'text', csv: 'text', env: 'sh', java: 'java', c: 'c_cpp', h: 'c_cpp', cpp: 'c_cpp', go: 'golang', rs: 'rust', rb: 'ruby', pl: 'perl' };
let aceP = null;
function loadAce() {
  if (window.ace) return Promise.resolve(true);
  if (!aceP) aceP = new Promise(res => {
    const s = document.createElement('script');
    s.src = B.ace + '/ace.js';
    const t = setTimeout(() => res(!!window.ace), 10000);
    s.onload = () => { clearTimeout(t); try { ace.config.set('basePath', B.ace); } catch (e) {} res(!!window.ace); };
    s.onerror = () => { clearTimeout(t); aceP = null; res(false); };
    document.head.append(s);
  });
  return aceP;
}
function plainEditor(area, text, ro, onChange) {
  area.classList.add('plain');
  area.innerHTML = '<div class="gut"></div><textarea spellcheck="false" wrap="off"></textarea>';
  const ta = $('textarea', area), gut = $('.gut', area);
  ta.value = text; ta.readOnly = ro;
  ta.style.fontSize = gut.style.fontSize = P.edFont + 'px';
  let last = -1;
  const lines = () => { const n = ta.value.split('\n').length; if (n === last) return; last = n; let s = ''; for (let i = 1; i <= n; i++) s += i + '\n'; gut.textContent = s; };
  lines();
  ta.addEventListener('input', () => { lines(); onChange(); });
  ta.addEventListener('scroll', () => { gut.scrollTop = ta.scrollTop; });
  ta.addEventListener('keydown', e => { if (e.key === 'Tab' && !ro) { e.preventDefault(); document.execCommand('insertText', false, '    '); } });
  const lh = () => parseFloat(getComputedStyle(ta).lineHeight) || 19;
  return {
    getValue: () => ta.value,
    focus: () => ta.focus(),
    find(q) {
      const low = ta.value.toLowerCase(), ql = q.toLowerCase();
      let j = low.indexOf(ql, ta.selectionEnd);
      if (j < 0) j = low.indexOf(ql);
      if (j < 0) return false;
      ta.focus(); ta.setSelectionRange(j, j + q.length);
      ta.scrollTop = Math.max(0, (ta.value.slice(0, j).split('\n').length - 5) * lh());
      return true;
    },
    gotoLine(n) {
      const ls = ta.value.split('\n'); n = Math.max(1, Math.min(n, ls.length));
      const pos = ls.slice(0, n - 1).reduce((s, l) => s + l.length + 1, 0);
      ta.focus(); ta.setSelectionRange(pos, pos); ta.scrollTop = Math.max(0, (n - 5) * lh());
    },
    setWrap(w) { ta.setAttribute('wrap', w ? 'soft' : 'off'); gut.style.display = w ? 'none' : ''; },
    pos() { const b = ta.value.slice(0, ta.selectionStart).split('\n'); return [b.length, b[b.length - 1].length + 1]; }
  };
}
async function openEditor(path) {
  let r;
  try { r = await withBusy(T('Apertura del file…'), () => api('read', { path })); }
  catch (e) {
    if (/file di testo|text file|troppo grande|too large/.test(e.message)) {
      if (await confirmBox(T('Impossibile aprire nell\'editor'), esc(e.message) + '<br><br>' + esc(T('Vuoi scaricare il file?')), T('Scarica'))) download([path]);
      return;
    }
    throw e;
  }
  const hasAce = await withBusy(T('Caricamento dell\'editor…'), loadAce);
  const name = baseOf(path);
  const ext = (name.lastIndexOf('.') > 0 ? name.slice(name.lastIndexOf('.') + 1) : name.replace(/^\./, '')).toLowerCase();
  const ro = !r.writable;
  const body = document.createElement('div');
  body.style.cssText = 'display:flex;flex-direction:column;flex:1;min-height:0';
  body.innerHTML = `<div class="ed-bar"><span class="ed-info">${esc(displayPath(path))}</span>
    <span class="badge">${esc(r.enc)}${r.bom ? ' + BOM' : ''}</span>${ro ? `<span class="badge warn">${esc(T('Sola lettura'))}</span>` : ''}
    ${hasAce ? '' : `<span class="badge warn" title="${esc(T('Il browser non ha potuto scaricare l\'editor avanzato da internet'))}">${esc(T('Editor semplice'))}</span>`}
    <span class="ed-state"></span><span class="sp"></span>
    <label class="chk"><input type="checkbox" class="ed-wrap"${P.edWrap ? ' checked' : ''}> ${esc(T('A capo automatico'))}</label>
    <button type="button" class="btn small ed-find">${ic('search')} ${esc(T('Cerca'))}</button>
    <button type="button" class="btn small ed-goto">${esc(T('Vai alla riga'))}</button>
    <button type="button" class="btn small primary ed-save"${ro ? ' disabled' : ''}>${ic('save')} ${esc(T('Salva'))}</button></div>
    <div class="ed-area"></div><div class="ed-status"></div>`;
  let ed, dirty = false, mtime = r.mtime, changed = false, onSaveKey = null;
  const setDirty = v => { dirty = v; S.editorDirty = v; $('.ed-state', body).textContent = v ? '● ' + T('Modifiche non salvate') : ''; };
  const save = async (force = false) => {
    if (ro) return false;
    try {
      const res = await api('save', { path, content: ed.getValue(), mtime, enc: r.enc, bom: r.bom, force });
      if (res.conflict) {
        if (await confirmBox(T('File modificato da qualcun altro'), esc(T('Dopo che lo hai aperto, il file è stato modificato da un altro programma o utente.')) + '<br>' + esc(T('Vuoi sovrascriverlo con la tua versione?')), T('Sovrascrivi'), true)) return save(true);
        return false;
      }
      mtime = res.mtime; changed = true; setDirty(false);
      toast(T('File salvato'));
      return true;
    } catch (e) { if (e.message !== 'Sessione scaduta') toast(e.message, 'err'); return false; }
  };
  const status = () => {
    const [l, c] = hasAce ? [ed.getCursorPosition().row + 1, ed.getCursorPosition().column + 1] : ed.pos();
    $('.ed-status', body).textContent = T('Riga {0}, colonna {1}', l, c) + (hasAce ? ' — ' + N(ed.session.getLength(), '{0} riga', '{0} righe') : '') + ' — ' + T('Ctrl+S per salvare');
  };
  S.editorOpen = true;
  await modal({ title: name, body, cls: 'editor', escClose: false,
    beforeClose: async () => {
      if (!dirty) return true;
      const c = await modal({ title: T('Modifiche non salvate'), body: `<div class="msg">${T('Il file {0} contiene modifiche non salvate.', `<b>${esc(name)}</b>`)}</div>`,
        buttons: [{ label: T('Annulla'), value: null }, { label: T('Chiudi senza salvare'), cls: 'danger', value: 'discard' }].concat(ro ? [] : [{ label: T('Salva e chiudi'), cls: 'primary', value: 'save' }]) });
      if (c === 'save') return await save();
      if (c !== 'discard') setTimeout(() => ed && ed.focus(), 30);
      return c === 'discard';
    },
    onOpen: () => {
      const area = $('.ed-area', body);
      if (hasAce) {
        ed = ace.edit(area, { mode: 'ace/mode/' + (MODES[ext] || 'text'), theme: themeNow() === 'dark' ? 'ace/theme/tomorrow_night' : 'ace/theme/chrome',
          fontSize: +P.edFont || 14, showPrintMargin: false, useWorker: false, tabSize: 4, readOnly: ro, wrap: !!P.edWrap, scrollPastEnd: 0.3, newLineMode: 'auto' });
        ed.session.setValue(r.content);
        ed.session.getUndoManager().reset();
        ed.on('change', () => { if (!dirty) setDirty(true); });
        ed.selection.on('changeCursor', status);
        S.ed = ed;
        setTimeout(() => { ed.resize(); ed.focus(); }, 50);
      } else {
        ed = plainEditor(area, r.content, ro, () => { if (!dirty) setDirty(true); });
        if (P.edWrap) ed.setWrap(true);
        area.addEventListener('keyup', status); area.addEventListener('click', status);
        setTimeout(() => ed.focus(), 50);
      }
      status();
      onSaveKey = e => {
        if (!(e.ctrlKey || e.metaKey) || e.key.toLowerCase() !== 's' || e.altKey) return;
        e.preventDefault(); e.stopPropagation();
        if (body.closest('.modal-ov') === $$('.modal-ov').pop()) save();
      };
      document.addEventListener('keydown', onSaveKey, true);
      $('.ed-save', body).onclick = () => save();
      $('.ed-wrap', body).onchange = e => { hasAce ? ed.session.setUseWrapMode(e.target.checked) : ed.setWrap(e.target.checked); };
      $('.ed-find', body).onclick = async () => {
        if (hasAce) { ed.execCommand('find'); return; }
        const q = await askText(T('Cerca nel testo'), T('Testo da cercare'), '', T('Cerca'));
        if (q && !ed.find(q)) toast(T('Testo non trovato'), 'warn');
      };
      $('.ed-goto', body).onclick = async () => {
        if (hasAce) { ed.execCommand('gotoline'); return; }
        const n = await askText(T('Vai alla riga'), T('Numero di riga'), '', T('Vai'));
        if (n && +n > 0) ed.gotoLine(+n);
      };
    } });
  S.editorOpen = false; S.editorDirty = false; S.ed = null;
  if (onSaveKey) document.removeEventListener('keydown', onSaveKey, true);
  if (hasAce && ed) ed.destroy();
  if (changed) reload();
}

/* ---------- anteprime ---------- */
function preview(e) {
  const path = join(S.cwd, e.name);
  const url = '?a=view&p=' + encodeURIComponent(path);
  if (e.kind === 'image') return imageViewer(e);
  let html;
  if (e.kind === 'pdf') html = `<iframe class="pv-frame" src="${esc(url)}" title="PDF"></iframe>`;
  else if (e.kind === 'audio') html = `<div style="flex:1;display:flex;padding:30px"><audio controls class="pv-media" src="${esc(url)}"></audio></div>`;
  else if (e.kind === 'video') html = `<div style="flex:1;display:flex;background:#111;min-height:0"><video controls class="pv-media" src="${esc(url)}"></video></div>`;
  else html = `<pre class="pv-text">${esc(T('Caricamento…'))}</pre>`;
  modal({ title: e.name, body: html, cls: 'big',
    buttons: [{ label: T('Scarica'), html: ic('download') + ' ' + esc(T('Scarica')), onClick: () => { download([path]); return false; } }]
      .concat(isEditable(e) ? [{ label: T('Modifica'), html: ic('edit') + ' ' + esc(T('Modifica')), value: 'edit' }] : [])
      .concat([{ label: T('Chiudi'), cls: 'primary', value: true }]),
    onOpen: async ({ body }) => {
      if (['pdf', 'audio', 'video'].includes(e.kind)) return;
      const pre = $('pre', body);
      try {
        const r = await fetch(url, { credentials: 'same-origin' });
        if (!r.ok) throw new Error();
        const t = await r.text();
        pre.textContent = t.length > 3e6 ? t.slice(0, 3e6) + '\n\n' + T('… (anteprima troncata)') : t;
      } catch (x) { pre.textContent = T('Impossibile caricare l\'anteprima.'); }
    } }).then(v => { if (v === 'edit') guard(() => openEditor(path)); });
}
function imageViewer(e) {
  const imgs = S.view.filter(x => x.kind === 'image' && !x.denied && !x.broken);
  let idx = Math.max(0, imgs.findIndex(x => x.name === e.name));
  let scale = null;
  const body = document.createElement('div');
  body.className = 'iv';
  body.innerHTML = `<div class="iv-bar"><button type="button" class="btn small" data-z="prev" title="${esc(T('Precedente (←)'))}">${ic('chev-l')}</button>
    <span class="iv-name"></span><button type="button" class="btn small" data-z="next" title="${esc(T('Successiva (→)'))}">${ic('chev')}</button><span class="sp"></span>
    <button type="button" class="btn small" data-z="out" title="${esc(T('Riduci'))}">−</button><span class="iv-pct"></span><button type="button" class="btn small" data-z="in" title="${esc(T('Ingrandisci'))}">+</button>
    <button type="button" class="btn small" data-z="fit">${esc(T('Adatta'))}</button><button type="button" class="btn small" data-z="one">100%</button>
    <button type="button" class="btn small" data-z="dl">${ic('download')} ${esc(T('Scarica'))}</button></div><div class="iv-stage"><img alt=""></div>`;
  const img = $('img', body);
  const cur = () => scale ?? (img.naturalWidth ? img.clientWidth / img.naturalWidth : 1);
  const apply = () => {
    if (scale === null) { img.classList.add('fit'); img.style.width = ''; }
    else { img.classList.remove('fit'); img.style.width = Math.round(img.naturalWidth * scale) + 'px'; }
    requestAnimationFrame(() => { $('.iv-pct', body).textContent = Math.round(cur() * 100) + '%'; });
  };
  const show = () => {
    const it = imgs[idx];
    scale = null;
    $('.iv-name', body).textContent = T('{0}  ({1} di {2})', it.name, idx + 1, imgs.length);
    img.onload = () => { apply(); $('.iv-name', body).title = `${it.name} — ${img.naturalWidth}×${img.naturalHeight} px, ${fmtSize(it.size)}`; };
    img.onerror = () => { $('.iv-pct', body).textContent = T('errore'); };
    img.src = '?a=view&p=' + encodeURIComponent(join(S.cwd, it.name));
    $('[data-z=prev]', body).disabled = imgs.length < 2;
    $('[data-z=next]', body).disabled = imgs.length < 2;
  };
  const zoom = f => { scale = Math.max(0.05, Math.min(16, cur() * f)); apply(); };
  body.addEventListener('click', ev => {
    const b = ev.target.closest('[data-z]');
    if (ev.target === img) { scale = scale === null ? 1 : null; apply(); return; }
    if (!b) return;
    const z = b.dataset.z;
    if (z === 'prev') { idx = (idx - 1 + imgs.length) % imgs.length; show(); }
    else if (z === 'next') { idx = (idx + 1) % imgs.length; show(); }
    else if (z === 'in') zoom(1.25);
    else if (z === 'out') zoom(0.8);
    else if (z === 'fit') { scale = null; apply(); }
    else if (z === 'one') { scale = 1; apply(); }
    else if (z === 'dl') download([join(S.cwd, imgs[idx].name)]);
  });
  $('.iv-stage', body).addEventListener('wheel', ev => { if (ev.ctrlKey) { ev.preventDefault(); zoom(ev.deltaY < 0 ? 1.15 : 0.87); } }, { passive: false });
  const onKey = ev => {
    if (ev.key === 'ArrowLeft') { $('[data-z=prev]', body).click(); }
    else if (ev.key === 'ArrowRight') { $('[data-z=next]', body).click(); }
    else if (ev.key === '+') zoom(1.25);
    else if (ev.key === '-') zoom(0.8);
  };
  document.addEventListener('keydown', onKey);
  modal({ title: T('Anteprima immagine'), body, cls: 'big', onOpen: show }).then(() => document.removeEventListener('keydown', onKey));
}

/* ---------- caricamento file ---------- */
const UP = { cancel: false, xhr: null };
const normRel = r => r.split('/').filter(s => s && s !== '.').join('/');
async function startUpload(list, dest = S.cwd) {
  list = list.map(x => ({ file: x.file, rel: normRel(x.rel) })).filter(x => x.rel);
  if (!list.length) return;
  if (S.uploading) { toast(T('Attendi la fine del caricamento in corso'), 'warn'); return; }
  if (B.readonly || (dest === S.cwd && !can('upload'))) { toast(T('Non puoi caricare file in questa cartella'), 'err'); return; }
  const chk = await withBusy(T('Controllo dei file…'), () => api('upload_check', { dest, files: list.map(x => ({ rel: x.rel, size: x.file.size })) }));
  const rej = new Map(chk.rejected.map(r => [r.rel, r.why]));
  if (chk.rejected.length) {
    await alertBox(T('Alcuni file non verranno caricati'), `<ul class="errs">${chk.rejected.slice(0, 200).map(r => `<li><b>${esc(r.rel)}</b>: ${esc(r.why)}</li>`).join('')}</ul>`);
  }
  let res = {};
  const conf = new Set(chk.conflicts.map(c => c.path));
  if (chk.conflicts.length) {
    const d = await conflictDialog({ title: T('File già presenti'),
      intro: T('{0} file esistono già in {1}. Scegli se sostituirli, caricarli con un nome nuovo (es. «foto (1).jpg») o saltarli.', `<b>${chk.conflicts.length}</b>`, `<b>${esc(displayPath(dest))}</b>`),
      items: chk.conflicts, choices: ['overwrite', 'rename', 'skip'] });
    if (!d) { toast(T('Caricamento annullato'), 'warn'); return; }
    res = d.res;
  }
  const jobs = [];
  for (const x of list) {
    if (rej.has(x.rel)) continue;
    let mode = 'new';
    if (conf.has(x.rel)) { mode = res[x.rel] || 'skip'; if (mode === 'skip') continue; }
    jobs.push({ file: x.file, rel: x.rel, mode, dest });
  }
  if (!jobs.length) { toast(T('Nessun file da caricare'), 'warn'); return; }
  await runUploads(jobs, chk.chunk);
}
function xhrPost(url, fd, onProg) {
  return new Promise((resolve, reject) => {
    const x = new XMLHttpRequest();
    UP.xhr = x;
    x.open('POST', url);
    x.setRequestHeader('X-FM-Token', B.token);
    x.upload.onprogress = e => onProg && onProg(e.loaded, e.total);
    x.onload = () => {
      if (x.status === 401) { sessionExpired(); return reject(Object.assign(new Error('Sessione scaduta'), { fatal: true })); }
      let j; try { j = JSON.parse(x.responseText); } catch (e) {
        return reject(Object.assign(new Error(x.status === 413 ? T('Blocco troppo grande per il server web (limite di upload)') : T('Risposta non valida dal server (HTTP {0})', x.status)), { fatal: x.status === 413 }));
      }
      j.ok ? resolve(j) : reject(Object.assign(new Error(j.error || T('Errore')), { fatal: true }));
    };
    x.onerror = () => reject(new Error(T('Errore di rete')));
    x.onabort = () => reject(Object.assign(new Error(T('Annullato')), { fatal: true, aborted: true }));
    x.send(fd);
  });
}
async function uploadOne(j, chunk, prog) {
  const id = randHex(16), size = j.file.size;
  let offset = 0;
  do {
    const end = Math.min(size, offset + chunk), blob = j.file.slice(offset, end), last = end >= size;
    let tries = 0;
    for (;;) {
      if (UP.cancel) throw Object.assign(new Error(T('Annullato')), { aborted: true });
      const fd = new FormData();
      fd.append('token', B.token); fd.append('dest', j.dest); fd.append('rel', j.rel); fd.append('id', id);
      fd.append('offset', String(offset)); fd.append('size', String(size)); fd.append('last', last ? '1' : ''); fd.append('mode', j.mode);
      fd.append('chunk', blob, 'blob');
      try {
        const r = await xhrPost('?api=upload', fd, (l, t) => prog(offset + Math.min(blob.size, l * blob.size / (t || 1))));
        if (r.name) j.saved = r.name;
        break;
      } catch (e) {
        if (e.fatal || e.aborted || ++tries > 3) throw e;
        await new Promise(r => setTimeout(r, 1000 * tries));
      }
    }
    offset = end;
    prog(offset);
  } while (offset < size);
}
async function runUploads(jobs, chunk) {
  S.uploading = true; UP.cancel = false;
  const total = jobs.reduce((s, j) => s + j.file.size, 0) || 1;
  const panel = $('#upanel'), list = $('#up-list'), btn = $('#up-btn');
  panel.hidden = false;
  btn.textContent = T('Annulla');
  btn.onclick = () => { UP.cancel = true; if (UP.xhr) UP.xhr.abort(); };
  list.innerHTML = jobs.map((j, i) => `<div class="urow" data-i="${i}"><div class="un"><span title="${esc(j.rel)}">${esc(j.rel)}</span><span class="us">${esc(T('in attesa'))}</span></div><div class="bar"><i></i></div></div>`).join('');
  let doneBytes = 0, ok = 0;
  const errs = [];
  const title = () => { $('#up-title').textContent = T('Caricamento: {0} di {1}', ok, jobs.length); };
  title();
  for (let i = 0; i < jobs.length; i++) {
    const j = jobs[i], row = $(`.urow[data-i="${i}"]`, list), bar = $('.bar i', row), st = $('.us', row);
    if (UP.cancel) { st.textContent = T('annullato'); continue; }
    st.textContent = '0%';
    if (i > 3) row.scrollIntoView({ block: 'nearest' });
    try {
      await uploadOne(j, chunk, done => {
        const p = j.file.size ? done / j.file.size : 1;
        bar.style.width = (p * 100).toFixed(1) + '%';
        st.textContent = Math.floor(p * 100) + '%';
        $('#up-bar').style.width = ((doneBytes + done) / total * 100).toFixed(1) + '%';
      });
      ok++;
      row.querySelector('.bar').classList.add('ok');
      st.textContent = j.saved && j.saved !== baseOf(j.rel) ? T('fatto (salvato come {0})', j.saved) : (j.mode === 'overwrite' ? T('sostituito') : T('fatto'));
    } catch (e) {
      row.classList.add('err'); row.querySelector('.bar').classList.add('err');
      st.textContent = e.aborted ? T('annullato') : e.message;
      if (!e.aborted) errs.push(j.rel + ': ' + e.message);
      if (e.message === 'Sessione scaduta') UP.cancel = true;
    }
    doneBytes += j.file.size;
    title();
  }
  $('#up-bar').style.width = '100%';
  $('#up-title').textContent = UP.cancel ? T('Caricamento interrotto: {0} di {1} caricati', ok, jobs.length) : T('Caricati {0} di {1} file', ok, jobs.length);
  btn.textContent = T('Chiudi');
  btn.onclick = () => { panel.hidden = true; };
  S.uploading = false; UP.xhr = null;
  if (!errs.length && !UP.cancel) setTimeout(() => { if (!S.uploading) panel.hidden = true; }, 4000);
  if (errs.length) toast(T('{0} file non caricati: vedi il pannello di caricamento', errs.length), 'err');
  const dest = jobs[0].dest;
  await guard(() => reload(S.cwd === dest ? jobs.filter(j => j.saved && !j.rel.includes('/')).map(j => j.saved) : undefined));
  treeRefresh(dest);
  if (dest !== S.cwd) treeRefresh(S.cwd);
}
async function collectDrop(dt) {
  const items = Array.from(dt.items || []).filter(i => i.kind === 'file');
  const entries = items.map(i => (i.webkitGetAsEntry ? i.webkitGetAsEntry() : null));
  const files = Array.from(dt.files || []);
  if (!entries.length || entries.every(x => !x)) return files.map(f => ({ file: f, rel: f.name }));
  const out = [];
  const readAll = rd => new Promise((res, rej) => rd.readEntries(res, rej));
  const walk = async (ent, pre) => {
    if (ent.isFile) { const f = await new Promise((res, rej) => ent.file(res, rej)); out.push({ file: f, rel: pre + f.name }); }
    else if (ent.isDirectory) {
      const rd = ent.createReader();
      let batch;
      do { batch = await readAll(rd); for (const c of batch) await walk(c, pre + ent.name + '/'); } while (batch.length);
    }
  };
  for (const e of entries) if (e) await walk(e, '');
  return out;
}

/* ---------- comandi ---------- */
const ACT = {
  open: () => openEntry(selEntries()[0]),
  newfile: () => guard(async () => {
    const n = await askText(T('Nuovo file'), T('Nome del nuovo file'), T('nuovo-file.txt'), T('Crea'), true);
    if (!n) return;
    await api('mkfile', { path: S.cwd, name: n });
    await reload([n]); toast(T('File creato'));
  }),
  newdir: () => guard(async () => {
    const n = await askText(T('Nuova cartella'), T('Nome della nuova cartella'), T('nuova-cartella'), T('Crea'));
    if (!n) return;
    await api('mkdir', { path: S.cwd, name: n });
    await reload([n]); treeRefresh(S.cwd); toast(T('Cartella creata'));
  }),
  upload: ev => {
    const b = ev && ev.currentTarget ? ev.currentTarget.getBoundingClientRect() : { left: 100, bottom: 100 };
    showMenu(b.left, b.bottom + 4, [['upfiles', 'upload', T('Carica file…')], ['upfolder', 'newdir', T('Carica una cartella…')]]);
  },
  upfiles: () => $('#up-files').click(),
  upfolder: () => $('#up-folder').click(),
  download: () => download(selPaths()),
  copy: () => { S.clip = { mode: 'copy', items: selPaths() }; refreshSel(); toast(N(S.clip.items.length, '{0} elemento copiato: apri la cartella di destinazione e premi Incolla', '{0} elementi copiati: apri la cartella di destinazione e premi Incolla')); },
  cut: () => { S.clip = { mode: 'cut', items: selPaths() }; refreshSel(); toast(N(S.clip.items.length, '{0} elemento tagliato: apri la cartella di destinazione e premi Incolla', '{0} elementi tagliati: apri la cartella di destinazione e premi Incolla')); },
  paste: () => guard(() => transfer(S.clip.mode === 'copy' ? 'copy' : 'move', S.clip.items, S.cwd)),
  copyto: () => guard(async () => { const items = selPaths(); const d = await pickFolder(T('Copia in…'), T('Copia qui')); if (d) await transfer('copy', items, d); }),
  moveto: () => guard(async () => { const items = selPaths(); const d = await pickFolder(T('Sposta in…'), T('Sposta qui')); if (d) await transfer('move', items, d); }),
  rename: () => guard(async () => {
    const e = selEntries()[0];
    const n = await askText(T('Rinomina'), T('Nuovo nome'), e.name, T('Rinomina'), !e.dir);
    if (!n || n === e.name) return;
    const old = join(S.cwd, e.name);
    await api('rename', { path: old, name: n });
    if (S.clip) S.clip = null;
    if (e.dir && P.favs.some(f => f === old || f.startsWith(old + '/'))) {
      await savePrefs({ favs: P.favs.map(f => f === old ? join(S.cwd, n) : f.startsWith(old + '/') ? join(S.cwd, n) + f.slice(old.length) : f) });
    }
    await reload([n]); if (e.dir) treeRefresh(S.cwd);
    toast(T('Rinominato'));
  }),
  duplicate: () => guard(duplicate),
  edit: () => guard(() => openEditor(selPaths()[0])),
  view: () => preview(selEntries()[0]),
  zipview: () => guard(() => zipView(selPaths()[0])),
  delete: () => guard(async () => {
    const es = selEntries();
    const dirs = es.filter(e => e.dir && !e.link).length;
    const list = es.slice(0, 12).map(e => `<li>${esc(e.name)}${e.dir && !e.link ? ' <small>' + esc(T('(cartella con tutto il contenuto)')) + '</small>' : ''}</li>`).join('') + (es.length > 12 ? `<li>${esc(T('… e altri {0}', es.length - 12))}</li>` : '');
    const q = es.length === 1 ? T('Vuoi eliminare definitivamente questo elemento?') : T('Vuoi eliminare definitivamente questi {0} elementi?', es.length);
    const ok = await confirmBox(T('Conferma eliminazione'), `${esc(q)}<ul class="errs">${list}</ul>${dirs ? `<p class="hint warn">${esc(T('Le cartelle vengono eliminate insieme a tutto il loro contenuto.'))}</p>` : ''}<p class="hint">${esc(T('L\'operazione non può essere annullata.'))}</p>`, T('Elimina'), true);
    if (!ok) return;
    const paths = selPaths();
    const r = await withBusy(T('Eliminazione in corso…'), () => api('delete', { items: paths }));
    report(T('Eliminati: {0}', r.done), r);
    const favs = P.favs.filter(f => !paths.some(p => f === p || f.startsWith(p + '/')));
    if (favs.length !== P.favs.length) { await savePrefs({ favs }); renderFavs(); }
    await reload([]); if (dirs) treeRefresh(S.cwd);
  }),
  zip: () => guard(compress),
  unzip: () => guard(() => extract(selPaths()[0])),
  perms: () => guard(permsDialog),
  props: () => guard(props),
  copypath: () => { const e = selEntries()[0]; copyText(displayPath(join(S.cwd, e.name))).then(() => toast(T('Percorso copiato negli appunti')), err => toast(err.message, 'err')); },
  favadd: () => guard(() => toggleFav(join(S.cwd, selEntries()[0].name), true)),
  favdel: () => guard(() => toggleFav(join(S.cwd, selEntries()[0].name), false)),
  selall: () => { S.sel = S.sel.size === S.view.length ? new Set() : new Set(S.view.map(e => e.name)); refreshSel(); },
  refresh: () => guard(async () => { await reload(); treeRefresh(S.cwd); }),
  settings: () => guard(settings),
  passwd: () => guard(passwd),
  logout: () => guard(async () => {
    if (S.uploading && !confirm(T('È in corso un caricamento: uscire comunque?'))) return;
    await api('logout'); S.uploading = false; location.reload();
  }),
};
function act(a, ev) { hideMenu(); if (ACT[a] && can(a)) ACT[a](ev); }

/* ---------- eventi ---------- */
function init() {
  applyTheme();
  $('#toolbar').addEventListener('click', e => { const b = e.target.closest('[data-act]'); if (b && !b.disabled) { e.stopPropagation(); act(b.dataset.act, { currentTarget: b }); } });
  $('#ctx').addEventListener('click', e => { const b = e.target.closest('[data-act]'); if (b && !b.disabled) act(b.dataset.act); });
  document.addEventListener('mousedown', e => { if (!e.target.closest('#ctx')) hideMenu(); });
  window.addEventListener('blur', hideMenu);
  window.addEventListener('resize', hideMenu);

  const wrap = $('#listwrap');
  wrap.addEventListener('click', e => {
    const el = e.target.closest('[data-n]');
    if (!el) { if (!e.target.closest('thead') && S.sel.size) { S.sel.clear(); refreshSel(); } return; }
    const n = el.dataset.n;
    if (e.target.matches('input[type=checkbox]')) { S.sel.has(n) ? S.sel.delete(n) : S.sel.add(n); S.anchor = n; refreshSel(); return; }
    if (e.shiftKey && S.anchor) { if (!(e.ctrlKey || e.metaKey)) S.sel.clear(); selectRange(S.anchor, n); }
    else if (e.ctrlKey || e.metaKey) { S.sel.has(n) ? S.sel.delete(n) : S.sel.add(n); S.anchor = n; }
    else { S.sel = new Set([n]); S.anchor = n; }
    refreshSel();
  });
  wrap.addEventListener('dblclick', e => {
    const el = e.target.closest('[data-n]'); if (!el || e.target.matches('input')) return;
    S.sel = new Set([el.dataset.n]); refreshSel();
    openEntry(byName(el.dataset.n));
  });
  wrap.addEventListener('contextmenu', e => {
    e.preventDefault();
    const el = e.target.closest('[data-n]');
    if (el) {
      if (!S.sel.has(el.dataset.n)) { S.sel = new Set([el.dataset.n]); S.anchor = el.dataset.n; refreshSel(); }
      showMenu(e.clientX, e.clientY, itemMenu());
    } else {
      if (S.sel.size) { S.sel.clear(); refreshSel(); }
      showMenu(e.clientX, e.clientY, bgMenu());
    }
  });
  wrap.addEventListener('error', e => {
    if (e.target.tagName === 'IMG' && e.target.closest('.card')) {
      const card = e.target.closest('.card'), en = byName(card.dataset.n);
      if (en) e.target.parentElement.innerHTML = fileIcon(en);
    }
  }, true);
  $('#chk-all').addEventListener('change', e => { S.sel = e.target.checked ? new Set(S.view.map(x => x.name)) : new Set(); refreshSel(); });
  $$('#list thead th[data-k]').forEach(th => th.addEventListener('click', () => {
    const k = th.dataset.k;
    S.sort = { k, d: S.sort.k === k ? -S.sort.d : (k === 'mtime' || k === 'size' ? -1 : 1) };
    try { localStorage.setItem('fm-sort', JSON.stringify(S.sort)); } catch (e) {}
    renderList();
  }));
  const ss = $('#sortsel');
  ss.innerHTML = [['name', T('Nome')], ['size', T('Dimensione')], ['type', T('Tipo')], ['mtime', T('Ultima modifica')]]
    .map(([k, l]) => `<option value="${k}:1">${esc(l)} ▲</option><option value="${k}:-1">${esc(l)} ▼</option>`).join('');
  ss.addEventListener('change', () => {
    const [k, d] = ss.value.split(':');
    S.sort = { k, d: +d };
    try { localStorage.setItem('fm-sort', JSON.stringify(S.sort)); } catch (e) {}
    renderList();
  });
  $('#crumbs').addEventListener('click', e => { const a = e.target.closest('a[data-p]'); if (a) { e.preventDefault(); guard(() => go(a.dataset.p)); } });
  $('#btn-up').addEventListener('click', () => guard(() => go(parentOf(S.cwd), { select: baseOf(S.cwd) })));
  $('#btn-refresh').addEventListener('click', () => act('refresh'));
  $('#btn-view').addEventListener('click', () => guard(async () => { P.view = P.view === 'grid' ? 'list' : 'grid'; renderList(); await savePrefs({ view: P.view }); }));
  $('#btn-fav').addEventListener('click', () => guard(() => toggleFav(S.cwd, !P.favs.includes(S.cwd))));
  $('#favs').addEventListener('click', e => {
    const li = e.target.closest('li[data-i]'); if (!li) return;
    const p = P.favs[+li.dataset.i];
    if (e.target.closest('button')) { guard(() => toggleFav(p, false)); return; }
    guard(async () => { try { await go(p); } catch (err) { toast(err.message, 'err'); } });
  });
  const flt = $('#filter');
  flt.addEventListener('input', () => setFilter(flt.value));
  flt.addEventListener('keydown', e => {
    if (e.key === 'Escape') { e.preventDefault(); setFilter(''); flt.blur(); }
    else if (e.key === 'Enter' || e.key === 'ArrowDown') { e.preventDefault(); flt.blur(); if (S.view.length) { S.sel = new Set([S.view[0].name]); S.anchor = S.view[0].name; refreshSel(); } }
  });
  $('#filter-x').addEventListener('click', () => { setFilter(''); flt.focus(); });
  $('#btn-tree').addEventListener('click', () => document.body.classList.toggle('tree-open'));
  bindTree($('#tree'), li => { guard(() => go(li.dataset.p)); });
  $('#btn-user').addEventListener('click', e => {
    e.stopPropagation();
    const r = e.currentTarget.getBoundingClientRect();
    showMenu(r.right - 230, r.bottom + 4, [['settings', 'gear', T('Impostazioni')], ['passwd', 'key', T('Cambia password')], '-', ['logout', 'logout', T('Esci')]]);
  });
  $('#q').addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); const v = e.target.value.trim(); e.target.value = ''; e.target.blur(); guard(() => searchDialog(v)); } });

  $('#up-files').addEventListener('change', e => { const l = Array.from(e.target.files).map(f => ({ file: f, rel: f.name })); e.target.value = ''; guard(() => startUpload(l)); });
  $('#up-folder').addEventListener('change', e => { const l = Array.from(e.target.files).map(f => ({ file: f, rel: f.webkitRelativePath || f.name })); e.target.value = ''; guard(() => startUpload(l)); });

  /* trascinamento: file dal computer (caricamento) ed elementi interni (sposta / copia) */
  const DT_FM = 'application/x-fm-items';
  const drop = $('#drop');
  let dragItems = null, hl = null;
  const types = e => Array.from((e.dataTransfer && e.dataTransfer.types) || []);
  const isFiles = e => types(e).includes('Files') && !types(e).includes(DT_FM);
  const isInternal = e => types(e).includes(DT_FM);
  const copyKey = e => e.ctrlKey || e.altKey;
  const setHL = el => { if (hl === el) return; if (hl) hl.classList.remove('drop-target'); hl = el; if (el) el.classList.add('drop-target'); };
  const endDrag = () => { setHL(null); drop.hidden = true; };
  function dropTarget(e) {
    const t = e.target && e.target.closest ? e.target : null;
    if (!t) return null;
    const it = t.closest('#listwrap [data-n]');
    if (it) {
      const en = byName(it.dataset.n);
      return en && en.dir && !en.denied && !en.broken ? { el: it, path: S.top ? '/' + en.name : join(S.cwd, en.name), w: en.w } : null;
    }
    const tn = t.closest('#tree .tn');
    if (tn) return { el: tn, path: tn.parentElement.dataset.p, w: true };
    const fv = t.closest('#favs li[data-i]');
    if (fv) return { el: fv, path: P.favs[+fv.dataset.i], w: true };
    const cr = t.closest('#crumbs a[data-p]');
    if (cr) return { el: cr, path: cr.dataset.p, w: true };
    return null;
  }
  function validFor(path, items) {
    if (!path || (B.multi && path === '/') || B.readonly) return false;
    if (!items || !items.length) return true;
    if (items.some(it => path === it || path.startsWith(it + '/'))) return false;
    return !items.every(it => parentOf(it) === path);
  }
  wrap.addEventListener('dragstart', e => {
    const el = e.target.closest && e.target.closest('[data-n]');
    if (!el || S.top) { e.preventDefault(); return; }
    if (!S.sel.has(el.dataset.n)) { S.sel = new Set([el.dataset.n]); S.anchor = el.dataset.n; refreshSel(); }
    dragItems = selPaths();
    e.dataTransfer.setData(DT_FM, JSON.stringify(dragItems));
    e.dataTransfer.setData('text/plain', dragItems.map(baseOf).join('\n'));
    e.dataTransfer.effectAllowed = 'copyMove';
    const g = document.createElement('div');
    g.className = 'drag-ghost';
    g.textContent = dragItems.length === 1 ? baseOf(dragItems[0]) : N(dragItems.length, '{0} elemento', '{0} elementi');
    document.body.append(g);
    try { e.dataTransfer.setDragImage(g, -12, -12); } catch (x) {}
    setTimeout(() => g.remove(), 0);
    hideMenu();
  });
  wrap.addEventListener('dragend', () => { dragItems = null; endDrag(); });
  document.addEventListener('dragover', e => {
    if (isInternal(e)) {
      const t = dropTarget(e);
      if (t && validFor(t.path, dragItems)) {
        e.preventDefault();
        e.dataTransfer.dropEffect = copyKey(e) ? 'copy' : 'move';
        setHL(t.el);
      } else { setHL(null); }
      return;
    }
    if (!isFiles(e)) return;
    e.preventDefault();
    const t = dropTarget(e);
    if (t && t.w !== false && validFor(t.path, null)) {
      e.dataTransfer.dropEffect = 'copy'; setHL(t.el); drop.hidden = true;
    } else if (e.target.closest && e.target.closest('#listwrap') && can('upload')) {
      e.dataTransfer.dropEffect = 'copy'; setHL(null); drop.hidden = false;
    } else {
      e.dataTransfer.dropEffect = 'none'; setHL(null); drop.hidden = true;
    }
  });
  document.addEventListener('dragleave', e => { if (!e.relatedTarget) endDrag(); });
  document.addEventListener('drop', e => {
    const internal = isInternal(e), files = isFiles(e);
    if (!internal && !files) return;
    e.preventDefault();
    const t = dropTarget(e);
    const overList = !!(e.target.closest && e.target.closest('#listwrap'));
    endDrag();
    if (internal) {
      let items = dragItems;
      try { items = JSON.parse(e.dataTransfer.getData(DT_FM) || 'null') || items; } catch (x) {}
      dragItems = null;
      if (t && validFor(t.path, items)) guard(() => transfer(copyKey(e) ? 'copy' : 'move', items, t.path));
      return;
    }
    const dest = t && t.w !== false && validFor(t.path, null) ? t.path : (overList && can('upload') ? S.cwd : null);
    if (!dest) { if (overList) toast(T('Non puoi caricare file in questa cartella'), 'err'); return; }
    const p = collectDrop(e.dataTransfer);
    guard(async () => startUpload(await p, dest));
  });

  document.addEventListener('keydown', e => {
    if ($('.modal-ov')) return;
    const t = e.target;
    if (t.matches && t.matches('input,textarea,select,[contenteditable]')) return;
    const k = e.key, ctrl = e.ctrlKey || e.metaKey;
    const map = { Delete: 'delete', F2: 'rename', Enter: 'open', F5: 'refresh' };
    if (!ctrl && map[k]) { e.preventDefault(); act(map[k]); return; }
    if (ctrl && !e.shiftKey && !e.altKey) {
      const m = { a: 'selall', c: 'copy', x: 'cut', v: 'paste' }[k.toLowerCase()];
      if (m) { e.preventDefault(); if (m === 'selall') { S.sel = new Set(S.view.map(x => x.name)); refreshSel(); } else act(m); return; }
    }
    if (k === 'Backspace' && S.cwd !== '/') { e.preventDefault(); $('#btn-up').click(); return; }
    if ((k === 'ArrowDown' || k === 'ArrowUp') && S.view.length) {
      e.preventDefault();
      const names = S.view.map(x => x.name);
      let i = S.anchor ? names.indexOf(S.anchor) : -1;
      i = k === 'ArrowDown' ? Math.min(names.length - 1, i + 1) : Math.max(0, i - 1);
      S.sel = new Set([names[i]]); S.anchor = names[i]; refreshSel();
      const el = $$('#listwrap [data-n]')[i]; if (el) el.scrollIntoView({ block: 'nearest' });
      return;
    }
    if (k === 'Escape') { hideMenu(); if (S.sel.size) { S.sel.clear(); refreshSel(); } return; }
    if (k.length === 1 && !ctrl && !e.altKey && k !== ' ') {
      e.preventDefault();
      flt.focus();
      setFilter(flt.value + k);
    }
  });
  window.addEventListener('beforeunload', e => { if (S.editorDirty || S.uploading) { e.preventDefault(); e.returnValue = ''; } });
  window.addEventListener('popstate', () => guard(() => go(pathFromHash(), { push: false })));
  setInterval(() => { if ((S.editorOpen || S.uploading) && !S.expired) api('ping').catch(() => {}); }, 240000);

  try { const s = JSON.parse(localStorage.getItem('fm-sort') || 'null'); if (s && s.k) S.sort = s; } catch (e) {}
  treeRoots($('#tree'));
  renderFavs();
  const start = pathFromHash();
  guard(async () => { try { await go(start, { push: false }); } catch (e) { if (start !== '/') { toast(e.message, 'err'); await go('/', { push: false }); } else throw e; } });
  if (B.readonly) toast(T('Accesso in sola lettura'), 'warn');
}
init();
})();
</script>
<?php
}

/* ------------------------------------------------------------------ main -- */

(function (): void {
    $cfg = fm_load_config();
    FM::$cfg = $cfg;
    FM::$lang = fm_lang_resolve(null);
    if ($cfg !== null) {
        if (!fm_ip_allowed((array)$cfg['allowed_ips'])) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
            exit(tr('Accesso non consentito da questo indirizzo.'));
        }
        @date_default_timezone_set((string)$cfg['timezone']);
    }
    fm_session_start();
    $api = isset($_GET['api']) ? (string)$_GET['api'] : null;
    $get = isset($_GET['a']) ? (string)$_GET['a'] : null;

    // scelta della lingua dalle pagine di accesso
    if ($api === null && $get === null && in_array($_GET['lang'] ?? '', ['it', 'en'], true)) {
        $path = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'))), '/') . '/';
        setcookie('fm_lang', (string)$_GET['lang'], ['expires' => time() + 31536000, 'path' => $path, 'samesite' => 'Lax',
                                                     'secure' => fm_is_https(), 'httponly' => false]);
        fm_redirect_self();
    }

    if ($cfg === null || !$cfg['users']) {
        if ($api !== null || $get !== null) { http_response_code(401); exit; }
        FM::$cfg = $cfg ?? fm_default_config();
        fm_setup();
        return;
    }
    FM::$roots = fm_roots($cfg);
    $user = fm_current_user();
    FM::$lang = fm_lang_resolve($user);
    if ($user === null) {
        if ($api !== null || $get !== null) {
            http_response_code(401);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => tr('Sessione scaduta')]);
            return;
        }
        fm_login();
        return;
    }
    if (!FM::$roots) {
        fm_shell(tr('Configurazione') . ' — Filox', fm_auth_box(tr('Nessuna cartella disponibile'),
            tr('Le cartelle autorizzate indicate in %s non esistono o non sono accessibili.', '<code>fm-config.php</code>'),
            '<p class="hint">' . tr('Controlla la voce %s nel file %s.', '<code>roots</code>', '<code>' . h(FM_CONFIG_FILE) . '</code>') . '</p>'));
        return;
    }
    if ($api !== null) { fm_api($api, $user); return; }
    if ($get !== null) { fm_get($get); return; }
    fm_app($user);
})();
