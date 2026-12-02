"""Generates postman/ecommerce-api.postman_collection.json.

Run it from the project root after adding or changing a route:

    python3 postman/build-collection.py

It reads `php artisan route:list --json` and **refuses to write the file if any
api/v1 route is not covered by a request**, printing what is missing. That is
the whole point of generating the collection rather than maintaining it by
hand: it cannot quietly fall behind the routes.

Adding a request: put a `req(...)` in the right `folder(...)`, with the body
the endpoint's FormRequest actually validates. `save(...)` captures a value
into a collection variable for later requests to use.
"""
import json, pathlib, re, subprocess, sys

CUSTOMER = "{{customer_token}}"
ADMIN = "{{admin_token}}"


def req(name, method, path, *, body=None, token=None, headers=None, query=None,
        tests=None, desc=None, formdata=None, prerequest=None):
    header = [{"key": "Accept", "value": "application/json"}]
    if body is not None:
        header.append({"key": "Content-Type", "value": "application/json"})
    if token:
        header.append({"key": "Authorization", "value": f"Bearer {token}"})
    for k, v in (headers or {}).items():
        header.append({"key": k, "value": v})

    raw = "{{base_url}}/" + path
    url = {"raw": raw, "host": ["{{base_url}}"], "path": path.split("/")}
    if query:
        url["query"] = [{"key": k, "value": str(v)} for k, v in query.items()]
        url["raw"] = raw + "?" + "&".join(f"{k}={v}" for k, v in query.items())

    item = {"name": name, "request": {"method": method, "header": header, "url": url}}
    if desc:
        item["request"]["description"] = desc
    if body is not None:
        item["request"]["body"] = {"mode": "raw",
                                   "raw": json.dumps(body, indent=2, ensure_ascii=False),
                                   "options": {"raw": {"language": "json"}}}
    if formdata:
        item["request"]["body"] = {"mode": "formdata", "formdata": formdata}
    events = []
    if prerequest:
        events.append({"listen": "prerequest", "script": {"type": "text/javascript", "exec": prerequest}})
    if tests:
        events.append({"listen": "test", "script": {"type": "text/javascript", "exec": tests}})
    if events:
        item["event"] = events
    item["_route"] = (method, path)
    return item


def folder(name, items, desc=None):
    f = {"name": name, "item": items}
    if desc:
        f["description"] = desc
    return f


def ok(code=200):
    return [f"pm.test('status {code}', () => pm.response.to.have.status({code}));"]


def save(var, path, code=200, extra=None):
    lines = [f"pm.test('status {code}', () => pm.response.to.have.status({code}));",
             f"pm.collectionVariables.set('{var}', pm.response.json(){path});"]
    for v, p in (extra or {}).items():
        lines.append(f"pm.collectionVariables.set('{v}', pm.response.json(){p});")
    return lines


file_field = lambda key="file": [{"key": key, "type": "file", "src": [],
                                  "description": "Choose a file in Postman."}]

items = []

# ═══════════════════════════════════════════════════════════ CUSTOMER
items.append(folder("00 · Start here", [
    req("Health", "GET", "api/v1/health", tests=ok(),
        desc="Is the API up? Deliberately unauthenticated: a monitor that needs a credential "
             "stops working exactly when it is most needed."),
    req("Public settings", "GET", "api/v1/settings", tests=ok(),
        desc="Store name, contact details, logo, and which payment methods are switched on."),
], desc=(
    "**Run the folders in order.** Each request saves what the next one needs - tokens, ids, "
    "the order number - into collection variables, so nothing is copied by hand.\n\n"
    "**Setup**\n"
    "```\nphp artisan serve\nphp artisan db:seed --class=DemoStoreSeeder\n"
    "php artisan queue:work    # only for report files and order emails\n```\n\n"
    "**Money** is an integer number of poisha: `230500` is ৳2,305.00. VAT rates are basis "
    "points: `1500` is 15%.\n\n"
    "**Payment** here is cash on delivery. SSLCommerz is wired but unconfigured, so it is "
    "simply not offered until credentials are set.\n\n"
    "**Errors** all look the same: `{message, code, request_id, errors?}`."
)))

items.append(folder("01 · Browse the shop", [
    req("Categories", "GET", "api/v1/categories", tests=ok(),
        desc="The visible tree with product counts, for the menu. Unlimited nesting."),
    req("One category", "GET", "api/v1/categories/fire-extinguishers", tests=ok(),
        desc="Breadcrumbs, subcategories, SEO fields and the VAT rate that applies."),
    req("Brands", "GET", "api/v1/brands", tests=ok()),
    req("One brand", "GET", "api/v1/brands/{{brand_slug}}", tests=ok(),
        desc="Set brand_slug first; the demo catalogue has no brands until you add one in "
             "folder 12."),
    req("Products", "GET", "api/v1/products", query={"per_page": 12}, tests=ok(),
        desc="Filters, all combinable: `category` (slug, includes subcategories), `brand`, "
             "`price_min`, `price_max`, `option[{option type id}][]=5kg`, `rating_min`, "
             "`in_stock=1`, `flag` (featured, trending, new_arrival, best_seller, on_sale), `q`. "
             "Sorts: newest, relevance, price_asc, price_desc, popular, best_selling, rating, name."),
    req("Products · search in Bangla", "GET", "api/v1/products", query={"q": "অগ্নি"}, tests=ok(),
        desc="Bangla search. Bangla digits (৫) match ASCII ones (5)."),
    req("Products · in stock, cheapest first", "GET", "api/v1/products",
        query={"in_stock": 1, "sort": "price_asc"}, tests=ok()),
    req("Filter counts", "GET", "api/v1/products/facets", tests=ok(),
        desc="How many products each filter would leave, for the sidebar."),
    req("Live search suggestions", "GET", "api/v1/products/suggest", query={"q": "fire"},
        tests=ok(), desc="Products, categories and brands for the search box."),
    req("Product page", "GET", "api/v1/products/{{product_slug}}",
        tests=save("variant_id", "['data']['variants'][0]['id']",
                   extra={"product_id": "['data']['id']"}),
        desc="Every variant priced. Saves the first variant id for the cart."),
    req("Related products", "GET", "api/v1/products/{{product_slug}}/related",
        query={"type": "related"}, tests=ok(), desc="`type`: related, cross_sell or upsell."),
    req("Product reviews", "GET", "api/v1/products/{{product_slug}}/reviews", tests=ok(),
        desc="Approved reviews only, with the star breakdown in `meta.summary`."),
    req("Home page", "GET", "api/v1/home", tests=ok(),
        desc="Every section the owner arranged, in order, in one call."),
    req("Footer pages", "GET", "api/v1/pages", tests=ok()),
    req("One page", "GET", "api/v1/pages/about-us", tests=ok()),
    req("FAQs", "GET", "api/v1/faqs", tests=ok()),
    req("Sitemap slugs", "GET", "api/v1/sitemap", query={"type": "products"}, tests=ok(),
        desc="`type`: products, categories, brands, pages. Paged with `page`."),
    req("Divisions", "GET", "api/v1/locations", tests=ok()),
    req("Districts of a division", "GET", "api/v1/locations", query={"parent_id": 1}, tests=ok()),
    req("Delivery zones", "GET", "api/v1/shipping/zones", tests=ok()),
    req("Track a view", "POST", "api/v1/track/view",
        body={"product_slug": "{{product_slug}}"}, tests=ok(204),
        desc="Counted after the response is sent. The visitor becomes a one-day hash; no "
             "address is stored."),
]))

items.append(folder("02 · Sign in & the account", [
    req("Sign in (seeded customer)", "POST", "api/v1/auth/login",
        body={"login": "customer@example.com", "password": "{{demo_password}}"},
        tests=save("customer_token", "['data']['token']['token']"),
        desc="`login` is an email address or a Bangladeshi mobile number. The seeded customer "
             "is already verified, so no code is needed."),
    req("Who am I", "GET", "api/v1/me", token=CUSTOMER, tests=ok(),
        desc="Profile, roles and every permission the account holds."),
    req("Change my name", "PUT", "api/v1/me", body={"name": "Rafi Ahmed"},
        token=CUSTOMER, tests=ok()),
    req("Register", "POST", "api/v1/auth/register",
        body={"name": "New Shopper", "login": "01911111111", "password": "Demo-Password-1!",
              "password_confirmation": "Demo-Password-1!"},
        tests=ok(202),
        desc="202 and a six digit code. With SMS_DRIVER=log the code goes to "
             "storage/logs/laravel.log."),
    req("Verify the code", "POST", "api/v1/auth/otp/verify",
        body={"login": "01911111111", "code": "123456", "purpose": "verify"}, tests=ok(),
        desc="Returns the first token. `123456` works locally while OTP_MASTER_CODE is set "
             "(mobile numbers only); otherwise use the code from the log."),
    req("Send the code again", "POST", "api/v1/auth/otp/resend",
        body={"login": "01911111111", "purpose": "verify"}, tests=ok(202),
        desc="Answers the same way whether or not that account exists."),
    req("Forgot password", "POST", "api/v1/auth/forgot-password",
        body={"login": "customer@example.com"}, tests=ok(202),
        desc="Identical answer for a known and an unknown address, so nobody can learn which "
             "addresses have accounts."),
    req("Reset it with the code", "POST", "api/v1/auth/reset-password",
        body={"login": "customer@example.com", "code": "000000",
              "password": "New-Password-1!", "password_confirmation": "New-Password-1!"},
        tests=ok()),
    req("Change my password", "PUT", "api/v1/auth/password",
        body={"current_password": "New-Password-1!", "password": "{{demo_password}}",
              "password_confirmation": "{{demo_password}}"},
        token=CUSTOMER, tests=ok(),
        desc="Sets the demo password back after the reset above. Skipped the reset? Then the "
             "current password is still {{demo_password}}, and the new one must differ.\n\n"
             "`current_password` is only required when the account has one - an account made "
             "through Google has none until it sets one here."),
    req("Sign in with Google", "POST", "api/v1/auth/google",
        body={"id_token": "the-id-token-from-google-identity-services"}, tests=ok(422),
        desc="The frontend gets the id token from Google and posts it here. Answers 503 if "
             "GOOGLE_CLIENT_ID is unset, and refuses tokens issued for any other client."),
    req("Change my email or mobile", "POST", "api/v1/me/contact",
        body={"login": "newaddress@example.com"}, token=CUSTOMER, tests=ok(202),
        desc="Sends a code to the new address; nothing changes until it is entered."),
    req("Confirm the change", "POST", "api/v1/me/contact/verify",
        body={"login": "newaddress@example.com", "code": "000000"}, token=CUSTOMER, tests=ok(),
        desc="Verifying a mobile number here is also what hands over any Buy Now orders placed "
             "with it."),
    req("My signed-in devices", "GET", "api/v1/auth/tokens", token=CUSTOMER,
        tests=save("token_id", "['data'][0]['id']")),
    req("Revoke one device", "DELETE", "api/v1/auth/tokens/{{token_id}}", token=CUSTOMER,
        tests=ok(204), desc="Revoking the token you are using signs you out immediately."),
    req("Sign out", "POST", "api/v1/auth/logout", token=CUSTOMER, tests=ok(204),
        desc="Run this last: it revokes {{customer_token}}. Sign in again to carry on."),
    req("Sign out everywhere", "POST", "api/v1/auth/logout-all", token=CUSTOMER, tests=ok(204)),
]))

