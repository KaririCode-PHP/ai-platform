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


def chunk(delta=None, reason=None, usage=None):
    choices = [] if usage else [{"index": 0, "delta": delta or {}, "finish_reason": reason}]
    value = {"object": "chat.completion.chunk", "id": "chat-1", "model": "test-small",
             "choices": choices, "usage": usage}
    return "data: " + json.dumps(value, ensure_ascii=False) + "\n\n"


TEXT = chunk({"role": "assistant", "audio": None, "refusal": None, "content": "São "}) + chunk({"content": "Luís"})
STOP = chunk(reason="stop")
COUNTS = chunk(usage={"prompt_tokens": 2, "completion_tokens": 3, "total_tokens": 5})
CHAT = {
    "chat_normal": (TEXT + STOP + COUNTS + DONE, "completed", "São Luís", 2, 3),
    "chat_local": (TEXT + STOP + DONE, "completed", "São Luís", None, None),
    "chat_missing": (TEXT + STOP + DONE, "completed", "São Luís", None, None),
    "chat_partial": (TEXT + STOP + chunk(usage={"completion_tokens": 3}) + DONE, "completed", "São Luís", None, None),
    "chat_length": (TEXT + chunk(reason="length") + COUNTS + DONE, "incomplete", "", 2, 3),
    "chat_disconnect": (TEXT + STOP + COUNTS, "incomplete", "", 2, 3),
    "chat_filter": (TEXT + chunk(reason="content_filter") + DONE, "refused", "", None, None),
    "chat_refusal": (chunk({"refusal": "blocked"}) + STOP + DONE, "refused", "", None, None),
}
CASES.update({key: (value[0], "complete") for key, value in CHAT.items()})
CASES.update({
    "chat_no_finish": (TEXT + DONE, "invalid"),
    "chat_late": (TEXT + STOP + DONE + COUNTS, "invalid"),
    "chat_duplicate": (TEXT + STOP + COUNTS * 2 + DONE, "invalid"),
    "chat_early": (TEXT + COUNTS + STOP + DONE, "invalid"),
    "chat_other_id": (TEXT + STOP.replace("chat-1", "chat-2") + DONE, "invalid"),
    "chat_other_model": (TEXT + STOP.replace("test-small", "changed") + DONE, "invalid"),
    "chat_tool": (chunk({"tool_calls": [{}]}) + STOP + DONE, "invalid"),
    "chat_audio": (TEXT + chunk({"audio": {"id": "audio"}}) + STOP + COUNTS + DONE, "invalid"),
    "chat_malformed_refusal": (TEXT + chunk({"refusal": False}) + STOP + COUNTS + DONE, "invalid"),
    "chat_unknown": (TEXT + chunk(reason="other") + DONE, "invalid"),
    "chat_index": (TEXT + STOP.replace('"index": 0', '"index": 1') + DONE, "invalid"),
    "chat_error": ('data: {"error":{"message":"bad"}}\n\n', "invalid"),
    "chat_total": (TEXT + STOP + COUNTS.replace('"total_tokens": 5', '"total_tokens": 6') + DONE, "invalid"),
    "chat_negative": (TEXT + STOP + chunk(usage={"total_tokens": -1}) + DONE, "invalid"),
    "chat_bad_count": (TEXT + STOP + COUNTS.replace('"prompt_tokens": 2', '"prompt_tokens": true') + DONE, "invalid"),
    "chat_bad_json": ('data: {"id":"x","id":"y"}\n\n', "invalid"),
})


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
        if name.startswith("chat_"):
            payload = {"model": "test-small", "messages": [{"role": "user", "content": "Olá"}], "stream": True}
            if name != "chat_local":
                payload["stream_options"] = {"include_usage": True}
            requests = [(True, "/v1/chat/completions", "application/json", payload)]
            if name in CHAT:
                _, result_type, text, inputs, outputs = CHAT[name]
                expected = ["complete", inputs, outputs, "completed", result_type, text]
            else:
                expected.extend([None, None])
        if server.requests != requests or json.loads(result.stdout) != expected:
            raise AssertionError((name, server.requests, result.stdout))
        print("PASS", name)
