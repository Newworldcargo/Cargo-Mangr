@php($errors = $errors ?? new \Illuminate\Support\ViewErrorBag)
<div class="content" style="margin-left: 20%; width:80%">
@if(session('success'))
    <div class="alert alert-sm alert-success alert-dismissible fade show shadow-sm border-left-success text-white" role="alert">
        <strong>Success!</strong> {{ session('success') }}
        <button type="button" class="close text-white" data-dismiss="alert" aria-label="Close">
            <span aria-hidden="true">&times;</span>
        </button>
    </div>
@endif
</div>

<div class="modal fade" id="currencyModal" tabindex="-1" role="dialog" aria-labelledby="currencyModalLabel" aria-hidden="true">
    <div style="z-index: 9999" class="modal-dialog modal-lg" role="document">
        <div class="modal-content shadow-lg border-0">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title" id="currencyModalLabel">
                    <i class="fas fa-exchange-alt mr-2"></i>Update Currency Exchange Rates
                </h5>
                <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            @if ($canViewFcpRates)
                <ul class="nav nav-tabs px-3 pt-2" role="tablist" aria-label="Exchange rate settings">
                    <li class="nav-item"><a class="nav-link active" id="parcel-rates-tab" data-toggle="tab" href="#parcel-rates" role="tab" aria-controls="parcel-rates" aria-selected="true">System &amp; Parcels</a></li>
                    <li class="nav-item"><a class="nav-link" id="fcp-rates-tab" data-toggle="tab" href="#fcp-rates-panel" role="tab" aria-controls="fcp-rates-panel" aria-selected="false">FCP Transfers</a></li>
                </ul>
            @endif
            <div class="tab-content">
            <div class="tab-pane fade show active" id="parcel-rates" role="tabpanel" aria-labelledby="{{ $canViewFcpRates ? 'parcel-rates-tab' : 'currencyModalLabel' }}">
            <form id="currencyRatesForm" action="{{ route('currency.update_rates') }}" method="POST">
                @csrf
                <div class="modal-body">
                    <p class="text-muted">This saved USD/ZMW rate is used for parcel collections and system conversions.</p>
                    <div class="card shadow-sm mb-4">
                        <div class="card-body">
                            <div class="row align-items-center">
                                <div class="col-md-8">
                                    <div class="d-flex align-items-center">
                                        <div class="currency-pair">
                                            <span class="h4 mb-0">USD/ZMW</span>
                                        </div>
                                        <div class="ml-3">
                                            <div class="d-flex align-items-baseline">
                                                <span class="h3 mb-0" id="realTimeRate">Loading...</span>
                                                <small class="text-muted ml-2" id="rateStatus">Market reference</small>
                                            </div>
                                            <div class="rate-info mt-1">
                                                <small class="text-muted d-block" id="lastUpdated">Last updated: -</small>
                                                <small class="text-muted d-block" id="timeZone"></small>
                                            <small class="text-success d-block" id="autoSyncStatus">Auto-sync: checking…</small>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div class="col-md-4 text-right">
                                    <button type="button" class="btn btn-sm btn-outline-primary" id="refreshRateBtn" onclick="fetchRealTimeRate()">
                                        <i class="fas fa-sync-alt mr-1"></i>Refresh Rate
                                        <span class="badge badge-light ml-1" id="refreshCount">3</span>
                                    </button>
                                    @can('edit-exchange-rates')
                                    <button type="button" class="btn btn-sm btn-outline-success ml-2" id="serverSyncBtn">
                                        <i class="fas fa-cloud-download-alt mr-1"></i>Sync Now
                                    </button>
                                    @endcan
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-4">
                            <div class="form-group">
                                <label for="fromCurrency" class="small font-weight-bold text-primary mb-1">From Currency</label>
                                <input disabled type="text" class="form-control" id="fromCurrency" name="from_currency" placeholder="e.g. USD" value="USD" style="font-size: 0.85rem; height: calc(1.5em + 0.75rem);">
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-group">
                                <label for="toCurrency" class="small font-weight-bold text-primary mb-1">To Currency</label>
                                <input disabled type="text" class="form-control" id="toCurrency" name="to_currency" placeholder="e.g. ZMW" value="ZMW" style="font-size: 0.85rem; height: calc(1.5em + 0.75rem);">
                            </div>
                        </div>

                        <div class="col-md-3">
                            <div class="form-group">
                                <label for="exchangeRate" class="small font-weight-bold text-primary mb-1">Saved parcel rate</label>
                                <input type="number" class="form-control form-control-sm" value="{{ old('exchange_rate', \App\Models\CurrencyExchangeRate::where('from_currency', 'USD')->where('to_currency', 'ZMW')->value('exchange_rate')) }}" id="exchangeRate" name="exchange_rate" placeholder="e.g. 27.4" step="0.000001" min="0.000001" required @cannot('edit-exchange-rates') readonly @endcannot style="height: calc(1.5em + 0.55rem);">
                                @error('exchange_rate') <p class="text-danger mt-1 mb-0">{{ $message }}</p> @enderror
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer bg-light">
                    @can('reset-exchange-rates')
                    <button id="deleteItemBtn" type="button" class="btn btn-outline-danger btn-sm">
                        <i class="fas fa-times mr-1"></i>Reset parcel rate
                    </button>
                    @endcan

                    <button type="button" class="btn btn-outline-secondary btn-sm" data-dismiss="modal">
                        <i class="fas fa-times mr-1"></i>Close
                    </button>
                    @can('edit-exchange-rates')
                    <button type="submit" class="btn btn-primary btn-sm" data-show-loader="true">
                        <i class="fas fa-save mr-1"></i>Save parcel rate
                    </button>
                    @endcan
                </div>
            </form>
            </div>
            @if ($canViewFcpRates)
                @php($fcpExchangeSettings = \Illuminate\Support\Facades\DB::table('fcp_settings')->find(1))
                <div class="tab-pane fade" id="fcp-rates-panel" role="tabpanel" aria-labelledby="fcp-rates-tab">
                    @if ($fcpExchangeSettings)
                        @include('fcp::partials.exchange-rates', [
                            'ledger' => $fcpLedger, 'settings' => $fcpExchangeSettings,
                            'exchangeCurrencies' => $fcpLedger->exchangeCurrencies(),
                            'inDialog' => true, 'formClass' => 'modal-body', 'formId' => 'dialog-fcp-rate',
                            'canEditFcpRates' => $fcpLedger->canEditExchangeRates(auth()->user()),
                        ])
                    @endif
                </div>
            @endif
            </div>
        </div>
    </div>
