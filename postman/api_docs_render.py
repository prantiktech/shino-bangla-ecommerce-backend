"""Renders API.md from a recorded run of the Postman collection.

Used by build-api-docs.py; see that file for how to run it. Inputs: the
recorded calls, the FormRequest rules, the OpenAPI document (for summaries),
the route list, and the README's endpoint tables, which decide the grouping,
the order, who may call each endpoint and its one-line purpose.
"""
import json, re, pathlib

ROOT = pathlib.Path(__file__).resolve().parent.parent

# The shop's frontend does not use save for later (owner's decision, 2026-09-30).
SKIP = {('POST', 'api/v1/cart/items/{item}/save-for-later'), ('POST', 'api/v1/cart/items/{item}/move-to-cart')}

SHOWN_BASE = 'http://localhost:8000'
captures = rules = spec = routes = None
LOCAL = ''
HIDDEN = {}

route_patterns = []


def route_for(method, concrete):
    for m, uri, rx, _ in route_patterns:
        if m == method and rx.match(concrete):
            return uri


def shape(uri):
    return re.sub(r'\{[^}]+\}', '{}', uri)


by_route = {}
spec_ops = {}


def resolve(schema):
    while isinstance(schema, dict) and '$ref' in schema:
        schema = spec['components']['schemas'][schema['$ref'].split('/')[-1]]
    return schema


def summary_of(method, uri):
    op = spec_ops.get((method, shape(uri)), {})
    text = (op.get('summary') or '').replace('\n', ' ').strip()
    return text[:1].upper() + text[1:] if text else ''


def type_name(schema):
    schema = resolve(schema) or {}
    t = schema.get('type')
    if isinstance(t, list):
        t = ' or '.join(x for x in t if x != 'null')
    if 'enum' in schema:
        return 'one of ' + ', '.join(f'`{v}`' for v in schema['enum'])
    return t or 'string'


def php_file(class_name, near=None):
    """The source file of a class, found from the `use` lines of `near` or by name."""
    if near is not None:
        m = re.search(r'^use (App\\[\w\\]+\\' + re.escape(class_name) + r')(?: as \w+)?;', near, re.M)
        if m:
            return ROOT / ('app/' + m.group(1)[4:].replace('\\', '/') + '.php')
    hits = list((ROOT / 'app').rglob(class_name + '.php'))
    return hits[0] if len(hits) == 1 else None


def method_body(source, name):
    m = re.search(r'function ' + re.escape(name) + r'\(.*?\n    \}\n', source, re.S)
    return m.group(0) if m else ''


def enum_values(enum_name, near):
    path = php_file(enum_name, near)
    if not path or not path.exists():
        return None
    return re.findall(r"case \w+ = '([^']+)';", path.read_text())


QUERY_NOTES = {
    ('api/v1/products', 'category'): ('slug', 'includes its subcategories'),
    ('api/v1/products', 'brand'): ('slug', 'repeat for several: `brand[]=a&brand[]=b`, or comma-separated'),
    ('api/v1/products', 'option'): ('values', '`option[{option type id}][]=5kg`, values as `/products/facets` returns them'),
    ('api/v1/products', 'price_min'): ('integer', 'poisha, before VAT'),
    ('api/v1/products', 'price_max'): ('integer', 'poisha, before VAT'),
    ('api/v1/products', 'rating_min'): ('number', '0 to 5'),
    ('api/v1/products', 'flag'): ('string', 'one of `featured`, `trending`, `new_arrival`, `best_seller`, `on_sale`'),
    ('api/v1/products', 'sort'): ('string', 'one of `newest` (default), `relevance` (default when `q` is set), `price_asc`, `price_desc`, `popular`, `best_selling`, `rating`, `name`'),
    ('api/v1/products', 'q'): ('string', 'search text, Bangla or English'),
    ('api/v1/products', 'per_page'): ('integer', 'default 24, at most 48'),
    'q': (None, 'search text'),
    'location_id': (None, 'a district id; adds the delivery charge to the totals'),
    'district_id': (None, 'a district id'),
    'from': ('date', '`YYYY-MM-DD`'),
    'to': ('date', '`YYYY-MM-DD`'),
}
PATH_NOTES = {
    ('api/v1/admin/reports/{type}', 'type'): 'one of `sales`, `product`, `inventory`, `customer`, `order`, `coupon`, `tax`, `revenue`',
    ('api/v1/admin/reports/{type}/exports', 'type'): 'one of `sales`, `product`, `inventory`, `customer`, `order`, `coupon`, `tax`, `revenue`',
    ('api/v1/admin/settings/assets/{asset}', 'asset'): 'one of `logo`, `favicon`, `invoice-logo`',
    ('api/v1/admin/activity-log/{type}/{id}', 'type'): 'the record type, as `subject_type` in the log (for example `order`)',
}

