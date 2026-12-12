<?php

namespace App\Filament\Client\Pages;

use App\ContractEngine\ContractRulesRefused;
use App\Filament\Client\Pages\Concerns\ChecksShopAccess;
use App\Filament\Client\Shell\AllowanceMeter;
use App\Lunar\Storefront;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Url;
use Override;

/**
 * The shop home: my allowance, the contract's categories, a search over the contract's products,
 * and the product grid. Only the contract's own published products are ever listed (Storefront
 * reads them through the contract-scoped catalogue). Search and category are plain text and a
 * number from the address bar, used only as query bindings.
 */
class Shop extends Page
{
    use ChecksShopAccess;

    protected static ?string $slug = 'shop';

    protected static ?string $title = 'Shop';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-shopping-bag';

    protected static ?int $navigationSort = 1;

    /** Any active member can browse; adding to a cart and checkout need the order permission. */
    public static function canAccess(): bool
    {
        return self::me()?->isActive() === true;
    }

    /** The shop is the portal's home page. */
    public static function getRoutePath(Panel $panel): string
    {
        return '/';
    }

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'category', except: null)]
    public ?int $category = null;

    #[Url(except: 1)]
    public int $page = 1;

    #[Url(as: 'sort', except: 'popular')]
    public string $sort = 'popular';

    /** The page draws its own heading (Figma 33:2), so Filament's is left empty. */
    #[Override]
    public function getHeading(): string|Htmlable
    {
        return '';
    }

    public function getSubheading(): ?string
    {
        return null;
    }

    public function updatedSort(): void
    {
        $this->sort = in_array($this->sort, ['newest', 'oldest'], true) ? $this->sort : 'popular';
        $this->page = 1;
    }

    public function updatedSearch(): void
    {
        $this->search = mb_substr(trim($this->search), 0, 60);
        $this->page = 1;
    }

    public function chooseCategory(?int $category): void
    {
        $this->category = $category === $this->category ? null : $category;
        $this->page = 1;
    }

    public function goToPage(int $page): void
    {
        $this->page = max(1, $page);
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        $shop = app(Storefront::class);
        $open = $shop->isOpen();
        $allowance = [];
        $allowanceProblem = null;

        try {
            $allowance = $open ? $shop->allowanceSummary(self::me()) : [];
        } catch (ContractRulesRefused $damaged) {
            // A damaged contract version says so, instead of failing the whole shop page.
            $allowanceProblem = $damaged->getMessage();
        }

        $products = $open ? $shop->page($this->search, $this->category, $this->page, $this->sort) : null;
        $me = self::me();

        return $schema->components([View::make('filament.shop.home')->viewData([
            'meter' => $allowance === [] ? null : app(AllowanceMeter::class)->for($me),
            'place' => $me?->account?->name,
            'covers' => $products === null || $allowanceProblem !== null ? [] : collect($products->items())->mapWithKeys(fn (array $card): array => [$card['id'] => $card['variant'] === null ? null : $shop->cover($card['variant'], 1)])->all(),
            'sort' => $this->sort,
            'total' => $products === null ? 0 : ($this->search === '' && $this->category === null ? $products->total() : $shop->productCount()),
            'open' => $open,
            'allowance' => $allowance,
            'allowanceProblem' => $allowanceProblem,
            'categories' => $open ? $shop->categories() : [],
            'products' => $products,
        ])]);
    }
}
