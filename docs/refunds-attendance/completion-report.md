# Completion report

Status on 1 January 2027: **built and tested on a throwaway database; not deployed, not accepted.** It has not run against the real database, a real mail server or a real AI service.

## Evidence

| Check | Result |
|---|---|
| `tests/refunds-attendance-test.php` | 241 checks pass |
| Existing suites: planning and performance, greetings, enquiries, file watch, application communications | All pass |
| Forms used over HTTP in a running copy, signed in as each role: refund with uploads to payment, purchase to request for quotation, attendance import to advisory | All pass |
| Migrations run twice, compared with the tables the pages make, then rolled back | Identical; rows kept |
| 20,000 punches for 100 staff | Read, checked and saved in about 4 seconds; a month for everybody in under 1 second |

The HTTP scripts are not in the repository. Concept notes were signed through the program functions, not by clicking through the form.

## Backlog

| Item | State | Where |
|---|---|---|
| FIN-01 Refunds | Built, tested | `staff-refunds.php`, `includes/staff-refunds.php` |
| FIN-02 AI receipts | Built, tested with a pretend service, switched off | `cron/receipt-reader.php` |
| FIN-03 Approval and payment | Built, tested | `includes/finance-approvals.php` |
| FIN-04 Purchases and concept notes | Built, tested to request for quotation; awards, deliveries and budget charges have the same guard, which was tested as a function | `manage_*.php`, `includes/activity-requests.php` |
| FIN-05 Internal Discussion | Built, tested | `includes/finance-discussion.php` |
| HR-01 Import | Built, tested with a real NGTeco Timecard Report | `includes/staff-attendance.php` |
| HR-02 Calculation | Built, tested; the rules are proposals | same |
| HR-03 Advisories | Built, tested; email delivery not tested | same |
| OPS-01 Dashboards, exports, notifications | Built, tested | `finance-approvals.php`, `includes/dashboard-roles.php` |
| QA-01 | Tests and guides done; acceptance open | `tests/`, `docs/` |

## Acceptance checklist (brief, section 10)

Met in testing: everything except the points below.

- **NGTeco sample exports**: met for the Timecard Report. The June 2026 file (14 people) gives all 264 clock times and no problem rows, and a second import adds nothing. Hours agree with the clock's own totals within about 3 minutes a person a month, except for four people whose long days the clock had split (see below). Matching the 14 numbers to staff is open.
- **Existing modules pass regression testing**: partly. The five suites pass and the changed pages open, but the test database has simplified versions of some older tables.
- **Performance and migrations on representative data**: partly. Tested with generated data, not a copy of the real database.
- **Finance, HR and ED confirm acceptance**: open.

## Assumptions made, to confirm

1. No departmental review for refunds. Purchases keep the Procurement review and concept notes their reviewer.
2. Head of Finance is the role "Finance". Both Finance and the Accountant may record payments, but not for a refund they recommended themselves (a setting, on by default).
3. Receipts must match exactly. Other currencies are not converted.
4. Partial payments are allowed.
5. Administrators choose who does what, but cannot decide on or read refunds.
6. Internal messages cannot be edited.
7. Attendance: target 80%, Monday to Friday 08:00 to 17:00, 60 minutes break, 15 minutes grace, 8 worked hours for a full day (confirmed by the ED, 1 January 2027; the lunch break is not included, up to 15 minutes less still counts and more is shown as extra hours), leave and fieldwork left out of the percentage, week from Monday, Kampala time.
8. Everybody on the staff list is scheduled, including people who do not use the clock. They stay "Provisional" and get no message, until HR gives them a schedule marked "These people do not clock in".

## Decisions needed

1. AI provider and permission to send receipts to it.
2. Who each of the 14 device numbers belongs to (Staff Attendance > Device numbers).
3. The formal attendance policy, and who is exempt from clocking in.
4. Who authorises the Executive Director's own requests. Decided: the Assistant Executive enters them and never authorises. The Executive Director authorises them after Finance has agreed. Requests the Executive Director types in personally still go to the person named in the settings.
5. How long receipts, clock records and discussions are kept. Nothing is deleted automatically now.
6. Whether refunds must also go to QuickBooks.

## What the June 2026 clock file shows

- When a day is longer than about ten hours, the clock splits it into "Missing OUT" and "Missing IN" and counts no hours. The import joins the two again.
- Of 162 days with a clock record, 67 have no usable clock out: 61 with only a clock in, and 6 with two clock ins. They stay "To be checked"; the system does not guess.
- Days without any clock record are not in the import. They show as "No punches" until HR settles them.

## Known limits

- A voucher that names no order, purchase request or concept note is not tied to an authorisation. The approver sees a warning, and may still approve, because rent or salaries have no order.
- Paid refunds with a budget line count in Budget vs Actual on the payment date. Refunds with only a cost centre do not. Refunds are not sent to QuickBooks.
- If the Google Drive backup is on, it also copies receipts.
- Terms of reference written for the first time after authorisation do not ask for a new one; changed ones do.
- Attendance uses the contract dates on the employee profile. Punches after a contract end date are flagged for HR.
