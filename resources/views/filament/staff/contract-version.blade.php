{{-- Every label and value is plain text, escaped by {{ }}. --}}
<div class="space-y-6 text-sm">
    <section>
        <h3 class="font-semibold">Delivery</h3>
        <ol class="mt-2 list-decimal ps-5">
            @foreach ($destinations as $destination)
                <li>{{ $destination->label() }}@if ($loop->first) (default)@endif</li>
            @endforeach
        </ol>
    </section>

    <section>
        <h3 class="font-semibold">Checkout fields</h3>
        @forelse ($fields as $field)
            <p class="mt-2">
                <span class="font-medium">{{ $field['label'] }}</span>
                · {{ \App\Enums\CheckoutFieldType::from($field['type'])->label() }}
                · {{ \App\Enums\FieldFilledBy::from($field['filled_by'])->label() }}
                · {{ $field['required'] ? 'Required' : 'Optional' }}
                @if ($field['choices'] !== [])
                    · Choices: {{ implode(', ', $field['choices']) }}
                @endif
            </p>
        @empty
            <p class="mt-2 text-gray-500">None.</p>
        @endforelse
    </section>

    <section>
        <h3 class="font-semibold">Time windows</h3>
        <ul class="mt-2 space-y-1">
            <li>Order changes allowed for {{ $windows['order_edit_hours'] }} hours, or until dispatch</li>
            <li>Returns accepted for {{ $windows['return_days'] }} days after delivery</li>
            <li>Approval requests expire after {{ $windows['approval_expiry_days'] }} days</li>
            <li>Cover window: {{ $windows['cover_days'] }} days after delivery</li>
        </ul>
    </section>
</div>
