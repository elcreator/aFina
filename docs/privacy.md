# Data minimisation and data subjects

Each consumer sees only what its policy allows (`minimisation` in `config/aFina.php`). The default is
observe-only: an opaque id, status, amount, currency and time (plus the environment, a `backfill: true` marker and an order's
`payment_method`). `allowlist` keeps listed JSON Pointers
(optionally masked); `full` must be chosen per consumer. `analytics` is the observe view plus `method_code` and the
order link of each allocation (see **Consuming payment facts for analytics**). Removed paths are listed in the record's
`redactions`, and the view's `payload_hash` covers the filtered payload only. Payloads holding a card
number (Luhn) or a card key such as `cvv` are refused before they are hashed or stored.

`afina:subject:find|export|erase --local=customer:42 --external=cus_123` locate a subject through
external refs, webhook receipts, deliveries, facts, events and source copies. `erase` needs `--force`,
`--actor` and `--reason`: personal data is replaced by a tombstone and an audit row, and a replay,
redelivery or re-import cannot restore it.

Matching is precise: a local id counts only under its typed key, an external id only as a whole JSON value of 6 or
more characters (an email always). Rows that still hold an id of the subject without such a match are listed as
`needs_review`, never changed: each entry names the location, the row's primary key and a reason,
`bare_local_id` (a local id as a string or number under another key; for an event, in its payload),
`short_external_id` (a whole value equal to an external id under 6 characters) or `not_json` (text that is not
valid JSON holding either id). The first 200 rows per location are listed in primary key order, the rest only counted
as `overflow`, with a `next` cursor to page on. The row content is never included. `find`, `export` and `erase` (with
and without `--force`) print or return the list, the admin and MCP subject tools return it, and each erasure keeps it
in `afina_erasures.needs_review`.

Where the subject's data stays after an erasure:

| Location | Found by | On erase |
| --- | --- | --- |
| aFina tables (`external_refs` … `documents`) | typed ids and emails, as above | erased or tombstoned; rows without a typed match go to `needs_review` |
| `scommerce.orders` (sCommerce `s_orders`, only when the table exists) | `s_orders.user_id` equal to an `evo_user` id, or the `email` in the order's `user_info` snapshot (any case, trimmed; for an `evo_user` also the email of the user's profile; an ASCII character escaped as `\uXXXX` is not matched, as sCommerce's `json_encode` never writes one); soft-deleted orders too | never changed: orders are usually kept for the tax retention period and belong to sCommerce. Each goes to `needs_review` with the reason `kept_by_scommerce`: anonymise it in sCommerce when its retention period ends |

