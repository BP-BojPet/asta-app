<?php
declare(strict_types=1);
/**
 * Website – Renderer. EIN Renderer für Vorschau und Ausgabe: Was die Verwaltung in der Vorschau
 * sieht, ist Zeichen für Zeichen das, was der Generator schreibt. Der Unterschied steckt nur im
 * Kontext $ctx, der die Adressen baut:
 *   asset(name)          – Stylesheet, Skript, Schrift, Logo
 *   medium(datei)        – ein Bild aus der Medienablage
 *   link(pfad)           – eine Seite der Website ('/', '/impressum/')
 * Dazu: einst (web_einstellungen()), seiten (web_live_seiten()), pfad (die aktuelle Seite).
 *
 * Gestaltung, Farben und Schriftgrößen kommen ausschließlich aus assets/website/website.css.
 * Bausteine haben feste Felder und höchstens eine Variante – freies HTML gibt es nicht, und
 * jeder Text läuft durch web_h() bzw. web_md().
 */

function web_h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Symbole (Tabler-Umrisse, als Sprite eingebettet – keine Schriftdatei, keine fremde Quelle). */
function web_symbole(): array
{
    return [
        'bike'      => ['Fahrrad', '<circle cx="5" cy="18" r="3"/><circle cx="19" cy="18" r="3"/><path d="M12 19v-4l-3-3 5-4 2 3h3"/><circle cx="17" cy="5" r="1"/>'],
        'car'       => ['Auto', '<circle cx="7" cy="17" r="2"/><circle cx="17" cy="17" r="2"/><path d="M5 17H3v-6l2-5h9l4 5h1a2 2 0 0 1 2 2v4h-2m-4 0H9m-6-6h15m-6 0V6"/>'],
        'box'       => ['Kiste', '<path d="M12 3l8 4.5v9L12 21l-8-4.5v-9L12 3"/><path d="M12 12l8-4.5M12 12v9M12 12L4 7.5"/>'],
        'tool'      => ['Werkzeug', '<path d="M7 10h3V7L6.5 3.5a6 6 0 0 1 8 8l6 6a2.1 2.1 0 0 1-3 3l-6-6a6 6 0 0 1-8-8L7 10"/>'],
        'school'    => ['Hut', '<path d="M22 9L12 5 2 9l10 4 10-4v6"/><path d="M6 10.6V16a6 3 0 0 0 12 0v-5.4"/>'],
        'scale'     => ['Waage', '<path d="M7 20h10M6 6l6-1 6 1M12 3v17"/><path d="M9 12l-3-6-3 6a3 3 0 0 0 6 0M21 12l-3-6-3 6a3 3 0 0 0 6 0"/>'],
        'briefcase' => ['Koffer', '<rect x="3" y="7" width="18" height="13" rx="2"/><path d="M8 7V5a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2M12 12v.01M3 13a20 20 0 0 0 18 0"/>'],
        'file'      => ['Dokument', '<path d="M14 3v4a1 1 0 0 0 1 1h4"/><path d="M17 21H7a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h7l5 5v11a2 2 0 0 1-2 2zM9 9h1M9 13h6M9 17h6"/>'],
        'megafon'   => ['Megafon', '<path d="M18 8a3 3 0 0 1 0 6M10 8v11a1 1 0 0 1-1 1H8a1 1 0 0 1-1-1v-5"/><path d="M12 8l4.7-3.9A.6.6 0 0 1 18 4.6v12.8a.6.6 0 0 1-1 .5L12 14H4a1 1 0 0 1-1-1V9a1 1 0 0 1 1-1h8"/>'],
        'calendar'  => ['Kalender', '<rect x="4" y="5" width="16" height="16" rx="2"/><path d="M16 3v4M8 3v4M4 11h16"/>'],
        'users'     => ['Menschen', '<circle cx="9" cy="7" r="4"/><path d="M3 21v-2a4 4 0 0 1 4-4h4a4 4 0 0 1 4 4v2M16 3.1a4 4 0 0 1 0 7.8M21 21v-2a4 4 0 0 0-3-3.9"/>'],
        'heart'     => ['Herz', '<path d="M19.5 12.6L12 20l-7.5-7.4A5 5 0 1 1 12 6a5 5 0 1 1 7.5 6.6"/>'],
        'info'      => ['Info', '<circle cx="12" cy="12" r="9"/><path d="M12 8h.01M11 12h1v4h1"/>'],
        'link'      => ['Link', '<path d="M9 15l6-6M11 6l.5-.5a5 5 0 0 1 7 7l-.5.5M13 18l-.4.5a5 5 0 0 1-7-7L6 11"/>'],
        'mail'      => ['Mail', '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/>'],
        'pin'       => ['Ort', '<circle cx="12" cy="11" r="3"/><path d="M17.7 16.7L13.4 21a2 2 0 0 1-2.8 0l-4.3-4.3a8 8 0 1 1 11.3 0z"/>'],
        'clock'     => ['Uhr', '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 3"/>'],
        // Nur für den Rahmen der Seite, nicht zur Auswahl in Kacheln:
        'arrow'     => ['', '<path d="M5 12h14M13 18l6-6M13 6l6 6"/>'],
        'insta'     => ['', '<rect x="4" y="4" width="16" height="16" rx="4"/><circle cx="12" cy="12" r="3"/><path d="M16.5 7.5v.01"/>'],
        'down'      => ['', '<path d="M6 9l6 6 6-6"/>'],
        'lock'      => ['', '<rect x="5" y="11" width="14" height="10" rx="2"/><circle cx="12" cy="16" r="1"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>'],
        'menu'      => ['', '<path d="M4 6h16M4 12h16M4 18h16"/>'],
        'alert'     => ['', '<path d="M12 9v4M12 17h.01"/><path d="M10.2 3.9L2.4 17.5A2 2 0 0 0 4.1 20.5h15.8a2 2 0 0 0 1.7-3L13.8 3.9a2 2 0 0 0-3.6 0z"/>'],
    ];
}

