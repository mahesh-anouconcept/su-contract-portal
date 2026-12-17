<?php

namespace App\Filament\Staff\Resources\Products\Pages;

use App\Filament\Staff\QuickAddProduct;
use App\Filament\Staff\Resources\Products\ProductResource;
use App\Filament\Staff\Resources\Products\ProductScreen;
use App\Lunar\Models\Product;
use App\Lunar\Models\ProductVariant;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

class ListProducts extends ListRecords
{
    protected static string $resource = ProductResource::class;

    protected ?string $subheading = 'Products every contract can be given. Choose what each contract sells on its price list.';

    protected function getHeaderActions(): array
    {
        return [QuickAddProduct::make(), CreateAction::make()->label('New product')];
    }

    public function getBreadcrumbs(): array
    {
        return [];
    }

    /** The status tabs as Figma "View tab" (7:278): left aligned, a 2 px navy line under the open one. */
    public function getTabsContentComponent(): Component
    {
        return parent::getTabsContentComponent()->extraAttributes(['class' => '[&_.fi-tabs]:!gap-5 [&_.fi-tabs]:!w-full [&_.fi-tabs]:!max-w-none [&_.fi-tabs]:!justify-start [&_.fi-tabs]:!rounded-none [&_.fi-tabs]:!border-0 [&_.fi-tabs]:!border-b [&_.fi-tabs]:!border-[#e4e7ec] [&_.fi-tabs]:!bg-transparent [&_.fi-tabs]:!p-0 [&_.fi-tabs]:!shadow-none [&_.fi-tabs]:!ring-0 [&_.fi-sc-tabs-tablist]:!justify-start [&_.fi-sc-tabs-tablist]:!gap-5 [&_.fi-tabs-item]:!h-10 [&_.fi-tabs-item]:!rounded-none [&_.fi-tabs-item]:!border-b-2 [&_.fi-tabs-item]:!border-transparent [&_.fi-tabs-item]:!bg-transparent [&_.fi-tabs-item]:!px-0.5 [&_.fi-tabs-item]:!shadow-none [&_.fi-tabs-item.fi-active]:!border-[#242256] [&_.fi-tabs-item-label]:!text-[13px] [&_.fi-tabs-item-label]:!font-medium [&_.fi-tabs-item-label]:!leading-[18px] [&_.fi-tabs-item-label]:!text-[#475467] [&_.fi-tabs-item.fi-active_.fi-tabs-item-label]:!text-[#0e1726]']);
    }

    /** The Archived tab lists archived (soft deleted) products. They are read only here. */
    /** @return Builder<Product>|Relation<Product, Model, *>|null */
    protected function getTableQuery(): Builder|Relation|null
    {
        return $this->activeTab === 'archived' ? Product::onlyTrashed() : parent::getTableQuery();
    }

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        return [
            'all' => Tab::make('All products'),
            'active' => Tab::make('Active')->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'published')),
            'draft' => Tab::make('Draft')->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'draft')),
            'low' => Tab::make('Low stock')->modifyQueryUsing(fn (Builder $query) => $query->whereIn('id', ProductVariant::query()->where('purchasable', ProductVariant::TRACKED)->where('stock', '<', ProductScreen::LOW_STOCK_BELOW)->select('product_id')->toBase())),
            'archived' => Tab::make('Archived'),
        ];
    }
}
