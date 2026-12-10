<?php

namespace App\Lunar\Staff;

use App\Lunar\Models\Media;
use App\Lunar\Models\Product;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The only way staff upload, reorder and delete product images. Files are checked (type and size),
 * kept on the private disk, and every media row write is audited. Reordering loops through the
 * media models, one audited save each, never a bulk update.
 */
final class ImageWrites
{
    use ActsAsStaff;

    public const MAX_KILOBYTES = 5120;

    public const DISK = 'local';

    public function upload(Product $product, UploadedFile $file): Media
    {
        $this->actor('Create:ProductImage');
        $this->validated(['image' => $file], ['image' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'extensions:jpg,jpeg,png,webp', 'max:'.self::MAX_KILOBYTES]]);

        return DB::transaction(function () use ($product, $file): Media {
            $product = Product::query()->whereKey($product->getKey())->lockForUpdate()->firstOrFail();
            $name = mb_substr(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME), 0, 100);

            $next = (int) $this->images($product)->max('order_column') + 1;

            $media = $product->addMedia($file)->usingName($name !== '' ? $name : 'Image')->setOrder($next)
                ->toMediaCollection((string) config('lunar.media.collection'), self::DISK);
            assert($media instanceof Media);

            return $media;
        });
    }

    /**
     * Sets the display order to exactly the given media ids (every image of the product, once each).
     *
     * @param  array<int, int|string>  $orderedIds  checked to be a list
     */
    public function reorder(Product $product, array $orderedIds): void
    {
        $this->actor('Update:ProductImage');

        DB::transaction(function () use ($product, $orderedIds): void {
            $images = $this->images($product)->lockForUpdate()->get()->keyBy('id');

            if (! array_is_list($orderedIds) || $images->keys()->sort()->values()->all() !== collect($orderedIds)->map(fn (mixed $id): int => (int) $id)->sort()->values()->all()) {
                throw ValidationException::withMessages(['order' => 'The images changed while you were reordering. Reload and try again.']);
            }

            foreach ($orderedIds as $position => $id) {
                $media = $images[(int) $id];

                if ((int) $media->order_column !== $position + 1) {
                    $media->order_column = $position + 1;
                    $media->save();
                }
            }
        });
    }

    public function delete(Product $product, int $mediaId): void
    {
        $this->actor('Delete:ProductImage');

        DB::transaction(function () use ($product, $mediaId): void {
            $this->images($product)->whereKey($mediaId)->lockForUpdate()->firstOrFail()->delete();
        });
    }

    /** @return MorphMany<Media, Product> */
    public function images(Product $product): MorphMany
    {
        /** @var MorphMany<Media, Product> */
        return $product->media()->where('collection_name', config('lunar.media.collection'))->orderBy('order_column')->orderBy('id');
    }
}
