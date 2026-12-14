<?php

namespace App\Support;

use App\Models\KycDocument;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves an uploaded KYC document from the app's own origin.
 *
 * Uploads only accept jpg/png/pdf (type detected server-side), but the file is
 * served next to the admin and portal pages: anything else is downloaded, never
 * rendered, and images run under a CSP sandbox. Chrome's PDF viewer will not
 * open in a sandboxed page, so PDFs get nosniff but no sandbox.
 */
class KycDocumentResponse
{
    private const INLINE = ['image/png', 'image/jpeg', 'application/pdf'];

    public static function make(KycDocument $document): StreamedResponse
    {
        abort_unless(Storage::disk('local')->exists($document->file_path), 404);

        $inline = in_array($document->mime_type, self::INLINE, true);
        $headers = [
            'Content-Type' => $inline ? $document->mime_type : 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=86400',
        ];
        if ($document->mime_type !== 'application/pdf') {
            $headers['Content-Security-Policy'] = "sandbox; default-src 'none'; img-src 'self'";
        }

        return Storage::disk('local')->response(
            $document->file_path, $document->original_name, $headers, $inline ? 'inline' : 'attachment'
        );
    }
}