items.append(folder("03 · Addresses", [
    req("My addresses", "GET", "api/v1/me/addresses", token=CUSTOMER,
        tests=save("address_id", "['data'][0]['id']",
                   extra={"district_id": "['data'][0]['district_id']"}),
        desc="Default first. Saves address_id and district_id for checkout."),
    req("Add one", "POST", "api/v1/me/addresses", token=CUSTOMER,
        body={"label": "Office", "name": "Rafi Ahmed", "phone": "01712345678",
              "district_id": "{{district_id}}", "area": "Motijheel",
              "line1": "Suite 9, 12/A Motijheel", "postcode": "1000"},
        tests=save("new_address_id", "['data']['id']", 201),
        desc="`district_id` is what the delivery charge is worked out from; the rest is free "
             "text, so an address with no postcode is not a problem. The first one saved "
             "becomes the default."),
    req("Edit it", "PUT", "api/v1/me/addresses/{{new_address_id}}", token=CUSTOMER,
        body={"label": "Work", "is_default_shipping": True}, tests=ok(),
        desc="Setting a new default clears the old one."),
    req("Delete it", "DELETE", "api/v1/me/addresses/{{new_address_id}}", token=CUSTOMER,
        tests=ok(204), desc="Past orders keep their own copy of the address, so nothing "
                            "already ordered changes."),
]))

items.append(folder("04 · Wishlist & recently viewed", [
    req("My wishlist", "GET", "api/v1/me/wishlist", token=CUSTOMER, tests=ok()),
    req("Save a product", "POST", "api/v1/me/wishlist",
        body={"product_id": "{{product_id}}"}, token=CUSTOMER, tests=ok(201),
        desc="Saving the same product twice is harmless."),
    req("Unsave it", "DELETE", "api/v1/me/wishlist/{{product_id}}", token=CUSTOMER, tests=ok(204)),
    req("Note a product as viewed", "POST", "api/v1/me/recently-viewed",
        body={"product_id": "{{product_id}}"}, token=CUSTOMER, tests=ok(204)),
    req("Recently viewed", "GET", "api/v1/me/recently-viewed", token=CUSTOMER, tests=ok(),
        desc="Hidden and deleted products drop out of the list."),
]))

items.append(folder("05 · Cart", [
    req("Add to cart (signed in)", "POST", "api/v1/cart/items",
        body={"variant_id": "{{variant_id}}", "quantity": 2}, token=CUSTOMER,
        tests=save("cart_item_id", "['data']['items'][0]['id']", 201),
        desc="What a shopper buys is a *variant*. Adding the same one again adds to its "
             "quantity. Refused if there is not enough stock."),
    req("View the cart", "GET", "api/v1/cart", token=CUSTOMER,
        query={"location_id": "{{district_id}}"}, tests=ok(),
        desc="Pass `location_id` (a district) to see the delivery charge in the totals. Each "
             "line says whether it is still available and whether its price has moved."),
    req("Change a quantity", "PATCH", "api/v1/cart/items/{{cart_item_id}}",
        body={"quantity": 3}, token=CUSTOMER, tests=ok()),
    req("Save a line for later", "POST", "api/v1/cart/items/{{cart_item_id}}/save-for-later",
        token=CUSTOMER, tests=ok(), desc="Kept, but out of the total."),
    req("Put it back", "POST", "api/v1/cart/items/{{cart_item_id}}/move-to-cart",
        token=CUSTOMER, tests=ok()),
    req("Apply a coupon", "PUT", "api/v1/cart/coupon", body={"code": "DEMO10"},
        token=CUSTOMER, tests=ok(),
        desc="DEMO10 is 10% off capped at ৳1,000; FLAT100 is ৳100 off orders over ৳1,000. "
             "A coupon that stops applying is set aside with a note in the cart, and refused "
             "outright at checkout."),
    req("Remove the coupon", "DELETE", "api/v1/cart/coupon", token=CUSTOMER, tests=ok()),
    req("Remove a line", "DELETE", "api/v1/cart/items/{{cart_item_id}}", token=CUSTOMER, tests=ok(),
        desc="Run this after checkout, or add the item again before folder 06."),
    req("Add to cart as a visitor", "POST", "api/v1/cart/items",
        body={"variant_id": "{{variant_id}}", "quantity": 1},
        tests=save("cart_token", "['data']['token']", 201),
        desc="No sign-in. The first call returns a `token`; send it back as `X-Cart-Token`."),
    req("The visitor's cart", "GET", "api/v1/cart",
        headers={"X-Cart-Token": "{{cart_token}}"}, tests=ok()),
    req("Claim it after signing in", "POST", "api/v1/cart/claim", token=CUSTOMER,
        headers={"X-Cart-Token": "{{cart_token}}"}, tests=ok(),
        desc="Folds the visitor's cart into the account's: quantities are added up and trimmed "
             "to what may be bought. Doing it twice changes nothing."),
    req("Report the cart (signed in)", "POST", "api/v1/incomplete-orders", token=CUSTOMER,
        body={"source": "cart", "items": [{"variant_id": "{{variant_id}}", "quantity": 2}]},
        tests=["pm.test('status 200 or 201', () => pm.expect(pm.response.code).to.be.oneOf([200, 201]));"],
        desc="So the shop can ring a customer who never checks out. Send it whenever the cart "
             "changes, with **everything** in it - each call replaces the products sent before. "
             "Who the customer is comes from the token: no user id in the body. 201 starts the "
             "record, 200 updates it; `items: []` (the cart emptied) removes it and answers 204. "
             "Checking out closes it as converted - folder 06 does."),
]))

items.append(folder("06 · Checkout · cash on delivery", [
    req("Quote", "POST", "api/v1/checkout/quote", body={"address_id": "{{address_id}}"},
        token=CUSTOMER, tests=ok(),
        desc="What the cart comes to, with the payment methods on offer. Nothing is written. "
             "Send `district_id` instead of `address_id` to price delivery without choosing "
             "an address. A visitor (no token) sends `X-Cart-Token` and `district_id`."),
    req("Place the order (COD)", "POST", "api/v1/checkout",
        body={"address_id": "{{address_id}}", "payment_method": "cod",
              "note": "Ring the bell"},
        token=CUSTOMER, headers={"Idempotency-Key": "{{checkout_key}}"},
        prerequest=["pm.collectionVariables.set('checkout_key', pm.variables.replaceIn('{{$guid}}'));"],
        tests=save("order_number", "['data']['number']", 201) +
             ["pm.test('cash orders start pending', () => "
              "pm.expect(pm.response.json().data.status).to.eql('pending'));"],
        desc="Every order starts **Pending**, whatever the payment method: staff confirm cash "
             "orders themselves.\n\nInstead of `address_id` you can type an address:\n"
             '```\n"address": {"name":"Rafi Ahmed","phone":"01712345678",\n'
             '  "line1":"House 12, Road 4","area":"Dhanmondi","district_id":{{district_id}}}\n```\n'
             "`payment_method`: `cod`, `bank_transfer`, or `sslcommerz` once it is configured.\n\n"
             "**Visitors** (no token, cart in `X-Cart-Token`) may check out too: they send `name`, "
             "`phone` (mobile), optional `email`, and a typed `address`; `address_id` is refused. "
             "Limited like Buy Now (per number and per address; a signed-in customer per account)."),
    req("Retry with the same key", "POST", "api/v1/checkout",
        body={"address_id": "{{address_id}}", "payment_method": "cod", "note": "Ring the bell"},
        token=CUSTOMER, headers={"Idempotency-Key": "{{checkout_key}}"},
        tests=ok(201) + ["pm.test('the same order, not a second one', () => "
                         "pm.expect(pm.response.json().data.number)"
                         ".to.eql(pm.collectionVariables.get('order_number')));"],
        desc="The same key as the order above, as an app sends after a dropped connection: "
             "it returns **that** order rather than placing a second one. The same key with a "
             "different order answers 409 IDEMPOTENCY_CONFLICT."),
]))

items.append(folder("07 · Buy Now · without an account", [
    req("Quote", "POST", "api/v1/buy-now/quote",
        body={"variant_id": "{{variant_id}}", "quantity": 1, "district_id": "{{district_id}}"},
        tests=ok()),
    req("Ask for an order code", "POST", "api/v1/orders/phone-code",
        body={"phone": "01812345678"}, tests=ok(),
        desc="Only needed while the public setting `order_phone_verification` is on: sends a code "
             "to the number (202), which the order then carries as `phone_code`. While it is off "
             "(as here) nothing is sent and `required` is false."),
    req("Order one item (COD)", "POST", "api/v1/buy-now",
        body={"variant_id": "{{variant_id}}", "quantity": 1, "name": "Walk-in Customer",
              "phone": "01812345678",
              "address": {"name": "Walk-in Customer", "phone": "01812345678",
                          "line1": "Shop 4, New Market", "area": "New Market",
                          "district_id": "{{district_id}}"},
              "payment_method": "cod", "customer_ip": "103.92.84.10"},
        tests=save("guest_order_number", "['data']['number']", 201),
        desc="No sign-in. The **mobile number is required**: it is how the shop confirms the "
             "order, how it is tracked, and how it joins an account later - but only once that "
             "account verifies the same number. `customer_ip` is the shopper's address as the "
             "frontend saw it. The shop's fake-order checks run first: CUSTOMER_BLOCKED (403), "
             "DUPLICATE_ORDER (409), DELIVERY_RISK_TOO_HIGH (403), PHONE_VERIFICATION_REQUIRED "
             "(422, send `phone_code`). The same applies to POST /checkout."),
    req("A visitor who never orders", "POST", "api/v1/incomplete-orders",
        body={"source": "buy_now", "phone": "01912345670", "name": "Nusrat Jahan",
              "email": "nusrat@example.com",
              "address": {"line1": "Flat 3B, Road 7", "area": "Uttara",
                          "district_id": "{{district_id}}"},
              "note": "Please call after 5pm",
              "items": [{"variant_id": "{{variant_id}}", "quantity": 1}]},
        tests=["pm.test('status 200 or 201', () => pm.expect(pm.response.code).to.be.oneOf([200, 201]));"],
        desc="Send once the visitor has typed a mobile number at checkout or on Buy Now, and "
             "again as they fill in more. The **mobile number is required** without a sign-in; "
             "everything else is optional and kept field by field - a field left out keeps what "
             "was sent before. One record per number per `source` (`cart` or `buy_now`). This "
             "visitor stops here, so the back office has somebody to ring (folder 16)."),
    req("Track it", "GET", "api/v1/orders/track",
        query={"number": "{{guest_order_number}}", "phone": "01812345678"}, tests=ok(),
        desc="A wrong pair answers 404 exactly as an unknown order does, so the endpoint "
             "cannot be used to find out who shops here."),
    req("Pay for it online (retry)", "POST", "api/v1/orders/{{guest_order_number}}/pay",
        body={"phone": "01812345678"}, tests=ok(409),
        desc="Starts or restarts an online payment and returns `gateway_url`. A cash order "
             "answers 409 PAYMENT_NOT_PAYABLE - there is nothing to pay online."),
]))

items.append(folder("08 · My orders", [
    req("My orders", "GET", "api/v1/me/orders", token=CUSTOMER, tests=ok()),
    req("One order", "GET", "api/v1/me/orders/{{order_number}}", token=CUSTOMER, tests=ok(),
        desc="With its timeline. Orders are addressed by their number, never by a row id."),
    req("Invoice (PDF)", "GET", "api/v1/me/orders/{{order_number}}/invoice",
        token=CUSTOMER, tests=ok(),
        desc="A real PDF; Bangla renders with its conjuncts joined. Use Postman's "
             "'Save response to file'."),
    req("Cancel it", "POST", "api/v1/me/orders/{{order_number}}/cancel",
        body={"reason": "Ordered the wrong size"}, token=CUSTOMER, tests=ok(),
        desc="Only while Pending or Confirmed; the stock goes back on the shelf. Skip this if "
             "you want to walk the order through the back office in folder 15."),
]))

