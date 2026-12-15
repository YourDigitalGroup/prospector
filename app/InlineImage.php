<?php

declare(strict_types=1);

namespace Prospector;

use Prospector\Support\Settings;

/**
 * Pictures that sit in the body of an email: inserted with the toolbar's
 * picture button, dropped onto the message, or pasted straight in.
 *
 * Handled like the signature logo rather than like an attachment. An
 * attachment is a file the recipient downloads, so it is kept byte for byte.
 * A picture in the body is fetched and drawn by the recipient's mail client
 * the moment the email is opened, so it is decoded and written back out with
 * GD: an EXIF payload, a polyglot that is also valid script, or a malformed
 * header aimed at an image parser does not survive the round trip. The bytes
 * served are bytes this application wrote.
 *
 * Kept at most 1200px wide. That is twice the width of a typical reading pane,
 * so a retina screen still gets it sharp, and it keeps a phone screenshot from
 * landing in someone's inbox at 4MB.
 *
 * A pasted screenshot arrives as a data: URI rather than a file, because that
 * is what the clipboard hands a web page; storeData() takes those. Mail
 * clients refuse data: images, so nothing is ever sent that way: the editor
 * swaps a pasted picture for a hosted one before the message is saved, and
 * RichText drops any image that is not hosted here.
 */
final class InlineImage
{
    public const DIR = 'assets/uploads/images';

    private const MAX_BYTES = 8 * 1024 * 1024;

    private const MAX_WIDTH = 1200;

    /** How wide it shows in the message, at most. A reading pane is ~600px. */
    public const DISPLAY_WIDTH = 600;

    /**
     * @param array<string, mixed> $file a $_FILES entry
     * @return array{ok: bool, url: string, width: int, height: int, message: string}
     */
    public static function store(array $file): array
    {
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);

        if ($error === UPLOAD_ERR_NO_FILE) {
            return self::fail('No picture was chosen.');
        }

        if ($error !== UPLOAD_ERR_OK) {
            return self::fail('That upload did not complete. Try again.');
        }

        if ((int) ($file['size'] ?? 0) > self::MAX_BYTES) {
            return self::fail('That picture is over 8MB.');
        }

        $bytes = @file_get_contents((string) ($file['tmp_name'] ?? ''));

