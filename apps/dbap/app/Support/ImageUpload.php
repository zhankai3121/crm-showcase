<?php

namespace App\Support;

use App\Exceptions\ApiException;
use GdImage;
use Illuminate\Http\UploadedFile;

/**
 * 上傳圖片的三重檢查 + 重新編碼(07-資安 SEC-22)。
 *
 * 為什麼不能只信 Laravel 的 `image|mimes:` 規則:
 *   - `mimes` 看的是副檔名與瀏覽器宣告的 MIME,兩個都是使用者可控的。
 *   - **SVG 是可執行的**。它能帶 <script>,而 /storage 跟管理後台同源
 *     → 一張「logo」就是一個 stored XSS。所以直接不收。
 *   - 合法的 PNG 後面可以夾帶任意位元組(polyglot);EXIF 還會帶走拍攝地點。
 *
 * 作法:副檔名白名單 → magic bytes → getimagesize → **用 GD 重畫一張**。
 * 重新編碼是關鍵一步:輸出的檔案由 GD 產生,任何夾帶內容與 EXIF 都不會留下來。
 */
final class ImageUpload
{
    /** 允許的類型:magic bytes 前綴 => [副檔名, IMAGETYPE_*] */
    private const MAGIC = [
        "\x89PNG\r\n\x1a\n" => ['png', IMAGETYPE_PNG],
        "\xff\xd8\xff" => ['jpg', IMAGETYPE_JPEG],
        'GIF87a' => ['gif', IMAGETYPE_GIF],
        'GIF89a' => ['gif', IMAGETYPE_GIF],
        'RIFF' => ['webp', IMAGETYPE_WEBP],   // RIFF....WEBP
    ];

    /** 重新編碼後的最大邊長(logo / icon 不需要更大,順便擋圖片炸彈)。 */
    private const MAX_EDGE = 1024;

    /**
     * 驗證並重新編碼,回傳 [檔案內容, 副檔名]。
     *
     * @return array{0: string, 1: string}
     */
    public static function sanitize(UploadedFile $file): array
    {
        $raw = (string) file_get_contents($file->getRealPath());

        $ext = null;
        foreach (self::MAGIC as $magic => [$candidate, $_type]) {
            if (str_starts_with($raw, $magic)) {
                $ext = $candidate;
                break;
            }
        }
        if ($ext === 'webp' && ! str_starts_with(substr($raw, 8), 'WEBP')) {
            $ext = null;
        }
        if ($ext === null) {
            throw new ApiException('UPLOAD_TYPE_REJECTED', '只接受 PNG / JPEG / GIF / WebP 圖片(SVG 不收:它可以夾帶腳本)。');
        }

        $info = @getimagesizefromstring($raw);
        if ($info === false) {
            throw new ApiException('UPLOAD_TYPE_REJECTED', '這個檔案不是有效的圖片。');
        }

        $image = @imagecreatefromstring($raw);
        if (! $image instanceof GdImage) {
            throw new ApiException('UPLOAD_TYPE_REJECTED', '這張圖片無法解碼。');
        }

        $image = self::downscale($image);

        // 一律輸出 PNG:單一格式、保留透明、由 GD 重新產生 → 夾帶內容與 EXIF 全部消失。
        ob_start();
        imagepng($image, null, 9);
        $encoded = (string) ob_get_clean();
        imagedestroy($image);

        return [$encoded, 'png'];
    }

    private static function downscale(GdImage $image): GdImage
    {
        $w = imagesx($image);
        $h = imagesy($image);
        $edge = max($w, $h);
        if ($edge <= self::MAX_EDGE) {
            return $image;
        }

        $scale = self::MAX_EDGE / $edge;
        $resized = imagescale($image, (int) round($w * $scale), (int) round($h * $scale));
        if ($resized === false) {
            return $image;
        }
        imagedestroy($image);

        return $resized;
    }
}
