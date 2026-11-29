"""An isolated SMTP sink with optional STARTTLS. Emits one base64 record per DATA."""

import base64
from contextlib import ExitStack
import socketserver
import ssl
import sys


class Capture(socketserver.StreamRequestHandler):
    def reply(self, message):
        self.wfile.write(message + b"\r\n")

    def handle(self):
        protocol = "cleartext"
        with ExitStack() as sockets:
            self.reply(b"220 isolated SMTP capture")
            while line := self.rfile.readline():
                command = line.strip().partition(b" ")[0].upper()
                can_upgrade = tls is not None and protocol == "cleartext"
                if command in (b"EHLO", b"HELO"):
                    if can_upgrade and command == b"EHLO":
                        self.reply(b"250-capture\r\n250 STARTTLS")
                    else:
                        self.reply(b"250 capture")
                elif command == b"STARTTLS" and can_upgrade:
                    self.reply(b"220 Ready for TLS")
                    self.rfile.close()
                    self.wfile.close()
                    secured = sockets.enter_context(tls.wrap_socket(self.connection, server_side=True))
                    self.rfile = sockets.enter_context(secured.makefile("rb"))
                    self.wfile = sockets.enter_context(secured.makefile("wb", buffering=0))
                    protocol = secured.version()
                elif not self.accept_command(command, protocol):
                    return

    def accept_command(self, command, protocol):
        if command in (b"MAIL", b"RCPT", b"RSET", b"NOOP"):
            self.reply(b"250 OK")
        elif command == b"DATA":
            self.reply(b"354 End with a dot")
            contents = bytearray()
            while line := self.rfile.readline():
                if line == b".\r\n":
                    print(protocol, base64.b64encode(contents).decode(), flush=True)
                    self.reply(b"250 accepted")
                    return True
                contents.extend(line[1:] if line.startswith(b"..") else line)
            return False
        elif command == b"QUIT":
            self.reply(b"221 Bye")
            return False
        else:
            self.reply(b"500 Command unsupported")
        return True


tls = None
if len(sys.argv) == 3:
    tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    tls.load_cert_chain(sys.argv[1], sys.argv[2])

with socketserver.ThreadingTCPServer(("0.0.0.0", 2525), Capture) as server:
    server.serve_forever()
