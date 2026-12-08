function numbers(source, fields) {
    const result = {};
    fields.forEach(function (field) {
        const value = source && source[field];
        if (typeof value === 'number' && isFinite(value)) {
            result[field] = value;
        }
    });
    return result;
}

async function metrics(request) {
    try {
        const upstream = await ngx.fetch('http://127.0.0.1:8099/monitor/metrics');
        if (upstream.status !== 200) {
            throw new Error('Unexpected VSDC monitor status');
        }
        const data = await upstream.json();
        if (!data || !data.jvm || !data.invoices) {
            throw new Error('Unexpected VSDC monitor response');
        }

        const system = numbers(data.system, ['availableProcessors', 'systemLoadAverage']);
        ['uptimeFormatted', 'javaVersion'].forEach(function (field) {
            if (data.system && typeof data.system[field] === 'string') {
                system[field] = data.system[field];
            }
        });

        const linkStatus = data.circuitBreaker && data.circuitBreaker.status;
        const publicMetrics = {
            jvm: numbers(data.jvm, ['heapUsedMB', 'heapMaxMB', 'heapUsagePercent', 'gcCount', 'gcTimeMs']),
            threads: numbers(data.threads, ['total', 'daemon', 'peak', 'started']),
            system,
            circuitBreaker: {status: ['ONLINE', 'DEGRADED', 'OFFLINE'].includes(linkStatus) ? linkStatus : 'UNKNOWN'},
            debounce: numbers(data.debounce, ['successBuffered', 'failureBuffered', 'terminalBuffered', 'activeTenantsInBuffer']),
            invoices: numbers(data.invoices, ['totalLast7Days', 'totalPending', 'totalDelayed', 'totalStuck']),
        };
        request.headersOut['Content-Type'] = 'application/json';
        request.return(200, JSON.stringify(publicMetrics));
    } catch (error) {
        request.error('VSDC monitor metrics unavailable: ' + error.message);
        request.headersOut['Content-Type'] = 'application/json';
        request.return(502, '{"error":"VSDC metrics unavailable"}');
    }
}

export default {metrics};
