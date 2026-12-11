# Mail server (optional)

Your own mailboxes at `NAME@your-domain`, with a webmail, next to the imageboard. It is a
separate Compose project: the site runs the same with or without it.

| Direction | Path |
|---|---|
| Incoming | Cloudflare Email Routing -> Worker (`worker.js`) -> tunnel -> `ingest` -> Maildir |
| Outgoing | webmail or mail program -> Dovecot -> an SMTP relay (Resend, Postmark, SES, ...) |
| Reading | webmail at `https://mail.your-domain/`, or IMAP on your own network |

No inbound mail port is opened, so it works on a home connection that blocks port 25. The
price is that Cloudflare receives your mail and the relay sends it.

## Set up

You need Docker, a domain on Cloudflare, the site's Cloudflare Tunnel and an account with a mail relay.

1. In the relay, verify your domain (it gives you the SPF and DKIM records to add) and create
   an SMTP key. Add a DMARC record too.
2. Start the site first (`docker compose up -d` in the repository root); it creates the
   network the tunnel and the mail server share.
3. `cd mail && cp .env.example .env`, then edit it.
4. In Cloudflare Zero Trust, add two public hostnames to the tunnel:
   `mail.your-domain` -> `http://mail-web:80` and `mail-in.your-domain` -> `http://mail-ingest:8080`.
5. Create a Cloudflare Worker from `worker.js`. Give it the variable
   `INGEST_URL = https://mail-in.your-domain/ingest` and the **secret** `INGEST_SECRET`
   (make one with `openssl rand -hex 32`).
6. In Cloudflare Email Routing, send your addresses (or the catch-all) to that Worker.
7. Run `./setup.sh`. It asks for the relay login and the same `INGEST_SECRET`, starts
   everything and prints the admin account's one-time password.
8. Log in at `https://mail.your-domain/`, set your password, turn on two-factor login under
   Settings -> Security, then add people under Settings -> Users.
9. Optional: set `VICHAN_WEBMAIL_URL=https://mail.your-domain/` in the site's `.env` to
   link it on the staff dashboard.

## Mail programs (admin only)

IMAP port 993 and SMTP port 465 listen on `MAIL_LAN_IP`. Import `ca.crt` (written by
`setup.sh`) into the program. The certificate is for `mail.your-domain` and that address;
re-run `./make-cert.sh` and import it again if either changes. Only the admin account may log
in this way: everyone else uses the webmail, which enforces who they send as.

**Never port-forward 993 or 465.** Dovecot has no two-factor login of its own.

## Running it

| Task | Command |
|---|---|
| Accounts, when the webmail is unreachable | `./users.sh list \| add NAME \| reset NAME \| unlock NAME` |
| Change the relay login or Worker secret | `./setup.sh` |
| Logs | `docker logs mail_dovecot`, `docker logs mail_ingest`, `docker logs mail_webmail` |
| Nightly backup (cron; 14 days, same disk) | `./maintain.sh backup` |
| Weekly security updates (cron) | `./maintain.sh update` |
| Restore | `docker compose exec -T dovecot tar -C /var -xzf - < backups/FILE` |

Copy the backups somewhere else as well.

## Tests

```bash
cd ingest && python3 -m unittest          # the receiver
./e2e.sh                                  # the whole stack with throwaway data
docker compose exec webmail php /opt/imgboard/test.php   # accounts and two-factor
```

`e2e.sh` uses the same private subnet as a running install, so stop that first
(`docker compose down`).
