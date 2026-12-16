<p @class(['text-[13px] leading-[18px]', 'text-[#475467]' => ($tone ?? null) !== 'danger', 'text-[#b42318]' => ($tone ?? null) === 'danger']) data-test="plain-note">{{ $text }}</p>
