limit_conn_zone $server_name zone=nwc_rt_host:256k;
limit_conn_zone $binary_remote_addr zone=nwc_rt_ip:512k;
limit_req_zone $binary_remote_addr zone=nwc_rt_opens:512k rate=5r/s;