/** Symbole, die man in Kacheln wählen kann. */
function web_symbole_wahl(): array
{
    return array_filter(array_map(fn ($s) => $s[0], web_symbole()), fn ($l) => $l !== '');
}

function web_ic(string $name, string $klasse = 'ic'): string
{
    return '<svg class="' . $klasse . '" aria-hidden="true"><use href="#i-' . web_h($name) . '"/></svg>';
}

/** Farben der Kacheln – feste Paare aus dem Stylesheet, keine freien Werte. */
function web_farben(): array
{
    return ['blau' => 'Hellblau', 'minze' => 'Minze', 'sonne' => 'Sonne', 'flieder' => 'Flieder'];
}

// -----------------------------------------------------------------------------------------------
// Text: eine kleine, sichere Auszeichnung
// -----------------------------------------------------------------------------------------------

/** Nur diese Linkziele sind erlaubt: Webadressen, Mail, Telefon, Pfade der Website, Sprungmarken. */
function web_link_ok(string $url): bool
{
    return (bool)preg_match('~^(https?://[^\s<>"]+|mailto:[^\s<>"]+|tel:[+\d ()/-]+|/[^\s<>"]*|#[\w-]+)$~i', $url);
}

/** **fett**, *kursiv*, [Text](Ziel). Erst maskieren, dann auszeichnen – so kommt kein HTML durch. */
function web_md_zeile(string $s, array $ctx): string
{
    $s = web_h($s);
    $s = preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $s);
    $s = preg_replace('/(?<![\w*])\*(?!\s)(.+?)(?<!\s)\*(?![\w*])/u', '<em>$1</em>', (string)$s);
    return (string)preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/u', static function ($m) use ($ctx) {
        $url = html_entity_decode($m[2], ENT_QUOTES, 'UTF-8');
        if (!web_link_ok($url)) return $m[1];
        $extern = (bool)preg_match('~^https?://~i', $url);
        if ($url[0] === '/' && isset($ctx['link'])) $url = ($ctx['link'])($url);
        return '<a href="' . web_h($url) . '"' . ($extern ? ' rel="noopener"' : '') . '>' . $m[1] . '</a>';
    }, (string)$s);
}

/**
 * Absätze (Leerzeile), Zeilenumbrüche, ## Überschrift, ### Unterüberschrift, - Liste, 1. Liste,
 * > Zitat. Mehr nicht – das Aussehen bestimmt das Stylesheet.
 */
function web_md(string $text, array $ctx = []): string
{
    $html = ''; $absatz = []; $liste = ''; $zitat = [];
    $flush = function () use (&$html, &$absatz, &$liste, &$zitat, $ctx) {
        if ($absatz) { $html .= '<p>' . implode('<br>', array_map(fn ($z) => web_md_zeile($z, $ctx), $absatz)) . '</p>'; $absatz = []; }
        if ($liste !== '') { $html .= '</' . $liste . '>'; $liste = ''; }
        if ($zitat) { $html .= '<blockquote><p>' . implode('<br>', array_map(fn ($z) => web_md_zeile($z, $ctx), $zitat)) . '</p></blockquote>'; $zitat = []; }
    };
    foreach (preg_split('/\R/u', $text) ?: [] as $zeile) {
        $t = trim($zeile);
        if ($t === '') { $flush(); continue; }
        if (preg_match('/^(#{2,3})\s+(.+)$/u', $t, $m)) {
            $flush(); $e = strlen($m[1]);
            $html .= "<h$e>" . web_md_zeile($m[2], $ctx) . "</h$e>";
        } elseif (preg_match('/^(?:([-*])|\d+[.)])\s+(.+)$/u', $t, $m)) {
            $art = $m[1] !== '' ? 'ul' : 'ol';
            $inhalt = $m[2];
            if ($absatz || $zitat || ($liste !== '' && $liste !== $art)) $flush();
            if ($liste === '') { $html .= '<' . $art . '>'; $liste = $art; }
            $html .= '<li>' . web_md_zeile($inhalt, $ctx) . '</li>';
        } elseif (preg_match('/^>\s?(.*)$/u', $t, $m)) {
            if ($absatz || $liste !== '') $flush();
            $zitat[] = $m[1];
        } else {
            if ($liste !== '' || $zitat) $flush();
            $absatz[] = $t;
        }
    }
    $flush();
    return $html;
}

