# Nepal Hyperlocal API Reference

This document describes the routes currently declared by the repository's customer, vendor, super-admin and payment route files, together with request contracts checked against their controllers. It is an implementation reference, not a promise of unimplemented features.

## 1. Base URL and conventions

**Local:** `http://127.0.0.1:8000`  
**Configured production URL:** `https://nepal-hyperlocal-api.onrender.com`

The custom route groups are mounted without Laravel's usual `/api` prefix:

- Customer: `/customer`
- Vendor: `/admin`
- Super admin: `/superadmin`
- Payments: `/payments`

Use `Accept: application/json` on API requests. For JSON bodies, send `Content-Type: application/json`. For file uploads, use `multipart/form-data` and let the HTTP client set the multipart boundary.

Authenticated endpoints use:

```http
Authorization: Bearer YOUR_SANCTUM_TOKEN
Accept: application/json
```

Customer tokens authenticate through `auth:sanctum` and the `customer.only` middleware. Vendor and super-admin tokens authenticate through `auth:admin`. Do not interchange tokens between these guards.

Validation failures generally return HTTP 422 with field errors. Authorization failures may return 401 or 403; missing records commonly return 404. Some endpoints use different response envelopes (`success`, `status`, `message`, `data`), so clients should not assume one identical JSON wrapper for every route.

## 2. Customer and public marketplace API

### 2.1 Public discovery and authentication

| Method | Endpoint | Purpose | Request |
|---|---|---|---|
| GET | `/customer/categories` | List public categories | No body |
| GET | `/customer/brands` | List public brands | Query: `search`, `featured`, `per_page` |
| GET | `/customer/brands/{slug}` | View a brand by slug | URL slug |
| GET | `/customer/shops/{slug}` | Public shop storefront | URL slug; optional `search`, `category_id` |
| GET | `/customer/marketplace/products` | Browse marketplace products | Query filters listed below |
| GET | `/customer/shops/{slug}/reviews` | Public reviews for a shop | URL slug; pagination/filtering as supported by controller |
| GET | `/customer/products/{slug}/reviews` | Public reviews for a product | URL slug; pagination/filtering as supported by controller |
| POST | `/customer/register` | Create customer account and issue token | JSON |
| POST | `/customer/login` | Authenticate customer and issue token | JSON |
| POST | `/customer/forgot-password` | Request email reset code | JSON |
| POST | `/customer/reset-password` | Reset password with email code | JSON |

**Public brand listing query parameters**

- `search`: optional text matched against brand name or slug.
- `featured`: optional boolean-like filter; when true, returns featured brands only.
- `per_page`: optional page size; defaults to 20 and is clamped to 1–100.
- Only active brands are returned. There is no public `is_active` query filter.

**Public shop storefront query parameters**

- `search`: optional string, maximum 100 characters; searches product name and shop-specific SKU.
- `category_id`: optional integer referring to an existing category.
- The product inventory is paginated at 16 records per page.
- The response also includes up to 6 currently eligible sale products in `sale_products`.
- The endpoint is `/customer/shops/{slug}`. A public `GET /customer/shops` shop-directory endpoint is not defined in the current customer routes.

**Marketplace product query parameters**

| Parameter | Validation / behavior |
|---|---|
| `q` | Optional string, max 100; searches product name/description and shop name |
| `category_id` | Optional integer; must exist in `categories.id` |
| `brand_id` | Optional integer; must exist in `brands.id` |
| `latitude` | Numeric from -90 to 90; required when `longitude` is supplied |
| `longitude` | Numeric from -180 to 180; required when `latitude` is supplied |
| `radius` | Optional numeric value from 1 to 100 km; defaults to 10 km |
| `sort` | `nearest`, `cheapest`, `expensive`, or `latest` |
| `per_page` | Integer from 1 to 100; defaults to 20 |

When coordinates are supplied, the marketplace filters shops to the requested radius and can sort by distance. Without coordinates, `nearest` falls back to latest listings. The default ordering is nearest when coordinates are present and latest otherwise. Only available, in-stock listings from active shops with active, KYC-verified and authorized owners are returned.

Customer registration body:

```json
{
  "name": "Customer Name",
  "email": "customer@example.com",
  "password": "password123",
  "phone": "+9779800000000"
}
```

- `name`, `email`, and `password` are required; password minimum is 8 characters.
- `phone` is optional, maximum 20 characters and unique when supplied.
- An optional guest-cart identifier can be sent in `X-Session-ID` or `X-Guest-Token`; the server attempts to merge that guest cart after successful registration.

Customer login body:

```json
{ "login": "customer@example.com", "password": "password123" }
```

