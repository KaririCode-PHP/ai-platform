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


def anthropic_event(kind, **fields):
    return "event: " + kind + "\ndata: " + json.dumps({"type": kind, **fields}, ensure_ascii=False) + "\n\n"


def anthropic_start(usage=None, model="test-small"):
    message = {"id": "msg-fixture", "model": model, "type": "message", "role": "assistant",
               "content": [], "stop_reason": None, "stop_sequence": None}
    if usage is not None:
        message["usage"] = usage
    return anthropic_event("message_start", message=message)


def anthropic_delta(reason=None, usage=None):
    fields = {"delta": {"stop_reason": reason}}
    if usage is not None:
        fields["usage"] = usage
    return anthropic_event("message_delta", **fields)


ANT_START = anthropic_start({"input_tokens": 2, "output_tokens": 1, "cache_read_input_tokens": 0})
ANT_BLOCK = anthropic_event("content_block_start", index=0, content_block={"type": "text", "text": ""})
ANT_TEXT = (anthropic_event("content_block_delta", index=0, delta={"type": "text_delta", "text": "São "})
            + anthropic_event("ping")
            + anthropic_event("content_block_delta", index=0, delta={"type": "text_delta", "text": "Luís"}))
ANT_STOP = anthropic_event("content_block_stop", index=0)
ANT_PREFIX = ANT_START + ANT_BLOCK + ANT_TEXT + ANT_STOP
ANT_FINAL = anthropic_delta("end_turn", {"output_tokens": 3})
ANT_DONE = anthropic_event("message_stop")
ANTHROPIC = {
    "anthropic_normal": (ANT_PREFIX + anthropic_delta(usage={"output_tokens": 2}) + ANT_FINAL + ANT_DONE,
                          "completed", "São Luís", 2, 3),
    "anthropic_missing": (ANT_PREFIX + anthropic_delta("end_turn") + ANT_DONE,
                           "completed", "São Luís", None, None),
    "anthropic_partial": (anthropic_start() + ANT_BLOCK + ANT_TEXT + ANT_STOP + ANT_FINAL + ANT_DONE,
                           "completed", "São Luís", None, None),
    "anthropic_length": (ANT_PREFIX + anthropic_delta("max_tokens", {"output_tokens": 3}) + ANT_DONE,
                          "incomplete", "", 2, 3),
    "anthropic_refusal": (ANT_PREFIX + anthropic_delta("refusal", {"output_tokens": 3}) + ANT_DONE,
                           "refused", "", 2, 3),
    "anthropic_disconnect": (ANT_PREFIX + ANT_FINAL, "incomplete", "", None, None),
    "anthropic_overrun": (ANT_PREFIX + anthropic_delta("max_tokens", {"output_tokens": 40}) + ANT_DONE,
                            "incomplete", "", 2, 40),
}
CASES.update({key: (value[0], "complete") for key, value in ANTHROPIC.items()})
CASES.update({
    "anthropic_local_limit": ("", "local_limit"),
    "anthropic_local_open": ("", "local_open"),
    "anthropic_remote_limit": ("", "remote_limit"),
    "anthropic_unauthorized": ("", "unauthorized"),
    "anthropic_unavailable": ("", "unavailable"),
    "anthropic_wrong_media": (ANT_PREFIX + ANT_FINAL + ANT_DONE, "transport_error"),
    "anthropic_no_start": (ANT_BLOCK + ANT_TEXT + ANT_STOP + ANT_FINAL + ANT_DONE, "invalid"),
    "anthropic_wrong_model": (ANT_START.replace("test-small", "other") + ANT_DONE, "invalid"),
    "anthropic_named_type_mismatch": (ANT_START.replace("event: message_start", "event: content_block_start"), "invalid"),
    "anthropic_tool": (ANT_START + ANT_BLOCK.replace('"type": "text"', '"type": "tool_use"'), "invalid"),
    "anthropic_thinking": (ANT_START + ANT_BLOCK.replace('"type": "text"', '"type": "thinking"'), "invalid"),
    "anthropic_wrong_index": (ANT_START + ANT_BLOCK + ANT_TEXT.replace('"index": 0', '"index": 1'), "invalid"),
    "anthropic_no_stop_reason": (ANT_PREFIX + anthropic_delta() + ANT_DONE, "invalid"),
    "anthropic_decreasing_usage": (ANT_PREFIX + anthropic_delta(usage={"output_tokens": 5}) + ANT_FINAL + ANT_DONE,
                                    "invalid"),
    "anthropic_invalid_usage": (ANT_PREFIX + anthropic_delta("end_turn", {"output_tokens": "3"}) + ANT_DONE,
                                 "invalid"),
    "anthropic_cache_usage": (ANT_START.replace('"cache_read_input_tokens": 0', '"cache_read_input_tokens": 2')
                              + ANT_BLOCK + ANT_TEXT + ANT_STOP + ANT_FINAL + ANT_DONE, "invalid"),
    "anthropic_duplicate_stop": (ANT_PREFIX + ANT_FINAL + ANT_DONE + ANT_DONE, "invalid"),
    "anthropic_late_ping": (ANT_PREFIX + ANT_FINAL + ANT_DONE + anthropic_event("ping"), "invalid"),
    "anthropic_error": (ANT_START + anthropic_event("error", error={"type": "overloaded_error"}), "invalid"),
    "anthropic_duplicate_json": (ANT_START.replace('"id": "msg-fixture"', '"id": "msg-fixture", "id": "other"'),
                                  "invalid"),
    "anthropic_event_limit": (ANT_START + anthropic_event("ping") * 16, "invalid"),
    "anthropic_byte_limit": (ANT_START + ANT_BLOCK + anthropic_event("content_block_delta", index=0,
                              delta={"type": "text_delta", "text": "x" * 4200}), "invalid"),
    "anthropic_raw_limit": (":" + "x" * 8192 + "\n\n" + ANT_DONE, "raw_limit"),
})
HTTP_FAILURES.update({"anthropic_remote_limit": 429, "anthropic_unauthorized": 401, "anthropic_unavailable": 503})
LOCAL.update({"anthropic_local_limit", "anthropic_local_open"})


