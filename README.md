# ADYPU ERP – Salary / Payroll Module

**▶ Live demo (sample data, 48 fictional staff): https://adypuadmission.github.io/salary/** — Dashboard, Attendance Desk, Review window (live recalculation), slips, bank payment, reports and certificates. Saving is simulated in the demo; on the ERP server everything runs for real. The demo is a static copy in `docs/`, rebuilt from the real module.

Automatic salary calculation, validation, approvals, Excel files, salary slips, bank payment file, salary certificates and an analytics dashboard. It plugs straight into **adypu-erp.com**.

It is built on the ERP's own stack: plain **PHP 8**, **MySQL**, **AdminLTE 3 / Bootstrap 4**, **jQuery**, **DataTables** and **Chart.js**, using the ERP's own `plugins/` and `dist/` files. Pages open inside the ERP's `iframebody` frame, like every other submenu.

No Composer and no external services are needed. Excel reading and writing is built in and needs only PHP's standard `zip` and `SimpleXML` extensions.

---

## 1. What HR and Accounts actually do

| Who | Once | Every month |
|---|---|---|
| **HR** | Set 4 rules (Rules page). Upload the **Employee Master + Salary Structure** Excel (pre-filled template). | Attendance Desk: **Sync from ERP** → fix only exceptions → **Apply & review salary** → the **Review window** opens → check, edit if needed, **confirm** (final sheet generated) → **HR Verify** |
| **Accounts** | Set PF / PT / TDS / bank rules | **Approve** → **Lock** → download **bank file** → upload in net-banking → record UTRs (file upload or batch reference) |
| **Employee** | – | Sees own slips (only after lock), downloads **salary certificate** |

Everything else is automatic: per-day pay, LOP deduction, PF, Maharashtra PT (including ₹300 in February), income-tax TDS (new and old regime, rebate, surcharge, cess), net pay, amount in words, school-wise, department-wise and university Excel files, PF ECR working, the PT/TDS statement, slips, the bank file and certificates.

**Verified against the real ADYPU salary sheet** (October 2026 `.xlsm`): the sheet was uploaded as-is, calculated, exported, and recalculated independently in LibreOffice. All 23 calculated columns (M…AF) match for every employee, including a mid-month joiner and a biometric-exempt officer, and the sheet total matches to the rupee. A real October salary slip also reproduces exactly (gross, TDS, PT, PF and net).

## 1e. Review window – check once before the final salary sheet (new)

Nothing becomes final without a human looking at it once. **Apply & review salary** (Attendance Desk) or **Review & generate final sheet** (Process Payroll) opens a full-screen pop-up:

1. **Review (dry run, nothing saved).** Readiness score, staff, gross, deductions, net payout vs last month, cost to university, money on hold. Pre-flight checks: ERP sync, attendance re-applied, open exceptions, pending staff requests, missing structure / attendance / bank / PAN, zero or negative pay, duplicate bank accounts, variance, joiners, rule changes since last month. Net by school, people & structure changes, one-time items, and the **biggest changes with the reason in plain words** ("LOP 0 → 2 days · Arrears ₹5,000 added · TDS ₹50,009 → ₹49,223").
2. **Edit.** "All staff" grid with filters (errors, warnings, big change, LOP, arrears/recoveries, joiners, on hold, edited). Editable: LOP days, arrears, other earnings, TDS (blank = auto), salary advance, other deductions, **hold payment**. Net pay recalculates instantly with the real engine. "My changes" shows every edit before → after, with a reason and undo.
3. **Confirm.** Four tick-boxes (attendance & leaves · one-time items · joiners/exits/structure · rules) plus an optional note. Confirming saves the edits (each one audited before → after with the reason), generates the final salary sheet and stamps a **data fingerprint**.
4. **Generated.** Download the final salary sheet, preview slips, send to HR verification, go to payment processing.

**Drift guard.** The fingerprint seals every input (staff, structure, attendance, rules). If anything changes after confirmation, Process Payroll shows a warning and **HR Verify is blocked** until the review is confirmed again. Every confirmation is a numbered version in the audit trail.