- `login` accepts an email address or a phone number in international/numeric format.
- Inactive customer accounts are denied.
- Successful registration/login returns a Sanctum token. Store it securely and send it as a Bearer token for protected customer routes.

Forgot-password body: `{"email":"customer@example.com"}`. The response is intentionally generic so callers cannot determine whether an email is registered. Reset body:

```json
{
  "email": "customer@example.com",
  "token": "123456",
  "password": "newpassword123",
  "password_confirmation": "newpassword123"
}
```

The customer reset code expires after 15 minutes. Public customer auth routes are throttled at the route group level (5 requests/minute); the reset flow also applies its own limits.

### 2.2 Customer account

All routes in this subsection require customer authentication.

| Method | Endpoint | Purpose | Request |
|---|---|---|---|
| POST | `/customer/change-password` | Change current password | JSON below |
| POST | `/customer/logout` | Revoke current access token | No body |
| GET | `/customer/profile` | Read profile | No body |
| POST | `/customer/profile` | Update profile | Controller-validated JSON fields |
| POST | `/customer/deactivate` | Deactivate own account | No body |
| GET | `/customer/dashboard` | Customer dashboard summary | No body |
| GET | `/customer/dashboard/orders-history` | Dashboard order history | No body |
| GET | `/customer/dashboard/orders-details/{orderNumber}` | Dashboard order details | URL order number |

Change-password body:

```json
{
  "old_password": "current-password",
  "new_password": "new-password",
  "new_password_confirmation": "new-password"
}
```

The new password must be at least 8 characters, confirmed, and different from the old password. A successful change revokes the customer's existing tokens; log in again.

### 2.3 Saved addresses

All routes require customer authentication and operate on the authenticated customer's own addresses.

| Method | Endpoint | Purpose |
|---|---|---|
| GET | `/customer/addresses` | List saved addresses |
| POST | `/customer/addresses` | Create address |
| GET | `/customer/addresses/show/{customerAddress}` | View an owned address |
| PUT | `/customer/addresses/{customerAddress}` | Update an owned address |
| PATCH | `/customer/addresses/default/{customerAddress}` | Make an owned address default |
| DELETE | `/customer/addresses/{customerAddress}` | Delete an owned address |

Create-address body:

```json
{
  "full_name": "Customer Name",
  "phone": "9800000000",
  "address_line_1": "Street and house",
  "address_line_2": "Landmark (optional)",
  "city": "Dhangadhi",
  "state": "Sudurpashchim",
  "postal_code": "10900",
  "country": "Nepal",
  "is_default": true
}
```

Required: `full_name`, `phone`, `address_line_1`, `city`. Other fields are optional. The first saved address becomes default automatically. Update accepts the same address fields as partial updates.

### 2.4 Cart

Cart routes are outside the customer-authenticated route group. A guest must send `X-Session-ID` or `X-Guest-Token`; if the request has a Laravel session, its session ID is used as a fallback. An authenticated customer uses their account cart. An authenticated non-customer account is rejected. The `sync` endpoint requires customer authentication.

| Method | Endpoint | Purpose |
|---|---|---|
| GET | `/customer/cart` | Read current cart |
| POST | `/customer/cart` | Add an item |
| GET | `/customer/cart/count` | Get cart item count |
| PUT | `/customer/cart/{id}` | Update cart line |
| DELETE | `/customer/cart/{id}` | Remove cart line |
| DELETE | `/customer/cart/clear` | Clear cart |
| POST | `/customer/cart/sync` | Synchronize/merge guest cart for signed-in customer |

Add-item body: `{"shop_product_id":123,"quantity":2,"attributes":{"size":"M"}}`. `shop_product_id` and positive integer `quantity` are required; `attributes` is an optional array. Update body: `{"quantity":3,"attributes":{"size":"M"}}`; quantity is required and attributes optional. Sync body: `{"items":[{"shop_product_id":123,"quantity":2,"attributes":{"size":"M"}}]}`; items is a required non-empty array with the same required item fields. Cart lines may represent different attribute selections for the same shop listing. Cart availability is revalidated during checkout; a cart entry is not a stock reservation.

### 2.5 Checkout and reservations

All checkout routes require customer authentication.

| Method | Endpoint | Purpose |
|---|---|---|
| GET | `/customer/checkout/preview` | Calculate current cart availability and totals |
| POST | `/customer/checkout/prepare` | Prepare checkout grouping and eligible items |
| POST | `/customer/checkout` | Create checkout draft |
| POST | `/customer/checkout/{checkoutId}/reserve` | Reserve stock for checkout |
| POST | `/customer/checkout/{checkoutId}/release` | Release checkout reservations |
| POST | `/customer/checkout/{checkoutId}/groups/{groupId}/place` | Place one checkout group |
| GET | `/customer/checkout/{checkoutId}` | Read checkout and groups |