ACCESSOR_TYPES = {'string': 'string', 'integer': 'integer', 'int': 'integer', 'float': 'number',
                  'boolean': 'boolean', 'bool': 'boolean', 'date': 'date', 'array': 'list',
                  'query': 'value', 'input': 'value', 'get': 'value', 'filled': None, 'has': None}


def query_params(method, uri):
    route = next(r for r in routes if r['uri'] == uri and method in r['method'].split('|'))
    action = route['action'] if '@' in route['action'] else route['action'] + '@__invoke'
    cls, name = action.split('@')
    path = ROOT / ('app/' + cls[4:].replace('\\', '/') + '.php')
    source = path.read_text()
    bodies, todo, done = [], [(source, name)], set()
    while todo:
        src, fn = todo.pop()
        if (id(src), fn) in done:
            continue
        done.add((id(src), fn))
        body = method_body(src, fn)
        bodies.append((src, body))
        for helper in re.findall(r'\$this->(\w+)\(\$request', body):
            if helper != 'perPage':
                todo.append((src, helper))
        for other, static in re.findall(r'(\w+)::(\w+)\(\$request', body):
            other_path = php_file(other, src)
            if other_path and other_path.exists():
                todo.append((other_path.read_text(), static))

    taken = set(re.findall(r'\{(\w+)\}', uri)) | set(rules.get(f'{method} {uri}', {}).get('rules', {}))
    found = {}
    for src, body in bodies:
        for enum, field in re.findall(r"(\w+)::tryFrom\(\$request->string\('([\w.]+)'\)", body):
            values = enum_values(enum, src)
            if values:
                found[field] = ('one of ' + ', '.join(f'`{v}`' for v in values), [])
        for accessor, field in re.findall(r"\$request->(\w+)\('([\w.]+)'", body):
            kind = ACCESSOR_TYPES.get(accessor, 'missing')
            if kind == 'missing' or field in taken:
                continue
            if field not in found or found[field][0] in (None, 'value'):
                found[field] = (kind, [])
        for listed in re.findall(r"\$request->only\(\[([^\]]+)\]\)", body):
            for field in re.findall(r"'([\w.]+)'", listed):
                found.setdefault(field, ('value', []))
    if uri == 'api/v1/products':
        found['per_page'] = ('integer', [])
    out = []
    for field, (kind, notes) in found.items():
        if field in ('page', 'per_page') and uri != 'api/v1/products':
            continue
        extra = QUERY_NOTES.get((uri, field)) or QUERY_NOTES.get(field)
        if extra:
            kind = extra[0] or kind
            notes = [extra[1]]
            out.append((field, kind, notes))
            continue
        kind = kind or 'value'
        if kind == 'boolean':
            notes = ['`1` or `0`']
        if kind == 'value':
            kind = 'string'
        if kind == 'date':
            notes = ['`YYYY-MM-DD`']
        out.append((field, kind, notes))
    return out