**Salary hold.** A held salary is calculated and gets a slip, but stays out of the bank file. Accounts releases it later on the Bank Payment page with a reason; it then goes into the next bank file. The month closes even if holds remain.

**Pre-payment check.** Before the bank file downloads, a pop-up proves: approved register = bank file + already paid + held (to the rupee); payroll locked after HR verify and Accounts approval; register matches the reviewed & confirmed sheet; no account appears twice; debit account set. The download needs a tick and is recorded in the audit trail. Re-downloads contain only salaries not yet paid.

## Secure test server (Render, one click) – then attach to the ERP

The repo contains a hardened Docker setup (`Dockerfile`, `deploy/`, `render.yaml`) for a live test server with demo data.

**Start it:** Render → **New → Blueprint** → pick `adypuadmission/salary` → **Apply**. Render builds the image and generates three secrets itself (`PAYROLL_DEMO_PASSWORD`, `PAYROLL_SSO_SECRET`, `PAYROLL_API_KEY`) – they never appear in GitHub. Sign in at `https://<service>.onrender.com/` with SE1808 (admin), HR01 (HR) or ACC01 (Accounts); the password is the value of `PAYROLL_DEMO_PASSWORD` under the service's **Environment** tab.

**Free-plan limits:** the server sleeps after 15 idle minutes (first visit then takes ~1 minute) and the demo database is re-created on every restart or redeploy. Use it only for sample data. For long-running tests add a Render disk (paid) or point `PAYROLL_DB_*` at a MySQL database.

**Security in place**
| Layer | What it does |
|---|---|
| Secrets | SSO secret, API key and demo password come from environment variables generated by the host; the server refuses to create demo logins without a password |
| Sign-in | CSRF on every form, bcrypt passwords (min. 10 characters, letters + numbers), lock-out after 5 failed attempts per user or 20 per IP for 15 minutes, failed and successful logins audited with IP |
| Session | Own cookie `PRSESSID`: HttpOnly, SameSite=Lax, Secure over HTTPS, strict mode, new session ID at login, auto sign-out after 30 idle minutes |
| Headers | Content-Security-Policy, HSTS (HTTPS), X-Content-Type-Options, Referrer-Policy, Permissions-Policy, framing allowed only for the same site and `https://adypu-erp.com` |
| Server | `inc/`, `data/`, `tools/`, config, database and dot-files return 403; no directory listings; PHP/Apache versions hidden; errors logged, never shown; uploads capped at 16 MB |
| Access | Roles (admin, HR, Accounts, employee) checked on every page; maker-checker approvals; review fingerprint and drift guard; full audit trail |

**Moving to the ERP later:** copy `administrator/payroll` into the ERP's `/administrator/` folder, set `PAYROLL_DB_DRIVER=mysql` + `PAYROLL_DB_*` (or edit `config.php`), keep `PAYROLL_STANDALONE` unset so the ERP's own login session is used, set `allow_local_login => false`, and do not run `tools/seed_demo.php` there. Section 3 has the menu link and session-key steps.

## 1a. Same formulas as the ADYPU salary sheet

HR enters only the **monthly Gross (L)** once, and **Present days (K)** each month. Everything else follows the sheet's own formulas:

| Col | Heading | Formula |
|---|---|---|
| M | Salary Payable | `=ROUND(L*K/J,0)` |
| N | Basic | `=ROUND(M*50/100,0)` |
| O | Spcl All. | `=M-N-P-Q-R-S-T` (balancing) |
| P | HRA | `=ROUND(50%*N,0)` |
| Q / R / T | Hostel / Child Edu / Mobile | `=ROUND(600*K/J,0)` / `=ROUND(200*K/J,0)` / `=ROUND(1000*K/J,0)` |
| S | LTA | `=ROUND(N*1/12,0)` |
| U / W | Salary / Gross | `=SUM(N:T)` / `=U+V` |
| X | TDS | Accounts' figure if typed, else FY projection (below) |
| Y | P.Tax | `=IF(B="F",IF(W<=25000,0,200),IF(W<=7500,0,IF(W<=10000,175,200)))` (₹300 in February, can be switched off) |
| Z | P. Fund | `=MIN(ROUND(N*12%,0),3000)` |
| AE / AF | Total Deduction / Net | `=SUM(X:AD)` / `=ROUND(W-AE,0)` |