Prepare body (and optional `payment_methods` on checkout draft creation):

```json
{
  "payment_methods": {
    "12": "online",
    "18": "cod"
  }
}
```

The keys are shop IDs; values are checkout categories `online` or `cod`. They are not gateway names. The checkout design supports at most one COD group and one Online group. The Online group can contain eligible items from multiple shops; the customer later chooses one platform gateway for that group.

Create-checkout body:

```json
{
  "customer_name": "Customer Name",
  "customer_phone": "9800000000",
  "shipping_address": {
    "full_name": "Customer Name",
    "phone": "9800000000",
    "address_line_1": "Street",
    "address_line_2": null,
    "city": "Dhangadhi",
    "state": "Sudurpashchim",
    "postal_code": "10900",
    "country": "Nepal"
  },
  "billing_address": null,
  "customer_note": "Delivery note"
}
```

The checkout controller requires `customer_name`, `customer_phone`, and `shipping_address`; `billing_address` and `customer_note` are optional. The create-draft request also accepts optional `payment_methods` using the same shop-ID-to-`online`/`cod` mapping shown above. `customer_note` is limited to 1000 characters. The address values are stored as checkout snapshots; they are not a customer-address ID.

Reservation and release routes identify the checkout in the URL and do not require an additional body in the controller action. The place-group route identifies both checkout and group in the URL. The checkout service rechecks ownership, expiry, group state, reservation quantities, stock and payment state. Do not assume a successful preview guarantees a later reservation or placement.

### 2.6 Orders, quantity decisions and returns

All routes require customer authentication.

| Method | Endpoint | Purpose |
|---|---|---|
| GET | `/customer/orders` | List own orders |
| GET | `/customer/orders/{id}` | View own order |
| POST | `/customer/orders/{id}/quantity-decisions` | Respond to shop quantity-change decisions |
| GET | `/customer/orders/returns` | List own return requests |
| GET | `/customer/orders/returns/{id}` | View own return request |
| POST | `/customer/orders/{orderId}/returns` | Request return for an order |

Quantity-decision body: `{"items":[{"order_item_id":456,"decision":"approved"}]}`. `items` must be a non-empty array; each item requires a distinct `order_item_id` and `decision` of `approved` or `rejected`.

Return request body (send multipart form data when uploading photos):

```json
{
  "reason": "damaged",
  "note": "The item arrived damaged.",
  "items": [
    { "order_item_id": 456, "quantity": 1 }
  ],
  "photos": ["<image file>", "<image file>"]
}
```

- `reason` is required and must be one of `damaged`, `incorrect`, `defective`, or `change_of_mind`.
- `items` is required; each row needs `order_item_id` and integer `quantity` of at least 1.
- Up to five optional image files are accepted; each must be an image up to 5 MB.
- The order must belong to the authenticated customer. Service-level rules check eligible quantities and return state.

### 2.7 Customer reviews

| Method | Endpoint | Purpose |
|---|---|---|
| GET | `/customer/reviews/mine` | List own reviews |
| POST | `/customer/orders/{orderId}/reviews/shop` | Review a shop from a purchased order |
| POST | `/customer/orders/{orderId}/items/{orderItemId}/reviews` | Review a purchased product line |
| POST | `/customer/reviews/{reviewId}/like` | Like an approved review |
| DELETE | `/customer/reviews/{reviewId}/like` | Remove own like |
| POST | `/customer/reviews/{reviewId}/reports` | Report a review |

Shop/product review body:

```json
{ "rating": 5, "title": "Good experience", "body": "A short review." }
```

`rating` is required (integer 1–5); `title` is optional (max 120 characters); `body` is optional (max 5000). Reviews are submitted for moderation. Report body: `{"reason":"Inaccurate information","details":"Optional context" }`; `reason` is required (max 100), `details` optional (max 2000).

### 2.8 Notifications

| Method | Endpoint | Purpose |
|---|---|---|
| GET | `/customer/notifications` | List own notifications |
| PATCH | `/customer/notifications/{id}/read` | Mark one notification read |
| PATCH | `/customer/notifications/read-all` | Mark all read |
| DELETE | `/customer/notifications/{id}` | Delete own notification |

All require customer authentication.

## 3. Vendor API (`/admin`)

### 3.1 Registration and authentication

| Method | Endpoint | Purpose | Request |
|---|---|---|---|
| POST | `/admin/register-request` | Submit vendor account registration | JSON |
| POST | `/admin/login` | Vendor login | JSON |
| POST | `/admin/forgot-password` | Request password reset | JSON |
| POST | `/admin/reset-password` | Complete password reset | JSON |

