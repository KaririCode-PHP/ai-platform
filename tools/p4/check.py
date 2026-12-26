"""Loopback only. Run with a trusted Service Client checkout and a PHP CLI."""
from http.server import BaseHTTPRequestHandler, HTTPServer
from pathlib import Path
import json
import subprocess
import sys
from threading import Thread

DELTA = 'data: {"id":"call","delta":"São"}\n\n'
REPORT = 'data: {"id":"call","usage":{"input":3,"output":0}}\n\n'
DONE = 'data: [DONE]\n\n'
HTTP_FAILURES = {"unauthorized": 401, "remote_limit": 429, "unavailable": 503}
LOCAL = {"local_limit", "local_open"}
CASES = {
    "local_limit": ("", "local_limit"),
    "local_open": ("", "local_open"),
    "remote_limit": ("", "remote_limit"),
    "unauthorized": ("", "unauthorized"),
    "normal": (DELTA + REPORT + DONE, "complete"),
    "missing": (DELTA + DONE, "complete"),
    "truncated": (DELTA + REPORT, "interrupted"),
    "duplicate": (REPORT * 2 + DONE, "invalid"),
    "foreign": (REPORT.replace("call", "other") + DONE, "invalid"),
    "after_report": (REPORT + DELTA + DONE, "invalid"),
    "byte_limit": (DELTA.replace("São", "x" * 260) + DONE, "invalid"),
    "late": (DONE + REPORT, "invalid"),
    "bad_count": (REPORT.replace(":3", ':"3"') + DONE, "invalid"),
    "duplicate_key": (REPORT.replace('"input":3', '"input":3,"input":4') + DONE, "invalid"),
    "event_limit": (DELTA * 4 + DONE, "invalid"),
    "raw_limit": (":" + "x" * 512 + "\n\n" + DONE, "raw_limit"),
    "unavailable": ("", "unavailable"),
    "wrong_media": (REPORT + DONE, "transport_error"),
}


class Fixture(BaseHTTPRequestHandler):
    def do_POST(self):
        # Only record marker checks, never request headers or credentials.
        markers_ok = (self.headers.get_all("X-Probe-Request") == ["explicit"]
                      and self.headers.get("traceparent", "").startswith("00-") and "X-Probe-Unary" not in self.headers)
        self.server.requests.append((markers_ok, self.path, self.headers.get_content_type(),
                                     json.loads(self.rfile.read(int(self.headers["Content-Length"])))))
        self.send_response(HTTP_FAILURES.get(name, 200))
        self.send_header("Content-Type", "text/plain" if name == "wrong_media" else "text/event-stream")
        self.end_headers()
        self.wfile.write(body.encode())


php, checkout = sys.argv[1:]
for name, (body, outcome) in CASES.items():
    with HTTPServer(("127.0.0.1", 0), Fixture) as server:
        server.requests = []
        thread = Thread(target=server.serve_forever, args=(0.01,))
        thread.start()
        try:
            result = subprocess.run([php, Path(__file__).with_name("probe.php"), checkout,
                                     str(server.server_port), name], timeout=8, check=True,
                                    stdout=subprocess.PIPE)
        finally:
            server.shutdown()
            thread.join()
        expected = [outcome, 3, 0] if name == "normal" else [outcome, None, None]
        requests = [] if name in LOCAL else [(True, "/stream", "application/json", {"stream": True})]
        if name in HTTP_FAILURES or name in {"wrong_media", "raw_limit", "local_open"}:
            expected.append("failed")
        elif outcome == "invalid" or name == "local_limit":
            expected.append("cancelled")
        else:
            expected.append("completed")
        if server.requests != requests or json.loads(result.stdout) != expected:
            raise AssertionError((name, server.requests, result.stdout))
        print("PASS", name)
