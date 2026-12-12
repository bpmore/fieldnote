<?php

namespace Fieldnote;

/**
 * Handles featured images for posts: validated file uploads and SSRF-safe
 * remote downloads.
 *
 * Replaces the bundled, abandoned ImageCache library. The original passed a
 * user-supplied URL straight to file_get_contents() with no validation, which
 * allowed Server-Side Request Forgery (fetching cloud metadata, internal
 * hosts, or file:// paths). This version:
 *   - accepts only http/https URLs,
 *   - resolves the host and rejects private, loopback, and reserved IPs,
 *   - downloads with cURL, redirects disabled, with size and type caps,
 *   - re-encodes every image through GD, which strips embedded payloads
 *     (polyglots) and enforces that the bytes really are an image.
 */
final class ImageHandler
{
    public const MAX_BYTES = 10 * 1024 * 1024; // 10 MB app-level cap
    /** Beyond any phone's photo. A small file can claim to be far bigger. */
    private const MAX_PIXELS = 120_000_000;
    private const ALLOWED   = ['jpg' => 'jpg', 'jpeg' => 'jpg', 'png' => 'png', 'gif' => 'gif'];

    private string $uploadDir;
    private string $publicBase;

    /**
     * @param string $uploadDir  Absolute filesystem path to the uploads dir.
     * @param string $publicBase Site-relative URL prefix that maps to
     *                           $uploadDir (for example "/uploads" or
     *                           "/blog/uploads"). Kept relative on purpose:
     *                           absolute stored URLs broke every existing
     *                           image whenever the domain changed.
     */
    public function __construct(string $uploadDir, string $publicBase)
    {
        $this->uploadDir  = rtrim($uploadDir, '/');
        $this->publicBase = rtrim($publicBase, '/');
    }