// -----------------------------------------------------------------------------------------------
// Bausteine
// -----------------------------------------------------------------------------------------------

/**
 * Die Bausteine: Typ => [Name, Symbol, breit, Abschnitt]. `breit` = nutzt die volle Inhaltsbreite
 * statt der Lesespalte. `Abschnitt` ('farbig'/'grau') = läuft über die ganze Fensterbreite auf
 * eigener Fläche. Die Bühne gibt es nur als ersten Baustein; der Renderer stellt sie vor den Rest.
 */
function web_bausteine(): array
{
    return [
        'buehne'    => ['Kopfbereich', 'megafon', true, ''],
        'text'      => ['Text', 'file', false, ''],
        'bild'      => ['Bild', 'heart', false, ''],
        'hinweis'   => ['Hinweisbox', 'info', false, ''],
        'kacheln'   => ['Kacheln', 'box', true, ''],
        'fragen'    => ['Häufige Fragen', 'info', true, ''],
        'termine'   => ['Termine', 'calendar', true, 'farbig'],
        'beitraege' => ['Beiträge', 'megafon', true, 'grau'],
        'dokumente' => ['Dokumente', 'file', false, ''],
    ];
}

const WEB_MONATE = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
const WEB_TAGE_KURZ = ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'];

/** „17. November 2026" */
function web_datum_lang(string $ymd): string
{
    $t = strtotime(substr($ymd, 0, 10));
    return $t ? date('j', $t) . '. ' . WEB_MONATE[(int)date('n', $t) - 1] . ' ' . date('Y', $t) : '';
}

/** Datums-Etikett eines Termins: „Mi 25. Nov" oder „16.–23. Nov" (mehrtägig). */
function web_termin_etikett(string $start, string $ende): string
{
    $a = strtotime(substr($start, 0, 10)); $e = $ende !== '' ? strtotime(substr($ende, 0, 10)) : $a;
    if (!$a) return '';
    $mon = fn (int $t): string => mb_substr(WEB_MONATE[(int)date('n', $t) - 1], 0, 3);
    if ($e && $e > $a) {
        return date('n', $a) === date('n', $e) ? date('j', $a) . '.–' . date('j', $e) . '. ' . $mon($e)
            : date('j', $a) . '. ' . $mon($a) . ' – ' . date('j', $e) . '. ' . $mon($e);
    }
    return WEB_TAGE_KURZ[(int)date('w', $a)] . ' ' . date('j', $a) . '. ' . $mon($a);
}

/** Ziel einer Kachel oder eines Knopfs: 'seite:12' oder eine Adresse. '' = nicht (mehr) erreichbar. */
function web_ziel(string $ziel, array $ctx): string
{
    if (preg_match('/^seite:(\d+)$/', $ziel, $m)) {
        foreach ($ctx['seiten'] ?? [] as $s) if ((int)$s['id'] === (int)$m[1]) return ($ctx['link'])($s['pfad']);
        return '';
    }
    if (!web_link_ok($ziel)) return '';
    return $ziel[0] === '/' ? ($ctx['link'])($ziel) : $ziel;
}

/** Die Kacheln (auf der Startseite im Raster mit dem Sekretariat). */
function web_kachel_html(array $k, array $ctx): string
{
    $titel = trim((string)($k['titel'] ?? ''));
    $href = web_ziel((string)($k['ziel'] ?? ''), $ctx);
    if ($titel === '' || $href === '') return '';
    $sym = isset(web_symbole_wahl()[$k['symbol'] ?? '']) ? (string)$k['symbol'] : 'arrow';
    $farbe = isset(web_farben()[$k['farbe'] ?? '']) ? (string)$k['farbe'] : 'blau';
    $text = trim((string)($k['text'] ?? ''));
    return '<a class="zelle angebot f-' . $farbe . '" href="' . web_h($href) . '"><span class="oben"><span class="sym">'
        . web_ic($sym) . '</span>' . web_ic('arrow', 'ic pfeil') . '</span><span><h3>' . web_h($titel) . '</h3>'
        . ($text !== '' ? '<span class="kachel-text">' . web_h($text) . '</span>' : '') . '</span></a>';
}