# ---------------------------------------------------------------- rules -> words
REQUIRED_OVERRIDES = {
    ('api/v1/auth/password', 'current_password'): 'Yes, unless the account has no password yet (signed up with Google); then not allowed',
    'website': 'No: must be left out or empty',
    ('api/v1/admin/products', 'variants.*.id'): 'Not allowed when creating',
    'variants.*.value': 'When `option_type_id` is set; not allowed otherwise',
    ('api/v1/admin/products/bulk', 'status'): 'When `action` is `status`',
    ('api/v1/admin/products/bulk', 'flag'): 'When `action` is `flag`',
    ('api/v1/admin/products/bulk', 'mode'): 'When `action` is `price` or `stock`',
    ('api/v1/admin/products/bulk', 'value'): 'When `action` is `flag`, `price` or `stock`',
    ('api/v1/admin/orders/{order}/payment', 'amount'): 'When `payment_status` is `partially_paid`; not allowed otherwise',
    ('api/v1/incomplete-orders', 'phone'): 'Yes for a visitor; optional when signed in',
    ('api/v1/checkout', 'name'): 'Yes for a visitor; optional when signed in',
    ('api/v1/checkout', 'phone'): 'Yes for a visitor; optional when signed in',
    ('api/v1/checkout', 'address_id'): 'Signed in only: a saved address, unless `address` is sent. Not allowed for a visitor',
    ('api/v1/checkout', 'billing_address_id'): 'Signed in only (optional). Not allowed for a visitor',
    ('api/v1/checkout', 'address'): 'Unless `address_id` is sent (a visitor always sends it)',
    ('api/v1/checkout/quote', 'address_id'): 'Signed in only (optional). Not allowed for a visitor: send `district_id`',
}
RULE_OVERRIDES = {
    ('api/v1/auth/password', 'current_password'): 'String, the current password',
    ('api/v1/contact', 'website'): 'Spam trap: a hidden field people never fill in. Render it hidden; anything in it is refused with `422`',
    ('api/v1/newsletter/subscribe', 'website'): 'Spam trap: a hidden field people never fill in. Render it hidden; anything in it is refused with `422`',
    ('api/v1/admin/products', 'variants.*.id'): 'Only sent when editing, to keep an existing variant',
    ('api/v1/admin/products/bulk', 'mode'): 'For `stock`: `set` or `add`. For `price`: `set`, `increase_percent`, `decrease_percent`, `increase_amount` or `decrease_amount`',
    ('api/v1/admin/products/bulk', 'value'): 'Boolean for `flag`; integer otherwise (poisha for amounts, basis points up to 10000 for percent modes, -1,000,000 to 1,000,000 for stock)',
    ('api/v1/admin/inventory/adjustments', 'quantity'): 'Integer, -1,000,000 to 1,000,000; 0 or more when `mode` is `set`',
    ('api/v1/admin/orders/{order}/payment', 'amount'): 'Integer, poisha: everything received so far, at least 1 and less than the order total (all of it is `paid`). Send again to correct or top it up',
    ('api/v1/checkout', 'address_id'): 'Integer, an id from the customer\'s address book',
    ('api/v1/checkout', 'billing_address_id'): 'Integer, an id from the customer\'s address book',
    ('api/v1/checkout/quote', 'address_id'): 'Integer, an id from the customer\'s address book',
}
ENDPOINT_NOTES = {
    ('POST', 'api/v1/incomplete-orders'): 'Who the customer is comes from the bearer token: send no user id or signed-in flag. `items` is everything they have now and replaces what was sent before; an empty list removes the record (`204`). Detail fields left out keep what was sent before. `201` starts a record, `200` updates the customer\'s open one for that `source`.',
    ('POST', 'api/v1/buy-now'): 'Fields are shown as a visitor sends them. A signed-in customer may leave out `name` and `phone`, and may send a saved `address_id` instead of `address`.',
    ('POST', 'api/v1/orders/{number}/pay'): 'A visitor must send the `phone` the order was placed with; a signed-in customer need not. Needs SSLCommerz credentials: until they are set every order answers `409 PAYMENT_NOT_PAYABLE`, as below.',
    ('POST', 'api/v1/auth/google'): 'Needs `GOOGLE_CLIENT_ID` on the server. Until it is set this answers `503 SERVICE_UNAVAILABLE`, as below; once set, the response is the same as `POST /auth/login`.',
    ('POST', 'api/v1/admin/orders/{order}/refunds'): 'Refunds go back through SSLCommerz, so only orders paid online can be refunded. The example is the answer for a cash order.',
    ('POST', 'api/v1/checkout'): 'Signed in or not. A visitor (no token) sends their cart as `X-Cart-Token` and gives `name`, `phone` and a typed `address`; a signed-in customer may leave out `name` and `phone` and send a saved `address_id` instead. Send an `Idempotency-Key` header with a fresh UUID for each order. If the connection drops and the app sends the same request again with the same key, it gets back the order already placed instead of a second order (a visitor\'s retry must carry the same `phone`); the same key with a different order answers `409 IDEMPOTENCY_CONFLICT`.',
    ('POST', 'api/v1/checkout/quote'): 'Signed in or not. A visitor sends their cart as `X-Cart-Token` and a `district_id` to price delivery.',
    ('POST', 'api/v1/admin/orders/{order}/status'): 'Which steps are allowed, and the permission each needs, is in the README ("Where an order may go next"). `allowed_transitions` on the order detail lists what this member of staff may do now.',
}