Registration body: `name`, `email`, `password`, `contact_no` are required; `address` optional. Password minimum is 8. Login body: `email`, `password`. Vendor registration/login are throttled at 5 requests/minute; password reset routes at 3 requests/minute.

Vendor forgot/reset-password uses the admin password reset controller. Follow its reset token/email/password contract; do not reuse the customer six-digit-code flow without checking the vendor reset implementation.

### 3.2 Authenticated vendor account

| Method | Endpoint | Purpose |
|---|---|---|
| GET | `/admin/me` | Read authenticated vendor profile |
| POST | `/admin/logout` | Revoke current token |
| POST | `/admin/change-password` | Change password |
| PUT | `/admin/update` | Update vendor profile |
| POST | `/admin/update-image` | Upload profile image |
| DELETE | `/admin/delete` | Deactivate/delete own vendor account through guarded workflow |
| POST | `/admin/upload-kyc` | Upload identity/business verification files |

Change-password body uses `old_password`, `new_password`, and `new_password_confirmation`; new password must be at least 8 characters and differ from the old password. Profile update accepts partial `name`, `contact_no`, `address`, and `email`. Profile image field is `image` (JPEG/PNG/JPG, max 2 MB).

KYC upload uses multipart form data:
- `id_proof`: optional after a previously stored document; otherwise required unless a business license is supplied. JPG/JPEG/PNG/PDF, max 2 MB.
- `business_license`: optional JPG/JPEG/PNG/PDF, max 5 MB.
- `id_proof_type`: required with a new `id_proof`, max 50 characters.
KYC files are stored on the private disk. Replacing a document is restricted once its verification is in a non-editable review state, except the rejected/not-submitted cases handled by the controller.

Vendor write routes are protected by `auth:admin` and `vendor.active_for_writes`. Shop-scoped routes also use `assign_shop`. The business authorization rule requires an active, KYC-verified and `is_verified` vendor. Suspended/unverified vendors should not be assumed to have write access. Vendor notifications use `auth:admin` but are deliberately outside the write-authorization middleware.

### 3.3 Shops

| Method | Endpoint | Purpose |
|---|---|---|
| GET | `/admin/shops` | List shops owned by vendor |
| POST | `/admin/shops` | Submit new shop application |
| GET | `/admin/shop/profile` | View assigned shop |
| PUT | `/admin/shop/profile` | Update shop configuration |
| POST | `/admin/shop/profile/branding` | Upload shop logo/cover |
| PATCH | `/admin/shop/toggle-open` | Toggle physical shop open state |
| DELETE | `/admin/shop/profile` | Request guarded shop soft deletion |

Shop creation requires `shop_name` and `description`. Optional fields: `business_email`, `contact_no`, `address`, `theme_color`, `opening_hours` (array), `logo` (image max 2 MB), `cover_image` (image max 4 MB), and `accepted_payment_methods` (array, if supplied it must contain at least one value). Accepted method values are `cod`, `khalti`, `esewa`, or `not_supported`; values must be distinct, and `not_supported` cannot be combined with other values.

Shop update accepts partial `shop_name`, `description`, `theme_color`, `business_email`, `contact_no`, `address`, `map_location`, `latitude`, `longitude`, `opening_hours`, `social_links`, `meta_title`, `meta_description`, and `accepted_payment_methods`. The payment-method array follows the same allowed values and exclusivity rule. Branding upload fields are `logo` and `cover_image`.

`is_open` represents whether customers can physically visit the shop; it is not the online-order availability switch. Shop deletion is blocked while the shop has unresolved order, return, refund, payout, reservation or payment obligations.

### 3.4 Vendor dashboard

| Method | Endpoint | Purpose |
|---|---|---|
| GET | `/admin/dashboard/index` | Vendor dashboard |
| GET | `/admin/dashboard/stats` | Assigned-shop statistics |
| GET | `/admin/dashboard/chart` | Assigned-shop chart data |
| GET | `/admin/dashboard/recent-orders` | Recent shop orders |

The first route requires vendor write authorization; the shop-scoped dashboard routes also require an assigned shop.

### 3.5 Vendor products

| Method | Endpoint | Purpose |
|---|---|---|
| POST | `/admin/products/store` | Create/attach catalogue product and shop listing |
| GET | `/admin/products/all` | List assigned-shop products |
| GET | `/admin/products/single/{product_id}` | Get one assigned-shop listing |
| PUT | `/admin/products/local/{id}` | Update shop listing price/stock/settings |
| POST | `/admin/products/local/image/{product_id}` | Upload local storefront image |
| DELETE | `/admin/products/local/{product_id}` | Soft-delete local listing |
| DELETE | `/admin/products/local/force-delete/{product_id}` | Permanently remove eligible local listing |
| PUT | `/admin/products/global/{product_id}` | Update global catalogue product when authorized |
| POST | `/admin/products/global/image/{product_id}` | Upload catalogue image |
| DELETE | `/admin/products/global/{product_id}` | Soft-delete global product when authorized |
| DELETE | `/admin/products/global/force-delete/{product_id}` | Permanently remove eligible global product |