/** Karte „Öffnungszeiten" mit Live-Anzeige. Die Uhrzeit rechnet website.js im Browser. */
function web_zeiten_html(array $ctx): string
{
    $e = $ctx['einst'];
    $zeiten = web_zeiten((string)$e['zeiten']);
    if (!$zeiten) return '';
    $js = [];
    foreach ($zeiten as $tag => $l) $js[$tag % 7] = $l;          // JS zählt Sonntag als 0
    $zeilen = '';
    foreach ($zeiten as $tag => $l) {
        $zeilen .= '<li data-tag="' . ($tag % 7) . '"><span>' . web_h(WEB_WOCHENTAGE[$tag][1]) . '</span><span>'
            . web_h(implode(', ', array_map(fn ($z) => $z[0] . '–' . $z[1], $l))) . '</span></li>';
    }
    $zu = [];
    foreach ([1, 2, 3, 4, 5] as $t) if (!isset($zeiten[$t])) $zu[] = WEB_WOCHENTAGE[$t][0];
    if ($zu) $zeilen .= '<li><span>' . web_h(implode(', ', $zu)) . '</span><span>geschlossen</span></li>';
    $ort = implode(' · ', array_filter(array_map('trim', preg_split('/\R/u', (string)$e['anschrift']) ?: [])));
    return '<div class="zelle z-zeiten" data-status data-zeiten="' . web_h((string)json_encode($js)) . '">'
        . '<h3>' . web_ic('clock') . web_h((string)$e['zeiten_titel']) . '</h3>'
        . '<p class="gross"><span data-kurz>Öffnungszeiten</span></p><p class="lang" data-lang></p>'
        . '<ul>' . $zeilen . '</ul>'
        . ($ort !== '' ? '<p class="ort">' . web_ic('pin') . web_h($ort) . '</p>' : '') . '</div>';
}

/** Hintergrund der Bühne: Muster aus den Angebots-Symbolen. */
function web_buehne_grund(): string
{
    $uses = [['bike', 15, 15, 0], ['car', 125, 15, -8], ['box', 235, 15, 6], ['tool', 55, 125, -14], ['school', 165, 125, -14],
             ['scale', 275, 125, 12], ['briefcase', 15, 235, -14], ['file', 125, 235, 0], ['megafon', 235, 235, 12]];
    $u = '';
    foreach ($uses as [$n, $x, $y, $r]) {
        $u .= '<use href="#i-' . $n . '" x="' . $x . '" y="' . $y . '" width="52" height="52" transform="rotate(' . $r . ' ' . ($x + 26) . ' ' . ($y + 26) . ')"/>';
    }
    return '<div class="buehne-grund" aria-hidden="true"><svg width="100%" height="100%" class="muster"><defs>'
        . '<pattern id="muster" width="330" height="330" patternUnits="userSpaceOnUse" patternTransform="rotate(-8)">' . $u
        . '</pattern></defs><rect width="100%" height="100%" fill="url(#muster)"/></svg></div>';
}

/** *Betontes* im Titel wird hellblau – mehr Gestaltung gibt es im Titel nicht. */
function web_titel_html(string $t): string
{
    return (string)preg_replace('/\*(.+?)\*/u', '<em>$1</em>', web_h($t));
}

function web_b_text(array $b, array $ctx): string
{
    $titel = trim((string)($b['titel'] ?? ''));
    return ($titel !== '' ? '<h2>' . web_h($titel) . '</h2>' : '') . web_md((string)($b['inhalt'] ?? ''), $ctx);
}

function web_b_hinweis(array $b, array $ctx): string
{
    $art = in_array($b['art'] ?? '', ['info', 'wichtig', 'warnung'], true) ? (string)$b['art'] : 'info';
    $titel = trim((string)($b['titel'] ?? ''));
    return '<div class="hinweis h-' . $art . '" role="note">' . web_ic($art === 'info' ? 'info' : 'alert')
        . '<div>' . ($titel !== '' ? '<p class="h-titel">' . web_h($titel) . '</p>' : '') . web_md((string)($b['text'] ?? ''), $ctx) . '</div></div>';
}

function web_b_bild(array $b, array $ctx): string
{
    $m = web_medium((int)($b['medium'] ?? 0));
    if (!$m) return '';
    // Leer im Baustein = Angaben aus der Bilderablage.
    $alt = !empty($b['dekorativ']) ? '' : (trim((string)($b['alt'] ?? '')) ?: trim((string)$m['alt']));
    $src = []; $webp = [];
    foreach (WEB_IMG_GROESSEN as $g) {
        $breite = (int)$m['w'] >= (int)$m['h'] ? min($g, (int)$m['w']) : (int)round($g * (int)$m['w'] / max(1, (int)$m['h']));
        $src[] = ($ctx['medium'])($m['file'] . '-' . $g . '.jpg') . ' ' . $breite . 'w';
        if (is_file(WEB_MEDIEN_DIR . '/' . $m['file'] . '-' . $g . '.webp')) $webp[] = ($ctx['medium'])($m['file'] . '-' . $g . '.webp') . ' ' . $breite . 'w';
    }
    $groessen = '(min-width: 900px) 760px, 100vw';
    $img = '<img src="' . web_h(($ctx['medium'])($m['file'] . '-' . WEB_IMG_GROESSEN[0] . '.jpg')) . '" srcset="' . web_h(implode(', ', $src))
        . '" sizes="' . $groessen . '" width="' . (int)$m['w'] . '" height="' . (int)$m['h'] . '" alt="' . web_h($alt) . '" loading="lazy" decoding="async">';
    $bild = $webp ? '<picture><source type="image/webp" srcset="' . web_h(implode(', ', $webp)) . '" sizes="' . $groessen . '">' . $img . '</picture>' : $img;
    $unter = trim((string)($b['unterschrift'] ?? ''));
    $quelle = trim((string)($b['quelle'] ?? '')) ?: trim((string)$m['credit']);
    $cap = ($unter !== '' ? web_h($unter) : '') . ($quelle !== '' ? ' <span class="quelle">' . web_h($quelle) . '</span>' : '');
    return '<figure class="bild">' . $bild . (trim($cap) !== '' ? '<figcaption>' . $cap . '</figcaption>' : '') . '</figure>';
}