All percentages and fixed amounts are editable on the Rules page. The older "each component entered separately" method is still available there.

**TDS when not typed by Accounts:** tax on (salary actually paid this FY + this month + gross × remaining months, counted from the date of joining) minus TDS already deducted, divided by the months left. This gives 49,010 and 30,290 for steady staff, and nil for a mid-year joiner under the ₹12 L rebate, exactly as in the sheet.

**Upload the sheet itself:** *Upload Excel → Fastest: upload your existing ADYPU salary sheet* accepts the monthly `.xlsm`/`.xlsx` (Teaching / Non-Teaching sheets). In one step it reads Emp Code, M/F, name, DOJ, IFSC, A/c, designation, school, total and present days, gross, arrears, TDS, salary advance, short deduction, ACCS and other deductions. Macros are never run; only cell values are read.

**Export with live formulas:** *Excel Reports → ADYPU Salary Sheet (with formulas)* rebuilds the same A–AG layout, one sheet each for Teaching and Non-Teaching, with the formula in every calculated cell, a TOTAL row, the sign-off block (Deputy Registrar, Chief Accounts Officer, Head HR, Registrar, Vice-Chancellor; edit in `config.php`) and a *Formula Guide* sheet. It prints landscape on A4. If anyone edits Gross, Present days, TDS or a deduction in Excel, the row recalculates.

## 1d. Attendance Desk – fully automatic from the ERP, HR handles only exceptions

**Monthly routine (about 10 minutes):** open *Attendance Desk* → **Sync from ERP** → fix only what is listed under *Need attention* → **Apply & calculate salary**.

| Comes automatically | From |
|---|---|
| Biometric punches (all staff) | ERP → Monthly Attendance & Leaves export (fetched by the browser) |
| Approved leaves CL / ML / OD / Comp-off (and EL, LWP… if used) | ERP leave table, read directly (`config.php → erp_leave_sql`). Until that is set: import the ERP leave list / register (.xlsx or ERP .xls); ERP formats such as "Casual Leave - CL" and "Leave From - To" are understood |
| Weekly off | Saturday & Sunday for everyone (Rules) |
| Holidays | auto-detected from punches (weekday with < 15 % present), editable |
| Joiners, biometric-exempt staff | date of joining / exempt flag in master |

**Each day is decided in this order:** HR exception → approved ERP leave → biometric punch (full ≥ 6 h, half ≥ 3 h, single punch = mis-punch) → weekly off / holiday → before joining.

**Need attention** lists only: mis-punches, absences with no leave, punches on an approved-leave day, and leave pending in the ERP. Click any day → choose **MP** (mis-punch → present), **P**, **HD** (half day), **LOP**, a leave type (CL, ML, OD, CO, EL, LWP…) or **½ CL / ½ ML**, plus an optional reason. Bulk buttons: *Accept all mis-punches as present*, *Confirm remaining absences as LOP*. Staff can report a mis-punch or on-duty day from *My Salary*; HR approves it with one click. Optional late marks: late after 09:45, and every 3 lates = ½ day LOP.

**Final attendance & leave sheet** (Excel): the day-wise status for every employee, leave by type, LOP and payable days, plus the ERP leave list and every HR exception with who decided it and when. **Apply & calculate salary** writes the payable days into payroll and calculates every salary using the ADYPU formulas.

**One-time IT step for fully automatic leave:** *Users & Audit → ERP leave table finder* lists the ERP tables and columns that hold leave data (names only). Write one SELECT in `config.php → erp_leave_sql` that returns `emp_code, from_date, to_date, leave_type, status, half_day` for `:from`–`:to`. From then on, Sync reads leaves together with punches.

