# Refunds, finance approvals and staff attendance: release notes and configuration

Branch `staff-refunds-attendance`, 1 January 2027. Not deployed.

## What is new

- **Staff Refunds** (`/staff-refunds`): staff claim back money with itemised expenses and receipts. Accountant, then Head of Finance, then Executive Director, then payment with proof.
- **Finance Approvals** (`/finance-approvals`): what waits for each person, all refunds, purchases and concept notes in one list with filters and exports, receipt problems, settings.
- **Purchases**: a new request goes from Procurement to the Accountant, the Head of Finance and the Executive Director. Requests for quotation, awards, orders, deliveries, budget charges and vouchers are blocked until it is authorised.
- **Concept notes**: the Verifier must be an Accountant, the Approver the Head of Finance and the Authoriser the Executive Director. An Administrator cannot sign for them.
- **Internal Discussion** on all three, only for Finance and the Executive Director.
- **Staff Attendance** (`/staff-attendance`): clock file import with automatic columns for NGTeco files, removal of an uploaded file (new columns `removed_by`, `removed_at`, `removed_reason` on `att_imports`, added by the page on first use), corrections, weekly and monthly reports, advisories below the target.
- Repair: the concept note tables made by the October migration did not accept the "Verification" step, so a note could not get past its first review on such a database. The step is now added automatically.

## What changes for work already in progress

| Existing record | What happens |
|---|---|
| Purchase created before installation | Keeps the earlier process and is labelled "Earlier process", never "authorised" |
| Earlier purchase returned and sent again | Follows the new steps |
| Concept note already sent | Finishes with the people chosen on it |
| Concept note returned and sent again | Follows the new steps |

## Installing

1. Back up the database and the files.
2. Optional, to make the tables first: run `database/migrations/2027_01_01_finance_approvals.sql`, then `_staff_refunds.sql`, `_staff_attendance.sql` and `_concept_note_verifier_step.sql`. Otherwise the pages make the same tables on first use.
3. Copy the files. Then run the file watch with `--accept`, as after every deploy.
4. PHP must accept uploads of at least 10 MB (`upload_max_filesize`) and about 60 MB in one form (`post_max_size`).
5. `legacy/uploads/finance` must be writable. Files there are only served by `/finance-file`, which checks permissions.
6. Optional, only when AI reading is switched on, every 5 minutes: `php legacy/cron/receipt-reader.php`.

The moment of installation is saved as `gate_from` in `fin_settings`. Purchases made after it need authorisation.

## Setting it up

1. Finance Approvals > Settings (Administrator): check who is Accountant, Head of Finance and payment officer. Keep at least two payment officers, because whoever recommends a refund cannot pay it. When nobody is chosen, the roles Accountant and Finance are used. The Executive Director comes from the role.
2. Choose the Assistant Executive, who enters refunds and purchases in the Executive Director's name. The Executive Director authorises these after Finance has agreed. Optional: a different person who authorises requests the Executive Director types in personally; until one is chosen, those cannot be sent.
3. Leave AI reading off until a provider is approved.
4. Staff Attendance > Settings (HR): check the target, hours, break, leave rule and schedules, then confirm them. Reports cannot be verified before that.
5. Role Permissions: `attendance.import` (Administrator, HR, IT Officer), `attendance.manage` (Administrator, HR), `attendance.view_all` (also Executive Director), `finance.approval_settings` (Administrator).

## Going back

Put the earlier files back, make a backup, then run `database/rollback/2027_01_01_refunds_attendance_rollback.sql`. It deletes no records: the new tables get the prefix `rb_20270101_` and can be renamed back.
