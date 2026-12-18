{{-- The Details, Preview and Go live screens, to the agreed mock: white 12px cards, a 1px #e5e7eb line, navy buttons, grey pills, dark (i) bubbles. --}}
<style>
    .cbd-wrap > .fi-sc{display:flex !important;gap:20px;flex-wrap:wrap;align-items:flex-start}
    .cbd-wrap > .fi-sc > .fi-grid-col{grid-column:auto !important;min-width:0}
    .cbd-wrap > .fi-sc > .fi-grid-col:first-child{flex:1 1 240px;max-width:280px}
    .cbd-wrap > .fi-sc > .fi-grid-col:last-child{flex:999 1 480px}
    .cbd-steps{flex:1 1 240px;max-width:280px;background:#fff;border:1px solid #e5e7eb;border-radius:12px;padding:8px;display:flex;flex-direction:column;gap:2px;box-sizing:border-box}
    .cbd-step{display:flex;justify-content:space-between;align-items:center;gap:8px;border-radius:8px;padding:10px;font-size:14px;color:#111827;text-decoration:none;background:none}
    .cbd-step.on{background:#f3f4f6;font-weight:600}
    .cbd-st{display:flex;flex-direction:column;gap:2px;text-align:left;min-width:0;flex:1}
    .cbd-why{font-size:12px;color:#4b5563;font-weight:400;display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    .cbd-badge{font-size:12px;font-weight:400;border:1px solid #d1d5db;border-radius:6px;padding:2px 7px;color:#374151;white-space:nowrap}
    .cbd-badge.done{border-color:#a7f3d0;background:#ecfdf5;color:#047857}
    .cbd-main > .fi-sc{display:flex !important;flex-direction:column;gap:14px}
    #details-step{background:#fff;border:1px solid #e5e7eb;border-radius:12px;box-shadow:none;--tw-ring-shadow:0 0 #0000;--tw-ring-color:transparent;overflow:visible}
    #details-step > .fi-section-header{padding:16px 20px;border-bottom:1px solid #e5e7eb;gap:10px;flex-wrap:wrap;align-items:center}
    #details-step > .fi-section-content-ctn{border:0}
    #details-step > .fi-section-content-ctn > .fi-section-content{padding:18px 20px;display:flex;flex-direction:column;gap:18px}
    #details-step .fi-section-header-heading{font-size:18px;font-weight:600;color:#111827}
    .cbd-title{font-size:18px;font-weight:600;color:#111827}
    .cbd-tip{position:relative;display:inline-flex;align-items:center;justify-content:center;width:20px;height:20px;color:#6b7280;vertical-align:middle}
    .cbd-bubble{display:none;position:absolute;left:24px;top:-4px;z-index:50;width:260px;background:#111827;color:#fff;font-size:12px;line-height:1.45;font-weight:400;padding:8px 10px;border-radius:6px;text-align:left}
    .cbd-tip:hover .cbd-bubble,.cbd-tip:focus .cbd-bubble{display:block}
    .cbd-sub{font-size:15px;font-weight:600;color:#111827}
    .cbd-label{font-size:14px;font-weight:500;color:#111827}
    .cbd-star{color:#b91c1c}
    .cbd-field{display:flex;flex-direction:column;gap:7px}
    .cbd-readonly{padding:9px 11px;border:1px dashed #d1d5db;border-radius:8px;color:#4b5563;font-size:13px}
    .cbd-scope{display:flex;gap:4px;margin-inline-start:auto}
    .cbd-pill{background:#fff;color:#111827;border:1px solid #d1d5db;border-radius:8px;padding:7px 12px;font-size:13px;font-weight:400;cursor:pointer}
    .cbd-pill.on{background:#262056;color:#fff;border-color:#262056;font-weight:500}
    .cbd-pill.cbd-off{opacity:.65;cursor:not-allowed;display:inline-flex;align-items:center;gap:4px}
    .cbd-branches{display:flex;gap:6px;flex-wrap:wrap;margin-top:-6px}
    .cbd-people{border:1px solid #e5e7eb;border-radius:8px;overflow:hidden;margin-top:-11px}
    .cbd-prow{border-top:1px solid #f0f0f3;font-size:13px}
    .cbd-people .fi-grid-col > .fi-sc-component:empty{display:none}
    .cbd-people > .fi-sc{gap:0 !important}
    .cbd-people > .fi-sc > .fi-grid-col:first-child .cbd-prow{border-top:0}
    .cbd-prow .fi-fo-field{row-gap:0 !important}
    .cbd-prow > .fi-sc{display:flex !important;justify-content:space-between;align-items:center;gap:10px;padding:7px 12px}
    .cbd-prow > .fi-sc > .fi-grid-col{grid-column:auto !important;width:auto;min-width:0}
    .cbd-prow .fi-input-wrp{width:140px}
    .cbd-prow input{padding:6px 8px;font-size:13px}
    .cbd-pager{display:flex;justify-content:flex-end;align-items:center;gap:12px;font-size:13px;color:#4b5563}
    .cbd-go{background:#262056;color:#fff;border:0;border-radius:8px;padding:10px 18px;font-size:14px;font-weight:600;text-decoration:none;cursor:pointer;font-family:inherit}
    .cbd-go:disabled{background:#9ca3af;cursor:not-allowed}
    .cbd-addlink{align-self:flex-start;border:0;background:none;color:#262056;font-weight:600;font-size:14px;padding:0;cursor:pointer;font-family:inherit}
    .cbd-empty{background:#fff;border:1px solid #e5e7eb;border-radius:12px;padding:18px 20px;font-size:14px;color:#374151;margin-bottom:14px}
    /* Choices as pills: a pick-one or pick-several list reads as the mock's buttons. */
    #details-step .fi-fo-radio,#details-step .fi-fo-checkbox-list{display:flex !important;flex-wrap:wrap;gap:6px;margin-top:0 !important}
    #details-step .fi-fo-radio > *,#details-step .fi-fo-checkbox-list > *{margin:0}
    #details-step .fi-fo-radio label.fi-fo-radio-label,#details-step .fi-fo-checkbox-list label.fi-fo-checkbox-list-option-label{display:inline-flex;align-items:center;gap:6px;border:1px solid #d1d5db;border-radius:8px;padding:7px 12px;font-size:13px;background:#fff;color:#111827;cursor:pointer}
    #details-step .fi-fo-radio label:has(input:checked),#details-step .fi-fo-checkbox-list label:has(input:checked){background:#262056;color:#fff;border-color:#262056;font-weight:500}
    #details-step .fi-fo-radio label:has(input:checked) *,#details-step .fi-fo-checkbox-list label:has(input:checked) *{color:#fff}
    #details-step .fi-fo-radio p,#details-step .fi-fo-checkbox-list p{margin:0}
    #details-step .fi-fo-radio input.fi-radio-input,#details-step .fi-fo-checkbox-list input.fi-checkbox-input{position:absolute;opacity:0;width:0;height:0;pointer-events:none}
    #details-step .fi-fo-field{row-gap:7px !important}
    #details-step .fi-fo-field-label-ctn{justify-content:flex-start !important;gap:4px}
    #details-step .fi-fo-field-label-ctn > .fi-sc{flex:0 0 auto !important;margin:0 !important}
    #details-step .fi-fo-field-label-ctn svg{color:#6b7280}
    /* A list is chips with a dashed "+ Add" chip, edited in place. */
    #details-step .fi-fo-tags-input.fi-input-wrp{border:0;box-shadow:none;background:none;padding:0;--tw-ring-shadow:0 0 #0000}
    #details-step .fi-fo-tags-input .fi-input-wrp-content-ctn,#details-step .fi-fo-tags-input .fi-async-component-content{display:flex;flex-wrap:wrap;gap:6px;align-items:center;padding:0}
    #details-step .fi-fo-tags-input [wire\:ignore]{display:contents}
    #details-step .fi-fo-tags-input-tags-ctn{display:contents}
    #details-step .fi-fo-tags-input .fi-badge{order:1;border:1px solid #d1d5db;border-radius:999px;padding:5px 11px;font-size:13px;background:#fff;color:#111827;box-shadow:none;--tw-ring-shadow:0 0 #0000}
    #details-step .fi-fo-tags-input input.fi-input{order:2;width:90px;border:1px dashed #9ca3af;border-radius:999px;padding:5px 11px;font-size:13px;color:#262056;background:#fff}
    .cbd-overlay{position:fixed;inset:0;background:rgba(17,24,39,.45);display:flex;align-items:center;justify-content:center;z-index:60;padding:16px}
    /* Preview and Go live */
    .cbd-card{background:#fff;border:1px solid #e5e7eb;border-radius:12px;padding:22px;display:flex;flex-direction:column;gap:14px;box-sizing:border-box}
    .cbd-h{font-size:18px;font-weight:600;color:#111827}
    .cbd-line{font-size:14px;color:#374151;padding:10px 12px;border:1px solid #f0f0f3;border-radius:8px}
    .cbd-need{display:block;font-size:14px;padding:9px 12px;background:#fffbeb;border:1px solid #fde68a;border-radius:8px;color:#111827;text-decoration:none}
    .cbd-asrow{display:flex;gap:8px;align-items:center;margin-bottom:14px;font-size:14px;flex-wrap:wrap}
    .cbd-asrow a{text-decoration:none}
    .cbd-date{padding:9px 11px;border:1px solid #d1d5db;border-radius:8px;max-width:200px;font-size:14px;font-family:inherit}
</style>