items.append(folder("09 · My reviews", [
    req("What can I review?", "GET", "api/v1/me/reviewable-items", token=CUSTOMER,
        tests=save("reviewable_product_id", "['data'][0]['product_id']"),
        desc="A reminder list: things from **delivered** orders the customer has not reviewed "
             "yet, one per product. Any product on sale can be reviewed, bought or not."),
    req("Upload a photo", "POST", "api/v1/me/reviews/photos", token=CUSTOMER,
        formdata=file_field(), tests=ok(201),
        desc="JPEG, PNG or WebP. Send the returned id in `photo_ids` below."),
    req("Write a review", "POST", "api/v1/me/reviews", token=CUSTOMER,
        body={"product_id": "{{reviewable_product_id}}",
              "rating": 5, "comment": "Solid build, arrived the next day."},
        tests=save("review_id", "['data']['id']", 201),
        desc="Any registered customer, any product on sale, once per product - a second one is "
             "409 REVIEW_EXISTS. Stars alone are fine. Held for approval, so it will not appear "
             "at once. Limited to 10 an hour per account."),
    req("My reviews", "GET", "api/v1/me/reviews", token=CUSTOMER, tests=ok(),
        desc="Approved or not, with the reason if one was turned down."),
    req("Change it", "PUT", "api/v1/me/reviews/{{review_id}}", token=CUSTOMER,
        body={"rating": 4, "comment": "Good, though the bracket was fiddly."}, tests=ok(),
        desc="Only while it is still waiting. Once approved it is the shop's copy too."),
    req("Take it back", "DELETE", "api/v1/me/reviews/{{review_id}}", token=CUSTOMER, tests=ok(204)),
]))

items.append(folder("10 · Contact & newsletter", [
    req("Send a message", "POST", "api/v1/contact",
        body={"name": "Curious Visitor", "phone": "01911112222",
              "subject": "Do you deliver to Khulna?", "message": "Asking before I order."},
        tests=ok(201),
        desc="Needs an email address or a mobile number - a message nobody can answer helps "
             "nobody. `website` is a honeypot and must stay empty."),
    req("Send a B2B request (quotation)", "POST", "api/v1/business-applications",
        formdata=[{"key": "contact_name", "value": "Abdur Rahman", "type": "text"},
                  {"key": "business_name", "value": "Rahman Safety Traders", "type": "text"},
                  {"key": "email", "value": "rahman@example.com", "type": "text"},
                  {"key": "phone", "value": "01712345678", "type": "text"},
                  {"key": "product_ids[]", "value": "{{product_id}}", "type": "text"},
                  {"key": "interested_in", "value": "Also 100 M10 nuts; delivery to Gazipur", "type": "text"},
                  {"key": "message", "value": "Needed before the end of December.", "type": "text"}]
                 + file_field("attachments[]"),
        tests=ok(201),
        desc="Anybody, signed in or not (a signed-in customer's request is linked to their "
             "account). One multipart form. Required: `contact_name`, `phone`, and `product_ids[]` "
             "(up to 20 shop products) and/or `interested_in`. Optional: `business_name` (company), "
             "`email`, `brand_id` (no longer on the form), `message`, and up to 5 files as `attachments[]` - PDF, DOC, "
             "DOCX, JPG, PNG or WebP, 10 MB each. A second request from a mobile number whose first "
             "is still open is 409 BUSINESS_APPLICATION_EXISTS. `website` is a honeypot. Five an "
             "hour per address."),
    req("Join the mailing list", "POST", "api/v1/newsletter/subscribe",
        body={"email": "reader@example.com"},
        tests=ok(202), desc="Answers the same way whether or not the address was already on it."),
    req("Leave it", "POST", "api/v1/newsletter/unsubscribe",
        body={"token": "the-token-from-the-email-footer"}, tests=ok(),
        desc="Works from the token alone: an unsubscribe link that asks people to sign in is "
             "an unsubscribe link that does not work."),
]))

items.append(folder("11 · Payment callbacks (SSLCommerz)", [
    req("Success", "POST", "api/v1/payments/sslcommerz/success",
        body={"tran_id": "260920-XXXXX-ABC123", "val_id": "the-validation-id"}, tests=ok(303),
        desc="**The gateway calls these, not your frontend.** Listed so you can see what they "
             "do.\n\nNothing in the request is trusted: only `tran_id` and `val_id` are read, "
             "and the gateway's validation API is then asked what really happened. The order "
             "is confirmed only if it says VALID, about this transaction, for an amount equal "
             "to the order total, in the order's currency. Then the shopper is redirected "
             "(303) to APP_FRONTEND_URL/checkout/payment?status=…"),
    req("Failed", "POST", "api/v1/payments/sslcommerz/fail",
        body={"tran_id": "260920-XXXXX-ABC123", "error": "Card declined"}, tests=ok(303),
        desc="The order stays open, so the shopper can try again."),
    req("Cancelled", "POST", "api/v1/payments/sslcommerz/cancel",
        body={"tran_id": "260920-XXXXX-ABC123"}, tests=ok(303)),
    req("IPN", "POST", "api/v1/payments/sslcommerz/ipn",
        body={"tran_id": "260920-XXXXX-ABC123", "val_id": "the-validation-id"}, tests=ok(),
        desc="The gateway's own server calling this one. **This is the one that matters**: a "
             "shopper who closes the tab after paying never reaches the success URL. Register "
             "it in the SSLCommerz merchant panel."),
]))

# ═══════════════════════════════════════════════════════════ ADMIN
items.append(folder("12 · Back office · sign in, settings, media", [
    req("Sign in (owner)", "POST", "api/v1/auth/login",
        body={"login": "{{admin_email}}", "password": "{{admin_password}}"},
        tests=save("admin_token", "['data']['token']['token']"),
        desc="The super administrator the seeder created. Put ADMIN_PASSWORD in the "
             "environment first."),
    req("Store settings", "GET", "api/v1/admin/settings", token=ADMIN, tests=ok()),
    req("Change them", "PUT", "api/v1/admin/settings", token=ADMIN,
        body={"store_name": "Demo Safety Store", "store_phone": "+8801700000000",
              "default_vat_rate_bp": 1500, "vat_on_shipping": False,
              "cod_enabled": True, "bank_transfer_enabled": True,
              "low_stock_threshold": 5, "order_payment_timeout_minutes": 30},
        tests=ok(),
        desc="Send only what changes. Gateway credentials are **not** here - they live in the "
             "environment, out of reach of staff."),
    req("Couriers", "GET", "api/v1/admin/couriers", token=ADMIN,
        tests=save("courier_webhook_secret", "['data'][0]['webhook']['secret']"),
        desc="Steadfast, Pathao and RedX, each with its keys masked to the last four characters, "
             "whether it is switched on, test mode, and the webhook address and secret to paste "
             "into the courier's merchant panel."),
    req("Set up Steadfast", "PUT", "api/v1/admin/couriers/steadfast", token=ADMIN,
        body={"is_enabled": True,
              "credentials": {"api_key": "your-steadfast-api-key", "secret_key": "your-steadfast-secret-key"}},
        tests=ok(),
        desc="Keys are write-only: leave one out, or send it empty, to keep the saved one. A courier "
             "can only be switched on once every key it needs is in."),
    req("Set up Pathao (test mode)", "PUT", "api/v1/admin/couriers/pathao", token=ADMIN,
        body={"is_sandbox": True,
              "credentials": {"client_id": "your-client-id", "client_secret": "your-client-secret",
                              "username": "merchant@example.com", "password": "merchant-password"},
              "options": {"store_id": 1}},
        tests=ok(),
        desc="Pathao also needs the pickup store it collects from - see the next requests for "
             "the list. Left switched off here."),
    req("Check the keys", "POST", "api/v1/admin/couriers/redx/check", token=ADMIN, tests=ok(409),
        desc="Makes one harmless request to the courier with the saved keys. With real keys: "
             "200 and `\"RedX accepted the keys.\"`, or 502 COURIER_REQUEST_FAILED with the "
             "courier's reason. RedX has no keys here, so this is 409 COURIER_UNAVAILABLE."),
    req("Pickup stores at the courier", "GET", "api/v1/admin/couriers/redx/stores", token=ADMIN,
        tests=ok(409),
        desc="For choosing the default pickup store. Asks the courier, so it needs its keys: "
             "409 COURIER_UNAVAILABLE here."),
    req("Order settings", "PUT", "api/v1/admin/settings", token=ADMIN,
        body={"duplicate_order_block": False, "duplicate_order_minutes": 15,
              "courier_protection": False, "courier_min_success_rate": 50, "courier_min_parcels": 3},
        tests=ok(),
        desc="The fake-order switches. `order_phone_verification` and `order_confirmation_sms` "
             "are refused (422) until an SMS provider is connected. Courier protection uses only "
             "this shop's own orders, and only once a number has `courier_min_parcels` finished "
             "parcels."),
    req("Replace the logo", "POST", "api/v1/admin/settings/assets/logo", token=ADMIN,
        formdata=file_field(), tests=ok(),
        desc="`logo`, `favicon` or `invoice-logo`. System files stay on the API's own storage."),
    req("Upload an image", "POST", "api/v1/admin/media", token=ADMIN,
        formdata=file_field() + [{"key": "alt", "value": "Fire extinguisher", "type": "text"}],
        tests=save("media_id", "['data']['id']", 201),
        desc="Upload first, then send the returned id with whatever it belongs to. JPEG, PNG "
             "or WebP; stored as resized WebP copies (thumb 200, card 600, full 1600). "
             "Anything nothing claims within a day is deleted."),
    req("Delete an image", "DELETE", "api/v1/admin/media/{{media_id}}", token=ADMIN, tests=ok(204)),
]))

