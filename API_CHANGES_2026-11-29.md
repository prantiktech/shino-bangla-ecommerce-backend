# API changes

Created 2026-11-29. New and changed endpoints since then, **newest first**. Each entry is
tagged **NEW** or **CHANGED** with its date. Endpoints not listed here are unchanged; see
`API.md` for them.

## Conventions

Same as `API.md`:

- **Base URL**: `https://<api domain>/api/v1`. Locally `http://localhost:8000/api/v1`.
- **Headers**: `Accept: application/json`, plus `Authorization: Bearer <token>` where Auth says token.
- **Money** is integer poisha (`125000` = ৳1,250.00), except inside files people open (PDF, spreadsheets), which show taka.
- **Errors** look like `{message, code, request_id, errors?}`; `errors` appears on `422 VALIDATION_FAILED`, keyed by field.
- **CHANGED** entries start with a "What changed" line; everything else in them describes the endpoint as it is now.

## Contents

- [`PATCH /api/v1/admin/orders/{order}/address`](#patch-admin-orders-address): **NEW** 2026-12-02 (edit the delivery address; `delivery.charge_locked`)
- [A product's own delivery charge (heavy items)](#product-shipping-charges): **CHANGED** 2026-12-01 (`shipping_charges`, `shipping_charge_per_piece`; quotes' `shipping.standard_charge` + `product_charges`)
- [`GET /api/v1/admin/orders`, `/{order}` (who handled it)](#admin-orders-handled-by): **CHANGED** 2026-12-01 (`handled_by`, filter `handled_by`)
- [`GET /api/v1/admin/orders/variants`](#get-admin-orders-variants): **NEW** 2026-12-01 (Create Order product search)
- [`POST /api/v1/admin/orders/quote`](#post-admin-orders-quote): **NEW** 2026-12-01 (Create Order totals)
- [`POST /api/v1/admin/orders`](#post-admin-orders): **NEW** 2026-12-01 (staff place an order for a customer)
- [`GET /api/v1/admin/orders`, `/{order}`](#admin-orders-placed-by): **CHANGED** 2026-12-01 (`placed_by`, `source=staff`, `orders.create`)
- [`POST /api/v1/admin/incomplete-orders/{id}/complete`](#post-admin-incomplete-orders-complete): **NEW** 2026-12-01 (place it as an order)
- [`PATCH /api/v1/admin/incomplete-orders/{id}`](#patch-admin-incomplete-orders): **CHANGED** 2026-12-01 (edit the customer's details)
- [Profit permission `profit.view`](#profit-view-permission): **CHANGED** 2026-12-01 (`GET /admin/reports/{type}`, report exports, `GET /permissions`)
- [Products with several options (Color × Size …)](#product-several-options): **CHANGED** 2026-12-01 (`options`, `variants.*.values`; shop `options` + `choices`; spreadsheet `option_2`/`option_3`)
- [Products in more than one category ("Also show in")](#product-additional-categories): **CHANGED** 2026-12-01 (`additional_category_ids`; listing, counts, `also_in`, spreadsheet `also_in` column)
- [`POST /api/v1/admin/products`, `PUT /api/v1/admin/products/{product}`](#admin-products-description-images): **CHANGED** 2026-12-01 (images inside `description`)
- [`POST /api/v1/checkout`, `POST /api/v1/checkout/quote`](#post-checkout): **CHANGED** 2026-11-30 (guest checkout)
- [`POST /api/v1/business-applications`](#post-business-applications): **CHANGED** 2026-11-30 (B2B Request form, product picker)
- [`GET /api/v1/admin/business-applications`, `/{id}`](#get-admin-business-applications): **CHANGED** 2026-11-30 (B2B Request fields)
- [`PUT /api/v1/admin/customers/{customer}`](#put-admin-customers): **CHANGED** 2026-11-30 (block / unblock)
- [`POST /api/v1/admin/orders/invoices`](#post-admin-orders-invoices): **NEW** 2026-11-29

---

<a id="patch-admin-orders-address"></a>

### `PATCH /api/v1/admin/orders/{order}/address`

**NEW** · 2026-12-02

Change where an order goes when the customer rings with a new address: the **receiver's name, phone and the whole
address**, at any point in the order's life. The customer's own contact details (`customer.name/phone/email`, used by
fraud checks and blocking) stay as placed. Everything is sent in full and replaces what was there.

If the new district is in **another delivery zone**, that zone's delivery charge is worked out from the order's own
lines and prices (nothing is repriced), and delivery VAT, `grand_total` and `amount_due` follow. The charge stays as it is
when:

- `keep_delivery_charge` is `true` (for a charge staff agreed by hand, e.g. free delivery in Create Order), or
- `delivery.charge_locked` is `true`: booked with a courier, shipped/delivered/cancelled/returned/refunded, or the payment
  is settled (paid, pending at the gateway, refunded), or
- the order is partially paid and the new total would be no more than what has been paid.

The zone name and delivery days always follow the new district. A billing address that was the same as the old
delivery address follows it too. Each change is in the activity log (event `order_address`) with before and after.

Auth: token with permission `orders.update`.

| Field | Required | Rules |
| --- | --- | --- |
| `name` | Yes | Receiver's name, max 255 |
| `phone` | Yes | Bangladeshi mobile number (`01…` or `+8801…`); stored as `+8801…` |
| `address.line1` | Yes | Max 255 |
| `address.line2` | No | Max 255, nullable |
| `address.area` | No | Max 255, nullable |
| `address.district_id` | Yes | A district id (`GET /locations`) |
| `address.postcode` | No | Max 16, nullable |
| `keep_delivery_charge` | No | Boolean, default `false` |

```http
PATCH /api/v1/admin/orders/12/address
Authorization: Bearer <token>
Content-Type: application/json

{
  "name": "PARTHO SHAHA",
  "phone": "01717888888",
  "address": { "line1": "Flat 3B, Zindabazar Road", "area": "Zindabazar", "district_id": 72, "postcode": "3100" }
}
```

Response `200`: the full order, as `GET /admin/orders/{order}` (abridged here). Dhaka → Sylhet moved it from Inside Dhaka
(৳60) to Outside Dhaka (৳120):
```json
{
  "data": {
    "id": 12,
    "number": "261201-BBKYY",
    "shipping_address": {
      "name": "PARTHO SHAHA",
      "phone": "+8801717888888",
      "line1": "Flat 3B, Zindabazar Road",
      "line2": null,
      "area": "Zindabazar",
      "district": "Sylhet",
      "division": "Sylhet",
      "postcode": "3100",
      "district_id": 72,
      "division_id": 68
    },
    "delivery": { "zone_id": 2, "zone": "Outside Dhaka", "days_min": 3, "days_max": 5, "weight_grams": 0, "charge_locked": false },
    "totals": {
      "subtotal": 1200, "discount": 0, "vat": 180, "shipping": 12000, "shipping_vat": 0,
      "grand_total": 13380, "amount_paid": 0, "amount_due": 13380, "cost": 0
    }
  }
}
```

Response `422`:
```json
{
  "message": "Enter a valid Bangladeshi mobile number. (and 2 more errors)",
  "code": "VALIDATION_FAILED",
  "request_id": "b7047b7e-3e92-4126-8bad-819214ff4117",
  "errors": {
    "phone": ["Enter a valid Bangladeshi mobile number."],
    "address.line1": ["Enter the delivery address."],
    "address.district_id": ["Choose the district, which sets the delivery charge."]
  }
}
```

Response `403` (no `orders.update`):
```json
{
  "message": "User does not have the right permissions.",
  "code": "FORBIDDEN",
  "request_id": "150feb1b-ac06-45a2-92e1-945d83f26000"
}
```

Response `404`:
```json
{
  "message": "The requested resource was not found.",
  "code": "NOT_FOUND",
  "request_id": "4fb46965-c9dd-4f79-ba5e-019f06045536"
}
```

| Status | Code | When |
| --- | --- | --- |
| 401 | `UNAUTHENTICATED` | No or expired token |
| 403 | `FORBIDDEN` | Token lacks `orders.update` |
| 404 | `NOT_FOUND` | No such order |
| 422 | `VALIDATION_FAILED` | Missing name/phone/line1/district, bad phone, unknown district |

`GET /admin/orders/{order}` (and every endpoint returning the full order) now also has `delivery.charge_locked`.

**Frontend notes**

- Built in the order popup: an **Edit** (pencil) button next to Copy in the Delivery Address box opens the form
  (`DeliveryAddressEditor.tsx`). When the district changes it shows "Keep current charge (৳X)", or a "charge stays" note
  when `charge_locked`.
- If `shipment` is set, remind staff the courier still has the old address: this endpoint does not update the courier.

---

<a id="product-shipping-charges"></a>

### A product's own delivery charge (heavy items)

**CHANGED** · 2026-12-01

What changed: **a product can have its own delivery charge in each zone**, for heavy or bulky items (10 kg, 20 kg and
up) the zone's normal rate does not cover. Nothing was removed or renamed: a product without one is charged exactly as
before.

How delivery is worked out now (example: Inside Dhaka ৳60, free above ৳5,000; a rice sack with its own ৳300 there):

| Cart | Delivery |
| --- | --- |
| A shirt | ৳60 (the zone's normal rate, as before) |
| A shirt + 1 rice sack | ৳60 + ৳300 = **৳360** |
| 2 rice sacks, "charge per piece" on | ৳300 × 2 = **৳600** (no ৳60: nothing else is in the cart) |
| 2 rice sacks, "charge per piece" off | **৳300** (once) |
| ৳6,000 of shirts + 1 rice sack | ৳0 + ৳300 = **৳300**: "free above" waives only the normal part |
| A rice sack to Sylhet (no own charge set for that zone) | the zone's normal rate, as before |

- In a weight-based zone, the product's weight is left out of the weight bands, since it pays its own charge.
- A delivery charge staff type in Create Order / incomplete-order completion (`shipping_charge`) still replaces the
  whole amount, products' own charges included.

#### `POST /api/v1/admin/products`, `PUT /api/v1/admin/products/{product}`

Auth: token with permission `products.create` (POST) or `products.update` (PUT).

| Field | Required | Rules |
| --- | --- | --- |
| `shipping_charges` | No | List of `{zone_id, charge}`. `[]` or `null` removes them all. Left out on `PUT`, they are kept |
| `shipping_charges.*.zone_id` | Yes | An existing (not deleted) delivery zone id, each zone once |
| `shipping_charges.*.charge` | Yes | Integer poisha, 0 or more (0 = this product goes free in that zone) |
| `shipping_charge_per_piece` | No | Boolean, default `true`: the charge is multiplied by the quantity. `false` = charged once per order |

A zone not listed uses its normal rate for this product. Duplicating a product copies its charges.

```http
PUT /api/v1/admin/products/12
Authorization: Bearer <token>
Content-Type: application/json

{
  "shipping_charges": [
    { "zone_id": 1, "charge": 30000 },
    { "zone_id": 2, "charge": 60000 }
  ],
  "shipping_charge_per_piece": true
}
```

Response `200` (and `GET /admin/products/{id}`), new fields:
```json
{
  "data": {
    "id": 12,
    "shipping_charges": [
      { "zone_id": 1, "zone_name": "Inside Dhaka", "charge": 30000 },
      { "zone_id": 2, "zone_name": "Outside Dhaka", "charge": 60000 }
    ],
    "shipping_charge_per_piece": true
  }
}
```

Response `422`: an unknown or deleted zone, a zone listed twice, or a negative charge.
```json
{
  "message": "The selected shipping_charges.0.zone_id is invalid.",
  "code": "VALIDATION_FAILED",
  "request_id": "5d1e2f0a-8c3b-4f7e-9a61-2b4c7d9e0f13",
  "errors": { "shipping_charges.0.zone_id": ["The selected shipping_charges.0.zone_id is invalid."] }
}
```

#### Quotes: the cart, Buy Now, checkout and Create Order

`shipping` in every quote (`GET /cart`, `POST /buy-now/quote`, `POST /checkout/quote`, `POST /admin/orders/quote`)
has two new keys. `charge` is still the total.

```json
{
  "shipping": {
    "zone_id": 1,
    "zone_name": "Inside Dhaka",
    "charge": 36000,
    "free_applied": false,
    "delivery_days_min": 1,
    "delivery_days_max": 2,
    "standard_charge": 6000,
    "product_charges": [
      { "product_id": 12, "name": "Miniket Rice 25 kg", "quantity": 1, "charge": 30000 }
    ]
  }
}
```

- `standard_charge`: the zone's normal rate for the rest of the cart (0 when waived by "free above" or when every item
  has its own charge).
- `product_charges`: one row per product with its own charge in this zone; empty when none.

**Frontend notes**

- Product form: a "Delivery charge" section with one taka input per zone (from `GET /admin/shipping-zones`; blank = the
  zone's normal rate) and a "Charge for each piece" checkbox. Send `shipping_charges` (taka × 100) and
  `shipping_charge_per_piece`.
- Cart / checkout: nothing required (`totals.shipping` is already the full amount). Optionally list
  `product_charges` under the delivery line, e.g. "includes ৳300 delivery for Miniket Rice 25 kg".

<sub>End of a product's own delivery charge · [back to contents](#contents)</sub>

---

<a id="admin-orders-handled-by"></a>

### `GET /api/v1/admin/orders`, `GET /api/v1/admin/orders/{order}` (who handled it)

**CHANGED** · 2026-12-01

What changed: every order now has **`handled_by`** (`{id, name, at}`): the **last staff member** who changed its status
(confirm, process, pack, ship, deliver, cancel, hold, return, refund) or its payment (paid, partially paid, unpaid,
refund), and when. `null` = no staff member has touched it yet. Changes by the customer (cancelling their own order) or by
the system (payment gateway, courier sync, unpaid-order expiry) never count. Together with `placed_by` (`null` = placed on
the website; otherwise the staff member who placed it with Create Order or completed it from an incomplete order) this
fills the orders list's **Created / Handled** column. New list filter **`handled_by=<staff id>`**.

Existing orders were filled in from their status history; payment-only changes made before 2026-12-01 are not included.
Orders completed from incomplete orders before `placed_by` existed now have it too.

```json
{
  "data": [
    {
      "id": 17,
      "number": "261201-E7XMN",
      "status": "confirmed",
      "payment_status": "partially_paid",
      "source": "staff",
      "placed_by": { "id": 1, "name": "Store Owner" },
      "handled_by": { "id": 1, "name": "Store Owner", "at": "2026-12-01T12:38:25.000000Z" }
    },
    {
      "id": 9,
      "number": "261130-YUVJ8",
      "status": "pending",
      "payment_status": "unpaid",
      "source": "cart",
      "placed_by": null,
      "handled_by": null
    }
  ]
}
```

(Rows shortened to the fields that changed.)

---

<a id="get-admin-orders-variants"></a>

### `GET /api/v1/admin/orders/variants`

**NEW** · 2026-12-01

Product search for the **Create Order** popup: up to 20 product options **on sale** (active product, visible category and
brand, active option) whose product name or SKU contains `q`, each with **today's price** (flash sale included),
the stock left and the quantities allowed. `image` is a thumbnail: the option's own picture, else its colour's, else the product's.

Auth: token with permission `orders.create`.

| Query | Required | Rules |
| --- | --- | --- |
| `q` | no | text; product name or SKU |

```http
GET /api/v1/admin/orders/variants?q=test%20nut
Authorization: Bearer <token>
```

Response `200` (`application/json`):

```json
{
  "data": [
    {
      "variant_id": 23,
      "product_id": 18,
      "name": "Test Nut",
      "label": "Red / 6 mm",
      "sku": "TEST-NUT-RED-6MM",
      "image": "http://localhost:8000/storage/media/2026/12/01M8QTT7KVZ63WTGZZG7HD181A/thumb.webp",
      "price": 1000,
      "compare_at": null,
      "stock": 18,
      "min_order_qty": 1,
      "max_order_qty": null
    }
  ]
}
```

| Status | Code | When |
| --- | --- | --- |
| 403 | `FORBIDDEN` | Missing `orders.create` |

---

<a id="post-admin-orders-quote"></a>

### `POST /api/v1/admin/orders/quote`

**NEW** · 2026-12-01

The totals of an order staff are entering, recalculated as it changes (call it after each change, debounced). Same
arithmetic as the website checkout: price, coupon, VAT, delivery charge for the district. Also says **whose account** the
order will go to: `customer` is the registered customer whose mobile number (or else email) matches, `null` = guest order.
`phone`/`email` are looked up as typed and never rejected for format here. Quantities above the stock are priced, not
refused; each item carries `stock`, `min_order_qty`, `max_order_qty` so the popup can warn. `payment_methods` lists only
offline methods (no online payment).

Auth: token with permission `orders.create`.

| Field | Required | Rules |
| --- | --- | --- |
| `items` | yes | 1–100 of `{variant_id, quantity}`; quantity 1–10000 |
| `phone` | no | as typed |
| `email` | no | as typed |
| `district_id` | no | a district id; sets the delivery charge |
| `coupon_code` | no | a coupon that does not apply comes back in `coupon_error`, not as an error |
| `shipping_charge` | no | integer poisha ≥ 0; replaces the zone's delivery charge (`0` = free delivery); `shipping.overridden` is then `true` |

```json
{
  "items": [
    {
      "variant_id": 23,
      "quantity": 2
    }
  ],
  "phone": "01712345678",
  "district_id": 21,
  "shipping_charge": 0
}
```

Response `200` (`application/json`):

```json
{
  "data": {
    "items": [
      {
        "variant_id": 23,
        "product_id": 18,
        "name": "Test Nut",
        "slug": "test-nut",
        "label": "Red / 6 mm",
        "sku": "TEST-NUT-RED-6MM",
        "quantity": 2,
        "unit_price": 1000,
        "compare_at": null,
        "discount": 0,
        "vat_rate_bp": 1500,
        "vat": 300,
        "line_total": 2300,
        "image": "http://localhost:8000/storage/media/2026/12/01M8QTT7KVZ63WTGZZG7HD181A/thumb.webp",
        "stock": 18,
        "min_order_qty": 1,
        "max_order_qty": null
      }
    ],
    "coupon": null,
    "coupon_error": null,
    "shipping": {
      "zone_id": 1,
      "zone_name": "Inside Dhaka",
      "delivery_days_min": 1,
      "delivery_days_max": 2,
      "charge": 0,
      "free_applied": false,
      "overridden": true
    },
    "totals": {
      "subtotal": 2000,
      "discount": 0,
      "vat": 300,
      "shipping": 0,
      "grand_total": 2300
    },
    "weight_grams": 0,
    "payment_methods": [
      {
        "method": "cod",
        "label": "Cash on delivery",
        "is_online": false,
        "instructions": null
      },
      {
        "method": "bank_transfer",
        "label": "Bank transfer",
        "is_online": false,
        "instructions": null
      }
    ],
    "customer": {
      "id": 2,
      "name": "Rafi Ahmed",
      "phone": "+8801712345678",
      "email": "customer@example.com",
      "is_active": true
    }
  }
}
```

| Status | Code | When |
| --- | --- | --- |
| 422 | `VALIDATION_FAILED` | No items, unknown variant or district |
| 422 | `VARIANT_UNAVAILABLE` | A product is not on sale |
| 403 | `FORBIDDEN` | Missing `orders.create` |

---

<a id="post-admin-orders"></a>

### `POST /api/v1/admin/orders`

**NEW** · 2026-12-01

Staff place an order they took by phone, Facebook or WhatsApp. It is a normal order from then on: **Pending**, today's
prices, the district's delivery charge (or `shipping_charge`), stock held, coupon counted, the customer notified,
`source: "staff"`, and **`placed_by`** = the staff member (first history line: "Order placed by &lt;staff&gt; from the admin
panel"). If the mobile number (or else the email) belongs to a **registered customer**, the order goes on **their account**;
otherwise it is a **guest order**. Only a **blocked number** is refused; the repeat-order, delivery-history and phone-code
checks are skipped. If the customer **already paid**, send `payment_status`: `paid`, or `partially_paid` with `amount`.
Like pressing Paid on the order screen, that **confirms** the order.

Auth: token with permission `orders.create`. Send an `Idempotency-Key` header (one random value per popup) so a double
click places the order once; repeating the key returns the same order.

| Field | Required | Rules |
| --- | --- | --- |
| `items` | yes | 1–100 of `{variant_id, quantity}`; the same variant twice is added together |
| `name` | yes | max 255 |
| `phone` | yes | Bangladeshi mobile (`01XXXXXXXXX`, stored `+8801…`) |
| `email` | no | email |
| `address.line1` | yes | max 255 |
| `address.line2`, `address.area` | no | max 255 |
| `address.district_id` | yes | a district id |
| `address.postcode` | no | max 16 |
| `coupon_code` | no | must apply, or 422 |
| `shipping_charge` | no | integer poisha ≥ 0; replaces the zone's delivery charge |
| `payment_method` | yes | `cod` or `bank_transfer` (must be switched on in Settings) |
| `payment_status` | no | `unpaid` (default), `paid`, `partially_paid` |
| `amount` | with `partially_paid` | integer poisha, 1 to total − 1 (everything received so far) |
| `note` | no | max 1000; saved as the order note (`customer_note`) |

```http
POST /api/v1/admin/orders
Authorization: Bearer <token>
Idempotency-Key: 6f1c2b9e-…
```

```json
{
  "items": [
    {
      "variant_id": 23,
      "quantity": 2
    },
    {
      "variant_id": 12,
      "quantity": 1
    }
  ],
  "name": "Rafi Ahmed",
  "phone": "01712345678",
  "address": {
    "line1": "House 12, Road 4",
    "area": "Dhanmondi",
    "district_id": 21
  },
  "shipping_charge": 0,
  "payment_method": "cod",
  "note": "Ordered on WhatsApp"
}
```

Response `201` (`application/json`): the order, same shape as `GET /admin/orders/{order}` (items shortened):

```json
{
  "data": {
    "id": 16,
    "number": "261201-5NFSG",
    "status": "pending",
    "payment_status": "unpaid",
    "payment_method": "cod",
    "payment_method_label": "Cash on delivery",
    "source": "staff",
    "placed_by": {
      "id": 1,
      "name": "Store Owner"
    },
    "customer": {
      "id": 2,
      "is_guest": false,
      "name": "Rafi Ahmed",
      "phone": "+8801712345678",
      "email": "customer@example.com",
      "account_type": "retail",
      "group": "Retail"
    },
    "shipping_address": {
      "area": "Dhanmondi",
      "name": "Rafi Ahmed",
      "line1": "House 12, Road 4",
      "line2": null,
      "phone": "+8801712345678",
      "district": "Dhaka",
      "division": "Dhaka",
      "postcode": null,
      "district_id": 21,
      "division_id": 20
    },
    "billing_address": {
      "area": "Dhanmondi",
      "name": "Rafi Ahmed",
      "line1": "House 12, Road 4",
      "line2": null,
      "phone": "+8801712345678",
      "district": "Dhaka",
      "division": "Dhaka",
      "postcode": null,
      "district_id": 21,
      "division_id": 20
    },
    "delivery": {
      "zone_id": 1,
      "zone": "Inside Dhaka",
      "days_min": 1,
      "days_max": 2,
      "weight_grams": 2400
    },
    "items": [
      {
        "id": 21,
        "product_id": 18,
        "variant_id": 23,
        "name": "Test Nut",
        "label": "Red / 6 mm",
        "sku": "TEST-NUT-RED-6MM",
        "image": null,
        "quantity": 2,
        "unit_price": 1000,
        "unit_cost": null,
        "price_source": "base",
        "discount": 0,
        "vat_rate_bp": 1500,
        "vat": 300,
        "line_total": 2300
      }
    ],
    "totals": {
      "subtotal": 91000,
      "discount": 0,
      "vat": 13650,
      "shipping": 0,
      "shipping_vat": 0,
      "grand_total": 104650,
      "amount_paid": 0,
      "amount_due": 104650,
      "cost": 55000
    },
    "coupon_code": null,
    "currency": "BDT",
    "customer_note": "Ordered on WhatsApp",
    "payments": [],
    "shipment": null,
    "allowed_transitions": [
      {
        "status": "confirmed",
        "permission": "orders.update"
      },
      {
        "status": "on_hold",
        "permission": "orders.update"
      },
      {
        "status": "cancelled",
        "permission": "orders.cancel"
      }
    ],
    "payment_expires_at": null,
    "stock_released_at": null,
    "ip_address": null,
    "customer_ip": null,
    "placed_at": "2026-12-01T12:30:19.000000Z",
    "confirmed_at": null,
    "delivered_at": null,
    "cancelled_at": null,
    "history": [
      {
        "from": null,
        "to": "pending",
        "note": "Order placed by Store Owner from the admin panel",
        "by": "Store Owner",
        "at": "2026-12-01T12:30:19.000000Z"
      }
    ]
  }
}
```

Response `422` (`application/json`):

```json
{
  "message": "Add at least one product. (and 7 more errors)",
  "code": "VALIDATION_FAILED",
  "request_id": "339ff3af-6119-4c4a-b052-20775fb6dfe6",
  "errors": {
    "items": [
      "Add at least one product."
    ],
    "name": [
      "The name field is required."
    ],
    "phone": [
      "Enter a valid Bangladeshi mobile number."
    ],
    "address": [
      "The address field is required."
    ],
    "address.line1": [
      "Enter the delivery address."
    ],
    "address.district_id": [
      "Choose the district, which sets the delivery charge."
    ],
    "payment_method": [
      "The selected payment method is invalid."
    ],
    "amount": [
      "Enter how much has been paid so far."
    ]
  }
}
```

Response `409` (`application/json`): not enough stock:

```json
{
  "message": "There is not enough stock for this.",
  "code": "INSUFFICIENT_STOCK",
  "request_id": "036d56a8-0253-4a45-8d8e-50e1b44c19d3",
  "errors": {
    "stock.23": [
      "Only 18 left."
    ]
  }
}
```

| Status | Code | When |
| --- | --- | --- |
| 422 | `VALIDATION_FAILED` | A field above; `amount` not less than the total |
| 422 | `COUPON_INVALID` / `COUPON_EXPIRED` / `COUPON_MINIMUM_NOT_MET` / `COUPON_USAGE_EXCEEDED` | The coupon does not apply (the quote shows why in `coupon_error`) |
| 422 | `VARIANT_UNAVAILABLE` / `QUANTITY_OUT_OF_RANGE` | A product is off sale, or the quantity is outside its min/max |
| 409 | `INSUFFICIENT_STOCK` | Not enough stock (`errors.stock.<variant_id>`) |
| 409 | `IDEMPOTENCY_CONFLICT` | Same `Idempotency-Key` with different items, phone or payment method |
| 422 | `PAYMENT_METHOD_UNAVAILABLE` | The method is switched off in Settings |
| 403 | `CUSTOMER_BLOCKED` | The number, or the customer, is blocked |
| 403 | `FORBIDDEN` | Missing `orders.create` |

Frontend notes:
- Button "Create Order" on `/admin/orders` only with `orders.create`; after 201 reload the list and open `data.id`.

---

<a id="admin-orders-placed-by"></a>

### `GET /api/v1/admin/orders`, `GET /api/v1/admin/orders/{order}`

**CHANGED** · 2026-12-01

What changed: every order now has **`placed_by`** (`{id, name}` of the staff member who placed it for the customer, or
`null` when the customer ordered themselves), in the list and in the order. `source` has a third value, **`staff`**
(placed from the admin panel). The list takes a new filter **`placed_by=<staff id>`**; `source=staff` lists all staff orders.
Orders completed from an incomplete order also get `placed_by` (their `source` stays `cart`/`buy_now`). New permission
**`orders.create`** on the Orders page of `GET /permissions`. The accounting breakdown `by=source` can show a **Staff** row.

```json
{
  "data": [
    {
      "id": 16,
      "number": "261201-5NFSG",
      "status": "pending",
      "payment_status": "unpaid",
      "payment_method": "cod",
      "source": "staff",
      "placed_by": {
        "id": 1,
        "name": "Store Owner"
      },
      "customer": {
        "id": 2,
        "is_guest": false,
        "name": "Rafi Ahmed",
        "phone": "+8801712345678"
      },
      "district": "Dhaka",
      "item_count": 2,
      "grand_total": 104650,
      "amount_paid": 0,
      "amount_due": 104650,
      "shipment": null,
      "placed_at": "2026-12-01T12:30:19.000000Z"
    }
  ]
}
```

---

<a id="post-admin-incomplete-orders-complete"></a>

### `POST /api/v1/admin/incomplete-orders/{id}/complete`

**NEW** · 2026-12-01

After calling the customer, staff place the order for them. It is a normal order from then on: **Pending**, **cash on
delivery**, **today's prices**, the delivery charge for the district, stock held, the customer notified. It shows in
`GET /admin/orders` like any other. The first history line reads "Order placed by &lt;staff&gt; from incomplete order #&lt;id&gt;".
The record becomes `converted` and links the order. Only a **blocked number** is refused; the repeat-order,
delivery-history and phone-code checks are skipped.

Auth: token with permission `incomplete-orders.update`. No body. The record needs a name, mobile number, address line 1
and district (a signed-in customer's account fills in name/phone/email they didn't type). Save edits with the PATCH
below first.

```http
POST /api/v1/admin/incomplete-orders/1/complete
Authorization: Bearer <token>
```

Response `201` (`application/json`): the incomplete order, now converted:

```json
{
  "data": {
    "id": 1,
    "status": "converted",
    "source": "buy_now",
    "is_logged_in": false,
    "contact": {
      "name": "Rafi Ahmed",
      "phone": "+8801712345678",
      "email": "rafi@example.com"
    },
    "customer": null,
    "address": {
      "line1": "House 12, Road 4",
      "line2": null,
      "area": "Dhanmondi",
      "district_id": 21,
      "district": "Dhaka",
      "postcode": "1209"
    },
    "note": "Call before coming",
    "items": [
      {
        "product_id": 1,
        "variant_id": 1,
        "product_name": "CO2 Extinguisher",
        "variant_label": null,
        "sku": "FE-CO2",
        "image_url": null,
        "quantity": 1,
        "unit_price": 100000,
        "line_total": 100000
      }
    ],
    "items_count": 1,
    "subtotal": 100000,
    "admin_note": null,
    "contacted_by": {
      "id": 1,
      "name": "Nadia"
    },
    "contacted_at": "2026-12-01T11:56:24.000000Z",
    "order": {
      "id": 1,
      "number": "261201-F2X9E"
    },
    "converted_at": "2026-12-01T11:56:24.000000Z",
    "created_at": "2026-12-01T11:56:24.000000Z",
    "last_activity_at": "2026-12-01T11:56:24.000000Z"
  }
}
```

Response `422` (`application/json`): details missing:

```json
{
  "message": "Add the customer's name before completing the order. (and 2 more errors)",
  "code": "VALIDATION_FAILED",
  "request_id": "971c7e4d-95af-44a5-b504-5275441dbb3b",
  "errors": {
    "name": [
      "Add the customer's name before completing the order."
    ],
    "address.line1": [
      "Add the delivery address before completing the order."
    ],
    "address.district_id": [
      "Choose the district, which sets the delivery charge."
    ]
  }
}
```

Response `422` (`application/json`): a product has gone off sale:

```json
{
  "message": "\"CO2 Extinguisher\" is no longer on sale, so this order cannot be completed.",
  "code": "VARIANT_UNAVAILABLE",
  "request_id": "2c4e09e0-809f-4ada-a058-e04b40001feb"
}
```

Response `403` (`application/json`): blocked number:

```json
{
  "message": "We cannot take orders from this number at the moment. Please contact us.",
  "code": "CUSTOMER_BLOCKED",
  "request_id": "ee40b572-8073-4aa4-9003-e1daf88778b7"
}
```

Response `409` (`application/json`): already an order:

```json
{
  "message": "This incomplete order has already become an order.",
  "code": "INCOMPLETE_ORDER_CONVERTED",
  "request_id": "2b6dbbc5-7c57-44af-a60d-1dfecaa6a788"
}
```

| Status | Code | When |
| --- | --- | --- |
| 422 | `VALIDATION_FAILED` | Name, mobile number, `address.line1` or `address.district_id` missing |
| 422 | `VARIANT_UNAVAILABLE` / `QUANTITY_OUT_OF_RANGE` | A product is off sale, or its quantity is no longer allowed |
| 409 | `INSUFFICIENT_STOCK` | Not enough stock now |
| 403 | `CUSTOMER_BLOCKED` | The number, or the customer, is blocked |
| 409 | `INCOMPLETE_ORDER_CONVERTED` | Already an order (second click, a colleague, or the customer ordered) |
| 403 | `FORBIDDEN` | Missing `incomplete-orders.update` |

Frontend notes:
- Save edits first, then complete; on 201 link to the order with `data.order.id` (`/admin/orders?order=<id>`).

---

<a id="patch-admin-incomplete-orders"></a>

### `PATCH /api/v1/admin/incomplete-orders/{id}`

**CHANGED** · 2026-12-01

What changed: staff can now correct the customer's **details** too, not only the status and note. Only fields sent
change; `null` clears one. Once the record is `converted` the details (and status) are refused; `admin_note` still saves.

Auth: token with permission `incomplete-orders.update`.

| Field | Required | Rules |
| --- | --- | --- |
| `status` | No | `open` or `contacted` |
| `admin_note` | No | Up to 2000 chars; empty clears it |
| `name` | No | Up to 255 |
| `phone` | No | Bangladeshi mobile number; stored as `+8801…` |
| `email` | No | Valid email |
| `address.line1`, `address.line2`, `address.area` | No | Up to 255 each |
| `address.district_id` | No | A district (`GET /locations`); sets the delivery charge |
| `address.postcode` | No | Up to 16 |
| `note` | No | The customer's note, up to 1000 |

```http
PATCH /api/v1/admin/incomplete-orders/1
Authorization: Bearer <token>
Content-Type: application/json

{
  "name": "Rafi Ahmed",
  "phone": "01712345678",
  "email": "rafi@example.com",
  "address": { "line1": "House 12, Road 4", "area": "Dhanmondi", "district_id": 21, "postcode": "1209" },
  "note": "Call before coming"
}
```

Response `200` (`application/json`):

```json
{
  "data": {
    "id": 1,
    "status": "open",
    "source": "buy_now",
    "is_logged_in": false,
    "contact": {
      "name": "Rafi Ahmed",
      "phone": "+8801712345678",
      "email": "rafi@example.com"
    },
    "customer": null,
    "address": {
      "line1": "House 12, Road 4",
      "line2": null,
      "area": "Dhanmondi",
      "district_id": 21,
      "district": "Dhaka",
      "postcode": "1209"
    },
    "note": "Call before coming",
    "items": [
      {
        "product_id": 1,
        "variant_id": 1,
        "product_name": "CO2 Extinguisher",
        "variant_label": null,
        "sku": "FE-CO2",
        "image_url": null,
        "quantity": 1,
        "unit_price": 100000,
        "line_total": 100000
      }
    ],
    "items_count": 1,
    "subtotal": 100000,
    "admin_note": null,
    "contacted_by": null,
    "contacted_at": null,
    "order": null,
    "converted_at": null,
    "created_at": "2026-12-01T11:56:24.000000Z",
    "last_activity_at": "2026-12-01T11:56:24.000000Z"
  }
}
```

Response `422` (`application/json`):

```json
{
  "message": "Enter a valid Bangladeshi mobile number.",
  "code": "VALIDATION_FAILED",
  "request_id": "4460f483-497f-4a35-bbe3-d8b160b37ff8",
  "errors": {
    "phone": [
      "Enter a valid Bangladeshi mobile number."
    ]
  }
}
```

Response `422` (`application/json`): already an order:

```json
{
  "message": "This one has become an order, so change the details on the order instead.",
  "code": "VALIDATION_FAILED",
  "request_id": "d2ab44b7-6935-44d0-ade3-a8e96aa75d01",
  "errors": {
    "name": [
      "This one has become an order, so change the details on the order instead."
    ]
  }
}
```

Frontend notes:
- The response shape is unchanged: `contact` {name, phone, email}, `address` {line1, line2, area, district_id, district, postcode}, `items[].product_name` / `variant_label`, `items_count`, `admin_note`, `order`. Statuses are `open`, `contacted`, `converted`.

---

<a id="profit-view-permission"></a>

### Profit permission `profit.view`

**CHANGED** · 2026-12-01

What changed: a new permission, **`profit.view`** ("See profit on orders and reports"), decides who sees profit.
Staff without it don't get the `margin` column of the **product** and **revenue** reports, on screen or in files.
Cost stays visible. The accounting page is unaffected: it still needs only `accounting.view`. The super admin
always has it. Existing roles don't have it until the owner ticks it.

#### `GET /api/v1/permissions`

A new group, so the role editor shows it with no code change:

```json
{ "page": "profit", "label": "Profit", "permissions": [
  { "name": "profit.view", "action": "view", "label": "See profit on orders and reports" } ] }
```

#### `GET /api/v1/admin/reports/{type}`

Auth: token with permission `reports.view`. For `product` and `revenue`, without `profit.view` the `margin` key is
gone from `columns`, from every row and from `totals`. Other reports are unchanged.

```http
GET /api/v1/admin/reports/product?from=2026-12-01&to=2026-12-01
Authorization: Bearer <token>
```

Response `200` (`application/json`), caller **with** `profit.view`:

```json
{
  "data": {
    "type": "product",
    "label": "Sales by product",
    "columns": [
      { "key": "name", "label": "Product", "type": "string" },
      { "key": "sku", "label": "SKU", "type": "string" },
      { "key": "quantity", "label": "Units", "type": "number" },
      { "key": "revenue", "label": "Revenue (ex VAT)", "type": "money" },
      { "key": "cost", "label": "Cost", "type": "money" },
      { "key": "margin", "label": "Margin", "type": "money" }
    ],
    "rows": [
      { "product_id": 1, "name": "Et natus similique", "sku": "SKU-0396-DUKR", "quantity": 1, "revenue": 65000, "cost": 40000, "margin": 25000 }
    ],
    "totals": { "quantity": 1, "revenue": 65000, "cost": 40000, "margin": 25000 },
    "range": { "from": "2026-12-01", "to": "2026-12-01" }
  }
}
```

Response `200` (`application/json`), caller **without** `profit.view`:

```json
{
  "data": {
    "type": "product",
    "label": "Sales by product",
    "columns": [
      { "key": "name", "label": "Product", "type": "string" },
      { "key": "sku", "label": "SKU", "type": "string" },
      { "key": "quantity", "label": "Units", "type": "number" },
      { "key": "revenue", "label": "Revenue (ex VAT)", "type": "money" },
      { "key": "cost", "label": "Cost", "type": "money" }
    ],
    "rows": [
      { "product_id": 1, "name": "Et natus similique", "sku": "SKU-0396-DUKR", "quantity": 1, "revenue": 65000, "cost": 40000 }
    ],
    "totals": { "quantity": 1, "revenue": 65000, "cost": 40000 },
    "range": { "from": "2026-12-01", "to": "2026-12-01" }
  }
}
```

#### Report files: `POST /api/v1/admin/reports/{type}/exports`, `GET /api/v1/admin/report-exports`, `GET /api/v1/admin/report-exports/{id}/download`

Auth: token with permission `reports.export`. A product or revenue file includes the Margin column only if the person
who asked for it holds `profit.view`. Staff without `profit.view` don't see files that include profit in
`GET /admin/report-exports` (files made before 2026-12-01 count as including it), and downloading one is refused:

Response `403` (`application/json`):

```json
{
  "message": "You are not authorised to perform this action.",
  "code": "FORBIDDEN",
  "request_id": "72608ec8-ed28-4eb6-b2d4-85f286b345b8"
}
```

| Status | Code | When |
| --- | --- | --- |
| 403 | `FORBIDDEN` | The file includes profit and the caller lacks `profit.view` (or lacks `reports.export`) |
| 404 | `NOT_FOUND` | The file isn't ready yet, or has expired |

Frontend notes:
- Order popup: hide **Est. Gross Profit** (Order Totals and the Payments tab card) unless `can("profit.view")`. Done in the frontend on 2026-12-01.
- Reports draw columns from `columns`, so nothing to change there.

---

<a id="product-several-options"></a>

### Products with several options (Color × Size …)

**CHANGED** · 2026-12-01

What changed: **a product can combine up to 3 options**, e.g. Color × Size. Every combination is its own variant with
its own SKU, price, stock and on/off switch. Before, a product had at most one option. Nothing was removed: the older
`option_type_id` + `variants.*.value/unit` form still works, and existing products are unchanged.

#### `POST /api/v1/admin/products`, `PUT /api/v1/admin/products/{product}`

Auth: token with permission `products.create` (POST) or `products.update` (PUT).

| Field | Required | Rules |
| --- | --- | --- |
| `options` | No | Up to 3, each a different option type. Sending it replaces `option_type_id` (send one or the other, not both) and requires `variants` |
| `options.*.option_type_id` | Yes | An option type (`GET /admin/option-types`) |
| `options.*.values` | Yes | 1–50 values; `value` (up to 64) and optional `unit` (up to 16). Unique within the option ("6 mm" = "6MM") |
| `options.0.values.*.image_id` | No | An uploaded image (`POST /admin/media`): the picture for that value, e.g. Red. **First option only.** Left out = keep the current one; `null` = remove it |
| `variants.*.values` | Yes, with `options` | One value per option, in option order. Must be one of that option's values. No two variants may have the same combination |

- `options: []` (or `option_type_id: null`) means a product sold in one form: exactly one variant, without `values`.
- Editing keeps variant ids, stock and pictures when the combinations are the same.
- A value that is dropped deletes its variants (as leaving a variant out always has), and its picture is cleaned up a day later.

```http
POST /api/v1/admin/products
Authorization: Bearer <token>
Content-Type: application/json

{
  "name": "Wing Nut",
  "category_id": 5,
  "status": "active",
  "options": [
    { "option_type_id": 3, "values": [ { "value": "Red", "image_id": 41 }, { "value": "Black" } ] },
    { "option_type_id": 2, "values": [ { "value": "6", "unit": "mm" }, { "value": "8", "unit": "mm" } ] }
  ],
  "variants": [
    { "sku": "WN-RED-6MM",   "values": [ { "value": "Red" },   { "value": "6", "unit": "mm" } ], "price": 1000, "stock": 20 },
    { "sku": "WN-RED-8MM",   "values": [ { "value": "Red" },   { "value": "8", "unit": "mm" } ], "price": 1200, "stock": 20 },
    { "sku": "WN-BLACK-6MM", "values": [ { "value": "Black" }, { "value": "6", "unit": "mm" } ], "price": 1000, "stock": 20 },
    { "sku": "WN-BLACK-8MM", "values": [ { "value": "Black" }, { "value": "8", "unit": "mm" } ], "price": 1300, "stock": 0, "is_active": false }
  ]
}
```

Response `201` (and `GET /admin/products/{id}`), new and changed fields:
```json
{
  "data": {
    "option_type_id": 3,
    "option_name": "Color",
    "options": [
      { "option_type_id": 3, "name": "Color", "values": [
        { "id": 21, "value": "Red", "unit": null, "label": "Red", "image": { "id": 41, "url": "https://…/full.webp", "sizes": { "thumb": "…", "card": "…", "full": "…" } } },
        { "id": 22, "value": "Black", "unit": null, "label": "Black", "image": null } ] },
      { "option_type_id": 2, "name": "Size", "values": [
        { "id": 23, "value": "6", "unit": "mm", "label": "6 mm", "image": null },
        { "id": 24, "value": "8", "unit": "mm", "label": "8 mm", "image": null } ] }
    ],
    "variants": [
      { "id": 61, "sku": "WN-RED-6MM", "value": "Red", "unit": null, "label": "Red / 6 mm",
        "values": [ { "option_type_id": 3, "value": "Red", "unit": null }, { "option_type_id": 2, "value": "6", "unit": "mm" } ],
        "price": 1000, "stock": 20, "is_active": true }
    ]
  }
}
```
`option_type_id`, `option_name` and each variant's `value`/`unit` describe the **first** option, as before. `label` is now
the whole combination.

Response `422` examples: `variants.1.values` "Variant 2 repeats the same combination as variant 1.",
`variants.0.values` "Variant 1 needs exactly one value for each of the 2 options.", `options.1.values.0.image_id`
"Only the first option's values can have a picture.", `option_type_id` "Send either options or option_type_id, not both."

#### `GET /api/v1/products/{slug}` (shop)

New fields; everything else is as before:
```json
{
  "data": {
    "option": { "id": 3, "name": "Color" },
    "options": [
      { "id": 3, "name": "Color", "values": [ { "value": "red", "label": "Red", "image": { "…": "…" } }, { "value": "black", "label": "Black", "image": null } ] },
      { "id": 2, "name": "Size",  "values": [ { "value": "6mm", "label": "6 mm", "image": null }, { "value": "8mm", "label": "8 mm", "image": null } ] }
    ],
    "variants": [
      { "id": 61, "value": "red", "label": "Red / 6 mm", "choices": ["red", "6mm"], "image": { "…": "…" }, "price": 1000, "in_stock": true }
    ]
  }
}
```
- `options` lists only values that some variant on sale uses.
- `choices` is the variant's value for each option, **in the order of `options`**. Find the variant for the
  shopper's picks by matching it.
- A variant's `image` is its own picture, else its first-option value's picture (Red's), else `null` (use `main_image`).

#### Elsewhere

- Cart, quotes, Buy Now and orders: the item `label` / `variant_label` is the whole combination, "Red / 6 mm". Past
  orders keep the label they were placed with.
- Shop filters and facets (`GET /products?option[3][]=red`, `/products/facets`): each option is its own filter (Color,
  Size), as before for one option.
- Admin inventory list: `label` is the whole combination.
- Duplicating a product copies every option, value picture and combination.

#### Spreadsheet import and export

New last columns: `option_2, value_2, unit_2, option_3, value_3, unit_3`.
- One row per combination: `option`=Color, `value`=Red, `option_2`=Size, `value_2`=6, `unit_2`=mm.
- Export fills them.
- On import, a product with a second option is read from these columns. A later file that only changes prices keeps
  the options.
- Files without the columns work as before. Value pictures are not in the spreadsheet; they are kept as they are.

**Frontend notes**

- Admin form, "Price & stock": an Options editor (up to 3; a picture box on the first option's values) and "Generate
  variants". Generate makes every combination, keeps the rows that still exist (id, SKU, price, stock), and suggests
  SKUs. It can be undone if it removed rows. "Set for all" fills price and stock.
- Product page and Buy Now: one picker per option (`OptionPickers`). Combinations that don't exist are greyed out;
  out-of-stock ones are struck through.

<sub>End of products with several options · [back to contents](#contents)</sub>

---

<a id="product-additional-categories"></a>

### Products in more than one category ("Also show in")

**CHANGED** · 2026-12-01

What changed: **a product can be listed under several categories.** It keeps one **main category** (`category_id`,
unchanged) and can have up to 10 more, `additional_category_ids`. Nothing was removed or renamed: a client that never
sends the new field works exactly as before.

| | Main category (`category_id`) | Also show in (`additional_category_ids`) |
| --- | --- | --- |
| Listed on that category's page, filter, count and home sections (subcategories included) | Yes | Yes |
| VAT rate | **Decides it** | No |
| Breadcrumb and `category` on the product page, related products | Yes | No |
| Accounting and reports "by category" | Yes (a sale counts once) | No |
| Product hidden when the category is hidden | Yes | No: it is just not listed there |
| Category can be deleted while products use it | No (`409 CATEGORY_NOT_EMPTY`) | Yes: the links are removed |

#### `POST /api/v1/admin/products`, `PUT /api/v1/admin/products/{product}`

Auth: token with permission `products.create` (POST) or `products.update` (PUT).

| Field | Required | Rules |
| --- | --- | --- |
| `additional_category_ids` | No | Array of up to 10 category ids, no repeats, existing (not deleted) categories. The order is kept. The main category, if included, is dropped. `[]` or `null` removes them all |

- Left out on `PUT`, the product keeps the ones it has.
- If `category_id` changes to one of them, that one leaves the list.
- Duplicating a product copies them.

```http
PUT /api/v1/admin/products/12
Authorization: Bearer <token>
Content-Type: application/json

{ "additional_category_ids": [5, 9] }
```

Response `200` (and `GET /admin/products/{id}`), new fields:
```json
{
  "data": {
    "id": 12,
    "category_id": 4,
    "category": { "id": 4, "name": "Hardware" },
    "additional_category_ids": [5, 9],
    "additional_categories": [
      { "id": 5, "name": "Safety equipment" },
      { "id": 9, "name": "Books" }
    ]
  }
}
```

Response `422`: a deleted or unknown id, a repeat, or more than 10.
```json
{
  "message": "The selected additional_category_ids.0 is invalid.",
  "code": "VALIDATION_FAILED",
  "request_id": "0f2d7c1e-6b9a-4f53-9d0e-3a8c5b7e21f4",
  "errors": { "additional_category_ids.0": ["The selected additional_category_ids.0 is invalid."] }
}
```

#### Other endpoints that now include linked products

- `GET /api/v1/products?category={slug}` (the shop's category pages): products whose main **or** extra category is that
  category or below it, each product once.
- `GET /api/v1/categories`: `product_count` counts each product once per category, extra categories included.
- `GET /api/v1/home`: category sections list linked products too.
- `GET /api/v1/products/{slug}`: new `also_in: [{ "name", "slug" }]`, the extra categories that are visible. The
  breadcrumb, `category` and `vat_rate_bp` still follow the main category.
- `GET /api/v1/admin/products?category_id=`, `GET /api/v1/admin/inventory?category_id=`,
  `GET /api/v1/admin/products/export?category_id=`: include linked products.
- `GET /api/v1/admin/products`: new `additional_categories_count` per row.
- `GET /api/v1/admin/categories`: new `linked_products_count` (products listed here whose main category is elsewhere).
- Search also finds a product by its extra categories' names.

#### Spreadsheet import and export

A new last column, **`also_in`**: extra categories as slugs or exact names, separated by commas (`garden, kitchen`).

- Export fills it.
- On import, a filled cell sets the list. A blank cell, or a file without the column (made before it existed), leaves
  the product's list as it is.
- An unknown category fails the row with *"A category in "also_in" was not found..."*.

**Frontend notes**

- Product form: label the existing field "Main category" (it decides VAT and the breadcrumb). Add an "Also show in"
  multi-select that sends `additional_category_ids`, with the main category left out.
- Products list: show `additional_categories_count`, for example "Hardware · +2".
- Shop: nothing needed. Category pages already filter by `category`; `also_in` can be shown on the product page if
  wanted.

<sub>End of products in more than one category · [back to contents](#contents)</sub>

---

<a id="admin-products-description-images"></a>

### `POST /api/v1/admin/products`, `PUT /api/v1/admin/products/{product}`

**CHANGED** · 2026-12-01

What changed: **pictures can be placed inside a product's `description`**. An image uploaded with
`POST /admin/media` and written into the description HTML as `<img src="{url}">` (the `url` the upload returned) is now
kept with the product. Before, nothing claimed such an upload, so the daily cleanup of unattached uploads deleted it
after 24 hours and the description was left with a broken image. No new fields; the request and response are as before.

Auth: token with permission `products.create` (POST) or `products.update` (PUT).

How it works, each time `description` is sent:

- Every upload the description shows is attached to the product (collection `description`). It is not listed under
  `main_image` or `gallery`.
- An upload taken out of the text is released and cleaned up a day later, like a gallery image that is removed.
- Images from other websites stay in the text and are not touched. So does an upload that already belongs to another
  product or record: it stays that record's.
- The description is still cleaned of scripts, event handlers and styles. Image addresses must be `https` on the live
  site (`http` is allowed on development machines, whose uploads are served from `http://localhost`).
- Duplicating a product copies its description images with it.

**Example**

```http
PUT /api/v1/admin/products/12
Authorization: Bearer <token>
Content-Type: application/json

{
  "description": "<p>Rated for class A, B and C fires.</p>\n<img src=\"https://api.nogodbazar.com/storage/media/2026/12/01M8Q2K4XJ7Y3R9T0VW5NB6C8D/full.webp\" alt=\"pressure gauge\" />\n<p>Check the gauge monthly.</p>"
}
```

Response `200`: the product, as before, with the `description` saved.

**Frontend notes**

- The product form's Full description editor (`HtmlEditor` with `allowImages`) has an **Insert image** button: it
  uploads through `uploadAdminMediaAction` and writes the `<img>` where the cursor is.
- Pages, FAQs and the newsletter use the same editor without the button: images in their text are not kept yet.

<sub>End of `POST/PUT /api/v1/admin/products` · [back to contents](#contents)</sub>

---

<a id="post-checkout"></a>

### `POST /api/v1/checkout`, `POST /api/v1/checkout/quote`

**CHANGED** · 2026-11-30

What changed: **visitors can check out their cart without signing in**, as Buy Now already allowed for one item. Both
endpoints used to answer 401 without a token. Signed-in checkout is unchanged.

A visitor's cart is the one in `X-Cart-Token` (the token from their first `POST /cart/items`). They send their name,
mobile number and a typed address; the number is how the shop confirms the order, how it is tracked
(`GET /orders/track?number=&phone=`), and how it later joins an account once that account verifies the number. Every
guest rule of Buy Now applies: fake-order checks, coupon limits counted by phone, `phone_code` when the shop verifies
order numbers, and the limit of orders per number and per address.

Auth: optional. Without a token, send `X-Cart-Token`.

**Body fields** (`POST /checkout`, visitor; signed-in customers send what they did before)

| Field | Required | Rules |
| --- | --- | --- |
| `name` | Yes (visitor) | Up to 255 characters |
| `phone` | Yes (visitor) | Bangladeshi mobile number (`01XXXXXXXXX`; `+8801…` and spaces accepted) |
| `email` | No | Valid email, up to 255 characters |
| `address` | Yes (visitor) | Typed address, as before: `name`, `phone`, `line1`, `district_id` required; `line2`, `area`, `postcode` optional |
| `address_id`, `billing_address_id` | Not allowed (visitor) | Visitors have no address book |
| `billing_address` | No | As before |
| `payment_method` | Yes | `cod`, `bank_transfer` or `sslcommerz` (when configured) |
| `note`, `phone_code`, `customer_ip` | No | As before |

`POST /checkout/quote` for a visitor: send `district_id` (`address_id` is not allowed).

**Example**

```http
POST /api/v1/checkout
X-Cart-Token: <token from the first POST /cart/items>
Idempotency-Key: 6f1c2e4a-0b7d-4c55-9d1e-3a8f2b7c9e10
Content-Type: application/json
```
```json
{
  "name": "Guest Tester",
  "phone": "01912345678",
  "email": "guest@example.com",
  "address": {
    "name": "Guest Tester",
    "phone": "01912345678",
    "line1": "House 5, Road 2",
    "district_id": 21
  },
  "payment_method": "cod"
}
```

Response `201`: the order, exactly as for a signed-in checkout (`data.number`, `data.status` `pending`,
`data.totals`, …) plus `payment` (null for cash on delivery). The order has no account (`user_id` null) until the
number is verified by an account.

Response `422`: missing visitor details (here, nothing but `payment_method` was sent).
```json
{
  "message": "The name field is required. (and 6 more errors)",
  "code": "VALIDATION_FAILED",
  "request_id": "db09aebb-8a25-4a6c-8cba-886c144ed65e",
  "errors": {
    "name": ["The name field is required."],
    "phone": ["The phone field is required."],
    "address": ["The address field is required."],
    "address.name": ["The address.name field is required."],
    "address.phone": ["The address.phone field is required."],
    "address.line1": ["The address.line1 field is required."],
    "address.district_id": ["The address.district id field is required."]
  }
}
```

Response `422`: no `X-Cart-Token` (and not signed in), or the cart is empty.
```json
{
  "message": "There is nothing in your cart to order.",
  "code": "EMPTY_CART",
  "request_id": "07260c93-29a0-47a4-a41e-445717d43b0c"
}
```

Response `404`: the cart token is unknown, or that cart was already ordered or abandoned.
```json
{
  "message": "This cart is no longer available. Start a new one.",
  "code": "CART_TOKEN_INVALID",
  "request_id": "8c6a3ccf-2a93-4ea6-8c49-1603b548a978"
}
```

Response `403` `CUSTOMER_BLOCKED`, `409` `DUPLICATE_ORDER`, `403` `DELIVERY_RISK_TOO_HIGH`, `422` with `phone_code`: the
shop's order checks, as for Buy Now.

Response `429`: too many orders from that number or address in a minute (signed-in customers are counted per account).

**Frontend notes**

- Keep the `cart_token` cookie until the order is placed: the visitor's checkout *is* that cart. Don't call
  `POST /cart/claim` for a visitor.
- A retry with the same `Idempotency-Key` returns the same order only when the `phone` matches too.

<sub>End of `POST /api/v1/checkout` · [back to contents](#contents)</sub>

---

<a id="post-business-applications"></a>

### `POST /api/v1/business-applications`

**CHANGED** · 2026-11-30

What changed: the wholesale application became the **B2B Request (quotation)** form. The business type, trade
licence number, BIN/TIN, address, district, designation, alternate phone and the trade licence / NID files are gone.
New: `product_ids[]` (products picked from the shop), `brand_id` and up to 5 `attachments[]` (PDF, Word or images,
10 MB each). The buyer must send picked products, a written `interested_in`, or both.

A buyer asks for a quotation. Anybody may send one; a signed-in customer's request is linked to their account. Staff
with `business-applications.view` get an email. Files stay private and open only from the admin screen.

Auth: none (send the customer's token if signed in) · `multipart/form-data` · 5 requests an hour per address

**Body fields**

| Field | Required | Rules |
| --- | --- | --- |
| `contact_name` | Yes | Full name, up to 255 characters |
| `phone` | Yes | Bangladeshi mobile number (`01XXXXXXXXX`, `+8801…` also accepted) |
| `product_ids[]` | Yes, unless `interested_in` is sent | Products picked from the shop (search with `GET /products/suggest?q=`). Up to 20, no repeats, each a product the shop shows. Product only: no size or quantity |
| `interested_in` | Yes, unless `product_ids[]` is sent | "Other items or details": items not in the shop, quantities, specifications. Up to 2000 characters |
| `business_name` | No | Company / organization, up to 255 characters |
| `email` | No | Valid email, up to 255 characters |
| `brand_id` | No | `id` of an active brand. No longer on the form (the product picker replaced it); still accepted |
| `message` | No | Up to 2000 characters |
| `attachments[]` | No | Up to 5 files. PDF, DOC, DOCX, JPG, PNG or WebP, 10 MB each. One file may also be sent as `attachments` |
| `website` | No | Honeypot: never show it, never fill it |

**Example**

```http
POST /api/v1/business-applications
Content-Type: multipart/form-data
```
```text
contact_name   = Abdur Rahman
business_name  = Rahman Safety Traders
email          = rahman@example.com
phone          = 01712345678
product_ids[]  = 6
product_ids[]  = 1
interested_in  = Also 100 M10 nuts; delivery to Gazipur
message        = Needed before the end of December.
attachments[]  = spec.docx
attachments[]  = boq.pdf
```

Response `201`:
```json
{
  "data": {
    "id": 1,
    "message": "Thank you. We have received your request and will be in touch."
  }
}
```

Response `422`: a missing or bad field. Each file's error is keyed `attachments.<position>`, counting from 0.
```json
{
  "message": "Enter your name. (and 3 more errors)",
  "code": "VALIDATION_FAILED",
  "request_id": "f7b84240-5897-482c-903e-ebb5fa21361b",
  "errors": {
    "contact_name": ["Enter your name."],
    "phone": ["Enter a valid Bangladeshi mobile number."],
    "interested_in": ["Pick at least one product or describe what you need."],
    "attachments.0": ["Use a PDF, Word (DOC, DOCX) or image (JPG, PNG, WebP) file."]
  }
}
```

The other messages: `product_ids` → "Pick at most 20 products." or "One of the products is no longer available.
Please remove it and try again." (a draft, hidden or deleted product); `product_ids.<n>` → "A product is picked more
than once."; `attachments` → "Attach at most 5 files."; `attachments.<n>` → "Each file must be 10 MB or smaller.";
`brand_id` → "Choose a brand from the list."; `phone` → "Enter your mobile number." when empty.

Response `409`: the same mobile number already has a request that is New or Contacted.
```json
{
  "message": "A request from this mobile number is already being reviewed. We will be in touch.",
  "code": "BUSINESS_APPLICATION_EXISTS",
  "request_id": "f1e15415-9575-429f-ab63-cfc975d7fa9a"
}
```

Response `429`: more than 5 requests in an hour from one address.

**Frontend notes**

- Send it through `src/app/api/business-applications/route.ts` (files exceed the Server Action body limit); its
  body limit must allow 5 × 10 MB.

<sub>End of `POST /api/v1/business-applications` · [back to contents](#contents)</sub>

---

<a id="get-admin-business-applications"></a>

### `GET /api/v1/admin/business-applications`, `GET /api/v1/admin/business-applications/{id}`

**CHANGED** · 2026-11-30

What changed: `products` (picked products: `id`, `name` as it was when requested, `slug` or `null` once the product is
deleted) and, in the list, `products_count` are new. So are `business.brand_id` and `business.brand_preference`
(brand name; `null` = any suitable brand; only older requests have one).
`business.name`, `type`, `type_label`, `trade_license_number`, `address` can now be `null` (requests from the new
form leave them empty; older applications still have them). New files have `type` `attachment`, label
"Attachment". `q` also searches the email address.

Auth: token with permission `business-applications.view` · Query (list): `status`, `q`, `page`, `per_page`

Response `200` (one request, `GET …/1`):
```json
{
  "data": {
    "id": 1,
    "status": "new",
    "business": {
      "name": "Rahman Safety Traders",
      "type": null,
      "type_label": null,
      "trade_license_number": null,
      "bin_tin": null,
      "address": null,
      "district_id": null,
      "district": null,
      "interested_in": "Also 100 M10 nuts; delivery to Gazipur",
      "brand_id": null,
      "brand_preference": null
    },
    "contact": {
      "name": "Abdur Rahman",
      "designation": null,
      "phone": "+8801712345678",
      "email": "rahman@example.com",
      "alternate_phone": null
    },
    "products": [
      { "id": 6, "name": "Stainless Steel Hex Bolt", "slug": "stainless-steel-hex-bolt" },
      { "id": 1, "name": "ABC Dry Powder Fire Extinguisher", "slug": "abc-dry-powder-fire-extinguisher" }
    ],
    "message": "Needed before the end of December.",
    "documents": [
      {
        "id": 1,
        "type": "attachment",
        "label": "Attachment",
        "original_name": "spec.docx",
        "mime_type": "application/vnd.openxmlformats-officedocument.wordprocessingml.document",
        "size_bytes": 3507,
        "url": "http://127.0.0.1:8000/api/v1/admin/business-applications/1/documents/1"
      }
    ],
    "admin_note": null,
    "reviewed_by": null,
    "reviewed_at": null,
    "customer_id": null,
    "created_at": "2026-11-30T13:34:47.000000Z"
  }
}
```

The list returns the same shape without `documents` and `products` but with `documents_count` and `products_count`,
plus `meta.new` (count of New).

Response `403` / `401`: as for every admin endpoint (`FORBIDDEN` without the permission, `UNAUTHENTICATED` without a token).

**Frontend notes**

- Opening a file (`documents[].url`) is unchanged; Word files download instead of opening in the browser.

<sub>End of `GET /api/v1/admin/business-applications` · [back to contents](#contents)</sub>

---

<a id="put-admin-customers"></a>

### `PUT /api/v1/admin/customers/{customer}`

**CHANGED** · 2026-11-30

What changed: blocking a customer (`is_active: false`) now also refuses orders from that customer's
mobile numbers, including guest **Buy Now** without signing in. The request and response are unchanged.

Blocks or unblocks a customer, and renames one. On the Customers screen this backs the block toggle that
replaces the Delete button. A blocked customer is signed out on every device and can't sign in (password,
Google or code). Checkout and Buy Now are refused for the account's own mobile number and for any contact
number on the customer's own past orders, even when that number is marked trusted on the fraud page.
Unblocking lifts all of it. Rules staff set by hand on the fraud page are never touched. Both changes are
written to the activity log.

Auth: token with permission `customers.update`

**Body fields**

| Field | Required | Rules |
| --- | --- | --- |
| `is_active` | No | Boolean. `false` blocks, `true` unblocks |
| `name` | No | String, up to 255 characters |

**Example**

```http
PUT /api/v1/admin/customers/2
Authorization: Bearer <token>
Content-Type: application/json
```
```json
{
  "is_active": false
}
```

Response `200`: the customer.
```json
{
  "data": {
    "id": 2,
    "name": "Rafi Ahmed",
    "email": "customer@example.com",
    "phone": "+8801712345678",
    "is_active": false,
    "email_verified": true,
    "phone_verified": true,
    "account_type": "retail",
    "group": null,
    "addresses": [
      {
        "id": 1,
        "label": "Home",
        "name": "Rafi Ahmed",
        "phone": "+8801712345678",
        "district": { "id": 21, "name": "Dhaka" },
        "division_id": 20,
        "district_id": 21,
        "area": "Dhanmondi",
        "line1": "House 12, Road 4",
        "line2": null,
        "postcode": "1209",
        "is_default_shipping": true,
        "is_default_billing": true
      }
    ],
    "last_login_at": null,
    "created_at": "2026-09-20T14:00:23.000000Z"
  }
}
```

Response `422`: `is_active` is not true/false.
```json
{
  "message": "The is active field must be true or false.",
  "code": "VALIDATION_FAILED",
  "request_id": "84d0cffe-379d-43f2-9568-3c52242d007b",
  "errors": {
    "is_active": ["The is active field must be true or false."]
  }
}
```

Response `404`: no customer with that id (staff accounts are not customers).
```json
{
  "message": "The requested resource was not found.",
  "code": "NOT_FOUND",
  "request_id": "fefeaabf-945f-4f3a-8296-65db74a0d60d"
}
```

Response `403`: the role lacks `customers.update`.
```json
{
  "message": "You are not authorised to perform this action.",
  "code": "FORBIDDEN",
  "request_id": "9a7f6f55-cb8a-4045-8683-5f6bce48cbfc"
}
```

Response `401`: no token, or it expired.
```json
{
  "message": "Authentication is required to access this resource.",
  "code": "UNAUTHENTICATED",
  "request_id": "fa9e8d47-e5b3-4b0a-9caf-1628b678c4f0"
}
```

**What the blocked customer gets**

Signing in (`POST /api/v1/auth/login`), or any request with an old token: `403`
```json
{
  "message": "This account has been deactivated by the admin. Please contact us.",
  "code": "ACCOUNT_INACTIVE",
  "request_id": "f22f709d-c10e-4fdb-8e5e-9279638f0c6f"
}
```

`POST /api/v1/buy-now` (or checkout) with one of their numbers: `403`, the same answer as a number blocked
on the fraud page.
```json
{
  "message": "We cannot take orders from this number at the moment. Please contact us.",
  "code": "CUSTOMER_BLOCKED",
  "request_id": "eff6a7a5-47aa-4c06-b319-24e7e9484bec"
}
```

<sub>End of `PUT /api/v1/admin/customers/{customer}` · [back to contents](#contents)</sub>

---

<a id="post-admin-orders-invoices"></a>

### `POST /api/v1/admin/orders/invoices`

**NEW** · 2026-11-29

Several orders' invoices in one PDF, for printing a batch selected on the Orders screen.
Compact invoices are stacked on A4 pages, as many as fit, split by dashed lines. An invoice
is never split across two pages: one that does not fit in the space left starts the next
page (only an order of more than about 50 items, too tall for any page, runs over).

Auth: token with permission `orders.view`

**Body fields**

| Field | Required | Rules |
| --- | --- | --- |
| `ids` | Yes | List (array), at least 1 item, up to 100 items. The invoices follow this order |
| `ids[]` | Yes | Integer, no repeats, an existing order `id` (not the order number) |

**Example**

```http
POST /api/v1/admin/orders/invoices
Authorization: Bearer <token>
Content-Type: application/json
```
```json
{
  "ids": [12, 15, 18]
}
```

Response `200`: a PDF file (`application/pdf`), not JSON. The file name is in this header:
```http
Content-Type: application/pdf
Content-Disposition: attachment; filename="invoices-2026-11-29-3-orders.pdf"
```

Response `422`: a bad `ids`. Each error is keyed `ids` or `ids.<position>`, counting from 0.
```json
{
  "message": "An order is listed more than once. (and 2 more errors)",
  "code": "VALIDATION_FAILED",
  "request_id": "a22bc800-5946-478d-9ab8-c4b5421e775f",
  "errors": {
    "ids.0": ["An order is listed more than once."],
    "ids.1": ["Order 999999 does not exist."],
    "ids.2": ["An order is listed more than once."]
  }
}
```

The other messages: `ids` → "Select at least one order.", "Send the order ids as a list."
(ids sent as a string instead of an array) or "Print at most 100 orders at a time.";
`ids.<n>` → "Each order id must be a number."

Response `403`: the role lacks `orders.view`.
```json
{
  "message": "You are not authorised to perform this action.",
  "code": "FORBIDDEN",
  "request_id": "9a7f6f55-cb8a-4045-8683-5f6bce48cbfc"
}
```

Response `401`: no token, or it expired.
```json
{
  "message": "Authentication is required to access this resource.",
  "code": "UNAUTHENTICATED",
  "request_id": "dbccb195-ff61-448c-94ff-fe80aeb48d02"
}
```

**Frontend notes**

- Being a POST, it cannot be a plain link or go through `src/app/api/admin/download/route.ts` (GET only). Add a
  route handler, e.g. `src/app/api/admin/orders/invoices/route.ts`, that reads the `admin_token` cookie, forwards
  the JSON body to this endpoint with `Authorization: Bearer <token>`, and streams the PDF back with its
  `Content-Type` and `Content-Disposition` (pass JSON errors through with their status). The page calls it with
  `fetch(..., { method: "POST", body: JSON.stringify({ ids }) })`, then `URL.createObjectURL(await res.blob())`
  and opens it in a new tab to print, or saves it with the file name from `Content-Disposition`.
- In `OrdersManagement.tsx` a row click opens the order popup, so the row checkbox needs
  `onClick={(e) => e.stopPropagation()}`. Keep the selection as order ids, since the list refreshes every minute.

<sub>End of `POST /api/v1/admin/orders/invoices` · [back to contents](#contents)</sub>