function web_b_kacheln(array $b, array $ctx): string
{
    $k = '';
    foreach ((array)($b['kacheln'] ?? []) as $eintrag) if (is_array($eintrag)) $k .= web_kachel_html($eintrag, $ctx);
    if ($k === '') return '';
    $titel = trim((string)($b['titel'] ?? ''));
    return ($titel !== '' ? '<h2>' . web_h($titel) . '</h2>' : '') . '<div class="kacheln">' . $k . '</div>';
}

function web_b_fragen(array $b, array $ctx): string
{
    $eintraege = '';
    foreach ((array)($b['eintraege'] ?? []) as $i => $f) {
        if (!is_array($f) || trim((string)($f['frage'] ?? '')) === '') continue;
        $eintraege .= '<details' . ($i === 0 ? ' open' : '') . '><summary>' . web_h(trim((string)$f['frage'])) . web_ic('down') . '</summary>'
            . '<div class="antwort">' . web_md((string)($f['antwort'] ?? ''), $ctx) . '</div></details>';
    }
    if ($eintraege === '') return '';
    $titel = trim((string)($b['titel'] ?? '')) ?: 'Häufige Fragen';
    $unter = trim((string)($b['unter'] ?? ''));
    return '<div class="fragen"><div><h2>' . web_h($titel) . '</h2>' . ($unter !== '' ? '<div class="unter">' . web_md($unter, $ctx) . '</div>' : '')
        . '</div><div>' . $eintraege . '</div></div>';
}

/** Überschrift mit Weiter-Link rechts daneben (Termine, Beiträge). */
function web_titelzeile(string $titel, string $href, string $linktext, string $klasse = 'weiter'): string
{
    if ($titel === '' && $href === '') return '';
    return '<div class="titelzeile">' . ($titel !== '' ? '<h2>' . web_h($titel) . '</h2>' : '<span></span>')
        . ($href !== '' ? '<a class="' . $klasse . '" href="' . web_h($href) . '">' . web_h($linktext) . ' ' . web_ic('arrow') . '</a>' : '') . '</div>';
}

/**
 * Termine: was.läuft und StuPa, das erste groß. Die Daten holt $ctx['termine'] (beim Erzeugen
 * einmal je Baustein). Vergangenes blendet website.js nach Datum aus (data-bis), bis die nächste
 * Ausgabe es ohnehin weglässt.
 */
function web_b_termine(array $b, array $ctx): string
{
    $liste = isset($ctx['termine']) ? ($ctx['termine'])($b) : [];
    if (!$liste) return '';
    $li = '';
    foreach ($liste as $t) {
        $zeit = substr((string)$t['start'], 11, 5);
        $zeile = trim(($zeit !== '' && $zeit !== '00:00' ? $zeit . ' Uhr' : '') . ((string)$t['ort'] !== '' ? ' · ' . $t['ort'] : ''), ' ·');
        $bild = '';
        if (!empty($t['bild']) && isset($ctx['wlbild'])) {
            $bild = '<img src="' . web_h(($ctx['wlbild'])($t['bild'])) . '" alt="" loading="lazy" decoding="async">';
        }
        $innen = '<span class="innen"><span class="datum">' . web_h(web_termin_etikett((string)$t['start'], (string)$t['ende'])) . '</span>'
            . '<span class="art">' . web_h((string)$t['label']) . ($t['abgesagt'] ? ' · abgesagt' : '') . '</span>'
            . '<h3>' . web_h((string)$t['titel']) . '</h3>' . ($zeile !== '' ? '<span class="wann">' . web_h($zeile) . '</span>' : '')
            . (!empty($t['bild']['credit']) ? '<span class="credit">' . web_h((string)$t['bild']['credit']) . '</span>' : '') . '</span>';
        $kern = $t['url'] !== '' ? '<a href="' . web_h((string)$t['url']) . '">' . $bild . $innen . '</a>' : '<div class="ohne-link">' . $bild . $innen . '</div>';
        $li .= '<li class="termin' . ($bild === '' ? ' ohne-bild' : '') . ($t['abgesagt'] ? ' abgesagt' : '') . '" data-bis="' . web_h((string)$t['bis']) . '">' . $kern . '</li>';
    }
    $wl = !empty($b['wl']) ? (string)($ctx['wl_adresse'] ?? '') : '';
    return web_titelzeile(trim((string)($b['titel'] ?? '')), $wl, 'Alles auf was.läuft', 'weiter pille') . '<ul class="termine">' . $li . '</ul>';
}

