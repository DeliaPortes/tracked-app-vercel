# TrackEd REST API Contract

This document records the current client/backend API and the target contract to
carry into the Laravel migration. It is based on
`assets/tracked/api.js` and the PHP controllers in `backend/controllers`.
Endpoints marked **New** are additions. Telegram endpoints are legacy-only and
must not be carried into the Laravel target.

## Conventions

- Base path: `/api`
- Requests and successful responses use JSON (`Content-Type: application/json`).
- Authenticated requests send `Authorization: Bearer <access-token>`.
- Login, forgot-password, and teacher registration are unauthenticated.
- The legacy Telegram webhook uses its configured secret header, not a user
  bearer token; it is excluded from the Laravel target.
- Preserve the current error response shape during migration:
  `{"error":"Human-readable message"}`.
- Preserve the endpoint paths and response fields below while the Flutter
  client is being migrated. Response objects currently contain a mix of
  `snake_case` database fields and camelCase fields; do not silently rename
  fields in Laravel.
- Use `200` for success, `201` for created resources, `401` for
  unauthenticated requests, `403` for forbidden requests, `404` for missing
  resources, `405` for unsupported methods, `409` for duplicate/conflict,
  `422` for Laravel validation errors (the legacy PHP backend returns `400`),
  `429` for rate limits, and `503` for unavailable integrations.

Roles: `admin`, `teacher`, and `parent`. The server—not the client navigation—
is the authority for access control and student/parent data scope.

## Approved target decisions

- Enforce strict role-scoped access; do not preserve overly broad PHP reads.
- Remove Telegram delivery from the Laravel target. Use backend-managed FCM
  and SMTP integrations for push and email.
- Give parents a dashboard summary for every child linked to their account,
  including each child's profile, grades, and attendance, plus unread messages.

## Migration inventory (2026-10-29)

This is a repository snapshot, not a claim about which backend is currently
deployed. The bundled client in `assets/tracked/api.js` is configured with
`https://tracked-app-api.vercel.app/api`. The legacy PHP implementation is in
`backend/`; the Laravel implementation is in `backend-laravel/`. Confirm the
live deployment separately before cutover.

The endpoint tables below define the agreed methods, request/response shapes,
and roles. This inventory records where those endpoints exist today and how
much of the Laravel behavior has direct feature-test coverage.

| Contract endpoints | Legacy PHP implementation | Laravel routes now | Laravel feature-test coverage |
|---|---|---|---|
| `GET /`, `GET /health` | Root present; `/health` missing | Present | Covered: root, health response, CORS preflight/allowlist |
| `POST /auth/login`, `POST /auth/forgot-password`, `POST /auth/logout`, `GET /me`, `PATCH /me` | Login, forgot-password, and profile routes present; no server-side logout | All five present | Partial: login success/failure/validation/rate-limit, profile read/update/password hashing, logout/revocation, and token expiration tested; forgot-password still needs a direct endpoint test |
| `POST /pending-teachers`, `GET /pending-teachers`, `POST /pending-teachers/{id}/approve`, `POST /pending-teachers/{id}/reject` | Present | All four present | Partial: registration and admin approval flow tested; list and reject need direct endpoint tests |
| `GET /students`, `GET /students/{id}`, `POST /students`, `PUT /students/{id}`, `DELETE /students/{id}` | Present | All five present | Partial: teacher/parent read scopes, cross-user denial, and create/class scope tested; update/delete need direct endpoint tests |
| `GET /teachers`, `GET /teachers/{id}`, `POST /teachers`, `PUT /teachers/{id}`, `DELETE /teachers/{id}` | Present | Present; writes are admin-only | Partial: admin create/update/delete with account sync and teacher write denial tested; GET responses and validation conflicts need additional tests |
| `GET /parents`, `GET /parents/{id}`, `POST /parents`, `PUT /parents/{id}`, `DELETE /parents/{id}` | Present | Present; list and mutation scope is role-checked | Partial: teacher/parent scope, create-with-linked-student checks, teacher unlink behavior, and cross-class field isolation tested; admin and conflict cases need additional tests |
| `GET /classes`, `POST /classes`, `PUT /classes/{id}`, `DELETE /classes/{id}` | Present | Present; writes are admin-only | Partial: admin create/update/delete and teacher write denial tested; read and invalid-reference cases need additional tests |
| `GET /grades`, `PUT /grades/{studentId}/{subject}`, `PUT /grades/bulk` | Present | All three present | Partial: scope, single/bulk updates, validation, cross-student denial, and failing-grade in-app alert tested; admin access and more validation cases remain |
| `GET /attendance`, `POST /attendance/mark` | Present | Both present | Covered for role scope, status/date validation, and replacement totals |
| `GET /messages`, `POST /messages`, `PATCH /messages/{id}/read` | Present, plus legacy Telegram routes | Present; Telegram intentionally omitted | Partial: participant listing/read scope, idempotent mark-read, recipient checks, and student scope tested |
| `GET /announcements`, `POST /announcements`, `PUT /announcements/{id}`, `DELETE /announcements/{id}` | Present | Present; writes are admin-only | Partial: audience visibility and admin CRUD/role denial tested; validation and missing IDs need more cases |
| `GET /assignments`, `POST /assignments` | Present | Present; teacher write and parent/teacher reads | Partial: class scoping, author shape, date validation, and role denial tested |
| `GET /notifications`, `POST /notifications/mark-read` | Present | Present | Partial: role filtering and marking role-visible records read tested; storage remains role-wide, not per-user |
| `GET /dashboard` | Present; parent target shape is a contract gap | Present; parent dashboard added | Covered for teacher/admin/parent aggregate shapes and parent child scope |
| `POST /devices`, `DELETE /devices/{id}` | Missing | Present; token is bound to the authenticated user | Partial: validation, token refresh/reassignment, no token disclosure, and owner-only deletion tested |
| `POST /messages/telegram-link`, `POST /messages/telegram-webhook` | Legacy-only | Intentionally excluded | Not applicable |

