<?php
declare(strict_types=1);
/**
 * Website – Generator. Schreibt die öffentliche Website als statische Dateien.
 *
 * Aufbau des Ausgabeordners (Einstellung „Ausgabeordner", Vorgabe: neben dem App-Ordner):
 *
 *   .asta-website        Marke: Dieser Ordner gehört der Website. Ohne sie fasst der Generator
 *                        einen nicht leeren Ordner nicht an.
 *   .htaccess            erzeugt; zeigt auf EINE Ausgabe. Umschalten = diese Datei per rename()
 *                        tauschen – das ist atomar, es gibt nie einen halb veröffentlichten Stand.
 *   ausgaben/<name>/     je Veröffentlichung ein vollständiger Stand (HTML, _a/ mit CSS/JS/Schrift/
 *                        Logo, 404.html, robots.txt). Die letzten WEB_AUSGABEN_BEHALTEN bleiben als
 *                        Rückfall liegen.
 *   medien/              Bilder, von allen Ausgaben geteilt. Dateinamen sind zufällig und ändern
 *                        sich nie – so muss nicht jede Ausgabe alle Bilder kopieren.
 *
 * Die Domain zeigt auf den Ausgabeordner (Testdomain) bzw. der Webroot leitet intern dorthin
 * (nach dem Umstieg). Für den zweiten Fall gibt es die Einstellung „Pfad in der Adresse".
 */

require_once __DIR__ . '/website-db.php';
require_once __DIR__ . '/website-render.php';
require_once __DIR__ . '/brand-core.php';

const WEB_MARKE = '.asta-website';

function web_ausgabe_dir(): string
{
    $d = rtrim(trim(web_setting('ausgabe_dir', web_ausgabe_vorgabe())), '/');
    return $d === '' ? web_ausgabe_vorgabe() : $d;
}

/** Pfad, unter dem der Ausgabeordner in der Adresse liegt: '/' oder z. B. '/_website/'. */
function web_url_prefix(): string
{
    $p = trim(web_setting('url_prefix', '/'), " \t/");
    return $p === '' ? '/' : '/' . $p . '/';
}

/**
 * Darf der Generator in diesen Ordner schreiben? Rückgabe: Fehlermeldung oder ''.
 * Schutz vor dem schlimmsten Fall: Die .htaccess des Ausgabeordners würde sonst z. B. die des
 * Webroots oder der App überschreiben, und das Aufräumen alter Ausgaben dürfte nie etwas anderes
 * treffen als eigene Ordner.
 */
function web_ausgabe_pruefen(string $dir): string
{
    if ($dir === '' || $dir[0] !== '/') return 'Der Ausgabeordner muss als vollständiger Pfad angegeben sein (beginnt mit /).';
    if (str_contains($dir, '/..') || str_contains($dir, '/./')) return 'Der Ausgabeordner darf kein „..“ enthalten.';
    $eltern = dirname($dir);
    if (!is_dir($eltern)) return 'Den übergeordneten Ordner ' . $eltern . ' gibt es nicht.';
    $app = (string)realpath(__DIR__);
    $ziel = (string)(is_dir($dir) ? realpath($dir) : realpath($eltern) . '/' . basename($dir));
    if (str_starts_with($app . '/', $ziel . '/')) return 'Der Ausgabeordner darf nicht die App enthalten – sonst würde ihre .htaccess überschrieben.';
    if (str_starts_with($ziel . '/', $app . '/')) return 'Der Ausgabeordner darf nicht in der App liegen.';
    if (is_dir($dir) && !is_file($dir . '/' . WEB_MARKE)) {
        $inhalt = array_diff((array)@scandir($dir), ['.', '..']);
        if ($inhalt) return 'Der Ordner ' . $dir . ' ist nicht leer und gehört nicht zur Website. Bitte einen leeren oder neuen Ordner angeben.';
    }
    return '';
}

/** Quellen der festen Dateien jeder Ausgabe: Name unter _a/ => Pfad. */
function web_asset_quellen(): array
{
    return [
        'website.css'  => __DIR__ . '/assets/website/website.css',
        'website.js'   => __DIR__ . '/assets/website/website.js',
        'outfit.woff2' => __DIR__ . '/assets/fonts/outfit-latin.woff2',
        'logo.png'     => (string)brand_pfad('logo-420'),
        'icon.png'     => (string)brand_pfad('icon-192'),
    ];
}

