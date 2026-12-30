"""Model live-location demand. No network calls. See docs/mobile-architecture.md."""
import argparse
import math


def estimate(operators, viewers, interval, cpu_ms, http_ms, cores, workers):
    sockets = operators * (1 + viewers)
    writes = operators / interval if viewers else 0
    renews = operators / 30 if not viewers else 0
    watches = operators * viewers / 25
    snapshots = viewers * writes
    tickets = sockets / 300
    http = writes + snapshots + renews + watches + tickets
    # Agent update and native customer snapshot counts from the isolated fixture.
    sql_subset = 10 * writes + 18 * snapshots
    return dict(sockets=sockets, updates=writes, snapshots=snapshots, watches=watches,
                renewals=renews, tickets=tickets, http=http, sql_subset=sql_subset,
                cpu_pct=100 * http * cpu_ms / (cores * 1000),
                pool_pct=100 * http * http_ms / (workers * 1000))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--operators', type=int, nargs='+', default=[1, 10, 50, 75, 100, 1000])
    parser.add_argument('--viewers', type=int, default=1)
    parser.add_argument('--interval', type=float, default=15)
    parser.add_argument('--cpu-ms', type=float, default=20)
    parser.add_argument('--http-ms', type=float, default=100)
    parser.add_argument('--cores', type=float, default=1)
    parser.add_argument('--workers', type=int, default=5)
    args = parser.parse_args()
    if min(args.operators) < 1 or not 0 <= args.viewers <= 12 or not 5 <= args.interval <= 30:
        parser.error('Choose positive operator counts, 0 to 12 viewers, and a 5 to 30 second interval')
    if not all(math.isfinite(x) and x > 0 for x in (args.cores, args.workers, args.cpu_ms, args.http_ms)):
        parser.error('Service costs, cores and workers must be finite and positive')
    print('Illustrative steady-state demand only. Distinct connections and no coalescing.')
    print('Assumed CPU ms/request', args.cpu_ms, 'worker ms/request', args.http_ms)
    for n in args.operators:
        row = estimate(n, args.viewers, args.interval, args.cpu_ms, args.http_ms, args.cores, args.workers)
        print(n, 'operators', ' '.join(f'{k}={v:.2f}' for k, v in row.items()))


if __name__ == '__main__':
    main()
