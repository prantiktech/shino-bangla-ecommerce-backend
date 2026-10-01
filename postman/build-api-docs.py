"""Generates API.md: every endpoint with its fields, rules and a real example.

Run it from the project root after changing an endpoint (and after rebuilding
the Postman collection with build-collection.py):

    python3 postman/build-api-docs.py            # takes about two minutes
    python3 postman/build-api-docs.py --keep     # keep the throwaway copy, to debug

It never touches your database, .env or storage. It copies the project into a
temporary directory with its own .env and a SQLite database, seeds the demo
store, serves it on a free port, plays the whole Postman collection against it
in order, and records every request and response. The examples in API.md are
those real responses.

Field rules come from the FormRequests themselves (extract-rules.php); the
grouping, order and one-line purpose of each endpoint come from the README's
endpoint tables, so a new endpoint goes into the README first. Rendering is in
api_docs_render.py.

The collection is written to be run by hand, so a few steps need help here:
signing back in after the folder that signs out, reading email codes from the
copy's own log, and a second pass for what the collection cannot set up in
order - reviews need an order delivered after the customer cancels theirs, the
brand page needs a brand, and resending a code waits out its cooldown.
"""
import datetime, json, os, pathlib, re, secrets, shutil, socket, struct, subprocess, sys, tempfile, time, uuid, zlib
import urllib.error, urllib.parse, urllib.request

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
import api_docs_render  # noqa: E402

ROOT = pathlib.Path(__file__).resolve().parent.parent
PHP = os.environ.get('PHP') or shutil.which('php') or '/opt/homebrew/opt/php@8.4/bin/php'
ADMIN_PASSWORD = 'Docs-' + secrets.token_hex(8) + '-1!'


# ═══════════════════════════════════════════════════════════ the throwaway copy
def free_port():
    with socket.socket() as s:
        s.bind(('127.0.0.1', 0))
        return s.getsockname()[1]


def artisan(work, *args, memory='1G'):
    result = subprocess.run([PHP, '-d', f'memory_limit={memory}', 'artisan', *args, '--no-interaction'],
                            cwd=work, capture_output=True, text=True)
    if result.returncode != 0:
        raise SystemExit(f'php artisan {" ".join(args)} failed:\n{result.stdout}\n{result.stderr}')
    return result.stdout


def build_copy(work, base_url):
    def ignore(directory, names):
        skipped = {'vendor', 'node_modules', '.git', '.env', 'storage', 'API.md', 'api.json', '.phpunit.cache'}
        if directory.endswith('bootstrap'):
            skipped.add('cache')
        return [n for n in names if n in skipped]

    shutil.copytree(ROOT, work, ignore=ignore, symlinks=True)
    (work / 'vendor').symlink_to(ROOT / 'vendor')
    for d in ('storage/app/public', 'storage/app/private', 'storage/framework/cache/data',
              'storage/framework/sessions', 'storage/framework/views', 'storage/logs', 'bootstrap/cache'):
        (work / d).mkdir(parents=True, exist_ok=True)

    env = (ROOT / '.env.example').read_text()
    overrides = {
        'APP_ENV': 'local', 'APP_DEBUG': 'false', 'APP_URL': base_url,
        'APP_FRONTEND_URL': 'http://localhost:3000',
        'DB_CONNECTION': 'sqlite', 'DB_DATABASE': str(work / 'database/docs.sqlite'),
        'CACHE_STORE': 'file', 'QUEUE_CONNECTION': 'sync', 'SESSION_DRIVER': 'array',
        'MAIL_MAILER': 'log', 'SMS_DRIVER': 'log', 'LOG_CHANNEL': 'single', 'MEDIA_DISK': 'public',
        'OTP_MASTER_CODE': '123456', 'ADMIN_NAME': '"Store Owner"', 'ADMIN_EMAIL': 'owner@example.com',
        'ADMIN_PASSWORD': f'"{ADMIN_PASSWORD}"',
    }
    # Every rate limit out of the way: the run makes hundreds of calls in a minute.
    for config in (ROOT / 'config').glob('*.php'):
        for key in re.findall(r"env\('(RATE_LIMIT_[A-Z_]+)'", config.read_text()):
            overrides[key] = '100000'
    for key, value in overrides.items():
        line = f'{key}={value}'
        env, found = re.subn(rf'^#?\s*{key}=.*$', lambda _: line, env, count=1, flags=re.M)
        if not found:
            env += '\n' + line
    (work / '.env').write_text(env + '\n')
    (work / 'database/docs.sqlite').touch()

    artisan(work, 'key:generate', '--force')
    artisan(work, 'migrate', '--force')
    artisan(work, 'db:seed', '--force')
    artisan(work, 'db:seed', '--class=DemoStoreSeeder', '--force')