/** Kontext für die statische Ausgabe: absolute Pfade der Website, Dateien mit Versionsmarke. */
function web_ctx_ausgabe(): array
{
    $versionen = [];
    foreach (web_asset_quellen() as $n => $p) $versionen[$n] = is_file($p) ? substr((string)md5_file($p), 0, 10) : '0';
    return [
        'einst'  => web_einstellungen(),
        'seiten' => web_live_seiten(),
        'heute'  => date('Y-m-d'),
        'asset'  => fn (string $n): string => '/_a/' . $n . '?v=' . ($versionen[$n] ?? '0'),
        'medium' => fn (string $datei): string => '/medien/' . $datei,
        'link'   => fn (string $pfad): string => $pfad,
    ] + web_ctx_app_daten(fn (array $bild): string => '/medien/' . $bild['name']);
}

/**
 * Was Vorschau und Ausgabe gleich aus der App holen: Termine (je Baustein einmal), Adresse von
 * was.läuft, Beitragsseite. $bildUrl baut die Adresse eines Terminbilds; die Ausgabe merkt sich
 * dabei, welche Bilder sie nach medien/ kopieren muss (web_termin_bilder_gebraucht()).
 */
function web_ctx_app_daten(callable $bildUrl): array
{
    $merk = [];
    return [
        'termine'       => function (array $b) use (&$merk): array {
            $k = (int)!empty($b['wl']) . (int)!empty($b['stupa']) . (int)($b['anzahl'] ?? 3);
            return $merk[$k] ??= web_termine(!empty($b['wl']), !empty($b['stupa']), (int)($b['anzahl'] ?? 3));
        },
        'wlbild'        => function (array $bild) use ($bildUrl): string { web_termin_bilder_gebraucht($bild); return $bildUrl($bild); },
        'wl_adresse'    => web_wl_adresse(),
        'beitragsseite' => web_beitragsseite_id(),
    ];
}

/** Sammelt die Terminbilder eines Laufs: [Name => Quelldatei]. Ohne Argument: abholen und leeren. */
function web_termin_bilder_gebraucht(?array $bild = null): array
{
    static $liste = [];
    if ($bild === null) { $l = $liste; $liste = []; return $l; }
    if (preg_match('/^wls?-[\w.-]+\.jpe?g$/i', (string)$bild['name']) && is_file((string)$bild['quelle'])) $liste[(string)$bild['name']] = (string)$bild['quelle'];
    return $liste;
}

/** Welche Medien benutzen die Bausteine? (Nur die werden in medien/ gebraucht.) */
function web_medien_in(array $bloecke): array
{
    $ids = [];
    array_walk_recursive($bloecke, function ($v, $k) use (&$ids) { if ($k === 'medium' && (int)$v > 0) $ids[] = (int)$v; });
    return array_values(array_unique($ids));
}

/** Fingerabdruck aller Eingangsdaten – gleich = die Ausgabe sähe genauso aus. */
function web_fingerabdruck(): string
{
    $teile = [json_encode(web_einstellungen()), (string)web_url_prefix()];
    foreach (web_live_seiten() as $s) $teile[] = $s['id'] . '|' . $s['pfad'] . '|' . json_encode($s['fassung']) . '|' . $s['in_nav'] . '|' . $s['sort'];
    foreach (web_asset_quellen() as $p) $teile[] = is_file($p) ? (string)md5_file($p) : '-';
    foreach (web_db()->query('SELECT from_path, to_path FROM redirects ORDER BY id')->fetchAll() as $r) $teile[] = $r['from_path'] . '>' . $r['to_path'];
    foreach (web_dokumente() as $d) $teile[] = 'dok|' . $d['id'] . '|' . $d['slug'] . '|' . $d['title'] . '|' . $d['file_id'];
    $teile[] = 'beitraege|' . web_beitragsseite_id();
    // Termine ändern sich in der App, nicht hier – und mit jedem Tag rückt die Liste weiter.
    $termine = [];
    foreach (web_live_seiten() as $s) foreach ($s['fassung']['blocks'] as $b) {
        if (is_array($b) && ($b['typ'] ?? '') === 'termine' && empty($b['aus'])) $termine[] = web_termine(!empty($b['wl']), !empty($b['stupa']), (int)($b['anzahl'] ?? 3));
    }
    if ($termine) $teile[] = date('Y-m-d') . json_encode($termine) . web_wl_adresse();
    foreach (['website-render.php', 'website-gen.php', 'website-db.php'] as $f) $teile[] = (string)@md5_file(__DIR__ . '/' . $f);
    return md5(implode("\n", $teile));
}

