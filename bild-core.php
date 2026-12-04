<?php
declare(strict_types=1);
/**
 * Bild-Kern: hochgeladene Bilder prüfen, verkleinern, Metadaten entfernen.
 *
 * EIGENSTÄNDIG wie push-core.php: keine lib.php, keine Datenbank. Wo die Dateien liegen und
 * welche Zeile in welcher Tabelle sie beschreibt, entscheidet der Aufrufer. Zwei Welten
 * teilen sich diesen Kern:
 *  • was.läuft (wl-db.php: wl_image_store mit Kontingent je Veranstalter), und
 *  • die Website (website-db.php: Medien der statischen Seiten).
 *
 * Metadaten fliegen bei JEDER Umwandlung raus. Das ist kein Detail: Handyfotos tragen oft
 * GPS-Koordinaten, und ein öffentlich abrufbares Bild mit der Wohnadresse der Person, die es
 * hochgeladen hat, wäre ein echter Schaden.
 */

/**
 * Welcher Weg steht auf DIESEM Server zum Verkleinern zur Verfügung?
 *
 * Dass ImageMagick als PROGRAMM installiert ist, sagt nichts darüber, ob PHP die
 * `imagick`-Erweiterung geladen hat, und `exec()` ist auf Shared Hosting oft gesperrt. Deshalb
 * wird nichts angenommen, sondern der Reihe nach geprüft:
 *   1. imagick  – die PHP-Erweiterung, kann am meisten (auch HEIC von iPhones)
 *   2. gd       – fast überall dabei, reicht für JPEG/PNG/WebP
 *   3. cli      – das Programm über exec(), falls die Erweiterungen fehlen
 *   4. ''       – nichts davon: Uploads werden abgelehnt
 */
function bild_engine(): string
{
    static $engine = null;
    if ($engine !== null) return $engine;

    if (extension_loaded('imagick') && class_exists('Imagick'))                 return $engine = 'imagick';
    if (function_exists('imagecreatetruecolor') && function_exists('imagejpeg')) return $engine = 'gd';
    if (bild_cli_magick() !== '')                                                return $engine = 'cli';
    return $engine = '';
}

/** Pfad zum ImageMagick-Programm – '' wenn exec() gesperrt ist oder nichts gefunden wird. */
function bild_cli_magick(): string
{
    static $bin = null;
    if ($bin !== null) return $bin;
    $bin = '';
    if (!function_exists('exec')) return $bin;
    // exec() kann per disable_functions abgeschaltet sein, ohne dass function_exists das merkt.
    $aus = strtolower((string)@ini_get('disable_functions'));
    if ($aus !== '' && in_array('exec', array_map('trim', explode(',', $aus)), true)) return $bin;
    foreach (['magick', 'convert'] as $kandidat) {
        $pfad = [];
        @exec('command -v ' . escapeshellarg($kandidat) . ' 2>/dev/null', $pfad, $code);
        if ($code === 0 && !empty($pfad[0])) return $bin = trim((string)$pfad[0]);
    }
    return $bin;
}

/** Klartext für die Diagnose. */
function bild_engine_label(): string
{
    return match (bild_engine()) {
        'imagick' => 'PHP-Erweiterung imagick',
        'gd'      => 'PHP-Erweiterung GD',
        'cli'     => 'ImageMagick als Programm (' . bild_cli_magick() . ')',
        default   => 'keine – Bild-Uploads sind nicht möglich',
    };
}

/** Erlaubte Uploads (MIME => Endung). HEIC/AVIF nur mit imagick/cli – GD kann sie nicht lesen. */
function bild_typen(): array
{
    $t = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (in_array(bild_engine(), ['imagick', 'cli'], true)) {
        $t['image/heic'] = 'heic';
        $t['image/heif'] = 'heif';
        $t['image/avif'] = 'avif';
    }
    return $t;
}

/** Typ aus dem INHALT bestimmen, nie aus Dateiname oder Browser-Angabe. */
function bild_mime(string $pfad): string
{
    if (function_exists('finfo_open')) {
        $fi = @finfo_open(FILEINFO_MIME_TYPE);
        if ($fi) { $m = (string)@finfo_file($fi, $pfad); @finfo_close($fi); if ($m !== '') return strtolower($m); }
    }
    $g = @getimagesize($pfad);
    if (is_array($g) && !empty($g['mime'])) return strtolower((string)$g['mime']);
    // HEIC erkennt getimagesize nicht – Signatur im Dateikopf nachsehen ('ftypheic' & Co.).
    $kopf = (string)@file_get_contents($pfad, false, null, 0, 32);
    if ($kopf !== '' && str_contains($kopf, 'ftyp')) {
        if (preg_match('/ftyp(heic|heix|hevc|mif1)/', $kopf)) return 'image/heic';
        if (str_contains($kopf, 'ftypavif')) return 'image/avif';
    }
    return '';
}

