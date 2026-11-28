# Frontend API changes

New and changed backend endpoints, written so that a developer **or an AI
coding assistant** can update the frontend (`shino-bangla-ecommerce-frontend`)
from this file alone.

## How to use this file

- Every entry is one API change. **Newest entries are at the top.**
- Each entry has the same sections, in the same order:
  1. **Summary**: what it is and why it exists.
  2. **Endpoint**: method, path, permission.
  3. **Request**: every parameter, with type, rules and an example.
  4. **Response**: status, headers, body.
  5. **Errors**: every error the frontend should handle.
  6. **Behaviour**: rules the UI should know about.
  7. **Frontend changes required**: file by file, with code to paste.
  8. **Checklist**: how to confirm the frontend work is done.
- **Only what is listed here changed.** Endpoints not listed here are
  unchanged; their reference is the generated `API.md` and the Postman
  collection in `postman/`.
- To an AI assistant reading this: apply the "Frontend changes required" section
  of the entry you were asked about. File paths are relative to the frontend
  repo root. Match the existing code style of each file; the snippets show the
  logic and names to use, not a demand to reformat surrounding code.

## Conventions that apply to every entry

| Topic | Rule |
|---|---|
| Base URL | Every path below is relative to `API_BASE_URL` from `src/lib/api/config.ts`, which already ends in `/api/v1`. So `GET /admin/orders/invoices` means `${API_BASE_URL}/admin/orders/invoices`. |
| Authentication | Back-office endpoints need the staff bearer token: `Authorization: Bearer <admin_token cookie>`. Server actions get it through `serverGet/serverPost` (`src/lib/api-client/server.ts`); **file downloads go through the proxy** `src/app/api/admin/download/route.ts`, which adds the token itself. |
| Error body | Every error is JSON: `{ "message": string, "code": string, "request_id": string, "errors"?: { [field]: string[] } }`. Branch on `code`, show `message`. `errors` is present only for `422 VALIDATION_FAILED`. |
| Money | JSON amounts are integer **poisha** (100 poisha = 1 taka). Files people open (PDF, spreadsheets) show taka. |
| Permissions | A `403 FORBIDDEN` means the staff member's role lacks the permission named in the entry. Hide the control with `useCan()` (`src/app/(admin)/components/permissions.tsx`) instead of letting it fail. |

---

## 2026-11-29 · NEW · Print invoices for several orders as one PDF

### 1. Summary

On the back-office **Orders** screen (`/admin/orders`) staff can tick several
orders and print all their invoices at once. The backend returns **one PDF**
holding a compact invoice for every selected order. As many invoices as fit
are stacked on each A4 page, separated by dashed cutting lines.

The existing single-order invoice (`GET /admin/orders/{id}/invoice`, the
"Invoice PDF" link in the order popup) is **unchanged**.

### 2. Endpoint

| | |
|---|---|
| Method | `GET` |
| Path | `/admin/orders/invoices` |
| Full URL example | `${API_BASE_URL}/admin/orders/invoices?ids=12,15,18` |
| Permission | `orders.view` (the same permission that shows the order list) |
| Route name (backend) | `api.v1.admin.orders.invoices` |

It is a `GET` (not `POST`) so that it works through the existing download
proxy and as a plain link, exactly like the single invoice.

### 3. Request

Query parameters:

| Name | Type | Required | Rules | Example |
|---|---|---|---|---|
| `ids` | string: order ids separated by commas | yes | 1 to **100** ids; each a whole number; each an existing order's `id` (the numeric `id`, **not** the order number like `261028-GEHFB`); no id twice | `ids=12,15,18` |

- The invoices appear in the PDF **in the order the ids are listed.** Send them
  in the order the rows are shown on screen.
- `ids[]=12&ids[]=15` is also accepted, but use the comma form: the download
  proxy forwards only one value per query key.
- No body, no other parameters.

### 4. Response

`200 OK`, the PDF file itself (not JSON):

```
HTTP/1.1 200 OK
Content-Type: application/pdf
Content-Disposition: attachment; filename="invoices-2026-11-29-3-orders.pdf"
```

- File name pattern: `invoices-<YYYY-MM-DD>-<count>-orders.pdf`
  (`-1-order.pdf` for a single order).