/** Die .htaccess für eine Ausgabe. */
function web_htaccess(string $name): string
{
    $a = 'ausgaben/' . $name . '/';
    $umleitungen = '';
    // Eine Umleitung, unter deren Adresse inzwischen wieder eine Seite steht, würde die Seite verdecken.
    $belegt = array_column(web_live_seiten(), 'pfad', 'pfad');
    foreach (web_db()->query('SELECT from_path, to_path FROM redirects ORDER BY id')->fetchAll() as $r) {
        if (isset($belegt[(string)$r['from_path']])) continue;
        $von = trim((string)$r['from_path'], '/');
        $nach = (string)$r['to_path'];
        if ($von === '' || !preg_match('~^[\w\-./%]+$~u', $von) || !preg_match('~^(/[\w\-./%]*|https?://[^\s"]+)$~u', $nach)) continue;
        $umleitungen .= 'RewriteRule ^' . preg_quote($von, '~') . '/?$ ' . $nach . " [R=301,L]\n";
    }
    return "# Erzeugt von der Website-Verwaltung der App – Änderungen von Hand gehen beim nächsten\n"
        . "# Veröffentlichen verloren. Zurück auf eine ältere Ausgabe: in der App unter Website → Ausgaben.\n"
        . "# Notfall ohne App: in den Zeilen unten den Ordnernamen gegen einen aus ausgaben/ tauschen.\n"
        . "# Aktive Ausgabe: $name\n\n"
        . "AddDefaultCharset UTF-8\n"
        . "ErrorDocument 404 /404.html\n"
        . "<IfModule mod_mime.c>\n  AddType font/woff2 .woff2\n  AddType image/webp .webp\n"
        . "  AddType application/vnd.openxmlformats-officedocument.wordprocessingml.document .docx\n"
        . "  AddType application/vnd.openxmlformats-officedocument.spreadsheetml.sheet .xlsx\n"
        . "  AddType application/vnd.openxmlformats-officedocument.presentationml.presentation .pptx\n"
        . "  AddType application/vnd.oasis.opendocument.text .odt\n  AddType application/vnd.oasis.opendocument.spreadsheet .ods\n</IfModule>\n\n"
        . "<IfModule mod_headers.c>\n"
        . "  Header always set X-Content-Type-Options \"nosniff\"\n"
        . "  Header always set Referrer-Policy \"strict-origin-when-cross-origin\"\n"
        . "  Header always set Strict-Transport-Security \"max-age=31536000\"\n"
        . "  Header always set Permissions-Policy \"camera=(), microphone=(), geolocation=()\"\n"
        . "  Header always set Content-Security-Policy \"default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; font-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'self'; object-src 'none'\"\n"
        . "  <FilesMatch \"\\.(html|pdf|docx|xlsx|pptx|odt|ods)$\">\n    Header set Cache-Control \"no-cache\"\n  </FilesMatch>\n"
        . "  <FilesMatch \"\\.(css|js|woff2|png|jpg|webp)$\">\n    Header set Cache-Control \"public, max-age=604800\"\n  </FilesMatch>\n"
        . "</IfModule>\n\n"
        . "<IfModule mod_rewrite.c>\n"
        . "RewriteEngine On\n"
        . "RewriteBase " . web_url_prefix() . "\n"
        . "# Interna und Verzeichnisse sind von außen nicht abrufbar.\n"
        . "RewriteRule (^|/)\\. - [R=404,L]\n"
        . "RewriteRule ^ausgaben(/|$) - [R=404,L]\n"
        . "RewriteRule ^medien/([0-9a-f]+-[0-9]+\\.(jpg|webp)|wls?-[\\w.-]+\\.jpe?g)$ - [END]\n"
        . "RewriteRule ^medien(/|$) - [R=404,L]\n"
        . ($umleitungen !== '' ? "# Weiterleitungen\n" . $umleitungen : '')
        . "# Seiten liegen als <pfad>/index.html in der aktiven Ausgabe.\n"
        . "RewriteRule ^$ {$a}index.html [END]\n"
        . "RewriteRule ^(.+/)$ {$a}\$1index.html [END]\n"
        . "RewriteRule ^((?:.*/)?[^/.]+)$ /\$1/ [R=301,L]\n"
        . "RewriteRule ^(.+)$ {$a}\$1 [END]\n"
        . "</IfModule>\n";
}

