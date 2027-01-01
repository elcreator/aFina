# Who decided what

Reading the notice, deciding a question, entering advice received by phone, answering as an invited accountant,
approving a setup and applying it are different acts, often done by different people. aFina keeps one record per act in
`afina_decision_evidence`, so that later anybody can see who did each one, signed in as whom, about which setting and
version, and what it relied on.

A record changes no setting, sends nothing to a service and moves no money. It is evidence of what a person did in aFina.
It is not proof that a setting suits the business: that is the adviser's part.

## The acts

| Kind | What a person did | Recorded by |
| --- | --- | --- |
| `acknowledgment` | Read the [notice about examples and settings](professional-advice.md) and said so, for the site or one connection | `DecisionEvidence::acknowledge()` |
| `owner_decision` | Decided a question (`decided`, with the exact choice), left it open (`pending`), referred it to an `accountant`, a `tax_adviser` or a `tax_lawyer` (`referred`), turned down an answer (`declined`), or flagged an accepted answer as one they disagree with (`disagreed`, relying on the acceptance and withdrawing nothing: it is no reversal) | `DecisionEvidence::decide()`, turning down an answer, flagging a disagreement |
| `offline_advice` | Entered advice received away from the site, as the owner | [Offline review](setup-checks.md#asking-an-accountant) |
| `adviser_response` | Answered with their own manager account, signed in with `afina_advice_answer`. A new answer to the same question `replaces` the one before | [Asking an accountant](setup-checks.md#asking-an-accountant) |
| `confirmation` | Accepted an answer, approved a [settings profile](setting-profiles.md) in aFina (`approved`), recorded an approval given elsewhere (`recorded`) or withdrew one (`withdrawn`, which `withdraws` it) | Accepting an answer, approving or withdrawing a profile, [undoing an answer](setup-checks.md#asking-an-accountant) |
| `activation` | Put the confirmed values in force: `applied`, `planned` for a later date, or `bound` when they were in force already; or took them back (`withdrawn`, which `withdraws` the activation, with the reverting change, or the cancelled plan) | Accepting an answer with its settings token, activating a profile, [undoing an answer](setup-checks.md#asking-an-accountant) |

Each record keeps:

- the **actor** (`manager:5`) and the **role** it signed in as: `owner` for a manager acting for the business, `adviser`
  for an accountant's own account, `agent` for an AI agent, `unknown` for anything else, such as a console run. The role
  is read from how the person signed in, never from what they typed;
- the **time** (UTC), the **connection**, its environment and the account it was connected to;
- the **decision** (a setting id such as `connection:fakeerp.mode`, or a profile version), the **setting** and its
  **version** at that moment, and a fingerprint of the decided field;
- the **choice**, with secrets masked; the **reason** (at most 500 characters, secrets masked); the version of the
  **notice** shown, or the **guidance** versions relied on;
- the record it **relies on** (`basis_id`), and the record it **amends**, **withdraws** or **replaces** (`prior`).

It keeps no names and no text of an answer or a letter: those stay with the request or the profile, where they can be
shown to those who manage aFina only. Write a short reason and a reference, such as "Letter of 20 December". Do not paste
correspondence with a lawyer or an accountant; keep it where you keep such letters.

## Seeing it before confirming

An acknowledgment and an owner decision are previewed first. The preview shows exactly what will be stored: the notice
and its version, or the question, the choice and its label, the referral, the reason, the connection, its environment and
the setting version, the earlier record it changes, and what the record does not do. Confirming sends the hash of that
preview.

```php
use Elcreator\aFina\Advice\DecisionEvidence;

$evidence = app(DecisionEvidence::class);
$preview = $evidence->previewDecision($connectionId, 'connection:fakeerp.mode', DecisionEvidence::DECIDED, 'invoices', reason: 'We invoice every order');
// show $preview to the owner, then with the hash they confirmed:
$id = $evidence->decide($connectionId, 'connection:fakeerp.mode', DecisionEvidence::DECIDED, $preview['hash'], 'manager:1', 'invoices', reason: 'We invoice every order');
```

- **Stale.** When the choice, the reason, the setting, the question, the connection's account or environment, or the
  newest record of the question changed since the preview, the record is refused (`stale`): preview again.
- **Twice.** The same preview confirmed again is refused (`duplicate`) with the record that stands. Of two people
  confirming different decisions of a question at the same moment, the second is refused as `stale`.
- **One decision at a time.** While a decision of a question stands, a new one says whether it `amends` or `replaces`
  it, or the earlier one is withdrawn (`withdraws`). Only the newest decision can be changed. A withdrawn decision opens
  the question again.
- **Choices.** A decision chooses one of the values the help of the setting offers. A question can stay `pending`, or be
  `referred` to an adviser, without a choice.

Viewing the notice, the help of a setting or a request records nothing. Consent is never read from it.

**An acknowledgment is no waiver** of anybody's responsibility. It is not a check of a credential, not an approval of a
setting and not a permission to move money. No confirmation or activation can rely on it. Each person acknowledges for
themselves; a new version of the notice asks again.

## Flags

A record is never changed. What happened since is read when the record is shown:

| Flag | When |
| --- | --- |
| `superseded` | A later record amends, replaces or withdraws it. |
| `basis_changed` | A record it relies on was amended, replaced or withdrawn. |
| `setting_changed` | The decided field holds neither the value it held then nor the value decided. A change of another field of the connection, or of another connection, does not count. |
| `notice_changed` | An acknowledgment of an earlier version of the notice. |
| `profile_flagged` | The [settings profile](setting-profiles.md#bound-to-the-values) the approval or activation belongs to has a flag. |
| `scope_changed` | The connection is gone, or is in another environment or account now. |
| `plan_not_applied` | An activation planned for a later date whose plan was cancelled or not applied on its day. A planned activation keeps no fingerprint, so a later change of the value is not seen on it. |

A confirmation, an activation or an owner decision with a flag `needs_review`, unless a later record amended, replaced or
withdrew it: then the later record is the one to look at. Nothing is applied, undone or approved again by a flag: a person
reviews and records a new decision. A flag on one decision blocks no other setting. A disagreement asks for no review when
the answer is undone afterwards: it shows `basis_changed` only.

## Tracing an approval

`trace($id, $connectionId)` starts from a record and follows what it relies on: an activation, the acceptance it applied,
the accountant's answer. A profile activation leads to the approval and the approval it replaced.

## Who may do what

`Admin\EvidenceAdmin`, through `Operations::evidenceAdmin()`, checks the permissions:

| Action | Needs |
| --- | --- |
| Acknowledge, decide, withdraw | `afina_manage`, signed in to the manager. An agent records none of these. |
| History, trace | `afina_manage`. Agents see no actor and no reason, only whether a reason was given. |
| Export | `afina_manage`. Without actors, reasons or accounts, 500 records a page (`next` names the next page). |

An accountant's account (`afina_advice_answer`) reads none of it; their answers are recorded where they give them.
History, trace and export are by connection id: the records of a connection that was deleted or moved to another account
stay readable, flagged `scope_changed`. Leave the connection out for the acknowledgments of the whole site. A record of
another connection is not found, and nothing new (a withdrawal, an amendment) is recorded on a record whose connection is
now another business. Its decisions and acknowledgments do not stand for the new business, which decides and acknowledges
afresh.
A record made while the connection waits for its provider to name the account belongs to the account bound first: the
binding moves it there, and it does not stand for an account the connection moves to later.

## Keeping it

aFina deletes none of them. They are evidence like the [advice notes](setup-checks.md#technical-checks-and-professional-review):
the retention periods in the [configuration](configuration.md) (`retention.categories`) are proposals, and no job removes
these rows. They explain the financial records, so they are to go only together with those, after the same period
(`financial_evidence`), in a deletion a person approved. aFina has no such deletion yet: it deletes no financial records
either. Do not delete the rows by hand: later records name earlier ones, and a standing decision counts whatever its age. They hold manager ids, not customers' data, so an erasure of a customer does not touch them. The migration has
a no-op `down()`.

## Limits

- The manager screens for acknowledging, deciding and reading the history are not there yet: the kernel calls are.
- Advice the owner records on the Setup tab (`AdviceNotes`) is not copied here yet; offline advice entered against a
  request is.
- Approvals and activations made before this table existed have no record. Nothing is filled in for them.
