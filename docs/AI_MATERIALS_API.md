# AI Materials API (customer)

Recommendation only. The AI picks raw materials from the VFRB-owned catalog for one order. It never sets a price, quantity, yardage, stock level, order status or production step. A list stays `pending` until the customer answers, and staff review it afterwards. Contract tests: `tests/Feature/AiMaterialsContractTest.php`.

All routes need a Sanctum token with role `customer` and only work on the caller's own order (another customer's order returns 404). Base path `/api/customer`.

## POST /ai/recommend-materials
Request: `{ "order_id": 9 }` (required integer). Limit 10 per minute per user.

200:
```json
{
  "recommendation": "Short summary text.",
  "source": "ai",
  "materials": [{
    "rec_id": 2994, "order_id": 9, "material_id": 2,
    "material_name": "Cotton-Poly Blend Fabric (Navy)", "category": "Fabric", "unit": "yard",
    "ai_note": "Why this material fits.", "display_order": 0,
    "status": "pending", "customer_accepted": false, "accepted_at": null, "customer_note": null,
    "created_at": "...", "updated_at": "...",
    "id": 2, "name": "Cotton-Poly Blend Fabric (Navy)", "note": "Why this material fits.",
    "image_url": null, "description": null, "material_code": "MAT-FAB-002",
    "colour_match": "near", "spec_fit": null
  }]
}
```
- `source`: `ai` (model answered now), `cache` (earlier identical answer), `catalog_default` (model unavailable; the built-in list was used). Label it for the user.
- `colour_match`: `exact`, `near`, `other` or null. `spec_fit` is null unless VFRB material requirements apply.
- Never present: quantity, yardage, price, cost, stock, estimated range.
- Errors: 422 `order_id` missing or the order cannot be recommended for; 404 not your order; 403 not a customer; 409 a list is already being generated (wait), or 409 `Materials for this order are locked.` once production started, stock was issued or staff recorded a verdict; 429 rate limit; 500 `Could not generate recommendations. Try again.`

## GET /orders/{id}/ai-recommendation
200 `{ "recommendation": null }` when none, else
`{ "recommendation": { "rec_id", "status", "customer_accepted", "source", "materials_json": { "<name>": { "category", "unit", "id", "name", "note", "image_url", "description", "material_code", "colour_match", "spec_fit" } }, "notes" } }`.
`status`: `ready` (waiting for the customer), `accepted`, `rejected`.

## GET /materials-catalog
`{ "materials": [{ "material_id", "material_name", "category", "unit", "image_url" }] }`. VFRB-owned materials only; no stock or cost.

## POST /orders/{id}/accept-materials and /reject-materials
Request: `{ "notes": "optional, max 1000" }`. The first answer wins.
- 200 `{ "message", "materials_accepted": true|false, "already_accepted": false }` (accept) or `{ "message", "materials_accepted": false }` (reject): recorded, staff notified.
- 200 with `already_accepted: true` or `already_rejected: true`: the same answer was repeated; nothing changed.
- 409 `{ "message", "materials_accepted", "already_accepted"|"already_rejected": true }`: the opposite answer was already given; nothing changed.
- 422: the order has no recommendation yet.
- 409 `Materials for this order are locked.`: production started, stock issued or a staff verdict recorded; nothing changes.

## POST /orders/{id}/select-materials
Customer picks their own VFRB-owned materials instead. Replaces the list once; unknown, duplicate or client-owned ids are rejected.

## Human review
Every list is a suggestion. Staff give a per-line verdict (`PATCH /api/admin/material-recommendations/{recId}/feedback`) and decide the real materials, quantities and purchases outside this API.
