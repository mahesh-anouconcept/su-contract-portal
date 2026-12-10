<?php

namespace App\Branding;

use App\Auth\ClientMembership;
use App\Models\Contract;
use Illuminate\Support\Facades\URL;

/**
 * The brand shown on the client sign-in page. It is a guest lookup: it remembers which contract's
 * signed address the visitor came through (in the session) and reads that contract's brand. It
 * never sets ContractContext, so nothing contract-scoped can load. Membership of that contract is
 * checked by the sign-in page itself (App\Filament\Auth\Login).
 */
final class SignInBrand
{
    public const SESSION_KEY = 'signin_contract_id';

    public const KEY_FORMAT = '/^[A-Za-z0-9]{24}\z/';

    /** The contract looked up for the remembered id, kept for this request. */
    private ?Contract $memo = null;

    private ?int $memoId = null;

    /** The contract for a key that is current and whose portal is open; otherwise null. */
    public function contractForKey(string $key): ?Contract
    {
        if (preg_match(self::KEY_FORMAT, $key) !== 1) {
            return null;
        }

        $contract = Contract::query()->where('entry_key', $key)->first();

        return $contract !== null && in_array($contract->status, ClientMembership::OPEN, true) ? $contract : null;
    }

    public function enter(Contract $contract): void
    {
        session()->put(self::SESSION_KEY, $contract->getKey());
        $this->memoId = null;
        $this->memo = null;
    }

    public function forget(): void
    {
        session()->forget(self::SESSION_KEY);
        $this->memoId = null;
        $this->memo = null;
    }

    /** The contract this visitor came to sign in to, if its address is still current. */
    public function contract(): ?Contract
    {
        $id = session()->get(self::SESSION_KEY);

        if (! is_int($id)) {
            return null;
        }

        if ($this->memoId !== $id) {
            $contract = Contract::query()->find($id);
            $this->memo = $contract !== null && $contract->entry_key !== null && in_array($contract->status, ClientMembership::OPEN, true) ? $contract : null;
            $this->memoId = $id;
        }

        return $this->memo;
    }

    public function brand(): ContractBrand
    {
        return ContractBrand::for($this->contract());
    }

    /** A signed address for the logo that also carries the contract's current key. */
    public function logoUrl(Contract $contract): ?string
    {
        $brand = ContractBrand::for($contract);

        return $brand->logoPath === null || $contract->entry_key === null
            ? null
            : URL::signedRoute('brand.signin-logo', ['entryKey' => $contract->entry_key, 'v' => substr(sha1($brand->logoPath), 0, 10)]);
    }

    /** The signed branded sign-in address for a contract, or null until it has a key. */
    public static function signInUrl(Contract $contract): ?string
    {
        return $contract->entry_key === null ? null : URL::signedRoute('brand.signin', ['entryKey' => $contract->entry_key]);
    }
}
