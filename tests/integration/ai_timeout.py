"""Exercise real NGINX/FPM and a delayed local OpenAI-compatible provider.
Run after building the dev image: python3 tests/integration/ai_timeout.py
Uses an isolated disposable container; does not touch the dev account or data.
"""
from concurrent.futures import ThreadPoolExecutor
import json
import os
from pathlib import Path
import subprocess
import time
import urllib.error
import urllib.request
import uuid

ROOT = Path(__file__).resolve().parents[2]
IMAGE = os.environ.get('WALLOS_TEST_IMAGE', 'wallos-dev:latest')
NAME = 'wallos-ai-timeout-' + uuid.uuid4().hex[:10]


def docker(*args):
    return subprocess.check_output(['docker', *args], text=True).strip()


def run():
    delay = int(os.environ.get('WALLOS_TEST_AI_DELAY', '65'))
    command = '''set -eu
cp /source/nginx.conf /etc/nginx/nginx.conf
cp /source/endpoints/ai/generate_recommendations.php /var/www/html/endpoints/ai/
cp /source/endpoints/ai/translate_categories.php /var/www/html/endpoints/ai/
php /source/tests/integration/ai_timeout_seed.php > /tmp/wallos-ai-auth.json
php -S 127.0.0.1:8099 /source/tests/integration/slow_ai.php > /tmp/ai-provider.log 2>&1 &
php-fpm -F > /tmp/fpm.log 2>&1 &
exec nginx -g 'daemon off;'
'''
    docker('run', '--rm', '-d', '--name', NAME, '-p', '127.0.0.1::80',
           '-e', 'SSRF_ALLOWLIST=127.0.0.1:8099', '-e', f'WALLOS_TEST_AI_DELAY={delay}',
           '-v', f'{ROOT}:/source:ro', IMAGE, 'sh', '-c', command)
    try:
        port = docker('port', NAME, '80/tcp').split(':')[-1]
        base = f'http://127.0.0.1:{port}'
        for attempt in range(60):
            try:
                with urllib.request.urlopen(base + '/health.php', timeout=2) as response:
                    assert response.read() == b'OK'
                break
            except (OSError, urllib.error.URLError):
                time.sleep(0.25)
        else:
            raise AssertionError('NGINX did not start: ' + docker('logs', NAME))
        auth = json.loads(docker('exec', NAME, 'cat', '/tmp/wallos-ai-auth.json'))
        headers = {'Cookie': auth['cookie'], 'X-CSRF-Token': auth['csrf'],
                   'Content-Type': 'application/json'}
        def generate():
            request = urllib.request.Request(base + '/endpoints/ai/generate_recommendations.php',
                                             data=b'{}', headers=headers)
            started = time.monotonic()
            with urllib.request.urlopen(request, timeout=delay + 30) as response:
                assert response.status == 200
                result = json.load(response)
            elapsed = time.monotonic() - started
            assert result['success'], result
            assert result['recommendations'][0]['title'] == 'Slow local result', result
            assert elapsed >= delay, elapsed
            return elapsed
        with ThreadPoolExecutor(max_workers=1) as pool:
            future = pool.submit(generate)
            for attempt in range(100):
                marker = subprocess.run(['docker', 'exec', NAME, 'test', '-e',
                                         '/tmp/wallos-ai-request-started'], capture_output=True)
                if marker.returncode == 0:
                    break
                if future.done():
                    future.result()
                time.sleep(0.1)
            else:
                raise AssertionError('The local provider was not called')
            started = time.monotonic()
            request = urllib.request.Request(base + '/endpoints/subscription/get.php?id=1',
                                             headers={'Cookie': auth['cookie']})
            with urllib.request.urlopen(request, timeout=5) as response:
                assert json.load(response)['id'] == 1
            assert time.monotonic() - started < 5
            print('PASS same-session navigation remains responsive during model generation', flush=True)
            elapsed = future.result()
            print(f'PASS recommendation returned HTTP 200 after {elapsed:.1f}s (old timeout: 60s)', flush=True)
        count = docker('exec', NAME, 'php', '-r',
                       '$db=new SQLite3("db/wallos.db"); echo $db->querySingle("SELECT COUNT(*) FROM ai_recommendations WHERE user_id=1");')
        assert count == '1', count
        print('PASS generated recommendation persisted', flush=True)
        # Validate the alternative bare-metal server block too, without changing
        # the running test listener. Adapt its documented FPM socket to this image.
        config = (ROOT / 'nginx.default.conf').read_text().replace(
            'unix:/var/run/php-fpm.sock', '127.0.0.1:9000').replace(
            'include fastcgi_params;', 'include /etc/nginx/fastcgi_params;')
        wrapper = 'events {}\nhttp { include /etc/nginx/mime.types;\n' + config + '\n}\n'
        subprocess.run(['docker', 'exec', '-i', NAME, 'sh', '-c',
                        'cat > /tmp/wallos-alt-nginx.conf'], input=wrapper, text=True, check=True)
        docker('exec', NAME, 'nginx', '-t', '-c', '/tmp/wallos-alt-nginx.conf')
        print('PASS both NGINX configurations validate', flush=True)
    finally:
        docker('stop', '-t', '2', NAME)


if __name__ == '__main__':
    run()