items.append(folder("13 · Back office · catalogue", [
    req("Brands", "GET", "api/v1/admin/brands", token=ADMIN, tests=ok()),
    req("Create a brand", "POST", "api/v1/admin/brands", token=ADMIN,
        body={"name": "Firex", "description": "Extinguishers and blankets.", "is_active": True},
        tests=save("brand_id", "['data']['id']", 201,
                   extra={"brand_slug": "['data']['slug']"})),
    req("One brand", "GET", "api/v1/admin/brands/{{brand_id}}", token=ADMIN, tests=ok()),
    req("Edit it", "PUT", "api/v1/admin/brands/{{brand_id}}", token=ADMIN,
        body={"description": "Fire safety equipment since 1998.", "sort_order": 1}, tests=ok()),
    req("Delete it", "DELETE", "api/v1/admin/brands/{{brand_id}}", token=ADMIN, tests=ok(204),
        desc="Refused with 409 while products still point at it."),

    req("Categories", "GET", "api/v1/admin/categories", token=ADMIN,
        tests=save("category_id", "['data'][0]['id']"),
        desc="The whole tree, including inactive branches."),
    req("Create a category", "POST", "api/v1/admin/categories", token=ADMIN,
        body={"name": "Hose reels", "parent_id": "{{category_id}}", "vat_rate_bp": 1500,
              "is_active": True},
        tests=save("new_category_id", "['data']['id']", 201),
        desc="Nesting is unlimited. `vat_rate_bp` is inherited from the parent when left out."),
    req("One category", "GET", "api/v1/admin/categories/{{new_category_id}}", token=ADMIN, tests=ok()),
    req("Edit it", "PUT", "api/v1/admin/categories/{{new_category_id}}", token=ADMIN,
        body={"description": "Wall mounted hose reels."}, tests=ok()),
    req("Move it", "PUT", "api/v1/admin/categories/{{new_category_id}}/move", token=ADMIN,
        body={"parent_id": None, "position": 0}, tests=ok(),
        desc="`parent_id: null` makes it a top-level category. Making a category its own "
             "descendant is refused."),
    req("Delete it", "DELETE", "api/v1/admin/categories/{{new_category_id}}", token=ADMIN,
        tests=ok(204), desc="Refused while it holds products or subcategories."),

    req("Option types", "GET", "api/v1/admin/option-types", token=ADMIN,
        tests=save("option_type_id", "['data'][0]['id']"),
        desc="Size, Weight, Volume - the kinds of choice a product can offer."),
    req("Create one", "POST", "api/v1/admin/option-types", token=ADMIN,
        body={"name": "Length"}, tests=save("new_option_type_id", "['data']['id']", 201)),
    req("Rename it", "PUT", "api/v1/admin/option-types/{{new_option_type_id}}", token=ADMIN,
        body={"name": "Length (m)"}, tests=ok()),
    req("Delete it", "DELETE", "api/v1/admin/option-types/{{new_option_type_id}}", token=ADMIN,
        tests=ok(204), desc="Refused while a product uses it."),

    req("Products", "GET", "api/v1/admin/products", token=ADMIN, tests=ok(),
        desc="Includes drafts and hidden products, unlike the storefront. Filters: q, status, "
             "category_id (main or \"also show in\", subcategories included), brand_id, stock, flag."),
    req("Create a product (sold in sizes)", "POST", "api/v1/admin/products", token=ADMIN,
        body={"name": "Fire Blanket", "category_id": "{{category_id}}",
              "short_description": "Glass fibre, for kitchen fires.",
              "description": "<p>Pull the tabs and smother the flames.</p>",
              "status": "active", "option_type_id": "{{option_type_id}}",
              "variants": [
                  {"value": "1", "unit": "m", "sku": "FB-1M", "price": 125000,
                   "cost_price": 80000, "stock": 30, "weight_grams": 900},
                  {"value": "1.8", "unit": "m", "sku": "FB-18M", "price": 195000,
                   "cost_price": 130000, "stock": 18, "weight_grams": 1500}]},
        tests=save("new_product_id", "['data']['id']", 201),
        desc="For a product sold in one form: leave out `option_type_id` and send a single "
             "variant with no `value`. Prices are poisha and **exclude VAT**. `category_id` is the "
             "main category (VAT, breadcrumb, reports); optional `additional_category_ids` (up to 10) "
             "also lists the product under those categories. Several options (Color x Size, up to 3): send "
             "`options` [{option_type_id, values:[{value, unit, image_id}]}] instead of `option_type_id`, and give "
             "each variant `values` (one per option, in order) instead of `value`/`unit`."),
    req("One product", "GET", "api/v1/admin/products/{{new_product_id}}", token=ADMIN, tests=ok(),
        desc="Returns the same shape PUT accepts, so an edit form fills from one and posts to "
             "the other."),
    req("Edit it", "PUT", "api/v1/admin/products/{{new_product_id}}", token=ADMIN,
        body={"is_featured": True, "short_description": "Glass fibre. Now on the home page."},
        tests=ok(),
        desc="Sending `variants` replaces the whole set; variants left out are deleted (or "
             "deactivated if an order references them)."),
    req("Change its status", "PATCH", "api/v1/admin/products/{{new_product_id}}/status",
        body={"status": "hidden"}, token=ADMIN, tests=ok(),
        desc="`draft`, `active` or `hidden`."),
    req("Duplicate it", "POST", "api/v1/admin/products/{{new_product_id}}/duplicate",
        token=ADMIN, tests=ok(201),
        desc="A copy as a draft, with fresh SKUs and zero stock."),
    req("Link related products", "PUT", "api/v1/admin/products/{{new_product_id}}/links",
        body={"related": ["{{product_id}}"], "cross_sell": [], "upsell": []},
        token=ADMIN, tests=ok()),
    req("Delete it", "DELETE", "api/v1/admin/products/{{new_product_id}}", token=ADMIN,
        tests=ok(204), desc="Marked deleted, not erased; its SKUs are free to use again."),
    req("Bulk change", "POST", "api/v1/admin/products/bulk", token=ADMIN,
        body={"action": "flag", "ids": ["{{product_id}}"], "flag": "featured", "value": True},
        tests=ok(),
        desc="`action`: status, flag, price, stock, delete - up to 500 products at a time.\n\n"
             "`flag` is `featured`, `trending`, `new_arrival` or `best_seller` (without the "
             "`is_` prefix the column has). `price` and `stock` take `mode` (set/add/percent) "
             "and `value`.\n\nDeleting also needs products.delete; changing stock needs "
             "inventory.adjust."),
    req("Bulk image upload", "POST", "api/v1/admin/products/images/bulk", token=ADMIN,
        formdata=[{"key": "files[]", "type": "file", "src": [],
                   "description": "Name each file after its SKU: FE-ABC-1KG.jpg, FE-ABC-1KG_2.jpg"}],
        tests=ok(), desc="Matched to variants by the SKU in the filename."),
    req("Import template", "GET", "api/v1/admin/product-imports/template", token=ADMIN,
        query={"format": "xlsx"}, tests=ok(),
        desc="A blank file with the headers and two example rows."),
    req("Import a spreadsheet", "POST", "api/v1/admin/product-imports", token=ADMIN,
        formdata=file_field(), tests=save("import_id", "['data']['id']", 202),
        desc="CSV or XLSX, **in taka not poisha** because people edit them by hand. Runs in "
             "the background; needs a queue worker."),
    req("How the import went", "GET", "api/v1/admin/product-imports/{{import_id}}", token=ADMIN,
        tests=ok(), desc="Progress and every refused row with its line number."),
    req("Export the catalogue", "GET", "api/v1/admin/products/export", token=ADMIN,
        query={"format": "xlsx"}, tests=ok(),
        desc="An export can be edited and imported straight back."),
]))

items.append(folder("14 · Back office · inventory", [
    req("Stock levels", "GET", "api/v1/admin/inventory", query={"status": "low"},
        token=ADMIN, tests=ok(), desc="`status`: out, low or in. Also q, category_id, sort."),
    req("Summary", "GET", "api/v1/admin/inventory/summary", token=ADMIN, tests=ok(),
        desc="Units on hand, stock value at cost, and how many are low or out."),
    req("Stock history", "GET", "api/v1/admin/inventory/movements", token=ADMIN, tests=ok(),
        desc="Every change with what caused it: an opening count, a purchase, an adjustment, "
             "an import, a sale, a cancellation or a return."),
    req("Correct the stock", "POST", "api/v1/admin/inventory/adjustments", token=ADMIN,
        body={"variant_id": "{{variant_id}}", "mode": "set", "quantity": 25,
              "note": "Counted on the shelf"},
        tests=ok(),
        desc="`set` means this is the new figure; `add` is a correction and may be negative. "
             "Stock can never go below zero."),
    req("Deliveries received", "GET", "api/v1/admin/inventory/purchases", token=ADMIN, tests=ok()),
    req("Record a delivery", "POST", "api/v1/admin/inventory/purchases", token=ADMIN,
        body={"reference_no": "INV-8821", "supplier_name": "Firex Bangladesh",
              "received_on": "2026-09-20", "update_cost_price": True,
              "items": [{"variant_id": "{{variant_id}}", "quantity": 20, "unit_cost": 61000}]},
        tests=save("purchase_id", "['data']['id']", 201),
        desc="Adds the stock and, with `update_cost_price`, moves the variant's cost - which "
             "is what the margin in the reports is worked out from."),
    req("One delivery", "GET", "api/v1/admin/inventory/purchases/{{purchase_id}}",
        token=ADMIN, tests=ok()),
]))