- Time: about 0.2 s for a handful of orders, about 3.5 s for 100. Show a
  "Preparing PDF…" state if you fetch it rather than linking to it.

### 5. Errors

All errors are JSON (see Conventions). With the proxy, the proxy turns them
into `{ "error": message }` with the same status.

| Status | `code` | When | What the UI should do |
|---|---|---|---|
| 401 | `UNAUTHENTICATED` | Token missing or expired | Send the user to the admin login (the proxy already answers 401 "Please sign in to the admin panel again." when there is no cookie) |
| 403 | `FORBIDDEN` | Role lacks `orders.view` | Should not happen if the button is hidden for them; show the message |
| 422 | `VALIDATION_FAILED` | See below | Show `message`; it is written for people |

422 cases, with the exact field keys in `errors`:

| Cause | `errors` key | Message |
|---|---|---|
| `ids` missing or empty | `ids` | "Select at least one order." |
| More than 100 ids | `ids` | "Print at most 100 orders at a time." |
| An id is not a number (e.g. `12,abc`) | `ids.1` (position, from 0) | "Each order id must be a number." |
| An id does not exist | `ids.<position>` | "Order 999999 does not exist." |
| The same id twice | `ids.<position>` for each copy | "An order is listed more than once." |

Example 422 body:

```json
{
  "message": "Order 999999 does not exist.",
  "code": "VALIDATION_FAILED",
  "request_id": "87a95a45-c807-443d-92d7-81b149a526db",
  "errors": { "ids.1": ["Order 999999 does not exist."] }
}
```

### 6. Behaviour

What the PDF looks like, so the UI can describe it:

- **A4, portrait.** Each invoice is a compact version of the normal invoice:
  store name (and logo if set), store address and phone, "Invoice · Order
  number · date · payment method - payment status", the order-number
  **barcode** (same Code 128 as the normal invoice, so the Scan station reads
  it), "Deliver to" address ("Billed to" is added only when it differs), the
  items (name, variant, SKU, quantity, unit price, line total), and the totals
  (subtotal, discount with coupon, VAT per rate, delivery, total, and Paid/Due
  for partly paid orders).
- **As many invoices per page as fit**, separated by a dashed line. Typical
  orders with 1 to 3 items fit 4 to 5 per page; bigger orders fewer.
- **An invoice is never split across two pages.** If the next invoice does not
  fit in the space left, the whole invoice starts on the next page. Example:
  invoices 1 and 2 fill most of page 1 and invoice 3 is large, so invoice 3
  goes entirely to page 2.
- The only exception: one order that is taller than a whole page by itself
  (more than about 50 items) starts on a fresh page and continues onto the next. The
  item table's column headings repeat on the continuation page.
- Bangla product names print correctly.

### 7. Frontend changes required

Three changes. Nothing else in the frontend needs to change.

#### 7.1 `src/app/api/admin/download/route.ts`: allow the new path through the proxy

The proxy only forwards paths on its `ALLOWED` list. Add one entry (next to
the existing invoice entry):

```ts
const ALLOWED: { pattern: RegExp; query: string[]; fallbackName: string; inline?: boolean }[] = [
  { pattern: /^\/admin\/orders\/\d+\/invoice$/, query: [], fallbackName: "invoice.pdf" },
  // NEW: several orders' invoices in one PDF. `ids` is "12,15,18".
  { pattern: /^\/admin\/orders\/invoices$/, query: ["ids"], fallbackName: "invoices.pdf" },
  // ...the other entries stay as they are
];
```

Choose one:
- As written above, the browser **downloads** the PDF.
- Add `inline: true` to the new entry and the PDF **opens in a browser tab**,
  where staff press Print directly. Use this with `target="_blank"` on the
  link (7.2). Recommended for a "Print" button.

#### 7.2 `src/app/(admin)/admin/orders/_components/OrdersManagement.tsx`: checkboxes and the print button

Use the existing helper `downloadUrl` from `src/app/(admin)/components/format.ts`
(it builds `/api/admin/download?path=...&ids=...`).

1. **Imports:** add `downloadUrl` to the existing import from
   `@/app/(admin)/components/format`, and `Printer` to the `lucide-react` import.

