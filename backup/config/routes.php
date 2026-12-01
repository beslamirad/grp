<?php

use common\helpers\Route;

/**
 * hq module routes - the single entry point loaded by
 * `frontend/config/main.php`.
 *
 * Every rule only matches its own controller prefix, so all sections can
 * live in one file and be listed in any order.
 */
return [

    // ============== core: organization, project/scheduling, documents, users ==============
    Route::crud('hq/group'),

    Route::crud('hq/company'),

    Route::crud('hq/project', [
        'GET {id}/tasks' => 'tasks',
        'GET {id}/task-relations' => 'task-relations',
        'GET {id}/reportable-tasks' => 'reportable-tasks',
        'POST {id}/calculate-cpm' => 'calculate-cpm',
    ]),

    // ============== زمان‌بندی پروژه (WBS / تسک / روابط / CPM) ==============
    Route::crud('hq/task', [
        'GET project/{id}' => 'project-tasks',
    ]),

    Route::crud('hq/task-relation', [
        'GET project/{id}' => 'project-relations',
    ]),

    Route::crud('hq/bank'),

    Route::crud('hq/bank-name'),

    Route::crud('hq/contact'),

    Route::crud('hq/product'),

    // ایشوی ۷: «واحد» — هم‌ردیفِ «کالاها» در سایدبار و CRUD جدا
    Route::crud('hq/unit'),

    Route::crud('hq/exchange-data', [
        'POST import-by-excel' => 'import-by-excel'
    ]),

    Route::crud('hq/user', [
        'GET roles' => 'roles',
        'GET is-login' => 'is-login',
        // ایشوی ۱۸ (مورد ۷): فهرستِ کوتاهِ کاربران برای سلکت‌های فیلتر
        // (پیش از `GET {id}` می‌آید تا «options» به عنوان شناسه خوانده نشود)
        'GET options' => 'options',
        'POST login' => 'login',
        'POST forgot-password' => 'forgot-password',
        // Fingerprint-device queue: a row is flagged for enrolment / removal,
        // {id} carries the user. `replace` (POST body) swaps whoever is pending.
        'POST {id}/fingerprint-add' => 'fingerprint-add',
        'POST {id}/fingerprint-del' => 'fingerprint-del',
        // Sign into the panel as the row {id} names. `group_id` (POST body)
        // says which of its admissible groups to enter through, and is
        // required only when the row has more than one.
        'POST {id}/login-as' => 'login-as',
    ]),

    Route::crud('hq/user-login-log', [
        'GET user/{id}' => 'user-logs',
        'POST logout/{id}' => 'logout',
        'POST logout-all' => 'logout-all',
    ]),

    Route::crud('hq/accounting', [
        'GET get-related-banks' => 'get-related-banks',
        'POST import-by-excel' => 'import-by-excel',
        'POST {id}/approve' => 'approve',
    ]),

    Route::crud('hq/accounting-item', [
        'GET calendar' => 'calendar',
        'GET calendar-today-report' => 'calendar-today-report',
        'POST pay' => 'pay',
        'POST receive' => 'receive',
    ]),

    Route::crud('hq/accounting-data', [
        'GET report' => 'report',
    ]),

    Route::crud('hq/state', [
        'GET {id}/cities' => 'cities',
    ]),

    Route::crud('hq/material'),

    Route::crud('hq/app', [
        'GET last-version' => 'last-version',
    ]),

    // ============== HRM section 1: finance, assets, leave, mission, contract ==============
    // ============== financial settings (fiscal year and working days) ==============
    Route::crud('hq/hrm-financial-year', [
        'POST set-active' => 'set-active',
        'GET active' => 'active',
        'GET year-options' => 'year-options',
    ]),

    // ============== مدیریت اموال ==============
    Route::crud('hq/hrm-asset'),

    // تخصیص اموال
    Route::crud('hq/hrm-asset-assignment', [
        'GET personnel-assets/' => 'personnel-assets',
    ]),
    Route::crud('hq/hrm-asset-assignment', [
        'GET personnel-assets/' => 'personnel-assets',
        'GET draft-assets/' => 'draft-assets',
        'POST confirm-draft/' => 'confirm-draft',
        'DELETE delete-draft/' => 'delete-draft',
    ]),

    // انتقال اموال
    Route::crud('hq/hrm-asset-transfer'),

    // ============== اطلاعات مالی / بیمه ==============
    Route::crud('hq/hrm-bank-account'),
    Route::crud('hq/hrm-insurance'),
    Route::crud('hq/hrm-insurance-payment'),

    // ============== مساعده ==============
    Route::crud('hq/hrm-advance', [
        'POST {id}/settle' => 'settle',
    ]),

    // ============== وام ==============
    Route::crud('hq/hrm-loan', [
        'POST {id}/pay-installment' => 'pay-installment',
        'POST {id}/settle' => 'settle',
    ]),

    // ============== اضافه/کسر از حقوق ==============
    Route::crud('hq/hrm-adjustment', [
        'POST {id}/settle' => 'settle',
    ]),

    // ============== کارکرد روزانه ==============
    Route::crud('hq/hrm-daily-attendance', [
        'POST save-range' => 'save-range',
        'POST bulk-edit-range' => 'bulk-edit-range',
        'POST bulk-edit-monthly' => 'bulk-edit-monthly',
        'POST calculate' => 'calculate',
    ]),

    // ============== مرخصی ==============
    Route::crud('hq/hrm-vacation', [
        'POST {id}/approve' => 'approve',
        'POST {id}/reject' => 'reject',
        'GET vacations-list' => 'vacations-list',
        'GET daily-report' => 'daily-report',
        'GET monthly-report' => 'monthly-report',
    ]),

    // انواع مرخصی
    Route::crud('hq/hrm-vacation-type', [
        'GET list' => 'list',
        'POST {id}/toggle-status' => 'toggle-status',
    ]),

    // ============== ماموریت ==============
    Route::crud('hq/hrm-mission', [
        'POST {id}/approve' => 'approve',
        'POST {id}/reject' => 'reject',
    ]),

    // انواع ماموریت
    Route::crud('hq/hrm-mission-type', [
        'GET list' => 'list',
        'POST {id}/toggle-status' => 'toggle-status',
    ]),

    // امور قراردادها
    Route::crud('hq/hrm-contract', [
        'POST {id}/approve' => 'approve',
        'POST {id}/renew' => 'renew',
        'GET employers' => 'employers',
        'GET job-positions' => 'job-positions',
        'GET types' => 'types',
        'GET modes' => 'modes',
        'GET states' => 'states',
        'GET cities' => 'cities',
        'GET marital-statuses' => 'marital-statuses',
        'GET genders' => 'genders',
        'GET expiring' => 'expiring',
        'POST {id}/terminate' => 'terminate',
        'GET terminated-report' => 'terminated-report',
        'GET search-for-renew' => 'search-for-renew',
        'POST {id}/update-work-group' => 'update-work-group'
    ]),

    // ============== عملکرد ماهانه ==============
    Route::crud('hq/hrm-monthly-summary', [
        'POST calculate' => 'calculate',
        'POST {id}/finalize' => 'finalize',
    ]),

    // ============== تسویه حساب عیدی ==============
    Route::crud('hq/hrm-bonus-settlement', [
        'POST calculate' => 'calculate',
        'POST {id}/approve' => 'approve',
        'POST {id}/pay' => 'pay',
    ]),

    // ============== بازخرید مانده مرخصی ==============
    Route::crud('hq/hrm-vacation-buyback', [
        'POST calculate' => 'calculate',
        'POST {id}/approve' => 'approve',
        'POST {id}/pay' => 'pay',
    ]),

    // ============== personnel process ==============
    Route::crud('hq/hrm-process', [
        'GET history' => 'history',
        'GET calculate-list' => 'calculate-list',
        'GET personnel-list' => 'personnel-list',
        'POST upload' => 'upload',
        'POST pre-submit' => 'pre-submit',
        'POST final-submit' => 'final-submit',
        'POST recalculate' => 'recalculate',
        'POST delete-calcs' => 'delete-calcs',
        'POST delete-processes' => 'delete-processes',
        'POST clear-work' => 'clear-work',
        'POST export-excel' => 'export-excel',
    ]),

    // ============== HRM section 2: settings, payroll, personnel ==============
    // ============== system settings ==============
    Route::crud('hq/hrm-setting', [
        'GET by-group/{group}' => 'by-group',
        'GET get/{key}' => 'get',
    ]),

    // ============== صورت حساب حقوق و دستمزد ==============
    Route::crud('hq/hrm-salary-slip', [
        'POST calculate' => 'calculate',
        'POST {id}/draft' => 'draft',
    'POST {id}/approve' => 'approve',
    'POST {id}/pay' => 'pay',
    'DELETE {id}' => 'delete',
        'GET last-review' => 'last-review',
        'GET history' => 'history',
        'GET calculate-list' => 'calculate-list',
        'GET check-work' => 'check-work',
        'POST batch-delete' => 'batch-delete',
        'POST batch-recalculate' => 'batch-recalculate',
        'POST batch-finalize' => 'batch-finalize',
        'POST batch-pre-submit' => 'batch-pre-submit',
        'POST batch-clear-work' => 'batch-clear-work',
          'GET payroll' => 'payroll',
             'GET user-contracts' => 'user-contracts',  
    'GET save-slip' => 'save-slip',
     'GET export-excel' => 'export-excel',
    
          
    ]),

    Route::crud('hq/hrm-personnel-basic', [
        'GET get-by-user' => 'get-by-user',
        'POST accept-person' => 'accept-person',
    ]),

    // ============== اطلاعات پرسنل - تماس و سکونت ==============
    Route::crud('hq/hrm-personnel-contact', [
        'GET get-by-user' => 'get-by-user',
    ]),

    // ============== اطلاعات پرسنل - سوابق تحصیلی ==============
    Route::crud('hq/hrm-personnel-education', [
        'GET get-by-user' => 'get-by-user',
        'POST save-all' => 'save-all',
    ]),

    // ============== اطلاعات پرسنل - دوره‌های آموزشی ==============
    Route::crud('hq/hrm-personnel-course', [
        'GET get-by-user' => 'get-by-user',
        'POST save-all' => 'save-all',
    ]),

    // ============== اطلاعات پرسنل - تسلط بر زبان خارجی ==============
    Route::crud('hq/hrm-personnel-language', [
        'GET get-by-user' => 'get-by-user',
        'POST save-all' => 'save-all',
    ]),

    // ============== اطلاعات پرسنل - توانایی و مهارت ==============
    Route::crud('hq/hrm-personnel-skill', [
        'GET get-by-user' => 'get-by-user',
        'POST save-all' => 'save-all',
    ]),

    // ============== اطلاعات پرسنل - سوابق کار ==============
    Route::crud('hq/hrm-personnel-work-experience', [
        'GET get-by-user' => 'get-by-user',
        'POST save-all' => 'save-all',
    ]),

    // ============== اطلاعات پرسنل - بارگزاری مدارک ==============
    Route::crud('hq/hrm-personnel-document', [
        'GET get-by-user' => 'get-by-user',
        'POST upload' => 'upload',
        'POST delete-file' => 'delete-file',
    ]),

    // گروه کاری (سطح 1)
    Route::crud('hq/hrm-workgroup', [
        'GET items' => 'items',
    ]),

    // بخش گروه کاری (سطح 2)
    Route::crud('hq/hrm-workgroup-bakhsh', [
        'GET items' => 'items',
    ]),

    // قسمت گروه کاری (سطح 3)
    Route::crud('hq/hrm-workgroup-ghesmat', [
        'GET items' => 'items',
    ]),

    // عنوان گروه کاری - سمت شغلی (سطح 4)
    Route::crud('hq/hrm-workgroup-onvan', [
        'GET items' => 'items',
    ]),

    // اختصاص گروه کاری به پرسنل
    Route::crud('hq/hrm-workgroup-personel', [
        'GET by-user' => 'by-user',
    ]),

    // ============== گزارش گروه کاری ==============
    Route::crud('hq/hrm-workgroup-report', [
        'GET index' => 'index',
    ]),


    Route::crud('hq/hrm-reports', [
    'GET salary-penalty'         => 'salary-penalty',
    'GET payment-description'    => 'payment-description',
    'GET deduction-description'  => 'deduction-description',
]),
// ============== Delog (تست خروجی محاسبات) ==============
Route::crud('hq/delog', [
    'GET index' => 'index',
    'GET contract' => 'contract',
    'GET logs' => 'logs',
    'GET calculate' => 'calculate',
    'GET payroll' => 'payroll',
    'GET user-contracts' => 'user-contracts', 
    'GET save-slip' => 'save-slip',
    'GET holiday' => 'holiday',
    'GET holidays-range' => 'holidays-range',
    'GET sync-holidays' => 'sync-holidays',
]),
    // ============== گزارش روزانه عملیات اجرایی (Civil) — فاز ۲ ==============
    // «افزودنِ تو در تو» زیرِ پیشوند همین کنترلر می‌نشیند؛ خواندن/ویرایش/حذف
    // هر زیرمجموعه روی کنترلر خودش است (ایشوی ۴) و «ثبت نهایی» هم روی همین
    // کنترلر است (ایشوی ۵).
    //
    // ایشوی ۱۰: پنج مسیرِ زیرمجموعه activity-scoped شدند — هر ردیف باید متعلق
    // به یک فعالیت باشد و گزارشِ آن از خودِ فعالیت می‌آید. مسیرِ قدیمی
    // `{id}/{line}` (گزارش‌محور) حذف شد.
    Route::crud('hq/daily-report', [
        // واژه‌نامه باید پیش از `GET {id}` بیاید تا «dictionaries» به عنوان
        // شناسه‌ی گزارش خوانده نشود (extraPatterns بر patterns مقدم است)
        'GET dictionaries' => 'dictionaries',
        // ایشوی ۱۱: پیشرفتِ قبلیِ هر تسک در پروژه، برای ادامه‌ی نوارِ درصد
        // پیشرفت (باید پیش از `GET {id}` باشد تا «task-progress» شناسه خوانده نشود)
        'GET {id}/task-progress' => 'task-progress',
        'POST {id}/activities' => 'create-activity',
        'POST activity/<activityId>/manpower' => 'create-manpower',
        'POST activity/<activityId>/equipment' => 'create-equipment',
        'POST activity/<activityId>/materials' => 'create-materials',
        'POST activity/<activityId>/deliveries' => 'create-deliveries',
        'POST activity/<activityId>/timesheets' => 'create-timesheets',
        'POST {id}/submit' => 'submit',
    ]),

    Route::crud('hq/daily-report-activity'),

    Route::crud('hq/daily-report-manpower'),

    Route::crud('hq/daily-report-equipment'),

    Route::crud('hq/daily-report-materials'),

    Route::crud('hq/daily-report-deliveries'),

    // The timesheet tab reads and writes the shared fingerprint log instead of
    // its own table; `by-date` feeds the multi-select picker (issue 1).
    Route::crud('hq/users-log', [
        // Must come before `GET {id}` so "by-date" / "all" are not read as an
        // id (extraPatterns win over patterns).
        'GET by-date' => 'by-date',
        'GET all' => 'all',
    ]),

    // ============== لیست‌های مرجعِ گزارش (ایشوی ۱۲) ==============
    // «نوع ماشین‌آلات» و «دلیل انحراف» جدول‌های موجودند و فقط CRUD می‌خواهند؛
    // منِ کاربر مثل «کالاها» از منوی «پروژه» پرشان می‌کند. پسوندِ `-type` /
    // `-reason` با مسیرهای `daily-report-equipment` تداخلی ندارد چون هر
    // UrlRule فقط پیشوندِ خودش را با `^...$` می‌پذیرد.
    Route::crud('hq/daily-report-equipment-type'),

    Route::crud('hq/daily-report-deviation-reason'),
];
