# Application decision communications: audit, implementation and deployment

Brief: `D:\projects\OpenCode_PM_Application_Management_Implementation.md`.
Branch: `app-comms-safeguards` (not pushed, not deployed). Date: 2026-12-15.

## 1. Audit (repository state before this change)

### Application scope
Every application row has an `opportunity_id` (`application_opportunities`). Program, project and cohort hang off the
opportunity (`project_id`, `program_id`, `cohort_id`; `applications.cohort_id` optional). **The opportunity is therefore
the policy scope** (`application_scope` in the brief). Deadline: `application_opportunities.deadline` (DATE). Submission
is accepted while `status = 'Published' AND deadline >= CURDATE()`. PHP and MySQL both run in Africa/Kampala (+03:00).

### Entry points that create or change applications
| Entry point | File | Decision-related output |
|---|---|---|
| Standard form | `legacy/submit-application.php`, `includes/submit-application-process.php` | Submission/draft emails only (unchanged) |
| Custom form | `legacy/apply-form.php` | Submission/draft/account emails only (unchanged) |
| Status change, reject, accept, bulk | `legacy/review-application-process.php` | No email since cb029ba; **NSP status event queued** |
| "Send status emails" | `review-application-process.php` `send_status_emails` | **Emailed every outcome, no deadline/approval/release gate** |
| Free-form email | `review-application-process.php` `send_email` | Called a non-existent `send_email()`; reported success |
| Startups Shortlisting (single/bulk) | `includes/startups-process-shortlisting.php` | Staff-only emails; **NSP status event queued** |
| Assign reviewer / AI review | `includes/process_manage_reviewers.php`, `includes/process_ai_review.php` | Reviewer emails; NSP "Under Review" (not a decision) |
| Applicant withdraw | `includes/my-application-actions.php` | Applicant's own action |
| Draft reminders (cron + manual) | `includes/application-reminders.php` | Drafts only, before deadline (not decisions) |

### Applicant-facing exposure
| Page | Exposed before this change |
|---|---|
| `applicant-dashboard.php` | Internal status as soon as staff set it, score, **reviewer notes**, **rejection reason** |
| `my-applications.php` | Internal status, average reviewer score |
| `view-my-application.php` | Internal status, **reviewer notes**, **rejection reason**, reviewer name |
| NSP outbox (`nsp_outbox`) | Every status change incl. Shortlisted/Accepted/Rejected, for linked startups |

### Queued jobs
There is no job queue for applicant email (sends are synchronous). The only queue is `nsp_outbox`; unsent
outcome events there would disclose unreleased decisions. See section 5, step 4.

## 2. What was implemented

Core: `legacy/includes/application-comms.php` (prefix `acg_`), one gate used by every send and display path.

- **P0 containment**
  - `send_status_emails` and `send_email` actions refuse and log; nothing can email an outcome except a released communication.
  - NSP: `nsp_on_application_status_change()` drops outcome statuses unless called from a delivered communication (`$released = true`).
  - Applicant pages pass rows through `acg_applicant_rows()`: a decision shows only after it was delivered (ledger
    `application_status_emails`); otherwise "Under Review" (or the last delivered outcome). Reviewer notes, rejection
    reasons, scores and reviewer identity are never shown to applicants.
  - Reject is relabelled "Not recommended" (View Application, Manage Applications, Startups Shortlisting) with a notice that
    no notification is sent; the reason is labelled internal. Status values are unchanged (`Rejected`), so records and reports keep working.
- **P1 internal workflow**: View Application gets **Skip / Next** (no change to the application) and an "Internal, not
  communicated" badge. Assessment = existing `applications.status` + reviews; applicant-facing status is derived, never stored.
- **P2 approvals and release** (`legacy/application-communications.php`, route + menu entry added)
  - Policy per opportunity (`app_comm_policies`): enabled flag, distinct selection approvers (default 2), independent
    communications approvers (default 1), timezone (default Africa/Kampala), optional release cutoff. **No row = blocked.**
  - Closing instant = end of the deadline day in the scope's timezone; a cutoff can only delay it; rolling/undated calls need a cutoff.
  - "Confirm screening finished": only after close; bound to a fingerprint of deadline + cutoff + timezone, so an extension voids it.
  - Communication = outcome + subject + body + immutable recipient snapshot; `content_hash` binds approvals and release.
    Any edit (content or excluded recipients) creates a new revision and voids approvals and release.
  - Preparer cannot approve; one person fills at most one slot; selection approvals before communications approval;
    returns need a reason; approvals must name the revision the approver saw.
  - Release: explicit, permission `applications.comms_release`, confirmation box, every recipient re-validated (invalid ones
    block release and are named). Nothing auto-sends on deadline or on the last approval.
  - Dispatch: per-recipient atomic claim (`pending -> sending`), gate re-run before each hand-off, per-recipient result.
    Gate failure mid-delivery **revokes the release**. Rows stuck in `sending` are never resent; staff reconcile them
    (after 10 minutes) as sent or not sent. Already-told applicants are skipped (no duplicates across batches).
