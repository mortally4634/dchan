FROM nginx:1.30.9-alpine-slim

COPY . /code
RUN adduser --system www-data \
  && adduser www-data www-data

CMD [ "sh", "-c", "mkdir -p /var/www/html/inc; sh /code/docker/nginx/guard.sh & exec nginx -g 'daemon off;'" ]
EXPOSE 80
