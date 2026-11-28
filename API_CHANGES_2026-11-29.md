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

**Query fields**

| Field | Required | Rules |
| --- | --- | --- |
| `ids` | Yes | Order ids, comma-separated (`12,15,18`). 1 to 100 ids; each an existing order `id` (not the order number); no repeats. The invoices follow this order |

**Example**

```http
GET /api/v1/admin/orders/invoices?ids=12,15,18
Authorization: Bearer <token>
```

Response `200`: a PDF file (`application/pdf`), downloaded as
`Content-Disposition: attachment; filename="invoices-2026-11-29-3-orders.pdf"`.

**Errors**

| Status | `code` | When |
| --- | --- | --- |
| 401 | `UNAUTHENTICATED` | No token, or it expired |
| 403 | `FORBIDDEN` | The role lacks `orders.view` |
| 422 | `VALIDATION_FAILED` | `ids` missing, more than 100, not a number, unknown, or repeated. `errors` is keyed `ids`, or `ids.<position>` from 0, e.g. `{"ids.1": ["Order 999999 does not exist."]}` |

**Frontend notes**

- Files go through the download proxy, which only forwards listed paths: add
  `{ pattern: /^\/admin\/orders\/invoices$/, query: ["ids"], fallbackName: "invoices.pdf" }` to `ALLOWED` in
  `src/app/api/admin/download/route.ts` (add `inline: true` to open the PDF in a tab for printing), then link to
  `downloadUrl("/admin/orders/invoices", { ids: selected.join(",") })`.
- In `OrdersManagement.tsx` a row click opens the order popup, so the row checkbox needs
  `onClick={(e) => e.stopPropagation()}`. Keep the selection as order ids, since the list refreshes every minute.

<sub>End of `GET /api/v1/admin/orders/invoices` · [back to contents](#contents)</sub>
