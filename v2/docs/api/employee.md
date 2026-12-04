# Employee API

> **Last updated:** 2026-12-02 00:00:00 WIB
> **Base URL:** `/api/v2/employee`
> **Auth:** All endpoints require `Authorization: Bearer <access_token>`

Employee directory for the caller's company. Employees are the `CORE_SCHEMA.app_user` rows with
`app_id = APP_ID` (this app) and `company_id` = the caller's company. Role (`role_name`, "Peran") comes from
`app_role`, position (`position_name`, "Jabatan") from `app_position`, and the HR fields from
`APP_SCHEMA.employee_profile` (`NULL` until set).

Mostly read-only — approve/reject are the one write path, for the one-time decision on an employee who
self-registered via `/account/register` with the company's `company_code` and is sitting at
`account_status = 'pending'`.

---

## Endpoints

| Method | Path | Description |
|--------|------|-------------|
| GET | `/api/v2/employee` | List employees (paginated) with status/role summary |
| GET | `/api/v2/employee/{user_id}` | Employee detail |
| PATCH | `/api/v2/employee/{user_id}/approve` | Approve a pending employee (`pending` → `verified`) |
| PATCH | `/api/v2/employee/{user_id}/reject` | Reject a pending employee (`pending` → `rejected`) |

---

### GET `/api/v2/employee`

#### Query parameters

| Parameter | Type | Required | Default | Description |
|-----------|------|----------|---------|-------------|
| page | int | No | 1 | Page number |
| limit | int | No | 15 | Items per page (max 15) |
| search | string | No | — | Matches first/last/full name, email, username, role name, position name, employee code, department |
| app_role_id | string | No | — | Filter by role |
| account_status | string | No | — | One of `pending`, `waiting_payment`, `verified`, `suspended`, `disabled`, `rejected`. Invalid values are ignored |

Sorted by `first_name`, `last_name`. `summary` always covers the whole company (filters are not applied to it).

#### Response `200 OK`

```json
{
  "status_code": 200,
  "status_message": "Employees found",
  "data": {
    "data": [
      {
        "user_id": "usr_6a4a366caf628",
        "username": "kevin@example.com",
        "first_name": "Kevin",
        "last_name": "Florentino",
        "full_name": "Kevin Florentino",
        "email": "kevin@example.com",
        "phone_number": "081100000000",
        "account_status": "verified",
        "app_role_id": "role0a1152b01417134d",
        "role_name": "Business Owner",
        "position_id": null,
        "position_name": null,
        "employee_code": null,
        "department": null,
        "employment_type": null,
        "join_date": null,
        "last_login_at": null,
        "created_at": "2026-07-05 17:48:12"
      }
    ],
    "pagination": { "total": 2, "page": 1, "limit": 15, "total_pages": 1 },
    "summary": {
      "total": 2,
      "by_status": { "pending": 1, "waiting_payment": 0, "verified": 1, "suspended": 0, "disabled": 0, "rejected": 0 },
      "by_role": [ { "app_role_id": "role0a1152b01417134d", "role_name": "Business Owner", "total": 2 } ]
    }
  }
}
```

An empty result returns `200` with `data: []`.

---

### GET `/api/v2/employee/{user_id}`

Same fields as a list row plus `gender`, `work_location`, `supervisor_id` and `supervisor_name`.

#### Response `404 Not Found`

```json
{ "status_code": 404, "status_message": "Employee not found", "data": [] }
```

Returned when the user does not exist, belongs to another company, or to another app.

#### Response `405 Method Not Allowed`

Any method other than `GET` on `/api/v2/employee` or `/api/v2/employee/{user_id}`.

---

### PATCH `/api/v2/employee/{user_id}/approve`

Flips a `pending` account to `verified`, so the employee can log in. Requires
`settings.users.set_status`. Sets `approved_by_user_id`/`approved_at` on `app_user` and sends the employee
an in-app (+ WhatsApp, if enabled) notification.

#### Request body

None.

#### Response `200 OK`

```json
{ "status_code": 200, "status_message": "Employee approved successfully", "data": [] }
```

#### Response `403 Forbidden`

```json
{ "status_code": 403, "status_message": "You do not have permission to approve employees", "data": [] }
```

#### Response `404 Not Found`

Same as the detail endpoint — unknown user, or belongs to another company/app.

#### Response `409 Conflict`

```json
{ "status_code": 409, "status_message": "Only pending accounts can be approved", "data": [] }
```

Returned for any `account_status` other than `pending` (including re-approving an already-`verified` or
`rejected` account).

---

### PATCH `/api/v2/employee/{user_id}/reject`

Flips a `pending` account to `rejected`. Requires `settings.users.set_status`.

#### Request body (`application/json`)

| Field | Type | Required | Description |
|-------|------|----------|--------------|
| notes | string | No | Reason, included in the audit log and the employee's rejection notification |

#### Response `200 OK`

```json
{ "status_code": 200, "status_message": "Employee rejected successfully", "data": [] }
```

#### Response `403 Forbidden` / `404 Not Found` / `409 Conflict`

Same shape as `approve` above (409 when `account_status` isn't `pending`).
