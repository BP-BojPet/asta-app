<?php
declare(strict_types=1);
/**
 * Website – Datenbank, Seiten, Medien, Einstellungen.
 *
 * Die öffentliche Website ist STATISCH: Der Generator (website-gen.php) schreibt fertige
 * HTML-Dateien in einen Ausgabeordner, auf den die Domain zeigt. Dort läuft kein PHP. Diese
 * Datei wird deshalb nur zusammen mit lib.php geladen – in der Verwaltung (website.php) und im
 * Cron – und darf App-Funktionen benutzen (org_name(), app_url(), member_get() …).
 *
 * EIGENE SQLite-Datei wie bei was.läuft, Umfragen und Pat:innenprogramm. Sie gehört nicht unter
 * „Alles zurücksetzen" der Gefahrenzone, sondern hat dort einen eigenen Abschnitt.
 *
 * Eine Seite hat zwei Fassungen:
 *   - `blocks` (+ Titel, Beschreibung): der Arbeitsstand, den die Verwaltung bearbeitet;
 *   - `live`: ein JSON-Schnappschuss des zuletzt veröffentlichten Stands. Nur ihn liest der
 *     Generator. Jedes Veröffentlichen legt zusätzlich eine Zeile in `page_versions` an –
 *     jede Version lässt sich wiederherstellen.
 *
 * ACHTUNG beim Hochladen: data/website.sqlite und data/website-medien/ darf der rsync NIE
 * mitnehmen (wie alle Dateien in data/) – sonst überschreibt ein lokaler Stand die echten Daten.
 */

require_once __DIR__ . '/bild-core.php';
require_once __DIR__ . '/website-render.php';     // Symbole, Farben, Linkprüfung für Bereinigen und Prüfen

// Prüfläufe definieren vorher eigene Pfade und fassen so nie die echte Datei an.
if (!defined('WEB_DB_FILE'))    define('WEB_DB_FILE', __DIR__ . '/data/website.sqlite');
if (!defined('WEB_MEDIEN_DIR')) define('WEB_MEDIEN_DIR', __DIR__ . '/data/website-medien');
if (!defined('WEB_DOK_DIR'))    define('WEB_DOK_DIR', __DIR__ . '/data/website-dokumente');

const WEB_IMG_MAX_BYTES = 12582912;          // 12 MB roh, wie bei was.läuft
const WEB_IMG_GROESSEN  = [800, 1600];       // längste Kante je Fassung; der Browser wählt per srcset
const WEB_AUSGABEN_BEHALTEN = 5;             // so viele ältere Ausgaben bleiben als Rückfall liegen
const WEB_DOK_MAX_BYTES = 26214400;          // 25 MB je Dokument
/** Erlaubte Dokumente: Endung => erkannte Inhaltstypen. Office-Dateien sind ZIP-Archive; manche
 *  Server erkennen sie nur als solche – dann zählt die Endung zusammen mit „application/zip". */
const WEB_DOK_TYPEN = [
    'pdf'  => ['application/pdf'],
    'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
    'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
    'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip'],
    'odt'  => ['application/vnd.oasis.opendocument.text', 'application/zip'],
    'ods'  => ['application/vnd.oasis.opendocument.spreadsheet', 'application/zip'],
];

function web_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $dir = dirname(WEB_DB_FILE);
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $pdo = new PDO('sqlite:' . WEB_DB_FILE);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA busy_timeout = 4000');
    web_schema($pdo);
    return $pdo;
}

