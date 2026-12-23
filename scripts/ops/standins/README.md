# Stand-ins for a monitoring test

These files let a box prove the Machines and network page with no real Zabbix and no real UniFi controller
(work rows W-0724, W-0738 and W-0739, operator order of 2026-12-23).

- `compose.yml`: a real Zabbix 7.0 server with one test machine and a small test disk, and the stand-in controller.
  The Zabbix database is held in memory. No port is opened on the box.
- `unifi_controller.py`: the stand-in controller. It answers with the paths and field names of the official document
  of the UniFi Network API 10.1.68. It holds 1 gateway, 1 switch, 3 access points and 6 clients. All of them are made up.
- `zabbix_setup.py`: makes the test machine, its trigger at 90 percent and one day of WAN readings.
- `standins.sh`: starts, changes, stops and removes them.

Copy the folder to the box, outside the repository, because the made-up keys are written beside the files.
Then run `sh standins.sh up`, wait until Zabbix answers, and run `python3 zabbix_setup.py setup` and `python3 zabbix_setup.py wan`.
In the app the addresses are `http://zp-zabbix:8080` and `https://zp-unifi:8443`. The keys are in `secret/zabbix_key` and
`secret/unifi_key`. Remove everything at the end with `sh standins.sh down`, and remove both connections in the app.
