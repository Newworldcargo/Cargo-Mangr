    location = /connection/websocket {
        auth_basic off;
        if ($host != staging.newworldcargo.com) { return 404; }
        if ($request_method != GET) { return 405; }
        if ($args != "") { return 400; }
        limit_conn nwc_rt_host 150;
        limit_conn nwc_rt_ip 40;
        limit_req zone=nwc_rt_opens burst=25 nodelay;
        access_log off;
        proxy_http_version 1.1;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_set_header Host $host;
        proxy_set_header Authorization "";
        proxy_set_header Cookie "";
        proxy_set_header X-API-Key "";
        proxy_read_timeout 75s;
        proxy_send_timeout 75s;
        proxy_pass http://127.0.0.1:18900;
    }