- **P3 audit and dashboard**: `app_comm_audit` (policy changes incl. lowered approval counts, screening confirm/reopen,
  revisions, approvals, returns, release attempts and denials, each send/failure/block, reconciliation, cancel). No email
  addresses in audit details. CSV export (`applications.comms_audit_export`). Dashboard: closing instant, screening
  progress, outcomes not communicated, awaiting approval, waiting/sent/failed, lock state with reasons; inbox of work per user.

### Permissions (editable in the permissions screen; defaults below)
| Key | Default roles |
|---|---|
| applications.comms_view | Administrator, Programs Lead, MEAL Lead, Program Director, Executive Director |
| applications.comms_policy | Administrator |
| applications.screening_finalize | Administrator, Program Director, Programs Lead |
| applications.comms_prepare | Administrator, Programs Lead |
| applications.selection_approve | Administrator, Program Director, Programs Lead, Executive Director |
| applications.comms_approve | Administrator, Executive Director, Program Director |
| applications.comms_release | Administrator, Executive Director |
| applications.comms_audit_export | Administrator, Executive Director |

Independence rules are enforced per person, so an Administrator holding every permission still cannot approve twice or approve their own draft.

## 3. Files

New: `legacy/includes/application-comms.php`, `legacy/application-communications.php`,
`database/migrations/2026_12_15_application_comms_safeguards.sql`, `docs/ops/2026_12_15_quarantine_nsp_decision_events.sql`,
`tests/application-comms-test.php`, this document.
Changed: `legacy/review-application-process.php`, `legacy/includes/nsp-integration.php`, `legacy/applicant-dashboard.php`,
`legacy/my-applications.php`, `legacy/view-my-application.php`, `legacy/manage-applications.php`, `legacy/view-application.php`,
`legacy/startups-shortlisting.php`, `app/Core/ModuleRegistry.php`.

## 4. Tests

`tests/application-comms-test.php`: 43 pure-logic checks + 64 database checks against a **throwaway** MariaDB 10.4 with a
fake mail transport. **107 passed, 0 failed.**

| ID | Covered by | Result |
|---|---|---|
| T01 T02 T03 | DB: outcomes recorded, nothing sent, applicant sees Under Review; Skip/Next is a plain link | pass (T03 by inspection) |
| T04 T05 T06 T07 | pure + DB | pass |
| T08 T09 T10 T11 T12 | pure + DB | pass |
| T13 T14 T15 T16 | pure + DB (+ page smoke render, see below) | pass |
| T17 | submission/password code untouched (not in diff) | by inspection, not executed |
| T18 | DB: historic ledger row preserved, not re-sent | pass |
| T19 T20 T21 T22 | pure + DB | pass |
| T23 T24 T25 T26 | DB (T24: scope is the opportunity, cohort never used) | pass |
| T27 | legacy `send_status_emails` / `send_email` refuse | by inspection, not executed over HTTP |
| T28 | gate is applied at display and send, independent of entry point | by inspection |

Smoke renders (CLI, throwaway DB, seeded session): Application Communications batch view and inbox render with no PHP
warnings; an Applicant role is refused; applicant dashboard and My Applications show released outcomes only and no
notes/reasons/scores. **Not run:** browser/UAT, `view-my-application.php` render (reads `filter_input`), real SMTP, real NSP,
concurrency with two real web workers, permissions-screen interaction, all HTTP POST flows through the page.

Run: `php tests/application-comms-test.php` (pure) and, with a throwaway DB only,
`ACG_TEST_DB_PORT=<port> php -d extension=mysqli tests/application-comms-test.php`.

## 5. Deployment (requires authorisation; not done)

1. Back up the database (`mysqldump --single-transaction`), and the code.
2. Deploy the branch. Run `database/migrations/2026_12_15_application_comms_safeguards.sql` (additive, idempotent; the code
   also self-creates the tables). Rollback: redeploy the previous commit; the new tables can stay (unused) or be dropped.
