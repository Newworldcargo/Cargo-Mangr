"""Loopback-only probe. Use disposable keys and an isolated Docker project."""
import argparse
import asyncio
import http.client
import json
import os
import subprocess
import time
from contextlib import AsyncExitStack
from pathlib import Path

from websockets.asyncio.client import connect

parser = argparse.ArgumentParser()
parser.add_argument("--clients", type=int, default=100, choices=range(1, 1001), metavar="1..1000")
args = parser.parse_args()
root = Path(__file__).resolve().parents[3]
config = Path(os.environ["NWC_GATEWAY_DIR"]) / "gateway.json"
gateway = json.loads(config.read_text())
if gateway["client"]["allowed_origins"] != ["https://test.example"]:
    parser.error("Use a disposable test.example deployment")
tickets = json.loads(subprocess.check_output(["php", "-r", r"""
require 'vendor/autoload.php';
$c = json_decode(file_get_contents($argv[1]), true)['client']['token'];
for ($i = 0; $i < $argv[2]; $i++) {
    $id = 'probe.'.bin2hex(random_bytes(24));
    $result[$id] = Firebase\JWT\JWT::encode(['sub'=>$id, 'channels'=>[$id],
        'iss'=>$c['issuer'], 'aud'=>$c['audience'], 'exp'=>time()+120], $c['hmac_secret_key'], 'HS256');
}
echo json_encode($result);
""", str(config), str(args.clients)], cwd=root))


def publish():
    channels = list(tickets)
    for start in range(0, len(channels), 100):
        batch = channels[start:start+100]
        api = http.client.HTTPConnection("127.0.0.1", 28901, timeout=5)
        api.request("POST", "/api/broadcast", json.dumps({"channels": batch, "data": {"type": "refresh"}}),
                    {"X-API-Key": gateway["http_api"]["key"], "Content-Type": "application/json"})
        replies = json.loads(api.getresponse().read())["result"]["responses"]
        api.close()
        if len(replies) != len(batch) or any("error" in item for item in replies):
            raise RuntimeError("Broadcast rejected")


async def probe():
    async with AsyncExitStack() as stack:
        limit = asyncio.Semaphore(25)

        async def open_socket(channel, token):
            async with limit:
                ws = await stack.enter_async_context(connect(
                    "ws://127.0.0.1:28900/connection/websocket", proxy=None, close_timeout=1))
                await ws.send(json.dumps({"id": 1, "connect": {"token": token}}))
                ack = json.loads(await ws.recv())["connect"]
                if channel not in ack["subs"]:
                    raise RuntimeError("Missing subscription")
                return channel, ws

        async def receive(channel, ws):
            while True:
                message = json.loads(await ws.recv())
                if not message:
                    await ws.send("{}")
                    continue
                push = message["push"]
                if push["channel"] != channel or push["pub"]["data"] != {"type": "refresh"}:
                    raise RuntimeError("Unexpected message")
                return time.monotonic()

        start = time.monotonic()
        clients = await asyncio.gather(*(open_socket(*item) for item in tickets.items()))
        sent = time.monotonic()
        await asyncio.to_thread(publish)
        end = sorted(await asyncio.gather(*(receive(*pair) for pair in clients)))
        print(f"PASS {len(end)} deliveries, connect {sent-start:.3f}s, "
              f"broadcast to last read {(end[-1]-sent)*1000:.1f}ms")
        await asyncio.gather(*(ws.close() for _, ws in clients))


asyncio.run(asyncio.wait_for(probe(), 90))
