<?php

namespace App\Filament\Staff\Pages;

use App\Allowances\StaffActor;
use App\Reports\ContractFigures;
use App\Reports\ReportLines;
use App\Reports\StaffReportReader;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Override;
use UnitEnum;

/**
 * One contract at a glance for staff with `View:Reports`: spend this month and this year (employer
 * against card), the top ten items, orders by branch and allowance use. The contract is chosen with
 * `?contract=` and checked on every request (InStaffContract), so a contract the person may not see is
 * simply not found. The figures are read inside that contract, with the ordinary scope.
 */
class ContractOverview extends Page
{
    use ChecksDeskAccess;
    use InStaffContract;

    protected static ?string $slug = 'contract-overview';

    protected static ?string $title = 'Contract overview';

    protected static ?string $navigationLabel = 'Contract overview';

    protected static string|UnitEnum|null $navigationGroup = 'Manage';

    /** Reached from the contract hub. */
    protected static bool $shouldRegisterNavigation = false;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-presentation-chart-line';

    protected static ?int $navigationSort = 2;

    public static function canAccess(): bool
    {
        return StaffActor::allows(Filament::auth()->user(), StaffReports::PERMISSION);
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [$this->chooseContractAction()];
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        return $schema->components($this->contractId === null ? [] : [View::make('filament.reports.overview')->viewData(fn (): array => $this->figures())]);
    }

    /** @return array{tiles: list<array{0: string, 1: string}>, sections: list<array<string, mixed>>} */
    private function figures(): array
    {
        $figures = app(ContractFigures::class)->forCurrentContract();
        $allowances = array_map(
            fn (array $row): array => ReportLines::allowance($row),
            app(StaffReportReader::class)->allowanceUse(null, $this->contractId),
        );

        return [
            'tiles' => [
                ['Employer paid this month', $figures['month']['employer']],
                ['Paid by card this month', $figures['month']['card']],
                ['Employer paid this year', $figures['year']['employer']],
                ['Paid by card this year', $figures['year']['card']],
            ],
            'sections' => [
                ['title' => 'Top 10 items this year (units on orders going ahead)', 'heads' => ['Item', 'Units'], 'lines' => $figures['items']],
                ['title' => 'Orders by branch this year', 'heads' => ['Branch', 'Orders', 'Total'], 'lines' => $figures['branches']],
                ['title' => 'Allowance use', 'heads' => ReportLines::heads('allowances'), 'lines' => $allowances],
            ],
        ];
    }
}