/**
 * Umschalten: .htaccess atomar ersetzen (erst daneben schreiben, dann umbenennen).
 * Die Fehlerseite liegt zusätzlich direkt im Ausgabeordner: Seiten werden mit [END]
 * umgeschrieben, und danach schreibt Apache auch die Fehlerseite nicht mehr um – sie muss
 * dort liegen, wo ErrorDocument sie sucht.
 */
function web_htaccess_schreiben(string $dir, string $name): bool
{
    $nf = $dir . '/ausgaben/' . $name . '/404.html';
    if (is_file($nf)) {
        $t404 = $dir . '/.404-neu-' . bin2hex(random_bytes(3));
        if (@copy($nf, $t404)) { if (!@rename($t404, $dir . '/404.html')) @unlink($t404); }
    }
    $tmp = $dir . '/.htaccess.neu-' . bin2hex(random_bytes(3));
    if (@file_put_contents($tmp, web_htaccess($name)) === false) return false;
    if (!@rename($tmp, $dir . '/.htaccess')) { @unlink($tmp); return false; }
    return true;
}

/** Ordnername einer Ausgabe – nur solche Namen fasst das Aufräumen an. */
function web_ausgabe_name_ok(string $n): bool
{
    return (bool)preg_match('/^\d{8}-\d{6}-[0-9a-f]{4}$/', $n);
}

/** Welche Ausgabe ist gerade aktiv? Maßgeblich ist die .htaccess, nicht die Datenbank. */
function web_ausgabe_aktiv(): string
{
    $h = (string)@file_get_contents(web_ausgabe_dir() . '/.htaccess');
    return preg_match('/^# Aktive Ausgabe: (\S+)$/m', $h, $m) && web_ausgabe_name_ok($m[1]) ? $m[1] : '';
}

/** Vorhandene Ausgaben, neueste zuerst: [name, zeit, seiten, von, anlass, aktiv]. */
function web_ausgaben(): array
{
    $dir = web_ausgabe_dir() . '/ausgaben';
    $db = [];
    foreach (web_db()->query('SELECT * FROM builds')->fetchAll() as $b) $db[(string)$b['name']] = $b;
    $aktiv = web_ausgabe_aktiv();
    $out = [];
    foreach (is_dir($dir) ? (array)scandir($dir) : [] as $n) {
        if (!web_ausgabe_name_ok((string)$n) || !is_dir($dir . '/' . $n)) continue;
        $out[] = ['name' => $n, 'zeit' => (string)($db[$n]['created_at'] ?? ''), 'seiten' => (int)($db[$n]['pages'] ?? 0),
                  'von' => (int)($db[$n]['created_by'] ?? 0), 'anlass' => (string)($db[$n]['anlass'] ?? ''), 'aktiv' => $n === $aktiv];
    }
    usort($out, fn ($a, $b) => strcmp($b['name'], $a['name']));
    return $out;
}

/** Rekursiv löschen – nur innerhalb von ausgaben/ und nur Ordner mit gültigem Namen. */
function web_ordner_loeschen(string $pfad): void
{
    if (!is_dir($pfad) || is_link($pfad)) return;
    foreach (array_diff((array)scandir($pfad), ['.', '..']) as $e) {
        $p = $pfad . '/' . $e;
        is_dir($p) && !is_link($p) ? web_ordner_loeschen($p) : @unlink($p);
    }
    @rmdir($pfad);
}

/** Alte Ausgaben wegräumen: aktive + die neuesten WEB_AUSGABEN_BEHALTEN bleiben. */
function web_aufraeumen(string $dir): int
{
    $weg = 0;
    $alle = web_ausgaben();
    $behalten = 0;
    foreach ($alle as $a) {
        if ($a['aktiv']) continue;
        if (++$behalten <= WEB_AUSGABEN_BEHALTEN) continue;
        web_ordner_loeschen($dir . '/ausgaben/' . $a['name']);
        web_db()->prepare('DELETE FROM builds WHERE name = ?')->execute([$a['name']]);
        $weg++;
    }
    // Reste abgebrochener Läufe (älter als eine Stunde)
    foreach ((array)@scandir($dir . '/ausgaben') as $n) {
        if (preg_match('/^\.bau-\d{8}-\d{6}-[0-9a-f]{4}$/', (string)$n) && @filemtime($dir . '/ausgaben/' . $n) < time() - 3600) {
            web_ordner_loeschen($dir . '/ausgaben/' . $n);
        }
    }
    return $weg;
}

