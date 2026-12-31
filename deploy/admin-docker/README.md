# LMS admin web container

The container runs Apache and PHP 8.3 on loopback port 18083. It mounts the
deployed LMS checkout, including its existing environment and storage. It uses
the host MariaDB connection, so deployment does not require database migration
or a data copy. The image build context is this directory.

Build from the LMS root with `docker build -t nwc-lms-web:php83 deploy/admin-docker`.
Start with `sh deploy/admin-docker/run.sh`. Verify the sign-in form on
`http://127.0.0.1:18083/en/admin/login` with the admin Host header and
`X-Forwarded-Proto: https` before updating the proxy.

Install `nginx-upstream.conf` under `/etc/nginx/conf.d/`. In the Hestia admin
HTTPS virtual host, use `proxy_pass $nwc_lms_admin_upstream;` in the main and
fallback proxy locations, and send `X-Forwarded-Proto: https` alongside the
existing proxy headers. The hostname map keeps the API alias on its existing
upstream. Run `nginx -t` before reloading. To roll back, change the admin entry
in the map to the existing HTTPS Apache upstream and reload Nginx.
