<?php
/**
 * Website – Verwaltung in der App. Seiten veröffentlichen, Ausgaben umschalten (Rückfall),
 * Einstellungen. Dazu die Vorschau: dieselbe Darstellung wie die öffentliche Seite, aber aus dem
 * Arbeitsstand und mit Adressen, die über diese Datei laufen.
 *
 * Zugang: Vorsitz und Admin immer, sonst wer unter „Wer pflegt die Website?" eingetragen ist.
 */
require __DIR__ . '/lib.php';
require_once __DIR__ . '/website-gen.php';
db();
require_login();
if (!web_darf()) {
    flash('Die Website pflegen nur Vorsitz, Admin und die dafür Eingetragenen.', 'error');
    redirect('dashboard.php');
}
$me = current_member();
$meId = $me ? (int)$me['id'] : 0;

// ---- Vorschau-Dateien: Stylesheet, Skript, Schrift, Logo, Bilder ----------------------------
if (isset($_GET['asset'])) {
    $n = (string)$_GET['asset'];
    $q = web_asset_quellen()[$n] ?? '';
    if ($q === '' || !is_file($q)) { http_response_code(404); exit; }
    $typen = ['css' => 'text/css; charset=utf-8', 'js' => 'text/javascript; charset=utf-8', 'woff2' => 'font/woff2', 'png' => 'image/png'];
    header('Content-Type: ' . ($typen[pathinfo($n, PATHINFO_EXTENSION)] ?? 'application/octet-stream'));
    header('Cache-Control: private, max-age=300');
    $inhalt = (string)file_get_contents($q);
    // Im Stylesheet steht die Schrift relativ (url(outfit.woff2)) – in der Vorschau läuft sie über diese Datei.
    if ($n === 'website.css') $inhalt = str_replace('url(outfit.woff2)', 'url(website.php?asset=outfit.woff2)', $inhalt);
    echo $inhalt;
    exit;
}
if (isset($_GET['medium'])) {
    $d = (string)$_GET['medium'];
    if (!preg_match('/^[0-9a-f]{24}-\d+\.(jpg|webp)$/', $d, $m) || !is_file(WEB_MEDIEN_DIR . '/' . $d)) { http_response_code(404); exit; }
    header('Content-Type: image/' . ($m[1] === 'jpg' ? 'jpeg' : 'webp'));
    header('Cache-Control: private, max-age=86400');
    readfile(WEB_MEDIEN_DIR . '/' . $d);
    exit;
}

// Terminbilder aus was.läuft und Dokumente – in der Vorschau über diese Datei.
if (isset($_GET['wlbild'])) {
    $n = (string)$_GET['wlbild'];
    require_once __DIR__ . '/wl-db.php';
    $q = preg_match('/^wl-([0-9A-Za-z_-]+)\.jpg$/', $n, $m) ? WL_IMG_DIR . '/' . $m[1] . '.jpg'
        : (preg_match('/^wls-([\w-]+\.jpe?g)$/', $n, $m) ? __DIR__ . '/assets/wl-standard/' . $m[1] : '');
    if ($q === '' || !is_file($q)) { http_response_code(404); exit; }
    header('Content-Type: image/jpeg');
    header('Cache-Control: private, max-age=86400');
    readfile($q);
    exit;
}
if (isset($_GET['dok'])) {
    $treffer = null;
    foreach (web_dokumente() as $d) if ($d['slug'] . '.' . $d['ext'] === (string)$_GET['dok']) $treffer = $d;
    if (!$treffer || !is_file(WEB_DOK_DIR . '/' . $treffer['file'])) { http_response_code(404); exit; }
    $typen = ['pdf' => 'application/pdf'];
    header('Content-Type: ' . ($typen[$treffer['ext']] ?? 'application/octet-stream'));
    header('Content-Disposition: ' . ($treffer['ext'] === 'pdf' ? 'inline' : 'attachment') . '; filename="' . $treffer['slug'] . '.' . $treffer['ext'] . '"');
    header('X-Content-Type-Options: nosniff');
    readfile(WEB_DOK_DIR . '/' . $treffer['file']);
    exit;
}

/**
 * Alle nicht versteckten Seiten mit ihrem ARBEITSSTAND – so verlinkt die Vorschau auch Entwürfe.
 * $auch: diese Seite auch dann, wenn sie versteckt ist (sie wird gerade bearbeitet).
 */
function web_vorschau_seiten(int $auch = 0): array
{
    $alle = array_column(web_seiten(), null, 'id');
    $out = [];
    foreach ($alle as $s) {
        if ((string)$s['status'] === 'versteckt' && (int)$s['id'] !== $auch) continue;
        $out[] = $s + ['pfad' => web_pfad($s, $alle), 'fassung' => ['title' => (string)$s['title'],
            'description' => (string)$s['description'], 'blocks' => web_bloecke((string)$s['blocks'])]];
    }
    return $out;
}

if (isset($_GET['vorschau'])) {
    $pfad = (string)$_GET['vorschau'];
    $seiten = web_vorschau_seiten((int)($_GET['id'] ?? 0));
    $treffer = null;
    foreach ($seiten as $s) if ($s['pfad'] === $pfad) $treffer = $s;
    $v = [];
    foreach (web_asset_quellen() as $n => $q) $v[$n] = is_file($q) ? substr((string)md5_file($q), 0, 8) : '0';
    $ctx = [
        'einst'  => web_einstellungen(),
        'seiten' => $seiten,
        'heute'  => date('Y-m-d'),
        'asset'  => fn (string $n): string => 'website.php?asset=' . rawurlencode($n) . '&v=' . ($v[$n] ?? '0'),
        'medium' => fn (string $d): string => 'website.php?medium=' . rawurlencode($d),
        'link'   => fn (string $p): string => str_starts_with($p, '/dokumente/') ? 'website.php?dok=' . rawurlencode(substr($p, 11))
            : 'website.php?vorschau=' . rawurlencode($p) . (empty($_GET['rahmen']) ? '' : '&rahmen=1'),
    ] + web_ctx_app_daten(fn (array $bild): string => 'website.php?wlbild=' . rawurlencode($bild['name']));
    // Im Editor steckt die Vorschau in einem Rahmen, der selbst sagt, was er zeigt.
    if (empty($_GET['rahmen'])) $ctx['vorschau_leiste'] = '<div class="vorschau-leiste"><div class="huelle"><span class="marker">Vorschau</span><span>'
        . ($treffer ? 'Arbeitsstand von „' . web_h((string)$treffer['title']) . '"' . ((string)$treffer['status'] === 'live' ? '' : ' – noch nicht veröffentlicht') : 'Diese Seite gibt es nicht')
        . '</span><a href="website.php">Zurück zur Verwaltung</a></div></div>';
    header('X-Robots-Tag: noindex, nofollow');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; font-src 'self'; frame-ancestors 'self'; base-uri 'self'; object-src 'none'");
    if (!$treffer) http_response_code(404);
    echo $treffer ? web_seite_html($treffer, $ctx) : web_404_html($ctx);
    exit;
}

// ---- Aktionen --------------------------------------------------------------------------------
$tabs = ['seiten' => ['label' => 'Seiten', 'icon' => 'ti-files'],
         'beitraege' => ['label' => 'Beiträge', 'icon' => 'ti-news'],
         'bilder' => ['label' => 'Bilder', 'icon' => 'ti-photo'],
         'dokumente' => ['label' => 'Dokumente', 'icon' => 'ti-file-download'],
         'ausgaben' => ['label' => 'Ausgaben', 'icon' => 'ti-history'],
         'einstellungen' => ['label' => 'Einstellungen', 'icon' => 'ti-settings']];
