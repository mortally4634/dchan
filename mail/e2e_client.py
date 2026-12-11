"""Drives the webmail the way a browser would. Run by e2e.sh."""
import base64, hashlib, hmac, html, http.client, imaplib, json, os, re, ssl, struct, time, urllib.parse, urllib.request

failures = 0


def check(what, ok):
    global failures
    print(("ok   " if ok else "FAIL ") + what)
    failures += 0 if ok else 1


def totp(secret, step=None):
    step = int(time.time()) // 30 if step is None else step
    h = hmac.new(base64.b32decode(secret), struct.pack(">Q", step), hashlib.sha1).digest()
    o = h[19] & 15
    return f"{(struct.unpack('>I', h[o:o + 4])[0] & 0x7fffffff) % 1000000:06d}"


class Browser:
    def __init__(self, ip):
        self.ip, self.cookies, self.token = ip, {}, ""

    def request(self, path, data=None, headers=None):
        conn = http.client.HTTPConnection("mail-web", 80, timeout=40)
        h = {"Host": "mail.example.com", "CF-Connecting-IP": self.ip, **(headers or {})}
        if self.cookies:
            h["Cookie"] = "; ".join(f"{k}={v}" for k, v in self.cookies.items())
        body = None
        if data is not None:
            body = urllib.parse.urlencode(data)
            h["Content-Type"] = "application/x-www-form-urlencoded"
        conn.request("POST" if data is not None else "GET", path, body, h)
        r = conn.getresponse()
        text = r.read().decode(errors="replace")
        for k, v in r.getheaders():
            if k.lower() == "set-cookie":
                name, value = v.split(";")[0].split("=", 1)
                if value in ("-del-", ""):
                    self.cookies.pop(name, None)
                else:
                    self.cookies[name] = value
        found = re.search(r'"request_token":"([^"]+)"', text) or re.search(r'name="_token" value="([^"]+)"', text)
        if found:
            self.token = found[1]
        return r.status, r.getheader("Location") or "", text

    def login(self, user, password, code=""):
        self.cookies = {}
        self.request("/?_task=login")
        status, location, text = self.request("/?_task=login", {
            "_token": self.token, "_task": "login", "_action": "login", "_user": user, "_pass": password, "_totp": code})
        if status == 302:
            self.request("/" + location.lstrip("./"))
        self.last_status, self.last_location = status, location
        return status == 302

    def page(self, action, **data):
        path = f"/?_task=settings&_action={action}"
        if not data:
            return self.request(path)[2]
        return self.request(path, {"_token": self.token, **data})[2]


def one_time(text):
    return re.search(r"<code[^>]*>([a-z2-9]{5}(?:-[a-z2-9]{5}){3})</code>", text)[1]


def enable_2fa(b, password):
    b.page("plugin.imgboard-security")
    check("two-factor setup needs the password", "secret=" not in b.page("plugin.imgboard-security", _do="2fa-start", _current="wrong-password-123"))
    b.page("plugin.imgboard-security")
    text = b.page("plugin.imgboard-security", _do="2fa-start", _current=password)
    secret = re.search(r"secret=([A-Z2-7]{32})", text)[1]
    check("two-factor turns on", "Two-factor login is on" in b.page("plugin.imgboard-security", _do="2fa-confirm", _code=totp(secret)))
    return secret


used_step = 0


def fresh_code(secret):
    """A code newer than any used so far, since each works only once."""
    global used_step
    while int(time.time()) // 30 + 1 <= used_step:
        time.sleep(1)
    used_step = int(time.time()) // 30 + 1
    return totp(secret, used_step)


root_pw = os.environ["PW"]
admin = Browser("198.51.100.1")

status, _, text = admin.request("/?_task=login")
check("login page loads with a two-factor field", status == 200 and 'name="_totp"' in text)
check("wrong password refused", not admin.login("root", "wrong-password-123"))
check("unknown account refused", not admin.login("nobody", root_pw))
check("admin logs in", admin.login("root", root_pw))
check("users page needs two-factor first", "Turn on <b>two-factor" in admin.page("plugin.imgboard-users"))
secret = enable_2fa(admin, root_pw)
admin.page("plugin.imgboard-security")
check("a working secret cannot be replaced", "already on" in admin.page("plugin.imgboard-security", _do="2fa-start", _current=root_pw))
check("password alone no longer works", not Browser("198.51.100.2").login("root", root_pw))
# the confirmation used the current code, so log in with the next one
code = fresh_code(secret)
check("password and code work", admin.login("root", root_pw, code))
check("the same code does not work twice", not Browser("198.51.100.7").login("root", root_pw, code))