items.append(folder("15 · Back office · orders", [
    req("Orders", "GET", "api/v1/admin/orders", token=ADMIN,
        tests=save("order_id", "['data'][0]['id']"),
        desc="Filters: status, payment_status, payment_method, source (`staff` = placed from the "
             "admin panel), placed_by (staff id), handled_by (staff id), customer_id, zone_id, "
             "from, to, `product` (name or SKU on the order), `courier`, and `q` (order number, "
             "mobile number or name). Each row carries its `shipment` (courier, consignment, "
             "tracking code, state) once it has one."),
    req("Create Order · search products", "GET", "api/v1/admin/orders/variants", query={"q": "extinguisher"},
        token=ADMIN, tests=ok(),
        desc="Needs `orders.create`. Up to 20 options on sale whose product name or SKU matches `q`, "
             "with today's price, stock and the quantities allowed."),
    req("Create Order · totals", "POST", "api/v1/admin/orders/quote",
        body={"items": [{"variant_id": "{{variant_id}}", "quantity": 2}], "phone": "01712345678",
              "district_id": "{{district_id}}", "shipping_charge": 0},
        token=ADMIN, tests=ok(),
        desc="The totals as the order takes shape, and `customer`: the registered account the "
             "mobile number (or email) belongs to, or null for a guest order. `shipping_charge` "
             "replaces the zone's delivery charge (0 = free)."),
    req("Create Order · place it", "POST", "api/v1/admin/orders",
        body={"items": [{"variant_id": "{{variant_id}}", "quantity": 1}], "name": "Rafi Ahmed",
              "phone": "01712345678",
              "address": {"line1": "House 12, Road 4", "area": "Dhanmondi", "district_id": "{{district_id}}"},
              "payment_method": "cod", "note": "Ordered on WhatsApp"},
        headers={"Idempotency-Key": "{{$guid}}"}, token=ADMIN,
        tests=save("staff_order_id", "['data']['id']", 201),
        desc="An order taken by phone, Facebook or WhatsApp, placed for the customer: on their "
             "account when the number or email is theirs, a guest order otherwise. `source` is "
             "`staff` and `placed_by` names who placed it. Send `payment_status` `paid`, or "
             "`partially_paid` with `amount`, when the customer has already paid (that confirms it)."),
    req("Orders placed by staff", "GET", "api/v1/admin/orders",
        query={"source": "staff"}, token=ADMIN, tests=ok()),
    req("Only the ones waiting", "GET", "api/v1/admin/orders", query={"status": "pending"},
        token=ADMIN, tests=ok()),
    req("Order summary", "GET", "api/v1/admin/orders/summary",
        query={"from": "2026-10-01", "to": "2026-10-31"}, token=ADMIN, tests=ok(),
        desc="Counts for a period: total orders, orders at each step, orders at each payment "
             "status, and sales (count, amount, average, in poisha). `from` and `to` are dates, "
             "both included; leave out `from` for all time. Sales leave out cancelled, returned "
             "and refunded orders."),
    req("One order", "GET", "api/v1/admin/orders/{{order_id}}", token=ADMIN,
        tests=save("admin_order_number", "['data']['number']"),
        desc="Its lines, history, payments, and `allowed_transitions` - where it may go next "
             "and which permission each step needs."),
    req("Confirm it", "POST", "api/v1/admin/orders/{{order_id}}/status",
        body={"status": "confirmed", "note": "Confirmed by phone"}, token=ADMIN, tests=ok(),
        desc="Pending → Confirmed → Processing → Packed → Shipped → Delivered. Cancelling and "
             "putting on hold are allowed up to Packed; Returned and Refunded follow delivery."),
    req("Record an advance", "POST", "api/v1/admin/orders/{{order_id}}/payment",
        body={"payment_status": "partially_paid", "amount": 10000, "note": "৳100 advance by bKash"},
        token=ADMIN, tests=ok(),
        desc="Part of the money taken up front. `amount` is everything received so far, in "
             "poisha - more than 0 and less than the total; send it again to correct or top it "
             "up. The order's `totals.amount_paid` and `totals.amount_due` follow, and a courier "
             "booked afterwards collects only what is due. Confirms an order that is still waiting."),
    req("Record the cash", "POST", "api/v1/admin/orders/{{order_id}}/payment",
        body={"payment_status": "paid", "note": "Cash on delivery collected"}, token=ADMIN, tests=ok(),
        desc="`payment_status` is `paid` (the default when left out), `partially_paid` (with "
             "`amount`) or `unpaid`. Recording payment on an order that is still waiting confirms "
             "it as well."),
    req("Take the payment back", "POST", "api/v1/admin/orders/{{order_id}}/payment",
        body={"payment_status": "unpaid", "note": "Recorded on the wrong order"}, token=ADMIN, tests=ok(),
        desc="A payment recorded by mistake can be undone at any time. The order keeps its "
             "status; the change and the note go in the activity log."),
    req("Change the delivery address", "PATCH", "api/v1/admin/orders/{{order_id}}/address",
        body={"name": "Rafi Ahmed", "phone": "01712345678",
              "address": {"line1": "Flat 3B, Zindabazar Road", "area": "Zindabazar",
                          "district_id": "{{district_id}}", "postcode": "3100"}},
        token=ADMIN, tests=ok(),
        desc="When the customer rings with a new address. Requires `orders.update`; works at "
             "any point in the order's life. The receiver's name, phone and whole address are "
             "replaced; the customer's own contact details stay. A district in another delivery "
             "zone recalculates the delivery charge, its VAT and the total - unless "
             "`keep_delivery_charge` is true, or `delivery.charge_locked` is (booked with a "
             "courier, shipped or over, or paid). Logged in the activity log as `order_address`."),
    req("Record it again", "POST", "api/v1/admin/orders/{{order_id}}/payment",
        body={"payment_status": "paid"}, token=ADMIN, tests=ok()),
    req("Processing", "POST", "api/v1/admin/orders/{{order_id}}/status",
        body={"status": "processing"}, token=ADMIN, tests=ok()),
    req("Put it on hold", "POST", "api/v1/admin/orders/{{order_id}}/status",
        body={"status": "on_hold", "note": "Waiting for the customer to confirm the address"},
        token=ADMIN, tests=ok(),
        desc="Allowed from Pending, Confirmed, Processing or Packed. While held, "
             "`allowed_transitions` offers only the step it was held at, and Cancelled."),
    req("Take it off hold", "POST", "api/v1/admin/orders/{{order_id}}/status",
        body={"status": "processing", "note": "Address confirmed"}, token=ADMIN, tests=ok(),
        desc="Back to the step it was held at - here, Processing. Any other step is 409."),
    req("Packed", "POST", "api/v1/admin/orders/{{order_id}}/status",
        body={"status": "packed"}, token=ADMIN, tests=ok()),
    req("Couriers to ship with", "GET", "api/v1/admin/couriers/available", token=ADMIN, tests=ok(),
        desc="The couriers that are switched on and set up, with the place fields each needs "
             "(`area_fields`). Never shows a key; needs only `orders.fulfil`."),
    req("A courier's places", "GET", "api/v1/admin/couriers/steadfast/areas", token=ADMIN, tests=ok(),
        desc="Steadfast reads the address as written, so its list is empty. Pathao: no filter for "
             "cities, `city_id` for zones, `zone_id` for areas. RedX: one list, searched with `q`."),
    req("Send it with a courier", "POST", "api/v1/admin/orders/{{order_id}}/shipment", token=ADMIN,
        body={"courier": "pathao", "city_id": 1, "zone_id": 298, "weight_kg": 1.2, "note": "Call before coming"},
        tests=ok(409),
        desc="Books the packed order with the courier and marks it Shipped (201, the order with "
             "its `shipment`). `cod_amount` (poisha) defaults to the whole order unless paid. "
             "Pathao is switched off in this collection, so this is 409 COURIER_UNAVAILABLE; a "
             "courier refusal is 502 COURIER_REQUEST_FAILED with its reason, and the order stays packed."),
    req("Ask the courier now", "POST", "api/v1/admin/orders/{{order_id}}/shipment/sync", token=ADMIN,
        tests=ok(404),
        desc="Instead of waiting for the webhook. 404 here: this order was not booked with a courier."),
    req("Fraud-check services", "GET", "api/v1/admin/fraud-providers", token=ADMIN, tests=ok(),
        desc="The settings screen for the Fraud check button's service (FraudChecker). Like the "
             "couriers: `credentials` lists the fields to ask for - `api_url` (shown in full, with a "
             "`default` to prefill) and `api_key` (`preview` masked; never shown again). Needs `fraud.view`."),
    req("Set up FraudChecker", "PUT", "api/v1/admin/fraud-providers/fraudchecker", token=ADMIN,
        body={"is_enabled": False, "credentials": {"api_url": "https://fraudchecker.link/api/v1/qc/",
                                                 "api_key": "fraudchecker-api-key"}}, tests=ok(),
        desc="Saves the API URL (must be https; the field's `default` is FraudChecker's usual address) "
             "and the API key (encrypted). An empty or missing field keeps the saved value; "
             "`is_enabled: true` is refused (422) until both are in, and switching one service on "
             "switches the others off. Left off here, so the button below still answers 503. "
             "Needs `fraud.update`."),
    req("Fraud check tab", "GET", "api/v1/admin/orders/{{order_id}}/fraud-check", token=ADMIN,
        tests=ok(),
        desc="For the order's mobile number: this shop's delivery history (`shop`), any blocked or "
             "trusted rule, what courier protection would decide (`checkout`), and the addresses the "
             "order came from. Needs `fraud.view`."),
    req("Ask the fraud-check provider", "POST", "api/v1/admin/orders/{{order_id}}/fraud-check/provider",
        token=ADMIN, tests=ok(503),
        desc="The tab's button: asks FraudChecker and adds its figures under `provider`: `total`, "
             "`delivered`, `returned`, `success_rate` (whole percent, null with no parcels), its own "
             "`risk` wording (\"Low Risk\") and `couriers` [{name, total, delivered, returned}]. "
             "Each press is one paid lookup and is logged. 503 FRAUD_CHECK_UNAVAILABLE while no "
             "service is switched on, or with FraudChecker's own reason when it refuses or does not answer."),
    req("Check any number", "GET", "api/v1/admin/fraud-check", query={"phone": "01812345678"},
        token=ADMIN, tests=ok(), desc="The same check without an order; `provider=1` asks the provider too."),
    req("Block a number", "POST", "api/v1/admin/contact-rules", token=ADMIN,
        body={"type": "phone", "value": "01999999999", "rule": "blocked", "reason": "Fake orders"},
        tests=save("contact_rule_id", "['data']['id']", 201),
        desc="`type` phone or ip; `rule` blocked or trusted (phone only). A blocked number or "
             "address cannot order at all; a trusted number skips the duplicate and delivery "
             "checks. Setting a rule on a value that has one replaces it (200). Needs `fraud.update`."),
    req("Trust it instead", "POST", "api/v1/admin/contact-rules", token=ADMIN,
        body={"type": "phone", "value": "01999999999", "rule": "trusted", "reason": "Called, genuine"},
        tests=ok()),
    req("Blocked and trusted", "GET", "api/v1/admin/contact-rules", token=ADMIN, tests=ok(),
        desc="Filters: `type`, `rule`, `q`."),
    req("Remove the rule", "DELETE", "api/v1/admin/contact-rules/{{contact_rule_id}}", token=ADMIN, tests=ok(204)),
    req("Scan to return", "POST", "api/v1/admin/returns/scan",
        body={"number": "{{guest_order_number}}", "note": "Customer refused"}, token=ADMIN, tests=ok(409),
        desc="The returns tab: a **shipped or delivered** order becomes Returned and its stock goes "
             "back; its parcel stops being tracked. Needs `orders.refund`. The order scanned here is "
             "still pending, so this answers 409 INVALID_ORDER_TRANSITION."),
    req("Courier webhook", "POST", "api/v1/couriers/steadfast/webhook/{{courier_webhook_secret}}",
        body={"notification_type": "delivery_status", "consignment_id": 1424107, "status": "delivered"},
        tests=ok(202),
        desc="Called by the courier's server, not the frontend. Only the parcel's reference is read; "
             "the courier's API is then asked where it really is. 202 whether or not the parcel is known."),
    req("Scan to shipping", "POST", "api/v1/admin/shipments/scan",
        body={"number": "{{admin_order_number}}"}, token=ADMIN, tests=ok(201),
        desc="The shipment screen's scanner: `number` is what the invoice barcode carries. Only a "
             "**packed** order. With `courier` it is booked with that courier (Steadfast at once; "
             "Pathao and RedX first answer 200 `result: needs_area` with the fields to send back, "
             "e.g. `city_id`/`zone_id`); without one, as here, it is shipped by hand. Answers 201 "
             "`result: shipped` with the order. Needs `orders.fulfil`."),
    req("Delivered", "POST", "api/v1/admin/orders/{{order_id}}/status",
        body={"status": "delivered"}, token=ADMIN, tests=ok(),
        desc="A delivered order puts its products on the customer's \"rate what you bought\" list - folder 09."),
    req("An impossible step", "POST", "api/v1/admin/orders/{{order_id}}/status",
        body={"status": "pending"}, token=ADMIN, tests=ok(409),
        desc="409 INVALID_ORDER_TRANSITION. An order cannot go backwards."),
    req("Invoice (PDF)", "GET", "api/v1/admin/orders/{{order_id}}/invoice", token=ADMIN, tests=ok()),
    req("Invoices for several orders (PDF)", "POST", "api/v1/admin/orders/invoices", token=ADMIN,
        body={"ids": ["{{order_id}}"]}, tests=ok(),
        desc="Up to 100 order ids in the body (`{\"ids\": [12, 15, 18]}`), one PDF with as many compact "
             "invoices to an A4 page as fit; an invoice is never split across pages. "
             "See API_CHANGES_2026-11-29.md."),
    req("Refunds on this order", "GET", "api/v1/admin/orders/{{order_id}}/refunds",
        token=ADMIN, tests=ok(), desc="And what is left that could be refunded."),
    req("Refund some of it", "POST", "api/v1/admin/orders/{{order_id}}/refunds", token=ADMIN,
        body={"amount": 40000, "reason": "One item returned"}, tests=ok(409),
        desc="Goes back through the gateway the money came in by, so a **cash order answers "
             "409** - there is nothing to refund through SSLCommerz. Leave `amount` out to "
             "refund whatever is left."),
]))

