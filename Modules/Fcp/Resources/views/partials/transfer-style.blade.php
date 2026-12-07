<style>
.fcp #fcp-form [hidden] { display: none !important; }
.fcp .fcp-transfer-layout { display: grid; gap: 16px; align-items: start; }
.fcp .fcp-transfer-layout > * { min-width: 0; }
.fcp .fcp-transfer-panel { border: 1px solid #dce6ee; border-radius: 16px; }
.fcp .fcp-transfer-panel > .card-body { padding: clamp(16px, 2vw, 24px); }
.fcp .fcp-exchange-row { display: flex; align-items: center; gap: 12px; padding: 12px 14px; background: #edf3f8; border: 1px solid transparent; border-radius: 12px; }
.fcp .fcp-exchange-row:focus-within { border-color: #6b889e; }
.fcp .fcp-exchange-amount { flex: 1; min-width: 0; }
.fcp .fcp-exchange-amount label { display: block; margin-bottom: 3px; font-size: .875rem; color: var(--fcp-muted); }
.fcp .fcp-exchange-amount input { display: block; width: 100%; min-width: 0; background: transparent; color: #012642; font-size: clamp(1.35rem, 3vw, 1.85rem); font-weight: 700; line-height: 1.3; font-variant-numeric: tabular-nums; border: 0; padding: 0; }
.fcp .fcp-exchange-currency { flex: 0 0 110px; }
.fcp .fcp-exchange-currency select { font-weight: 700; }
.fcp .fcp-currency-picker { position: relative; }
.fcp .fcp-flag { display: block; width: 20px; height: 15px; border-radius: 2px; box-shadow: 0 0 0 1px #01264226; flex-shrink: 0; }
.fcp .fcp-currency-picker .fcp-flag { position: absolute; left: 10px; top: 50%; transform: translateY(-50%); pointer-events: none; }
.fcp .fcp-currency-picker .fcp-flag:not([hidden]) + select { padding-left: 37px; }
.fcp .fcp-exchange-currency small { display: block; text-align: center; margin-top: 3px; color: var(--fcp-muted); }
.fcp .fcp-exchange-rate { margin: 0 0 0 18px; padding: 9px 0 9px 10px; border-left: 1px dashed #a6b7c5; font-size: .82rem; color: #36566f; overflow-wrap: anywhere; }
.fcp .fcp-payout-equivalent { margin: 4px 0 0; font-size: .82rem; color: #36566f; overflow-wrap: anywhere; }
.fcp .fcp-route-cards { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; }
.fcp .fcp-route-cards label { display: flex; align-items: center; justify-content: center; gap: 8px; min-height: 44px; padding: 6px; border: 1px solid #dce6ee; border-radius: 10px; margin: 0; cursor: pointer; }
.fcp .fcp-route-cards label:has(:checked) { background: #edf3f8; border-color: #012642; color: #012642; }
.fcp .fcp-stage-wide { grid-column: 1 / -1; }
.fcp .fcp-bill > div { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: baseline; gap: 4px 12px; padding-block: 7px; }
.fcp .fcp-bill dt { color: var(--fcp-muted); font-weight: 500; }
.fcp .fcp-bill dd { margin: 0; font-weight: 700; font-variant-numeric: tabular-nums; overflow-wrap: anywhere; }
.fcp .fcp-bill-total { border-top: 1px solid #dce6ee; margin-top: 5px; }
.fcp .fcp-bill-total dd { font-size: 1.35rem; color: #012642; }
.fcp .fcp-total-equivalent { font-size: .82rem; font-weight: 500; color: #36566f; }
.fcp .fcp-transfer-actions { display: flex; gap: 8px; }
.fcp .fcp-transfer-actions .btn-primary { flex: 1; }
@media (min-width: 992px) {
    .fcp .fcp-transfer-layout { grid-template-columns: minmax(0, 1.6fr) minmax(0, 1fr); }
}
</style>