The shared `POST /admin/products/store` body supports either attaching an existing `product_id` or creating a new catalogue product using `name` and `unit`. When `product_id` is supplied, `name` and `unit` are not required; when creating a new catalogue product, both are required. Shop-scoped creation requires `price` and `stock`; without an assigned shop, those fields are optional. `global_sku` is allowed only for a super-admin and is prohibited for vendors. `shop_sku` is allowed only when a shop is assigned and is prohibited otherwise.

Other supported fields include `category_id`, `brand_id`, `description`, `video_url`, `has_variants`, `attributes`, `catalog_image`, `local_image`, `sale_price`, `min_order`, `max_order`, `sale_start`, `sale_end`, and `is_available`. `sale_price` must be lower than `price`; if one sale date is supplied, the paired date is required, and `sale_end` must be after `sale_start`. Image uploads use multipart form data. Catalogue and local images are limited to JPEG/PNG/JPG/WEBP and 2 MB each.

Listing filters on `GET /admin/products/all` include `q`, `price`, `min_price`, `max_price`, `status` (`out_of_stock`, `low_stock`, `inactive`, `active`), `category_id`, `brand_id`, `sort_by` (`price`, `stock`, `created_at`, `updated_at`), `sort_order` (`asc`/`desc`) and `per_page` (1–100).

Local update accepts partial `price`, `sale_price`, `stock`, `min_order`, `max_order`, `is_available`, `sale_start`, and `sale_end`. Local image upload field is `local_image`. Catalogue image upload field is `catalog_image`.

Product deletion is guarded to preserve historical order, inventory, checkout and payment references. Permanent deletion is not a general-purpose cleanup endpoint.

### 3.6 Orders and fulfillment

| Method | Endpoint | Purpose |
|---|---|---|
| GET | `/admin/shop/orders` | List assigned-shop orders |
| GET | `/admin/shop/orders/{id}` | View assigned-shop order |
| POST | `/admin/shop/orders/{id}/fulfillment/decisions` | Submit item fulfillment/quantity decisions |
| PATCH | `/admin/shop/orders/{id}/fulfillment/status` | Advance shop fulfillment stage |
| POST | `/admin/shop/orders/{id}/items/{itemId}/cancellation-request` | Request cancellation of an order item |
| POST | `/admin/shop/orders/{id}/returns/{returnId}/shop-response` | Submit shop response to return |

Shop quantity-decision body: `{"items":[{"order_item_id":456,"accepted_quantity":2,"rejection_reason":"Only two units remain"}]}`. Each row requires a distinct order item ID and non-negative accepted quantity; rejection reason is optional (max 1000). Stage update body: `{"status":"processing"}`; accepted values are `processing`, `packed`, or `ready_for_pickup`. Item cancellation request body: `{"quantity":1,"reason":"Item unavailable"}` (quantity at least 1; reason required, max 1000). Shop return response body: `{"response":"accept","note":"We accept the return."}`; response is `accept` or `dispute`, and note is required (max 2000). A shop cannot bypass customer approval where a quantity change requires it. The workflow stages are Accepted, Processing, Packed, Ready for pickup and Dispatched. Quantity-change/cancellation decisions are constrained by the order's current stage.

### 3.7 Payouts, category requests and notifications

| Method | Endpoint | Purpose |
|---|---|---|
| GET | `/admin/shop/payout-requests` | List shop payout requests |
| POST | `/admin/shop/payout-requests` | Create payout request |
| GET | `/admin/shop/category-requests/my-requests` | List this shop's category requests |
| POST | `/admin/shop/category-requests` | Submit category request |
| PUT | `/admin/shop/category-requests/{id}` | Update pending category request |
| DELETE | `/admin/shop/category-requests/{id}` | Delete pending category request |
| GET | `/admin/notifications` | List vendor notifications |
| PATCH | `/admin/notifications/{id}/read` | Mark notification read |
| PATCH | `/admin/notifications/read-all` | Mark all notifications read |
| DELETE | `/admin/notifications/{id}` | Delete notification |

Category request body: `name` (required, max 255), `reason` (optional, max 1000), `suggested_parent_id` (optional integer referring to an active, non-deleted category). Vendor request listing accepts `per_page` (default 15; no explicit maximum is applied in this controller). Only pending requests can be edited or deleted.

