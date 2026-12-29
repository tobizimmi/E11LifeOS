<?php

namespace App\Http\Controllers;

use App\Models\HealthDocument;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Hands out a health document, decrypted, to the member it belongs to. Browsers must not keep a copy.
 */
class HealthDocumentController extends Controller
{
    public function __invoke(Request $request, int $document, int $file = 0): StreamedResponse
    {
        $model = HealthDocument::where('user_id', $request->user()->id)->find($document)?->allFiles()[$file] ?? abort(404);
        abort_unless(Storage::disk(HealthDocument::DISK)->exists($model->path), 404);

        return Storage::disk(HealthDocument::DISK)->response($model->path, $model->original_name, [
            'Content-Type' => $model->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ], $model->opensInBrowser() && ! $request->boolean('download') ? 'inline' : 'attachment');
    }
}
