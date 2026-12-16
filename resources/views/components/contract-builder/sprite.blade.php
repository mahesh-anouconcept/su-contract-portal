{{-- Heroicons (outline) as one hidden sprite, used as <svg class="cb-i"><use href="#cb-pencil"/></svg>. The type icons are #cb-t-<type>. --}}
@php
    $icons = [
        'pencil' => 'pencil', 'trash' => 'trash', 'plus' => 'plus', 'close' => 'x-mark', 'info' => 'information-circle', 'lock' => 'lock-closed', 'back' => 'arrow-left',
        't-text' => 'language', 't-long_text' => 'bars-3-bottom-left', 't-number' => 'hashtag', 't-money' => 'currency-dollar', 't-date' => 'calendar-days',
        't-yes_no' => 'check-circle', 't-email' => 'at-symbol', 't-phone' => 'phone', 't-choice' => 'list-bullet', 't-file' => 'paper-clip', 't-colour' => 'swatch',
        't-relation' => 'link', 't-component' => 'squares-2x2', 'component' => 'squares-2x2',
    ];
@endphp
<svg width="0" height="0" style="position:absolute" aria-hidden="true" focusable="false">
    @foreach ($icons as $id => $name)
        <symbol id="cb-{{ $id }}" viewBox="0 0 24 24">{!! preg_replace('/^<svg[^>]*>(.*)<\/svg>\s*$/s', '$1', svg('heroicon-o-'.$name)->toHtml()) !!}</symbol>
    @endforeach
</svg>
