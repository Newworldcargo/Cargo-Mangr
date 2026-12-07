<style>
.fcp {
    --fcp-navy: #012642;
    --fcp-line: #dce6ee;
    --fcp-muted: #536678;
    --fcp-surface: #f2f6fa;
    width: 100%;
    margin: 0 auto;
    color: var(--fcp-navy);
}
.fcp h1, .fcp h2, .fcp h3 { color: var(--fcp-navy); font-weight: 700; }
.fcp h1 { font-size: clamp(25px, 2.7vw, 34px); line-height: 1.18; margin: 0; }
.fcp h2 { font-size: 19px; margin: 0; }
.fcp h3 { font-size: 15px; margin: 0; }
.fcp a:not(.btn) { color: var(--fcp-navy); }
.fcp .text-muted, .fcp .fcp-muted { color: var(--fcp-muted) !important; }
.fcp .card { border: 1px solid var(--fcp-line); border-radius: 16px; box-shadow: none; min-width: 0; }
.fcp .card-body { padding: 20px; min-width: 0; }
.fcp .btn {
    min-height: 42px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    border-radius: 10px;
    font-weight: 600;
}
.fcp .btn-primary { background: var(--fcp-navy); border-color: var(--fcp-navy); color: #fff; }
.fcp .btn-primary:hover { background: #17435d; border-color: #17435d; }
.fcp .btn-outline-secondary {
    color: var(--fcp-navy);
    background: var(--fcp-surface);
    border-color: var(--fcp-line);
}
.fcp .btn-outline-secondary:hover { background: #e4eef5; border-color: #a8bdcc; }
.fcp .btn:focus-visible, .fcp a:focus-visible, .fcp input:focus-visible,
.fcp select:focus-visible, .fcp summary:focus-visible, .fcp textarea:focus-visible {
    outline: 2px solid var(--fcp-navy);
    outline-offset: 2px;
}
.fcp .form-control {
    min-height: 42px;
    width: 100%;
    border: 1px solid #bfcfdb;
    border-radius: 9px;
    color: var(--fcp-navy);
    background-color: #fff;
}
.fcp label { font-weight: 600; }
.fcp .fcp-header {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: 14px;
    margin-bottom: 20px;
}
.fcp .fcp-header p { margin: 7px 0 0; color: var(--fcp-muted); }
.fcp .fcp-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
.fcp .fcp-actions .fas { color: inherit; }
.fcp .fcp-workspace-nav {
    display: flex;
    flex-wrap: wrap;
    gap: 18px;
    border-bottom: 1px solid var(--fcp-line);
    margin-bottom: 18px;
}
.fcp .fcp-workspace-nav a {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    min-height: 43px;
    padding: 0 4px;
    border-bottom: 2px solid transparent;
    color: var(--fcp-muted);
    font-weight: 600;
    text-decoration: none;
}
.fcp .fcp-workspace-nav a:hover,
.fcp .fcp-workspace-nav a[aria-current="page"] { color: var(--fcp-navy); border-bottom-color: var(--fcp-navy); }
.fcp .fcp-route-filter { display: flex; flex-wrap: wrap; gap: 6px; }
.fcp .fcp-route-filter a {
    display: inline-flex;
    align-items: center;
    min-height: 40px;
    padding: 6px 12px;
    border: 1px solid var(--fcp-line);
    border-radius: 9px;
    color: var(--fcp-muted);
    text-decoration: none;
    font-weight: 600;
}
.fcp .fcp-route-filter a:hover { background: var(--fcp-surface); }
.fcp .fcp-route-filter a[aria-current="page"] { color: var(--fcp-navy); background: #eaf2f8; border-color: #b4cadb; }
.fcp .fcp-filters { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 12px; }
.fcp .fcp-filters > div { flex: 1 1 125px; min-width: 0; }
.fcp .fcp-filters .fcp-search { flex: 2 1 225px; }
.fcp .fcp-filters .fcp-actions { flex: 0 0 auto; }
.fcp .fcp-filters label { display: block; font-size: 13px; margin: 0 0 5px; }
.fcp .fcp-list-head {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    padding: 16px 20px;
}
.fcp .fcp-list-head p { color: var(--fcp-muted); margin: 4px 0 0; }
.fcp .fcp-ledger { width: 100%; border-collapse: collapse; margin: 0; }
.fcp .fcp-ledger th, .fcp .fcp-ledger td { padding: 13px 12px; text-align: left; vertical-align: middle; }
.fcp .fcp-ledger th:first-child, .fcp .fcp-ledger td:first-child { padding-left: 20px; }
.fcp .fcp-ledger th:last-child, .fcp .fcp-ledger td:last-child { padding-right: 20px; }
.fcp .fcp-ledger th { background: var(--fcp-surface); font-size: 12px; color: var(--fcp-muted); font-weight: 700; }
.fcp .fcp-ledger td { border-top: 1px solid #e7edf2; font-size: 13px; overflow-wrap: anywhere; }
.fcp .fcp-ledger tbody tr:hover { background: #f8fafc; }
.fcp .fcp-ledger .fcp-money { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
.fcp .fcp-ledger a:not(.btn) { font-weight: 700; text-decoration: none; }
.fcp .fcp-ledger a:not(.btn):hover { text-decoration: underline; }
.fcp .fcp-ledger small { display: block; color: var(--fcp-muted); margin-top: 3px; font-size: 12px; }
.fcp .fcp-ledger .fcp-row-action { min-height: 36px; white-space: nowrap; }
.fcp .fcp-state {
    display: inline-flex;
    gap: 5px;
    align-items: center;
    padding: 5px 9px;
    border-radius: 999px;
    font-weight: 650;
    font-size: 12px;
    white-space: nowrap;
}
.fcp .fcp-state--paid { color: #166047; background: #e6f5ee; }
.fcp .fcp-state--pending { color: #864900; background: #fff1d8; }
.fcp .fcp-state--review { color: #175475; background: #e7f1f8; }
.fcp .fcp-state--receipt { color: #166047; background: #edf6f1; }
.fcp .fcp-list-footer {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    padding: 14px 20px;
    color: var(--fcp-muted);
    border-top: 1px solid var(--fcp-line);
}
.fcp .fcp-list-footer .pagination { margin: 0; flex-wrap: wrap; }
.fcp .fcp-empty { text-align: center; padding: 26px 20px; border-top: 1px solid var(--fcp-line); }
.fcp .fcp-empty p { color: var(--fcp-muted); margin: 6px 0 0; }
.fcp .fcp-summary { display: grid; gap: 12px; grid-template-columns: repeat(auto-fit, minmax(min(100%, 240px), 1fr)); }
.fcp .fcp-summary > div { padding: 13px; background: var(--fcp-surface); border: 1px solid var(--fcp-line); border-radius: 12px; }
.fcp .fcp-summary dl { margin: 8px 0 0; }
.fcp .fcp-summary dl div { display: flex; justify-content: space-between; flex-wrap: wrap; gap: 4px 10px; }
.fcp .fcp-summary dt { font-weight: 400; color: var(--fcp-muted); }
.fcp .fcp-summary dd { margin: 0; font-variant-numeric: tabular-nums; }
.fcp .fcp-details { display: grid; gap: 16px; grid-template-columns: minmax(0, 1.45fr) minmax(0, 1fr); }
.fcp .fcp-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; }
.fcp .fcp-fields { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 16px; margin-bottom: 0; }
.fcp .fcp-fields dt { color: var(--fcp-muted); font-size: 12px; font-weight: 600; margin-bottom: 4px; }
.fcp .fcp-fields dd { font-size: 15px; overflow-wrap: anywhere; margin: 0; }
.fcp .fcp-fields--split { grid-template-columns: repeat(2, minmax(0, 1fr)); }
.fcp .fcp-total { background: var(--fcp-navy); color: #fff; border-radius: 12px; padding: 18px; overflow-wrap: anywhere; }
.fcp .fcp-total strong { font-size: clamp(20px, 2.5vw, 28px); font-variant-numeric: tabular-nums; }
.fcp .fcp-total span { min-width: 0; }
.fcp .fcp-audit { border-left: 3px solid #ffc83d; padding: 8px 12px; margin: 12px 0; }
.fcp .badge { padding: 8px 12px; white-space: normal; }
.fcp summary { cursor: pointer; padding: 14px 20px; font-weight: 600; }
.fcp .fcp-back-link { display: inline-flex; gap: 7px; align-items: center; min-height: 38px; margin-bottom: 8px; font-weight: 600; }
.fcp .fcp-note { white-space: pre-wrap; overflow-wrap: anywhere; }
.fcp .fcp-contact { position: relative; min-width: 0; }
.fcp .fcp-contact-controls { display: flex; gap: 8px; }
.fcp .fcp-contact-controls .form-control { min-width: 0; }
.fcp .fcp-contact-controls .btn { flex: none; white-space: nowrap; }
.fcp .fcp-contact-results {
    position: absolute;
    z-index: 5;
    top: 100%;
    left: 0;
    right: 0;
    max-height: 225px;
    overflow: auto;
    border: 1px solid var(--fcp-line);
    border-radius: 10px;
    background: #fff;
    box-shadow: 0 8px 18px #0126421a;
}
.fcp [data-contact-message]:not(:empty) { padding: 12px; color: var(--fcp-muted); }
.fcp .fcp-contact-result {
    display: block;
    width: 100%;
    min-height: 44px;
    padding: 8px 12px;
    border: 0;
    border-bottom: 1px solid var(--fcp-line);
    color: var(--fcp-navy);
    background: #fff;
    text-align: left;
    overflow-wrap: anywhere;
}
.fcp .fcp-contact-result:hover, .fcp .fcp-contact-result:focus { background: var(--fcp-surface); }
.fcp .fcp-contact-result small { display: block; color: var(--fcp-muted); }
.fcp [data-contact-selected]:not(:empty) { display: block; margin-top: 4px; }
.fcp .fcp-contact-dialog {
    width: min(480px, calc(100% - 24px));
    max-height: calc(100% - 24px);
    border: 1px solid var(--fcp-line);
    border-radius: 16px;
    color: var(--fcp-navy);
    padding: 22px;
}
.fcp .fcp-contact-dialog::backdrop { background: #01264280; }
.fcp .fcp-dialog-actions { justify-content: flex-end; }
@media (min-width: 768px) {
    .fcp { padding-inline: .5rem; }
}
@media (max-width: 1099px) {
    .fcp .fcp-ledger, .fcp .fcp-ledger tbody { display: block; }
    .fcp .fcp-ledger thead { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }
    .fcp .fcp-ledger tbody tr { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 10px 14px; border-top: 1px solid var(--fcp-line); padding: 14px; }
    .fcp .fcp-ledger td, .fcp .fcp-ledger td:first-child, .fcp .fcp-ledger td:last-child { display: block; border: 0; padding: 0; }
    .fcp .fcp-ledger td[data-label]::before { content: attr(data-label); display: block; color: var(--fcp-muted); font-size: 11px; font-weight: 600; margin-bottom: 3px; }
    .fcp .fcp-ledger .fcp-money { text-align: left; white-space: normal; }
    .fcp .fcp-ledger .fcp-row-action-cell { grid-column: 1 / -1; }
    .fcp .fcp-ledger .fcp-row-action { width: 100%; }
    .fcp .fcp-ledger .fcp-actions .fcp-row-action { flex: 1 1 0; width: auto; }
    .fcp .fcp-details { grid-template-columns: minmax(0, 1fr); }
}
@media (max-width: 575px) {
    .fcp .card-body, .fcp .fcp-list-head, .fcp .fcp-list-footer { padding: 14px; }
    .fcp .fcp-grid { grid-template-columns: minmax(0,1fr); }
    .fcp .fcp-fields { grid-template-columns: repeat(2,minmax(0,1fr)); }
    .fcp .fcp-filters .fcp-actions { flex: 1 0 100%; }
    .fcp .fcp-filter-select { font-size: 14px; }
    .fcp .fcp-ledger .fcp-row-action { min-height: 44px; }
}
</style>
@if ($errors->any())
    <div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>
@endif
@if (session('success'))
    <div class="alert alert-success" role="status">{{ session('success') }}</div>
@endif