$tab = (string)($_GET['t'] ?? '');
if (!isset($tabs[$tab])) $tab = 'seiten';
$editId = (int)($_GET['seite'] ?? 0);

/** Antwort an den Editor (fetch). */
function web_json(array $d, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($d, JSON_UNESCAPED_UNICODE);
    exit;
}

/** Ein Bild für den Editor und die Bilderablage. */
function web_medium_daten(array $m): array
{
    return ['id' => (int)$m['id'], 'file' => (string)$m['file'], 'w' => (int)$m['w'], 'h' => (int)$m['h'],
            'alt' => (string)$m['alt'], 'credit' => (string)$m['credit']];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $a = (string)($_POST['action'] ?? '');
    $id = (int)($_POST['id'] ?? 0);
    $zurueck = 'website.php?t=' . $tab;
    $imEditor = 'website.php?seite=' . $id;
    $melde = function (array $r) { flash($r['msg'], $r['ok'] ? 'success' : 'error'); };
    switch ($a) {
        case 'speichern':
            $daten = json_decode((string)($_POST['fassung'] ?? ''), true);
            if (!is_array($daten)) web_json(['ok' => false, 'msg' => 'Die Änderung kam nicht vollständig an.'], 400);
            $r = web_seite_speichern($id, (int)($_POST['rev'] ?? -1), $daten, $meId);
            if (!$r['ok']) web_json($r, $r['konflikt'] ? 409 : 400);
            $s = web_seite($id);
            web_json($r + ['pruefung' => web_pruefen(['title' => (string)$s['title'], 'blocks' => $r['blocks']], web_seiten()),
                'geaendert' => web_seite_geaendert($s)]);
        case 'medium_hochladen':
            $r = web_medium_speichern($_FILES['bild'] ?? [], ['alt' => $_POST['alt'] ?? '', 'credit' => $_POST['credit'] ?? '',
                'rights_ok' => !empty($_POST['rights_ok'])], $meId);
            if (!empty($_POST['ajax'])) {
                $m = $r['ok'] ? web_medium($r['id']) : null;
                web_json(['ok' => $r['ok'], 'msg' => $r['msg'], 'medium' => $m ? web_medium_daten($m) : null], $r['ok'] ? 200 : 400);
            }
            $melde($r);
            $zurueck = 'website.php?t=bilder';
            break;
        case 'medium_aendern':
            web_medium_aendern($id, (string)($_POST['alt'] ?? ''), (string)($_POST['credit'] ?? ''));
            flash('Bildangaben gespeichert. Online erscheinen sie mit der nächsten Veröffentlichung.', 'success');
            $zurueck = 'website.php?t=bilder';
            break;
        case 'medium_loeschen':
            $melde(web_medium_loeschen($id, $meId));
            $zurueck = 'website.php?t=bilder';
            break;
        case 'beitrag_neu':
            $r = web_beitrag_anlegen((string)($_POST['title'] ?? ''), $meId);
            $melde($r);
            $zurueck = $r['ok'] ? 'website.php?seite=' . $r['id'] : 'website.php?t=beitraege';
            break;
        case 'beitragsseite':
            $melde(!empty($_POST['neu']) ? web_beitragsseite_anlegen($meId) : web_beitragsseite_setzen((int)($_POST['seite'] ?? 0), $meId));
            $zurueck = 'website.php?t=beitraege';
            break;
        case 'dok_neu':
            $melde(web_dok_anlegen((string)($_POST['title'] ?? ''), $_FILES['datei'] ?? [], !empty($_POST['oeffentlich_ok']), $meId));
            $zurueck = 'website.php?t=dokumente';
            break;
        case 'dok_fassung':
            $r = web_dokument($id) ? web_dok_datei_speichern($_FILES['datei'] ?? [], $id, $meId) : ['ok' => false, 'msg' => 'Dieses Dokument gibt es nicht mehr.', 'file_id' => 0];
            $melde($r['ok'] ? web_dok_fassung_setzen($id, $r['file_id'], $meId) : $r);
            $zurueck = 'website.php?t=dokumente#d' . $id;
            break;
        case 'dok_zurueck':
            $melde(web_dok_fassung_setzen($id, (int)($_POST['fassung'] ?? 0), $meId));
            $zurueck = 'website.php?t=dokumente#d' . $id;
            break;
        case 'dok_titel':
            web_dok_titel($id, (string)($_POST['title'] ?? ''));
            flash('Titel gespeichert. Die Adresse bleibt gleich.', 'success');
            $zurueck = 'website.php?t=dokumente#d' . $id;
            break;
        case 'dok_loeschen':
            $melde(web_dok_loeschen($id, $meId));
            $zurueck = 'website.php?t=dokumente';
            break;
        case 'neue_seite':
            $r = web_seite_anlegen((string)($_POST['title'] ?? ''), (int)($_POST['parent'] ?? 0), $meId);
            $melde($r);
            $zurueck = $r['ok'] ? 'website.php?seite=' . $r['id'] : 'website.php';
            break;
        case 'struktur':
            $r = web_seite_struktur($id, (string)($_POST['slug'] ?? ''), (int)($_POST['parent'] ?? 0), !empty($_POST['in_nav']), $meId);
            if ($r['ok'] && isset($_POST['datum']) && !web_beitrag_datum($id, (string)$_POST['datum'])) $r = ['ok' => false, 'msg' => 'Das Datum verstehe ich nicht.'];
            $melde($r);
            $zurueck = $imEditor;
            break;
        case 'verschieben':
            web_seite_verschieben($id, (int)($_POST['richtung'] ?? 0));
            $zurueck = 'website.php#s' . $id;
            break;
        case 'loeschen':
            $warOnline = (string)(web_seite($id)['status'] ?? '') === 'live';
            $r = web_seite_loeschen($id, $meId);
            if (!empty($_POST['beitrag'])) $zurueck = 'website.php?t=beitraege';
            if ($r['ok'] && $warOnline && web_ausgabe_pruefen(web_ausgabe_dir()) === '') {
                // War sie online, soll sie es nicht bis zur nächsten Veröffentlichung bleiben.
                $g = web_generieren($meId, 'Seite gelöscht');
                flash($r['msg'] . ($g['ok'] ? '' : ' ' . $g['msg']), $g['ok'] ? 'success' : 'error');
            } else $melde($r);
            break;
        case 'version_holen':
            $melde(web_version_holen($id, (int)($_POST['version'] ?? -1), $meId));
            $zurueck = $imEditor;
            break;
        case 'umleitung_loeschen':
            web_db()->prepare('DELETE FROM redirects WHERE id = ?')->execute([$id]);
            flash('Umleitung entfernt. Online wirkt das mit der nächsten Veröffentlichung.', 'success');
            break;
        case 'veroeffentlichen':
            $s = web_seite($id);
            if ($s) {
                web_seite_veroeffentlichen((int)$s['id'], $meId);
                $melde(web_generieren($meId, '„' . $s['title'] . '" veröffentlicht'));
            }
            if (!empty($_POST['editor'])) $zurueck = $imEditor;
            break;
        case 'alle_veroeffentlichen':
            $n = 0;
            foreach (web_seiten() as $s) if ((string)$s['status'] !== 'versteckt') { web_seite_veroeffentlichen((int)$s['id'], $meId); $n++; }
            $melde(web_generieren($meId, $n . ' Seiten veröffentlicht'));
            break;
        case 'verstecken':
            web_seite_verstecken($id, $meId);
            $melde(web_generieren($meId, 'Seite aus dem Netz genommen'));
            if (!empty($_POST['editor'])) $zurueck = $imEditor;
            break;
        case 'neu_erzeugen':
            $melde(web_generieren($meId, 'von Hand neu erzeugt'));
            $zurueck = 'website.php?t=ausgaben';
            break;
        case 'aktivieren':
            $melde(web_ausgabe_aktivieren((string)($_POST['name'] ?? ''), $meId));
            $zurueck = 'website.php?t=ausgaben';
            break;
        case 'einstellungen':
            $fehler = [];
            foreach (web_einstellungs_felder() as $k => [$label, , $art]) {
                $v = $art === 'schalter' ? (!empty($_POST[$k]) ? '1' : '0') : trim(str_replace("\r\n", "\n", (string)($_POST[$k] ?? '')));
                if ($art === 'mail' && $v !== '' && !filter_var($v, FILTER_VALIDATE_EMAIL)) { $fehler[] = $label . ': keine gültige Mailadresse.'; continue; }
                if ($art === 'url' && $v !== '' && !preg_match('~^https?://[^\s<>"]+$~i', $v)) { $fehler[] = $label . ': bitte mit https:// angeben.'; continue; }
                if ($art === 'link' && $v !== '' && !preg_match('~^(https?://[^\s<>"]+|/[^\s<>"]*)$~i', $v)) { $fehler[] = $label . ': bitte eine Adresse mit https:// oder einen Pfad wie /planer/ angeben.'; continue; }
                if ($art === 'datum' && $v !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) { $fehler[] = $label . ': kein gültiges Datum.'; continue; }
                if ($k === 'ausgabe_dir' && ($f = web_ausgabe_pruefen(rtrim($v, '/')))) { $fehler[] = $f; continue; }
                web_setting_set($k, mb_substr($v, 0, 2000));
            }
            if ($schlecht = web_zeiten_fehler(web_setting('zeiten'))) $fehler[] = 'Diese Öffnungszeiten verstehe ich nicht: „' . implode('", „', $schlecht) . '" – bitte wie „Di 12:00-14:00".';
            if (can_admin() && isset($_POST['zust_modus'])) zust_form_speichern('website', $_POST);
            flash($fehler ? implode(' ', $fehler) : 'Einstellungen gespeichert. Online erscheinen sie mit der nächsten Veröffentlichung.', $fehler ? 'error' : 'success');
            $zurueck = 'website.php?t=einstellungen';
            break;
    }
    redirect($zurueck);
}