/**
 * Die ganze Website neu erzeugen und umschalten.
 * Rückgabe: ['ok' => bool, 'msg' => string, 'name' => string].
 */
function web_generieren(int $vonId, string $anlass = ''): array
{
    $dir = web_ausgabe_dir();
    if ($f = web_ausgabe_pruefen($dir)) return ['ok' => false, 'msg' => $f, 'name' => ''];
    foreach ([$dir, $dir . '/ausgaben', $dir . '/medien'] as $d) {
        if (!is_dir($d) && !@mkdir($d, 0775, true)) return ['ok' => false, 'msg' => 'Der Ordner ' . $d . ' lässt sich nicht anlegen.', 'name' => ''];
    }
    @touch($dir . '/' . WEB_MARKE);

    // Nie zwei Läufe gleichzeitig (Knopf und Cron) – der zweite wartet nicht, er lässt es.
    $sperre = @fopen($dir . '/.bau.lock', 'c');
    if (!$sperre || !flock($sperre, LOCK_EX | LOCK_NB)) return ['ok' => false, 'msg' => 'Gerade läuft schon eine Veröffentlichung. Bitte gleich noch einmal.', 'name' => ''];

    try {
        $seiten = web_live_seiten();
        if (!array_filter($seiten, fn ($s) => (string)$s['kind'] === 'start')) {
            return ['ok' => false, 'msg' => 'Die Startseite ist nicht veröffentlicht – ohne sie gibt es keine Website.', 'name' => ''];
        }
        $name = date('Ymd-His') . '-' . bin2hex(random_bytes(2));
        $bau = $dir . '/ausgaben/.bau-' . $name;
        if (!@mkdir($bau . '/_a', 0775, true)) return ['ok' => false, 'msg' => 'Der Ordner für die neue Ausgabe lässt sich nicht anlegen.', 'name' => ''];

        foreach (web_asset_quellen() as $n => $quelle) {
            if (!is_file($quelle) || !@copy($quelle, $bau . '/_a/' . $n)) {
                web_ordner_loeschen($bau);
                return ['ok' => false, 'msg' => 'Die Datei ' . $n . ' fehlt (' . $quelle . ').', 'name' => ''];
            }
        }

        web_termin_bilder_gebraucht();                    // Reste eines früheren Laufs im selben Prozess verwerfen
        $ctx = web_ctx_ausgabe();
        $medien = [];
        foreach ($seiten as $s) {
            $ziel = $bau . rtrim($s['pfad'], '/') . '/index.html';
            if (!is_dir(dirname($ziel))) @mkdir(dirname($ziel), 0775, true);
            if (@file_put_contents($ziel, web_seite_html($s, $ctx)) === false) {
                web_ordner_loeschen($bau);
                return ['ok' => false, 'msg' => 'Die Seite ' . $s['pfad'] . ' ließ sich nicht schreiben.', 'name' => ''];
            }
            $medien = array_merge($medien, web_medien_in($s['fassung']['blocks']));
        }
        file_put_contents($bau . '/404.html', web_404_html($ctx));
        $frei = ($ctx['einst']['suchmaschinen'] ?? '0') === '1';
        $basis = rtrim(trim((string)$ctx['einst']['basis_url']), '/');
        file_put_contents($bau . '/robots.txt', $frei ? "User-agent: *\nAllow: /\n" . ($basis !== '' ? "Sitemap: $basis/sitemap.xml\n" : '') : "User-agent: *\nDisallow: /\n");
        if ($frei && $basis !== '') {
            $x = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
            foreach ($seiten as $s) $x .= '<url><loc>' . web_h($basis . $s['pfad']) . '</loc></url>';
            file_put_contents($bau . '/sitemap.xml', $x . "</urlset>\n");
        }

        // Dokumente: in jede Ausgabe, damit der Rückfall auch die alte Fassung zurückbringt.
        foreach (web_dokumente() as $d) {
            $pfad = web_dok_pfad($d);
            if ($pfad === '' || !is_file(WEB_DOK_DIR . '/' . $d['file'])) continue;
            if (!is_dir($bau . '/dokumente')) @mkdir($bau . '/dokumente', 0775, true);
            @copy(WEB_DOK_DIR . '/' . $d['file'], $bau . $pfad);
        }
        // Terminbilder aus was.läuft: wie die eigenen Bilder einmal nach medien/.
        foreach (web_termin_bilder_gebraucht() as $datei => $quelle) {
            if (!is_file($dir . '/medien/' . $datei)) @copy($quelle, $dir . '/medien/' . $datei);
        }
        // Bilder: einmal nach medien/, danach nie wieder angefasst.
        foreach (array_unique($medien) as $mid) {
            $m = web_medium($mid);
            if (!$m) continue;
            foreach (web_medium_dateien($m) as $datei => $quelle) {
                if (!is_file($dir . '/medien/' . $datei)) @copy($quelle, $dir . '/medien/' . $datei);
            }
        }

        if (!@rename($bau, $dir . '/ausgaben/' . $name)) { web_ordner_loeschen($bau); return ['ok' => false, 'msg' => 'Die neue Ausgabe ließ sich nicht fertigstellen.', 'name' => '']; }
        if (!web_htaccess_schreiben($dir, $name)) return ['ok' => false, 'msg' => 'Die neue Ausgabe liegt bereit, aber die .htaccess ließ sich nicht schreiben. Online ist noch der alte Stand.', 'name' => $name];

        web_db()->prepare('INSERT INTO builds(name, created_by, anlass, pages, fingerprint) VALUES(?,?,?,?,?)')
            ->execute([$name, $vonId, mb_substr($anlass, 0, 200), count($seiten), web_fingerabdruck()]);
        web_log($vonId, 'ausgabe', $name . ($anlass !== '' ? ' · ' . $anlass : ''));
        web_aufraeumen($dir);
        return ['ok' => true, 'msg' => 'Veröffentlicht: ' . count($seiten) . ' ' . (count($seiten) === 1 ? 'Seite' : 'Seiten') . '.', 'name' => $name];
    } finally {
        flock($sperre, LOCK_UN);
        fclose($sperre);
    }
}