class Fixture(BaseHTTPRequestHandler):
    def do_POST(self):
        # Only record marker checks, never request headers or credentials.
        markers_ok = (self.headers.get_all("X-Probe-Request") == ["explicit"]
                      and self.headers.get("traceparent", "").startswith("00-") and "X-Probe-Unary" not in self.headers
                      and self.headers.get_all("anthropic-version") == (["2026-10-21"] if self.path == "/v1/messages" else None))
        self.server.requests.append((markers_ok, self.path, self.headers.get_content_type(),
                                     json.loads(self.rfile.read(int(self.headers["Content-Length"])))))
        self.send_response(HTTP_FAILURES.get(name, 200))
        self.send_header("Content-Type", "text/plain" if name in {"wrong_media", "anthropic_wrong_media"} else "text/event-stream")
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
        if name in HTTP_FAILURES or name in {"wrong_media", "raw_limit", "local_open", "anthropic_wrong_media",
                                      "anthropic_raw_limit", "anthropic_local_open"}:
            expected.append("failed")
        elif outcome == "invalid" or name in {"local_limit", "anthropic_local_limit"}:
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
        if name.startswith("anthropic_"):
            payload = {"model": "test-small", "max_tokens": 32,
                       "messages": [{"role": "user", "content": "Olá"}], "stream": True}
            requests = [] if name in LOCAL else [(True, "/v1/messages", "application/json", payload)]
            if name in ANTHROPIC:
                _, result_type, text, inputs, outputs = ANTHROPIC[name]
                expected = ["complete", inputs, outputs, "completed", result_type, text]
            else:
                expected.extend([None, None])
        if server.requests != requests or json.loads(result.stdout) != expected:
            raise AssertionError((name, server.requests, result.stdout))
        print("PASS", name)