Coverage is deliberately labeled **partial** when tests cover related behavior
but do not exercise every listed endpoint and outcome. A route or database
table alone does not count as a completed, tested migration.

### Inventory conclusion

- The API contract is documented by endpoint, method, access role, request,
  and success response in this file.
- Laravel has a foundation and partial implementations for health,
  authentication/profile, teacher registration, students, grades, and
  attendance. The other target endpoint groups remain to be migrated.
- The legacy PHP backend remains the broader implementation. Do not cut over
  the client or remove PHP based only on the current Laravel route list.
- Step 3 has been verified for the Laravel routes that currently exist:
  Sanctum authentication, token revocation/expiration, profile password
  hashing, admin-only middleware, and teacher/parent student-data scope are
  covered. Unknown roles fail closed for student lookups.
- The teachers, parents, and classes directory endpoint group has now been
  added to Laravel with validation, account synchronization, and role/scope
  tests. Its automated coverage is partial; remaining cases are listed in
  the endpoint inventory above.
- Messages, announcements, assignments, notifications, and the role-scoped
  dashboard are now implemented in Laravel. Telegram remains excluded;
  messages are persisted with `delivery: in_app`.
- Device registration and owner-only removal endpoints now use the existing
  `device_tokens` table. Flutter can now initialize Android Firebase
  Messaging, request notification permission, receive foreground messages,
  and obtain the FCM registration token. Automatic API registration remains
  pending until the app is pointed at the Laravel API; the active PHP API has
  no `/devices` endpoints.
- Laravel now queues FCM sends for new failing-grade alerts after persisting
  the in-app message. Actual delivery still requires a server-side Firebase
  service-account key and a running queue worker in the hosted environment.
- Laravel automated checks last run for this snapshot: **43 tests passed**.
  Those tests use the configured in-memory SQLite testing database; they do
  not prove the configured hosted MySQL connection or production deployment.
- Step 3 cannot be considered complete for endpoint groups not yet implemented
  in Laravel. Their route authorization and role-scope tests must be added as
  those endpoints are migrated.

## Endpoints

### Health and authentication

| Method and path | Access | Request | Success response |
|---|---|---|---|
| `GET /` | Public | — | `{"message":"TrackEd API is running."}` |
| `GET /health` | Public | — | `{"status":"ok","database":"connected"}` when MySQL is reachable; otherwise HTTP `503` and `{"status":"degraded","database":"unavailable"}`. |
| `POST /auth/login` | Public; limited to five attempts/minute per email and client IP | `{"email":"...","password":"..."}` | `{"token":"...","user":{...}}`. User includes `id`, `name`, `email`, `role`, `linked_id`; teacher users also include `grade`, `section`, `teacher_id`; parent users include `child_id`. Token expires after seven days. |
| `POST /auth/forgot-password` | Public | `{"email":"..."}` | `{"message":"If an account matches that address, reset instructions will be sent."}`. The current PHP implementation does not send mail. |
| `POST /auth/logout` | **New** | No body | Revoke the current bearer token and return `{"message":"Logged out."}`. |
| `GET /me` | Authenticated | — | Current enriched user object, same shape as login. |
| `PATCH /me` | Authenticated | Any of `name`, `email`, `phone`, `avatar`, `school`, `password` | Updated enriched user object. |

### Teacher registration and approval