/** Auf eine vorhandene Ausgabe umschalten (Rückfall). */
function web_ausgabe_aktivieren(string $name, int $vonId): array
{
    $dir = web_ausgabe_dir();
    if (!web_ausgabe_name_ok($name) || !is_dir($dir . '/ausgaben/' . $name)) return ['ok' => false, 'msg' => 'Diese Ausgabe gibt es nicht mehr.'];
    if ($f = web_ausgabe_pruefen($dir)) return ['ok' => false, 'msg' => $f];
    if (!web_htaccess_schreiben($dir, $name)) return ['ok' => false, 'msg' => 'Die .htaccess ließ sich nicht schreiben.'];
    web_log($vonId, 'umgeschaltet', $name);
    return ['ok' => true, 'msg' => 'Online ist jetzt die Ausgabe vom ' . web_ausgabe_zeit($name) . '.'];
}

/** „17.11.2026, 15:42" aus dem Ordnernamen. */
function web_ausgabe_zeit(string $name): string
{
    return preg_match('/^(\d{4})(\d{2})(\d{2})-(\d{2})(\d{2})/', $name, $m) ? "$m[3].$m[2].$m[1], $m[4]:$m[5]" : $name;
}

/**
 * Für den Viertelstunden-Cron (cron_waslaeuft.php): neu erzeugen, wenn sich etwas geändert hat,
 * das die Seite aus der App bezieht (Termine, Dokumente, Einstellungen, neuer Programmstand).
 * Nichts passiert, solange noch nie veröffentlicht wurde oder der Ausgabeordner nicht stimmt.
 * Rückgabe: eine Zeile für die Cron-Ausgabe ('' = nichts zu tun).
 */
function web_auto_erneuern(): string
{
    $letzte = web_db()->query('SELECT fingerprint FROM builds ORDER BY id DESC LIMIT 1')->fetchColumn();
    if ($letzte === false || web_ausgabe_aktiv() === '' || web_ausgabe_pruefen(web_ausgabe_dir()) !== '') return '';
    if (web_fingerabdruck() === (string)$letzte) return '';
    $r = web_generieren(0, 'automatisch: Daten aus der App geändert');
    return $r['ok'] ? 'Website neu erzeugt (' . $r['name'] . ')' : 'Website: ' . $r['msg'];
}
