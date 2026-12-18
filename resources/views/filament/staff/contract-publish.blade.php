{{-- Everything shown here is plain text, escaped by {{ }}. --}}
<div class="space-y-5 text-sm">
    @if ($missing === [] && $blockers === [])
        <p class="font-medium text-success-600 dark:text-success-400">Every part is complete.</p>

        <section>
            <h3 class="font-semibold">What happens</h3>
            <ul class="mt-2 list-disc space-y-1 ps-5">
                @if ($isDraft)
                    <li>The contract goes Live, and the portal opens for it.</li>
                @endif
                <li>A new version is published. Orders already placed keep the version they were placed under.</li>
                <li>
                    @if ($people === 0)
                        Nobody can sign in yet: no one has been invited to this contract. Invite the main client admin after publishing.
                    @else
                        {{ $people }} {{ \Illuminate\Support\Str::plural('person', $people) }} with an active account in this contract will be able to sign in.
                    @endif
                </li>
            </ul>
        </section>

        @if ($fields !== [])
            <section>
                <h3 class="font-semibold">Your own fields</h3>
                <ul class="mt-2 list-disc space-y-1 ps-5">
                    @foreach ($fields as $field)
                        <li>{{ $field['label'] }} <span class="text-gray-500">({{ $field['part'] }})</span></li>
                    @endforeach
                </ul>
            </section>
        @endif
    @else
        <p class="font-medium text-warning-600 dark:text-warning-400">The contract can’t go live yet. Finish these first:</p>

        @if ($blockers !== [])
            <section>
                <h3 class="font-semibold">Before the first publish</h3>
                <ul class="mt-1 list-disc space-y-1 ps-5" data-publish-blockers>
                    @foreach ($blockers as $blocker)
                        <li>{{ $blocker }}</li>
                    @endforeach
                </ul>
            </section>
        @endif

        @foreach ($missing as $part)
            <section>
                <h3 class="font-semibold">
                    @if ($part['url'])<a href="{{ $part['url'] }}" class="text-primary-600 underline dark:text-primary-400">{{ $part['label'] }}</a>@else{{ $part['label'] }}@endif
                </h3>
                <ul class="mt-1 list-disc space-y-1 ps-5">
                    @foreach ($part['reasons'] as $reason)
                        <li>{{ $reason }}</li>
                    @endforeach
                </ul>
            </section>
        @endforeach
    @endif
</div>