**Tested with the real October 2026 ERP export (354 staff):** holidays 25 Sep, 2 Oct and 20 Oct were found automatically. An absence was flagged and fixed with CL; a CL entered on a day with a punch was flagged as a conflict. A biometric-exempt officer got 30 days and a 15 Oct joiner got 10 days. Net pay matched the salary sheet.

## 1c. Attendance straight from the ERP (biometric)

*ERP Attendance* tab → **Fetch from ERP now**. The user's browser reads the same file the ERP gives under *Employee Attendance → Monthly Attendance & Leaves → Excel* (`../hrms/monthly_attendance_and_leaves_date_wise_toexcel_new.php?month=M&year=Y`, set in `config.php → erp_attendance_url`), using the ERP login already open. Nothing in the ERP is changed. Outside the ERP, upload the downloaded `Employee_Attendance_<Month>_<Year>.xls` instead.

Payroll month **Oct 2026 = ERP month 10/2026 = punches 25 Sep – 24 Oct**. Each day is classified with HR's rules:

| Code | Meaning | Rule (editable on the page) |
|---|---|---|
| P | Full day | worked ≥ 6 h |
| H | Half day | worked ≥ 3 h (0.5 LOP unless leave) |
| M | Single punch (in = out) | counted as present (or half / absent) |
| A | Absent on a working day | LOP unless approved leave is entered |
| W / O | Weekly off (Sat, Sun) / holiday | paid; holidays are **auto-detected** (weekday with < 15 % present) and can be ticked off or on |
| N | Before date of joining | unpaid (e.g. joined 15 Oct → 10 days) |

HR reviews a colour-coded month grid. The filters are *Absences to review*, *No punches at all*, *Joined this month*, *Not in payroll master* and *With LOP*. Enter approved leave (a click on the red absent count fills it), tick **Exempt** for staff who don't use biometric (VC, Registrar, Deans…), or upload a leave list (Emp ID, Leave Days). Then click **Apply to payroll**. This writes Total days, Present days, Leave and LOP, and keeps arrears, advances, ACCS and TDS already entered. ERP staff not yet in payroll download as a pre-filled master template.

**Checked with the real October 2026 export (354 staff):** holidays found automatically; joiner, exempt staff and leave-covered absences all gave the right payable days, and net pay matched the salary sheet exactly.

## 1b. Download / Upload Centre (Admin & HR Main account)

One page, *Download / Upload Centre*, for every file going in or out of payroll.

**Roles:** `admin` can do everything. `hr_admin` (the HR Main account) can do every upload and download, run payroll, use the bank file, and work with reports, slips, certificates, backups and the rules file. `hr` and `accounts` have their usual limited rights, and `employee` sees only their own slips. Assign roles in *Users & Audit*. Maker-checker still applies: the person who HR-verified a month cannot also give the Accounts approval.

| Downloads (for the selected month) | Uploads |
|---|---|
| Employee master (pre-filled) · Attendance template | ADYPU salary sheet `.xlsm/.xlsx` (all in one) |
| ADYPU Salary Sheet **with formulas** (all, or per school) | Employee master + gross |
| University / school-wise / department-wise Excel | Monthly attendance & deductions |
| **All salary slips as a ZIP of PDFs** (all, or per school) · one printable file | Bank response (Emp ID, UTR, Status) |
| PF ECR working · PT & TDS statement | Payroll rules `.json` |
| Bank file `.xlsx` / `.csv` · bank advice letter · payment/UTR status | **Restore** full backup (admin only, current data saved first) |
| Certificates register · audit log · rules `.json` | |
| **Full backup** `.json` (restorable) · all data as Excel | |

Every uploaded file is kept on the server exactly as received (`data/uploads/`) and listed under *Uploaded files*, so it can be downloaded again at any time. The backup file contains login password hashes, so store it privately.