/** Die neuesten Beiträge (anzahl 0 = alle), mit Link zur Beitragsseite. */
function web_b_beitraege(array $b, array $ctx): string
{
    $alle = array_values(array_filter($ctx['seiten'] ?? [], fn ($s) => (string)$s['kind'] === 'beitrag'));
    usort($alle, fn ($x, $y) => strcmp((string)$y['datum'], (string)$x['datum']) ?: (int)$y['id'] <=> (int)$x['id']);
    $n = (int)($b['anzahl'] ?? 3);
    $zeige = $n > 0 ? array_slice($alle, 0, $n) : $alle;
    if (!$zeige) return '';
    $li = '';
    foreach ($zeige as $s) {
        $teaser = trim((string)$s['fassung']['description']);
        $li .= '<li class="beitrag"><p class="meta"><time datetime="' . web_h((string)$s['datum']) . '">' . web_h(web_datum_lang((string)$s['datum'])) . '</time></p>'
            . '<h3><a href="' . web_h(($ctx['link'])($s['pfad'])) . '">' . web_h((string)$s['fassung']['title']) . '</a></h3>'
            . ($teaser !== '' ? '<p>' . web_h($teaser) . '</p>' : '') . '</li>';
    }
    $mehr = '';
    if ($n > 0 && count($alle) > 0) {
        foreach ($ctx['seiten'] ?? [] as $s) {
            if ((int)$s['id'] === (int)($ctx['beitragsseite'] ?? 0) && (string)$s['pfad'] !== (string)($ctx['pfad'] ?? '')) $mehr = ($ctx['link'])($s['pfad']);
        }
    }
    return web_titelzeile(trim((string)($b['titel'] ?? '')), $mehr, 'Alle Beiträge') . '<ul class="news">' . $li . '</ul>';
}

/** Liste zum Herunterladen: Titel, Art, Größe, Stand. */
function web_b_dokumente(array $b, array $ctx): string
{
    $li = '';
    foreach ((array)($b['liste'] ?? []) as $e) {
        $d = web_dokument((int)($e['dok'] ?? 0));
        if (!$d || web_dok_pfad($d) === '') continue;
        $li .= '<li><a href="' . web_h(($ctx['link'])(web_dok_pfad($d))) . '">' . web_ic('file') . '<span><b>' . web_h((string)$d['title']) . '</b>'
            . '<small>' . web_h(strtoupper((string)$d['ext']) . ' · ' . web_dok_groesse((int)$d['bytes']) . ' · Stand ' . date('d.m.Y', (int)strtotime((string)$d['stand']))) . '</small></span></a></li>';
    }
    if ($li === '') return '';
    $titel = trim((string)($b['titel'] ?? ''));
    return ($titel !== '' ? '<h2>' . web_h($titel) . '</h2>' : '') . '<ul class="dokumente">' . $li . '</ul>';
}

/** Ein Baustein unterhalb der Bühne. Unbekannte Typen erscheinen nicht – nie als Rohdaten. */
function web_baustein_html(array $b, array $ctx): string
{
    $typ = (string)($b['typ'] ?? '');
    if (!empty($b['aus']) || $typ === 'buehne' || !isset(web_bausteine()[$typ])) return '';
    $fn = 'web_b_' . $typ;
    $inner = $fn($b, $ctx);
    if ($inner === '') return '';
    $breit = web_bausteine()[$typ][2];
    return '<div class="b b-' . $typ . ($breit ? ' breit' : '') . '">' . $inner . '</div>';
}

/**
 * Alle Bausteine unter der Bühne: normale in die Lesespalte, Abschnitte (Termine, Beiträge) über
 * die ganze Breite auf eigener Fläche – dazwischen schließt und öffnet sich die Spalte.
 */
function web_bausteine_html(array $bloecke, array $ctx): string
{
    $html = ''; $spalte = '';
    foreach ($bloecke as $b) {
        $teil = web_baustein_html($b, $ctx);
        if ($teil === '') continue;
        $abschnitt = web_bausteine()[(string)$b['typ']][3] ?? '';
        if ($abschnitt === '') { $spalte .= $teil; continue; }
        if ($spalte !== '') { $html .= '<div class="huelle seite">' . $spalte . '</div>'; $spalte = ''; }
        $html .= '<section class="abschnitt ' . $abschnitt . '"><div class="huelle">' . $teil . '</div></section>';
    }
    return $html . ($spalte !== '' ? '<div class="huelle seite">' . $spalte . '</div>' : '');
}

// -----------------------------------------------------------------------------------------------
// Seite
// -----------------------------------------------------------------------------------------------

/** Hauptnavigation: oberste Ebene, öffentlich, „im Menü". */
function web_nav_seiten(array $ctx): array
{
    return array_values(array_filter($ctx['seiten'] ?? [], fn ($s) => (string)$s['kind'] === 'seite'
        && (int)$s['parent_id'] === 0 && (int)$s['in_nav'] === 1));
}

