#!/usr/bin/env python3
"""Bounded, loopback-only search benchmark; see docs/Benchmark.md."""
import argparse
import concurrent.futures
import csv
import http.client
import ipaddress
import json
import math
import socket
import time
import urllib.parse


def percentile(values, p):
    return sorted(values)[max(0, math.ceil(len(values) * p) - 1)] if values else None


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--base-url', required=True)
    parser.add_argument('--cases', required=True)
    parser.add_argument('--output', required=True, help='Output filename prefix')
    parser.add_argument('--stages', default='1,4,8')
    parser.add_argument('--requests', type=int, default=50, help='Requests per stage')
    parser.add_argument('--warmup', type=int, default=5)
    parser.add_argument('--timeout', type=float, default=10)
    args = parser.parse_args()
    u = urllib.parse.urlsplit(args.base_url)
    if u.scheme != 'http' or not u.hostname or u.username or u.password or u.query or u.fragment:
        parser.error('base URL must be an HTTP loopback URL without credentials, query or fragment')
    try:
        addresses = socket.getaddrinfo(u.hostname, u.port or 80, type=socket.SOCK_STREAM)
        if not addresses or any(not ipaddress.ip_address(a[4][0]).is_loopback for a in addresses):
            raise ValueError()
        stages = [int(x) for x in args.stages.split(',')]
        if not stages or any(x < 1 or x > 64 for x in stages) or not 1 <= args.requests <= 100000 or not 0 <= args.warmup <= 1000 or not 0 < args.timeout <= 60:
            raise ValueError()
        with open(args.cases, encoding='utf-8') as f:
            cases = json.load(f)
        if not isinstance(cases, list) or not cases:
            raise ValueError()
        for case in cases:
            if case['kind'] not in ('suggest', 'graphql', 'products') or not isinstance(case['query'], str) or not isinstance(case.get('checks', []), list):
                raise ValueError()
    except (ValueError, KeyError, TypeError, OSError) as exc:
        parser.error('Invalid configuration: ' + str(exc))
    # Connect to the validated numeric address, avoiding DNS rebinding and proxies.
    address = addresses[0][4][0]
    base_path = u.path.rstrip('/')

    def request(case):
        start = time.perf_counter()
        status = None
        try:
            conn = http.client.HTTPConnection(address, u.port or 80, timeout=args.timeout)
            headers = {'Host': u.netloc, 'Accept': 'application/json'}
            if case['kind'] == 'suggest':
                path = base_path + '/kksearch/suggest/index?' + urllib.parse.urlencode({'q': case['query']})
                conn.request('GET', path, headers=headers)
            else:
                path = base_path + '/graphql'
                if case['kind'] == 'graphql':
                    query = 'query($q:String!){kramkitSearch(query:$q){query total products{sku name}}}'
                else:
                    query = 'query($q:String!){products(search:$q){total_count items{sku name}}}'
                headers['Content-Type'] = 'application/json'
                conn.request('POST', path, json.dumps({'query': query, 'variables': {'q': case['query']}}), headers)
            response = conn.getresponse()
            status = response.status
            body = response.read(2_000_001)
            conn.close()
            if status != 200 or len(body) > 2_000_000:
                return (time.perf_counter() - start, 'http' if status != 200 else 'error', status)
            data = json.loads(body)
            if not isinstance(data, dict) or data.get('errors'):
                raise ValueError('invalid response')
            for check in case.get('checks', []):
                value = data
                for part in check['path']:
                    value = value[part]
                if value != check['equals']:
                    return (time.perf_counter() - start, 'incorrect', status)
            return (time.perf_counter() - start, 'success', status)
        except (OSError, ValueError, KeyError, IndexError, TypeError, http.client.HTTPException):
            return (time.perf_counter() - start, 'error', status)

    for i in range(args.warmup):
        request(cases[i % len(cases)])
    rows = []
    for concurrency in stages:
        start = time.perf_counter()
        with concurrent.futures.ThreadPoolExecutor(max_workers=concurrency) as pool:
            results = list(pool.map(request, (cases[i % len(cases)] for i in range(args.requests))))
        elapsed = time.perf_counter() - start
        timings = [r[0] * 1000 for r in results]
        row = {'concurrency': concurrency, 'requests': len(results), 'successes': sum(r[1] == 'success' for r in results), 'http_errors': sum(r[1] == 'http' for r in results), 'errors': sum(r[1] == 'error' for r in results), 'incorrect': sum(r[1] == 'incorrect' for r in results), 'http_statuses': {str(s): sum(r[2] == s for r in results) for s in sorted({r[2] for r in results if r[2] is not None})}, 'elapsed_seconds': elapsed, 'throughput_per_second': len(results) / elapsed, 'p50_ms': percentile(timings, .5), 'p90_ms': percentile(timings, .9), 'p95_ms': percentile(timings, .95), 'p99_ms': percentile(timings, .99), 'max_ms': max(timings)}
        rows.append(row)
    with open(args.output + '.json', 'w', encoding='utf-8') as f:
        json.dump(rows, f, indent=2)
    with open(args.output + '.csv', 'w', encoding='utf-8', newline='') as f:
        writer = csv.DictWriter(f, fieldnames=rows[0].keys())
        writer.writeheader()
        writer.writerows({**row, 'http_statuses': json.dumps(row['http_statuses'])} for row in rows)
    print(json.dumps(rows, indent=2))
    if any(row['successes'] != row['requests'] for row in rows):
        raise SystemExit(1)


if __name__ == '__main__':
    main()