| # | Step | Where |
|---|---|---|
| 01 | Salary / Payroll tab in ERP | ERP menu → `payroll/index.php` |
| 02 | Select payroll month | Month picker on every page |
| 03 | Fetch employee data | Excel master **or** direct sync from ERP tables (`erp_employee_sync_sql`) |
| 04 | Attendance & leaves | Attendance Excel: present, approved leave, LOP, holidays, pending leaves |
| 05 | Apply salary structure | Basic, Special, HRA, Hostel, CEA, LTA, Mobile, Other + PF/PT/TDS rules |
| 06 | Calculate monthly salary | Process Payroll → *Calculate* (whole university in about a second) |
| 07 | Validate | Missing records, bad IFSC/PAN, days mismatch, pending leave, LOP > days, negative net, ±% change vs last month, duplicates in upload |
| 08 | HR verification | Errors must be fixed or explained with an HR note before HR can verify |
| 09 | Generate Excel | School-wise, department-wise, university-wide (summary + every school), PF ECR, PT & TDS |
| 10 | Finalize & archive | Accounts approve → lock (frozen) → bank file → paid. Full audit trail and history by month |

**Controls:** maker-checker (the HR verifier cannot also approve for Accounts), locked months cannot change (only an admin can unlock, with a reason), the bank file appears only after lock, every action is in the audit log, employees see slips only after lock, and bank account / PAN are masked on screen.

## 3. Install on the ERP server (about 15 minutes)

1. **Copy** the `administrator/payroll` folder to the ERP server so it sits next to the existing modules:
   ```
   <erp-root>/administrator/payroll/
   <erp-root>/administrator/hrms/      (existing)
   <erp-root>/plugins/  <erp-root>/dist/   (existing – reused)
   ```
2. **Edit `config.php`:**
   - `db` → `driver => 'mysql'` and the ERP's DB host, name, user and password. All tables are prefixed `pr_` and created automatically on first open, so nothing in the ERP's own tables is touched.
   - `sso_secret`, `api_key` → long random strings.
   - Keep `asset_mode => 'erp'`.
3. **Make the ERP login work inside payroll.** The module reads the logged-in employee code from the ERP's PHP session.
   - Set `'debug' => true` temporarily.
   - Open `…/administrator/payroll/diag.php` while logged in to the ERP. It lists the session **key names** only.
   - Put the key that holds the employee code (for example `emp_code`) first in `erp_session_keys`.
   - Set `debug` back to `false` and delete `diag.php`.
4. **Create the payroll admin:** open `…/administrator/payroll/install.php` once and enter your ERP Employee ID and a password.
5. **Assign roles:** *Users & Audit* → add HR officers (`hr`) and accounts officers (`accounts`) by ERP employee code. Everyone else is automatically `employee`.
6. **Add the ERP menu entries** the same way the other submenus are added (menu master / `smid`):

   | Menu | Link | target |
   |---|---|---|
   | Salary / Payroll (HR, Accounts, Admin) | `../administrator/payroll/index.php` | `iframebody` |
   | My Finance → My Salary & Certificate (all staff) | `../administrator/payroll/my.php` | `iframebody` |

   Raw HTML, if the menu is hand-coded:
   ```html
   <li class="nav-item"><a class="nav-link submenlink" href="../administrator/payroll/index.php" target="iframebody">Salary / Payroll</a></li>
   ```
7. **Set the rules** (Rules page) and the university debit account. Upload the master Excel, then that month's attendance, then Calculate.

**Requirements:** PHP 8.1+ with `pdo_mysql`, `zip` and `simplexml` (all standard), and MySQL 5.7+ or MariaDB 10.3+. Apache `.htaccess` files block `inc/`, `data/` and `tools/`. On nginx, add `location ~ /payroll/(inc|data|tools)/ { deny all; }`.

## 4. Connecting other platforms

**SSO link** (from any system, valid for 120 seconds):
```php
$ts = time(); $sig = hash_hmac('sha256', "$empId|$ts", SSO_SECRET);
$url = "/administrator/payroll/sso.php?u=$empId&ts=$ts&sig=$sig&go=my.php";
```
```js
// Node
const sig = crypto.createHmac('sha256', SSO_SECRET).update(`${empId}|${ts}`).digest('hex');
```