items.append(folder("16 · Back office · customers", [
    req("Customers", "GET", "api/v1/admin/customers", query={"sort": "spent"}, token=ADMIN,
        tests=save("customer_id", "['data'][0]['id']"),
        desc="Shoppers only - staff live under /staff. `q` searches name, email and mobile; "
             "`sort`: spent, orders, newest."),
    req("One customer", "GET", "api/v1/admin/customers/{{customer_id}}", token=ADMIN, tests=ok(),
        desc="With their addresses and what they have spent."),
    req("Rename or deactivate", "PUT", "api/v1/admin/customers/{{customer_id}}", token=ADMIN,
        body={"name": "Rafi Ahmed", "is_active": True}, tests=ok(),
        desc="Deliberately short: the email address, mobile number and password are the "
             "customer's own. Deactivating revokes their tokens at once."),
    req("Find the shopper from folder 02", "GET", "api/v1/admin/customers",
        query={"q": "01911111111"}, token=ADMIN,
        tests=save("spare_customer_id", "['data'][0]['id']")),
    req("Delete a customer", "DELETE", "api/v1/admin/customers/{{spare_customer_id}}",
        token=ADMIN, tests=ok(204),
        desc="Their orders stay - those are the shop's records too - but stop naming an "
             "account. Deletes the shopper registered in folder 02, so the demo customer "
             "survives for the next run."),
    req("Incomplete orders", "GET", "api/v1/admin/incomplete-orders", token=ADMIN,
        query={"status": "open"}, tests=save("incomplete_order_id", "['data'][0]['id']"),
        desc="Carts and Buy Now forms never ordered, most recently active first, to ring and make "
             "the sale. `contact` is who to call: what they typed, else their account's details. "
             "`customer` is the account (null for a visitor), `items` what they nearly bought. "
             "Filters: `status` (open, contacted, converted), `source` (cart, buy_now), "
             "`logged_in`, `from`, `to`, `q` (name, mobile, email). `meta.statuses` counts each "
             "status. Needs `incomplete-orders.view`."),
    req("One incomplete order", "GET", "api/v1/admin/incomplete-orders/{{incomplete_order_id}}",
        token=ADMIN, tests=ok()),
    req("Record the call", "PATCH", "api/v1/admin/incomplete-orders/{{incomplete_order_id}}",
        body={"status": "contacted", "admin_note": "Will order on Friday"}, token=ADMIN, tests=ok(),
        desc="`contacted` (or back to `open`) and/or an internal note; who called and when are "
             "kept. `converted` is set only by the customer placing the order, and a converted "
             "one's status no longer changes. Needs `incomplete-orders.update`."),
    req("Correct the customer's details", "PATCH", "api/v1/admin/incomplete-orders/{{incomplete_order_id}}",
        body={"name": "Nusrat Jahan", "phone": "01912345670", "email": None,
              "address": {"line1": "Flat 3B, Road 7, Sector 4", "area": "Uttara",
                          "district_id": "{{district_id}}", "postcode": "1230"},
              "note": "Call before delivery"},
        token=ADMIN, tests=ok(),
        desc="After the call, put right what the customer typed: `name`, `phone`, `email`, "
             "`address` (`line1`, `line2`, `area`, `district_id`, `postcode`) and their `note`. "
             "Only fields sent change; `null` clears one. Refused once it is an order. Needs "
             "`incomplete-orders.update`."),
    req("Complete it as an order", "POST", "api/v1/admin/incomplete-orders/{{incomplete_order_id}}/complete",
        token=ADMIN, tests=ok(201),
        desc="Places the order for the customer: cash on delivery, today's prices, the delivery "
             "charge for the district, stock held, customer notified - then it is in the order "
             "list as Pending like any other. Needs a name, mobile number, address line and "
             "district. Only a blocked number is refused (CUSTOMER_BLOCKED, 403); the repeat-order, "
             "delivery-history and phone-code checks are skipped. A product off sale gives "
             "VARIANT_UNAVAILABLE (422); a second call INCOMPLETE_ORDER_CONVERTED (409). Answers "
             "the incomplete order, now `converted`, with `order` {id, number}. Needs "
             "`incomplete-orders.update`."),
    req("Business applications", "GET", "api/v1/admin/business-applications", token=ADMIN,
        tests=save("business_application_id", "['data'][0]['id']"),
        desc="From the wholesale form, newest first. `status` (new, contacted, approved, rejected) "
             "and `q` (business, contact, mobile, trade licence no.) filter; `meta.new` counts "
             "the ones nobody has looked at."),
    req("One application", "GET", "api/v1/admin/business-applications/{{business_application_id}}",
        token=ADMIN, tests=save("business_document_id", "['data']['documents'][0]['id']"),
        desc="With its documents, each with a back-office `url` - there is no public link."),
    req("Open a document", "GET",
        "api/v1/admin/business-applications/{{business_application_id}}/documents/{{business_document_id}}",
        token=ADMIN, tests=ok(),
        desc="The file itself, shown inline (image or PDF). Needs the token and "
             "`business-applications.view`; every opening is in the activity log."),
    req("Record progress", "PUT", "api/v1/admin/business-applications/{{business_application_id}}",
        body={"status": "contacted", "admin_note": "Called, sending a price list"}, token=ADMIN, tests=ok(),
        desc="Status and/or an internal note the applicant never sees. Approving is only a label "
             "until business accounts exist."),
    req("Delete an application", "DELETE", "api/v1/admin/business-applications/{{business_application_id}}",
        token=ADMIN, tests=ok(204),
        desc="Soft-deletes the application and erases its documents for good."),
]))

items.append(folder("17 · Back office · discounts", [
    req("Coupons", "GET", "api/v1/admin/coupons", token=ADMIN, tests=ok(),
        desc="`status`: active, scheduled, expired, used_up."),
    req("Create one", "POST", "api/v1/admin/coupons", token=ADMIN,
        body={"code": "EID25", "type": "percent", "value": 2500, "max_discount": 150000,
              "min_purchase": 200000, "per_user_limit": 1, "usage_limit": 500,
              "is_active": True},
        tests=save("coupon_id", "['data']['id']", 201),
        desc="`type`: percent (value in basis points, 2500 = 25%) or fixed (value in poisha). "
             "Per-customer limits count the account **and** the mobile number, so a guest "
             "cannot dodge them."),
    req("One coupon", "GET", "api/v1/admin/coupons/{{coupon_id}}", token=ADMIN, tests=ok()),
    req("Edit it", "PUT", "api/v1/admin/coupons/{{coupon_id}}", token=ADMIN,
        body={"is_active": False}, tests=ok()),
    req("Delete it", "DELETE", "api/v1/admin/coupons/{{coupon_id}}", token=ADMIN, tests=ok(204)),
    req("Flash sales", "GET", "api/v1/admin/flash-sales", token=ADMIN, tests=ok()),
    req("Create one", "POST", "api/v1/admin/flash-sales", token=ADMIN,
        body={"title": "Weekend sale", "starts_at": "2026-09-21T00:00:00+06:00",
              "ends_at": "2026-09-23T23:59:59+06:00", "is_active": True,
              "items": [{"variant_id": "{{variant_id}}", "sale_price": 79000}]},
        tests=save("flash_sale_id", "['data']['id']", 201),
        desc="Prices a variant while it runs. A sale price above the shelf price is ignored."),
    req("One flash sale", "GET", "api/v1/admin/flash-sales/{{flash_sale_id}}", token=ADMIN, tests=ok()),
    req("Edit it", "PUT", "api/v1/admin/flash-sales/{{flash_sale_id}}", token=ADMIN,
        body={"items": [{"variant_id": "{{variant_id}}", "sale_price": 75000}]}, tests=ok(),
        desc="Sending `items` replaces them all. The change shows on the shop at once."),
    req("Delete it", "DELETE", "api/v1/admin/flash-sales/{{flash_sale_id}}", token=ADMIN, tests=ok(204)),
]))

items.append(folder("18 · Back office · delivery", [
    req("Zones", "GET", "api/v1/admin/shipping-zones", token=ADMIN,
        tests=save("zone_id", "['data'][0]['id']")),
    req("Create one", "POST", "api/v1/admin/shipping-zones", token=ADMIN,
        body={"name": "Chattogram", "type": "outside_city", "rate_basis": "weight",
              "delivery_days_min": 2, "delivery_days_max": 4, "free_above": 800000,
              "rates": [{"range_from": 0, "range_to": 1000, "charge": 9000},
                        {"range_from": 1001, "charge": 13000, "per_extra_kg": 2000}]},
        tests=save("new_zone_id", "['data']['id']", 201),
        desc="`rate_basis`: flat, weight (ranges in grams, plus per_extra_kg) or order_value "
             "(ranges in poisha). Attach districts with `location_ids`; anywhere uncovered "
             "falls to the default zone."),
    req("One zone", "GET", "api/v1/admin/shipping-zones/{{new_zone_id}}", token=ADMIN, tests=ok()),
    req("Edit it", "PUT", "api/v1/admin/shipping-zones/{{new_zone_id}}", token=ADMIN,
        body={"rates": [{"range_from": 0, "charge": 10000}]}, tests=ok(),
        desc="Sending `rates` replaces them all."),
    req("Give a product its own delivery charge", "PUT", "api/v1/admin/products/{{product_id}}", token=ADMIN,
        body={"shipping_charges": [{"zone_id": "{{new_zone_id}}", "charge": 30000}],
              "shipping_charge_per_piece": True},
        tests=ok(),
        desc="For heavy or bulky items. In each zone listed the product pays its own `charge` (poisha) instead of "
             "the zone's rate: times the quantity when `shipping_charge_per_piece` is true, otherwise once. The rest "
             "of the cart still pays the zone's normal rate, and the two are added. A zone's `free_above` waives only "
             "the normal part. A zone left out uses its normal rate; `[]` removes them all; left out of the "
             "request, they are kept."),
    req("Delete it", "DELETE", "api/v1/admin/shipping-zones/{{new_zone_id}}", token=ADMIN, tests=ok(204)),
]))

items.append(folder("19 · Back office · reviews", [
    req("Enter a review", "POST", "api/v1/admin/reviews", token=ADMIN,
        body={"product_id": "{{product_id}}", "reviewer_name": "Rahim Uddin", "rating": 5,
              "comment": "Bought two for the office. Easy to mount."},
        tests=ok(201),
        desc="Needs `reviews.create`. Published at once under `reviewer_name` (shown shortened, "
             "\"Rahim U.\", like every review) and counted in the rating. On the storefront it "
             "looks exactly like a customer's; `source: store` is visible to staff only. Attach "
             "photos with `photo_ids` from POST /admin/media."),
    req("Moderation queue", "GET", "api/v1/admin/reviews", query={"status": "pending"},
        token=ADMIN, tests=ok(),
        desc="Default is pending. Also rating, product_id, is_hidden, is_featured, q. "
             "`meta.pending` is the badge count."),
    req("One review", "GET", "api/v1/admin/reviews/{{review_id}}", token=ADMIN, tests=ok()),
    req("Approve it", "POST", "api/v1/admin/reviews/{{review_id}}/approve", token=ADMIN, tests=ok(),
        desc="Now it shows on the product page and counts towards the star rating."),
    req("Turn it down", "POST", "api/v1/admin/reviews/{{review_id}}/reject", token=ADMIN,
        body={"reason": "Contains a phone number"}, tests=ok()),
    req("Edit what it says", "PUT", "api/v1/admin/reviews/{{review_id}}", token=ADMIN,
        body={"comment": "Solid build, arrived the next day."}, tests=ok(),
        desc="Marked as edited by the shop; the original wording stays in the activity log."),
    req("Take it down", "POST", "api/v1/admin/reviews/{{review_id}}/hide", token=ADMIN, tests=ok(),
        desc="Reversible, and not the same as rejecting it."),
    req("Put it back", "DELETE", "api/v1/admin/reviews/{{review_id}}/hide", token=ADMIN, tests=ok()),
    req("Feature it on the home page", "POST", "api/v1/admin/reviews/{{review_id}}/feature",
        token=ADMIN, tests=ok(), desc="Only a review the shop is actually showing can be featured."),
    req("Unfeature it", "DELETE", "api/v1/admin/reviews/{{review_id}}/feature", token=ADMIN, tests=ok()),
    req("Delete it", "DELETE", "api/v1/admin/reviews/{{review_id}}", token=ADMIN, tests=ok(204),
        desc="Needs reviews.delete, which is a separate permission from moderating."),
]))

