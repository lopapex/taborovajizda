<?php
/**
 * Builds the static map of the campsite for the contact section (theme/web_images/mapa-<lat>-<lon>.webp)
 * from OpenStreetMap tiles. Run once whenever the season's map coordinates change; the theme falls
 * back to the interactive embed until the image for the current coordinates exists.
 *
 * The image is centred on the campsite and shown uncropped-to-scale (object-fit: none), so the pin
 * is drawn by the theme in the middle of the frame, not into the image. The licence credit
 * "© OpenStreetMap" is also the theme's, in the frame's corner.
 *
 * Usage (LocalWP PHP, which ships gd, curl and openssl):
 *   php -d extension_dir=<php>/ext -d extension=gd -d extension=curl -d extension=openssl scripts/static-map.php 50.6488846 15.2218272
 */

declare(strict_types=1);

[$lat, $lon] = [(float) ($argv[1] ?? 0), (float) ($argv[2] ?? 0)];
if (! $lat || ! $lon) {
    fwrite(STDERR, "Usage: php scripts/static-map.php <lat> <lon>\n");
    exit(1);
}

const ZOOM = 14;
const WIDTH = 2000;
const HEIGHT = 760;
const TILE = 256;

// Web Mercator: the campsite's position in global pixels at ZOOM.
$scale = TILE * 2 ** ZOOM;
$x = ($lon + 180) / 360 * $scale;
$y = (1 - log(tan(deg2rad($lat)) + 1 / cos(deg2rad($lat))) / M_PI) / 2 * $scale;
$left = (int) floor($x - WIDTH / 2);
$top = (int) floor($y - HEIGHT / 2);

$image = imagecreatetruecolor(WIDTH, HEIGHT);
$curl = curl_init();
// The OSM tile policy asks for an identifying User-Agent; a handful of tiles once is within it.
curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_USERAGENT => 'taborovajizda-static-map/1.0 (one-off image for a camp website)', CURLOPT_TIMEOUT => 20]);
for ($tx = intdiv($left, TILE); $tx <= intdiv($left + WIDTH - 1, TILE); $tx++) {
    for ($ty = intdiv($top, TILE); $ty <= intdiv($top + HEIGHT - 1, TILE); $ty++) {
        curl_setopt($curl, CURLOPT_URL, sprintf('https://tile.openstreetmap.org/%d/%d/%d.png', ZOOM, $tx, $ty));
        $png = curl_exec($curl);
        if (! is_string($png) || curl_getinfo($curl, CURLINFO_HTTP_CODE) !== 200) {
            fwrite(STDERR, "Tile $tx/$ty failed: " . curl_error($curl) . "\n");
            exit(1);
        }
        imagecopy($image, imagecreatefromstring($png), $tx * TILE - $left, $ty * TILE - $top, 0, 0, TILE, TILE);
        usleep(200000);
    }
}

$file = sprintf('%s/../theme/web_images/mapa-%.4f-%.4f.webp', __DIR__, $lat, $lon);
imagewebp($image, $file, 82);
echo realpath($file), ' (', round(filesize($file) / 1024), " kB)\n";