# ═══════════════════════════════════════════════════════════ replaying the collection
class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


opener = urllib.request.build_opener(NoRedirect)


def png(width=64, height=64):
    raw = b''.join(b'\x00' + bytes([200, 60, 60]) * width for _ in range(height))
    chunk = lambda t, d: struct.pack('>I', len(d)) + t + d + struct.pack('>I', zlib.crc32(t + d) & 0xffffffff)
    return (b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', struct.pack('>IIBBBBB', width, height, 8, 2, 0, 0, 0))
            + chunk(b'IDAT', zlib.compress(raw)) + chunk(b'IEND', b''))


def walk(items, folder=None):
    for it in items:
        if 'item' in it:
            yield from walk(it['item'], it['name'])
        else:
            yield folder, it


class Replay:
    def __init__(self, work, base_url):
        self.base_url = base_url
        self.log = work / 'storage/logs/laravel.log'
        collection = json.loads((ROOT / 'postman/ecommerce-api.postman_collection.json').read_text())
        self.items = list(walk(collection['item']))
        self.vars = {v['key']: v.get('value', '') for v in collection.get('variable', [])}
        self.vars.update(base_url=base_url, admin_email='owner@example.com', admin_password=ADMIN_PASSWORD,
                         demo_password='Demo-Password-1!')
        self.captures = []

    # ------------------------------------------------------------ plumbing
    def fill(self, text):
        return re.sub(r'\{\{([^}]+)\}\}',
                      lambda m: str(uuid.uuid4()) if m.group(1) == '$guid' else str(self.vars.get(m.group(1), m.group(0))),
                      text)

    def send(self, method, url, headers, data):
        url = urllib.parse.quote(url, safe=":/?&=%[]+,@")
        req = urllib.request.Request(url, data=data, method=method, headers=headers)
        try:
            with opener.open(req, timeout=60) as resp:
                return url, resp.status, dict(resp.headers), resp.read()
        except urllib.error.HTTPError as e:
            return url, e.code, dict(e.headers), e.read()

    def api(self, method, path, token, payload=None, extra=None):
        headers = {'Accept': 'application/json', 'Content-Type': 'application/json',
                   'Authorization': 'Bearer ' + str(self.vars[token]), **(extra or {})}
        _, status, _, raw = self.send(method, f'{self.base_url}/api/v1/{path}', headers,
                                      None if payload is None else json.dumps(payload).encode())
        return status, (json.loads(raw) if raw else None)

    def multipart(self, fields, path):
        boundary = uuid.uuid4().hex
        parts = []
        for f in fields:
            if f.get('disabled'):
                continue
            key = self.fill(f['key'])
            if f.get('type') == 'file':
                name, data, ctype = 'image.png', png(), 'image/png'
                if path.endswith('product-imports'):
                    name, ctype = 'products.csv', 'text/csv'
                    data = (b'name,slug,sku,price,stock,category\n'
                            b'Docs Run Product,docs-run-product,DOCS-001,3500,10,fire-extinguishers\n')
                if path.endswith('images/bulk'):
                    name = 'DOCS-001.png'
                parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"; filename="{name}"\r\n'
                             f'Content-Type: {ctype}\r\n\r\n'.encode() + data + b'\r\n')
            else:
                parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n'
                             f'{self.fill(f.get("value", ""))}\r\n'.encode())
        return b''.join(parts) + f'--{boundary}--\r\n'.encode(), f'multipart/form-data; boundary={boundary}'

    def latest_code(self):
        """The newest six-digit code the copy wrote to its own log (mail and SMS go there)."""
        if not self.log.exists():
            return None
        codes = re.findall(r'(?<![\d-])(\d{6})(?![\d-])', self.log.read_text(errors='ignore')[-20000:])
        return codes[-1] if codes else None

    def sign_customer_in(self):
        """Folder 02 signs out, resets the password and changes the email; find the way back in."""
        for login in ('customer@example.com', 'newaddress@example.com'):
            for password in ('Demo-Password-1!', 'New-Password-1!'):
                _, status, _, raw = self.send('POST', f'{self.base_url}/api/v1/auth/login',
                                              {'Accept': 'application/json', 'Content-Type': 'application/json'},
                                              json.dumps({'login': login, 'password': password}).encode())
                if status == 200:
                    self.vars['customer_token'] = json.loads(raw)['data']['token']['token']
                    return

    # ------------------------------------------------------------ one request
    def run(self, folder, item):
        request = item['request']
        method = request['method']
        raw_url = request['url']['raw'] if isinstance(request['url'], dict) else request['url']
        path = raw_url.split('?')[0].replace('{{base_url}}/', '')

        for event in item.get('event', []):
            if event['listen'] == 'prerequest':
                for line in event['script']['exec']:
                    m = re.match(r"pm\.collectionVariables\.set\('([^']+)', pm\.variables\.replaceIn\('(.*)'\)\);", line)
                    if m:
                        self.vars[m.group(1)] = self.fill(m.group(2))

        def prepare():
            headers = {h['key']: self.fill(h['value']) for h in request.get('header', []) if not h.get('disabled')}
            body, sent, form = request.get('body'), None, None
            data = None
            if body and body.get('mode') == 'raw':
                sent = self.fill(body['raw'])
                if '"000000"' in sent:
                    code = self.latest_code()
                    if code:
                        sent = sent.replace('"000000"', f'"{code}"')
                data = sent.encode()
            elif body and body.get('mode') == 'formdata':
                data, headers['Content-Type'] = self.multipart(body['formdata'], path)
                form = [{'key': f['key'], 'type': f.get('type', 'text'), 'value': f.get('value', '')}
                        for f in body['formdata'] if not f.get('disabled')]
            return headers, data, sent, form

        headers, data, sent, form = prepare()
        url, status, resp_headers, payload = self.send(method, self.fill(raw_url), headers, data)
        if status == 401 and '{{customer_token}}' in json.dumps(request.get('header', [])) and path != 'api/v1/auth/logout':
            self.sign_customer_in()
            headers, data, sent, form = prepare()
            url, status, resp_headers, payload = self.send(method, self.fill(raw_url), headers, data)

        ctype = resp_headers.get('Content-Type', '')
        try:
            parsed = json.loads(payload) if payload and 'json' in ctype else None
        except ValueError:
            parsed = None

        for event in item.get('event', []):
            for line in event['script']['exec'] if event['listen'] == 'test' else []:
                m = re.match(r"pm\.collectionVariables\.set\('([^']+)', pm\.response\.json\(\)(.*)\);", line)
                if m and parsed is not None:
                    value = parsed
                    try:
                        for key in re.findall(r"\[('?[^\]]+'?)\]", m.group(2)):
                            value = value[int(key)] if key.isdigit() else value[key.strip("'")]
                        self.vars[m.group(1)] = value
                    except (KeyError, IndexError, TypeError):
                        pass

        if headers.get('Authorization', '').endswith(str(self.vars.get('customer_token'))) and (
                path in ('api/v1/auth/logout', 'api/v1/auth/logout-all')
                or path.startswith('api/v1/auth/tokens/')):
            self.sign_customer_in()

        mark = '' if 200 <= status < 400 else '  <- ' + (parsed.get('code', '') if isinstance(parsed, dict) else '')
        print(f'  {status} {method:6} {path}{mark}')
        return {
            'folder': folder, 'name': item['name'], 'method': method, 'path': path,
            'url': urllib.parse.unquote(url).replace(self.base_url, ''),
            'request_headers': {k: v for k, v in headers.items() if k in ('X-Cart-Token', 'Idempotency-Key')},
            'auth': 'Authorization' in headers, 'body': sent, 'form': form,
            'status': status, 'content_type': ctype, 'location': resp_headers.get('Location'),
            'response': parsed if parsed is not None else (None if not payload else f'<{len(payload)} bytes>'),
        }

    # ------------------------------------------------------------ the whole run
    def rerun(self, folder_prefix, name=None):
        for index, (folder, item) in enumerate(self.items):
            if folder.startswith(folder_prefix) and (name is None or item['name'] == name):
                self.captures[index] = self.run(folder, item)

    def play(self):
        print('Playing the collection')
        for folder, item in self.items:
            self.captures.append(self.run(folder, item))

        print('Second pass')
        # Reviews need a delivered order, and folder 08 cancels the customer's only one:
        # place a fresh two-product order (one review for folder 09, one for 19) and deliver it.
        self.sign_customer_in()
        _, listing = self.api('GET', 'products?per_page=24&in_stock=1', 'admin_token')
        variant_ids = []
        for card in listing['data']:
            _, detail = self.api('GET', 'products/' + card['slug'], 'admin_token')
            in_stock = [v for v in detail['data']['variants'] if v.get('in_stock')]
            if in_stock and len(variant_ids) < 2:
                variant_ids.append(in_stock[0]['id'])
        for variant_id in variant_ids:
            self.api('POST', 'cart/items', 'customer_token', {'variant_id': variant_id, 'quantity': 1})
        _, order = self.api('POST', 'checkout', 'customer_token',
                            {'address_id': self.vars['address_id'], 'payment_method': 'cod'},
                            {'Idempotency-Key': str(uuid.uuid4())})
        _, found = self.api('GET', 'admin/orders?q=' + order['data']['number'], 'admin_token')
        for step in ('confirmed', 'processing', 'packed', 'shipped', 'delivered'):
            self.api('POST', f'admin/orders/{found["data"][0]["id"]}/status', 'admin_token', {'status': step})
        self.rerun('09')
        _, reviewable = self.api('GET', 'me/reviewable-items', 'customer_token')
        first = reviewable['data'][0]
        _, written = self.api('POST', 'me/reviews', 'customer_token',
                              {'product_id': first['product_id'], 'order_id': first['order_id'],
                               'rating': 4, 'comment': 'Does the job.'})
        self.vars['review_id'] = written['data']['id']
        self.rerun('19')

        # Folder 01 shows a brand before folder 13 has created (and deleted) one.
        self.api('POST', 'admin/brands', 'admin_token', {'name': 'Firex', 'description': 'Extinguishers and blankets.', 'is_active': True})
        self.rerun('01', 'One brand')

        # Resending a code straight after registering is refused; wait out the cooldown.
        resend = next(i for i, (_, item) in enumerate(self.items) if item['request']['url']['raw'].endswith('auth/otp/resend'))
        for _ in range(2):
            if self.captures[resend]['status'] != 429:
                break
            wait = int(re.search(r'(\d+) seconds', self.captures[resend]['response']['message']).group(1))
            print(f'  waiting {wait}s for the code cooldown')
            time.sleep(min(wait, 900) + 1)
            folder, item = self.items[resend]
            self.captures[resend] = self.run(folder, item)
        return self.captures


