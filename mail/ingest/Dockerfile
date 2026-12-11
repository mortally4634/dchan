FROM python:3.13-alpine
RUN addgroup -g 5000 vmail && adduser -D -H -u 5000 -G vmail vmail \
 && install -d -o vmail -g vmail -m 700 /var/mail/vhosts \
 && install -d -o 33 -g 33 -m 755 /var/lib/accounts
COPY ingest.py /app/ingest.py
USER vmail
CMD ["python3", "-u", "/app/ingest.py"]