**JSON API** (header `X-API-Key`), for example for an ERP dashboard tile or a mobile app:
```
GET api.php?action=status&month=2026-11
GET api.php?action=summary&month=2026-11
GET api.php?action=slip&month=2026-10&emp=SE1808
GET api.php?action=employee_slips&emp=SE1808
```

**Pull employees straight from ERP tables:** fill `erp_employee_sync_sql` in `config.php` (an example is inside). An *Upload Excel → Sync from ERP* button then appears. Salary structure still comes from the master Excel.

## 5. Try it first (demo on any PC with PHP)

```bash
cd administrator/payroll
PAYROLL_ASSETS=cdn php tools/seed_demo.php        # 48 sample staff, Aug–Oct 2026 closed
PAYROLL_ASSETS=cdn php -S 127.0.0.1:8080          # open http://127.0.0.1:8080
```
Logins (password `Demo@2026`): **SE1808** admin · **HR01** HR · **ACC01** Accounts.

Then do November live: as HR01, upload `sample_data/2_Attendance_November_2026.xlsx` (created by the seed script), then Review & generate final sheet → confirm → add notes on the errors → HR Verify. As ACC01, Approve → Lock → Bank Payment.

The demo uses SQLite in `data/`. **Delete `data/`, `sample_data/` and `tools/seed_demo.php` before going live.**

## 6. Files

| File | Purpose |
|---|---|
| `index.php` | Analytics dashboard: next step, health score, insights, 12-month trend, school-wise, bands, composition, biggest changes |
| `rules.php` | HR rules and Accounts rules (PF, PT, TDS slabs, bank) |
| `upload.php` | Pre-filled templates, drag & drop upload, preview with errors, import |
| `employees.php` | Master list and single-employee correction |
| `process.php` | Review window, confirmation & drift banner, validation flags, HR notes, verify / approve / lock / send back / unlock |
| `review.php`, `inc/review.php`, `inc/review_modal.php`, `assets/review.js`, `assets/review.css` | Pre-run review: dry run, pre-flight checks, variance reasons, live edits, confirmation fingerprint, review Excel |
| `payslips.php`, `payslip.php` | Slips in the existing ADYPU format; single, school-wise or all; print / PDF |
| `reports.php` | University, school, department Excel; PF ECR; PT & TDS |
| `payment.php`, `advice.php` | Pre-payment check, NEFT/RTGS/IFT bank file (.xlsx / .csv), holds & release, bank letter, UTR reconciliation |
| `certificates.php`, `certificate.php`, `verify.php` | Salary certificates with reference number and public online verification |
| `my.php` | Employee self-service |
| `settings.php` | Roles and audit trail |
| `api.php`, `sso.php` | Integration |
| `inc/engine.php` | **All calculation rules**, in one readable file (each line cites the matching Excel formula) |
| `inc/sheet_export.php` | ADYPU salary-sheet export with live formulas |

## 7. Before the first live month: check these

- **TDS:** the auto calculation projects the current monthly gross × 12, which is the same method as the current slips. Investment proofs, HRA exemption and mid-year joiners still need Accounts' figure. Put it in the attendance Excel column *Income Tax TDS* and it overrides the auto value for that employee.
- **PF:** `MIN(ROUND(Basic×12%),3000)` as in the sheet. If Accounts later follows the statutory ₹15,000 wage ceiling, change the maximum on the Rules page.
- **PT in February:** the current sheet formula has no February rule. The module applies ₹300 in February (Maharashtra). Untick it on the Rules page if Accounts handles this separately.
- **Bank file:** columns follow a common bulk-NEFT layout. Match the order to your bank's template in `payment.php → bank_rows()`. The module never moves money; Accounts uploads the file in the bank portal.
- **Tax slabs:** set for FY 2026-27 in Rules. Review them every April.
- **Parallel run:** run one month alongside the current process and compare the university Excel with the existing salary sheet before switching over.