| Method and path | Access | Request | Success response |
|---|---|---|---|
| `POST /pending-teachers` | Public | Required: `name`, `email`, `password`, `grade`, `section`; optional: `phone` | `201 {"message":"Registration submitted! Please wait for the admin's approval."}` |
| `GET /pending-teachers` | Admin | — | Array of pending teacher records: `id`, `name`, `email`, `phone`, `grade`, `section`, `applied_date`, `status`. Never return the password. |
| `POST /pending-teachers/{id}/approve` | Admin | — | `{"message":"..."}` |
| `POST /pending-teachers/{id}/reject` | Admin | — | `{"message":"..."}` |

### Students

| Method and path | Access | Request | Success response |
|---|---|---|---|
| `GET /students` | Authenticated; admin sees all, teacher sees assigned students, parent sees linked children | — | Array of student records. |
| `GET /students/{id}` | Admin or user linked to that student | — | One student record. |
| `POST /students` | Teacher | Required: `name`, `grade`, `section`, `gender`, `contact`; optional: `lrn`, `status`, `parent`, `parentEmail`, `parentId` | `201` student record. Teacher assignment is taken from the authenticated account. |
| `PUT /students/{id}` | Teacher assigned to that student | Partial fields: `name`, `grade`, `section`, `gender`, `parent`, `parentEmail`, `contact`, `status`, `lrn` | Updated student record. |
| `DELETE /students/{id}` | Teacher assigned to that student | — | `{"message":"Student deleted."}` |

Student records currently use database-style fields such as `parent_id`,
`parent_name`, and `parent_email` in responses; create/update request fields
include camelCase names such as `parentEmail` and `parentId`.

### Teachers, parents, and classes

| Method and path | Access | Request | Success response |
|---|---|---|---|
| `GET /teachers` | Authenticated | — | Array of teacher records. |
| `GET /teachers/{id}` | Authenticated | — | One teacher record. |
| `POST /teachers` | Admin | Required: `name`, `email`, `grade`, `section`; optional: `phone`, `subjects`, `status`, `password` | `201` teacher record. |
| `PUT /teachers/{id}` | Admin | Partial fields: `name`, `email`, `phone`, `grade`, `section`, `status` | Updated teacher record. |
| `DELETE /teachers/{id}` | Admin | — | `{"message":"Teacher deleted."}` |
| `GET /parents` | Admin sees all; teacher sees parents linked to assigned students; parent sees only their own record | — | Array of parent records, including `children` and `has_account`. |
| `POST /parents` | Admin or teacher | Required: `name`, `email`, `password`; optional: `phone`, `childId` | `201` parent record, including `children` and `has_account`. |
| `PUT /parents/{id}` | Admin, the parent themselves, or teacher with a linked student | Partial fields: `name`, `email`, `phone`, `password` | Updated parent record. |
| `DELETE /parents/{id}` | Admin, the parent themselves, or teacher with a linked student | — | `{"message":"Parent deleted.","deleted":true}` or, when a teacher only unlinks their own class, `{"message":"Parent unlinked from your class.","deleted":false}`. |
| `GET /classes` | Authenticated | — | Array of class records (`teacher_id` in responses). |
| `POST /classes` | Admin | Required: `grade`, `section`; optional: `teacherId`, `year` | `201` class record. |
| `PUT /classes/{id}` | Admin | Partial fields: `teacherId`, `year` | Updated class record. |
| `DELETE /classes/{id}` | Admin | — | `{"message":"Class deleted."}` |

### Grades and attendance

| Method and path | Access | Request | Success response |
|---|---|---|---|
| `GET /grades` | Authenticated; results scoped to teacher's students or parent's linked children | — | Object keyed by student ID, then subject, with four quarter scores: `{"S001":{"math":[q1,q2,q3,q4]}}`. |
| `PUT /grades/{studentId}/{subject}` | Teacher or admin; student access checked | `{"q1":0,"q2":0,"q3":0,"q4":0}` | `{"message":"Grade updated.","student_id":"...","subject":"...","scores":[...]}` |
| `PUT /grades/bulk` | Teacher or admin; access checked per student | Object keyed by student ID, then subject, with four-score arrays: `{"S001":{"math":[q1,q2,q3,q4]}}` | `{"message":"Grades saved."}` |
| `GET /attendance` | Authenticated; scoped by role | — | Object keyed by student ID. Each value contains totals (`present`, `absent`, `half_day`, `tardy`, `late`, `total`) and `days`, a date-to-status object. |
| `POST /attendance/mark` | Teacher assigned to each student | `{"date":"YYYY-MM-DD","records":{"S001":"Present"}}`; allowed statuses: `Present`, `Absent`, `Half-day`, `Tardy`, `Late` | `{"message":"Attendance saved for YYYY-MM-DD."}` |

### Messages and announcements

