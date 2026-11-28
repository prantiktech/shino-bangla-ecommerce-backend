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

- [`GET /api/v1/admin/orders/invoices`](#get-admin-orders-invoices): **NEW** 2026-11-29

---

<a id="get-admin-orders-invoices"></a>

### `GET /api/v1/admin/orders/invoices`

**NEW** · 2026-11-29

Several orders' invoices in one PDF, for printing a batch selected on the Orders screen.
Compact invoices are stacked on A4 pages, as many as fit, split by dashed lines. An invoice
is never split across two pages: one that does not fit in the space left starts the next
page (only an order of more than about 50 items, too tall for any page, runs over).

Auth: token with permission `orders.view`

**Query parameters**

| Query | Type | Required | Notes |
| --- | --- | --- | --- |
| `ids` | string | Yes | Order ids, comma-separated. 1 to 100 ids; each an existing order `id` (not the order number); no repeats. The invoices follow this order |

There is no request body.

**Example**

```http
GET /api/v1/admin/orders/invoices?ids=12,15,18
Authorization: Bearer <token>
```

Response `200`: a PDF file (`application/pdf`), not JSON. It downloads with the name from this header:
```http
Content-Type: application/pdf
Content-Disposition: attachment; filename="invoices-2026-11-29-3-orders.pdf"
```

Response `422`: a bad `ids` (missing, more than 100, not a number, unknown, or repeated). Each
error is keyed `ids` or `ids.<position>`, counting from 0.
```json
{
  "message": "An order is listed more than once. (and 2 more errors)",
  "code": "VALIDATION_FAILED",
  "request_id": "87a95a45-c807-443d-92d7-81b149a526db",
  "errors": {
    "ids.0": ["An order is listed more than once."],
    "ids.1": ["Order 999999 does not exist."],
    "ids.2": ["An order is listed more than once."]
  }
}
```

The other messages: `ids` → "Select at least one order." or "Print at most 100 orders at a time.";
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
  "request_id": "9a7f6f55-cb8a-4045-8683-5f6bce48cbfc"
}
```

**Frontend notes**

- Files go through the download proxy, which only forwards listed paths: add
  `{ pattern: /^\/admin\/orders\/invoices$/, query: ["ids"], fallbackName: "invoices.pdf" }` to `ALLOWED` in
  `src/app/api/admin/download/route.ts` (add `inline: true` to open the PDF in a tab for printing), then link to
  `downloadUrl("/admin/orders/invoices", { ids: selected.join(",") })`.
- In `OrdersManagement.tsx` a row click opens the order popup, so the row checkbox needs
  `onClick={(e) => e.stopPropagation()}`. Keep the selection as order ids, since the list refreshes every minute.

<sub>End of `GET /api/v1/admin/orders/invoices` · [back to contents](#contents)</sub>
