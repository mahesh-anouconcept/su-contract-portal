{{-- Comments on an order or bulk order, Figma 26:3 (staff) and 30:588 (client). Plain text, escaped output only; no HTML from a person is ever rendered. --}}
@php
    use App\Enums\CommentAudience;

    $tones = [
        'person_and_admins' => ['pill' => 'bg-[#eef4ff] text-[#2850c8]', 'bubble' => 'bg-[#f9fafb]', 'icon' => 'heroicon-m-eye'],
        'client_admins' => ['pill' => 'bg-[#f3efff] text-[#5b3fc4]', 'bubble' => 'bg-[#f9fafb]', 'icon' => 'heroicon-m-shield-check'],
        'internal' => ['pill' => 'bg-[#fff1d6] text-[#a15c07]', 'bubble' => 'border-l-[3px] border-[#f0a30a] bg-[#fff7e6]', 'icon' => 'heroicon-m-lock-closed'],
    ];
    $shown = $filter === 'all' ? $rows : array_values(array_filter($rows, fn (array $row): bool => $row['audience'] === $filter));
    $initials = fn (string $name): string => mb_strtoupper(collect(preg_split('/\s+/', trim($name)))->take(2)->map(fn ($part) => mb_substr($part, 0, 1))->implode(''));
@endphp

@if ($isStaff)
    <section class="su-card flex flex-col gap-4 p-5" data-test="order-comments" aria-label="Comments">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="su-h3 flex items-center gap-2">Comments <span class="rounded-full bg-[#eef0f3] px-2 py-0.5 text-xs font-medium text-[#344054]" data-test="comment-count">{{ count($rows) }}</span></h2>
            <div class="inline-flex rounded-lg bg-[#eef0f3] p-0.5 text-xs font-medium" role="tablist" aria-label="Filter comments">
                @foreach ([['all', 'All', count($rows)], ...array_map(fn (CommentAudience $audience): array => [$audience->value, $audience->shortLabel(), $counts[$audience->value] ?? 0], CommentAudience::cases())] as [$key, $label, $count])
                    <button type="button" wire:click="setCommentFilter('{{ $key }}')" role="tab" aria-selected="{{ $filter === $key ? 'true' : 'false' }}" data-filter="{{ $key }}"
                        @class(['rounded-md px-3 py-1', 'bg-white text-[#0e1726] shadow-sm' => $filter === $key, 'text-[#475467]' => $filter !== $key])>{{ $label }} · {{ $count }}</button>
                @endforeach
            </div>
        </div>
@else
    <section class="su-card flex flex-col gap-4 p-5" data-test="order-comments" aria-label="Messages with Southern Uniforms" style="background:#fff;border:1px solid #e4e7ec;border-radius:12px">
        <div>
            <h2 class="text-base font-semibold text-[#0e1726]">Messages with Southern Uniforms</h2>
            <p class="text-[13px] text-[#475467]">You, your uniform admin and the Southern Uniforms team can see these messages.</p>
        </div>
