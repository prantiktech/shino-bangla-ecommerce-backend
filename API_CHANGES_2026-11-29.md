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

- [`POST /api/v1/admin/orders/invoices`](#post-admin-orders-invoices): **NEW** 2026-11-29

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