Payout request body: `{"amount":"500.00","payment_method":"BANK_TRANSFER","payment_details":{"account_name":"Account holder","bank_name":"Bank","account_number":"0000000000"}}`. Required fields are `amount` (numeric, two decimal places, minimum 100), `payment_method` (`ESEWA`, `KHALTI`, or `BANK_TRANSFER`) and non-empty `payment_details` array. Amount cannot exceed available shop balance, and only one pending request per shop is allowed. Do not treat a payout request as an immediate bank transfer: platform approval and status processing are separate. Super-admin status body accepts `approved`, `rejected`, or `completed`, plus optional `admin_note` (max 500).

## 4. Super-admin API (`/superadmin`)

Every route in this section requires `auth:admin` and `super_admin`.

### 4.1 Dashboard, vendors and KYC

| Method | Endpoint | Purpose |
|---|---|---|
| GET | `/superadmin/super/dashboard` | Platform dashboard |
| GET | `/superadmin/list` | List/search vendor/admin accounts |
| GET | `/superadmin/kyc/view/{id}/{type}` | View a stored KYC document |
| POST | `/superadmin/kyc/change-status/{id}` | Approve/reject KYC |
| POST | `/superadmin/change-status/{id}` | Change vendor account status |
| DELETE | `/superadmin/delete/{id}` | Soft-delete vendor account |
| DELETE | `/superadmin/force-delete/{id}` | Permanently delete eligible vendor |
| POST | `/superadmin/restore/{id}` | Restore soft-deleted vendor |
| PATCH | `/superadmin/business-authorization/{id}` | Change vendor business authorization |

KYC status body: `{"status":"rejected","reason":"Document is unreadable"}`; status is `verified`, `rejected`, or `pending`, and reason is required when rejected (max 255). Account status body: `{"status":"suspended"}`; values are `active`, `pending`, or `suspended`. Business authorization body: `{"is_verified":true}`; granting it requires active account status and verified KYC. Vendor list query filters include `search`, `status`, `kyc_status`, and `only_trashed`. Pagination is fixed at 10 records per page. KYC document type is `id_proof` or `license`. KYC documents are private files; use the authenticated endpoint rather than attempting to construct a public storage URL. Permanent vendor deletion currently returns HTTP 409 and is disabled.

### 4.2 Payouts and refunds

| Method | Endpoint | Purpose |
|---|---|---|
| GET | `/superadmin/payouts` | List platform payout requests |
| PATCH | `/superadmin/payout-requests/{id}/status` | Process payout status |
| GET | `/superadmin/refunds` | List refunds (optional `status` filter) |
| GET | `/superadmin/refunds/{id}` | View refund |
| PATCH | `/superadmin/refunds/{id}/status` | Advance refund status |

Refund list query: optional `status` = `pending`, `processing`, `completed`, or `failed`.

Refund status body:

```json
{
  "status": "completed",
  "admin_note": "Manual transfer confirmation or gateway processing note",
  "gateway_reference": "GATEWAY-REFUND-REFERENCE",
  "gateway_response": {}
}
```

`status` is required and accepts `processing`, `completed`, or `failed` in the update action. `admin_note` is optional, nullable text up to 2000 characters. `gateway_reference` is optional, nullable text up to 255 characters. `gateway_response` is optional, nullable array. Allowed transitions: pending → processing; processing → completed/failed; failed → processing. Completed is terminal. For manual COD refunds, record transfer details in `admin_note` before completion. For eSewa/Khalti refunds, a confirmed `gateway_reference` is required before completion. This endpoint records refund processing/status; it does not itself call a gateway refund API.

### 4.3 Category requests and catalogue

| Method | Endpoint | Purpose |
|---|---|---|
| GET | `/superadmin/category-requests` | List vendor category requests |
| POST | `/superadmin/category-requests/approve/{id}` | Approve and create/link category |
| POST | `/superadmin/category-requests/reject/{id}` | Reject category request |
| GET | `/superadmin/categories` | List categories |
| POST | `/superadmin/categories` | Create category |
| GET | `/superadmin/categories/{category}` | View category |
| PUT/POST | `/superadmin/categories/{category}` | Update category |
| DELETE | `/superadmin/categories/{category}` | Delete eligible category |
| PATCH | `/superadmin/shops/{id}/status` | Change shop status |
| POST | `/superadmin/products/store` | Create catalogue product or shop listing according to context |
| PUT | `/superadmin/products/global/{product_id}` | Update global product |
| POST | `/superadmin/products/global/image/{product_id}` | Upload catalogue image |
| DELETE | `/superadmin/products/global/{product_id}` | Delete global product when permitted |
| GET | `/superadmin/brands` | List brands |
| POST | `/superadmin/brands` | Create brand |
| GET | `/superadmin/brands/{brand}` | View brand |
| PUT/POST | `/superadmin/brands/{brand}` | Update brand |
| DELETE | `/superadmin/brands/{brand}` | Delete eligible brand |