@endif

        <ul class="flex flex-col gap-4" data-test="comment-list">
            @forelse ($shown as $row)
                @php($tone = $tones[$row['audience']])
                <li class="flex gap-3" data-comment="{{ $row['id'] }}" data-audience="{{ $row['audience'] }}">
                    <span class="flex size-6 shrink-0 items-center justify-center rounded-full bg-[#eceafb] text-[10px] font-semibold text-[#3d3a8c]" @if (! $isStaff) style="background:var(--brand-subtle, #eceafb); color:var(--brand-subtle-fg, #3d3a8c)" @endif aria-hidden="true">{{ $initials($row['author']) }}</span>
                    <div class="flex min-w-0 flex-1 flex-col gap-1.5">
                        <div class="flex flex-wrap items-center gap-x-2 gap-y-1 text-[13px]">
                            <span class="font-medium text-[#0e1726]">{{ $row['mine'] && ! $isStaff ? 'You' : $row['author'] }}</span>
                            <span class="text-[#475467]">{{ $row['organisation'] }}</span>
                            <span class="text-[#667085]">· {{ $row['when'] }}@if ($row['edited']) · edited @endif</span>
                            @if ($isStaff)
                                <span class="ml-auto inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium {{ $tone['pill'] }}" data-test="comment-audience">
                                    <x-filament::icon :icon="$tone['icon']" class="size-3.5" />{{ $row['audience_label'] }}
                                </span>
                            @endif
                            @if ($isStaff && $row['on_batch'])
                                <span class="rounded-full bg-[#f3efff] px-2 py-0.5 text-xs font-medium text-[#5b3fc4]">Whole bulk order</span>
                            @endif
                        </div>

                        @if ($editingId === $row['id'])
                            <form wire:submit="saveEditedComment" class="flex flex-col gap-2">
                                <textarea wire:model="editBody" rows="3" maxlength="2000" class="w-full rounded-lg border border-[#d0d5dd] p-3 text-sm" aria-label="Edit comment"></textarea>
                                @error('editBody') <p class="text-xs text-[#b42323]">{{ $message }}</p> @enderror
                                <div class="flex gap-3 text-xs font-medium">
                                    <button type="submit" class="text-[#2850c8]">Save</button>
                                    <button type="button" wire:click="cancelEditingComment" class="text-[#475467]">Cancel</button>
                                </div>
                            </form>
                        @else
                            <div class="whitespace-pre-line rounded-lg px-3.5 py-2.5 text-sm leading-5 text-[#1d2939] {{ $isStaff ? $tone['bubble'] : ($row['mine'] ? 'bg-[#e6f6f3]' : 'bg-[#f9fafb]') }}" @if (! $isStaff && $row['mine']) style="background:var(--brand-subtle, #e6f6f3)" @endif data-test="comment-body">{{ $row['body'] }}</div>
                            @if ($row['mine'] && $row['minutes_left'] > 0)
                                <div class="flex gap-3 text-xs font-medium text-[#2850c8]">
                                    <button type="button" wire:click="startEditingComment({{ $row['id'] }})" data-test="comment-edit">Edit · {{ $row['minutes_left'] }} min left</button>
                                    <button type="button" wire:click="deleteComment({{ $row['id'] }})" wire:confirm="Delete this comment? The activity log keeps a record." data-test="comment-delete">Delete</button>
                                </div>
                            @endif
                        @endif
                    </div>
                </li>
            @empty
                <li class="text-sm text-[#667085]" data-test="no-comments">{{ $isStaff ? 'No comments yet.' : 'No messages yet. Write one below if you need something about this order.' }}</li>
            @endforelse
        </ul>

        @if ($audiences !== [])
            <form wire:submit="postComment" class="overflow-hidden rounded-xl border border-[#d0d5dd] bg-white" data-test="comment-composer">
                <textarea wire:model="commentBody" rows="3" maxlength="2000" placeholder="{{ $isStaff ? 'Write a comment…' : 'Write a message to Southern Uniforms…' }}"
                    class="block w-full resize-none border-0 p-3.5 text-sm text-[#1d2939] placeholder:text-[#98a2b3] focus:ring-0" aria-label="Write a comment"></textarea>
                @error('commentBody') <p class="px-3.5 pb-2 text-xs text-[#b42323]">{{ $message }}</p> @enderror
                <div class="flex flex-col gap-2.5 border-t border-[#eaecf0] bg-[#f9fafb] px-3 py-2.5">
                    @if ($isStaff)
                      <div class="flex flex-wrap items-center gap-3">
                        <div class="inline-flex rounded-lg bg-[#eef0f3] p-0.5 text-xs font-medium" role="radiogroup" aria-label="Who can read this comment">
                            @foreach ($audiences as $audience)
                                <label @class(['inline-flex cursor-pointer items-center gap-1.5 rounded-md px-2.5 py-1.5', 'bg-white text-[#0e1726] shadow-sm' => $commentAudience === $audience->value, 'text-[#475467]' => $commentAudience !== $audience->value])>
                                    <input type="radio" class="sr-only" wire:model.live="commentAudience" value="{{ $audience->value }}" data-test="audience-{{ $audience->value }}">
                                    <x-filament::icon :icon="$tones[$audience->value]['icon']" class="size-3.5" />{{ $audience->label() }}
                                </label>
                            @endforeach
                        </div>
                        @if ($inBatch)
                            <label class="inline-flex items-center gap-1.5 text-xs text-[#475467]">
                                <input type="checkbox" wire:model="commentOnBatch" class="rounded border-[#d0d5dd]" data-test="comment-on-batch"> On the whole bulk order
                            </label>
                        @endif
                      </div>
                      <div class="flex flex-wrap items-center justify-between gap-3">
                        <p class="min-w-0 flex-1 text-xs text-[#475467]" data-test="audience-help">
                            @if ($commentAudience === 'internal') Only Southern Uniforms staff can see this. The client is never told.
                            @elseif ($commentAudience === 'client_admins') Only the client’s admins can see this, and they get an email.
                            @else The person and their admins can see this, and they get an email. @endif
                        </p>
                    @else
                      <div class="flex flex-wrap items-center justify-between gap-3">
                        <p class="min-w-0 flex-1 text-xs text-[#475467]">Your uniform admin can also see this.</p>
                    @endif
                    <button type="submit" class="inline-flex items-center gap-2 rounded-lg bg-[#1f1b4b] px-4 py-2 text-[13px] font-semibold text-white" @if (! $isStaff) style="background:var(--brand-primary, #0f766e); color:var(--brand-on-primary, #fff)" @endif wire:loading.attr="disabled" wire:target="postComment" data-test="comment-post">
                        <x-filament::icon icon="heroicon-m-paper-airplane" class="size-4" />{{ $isStaff ? 'Post comment' : 'Send' }}
                    </button>
                      </div>
                </div>
            </form>
        @endif

        @if ($isStaff)
            <p class="flex items-center gap-2 text-xs text-[#475467]"><x-filament::icon icon="heroicon-m-clock" class="size-3.5" />Comments can be edited for {{ $windowMinutes }} minutes. Every edit and delete is kept in the activity log.</p>
        @endif
    </section>