function web_kopf_html(array $ctx): string
{
    $e = $ctx['einst'];
    $links = '';
    foreach (web_nav_seiten($ctx) as $s) {
        $aktiv = str_starts_with((string)$ctx['pfad'], (string)$s['pfad']);
        $links .= '<li><a href="' . web_h(($ctx['link'])($s['pfad'])) . '"' . ($aktiv ? ' aria-current="page"' : '') . '>'
            . web_h((string)$s['fassung']['title']) . '</a></li>';
    }
    $intern = trim((string)$e['intern_url']);
    $marke = '<a class="marke" href="' . web_h(($ctx['link'])('/')) . '"><img src="' . web_h(($ctx['asset'])('logo.png')) . '" alt="" width="57" height="40">'
        . '<span><b>' . web_h((string)$e['name']) . '</b>' . (trim((string)$e['untertitel']) !== '' ? '<small>' . web_h((string)$e['untertitel']) . '</small>' : '') . '</span></a>';
    return '<header class="kopf"><div class="huelle">' . $marke
        . ($links !== '' ? '<nav class="nav" aria-label="Hauptnavigation"><ul>' . $links . '</ul></nav>' : '')
        . ($intern !== '' ? '<a class="intern" href="' . web_h($intern) . '">' . web_ic('lock') . 'Intern</a>' : '')
        . (($links !== '' || $intern !== '') ? '<details class="menue"><summary>' . web_ic('menu') . 'Menü</summary><nav aria-label="Hauptnavigation (mobil)"><ul>'
            . $links . ($intern !== '' ? '<li><a href="' . web_h($intern) . '">Intern</a></li>' : '') . '</ul></nav></details>' : '')
        . '</div></header>';
}

function web_band_html(array $ctx): string
{
    $e = $ctx['einst'];
    $text = trim((string)($e['band_text'] ?? ''));
    if ($text === '') return '';
    $von = (string)($e['band_von'] ?? ''); $bis = (string)($e['band_bis'] ?? '');
    $heute = (string)($ctx['heute'] ?? date('Y-m-d'));
    if ($bis !== '' && $bis < $heute) return '';             // abgelaufen: gar nicht erst ausliefern
    $link = '';
    $ziel = web_ziel(trim((string)($e['band_ziel'] ?? '')), $ctx);
    if ($ziel !== '' && trim((string)($e['band_linktext'] ?? '')) !== '') $link = ' <a href="' . web_h($ziel) . '">' . web_h(trim((string)$e['band_linktext'])) . '</a>';
    // Das Skript blendet nach Datum ein und aus – die Seite muss dafür nicht neu erzeugt werden.
    return '<aside class="band" aria-label="Hinweis"' . ($von !== '' ? ' data-von="' . web_h($von) . '"' : '') . ($bis !== '' ? ' data-bis="' . web_h($bis) . '"' : '')
        . '><div class="huelle"><span class="jetzt">Jetzt</span><p>' . web_h($text) . $link . '</p></div></aside>';
}

function web_fuss_html(array $ctx): string
{
    $e = $ctx['einst'];
    $anschrift = array_filter(array_map('trim', preg_split('/\R/u', (string)$e['anschrift']) ?: []));
    $kontakt = '';
    if (trim((string)$e['mail']) !== '') $kontakt .= '<li>' . web_ic('mail') . '<a href="mailto:' . web_h(trim((string)$e['mail'])) . '">' . web_h(trim((string)$e['mail'])) . '</a></li>';
    $insta = ltrim(trim((string)$e['instagram']), '@');
    if ($insta !== '' && preg_match('/^[\w.]{1,30}$/', $insta)) $kontakt .= '<li>' . web_ic('insta') . '<a href="https://www.instagram.com/' . web_h($insta) . '/" rel="noopener">@' . web_h($insta) . '</a></li>';
    $recht = '';
    foreach ($ctx['seiten'] ?? [] as $s) if ((string)$s['kind'] === 'pflicht') {
        $recht .= '<li><a href="' . web_h(($ctx['link'])($s['pfad'])) . '">' . web_h((string)$s['fassung']['title']) . '</a></li>';
    }
    $intern = trim((string)$e['intern_url']);
    $copy = trim((string)$e['copyright']) !== '' ? trim((string)$e['copyright']) : '© ' . trim((string)$e['traeger']);
    return '<footer class="fuss"><div class="huelle"><div class="fuss-raster">'
        . '<div><a class="marke" href="' . web_h(($ctx['link'])('/')) . '"><img src="' . web_h(($ctx['asset'])('logo.png')) . '" alt="" width="57" height="40"><span><b>' . web_h((string)$e['name']) . '</b></span></a>'
        . '<address>' . web_h(trim((string)$e['traeger'])) . ($anschrift ? '<br>' . implode('<br>', array_map('web_h', $anschrift)) : '') . '</address></div>'
        . ($kontakt !== '' ? '<div><h2>Kontakt</h2><ul>' . $kontakt . '</ul></div>' : '')
        . ($recht !== '' ? '<div><h2>Rechtliches</h2><ul>' . $recht . '</ul></div>' : '')
        . ($intern !== '' ? '<div><h2>Für Mitglieder</h2><ul><li><a href="' . web_h($intern) . '">Intern anmelden</a></li></ul></div>' : '')
        . '</div><p class="fuss-unten">' . web_h($copy) . '</p></div></footer>';
}

function web_sprite(): string
{
    $s = '';
    foreach (web_symbole() as $n => [, $pfade]) $s .= '<symbol id="i-' . $n . '" viewBox="0 0 24 24">' . $pfade . '</symbol>';
    return '<svg width="0" height="0" class="sprite" aria-hidden="true">' . $s . '</svg>';
}

