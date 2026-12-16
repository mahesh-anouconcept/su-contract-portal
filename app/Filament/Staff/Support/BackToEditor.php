<?php

namespace App\Filament\Staff\Support;

use App\Auth\StaffContracts;
use App\Enums\ContractGroup;
use App\Enums\ContractPartName;
use App\Filament\Staff\Pages\ContractEditor;
use Illuminate\Support\HtmlString;

/**
 * "← Back to {client} contract": the link the older editing pages show so a person who followed a link from the contract
 * editor can get back to its group. Staff pages only, so the draft name is fine here. Everything is escaped.
 */
final class BackToEditor
{
    /** The group that holds a stored part's blocks; the part's first group when it is shared. */
    public static function groupOfPart(?string $part): ContractGroup
    {
        $name = $part === null ? null : ContractPartName::tryFrom($part);

        foreach (ContractGroup::cases() as $group) {
            if ($name !== null && array_key_exists($name->value, $group->blocks())) {
                return $group;
            }
        }

        return ContractGroup::Client;
    }

    public static function url(string $slug, ContractGroup $group): string
    {
        return ContractEditor::getUrl(['contract' => $slug, 'group' => $group->value]);
    }

    /** The page's subheading: the back link, then the page's own text. Without a contract or the right to open the editor, just the text. */
    public static function subheading(?string $slug, ContractGroup $group, ?string $text): HtmlString|string|null
    {
        $contract = $slug === null || $slug === '' || ! ContractEditor::canAccess() ? null : StaffContracts::findBySlug($slug);

        if ($contract === null) {
            return $text;
        }

        $name = e($contract->client_name ?? $contract->name);
        $link = '<a href="'.e(self::url($contract->slug, $group)).'" class="font-medium text-[#2451c2] hover:underline" data-test="back-to-editor">← Back to '.$name.' contract</a>';

        return new HtmlString($link.($text === null || $text === '' ? '' : ' · '.e($text)));
    }
}
