<?php

namespace App\Filament\Staff\Widgets;

use App\Filament\Staff\Resources\Products\ProductResource;
use App\Filament\Staff\Widgets\Concerns\BuildsAttentionTiles;
use App\Filament\Staff\Widgets\Concerns\ReadsDashboardFilters;
use Filament\Widgets\Widget;
use Override;

/**
 * The work waiting today, one row each with a coloured icon tile (Figma "Needs attention"). Each row opens the
 * page and saved-view tab whose query it counted (see BuildsAttentionTiles), so the number and the list agree.
 */
class NeedsAttention extends Widget
{
    use BuildsAttentionTiles;
    use ReadsDashboardFilters;

    protected static bool $isLazy = false;

    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 1;

    protected string $view = 'filament.staff.dashboard.needs-attention';

    public static function canView(): bool
    {
        return DashboardAccess::any() || ProductResource::canAccess();
    }

    /** @return array<string, mixed> */
    #[Override]
    protected function getViewData(): array
    {
        return ['tiles' => $this->attentionTiles($this->period())];
    }
}