`find` and `export` list each order (id, uuid, user id, creation and deletion time, `matched_by`), not the snapshot.
The orders are only listed in `afina_erasures.needs_review` (first 200 as `rows`, the rest counted; every order id is also
kept there as `ids`, as the subject's references are gone after an erasure), not in
`afina_erasure_review`: there is no aFina decision for them, and `afina:subject:review` does not page them. A later
`find` still lists them, as nothing in `s_orders` changed.

Reviewing the rows:

- `afina:subject:review --local=customer:42 --location=webhook_receipts [--after=<next>] [--limit=200]` pages through
  one location (at most 500 rows a page); `next` is null at the end. Erasing rows between pages leaves no gap or
  repeat.
- After an erasure the subject's refs are gone, so the subject may no longer match the same rows. The erasure
  therefore stores every row it left (not just the first page) in `afina_erasure_review`, and
  `afina:subject:review --erasure=<erasure id> --location=...` lists its outstanding rows, and `--show=<id>` prints
  one listed row's stored content (personal data) with its `version`, a hash of the whole
  row and of the dependent rows its erase changes (an event's deliveries; a document's statuses, deadlines and files).
  An erasure made before `afina_erasure_review` existed stored only the first page per location; the migration copies
  those entries in, but rows past that first page are not known: run a new subject find for them.
- Each row of an erasure gets one decision: `--keep=<id> --reason=...` (the reason is mandatory) or
  `--erase=<id> --row-version=<version> --reason=... --force`. Erase needs the version of the row as read and is
  refused ("changed since it was read; read it again") when the row changed since, so only what was reviewed is
  erased. Erase changes the row the way the erasure changed its typed matches
  (tombstone, cleared body or snapshot, restricted document; an event's deliveries too); a dependent row added after
  the version check is left alone. The subject's identifiers
  were already marked by the erasure. The decision is stored with actor, time and reason, and a decided row is no
  longer listed. An event decided erase is not listed again for any subject: its tombstone keeps amounts that may equal
  an id. Nothing is erased without a decision.
- The admin operations `subjectReview`, `subjectReviewRow` and `subjectReviewDecide` do the same.

An assistant can run the review via MCP (opt-in, as below): `afina.subject.review` lists a page,
`afina.subject.review.row` returns one listed row's stored content (the reviewed columns, an event's payload only)
and its `version`; a row with a string over 20,000 bytes is shown cut, marked `truncated`, and a row with a value
masked there (under a secret-like key such as `author`, or a long opaque token) is marked `masked`; neither has a
version, and its MCP erase is refused: decide it in the console with `--show=`, which prints it whole.
`afina.subject.review.keep` records a keep, and `afina.subject.review.erase` erases a row given that version. Erase is destructive: it goes
through the eMCP destructive gate and needs `confirm=true`. Reading a row sends its content, which is personal
data, to the AI provider. Only rows on the review list can be read, and every call is audited with the actor, a keyed
hash of the subject or the erasure id, the location and row id, never the content. The operator, or the
assistant on the owner's behalf, decides whether each row is about the subject. For a row that is not, the
alternative is to name the subject more precisely (another `--local` or `--external`) and erase again.
A whole number written as a decimal (`42.0`) counts as the bare id; a form without the id's digits (`4.2e1`) is not searched for, as that would scan every numeric row.

Connector webhook receipts keep a body only with `webhooks.store_body`, and only until the receipt is processed or
quarantined, or at most `webhooks.body_retention_hours` (default 24) for one still waiting or failed
(`afina:webhooks:purge-bodies`, hourly). A connector's verifier can store a copy without its secrets
(`VerifiedWebhook::$storedBody`). A body still held is found by the subject commands and cleared by `erase`; its
hash and size stay. A redelivery of a receipt still waiting or failed whose body names an erased subject in a JSON
string is not processed and its receipt is quarantined as `erased`, which also covers a body purged before the
erasure could match it. Only identifiers that name a person count here: an email (in any case), or an external id or
dedup key the erasure found in the same connection; a string under 6 characters or of digits only, such as a local
id, never does, so an unrelated event is not dropped. On PostgreSQL an email with non-ASCII characters stored with JSON
escapes (`\u00c1`) in another case may not be found, since ILIKE does not fold the escapes; the exact decoded matching
of the separate QA02 change is the place to fold that case.

`--email=jana@example.com` and `--user=42` name the subject to other packages as well. Here the email is matched like
an external id and the user as the local identity `evo_user:42`; `--local=evo_user:42` names the user to them too.
Other packages keep only the user id, so `--email` without `--user` or `--local=evo_user:<id>` looks the email up in
the Evolution CMS users (`user_attributes.email`, in any case) and adds each match as `evo_user:<id>`. One match is
the `user_id` other packages are asked about. Find and erase print the users matched (`Evolution CMS user 42 matched
by --email.`, or `No Evolution CMS user has this email.`), export lists them under `evo_users_by_email`. The lookup
only reads; a dry run still changes nothing. More than 20 users sharing the email are refused rather than cut short.
The admin and MCP subject tools take `email` the same way and return the matches as `evo_users_by_email`; their erase
refuses an email several users share, so the one to erase is named as the local `evo_user:<id>`.
The event carries one user: while other packages would be asked, two different users in one run, also two users
sharing the email, are refused before anything changes; name one with `--user`. The commands also fire the string event
`evo.SubjectData {action: find|export|erase, subject: {email, user_id, external_ids[]}, dry_run}`. Each listening
package answers for its own data with `{package, locations[], found, exported?, erased?}`, or with null when it
holds nothing:

- **find** asks them every time and prints one line per package.
- **export** adds their answers to the archive under `packages`.
- **erase** answers may add `needs_review: [{location, id, reason}]`: rows the package left for an operator (id
  and reason only, never content; the first 200 are kept, the rest counted). With `--force` aFina stores them in
  `afina_erasures.needs_review` under `<package>:<location>` next to its own and prints them.
- **erase** without `--force` is a dry run (`dry_run: true`) that reports what they would erase. With `--force`,
  aFina erases first, then the packages get `dry_run: false` plus `actor`, `reason` and the aFina `erasure_id`.

Export and erase are shared only when the owner sets `privacy.shared_subject` to `true` (off by default). While it
is off, the commands say that other packages were not asked. A listener that throws is listed as `listener_failed`
with its exception class, never its message, and the other listeners still run. The MCP subject tools
(`afina.subject.*`) cover aFina's own data only and do not fire `evo.SubjectData`.

`retention` lists a period per data category. The values are proposals, not legal advice; nothing is
deleted automatically without an approval recorded in config.

## Erasure marks and the erasure pepper

An erasure keeps one mark per erased identifier in `afina_erasure_marks`, so that a later import, replay or webhook
naming the subject is refused. A mark is an HMAC-SHA256 of the identifier's SHA-256 digest under the erasure pepper,
not a plain hash: without the pepper nobody can confirm whether a guessed email or id was erased. The pepper comes from
the `AFINA_ERASURE_PEPPER` environment variable, or else from `core/custom/afina-erasure.pepper` (32 random bytes
encoded as base64 or hex). It is separate from the encryption secret, which can be rotated.

- **Created once.** The migration that keys the marks creates the pepper file when no pepper is configured and never
  overwrites it. Marks written before that migration are converted in place; the `keyed` column records which rows are
  done. If marks exist and no usable pepper can be read or created, the migration fails and the marks stay unchanged.
  It never creates a replacement while keyed marks exist: restore the original pepper instead. On a fresh install
  with no marks, no `AFINA_ERASURE_PEPPER` and a `core/custom` that is not writable, the migration only writes a
  warning to the PHP error log and finishes; erasing is then refused until `AFINA_ERASURE_PEPPER` is set, or
  `core/custom` is made writable and the migration is run again. A pepper that is set but malformed fails it.
- **Not during a rolling deploy.** Code from before this migration looks marks up by their plain digest, so while
  the migration converts rows an old process no longer finds them. Run the migration with the site's web processes
  and workers already on the new code, or in maintenance mode, not while old processes keep serving.
- **Readable by every process.** The file is created with mode 0600 by the OS user that runs the migration, like
  the encryption secret helper. If the web server or the workers run as another user, give that user read access
  (for example change the file's owner or group), or set `AFINA_ERASURE_PEPPER` for all of them instead. When the
  environment variable is used, set it for both the web server and the console (migrations, workers), or the two
  compute different marks.
- **Never rotated.** Every mark depends on it; a different pepper silently stops matching the existing marks.
- **Back it up with the database.** Keep the file out of version control and web-readable backups, but restore it
  whenever the database is restored.
- **If it is missing**, erasing a subject fails, and so does every check against the marks (binding an external
  reference, intake of webhooks with personal identifiers) instead of treating the subject as not erased. The one
  exception is a site with no pepper configured at all (no environment value and no file) where `afina_erasure_marks`
  holds no rows: nobody was erased, so the checks answer "not erased" and bindings and webhooks keep working; as soon
  as any mark exists they fail closed again. A pepper that is set but unusable (a malformed value, or a file that is
  empty, invalid or unreadable) always fails closed, marks or not. **If it is lost
  or replaced**, existing marks no longer match: restore the original pepper. Without it, erased subjects can no
  longer be recognised and their data could come back through a re-import, so the erasures would have to be repeated
  for the subjects you can still identify.

## Payer contact for payment providers

Some payment APIs need the payer's contact to open a payment (Przelewy24 an email; Comgate a name and an email or a
phone). Such a provider declares the fields per method through `Finance\Contracts\NeedsPayerContact`. Only then does
the sCommerce bridge read the buyer's `email`, `name` and `phone` from the order snapshot, and Finance passes the
provider only the fields it declared; never an address, a company id or anything else. Other providers get no
contact. aFina sends the contact to the provider for that one call and keeps nothing beyond what the order already
holds: it is not stored in payments, operations or events, not logged, and dumps of `PayerContact` hide its values.
The provider receives it as a processor of the shop; name it in the shop's privacy notice.