/**
 * Eine komplette Seite. $seite: Zeile aus web_live_seiten() (mit 'pfad' und 'fassung') oder ein
 * gleich gebauter Vorschau-Datensatz. Gibt fertiges HTML zurück.
 */
function web_seite_html(array $seite, array $ctx): string
{
    $e = $ctx['einst'];
    $f = $seite['fassung'];
    $ctx['pfad'] = (string)$seite['pfad'];
    $bloecke = array_values(array_filter($f['blocks'], 'is_array'));
    $buehne = (isset($bloecke[0]) && ($bloecke[0]['typ'] ?? '') === 'buehne' && empty($bloecke[0]['aus'])) ? array_shift($bloecke) : null;
    $istStart = (string)$seite['kind'] === 'start';
    $titel = $istStart ? (string)$e['name'] : (string)$f['title'] . ' – ' . (string)$e['name'];
    $beschr = trim((string)$f['description']);
    $basis = rtrim(trim((string)$e['basis_url']), '/');

    $kopf = '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . web_h($titel) . '</title>'
        . ($beschr !== '' ? '<meta name="description" content="' . web_h($beschr) . '">' : '')
        . (($e['suchmaschinen'] ?? '0') === '1' ? '' : '<meta name="robots" content="noindex, nofollow">')
        . ($basis !== '' ? '<link rel="canonical" href="' . web_h($basis . $seite['pfad']) . '"><meta property="og:url" content="' . web_h($basis . $seite['pfad']) . '">' : '')
        . '<meta property="og:title" content="' . web_h($istStart ? (string)$e['name'] : (string)$f['title']) . '"><meta property="og:type" content="website">'
        . ($beschr !== '' ? '<meta property="og:description" content="' . web_h($beschr) . '">' : '')
        . '<link rel="preload" href="' . web_h(($ctx['asset'])('outfit.woff2')) . '" as="font" type="font/woff2" crossorigin>'
        . '<link rel="stylesheet" href="' . web_h(($ctx['asset'])('website.css')) . '">'
        . '<link rel="icon" href="' . web_h(($ctx['asset'])('icon.png')) . '">'
        . '<script src="' . web_h(($ctx['asset'])('website.js')) . '" defer></script>'
        . '</head><body>' . web_sprite() . '<a class="springen" href="#inhalt">Zum Inhalt springen</a>' . ($ctx['vorschau_leiste'] ?? '') . web_band_html($ctx);

    if ($buehne) {
        $kacheln = '';
        foreach ((array)($buehne['kacheln'] ?? []) as $k) if (is_array($k)) $kacheln .= web_kachel_html($k, $ctx);
        $zeiten = !empty($buehne['sekretariat']) ? web_zeiten_html($ctx) : '';
        $aug = trim((string)($buehne['augenbraue'] ?? ''));
        $lead = trim((string)($buehne['lead'] ?? ''));
        $html = '<div class="buehne' . (($kacheln . $zeiten) === '' ? ' ohne-raster' : '') . '">' . web_buehne_grund() . web_kopf_html($ctx)
            . '<div class="huelle buehne-inhalt" id="inhalt">' . ($aug !== '' ? '<p class="augenbraue">' . web_h($aug) . '</p>' : '')
            . '<h1>' . web_titel_html(trim((string)($buehne['titel'] ?? '')) ?: (string)$f['title']) . '</h1>'
            . ($lead !== '' ? '<p class="lead">' . web_h($lead) . '</p>' : '') . '</div></div>'
            . '<main>' . (($kacheln . $zeiten) !== '' ? '<section class="huelle raster' . ($zeiten === '' ? ' ohne-zeiten' : '') . '" aria-label="Angebote">' . $zeiten . $kacheln . '</section>' : '');
    } else {
        $datum = (string)$seite['kind'] === 'beitrag' && (string)($seite['datum'] ?? '') !== ''
            ? '<p class="augenbraue"><time datetime="' . web_h((string)$seite['datum']) . '">' . web_h(web_datum_lang((string)$seite['datum'])) . '</time></p>' : '';
        $html = '<div class="buehne klein">' . web_buehne_grund() . web_kopf_html($ctx)
            . '<div class="huelle buehne-inhalt" id="inhalt">' . $datum . '<h1>' . web_h((string)$f['title']) . '</h1>'
            . ($beschr !== '' ? '<p class="lead">' . web_h($beschr) . '</p>' : '') . '</div></div><main>';
    }
    $html .= web_bausteine_html($bloecke, $ctx);
    return $kopf . $html . '</main>' . web_fuss_html($ctx) . '</body></html>';
}

/** Die Seite „Nicht gefunden" – gleiche Optik, Link zurück zur Startseite. */
function web_404_html(array $ctx): string
{
    $seite = ['kind' => 'seite', 'pfad' => '/404/', 'fassung' => ['title' => 'Seite nicht gefunden', 'description' => '',
        'blocks' => [['typ' => 'text', 'inhalt' => "Diese Adresse gibt es (nicht mehr). Vielleicht hilft die [Startseite](/) weiter."]]]];
    return web_seite_html($seite, $ctx);
}