/** Schema anlegen/ergänzen. Idempotent, läuft bei jedem Verbindungsaufbau. */
function web_schema(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS web_settings (
        key   TEXT PRIMARY KEY,
        value TEXT NOT NULL DEFAULT ''
    )");
    // kind: 'start' (genau eine, Pfad /), 'seite', 'pflicht' (Impressum & Co., stehen im Fuß)
    // status: 'entwurf' (nie öffentlich), 'live', 'versteckt' (veröffentlicht gewesen, jetzt raus)
    $pdo->exec("CREATE TABLE IF NOT EXISTS pages (
        id           INTEGER PRIMARY KEY AUTOINCREMENT,
        parent_id    INTEGER NOT NULL DEFAULT 0,
        slug         TEXT NOT NULL DEFAULT '',
        title        TEXT NOT NULL,
        kind         TEXT NOT NULL DEFAULT 'seite',
        status       TEXT NOT NULL DEFAULT 'entwurf',
        in_nav       INTEGER NOT NULL DEFAULT 1,
        sort         INTEGER NOT NULL DEFAULT 0,
        description  TEXT NOT NULL DEFAULT '',
        blocks       TEXT NOT NULL DEFAULT '[]',
        live         TEXT NOT NULL DEFAULT '',
        created_at   TEXT NOT NULL DEFAULT (datetime('now','localtime')),
        updated_at   TEXT NOT NULL DEFAULT (datetime('now','localtime')),
        published_at TEXT NOT NULL DEFAULT '',
        published_by INTEGER NOT NULL DEFAULT 0
    )");
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS pages_pfad ON pages(parent_id, slug)');
    $pdo->exec("CREATE TABLE IF NOT EXISTS page_versions (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        page_id    INTEGER NOT NULL REFERENCES pages(id) ON DELETE CASCADE,
        snapshot   TEXT NOT NULL,
        created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')),
        created_by INTEGER NOT NULL DEFAULT 0
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS media (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        file       TEXT NOT NULL UNIQUE,
        w          INTEGER NOT NULL DEFAULT 0,
        h          INTEGER NOT NULL DEFAULT 0,
        alt        TEXT NOT NULL DEFAULT '',
        credit     TEXT NOT NULL DEFAULT '',
        rights_ok  INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')),
        created_by INTEGER NOT NULL DEFAULT 0
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS redirects (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        from_path  TEXT NOT NULL UNIQUE,
        to_path    TEXT NOT NULL,
        created_at TEXT NOT NULL DEFAULT (datetime('now','localtime'))
    )");
    // Jede erzeugte Ausgabe. `name` ist zugleich der Ordnername unter ausgaben/.
    $pdo->exec("CREATE TABLE IF NOT EXISTS builds (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        name        TEXT NOT NULL UNIQUE,
        created_at  TEXT NOT NULL DEFAULT (datetime('now','localtime')),
        created_by  INTEGER NOT NULL DEFAULT 0,
        anlass      TEXT NOT NULL DEFAULT '',
        pages       INTEGER NOT NULL DEFAULT 0,
        fingerprint TEXT NOT NULL DEFAULT ''
    )");
    // Wer hat wann was veröffentlicht oder umgeschaltet – die Aktivitätsstatistik der App ist
    // dafür nicht gedacht.
    $pdo->exec("CREATE TABLE IF NOT EXISTS log (
        id        INTEGER PRIMARY KEY AUTOINCREMENT,
        at        TEXT NOT NULL DEFAULT (datetime('now','localtime')),
        member_id INTEGER NOT NULL DEFAULT 0,
        action    TEXT NOT NULL,
        detail    TEXT NOT NULL DEFAULT ''
    )");
    // Nachgerüstet: Zähler für das gleichzeitige Bearbeiten (wer mit altem Stand speichert, wird gewarnt).
    $spalten = array_column($pdo->query('PRAGMA table_info(pages)')->fetchAll(), 'name');
    if (!in_array('rev', $spalten, true)) $pdo->exec('ALTER TABLE pages ADD COLUMN rev INTEGER NOT NULL DEFAULT 0');
    // Datum eines Beitrags (kind 'beitrag'); Seiten lassen es leer.
    if (!in_array('datum', $spalten, true)) $pdo->exec("ALTER TABLE pages ADD COLUMN datum TEXT NOT NULL DEFAULT ''");
    // Dokumente zum Herunterladen: feste Adresse /dokumente/<slug>.<endung>, jede hochgeladene
    // Fassung bleibt liegen; `file_id` ist die, die online steht.
    $pdo->exec("CREATE TABLE IF NOT EXISTS docs (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        slug       TEXT NOT NULL UNIQUE,
        title      TEXT NOT NULL,
        file_id    INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')),
        created_by INTEGER NOT NULL DEFAULT 0
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS doc_files (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        doc_id     INTEGER NOT NULL REFERENCES docs(id) ON DELETE CASCADE,
        file       TEXT NOT NULL UNIQUE,
        ext        TEXT NOT NULL,
        orig_name  TEXT NOT NULL DEFAULT '',
        bytes      INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')),
        created_by INTEGER NOT NULL DEFAULT 0
    )");
    web_grundausstattung($pdo);
}

/**
 * Beim allerersten Öffnen: Startseite und die Pflichtseiten, damit der Generator sofort eine
 * vollständige Seite erzeugen kann. Texte sind bewusst neutral – die echten kommen aus der
 * Verwaltung bzw. dem Import, nie aus dem Programm.
 */
function web_grundausstattung(PDO $pdo): void
{
    if ((int)$pdo->query('SELECT COUNT(*) FROM pages')->fetchColumn() > 0) return;
    $name = function_exists('org_name_kurz') ? org_name_kurz() : 'Studierendenvertretung';
    $fehlt = fn (string $was): array => [['typ' => 'hinweis', 'art' => 'wichtig', 'titel' => 'Hier fehlt noch der Text',
        'text' => 'Diese Seite ist ein Gerüst. Den Text für ' . $was . ' tragt ihr in der Verwaltung ein.']];
    $seiten = [
        ['', $name, 'start', 1, 0, [['typ' => 'buehne', 'augenbraue' => '', 'titel' => $name,
            'lead' => 'Wie können wir dir weiterhelfen?', 'sekretariat' => true, 'kacheln' => []]]],
        ['impressum', 'Impressum', 'pflicht', 0, 90, $fehlt('das Impressum')],
        ['datenschutz', 'Datenschutz', 'pflicht', 0, 91, $fehlt('die Datenschutzerklärung')],
        ['barrierefreiheit', 'Barrierefreiheit', 'pflicht', 0, 92, $fehlt('die Erklärung zur Barrierefreiheit')],
    ];
    $ins = $pdo->prepare('INSERT INTO pages(slug, title, kind, in_nav, sort, blocks, status) VALUES(?,?,?,?,?,?,?)');
    foreach ($seiten as [$slug, $titel, $kind, $nav, $sort, $bloecke]) {
        $ins->execute([$slug, $titel, $kind, $nav, $sort, json_encode($bloecke, JSON_UNESCAPED_UNICODE), 'entwurf']);
    }
}

// -----------------------------------------------------------------------------------------------
// Einstellungen
// -----------------------------------------------------------------------------------------------

function web_setting(string $key, string $default = ''): string
{
    $s = web_db()->prepare('SELECT value FROM web_settings WHERE key = ?');
    $s->execute([$key]);
    $v = $s->fetchColumn();
    return $v === false ? $default : (string)$v;
}

function web_setting_set(string $key, string $value): void
{
    web_db()->prepare('INSERT INTO web_settings(key, value) VALUES(?, ?)
                       ON CONFLICT(key) DO UPDATE SET value = excluded.value')->execute([$key, $value]);
}

/**
 * Die Felder der Einstellungen: Schlüssel => [Beschriftung, Vorgabe, Art, Hilfe].
 * Vorgaben kommen aus den Trägerangaben der App, damit eine neue Installation sofort etwas
 * Sinnvolles zeigt. Art: 'text', 'mail', 'url' (vollständige Adresse), 'link' (Adresse oder Pfad auf derselben
 * Domain), 'datum', 'mehrzeilig', 'schalter'.
 */
function web_einstellungs_felder(): array
{
    $app = function_exists('app_url') ? app_url('') : '';
    $app = preg_match('~^https?://~i', $app) ? rtrim($app, '/') . '/' : '';
    return [
        'name'          => ['Name im Kopf', function_exists('org_name_kurz') ? org_name_kurz() : '', 'text', 'Steht neben dem Logo und im Fenstertitel.'],
        'untertitel'    => ['Zeile unter dem Namen', '', 'text', 'Klein unter dem Namen, z. B. Hochschule und Standort. Leer = keine Zeile.'],
        'traeger'       => ['Voller Name (Fuß)', function_exists('org_name') ? org_name() : '', 'text', 'Steht im Fuß über der Anschrift.'],
        'anschrift'     => ['Anschrift', '', 'mehrzeilig', 'Eine Zeile je Zeile. Erscheint im Fuß und bei den Öffnungszeiten.'],
        'mail'          => ['Kontakt-Mail', function_exists('org_kontakt_mail') ? org_kontakt_mail() : '', 'mail', 'Wird als Link angeboten – ein Kontaktformular gibt es nicht.'],
        'instagram'     => ['Instagram-Name', '', 'text', 'Nur der Name ohne @. Leer = kein Link.'],
        'copyright'     => ['Zeile ganz unten', '', 'text', 'Leer = „© " und der volle Name.'],
        'zeiten_titel'  => ['Öffnungszeiten: Überschrift', 'Sekretariat', 'text', ''],
        'zeiten'        => ['Öffnungszeiten', '', 'mehrzeilig', 'Je Zeile ein Tag: „Di 12:00-14:00". Mehrere Zeiten am Tag in eigenen Zeilen.'],
        'band_text'     => ['Hinweisband: Text', '', 'text', 'Erscheint ganz oben auf jeder Seite. Leer = kein Band.'],
        'band_linktext' => ['Hinweisband: Linktext', '', 'text', 'Z. B. „Zum Programm". Leer = kein Link.'],
        'band_ziel'     => ['Hinweisband: Ziel', '', 'text', 'Adresse (https://…) oder Pfad der Website (/service/).'],
        'band_von'      => ['Hinweisband: ab', '', 'datum', 'Leer = sofort.'],
        'band_bis'      => ['Hinweisband: bis einschließlich', '', 'datum', 'Leer = bis ihr es wieder leert.'],
        'intern_url'    => ['Link „Intern"', $app, 'link', 'Wohin der Knopf „Intern" führt – in der Regel diese App, z. B. /planer/. Leer = kein Knopf.'],
        'basis_url'     => ['Adresse der Website', '', 'url', 'Z. B. https://neu.example.org – nötig für Linkvorschauen und Suchmaschinen.'],
        'suchmaschinen' => ['Für Suchmaschinen freigeben', '0', 'schalter', 'Aus lassen, solange die Seite nur zur Probe läuft.'],
        'ausgabe_dir'   => ['Ausgabeordner auf dem Server', web_ausgabe_vorgabe(), 'text', 'Hierhin schreibt der Generator. Die Domain muss auf diesen Ordner zeigen.'],
        'url_prefix'    => ['Pfad der Website in der Adresse', '/', 'text', 'Nur ändern, wenn die Domain nicht direkt auf den Ausgabeordner zeigt, sondern intern dorthin leitet (z. B. /_website/).'],
    ];
}

/** Neben dem App-Ordner – auf dem Server also im Webroot, ohne in die App zu schreiben. */
function web_ausgabe_vorgabe(): string
{
    return dirname(__DIR__) . '/_website';
}

/** Alle Einstellungen mit Vorgaben. */
function web_einstellungen(): array
{
    $out = [];
    foreach (web_einstellungs_felder() as $k => [, $vorgabe]) $out[$k] = web_setting($k, $vorgabe);
    return $out;
}

const WEB_WOCHENTAGE = [1 => ['Mo', 'Montag'], 2 => ['Di', 'Dienstag'], 3 => ['Mi', 'Mittwoch'], 4 => ['Do', 'Donnerstag'],
                        5 => ['Fr', 'Freitag'], 6 => ['Sa', 'Samstag'], 7 => ['So', 'Sonntag']];

/**
 * Öffnungszeiten aus dem Textfeld: [Wochentag 1–7 => [[von, bis], …]]. Unlesbare Zeilen zählen
 * nicht; web_zeiten_fehler() nennt sie, damit niemand rätselt, warum ein Tag fehlt.
 */
function web_zeiten(string $text): array
{
    $out = [];
    foreach (preg_split('/\R/u', $text) ?: [] as $z) {
        if (!preg_match('/^\s*(\p{L}{2})\p{L}*\.?\s+(\d{1,2})[:.](\d{2})\s*[-–]\s*(\d{1,2})[:.](\d{2})\s*$/u', $z, $m)) continue;
        $tag = 0;
        foreach (WEB_WOCHENTAGE as $n => [$kurz]) if (mb_strtolower($m[1]) === mb_strtolower($kurz)) $tag = $n;
        $von = sprintf('%02d:%02d', $m[2], $m[3]); $bis = sprintf('%02d:%02d', $m[4], $m[5]);
        if ($tag === 0 || $bis <= $von || $bis > '24:00') continue;
        $out[$tag][] = [$von, $bis];
    }
    ksort($out);
    foreach ($out as &$l) sort($l);
    return $out;
}

/** Zeilen, die web_zeiten() nicht versteht. */
function web_zeiten_fehler(string $text): array
{
    $schlecht = [];
    foreach (preg_split('/\R/u', $text) ?: [] as $z) {
        if (trim($z) === '') continue;
        if (!web_zeiten($z)) $schlecht[] = trim($z);
    }
    return $schlecht;
}

// -----------------------------------------------------------------------------------------------
// Seiten
// -----------------------------------------------------------------------------------------------

function web_seiten(): array
{
    return web_db()->query("SELECT * FROM pages ORDER BY CASE kind WHEN 'start' THEN 0 WHEN 'seite' THEN 1 WHEN 'pflicht' THEN 2 ELSE 3 END,
        CASE kind WHEN 'beitrag' THEN datum END DESC, sort, id")->fetchAll();
}

function web_seite(int $id): ?array
{
    $s = web_db()->prepare('SELECT * FROM pages WHERE id = ?');
    $s->execute([$id]);
    return $s->fetch() ?: null;
}

/** Bausteine einer Fassung als Array – kaputtes JSON wird zur leeren Seite, nie zum Absturz. */
function web_bloecke(string $json): array
{
    $b = json_decode($json, true);
    return is_array($b) ? array_values(array_filter($b, 'is_array')) : [];
}

/** Der veröffentlichte Stand: ['title','description','blocks'] oder null. */
function web_live(array $seite): ?array
{
    if ((string)$seite['status'] !== 'live' || (string)$seite['live'] === '') return null;
    $l = json_decode((string)$seite['live'], true);
    if (!is_array($l)) return null;
    return ['title' => (string)($l['title'] ?? $seite['title']), 'description' => (string)($l['description'] ?? ''),
            'blocks' => is_array($l['blocks'] ?? null) ? $l['blocks'] : []];
}

/** Öffentlicher Pfad mit Schrägstrichen: '/' für die Startseite, sonst '/eltern/kind/'. */
function web_pfad(array $seite, ?array $alle = null): string
{
    if ((string)$seite['kind'] === 'start') return '/';
    $teile = [(string)$seite['slug']];
    $alle = $alle ?? array_column(web_seiten(), null, 'id');
    $eltern = (int)$seite['parent_id']; $schutz = 0;
    while ($eltern > 0 && isset($alle[$eltern]) && $schutz++ < 10) {
        array_unshift($teile, (string)$alle[$eltern]['slug']);
        $eltern = (int)$alle[$eltern]['parent_id'];
    }
    return '/' . implode('/', $teile) . '/';
}

/** URL-Teil aus einem Titel: Kleinbuchstaben, Umlaute ausgeschrieben, Bindestriche. */
function web_slug(string $titel): string
{
    $s = mb_strtolower(trim($titel));
    $s = strtr($s, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', '&' => ' und ']);
    if (function_exists('iconv')) $s = (string)@iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
    $s = preg_replace('/[^a-z0-9]+/', '-', $s);
    return trim((string)$s, '-');
}

/**
 * Arbeitsstand veröffentlichen: Schnappschuss nach `live`, eine Version dazu. Neu erzeugt wird
 * die Website danach vom Aufrufer (web_generieren), damit mehrere Seiten auf einmal gehen.
 */
function web_seite_veroeffentlichen(int $id, int $vonId): bool
{
    $s = web_seite($id);
    if (!$s) return false;
    $snap = json_encode(['title' => (string)$s['title'], 'description' => (string)$s['description'],
        'blocks' => web_bloecke((string)$s['blocks'])], JSON_UNESCAPED_UNICODE);
    $pdo = web_db();
    $eigene = !$pdo->inTransaction();          // im Selbsttest läuft schon eine, die am Ende zurückrollt
    if ($eigene) $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE pages SET live = ?, status = 'live', published_at = datetime('now','localtime'), published_by = ? WHERE id = ?")
            ->execute([$snap, $vonId, $id]);
        $pdo->prepare('INSERT INTO page_versions(page_id, snapshot, created_by) VALUES(?,?,?)')->execute([$id, $snap, $vonId]);
        if ($eigene) $pdo->commit();
    } catch (\Throwable $e) {
        if ($eigene) $pdo->rollBack();
        throw $e;
    }
    web_log($vonId, 'veroeffentlicht', (string)$s['title']);
    return true;
}

/** Aus dem Netz nehmen, ohne etwas zu löschen. Erneutes Veröffentlichen holt sie zurück. */
function web_seite_verstecken(int $id, int $vonId): void
{
    $s = web_seite($id);
    if (!$s || (string)$s['kind'] === 'start') return;      // ohne Startseite gäbe es keine Website
    web_db()->prepare("UPDATE pages SET status = 'versteckt' WHERE id = ?")->execute([$id]);
    web_log($vonId, 'versteckt', (string)$s['title']);
}

/** Alle Seiten, die gerade öffentlich sind, mit ihrem veröffentlichten Stand und Pfad. */
function web_live_seiten(): array
{
    $alle = array_column(web_seiten(), null, 'id');
    $out = [];
    foreach ($alle as $id => $s) {
        $l = web_live($s);
        if (!$l) continue;
        // Unter einer nicht öffentlichen Elternseite bleibt auch das Kind offline – sonst gäbe
        // es Adressen, deren Oberseite ins Leere führt.
        $e = (int)$s['parent_id']; $ok = true;
        while ($e > 0) {
            if (!isset($alle[$e]) || !web_live($alle[$e])) { $ok = false; break; }
            $e = (int)$alle[$e]['parent_id'];
        }
        if (!$ok) continue;
        $out[] = $s + ['pfad' => web_pfad($s, $alle), 'fassung' => $l];
    }
    return $out;
}

// -----------------------------------------------------------------------------------------------
// Medien
// -----------------------------------------------------------------------------------------------

/**
 * Bild übernehmen: Typ aus dem Inhalt prüfen, in allen Größen als JPEG und (wenn möglich) WebP
 * ablegen, Metadaten entfernen. Rückgabe: ['ok'=>bool,'msg'=>string,'id'=>int].
 * $opt: alt, credit, rights_ok (Pflicht: Wir dürfen das Bild öffentlich zeigen).
 */
function web_medium_speichern(array $file, array $opt, int $vonId): array
{
    $engine = bild_engine();
    if ($engine === '') return ['ok' => false, 'msg' => 'Auf diesem Server können Bilder nicht verarbeitet werden.', 'id' => 0];
    if (empty($opt['rights_ok'])) return ['ok' => false, 'msg' => 'Bitte bestätige, dass ihr das Bild veröffentlichen dürft.', 'id' => 0];
    $fehler = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($fehler === UPLOAD_ERR_NO_FILE) return ['ok' => false, 'msg' => 'Keine Datei gewählt.', 'id' => 0];
    if ($fehler !== UPLOAD_ERR_OK || (int)($file['size'] ?? 0) > WEB_IMG_MAX_BYTES) {
        return ['ok' => false, 'msg' => 'Das Bild ist zu groß oder kam nicht vollständig an (höchstens ' . round(WEB_IMG_MAX_BYTES / 1048576) . ' MB).', 'id' => 0];
    }
    $tmp = (string)($file['tmp_name'] ?? '');
    // is_uploaded_file: Niemand soll über einen anderen Weg einen Serverpfad unterschieben.
    if ($tmp === '' || (!is_uploaded_file($tmp) && empty($opt['_lokal']))) return ['ok' => false, 'msg' => 'Der Upload ist fehlgeschlagen.', 'id' => 0];
    if (!isset(bild_typen()[bild_mime($tmp)])) return ['ok' => false, 'msg' => 'Nur JPEG, PNG oder WebP.', 'id' => 0];
    return web_medium_aus_datei($tmp, $opt, $vonId);
}

/** Gemeinsamer Teil von Upload und Import: Datei liegt schon auf dem Server. */
function web_medium_aus_datei(string $quelle, array $opt, int $vonId): array
{
    $engine = bild_engine();
    if (!is_dir(WEB_MEDIEN_DIR)) @mkdir(WEB_MEDIEN_DIR, 0775, true);
    $name = bin2hex(random_bytes(12));
    $masse = null; $geschrieben = [];
    foreach (WEB_IMG_GROESSEN as $g) {
        $ziel = WEB_MEDIEN_DIR . '/' . $name . '-' . $g . '.jpg';
        $m = bild_umwandeln($quelle, $ziel, $g, $engine, 'jpeg');
        if ($m === null) { foreach ($geschrieben as $f) @unlink($f); return ['ok' => false, 'msg' => 'Das Bild konnte nicht verarbeitet werden.', 'id' => 0]; }
        $geschrieben[] = $ziel;
        $masse = $m;
        if (bild_webp_moeglich($engine)) {
            $w = WEB_MEDIEN_DIR . '/' . $name . '-' . $g . '.webp';
            if (bild_umwandeln($quelle, $w, $g, $engine, 'webp') !== null) $geschrieben[] = $w;
        }
    }
    try {
        web_db()->prepare('INSERT INTO media(file, w, h, alt, credit, rights_ok, created_by) VALUES(?,?,?,?,?,?,?)')
            ->execute([$name, $masse[0], $masse[1], mb_substr(trim((string)($opt['alt'] ?? '')), 0, 300),
                mb_substr(trim((string)($opt['credit'] ?? '')), 0, 200), 1, $vonId]);
        return ['ok' => true, 'msg' => 'Bild übernommen.', 'id' => (int)web_db()->lastInsertId()];
    } catch (\Throwable $e) {
        foreach ($geschrieben as $f) @unlink($f);
        return ['ok' => false, 'msg' => 'Das Bild konnte nicht gespeichert werden.', 'id' => 0];
    }
}

function web_medium(int $id): ?array
{
    if ($id <= 0) return null;
    $s = web_db()->prepare('SELECT * FROM media WHERE id = ?');
    $s->execute([$id]);
    return $s->fetch() ?: null;
}

/** Dateien eines Mediums, die es wirklich gibt: [Dateiname => Pfad]. */
function web_medium_dateien(array $m): array
{
    $out = [];
    foreach (WEB_IMG_GROESSEN as $g) foreach (['jpg', 'webp'] as $endung) {
        $f = $m['file'] . '-' . $g . '.' . $endung;
        if (is_file(WEB_MEDIEN_DIR . '/' . $f)) $out[$f] = WEB_MEDIEN_DIR . '/' . $f;
    }
    return $out;
}

// -----------------------------------------------------------------------------------------------
// Protokoll und Rechte
// -----------------------------------------------------------------------------------------------

function web_log(int $vonId, string $action, string $detail = ''): void
{
    try {
        web_db()->prepare('INSERT INTO log(member_id, action, detail) VALUES(?,?,?)')->execute([$vonId, $action, mb_substr($detail, 0, 300)]);
    } catch (\Throwable $e) { /* das Protokoll darf nie eine Veröffentlichung kippen */ }
}

function web_log_liste(int $n = 30): array
{
    $s = web_db()->prepare('SELECT * FROM log ORDER BY id DESC LIMIT ?');
    $s->bindValue(1, $n, PDO::PARAM_INT);
    $s->execute();
    return $s->fetchAll();
}

// -----------------------------------------------------------------------------------------------
// Bearbeiten: Arbeitsstand speichern, Seiten anlegen, umhängen, sortieren, löschen
// -----------------------------------------------------------------------------------------------

/** Hat der Arbeitsstand Änderungen, die noch nicht online sind? */
function web_seite_geaendert(array $s): bool
{
    $l = web_live($s);
    return $l !== null && json_encode($l) !== json_encode(['title' => (string)$s['title'],
        'description' => (string)$s['description'], 'blocks' => web_bloecke((string)$s['blocks'])]);
}

/**
 * Bausteine aus dem Editor auf die bekannten Felder zurechtstutzen. Was der Editor schickt, ist
 * Benutzereingabe: unbekannte Typen und Felder fallen weg, Texte werden gekürzt, Auswahlwerte
 * nur aus den festen Listen. Der Kopfbereich zählt nur als erster Baustein.
 */
function web_bloecke_bereinigen(array $roh): array
{
    $txt = fn ($v, int $n): string => mb_substr(trim(str_replace("\r\n", "\n", is_scalar($v) ? (string)$v : '')), 0, $n);
    $ja = fn ($v): bool => !empty($v) && $v !== '0' && $v !== 'false';
    $symbole = web_symbole_wahl(); $farben = web_farben();
    $kachel = fn (array $k): array => [
        'titel'  => $txt($k['titel'] ?? '', 80),
        'text'   => $txt($k['text'] ?? '', 160),
        'symbol' => isset($symbole[$k['symbol'] ?? '']) ? (string)$k['symbol'] : 'info',
        'farbe'  => isset($farben[$k['farbe'] ?? '']) ? (string)$k['farbe'] : 'blau',
        'ziel'   => $txt($k['ziel'] ?? '', 300),
    ];
    $liste = function ($v, int $max, callable $fn): array {
        $out = [];
        foreach (is_array($v) ? array_values($v) : [] as $e) if (is_array($e) && count($out) < $max) $out[] = $fn($e);
        return $out;
    };
    $out = [];
    foreach (array_values($roh) as $i => $b) {
        if (!is_array($b) || count($out) >= 80) continue;
        $typ = (string)($b['typ'] ?? '');
        if (!isset(web_bausteine()[$typ]) || ($typ === 'buehne' && $out !== [])) continue;
        $n = ['typ' => $typ];
        if ($ja($b['aus'] ?? false)) $n['aus'] = true;
        switch ($typ) {
            case 'buehne':
                $n += ['augenbraue' => $txt($b['augenbraue'] ?? '', 120), 'titel' => $txt($b['titel'] ?? '', 160),
                       'lead' => $txt($b['lead'] ?? '', 400), 'sekretariat' => $ja($b['sekretariat'] ?? false),
                       'kacheln' => $liste($b['kacheln'] ?? [], 12, $kachel)];
                break;
            case 'text':
                $n += ['titel' => $txt($b['titel'] ?? '', 160), 'inhalt' => $txt($b['inhalt'] ?? '', 20000)];
                break;
            case 'bild':
                $n += ['medium' => max(0, (int)($b['medium'] ?? 0)), 'alt' => $txt($b['alt'] ?? '', 300),
                       'dekorativ' => $ja($b['dekorativ'] ?? false), 'unterschrift' => $txt($b['unterschrift'] ?? '', 300),
                       'quelle' => $txt($b['quelle'] ?? '', 200)];
                break;
            case 'hinweis':
                $n += ['art' => in_array($b['art'] ?? '', ['info', 'wichtig', 'warnung'], true) ? (string)$b['art'] : 'info',
                       'titel' => $txt($b['titel'] ?? '', 160), 'text' => $txt($b['text'] ?? '', 5000)];
                break;
            case 'kacheln':
                $n += ['titel' => $txt($b['titel'] ?? '', 160), 'kacheln' => $liste($b['kacheln'] ?? [], 24, $kachel)];
                break;
            case 'fragen':
                $n += ['titel' => $txt($b['titel'] ?? '', 160), 'unter' => $txt($b['unter'] ?? '', 2000),
                       'eintraege' => $liste($b['eintraege'] ?? [], 50, fn (array $f): array => ['frage' => $txt($f['frage'] ?? '', 300),
                           'antwort' => $txt($f['antwort'] ?? '', 10000)])];
                break;
            case 'termine':
                $n += ['titel' => $txt($b['titel'] ?? '', 160), 'wl' => $ja($b['wl'] ?? false), 'stupa' => $ja($b['stupa'] ?? false),
                       'anzahl' => max(1, min(12, (int)($b['anzahl'] ?? 3)))];
                break;
            case 'beitraege':
                $n += ['titel' => $txt($b['titel'] ?? '', 160), 'anzahl' => max(0, min(24, (int)($b['anzahl'] ?? 3)))];
                break;
            case 'dokumente':
                $n += ['titel' => $txt($b['titel'] ?? '', 160),
                       'liste' => $liste($b['liste'] ?? [], 40, fn (array $e): array => ['dok' => max(0, (int)($e['dok'] ?? 0))])];
                break;
        }
        $out[] = $n;
    }
    return $out;
}

/**
 * Arbeitsstand aus dem Editor speichern. $rev ist der Stand, den der Editor geladen hat: Hat
 * inzwischen jemand anderes gespeichert, wird nichts überschrieben (konflikt = true).
 */
function web_seite_speichern(int $id, int $rev, array $daten, int $vonId): array
{
    $s = web_seite($id);
    if (!$s) return ['ok' => false, 'konflikt' => false, 'rev' => 0, 'msg' => 'Diese Seite gibt es nicht mehr.'];
    $titel = mb_substr(trim((string)($daten['title'] ?? '')), 0, 120);
    if ($titel === '') return ['ok' => false, 'konflikt' => false, 'rev' => (int)$s['rev'], 'msg' => 'Die Seite braucht einen Titel.'];
    $beschr = mb_substr(trim(str_replace("\r\n", "\n", (string)($daten['description'] ?? ''))), 0, 300);
    $bloecke = web_bloecke_bereinigen(is_array($daten['blocks'] ?? null) ? $daten['blocks'] : []);
    $st = web_db()->prepare("UPDATE pages SET title = ?, description = ?, blocks = ?, rev = rev + 1,
        updated_at = datetime('now','localtime') WHERE id = ? AND rev = ?");
    $st->execute([$titel, $beschr, json_encode($bloecke, JSON_UNESCAPED_UNICODE), $id, $rev]);
    if ($st->rowCount() !== 1) {
        return ['ok' => false, 'konflikt' => true, 'rev' => (int)$s['rev'],
            'msg' => 'Jemand anderes hat diese Seite inzwischen geändert. Lade neu, um den neuen Stand zu sehen – deine letzte Änderung ist dann weg.'];
    }
    return ['ok' => true, 'konflikt' => false, 'rev' => $rev + 1, 'msg' => 'Gespeichert.', 'blocks' => $bloecke];
}

/** Pfadteile, die nicht als Seitenadresse taugen: Ordner der Ausgabe und der Weg zur App. */
function web_slugs_reserviert(): array
{
    $r = ['medien', 'ausgaben', 'dokumente'];
    $intern = trim((string)web_setting('intern_url', ''));
    if (preg_match('~^/([^/]+)~', $intern, $m)) $r[] = strtolower($m[1]);
    return $r;
}

/** Die Seite und alle darunter: [id => öffentlicher Pfad]. */
function web_pfade_mit_unterseiten(int $id, array $alle): array
{
    $out = [];
    $offen = [$id]; $schutz = 0;
    while ($offen && $schutz++ < 500) {
        $i = array_shift($offen);
        if (!isset($alle[$i])) continue;
        $out[$i] = web_pfad($alle[$i], $alle);
        foreach ($alle as $k) if ((int)$k['parent_id'] === $i) $offen[] = (int)$k['id'];
    }
    return $out;
}

/** Tiefe einer Seite: 1 = oberste Ebene. */
function web_tiefe(int $id, array $alle): int
{
    $t = 0; $schutz = 0;
    while ($id > 0 && isset($alle[$id]) && $schutz++ < 20) { $t++; $id = (int)$alle[$id]['parent_id']; }
    return $t;
}

const WEB_MAX_TIEFE = 3;

/** Slug, der unter dieser Elternseite noch frei ist (titel, titel-2, …). */
function web_slug_frei(string $slug, int $parent, int $ausser = 0): string
{
    $basis = $slug !== '' ? $slug : 'seite';
    $st = web_db()->prepare('SELECT COUNT(*) FROM pages WHERE parent_id = ? AND slug = ? AND id <> ?');
    for ($n = 1; $n < 100; $n++) {
        $kand = $n === 1 ? $basis : $basis . '-' . $n;
        if (in_array($kand, web_slugs_reserviert(), true)) continue;
        $st->execute([$parent, $kand, $ausser]);
        if ((int)$st->fetchColumn() === 0) return $kand;
    }
    return $basis . '-' . bin2hex(random_bytes(2));
}

/** Neue Seite als Entwurf. Rückgabe: ['ok','msg','id']. */
function web_seite_anlegen(string $titel, int $parent, int $vonId): array
{
    $titel = mb_substr(trim($titel), 0, 120);
    if ($titel === '') return ['ok' => false, 'msg' => 'Die neue Seite braucht einen Titel.', 'id' => 0];
    $alle = array_column(web_seiten(), null, 'id');
    if ($parent > 0 && (!isset($alle[$parent]) || (string)$alle[$parent]['kind'] !== 'seite')) $parent = 0;
    if ($parent > 0 && web_tiefe($parent, $alle) >= WEB_MAX_TIEFE) {
        return ['ok' => false, 'msg' => 'Tiefer als ' . WEB_MAX_TIEFE . ' Ebenen geht es nicht – sonst findet niemand die Seite.', 'id' => 0];
    }
    $slug = web_slug_frei(web_slug($titel), $parent);
    $sort = (int)web_db()->query('SELECT COALESCE(MAX(sort), 0) FROM pages WHERE parent_id = ' . $parent . " AND kind = 'seite'")->fetchColumn() + 10;
    web_db()->prepare("INSERT INTO pages(parent_id, slug, title, kind, status, in_nav, sort, blocks) VALUES(?,?,?,'seite','entwurf',1,?,?)")
        ->execute([$parent, $slug, $titel, $sort, json_encode([['typ' => 'text', 'titel' => '', 'inhalt' => '']], JSON_UNESCAPED_UNICODE)]);
    $id = (int)web_db()->lastInsertId();
    web_log($vonId, 'angelegt', $titel);
    return ['ok' => true, 'msg' => 'Seite „' . $titel . '" angelegt – noch als Entwurf.', 'id' => $id];
}

/**
 * Alte Adresse dauerhaft auf die neue umleiten. Ketten werden gekürzt (a→b, b→c wird a→c), und
 * wer zur alten Adresse zurückkehrt, verliert die Umleitung, die jetzt ins Leere zeigen würde.
 */
function web_umleitung_setzen(string $von, string $nach): void
{
    if ($von === $nach || $von === '/') return;
    $pdo = web_db();
    $pdo->prepare('DELETE FROM redirects WHERE from_path = ?')->execute([$nach]);
    $pdo->prepare('UPDATE redirects SET to_path = ? WHERE to_path = ?')->execute([$nach, $von]);
    $pdo->prepare('INSERT INTO redirects(from_path, to_path) VALUES(?, ?) ON CONFLICT(from_path) DO UPDATE SET to_path = excluded.to_path')
        ->execute([$von, $nach]);
    $pdo->exec('DELETE FROM redirects WHERE from_path = to_path');
}

function web_umleitungen(): array
{
    return web_db()->query('SELECT * FROM redirects ORDER BY from_path')->fetchAll();
}

/**
 * Adresse, Elternseite und „im Menü" ändern. Änderungen der Adresse an Seiten, die schon einmal
 * online waren, hinterlassen für sie und alle Unterseiten eine Umleitung – Links von außen
 * laufen so nicht ins Leere. Online wirkt das mit der nächsten Veröffentlichung.
 */
function web_seite_struktur(int $id, string $slugRoh, int $parent, bool $inNav, int $vonId): array
{
    $alle = array_column(web_seiten(), null, 'id');
    $s = $alle[$id] ?? null;
    if (!$s) return ['ok' => false, 'msg' => 'Diese Seite gibt es nicht mehr.'];
    $kind = (string)$s['kind'];
    if ($kind === 'start') return ['ok' => true, 'msg' => 'Die Startseite liegt immer unter /.'];
    if ($kind === 'pflicht') { $parent = 0; $inNav = false; }
    if ($kind === 'beitrag') {
        // Beiträge hängen immer unter der Beitragsseite (Einstellung im Reiter Beiträge).
        $parent = web_beitragsseite_id(); $inNav = false;
        if ($parent === 0) return ['ok' => false, 'msg' => 'Erst unter Beiträge festlegen, auf welcher Seite die Beiträge erscheinen.'];
    }
    $slug = web_slug($slugRoh);
    if ($slug === '') return ['ok' => false, 'msg' => 'Die Adresse braucht mindestens einen Buchstaben oder eine Ziffer.'];
    if (in_array($slug, web_slugs_reserviert(), true)) return ['ok' => false, 'msg' => '„' . $slug . '" ist schon anderweitig vergeben – bitte eine andere Adresse.'];
    if ($parent > 0) {
        if (!isset($alle[$parent]) || (string)$alle[$parent]['kind'] !== 'seite') return ['ok' => false, 'msg' => 'Diese Oberseite gibt es nicht.'];
        if (isset(web_pfade_mit_unterseiten($id, $alle)[$parent])) return ['ok' => false, 'msg' => 'Eine Seite kann nicht unter sich selbst oder ihren Unterseiten hängen.'];
        $unten = 0;
        foreach (web_pfade_mit_unterseiten($id, $alle) as $k => $_) $unten = max($unten, web_tiefe($k, $alle) - web_tiefe($id, $alle));
        if (web_tiefe($parent, $alle) + 1 + $unten > WEB_MAX_TIEFE) return ['ok' => false, 'msg' => 'Tiefer als ' . WEB_MAX_TIEFE . ' Ebenen geht es nicht.'];
    }
    $st = web_db()->prepare('SELECT COUNT(*) FROM pages WHERE parent_id = ? AND slug = ? AND id <> ?');
    $st->execute([$parent, $slug, $id]);
    if ((int)$st->fetchColumn() > 0) return ['ok' => false, 'msg' => 'Unter dieser Oberseite gibt es die Adresse „' . $slug . '" schon.'];

    $vorher = web_pfade_mit_unterseiten($id, $alle);
    $pdo = web_db();
    $eigene = !$pdo->inTransaction();
    if ($eigene) $pdo->beginTransaction();
    try {
        $neuerSort = (int)$s['sort'];
        if ($parent !== (int)$s['parent_id']) {
            $neuerSort = (int)$pdo->query('SELECT COALESCE(MAX(sort), 0) FROM pages WHERE parent_id = ' . $parent . " AND kind = 'seite'")->fetchColumn() + 10;
        }
        $pdo->prepare("UPDATE pages SET slug = ?, parent_id = ?, in_nav = ?, sort = ?, updated_at = datetime('now','localtime') WHERE id = ?")
            ->execute([$slug, $parent, $inNav ? 1 : 0, $neuerSort, $id]);
        $alleNeu = array_column(web_seiten(), null, 'id');
        $nachher = web_pfade_mit_unterseiten($id, $alleNeu);
        foreach ($vorher as $k => $alt) {
            if (isset($nachher[$k]) && $nachher[$k] !== $alt && (string)$alleNeu[$k]['published_at'] !== '') web_umleitung_setzen($alt, $nachher[$k]);
        }
        if ($eigene) $pdo->commit();
    } catch (\Throwable $e) {
        if ($eigene) $pdo->rollBack();
        throw $e;
    }
    $neu = $nachher[$id] ?? '';
    if ($neu !== ($vorher[$id] ?? '')) web_log($vonId, 'adresse', (string)$s['title'] . ': ' . ($vorher[$id] ?? '') . ' → ' . $neu);
    return ['ok' => true, 'msg' => $neu !== ($vorher[$id] ?? '') && (string)$s['published_at'] !== ''
        ? 'Neue Adresse ' . $neu . ' gespeichert. Die alte leitet ab der nächsten Veröffentlichung dorthin um.'
        : 'Gespeichert. Online wirkt es mit der nächsten Veröffentlichung.'];
}

/** Eine Seite unter ihren Geschwistern nach oben (-1) oder unten (+1) schieben. */
function web_seite_verschieben(int $id, int $richtung): void
{
    $s = web_seite($id);
    if (!$s || in_array((string)$s['kind'], ['start', 'beitrag'], true)) return;     // Beiträge ordnet das Datum
    $st = web_db()->prepare('SELECT id FROM pages WHERE parent_id = ? AND kind = ? ORDER BY sort, id');
    $st->execute([(int)$s['parent_id'], (string)$s['kind']]);
    $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    $i = array_search($id, $ids, true);
    $j = $i === false ? false : $i + ($richtung < 0 ? -1 : 1);
    if ($j === false || $j < 0 || $j >= count($ids)) return;
    [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
    $up = web_db()->prepare('UPDATE pages SET sort = ? WHERE id = ?');
    foreach ($ids as $n => $k) $up->execute([($n + 1) * 10, $k]);
}

/** Löschen geht nur bei normalen Seiten ohne Unterseiten. Versionen verschwinden mit. */
function web_seite_loeschen(int $id, int $vonId): array
{
    $s = web_seite($id);
    if (!$s) return ['ok' => false, 'msg' => 'Diese Seite gibt es nicht mehr.'];
    if (!in_array((string)$s['kind'], ['seite', 'beitrag'], true)) return ['ok' => false, 'msg' => 'Startseite und Pflichtseiten lassen sich nicht löschen.'];
    $st = web_db()->prepare('SELECT COUNT(*) FROM pages WHERE parent_id = ?');
    $st->execute([$id]);
    if ((int)$st->fetchColumn() > 0) return ['ok' => false, 'msg' => 'Unter dieser Seite hängen noch Unterseiten – erst die verschieben oder löschen.'];
    $pfad = web_pfad($s);
    web_db()->prepare('DELETE FROM pages WHERE id = ?')->execute([$id]);
    web_db()->prepare('DELETE FROM redirects WHERE to_path = ?')->execute([$pfad]);
    web_log($vonId, 'geloescht', (string)$s['title']);
    return ['ok' => true, 'msg' => '„' . $s['title'] . '" gelöscht.' . ((string)$s['status'] === 'live' ? ' Online verschwindet sie mit der nächsten Veröffentlichung.' : '')];
}

// -----------------------------------------------------------------------------------------------
// Versionen
// -----------------------------------------------------------------------------------------------

function web_versionen(int $pageId, int $n = 20): array
{
    $st = web_db()->prepare('SELECT * FROM page_versions WHERE page_id = ? ORDER BY id DESC LIMIT ?');
    $st->bindValue(1, $pageId, PDO::PARAM_INT);
    $st->bindValue(2, $n, PDO::PARAM_INT);
    $st->execute();
    return $st->fetchAll();
}

/**
 * Eine frühere Version in den Arbeitsstand holen (versionId 0 = der gerade veröffentlichte Stand,
 * also „Änderungen verwerfen"). Online ändert sich erst etwas beim Veröffentlichen.
 */
function web_version_holen(int $pageId, int $versionId, int $vonId): array
{
    $s = web_seite($pageId);
    if (!$s) return ['ok' => false, 'msg' => 'Diese Seite gibt es nicht mehr.'];
    if ($versionId === 0) {
        $snap = (string)$s['live'] !== '' ? json_decode((string)$s['live'], true) : null;
    } else {
        $st = web_db()->prepare('SELECT snapshot FROM page_versions WHERE id = ? AND page_id = ?');
        $st->execute([$versionId, $pageId]);
        $j = $st->fetchColumn();
        $snap = $j === false ? null : json_decode((string)$j, true);
    }
    if (!is_array($snap)) return ['ok' => false, 'msg' => 'Diese Version gibt es nicht.'];
    web_db()->prepare("UPDATE pages SET title = ?, description = ?, blocks = ?, rev = rev + 1, updated_at = datetime('now','localtime') WHERE id = ?")
        ->execute([mb_substr(trim((string)($snap['title'] ?? $s['title'])), 0, 120) ?: (string)$s['title'],
            (string)($snap['description'] ?? ''),
            json_encode(web_bloecke_bereinigen(is_array($snap['blocks'] ?? null) ? $snap['blocks'] : []), JSON_UNESCAPED_UNICODE), $pageId]);
    web_log($vonId, 'version', (string)$s['title']);
    return ['ok' => true, 'msg' => $versionId === 0 ? 'Arbeitsstand auf den veröffentlichten Stand zurückgesetzt.'
        : 'Version in den Arbeitsstand geholt. Online ist sie erst, wenn du veröffentlichst.'];
}

// -----------------------------------------------------------------------------------------------
// Bilderablage
// -----------------------------------------------------------------------------------------------

function web_medien_liste(): array
{
    return web_db()->query('SELECT * FROM media ORDER BY id DESC')->fetchAll();
}

function web_medium_aendern(int $id, string $alt, string $credit): void
{
    web_db()->prepare('UPDATE media SET alt = ?, credit = ? WHERE id = ?')
        ->execute([mb_substr(trim($alt), 0, 300), mb_substr(trim($credit), 0, 200), $id]);
}

/** Titel der Seiten, deren Arbeitsstand oder Online-Stand das Bild benutzt. */
function web_medium_verwendung(int $id): array
{
    $titel = [];
    foreach (web_seiten() as $s) {
        $ids = [];
        foreach ([(string)$s['blocks'], (string)$s['live']] as $j) {
            $d = json_decode($j, true);
            if (is_array($d)) array_walk_recursive($d, function ($v, $k) use (&$ids) { if ($k === 'medium') $ids[] = (int)$v; });
        }
        if (in_array($id, $ids, true)) $titel[] = (string)$s['title'];
    }
    return $titel;
}

function web_medium_loeschen(int $id, int $vonId): array
{
    $m = web_medium($id);
    if (!$m) return ['ok' => false, 'msg' => 'Dieses Bild gibt es nicht mehr.'];
    if ($wo = web_medium_verwendung($id)) return ['ok' => false, 'msg' => 'Das Bild steckt noch in: ' . implode(', ', $wo) . '.'];
    foreach (web_medium_dateien($m) as $pfad) @unlink($pfad);
    web_db()->prepare('DELETE FROM media WHERE id = ?')->execute([$id]);
    web_log($vonId, 'bild_geloescht', (string)$m['alt']);
    return ['ok' => true, 'msg' => 'Bild gelöscht.'];
}

// -----------------------------------------------------------------------------------------------
// Prüfung: Barrierefreiheit und Dinge, die online stillschweigend fehlen würden
// -----------------------------------------------------------------------------------------------

/**
 * Hinweise zu einem Arbeitsstand: [['art' => 'barriere'|'leer'|'tipp', 'text' => …, 'block' => Index|null]].
 * 'barriere' = Menschen mit Screenreader o. Ä. kommen nicht klar; 'leer' = erscheint online nicht;
 * 'tipp' = geht, aber besser nicht. $seiten: alle Seiten (für Linkziele).
 */
function web_pruefen(array $fassung, array $seiten): array
{
    $h = [];
    $add = function (string $art, string $text, ?int $block = null) use (&$h) { $h[] = ['art' => $art, 'text' => $text, 'block' => $block]; };
    $nach = array_column($seiten, null, 'id');
    $vage = ['hier', 'klick hier', 'hier klicken', 'mehr', 'weiter', 'link', 'klicken', 'mehr erfahren', 'weiterlesen'];
    $ebene = 1;                                     // die Seite selbst hat die h1
    $ueberschrift = function (int $e, string $wo, int $i) use (&$ebene, $add) {
        if ($e > $ebene + 1) $add('barriere', $wo . ': Überschrift springt eine Ebene – vor einer „###" braucht es eine „##".', $i);
        $ebene = $e;
    };
    $md = function (string $text, string $wo, int $i) use ($add, $vage, $ueberschrift) {
        foreach (preg_split('/\R/u', $text) ?: [] as $z) if (preg_match('/^\s*(#{2,3})\s+\S/u', $z, $m)) $ueberschrift(strlen($m[1]), $wo, $i);
        preg_match_all('/\[([^\]]+)\]\(([^)\s]+)\)/u', $text, $mm, PREG_SET_ORDER);
        foreach ($mm as $m) {
            if (!web_link_ok($m[2])) $add('leer', $wo . ': Der Link „' . $m[1] . '" hat ein ungültiges Ziel und erscheint als bloßer Text.', $i);
            elseif (in_array(mb_strtolower(trim($m[1], " .:!")), $vage, true)) $add('barriere', $wo . ': Linktext „' . $m[1] . '" sagt nicht, wohin es geht. Besser ein Linktext, der das Ziel nennt.', $i);
        }
    };
    $ziel = function (string $z, string $wo, int $i) use ($add, $nach) {
        if ($z === '') { $add('leer', $wo . ' hat kein Ziel und erscheint nicht.', $i); return; }
        if (preg_match('/^seite:(\d+)$/', $z, $m)) {
            $p = $nach[(int)$m[1]] ?? null;
            if (!$p) $add('leer', $wo . ' verweist auf eine gelöschte Seite und erscheint nicht.', $i);
            elseif ((string)$p['status'] !== 'live') $add('leer', $wo . ' verweist auf „' . $p['title'] . '", die noch nicht online ist – bis dahin fehlt die Kachel online.', $i);
            return;
        }
        if (!web_link_ok($z)) $add('leer', $wo . ' hat ein ungültiges Ziel und erscheint nicht.', $i);
    };
    $kacheln = function (array $liste, string $wo, int $i) use ($add, $ziel) {
        foreach ($liste as $n => $k) {
            $t = trim((string)($k['titel'] ?? ''));
            if ($t === '') { $add('leer', $wo . ': Kachel ' . ($n + 1) . ' hat keinen Titel und erscheint nicht.', $i); continue; }
            $ziel((string)($k['ziel'] ?? ''), $wo . ': Kachel „' . $t . '"', $i);
        }
    };
    if (trim((string)($fassung['title'] ?? '')) === '') $add('barriere', 'Die Seite hat keinen Titel.');
    foreach (web_bloecke_bereinigen((array)($fassung['blocks'] ?? [])) as $i => $b) {
        if (!empty($b['aus'])) continue;
        $name = web_bausteine()[$b['typ']][0];
        $wo = $name . ' (' . ($i + 1) . ')';
        switch ($b['typ']) {
            case 'buehne':
                $kacheln($b['kacheln'], $wo, $i);
                break;
            case 'text':
                if ($b['titel'] === '' && $b['inhalt'] === '') { $add('leer', $wo . ' ist leer und erscheint nicht.', $i); break; }
                if ($b['titel'] !== '') $ueberschrift(2, $wo, $i);
                $md($b['inhalt'], $wo, $i);
                break;
            case 'bild':
                $m = web_medium((int)$b['medium']);
                if (!$m) { $add('leer', $wo . ': Kein Bild gewählt – der Baustein erscheint nicht.', $i); break; }
                if (!$b['dekorativ'] && $b['alt'] === '' && trim((string)$m['alt']) === '') {
                    $add('barriere', $wo . ': Alternativtext fehlt. Beschreibe kurz, was zu sehen ist – oder hake „nur Schmuck" an.', $i);
                }
                break;
            case 'hinweis':
                if ($b['text'] === '' && $b['titel'] === '') $add('leer', $wo . ' ist leer.', $i);
                $md($b['text'], $wo, $i);
                break;
            case 'kacheln':
                if (!$b['kacheln']) { $add('leer', $wo . ' hat keine Kacheln und erscheint nicht.', $i); break; }
                if ($b['titel'] !== '') $ueberschrift(2, $wo, $i);
                $kacheln($b['kacheln'], $wo, $i);
                break;
            case 'fragen':
                $ok = array_filter($b['eintraege'], fn ($f) => $f['frage'] !== '');
                if (!$ok) { $add('leer', $wo . ' hat keine Fragen und erscheint nicht.', $i); break; }
                $ueberschrift(2, $wo, $i);
                foreach ($ok as $f) {
                    if ($f['antwort'] === '') $add('tipp', $wo . ': Die Frage „' . $f['frage'] . '" hat keine Antwort.', $i);
                    $md($f['antwort'], $wo, $i);
                }
                break;
            case 'termine':
                if ($b['titel'] !== '') $ueberschrift(2, $wo, $i);
                if (!$b['wl'] && !$b['stupa']) $add('leer', $wo . ': Weder was.läuft noch StuPa gewählt – der Baustein erscheint nicht.', $i);
                elseif ($b['titel'] === '') $add('tipp', $wo . ': Ohne Überschrift steht die Liste ohne Einordnung da.', $i);
                break;
            case 'beitraege':
                if ($b['titel'] !== '') $ueberschrift(2, $wo, $i);
                if (web_beitragsseite_id() === 0) $add('leer', $wo . ': Es ist noch keine Seite für Beiträge festgelegt (Reiter Beiträge).', $i);
                elseif (!array_filter($seiten, fn ($s) => (string)$s['kind'] === 'beitrag' && (string)$s['status'] === 'live')) $add('leer', $wo . ': Noch kein Beitrag ist online – bis dahin erscheint der Baustein nicht.', $i);
                break;
            case 'dokumente':
                if ($b['titel'] !== '') $ueberschrift(2, $wo, $i);
                if (!$b['liste']) { $add('leer', $wo . ' enthält kein Dokument und erscheint nicht.', $i); break; }
                foreach ($b['liste'] as $n => $e) if (!web_dokument((int)$e['dok'])) $add('leer', $wo . ': Dokument ' . ($n + 1) . ' gibt es nicht (mehr).', $i);
                break;
        }
    }
    return $h;
}

// -----------------------------------------------------------------------------------------------
// Beiträge (News)
// -----------------------------------------------------------------------------------------------

/**
 * Die Seite, unter der die Beiträge liegen (/news/titel/). Eine normale Seite, die man im
 * Reiter Beiträge wählt; 0 = noch keine gewählt oder gelöscht.
 */
function web_beitragsseite_id(): int
{
    $id = (int)web_setting('beitraege_seite', '0');
    $s = $id > 0 ? web_seite($id) : null;
    return $s && (string)$s['kind'] === 'seite' ? $id : 0;
}

function web_beitraege(): array
{
    return web_db()->query("SELECT * FROM pages WHERE kind = 'beitrag' ORDER BY datum DESC, id DESC")->fetchAll();
}

/**
 * Beitragsseite festlegen. Vorhandene Beiträge ziehen mit um; waren sie online, leitet ihre alte
 * Adresse weiter (über web_seite_struktur).
 */
function web_beitragsseite_setzen(int $id, int $vonId): array
{
    $alle = array_column(web_seiten(), null, 'id');
    if (!isset($alle[$id]) || (string)$alle[$id]['kind'] !== 'seite') return ['ok' => false, 'msg' => 'Bitte eine normale Seite wählen.'];
    if (web_tiefe($id, $alle) >= WEB_MAX_TIEFE) return ['ok' => false, 'msg' => 'Diese Seite liegt zu tief – darunter passen keine Beiträge mehr.'];
    web_setting_set('beitraege_seite', (string)$id);
    foreach (web_beitraege() as $b) {
        if ((int)$b['parent_id'] !== $id) web_seite_struktur((int)$b['id'], (string)$b['slug'], $id, false, $vonId);
    }
    return ['ok' => true, 'msg' => 'Beiträge erscheinen jetzt unter „' . $alle[$id]['title'] . '" (' . web_pfad($alle[$id], $alle) . ').'];
}

/** Die übliche Beitragsseite in einem Schritt: „News" mit einer Liste aller Beiträge. */
function web_beitragsseite_anlegen(int $vonId): array
{
    $r = web_seite_anlegen('News', 0, $vonId);
    if (!$r['ok']) return $r;
    web_db()->prepare('UPDATE pages SET blocks = ? WHERE id = ?')
        ->execute([json_encode([['typ' => 'beitraege', 'titel' => '', 'anzahl' => 0]], JSON_UNESCAPED_UNICODE), $r['id']]);
    $s = web_beitragsseite_setzen($r['id'], $vonId);
    return ['ok' => $s['ok'], 'msg' => 'Seite „News" angelegt (noch als Entwurf). ' . $s['msg'], 'id' => $r['id']];
}

function web_beitrag_anlegen(string $titel, int $vonId): array
{
    $titel = mb_substr(trim($titel), 0, 120);
    $eltern = web_beitragsseite_id();
    if ($titel === '') return ['ok' => false, 'msg' => 'Der Beitrag braucht einen Titel.', 'id' => 0];
    if ($eltern === 0) return ['ok' => false, 'msg' => 'Erst festlegen, auf welcher Seite die Beiträge erscheinen.', 'id' => 0];
    $slug = web_slug_frei(web_slug($titel), $eltern);
    web_db()->prepare("INSERT INTO pages(parent_id, slug, title, kind, status, in_nav, sort, datum, blocks) VALUES(?,?,?,'beitrag','entwurf',0,0,?,?)")
        ->execute([$eltern, $slug, $titel, date('Y-m-d'), json_encode([['typ' => 'text', 'titel' => '', 'inhalt' => '']], JSON_UNESCAPED_UNICODE)]);
    $id = (int)web_db()->lastInsertId();
    web_log($vonId, 'angelegt', 'Beitrag: ' . $titel);
    return ['ok' => true, 'msg' => 'Beitrag „' . $titel . '" angelegt – noch als Entwurf.', 'id' => $id];
}

function web_beitrag_datum(int $id, string $datum): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $datum) || !checkdate((int)substr($datum, 5, 2), (int)substr($datum, 8, 2), (int)substr($datum, 0, 4))) return false;
    web_db()->prepare("UPDATE pages SET datum = ? WHERE id = ? AND kind = 'beitrag'")->execute([$datum, $id]);
    return true;
}

// -----------------------------------------------------------------------------------------------
// Dokumente
// -----------------------------------------------------------------------------------------------

function web_dokumente(): array
{
    return web_db()->query('SELECT d.*, f.ext, f.bytes, f.created_at AS stand, f.file FROM docs d
        LEFT JOIN doc_files f ON f.id = d.file_id ORDER BY d.title COLLATE NOCASE')->fetchAll();
}

function web_dokument(int $id): ?array
{
    $s = web_db()->prepare('SELECT d.*, f.ext, f.bytes, f.created_at AS stand, f.file FROM docs d LEFT JOIN doc_files f ON f.id = d.file_id WHERE d.id = ?');
    $s->execute([$id]);
    return $s->fetch() ?: null;
}

function web_dok_fassungen(int $docId): array
{
    $s = web_db()->prepare('SELECT * FROM doc_files WHERE doc_id = ? ORDER BY id DESC');
    $s->execute([$docId]);
    return $s->fetchAll();
}

/** Öffentliche Adresse, z. B. /dokumente/satzung.pdf – '' ohne Datei. */
function web_dok_pfad(array $d): string
{
    return (string)($d['ext'] ?? '') !== '' ? '/dokumente/' . $d['slug'] . '.' . $d['ext'] : '';
}

/** „PDF · 1,2 MB" */
function web_dok_groesse(int $bytes): string
{
    if ($bytes >= 1048576) return number_format($bytes / 1048576, 1, ',', '.') . ' MB';
    return max(1, (int)round($bytes / 1024)) . ' KB';
}

/** Hochgeladene Datei prüfen und ablegen. Rückgabe: ['ok','msg','file_id']. */
function web_dok_datei_speichern(array $file, int $docId, int $vonId, bool $lokal = false): array
{
    $fehler = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($fehler === UPLOAD_ERR_NO_FILE) return ['ok' => false, 'msg' => 'Keine Datei gewählt.', 'file_id' => 0];
    if ($fehler !== UPLOAD_ERR_OK || (int)($file['size'] ?? 0) > WEB_DOK_MAX_BYTES) {
        return ['ok' => false, 'msg' => 'Die Datei ist zu groß oder kam nicht vollständig an (höchstens ' . round(WEB_DOK_MAX_BYTES / 1048576) . ' MB).', 'file_id' => 0];
    }
    $tmp = (string)($file['tmp_name'] ?? '');
    if ($tmp === '' || (!is_uploaded_file($tmp) && !$lokal)) return ['ok' => false, 'msg' => 'Der Upload ist fehlgeschlagen.', 'file_id' => 0];
    $ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
    $mime = function_exists('finfo_open') ? (string)@finfo_file(finfo_open(FILEINFO_MIME_TYPE), $tmp) : '';
    if (!isset(WEB_DOK_TYPEN[$ext]) || !in_array($mime, WEB_DOK_TYPEN[$ext], true)) {
        return ['ok' => false, 'msg' => 'Erlaubt sind PDF, Word, Excel, PowerPoint und OpenDocument (' . implode(', ', array_keys(WEB_DOK_TYPEN)) . ').', 'file_id' => 0];
    }
    if (!is_dir(WEB_DOK_DIR)) @mkdir(WEB_DOK_DIR, 0775, true);
    $name = bin2hex(random_bytes(12)) . '.' . $ext;
    if (!($lokal ? @copy($tmp, WEB_DOK_DIR . '/' . $name) : @move_uploaded_file($tmp, WEB_DOK_DIR . '/' . $name))) {
        return ['ok' => false, 'msg' => 'Die Datei konnte nicht gespeichert werden.', 'file_id' => 0];
    }
    web_db()->prepare('INSERT INTO doc_files(doc_id, file, ext, orig_name, bytes, created_by) VALUES(?,?,?,?,?,?)')
        ->execute([$docId, $name, $ext, mb_substr((string)($file['name'] ?? ''), 0, 200), (int)filesize(WEB_DOK_DIR . '/' . $name), $vonId]);
    return ['ok' => true, 'msg' => '', 'file_id' => (int)web_db()->lastInsertId()];
}

/** Neues Dokument. Die Adresse leitet sich aus dem Titel ab und bleibt danach fest. */
function web_dok_anlegen(string $titel, array $file, bool $oeffentlichOk, int $vonId, bool $lokal = false): array
{
    $titel = mb_substr(trim($titel), 0, 160);
    if ($titel === '') return ['ok' => false, 'msg' => 'Das Dokument braucht einen Titel.', 'id' => 0];
    if (!$oeffentlichOk) return ['ok' => false, 'msg' => 'Bitte bestätige, dass das Dokument öffentlich sein darf.', 'id' => 0];
    $basis = web_slug($titel) ?: 'dokument';
    $slug = $basis;
    $st = web_db()->prepare('SELECT COUNT(*) FROM docs WHERE slug = ?');
    for ($n = 2; $n < 200; $n++) { $st->execute([$slug]); if ((int)$st->fetchColumn() === 0) break; $slug = $basis . '-' . $n; }
    $pdo = web_db();
    $eigene = !$pdo->inTransaction();
    if ($eigene) $pdo->beginTransaction();
    $pdo->prepare('INSERT INTO docs(slug, title, created_by) VALUES(?,?,?)')->execute([$slug, $titel, $vonId]);
    $id = (int)$pdo->lastInsertId();
    $r = web_dok_datei_speichern($file, $id, $vonId, $lokal);
    if (!$r['ok']) { if ($eigene) $pdo->rollBack(); else $pdo->prepare('DELETE FROM docs WHERE id = ?')->execute([$id]); return $r + ['id' => 0]; }
    $pdo->prepare('UPDATE docs SET file_id = ? WHERE id = ?')->execute([$r['file_id'], $id]);
    if ($eigene) $pdo->commit();
    web_log($vonId, 'dokument', $titel);
    return ['ok' => true, 'msg' => 'Dokument „' . $titel . '" gespeichert. Online steht es ab der nächsten Veröffentlichung unter ' . web_dok_pfad(web_dokument($id)) . '.', 'id' => $id];
}

/**
 * Fassung setzen (neu hochgeladen oder eine alte zurückgeholt). Ändert sich die Endung, ändert
 * sich die Adresse – die alte leitet dann weiter.
 */
function web_dok_fassung_setzen(int $docId, int $fileId, int $vonId): array
{
    $d = web_dokument($docId);
    $s = web_db()->prepare('SELECT * FROM doc_files WHERE id = ? AND doc_id = ?');
    $s->execute([$fileId, $docId]);
    $f = $s->fetch();
    if (!$d || !$f) return ['ok' => false, 'msg' => 'Diese Fassung gibt es nicht.'];
    $alt = web_dok_pfad($d);
    web_db()->prepare('UPDATE docs SET file_id = ? WHERE id = ?')->execute([$fileId, $docId]);
    $neu = web_dok_pfad(web_dokument($docId));
    if ($alt !== '' && $alt !== $neu) web_umleitung_setzen($alt, $neu);
    web_log($vonId, 'dokument', $d['title'] . ': Fassung vom ' . substr((string)$f['created_at'], 0, 16));
    return ['ok' => true, 'msg' => 'Fassung gesetzt. Online ab der nächsten Veröffentlichung unter ' . $neu . '.'];
}

function web_dok_titel(int $docId, string $titel): void
{
    $titel = mb_substr(trim($titel), 0, 160);
    if ($titel !== '') web_db()->prepare('UPDATE docs SET title = ? WHERE id = ?')->execute([$titel, $docId]);
}

/** Wo steht das Dokument? Dokumente-Bausteine und Links im Text (nach der Adresse gesucht). */
function web_dok_verwendung(int $docId): array
{
    $d = web_dokument($docId);
    if (!$d) return [];
    $pfad = '/dokumente/' . $d['slug'] . '.';
    $titel = [];
    foreach (web_seiten() as $s) {
        foreach ([(string)$s['blocks'], (string)$s['live']] as $j) {
            $treffer = str_contains($j, $pfad);
            $dat = json_decode($j, true);
            if (is_array($dat)) array_walk_recursive($dat, function ($v, $k) use (&$treffer, $docId) { if ($k === 'dok' && (int)$v === $docId) $treffer = true; });
            if ($treffer) { $titel[] = (string)$s['title']; break; }
        }
    }
    return $titel;
}

function web_dok_loeschen(int $docId, int $vonId): array
{
    $d = web_dokument($docId);
    if (!$d) return ['ok' => false, 'msg' => 'Dieses Dokument gibt es nicht mehr.'];
    if ($wo = web_dok_verwendung($docId)) return ['ok' => false, 'msg' => 'Das Dokument steckt noch in: ' . implode(', ', $wo) . '.'];
    foreach (web_dok_fassungen($docId) as $f) @unlink(WEB_DOK_DIR . '/' . $f['file']);
    web_db()->prepare('DELETE FROM docs WHERE id = ?')->execute([$docId]);
    web_log($vonId, 'dokument_geloescht', (string)$d['title']);
    return ['ok' => true, 'msg' => '„' . $d['title'] . '" gelöscht. Online verschwindet es mit der nächsten Veröffentlichung.'];
}

// -----------------------------------------------------------------------------------------------
// Termine aus der App: was.läuft und die StuPa-Sitzungen
// -----------------------------------------------------------------------------------------------

/**
 * Die nächsten Termine für einen Termine-Baustein, nach Beginn sortiert:
 * [['titel','start' (Y-m-d H:i),'ende','bis' (Y-m-d),'ort','label','url','abgesagt','bild' => ['name','quelle','credit']|null]].
 * Aus was.läuft nur freigegebene Veranstaltungen (keine Kurse, keine Demo-Einträge), solange das
 * Portal läuft; von den Sitzungen nur StuPa, nur Datum, Zeit und Ort.
 */
function web_termine(bool $wl, bool $stupa, int $anzahl): array
{
    $anzahl = max(1, min(12, $anzahl));
    $out = [];
    if ($wl && is_file(__DIR__ . '/wl-db.php')) {
        try {
            require_once __DIR__ . '/wl-db.php';
            $basis = wl_share_base();
            if (in_array(wl_mode(), ['on', 'soft'], true)) {
                foreach (wl_items_public(['kind' => 'event'], 40) as $it) {
                    if (!empty($it['demo'])) continue;
                    $bild = null;
                    if ((string)($it['bild'] ?? '') !== '' && is_file(WL_IMG_DIR . '/' . $it['bild'] . '.jpg')) {
                        $bild = ['name' => 'wl-' . $it['bild'] . '.jpg', 'quelle' => WL_IMG_DIR . '/' . $it['bild'] . '.jpg', 'credit' => ''];
                        $c = wl_db()->prepare('SELECT credit FROM images WHERE id = ?');
                        $c->execute([(int)$it['image_id']]);
                        $bild['credit'] = (string)$c->fetchColumn();
                    } elseif ($std = wl_item_std($it)) {
                        $q = __DIR__ . '/assets/wl-standard/' . $std['file'];
                        if (is_file($q)) $bild = ['name' => 'wls-' . $std['file'], 'quelle' => $q, 'credit' => (string)$std['credit']];
                    }
                    $ende = (string)$it['ends_at'];
                    $out[] = ['titel' => (string)$it['title'], 'start' => (string)$it['starts_at'], 'ende' => $ende,
                        'bis' => substr($ende !== '' ? $ende : (string)$it['starts_at'], 0, 10), 'ort' => (string)$it['ort'],
                        'label' => wl_cat_label((string)$it['cat']),
                        'url' => preg_match('~^https?://~i', $basis) ? $basis . '/v.php?id=' . (int)$it['id'] : '',
                        'abgesagt' => !empty($it['abgesagt']), 'bild' => $bild];
                }
            }
        } catch (\Throwable $e) {
            if (function_exists('app_log_error')) app_log_error('Website-Termine aus was.läuft: ' . $e->getMessage());
        }
    }
    if ($stupa && function_exists('db')) {
        $st = db()->query("SELECT title, starts_at, ends_at, location, cancelled FROM meetings
            WHERE kind = 'stupa' AND draft = 0 AND date(starts_at) >= date('now','localtime') ORDER BY starts_at LIMIT 12");
        foreach ($st->fetchAll() as $m) {
            $out[] = ['titel' => trim((string)$m['title']) !== '' ? (string)$m['title'] : 'Sitzung des Studierendenparlaments',
                'start' => substr((string)$m['starts_at'], 0, 16), 'ende' => substr((string)($m['ends_at'] ?? ''), 0, 16),
                'bis' => substr((string)$m['starts_at'], 0, 10), 'ort' => (string)$m['location'], 'label' => 'StuPa',
                'url' => '', 'abgesagt' => !empty($m['cancelled']), 'bild' => null];
        }
    }
    usort($out, fn ($a, $b) => strcmp($a['start'], $b['start']));
    return array_slice($out, 0, $anzahl);
}

/** Adresse von was.läuft für den Knopf „Alles auf was.läuft". '' = kein Knopf. */
function web_wl_adresse(): string
{
    if (!is_file(__DIR__ . '/wl-db.php')) return '';
    try {
        require_once __DIR__ . '/wl-db.php';
        $b = wl_share_base();
        return in_array(wl_mode(), ['on', 'soft'], true) && preg_match('~^https?://~i', $b) ? $b . '/' : '';
    } catch (\Throwable $e) { return ''; }
}
