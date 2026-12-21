#!/usr/bin/env python3
"""Read-only guard in front of vcontrold.

vcontrold has no login and no allow list, and its text protocol also offers commands
that talk to the heating directly ("raw") or change the daemon ("reload", "debug").
This guard listens where vcontrold used to listen and forwards nothing but

    get<Name>   read a value that is defined in the vcontrold configuration
    quit        end the connection

Every other line is answered with an error and never reaches vcontrold. Forwarded
lines are rebuilt from the checked text (never the original bytes), so differences in
how the two sides split lines cannot smuggle a command through.

vcontrold itself has to listen on the loopback address only (see the README).
Python 3 standard library only.
"""

import argparse
import re
import socket
import sys
import threading

PROMPT = b"vctrld>"
ALLOWED = re.compile(rb"(get[A-Za-z0-9_]{1,60}|quit)")
DENIED_REPLY = b"ERR: command not allowed (read only)\n" + PROMPT
MAX_LINE = 80            # a longer line without newline closes the connection
MAX_REPLY = 65536
BACKEND_TIMEOUT = 90.0   # a failing command can take about 30 s inside vcontrold
IDLE_TIMEOUT = 300.0
MAX_CONNECTIONS = 16


def log(message):
    print(message, file=sys.stderr, flush=True)


def read_until_prompt(sock):
    data = b""
    sock.settimeout(BACKEND_TIMEOUT)
    while not data.endswith(PROMPT):
        chunk = sock.recv(4096)
        if not chunk:
            raise ConnectionError("vcontrold closed the connection")
        data += chunk
        if len(data) > MAX_REPLY:
            raise ConnectionError("reply too long")
    return data


def relay_until_closed(backend, client):
    backend.settimeout(5.0)
    try:
        while True:
            chunk = backend.recv(4096)
            if not chunk:
                return
            client.sendall(chunk)
    except OSError:
        return


def handle(client, peer, backend_address):
    backend = None
    try:
        backend = socket.create_connection(backend_address, timeout=5.0)
        client.sendall(read_until_prompt(backend))
        buffer = b""
        while True:
            client.settimeout(IDLE_TIMEOUT)
            while b"\n" not in buffer:
                if len(buffer) > MAX_LINE:
                    log("closing %s: line too long" % peer)
                    return
                chunk = client.recv(1024)
                if not chunk:
                    return
                buffer += chunk
            line, buffer = buffer.split(b"\n", 1)
            if line.endswith(b"\r"):
                line = line[:-1]
            if ALLOWED.fullmatch(line) is None:
                log("denied from %s: %r" % (peer, line[:60]))
                client.sendall(DENIED_REPLY)
                continue
            backend.sendall(line + b"\n")
            if line == b"quit":
                relay_until_closed(backend, client)
                return
            client.sendall(read_until_prompt(backend))
    except (OSError, ConnectionError) as error:
        log("connection from %s ended: %s" % (peer, error))
    finally:
        for sock in (backend, client):
            if sock is not None:
                try:
                    sock.close()
                except OSError:
                    pass


def parse_address(text):
    host, _, port = text.rpartition(":")
    return host, int(port)


def main():
    parser = argparse.ArgumentParser(description="Read-only guard in front of vcontrold")
    parser.add_argument("--listen", default="0.0.0.0:3002")
    parser.add_argument("--backend", default="127.0.0.1:3003")
    args = parser.parse_args()
    listen = parse_address(args.listen)
    backend = parse_address(args.backend)

    server = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    server.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
    server.bind(listen)
    server.listen(16)
    slots = threading.BoundedSemaphore(MAX_CONNECTIONS)
    log("guard listening on %s:%d, vcontrold at %s:%d" % (listen + backend))

    while True:
        client, peer = server.accept()
        if not slots.acquire(blocking=False):
            client.close()
            continue

        def run(client=client, peer="%s:%d" % peer):
            try:
                handle(client, peer, backend)
            finally:
                slots.release()

        threading.Thread(target=run, daemon=True).start()


if __name__ == "__main__":
    main()