def required_text(uri, field, rs, all_rules):
    for key in ((uri, field), field):
        if key in REQUIRED_OVERRIDES:
            return REQUIRED_OVERRIDES[key]
    for r in rs:
        if r.startswith('required_without:'):
            return 'Unless ' + ' or '.join(f'`{x}`' for x in r.split(':', 1)[1].split(',')) + ' is sent'
        if r.startswith('required_with:'):
            return 'With ' + ' or '.join(f'`{x}`' for x in r.split(':', 1)[1].split(','))
        if r == 'prohibited':
            return 'Not allowed'
    if 'required' in rs:
        others = [f for f, frs in all_rules.items() if f'required_without:{field}' in frs]
        if others:
            return 'Unless ' + ' or '.join(f'`{o}`' for o in others) + ' is sent'
        return 'Yes'
    if 'present' in rs:
        return 'Yes (may be empty)'
    return 'No'


def humanise(uri, field, rs):
    for key in ((uri, field),):
        if key in RULE_OVERRIDES:
            return RULE_OVERRIDES[key]
    kind = next((r for r in rs if r in ('string', 'integer', 'boolean', 'array', 'numeric', 'file', 'date')), None)
    parts = []
    if kind:
        parts.append({'array': 'list', 'numeric': 'number'}.get(kind, kind))
    for r in rs:
        name, _, arg = r.partition(':')
        args = [a.strip('"') for a in arg.split(',')] if arg else []
        if name in ('required', 'sometimes', 'nullable', 'prohibited', 'present', 'bail', '', 'string', 'integer',
                    'boolean', 'array', 'numeric', 'file') or name.startswith('required_'):
            continue
        if name == 'max':
            parts.append({'string': f'up to {args[0]} characters', 'array': f'up to {args[0]} items',
                          'file': f'up to {args[0]} KB'}.get(kind, f'at most {args[0]}'))
        elif name == 'min':
            unit = 'item' if args[0] == '1' else 'items'
            chars = 'character' if args[0] == '1' else 'characters'
            parts.append({'string': f'at least {args[0]} {chars}', 'array': f'at least {args[0]} {unit}'}.get(kind, f'at least {args[0]}'))
        elif name == 'in':
            parts.append('one of ' + ', '.join(f'`{a}`' for a in args))
        elif name == 'not_in':
            parts.append('not ' + ', '.join(f'`{a}`' for a in args))
        elif name == 'exists':
            parts.append(f'an existing `{args[0]}` id' if args and args[1:2] == ['id'] else f'must exist in `{args[0]}`')
        elif name == 'unique':
            parts.append('must not be taken')
        elif name == 'confirmed':
            parts.append(f'send `{field}_confirmation` with the same value')
        elif name == 'password':
            parts.append('12+ characters with upper and lower case, a number and a symbol')
        elif name == 'email':
            parts.append('email address')
        elif name == 'url':
            parts.append('https URL' if 'https' in args else 'URL')
        elif name == 'custom' and args[0] == 'ContactIdentifier':
            parts.append('mobile number (01XXXXXXXXX)' if 'phone' in field else 'email address or mobile number (01XXXXXXXXX)')
        elif name == 'distinct':
            parts.append('no repeats')
        elif name == 'mimes':
            parts.append('file type ' + ', '.join(args))
        elif name == 'dimensions':
            parts.append('image ' + arg.replace(',', ', '))
        elif name == 'digits':
            parts.append(f'{args[0]} digits')
        elif name in ('after', 'after_or_equal', 'before_or_equal', 'different', 'gte'):
            words = {'after': 'after', 'after_or_equal': 'on or after', 'before_or_equal': 'on or before',
                     'different': 'different from', 'gte': 'at least'}[name]
            parts.append(f'{words} `{args[0]}`')
        elif name == 'present_with':
            parts.append(f'sent whenever `{args[0]}` is')
        elif name == 'alpha_dash':
            parts.append('letters, numbers, `-` and `_`')
        elif name == 'regex':
            parts.append(f'matches `{arg}`')
        elif name == 'custom':
            parts.append('checked by the server')
        else:
            parts.append(f'`{r}`')
    if 'nullable' in rs:
        parts.append('may be `null`')
    text = ', '.join(parts)
    return text[:1].upper() + text[1:] if text else ''


