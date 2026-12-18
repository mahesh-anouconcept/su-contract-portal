<?php

namespace App\ContractEngine\Blocks;

use Illuminate\Support\HtmlString;
use Illuminate\Support\Js;

/**
 * Gives each option of a Radio or CheckboxList its own (i) tooltip: what it means and what happens when it is picked. The label and the
 * tooltip are escaped; an option with no tip stays plain text. Only fixed options get tips, never list values people typed in.
 * A CheckboxList needs `->allowHtml()` to show the result.
 */
final class OptionHints
{
    /**
     * @param  array<string, string>  $labels  value => label
     * @param  array<string, string>  $tips  value => tooltip
     * @return array<string, HtmlString|string>
     */
    public static function options(array $labels, array $tips): array
    {
        $options = [];

        foreach ($labels as $value => $label) {
            $options[$value] = isset($tips[$value]) ? self::label($label, $tips[$value]) : $label;
        }

        return $options;
    }

    public static function label(string $label, string $tip): HtmlString
    {
        $tooltip = e('{ content: '.Js::from($tip).', theme: $store.theme }');
        $icon = svg('heroicon-o-information-circle', 'inline size-4 align-text-bottom')->toHtml();

        return new HtmlString(e($label).' <span tabindex="0" role="img" aria-label="'.e($tip).'" x-tooltip="'.$tooltip.'" class="ms-1 inline-block cursor-help text-gray-400 hover:text-gray-600 focus:text-gray-600 focus:outline-none">'.$icon.'</span>');
    }
}
