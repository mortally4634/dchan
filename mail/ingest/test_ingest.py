import http.client
import pathlib
import tempfile
import threading
import unittest

import ingest

SECRET = "s" * 40


class IngestTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.root = pathlib.Path(self.tmp.name)
        self.maildir = self.root / "users" / "root" / "Maildir"
        self.users = self.root / "accounts"
        self.users.write_text("root@example.com:hash::::::\n")
        self.server = ingest.make_server(("127.0.0.1", 0), SECRET, self.root, lambda: ingest.read_accounts(self.users), max_bytes=1000)
        threading.Thread(target=self.server.serve_forever, daemon=True).start()

    def tearDown(self):
        self.server.shutdown()
        self.server.server_close()
        self.tmp.cleanup()

    def post(self, body=b"Subject: hi\r\n\r\nhello\r\n", secret=SECRET, to="root@example.com", sender="a@example.com", path="/ingest"):
        conn = http.client.HTTPConnection(*self.server.server_address, timeout=5)
        try:
            conn.request("POST", path, body=body, headers={
                "Authorization": f"Bearer {secret}", "X-Mail-From": sender, "X-Mail-To": to})
            return conn.getresponse().status
        finally:
            conn.close()

    def delivered(self):
        return [p.read_bytes() for p in (self.maildir / "new").glob("*")]

    def test_delivers_message_with_envelope_headers(self):
        self.assertEqual(self.post(), 200)
        [mail] = self.delivered()
        self.assertEqual(mail, b"Return-Path: <a@example.com>\r\nDelivered-To: root@example.com\r\nSubject: hi\r\n\r\nhello\r\n")
        self.assertEqual(list((self.maildir / "tmp").glob("*")), [])

    def test_wrong_secret_is_refused(self):
        self.assertEqual(self.post(secret="x" * 40), 401)
        self.assertEqual(self.delivered(), [])

    def test_unknown_recipient_is_refused(self):
        self.assertEqual(self.post(to="admin@example.com"), 404)
        self.assertEqual(self.delivered(), [])

    def test_recipient_is_case_insensitive(self):
        self.assertEqual(self.post(to="Root@Example.Com"), 200)

    def test_oversized_and_empty_messages_are_refused(self):
        self.assertEqual(self.post(body=b"x" * 1001), 413)
        self.assertEqual(self.post(body=b""), 400)
        self.assertEqual(self.delivered(), [])

    def test_new_account_receives_without_a_restart(self):
        self.assertEqual(self.post(to="bob@example.com"), 404)
        self.users.write_text("root@example.com:h\nbob@example.com:h\n")
        self.assertEqual(self.post(to="bob@example.com"), 200)
        self.assertEqual(len(list((self.root / "users" / "bob" / "Maildir" / "new").glob("*"))), 1)

    def test_other_paths_are_refused(self):
        self.assertEqual(self.post(path="/"), 404)

    def test_sender_cannot_inject_headers(self):
        handler_value = ingest.header_safe("a@example.com>\r\nBcc: <x@example.com")
        self.assertNotIn("\r", handler_value)
        self.assertNotIn("\n", handler_value)

    def test_short_secret_is_rejected_at_startup(self):
        with self.assertRaises(ValueError):
            ingest.make_server(("127.0.0.1", 0), "short", self.root, set)


if __name__ == "__main__":
    unittest.main()
