<?php

namespace App\ContractEngine\Components;

use App\Enums\FieldFilledBy;

/**
 * What the one "Add a field" window needs, for Structure and for a Details step alike (plan 1d): the field types, the field groups the
 * field can go into, every list the contract has, and the words. One place, so both screens offer exactly the same choices.
 */
final class AddFieldWindow
{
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

        return [
            'card' => $card,
            'groups' => $groups,
            'lists' => $lists,
            'types' => $board['types'],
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