2. **State:** next to the other `useState` calls in the component:

   ```ts
   /** Orders ticked for bulk printing, by order id. Kept across pages and the 1-minute auto-refresh. */
   const [selected, setSelected] = useState<number[]>([]);
   const MAX_PRINT = 100; // the API's limit

   const toggleOne = (id: number) =>
     setSelected((prev) => (prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]));

   const visibleIds = list.data.map((o) => o.id);
   const allVisibleSelected = visibleIds.length > 0 && visibleIds.every((id) => selected.includes(id));
   const toggleAllVisible = () =>
     setSelected((prev) =>
       allVisibleSelected
         ? prev.filter((id) => !visibleIds.includes(id))
         : [...prev, ...visibleIds.filter((id) => !prev.includes(id))]
     );
   ```

   - Store **ids** (`o.id`), never row indexes: the list auto-refreshes every
     minute and rows can shift.
   - **Clear the selection when the filters change** (call `setSelected([])`
     wherever the filters are applied: the status tabs, the period presets,
     the payment filter, the search inputs, the selects, and "Clear filters").
     Do **not** clear it on page change or on the auto-refresh.

3. **Header checkbox:** add a first column before `#` in `<THead>`:

   ```tsx
   <th className={`${th} w-10`}>
     <input
       type="checkbox"
       aria-label="Select all orders on this page"
       checked={allVisibleSelected}
       onChange={toggleAllVisible}
     />
   </th>
   ```

4. **Row checkbox:** the row's `onClick` opens the order popup
   (`setViewing(o.id)`), so the checkbox cell **must stop the click from
   reaching the row**. Add as the first cell of each row:

   ```tsx
   <td className={td} onClick={(e) => e.stopPropagation()}>
     <input
       type="checkbox"
       aria-label={`Select order ${o.number}`}
       checked={selected.includes(o.id)}
       onChange={() => toggleOne(o.id)}
     />
   </td>
   ```

5. **Column count:** the table gains one column. Change
   `<LoadingRows cols={10} />` to `cols={11}` and the empty state's
   `<td colSpan={10}>` to `colSpan={11}`.

6. **The print bar:** show it above the table (just before `<TableShell>`) only
   when something is ticked:

   ```tsx
   {selected.length > 0 && (
     <div className="flex items-center gap-3 rounded-xl bg-orange-50 ring-1 ring-orange-200 px-4 py-2.5 text-sm">
       <span className="font-semibold text-slate-800">{selected.length} selected</span>
       {selected.length > MAX_PRINT && (
         <span className="text-red-600">Print at most {MAX_PRINT} orders at a time.</span>
       )}
       <div className="ml-auto flex items-center gap-2">
         <button type="button" className="text-slate-600 hover:underline" onClick={() => setSelected([])}>
           Clear selection
         </button>
         {selected.length <= MAX_PRINT && (
           <a
             href={downloadUrl("/admin/orders/invoices", { ids: selected.join(",") })}
             target="_blank"
             rel="noopener"
             className="inline-flex items-center gap-1.5 h-8 px-3 rounded-lg bg-[#FF5B00] text-white text-xs font-semibold hover:opacity-90"
           >
             <Printer className="w-3.5 h-3.5" />
             Print invoices ({selected.length})
           </a>
         )}
       </div>
     </div>
   )}
   ```

   - The ids go in the order they were ticked. To print in the on-screen
     order instead, sort `selected` by position in `list.data` before joining
     (ticked orders on other pages keep their ticked order after those).
   - Use `target="_blank"` if the proxy entry has `inline: true` (opens the
     PDF to print); without `inline`, the link simply downloads the file.

#### 7.3 Permission

Anyone who can see the Orders screen has `orders.view`, so no extra check is
needed. If you add the button anywhere else, wrap it in
`can("orders.view")` from `useCan()`.

### 8. Checklist

- [ ] Ticking a row's checkbox does **not** open the order popup.
- [ ] The header checkbox ticks and unticks every order on the current page.
- [ ] Ticks survive changing page and the 1-minute auto-refresh; they clear when a filter changes and with "Clear selection".
- [ ] With 1 to 100 orders ticked, "Print invoices (n)" gives one PDF holding every ticked order, in the expected order.
- [ ] With more than 100 ticked, the button is hidden and the limit message shows.
- [ ] In the PDF, no invoice is cut between two pages, invoices are separated by dashed lines, and the barcode scans on the Scan station.
- [ ] The single "Invoice PDF" link in the order popup still works as before.
