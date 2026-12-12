<?php
/**
 * Local QR Code generator & verifier using chillerlan/php-qrcode (zero remote APIs).
 */

declare(strict_types=1);

namespace JudicialTrack\Core;

use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use RuntimeException;

final class BundleQrService
{
    public static function generateOpaqueToken(): string
    {
        return bin2hex(random_bytes(24));
    }

    /**
     * Domain-separated opaque token for newly generated case bundles (preserves legacy Phase 05 48-hex tokens).
     */
    public static function generateBundleQrToken(): string
    {
        return 'JTB.' . bin2hex(random_bytes(24));
    }

    /**
     * Domain-separated opaque token for individual physical documents (zero sensitive contents).
     */
    public static function generateDocumentQrToken(): string
    {
        return 'JTD.' . bin2hex(random_bytes(24));
    }

    /**
     * Render a crisp standalone SVG QR markup for the opaque bundle QR token.
     */
    public static function renderSvg(string $qrToken): string
    {
        if (!class_exists(QRCode::class)) {
            throw new RuntimeException('Local QR dependency (chillerlan/php-qrcode) is not installed.');
        }

        $options = new QROptions([
            'outputType' => QRCode::OUTPUT_MARKUP_SVG,
            'outputBase64' => false,
            'eccLevel' => QRCode::ECC_M,
            'addQuietzone' => true,
            'quietzoneSize' => 2,
            'svgViewBoxSize' => 240,
            'drawLightModules' => true,
            'svgPreserveAspectRatio' => 'xMidYMid meet',
        ]);

        return (new QRCode($options))->render($qrToken);
    }

    /**
     * Render raw PNG bytes for the opaque bundle QR token (used for printable PNG / local decoding tests).
     */
    public static function renderPngBytes(string $qrToken, int $scale = 6): string
    {
        if (!class_exists(QRCode::class)) {
            throw new RuntimeException('Local QR dependency (chillerlan/php-qrcode) is not installed.');
        }

        $options = new QROptions([
            'outputType' => QRCode::OUTPUT_IMAGE_PNG,
            'outputBase64' => false,
            'eccLevel' => QRCode::ECC_M,
            'scale' => max(3, min(12, $scale)),
            'addQuietzone' => true,
            'quietzoneSize' => 4,
            'imageTransparent' => false,
        ]);

        return (string) (new QRCode($options))->render($qrToken);
    }

    /**
     * Decode QR PNG bytes locally (used in verification tests).
     */
    public static function decodePngBytes(string $pngBytes): string
    {
        if (!class_exists(QRCode::class)) {
            throw new RuntimeException('Local QR dependency (chillerlan/php-qrcode) is not installed.');
        }
        $result = (new QRCode())->readFromBlob($pngBytes);
        return (string) $result->data;
    }
}