| Method and path | Access | Request | Success response |
|---|---|---|---|
| `GET /messages` | Authenticated | — | Array of messages involving the current user. Read state is returned as `read`. |
| `POST /messages` | Authenticated | Required: `toRole`, `toId`, `subject`, `body`; optional: `studentId`, `thread` | `201 {"id":...,"message":"Message sent.","delivery":"in_app"}`. Existing parent Telegram delivery may return `telegram_sent`, `telegram_failed`, or `telegram_unlinked`. |
| `PATCH /messages/{id}/read` | Authenticated participant | — | `{"message":"Marked as read."}` |
| `DELETE /messages?partnerRole=...&partnerId=...` | Authenticated participant | Conversation partner's role and linked ID | `{"message":"Conversation deleted.","deleted":2}`. Deletes only messages between the authenticated user and the selected partner. |
| `POST /messages/telegram-link` | Legacy-only; do not implement in Laravel | — | Existing PHP response: `{"linked":true}` or `{"linked":false,"linkUrl":"...","expiresInMinutes":10}`. |
| `POST /messages/telegram-webhook` | Legacy-only; do not implement in Laravel | Telegram update payload | Existing PHP response: `{"ok":true}`. |
| `GET /announcements` | Authenticated; receives `all` and role-specific audience | — | Array of announcements. |
| `POST /announcements` | Admin | Required: `title`, `body`; optional: `audience`, `priority` | `201` announcement record. |
| `PUT /announcements/{id}` | Admin | Partial fields: `title`, `body`, `audience`, `priority` | Updated announcement record. |
| `DELETE /announcements/{id}` | Admin | — | `{"message":"Announcement deleted."}` |

### Assignments, notifications, and dashboard

| Method and path | Access | Request | Success response |
|---|---|---|---|
| `GET /assignments` | Teacher or parent | — | Teacher gets their assignments; parent gets assignments matching their child's grade and section. |
| `POST /assignments` | Teacher | Required: `title`, `subject`, `description`, `assignmentDate`; optional: `dueDate` | `201` assignment record, including `author`. |
| `GET /notifications` | Authenticated | — | Array of notifications for the user's role or `all`; read state is returned as `read`. |
| `POST /notifications/mark-read` | Authenticated | — | `{"message":"All notifications marked as read."}` |
| `GET /dashboard` | Authenticated | — | Teacher: `students`, `classAverage`, `attendanceRate`, `unreadMessages`. Admin: `totalStudents`, `totalTeachers`, `schoolAverage`, `outstanding`. Parent: `children`, an array containing each linked child's `id`, `name`, `grade`, `section`, `grades` (subject to four-quarter score arrays), and `attendance` (totals and `rate`); plus `unreadMessages`. |

### Device registration for push notifications

| Method and path | Access | Request | Success response |
|---|---|---|---|
| `POST /devices` | Authenticated | **New.** `{"token":"<FCM registration token>","platform":"android"}` | Store/update the device registration for the authenticated user; return a device identifier and registration status. |
| `DELETE /devices/{id}` | Authenticated owner | **New.** — | Remove or deactivate the user's device token, for example on logout. |

FCM and SMTP are backend integrations, not public endpoints for the Flutter
client. The Flutter client registers its FCM registration token with
`/devices`; Laravel uses the server-side Firebase Admin SDK to send push
notifications. The in-app message remains stored even if push delivery fails.

## Contract gaps to resolve during migration

These are current implementation gaps, not reasons to change the contract
silently:

1. PHP has no server-side logout/revoke endpoint; the client currently only
   removes its local token. The proposed `POST /auth/logout` closes this gap.
2. Forgot-password currently returns a generic message but does not send reset
   email. Laravel must implement the delivery while keeping the generic response.
3. There is no FCM device-token endpoint or FCM/SMTP delivery implementation.
   The proposed `/devices` endpoints support the architecture in Figure 7.
4. `GET /dashboard` currently has no parent response. Implement the parent
   shape approved above; never return admin-wide data to a parent.
5. PHP currently permits some broad reads (for example teacher records and
   classes) for every authenticated role, and the parent list is not scoped
   for parent accounts. The role scopes above are the target; Laravel must
   enforce and test them rather than copy broad PHP queries.
6. Telegram delivery exists in the PHP message controller but is not part of
   the approved target; omit it from the Laravel migration.

## Contract acceptance checklist

- [ ] Flutter and Laravel agree on every path, method, field name, and response
      shape in this document.
- [ ] Each endpoint has request-validation, authentication, and role-scope tests.
- [ ] Parent and teacher requests cannot read or modify records outside their
      permitted student/class scope.
- [ ] Login/logout, duplicate registration, invalid input, and expired/revoked
      token behavior are specified and tested.
- [ ] Push/email delivery is initiated only by backend services; notification
      records are persisted independently of delivery success.
