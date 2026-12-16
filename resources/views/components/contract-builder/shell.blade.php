@props(['back' => null])
{{-- The Contract builder's page frame: a Back button to the parent page, then the page. Names are shown as text only. --}}
<style>
    .cb{--p:var(--navy-500,#4b48a0);--pl:var(--navy-50,#eeeef8);--ink:#32324d;--mute:#666687;--line:#eaeaef;--bg:#f6f6f9;max-width:1180px;margin:0 auto;color:var(--ink);font-size:14px;line-height:1.45}
    .cb *{box-sizing:border-box}
    .cb button{font-family:inherit}
    .cb-i{width:16px;height:16px;fill:none;stroke:currentColor;stroke-width:1.5;flex:none}
    .cb-modal{position:fixed;inset:0;background:rgba(33,33,52,.5);display:grid;place-items:center;z-index:60}
    .cb-box{background:#fff;border-radius:4px;width:640px;max-width:95vw;max-height:92vh;overflow:auto;box-shadow:0 20px 60px rgba(0,0,0,.25)}
    .cb-bh{display:flex;align-items:center;gap:10px;padding:16px 24px;background:var(--bg);border-bottom:1px solid var(--line);font-weight:700}
    .cb-bh .x{margin-left:auto}
    .cb-bb{padding:24px}
    .cb-bf{display:flex;justify-content:space-between;align-items:center;gap:8px;padding:16px 24px;border-top:1px solid var(--line)}
    .cb-btn{border:1px solid #dcdce4;background:#fff;border-radius:4px;padding:8px 14px;font:inherit;font-weight:600;cursor:pointer;color:var(--ink);display:inline-flex;align-items:center;gap:6px}
    .cb-btn:hover:not(:disabled){border-color:var(--p);color:var(--p)}
    .cb-btn:disabled{opacity:.5;cursor:not-allowed}
    .cb-btn.p{background:var(--pl);color:var(--p);border-color:#d9d8ff}
    .cb-btn.s{background:var(--p);color:#fff;border-color:var(--p)}
    .cb-btn.s:hover:not(:disabled){color:#fff;filter:brightness(1.1)}
    .cb-btn.x{padding:6px;border-color:transparent;background:none}
    .cb label.l{display:block;font-weight:600;font-size:12px;margin:0 0 6px}
    .cb input[type=text],.cb select,.cb textarea{width:100%;padding:9px 12px;border:1px solid #dcdce4;border-radius:4px;font:inherit;margin-bottom:16px;background:#fff;color:var(--ink)}
    .cb input[type=text]:focus,.cb select:focus,.cb textarea:focus{outline:2px solid var(--p);outline-offset:-1px}
    .cb input[readonly],.cb textarea[readonly]{background:#fafafc;color:var(--mute)}
    .cb .ck{display:flex;gap:8px;align-items:center;font-weight:400;font-size:14px;margin-bottom:12px;cursor:pointer}
    .cb .err{color:#b42318;font-size:12px;margin:0 0 12px}
    .cb .tip{display:inline-grid;place-items:center;color:#8e8ea9;cursor:help;vertical-align:middle}
    .cb .tip .cb-i{width:15px;height:15px}
    .cb [x-cloak]{display:none !important}
    .cb-toast{position:fixed;bottom:16px;left:50%;transform:translateX(-50%);background:#1d1d2b;color:#fff;padding:9px 14px;border-radius:6px;z-index:80;font-weight:500}
    .cb-toast.bad{background:#b42318}
    .cb-back{display:inline-flex;align-items:center;gap:6px;margin-bottom:14px;color:var(--mute);font-weight:600;text-decoration:none;border-radius:4px;padding:2px 4px;margin-left:-4px}
    .cb-back:hover{color:var(--p)}
    .cb-back:focus-visible,.cb a:focus-visible,.cb button:focus-visible,.cb select:focus-visible{outline:2px solid var(--p);outline-offset:2px}
    .cb-sub{margin:-18px 0 22px;color:var(--mute);max-width:70ch}
    .cb-trunc{display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;max-width:100%}
    .cb-btn .cb-spin{display:none}
    .cb-btn[disabled] .cb-spin{display:inline-block}
    @media (max-width:1280px){.cb{padding:0 8px}}
</style>

<x-contract-builder.sprite />

<div class="cb">
    @if ($back)
        <a class="cb-back" href="{{ $back['url'] }}"><svg class="cb-i"><use href="#cb-back"/></svg>Back to {{ $back['label'] }}</a>
    @endif
    {{ $slot }}
</div>
