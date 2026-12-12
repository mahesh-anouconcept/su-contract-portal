<?php

namespace App\Models;

use App\Enums\CommentAudience;
use App\Exceptions\ContractMismatch;
use App\Models\Concerns\AuditsOwnContract;
use App\Models\Concerns\BelongsToContract;
use App\Models\Contracts\ContractOwned;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * A comment on one order or on one bulk-order batch (exactly one). Written only by
 * App\Comments\OrderComments, which decides who may read it (the audience) and who may post, edit
 * or delete it. The audience never changes after posting. Every create, edit and delete is audited
 * with before and after values, which is the edit history.
 *
 * @property int $id
 * @property int $contract_id
 * @property int|null $order_id
 * @property int|null $order_batch_id
 * @property string $author_type staff|client
 * @property int $author_id a staff id, or a membership id for a client person
 * @property CommentAudience $visibility
 * @property string $body plain text, escaped wherever it is shown
 * @property Carbon|null $edited_at
 * @property Carbon $created_at
 */
class OrderComment extends Model implements AuditableContract, ContractOwned
{
    use Auditable, AuditsOwnContract {
        AuditsOwnContract::transformAudit insteadof Auditable;
    }
    use BelongsToContract {
        BelongsToContract::guardWrite as private guardContractWrite;
    }
    use SoftDeletes;

    public const STAFF = 'staff';

    public const CLIENT = 'client';

    /** @var list<string> */
    protected $fillable = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['visibility' => CommentAudience::class, 'edited_at' => 'datetime'];
    }

    protected function guardWrite(): void
    {
        if ($this->exists && $this->isDirty(['visibility', 'order_id', 'order_batch_id', 'author_type', 'author_id'])) {
            throw new ContractMismatch('A comment keeps its audience, target and author.');
        }

        $this->guardContractWrite();
    }
}