/** Kann dieser Server WebP schreiben? */
function bild_webp_moeglich(string $engine): bool
{
    return match ($engine) {
        'imagick' => in_array('WEBP', Imagick::queryFormats('WEBP'), true),
        'gd'      => function_exists('imagewebp'),
        'cli'     => true,
        default   => false,
    };
}

/**
 * Verkleinern und als JPEG oder WebP schreiben. Zurück kommen [Breite, Höhe] oder null.
 * Kleiner als das Ziel wird NIE hochgerechnet – ein 400er Bild auf 1600 aufgeblasen sieht
 * schlechter aus als das Original und kostet nur Platz. Transparenz landet auf Weiß.
 */
function bild_umwandeln(string $quelle, string $ziel, int $maxKante, string $engine, string $format = 'jpeg'): ?array
{
    $format = $format === 'webp' ? 'webp' : 'jpeg';
    try {
        if ($engine === 'imagick') {
            $im = new Imagick();
            $im->readImage($quelle);
            $im = $im->coalesceImages();          // animierte Vorlagen: nur das erste Bild zählt
            $im->setIteratorIndex(0);
            $im->autoOrient();                    // hochkant fotografiert bleibt hochkant
            $b = $im->getImageWidth(); $h = $im->getImageHeight();
            if (max($b, $h) > $maxKante) {
                $im->resizeImage($b >= $h ? $maxKante : 0, $b >= $h ? 0 : $maxKante, Imagick::FILTER_LANCZOS, 1);
            }
            $im->stripImage();                    // EXIF weg, inklusive GPS
            $im->setImageBackgroundColor('white');
            $im = $im->flattenImages();           // PNG mit Transparenz sonst schwarz
            $im->setImageFormat($format);
            $im->setImageCompressionQuality($format === 'webp' ? 80 : 82);
            $im->writeImage($ziel);
            $masse = [$im->getImageWidth(), $im->getImageHeight()];
            $im->clear();
            return $masse;
        }

        if ($engine === 'gd') {
            $g = @getimagesize($quelle);
            if (!is_array($g)) return null;
            [$b, $h] = [(int)$g[0], (int)$g[1]];
            if ($b < 1 || $h < 1) return null;
            $bild = match ((string)$g['mime']) {
                'image/jpeg' => @imagecreatefromjpeg($quelle),
                'image/png'  => @imagecreatefrompng($quelle),
                'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($quelle) : false,
                default      => false,
            };
            if (!$bild) return null;
            $f = max($b, $h) > $maxKante ? $maxKante / max($b, $h) : 1.0;
            $nb = max(1, (int)round($b * $f)); $nh = max(1, (int)round($h * $f));
            $neu = imagecreatetruecolor($nb, $nh);
            $weiss = imagecolorallocate($neu, 255, 255, 255);
            imagefilledrectangle($neu, 0, 0, $nb, $nh, $weiss);   // Transparenz auf Weiß legen
            imagecopyresampled($neu, $bild, 0, 0, 0, 0, $nb, $nh, $b, $h);
            // GD schreibt von sich aus kein EXIF mit. Kein imagedestroy(): seit PHP 8.0
            // wirkungslos, seit 8.5 meldet es eine Deprecation.
            $ok = $format === 'webp'
                ? (function_exists('imagewebp') && imagewebp($neu, $ziel, 80))
                : imagejpeg($neu, $ziel, 82);
            return $ok ? [$nb, $nh] : null;
        }

        if ($engine === 'cli') {
            $bin = bild_cli_magick();
            if ($bin === '') return null;
            // Nur Pfade wandern in die Kommandozeile, und die kommen aus dem Code, nicht aus dem
            // Formular – trotzdem konsequent escapeshellarg, damit das auch so bleibt.
            $cmd = escapeshellarg($bin) . ' ' . escapeshellarg($quelle . '[0]')
                 . ' -auto-orient -strip -background white -flatten'
                 . ' -resize ' . escapeshellarg($maxKante . 'x' . $maxKante . '>')
                 . ' -quality ' . ($format === 'webp' ? 80 : 82) . ' ' . escapeshellarg($format . ':' . $ziel) . ' 2>/dev/null';
            @exec($cmd, $aus, $code);
            if ($code !== 0 || !is_file($ziel)) return null;
            $g = @getimagesize($ziel);
            return is_array($g) ? [(int)$g[0], (int)$g[1]] : [0, 0];
        }
    } catch (\Throwable $e) { /* unten: null */ }
    return null;
}
