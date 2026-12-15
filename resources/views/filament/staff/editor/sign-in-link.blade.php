<div class="flex flex-col gap-2 text-sm" data-test="sign-in-link">
    @if ($url)
        <p class="break-all text-xs text-[#344054]">{{ $url }}</p>
    @else
        <p class="text-[#667085]">Not created yet</p>
    @endif
    @if ($canRotate)
        <div>{{ $this->rotateKeyAction }}</div>
    @endif
</div>
