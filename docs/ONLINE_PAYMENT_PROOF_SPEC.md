# Online Payment Screenshots + Expense Bills, with Admin Approval (Spec)

**Status:** LOCKED 2026-12-20 (owner: D1–D6, expense bills, E1 yes, E2 yes, keep every picture 1 week).

**Closing slip + handovers approvals — BUILT + TESTED 2026-12-22, uncommitted, no mock.** `views/closing_print_partial.php` prints, under the amounts table, one table for the cashier's shift date: Online payments and Counter expenses × Approved / Waiting / Rejected / No picture (count · Rs). Read live at print time (heading shows the print time), so a reprint can differ from the signed copy. Payments: approved = current approval; waiting = picture, no approval; rejected = rejected picture not replaced; no picture = none. Expenses (tally's rows: CASH_COUNTER, not voided): APPROVED / REJECTED by status; PENDING with rejected bill counts as rejected (footnote); PENDING with bill or "No bill" = waiting. Footnote in bold when a payment was approved at a different amount. No SQL. Rules in one function, `proof_closing_approvals()` (config/online_proofs.php). Same numbers on admin_handovers.php: pills (Online / Expenses: "3/4 approved · 1 waiting") on each pending handover and on a line under each history row (not a column: the panel is too narrow on a laptop); pills wrap; green = all approved, amber = waiting, red = rejected / no picture / approved at a different amount; Rs in the tooltip. Tested on MariaDB 11.8 (schema.sql + all migrations): 13 rule checks pass (each bucket, undone approval = waiting, replaced picture = waiting, different amount, voided / cash / other cashier / other day excluded, expense rows = tally's); slip and handovers page render with no PHP warnings; green / amber / red / none all seen; proof tables missing → nothing shown, no error; slip still prints on one A5 page. Fix 2026-12-22 after the live check: online payments taken before screenshots went live (proof_images creation time, `proof_live_since()`) are left out instead of showing as "no picture", unless they were later given a picture or an approval (then counted as usual; 17 checks pass); the slip skips a row with nothing in it.

**Step 1 LIVE 2026-12-20** (commit 183568e: Consultation + Procedure + Expenses). Mock approved.

**Step 3 BUILT 2026-12-20, uncommitted** (Dental, IPD advance, IPD bill). No SQL needed.
- dental_account.php: Online → screenshot box on the account (`?proof=ID`), receipt pops in a new tab; cash unchanged.
- ipd_admission.php: box after an advance is taken (looked up by receipt on this stay). REFUND rows (advance handed back) never need one.
- ipd_discharge.php: box once settled. Amount to approve = money taken at discharge = `paid_amount − advance_applied` (same netting as the cash tally); a bill fully covered by advances needs no screenshot.
- Tested on MariaDB 11.8: 23 checks pass; step 2's 23 re-run and pass.

**Step 2 LIVE 2026-12-20** (commit 86814ca: ER + Short stay). No SQL needed (the ENUM already holds er_bill and admission_bill).
- er_bill.php: Online → screenshot page (`?proof=ID`), print pops in a new tab; cash unchanged.
- admission_discharge.php: screenshot box under the alerts whenever money was taken Online — full payment, part payment (bill stays 'finalized' waiting for the write-off) and left-before-treatment with money collected. Amount to approve = money taken (`paid_amount`), not the bill total.
- Tested on MariaDB 11.8: 23 checks pass (rows, cash/waived/voided/draft excluded, part payment counted, upload/approve rules, missing list, box rendering).

**Step 1 detail:**
- New: `sql/add_proof_images.sql` (owner runs on live; tested twice on MariaDB 11.8, safe to re-run), `config/online_proofs.php`, `partials/proof_box.php`, `partials/proof_banner.php`, `assets/js/proof-upload.js`, `online_approvals.php`, `my_uploads.php`, `proof_upload.php`, `proof_image.php`, `cron/proof_sweep.php` (owner registers hourly in hPanel).
- Changed: patients.php + checkout.php (box after an Online payment), procedure_bill.php (Online → screenshot page, print pops in a new tab; cash unchanged), expenses.php (bill photo / No bill on the form, chips on rows), approve_expense.php (bill on the emailed link), shift_closing.php (missing warning), dashboard.php + receptionist.php (banners), partials/sidebar.php (Approvals, My uploads), assets/app.css.
- Tested on MariaDB 11.8 in Docker: 46 rule checks pass; pages render with no PHP warnings; upload, picture access (uploader / other staff / approver / email token / signed out), approve, undo, reject, expense approve/reject, expense post with photo / bad photo / No bill, cron sweep + reminder all checked.
- NOT tested: the browser side (camera/gallery, shrinking to ~100 KB) on a real phone or desk PC; the patients.php / checkout.php / procedure_bill.php screens on screen; a real reminder email.
**Source of the idea:** pharmacy spec 7 "Online sales" + "Online approve" (built 29 Nov / 7 Dec 2026, live).
**Stack:** plain PHP 8 + MySQL on Hostinger, as the rest of HIMS. No library, no new service.

---

## 1. Problem

1. **Online payments.** Every HIMS money form offers Cash or Online / Card (`config/payment_methods.php`). Online saves `payment_method = 'card'` with no picture and no check. Day closing (`day_cash_tally()`) counts only cash, so marking a payment Online takes it out of the cash count: a receptionist who keeps the cash is short nowhere.
2. **Expenses.** Staff post counter expenses; a manager/admin approves them (`config/expense_approval.php`, emailed 60-min link `approve_expense.php`). The approver sees amount, category and "paid to" as typed, never the shop's bill.

## 2. How the pharmacy does it (the principle we copy)

| Pharmacy rule | HIMS |
|---|---|
| One screenshot per online bill, right after saving (Camera / Gallery) or later that day | Same, per online payment, and per expense |
| Browser shrinks to ~100 KB; server takes only a real JPEG/PNG/WebP ≤ 300 KB | Same |
| Stored in the database (MEDIUMBLOB), never a public file | Same |
| Only the person who took it adds it; a saved picture cannot be replaced | Same |
| Admin approves one at a time: "I saw this money"; amount pre-filled; different amount in red | Same for payments. Expenses use their existing Approve/Reject |
| Reject with a note → red notice → upload again, even after closing | Same |
| SHA-256 fingerprint; same picture on two bills = warning | Same, across payments and expenses |
| Approval moves no money, edits no bill | Same |
| Pictures deleted at the day match | **Different (D3):** every picture deleted 7 days after upload |

**Not copied:** OCR (pharmacy never had it). A screenshot can be faked in seconds; the control is the admin checking the bank app.

## 3. What gets a picture

### 3.1 Online payments (D1: all 7, money in only)
| Stream | Table | Build step (D6) |
|---|---|---|
| OPD consultation | `bills` | **1** |
| Procedure | `procedure_bills` | **1** |
| ER | `er_bills` | **2** |
| Short stay | `admission_bills` | **2** |
| Dental payment | `dental_procedure_payments` | 3 |
| IPD advance | `ipd_advances` | 3 |
| IPD final bill | `ipd_bills` | 3 |

Not included: advance returns, refunds (money out).

### 3.2 Expense bills
Every counter expense (`expenses`), cash or not, built in **step 1** with consultation and procedure (the approval flow already exists, so it is the smallest piece).

## 4. User flow

### 4.1 Receptionist / staff
1. **Online payment:** saves as today; the saved/receipt screen shows **Camera** and **Gallery**. Or adds it later from **My uploads** (own Online payments + expenses: has picture / missing / rejected).
2. **Expense:** the Post expense form has the picture box on the form itself (the bill exists before posting), and it can be added later from My uploads while the expense is still pending.
3. A rejected picture shows a **red notice** on the dashboard and My uploads, with the note, until a new one is uploaded.
4. **Day closing (D2: warn):** lists Online payments and expenses still missing a picture; closing still goes ahead.

### 4.2 Admin / Manager: Approvals page (side by side)
New page `online_approvals.php`, one business day at a time (default today), two tabs: **Online payments** | **Expense bills**. Filter by stream and staff member.

```
┌──────────────┬──────────────────────────────────────────────┐
│              │ PROC-0412 · 14:32 · Rs 4,500 · by Atif        │
│   picture    │ Patient: AHMED KHAN (MRN 2612-031)            │
│  (click to   │                                              │
│   enlarge)   │ Amount received [ 4,500 ]  [I saw this money] │
│              │ Reject picture…                               │
└──────────────┴──────────────────────────────────────────────┘
```

- Tags: **Approved** / **No picture** / **No bill** (expense, E1) / **Rejected, waiting** / **Same picture as PROC-0398** (red) / **Deleted in 2 days** (amber, not approved after 5 days).
- **Payments:** Approve (amount pre-filled, different amount saved and shown in red), Reject picture (note), Undo approval. Approving without a picture is allowed (money found in the bank app anyway).
- **Expenses:** the same row layout, buttons are the **existing** expense Approve / Reject (`decide_expense()`), no second approval. Reject picture (wrong bill, expense stays pending) is separate from Reject expense.
- The existing Expenses page pending rows and the emailed approval page also show the bill picture (E2).
- Top line: "18 of 23 approved · Rs 61,200 of Rs 74,700".

### 4.3 Who approves (D4)
ADMIN and MANAGER, new permission `ONLINE_PAYMENT_APPROVE` (expenses keep `FINANCIAL_APPROVE_EXPENSES`). **No self-approval:** nobody approves a payment they took themselves, same rule as expenses today (`decide_expense()`). Admin's own expenses still auto-approve as today.

## 5. Keeping and deleting pictures (D3, owner 2026-12-20)

**Every picture is kept 7 days from upload, then deleted, approved or not** (payments and expenses, rejected pictures too).

- An hourly cron (`cron/proof_sweep.php`, registered in hPanel like `sheet_retry.php`) deletes due pictures and writes one audit line per run (how many, which rows).
- The fingerprint, uploader, time and approval record stay forever; only the image bytes go. Rows then show "Picture deleted".
- A row not approved within 7 days can still be approved afterwards from the bank app, without a picture.
- A dispute after 7 days has no picture (accepted by owner).

## 6. Reminders to approve (D3)

1. **Dashboard banner** for ADMIN/MANAGER: "9 online payments and 3 expense bills waiting · 2 deleted within 2 days". Link to the Approvals page.
2. **Daily email at 10:00 PKT** to admins and managers (existing mailer, same recipients as expense emails) when anything is waiting: count per stream, oldest date, and those deleted within 2 days. Sent by the same hourly cron once a day. No email when nothing is waiting.
3. From day 5 the row is tagged **Deleted in 2 days** on the page and listed first in the email.

## 7. Rules (server side, not just UI)

1. Payment picture: only on a non-cash, non-voided row, uploaded by the person who saved the payment.
2. Expense picture: only by the poster, while the expense is PENDING (admin: at posting).
3. One current picture per row; a new one only after a rejection.
4. Uploads allowed until the uploader closes that business day; after a rejection, also after closing (until 7 days).
5. Server re-checks with `getimagesizefromstring()`: JPEG/PNG/WebP, 1 byte to 300 KB.
6. Approve/reject/undo: permission check + no self-approval, in `config/online_proofs.php`.
7. Pictures served only by `proof_image.php` after login + permission (uploader or approver), or the expense magic-link token (E2). Never a file URL.
8. **Nothing here moves money or edits a bill.** Day closing, P&L, handovers unchanged.

## 8. Data (`sql/add_proof_images.sql`, owner runs it on live)

```sql
CREATE TABLE proof_images (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  source_type   ENUM('bill','procedure_bill','er_bill','admission_bill',
                     'dental_payment','ipd_advance','ipd_bill','expense') NOT NULL,
  source_id     BIGINT UNSIGNED NOT NULL,
  mime          VARCHAR(20) NOT NULL,
  bytes         MEDIUMBLOB NULL,             -- NULL once deleted
  size_bytes    INT UNSIGNED NOT NULL,
  sha256        CHAR(64) NOT NULL,           -- kept after delete
  added_by      INT NOT NULL,
  added_at      DATETIME NOT NULL,
  rejected_by   INT NULL, rejected_at DATETIME NULL, reject_note VARCHAR(255) NULL,
  delete_after  DATETIME NOT NULL,           -- added_at + 7 days
  deleted_at    DATETIME NULL,
  KEY (source_type, source_id), KEY (sha256), KEY (delete_after, deleted_at)
);

CREATE TABLE online_payment_approvals (      -- payments only; expenses use expenses.approval_status
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  source_type   ENUM('bill','procedure_bill','er_bill','admission_bill',
                     'dental_payment','ipd_advance','ipd_bill') NOT NULL,
  source_id     BIGINT UNSIGNED NOT NULL,
  amount        DECIMAL(12,2) NOT NULL,      -- what the approver saw in the bank app
  approved_by   INT NOT NULL, approved_at DATETIME NOT NULL,
  undone_by     INT NULL, undone_at DATETIME NULL, undo_why ENUM('undo','rejected') NULL,
  KEY (source_type, source_id)
);
```
Plus: seed permission `ONLINE_PAYMENT_APPROVE`, granted to ADMIN and MANAGER.

Size: the table holds at most 1 week of pictures (~100 KB each), well under 100 MB.

## 9. Code
- `config/online_proofs.php`: the only code that reads/writes both tables (add, reject, approve, undo, list for a day, missing for a user, fingerprint check, sweep).
- Pages: `online_approvals.php`, `my_uploads.php`, `proof_image.php`, `proof_upload.php` (POST, CSRF).
- `assets/proof-upload.js`: canvas shrink to ~100 KB, Camera/Gallery buttons; one include on each saved screen and the expense form.
- `cron/proof_sweep.php`: hourly delete + 10:00 reminder email. Owner registers it in hPanel.
- Changes to existing files are limited to: the upload box on saved screens, the expense form and pending rows, the emailed approval page, dashboard banner, shift_closing warning. Payment and expense logic untouched.

## 10. Rollout
0. ~~Owner answers E1, E2~~ done 2026-12-20.
1. **HTML mock** `mock_online_approvals.html`: Approvals page (both tabs), upload box after a payment, expense form with picture, My uploads, closing warning, dashboard banner. Owner approves before any UI is built.
2. SQL file → owner runs on live; owner registers the cron in hPanel.
3. Step 1: Consultation + Procedure + Expenses. Step 2: ER + Short stay. Step 3: Dental, IPD advance, IPD bill.

### Decided
| # | Decision | Owner 2026-12-20 |
|---|---|---|
| E1 | Expense with no bill (rickshaw fare, tip) | **Allowed**, tagged "No bill" for the approver, warned at closing |
| E2 | Bill picture on the emailed approval link | **Yes**, authorised by the same 60-min token |

## 10a. Uploading from a phone (owner 2026-12-20)
The reception desktop has no camera. Staff upload from a phone instead: open the **HMIS Android app** (`hims-android`, WebView of hims.babymedics.com), sign in, go to **My uploads**, tap Camera or Gallery on the row. No separate native app and no new API: My uploads already lists the staff member's own Online payments with patient, MRN and amount. The desktop upload stays as it is.

Menu: on a phone (narrow screen or forced Mobile view) **My uploads** is pinned at the top of the drawer and its usual Workspace copy is hidden, so it shows once. Same visibility as before (RECEPTION_CLOSE_DAY, not admin). The desktop menu is unchanged.

App change (v1.1, versionCode 2):
- **Camera** button (`capture="environment"`) opens the phone camera directly; the photo goes to the app's cache through a FileProvider and back to the page. The page's existing shrink to ~100 KB still runs.
- **Gallery** and every other file input open a chooser with **Camera** offered next to Files/Gallery.
- No CAMERA permission is declared, so Android lets the camera app take the photo without a runtime prompt.
- Camera files older than an hour are deleted from the cache each time the app starts.
- Debug-signed with the same local key as v1.0. A phone with a copy built elsewhere must uninstall it first.

## 11. Accepted risks
- A cash payment marked Online with a borrowed screenshot is caught only if the approver checks the bank app.
- Two different photos of the same receipt are not detected (fingerprint catches only the identical file).
- Every picture is gone 7 days after upload (section 5).