/** Auswahl der Oberseiten: nur normale Seiten, nicht die Seite selbst und nichts darunter. */
function web_oberseiten_optionen(array $alle, int $ohne, int $gewaehlt): string
{
    $verboten = $ohne > 0 ? web_pfade_mit_unterseiten($ohne, $alle) : [];
    $o = '<option value="0"' . ($gewaehlt === 0 ? ' selected' : '') . '>– keine (oberste Ebene) –</option>';
    foreach ($alle as $k) {
        if ((string)$k['kind'] !== 'seite' || isset($verboten[(int)$k['id']]) || web_tiefe((int)$k['id'], $alle) >= WEB_MAX_TIEFE) continue;
        $o .= '<option value="' . (int)$k['id'] . '"' . ((int)$k['id'] === $gewaehlt ? ' selected' : '') . '>'
            . h(str_repeat('– ', web_tiefe((int)$k['id'], $alle) - 1) . (string)$k['title']) . '  (' . h(web_pfad($k, $alle)) . ')</option>';
    }
    return $o;
}

/** Statusanzeige einer Seite. */
function web_status_pills(array $s): string
{
    $st = (string)$s['status'];
    $p = $st === 'live' ? '<span class="pill"><i class="ti ti-world"></i> online</span>'
        : ($st === 'versteckt' ? '<span class="pill"><i class="ti ti-eye-off"></i> versteckt</span>' : '<span class="pill"><i class="ti ti-pencil"></i> Entwurf</span>');
    if (web_seite_geaendert($s)) $p .= ' <span class="pill pill-important"><i class="ti ti-point-filled"></i> unveröffentlichte Änderungen</span>';
    return $p;
}

$alle = array_column(web_seiten(), null, 'id');
$edit = $editId > 0 ? ($alle[$editId] ?? null) : null;
if ($editId > 0 && !$edit) { flash('Diese Seite gibt es nicht mehr.', 'error'); redirect('website.php'); }

page_header($edit ? 'Bearbeiten: ' . (string)$edit['title'] : 'Website');
$einst = web_einstellungen();
$dir = web_ausgabe_dir();
$dirFehler = web_ausgabe_pruefen($dir);
?>
<?php if ($edit):
    // =========================================================================================
    // Editor
    // =========================================================================================
    $pfad = web_pfad($edit, $alle);
    $fassung = ['title' => (string)$edit['title'], 'description' => (string)$edit['description'], 'blocks' => web_bloecke((string)$edit['blocks'])];
    $kind = (string)$edit['kind'];
    $daten = [
        'id' => (int)$edit['id'], 'rev' => (int)$edit['rev'], 'kind' => $kind, 'pfad' => $pfad,
        'fassung' => $fassung, 'csrf' => csrf_token(),
        'vorschau' => 'website.php?vorschau=' . rawurlencode($pfad) . '&id=' . (int)$edit['id'] . '&rahmen=1',
        'seiten' => array_values(array_map(fn ($k) => ['id' => (int)$k['id'], 'title' => (string)$k['title'], 'pfad' => web_pfad($k, $alle), 'status' => (string)$k['status']], $alle)),
        'medien' => array_map('web_medium_daten', web_medien_liste()),
        'dokumente' => array_map(fn ($d) => ['id' => (int)$d['id'], 'title' => (string)$d['title'], 'pfad' => web_dok_pfad($d)], web_dokumente()),
        'bilderMoeglich' => bild_engine() !== '',
        'symbole' => web_symbole_wahl(), 'farben' => web_farben(),
        'bausteine' => array_map(fn ($b) => $b[0], web_bausteine()),
        'pruefung' => web_pruefen($fassung, array_values($alle)),
    ];
    $versionen = web_versionen((int)$edit['id']);
