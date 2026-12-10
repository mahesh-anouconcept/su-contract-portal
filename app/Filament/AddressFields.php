<?php

namespace App\Filament;

use App\Enums\AustralianState;
use App\Support\AddressSuggestions;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Illuminate\Support\Facades\Auth;

/**
 * The reusable address entry (task 12D): a "Find an address" box that suggests Australian
 * addresses from G-NAF as you type (4 characters or more), and fills the fields below when one is
 * picked. Typing the fields by hand always works. The suggestion is only a convenience: the
 * server checks the typed fields again and keeps a G-NAF id only if they still match it.
 */
final class AddressFields
{
    /**
     * @param  array{line_one: string, suburb: string, state: string, postcode: string, gnaf_pid: string}  $names  the form field names to fill
     */
    public static function finder(array $names): Select
    {
        return Select::make($names['gnaf_pid'])
            ->label('Find an address')
            ->helperText('Start typing a street address and pick a match, or fill in the fields below yourself.')
            ->placeholder('Type at least 4 characters')
            ->searchable()
            ->live()
            ->getSearchResultsUsing(fn (string $search): array => ($who = self::who()) === null ? [] : app(AddressSuggestions::class)->search($search, $who))
            ->getOptionLabelUsing(function (mixed $value): ?string {
                $found = is_string($value) ? app(AddressSuggestions::class)->find($value) : null;

                return $found === null ? null : AddressSuggestions::oneLine($found);
            })
            ->afterStateUpdated(function (mixed $state, callable $set) use ($names): void {
                $found = is_string($state) ? app(AddressSuggestions::class)->find($state) : null;

                if ($found !== null) {
                    $set($names['line_one'], $found['line_one']);
                    $set($names['suburb'], $found['suburb']);
                    $set($names['state'], $found['state']);
                    $set($names['postcode'], $found['postcode']);
                }
            });
    }

    /** @return list<TextInput|Select> */
    public static function fields(string $prefix = ''): array
    {
        return [
            TextInput::make("{$prefix}line_one")->label('Address line 1')->maxLength(100),
            TextInput::make("{$prefix}line_two")->label('Address line 2')->maxLength(100),
            TextInput::make("{$prefix}suburb")->label('Suburb')->maxLength(60),
            Select::make("{$prefix}state")->label('State')->options(AustralianState::options()),
            TextInput::make("{$prefix}postcode")->label('Postcode')->length(4),
        ];
    }

    /** Who the search limit counts against: the signed-in person on either panel. */
    private static function who(): ?string
    {
        foreach (['web', 'staff'] as $guard) {
            if (Auth::guard($guard)->check()) {
                return $guard.':'.Auth::guard($guard)->id();
            }
        }

        return null;
    }
}