Super-admin category-request listing accepts optional `status` (`pending`, `approved`, `rejected`) and `per_page` (integer 1–100; default 15). Category approval body: `name` (required, max 255), optional `parent_id` (active, non-deleted category), `commission_rate` (0–100), and `admin_note` (max 500). Rejection requires `admin_note` (max 500).

Category create/update accepts `name`, `slug`, `parent_id`, `image`, `banner`, `icon`, `description`, SEO fields, `is_active`, `is_featured`, `is_menu`, `order_priority`, `commission_rate`, and `attributes`. Name is required on create; update is partial. Category deletion is blocked while child categories or products reference it.

Brand create requires `name`; `slug` is optional and generated from name when omitted by the controller. Optional fields include `logo`, `banner`, `is_active`, `is_featured`, `order_priority`, `website_url`, `meta_title` and `meta_description`. Images are multipart uploads. A brand already referenced by products should be deactivated rather than deleted.

### 4.4 Delivery operations

| Method | Endpoint | Purpose |
|---|---|---|
| GET | `/superadmin/deliveries` | List deliveries |
| GET | `/superadmin/deliveries/{id}` | View delivery, order, events and attempts |
| PATCH | `/superadmin/deliveries/{id}/status` | Update delivery status |
| POST | `/superadmin/deliveries/{id}/verify-otp` | Verify customer OTP and record delivered quantities |
| POST | `/superadmin/deliveries/{id}/failed-attempt` | Record failed delivery attempt |
| POST | `/superadmin/deliveries/{id}/regenerate-otp` | Regenerate delivery OTP |
| POST | `/superadmin/deliveries/{id}/returned-to-shop` | Confirm parcel returned to shop |

Status body: `{"status":"in_transit"}`; allowed values are `assigned`, `picked_up`, `in_transit`, `out_for_delivery`. The delivery list has no request filters in its controller and returns 20 records per page.

OTP verification body:

```json
{
  "otp": "123456",
  "items": [
    {
      "order_item_id": 456,
      "delivered_quantity": 1,
      "failure_reason": null,
      "responsibility": null
    }
  ]
}
```

`otp` must be six digits. `items` is required; each row requires a distinct `order_item_id` and non-negative `delivered_quantity`. Optional `failure_reason` is max 1000 characters; `responsibility` may be `shop`, `customer`, `platform`, or `delivery_provider`.

Failed-attempt body: required `reason` (max 1000), required `responsibility` (same enum), optional `evidence` image up to 5 MB. The workflow limits delivery attempts and records the outcome; a second failed attempt may initiate return-to-shop handling according to service rules.

### 4.5 Fulfillment cancellation and returns

| Method | Endpoint | Purpose |
|---|---|---|
| POST | `/superadmin/orders/{id}/items/{itemId}/cancellation-decision` | Decide a vendor item-cancellation request |
| POST | `/superadmin/returns/{returnId}/decision` | Platform decision on return |
| POST | `/superadmin/returns/{returnId}/collected` | Mark returned parcel collected |
| POST | `/superadmin/returns/{returnId}/inspection` | Record item inspection and resulting stock/refund adjustments |

Cancellation decision body: `{"decision":"approved","note":"Approved after review"}`; decision is `approved` or `rejected`, note optional (max 1000). Platform return decision body: `{"decision":"approved","note":"Return approved","responsibility":"shop","items":[{"return_item_id":789,"approved_quantity":1}]}`. Decision is required; for approval, responsibility is required (`shop`, `customer`, `platform`, or `delivery_provider`) and items is a non-empty array with distinct return item IDs and non-negative approved quantities. Rejection may omit responsibility/items. Inspection body: `{"items":[{"return_item_id":789,"received_quantity":1,"condition":"resalable"}]}`; each row requires a distinct return item ID, non-negative received quantity and condition `resalable`, `damaged`, or `incomplete`. These actions are service-guarded by order/return state and outstanding quantities. Inspection may update stock and financial records, so clients must not blindly replay a changed inspection payload.

### 4.6 Review moderation and notifications

| Method | Endpoint | Purpose |
|---|---|---|
| GET | `/superadmin/reviews` | Moderation queue; optional `status`, `per_page` |
| GET | `/superadmin/reviews/{reviewId}` | Review details |
| PATCH | `/superadmin/reviews/{reviewId}/status` | Approve/reject/hide review |
| GET | `/superadmin/reviews/reports` | Review reports; optional `status`, `per_page` |
| PATCH | `/superadmin/reviews/reports/{reportId}` | Resolve report |
| GET | `/superadmin/notifications` | List platform-admin notifications |
| PATCH | `/superadmin/notifications/{id}/read` | Mark notification read |
| PATCH | `/superadmin/notifications/read-all` | Mark all read |
| DELETE | `/superadmin/notifications/{id}` | Delete notification |