?>
<div class="web-editor" id="web-editor">
  <div class="we-kopf">
    <?php if ($kind === 'beitrag'): ?>
      <a class="btn secondary small" href="website.php?t=beitraege"><i class="ti ti-arrow-left"></i> Beiträge</a>
    <?php else: ?>
      <a class="btn secondary small" href="website.php"><i class="ti ti-arrow-left"></i> Seiten</a>
    <?php endif; ?>
    <div class="we-kopf-titel">
      <strong id="we-titel-anzeige"><?= h((string)$edit['title']) ?></strong>
      <span class="small muted"><code><?= h($pfad) ?></code></span>
      <span id="we-pills"><?= web_status_pills($edit) ?></span>
    </div>
    <span class="we-status small" id="we-status" aria-live="polite"><i class="ti ti-circle-check"></i> Gespeichert</span>
    <div class="we-kopf-a">
      <div class="we-geraet" role="group" aria-label="Vorschau-Größe">
        <button type="button" class="btn secondary small on" data-geraet="handy" aria-pressed="true"><i class="ti ti-device-mobile"></i> Handy</button>
        <button type="button" class="btn secondary small" data-geraet="desktop" aria-pressed="false"><i class="ti ti-device-desktop"></i> Desktop</button>
      </div>
      <a class="btn secondary small" href="<?= h('website.php?vorschau=' . rawurlencode($pfad) . '&id=' . (int)$edit['id']) ?>" target="_blank" rel="noopener"><i class="ti ti-external-link"></i> Groß</a>
      <form method="post" id="we-veroeffentlichen"><?= csrf_field() ?><input type="hidden" name="action" value="veroeffentlichen">
        <input type="hidden" name="id" value="<?= (int)$edit['id'] ?>"><input type="hidden" name="editor" value="1">
        <button class="btn small" type="submit"<?= $dirFehler !== '' ? ' disabled' : '' ?>><i class="ti ti-upload"></i> Veröffentlichen</button></form>
    </div>
  </div>
  <?php if ($dirFehler !== ''): ?>
    <div class="flash flash-error"><i class="ti ti-alert-triangle"></i> <?= h($dirFehler) ?> Das lässt sich unter <a href="website.php?t=einstellungen">Einstellungen</a> ändern.</div>
  <?php endif; ?>
  <noscript><div class="flash flash-error">Der Editor braucht JavaScript.</div></noscript>

  <div class="we-spalten">
    <div class="we-panel">
      <div class="card we-karte">
        <div class="form-row"><label for="we-title">Titel der Seite</label>
          <input type="text" id="we-title" data-feld="title" maxlength="120" value="<?= h((string)$edit['title']) ?>"></div>
        <div class="form-row" style="margin-top:.6rem"><label for="we-description"><?= $kind === 'start' ? 'Beschreibung für Suchmaschinen' : ($kind === 'beitrag' ? 'Kurzfassung' : 'Unterzeile und Beschreibung für Suchmaschinen') ?></label>
          <textarea id="we-description" data-feld="description" rows="2" maxlength="300"><?= h((string)$edit['description']) ?></textarea>
          <p class="small muted" style="margin:.2rem 0 0"><?= $kind === 'start' ? 'Erscheint in Suchergebnissen und Linkvorschauen.' : ($kind === 'beitrag' ? 'Ein, zwei Sätze – stehen in der Beitragsliste und unter dem Titel.' : 'Steht klein unter dem Seitentitel und in Suchergebnissen.') ?></p></div>
      </div>

      <div id="we-bloecke" class="we-bloecke"></div>

      <div class="card we-karte" id="we-pruefung-karte">
        <div class="we-karte-kopf"><i class="ti ti-accessible"></i> <strong>Prüfung</strong></div>
        <ul class="we-pruefung" id="we-pruefung"></ul>
      </div>

      <?php if ($kind !== 'start'): ?>
      <details class="card we-karte">
        <summary><i class="ti ti-route"></i> <strong>Adresse<?= $kind === 'seite' ? ' und Platz im Menü' : ($kind === 'beitrag' ? ' und Datum' : '') ?></strong></summary>
        <form method="post" style="margin-top:.7rem">
          <?= csrf_field() ?><input type="hidden" name="action" value="struktur"><input type="hidden" name="id" value="<?= (int)$edit['id'] ?>">
          <div class="form-row"><label for="we-slug">Adresse</label>
            <input type="text" id="we-slug" name="slug" value="<?= h((string)$edit['slug']) ?>" maxlength="80" pattern="[A-Za-z0-9äöüÄÖÜß\- ]+">
            <p class="small muted" style="margin:.2rem 0 0">Kleinbuchstaben, Ziffern und Bindestriche. Ändert sich die Adresse einer Seite, die schon online war, leitet die alte automatisch auf die neue um.</p></div>
          <?php if ($kind === 'beitrag'): ?>
            <div class="form-row" style="margin-top:.6rem"><label for="we-datum">Datum</label>
              <input type="date" id="we-datum" name="datum" value="<?= h((string)$edit['datum']) ?>" required>
              <p class="small muted" style="margin:.2rem 0 0">Steht über dem Titel; danach sind die Beiträge sortiert.</p></div>
          <?php endif; ?>
          <?php if ($kind === 'seite'): ?>
            <div class="form-row" style="margin-top:.6rem"><label for="we-parent">Liegt unter</label>
              <select id="we-parent" name="parent"><?= web_oberseiten_optionen($alle, (int)$edit['id'], (int)$edit['parent_id']) ?></select></div>
            <label class="wl-sw" style="margin-top:.7rem"><input type="checkbox" name="in_nav" value="1"<?= (int)$edit['in_nav'] === 1 ? ' checked' : '' ?>><span class="wl-sw-track"></span><span>Im Hauptmenü zeigen (nur oberste Ebene)</span></label>
          <?php endif; ?>
          <button class="btn secondary small" type="submit" style="margin-top:.7rem"><i class="ti ti-device-floppy"></i> Übernehmen</button>
        </form>
      </details>
      <?php endif; ?>

      <details class="card we-karte">
        <summary><i class="ti ti-history"></i> <strong>Versionen</strong> <span class="small muted">(<?= count($versionen) ?>)</span></summary>
        <p class="small muted">Jede Veröffentlichung ist eine Version. „In den Arbeitsstand holen" ersetzt, was du gerade bearbeitest – online ändert sich erst beim Veröffentlichen.</p>
        <?php if ((string)$edit['live'] !== '' && web_seite_geaendert($edit)): ?>
          <form method="post" data-confirm="Alle Änderungen seit der letzten Veröffentlichung verwerfen?" data-confirm-ok="Verwerfen">
            <?= csrf_field() ?><input type="hidden" name="action" value="version_holen"><input type="hidden" name="id" value="<?= (int)$edit['id'] ?>"><input type="hidden" name="version" value="0">
            <button class="btn secondary small" type="submit"><i class="ti ti-arrow-back-up"></i> Änderungen verwerfen</button></form>
        <?php endif; ?>
        <?php if (!$versionen): ?><p class="small muted" style="margin:.4rem 0 0">Noch nie veröffentlicht.</p><?php endif; ?>
        <?php foreach ($versionen as $v): $wer = (int)$v['created_by'] > 0 ? member_get((int)$v['created_by']) : null; ?>
          <div class="wl-adm-ent">
            <div class="wl-adm-ent-b small"><?= h(fmt_date(substr((string)$v['created_at'], 0, 10)) . ' ' . substr((string)$v['created_at'], 11, 5)) ?><?= $wer ? ' · ' . h(short_name((string)$wer['name'])) : '' ?></div>
            <div class="wl-adm-ent-a">
              <form method="post" data-confirm="Diese Version in den Arbeitsstand holen? Was du gerade bearbeitest, wird ersetzt." data-confirm-ok="Holen">
                <?= csrf_field() ?><input type="hidden" name="action" value="version_holen"><input type="hidden" name="id" value="<?= (int)$edit['id'] ?>"><input type="hidden" name="version" value="<?= (int)$v['id'] ?>">
                <button class="btn secondary small" type="submit"><i class="ti ti-arrow-back-up"></i> In den Arbeitsstand holen</button></form>
            </div>
          </div>
        <?php endforeach; ?>
      </details>
    </div>

    <div class="we-vorschau" id="we-vorschau">
      <div class="we-rahmen handy" id="we-rahmen"><iframe id="we-frame" title="Vorschau der Seite" src="<?= h($daten['vorschau']) ?>"></iframe></div>
    </div>
  </div>
</div>

