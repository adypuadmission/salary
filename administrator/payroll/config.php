<?php
/**
 * ADYPU ERP – Payroll Module configuration
 * ---------------------------------------------------------------
 * Drop the whole "payroll" folder into  <erp-root>/administrator/payroll/
 * Then edit ONLY this file.
 */
return [

    /* ---------- Database ----------
     * driver 'mysql'  -> use the ERP's MySQL server (recommended in production)
     * driver 'sqlite' -> zero-setup file DB (good for a trial run / demo)
     */
    'db' => [
        'driver'   => getenv('PAYROLL_DB_DRIVER') ?: 'sqlite',
        'host'     => getenv('PAYROLL_DB_HOST') ?: 'localhost',
        'port'     => 3306,
        'name'     => getenv('PAYROLL_DB_NAME') ?: 'adypu_erp',
        'user'     => getenv('PAYROLL_DB_USER') ?: 'root',
        'pass'     => getenv('PAYROLL_DB_PASS') ?: '',
        'prefix'   => 'pr_',                         // all payroll tables start with pr_
        'sqlite'   => __DIR__ . '/data/payroll.sqlite',
    ],

    /* ---------- Look & feel ----------
     * 'erp' -> reuse the ERP's own AdminLTE / DataTables files (../../plugins, ../../dist)
     * 'cdn' -> load the same libraries from jsDelivr (when running outside the ERP)
     * 'local' -> ./assets/vendor (offline testing)
     */
    'asset_mode' => getenv('PAYROLL_ASSETS') ?: 'erp',
    'erp_root_url' => '../../',                       // path from /administrator/payroll/ to ERP root

    'org' => [
        'name'      => 'Ajeenkya D Y Patil University',
        'short'     => 'ADYPU',
        'address'   => 'D Y Patil Knowledge City, Charholi Bk., Via Lohegaon, Pune – 412105, Maharashtra',
        'logo'      => 'assets/logo.png',
        'pan'       => '',                            // university PAN / TAN shown on certificates
        'tan'       => '',
        'signatory' => 'Registrar',                   // printed under signature line on certificates
        'hr_head'   => 'Head – Human Resources',
        'signatory_name' => '',                       // e.g. registrar's name, printed on certificates
    ],
    /* Sign-off block printed under the salary sheet Excel (as on the current ADYPU sheet) */
    'sheet_signatories' => [
        ['Ms. Yesha Shah', 'Deputy Registrar'], ['Ms. Radha Mandolikar', 'Chief Accounts Officer-Group'], ['Ms. Rebika Singh', 'Head HR'],
        ['Dr. Sudhakar Shinde', 'Registrar'], ['Dr. Rakesh Kumar Jain', 'Vice-Chancellor'],
    ],

    /* ---------- Login / identity ----------
     * The ERP opens pages inside the "iframebody" frame on the same domain, so the ERP's PHP
     * session is shared. Tell the module which $_SESSION key holds the logged-in employee code.
     * The FIRST non-empty key found is used. Payroll roles (admin/hr/accounts/employee) are
     * managed inside the module (Settings → Users & Roles), keyed on this employee code.
     */
    'erp_session_keys'  => ['emp_code', 'empcode', 'employee_code', 'emp_id', 'empid', 'username', 'user_name', 'userid', 'user_id'],
    'erp_session_name'  => '',                       // set if the ERP uses session_name('XYZ')
    'erp_login_url'     => '../../welcome/welcome.php',
    'allow_local_login' => true,                     // module's own login page (standalone / testing)

    /* Single sign-on for any other platform (HMAC link). Keep secret long & private. */
    'sso_secret'  => getenv('PAYROLL_SSO_SECRET') ?: 'CHANGE-ME-to-a-64-char-random-string',
    'api_key'     => getenv('PAYROLL_API_KEY')    ?: 'CHANGE-ME-api-key',

    /* Optional: pull employee master straight from the ERP's employee table.
     * Write a SELECT that returns these column aliases. Leave '' to use Excel upload only. */
    'erp_employee_sync_sql' => '',
    /* example:
    'erp_employee_sync_sql' => "SELECT e.emp_code AS emp_id, e.full_name AS name, s.school_name AS school,
        d.dept_name AS department, e.designation, e.doj, e.pan_no AS pan, e.uan_no AS uan, e.pf_no,
        e.bank_name, e.bank_acno AS bank_ac, e.ifsc, e.email, e.gender
        FROM employee e LEFT JOIN school s ON s.id=e.school_id LEFT JOIN department d ON d.id=e.dept_id
        WHERE e.status='Active'",
    */

    /* Public address of this module, printed on certificates for online verification */
    'public_url' => getenv('PAYROLL_PUBLIC_URL') ?: 'https://adypu-erp.com/administrator/payroll',

    /* ERP biometric attendance export (Employee Attendance → Monthly Attendance & Leaves → Excel icon).
     * Path is relative to /administrator/payroll/ ; {M} = month 1-12, {Y} = year. Fetched by the user's browser (same ERP login). */
    'erp_attendance_url' => '../hrms/monthly_attendance_and_leaves_date_wise_toexcel_new.php?month={M}&year={Y}',

    /* ---------- Leaves straight from the ERP (fully automatic) ----------
     * Payroll runs on the same server as the ERP, so it can read the ERP's own leave table.
     * Write ONE query returning these column names; :from and :to are the attendance period (Y-m-d).
     * Use Settings → "ERP leave table finder" (admin) to see which ERP tables hold leave data.
     *   emp_code, from_date, to_date, leave_type (CL/ML/OD/CO… or full name), status (Approved/Pending/Rejected), half_day (0/1), ref, reason
     * Example (table / column names are illustrative – adjust to the ERP):
     *   SELECT e.emp_code, l.leavefrom AS from_date, l.leaveto AS to_date, l.leavetype AS leave_type, l.status, l.halfday AS half_day, l.id AS ref, l.reason
     *   FROM employee_leave l JOIN employee e ON e.id = l.employee_id WHERE l.leaveto >= :from AND l.leavefrom <= :to
     */
    'erp_leave_sql' => '',
    'erp_db' => null,   // null = same DB connection as payroll; or ['host'=>..,'name'=>..,'user'=>..,'pass'=>..] for the ERP database
    /* Optional: an ERP page (HR login) that lists all leaves as a table – fetched by the browser, any column order */
    'erp_leave_url' => '',   // e.g. '../employeerelated/leave_report.php?from={FROM}&to={TO}'

    /* ---------- Security ----------
     * standalone      true when the module runs on its own server (test / staging): hardened session cookie
     * idle_minutes    sign out after this many idle minutes (0 = never)
     * frame_ancestors who may show these pages in a frame. Inside the ERP: "'self'". Test server that the
     *                 ERP frames from another domain: "'self' https://adypu-erp.com"
     * trust_proxy     true only behind a known reverse proxy / load balancer (Render, Cloudflare) */
    'standalone'      => (bool)getenv('PAYROLL_STANDALONE'),
    'idle_minutes'    => (int)(getenv('PAYROLL_IDLE_MINUTES') ?: 30),
    'frame_ancestors' => getenv('PAYROLL_FRAME_ANCESTORS') ?: "'self'",
    'trust_proxy'     => (bool)getenv('PAYROLL_TRUST_PROXY'),
    'test_banner'     => getenv('PAYROLL_TEST_BANNER') ?: '',

    'timezone' => 'Asia/Kolkata',
    'debug'    => (bool)getenv('PAYROLL_DEBUG'),
];
