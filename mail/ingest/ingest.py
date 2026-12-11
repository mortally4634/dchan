"""Takes mail from the Cloudflare Email Worker and writes it into the Maildir.

Anything but a 200 makes the Worker fail with a temporary error, so the sender retries.
"""
import hmac
import os
import pathlib
import socket
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

MAX_BYTES = 30 * 1024 * 1024  # Cloudflare stops at 25 MiB


def header_safe(value):
    return "".join(c for c in value if c.isprintable() and c not in "<>")[:320]


def deliver(maildir, data):
    for name in ("tmp", "new", "cur"):
        (maildir / name).mkdir(mode=0o700, parents=True, exist_ok=True)
    unique = f"{int(time.time())}.R{os.urandom(8).hex()}.{socket.gethostname()}"
    tmp, new = maildir / "tmp" / unique, maildir / "new" / unique
    try:
        with open(tmp, "xb") as f:
            os.chmod(tmp, 0o600)
            f.write(data)
            f.flush()
            os.fsync(f.fileno())
        os.rename(tmp, new)
    finally:
        tmp.unlink(missing_ok=True)
    if os.name == "posix":
        fd = os.open(new.parent, os.O_RDONLY)
        try:
            os.fsync(fd)
        finally:
            os.close(fd)


def read_accounts(path):
    """The addresses in the Dovecot passwd-file, read each time so new accounts work at once."""
    try:
        with open(path) as f:
            return {line.split(":", 1)[0] for line in f if ":" in line}
    except FileNotFoundError:
        return set()


def make_server(address, secret, root, accounts, max_bytes=MAX_BYTES):
    if len(secret) < 32:
        raise ValueError("ingest secret must be at least 32 characters")
    expected = f"Bearer {secret}".encode()

    class Handler(BaseHTTPRequestHandler):
        timeout = 60

        def do_POST(self):
            if self.path != "/ingest":
                return self.reply(404)
            if not hmac.compare_digest(self.headers.get("Authorization", "").encode(), expected):
                return self.reply(401)
            recipient = header_safe(self.headers.get("X-Mail-To", "")).lower()
            if recipient not in accounts():
                return self.reply(404)
            length = self.headers.get("Content-Length", "")
            if not length.isdigit() or int(length) == 0:
                return self.reply(400)
            if int(length) > max_bytes:
                return self.reply(413)
            body = self.rfile.read(int(length))
            if len(body) != int(length):
                return self.reply(400)
            sender = header_safe(self.headers.get("X-Mail-From", ""))
            envelope = f"Return-Path: <{sender}>\r\nDelivered-To: {recipient}\r\n".encode()
            try:
                deliver(root / "users" / recipient.split("@")[0] / "Maildir", envelope + body)
            except OSError as e:
                self.log_error("delivery failed: %s", e)
                return self.reply(500)
            self.reply(200)

        def reply(self, status):
            self.send_response(status)
            self.send_header("Content-Length", "0")
            self.send_header("Connection", "close")
            self.end_headers()

    return ThreadingHTTPServer(address, Handler)


if __name__ == "__main__":
    os.umask(0o077)
    make_server(
        ("0.0.0.0", 8080),
        pathlib.Path("/run/ingest_secret").read_text().strip(),
        pathlib.Path("/var/mail/vhosts"),
        lambda: read_accounts("/var/lib/accounts/users"),
    ).serve_forever()