<dialog class="we-dialog" id="we-medien" aria-labelledby="we-medien-titel">
  <div class="we-dialog-kopf"><h3 id="we-medien-titel"><i class="ti ti-photo"></i> Bild wählen</h3>
    <button type="button" class="btn secondary small" data-schliessen aria-label="Schließen"><i class="ti ti-x"></i></button></div>
  <div class="we-medien-raster" id="we-medien-raster"></div>
  <?php if (bild_engine() !== ''): ?>
  <form class="we-hochladen" id="we-hochladen">
    <strong class="small">Neues Bild hochladen</strong>
    <input type="file" name="bild" accept="image/jpeg,image/png,image/webp" required>
    <input type="text" name="alt" placeholder="Was ist zu sehen? (Alternativtext)" maxlength="300">
    <input type="text" name="credit" placeholder="Foto: Name / Quelle" maxlength="200">
    <label class="small"><input type="checkbox" name="rights_ok" value="1" required> Wir dürfen das Bild veröffentlichen (eigenes Foto oder Erlaubnis, erkennbare Personen sind einverstanden).</label>
    <button class="btn small" type="submit"><i class="ti ti-upload"></i> Hochladen</button>
  </form>
  <?php else: ?>
    <p class="small muted">Auf diesem Server können keine Bilder verarbeitet werden.</p>
  <?php endif; ?>
</dialog>

