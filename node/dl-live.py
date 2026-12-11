#!/usr/bin/env python3
"""Live progress of running downloads on the download node.

nginx (node/nginx-speedtest.conf) sends two syslog events per signed
download to the unix socket /run/dlnode/events.sock:

    start <d> <ip> <port> <msec> <range header>   (mirror subrequest, when the request starts)
    end   <d> <ip> <port> <msec> <status> <bytes>   (access log, when the request ends)

Every second this matches the running ones to the kernel's per-connection
counters (`ss -ti`: bytes_acked = bytes the client confirmed receiving) and
writes /run/dlnode/live.json, which node/agent.php serves to the main server
(api/live). Each download has its own TCP connection (no HTTP/2, no
keep-alive on /f/), so the counters of a connection belong to exactly one
download.

Runs as systemd service dlnode-live (node/dlnode-live.service).
"""

import json
import os
import re
import select
import socket
import subprocess
import time

RUN_DIR = "/run/dlnode"
SOCK = os.path.join(RUN_DIR, "events.sock")
OUT = os.path.join(RUN_DIR, "live.json")
PORT = 81
TICK = 1.0
# A started download that never shows up as a connection, or a connection
# that vanished without an "end" event, is dropped after this many seconds.
GRACE = 15.0

EVENT = re.compile(r"(?:^|:\s)(start|end) (\d+) (\S+) (\d+) ([\d.]+)(?: (.*))?$")
RANGE_START = re.compile(r"bytes=(\d+)-")


def addr_key(ip: str, port: str) -> str:
    ip = ip.strip("[]")
    if ip.startswith("::ffff:"):
        ip = ip[7:]
    return f"{ip}:{port}"


def snapshot() -> dict:
    """{ "ip:port": bytes_acked } for established connections on the download port."""
    out = subprocess.run(
        ["ss", "-tinHO", "state", "established", f"( sport = :{PORT} )"],
        capture_output=True, text=True, timeout=5,
    ).stdout
    conns = {}
    for line in out.splitlines():
        parts = line.split()
        if len(parts) < 4:
            continue
        peer = parts[3]
        ip, _, port = peer.rpartition(":")
        m = re.search(r"\bbytes_acked:(\d+)", line)
        conns[addr_key(ip, port)] = int(m.group(1)) if m else 0
    return conns


def write_json(transfers: list) -> None:
    tmp = OUT + ".tmp"
    with open(tmp, "w") as f:
        json.dump({"updated": time.time(), "transfers": transfers}, f)
    os.chmod(tmp, 0o644)
    os.replace(tmp, OUT)


def main() -> None:
    os.makedirs(RUN_DIR, mode=0o755, exist_ok=True)
    if os.path.exists(SOCK):
        os.unlink(SOCK)
    sock = socket.socket(socket.AF_UNIX, socket.SOCK_DGRAM)
    sock.bind(SOCK)
    os.chmod(SOCK, 0o666)  # nginx workers (user nginx) write to it

    active = {}  # "ip:port" -> transfer state
    next_tick = time.monotonic()

    while True:
        timeout = max(0.0, next_tick - time.monotonic())
        ready, _, _ = select.select([sock], [], [], timeout)
        if ready:
            raw = sock.recv(8192).decode("utf-8", "replace").strip()
            m = EVENT.search(raw)
            if m:
                kind, d, ip, port, msec, rest = m.groups()
                key = addr_key(ip, port)
                if kind == "start":
                    rm = RANGE_START.search(rest or "")
                    active[key] = {
                        "d": int(d), "ip": ip, "started": float(msec),
                        "range_start": int(rm.group(1)) if rm else 0,
                        "bytes": 0, "rate": 0.0, "base": None,
                        "last": None, "seen": time.monotonic(),
                    }
                elif kind == "end":
                    active.pop(key, None)
            continue

        next_tick = time.monotonic() + TICK
        try:
            conns = snapshot()
        except Exception:  # ss failed once: keep the previous numbers
            conns = None

        now = time.monotonic()
        for key, t in list(active.items()):
            if conns is not None and key in conns:
                acked = conns[key]
                if t["base"] is None:
                    t["base"] = 0  # fresh connection per download: count from 0
                total = max(0, acked - t["base"])
                if t["last"] is not None:
                    inst = (total - t["last"][0]) / max(1e-3, now - t["last"][1])
                    t["rate"] = inst if t["rate"] == 0 else 0.5 * t["rate"] + 0.5 * inst
                t["last"] = (total, now)
                t["bytes"] = total
                t["seen"] = now
            elif now - t["seen"] > GRACE:
                del active[key]

        write_json([
            {"d": t["d"], "ip": t["ip"], "started": t["started"],
             "range_start": t["range_start"], "bytes": t["bytes"], "rate": round(t["rate"])}
            for t in active.values()
        ])


if __name__ == "__main__":
    main()