        return $bytes === false ? self::fail('Could not read that upload.') : self::fromBytes($bytes);
    }

    /**
     * A pasted picture, as the data: URI the clipboard gave the browser.
     *
     * @return array{ok: bool, url: string, width: int, height: int, message: string}
     */
    public static function storeData(string $dataUri): array
    {
        if (preg_match('#^data:image/(png|jpe?g|gif|webp);base64,([A-Za-z0-9+/=\s]+)$#i', trim($dataUri), $m) !== 1) {
            return self::fail('That is not a picture this can take. Use a PNG, JPEG, GIF or WebP.');
        }

        if (strlen($m[2]) > self::MAX_BYTES * 4 / 3 + 16) {
            return self::fail('That picture is over 8MB.');
        }

        $bytes = base64_decode(preg_replace('/\s+/', '', $m[2]) ?? '', true);

        return $bytes === false ? self::fail('That picture did not come through intact.') : self::fromBytes($bytes);
    }

    /**
     * Decode, shrink, re-encode, store.
     *
     * PNG stays PNG, so a logo keeps its transparency; anything else becomes a
     * JPEG, which is a fraction of the size for a photo. An animated GIF keeps
     * only its first frame. Animation is rare in sales email, and a GIF that
     * comes back still is better than one carrying a payload.
     *
     * @return array{ok: bool, url: string, width: int, height: int, message: string}
     */
    public static function fromBytes(string $bytes): array
    {
        $info = @getimagesizefromstring($bytes);

        if ($info === false || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)) {
            return self::fail('That file is not a picture this can read. Use a PNG, JPEG, GIF or WebP.');
        }

        // A tiny file can declare a vast canvas and exhaust memory on decode.
        if ((int) $info[0] * (int) $info[1] > 40_000_000) {
            return self::fail('That picture is too large to process. Try a smaller one.');
        }

        $source = @imagecreatefromstring($bytes);

        if ($source === false) {
            return self::fail('That picture could not be read.');
        }

        $keepPng = $info[2] === IMAGETYPE_PNG || $info[2] === IMAGETYPE_GIF;
        $image = self::fit($source, $keepPng);

        $dir = self::directory();
        if (!self::prepare($dir)) {
            return self::fail('Could not write to ' . self::DIR . ' on the server.');
        }

        $name = bin2hex(random_bytes(16)) . ($keepPng ? '.png' : '.jpg');
        $saved = $keepPng
            ? imagepng($image, $dir . '/' . $name, 8)
            : imagejpeg($image, $dir . '/' . $name, 85);

        if (!$saved) {
            return self::fail('Could not save the picture.');
        }

        return [
            'ok' => true,
            'url' => self::url($name),
            'width' => imagesx($image),
            'height' => imagesy($image),
            'message' => 'Added.',
        ];
    }

    public static function url(string $name): string
    {
        return rtrim(Settings::publicUrl(), '/') . '/' . self::DIR . '/' . $name;
    }

    /**
     * Is this an image address this application wrote?
     *
     * The path has to be one of ours in shape (32 hex characters and .png or
     * .jpg, under the images folder), and the host has to be this site. An
     * email body is never allowed to pull pictures from anywhere else: a
     * third-party image is a tracking pixel waiting to happen, and one that
     * disappears later leaves a broken box in every inbox it went to.
     */
    public static function isOurs(string $src): bool
    {
        $src = trim($src);

        if (preg_match('#^https?://([^/\s]+)(/[^?\#\s]*)?/' . preg_quote(self::DIR, '#') . '/([0-9a-f]{32}\.(png|jpg))$#i', $src, $m) !== 1) {
            return false;
        }

        $host = strtolower($m[1]);
        $hosts = array_filter([
            strtolower((string) parse_url(Settings::publicUrl(), PHP_URL_HOST) . self::port(Settings::publicUrl())),
            strtolower((string) ($_SERVER['HTTP_HOST'] ?? '')),
        ]);

        return in_array($host, $hosts, true) && is_file(self::directory() . '/' . strtolower($m[3]));
    }

    public static function directory(): string
    {
        return dirname(__DIR__) . '/' . self::DIR;
    }

    private static function port(string $url): string
    {
        $port = parse_url($url, PHP_URL_PORT);

        return $port ? ':' . $port : '';
    }

    private static function fit(\GdImage $source, bool $alpha): \GdImage
    {
        $w = imagesx($source);
        $h = imagesy($source);
        $scale = min(self::MAX_WIDTH / $w, 1);
        $tw = max(1, (int) round($w * $scale));
        $th = max(1, (int) round($h * $scale));

        $out = imagecreatetruecolor($tw, $th);

        if ($alpha) {
            imagealphablending($out, false);
            imagesavealpha($out, true);
            imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
            imagealphablending($out, true);
        } else {
            // JPEG has no transparency; give a transparent WebP a white page
            // rather than the black GD would otherwise fill it with.
            imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
        }

        imagecopyresampled($out, $source, 0, 0, 0, 0, $tw, $th, $w, $h);

        return $out;
    }

    private static function prepare(string $dir): bool
    {
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return false;
        }

        $guard = $dir . '/.htaccess';
        if (!is_file($guard)) {
            @file_put_contents($guard, "php_flag engine off\nRemoveHandler .php .phtml .php3 .php4 .php5 .php7 .php8\n");
        }

        return is_writable($dir);
    }

    /** @return array{ok: bool, url: string, width: int, height: int, message: string} */
    private static function fail(string $why): array
    {
        return ['ok' => false, 'url' => '', 'width' => 0, 'height' => 0, 'message' => $why];
    }
}