<script type="application/json" id="we-daten"><?= json_encode($daten, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script src="<?= h(asset_v('assets/website/editor.js')) ?>"></script>

<?php else: ?>
<h1><i class="ti ti-world-www"></i> Website</h1>
<nav class="wl-adm-tabs" aria-label="Bereiche">
  <?php foreach ($tabs as $tk => $td): ?>
    <a<?= $tk === $tab ? ' class="on" aria-current="page"' : '' ?> href="website.php?t=<?= h($tk) ?>"><i class="ti <?= h($td['icon']) ?>"></i> <?= h($td['label']) ?></a>
  <?php endforeach; ?>
</nav>

<?php if ($dirFehler !== ''): ?>
  <div class="flash flash-error"><i class="ti ti-alert-triangle"></i> <?= h($dirFehler) ?> Das lässt sich unter <a href="website.php?t=einstellungen">Einstellungen</a> ändern.</div>
<?php endif; ?>

<?php if ($tab === 'seiten'):
    // Baum: Startseite, dann normale Seiten (mit Unterseiten eingerückt), dann Pflichtseiten.
    $kinder = []; $beitragZahl = [];
    foreach ($alle as $k) {
        if ((string)$k['kind'] === 'beitrag') { $beitragZahl[(int)$k['parent_id']] = ($beitragZahl[(int)$k['parent_id']] ?? 0) + 1; continue; }
        $kinder[(string)$k['kind'] === 'seite' ? (int)$k['parent_id'] : -1][] = $k;
    }
    $reihe = [];
    $einhaengen = function (int $eltern, int $tiefe) use (&$einhaengen, &$reihe, $kinder) {
        foreach ($kinder[$eltern] ?? [] as $k) { $reihe[] = [$k, $tiefe]; $einhaengen((int)$k['id'], $tiefe + 1); }
    };
    foreach ($kinder[-1] ?? [] as $k) if ((string)$k['kind'] === 'start') $reihe[] = [$k, 0];
    $einhaengen(0, 0);
    foreach ($kinder[-1] ?? [] as $k) if ((string)$k['kind'] === 'pflicht') $reihe[] = [$k, 0];
    $hatKinder = array_map(fn ($l) => count($l), $kinder);
?>
  <div class="section-title" style="margin-top:.4rem"><i class="ti ti-files"></i> Seiten</div>
  <div class="card">
    <p class="small muted" style="margin-top:0">Jede Seite hat einen <strong>Arbeitsstand</strong>, den du bearbeitest, und – sobald veröffentlicht – einen
      <strong>öffentlichen Stand</strong>. Gespeichert wird beim Bearbeiten von selbst; online geht es erst mit „Veröffentlichen".</p>
    <?php foreach ($reihe as [$s, $tiefe]):
        $pfad = web_pfad($s, $alle);
        $live = (string)$s['status'] === 'live';
        $kind = (string)$s['kind'];
    ?>
      <div class="wl-adm-ent we-baum<?= (string)$s['status'] === 'versteckt' ? ' still' : '' ?>" id="s<?= (int)$s['id'] ?>" style="--tiefe:<?= $tiefe ?>">
        <div class="wl-adm-ent-b">
          <?php if ($tiefe > 0): ?><i class="ti ti-corner-down-right muted" aria-hidden="true"></i><?php endif; ?>
          <a href="website.php?seite=<?= (int)$s['id'] ?>"><strong><?= h((string)$s['title']) ?></strong></a>
          <?= web_status_pills($s) ?>
          <div class="small muted"><code><?= h($pfad) ?></code><?= $kind === 'pflicht' ? ' · Pflichtseite, steht im Fuß' : ($kind === 'seite' && $tiefe === 0 && (int)$s['in_nav'] === 1 ? ' · im Menü' : '') ?>
            <?= !empty($beitragZahl[(int)$s['id']]) ? ' · <a href="website.php?t=beitraege">' . (int)$beitragZahl[(int)$s['id']] . ' Beiträge</a>' : '' ?>
            <?= (string)$s['published_at'] !== '' ? ' · zuletzt veröffentlicht ' . h(fmt_date(substr((string)$s['published_at'], 0, 10))) : '' ?></div>
        </div>
        <div class="wl-adm-ent-a">
          <a class="btn small" href="website.php?seite=<?= (int)$s['id'] ?>"><i class="ti ti-pencil"></i> Bearbeiten</a>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="veroeffentlichen"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
            <button class="btn secondary small" type="submit"<?= $dirFehler !== '' ? ' disabled' : '' ?>><i class="ti ti-upload"></i> Veröffentlichen</button></form>
          <?php if ($kind !== 'start'): ?>
            <form method="post" class="we-pfeil"><?= csrf_field() ?><input type="hidden" name="action" value="verschieben"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>"><input type="hidden" name="richtung" value="-1">
              <button class="btn secondary small" type="submit" title="Nach oben" aria-label="„<?= h((string)$s['title']) ?>" nach oben"><i class="ti ti-arrow-up"></i></button></form>
            <form method="post" class="we-pfeil"><?= csrf_field() ?><input type="hidden" name="action" value="verschieben"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>"><input type="hidden" name="richtung" value="1">
              <button class="btn secondary small" type="submit" title="Nach unten" aria-label="„<?= h((string)$s['title']) ?>" nach unten"><i class="ti ti-arrow-down"></i></button></form>
          <?php endif; ?>
          <?php if ($live && $kind !== 'start'): ?>
            <form method="post" data-confirm="„<?= h((string)$s['title']) ?>" aus dem Netz nehmen? Gelöscht wird nichts – erneutes Veröffentlichen holt die Seite zurück." data-confirm-ok="Aus dem Netz nehmen">
              <?= csrf_field() ?><input type="hidden" name="action" value="verstecken"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
              <button class="btn secondary small" type="submit"><i class="ti ti-eye-off"></i> Verstecken</button></form>
          <?php endif; ?>
          <?php if ($kind === 'seite' && empty($hatKinder[(int)$s['id']]) && empty($beitragZahl[(int)$s['id']])): ?>
            <form method="post" data-confirm="„<?= h((string)$s['title']) ?>" endgültig löschen – mit allen Versionen?<?= $live ? ' Online verschwindet sie sofort.' : '' ?>" data-confirm-ok="Löschen">
              <?= csrf_field() ?><input type="hidden" name="action" value="loeschen"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
              <button class="btn secondary small" type="submit" aria-label="„<?= h((string)$s['title']) ?>" löschen"><i class="ti ti-trash"></i></button></form>
          <?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>

    <form method="post" class="we-neu">
      <?= csrf_field() ?><input type="hidden" name="action" value="neue_seite">
      <div class="form-row"><label for="neu-title">Neue Seite</label><input type="text" id="neu-title" name="title" maxlength="120" placeholder="Titel, z. B. Beratung" required></div>
      <div class="form-row"><label for="neu-parent">Liegt unter</label><select id="neu-parent" name="parent"><?= web_oberseiten_optionen($alle, 0, 0) ?></select></div>
      <button class="btn" type="submit"><i class="ti ti-plus"></i> Anlegen</button>
    </form>
    <form method="post" style="margin-top:1rem" data-confirm="Alle Seiten (außer versteckten) mit ihrem Arbeitsstand veröffentlichen?" data-confirm-ok="Alles veröffentlichen">
      <?= csrf_field() ?><input type="hidden" name="action" value="alle_veroeffentlichen">
      <button class="btn secondary" type="submit"<?= $dirFehler !== '' ? ' disabled' : '' ?>><i class="ti ti-upload"></i> Alles veröffentlichen</button>
    </form>
  </div>

  <?php $umleitungen = web_umleitungen(); if ($umleitungen): ?>
  <div class="section-title"><i class="ti ti-arrow-forward-up"></i> Umleitungen</div>
  <div class="card">
    <p class="small muted" style="margin-top:0">Entstehen von selbst, wenn sich die Adresse einer veröffentlichten Seite ändert – damit Links von außen weiter ankommen.</p>
    <?php foreach ($umleitungen as $u): ?>
      <div class="wl-adm-ent">
        <div class="wl-adm-ent-b small"><code><?= h((string)$u['from_path']) ?></code> <i class="ti ti-arrow-right"></i> <code><?= h((string)$u['to_path']) ?></code></div>
        <div class="wl-adm-ent-a"><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="umleitung_loeschen"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
          <button class="btn secondary small" type="submit" aria-label="Umleitung von <?= h((string)$u['from_path']) ?> entfernen"><i class="ti ti-trash"></i></button></form></div>
      </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

<?php elseif ($tab === 'beitraege'): $beitraege = web_beitraege(); $bsId = web_beitragsseite_id(); ?>
  <div class="section-title" style="margin-top:.4rem"><i class="ti ti-news"></i> Beiträge</div>
  <div class="card">
    <p class="small muted" style="margin-top:0">Beiträge sind Seiten mit Datum – für Neuigkeiten, Stellungnahmen, Berichte. Sie stehen nicht im Menü, sondern
      erscheinen von selbst überall, wo ein Baustein „Beiträge" steht (z. B. die neuesten drei auf der Startseite).</p>
    <?php if ($bsId === 0): ?>
      <div class="flash flash-info"><i class="ti ti-info-circle"></i> Leg zuerst fest, unter welcher Seite die Beiträge liegen – ihre Adresse ist dann z. B. <code>/news/titel/</code>.</div>
      <form method="post" style="margin:.6rem 0"><?= csrf_field() ?><input type="hidden" name="action" value="beitragsseite"><input type="hidden" name="neu" value="1">
        <button class="btn" type="submit"><i class="ti ti-plus"></i> Seite „News" dafür anlegen</button></form>
    <?php else: ?>
      <form method="post" class="we-neu" style="margin-top:0;padding-top:0;border-top:0">
        <?= csrf_field() ?><input type="hidden" name="action" value="beitrag_neu">
        <div class="form-row"><label for="b-title">Neuer Beitrag</label><input type="text" id="b-title" name="title" maxlength="120" placeholder="Titel" required></div>
        <button class="btn" type="submit"><i class="ti ti-plus"></i> Anlegen</button>
      </form>
    <?php endif; ?>
    <?php foreach ($beitraege as $s): $live = (string)$s['status'] === 'live'; ?>
      <div class="wl-adm-ent<?= (string)$s['status'] === 'versteckt' ? ' still' : '' ?>">
        <div class="wl-adm-ent-b">
          <a href="website.php?seite=<?= (int)$s['id'] ?>"><strong><?= h((string)$s['title']) ?></strong></a> <?= web_status_pills($s) ?>
          <div class="small muted"><?= h(fmt_date((string)$s['datum'])) ?> · <code><?= h(web_pfad($s, $alle)) ?></code></div>
        </div>
        <div class="wl-adm-ent-a">
          <a class="btn small" href="website.php?seite=<?= (int)$s['id'] ?>"><i class="ti ti-pencil"></i> Bearbeiten</a>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="veroeffentlichen"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
            <button class="btn secondary small" type="submit"<?= $dirFehler !== '' ? ' disabled' : '' ?>><i class="ti ti-upload"></i> Veröffentlichen</button></form>
          <?php if ($live): ?>
            <form method="post" data-confirm="„<?= h((string)$s['title']) ?>" aus dem Netz nehmen?" data-confirm-ok="Aus dem Netz nehmen">
              <?= csrf_field() ?><input type="hidden" name="action" value="verstecken"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
              <button class="btn secondary small" type="submit"><i class="ti ti-eye-off"></i> Verstecken</button></form>
          <?php endif; ?>
          <form method="post" data-confirm="„<?= h((string)$s['title']) ?>" endgültig löschen – mit allen Versionen?" data-confirm-ok="Löschen">
            <?= csrf_field() ?><input type="hidden" name="action" value="loeschen"><input type="hidden" name="beitrag" value="1"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
            <button class="btn secondary small" type="submit" aria-label="„<?= h((string)$s['title']) ?>" löschen"><i class="ti ti-trash"></i></button></form>
        </div>
      </div>
    <?php endforeach; ?>
    <?php if (!$beitraege && $bsId > 0): ?><p class="empty"><i class="ti ti-news-off"></i> Noch keine Beiträge.</p><?php endif; ?>
    <?php if ($bsId > 0): ?>
      <form method="post" class="we-zeile small" style="margin-top:1rem;align-items:center">
        <?= csrf_field() ?><input type="hidden" name="action" value="beitragsseite">
        <label for="b-seite">Beiträge liegen unter</label>
        <select id="b-seite" name="seite"><?php foreach ($alle as $k) if ((string)$k['kind'] === 'seite'): ?>
          <option value="<?= (int)$k['id'] ?>"<?= (int)$k['id'] === $bsId ? ' selected' : '' ?>><?= h((string)$k['title']) ?> (<?= h(web_pfad($k, $alle)) ?>)</option><?php endif; ?></select>
        <button class="btn secondary small" type="submit">Ändern</button>
      </form>
    <?php endif; ?>
  </div>

<?php elseif ($tab === 'dokumente'): $doks = web_dokumente(); ?>
  <div class="section-title" style="margin-top:.4rem"><i class="ti ti-file-download"></i> Dokumente</div>
  <div class="card">
    <p class="small muted" style="margin-top:0">Satzungen, Formulare, Ordnungen: Jedes Dokument hat eine feste Adresse wie <code>/dokumente/satzung.pdf</code>.
      Eine neue Fassung ersetzt die Datei unter derselben Adresse – Links bleiben gültig, ältere Fassungen lassen sich zurückholen.
      <strong>Alles hier ist ab der nächsten Veröffentlichung öffentlich abrufbar</strong>, auch wenn es auf keiner Seite verlinkt ist.</p>
    <form method="post" enctype="multipart/form-data" class="we-hochladen">
      <?= csrf_field() ?><input type="hidden" name="action" value="dok_neu">
      <strong class="small">Neues Dokument</strong>
      <input type="text" name="title" maxlength="160" placeholder="Titel, z. B. Satzung der Studierendenschaft" required>
      <input type="file" name="datei" accept=".pdf,.docx,.xlsx,.pptx,.odt,.ods" required>
      <label class="small"><input type="checkbox" name="oeffentlich_ok" value="1" required> Das Dokument darf öffentlich sein (keine internen Daten, keine Namen ohne Einverständnis).</label>
      <button class="btn small" type="submit"><i class="ti ti-upload"></i> Hochladen</button>
      <p class="small muted" style="margin:0">PDF, Word, Excel, PowerPoint oder OpenDocument, höchstens <?= round(WEB_DOK_MAX_BYTES / 1048576) ?> MB. Die Adresse ergibt sich aus dem Titel und bleibt danach fest.</p>
    </form>
  </div>
  <?php if (!$doks): ?><p class="empty"><i class="ti ti-file-off"></i> Noch keine Dokumente.</p><?php endif; ?>
  <?php foreach ($doks as $d): $wo = web_dok_verwendung((int)$d['id']); $fassungen = web_dok_fassungen((int)$d['id']); ?>
    <div class="card" id="d<?= (int)$d['id'] ?>">
      <div class="wl-adm-ent">
        <div class="wl-adm-ent-b">
          <strong><?= h((string)$d['title']) ?></strong>
          <div class="small muted"><code><?= h(web_dok_pfad($d)) ?></code> · <?= h(strtoupper((string)$d['ext']) . ' · ' . web_dok_groesse((int)$d['bytes'])) ?> · Stand <?= h(fmt_date(substr((string)$d['stand'], 0, 10))) ?>
            · <?= $wo ? 'steckt in: ' . h(implode(', ', $wo)) : 'auf keiner Seite verlinkt' ?></div>
        </div>
        <div class="wl-adm-ent-a">
          <a class="btn secondary small" href="website.php?dok=<?= h(rawurlencode((string)$d['slug'] . '.' . (string)$d['ext'])) ?>" target="_blank" rel="noopener"><i class="ti ti-eye"></i> Ansehen</a>
          <?php if (!$wo): ?>
            <form method="post" data-confirm="„<?= h((string)$d['title']) ?>" mit allen Fassungen löschen?" data-confirm-ok="Löschen"><?= csrf_field() ?>
              <input type="hidden" name="action" value="dok_loeschen"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
              <button class="btn secondary small" type="submit" aria-label="„<?= h((string)$d['title']) ?>" löschen"><i class="ti ti-trash"></i></button></form>
          <?php endif; ?>
        </div>
      </div>
      <details style="margin-top:.6rem">
        <summary class="small"><strong>Neue Fassung, Titel, frühere Fassungen</strong> (<?= count($fassungen) ?>)</summary>
        <form method="post" enctype="multipart/form-data" class="we-zeile" style="align-items:center;margin-top:.6rem">
          <?= csrf_field() ?><input type="hidden" name="action" value="dok_fassung"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
          <input type="file" name="datei" accept=".pdf,.docx,.xlsx,.pptx,.odt,.ods" required style="flex:1 1 220px">
          <button class="btn small" type="submit"><i class="ti ti-upload"></i> Als neue Fassung hochladen</button>
        </form>
        <form method="post" class="we-zeile" style="align-items:center">
          <?= csrf_field() ?><input type="hidden" name="action" value="dok_titel"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
          <input type="text" name="title" value="<?= h((string)$d['title']) ?>" maxlength="160" aria-label="Titel" style="flex:1 1 220px">
          <button class="btn secondary small" type="submit">Titel speichern</button>
        </form>
        <?php foreach ($fassungen as $f): $wer = (int)$f['created_by'] > 0 ? member_get((int)$f['created_by']) : null; ?>
          <div class="wl-adm-ent small">
            <div class="wl-adm-ent-b"><?= h(fmt_date(substr((string)$f['created_at'], 0, 10)) . ' ' . substr((string)$f['created_at'], 11, 5)) ?>
              · <?= h(strtoupper((string)$f['ext']) . ' · ' . web_dok_groesse((int)$f['bytes'])) ?><?= $wer ? ' · ' . h(short_name((string)$wer['name'])) : '' ?>
              <?= (int)$f['id'] === (int)$d['file_id'] ? ' <span class="pill"><i class="ti ti-check"></i> aktuell</span>' : '' ?></div>
            <?php if ((int)$f['id'] !== (int)$d['file_id']): ?>
              <div class="wl-adm-ent-a"><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="dok_zurueck"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>"><input type="hidden" name="fassung" value="<?= (int)$f['id'] ?>">
                <button class="btn secondary small" type="submit"><i class="ti ti-arrow-back-up"></i> Diese wieder nehmen</button></form></div>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </details>
    </div>
  <?php endforeach; ?>

<?php elseif ($tab === 'bilder'): $medien = web_medien_liste(); ?>
  <div class="section-title" style="margin-top:.4rem"><i class="ti ti-photo"></i> Bilder</div>
  <div class="card">
    <?php if (bild_engine() === ''): ?>
      <p class="flash flash-error" style="margin:0">Auf diesem Server können keine Bilder verarbeitet werden.</p>
    <?php else: ?>
      <form method="post" enctype="multipart/form-data" class="we-hochladen">
        <?= csrf_field() ?><input type="hidden" name="action" value="medium_hochladen">
        <strong class="small">Neues Bild hochladen</strong>
        <input type="file" name="bild" accept="image/jpeg,image/png,image/webp" required>
        <input type="text" name="alt" placeholder="Was ist zu sehen? (Alternativtext)" maxlength="300">
        <input type="text" name="credit" placeholder="Foto: Name / Quelle" maxlength="200">
        <label class="small"><input type="checkbox" name="rights_ok" value="1" required> Wir dürfen das Bild veröffentlichen (eigenes Foto oder Erlaubnis, erkennbare Personen sind einverstanden).</label>
        <button class="btn small" type="submit"><i class="ti ti-upload"></i> Hochladen</button>
        <p class="small muted" style="margin:0">JPEG, PNG oder WebP, höchstens <?= round(WEB_IMG_MAX_BYTES / 1048576) ?> MB. Ortsangaben und andere Metadaten werden entfernt.</p>
      </form>
    <?php endif; ?>
  </div>
  <?php if (!$medien): ?>
    <p class="empty"><i class="ti ti-photo-off"></i> Noch keine Bilder.</p>
  <?php endif; ?>
  <div class="we-medien-liste">
    <?php foreach ($medien as $m): $wo = web_medium_verwendung((int)$m['id']); ?>
      <div class="card we-medium">
        <img src="website.php?medium=<?= h(rawurlencode((string)$m['file'] . '-800.jpg')) ?>" alt="" loading="lazy" width="<?= (int)$m['w'] ?>" height="<?= (int)$m['h'] ?>">
        <form method="post">
          <?= csrf_field() ?><input type="hidden" name="action" value="medium_aendern"><input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
          <label class="small" for="alt<?= (int)$m['id'] ?>">Alternativtext</label>
          <input type="text" id="alt<?= (int)$m['id'] ?>" name="alt" value="<?= h((string)$m['alt']) ?>" maxlength="300">
          <label class="small" for="cr<?= (int)$m['id'] ?>">Quelle</label>
          <input type="text" id="cr<?= (int)$m['id'] ?>" name="credit" value="<?= h((string)$m['credit']) ?>" maxlength="200">
          <button class="btn secondary small" type="submit"><i class="ti ti-device-floppy"></i> Speichern</button>
        </form>
        <p class="small muted" style="margin:.3rem 0 0"><?= $wo ? 'Steckt in: ' . h(implode(', ', $wo)) : 'Wird nirgends benutzt.' ?></p>
        <?php if (!$wo): ?>
          <form method="post" data-confirm="Dieses Bild endgültig löschen?" data-confirm-ok="Löschen"><?= csrf_field() ?>
            <input type="hidden" name="action" value="medium_loeschen"><input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
            <button class="btn secondary small" type="submit"><i class="ti ti-trash"></i> Löschen</button></form>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  </div>

<?php elseif ($tab === 'ausgaben'): $ausgaben = web_ausgaben(); ?>

  <div class="section-title" style="margin-top:.4rem"><i class="ti ti-history"></i> Ausgaben</div>
  <div class="card">
    <p class="small muted" style="margin-top:0">Jede Veröffentlichung erzeugt die ganze Website neu, als eigene Ausgabe. Online ist immer
      genau eine davon. Ging etwas schief, schaltest du hier auf eine ältere zurück – sofort und ohne etwas zu löschen.
      Die letzten <?= WEB_AUSGABEN_BEHALTEN ?> Ausgaben bleiben liegen.</p>
    <p class="small" style="margin:0 0 .8rem">Ausgabeordner: <code><?= h($dir) ?></code></p>
    <?php if (!$ausgaben): ?>
      <p class="empty"><i class="ti ti-world-off"></i> Noch nichts veröffentlicht.</p>
    <?php endif; ?>
    <?php foreach ($ausgaben as $au): $wer = $au['von'] > 0 ? member_get($au['von']) : null; ?>
      <div class="wl-adm-ent">
        <div class="wl-adm-ent-b">
          <strong><?= h(web_ausgabe_zeit($au['name'])) ?></strong>
          <?php if ($au['aktiv']): ?><span class="pill"><i class="ti ti-world"></i> online</span><?php endif; ?>
          <div class="small muted"><?= (int)$au['seiten'] ?> Seiten<?= $wer ? ' · ' . h(short_name((string)$wer['name'])) : '' ?><?= $au['anlass'] !== '' ? ' · ' . h($au['anlass']) : '' ?></div>
        </div>
        <?php if (!$au['aktiv']): ?>
          <div class="wl-adm-ent-a">
            <form method="post" data-confirm="Die Website auf den Stand vom <?= h(web_ausgabe_zeit($au['name'])) ?> zurückschalten? Neuere Ausgaben bleiben erhalten." data-confirm-ok="Zurückschalten">
              <?= csrf_field() ?><input type="hidden" name="action" value="aktivieren"><input type="hidden" name="name" value="<?= h($au['name']) ?>">
              <button class="btn secondary small" type="submit"><i class="ti ti-arrow-back-up"></i> Auf diese zurück</button></form>
          </div>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
    <form method="post" style="margin-top:1rem"><?= csrf_field() ?><input type="hidden" name="action" value="neu_erzeugen">
      <button class="btn secondary" type="submit"<?= $dirFehler !== '' ? ' disabled' : '' ?>><i class="ti ti-refresh"></i> Neu erzeugen</button>
      <span class="small muted">Erzeugt die veröffentlichten Seiten neu, z. B. nach geänderten Einstellungen.</span></form>
  </div>

  <div class="section-title"><i class="ti ti-list-details"></i> Protokoll</div>
  <div class="card">
    <?php $log = web_log_liste(30); if (!$log): ?><p class="small muted" style="margin:0">Noch keine Einträge.</p><?php endif; ?>
    <ul class="small" style="margin:0;padding-left:1.1rem">
      <?php $aktionen = ['veroeffentlicht' => 'veröffentlicht', 'versteckt' => 'aus dem Netz genommen', 'ausgabe' => 'Ausgabe erzeugt', 'umgeschaltet' => 'umgeschaltet auf',
          'dokument' => 'Dokument', 'dokument_geloescht' => 'Dokument gelöscht', 'angelegt' => 'angelegt', 'adresse' => 'Adresse geändert', 'geloescht' => 'Seite gelöscht', 'version' => 'Version zurückgeholt', 'bild_geloescht' => 'Bild gelöscht'];
      foreach ($log as $l): $wer = (int)$l['member_id'] > 0 ? member_get((int)$l['member_id']) : null; ?>
        <li><?= h(fmt_date(substr((string)$l['at'], 0, 10)) . ' ' . substr((string)$l['at'], 11, 5)) ?> ·
          <?= $wer ? h(short_name((string)$wer['name'])) : 'System' ?> · <?= h($aktionen[$l['action']] ?? (string)$l['action']) ?>
          <?= (string)$l['detail'] !== '' ? '<span class="muted">' . h((string)$l['detail']) . '</span>' : '' ?></li>
      <?php endforeach; ?>
    </ul>
  </div>

<?php else: $felder = web_einstellungs_felder(); ?>
  <div class="section-title" style="margin-top:.4rem"><i class="ti ti-settings"></i> Einstellungen</div>
  <form method="post" class="card">
    <?= csrf_field() ?><input type="hidden" name="action" value="einstellungen">
    <?php foreach ($felder as $k => [$label, , $art, $hilfe]): $wert = (string)$einst[$k]; ?>
      <div class="form-row" style="margin-bottom:.9rem">
        <?php if ($art === 'schalter'): ?>
          <label class="wl-sw"><input type="checkbox" name="<?= h($k) ?>" value="1"<?= $wert === '1' ? ' checked' : '' ?>><span class="wl-sw-track"></span><span><?= h($label) ?></span></label>
        <?php else: ?>
          <label for="w_<?= h($k) ?>"><?= h($label) ?></label>
          <?php if ($art === 'mehrzeilig'): ?>
            <textarea id="w_<?= h($k) ?>" name="<?= h($k) ?>" rows="3"><?= h($wert) ?></textarea>
          <?php else: ?>
            <input id="w_<?= h($k) ?>" name="<?= h($k) ?>" value="<?= h($wert) ?>"
              type="<?= $art === 'mail' ? 'email' : ($art === 'url' ? 'url' : 'text') ?>"<?= $art === 'datum' ? ' class="fp-date" placeholder="TT.MM.JJJJ"' : '' ?>>
          <?php endif; ?>
        <?php endif; ?>
        <?php if ($hilfe !== ''): ?><p class="small muted" style="margin:.2rem 0 0"><?= h($hilfe) ?></p><?php endif; ?>
      </div>
    <?php endforeach; ?>
    <?php if (can_admin()): ?>
      <label style="margin-top:.8rem">Wer pflegt die Website?</label>
      <p class="small muted" style="margin:.2rem 0 .45rem">Vorsitz und Admin immer. Zusätzlich – alle Eingetragenen dürfen auch veröffentlichen:</p>
      <?= zust_picker_html('website') ?>
    <?php endif; ?>
    <button class="btn" type="submit" style="margin-top:.8rem"><i class="ti ti-device-floppy"></i> Speichern</button>
  </form>
<?php endif; ?>
<?php endif; ?>
<?php
page_footer();
