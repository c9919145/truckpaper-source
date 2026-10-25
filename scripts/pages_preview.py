#!/usr/bin/env python3
"""Preview a GitHub Pages build locally, including its 404 behaviour.

GitHub Pages serves a project site from /<repo>/ and answers any path it does
not recognise with the repository's 404.html — status 404, body whatever that
file contains. That is how this single-page app gets deep links with no rewrite
rules, and it is invisible to a plain `python3 -m http.server`, which serves its
own error page instead. Without this you cannot check the behaviour that makes
the deployment work.

    scripts/pages_preview.py /path/to/build /truckpaper 8044
    node scripts/smoke.js http://localhost:8044/truckpaper

Pass an empty base for a custom domain served from the root:

    scripts/pages_preview.py /path/to/build "" 8044
    node scripts/smoke.js http://localhost:8044

The directory given must contain index.html, 404.html and the assets — that is,
the output of scripts/build_pages.py with the base path as its sub-directory
name, or a checkout of the published repository.
"""

import sys
from functools import partial
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path


class PagesHandler(SimpleHTTPRequestHandler):
    """Serve ROOT/<base>/ and fall back to its 404.html with status 404."""

    base = "/truckpaper"

    def do_GET(self):
        path = self.path.split("?", 1)[0]
        # A custom domain serves the same bundle from the domain root, so there
        # is no sub-path to strip: leave normal file handling to the base class
        # and let send_error() supply 404.html for unknown paths.
        if self.base == "/":
            super().do_GET()
            return
        if path in (self.base, self.base + "/"):
            self.path = "/index.html"
        elif path.startswith(self.base + "/"):
            rel = path[len(self.base):]
            candidate = Path(self.directory) / rel.lstrip("/")
            if not candidate.exists() or candidate.is_dir():
                self.send_error(404)
                return
            # Drop the sub-path; ROOT is the site itself, not its parent.
            self.path = rel
        else:
            self.send_error(404)
            return
        super().do_GET()

    def send_error(self, code, message=None, explain=None):
        page = Path(self.directory) / "404.html"
        if code == 404 and page.exists():
            body = page.read_bytes()
            self.send_response(404)
            self.send_header("Content-Type", "text/html; charset=utf-8")
            self.send_header("Content-Length", str(len(body)))
            self.end_headers()
            self.wfile.write(body)
            return
        super().send_error(code, message, explain)

    def log_message(self, fmt, *args):
        pass


def main():
    if len(sys.argv) != 4:
        print(__doc__.strip().splitlines()[0])
        print("usage: pages_preview.py ROOT BASE PORT", file=sys.stderr)
        return 2
    root, base, port = Path(sys.argv[1]).resolve(), sys.argv[2], int(sys.argv[3])
    if not (root / "index.html").exists():
        print(f"error: {root} has no index.html — run scripts/build_pages.py first",
              file=sys.stderr)
        return 1
    PagesHandler.base = "/" + base.strip("/")
    handler = partial(PagesHandler, directory=str(root))
    print(f"serving {root} on http://localhost:{port}{PagesHandler.base}")
    ThreadingHTTPServer(("127.0.0.1", port), handler).serve_forever()
    return 0


if __name__ == "__main__":
    sys.exit(main())
