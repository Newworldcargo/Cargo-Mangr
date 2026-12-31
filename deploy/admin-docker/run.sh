#!/bin/sh
set -eu

app=/home/newworldcargo/web/admin.newworldcargo.com/public_html
uid=$(id -u newworldcargo)
gid=$(id -g newworldcargo)

exec docker run -d --name nwc-lms-admin --restart unless-stopped \
    --network host --user "$uid:$gid" --cap-drop ALL --security-opt no-new-privileges \
    --init --log-opt max-size=10m --log-opt max-file=3 \
    --mount "type=bind,src=$app,dst=$app" \
    --mount "type=bind,src=$app/deploy/admin-docker/php.ini,dst=/etc/php/8.3/apache2/conf.d/99-nwc-lms.ini,readonly" \
    --mount type=bind,src=/home/newworldcargo/web/admin.newworldcargo.com/private,dst=/home/newworldcargo/web/admin.newworldcargo.com/private \
    --mount type=bind,src=/home/newworldcargo/tmp,dst=/home/newworldcargo/tmp \
    nwc-lms-web:php83
