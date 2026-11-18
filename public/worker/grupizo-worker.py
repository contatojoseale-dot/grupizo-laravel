#!/usr/bin/env python3
"""Grupizo external outbound worker.

Performs HTTP and SMTP calls on behalf of a Grupizo installation so the main server's IP is
never revealed, and relays the WhatsApp connections of the numbers assigned to it. It opens no
ports: it asks the installation for work over HTTPS (/api/worker/claim) and keeps one outgoing
WebSocket for WhatsApp (/worker/tunnel). Standard library only (Python 3.8+).

    grupizo-worker.py pair https://grupizo.example.com PAIRING_CODE --config /etc/grupizo-worker/config.json
    grupizo-worker.py run --config /etc/grupizo-worker/config.json
"""
import argparse
import collections
import base64
import hashlib
import http.client
import ipaddress
import json
import os
import smtplib
import socket
import ssl
import struct
import sys
import threading
import time
import urllib.error
import urllib.request
from urllib.parse import urljoin, urlsplit

VERSION = 'grupizo-worker/1.2'
API_AGENT = 'Grupizo-Worker/1.2'
LATEST = [None]  # newest worker version announced by the installation
HTTP_AGENT = 'Grupizo-Automations/1.0'
REDIRECT_STATUSES = (301, 302, 303, 307, 308)


class Blocked(Exception):
    """Target refused by policy (private network, bad scheme...). Reported, never retried."""


def log(message):
    sys.stdout.write(time.strftime('[%Y-%m-%dT%H:%M:%SZ] ', time.gmtime()) + message + '\n')
    sys.stdout.flush()


# ---- talking to the installation -------------------------------------------------------

def api(base, path, body, token=None, timeout=40):
    data = json.dumps(body).encode()
    headers = {'Content-Type': 'application/json', 'Accept': 'application/json', 'User-Agent': API_AGENT}
    if token:
        headers['Authorization'] = 'Bearer ' + token
    request = urllib.request.Request(base.rstrip('/') + path, data=data, headers=headers, method='POST')
    try:
        with urllib.request.urlopen(request, timeout=timeout, context=ssl.create_default_context()) as response:
            LATEST[0] = response.headers.get('X-Grupizo-Worker-Latest') or LATEST[0]
            raw = response.read(4_000_000)
            return response.status, (json.loads(raw) if raw else {})
    except urllib.error.HTTPError as error:
        try:
            return error.code, json.loads(error.read(65536) or b'{}')
        except ValueError:
            return error.code, {}


def load_config(path):
    credentials = os.environ.get('CREDENTIALS_DIRECTORY')
    if path is None and credentials:
        path = os.path.join(credentials, 'config')
    with open(path, encoding='utf-8') as handle:
        config = json.load(handle)
    if not str(config.get('url', '')).startswith('https://') or not config.get('token'):
        raise SystemExit('Configuração inválida: url https:// e token são obrigatórios.')
    return config