    /**
     * Validate and store an uploaded file.
     *
     * @param array{name:string,tmp_name:string,size:int,error:int} $file
     * @return string|null Path relative to the uploads dir, or null on failure.
     */
    public function storeUpload(array $file): ?string
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return null;
        }
        if (!is_uploaded_file($file['tmp_name']) || $file['size'] > self::MAX_BYTES) {
            return null;
        }
        return $this->ingest($file['tmp_name']);
    }

    /**
     * Store an image from a local file (the import path). Same pipeline as
     * uploads: everything is re-encoded through GD, so a zip can't smuggle
     * polyglot bytes into uploads/.
     *
     * @return string|null Path relative to the uploads dir, or null on failure.
     */
    public function storeLocalFile(string $path): ?string
    {
        if (!is_file($path) || (int) filesize($path) > self::MAX_BYTES) {
            return null;
        }
        return $this->ingest($path);
    }

    /**
     * Safely download a remote image and store it.
     *
     * @return string|null Path relative to the uploads dir, or null on failure.
     */
    public function storeFromUrl(string $url): ?string
    {
        $pinned = SafeHttp::resolveTarget($url);
        if ($pinned === null) {
            return null;
        }
        [$host, $port, $ip] = $pinned;

        $ch = curl_init($url);
        $tmp = tempnam(sys_get_temp_dir(), 'dpl');
        $fh  = fopen($tmp, 'wb');
        curl_setopt_array($ch, [
            CURLOPT_FILE           => $fh,
            CURLOPT_FOLLOWLOCATION => false,   // no redirects: stops redirect-to-internal SSRF
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_CONNECTTIMEOUT => 8,
            // Pin the connection to the IP we just validated, so a DNS record
            // that changes between our check and curl's own lookup (DNS
            // rebinding) cannot redirect the request to an internal host.
            CURLOPT_RESOLVE        => ["{$host}:{$port}:{$ip}"],
            // MAXFILESIZE only honors Content-Length; the progress callback
            // enforces the cap even on chunked/streaming responses.
            CURLOPT_MAXFILESIZE    => self::MAX_BYTES,
            CURLOPT_NOPROGRESS     => false,
            CURLOPT_PROGRESSFUNCTION => static fn ($c, $dlTotal, $dlNow) => ($dlNow > self::MAX_BYTES) ? 1 : 0,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_USERAGENT      => 'Fieldnote/3.0 image fetcher',
        ]);
        $ok   = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        fclose($fh);

        if ($ok === false || $code < 200 || $code >= 300 || filesize($tmp) > self::MAX_BYTES) {
            @unlink($tmp);
            return null;
        }

        $result = $this->ingest($tmp);
        @unlink($tmp);
        return $result;
    }

    /**
     * Re-encode the image at $sourcePath through GD and write it to the
     * organized uploads tree. Returns null if the bytes are not a valid
     * JPEG, PNG, or GIF.
     *
     * @return array{0:string,1:string}|null
     */
    private function ingest(string $sourcePath): ?string
    {
        $info = @getimagesize($sourcePath);
        if ($info === false) {
            return null;
        }
        // Opened up, a picture takes about five bytes a pixel, however small
        // the file. Without the room PHP dies on the spot, and takes the post
        // being saved with it.
        $pixels = $info[0] * $info[1];
        if ($pixels > self::MAX_PIXELS || !self::roomFor($pixels * 5)) {
            return null;
        }

        [$ext, $image] = match ($info[2]) {
            IMAGETYPE_JPEG => ['jpg', @imagecreatefromjpeg($sourcePath)],
            IMAGETYPE_PNG  => ['png', @imagecreatefrompng($sourcePath)],
            IMAGETYPE_GIF  => ['gif', @imagecreatefromgif($sourcePath)],
            default        => [null, false],
        };
        if ($ext === null || $image === false) {
            return null;
        }

        if ($ext === 'jpg') {
            $image = self::turnUpright($image, self::jpegOrientation($sourcePath));
        } elseif ($ext === 'png') {
            // GD drops see-through areas on save unless told to keep them,
            // and what is left behind is usually black. Only for files with
            // an alpha channel (bit 4 of the color type, byte 25). The older
            // kind, one color named as clear, GD carries over by itself, and
            // loses if asked to do this; opaque files grow about 15%.
            $type = (string) @file_get_contents($sourcePath, false, null, 25, 1);
            imagesavealpha($image, $type !== '' && (ord($type) & 4) !== 0);
        }

        $yearDir  = $this->uploadDir . '/' . date('Y');
        $monthDir = $yearDir . '/' . date('m');
        foreach ([$this->uploadDir, $yearDir, $monthDir] as $dir) {
            if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
                imagedestroy($image);
                return null;
            }
        }

        // Random, collision-proof, filesystem-safe name (the original used
        // a "Y-m-d-H:i:s" name that could collide and contained colons).
        $name = date('Y-m-d') . '-' . bin2hex(random_bytes(8)) . '.' . $ext;
        $path = $monthDir . '/' . $name;

        $written = match ($ext) {
            'jpg' => imagejpeg($image, $path, 85),
            'png' => imagepng($image, $path, 6),
            'gif' => imagegif($image, $path),
        };
        imagedestroy($image);

        if (!$written) {
            return null;
        }
        @chmod($path, 0644);

        // Relative to the uploads dir, and only that. The store must survive
        // domain changes and project-folder moves; absolute values rot the
        // moment either happens. A URL used to come back alongside it, but a
        // URL is publicUrl() of this path — the one caller that needs one asks
        // for it, rather than three others carrying a value they discard.
        return ltrim(substr($path, strlen($this->uploadDir)), '/');
    }

    /**
     * Which way up a JPEG is, as the EXIF orientation 1 to 8 (1 = as stored).
     *
     * Phones save the sensor's view and leave a note saying how to turn it.
     * Re-encoding strips the note with the rest of the metadata, which is
     * wanted (it can hold a home's coordinates), so it has to be acted on
     * first. Read by hand because ext-exif is optional: without it, photos
     * would go back to being sideways with nothing to say why.
     */
    private static function jpegOrientation(string $path): int
    {
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return 1;
        }
        try {
            if (fread($fh, 2) !== "\xFF\xD8") {
                return 1;
            }
            while (strlen($head = (string) fread($fh, 4)) === 4 && $head[0] === "\xFF") {
                $length = unpack('n', $head, 2)[1];
                // 0xDA starts the picture itself; metadata is all before it.
                if ($head[1] === "\xDA" || $length < 2) {
                    return 1;
                }
                if ($head[1] === "\xE1" && $length > 2) {
                    $data = (string) fread($fh, $length - 2);
                    if (str_starts_with($data, "Exif\0\0")) {
                        return self::exifOrientation(substr($data, 6));
                    }
                } elseif (fseek($fh, $length - 2, SEEK_CUR) !== 0) {
                    return 1;
                }
            }
            return 1;
        } finally {
            fclose($fh);
        }
    }

    /** The orientation tag from an EXIF block, or 1 if it has no usable one. */
    private static function exifOrientation(string $tiff): int
    {
        [$u16, $u32] = match (substr($tiff, 0, 4)) {
            "II*\0"  => ['v', 'V'],
            "MM\0*"  => ['n', 'N'],
            default  => [null, null],
        };
        if ($u16 === null || strlen($tiff) < 8) {
            return 1;
        }
        $start = unpack($u32, $tiff, 4)[1];
        $count = substr($tiff, $start, 2);
        if (strlen($count) < 2) {
            return 1;
        }
        for ($i = 0, $n = unpack($u16, $count)[1]; $i < $n; $i++) {
            $entry = substr($tiff, $start + 2 + $i * 12, 12);
            if (strlen($entry) < 12) {
                return 1;
            }
            if (unpack($u16, $entry)[1] === 0x0112) {
                $value = unpack($u16, $entry, 8)[1];
                return $value >= 1 && $value <= 8 ? $value : 1;
            }
        }
        return 1;
    }

    /** Turn and mirror an image so EXIF orientation $orientation reads upright. */
    private static function turnUpright(\GdImage $image, int $orientation): \GdImage
    {
        if ($orientation >= 5) {
            // A quarter turn needs a second copy in memory. A sideways photo
            // beats an upload that dies, so without room it stays as it is.
            if (!self::roomFor(imagesx($image) * imagesy($image) * 5)) {
                return $image;
            }
            $turned = imagerotate($image, $orientation <= 6 ? 270 : 90, 0);
            if ($turned === false) {
                return $image;
            }
            $image = $turned;
        }
        $flip = match ($orientation) {
            2, 5, 7 => IMG_FLIP_HORIZONTAL,
            3       => IMG_FLIP_BOTH,
            4       => IMG_FLIP_VERTICAL,
            default => null,
        };
        if ($flip !== null) {
            imageflip($image, $flip);
        }
        return $image;
    }

    /** Whether $bytes more can be allocated, raising memory_limit if need be. */
    private static function roomFor(int $bytes): bool
    {
        $limit = trim((string) ini_get('memory_limit'));
        // By hand: ini_parse_quantity() needs PHP 8.2.
        $limit = (int) $limit * match (strtoupper(substr($limit, -1))) {
            'G'     => 1024 ** 3,
            'M'     => 1024 ** 2,
            'K'     => 1024,
            default => 1,
        };
        $need  = memory_get_usage(true) + $bytes + 8 * 1024 * 1024;
        return $limit <= 0 || $need <= $limit
            || (function_exists('ini_set') && @ini_set('memory_limit', (string) $need) !== false);
    }

    /**
     * The public URL for a stored path.
     *
     * A record's `url` is this function of its `path`, and always was — the
     * two were written together and could disagree afterwards. The migration
     * that made them relative rewrote each with its own condition, so an
     * install with FN_UPLOAD_DIR outside public/uploads got a relativized URL
     * and an untouched absolute path. A basePath change rots every stored URL
     * while leaving every path correct.
     *
     * Deriving it at render time is how the codebase already treats the domain
     * one level up, in fn_render_head.
     */
    public function publicUrl(string $storedPath): string
    {
        $storedPath = (string) $storedPath;
        if ($storedPath === '') {
            return '';
        }
        // A pre-migration record holds an absolute disk path. Only one under
        // the uploads dir can be expressed as a URL at all.
        if (str_starts_with($storedPath, '/')) {
            $inside = $this->relativeToUploads($storedPath);
            if ($inside === null) {
                return '';
            }
            $storedPath = $inside;
        }
        return $this->publicBase . '/' . $storedPath;
    }

    /**
     * The disk path for a stored path, or null when it names nothing this
     * install owns. Three call sites used to re-decide the relative/absolute
     * question and reached three different answers — the export skipped an
     * absolute path while deletion and pruning happily resolved it, so a
     * legacy record's image was silently dropped from an export zip.
     */
    public function absolutePath(string $storedPath): ?string
    {
        $storedPath = (string) $storedPath;
        if ($storedPath === '') {
            return null;
        }
        if (!str_starts_with($storedPath, '/')) {
            return $this->uploadDir . '/' . $storedPath;
        }
        return $this->relativeToUploads($storedPath) === null
            ? null
            : $storedPath;
    }

    /** Strip the uploads prefix, or null when the path sits outside it. */
    private function relativeToUploads(string $absolute): ?string
    {
        $prefix = rtrim($this->uploadDir, '/') . '/';
        return str_starts_with($absolute, $prefix)
            ? substr($absolute, strlen($prefix))
            : null;
    }

    // Target validation lives in Fieldnote\SafeHttp, shared with the
    // ActivityPub fetcher so both SSRF surfaces use one implementation.
}