Review status body: `{"status":"approved","moderation_note":"Optional note"}`; status is `approved`, `rejected`, or `hidden`. Report resolution body: `{"status":"reviewed","moderation_note":"...","review_status":"hidden"}`; `review_status` is optional and can be `approved`, `rejected`, or `hidden`. Queue status filter accepts `pending`, `approved`, `rejected`, `hidden`, or `all`. Report status filter accepts `pending`, `reviewed`, `dismissed`, or `all`.

## 5. Payment API (`/payments`)

### 5.1 Initiation (authenticated customer)

| Method | Endpoint | Purpose |
|---|---|---|
| POST | `/payments/esewa/initiate` | Create/reuse eSewa payment attempt for an Online checkout group |
| POST | `/payments/khalti/initiate` | Create/reuse Khalti payment attempt for an Online checkout group |

Both accept:

```json
{ "checkout_group_id": 123 }
```

The customer must own the checkout group. The group must be the Online group and satisfy the checkout/payment eligibility rules. The payment is for the platform checkout group, not a direct shop-to-gateway transaction. The Online group may contain orders from multiple shops; one gateway is selected for the group.

eSewa initiation returns a payment ID and gateway payload. Khalti initiation returns a payment ID, payment URL and pidx when initiation succeeds. A concurrent initiation can return HTTP 409. A pending/initiating attempt on one provider blocks switching to another provider; retry behavior depends on the existing attempt state.

### 5.2 Public gateway return/callback routes

| Method | Endpoint | Purpose |
|---|---|---|
| GET | `/payments/esewa/success` | Receive eSewa return payload and verify transaction |
| GET | `/payments/esewa/failure` | Receive eSewa failure redirect; does not alone prove gateway failure |
| GET | `/payments/khalti/return` | Look up Khalti pidx server-side and reconcile result |

These callback routes are public because the gateways redirect/call them. They must not be treated as trusted merely because a browser reached them. eSewa response signature/merchant/amount and gateway verification are checked server-side. Khalti status is verified using server-side lookup. The eSewa success route expects its encoded `data` query parameter; the Khalti return route expects `pidx`. Never mark an order paid based only on a client-side success page.

## 6. Checkout and payment lifecycle (important)

1. Customer adds items to a guest or authenticated cart.
2. Checkout preview recalculates listing availability, quantities and totals.
3. Prepare separates eligible items into COD and Online checkout categories; shop-level accepted methods determine eligibility, not the gateway chosen by the customer.
4. Checkout draft is created using customer/shipping snapshots.
5. Reservation endpoint reserves stock for the checkout group.
6. COD group can be placed as COD. Online group is initiated once with eSewa or Khalti.
7. Gateway callback is verified server-side. Successful payment completes the Online group, creates/retains shop-wise orders and payment allocations, converts reservations and deducts stock once.
8. Expired/released reservations restore availability. Pending or reconciliation-required payment states must not be treated as safely retryable without the service's state checks.

## 7. Response and error handling

Response wrappers are not fully uniform across controllers. Common patterns include:

```json
{ "success": true, "message": "Operation completed.", "data": {} }
```

or:

```json
{ "status": "error", "message": "Validation failed.", "errors": {} }
```

Typical HTTP statuses:
- `200`: successful read/update/action.
- `201`: resource created.
- `400`: malformed/missing operation context.
- `401`: unauthenticated or invalid credentials.
- `403`: authenticated but not permitted/account not authorized.
- `404`: resource not found or not owned/available.
- `409`: conflicting workflow/payment state.
- `422`: validation or business-rule rejection.
- `429`: rate limit exceeded.
- `500`: unexpected server-side failure.

Use the response body from the specific endpoint; do not assume every endpoint returns the same envelope or that every business failure uses the same status code.

## 8. Operational notes and known boundaries

- Queue notifications are only delivered when the configured queue worker is running. Scheduler tasks require a scheduler process/cron entry.
- Refund status management records administrative confirmation and references; the reviewed implementation does not automatically issue gateway refunds through eSewa/Khalti APIs.
- Delivery is platform-managed in the current workflow. Delivery operations are performed through super-admin endpoints; a separate delivery-person authentication API is not defined in these route files.
- Vendor payout requests and platform status processing are distinct from actual external bank transfer execution.
- Scribe is installed as a development dependency and its current configuration has authentication documentation disabled. This Markdown reference is maintained directly against the route/controller implementation; generated Scribe docs may not represent all authentication and request details without additional configuration/annotations.
- Re-check controller validation when changing routes or request fields. Update this document in the same change as an API contract change.
