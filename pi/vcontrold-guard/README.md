# vcontrold read-only guard (for the Raspberry Pi)

vcontrold has no login, and its text protocol does more than `get` commands:

- `raw` sends bytes straight to the heating,
- `reload` and `debug` change the daemon,
- every `set...` command of the device definition writes to the controller.

Anyone who can reach the vcontrold port can use all of them, whatever the Symcon module does. This guard puts the safety on the Pi itself.

## How it works

- vcontrold listens on `127.0.0.1:3003` only, and its `vito.xml` has no `set...` commands at all.
- `vcontrold-guard.py` listens on the old port (3002) and forwards nothing but `get<Name>` and `quit`. Forwarded lines are rebuilt from the checked text, never passed on as received. Every other line gets `ERR: command not allowed (read only)` and is written to the journal.
- Commands are handled one at a time per connection, so replies keep their order.

The Symcon module, `vclient` and other readers keep using port 3002 and notice nothing.

## Install (Raspberry Pi OS or Debian with systemd and python3)

1. Keep a copy of the original: `sudo cp -a /etc/vcontrold/vito.xml /etc/vcontrold/vito.xml.orig`
2. Remove the set commands: `python3 strip-set-commands.py /etc/vcontrold/vito.xml vito.stripped.xml`, then `sudo install -m 644 vito.stripped.xml /etc/vcontrold/vito.xml`. The script checks that nothing but the `set...` commands was removed.
3. In `/etc/vcontrold/vcontrold.xml` set `<listen>127.0.0.1</listen>` and `<port>3003</port>` (inside `<net>`), then `sudo systemctl restart vcontrold`. Start takes about 30 s on a Pi 1. Check: `vclient -h 127.0.0.1:3003 -c getTempA`.
4. `sudo install -m 755 vcontrold-guard.py /usr/local/sbin/vcontrold-guard`, `sudo install -m 644 vcontrold-guard.service /etc/systemd/system/`, then `sudo systemctl daemon-reload` and `sudo systemctl enable --now vcontrold-guard`.
5. Check `ss -ltn`: 3003 on 127.0.0.1 only, 3002 on all addresses. Keep a firewall rule that lets only the Symcon host reach 3002.

## Writing later

Nothing can write today. If writing is added, the allowed set commands (with value ranges, for example room setpoints 15 to 25 degrees C) go into this guard first, and only those commands are added back to `vito.xml`. A wrong value is rejected here, before anything reaches the controller.