def pair(url, code, config_path):
    if not url.startswith('https://'):
        raise SystemExit('Use o endereço https:// da instalação Grupizo.')
    status, body = api(url, '/api/worker/pair.php', {'code': code, 'version': VERSION}, timeout=30)
    if status != 200 or not body.get('token'):
        raise SystemExit('Pareamento recusado (HTTP %s). Gere um novo comando no painel: o código vale 15 minutos e só pode ser usado uma vez.' % status)
    directory = os.path.dirname(config_path)
    if directory:
        os.makedirs(directory, mode=0o700, exist_ok=True)
    descriptor = os.open(config_path, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    with os.fdopen(descriptor, 'w', encoding='utf-8') as handle:
        json.dump({'url': url.rstrip('/'), 'token': body['token']}, handle)
    log('Worker pareado com ' + url)


# ---- HTTP jobs -----------------------------------------------------------------------

NAT64_NETWORK = ipaddress.ip_network('64:ff9b::/96')


def is_safe_public_ip(raw_address):
    ip = ipaddress.ip_address(raw_address.split('%')[0])
    if isinstance(ip, ipaddress.IPv6Address):
        if ip in NAT64_NETWORK:
            return False
        unwrapped = ip.ipv4_mapped or ip.sixtofour or (ip.teredo[1] if ip.teredo else None)
        if unwrapped is not None:
            ip = unwrapped
    return ip.is_global and not ip.is_private and not ip.is_loopback and not ip.is_link_local \
        and not ip.is_multicast and not ip.is_reserved and str(ip) != '169.254.169.254'


def public_addresses(host, port):
    try:
        infos = socket.getaddrinfo(host, port, type=socket.SOCK_STREAM)
    except socket.gaierror:
        raise Blocked('Não foi possível resolver o endereço da API.')
    addresses = sorted({info[4][0] for info in infos})
    if not addresses:
        raise Blocked('Não foi possível resolver o endereço da API.')
    for address in addresses:
        if not is_safe_public_ip(address):
            raise Blocked('A requisição para rede local ou reservada foi bloqueada.')
    return addresses


def validate_target(url):
    if len(url) > 2048:
        raise Blocked('Informe uma URL HTTP ou HTTPS válida.')
    parts = urlsplit(url)
    scheme = parts.scheme.lower()
    host = (parts.hostname or '').rstrip('.').lower()
    try:
        port = parts.port or (443 if scheme == 'https' else 80)
    except ValueError:
        raise Blocked('Este destino HTTP não é permitido.')
    if scheme not in ('http', 'https') or not host or port not in (80, 443) or parts.username or parts.password \
            or host == 'localhost' or host.endswith('.local'):
        raise Blocked('Este destino HTTP não é permitido.')
    return scheme, host, port, public_addresses(host, port)


class PinnedHTTPConnection(http.client.HTTPConnection):
    """Connects to the address validated above, never re-resolving the name (no DNS rebinding)."""
    def __init__(self, host, port, address, timeout):
        super().__init__(host, port, timeout=timeout)
        self._address = address

    def connect(self):
        self.sock = socket.create_connection((self._address, self.port), self.timeout)


class PinnedHTTPSConnection(http.client.HTTPSConnection):
    def __init__(self, host, port, address, timeout):
        super().__init__(host, port, timeout=timeout, context=ssl.create_default_context())
        self._address = address

    def connect(self):
        raw = socket.create_connection((self._address, self.port), self.timeout)
        self.sock = self._context.wrap_socket(raw, server_hostname=self.host)


def http_job(payload):
    method = str(payload.get('method', 'GET')).upper()
    if method not in ('GET', 'POST', 'PUT', 'PATCH', 'DELETE'):
        return {'blocked': 'Método HTTP não permitido.'}
    url = str(payload.get('url', ''))
    headers = {str(k): str(v) for k, v in (payload.get('headers') or {}).items()}
    body = base64.b64decode(payload['body_b64']) if payload.get('body_b64') else None
    timeout = max(2, min(30, int(payload.get('timeout', 15))))
    limit = int(payload.get('max_response_bytes', 1_048_576))
    redirects_left = int(payload.get('max_redirects', 2))
    started = time.monotonic()
    while True:
        try:
            scheme, host, port, addresses = validate_target(url)
        except Blocked as error:
            return {'blocked': str(error)}
        connection_class = PinnedHTTPSConnection if scheme == 'https' else PinnedHTTPConnection
        connection = connection_class(host, port, addresses[0], timeout)
        parts = urlsplit(url)
        target = (parts.path or '/') + ('?' + parts.query if parts.query else '')
        try:
            connection.request(method, target, body=body if method != 'GET' else None,
                               headers=dict(headers, **{'User-Agent': HTTP_AGENT}))
            response = connection.getresponse()
            data = response.read(limit + 1)
        except (OSError, http.client.HTTPException, ssl.SSLError):
            raise RuntimeError('A API externa não respondeu dentro dos limites permitidos.')
        finally:
            connection.close()
        if len(data) > limit:
            raise RuntimeError('A resposta externa ultrapassou o limite permitido.')
        location = response.getheader('Location')
        if response.status in REDIRECT_STATUSES and location:
            if redirects_left <= 0:
                return {'blocked': 'A API excedeu o limite de redirecionamentos.'}
            redirects_left -= 1
            next_url = urljoin(url, location)
            next_parts = urlsplit(next_url)
            next_scheme = next_parts.scheme.lower()
            if scheme == 'https' and next_scheme == 'http':
                return {'blocked': 'Redirecionamento inseguro de HTTPS para HTTP bloqueado.'}
            next_host = (next_parts.hostname or '').rstrip('.').lower()
            next_port = next_parts.port or (443 if next_scheme == 'https' else 80)
            if (scheme, host, port) != (next_scheme, next_host, next_port):
                headers = {k: v for k, v in headers.items()
                           if k.lower() != 'authorization' and not any(s in k.lower() for s in ('token', 'key', 'secret'))}
            if response.status in (301, 302, 303) and method != 'GET':
                method, body = 'GET', None
            url = next_url
            continue
        return {
            'status': response.status,
            'content_type': (response.getheader('Content-Type') or '')[:120],
            'body_b64': base64.b64encode(data).decode(),
            'duration_ms': int((time.monotonic() - started) * 1000),
        }


# ---- SMTP jobs -----------------------------------------------------------------------

def smtp_connect(payload):
    host = str(payload['host']).strip().rstrip('.').lower()
    port = int(payload['port'])
    if not host or host == 'localhost' or host.endswith('.local') or port not in (25, 465, 587, 2525):
        raise RuntimeError('Servidor ou porta SMTP não permitidos.')
    try:
        addresses = public_addresses(host, port)
    except Blocked as error:
        raise RuntimeError(str(error))
    timeout = max(3, min(60, int(payload.get('timeout', 15))))
    context = ssl.create_default_context()
    raw = socket.create_connection((addresses[0], port), timeout=timeout)
    try:
        if payload.get('encryption') == 'ssl':
            client = smtplib.SMTP(timeout=timeout)
            client.sock = context.wrap_socket(raw, server_hostname=host)
            client.file = client.sock.makefile('rb')
            code, msg = client.getreply()
            if code != 220:
                raise smtplib.SMTPConnectError(code, msg)
            client.ehlo()
        else:
            client = smtplib.SMTP(timeout=timeout)
            client.sock = raw
            client.file = client.sock.makefile('rb')
            code, msg = client.getreply()
            if code != 220:
                raise smtplib.SMTPConnectError(code, msg)
            client.ehlo()
            if payload.get('encryption') == 'tls':
                client._host = host
                client.starttls(context=context)
                client.ehlo()
    except BaseException:
        try:
            raw.close()
        except OSError:
            pass
        raise
    if payload.get('username'):
        if not payload.get('password'):
            raise RuntimeError('A senha SMTP não está configurada.')
        try:
            client.login(str(payload['username']), str(payload['password']))
        except smtplib.SMTPAuthenticationError:
            raise RuntimeError('A autenticação SMTP foi recusada.')
    return client


def smtp_job(payload, test_only=False):
    try:
        client = smtp_connect(payload)
        try:
            if not test_only:
                message = base64.b64decode(payload['message_b64'])
                client.sendmail(str(payload['from']), [str(payload['to'])], message)
        finally:
            try:
                client.quit()
            except smtplib.SMTPException:
                pass
    except smtplib.SMTPResponseException as error:
        text = error.smtp_error.decode('utf-8', 'replace') if isinstance(error.smtp_error, bytes) else str(error.smtp_error)
        raise RuntimeError(('SMTP %s: %s' % (error.smtp_code, ' '.join(text.split())))[:360])
    except (OSError, smtplib.SMTPException):
        raise RuntimeError('Não foi possível conectar ao servidor SMTP.')
    return {'accepted': True}


# ---- WhatsApp tunnel -----------------------------------------------------------------
# The installation's WhatsApp connector relays the connections of the numbers assigned to this worker
# through one WebSocket that the worker opens (no open port here). TLS with WhatsApp is end-to-end
# between the connector and WhatsApp: this worker only relays encrypted bytes, to WhatsApp hosts only.

T_OPEN, T_OPENED, T_DATA, T_CLOSE, T_FAILED = 1, 2, 3, 4, 5
WHATSAPP_SUFFIXES = ('.whatsapp.net', '.whatsapp.com', '.fbcdn.net', '.facebook.com', '.fbsbx.com')
WHATSAPP_PORTS = (443, 5222)


def whatsapp_host_allowed(host, port):
    host = str(host).rstrip('.').lower()
    return port in WHATSAPP_PORTS and (host in ('whatsapp.net', 'whatsapp.com') or host.endswith(WHATSAPP_SUFFIXES))


class WebSocketClient:
    """Minimal RFC 6455 client (binary frames, ping/pong) over TLS, standard library only."""

    def __init__(self, url, token):
        parts = urlsplit(url)
        self.host = parts.hostname
        self.port = parts.port or 443
        self.path = '/worker/tunnel'
        self.token = token
        self.lock = threading.Lock()
        self.sock = None

    def connect(self):
        raw = socket.create_connection((self.host, self.port), timeout=20)
        self.sock = ssl.create_default_context().wrap_socket(raw, server_hostname=self.host)
        key = base64.b64encode(os.urandom(16)).decode()
        request = ('GET %s HTTP/1.1\r\nHost: %s\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n'
                   'Sec-WebSocket-Key: %s\r\nSec-WebSocket-Version: 13\r\nAuthorization: Bearer %s\r\n'
                   'User-Agent: %s\r\nX-Grupizo-Worker-Version: %s\r\n\r\n') % (
            self.path, self.host, key, self.token, API_AGENT, VERSION)
        self.sock.sendall(request.encode())
        response = b''
        while b'\r\n\r\n' not in response:
            chunk = self.sock.recv(4096)
            if not chunk:
                raise OSError('handshake interrompido')
            response += chunk
            if len(response) > 16384:
                raise OSError('handshake inválido')
        head, rest = response.split(b'\r\n\r\n', 1)
        status_line = head.split(b'\r\n', 1)[0].decode('latin-1')
        if ' 401 ' in status_line + ' ':
            raise PermissionError('token recusado')
        expected = base64.b64encode(hashlib.sha1((key + '258EAFA5-E914-47DA-95CA-C5AB0DC85B11').encode()).digest()).decode()
        if ' 101 ' not in status_line + ' ' or expected.encode() not in head:
            raise OSError('o túnel não foi aceito (%s)' % status_line[:60])
        self.buffer = rest
        self.sock.settimeout(60)

    def _read_exact(self, count):
        while len(self.buffer) < count:
            chunk = self.sock.recv(max(65536, count - len(self.buffer)))
            if not chunk:
                raise OSError('túnel fechado')
            self.buffer += chunk
        data, self.buffer = self.buffer[:count], self.buffer[count:]
        return data

    def receive(self):
        """Next complete message as (opcode, payload); control frames are returned immediately without dropping fragments."""
        if not hasattr(self, '_frag_buf'):
            self._frag_buf, self._frag_opcode = b'', None
        while True:
            first, second = self._read_exact(2)
            fin, opcode = first & 0x80, first & 0x0F
            length = second & 0x7F
            if length == 126:
                length = struct.unpack('!H', self._read_exact(2))[0]
            elif length == 127:
                length = struct.unpack('!Q', self._read_exact(8))[0]
            if length > 2_097_152:
                raise OSError('frame excede o limite de 2 MiB')
            if second & 0x80:
                mask = self._read_exact(4)
                payload = bytes(b ^ mask[i % 4] for i, b in enumerate(self._read_exact(length)))
            else:
                payload = self._read_exact(length)
            if opcode >= 8:
                return opcode, payload
            if opcode != 0:
                self._frag_opcode = opcode
            if len(self._frag_buf) + len(payload) > 2_097_152:
                raise OSError('mensagem excede o limite de 2 MiB')
            self._frag_buf += payload
            if fin:
                done_opcode, done_message = self._frag_opcode, self._frag_buf
                self._frag_buf, self._frag_opcode = b'', None
                return done_opcode, done_message

    def send(self, opcode, payload=b''):
        header = bytes([0x80 | opcode])
        length = len(payload)
        if length < 126:
            header += bytes([0x80 | length])
        elif length < 65536:
            header += bytes([0x80 | 126]) + struct.pack('!H', length)
        else:
            header += bytes([0x80 | 127]) + struct.pack('!Q', length)
        mask = os.urandom(4)
        masked = (int.from_bytes(payload, 'big') ^ int.from_bytes((mask * (length // 4 + 1))[:length], 'big')).to_bytes(length, 'big') if length else b''
        with self.lock:
            self.sock.sendall(header + mask + masked)

    def close(self):
        try:
            self.sock.close()
        except (OSError, AttributeError):
            pass


class WhatsAppTunnel:
    def __init__(self, config):
        self.config = config
        self.streams = {}
        self.streams_lock = threading.Lock()
        self.ws = None

    def frame(self, kind, stream_id, payload=b''):
        self.ws.send(2, struct.pack('!BI', kind, stream_id) + payload)

    def open_stream(self, stream_id, payload):
        try:
            target = json.loads(payload.decode())
            host, port = str(target.get('host', '')), int(target.get('port', 0))
            if not whatsapp_host_allowed(host, port):
                raise Blocked('destino fora do WhatsApp')
            addresses = public_addresses(host, port)
            connection = socket.create_connection((addresses[0], port), timeout=15)
            connection.settimeout(None)
        except Exception as error:  # report every failure to the connector, never crash the tunnel
            try:
                self.frame(T_FAILED, stream_id, str(error)[:180].encode())
            except OSError:
                pass
            return
        with self.streams_lock:
            self.streams[stream_id] = connection
        try:
            self.frame(T_OPENED, stream_id)
            while True:
                data = connection.recv(65536)
                if not data:
                    break
                self.frame(T_DATA, stream_id, data)
        except OSError:
            pass
        finally:
            with self.streams_lock:
                known = self.streams.pop(stream_id, None)
            try:
                connection.close()
            except OSError:
                pass
            if known is not None:
                try:
                    self.frame(T_CLOSE, stream_id)
                except OSError:
                    pass

    def close_stream(self, stream_id):
        with self.streams_lock:
            connection = self.streams.pop(stream_id, None)
        if connection is not None:
            try:
                connection.shutdown(socket.SHUT_RDWR)
            except OSError:
                pass
            connection.close()

    def close_all(self):
        with self.streams_lock:
            ids = list(self.streams)
        for stream_id in ids:
            self.close_stream(stream_id)

    def heartbeat(self, ws):
        while self.ws is ws:
            time.sleep(20)
            try:
                ws.send(9)
            except OSError:
                return

    def serve(self):
        ws = WebSocketClient(self.config['url'], self.config['token'])
        ws.connect()
        self.ws = ws
        log('Túnel do WhatsApp conectado.')
        threading.Thread(target=self.heartbeat, args=(ws,), daemon=True).start()
        try:
            while True:
                opcode, payload = ws.receive()
                if opcode == 8:
                    return
                if opcode == 9:
                    ws.send(10, payload)
                    continue
                if opcode != 2 or len(payload) < 5:
                    continue
                kind, stream_id = struct.unpack('!BI', payload[:5])
                body = payload[5:]
                if kind == T_OPEN:
                    threading.Thread(target=self.open_stream, args=(stream_id, body), daemon=True).start()
                elif kind == T_DATA:
                    with self.streams_lock:
                        connection = self.streams.get(stream_id)
                    if connection is not None:
                        try:
                            connection.sendall(body)
                        except OSError:
                            self.close_stream(stream_id)
                elif kind == T_CLOSE:
                    self.close_stream(stream_id)
        finally:
            self.ws = None
            ws.close()
            self.close_all()

    def run_forever(self):
        backoff = 2
        while True:
            started = time.monotonic()
            try:
                self.serve()
            except PermissionError:
                log('Túnel do WhatsApp recusado: este worker foi revogado.')
                return
            except (OSError, ValueError, ssl.SSLError) as error:
                log('Túnel do WhatsApp indisponível (%s); nova tentativa em %ss.' % (str(error)[:80] or type(error).__name__, backoff))
            if time.monotonic() - started > 60:
                backoff = 2
            time.sleep(backoff)
            backoff = min(60, backoff * 2)


# ---- machine metrics ---------------------------------------------------------------
# Sent to the installation every 10 seconds so the panel shows how loaded this worker is (CPU, memory, disk,
# network and executions) and whether another worker is needed. Linux only; elsewhere the values are empty.

JOB_TIMES = collections.deque(maxlen=10000)  # when each HTTP/SMTP job finished
TUNNEL = [None]


class Metrics:
    def __init__(self):
        self.started = time.monotonic()
        self.cpu = self._cpu_times()
        self.net = self._net_bytes()
        self.at = time.monotonic()

    @staticmethod
    def _read(path):
        try:
            with open(path, encoding='ascii', errors='ignore') as handle:
                return handle.read()
        except OSError:
            return None

    def _cpu_times(self):
        text = self._read('/proc/stat')
        if not text:
            return None
        values = [int(v) for v in text.split('\n', 1)[0].split()[1:]]
        idle = values[3] + (values[4] if len(values) > 4 else 0)
        return sum(values), idle

    def _net_bytes(self):
        text = self._read('/proc/net/dev')
        if not text:
            return None
        rx = tx = 0
        for line in text.splitlines()[2:]:
            name, _, data = line.partition(':')
            if name.strip() == 'lo' or not data:
                continue
            fields = data.split()
            rx += int(fields[0])
            tx += int(fields[8])
        return rx, tx

    def snapshot(self):
        now = time.monotonic()
        elapsed = max(0.001, now - self.at)
        data = {'uptime': int(now - self.started), 'cpu_count': os.cpu_count() or 0}
        cpu = self._cpu_times()
        if cpu and self.cpu and cpu[0] > self.cpu[0]:
            total, idle = cpu[0] - self.cpu[0], cpu[1] - self.cpu[1]
            data['cpu_percent'] = round(100.0 * (total - idle) / total, 1)
        self.cpu = cpu
        meminfo = self._read('/proc/meminfo')
        if meminfo:
            values = {line.split(':')[0]: int(line.split()[1]) * 1024 for line in meminfo.splitlines() if line.split()[1:2]}
            if 'MemTotal' in values:
                data['mem_total'] = values['MemTotal']
                data['mem_used'] = values['MemTotal'] - values.get('MemAvailable', values.get('MemFree', 0))
        try:
            disk = os.statvfs('/')
            data['disk_total'] = disk.f_blocks * disk.f_frsize
            data['disk_used'] = (disk.f_blocks - disk.f_bfree) * disk.f_frsize
        except (OSError, AttributeError):
            pass
        net = self._net_bytes()
        if net and self.net:
            data['net_rx_bps'] = max(0, int((net[0] - self.net[0]) / elapsed))
            data['net_tx_bps'] = max(0, int((net[1] - self.net[1]) / elapsed))
        self.net = net
        try:
            data['load1'] = round(os.getloadavg()[0], 2)
        except (OSError, AttributeError):
            pass
        cutoff = time.time() - 60
        data['jobs_last_minute'] = sum(1 for at in list(JOB_TIMES) if at >= cutoff)
        tunnel = TUNNEL[0]
        if tunnel is not None:
            with tunnel.streams_lock:
                data['tunnel_streams'] = len(tunnel.streams)
        self.at = now
        return data


def heartbeat(config):
    metrics = Metrics()
    while True:
        time.sleep(10)
        try:
            status, _ = api(config['url'], '/api/worker/heartbeat.php', {'version': VERSION, 'metrics': metrics.snapshot()}, config['token'], timeout=15)
            if status == 401:
                return
        except (OSError, ValueError):
            pass


# ---- main loop -----------------------------------------------------------------------

def handle(job):
    kind = job.get('kind')
    payload = job.get('payload') or {}
    if kind == 'http':
        return http_job(payload)
    if kind == 'smtp':
        return smtp_job(payload)
    if kind == 'smtp_test':
        return smtp_job(payload, test_only=True)
    raise RuntimeError('Tipo de trabalho desconhecido.')


def run(config):
    base, token = config['url'], config['token']
    log('Worker iniciado para ' + base)
    tunnel = WhatsAppTunnel(config)
    TUNNEL[0] = tunnel
    threading.Thread(target=tunnel.run_forever, daemon=True).start()
    threading.Thread(target=heartbeat, args=(config,), daemon=True).start()
    backoff = 1
    while True:
        try:
            status, body = api(base, '/api/worker/claim.php', {'version': VERSION}, token, timeout=45)
        except (OSError, ValueError) as error:
            log('Instalação indisponível (%s); nova tentativa em %ss.' % (type(error).__name__, backoff))
            time.sleep(backoff)
            backoff = min(60, backoff * 2)
            continue
        backoff = 1
        if LATEST[0] and LATEST[0] != VERSION and re_version(LATEST[0]):
            # systemd restarts the service, which downloads the new version before starting.
            raise SystemExit('Nova versão do worker disponível (%s); reiniciando para atualizar.' % LATEST[0])
        if status == 401:
            raise SystemExit('Token recusado: este worker foi revogado no painel. Gere um novo comando de instalação.')
        if status == 204:
            continue
        if status != 200 or not isinstance(body.get('job'), dict):
            log('Resposta inesperada da instalação (HTTP %s).' % status)
            time.sleep(5)
            continue
        job = body['job']
        try:
            outcome = {'ok': True, 'result': handle(job)}
        except Exception as error:  # report every failure; never crash the loop
            outcome = {'ok': False, 'error': str(error)[:400] or 'Falha ao executar a chamada.'}
        JOB_TIMES.append(time.time())
        try:
            api(base, '/api/worker/result.php', dict(outcome, id=job['id'], lease=job['lease']), token, timeout=30)
        except (OSError, ValueError):
            log('Não foi possível entregar o resultado do trabalho %s.' % job.get('id'))


def re_version(value):
    return len(value) <= 40 and value.startswith('grupizo-worker/') and value[15:].replace('.', '').isdigit()


def main():
    parser = argparse.ArgumentParser(description='Grupizo external outbound worker')
    sub = parser.add_subparsers(dest='command', required=True)
    pair_parser = sub.add_parser('pair')
    pair_parser.add_argument('url')
    pair_parser.add_argument('code')
    pair_parser.add_argument('--config', default='/etc/grupizo-worker/config.json')
    run_parser = sub.add_parser('run')
    run_parser.add_argument('--config', default=None)
    args = parser.parse_args()
    if args.command == 'pair':
        pair(args.url, args.code, args.config)
    else:
        run(load_config(args.config))


if __name__ == '__main__':
    main()