3. `application_status_emails` gets a `verified` column automatically. If the table did not exist yet, existing outcomes are
   recorded as unverified (hidden, never auto-sent) and listed on Application Communications for a release officer to confirm.
4. With authorisation, run `docs/ops/2026_12_15_quarantine_nsp_decision_events.sql`: preview query first, then the UPDATE.
   It marks unsent NSP outcome events dead; it deletes nothing.
5. Per opportunity whose outcomes must go out: Administrator sets the policy; after the deadline an authorised person confirms
   screening; Programs prepares the communication; approvers approve; a release officer releases.
6. Staff guide: status buttons are internal recommendations; applicants see outcomes only after release. Use
   Application Communications (sidebar) to prepare, approve and release; follow the lock reasons shown there.

## 6. Follow-up: recommendations implemented (2026-12-15, second pass)
- **Waiting list + bell**: approval, release and returned drafts appear in the dashboard "Waiting for your response"
  (`waiting-for-me.php`, `acg_waiting_for()`), and holders of the next step get a bell notification (`notify_user`,
  type `app_comm_batch`, linked in `notification-links.php`): selection approvers on submit, communications approvers when
  selection is complete, release officers when fully approved, the preparer on return and after release.
- **Safe ledger creation**: `application_status_emails` gains `verified`. Existing rows stay verified. A ledger created from
  scratch records existing outcomes as `verified = 0`: hidden from applicants and never offered for sending until a release
  officer marks them "They were told" or "They were not told" on Application Communications (audited). This removes the
  deployment risk noted in section 5, step 3.
- **Independent release**: per-opportunity policy option (default on). The release officer cannot be the preparer or an approver
  of the current revision. Switching it off is recorded in the audit trail.
- **Named people per opportunity**: optional lists of selection approvers, communications approvers and release officers
  (`app_comm_scope_members`). Empty list = anyone with the permission; names = only them (they still need the permission).
- **General messages**: an approved channel for non-decision messages (e.g. requests for information) to chosen applicants.
  No deadline or screening condition, no selection step, but independent communications approval and explicit release are
  still required. It never changes what applicants see, the ledger or NSP. The free-form email action stays disabled.
- **Permissions in one place**: `ACG_PERMS` in `application-comms.php` (page, inbox, notifications use the same keys).

Tests after this pass: **142 passed, 0 failed** (56 pure + 86 database). Added checks: independence, named people (T25 for
approvers and releasers), general messages, unverified ledger rows, notifications, waiting list, bell link.

## 7. Owner decisions (2026-12-15) and push alerts
- **Who assigns people**: new permission `applications.comms_assign` (default Administrator, Programs Lead, Program Director) on a
  separate "Assigned people" card. Only users holding the matching permission can be assigned. Saved via `acg_save_members()`
  and audited as `members_assigned`. The rest of the policy (approval counts, cutoff, timezone) stays Administrator-only.
- **Decision statuses**: Shortlisted, Waitlisted, Accepted, Rejected (and NSP "Selected"). Under Review is not a decision.
- **When applicants see an outcome**: only after the whole process (screening confirmed, approvals, release) and once their
  email is delivered.
- **SMS**: not implemented (left as is).
- **Push alerts to staff** (`includes/web-push.php`, `push-api.php`, `public/push-sw.js`, `public/js/push.js`): staff turn them
  on per device with the button at the top of Application Communications. Every bell notification of this workflow (assignment,
  approval needed, returned, ready to release, released) also goes as a standard Web Push (VAPID, ES256, no library). The
  push carries no text; the service worker fetches it with the staff member's own session (`push-api?action=pending`), so
  no applicant or decision details pass through Google/Mozilla/Apple push services. Expired subscriptions (404/410) are
  removed. The VAPID key is generated once and stored in `push_vapid`. Needs HTTPS. Applicants and reviewers cannot subscribe.

Tests: **156 passed, 0 failed** (60 pure + 96 database), including VAPID signature verification and push delivery/expiry.

## 8. Still open
- Approval counts and role defaults in `ACG_PERMS` (current: 2 selection approvals, 1 communications approval).
- If staff change an outcome after a different one was delivered, the applicant keeps seeing the delivered one until a new
  communication is released.
- `sendEmail()` has no idempotency key; a provider-accepted message cannot be recalled. Timeouts are reconciled manually.
- Push has not been tried on a real browser/push service yet (needs the HTTPS site).
