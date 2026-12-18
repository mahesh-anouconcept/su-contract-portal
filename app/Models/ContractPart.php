<?php

namespace App\Models;

use App\ContractEngine\Blocks\BlockRegistry;
use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\ContractSettings;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Models\Concerns\BelongsToContract;
use App\Models\Contracts\ContractOwned;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * One part of a contract (Basic info, Delivery, ...) with its ordered blocks. Only
 * App\ContractEngine\ContractParts writes it. Whatever path saves it, its blocks are checked by
 * the block registry first, and a live contract never loses a required block. Every save is
 * audited with the blocks before and after. Once a save or delete commits, the contract's cached
 * settings are cleared (ContractSettings::forget), so no path can leave them stale.
 *
 * @property int $id
 * @property int $contract_id
 * @property ContractPartName $part
 * @property list<array{type: string, key: string, data: array<string, mixed>}> $blocks
 * @property Carbon $updated_at
 */
class ContractPart extends Model implements AuditableContract, ContractOwned
{
    use Auditable;
    use BelongsToContract;

    /** @var list<string> */
    protected $fillable = [];

    /**
     * Keys the server minted for new blocks and fields in the save in progress (ContractParts::saveMany). Never read from the browser.
     *
     * @var list<string>
     */
    public array $issuedKeys = [];

    protected static function booted(): void
    {
        static::saving(function (self $part): void {
            if (! $part->exists || $part->isDirty('blocks')) {
                $part->blocks = app(BlockRegistry::class)->normalise($part->part, $part->blocks, $part->exists ? (array) $part->getOriginal('blocks') : [], $part->issuedKeys);
            }

            $status = Contract::query()->whereKey($part->contract_id)->value('status');
            $status = $status === null ? null : ContractStatus::from($status instanceof ContractStatus ? $status->value : (string) $status);

            if (in_array($status, [ContractStatus::Live, ContractStatus::Ending, ContractStatus::Suspended], true)) {
                $missing = app(BlockRegistry::class)->missing($part->part, $part->blocks);

                if ($missing !== []) {
                    throw new ContractRulesRefused("A live contract keeps every part complete. {$part->part->label()}: {$missing[0]}");
                }
            }
        });

        $forget = function (self $part): void {
            $contractId = (int) $part->contract_id;

            DB::afterCommit(fn () => ContractSettings::forget($contractId));
        };

        static::saved($forget);
        static::deleted($forget);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'part' => ContractPartName::class,
            'blocks' => 'array',
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function transformAudit(array $data): array
    {
        $data['contract_id'] = (int) ($this->getRawOriginal('contract_id') ?? $this->getAttribute('contract_id'));

        return $data;
    }
}
