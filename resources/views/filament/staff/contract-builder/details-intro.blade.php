{{-- The line above the Details cards: what the tab is, and why it may be empty or read-only. Names are shown as text only. --}}
<div class="flex flex-col gap-2 text-sm text-gray-600 dark:text-gray-400" data-test="details-intro">
    @if ($stillNeeded !== [])
        <div data-test="details-needed" style="background:#fffbeb;border:1px solid #fde68a;color:#78350f;border-radius:8px;padding:10px 14px">
            <b>Still needed in this step</b>
            <ul style="margin:4px 0 0;padding-left:18px;list-style:disc">@foreach ($stillNeeded as $line)<li>{{ $line }}</li>@endforeach</ul>
        </div>
    @endif
    @if ($live)
        <p data-test="details-live">This contract is live. Changes you save here are drafts and reach clients when you publish.</p>
    @endif
    @if ($readOnly)
        <p data-test="details-readonly">You can look at these values but not change them.</p>
    @endif
    @if ($empty)
        <p data-test="details-empty">There are no values to fill in yet. Add field groups in <a class="font-medium text-primary-600 hover:underline" href="{{ $structureUrl }}">Structure</a>.</p>
    @endif
    @if ($own > 0)
        <p data-test="details-own">{{ $own }} {{ $own === 1 ? 'field group you made yourself has' : 'field groups you made yourself have' }} no values to fill in here yet.</p>
    @endif
</div>