# ═══════════════════════════════════════════════════════════ main
def main():
    keep = '--keep' in sys.argv
    work = pathlib.Path(tempfile.mkdtemp(prefix='api-docs-')) / 'app'
    port = free_port()
    base_url = f'http://127.0.0.1:{port}'
    server = None
    try:
        print(f'Building a throwaway copy in {work.parent}')
        build_copy(work, base_url)

        print('Reading the OpenAPI document, routes and validation rules')
        artisan(work, 'scramble:export', f'--path={work / "api.json"}')
        spec = json.loads((work / 'api.json').read_text())
        routes = [r for r in json.loads(artisan(work, 'route:list', '--path=api/v1', '--json'))]
        rules = subprocess.run([PHP, '-d', 'memory_limit=1G', str(ROOT / 'postman/extract-rules.php'), str(work)],
                               capture_output=True, text=True, check=True).stdout
        rules = json.loads(rules)

        server = subprocess.Popen([PHP, 'artisan', 'serve', '--host=127.0.0.1', f'--port={port}', '--no-reload'],
                                  cwd=work, env={**os.environ, 'PHP_CLI_SERVER_WORKERS': '4'},
                                  stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        for _ in range(60):
            try:
                urllib.request.urlopen(f'{base_url}/api/v1/health', timeout=2)
                break
            except OSError:
                time.sleep(0.5)
        else:
            raise SystemExit('The throwaway copy did not start serving.')

        captures = Replay(work, base_url).play()
        (work / 'captures.json').write_text(json.dumps(captures, indent=1, ensure_ascii=False))

        markdown, count = api_docs_render.render(
            captures, rules, spec, routes, local_base=base_url,
            captured_on=datetime.date.today().isoformat(), hidden={ADMIN_PASSWORD: 'Your-Password-1!'})
        (ROOT / 'API.md').write_text(markdown)

        failed = [c for c in captures if not 200 <= c['status'] < 400]
        print(f'API.md: {count} endpoints. {len(failed)} calls did not succeed:')
        for c in failed:
            print(f'  {c["status"]} {c["method"]} {c["path"]}  ({c["folder"]} / {c["name"]})')
    finally:
        if server:
            server.terminate()
            server.wait(timeout=10)
        if keep:
            print(f'Kept the copy at {work}')
        else:
            shutil.rmtree(work.parent, ignore_errors=True)


if __name__ == '__main__':
    main()
