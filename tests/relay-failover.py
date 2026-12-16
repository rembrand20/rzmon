#!/usr/bin/env python3
"""Relay naar de Standby (RzSense 1.431.0, agent 1.134.0): pas na een tijd zonder Active, terug zodra de Standby 503 zegt,
en de reden van een weigering gaat door naar de agent. Twee nep-RzSense-servers; de relay belt met curl."""
import os, sys, tempfile, threading, importlib.util
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
d = tempfile.mkdtemp(prefix="relay-"); os.environ["RELAY_DIR"] = d; os.environ["RELAY_STANDBY_AFTER"] = "1"
spec = importlib.util.spec_from_file_location("relay", os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "relay", "relay.py"))
r = importlib.util.module_from_spec(spec); spec.loader.exec_module(r)
state = {"a": 503, "b": 200}
def mk(name):
    class H(BaseHTTPRequestHandler):
        def log_message(self, *a): pass
        def do_POST(self):
            self.rfile.read(int(self.headers.get("Content-Length", 0)))
            c = state[name]; self.send_response(c)
            if c == 403: self.send_header("X-RzSense-Reason", "ip-lock\x01"); self.send_header("X-RzSense-Node", "standby")
            b = name.encode(); self.send_header("Content-Length", str(len(b))); self.end_headers(); self.wfile.write(b)
    s = ThreadingHTTPServer(("127.0.0.1", 0), H); threading.Thread(target=s.serve_forever, daemon=True).start(); return s.server_port
pa, pb = mk("a"), mk("b")
open(os.path.join(d, "upstream"), "w").write(f"http://127.0.0.1:{pa} -\nhttp://127.0.0.1:{pb} - standby\n")
class F: headers = {}
from urllib.parse import urlsplit
u = urlsplit("/api.php?action=report")
fw = lambda: r.Handler.forward(F(), "POST", u, b"x", "10.0.0.5")
import time
c = fw(); print("1 active 503, standby nog niet:", c[0], c[2]); assert c[0] == 503 and c[2] == b"a"
time.sleep(1.1)
c = fw(); print("2 na 1s naar standby:", c[0], c[2]); assert c[0] == 200 and c[2] == b"b"
state["a"] = 200
c = fw(); print("3 standby preferred:", c[0], c[2]); assert c[2] == b"b"
state["b"] = 503
c = fw(); print("4 standby 503 -> active:", c[0], c[2]); assert c[0] == 200 and c[2] == b"a"
state["b"] = 403; state["a"] = 503; r.node["down_since"] = 1.0
c = fw(); print("5 403 met reden:", c[0], c[4]); assert c[0] == 403 and ("X-RzSense-Reason", "ip-lock") in c[4]
print("pins:", r.pins_of("ca:ab12;sha256//AAA;sha256//BBB"), r.pins_of("-"))
import shutil; shutil.rmtree(d, ignore_errors=True)
print("OK")