admin.page("plugin.imgboard-users")
bob_pw = one_time(admin.page("plugin.imgboard-users", _do="create", _user="bob"))
check("admin creates an account", bool(bob_pw))
check("bad names are refused", "Use letters" in admin.page("plugin.imgboard-users", _do="create", _user="../etc"))
status, _, _ = admin.request("/?_task=settings&_action=plugin.imgboard-users", {"_token": "forged", "_do": "create", "_user": "eve"})
check("admin signs in again", admin.login("root", root_pw, fresh_code(secret)))
page = admin.page("plugin.imgboard-users")
check("forged request created nothing", "Add a user" in page and "eve@example.com" not in page)

bob = Browser("198.51.100.3")
check("new user logs in with the one-time password", bob.login("bob", bob_pw))
check("and is sent to choose a password", "imgboard-security" in bob.last_location)
status, location, _ = bob.request("/?_task=mail")
check("mail is closed until then", status == 302 and "imgboard-security" in location)
bob.page("plugin.imgboard-security")
new_pw = "bob-chosen-passphrase"
check("user sets own password", "Password changed" in bob.page(
    "plugin.imgboard-security", _do="password", _current=bob_pw, _new=new_pw, _again=new_pw))
check("mail opens", bob.request("/?_task=mail")[0] == 200)
check("user cannot manage accounts", "Only the admin" in bob.page("plugin.imgboard-users"))
bob.page("plugin.imgboard-users", _do="create", _user="eve")
check("even by posting directly", not Browser("198.51.100.4").login("eve", "x" * 20))

for user in ("bob", "root"):
    req = urllib.request.Request("http://mail-ingest:8080/ingest",
        f"From: a@example.com\r\nSubject: hello-{user}\r\n\r\nhi\r\n".encode(),
        {"Authorization": "Bearer " + os.environ["SECRET"], "X-Mail-From": "a@example.com",
         "X-Mail-To": f"{user}@example.com"})
    urllib.request.urlopen(req)
_, _, listing = bob.request("/?_task=mail&_action=list&_mbox=INBOX&_remote=1",
                            headers={"X-Roundcube-Request": bob.token, "X-Requested-With": "XMLHttpRequest"})
check("user sees own mail", "hello-bob" in listing)
check("and not the admin's", "hello-root" not in listing)


def send(b, sender=None):
    status, location, text = b.request("/?_task=mail&_action=compose")
    if status == 302:
        status, _, text = b.request("/" + location.lstrip("./"))
    compose_id = re.search(r'"compose_id":"([^"]+)"', text)[1]
    identity = re.search(r'<option value="(\d+)"[^>]*>[^<]*bob@', text) or re.search(r'name="_from"[^>]*value="(\d+)"', text)
    return b.request("/?_task=mail&_action=send&_unlock=x&_framed=1", {
        "_token": b.token, "_task": "mail", "_action": "send", "_id": compose_id,
        "_from": sender or identity[1], "_to": "someone@example.com", "_subject": "s", "_message": "m"})[2]


check("sending as someone else is refused", "only send as your own address" in send(bob, "root@example.com"))
own = send(bob)
check("sending as yourself reaches the relay", "only send as your own" not in own and "relay" in own.lower())

for _ in range(5):
    Browser("203.0.113.9").login("bob", "guess-guess-guess")
check("five wrong guesses lock that address out", not Browser("203.0.113.9").login("bob", new_pw))
check("but not the user elsewhere", Browser("198.51.100.5").login("bob", new_pw))
admin.page("plugin.imgboard-users")
check("admin sees the lock", "LOCKED" in admin.page("plugin.imgboard-users"))
admin.page("plugin.imgboard-users", _do="unlock", _user="bob@example.com")
check("admin unlocks", Browser("203.0.113.9").login("bob", new_pw))

admin.page("plugin.imgboard-users", _do="block", _user="bob@example.com")
check("blocking signs the user out", bob.request("/?_task=mail")[0] != 200)
check("and keeps them out", not Browser("198.51.100.6").login("bob", new_pw))
admin.page("plugin.imgboard-users", _do="unblock", _user="bob@example.com")
check("unblocking lets them back", Browser("198.51.100.6").login("bob", new_pw))

codes = [Browser("203.0.113.50").request("/?_task=login", {"_user": "x"})[0] for _ in range(20)]
check("the front proxy throttles floods", 429 in codes)
codes = [Browser("203.0.113.51").request("/", {"_task": "login", "_user": "x"})[0] for _ in range(20)]
check("also when the task is only in the body", 429 in codes)
codes = [Browser("203.0.113.52").request("/?_task=mail&_task=login", {"_user": "x"})[0] for _ in range(20)]
check("or given twice", 429 in codes)

raise SystemExit(f"{failures} FAILED" if failures else 0)
