#!/usr/bin/env python3
"""TruckPaper-style listing site - local server with SPA fallback.

Serves static files exactly like `python3 -m http.server`, but any request
that does not match a real file/suffix falls back to index.html so client-side
routes work on direct access and refresh:

  http://localhost:8080/
  http://localhost:8080/trucks
  http://localhost:8080/trucks/peterbilt
  http://localhost:8080/trucks/peterbilt/579
  http://localhost:8080/listing/260172923
  http://localhost:8080/search?q=freightliner

Usage:
  python3 server.py [port]
"""
import os
import sys
import json
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
from functools import partial

ROOT = os.path.dirname(os.path.abspath(__file__))


class SPAHandler(SimpleHTTPRequestHandler):
    def __init__(self, *args, **kwargs):
        super().__init__(*args, directory=ROOT, **kwargs)

    def send_head(self):
        path = self.translate_path(self.path.split("?", 1)[0])
        if os.path.isdir(path):
            path = os.path.join(path, "index.html")
        if os.path.isfile(path) and "." in os.path.basename(path):
            return super().send_head()
        return self.send_head_with_rewrite();

    def send_head_with_rewrite(self):
        self.path = "/"
        return super().send_head()

    def do_POST(self):
        """This Python server only serves the static site. Real /api/auth/*
        calls need PHP + MariaDB, which the Apache stack under XAMPP provides
        at http://localhost/. Answer POSTs here with a 501 JSON error pointing
        there so the client's auth seam behaves honestly."""
        body = {"error": "The authentication service is not configured on this server yet. Use the Apache stack at http://localhost/ for sign-in."}
        payload = json.dumps(body).encode("utf-8")
        self.send_response(501)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(payload)))
        self.end_headers()
        self.wfile.write(payload)

    def end_headers(self):
        self.send_header("Cache-Control", "no-store")
        super().end_headers()


def main():
    port = int(sys.argv[1]) if len(sys.argv) > 1 else 8080
    handler = partial(SPAHandler)
    httpd = ThreadingHTTPServer(("", port), handler)
    print(f"Serving TruckPaper replica at http://localhost:{port}/")
    print(f"  Direct clean URLs (e.g. /trucks/peterbilt, /listing/260172923, /search?q=...) are supported.")
    try:
        httpd.serve_forever()
    except KeyboardInterrupt:
        print("\nStopped.")


if __name__ == "__main__":
    main()