<?php

namespace App\Http\Controllers;

use App\Auth\ClientAccess;
use App\Lunar\Catalogue;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Symfony\Component\HttpFoundation\Response;

/**
 * A product picture for the shop. It is found only through the contract's catalogue, so another
 * contract's picture (or a variant picture the contract didn't select) is not found, and a file
 * that isn't an image is never sent. No path or URL comes from the browser, only two ids.
 */
final class ShopMediaController extends Controller
{
    public function __invoke(ClientAccess $access, Catalogue $catalogue, int $productId, int $mediaId, string $size = 'original'): Response
    {
        abort_unless($access->current()?->isActive() === true, 403);

        $found = $catalogue->media($productId, $mediaId);
        abort_unless(str_starts_with((string) $found['mime_type'], 'image/'), 404);

        $file = Media::query()->findOrFail($found['id']);
        $conversion = in_array($size, ['small', 'medium'], true) && $file->hasGeneratedConversion($size) ? $size : '';

        return Storage::disk($file->conversions_disk ?: $file->disk)->response($file->getPathRelativeToRoot($conversion), null, [
            'Content-Type' => $found['mime_type'],
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }
}
