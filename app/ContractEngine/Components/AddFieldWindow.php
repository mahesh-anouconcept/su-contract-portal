<?php

namespace App\ContractEngine\Components;

use App\Enums\FieldFilledBy;

use function Filament\Support\generate_icon_html;

/**
 * What the one "Add a field" window needs, for Structure and for a Details step alike (plan 1d): the field types, the field groups the
 * field can go into, every list the contract has, and the words. One place, so both screens offer exactly the same choices.
 */
final class AddFieldWindow
{
    /** The card name a field's choices carry when they come from something the engine reads itself, not from a field. */
    public const ENGINE = 'engine';

    /** @var array<string, string> the lists the engine can read for any contract, by key */
    public const ENGINE_LISTS = ['products' => 'Products', 'sites' => 'Sites', 'cost_centres' => 'Cost centres'];

    /** @var array<string, string> the heroicon of each field type, as the type grid and the fields table show it */
    public const ICONS = [
        'text' => 'heroicon-o-bars-3-bottom-left', 'long_text' => 'heroicon-o-document-text', 'phone' => 'heroicon-o-phone', 'file' => 'heroicon-o-paper-clip',
        'colour' => 'heroicon-o-swatch', 'choice' => 'heroicon-o-list-bullet', 'number' => 'heroicon-o-hashtag', 'money' => 'heroicon-o-currency-dollar',
        'date' => 'heroicon-o-calendar', 'yes_no' => 'heroicon-o-check-circle', 'email' => 'heroicon-o-at-symbol', 'relation' => 'heroicon-o-link', 'component' => 'heroicon-o-squares-2x2',
    ];

    /**
     * @return array<string, string> the icon of each field type as ready markup
     */
    public static function icons(): array
    {
        return array_map(fn (string $icon): string => generate_icon_html($icon)?->toHtml() ?? '', self::ICONS);
    }

    /**
     * @param  array<string, mixed>  $board  the contract's board (ContractBoards::board)
     * @return array<string, mixed>
     */
    public static function config(array $board, ?string $card): array
    {
        $groups = [];
        $lists = [];

        foreach ($board['cards'] as $each) {
            $groups[] = ['id' => (string) $each['id'], 'name' => (string) $each['name'], 'component' => $each['component']];

            foreach ($each['fields'] as $field) {
                if ($field['pickable']) {
                    $lists[] = ['card' => (string) $each['id'], 'field' => (string) $field['id'], 'label' => (string) (($field['list'] && ($each['listWord'] ?? null) !== null) ? $each['listWord'] : $field['label'])];
                }
            }
        }

        $has = array_filter(array_column($board['cards'], 'component'));
        $sitesListed = array_filter($board['cards'], fn (array $each): bool => $each['component'] === 'sites');

        foreach (array_keys(self::ENGINE_LISTS) as $key) {
            if (($key === 'cost_centres' && ! in_array('cost_centre', $has, true)) || ($key === 'sites' && $sitesListed !== [])) {
                continue;
            }

            $lists[] = ['card' => self::ENGINE, 'field' => $key, 'label' => self::ENGINE_LISTS[$key]];
        }

        return [
            'card' => $card,
            'groups' => $groups,
            'lists' => $lists,
            'types' => $board['types'],
            'typeIcons' => self::icons(),
            'libraryNames' => array_values(app(ComponentLibrary::class)->names()),
            'about' => array_map(fn (string $key): array => ['key' => $key, 'name' => FieldUse::ABOUT[$key][0], 'tip' => FieldUse::ABOUT[$key][1]], array_keys(FieldUse::ABOUT)),
            'aboutLater' => FieldUse::ABOUT_LATER,
            'provides' => FieldFilledBy::options(),
            'providesTips' => FieldFilledBy::tips(),
            'uses' => FieldUse::LINES,
            'names' => FieldUse::NAMES,
            'showsOn' => FieldUse::SHOWS_ON,
            'later' => FieldUse::LATER,
            'fileTypes' => array_map(fn (array $type): string => $type[0], FieldSettings::FILE_TYPES),
            'fileSizes' => FieldSettings::FILE_SIZES,
            'displays' => FieldSettings::DISPLAYS,
            'relations' => FieldSettings::RELATIONS,
            'uniqueTypes' => ['text', 'number', 'money', 'date', 'email', 'phone'],
        ];
    }
}