items.append(folder("20 · Back office · home page & banners", [
    req("Sections", "GET", "api/v1/admin/home-sections", token=ADMIN,
        tests=save("section_id", "['data'][0]['id']")),
    req("Kinds of section", "GET", "api/v1/admin/home-sections/types", token=ADMIN, tests=ok(),
        desc="What the editor offers and what each kind needs, so the list is not hard-coded "
             "in the frontend."),
    req("Add a hand-picked row", "POST", "api/v1/admin/home-sections", token=ADMIN,
        body={"type": "custom", "title": "Our recommendations",
              "item_ids": ["{{product_id}}"], "position": 1, "settings": {"limit": 8}},
        tests=save("new_section_id", "['data']['id']", 201),
        desc="`custom` takes products, `categories` and `brands` take those; the automatic "
             "kinds (featured, best_sellers, flash_sale…) take none. `category` needs "
             "`settings.category_id` and takes `settings.mode`: latest, best_selling, popular, "
             "rating, discounted."),
    req("One section", "GET", "api/v1/admin/home-sections/{{new_section_id}}", token=ADMIN, tests=ok()),
    req("Edit it", "PUT", "api/v1/admin/home-sections/{{new_section_id}}", token=ADMIN,
        body={"title": "Picked for you", "is_active": True}, tests=ok(),
        desc="Sending `item_ids` replaces what it holds. The type cannot change."),
    req("Reorder the page", "PUT", "api/v1/admin/home-sections/reorder", token=ADMIN,
        body={"ids": ["{{new_section_id}}", "{{section_id}}"]}, tests=ok(),
        desc="Send every section id in the order they should appear."),
    req("Remove a section", "DELETE", "api/v1/admin/home-sections/{{new_section_id}}",
        token=ADMIN, tests=ok(204)),
    req("Banners", "GET", "api/v1/admin/banners", token=ADMIN, tests=ok(),
        desc="Including scheduled and expired ones. `type`: slider or offer."),
    req("Upload the banner picture", "POST", "api/v1/admin/media", token=ADMIN,
        formdata=file_field() + [{"key": "alt", "value": "Eid sale", "type": "text"}],
        tests=save("banner_image_id", "['data']['id']", 201),
        desc="An image belongs to one thing, so the banner needs its own upload."),
    req("Create one", "POST", "api/v1/admin/banners", token=ADMIN,
        body={"type": "slider", "title": "Eid sale", "subtitle": "Up to 40% off",
              "button_label": "Shop now", "link_url": "https://example.com/offers",
              "image_id": "{{banner_image_id}}", "position": 0, "is_active": True,
              "starts_at": None, "ends_at": None},
        tests=save("banner_id", "['data']['id']", 201),
        desc="`starts_at`/`ends_at` schedule it, so a sale banner appears on its own."),
    req("Edit it", "PUT", "api/v1/admin/banners/{{banner_id}}", token=ADMIN,
        body={"title": "Eid sale — final days"}, tests=ok()),
    req("Delete it", "DELETE", "api/v1/admin/banners/{{banner_id}}", token=ADMIN, tests=ok(204)),
]))

items.append(folder("21 · Back office · pages, FAQs, messages", [
    req("Pages", "GET", "api/v1/admin/pages", token=ADMIN, tests=ok()),
    req("Write one", "POST", "api/v1/admin/pages", token=ADMIN,
        body={"title": "Terms & conditions", "content": "<p>Written in the back office.</p>",
              "is_active": True},
        tests=save("page_id", "['data']['id']", 201),
        desc="The slug comes from the title unless you send one. HTML is sanitised on the way "
             "in: a script tag would run in a customer's browser."),
    req("One page", "GET", "api/v1/admin/pages/{{page_id}}", token=ADMIN, tests=ok()),
    req("Edit it", "PUT", "api/v1/admin/pages/{{page_id}}", token=ADMIN,
        body={"content": "<p>Updated terms.</p>"}, tests=ok(),
        desc="Changing the slug breaks any link already pointing at it."),
    req("Delete it", "DELETE", "api/v1/admin/pages/{{page_id}}", token=ADMIN, tests=ok(204)),
    req("FAQs", "GET", "api/v1/admin/faqs", token=ADMIN, tests=ok()),
    req("Add one", "POST", "api/v1/admin/faqs", token=ADMIN,
        body={"question": "How long does delivery take?",
              "answer": "<p>1-2 days inside Dhaka, 3-5 days elsewhere.</p>",
              "group": "Delivery", "position": 0, "is_active": True},
        tests=save("faq_id", "['data']['id']", 201),
        desc="`group` puts it under a heading on the shop."),
    req("Edit it", "PUT", "api/v1/admin/faqs/{{faq_id}}", token=ADMIN,
        body={"position": 1}, tests=ok()),
    req("Delete it", "DELETE", "api/v1/admin/faqs/{{faq_id}}", token=ADMIN, tests=ok(204)),
    req("The inbox", "GET", "api/v1/admin/contact-messages", token=ADMIN,
        tests=save("message_id", "['data'][0]['id']"),
        desc="`unread=1` for the ones nobody has opened. `meta.unread` is the badge count."),
    req("Read one", "GET", "api/v1/admin/contact-messages/{{message_id}}", token=ADMIN, tests=ok(),
        desc="Opening it marks it read."),
    req("Mark it answered", "POST", "api/v1/admin/contact-messages/{{message_id}}/replied",
        token=ADMIN, tests=ok(),
        desc="Replying happens by email or phone, outside the API; this records that somebody "
             "dealt with it."),
    req("Delete it", "DELETE", "api/v1/admin/contact-messages/{{message_id}}", token=ADMIN,
        tests=ok(204)),
]))

items.append(folder("22 · Back office · newsletter", [
    req("Subscribers", "GET", "api/v1/admin/newsletter/subscribers", token=ADMIN, tests=ok(),
        desc="`subscribed=0` shows the ones who have left. The unsubscribe token is never "
             "returned."),
    req("Campaigns", "GET", "api/v1/admin/newsletter/campaigns", token=ADMIN, tests=ok()),
    req("Write one", "POST", "api/v1/admin/newsletter/campaigns", token=ADMIN,
        body={"subject": "Eid offers", "body": "Up to 40% off this week."},
        tests=save("campaign_id", "['data']['id']", 201),
        desc="Send `scheduled_at` to schedule it instead of leaving it a draft."),
    req("One campaign", "GET", "api/v1/admin/newsletter/campaigns/{{campaign_id}}",
        token=ADMIN, tests=ok()),
    req("Edit it", "PUT", "api/v1/admin/newsletter/campaigns/{{campaign_id}}", token=ADMIN,
        body={"subject": "Eid offers — this week only"}, tests=ok(),
        desc="Only until it goes out: a sent campaign is the record of what people were sent."),
    req("Send it", "POST", "api/v1/admin/newsletter/campaigns/{{campaign_id}}/send",
        token=ADMIN, tests=ok(),
        desc="Queued in chunks of 200, skipping anyone who has unsubscribed. Watch `sent_count` "
             "climb. Needs a queue worker."),
    req("Write a draft to delete", "POST", "api/v1/admin/newsletter/campaigns", token=ADMIN,
        body={"subject": "Draft to delete", "body": "Never sent."},
        tests=save("draft_campaign_id", "['data']['id']", 201)),
    req("Delete a draft", "DELETE", "api/v1/admin/newsletter/campaigns/{{draft_campaign_id}}",
        token=ADMIN, tests=ok(204),
        desc="Only drafts and scheduled campaigns can be deleted; a sent one answers "
             "409 CONFLICT."),
]))

items.append(folder("23 · Back office · dashboard, reports, log", [
    req("Dashboard", "GET", "api/v1/admin/dashboard", token=ADMIN, tests=ok(),
        query={"limit": 8},
        desc="Sales, visitors, the queues waiting for staff, the chart, low stock, the best-selling "
             "products (`top_products`, with image and slug) and the districts most orders go to "
             "(`top_districts`, with division, orders, sales and share %). Revenue excludes VAT and "
             "excludes cancelled, returned and refunded orders. `from` and `to` set the period; the "
             "default is the last 30 days. `limit` (1-20, default 8) sets the length of both lists."),
    req("Which reports exist", "GET", "api/v1/admin/reports", token=ADMIN, tests=ok()),
    req("Sales by day", "GET", "api/v1/admin/reports/sales", token=ADMIN,
        query={"from": "2026-09-01", "to": "2026-09-30"}, tests=ok(),
        desc="Every report returns `columns`, `rows` and `totals`, so one table component "
             "renders all of them."),
    req("Sales by product", "GET", "api/v1/admin/reports/product", token=ADMIN, tests=ok()),
    req("Stock on hand", "GET", "api/v1/admin/reports/inventory", token=ADMIN, tests=ok()),
    req("Customers", "GET", "api/v1/admin/reports/customer", token=ADMIN, tests=ok()),
    req("Orders", "GET", "api/v1/admin/reports/order", token=ADMIN, tests=ok(),
        desc="The one report that includes cancelled and refunded orders - it is what people "
             "reconcile against."),
    req("Coupon use", "GET", "api/v1/admin/reports/coupon", token=ADMIN, tests=ok()),
    req("VAT collected", "GET", "api/v1/admin/reports/tax", token=ADMIN, tests=ok(),
        desc="Per rate, from the rates the orders recorded - not from today's category "
             "settings, which may have changed since."),
    req("Revenue by month", "GET", "api/v1/admin/reports/revenue", token=ADMIN, tests=ok()),
    req("Ask for a file", "POST", "api/v1/admin/reports/sales/exports", token=ADMIN,
        body={"format": "xlsx", "from": "2026-09-01", "to": "2026-09-30"},
        tests=save("export_id", "['data']['id']", 202),
        desc="`format`: xlsx, csv or pdf. Queued - needs a queue worker."),
    req("Is it ready?", "GET", "api/v1/admin/report-exports", token=ADMIN, tests=ok()),
    req("Download it", "GET", "api/v1/admin/report-exports/{{export_id}}/download",
        token=ADMIN, tests=ok(),
        desc="Money in the file is **taka, not poisha**, because a person opens it. Files are "
             "deleted after seven days."),
    req("Activity log", "GET", "api/v1/admin/activity-log", query={"log": "admin"},
        token=ADMIN, tests=ok(),
        desc="Streams: admin, account, security, system. Each admin entry carries the before "
             "and after of what changed. Filters: event, causer_id, subject_type, from, to, q."),
    req("Everything that happened to one order", "GET",
        "api/v1/admin/activity-log/order/{{order_id}}", token=ADMIN, tests=ok(),
        desc="Records go by short type: `order`, `user` (customers and staff), `product`, "
             "`category`, `coupon`... - the same name entries show as `subject.type`. A class "
             "name such as App\\Models\\Order is still accepted."),
]))

items.append(folder("24 · Back office · roles & staff", [
    req("Permission catalogue", "GET", "api/v1/permissions", token=ADMIN, tests=ok(),
        desc="Every permission, grouped by back office page. This is what the role editor is "
             "built from - permissions are fixed in code, roles are not."),
    req("Roles", "GET", "api/v1/roles", token=ADMIN, tests=ok(), desc="With holder counts."),
    req("Create a role", "POST", "api/v1/roles", token=ADMIN,
        body={"name": "Packer", "permissions": ["orders.view", "orders.fulfil"]},
        tests=save("role_id", "['data']['id']", 201),
        desc="The owner cuts roles at runtime. Nobody can grant a permission they do not hold "
             "themselves."),
    req("One role", "GET", "api/v1/roles/{{role_id}}", token=ADMIN, tests=ok()),
    req("Re-cut it", "PUT", "api/v1/roles/{{role_id}}", token=ADMIN,
        body={"name": "Packer", "permissions": ["orders.view", "orders.fulfil", "inventory.view"]},
        tests=ok()),
    req("Staff", "GET", "api/v1/staff", token=ADMIN, tests=ok()),
    req("Add a member of staff", "POST", "api/v1/staff", token=ADMIN,
        body={"name": "Shop Assistant", "email": "assistant@example.com",
              "password": "Demo-Password-1!", "role": "Packer", "is_active": True},
        tests=save("staff_id", "['data']['id']", 201),
        desc="Staff hold exactly one role. Changing somebody's role additionally needs "
             "roles.assign - managing a colleague and deciding what they may do are separate "
             "responsibilities."),
    req("One member of staff", "GET", "api/v1/staff/{{staff_id}}", token=ADMIN, tests=ok()),
    req("What they have done", "GET", "api/v1/staff/{{staff_id}}/activity-log", token=ADMIN,
        query={"log": "admin"}, tests=ok(),
        desc="Their activity log, newest first and paged like every list. Takes the log's "
             "`log`, `event`, `from`, `to` and `q` filters; `meta.events` lists only what this "
             "person has caused. Needs activity-log.view, not just staff.view."),
    req("Update them", "PUT", "api/v1/staff/{{staff_id}}", token=ADMIN,
        body={"is_active": False}, tests=ok(),
        desc="Deactivating takes effect on their very next request, not when their token "
             "expires."),
    req("Remove them", "DELETE", "api/v1/staff/{{staff_id}}", token=ADMIN, tests=ok(204)),
    req("Delete the role", "DELETE", "api/v1/roles/{{role_id}}", token=ADMIN, tests=ok(204),
        desc="Refused while anybody still holds it."),
]))

