"""Local HTTP/CONNECT and SOCKS5h regression checks; no external requests.
Run: python3 tests/integration/http_proxy.py
"""
import json
import os
from pathlib import Path
import socket
import socketserver
import ssl
import subprocess
import tempfile
import threading
import unittest

ROOT = Path(__file__).resolve().parents[2]


def read_headers(conn):
    data = b''
    while b'\r\n\r\n' not in data:
        chunk = conn.recv(1)
        if not chunk:
            break
        data += chunk
    return data


class Proxy(socketserver.BaseRequestHandler):
    def handle(self):
        conn = self.request
        conn.settimeout(5)
        if self.server.socks:
            version, methods = conn.recv(2)
            conn.recv(methods)
            conn.sendall(b'\x05\x00')
            version, command, reserved, kind = conn.recv(4)
            assert kind == 3, 'SOCKS5h must pass the hostname, without local DNS'
            length = conn.recv(1)[0]
            host = conn.recv(length).decode()
            port = int.from_bytes(conn.recv(2), 'big')
            self.server.destinations.append((host, port))
            conn.sendall(b'\x05\x00\x00\x01\x7f\x00\x00\x01\x00\x00')
        else:
            request = read_headers(conn)
            if request.startswith(b'CONNECT '):
                self.server.destinations.append(request.split()[1].decode())
                port = 443
                conn.sendall(b'HTTP/1.1 200 Connection established\r\n\r\n')
            else:
                self.server.destinations.append(request.split()[1].decode())
                port = 80
        if port == 443:
            conn = self.server.tls.wrap_socket(conn, server_side=True)
        if port == 443 or self.server.socks:
            read_headers(conn)
        body = b'{"rates":{"EUR":1.0}}'
        conn.sendall(b'HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n'
                     b'X-Ratelimit-Limit-Month: 100\r\nConnection: close\r\nContent-Length: '
                     + str(len(body)).encode() + b'\r\n\r\n' + body)
        conn.close()


class ProxyTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.temp = tempfile.TemporaryDirectory(prefix='wallos-proxy-')
        cert = Path(cls.temp.name) / 'cert.pem'
        key = Path(cls.temp.name) / 'key.pem'
        subprocess.run(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes',
                        '-keyout', str(key), '-out', str(cert), '-days', '1',
                        '-subj', '/CN=unresolvable.invalid', '-addext',
                        'subjectAltName=DNS:unresolvable.invalid'], check=True,
                       stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        cls.cert = str(cert)
        cls.tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        cls.tls.load_cert_chain(cert, key)
        cls.servers = []

    @classmethod
    def tearDownClass(cls):
        for server in cls.servers:
            server.shutdown()
            server.server_close()
        cls.temp.cleanup()

    def request_through_proxy(self, proxy_type, scheme):
        server = socketserver.ThreadingTCPServer(('127.0.0.1', 0), Proxy)
        server.socks = proxy_type == 'socks5h'
        server.tls = self.tls
        server.destinations = []
        self.servers.append(server)
        threading.Thread(target=server.serve_forever, daemon=True).start()
        env = os.environ.copy()
        for name in ['http_proxy', 'https_proxy', 'all_proxy', 'no_proxy']:
            env.pop(name, None)
        env['all_proxy'] = f'{proxy_type}://127.0.0.1:{server.server_address[1]}'
        script = 'require $argv[1]; echo json_encode(wallos_http_get($argv[2]));'
        result = subprocess.run(['php', '-d', 'curl.cainfo=' + self.cert, '-r', script,
                                 str(ROOT / 'includes/http_client.php'),
                                 f'{scheme}://unresolvable.invalid/rates'], env=env,
                                capture_output=True, text=True, check=True, timeout=20)
        response = json.loads(result.stdout)
        self.assertEqual({'rates': {'EUR': 1.0}}, json.loads(response['body']))
        self.assertIn('X-Ratelimit-Limit-Month: 100', response['headers'])
        self.assertTrue(server.destinations)
        if server.socks:
            self.assertEqual(('unresolvable.invalid', 443 if scheme == 'https' else 80),
                             server.destinations[0])

    def test_http_proxy(self):
        self.request_through_proxy('http', 'http')

    def test_https_connect_proxy(self):
        self.request_through_proxy('http', 'https')

    def test_socks5h_remote_dns_http(self):
        self.request_through_proxy('socks5h', 'http')

    def test_socks5h_remote_dns_https(self):
        self.request_through_proxy('socks5h', 'https')


if __name__ == '__main__':
    unittest.main()
