# API & Routes Reference

Every route the app serves:

- **JSON API** (`/api/v1`, `routes/api.php`): for our own apps. Sections 1–12.
- **Web routes** (`routes/web.php`): the browser app. Section 13.

To try the API in Postman, import [`down-the-rabbit-hole.postman_collection.json`](down-the-rabbit-hole.postman_collection.json).

The admin panel (`/admin/*`, `routes/admin.php`) is not covered here.
`php artisan route:list` is the source of truth: update this file when a route changes.
Last checked against the code: 2026-12-03.

## Contents

1. [Quick start](#1-quick-start)
2. [Basics](#2-basics): headers, authentication, responses, errors, rate limits, language, pagination
3. [Endpoint index](#3-endpoint-index)
4. [Authentication](#4-authentication)
5. [Profile](#5-profile)
6. [Library](#6-library)
7. [Descent (one subject)](#7-descent-one-subject)
8. [Streaming turns (SSE)](#8-streaming-turns-sse)
9. [Folders](#9-folders)
10. [Rankings and learners](#10-rankings-and-learners)
11. [Public content](#11-public-content)
12. [Objects](#12-objects)
13. [Web routes](#13-web-routes)

---

## 1. Quick start

Set `API_DTH_TOKEN` in `.env` first (generate one with `openssl rand -hex 32`). Until it is set, every API call answers `503`.

```bash
BASE=http://localhost:8000/api/v1   # production: {APP_URL}/api/v1
APP=your-api-dth-token

# 1. Sign in and keep the token
curl -X POST "$BASE/login" \
  -H "Dth-Token: $APP" -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"email":"ada@example.com","password":"secret123","device_name":"Ada iPhone"}'
# 200 → { "data": { "id": 1, "name": "Ada Lovelace", ... }, "token": "2|VrRQMoOh..." }

TOKEN='2|VrRQMoOh...'   # quote it: the token contains a "|"

# 2. Open a subject
curl -X POST "$BASE/subjects" \
  -H "Dth-Token: $APP" -H "Authorization: Bearer $TOKEN" \
  -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"prompt":"Stoicism"}'
# 201 → { "data": { "id": 7, "status": "exploring", "depth": 0, ... } }

# 3. Stream its first layer (-N turns off buffering)
curl -N "$BASE/subjects/7/stream" -H "Dth-Token: $APP" -H "Authorization: Bearer $TOKEN"
```

---

## 2. Basics

### Base URL

`{APP_URL}/api/v1`. Locally, under `composer dev`: `http://localhost:8000/api/v1`.

### Headers

| Header | When | Value |
|---|---|---|
| `Dth-Token` | Every request | The app token (`API_DTH_TOKEN`). |
| `Authorization` | Endpoints marked **Learner** | `Bearer <token>`, from register, login or Google sign-in. |
| `Accept` | Recommended | `application/json` |
| `Content-Type` | Requests with a body | `application/json`. The avatar upload uses `multipart/form-data`. |
| `Accept-Language` | Optional | `en` or `ro`. See [Language](#language). |

### Authentication

Every request passes two checks.

1. **App token.** `Dth-Token` says the call comes from one of our apps. It is checked before anything else, including rate limits.
   - Missing or wrong: `401`.
   - Not configured on the server: `503` on every endpoint. The API fails closed.
2. **Learner token.** A Sanctum personal access token, one per device.
   - `POST /register`, `POST /login` and `POST /auth/google` return it once, in `token`. Store it in the Keychain or Android Keystore.
   - It never expires on its own. It stops working when:
     - the learner signs out on that device (`POST /logout`);
     - the learner changes their password (every other device);
     - the account is blocked or deleted.

The app token ships inside the app, so treat it as an app identifier, not a secret. The learner token and the ownership checks protect the data.

### Responses

- The payload is under `data`. Sign-in responses add `token` next to `data`. Paginated lists add `links` and `meta`.
- `204 No Content` has no body.
- Timestamps are ISO 8601, in UTC: `2026-12-03T12:23:06.000000Z`.
- Some fields appear only on some endpoints (see [Subject](#subject)). A missing field means "not sent", not `null`.

### Errors

Every error is JSON with a translated `message`. Validation errors add `errors`, grouped by field:

```json
{
  "message": "The first name field is required. (and 1 more error)",
  "errors": {
    "first_name": ["The first name field is required."],
    "email": ["The email field must be a valid email address."]
  }
}
```

| Status | Meaning |
|---|---|
| `401` | `Dth-Token` missing or wrong; or learner token missing, revoked or blocked. |
| `404` | Not found, **or not yours**. Someone else's subject or folder answers exactly like a missing one. |
| `409` | The subject is complete (no more turns), or it has no open checkpoint to answer. |
| `422` | Invalid input, with `errors` per field. Folder rule refusals carry `message` only. |
| `429` | Rate limit (wait `Retry-After` seconds) or daily turn allowance (wait until midnight). |
| `500` | Server error, for example an avatar that could not be stored. |
| `503` | API turned off (`API_DTH_TOKEN` not set), or Google unreachable during sign-in. |

Show `message` to the user. Branch on the status code, never on the text: the text is translated.

The body is the same in every environment. It never includes a stack trace, even with `APP_DEBUG` on.

### Rate limits

| What | Limit | Counted per |
|---|---|---|
| Every API request | 60 / minute | learner on Learner endpoints, IP address elsewhere |
| `POST /register` | 5 / minute | IP address |
| `POST /login` | 5 / minute | email + IP address |
| `POST /auth/google` | 15 / minute | IP address |
| `POST /subjects` | 10 / minute | learner |
| `POST /email/verification-notification` | 6 / minute | learner |
| Turns: `GET …/stream` and `POST …/checkpoint` | 80 / day (`CHAT_USER_DAILY_LIMIT`) | learner, reset at midnight |

The per-endpoint limits apply on top of the 60 per minute.

### Language

Messages, labels, mode names and method texts come in English or Romanian. The API picks the first of:

1. The account's `locale`, whenever a valid bearer token is sent, even on public endpoints.
2. `Accept-Language`.
3. English.

`PUT /profile/locale` changes the account language. A subject keeps the teaching language it was opened in (its `locale`).

### Pagination

`GET /subjects` uses cursor pagination, 25 per page:

```json
"links": { "first": null, "last": null, "prev": null, "next": "{BASE}/subjects?filter=all&cursor=eyJ..." },
"meta":  { "path": "{BASE}/subjects", "per_page": 25, "next_cursor": "eyJ...", "prev_cursor": null }
```

Follow `links.next` until it is `null`. It keeps `q` and `filter`.

---

## 3. Endpoint index

Paths are relative to `/api/v1`. **App** = `Dth-Token` only. **Learner** = `Dth-Token` and a bearer token.

| Method | Path | Auth | Purpose |
|---|---|---|---|
| POST | [`/register`](#post-register) | App | Create an account, get a token |
| POST | [`/login`](#post-login) | App | Sign in with email and password |
| POST | [`/auth/google`](#post-authgoogle) | App | Sign in (or up) with a Google ID token |
| POST | [`/logout`](#post-logout) | Learner | Sign this device out |
| POST | [`/email/verification-notification`](#post-emailverification-notification) | Learner | Resend the confirmation email |
| GET | [`/profile`](#get-profile) | Learner | Account, streak, record, standings |
| PUT | [`/profile`](#put-profile) | Learner | Update name, phone, email |
| PUT | [`/profile/password`](#put-profilepassword) | Learner | Set a new password |
| POST | [`/profile/avatar`](#post-profileavatar) | Learner | Upload a profile picture |
| PUT | [`/profile/ranking`](#put-profileranking) | Learner | Join or leave the boards |
| PUT | [`/profile/locale`](#put-profilelocale) | Learner | Set the account language |
| GET | [`/subjects`](#get-subjects) | Learner | The library, paginated |
| POST | [`/subjects`](#post-subjects) | Learner | Open a subject |
| DELETE | [`/subjects`](#delete-subjects) | Learner | Delete several subjects |
| GET | [`/subjects/{id}`](#get-subjectsid) | Learner | The workspace: subject, state, transcript, concepts |
| GET | [`/subjects/{id}/stream`](#get-subjectsidstream) | Learner | Stream the next turn (SSE) |
| POST | [`/subjects/{id}/checkpoint`](#post-subjectsidcheckpoint) | Learner | Answer the checkpoint, get a verdict |
| PATCH | [`/subjects/{id}/approach`](#patch-subjectsidapproach) | Learner | Teach first or question first |
| PUT | [`/subjects/{id}/share`](#put-and-delete-subjectsidshare) | Learner | Publish a read-only link |
| DELETE | [`/subjects/{id}/share`](#put-and-delete-subjectsidshare) | Learner | Unpublish it |
| PATCH | [`/subjects/{id}/folder`](#patch-subjectsidfolder) | Learner | File into a folder, or unfile |
| GET | [`/folders`](#get-folders) | Learner | The folder tree |
| POST | [`/folders`](#post-folders) | Learner | Create a folder |
| PATCH | [`/folders/{id}`](#patch-foldersid) | Learner | Rename or move a folder |
| DELETE | [`/folders/{id}`](#delete-foldersid) | Learner | Delete a folder, keep its subjects |
| GET | [`/rankings`](#get-rankings) | Learner | A leaderboard and your own standing |
| GET | [`/learners/{id}`](#get-learnersid) | Learner | A learner's public record |
| GET | [`/learning-modes`](#get-learning-modes) | App | Teaching modes for the composer |
| GET | [`/methods`](#get-methods) | App | The learning methods |
| GET | [`/methods/{slug}`](#get-methodsslug) | App | One method, with its article and reading list |
| GET | [`/shared/{token}`](#get-sharedtoken) | App | A published subject, read-only |

---

## 4. Authentication

### `POST /register`

Creates an account, signs this device in and sends a confirmation email.

| Field | Rules |
|---|---|
| `first_name` | required, 2–60 characters |
| `last_name` | optional, up to 60 |
| `email` | required, valid email, up to 255, not registered yet |
| `password` | required, at least 8 characters with a letter and a number |
| `password_confirmation` | required, same as `password` |
| `device_name` | required, up to 255. Names this device's token, e.g. `"Ada iPhone"`. |

**201** → a [User](#user) and its token:

```json
{
  "data": { "id": 1, "name": "Ada Lovelace", "email": "ada@example.com", ... },
  "token": "1|Ov06sCGLCpVBaJgye94u7lOhvEp2KQRTGGz0AU7t1b4bcba3"
}
```

### `POST /login`

| Field | Rules |
|---|---|
| `email` | required, valid email |
| `password` | required |
| `device_name` | required, up to 255 |

**200** → User and `token`, as above. Wrong credentials or a blocked account → **422** on `email`.

### `POST /auth/google`

Native Google sign-in. The first sign-in creates the account.

| Field | Rules |
|---|---|
| `id_token` | required, up to 4096. The Google **ID token** (a JWT), not an access token. |
| `device_name` | required, up to 255 |

The server accepts the ID token only if all of these hold:

- Google signed it, and it has not expired.
- Its `aud` is the server's `GOOGLE_ID`.
- Its email is verified.

**200** → User and `token`. Rejected token or blocked account → **422** on `id_token`. Google unreachable → **503**.

### `POST /logout`

Revokes the token this request used. The learner's other devices stay signed in. **204**.

### `POST /email/verification-notification`

Sends the confirmation email again. **202** sent, **204** already confirmed.

---

## 5. Profile

### `GET /profile`

**200**:

```json
{
  "data": {
    "user": { ...User },
    "streak": { "days": 1, "longest": 1 },
    "record": { "layers": 1, "mastered": 0, "surfaced": 0, "deepest": 1, "xp": 75, "subjects": 1, "to_review": 0 },
    "deepest_dive": { ...Subject },
    "standings": [ { "board": "xp", "value": 75, "rank": 1, "gap": null } ],
    "participants": 0
  }
}
```

- `streak` and `deepest_dive` are `null` until the learner has one.
- `standings`: every board where the learner has a score (all time), best rank first. It is filled even before they join the boards.
- `participants`: how many learners are on the boards.

See [Record, Standing, Streak](#record-standing-streak).

### `PUT /profile`

| Field | Rules |
|---|---|
| `first_name` | required, 2–60 |
| `last_name` | optional, up to 60 |
| `phone` | optional, up to 20 |
| `email` | required, valid, up to 255, unique. A new address is marked unconfirmed. |

Omit an optional field to keep it; send `null` to clear it. **200** → User.

### `PUT /profile/password`

| Field | Rules |
|---|---|
| `current_password` | required, unless the User has `has_password: false` (signed up with Google) |
| `password` | required, at least 8 characters with a letter and a number |
| `password_confirmation` | required, same as `password` |

**204**. Every other device is signed out; this one keeps its token. A wrong current password → **422** on `current_password`.

### `POST /profile/avatar`

`multipart/form-data` with one file, `profile_img`: JPG, PNG or WebP, up to 2 MB. **200** → User with the new `avatar_url`.

It is `POST`, not `PUT`, because PHP parses multipart bodies only on `POST`.

### `PUT /profile/ranking`

`ranked`: required, boolean. **200** → User.

- `true` joins the boards. It also lets other learners read this learner's record at `GET /learners/{id}`.
- `false` leaves the boards.

### `PUT /profile/locale`

`locale`: `en` or `ro`. It sets the language of API answers and of subjects opened from now on. **200** → User.

---

## 6. Library

### `GET /subjects`

The learner's subjects, most recently active first, 25 per page.

| Query | Values |
|---|---|
| `q` | optional search in the subject and its title, up to 120 characters |
| `filter` | `all` (default), `active` (not complete), `surfaced` (complete), `shared` (published) |
| `cursor` | from `meta.next_cursor` |

**200** → a list of [Subject](#subject), with `links` and `meta` (see [Pagination](#pagination)).

### `POST /subjects`

Opens a subject. Stream its first turn next.

| Field | Rules |
|---|---|
| `prompt` | required, 2–500 characters. What to learn, or a link to study: the page is fetched and the lessons are based on it. |
| `learning_mode_id` | optional. An id from `GET /learning-modes`. Default: the default mode. |
| `approach` | optional. `guided` (teach, then ask) or `question` (ask first). Default: the learner's `preferred_approach`. A value sent here becomes the new preference. |

**201** → Subject, with `learning_mode` and `sources`. A link that cannot be read → **422** on `prompt`.

### `DELETE /subjects`

| Field | Rules |
|---|---|
| `ids` | required, an array of subject ids (at least one) |

Ids that are not the learner's are skipped. **200** → `{ "data": { "deleted": 1 } }`.

---

## 7. Descent (one subject)

Only the subject's owner can use these endpoints. Anyone else gets **404**.

### How a descent runs

1. **Open** the subject: `POST /subjects`.
2. **Stream** a turn: `GET /subjects/{id}/stream`. The server decides which turn is due. The `done` event carries the new [State](#state).
3. **Answer** when `state.status` is `checkpoint_pending`. The latest guide message ends with a `**Checkpoint:**` line: show it, then send the learner's answer to `POST /subjects/{id}/checkpoint`.
4. **Act on the verdict**:
   - `pass`: `depth` goes up by 1 and `status` is `exploring` again. Go back to step 2.
   - `partial` or `retry`: `status` stays `checkpoint_pending`. Answer again, or stream with a `reframe` to be taught the layer another way.
5. **Finish.** After the last layer, `state.surfaced` is `true`. More turns answer **409**.

Which turn the stream sends:

| When | Turn (`phase`) |
|---|---|
| The subject was opened from a link, and no layer is open yet (`awaits_survey: true`) | `survey`: a map of the source. `status` stays `exploring`; stream again to open the first layer. |
| `approach` is `question` and the current layer is not open yet | `question`: the checkpoint, with no lesson first |
| Every other case, any `reframe`, and `awaits_teaching: true` | `teach`: the lesson, ending on a checkpoint |

### `GET /subjects/{id}`

The whole workspace in one call. **200**:

```json
{
  "data": {
    "subject": { ...Subject },
    "state": { ...State },
    "messages": [ ...Message ],
    "concepts": [ ...Concept ]
  }
}
```

Messages are in order. A graded answer carries its verdict in `attempt`.

### `GET /subjects/{id}/stream`

Streams the next turn as Server-Sent Events. See [section 8](#8-streaming-turns-sse).

| Query | Values |
|---|---|
| `reframe` | optional. Teaches the current layer again, another way: `different` (explain differently), `analogy` (give an analogy), `evidence` (show the evidence), `challenge` (challenge me). |

If the turn is refused, the answer is plain JSON, sent before any stream:

- **409**: the subject is complete.
- **422**: unknown `reframe`.
- **429**: the daily turn allowance is used up.

### `POST /subjects/{id}/checkpoint`

| Field | Rules |
|---|---|
| `message` | required, 2–4000 characters. The learner's answer. |
| `self_rating` | optional, 0–100. How sure the learner is. Used for `calibration_gap`. |

**200** → the verdict and the new state:

```json
{ "data": { "state": { ...State, "passed": true }, "attempt": { ...Attempt } } }
```

No open checkpoint → **409**. Each answer counts against the daily turn allowance.

### `PATCH /subjects/{id}/approach`

`approach`: `guided` or `question`. It applies from the next layer and becomes the learner's preference. **200** → Subject.

### `PUT` and `DELETE /subjects/{id}/share`

`PUT` publishes a read-only copy at `share_url`. That is the web page `/s/{token}`; apps read it with `GET /shared/{token}`. Sharing again keeps the same link.

`DELETE` unpublishes it, and the link stops working.

Both answer **200** → Subject with `shared` and `share_url`.

### `PATCH /subjects/{id}/folder`

`folder_id`: one of the learner's folder ids, or `null` to take the subject out of every folder. The key is required either way.

**200** → Subject with `folder`. A folder that is not found → **404**.

---

## 8. Streaming turns (SSE)

`GET /subjects/{id}/stream` answers with `Content-Type: text/event-stream`. Each frame is an `event:` line, then one JSON `data:` line. A real stream:

```text
event: stage
data: {"key":"orienting","label":"Orienting in “Pure functions”"}

event: stage
data: {"key":"composing","label":"Composing Layer 00"}

event: stage
data: {"key":"writing","label":"Writing it out"}

event: token
data: {"text":"Here is the layer.\n\n"}

event: token
data: {"text":"**Checkpoint:** Explain it back."}

event: done
data: {"status":"checkpoint_pending","depth":0,"max_depth":7,"passed":false,"surfaced":false,"awaits_teaching":false,"awaits_survey":false,"mastery":{"unexplored":0,"developing":0,"misunderstood":0,"mastered":0},"phase":"teach"}
```

| Event | `data` | What to do |
|---|---|---|
| `stage` | `{ key, label }` | Work happening now. Show `label` (translated). Keys: `orienting`, `reading`, `recalling`, `revisiting`, `composing`, `writing`. |
| `token` | `{ text }` | The next piece of the Markdown reply. Append it. |
| `done` | [State](#state) and `phase` | The turn is saved. Update the screen from this state. `phase` is `survey`, `teach` or `question`; it is missing when the model wrote nothing. |
| `error` | `{ message }` | The turn failed after the stream started. Show `message`. |

Client notes:

- A browser `EventSource` cannot send headers. Use a streaming HTTP client (`fetch` with a stream reader, OkHttp, URLSession) and split frames on blank lines.
- If the connection drops mid-turn, the server still saves what was written. Reload with `GET /subjects/{id}`.

---

## 9. Folders

Folders nest up to 5 levels deep (`SUBJECTS_MAX_FOLDER_DEPTH`).

### `GET /folders`

The whole tree in one call. **200**:

```json
{
  "data": {
    "folders": [
      {
        "id": 1, "name": "Ethics", "parent_id": null,
        "folders": [],
        "subjects": [ { "id": 1, "title": "Pure functions", "status": "exploring", "depth": 1, "layers_cleared": 1, "max_depth": 7, "updated_at": "..." } ]
      }
    ],
    "unfiled": [ ...Subject ]
  }
}
```

Subjects in the tree carry only the short fields shown above.

### `POST /folders`

| Field | Rules |
|---|---|
| `name` | required, up to 80 |
| `parent_id` | optional. One of the learner's folders. Omit it for a top-level folder. |

**201** → `{ "data": { "id": 1, "name": "Philosophy", "parent_id": null } }`.

### `PATCH /folders/{id}`

Rename, move, or both.

| Field | Rules |
|---|---|
| `name` | optional, up to 80. Renames the folder. |
| `parent_id` | optional. Moves the folder under this one; `null` moves it to the top level. |

**200** → the folder.

### `DELETE /folders/{id}`

Deletes the folder and the folders inside it. Their subjects are kept and become unfiled. **204**.

Folder refusals:

- **404**: the folder, or the target parent, is not found.
- **422** (`message` only): the move would exceed 5 levels, or put a folder inside itself.

---

## 10. Rankings and learners

### `GET /rankings`

| Query | Values |
|---|---|
| `board` | `xp` (default), `layers`, `concepts`, `depth`, `subjects`, `surfaced` |
| `period` | `all` (default), `month`, `week`. Calendar month and week, not rolling windows. |

| Board | Ranks learners by |
|---|---|
| `xp` | total XP |
| `layers` | layers cleared |
| `concepts` | concepts mastered |
| `depth` | deepest dive: the most layers proven in one subject |
| `subjects` | subjects with at least one layer cleared |
| `surfaced` | subjects completed |

**200**:

```json
{
  "data": {
    "board": "layers",
    "period": "week",
    "rows": [
      { "rank": 1, "value": 1, "learner": { "id": 1, "name": "Ada Lovelace", "avatar_url": null, "initials": "AL" } }
    ],
    "standing": { "value": 1, "rank": 1, "gap": null },
    "participants": 1
  }
}
```

- `rows`: the top 25 learners who joined the boards. Equal scores share a rank (1, 1, 3).
- New XP shows on the board within 5 minutes. Joining, leaving or being blocked shows at once.
- `standing`: the caller's own place, computed live, even if they have not joined.
  - `rank` is `null` with no score.
  - `gap` is how much more reaches the next place; `null` at the top.

### `GET /learners/{id}`

A learner's record. `{id}` is `learner.id` from a ranking row. **404** unless that learner joined the boards, or it is the caller.

```json
{
  "data": {
    "learner": { "id": 1, "name": "Ada Lovelace", "avatar_url": null, "initials": "AL" },
    "is_self": true,
    "streak": { "days": 1, "longest": 1 },
    "record": { ...Record },
    "deepest_dive": { ...Subject },
    "standings": [ ...Standing ],
    "published": [ ...Subject ]
  }
}
```

`published` lists up to 6 shared subjects, deepest first. The record never includes an email address.

---

## 11. Public content

These endpoints need only the app token.

### `GET /learning-modes`

The enabled teaching modes, in display order. Their ids are the choices for `learning_mode_id` in `POST /subjects`. **200** → a list of [LearningMode](#learningmode).

### `GET /methods`

The learning methods the product is built on. **200**:

```json
{
  "data": [
    { "slug": "sq3r", "icon": "menu_book", "name": "SQ3R", "summary": "Survey, Question, Read, Recite, Review — five steps that turn reading a text into answering it." }
  ]
}
```

### `GET /methods/{slug}`

One method, with two more fields:

- `entry`: a Markdown article. It is written on the first request in each language, so that request waits for it. `null` if it could not be written.
- `references`: the hand-picked reading list, as `{ "text": "...", "url": "..." }`. `url` is optional.

Unknown slug → **404**.

### `GET /shared/{token}`

A published subject, read-only. `{token}` is the last segment of `share_url`. **200**:

```json
{
  "data": {
    "subject": { ...Subject, "shared_by": "Ada Lovelace" },
    "messages": [ ...Message ],
    "concepts": [ ...Concept ],
    "mastery": { "unexplored": 0, "developing": 1, "misunderstood": 0, "mastered": 0 }
  }
}
```

Messages here carry no `attempt`. An unpublished or unknown token → **404**.

---

## 12. Objects

### User

```json
{
  "id": 1,
  "name": "Ada Lovelace",
  "first_name": "Ada",
  "last_name": "Lovelace",
  "email": "ada@example.com",
  "email_verified": false,
  "phone": null,
  "avatar_url": null,
  "initials": "AL",
  "locale": "en",
  "preferred_approach": "guided",
  "ranked": false,
  "xp": 0,
  "has_password": true
}
```

- `avatar_url`: `null` when there is no picture. Show `initials` instead.
- `has_password`: `false` for a Google sign-up that has not set a password yet.

### Subject

```json
{
  "id": 1,
  "title": "Pure functions",
  "status": "exploring",
  "depth": 1,
  "layers_cleared": 1,
  "max_depth": 7,
  "approach": "guided",
  "locale": "en",
  "shared": false,
  "share_url": null,
  "mastered_count": 0,
  "learning_mode": { ...LearningMode },
  "folder": { "id": 1, "name": "Ethics" },
  "sources": [ { "url": "https://...", "title": "...", "site": "...", "words": 1834 } ],
  "created_at": "2026-12-03T12:23:06.000000Z",
  "updated_at": "2026-12-03T12:23:06.000000Z",
  "surfaced_at": null
}
```

| Field | Meaning |
|---|---|
| `status` | `exploring` (ready for the next turn), `checkpoint_pending` (waiting for an answer), `surfaced` (complete) |
| `depth` | the current layer, counted from 0 |
| `layers_cleared` | layers proven. Use it for "N layers". |
| `max_depth` | layers in a full descent |
| `locale` | the teaching language, fixed when the subject was opened |
| `sources` | the page a subject opened from a link studies |

`mastered_count`, `learning_mode`, `folder`, `sources` and `shared_by` appear only on endpoints that load them.

### State

Where a descent stands. Sent by `GET /subjects/{id}`, `POST …/checkpoint` and the stream's `done` event.

```json
{
  "status": "checkpoint_pending",
  "depth": 0,
  "max_depth": 7,
  "passed": false,
  "surfaced": false,
  "awaits_teaching": false,
  "awaits_survey": false,
  "mastery": { "unexplored": 0, "developing": 0, "misunderstood": 0, "mastered": 0 }
}
```

| Field | Meaning |
|---|---|
| `passed` | `true` only in the checkpoint response whose answer cleared the layer |
| `awaits_teaching` | the learner was asked first and has not been taught this layer yet. A plain `stream` call teaches it. |
| `awaits_survey` | the next turn is the survey of the subject's source |
| `mastery` | how many of the subject's concepts are in each state |

### Message

```json
{ "id": 3, "role": "user", "phase": null, "depth": 0, "content": "Same input, same output.", "attempt": { ...Attempt }, "created_at": "..." }
```

| Field | Meaning |
|---|---|
| `role` | `user` or `assistant` |
| `phase` | `null` for the learner. For the guide: `survey`, `teach`, `question` or `grade`. |
| `content` | Markdown. A lesson or a question ends with a `**Checkpoint:**` line, in every language. |
| `attempt` | the verdict on this answer; `null` on every other message |

### Attempt

The verdict on one checkpoint answer.

```json
{
  "verdict": "pass",
  "score": 86,
  "feedback": "That is exactly it.",
  "criteria": [ { "name": "Named the core idea", "met": true, "note": "Stated in their own words." } ],
  "demonstrated_concepts": ["Pure functions"],
  "missing_concepts": [],
  "misconceptions": [],
  "recommended_action": "descend",
  "calibration_gap": -26
}
```

| Field | Meaning |
|---|---|
| `verdict` | `pass`, `partial` or `retry` |
| `score` | 0–100 |
| `recommended_action` | `descend`, `retry` or `review` |
| `calibration_gap` | `self_rating` minus `score`. Positive means over-confident. `null` without a `self_rating`. |

### Concept

```json
{ "name": "Pure functions", "state": "developing", "first_seen_depth": 0, "last_seen_depth": 0 }
```

`state`: `unexplored`, `developing`, `misunderstood` or `mastered`.

### LearningMode

```json
{ "id": 1, "slug": "socratic", "name": "Socratic", "tagline": "Questions before answers.", "icon": "psychology_alt", "accent": "wave", "is_default": true }
```

`icon` is a Material Symbols name. `accent` is `wave`, `sand`, `sea` or `clay`.

### Record, Standing, Streak

| Object | Fields |
|---|---|
| Record | `layers` cleared, `mastered` concepts, `surfaced` (completed) subjects, `deepest` (most layers in one subject), `xp`, `subjects` opened, `to_review` (concepts that need review) |
| Standing | `board`, `value`, `rank`, `gap` (see [Rankings](#get-rankings)) |
| Streak | `days` (the current streak, 0 once broken), `longest` |

---

## 13. Web routes

The browser app, from `routes/web.php`:

- Sign-in uses a session cookie (the `web` guard).
- Forms send a CSRF token.
- Most routes answer with an HTML page, or a redirect with a flash message. The exceptions are marked.

Apps should use the API instead.

**Access:**

- **Public**: anyone.
- **Signed in**: guests are sent to `/login`.
- **Owner**: the signed-in owner. On the learning routes, also the guest browser session that opened the subject.

### Pages

| Method | Path | Name | Access | What it does |
|---|---|---|---|---|
| GET | `/` | `home` | Public | Landing page |
| GET | `/language/{locale}` | `locale.switch` | Public | Switches the interface language (`en`, `ro`) and goes back. Saved to the account when signed in. Unknown code → 404. |
| GET | `/methods` | `methods.index` | Public | The learning methods |
| GET | `/methods/{slug}` | `methods.show` | Public | One method |
| GET | `/s/{token}` | `subject.shared` | Public | A published subject, read-only |

### Sign-in

| Method | Path | Name | Access | What it does |
|---|---|---|---|---|
| GET | `/register` | `register` | Public | Sign-up form |
| POST | `/register` | `register.submit` | Public, 5/min | Creates the account and signs in |
| GET | `/login` | `login` | Public | Sign-in form |
| POST | `/login` | `login.submit` | Public, 5/min | Signs in (`email`, `password`, `remember`) |
| GET | `/oauth-login?driver=google` | `oauth-login` | Public, 15/min | Redirects to Google |
| GET | `/oauth/google/callback` | `google.callback` | Public, 15/min | Google's return URL. Signs in, or creates the account. |
| POST | `/logout` | `logout` | Signed in | Signs out |

Signing up or in also claims the subjects this browser opened as a guest.

### Email confirmation

| Method | Path | Name | Access | What it does |
|---|---|---|---|---|
| GET | `/email/verify` | `verification.notice` | Signed in | "Confirm your email" page |
| POST | `/email/verify/resend` | `verification.resend` | Signed in, 6/min | Sends the link again |
| GET | `/email/verify/{id}/{hash}` | `verification.verify` | Signed in, signed URL, 6/min | The link in the email |

### Account

| Method | Path | Name | Access | What it does |
|---|---|---|---|---|
| GET | `/profile` | `profile.index` | Signed in | Account page: record, details, password |
| POST | `/profile/update-profile` | `profile.update-profile` | Signed in | Saves the details |
| POST | `/profile/update-password` | `profile.update-password` | Signed in | Changes the password |
| POST | `/profile/update-avatar` | `profile.update-avatar` | Signed in | Uploads a picture (`profile_img`) |
| POST | `/profile/update-ranking` | `profile.update-ranking` | Signed in | Joins or leaves the boards (`ranked`) |

The fields and rules are the same as on the API's [profile endpoints](#5-profile).

### Learning (guests allowed)

| Method | Path | Name | Access | What it does |
|---|---|---|---|---|
| POST | `/descend` | `descend` | Public, 10/min | Opens a subject (`prompt`, `learning_mode_id`, `approach`) and redirects to it |
| GET | `/subject/{conversation}` | `subject.show` | Owner | The workspace |
| GET | `/subject/{conversation}/stream` | `subject.stream` | Owner | **SSE.** The next turn (`reframe`). A refusal arrives as an `error` event. |
| POST | `/subject/{conversation}/checkpoint` | `subject.checkpoint` | Owner | **JSON.** `{ state, attempt }`, with no `data` wrapper. Refusals: `{ message }` with 403, 409 or 429. |
| PATCH | `/subject/{conversation}/approach` | `subject.approach` | Owner | Teach first or question first |
| POST | `/subject/{conversation}/share` | `subject.share` | Owner, signed in | Turns the public link on or off |
| PATCH | `/subject/{conversation}/folder` | `subject.file` | Owner, signed in | Files the subject (`folder_id`; `null` takes it out of every folder) |

Daily turns: 10 for a guest (`CHAT_GUEST_DAILY_LIMIT`), 80 for a learner.

### Library

| Method | Path | Name | Access | What it does |
|---|---|---|---|---|
| GET | `/subjects` | `subjects.index` | Signed in | The library (`q`, `filter`, `cursor`). With `fragment=1`, only the next rows' HTML. |
| DELETE | `/subjects` | `subjects.destroy` | Signed in | Deletes the selected subjects (`ids[]`) |
| GET | `/subjects/organization` | `subjects.organization` | Signed in | The folder organiser |
| POST | `/subjects/folders` | `subjects.folders.store` | Signed in | Creates a folder (`name`, `parent_id`) |
| PATCH | `/subjects/folders/{folder}` | `subjects.folders.update` | Owner | Renames or moves a folder |
| DELETE | `/subjects/folders/{folder}` | `subjects.folders.destroy` | Owner | Deletes a folder; its subjects are kept |

### Rankings

| Method | Path | Name | Access | What it does |
|---|---|---|---|---|
| GET | `/rankings` | `rankings.index` | Signed in | The boards (`board`, `period`) |
| GET | `/learners/{user}` | `learners.show` | Signed in | A learner's record. 404 unless they joined the boards, or it is you. |
