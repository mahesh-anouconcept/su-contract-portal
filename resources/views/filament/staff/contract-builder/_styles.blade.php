<style>
    .cb-top{display:flex;align-items:center;gap:10px;margin-bottom:20px;flex-wrap:wrap}
    .cb-top h1{margin:0;font-size:24px;font-weight:700;line-height:1.2;color:var(--ink)}
    .cb-top .acts{margin-left:auto;display:flex;gap:8px}
    .cb-ibtn{border:0;background:none;color:#8e8ea9;cursor:pointer;padding:6px;border-radius:4px;display:inline-grid;place-items:center}
    .cb-ibtn:hover:not(:disabled),.cb-ibtn:focus-visible{color:var(--p);background:var(--pl);outline:0}
    .cb-ibtn:disabled{opacity:.4;cursor:not-allowed}
    .cb-list{background:#fff;border-radius:4px;box-shadow:0 1px 4px rgba(33,33,52,.1)}
    .cb-row{display:flex;align-items:center;gap:16px;padding:16px 24px;border-bottom:1px solid var(--line);background:#fff}
    .cb-row.drag{opacity:.4}
    .cb-row.over{box-shadow:inset 0 3px 0 var(--p)}
    .cb-h{cursor:grab;color:#a5a5ba;border:0;background:none;padding:4px 2px;display:grid;place-items:center;border-radius:4px}
    .cb-h:hover:not(:disabled),.cb-h:focus-visible{color:var(--p);outline:0;background:var(--pl)}
    .cb-h:disabled{opacity:.4;cursor:not-allowed}
    .cb-nm{font-weight:600;min-width:150px}
    .cb-ty{color:var(--mute)}
    .cb-r{margin-left:auto;display:flex;gap:6px;color:#8e8ea9;align-items:center}
    .cb-r button{border:0;background:none;color:#8e8ea9;cursor:pointer;padding:6px;border-radius:4px;display:grid;place-items:center}
    .cb-r button:hover:not(:disabled),.cb-r button:focus-visible{color:var(--p);background:var(--pl);outline:0}
    .cb-r button:disabled{opacity:.4;cursor:not-allowed}
    .cb-chips{display:flex;flex-wrap:wrap;gap:6px;margin-top:6px}
    .cb-chips span{font-size:12px;color:var(--mute);background:var(--bg);border:1px solid var(--line);border-radius:4px;padding:1px 8px}
    .cb-chips em{font-size:12px;color:var(--mute)}
    .cb-add{padding:18px 24px;background:var(--pl);color:var(--p);font-weight:600;cursor:pointer;display:flex;align-items:center;gap:12px;border:0;width:100%;font:inherit;font-weight:600;border-radius:0 0 4px 4px;text-align:left}
    .cb-add i{width:26px;height:26px;border-radius:50%;background:#e0e0ff;display:grid;place-items:center;font-style:normal}
    .cb-add:disabled{opacity:.5;cursor:not-allowed}
    .cb-empty{padding:40px;text-align:center;color:var(--mute)}
    .cb input.cb-name-edit[type=text]{width:auto;margin:0;border-radius:4px;max-width:70%;font-size:24px;font-weight:700;line-height:1.2;border:0;background:transparent;padding:2px 4px;margin-left:-4px;color:var(--ink)}
    .cb input.cb-name-edit[readonly]{background:transparent;color:var(--ink)}
    .cb-name-edit{font-size:24px;font-weight:700;line-height:1.2;border:0;background:transparent;color:var(--ink);padding:0;min-width:200px}
    .cb-name-edit:hover:not([readonly]){outline:1px dashed #c0c0cf;outline-offset:3px}
    .cb-name-edit:focus{outline:2px solid var(--p);outline-offset:3px}
    .cb-stale{background:#fff4e5;border:1px solid #f3d3a0;border-radius:4px;padding:10px 14px;margin-bottom:16px;display:flex;gap:10px;align-items:center}
.cb .cb-rel{display:grid;grid-template-columns:1fr auto 1fr;gap:12px;align-items:center;margin-top:6px}
.cb .cb-rel-box{border:1px solid var(--line,#e5e7eb);border-radius:8px;padding:10px 12px;font-weight:600;font-size:14px;min-width:0}
.cb .cb-rel-box select{width:100%;border:0;padding:0;font-weight:600;background:transparent}
.cb .cb-rel .cb-kinds{display:flex;flex-direction:column;gap:6px}
.cb .cb-rel-says{margin:12px 0 0;text-align:center;font-size:14px}
.cb .cb-rel-says span{color:var(--p);margin:0 4px}
</style>
