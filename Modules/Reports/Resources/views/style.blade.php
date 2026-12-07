<style>
    .operational-report { color: #243746; font-size: 14px; }
    .operational-report h1 { font-size: 26px; font-weight: 600; color: #012642; }
    .operational-report h2 { font-size: 18px; font-weight: 600; color: #012642; }
    .operational-report .report-toolbar { display: flex; flex-wrap: wrap; gap: 16px; align-items: end; border-top: 1px solid #e1e7ec; border-bottom: 1px solid #e1e7ec; padding: 20px; margin-bottom: 16px; background: #fff; }
    .operational-report .report-toolbar label { display: block; margin-bottom: 4px; }
    .operational-report .report-toolbar > div { min-width: 140px; }
    .operational-report .btn-primary { background: #012642; border-color: #012642; color: white; }
    .operational-report > a { color: #012642; }
    .operational-report .report-print-header { display: none; }
    @media print { .operational-report .report-print-header { display: block !important; } }
    .operational-report .btn:focus-visible, .operational-report a:focus-visible { outline: 3px solid #c18d00; outline-offset: 2px; }
    .operational-report .table thead th { background: #012642 !important; color: #fff !important; white-space: nowrap; font-weight: 600; padding: 14px 16px; border-color: #234159 !important; }
    .operational-report .table tbody td { vertical-align: middle; padding: 13px 16px; border-color: #e5ebef !important; }
    .operational-report .table { background: #fff; margin-top: 0; }
    .operational-report .table tbody tr:nth-child(even) { background: #f7f9fb; }
    .operational-report .table tbody tr:hover { background: #eef4f8; }
    .operational-report .table .report-total-row td { background: #fff4c3 !important; color: #012642; font-weight: 700; border-top: 2px solid #e3bd34 !important; }
    .operational-report .report-section-title { padding: 0 0 12px; margin: 0; }
    .operational-report .report-section-title i { color: #718596; font-size: 15px; }
    .operational-report .form-control { background-color: #fff; border: 1px solid #cbd5df; border-radius: 5px; min-height: 40px; color: #012642; }
    .operational-report .form-control:focus { border-color: #2d658c; box-shadow: 0 0 0 3px #2d658c1a; }
    .operational-report .btn { border-radius: 5px; }
    .operational-report .btn-outline-secondary { color: #304e63; background: #fff; border: 1px solid #cbd5df; }
    .operational-report .btn-outline-secondary:hover { background: #eaf0f5; border-color: #91a7b8; }
    .operational-report .report-metrics { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 16px; margin: 8px 0 24px; }
    .operational-report .report-metric { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 22px 20px; min-height: 112px; background: #f7c600; color: #012642; border: 1px solid #ecc000; border-radius: 8px; box-shadow: 0 3px 8px #0126420a; }
    .operational-report .report-metric > div { min-width: 0; }
    .operational-report .report-metric-label { display: block; font-size: 13px; font-weight: 600; line-height: 1.4; margin-bottom: 7px; }
    .operational-report .report-metric-value { display: block; font-size: 28px; line-height: 1.2; font-weight: 700; font-variant-numeric: tabular-nums; overflow-wrap: anywhere; }
    .operational-report .report-metric > i { font-size: 26px; opacity: .65; flex-shrink: 0; }
    .operational-report .report-metric-currency { display: block; font-size: 12px; }
    .operational-report .report-section { margin-bottom: 32px; }
    .operational-report .source-note { border-left: 3px solid #e7b429; padding: 8px 12px; background: #fafafa; margin-bottom: 24px; }
    .operational-report .report-coverage { background: transparent; border-left: 0; padding: 0; margin-bottom: 28px; color: #5a6d7c; }
    .operational-report .report-coverage summary { cursor: pointer; padding: 8px 0; font-weight: 600; color: #304e63; }
    .operational-report .report-coverage summary span { font-weight: 400; margin-left: 10px; color: #647584; }
    .operational-report .report-coverage-content { padding: 12px 16px; margin-top: 4px; background: #fff; border-left: 3px solid #e7b429; line-height: 1.7; }
    .operational-report .report-tabs { display: flex; flex-wrap: wrap; gap: 8px; border-bottom: 1px solid #d6dce1; margin-bottom: 20px; }
    .operational-report .report-tabs a { color: #012642; padding: 10px 14px; border-bottom: 3px solid transparent; }
    .operational-report .report-tabs a:hover { background: #eef3f7; text-decoration: none; }
    .operational-report .report-tabs a.active { border-color: #e7b429; background: #fff; font-weight: 600; }
    .operational-report .report-entry-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px 24px; max-width: 1000px; }
    .operational-report label { font-weight: 600; }
    .operational-report .field-error { color: #b42222; margin-top: 4px; }
    .operational-report .customer-picker { position: relative; }
    .operational-report .customer-results { position: absolute; top: 100%; left: 0; right: 0; z-index: 20; max-height: 260px; overflow-y: auto; background: white; border: 1px solid #b7c2ca; box-shadow: 0 4px 12px #0002; }
    .operational-report .customer-results button { width: 100%; border: 0; border-bottom: 1px solid #eee; padding: 10px; text-align: left; background: white; }
    .operational-report .customer-results button:hover, .operational-report .customer-results button:focus { background: #edf3f7; }
    @media (max-width: 1100px) { .operational-report .report-metrics { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    @media (max-width: 600px) { .operational-report h1 { font-size: 23px; } .operational-report .report-entry-grid { grid-template-columns: 1fr; } .operational-report .form-control { font-size: 16px; } .operational-report .btn { min-height: 44px; min-width: 44px; } .operational-report .report-toolbar { padding: 16px 12px; gap: 12px; } .operational-report .report-toolbar > div { flex: 1; min-width: 130px; } .operational-report .report-metrics { gap: 10px; } .operational-report .report-metric { padding: 16px 12px; min-height: 112px; align-items: flex-start; position: relative; } .operational-report .report-metric > i { font-size: 16px; position: absolute; right: 12px; bottom: 16px; opacity: .4; } .operational-report .report-metric-value { font-size: 24px; padding-right: 18px; } .operational-report .report-coverage summary span { display: block; margin: 4px 0 0 22px; } }
    @media print { .operational-report .table thead th { background: #f1f4f6 !important; color: #012642 !important; border-color: #ccd5dd !important; } .operational-report details.report-coverage > .report-coverage-content { display: block !important; } .operational-report .report-coverage summary { display: none; } .operational-report .table tbody td, .operational-report .table thead th { padding: 7px; } }
    @media print { .main-sidebar, .main-header, .main-footer, .content-header, .report-no-print { display: none !important; } .content-wrapper { margin: 0 !important; } .operational-report .table-responsive { overflow: visible; } .operational-report table { width: 100%; font-size: 10pt; } .operational-report tr { break-inside: avoid; } .operational-report thead { display: table-header-group; } .operational-report h2 { break-after: avoid; } @page { size: A4 landscape; margin: 12mm; } }
</style>
