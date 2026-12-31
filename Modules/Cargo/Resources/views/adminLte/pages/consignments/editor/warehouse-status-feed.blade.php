<script>
    (() => {
        const elements = [...document.querySelectorAll('[data-warehouse-status]')];
        if (!elements.length) return;
        const byId = new Map();
        for (const element of elements) {
            const id = Number(element.dataset.warehouseStatus);
            if (!byId.has(id)) byId.set(id, []);
            byId.get(id).push(element);
        }

        const url = new URL(@json(route('consignments.warehouse-status-feed')), window.location.origin);
        url.searchParams.set('ids', [...byId.keys()].join(','));
        let running = false;
        async function refresh() {
            if (document.hidden || running) return;
            running = true;
            try {
                const response = await fetch(url, { headers: { Accept: 'application/json' }, cache: 'no-store' });
                if (!response.ok) return;
                const filter = document.getElementById('filter-status');
                let changed = false;
                for (const row of await response.json()) {
                    for (const element of byId.get(row.id) || []) {
                        const label = element.querySelector('[data-warehouse-status-label]');
                        label.textContent = row.label;
                        label.className = 'badge ' + (['received_at_warehouse', 'delivered'].includes(row.status)
                            ? 'badge-success' : row.status === 'partially_received' ? 'badge-warning' : 'badge-secondary');
                        const count = element.querySelector('[data-warehouse-status-count]');
                        count.hidden = !row.received;
                        count.textContent = row.received + ' / ' + row.total + ' checked in';
                        const locations = element.querySelector('[data-warehouse-status-locations]');
                        const warehouses = row.warehouses || [];
                        const lines = warehouses.map(warehouse => warehouse.name + (warehouse.code ? ' (' + warehouse.code + ')' : '')
                            + ' · ' + warehouse.parcels);
                        const unverified = row.received - warehouses.reduce((total, warehouse) => total + Number(warehouse.parcels), 0);
                        if (unverified > 0) lines.push('Receiving warehouse unverified · ' + unverified);
                        locations.hidden = !lines.length;
                        locations.replaceChildren(...lines.map(line => {
                            const entry = document.createElement('span');
                            entry.className = 'd-block';
                            entry.textContent = line;
                            return entry;
                        }));
                        const container = element.closest('[data-warehouse-filter-row]');
                        if (container) {
                            changed ||= container.dataset.status !== row.status;
                            container.dataset.status = row.status;
                            if (window.jQuery) window.jQuery(container).data('status', row.status);
                        }
                    }

                    if (filter && ![...filter.options].some(option => option.value === row.status)) {
                        filter.add(new Option(row.label, row.status));
                    }
                }
                if (changed && filter?.value && filter.value !== 'all') {
                    filter.dispatchEvent(new Event('change', { bubbles: true }));
                }
            } catch (_) {
                // Keep the last confirmed status until the next successful refresh.
            } finally {
                running = false;
            }
        }

        window.setInterval(refresh, 10000);
        document.addEventListener('visibilitychange', refresh);
    })();
</script>