def field_table(method, uri):
    entry = rules.get(f'{method} {uri}')
    if not entry or not entry.get('rules'):
        return []
    all_rules = entry['rules']
    rows = ['| Field | Required | Rules |', '| --- | --- | --- |']
    for field, rs in all_rules.items():
        shown = field.replace('.*.', '[].').replace('.*', '[]')
        rule_text = humanise(uri, field, rs)
        if any(f.startswith(field + '.') and not f.startswith(field + '.*') for f in all_rules):
            rule_text = rule_text.replace('List', 'Object', 1)
        rows.append(f'| `{shown}` | {required_text(uri, field, rs, all_rules)} | {rule_text} |')
    return rows


# ---------------------------------------------------------------- examples
def tidy(value, depth=0, request=False):
    if isinstance(value, list):
        if request and value and all(isinstance(v, str) and v.isdigit() for v in value):
            return [int(v) for v in value]
        return [tidy(v, depth + 1, request) for v in (value if request else value[:1])]
    if isinstance(value, dict):
        def idish(k):
            return k == 'id' or k.endswith('_id') or k == 'ids' or k.endswith('_ids')

        def as_int(v):
            if isinstance(v, str) and v.isdigit():
                return int(v)
            if isinstance(v, list):
                return [as_int(x) for x in v]
            return v

        return {k: (as_int(v) if request and idish(k) and (isinstance(v, (str, list)))
                    and (not isinstance(v, list) or all(isinstance(x, str) and x.isdigit() for x in v))
                    else tidy(v, depth + 1, request)) for k, v in value.items()}
    if isinstance(value, str):
        value = value.replace(LOCAL, SHOWN_BASE)
        return value if len(value) <= 140 else value[:137] + '…'
    return value


def trimmed(value):
    if isinstance(value, list):
        return len(value) > 1 or any(trimmed(v) for v in value)
    if isinstance(value, dict):
        return any(trimmed(v) for v in value.values())
    return isinstance(value, str) and len(value) > 140


def pick(cands):
    good = [c for c in cands if 200 <= c['status'] < 400]
    bad = [c for c in cands if not 200 <= c['status'] < 400]
    # a richer success first: one that sent a body or got data back
    # the earliest call shows the record as it was at that moment; skip empty answers when a fuller one exists
    good.sort(key=lambda c: (c['response'] in (None, {'data': []}) or (isinstance(c['response'], dict) and c['response'].get('data') == []), captures.index(c)))
    return (good[0] if good else None), (bad[0] if bad else None)


def example_block(c, label):
    out = [f'**{label}**', '']
    url = c['url']
    lines = [f'{c["method"]} {url}']
    if c['auth']:
        lines.append('Authorization: Bearer <token>')
    for k, v in c['request_headers'].items():
        lines.append(f'{k}: {v}')
    out += ['```http', *lines, '```']
    if c['body']:
        text = c['body']
        for secret, shown in HIDDEN.items():
            text = text.replace(secret, shown)
        sent = json.loads(text)
        out += ['```json', json.dumps(tidy(sent, request=True), indent=2, ensure_ascii=False), '```']
    elif c['form']:
        out += ['Sent as `multipart/form-data`:', '']
        out += ['| Field | Value |', '| --- | --- |']
        for f in c['form']:
            out.append(f'| `{f["key"]}` | {"a file" if f["type"] == "file" else "`" + str(f["value"]) + "`"} |')
    out.append('')
    status_line = f'Response `{c["status"]}`'
    resp = c['response']
    if c['status'] in (301, 302, 303):
        location = (c.get('location') or '').replace(LOCAL, SHOWN_BASE)
        out.append(f'{status_line}: a redirect to `{location}`.')
    elif resp is None:
        out.append(f'{status_line}, no body.')
    elif isinstance(resp, str):
        kind = 'a PDF file' if 'pdf' in c['content_type'] else ('a spreadsheet file' if 'sheet' in c['content_type'] or 'csv' in c['content_type'] else 'a file')
        out.append(f'{status_line}: {kind} (`{c["content_type"].split(";")[0]}`).')
    else:
        out += [status_line, '```json', json.dumps(tidy(resp), indent=2, ensure_ascii=False), '```']
        if trimmed(resp):
            out.append('_Lists trimmed to their first item; long text shortened._')
    out.append('')
    return out