items.append(folder("25 · Back office · accounting", [
    req("Summary cards", "GET", "api/v1/admin/accounting/summary", token=ADMIN,
        query={"preset": "this_month"}, tests=ok(),
        desc="The cards: sales, costs, profit, margins and averages, each `{value, previous, change, "
             "change_percent}` against the same-length period before. Period: `preset` (today, "
             "yesterday, this_week, last_week, last_7_days, this_month, last_month, last_30_days, "
             "this_year, last_year, all_time) or `from`/`to` (YYYY-MM-DD). `basis`: delivered "
             "(default - a sale counts the day it is delivered) or placed. Money in poisha. "
             "`missing_costs` says how much of the sales had no cost price. ACCOUNTING_API.md "
             "explains every figure."),
    req("Summary, counted by the day ordered", "GET", "api/v1/admin/accounting/summary", token=ADMIN,
        query={"preset": "all_time", "basis": "placed"}, tests=ok()),
    req("Chart points", "GET", "api/v1/admin/accounting/timeline", token=ADMIN,
        query={"preset": "last_30_days", "basis": "placed", "group": "day"}, tests=ok(),
        desc="One point per day, week, month or year (`group`; left out, it follows the length "
             "of the period), with empty buckets filled in. Each: revenue, cost of goods, gross "
             "profit, courier charges, expenses, net profit, orders. A day grouping covers at most "
             "366 days (422 otherwise)."),
    req("Profit by product", "GET", "api/v1/admin/accounting/breakdown", token=ADMIN,
        query={"preset": "all_time", "basis": "placed", "by": "product", "sort": "profit", "limit": 10},
        tests=ok(),
        desc="`by`: product, category, payment_method, source, district or expense_category. "
             "`sort`: sales (default), profit, cost, quantity, orders. Past `limit` (1-100, default "
             "10) the rest are added up in `others`, so a pie chart still adds up to the whole."),
    req("Revenue by payment method", "GET", "api/v1/admin/accounting/breakdown", token=ADMIN,
        query={"preset": "all_time", "basis": "placed", "by": "payment_method"}, tests=ok()),
    req("Money in and owed", "GET", "api/v1/admin/accounting/cash", token=ADMIN,
        query={"preset": "this_month"}, tests=ok(),
        desc="What the period's sales billed, collected and still owe, per payment method; what is "
             "owed on every order still in progress right now (not shipped, with the courier, "
             "delivered but unpaid); refunds paid and online payments received in the period."),
    req("Stock bought and on the shelf", "GET", "api/v1/admin/accounting/stock", token=ADMIN,
        query={"preset": "this_month"}, tests=ok()),
    req("Profit and loss", "GET", "api/v1/admin/accounting/profit-and-loss", token=ADMIN,
        query={"preset": "this_year", "basis": "placed"}, tests=ok(),
        desc="The statement, line by line, with the previous period alongside. Each line's `kind` "
             "(amount, deduction, subtotal, total, memo) says how to show it."),
    req("Profit and loss as Excel", "GET", "api/v1/admin/accounting/profit-and-loss", token=ADMIN,
        query={"preset": "this_year", "basis": "placed", "format": "xlsx"}, tests=ok(),
        desc="`format`: xlsx, csv or pdf. The file comes straight back - no queue - in taka."),
    req("Expense categories", "GET", "api/v1/admin/accounting/expense-categories", token=ADMIN,
        tests=save("expense_category_id", "['data'][0]['id']"),
        desc="Seven to start with (Rent, Salaries, Marketing, Packaging, Utilities, Transport, "
             "Other), each with how many expenses it holds and what they add up to."),
    req("Add a category", "POST", "api/v1/admin/accounting/expense-categories", token=ADMIN,
        body={"name": "Internet & phone", "description": "Broadband and mobile bills"},
        tests=save("new_expense_category_id", "['data']['id']", 201),
        desc="Names are unique among the live categories. Needs `accounting.create`."),
    req("Rename it", "PUT", "api/v1/admin/accounting/expense-categories/{{new_expense_category_id}}",
        token=ADMIN, body={"name": "Internet"}, tests=ok()),
    req("Enter an expense", "POST", "api/v1/admin/accounting/expenses", token=ADMIN,
        body={"expense_category_id": "{{expense_category_id}}", "amount": 2500000,
              "spent_on": "2026-11-01",
              "description": "Shop rent, November", "paid_via": "Bank transfer", "reference": "RENT-11"},
        tests=save("expense_id", "['data']['id']", 201),
        desc="`amount` in poisha (৳25,000 here), `spent_on` today or earlier. Courier charges for "
             "parcels booked through a courier are counted from the booking - do not enter them "
             "here too. Needs `accounting.create`."),
    req("Expenses", "GET", "api/v1/admin/accounting/expenses", token=ADMIN,
        query={"from": "2026-11-01", "to": "2026-11-30"}, tests=ok(),
        desc="Newest first. Filters: `from`, `to`, `category_id`, `q`. `meta.total_amount` adds up "
             "everything the filters match."),
    req("One expense", "GET", "api/v1/admin/accounting/expenses/{{expense_id}}", token=ADMIN, tests=ok()),
    req("Correct it", "PUT", "api/v1/admin/accounting/expenses/{{expense_id}}", token=ADMIN,
        body={"amount": 2600000}, tests=ok(), desc="Any field on its own. Needs `accounting.update`."),
    req("Delete it", "DELETE", "api/v1/admin/accounting/expenses/{{expense_id}}", token=ADMIN,
        tests=ok(204), desc="Needs `accounting.delete`."),
    req("Delete the category", "DELETE", "api/v1/admin/accounting/expense-categories/{{new_expense_category_id}}",
        token=ADMIN, tests=ok(204),
        desc="Leaves the list; expenses already under it keep it and keep counting."),
]))

# ═══════════════════════════════════════════════════════════ coverage check
covered = set()
def walk(nodes):
    for n in nodes:
        if "item" in n:
            walk(n["item"])
        else:
            m, p = n.pop("_route")
            covered.add((m, p))
walk(items)


def matches(route_uri, request_uri):
    """A request covers a route when every segment lines up - a placeholder in the
    route (`{slug}`) is satisfied by a Postman variable or a literal value."""
    a, b = route_uri.split("/"), request_uri.split("/")

    if len(a) != len(b):
        return False

    return all(x == y or x.startswith("{") for x, y in zip(a, b))

routes = json.loads(subprocess.run(
    ["/opt/homebrew/opt/php@8.4/bin/php", "artisan", "route:list", "--json"],
    capture_output=True, text=True, cwd=".").stdout)

missing = []
for r in routes:
    if not r["uri"].startswith("api/v1"):
        continue
    for m in r["method"].split("|"):
        if m in ("HEAD", "OPTIONS"):
            continue
        if not any(cm == m and matches(r["uri"], cp) for cm, cp in covered):
            missing.append(f"{m} {r['uri']}")

if missing:
    print("MISSING:", len(missing))
    for m in sorted(missing):
        print("  ", m)
    sys.exit(1)

collection = {
    "info": {
        "name": "Ecommerce API · v1 (complete)",
        "description": (
            "Every endpoint the API has, in the order you would use them: the customer's side "
            "in folders 00-11, the back office in 12-24.\n\n"
            "**Setup**\n```\nphp artisan serve\n"
            "php artisan db:seed --class=DemoStoreSeeder\n"
            "php artisan queue:work    # report files, imports, emails\n```\n\n"
            "Requests save what the next one needs into collection variables, so the folders "
            "run top to bottom without copying tokens or ids by hand.\n\n"
            "**Money** is an integer number of poisha: `230500` is ৳2,305.00. VAT rates are "
            "basis points: `1500` is 15%.\n\n"
            "A few requests are expected to fail against the demo data, and say so in their "
            "description - refunding a cash order, paying online without SSLCommerz, signing "
            "in with a fake Google token. They are here so the shape of the call is documented."
        ),
        "schema": "https://schema.getpostman.com/json/collection/v2.1.0/collection.json",
    },
    "item": items,
    "variable": [{"key": k, "value": v, "type": "string"} for k, v in [
        ("base_url", "http://127.0.0.1:8000"),
        ("demo_password", "Demo-Password-1!"),
        ("admin_email", "owner@example.com"),
        ("admin_password", ""),
        ("customer_token", ""), ("admin_token", ""), ("cart_token", ""),
        ("product_slug", "abc-dry-powder-fire-extinguisher"),
        ("brand_slug", "firex"),
        ("variant_id", ""), ("product_id", ""), ("cart_item_id", ""),
        ("address_id", ""), ("new_address_id", ""), ("district_id", ""),
        ("token_id", ""), ("order_number", ""), ("admin_order_number", ""), ("guest_order_number", ""), ("order_id", ""),
        ("category_id", ""), ("new_category_id", ""),
        ("option_type_id", ""), ("new_option_type_id", ""),
        ("brand_id", ""), ("new_product_id", ""), ("media_id", ""), ("import_id", ""),
        ("purchase_id", ""), ("customer_id", ""), ("coupon_id", ""), ("flash_sale_id", ""),
        ("zone_id", ""), ("new_zone_id", ""), ("review_id", ""), ("contact_rule_id", ""), ("business_application_id", ""), ("business_document_id", ""), ("incomplete_order_id", ""), ("expense_category_id", ""), ("new_expense_category_id", ""), ("expense_id", ""),
        ("reviewable_product_id", ""),
        ("section_id", ""), ("new_section_id", ""), ("banner_id", ""),
        ("page_id", ""), ("faq_id", ""), ("message_id", ""), ("campaign_id", ""),
        ("export_id", ""), ("role_id", ""), ("staff_id", ""),
        ("checkout_key", ""), ("banner_image_id", ""), ("draft_campaign_id", ""),
        ("spare_customer_id", ""),
    ]],
}

out = pathlib.Path("postman")
out.mkdir(exist_ok=True)
(out / "ecommerce-api.postman_collection.json").write_text(
    json.dumps(collection, indent=2, ensure_ascii=False) + "\n")

env = {
    "name": "Ecommerce API · local",
    "values": [
        {"key": "base_url", "value": "http://127.0.0.1:8000", "enabled": True},
        {"key": "admin_email", "value": "owner@example.com", "enabled": True},
        {"key": "admin_password", "value": "PUT-YOUR-ADMIN_PASSWORD-HERE", "enabled": True},
        {"key": "demo_password", "value": "Demo-Password-1!", "enabled": True},
    ],
    "_postman_variable_scope": "environment",
}
(out / "local.postman_environment.json").write_text(json.dumps(env, indent=2, ensure_ascii=False) + "\n")

print(f"folders: {len(items)}  requests: {len(covered)}  every route covered")
