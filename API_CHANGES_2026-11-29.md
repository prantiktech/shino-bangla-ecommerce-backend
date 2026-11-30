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

- [`PUT /api/v1/admin/customers/{customer}`](#put-admin-customers): **CHANGED** 2026-11-30 (block / unblock)
- [`POST /api/v1/admin/orders/invoices`](#post-admin-orders-invoices): **NEW** 2026-11-29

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
