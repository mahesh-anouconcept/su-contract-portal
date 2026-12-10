<?php

namespace App\Filament\Staff\Resources\Products\RelationManagers;

use App\Filament\Outcome;
use App\Lunar\Models\Media;
use App\Lunar\Models\Product;
use App\Lunar\Staff\ImageWrites;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;
use Override;

/**
 * The images of one product: upload, move up or down, delete. Files stay on the private disk and
 * are not shown here yet (no client or staff route serves them until the signed-link route is built).
 * Writes go through ImageWrites.
 */
class ImagesRelationManager extends RelationManager
{
    protected static string $relationship = 'media';

    protected static ?string $title = 'Images';

    #[Override]
    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->where('collection_name', config('lunar.media.collection'))->orderBy('order_column')->orderBy('id'))
            ->columns([
                TextColumn::make('order_column')->label('Order')->numeric(),
                TextColumn::make('name')->label('Name')->searchable(),
                TextColumn::make('mime_type')->label('Type'),
                TextColumn::make('size')->label('Size')->formatStateUsing(fn (int $state): string => number_format($state / 1024, 1).' KB'),
            ])
            ->emptyStateHeading('No images yet')
            ->headerActions([
                Action::make('upload')->label('Upload image')->icon('heroicon-m-arrow-up-tray')
                    ->visible(fn (): bool => Gate::allows('create', Media::class))
                    ->modalWidth('lg')
                    ->schema([
                        FileUpload::make('file')->label('Image')->required()->storeFiles(false)
                            ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])->maxSize(ImageWrites::MAX_KILOBYTES),
                    ])
                    ->action(fn (array $data) => Outcome::run(fn () => app(ImageWrites::class)->upload($this->product(), $data['file']), 'Image uploaded')),
            ])
            ->recordActions([
                Action::make('moveUp')->label('Move up')->icon('heroicon-m-arrow-up')->authorize('update')
                    ->action(fn (Media $record) => $this->move($record, -1)),
                Action::make('moveDown')->label('Move down')->icon('heroicon-m-arrow-down')->authorize('update')
                    ->action(fn (Media $record) => $this->move($record, 1)),
                Action::make('delete')->label('Delete')->icon('heroicon-m-trash')->color('danger')->authorize('delete')
                    ->requiresConfirmation()->modalDescription('The image file is removed for good. The audit trail keeps a record.')
                    ->action(fn (Media $record) => Outcome::run(fn () => app(ImageWrites::class)->delete($this->product(), (int) $record->getKey()), 'Image deleted')),
            ]);
    }

    private function move(Media $record, int $step): void
    {
        $ids = app(ImageWrites::class)->images($this->product())->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        $from = array_search((int) $record->getKey(), $ids, true);
        $to = $from === false ? false : $from + $step;

        if ($from === false || $to < 0 || $to >= count($ids)) {
            return;
        }

        [$ids[$from], $ids[$to]] = [$ids[$to], $ids[$from]];
        Outcome::run(fn () => app(ImageWrites::class)->reorder($this->product(), $ids), 'Image order saved');
    }

    private function product(): Product
    {
        $product = $this->getOwnerRecord();
        abort_unless($product instanceof Product, 404);

        return $product;
    }
}