def anchor(method, uri):
    return (method + '-' + uri.replace('api/v1/', '')).lower().replace('/', '-').replace('{', '').replace('}', '')


def render(recorded, extracted_rules, openapi, route_list, *, local_base, captured_on, hidden=None):
    """The whole of API.md, and how many endpoints it documents."""
    global captures, rules, spec, routes, LOCAL, HIDDEN, by_route, spec_ops
    captures, rules, spec, routes, LOCAL, HIDDEN = recorded, extracted_rules, openapi, route_list, local_base, hidden or {}
    route_patterns.clear()
    for r in routes:
        for m in r['method'].split('|'):
            if m != 'HEAD':
                rx = re.compile('^' + re.sub(r'\\\{[^}]+\\\}', '[^/]+', re.escape(r['uri'])) + '$')
                route_patterns.append((m, r['uri'], rx, r['uri'].count('{')))
    route_patterns.sort(key=lambda p: p[3])

    endpoints, seen = [], set()
    section = sub = None
    in_endpoints = False
    for line in (ROOT / 'README.md').read_text().split('\n'):
        if line.startswith('### '):
            in_endpoints = line.strip() == '### Endpoints'
            continue
        if not in_endpoints:
            continue
        if line.startswith('#### '):
            section, sub = line[5:].strip(), None
            continue
        m = re.match(r'^\*\*(.+)\*\*$', line.strip())
        if m:
            sub = m.group(1)
            continue
        m = re.match(r'^\| ((?:`[A-Z]+`/?)+) \| `(/api/v1/[^`]*)` \| (.*?) \| (.*) \|$', line)
        if not m:
            continue
        methods = re.findall(r'[A-Z]+', m.group(1))
        path = m.group(2).split('?')[0].lstrip('/').replace('\\|', '|')
        auth, purpose = m.group(3), m.group(4)
        combined = len(methods) > 1 or '[/{id}]' in path
        for method in methods:
            if '[/{id}]' in path:
                base = path.replace('[/{id}]', '')
                targets = {'POST': [base], 'PUT': [base + '/{id}'], 'DELETE': [base + '/{id}'], 'GET': [base, base + '/{id}']}[method]
            else:
                targets = [path]
            for target in targets:
                target = re.sub(r'\{logo\|favicon\|invoice-logo\}', '{asset}', target)
                uri = next((u for mm, u, _, _ in route_patterns if mm == method and shape(u) == shape(target)), None)
                if uri is None or (method, uri) in seen or (method, uri) in SKIP:
                    continue
                seen.add((method, uri))
                endpoints.append({'section': section, 'sub': sub, 'method': method, 'uri': uri,
                                  'auth': auth, 'purpose': None if combined else purpose})

    missing = [(m, u) for m, u, _, _ in route_patterns if (m, u) not in seen and (m, u) not in SKIP]
    if missing:
        raise SystemExit('Add these to the README endpoint tables first:\n  '
                         + '\n  '.join(f'{m} /{u}' for m, u in missing))

    by_route = {}
    for c in captures:
        uri = route_for(c['method'], c['url'].split('?')[0].lstrip('/'))
        by_route.setdefault((c['method'], uri), []).append(c)

    spec_ops = {}
    for p, ops in spec['paths'].items():
        for method, op in ops.items():
            spec_ops[(method.upper(), shape('api' + p))] = op

    doc = []
    doc += ['# API reference', '',
            'Every endpoint of the ecommerce API, with the fields it accepts, the rules each field must',
            f'pass, and a real request and response. The examples were captured on {captured_on} by running',
            'the whole Postman collection against the demo data, so ids, numbers, dates and URLs will',
            'differ on your server. Endpoints are grouped as in the README.', '',
            '## Conventions', '',
            '- **Base URL**: `https://<api domain>/api/v1`. Locally `http://localhost:8000/api/v1`.',
            '- **Headers**: send `Accept: application/json` on every request and `Content-Type: application/json`',
            '  with a JSON body. Uploads are `multipart/form-data`.',
            '- **Signing in**: `Authorization: Bearer <token>`, using the token from login. "Auth: token" below',
            '  means it is required; "optional" means the endpoint also works for visitors.',
            '- **Visitor carts**: send `X-Cart-Token` (from the first `POST /cart/items`) on every cart call.',
            '- **Money** is an integer number of poisha (`125000` = ৳1,250.00). **Rates** are basis points',
            '  (`1500` = 15%).',
            '- **Pagination**: list endpoints marked _paginated_ take `page` (from 1) and `per_page` (default 25,',
            '  at most 100) and answer `{data, links, meta}`; `meta.last_page` and `links.next` say when to stop.',
            '- **Errors** always look like `{message, code, request_id, errors?}`. Branch on `code`; `errors`',
            '  appears on `422 VALIDATION_FAILED`, keyed by field. Every `code` is listed in the README.',
            '- **Required** column: "Yes" must be sent; "No" may be left out; a condition says when it is needed.',
            '  A nested field such as `address.line1` marked "Yes" is required whenever its parent is sent.',
            '  On `PUT` and `PATCH`, send only the fields you are changing unless a field says otherwise.',
            '']

    # contents
    def group_of(e):
        return f'{e["section"]} · {e["sub"]}' if e['sub'] else e['section']

    doc += ['## Contents', '']
    current = None
    for e in endpoints:
        if group_of(e) != current:
            current = group_of(e)
            doc.append(f'- **{current}**')
        doc.append(f'  - [`{e["method"]} /{e["uri"]}`](#{anchor(e["method"], e["uri"])})')
    doc.append('')

    # Each endpoint is one block: a rule above, its own heading, and a link back to
    # the contents below, so where one ends and the next begins is never in doubt.
    current = None
    for e in endpoints:
        method, uri = e['method'], e['uri']
        if group_of(e) != current:
            current = group_of(e)
            doc += ['', f'## {current}', '']

        shown_uri = '/' + uri
        doc += ['---', '', f'<a id="{anchor(method, uri)}"></a>', '', f'### `{method} {shown_uri}`', '']
        purpose = (e['purpose'] or summary_of(method, uri)).replace(' (see below)', '')
        if purpose:
            doc += [purpose.rstrip('.') + '.', '']
        auth = e['auth']
        if auth.startswith('`') and '.' in auth:
            doc.append(f'Auth: token with permission {auth}')
        elif auth == 'depends':
            doc.append('Auth: token; the permission depends on the step (see below)')
        else:
            doc.append(f'Auth: {auth.replace("–", "none")}')
        good, bad = pick(by_route.get((method, uri), []))
        paginated = bool(good and isinstance(good['response'], dict) and 'meta' in good['response'] and 'links' in good['response'])
        if paginated:
            doc[-1] += ' · _paginated_'
        doc.append('')

        if (method, uri) in ENDPOINT_NOTES:
            doc += [ENDPOINT_NOTES[(method, uri)], '']

        params = re.findall(r'\{([^}]+)\}', uri)
        if params:
            doc += ['Path: ' + ', '.join(f'`{p}`' + (f' ({PATH_NOTES[(uri, p)]})' if (uri, p) in PATH_NOTES else '') for p in params), '']

        qp = query_params(method, uri)
        if qp:
            doc += ['**Query parameters**', '', '| Query | Type | Notes |', '| --- | --- | --- |']
            doc += [f'| `{n}` | {t} | {"; ".join(notes)} |' if notes else f'| `{n}` | {t} | |' for n, t, notes in qp]
            doc.append('')

        table = field_table(method, uri)
        if table:
            # A GET has no body: what its form request checks arrives in
            # the query string.
            doc += ['**Query parameters**' if method == 'GET' else '**Body fields**', ''] + table + ['']

        if good:
            doc += example_block(good, 'Example')
        if bad and (not good or bad['response'] and bad['status'] in (409, 503)):
            doc += example_block(bad, 'Example error' if good else 'Example (not configured yet)')
        doc += [f'<sub>End of `{method} {shown_uri}` · [back to contents](#contents)</sub>', '']

    return '\n'.join(doc).rstrip() + '\n', len(endpoints)