</div>

<script>
    let refreshCount = 3;
    let lastRefreshTime = null;
    const REFRESH_LIMIT = 3;
    const REFRESH_RESET_TIME = 3600000; // 1 hour in milliseconds

    // Function to update refresh button state
    function updateRefreshButtonState() {
        const refreshBtn = document.getElementById('refreshRateBtn');
        const refreshCountElement = document.getElementById('refreshCount');
        
        if (refreshCount <= 0) {
            refreshBtn.disabled = true;
            refreshBtn.classList.add('disabled');
            refreshCountElement.textContent = '0';
            
            // Calculate time until reset
            const timeUntilReset = REFRESH_RESET_TIME - (Date.now() - lastRefreshTime);
            const minutesUntilReset = Math.ceil(timeUntilReset / 60000);
            
            refreshBtn.title = `Please wait ${minutesUntilReset} minutes before refreshing again`;
        } else {
            refreshBtn.disabled = false;
            refreshBtn.classList.remove('disabled');
            refreshCountElement.textContent = refreshCount;
            refreshBtn.title = `${refreshCount} refreshes remaining`;
        }
    }

    // Function to check and reset refresh count
    function checkAndResetRefreshCount() {
        if (lastRefreshTime && (Date.now() - lastRefreshTime) >= REFRESH_RESET_TIME) {
            refreshCount = REFRESH_LIMIT;
            lastRefreshTime = Date.now();
            updateRefreshButtonState();
        }
    }

    // Function to fetch real-time exchange rate
    function fetchRealTimeRate() {
        if (refreshCount <= 0) {
            return;
        }

        const rateElement = document.getElementById('realTimeRate');
        const lastUpdatedElement = document.getElementById('lastUpdated');
        const timeZoneElement = document.getElementById('timeZone');
        const rateStatusElement = document.getElementById('rateStatus');
        
        rateElement.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Loading...';
        rateStatusElement.textContent = '';
        
        // Check cache first
        const cachedData = localStorage.getItem('exchangeRateData');
        const cacheTime = localStorage.getItem('exchangeRateTime');
        const now = Date.now();
        
        // Use cache if it's less than 5 minutes old
        if (cachedData && cacheTime && (now - parseInt(cacheTime)) < 300000) {
            const data = JSON.parse(cachedData);
            updateRateDisplay(data);
            return;
        }
        
        // Using ExchangeRate-API
        fetch('https://open.er-api.com/v6/latest/USD')
        .then(response => response.json())
        .then(data => {
            if (data && data.rates && data.rates.ZMW) {
                const formattedData = {
                    convert_result: {
                        rate: data.rates.ZMW
                    },
                    time_update: {
                        time_utc: data.time_last_update_utc,
                        time_zone: 'UTC'
                    }
                };

                // Cache the response
                localStorage.setItem('exchangeRateData', JSON.stringify(formattedData));
                localStorage.setItem('exchangeRateTime', now.toString());

                updateRateDisplay(formattedData);
                
                // Update refresh count
                refreshCount--;
                lastRefreshTime = Date.now();
                updateRefreshButtonState();
            } else {
                rateElement.textContent = 'Error fetching rate';
                rateStatusElement.textContent = 'Failed to fetch rate';
            }
        })
        .catch(error => {
            console.error('Error:', error);
            rateElement.textContent = 'Error fetching rate';
            rateStatusElement.textContent = 'Network error';
            
            // If we have cached data, use it even if expired
            if (cachedData) {
                const data = JSON.parse(cachedData);
                updateRateDisplay(data);
                rateStatusElement.textContent = 'Using cached data';
            }
        });
    }

    function updateRateDisplay(data) {
        const rateElement = document.getElementById('realTimeRate');
        const lastUpdatedElement = document.getElementById('lastUpdated');
        const timeZoneElement = document.getElementById('timeZone');
        const rateStatusElement = document.getElementById('rateStatus');

        const rate = data.convert_result.rate;
        const updateTime = new Date(data.time_update.time_utc);

        rateElement.textContent = rate.toFixed(4);
        lastUpdatedElement.textContent = `Last updated: ${updateTime.toLocaleString()}`;
        timeZoneElement.textContent = `Time Zone: ${data.time_update.time_zone}`;
        rateStatusElement.textContent = 'Market reference';
    }

    // Fetch rate when modal opens
    $('#currencyModal').on('show.bs.modal', function () {
        checkAndResetRefreshCount();
        fetchRealTimeRate();
    });

    @if ($canViewFcpRates && (session('show_fcp_exchange_rates') || (old('from_exchange_dialog') && $errors->any())))
    $(function () {
        $('#fcp-rates-tab').tab('show');
        $('#currencyModal').modal('show');
    });
    @elseif (old('exchange_rate') !== null && $errors->has('exchange_rate'))
    $(function () { $('#currencyModal').modal('show'); });
    @endif

    // Check refresh count every minute
    setInterval(checkAndResetRefreshCount, 60000);

    // Existing delete button event listener
    document.getElementById('deleteItemBtn')?.addEventListener('click', function () {
        const deleteUrl = "{{ route('currency-reset') }}";

        fetch(deleteUrl, {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': document.querySelector('#currencyRatesForm [name="_token"]').value, 'Accept': 'application/json' },
        })
        .then(response => {
            if (!response.ok) throw new Error('The parcel rate could not be reset.');
            window.location.reload();
        })
        .catch(error => {
            console.error('Error:', error);
        });
    });

    // --- Rates module: server-side sync (POST /admin/rates/refresh) ---
    (function () {
        var statusEl = document.getElementById('autoSyncStatus');
        var syncBtn = document.getElementById('serverSyncBtn');

        // Load last auto-sync info from the Rates module.
        fetch('{{ route("rates.status") }}', { headers: { 'Accept': 'application/json' } })
            .then(function (res) { return res.json(); })
            .then(function (data) {
                if (data.last_sync_at) {
                    var when = new Date(data.last_sync_at + 'Z');
                    statusEl.textContent = 'Auto-synced via ' + (data.last_sync_source || 'feed') + ' on ' + when.toLocaleString();
                } else {
                    statusEl.textContent = 'Auto-sync: no sync yet';
                }
            })
            .catch(function () {
                statusEl.textContent = '';
            });

        if (syncBtn) {
            syncBtn.addEventListener('click', function () {
                syncBtn.disabled = true;
                syncBtn.innerHTML = '<i class="fas fa-spinner fa-spin mr-1"></i>Syncing…';
                fetch('{{ route("rates.refresh") }}', {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': window._csrf_token,
                        'Accept': 'application/json'
                    }
                })
                .then(function (res) { return res.json(); })
                .then(function (data) {
                    if (data.success) {
                        document.getElementById('exchangeRate').value = data.parcel_rate ?? '';
                        statusEl.textContent = 'Synced from ' + data.source + ' — ' + data.updated + ' rate(s) updated.';
                        fetchRealTimeRate(); // also refresh the live preview
                    } else {
                        statusEl.textContent = 'Sync failed: ' + (data.message || 'unknown error');
                        statusEl.className = 'text-danger d-block';
                    }
                })
                .catch(function () {
                    statusEl.textContent = 'Network error during sync.';
                    statusEl.className = 'text-danger d-block';
                })
                .finally(function () {
                    syncBtn.disabled = false;
                    syncBtn.innerHTML = '<i class="fas fa-cloud-download-alt mr-1"></i>Sync Now';
                });
            });
        }
    })();
</script>

<style>
.currency-pair {
    background: #f8f9fc;
    padding: 0.5rem 1rem;
    border-radius: 0.35rem;
    border: 1px solid #e3e6f0;
}
#realTimeRate {
    color: #4e73df;
    font-weight: 600;
}
.rate-info {
    font-size: 0.8rem;
}
#rateStatus {
    font-size: 0.7rem;
    padding: 0.2rem 0.5rem;
    border-radius: 0.25rem;
    background-color: #e3e6f0;
}
#refreshRateBtn.disabled {
    cursor: not-allowed;
    opacity: 0.6;
}
</style>
