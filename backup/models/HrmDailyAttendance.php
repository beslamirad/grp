<?php
// frontend/modules/hq/models/HrmDailyAttendance.php

namespace frontend\modules\hq\models;
use frontend\modules\hq\models\HrmLoan;
use frontend\modules\hq\models\HrmAdvance;
use frontend\modules\hq\models\HrmAdjustment;
use frontend\modules\hq\models\HrmVacationBuyback;
use frontend\modules\hq\models\HrmInsurance;
use frontend\modules\hq\models\HrmVacationType;
use Yii;
use yii\db\ActiveRecord;

class HrmDailyAttendance extends ActiveRecord
{
    const SOURCE_MANUAL = 1;
    const SOURCE_DEVICE = 2;

    const STANDARD_WORK_HOURS = 8.0;
    const WORK_HOURS_TOLERANCE = 0.1;

    const DEFAULT_START_TIME = '08:00';
    const DEFAULT_END_TIME = '16:00';
    const DEFAULT_WORK_HOURS = 8;

    public static function tableName()
    {
        return 'hrm_daily_attendance';
    }

    public function rules()
    {
        return [
            [['user_id', 'attendance_date', 'attendance_date_persian'], 'required'],
            [['user_id', 'is_full_day', 'is_holiday', 'is_absent', 'is_vacation', 'is_mission', 'source', 'delay_minutes', 'early_leave_minutes'], 'integer'],
            [['attendance_date'], 'date', 'format' => 'php:Y-m-d'],
            [['check_in_time', 'check_out_time'], 'safe'],
            [['work_duration', 'overtime'], 'number'],
            [['description'], 'string'],
            [['workgroup_ids', 'custom_added'], 'safe'],
            ['attendance_date', 'unique', 'targetAttribute' => ['user_id', 'attendance_date'], 'message' => 'این تاریخ برای این کاربر قبلاً ثبت شده است'],
        ];
    }

    public function attributeLabels()
    {
        return [
            'id' => 'شناسه',
            'user_id' => 'کد پرسنلی',
            'workgroup_ids' => 'گروه‌های کاری',
            'attendance_date' => 'تاریخ حضور',
            'attendance_date_persian' => 'تاریخ حضور (شمسی)',
            'check_in_time' => 'ساعت ورود',
            'check_out_time' => 'ساعت خروج',
            'is_full_day' => 'حضور کامل',
            'is_holiday' => 'روز تعطیل',
            'is_absent' => 'غیبت',
            'is_vacation' => 'مرخصی',
            'is_mission' => 'ماموریت',
            'work_duration' => 'مدت کارکرد (ساعت)',
            'overtime' => 'اضافه کار (ساعت)',
            'delay_minutes' => 'تاخیر (دقیقه)',
            'early_leave_minutes' => 'ترک زودهنگام (دقیقه)',
            'description' => 'توضیحات',
            'source' => 'منبع ثبت',
            'created_at' => 'تاریخ ثبت',
            'updated_at' => 'تاریخ ویرایش',
        ];
    }

    public function getUser()
    {
        return $this->hasOne(User::class, ['id' => 'user_id']);
    }

    // ============================================================
    // get_all: خواندن از users_logs + محاسبه خودکار
    // ============================================================

   public static function get_all()
{
    User::checkAccess(702);

    $params = Yii::$app->request->get();

    // ============================================================
    // ✅ بازه محاسبه: اگر ارسال نشد → ماه جاری شمسی (فقط برای calculateRange)
    //    ولی فیلتر لیست فقط وقتی اعمال می‌شود که کاربر خودش بازه داده باشد
    // ============================================================
    $calcFrom = $params['date_from'] ?? null;
    $calcTo   = $params['date_to']   ?? null;

    if (empty($calcFrom) || empty($calcTo)) {
        $todayFa = Persian::convert_date_to_fa(date('Y-m-d'));
        [$jy, $jm] = explode('/', $todayFa);
        $lastDay = Persian::get_last_day_of_month((int) $jm);
        $calcFrom = Persian::convert_date_to_en(sprintf('%s/%02d/01', $jy, $jm));
        $calcTo   = Persian::convert_date_to_en(sprintf('%s/%02d/%02d', $jy, $jm, $lastDay));
    }

    try {
        self::calculateRange($calcFrom, $calcTo);
    } catch (\Throwable $e) {
        Yii::error('calculateRange in get_all: ' . $e->getMessage()
            . ' @ ' . $e->getFile() . ':' . $e->getLine(), 'hrm-attendance');
    }

    $perPage = (int) ($params['per-page'] ?? 10);
    $page    = max(1, (int) ($params['page'] ?? 1));

    // ===== مرحله ۱: کاربران دستگاه‌دار =====
    $usersQuery = User::find()
        ->where(['IS NOT', 'fingerprint_id', null])
        ->andWhere(['<>', 'fingerprint_id', 0]);

    if (!empty($params['user_id'])) {
        $usersQuery->andWhere(['id' => (int) $params['user_id']]);
    }
    if (!empty($params['personnel_code'])) {
        $pc = trim((string) $params['personnel_code']);
        $usersQuery->andWhere(['or',
            ['personnel_code' => $pc],
            ['fingerprint_id' => $pc],
        ]);
    }
    if (!empty($params['national_code'])) {
        $nc = trim((string) $params['national_code']);

        $contractUserIds = HrmContract::find()
            ->select('user_id')->distinct()
            ->where(['national_code' => $nc])
            ->andWhere(['IS NOT', 'user_id', null])
            ->column();

        $personnelUserIds = HrmPersonnelBasic::find()
            ->select('user_id')->distinct()
            ->where(['national_code' => $nc])
            ->andWhere(['IS NOT', 'user_id', null])
            ->column();

        $allUserIds = array_values(array_unique(array_merge($contractUserIds, $personnelUserIds)));
        if (empty($allUserIds)) {
            return ['pages' => 0, 'totalCount' => 0, 'data' => []];
        }
        $usersQuery->andWhere(['id' => $allUserIds]);
    }

    $users = [];
    foreach ($usersQuery->all() as $u) {
        $fp = (int) $u->fingerprint_id;
        if ($fp > 0) {
            $users[$fp] = $u;
        }
    }

    if (empty($users)) {
        return ['pages' => 0, 'totalCount' => 0, 'data' => []];
    }
    $fingerprintIds = array_map('strval', array_keys($users));

    // ===== مرحله ۲: لاگ‌ها =====
    // ✅ فیلتر تاریخ فقط اگر کاربر خودش فرستاده باشد
    $logsQuery = UsersLog::find()
        ->where(['in', 'user_id', $fingerprintIds]);

    if (!empty($params['date_from'])) {
        $logsQuery->andWhere(['>=', 'checkindate', $params['date_from'] . ' 00:00:00']);
    }
    if (!empty($params['date_to'])) {
        $logsQuery->andWhere(['<=', 'checkindate', $params['date_to'] . ' 23:59:59']);
    }

    $totalCount = (int) $logsQuery->count();

    $logs = $logsQuery
        ->orderBy(['checkindate' => SORT_DESC, 'id' => SORT_DESC])
        ->offset(($page - 1) * $perPage)
        ->limit($perPage)
        ->asArray()
        ->all();

    // ===== مرحله ۳: تبدیل =====
    $data = [];
    foreach ($logs as $log) {
        $user = $users[(int) $log['user_id']] ?? null;
        if (!$user) continue;

        try {
            $data[] = self::logToRow($log, $user);
        } catch (\Throwable $e) {
            Yii::error('logToRow failed (log id=' . $log['id'] . '): ' . $e->getMessage()
                . ' @ ' . $e->getFile() . ':' . $e->getLine(), 'hrm-attendance');
        }
    }

    return [
        'pages'      => (int) ceil($totalCount / $perPage),
        'totalCount' => $totalCount,
        'data'       => $data,
    ];
}

    /**
     * تبدیل یک ردیف users_logs به ساختار خروجی کامل
     */
    private static function logToRow(array $log, User $user, array $nationalCodes = []): array
    {
        $checkIn  = self::extractTime($log['checkindate'] ?? null);
        $checkOut = self::extractTime($log['checkout_date'] ?? null);

        $attendanceDate = !empty($log['checkindate'])
            ? substr($log['checkindate'], 0, 10)
            : null;

        // ============================================================
        // ✅ فقط از دیتابیس بخوان — محاسبه در calculateLog انجام شده
        // ============================================================
        $normalHours = (float) ($log['hour_normal'] ?? 0);
        $extraHours  = (float) ($log['hour_extra'] ?? 0);

        $workDuration = $normalHours + $extraHours;
        $overtime     = $extraHours;
        $delayMinutes = (int) ($log['delay_minutes'] ?? 0);
        $earlyLeave   = (int) ($log['early_leave_minutes'] ?? 0);

        // fallback فقط برای رکوردهای محاسبه‌نشده؛ ساعت قرارداد همان روز مبناست.
        if (empty($log['calculated']) && $normalHours <= 0 && !empty($checkIn) && !empty($checkOut)) {
            $tmpLog = new UsersLog();
            $tmpLog->user_id = $log['user_id'] ?? null;
            $tmpLog->checkindate = $log['checkindate'] ?? null;
            $contractOptions = self::buildOptionsForLog($tmpLog);

            $start = $contractOptions['start_time'];
            $end = $contractOptions['end_time'];
            $requiredMinutes = (int) round(((float) $contractOptions['work_hours']) * 60);
            $rawMinutes = (int) round(self::calcDuration($checkIn, $checkOut) * 60);
            $d = max(0, self::diffMinutes($contractOptions['allowed_entry_time'] ?: $start, $checkIn));
            $e = max(0, self::diffMinutes($checkOut, $contractOptions['allowed_exit_time'] ?: $end));
            $d = max(0, $d - (int) $contractOptions['floating_time_minutes']);
            $e = max(0, $e - (int) $contractOptions['floating_time_minutes']);

            $normalHours  = min($rawMinutes, $requiredMinutes) / 60;
            $extraHours   = max(0, $rawMinutes - $requiredMinutes) / 60;
            $workDuration = $normalHours + $extraHours;
            $overtime     = $extraHours;
            $delayMinutes = $d;
            $earlyLeave   = $e;
        }

        $status = self::getAttendanceStatus($workDuration, $checkIn, $checkOut);

        $dayOfWeek  = $attendanceDate ? (int) date('N', strtotime($attendanceDate)) : 0;
        $isFriday   = ($dayOfWeek === 5);
        $fridayWork = ($isFriday && $workDuration > 0) ? round($workDuration, 2) : 0.0;

        $holidayWork = (float) ($log['holiday_hours'] ?? 0);
        $isHoliday   = !empty($log['is_holiday']);

        $isAbsent = ($status['value'] === 'absent') ? 1 : 0;
        $isMission = 0;
        $unauthorizedExit = 0;

        $nationalCode = $nationalCodes[$user->id] ?? null;
        $personnelCode = $user->fingerprint_id !== null
            ? (string) $user->fingerprint_id
            : ($user->personnel_code ?? null);

        return [
            'id' => $log['id'],
            'user_id' => $user->id,
            'user' => [
                'id' => $user->id,
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'personnel_code' => $personnelCode,
                'national_code' => $nationalCode,
                'fingerprint_id' => $user->fingerprint_id,
            ],
            'attendance_date' => $attendanceDate,
            'attendance_date_persian' => $attendanceDate
                ? Persian::convert_date_to_fa($attendanceDate) : null,
            'check_in_time' => $checkIn,
            'check_out_time' => $checkOut,
            'work_duration' => round($workDuration, 2),
            'work_duration_formatted' => self::formatDuration($workDuration),
            'overtime' => round($overtime, 2),
            'overtime_formatted' => self::formatDuration($overtime),
            'delay_minutes' => $delayMinutes,
            'early_leave_minutes' => $earlyLeave,
            'attendance_status' => $status['value'],
            'attendance_status_label' => $status['label'],
            'attendance_status_color' => $status['color'],
            'friday_work_hours' => $fridayWork,
            'friday_work_formatted' => self::formatDuration($fridayWork),
            'is_friday' => $isFriday,
            'holiday_work_hours' => $holidayWork,
            'holiday_work_formatted' => self::formatDuration($holidayWork),
            'is_holiday' => $isHoliday ? 1 : 0,
            'workgroup_ids' => [],
            'workgroup_names' => '',
            'is_full_day' => $status['value'] === 'full_day' ? 1 : 0,
            'is_absent' => $isAbsent,
            'is_vacation' => 0,
            'is_mission' => $isMission,
            'description' => null,
            'source' => self::SOURCE_DEVICE,
            'special_overtime' => 0,
            'special_overtime_formatted' => '00:00',
            'mission_overtime' => 0,
            'mission_overtime_formatted' => '00:00',
            'unauthorized_exit' => $unauthorizedExit,
            'custom_added' => $log['custom_added'] ?? 0,
            'is_from_device' => true,
            'calculated' => (int) ($log['calculated'] ?? 0),
            'created_at' => $log['created_at'] ?? $attendanceDate,
            'updated_at' => $log['updated_at'] ?? $attendanceDate,
            'last_date' => ($log['created_at'] ?? $log['updated_at']) ?? $attendanceDate,
        ];
    }

    /**
     * محاسبه وضعیت حضور
     */
    private static function getAttendanceStatus(
        float $workDuration,
        ?string $checkIn,
        ?string $checkOut
    ): array {
        if (!empty($checkIn) && empty($checkOut)) {
            return ['label' => 'بدون خروج', 'color' => 'text-purple-600', 'value' => 'no_checkout'];
        }
        if (empty($checkIn) && !empty($checkOut)) {
            return ['label' => 'بدون ورود', 'color' => 'text-purple-600', 'value' => 'no_checkin'];
        }
        if (empty($checkIn) && empty($checkOut)) {
            return ['label' => 'غیبت', 'color' => 'text-red-600', 'value' => 'absent'];
        }
        if ($workDuration <= 0) {
            return ['label' => 'بدون کارکرد', 'color' => 'text-red-600', 'value' => 'zero_duration'];
        }
        if ($workDuration > self::STANDARD_WORK_HOURS + self::WORK_HOURS_TOLERANCE) {
            return ['label' => 'اضافه کار', 'color' => 'text-orange-600', 'value' => 'overtime'];
        }
        if ($workDuration < self::STANDARD_WORK_HOURS - self::WORK_HOURS_TOLERANCE) {
            return ['label' => 'کمتر از حد مجاز', 'color' => 'text-yellow-600', 'value' => 'under_hours'];
        }
        return ['label' => 'حضور کامل', 'color' => 'text-green-600', 'value' => 'full_day'];
    }

    private static function getWorkingDatesInRange(string $from, string $to): array
    {
        $dates = [];
        $holidayMap = HrmHoliday::getHolidaysInRange($from, $to);
        $cursor = new \DateTime($from);
        $last = new \DateTime($to);
        while ($cursor <= $last) {
            $date = $cursor->format('Y-m-d');
            $isFriday = (int) $cursor->format('N') === 5;
            $isHoliday = isset($holidayMap[$date]) && empty($holidayMap[$date]['is_weekend']);
            if (!$isFriday && !$isHoliday) {
                $dates[] = $date;
            }
            $cursor->modify('+1 day');
        }
        return $dates;
    }

    public static function getContractWorkHoursForSummary($userId, string $date): float
    {
        $contract = HrmContract::find()
            ->where(['user_id' => $userId, 'contract_status' => HrmContract::STATUS_ACTIVE])
            ->andWhere(['or',
                ['and', ['<=', 'contract_from_date', $date], ['>=', 'contract_to_date', $date]],
                ['and', ['<=', 'contract_from_date', $date], ['contract_to_date' => null]],
                ['and', ['contract_from_date' => null], ['>=', 'contract_to_date', $date]],
                ['and', ['contract_from_date' => null], ['contract_to_date' => null]],
            ])
            ->orderBy(['contract_from_date' => SORT_DESC, 'id' => SORT_DESC])
            ->one();

        if ($contract && $contract->work_start_time && $contract->work_end_time) {
            $start = strtotime(substr($contract->work_start_time, 0, 8));
            $end = strtotime(substr($contract->work_end_time, 0, 8));
            if ($start !== false && $end !== false && $end > $start) {
                return round(($end - $start) / 3600, 2);
            }
        }
        return self::DEFAULT_WORK_HOURS;
    }

    /**
     * خلاصه ماهانه یک پرسنل
     */
    public static function getMonthlySummary($fingerprintId, $year = null, $month = null): array
    {
        if (empty($year) || empty($month)) {
            $todayFa = Persian::convert_date_to_fa(date('Y-m-d'));
            [$jy, $jm, $jd] = explode('/', $todayFa);
            $year = (int) $jy;
            $month = (int) $jm;
        }
        $lastDay = Persian::get_last_day_of_month($month);
        $fromFa = sprintf('%04d/%02d/01', $year, $month);
        $toFa = sprintf('%04d/%02d/%02d', $year, $month, $lastDay);
        $from = Persian::convert_date_to_en($fromFa);
        $to = Persian::convert_date_to_en($toFa);

        $user = User::findOne(['fingerprint_id' => $fingerprintId]);
        if (!$user) {
            return ['error' => 'کاربر یافت نشد'];
        }
        $realUserId = $user->id;

        $logs = UsersLog::find()
            ->where(['user_id' => $fingerprintId])
            ->andWhere(['between', 'checkindate', "$from 00:00:00", "$to 23:59:59"])
            ->orderBy(['checkindate' => SORT_ASC])
            ->all();

        $logsByDate = [];
        foreach ($logs as $log) {
            $date = substr($log->checkindate, 0, 10);
            if (!isset($logsByDate[$date])) {
                $logsByDate[$date] = [];
            }
            $logsByDate[$date][] = $log;
        }

        $totalWorkHours = 0.0;
        $totalOvertimeHours = 0.0;
        $totalDelayMinutes = 0;
        $totalEarlyLeaveMinutes = 0;
        $totalFridayHours = 0.0;
        $workDaysCount = 0;
        $presentDaysCount = 0;
        $absentDaysCount = 0;
        $totalAbsentHours = 0.0;
        $debugLogs = [];

        foreach ($logsByDate as $date => $dayLogs) {
            $bestLog = null;
            $maxNormal = -1;
            foreach ($dayLogs as $log) {
                $normal = (float) ($log->hour_normal ?? 0);
                if ($normal > $maxNormal) {
                    $maxNormal = $normal;
                    $bestLog = $log;
                }
            }
            if (!$bestLog) continue;

            $normal = (float) ($bestLog->hour_normal ?? 0);
            $extra  = (float) ($bestLog->hour_extra ?? 0);
            $delay  = (int) ($bestLog->delay_minutes ?? 0);
            $early  = (int) ($bestLog->early_leave_minutes ?? 0);

            $totalWorkHours += $normal;
            $totalOvertimeHours += $extra;
            $totalDelayMinutes += $delay;
            $totalEarlyLeaveMinutes += $early;

            if ($normal > 0) $workDaysCount++;

            $isFriday = (int) date('N', strtotime($date)) === 5;
            if ($isFriday && $normal > 0) {
                $totalFridayHours += $normal;
            }

            $hasCheckIn = !empty($bestLog->checkindate);
            $presentDaysCount++;
            $dayAbsent = (float) ($bestLog->absent_days ?? 0);
            $dayAbsentHours = (float) ($bestLog->absent_hours ?? 0);
            $absentDaysCount += (int) ceil(max(0, $dayAbsent));
            $totalAbsentHours += max(0, $dayAbsentHours);

            $debugLogs[] = [
                'date' => $date,
                'chosen_log_id' => $bestLog->id,
                'all_log_ids' => array_map(fn($l) => $l->id, $dayLogs),
                'hour_normal' => $normal,
                'hour_extra' => $extra,
                'delay_minutes' => $delay,
                'early_leave_minutes' => $early,
                'is_friday' => $isFriday,
                'is_present' => $hasCheckIn,
            ];
        }

        // ===== ماموریت =====
        $missionHours = 0.0;
        $missionDays = 0;
        $debugMissions = [];
        $missions = HrmMission::find()
            ->where(['user_id' => $realUserId, 'status' => HrmMission::STATUS_APPROVED])
            ->andWhere(['<=', 'date_from', $to])
            ->andWhere(['>=', 'date_to', $from])
            ->all();

        foreach ($missions as $mission) {
            $mFrom = max(strtotime($mission->date_from), strtotime($from));
            $mTo = min(strtotime($mission->date_to), strtotime($to));
            if ($mTo >= $mFrom) {
                $dates = self::getWorkingDatesInRange(date('Y-m-d', $mFrom), date('Y-m-d', $mTo));
                $hours = 0.0;
                foreach ($dates as $workingDate) {
                    $hours += self::getContractWorkHoursForSummary($realUserId, $workingDate);
                }
                $days = count($dates);
                $missionDays += $days;
                $missionHours += $hours;
                $debugMissions[] = ['id' => $mission->id, 'overlap_days' => $days, 'hours' => round($hours, 2)];
            }
        }

        // ===== مرخصی =====
        $vacationHours = 0.0;
        $vacationDays = 0;
        $debugVacations = [];
        $vacations = HrmVacation::find()
            ->where(['user_id' => $realUserId, 'status' => HrmVacation::STATUS_APPROVED])
            ->andWhere(['<=', 'date_from', $to])
            ->andWhere(['>=', 'date_to', $from])
            ->all();

        foreach ($vacations as $vacation) {
            $vFrom = max(strtotime($vacation->date_from), strtotime($from));
            $vTo = min(strtotime($vacation->date_to), strtotime($to));
            if ($vTo >= $vFrom) {
                $dates = self::getWorkingDatesInRange(date('Y-m-d', $vFrom), date('Y-m-d', $vTo));
                $hours = 0.0;
                foreach ($dates as $workingDate) {
                    $hours += self::getContractWorkHoursForSummary($realUserId, $workingDate);
                }
                $days = count($dates);
                $vacationDays += $days;
                $vacationHours += $hours;
                $debugVacations[] = ['id' => $vacation->id, 'overlap_days' => $days, 'hours' => round($hours, 2)];
            }
        }

        return [
            'user_id' => $fingerprintId,
            'real_user_id' => $realUserId,
            'year' => $year,
            'month' => $month,
            'date_from' => $from,
            'date_to' => $to,

            'total_work_hours' => round($totalWorkHours, 2),
            'total_overtime_hours' => round($totalOvertimeHours, 2),
            'total_delay_minutes' => $totalDelayMinutes,
            'total_early_leave_minutes' => $totalEarlyLeaveMinutes,
            'total_friday_hours' => round($totalFridayHours, 2),
            'work_days_count' => $workDaysCount,
            'present_days_count' => $presentDaysCount,
            'absent_days_count' => $absentDaysCount,
            'total_absent_hours' => round($totalAbsentHours, 2),

            'total_mission_hours' => round($missionHours, 2),
            'mission_days_count' => $missionDays,

            'total_vacation_hours' => round($vacationHours, 2),
            'vacation_days_count' => $vacationDays,

            'logs_count' => count($logs),
            'unique_days' => count($logsByDate),
            'missions_count' => count($missions),
            'vacations_count' => count($vacations),

            'debug' => [
                'logs' => $debugLogs,
                'missions' => $debugMissions,
                'vacations' => $debugVacations,
            ],
        ];
    }

    // ============================================================
    // _view
    // ============================================================

    public static function _view($id)
    {
        User::checkAccess(702);

        $log = UsersLog::find()->where(['id' => $id])->asArray()->one();
        if (!$log) {
            return ['success' => false, 'message' => 'رکورد یافت نشد'];
        }

        $user = User::findOne(['fingerprint_id' => $log['user_id']]);
        if (!$user) {
            return ['success' => false, 'message' => 'کاربر یافت نشد'];
        }

        return ['success' => true, 'data' => self::logToRow($log, $user)];
    }

    // ============================================================
    // _save
    // ============================================================

    public static function _save($id = null)
    {
        $params = Yii::$app->request->post();

        User::checkAccess($id ? 703 : 701);

        if (!empty($params['attendance_date_persian']) && empty($params['attendance_date'])) {
            $params['attendance_date'] = Persian::convert_date_to_en($params['attendance_date_persian']);
        }
        $attendanceDate = $params['attendance_date'] ?? null;
        if (!$attendanceDate || empty($params['user_id'])) {
            return ['success' => false, 'message' => 'تاریخ و کاربر الزامی است'];
        }

        $user = User::findOne((int) $params['user_id']);
        if (!$user || empty($user->fingerprint_id)) {
            return ['success' => false, 'message' => 'کاربر یا کد دستگاه اثر انگشت یافت نشد'];
        }

        $log = $id ? UsersLog::findOne($id) : null;
        if ($id && !$log) {
            return ['success' => false, 'message' => 'رکورد یافت نشد'];
        }
        if ($log && (string) $log->user_id !== (string) $user->fingerprint_id) {
            return ['success' => false, 'message' => 'رکورد متعلق به این کاربر نیست'];
        }

        $isFullDay = !empty($params['is_full_day']) && (int) $params['is_full_day'] === 1;
        $checkIn = $params['check_in_time'] ?? null;
        $checkOut = $params['check_out_time'] ?? null;

        if (!$isFullDay && empty($checkIn) && empty($checkOut)) {
            return ['success' => false, 'message' => 'حداقل یکی از ساعت ورود یا خروج الزامی است'];
        }

        $duplicateQuery = UsersLog::find()
            ->where(['user_id' => $user->fingerprint_id])
            ->andWhere(['between', 'checkindate', $attendanceDate . ' 00:00:00', $attendanceDate . ' 23:59:59']);
        if ($id) {
            $duplicateQuery->andWhere(['<>', 'id', $id]);
        }
        if ($duplicateQuery->exists()) {
            return ['success' => false, 'message' => 'این تاریخ قبلاً ثبت شده است'];
        }

        if (!$log) {
            $log = new UsersLog();
            $log->user_id = $user->fingerprint_id;
            $log->custom_added = 1;
        }

        // نشانگر 00:00 برای حضور کامل، بدون تحمیل ساعت ثابت.
        $log->checkindate = $isFullDay
            ? $attendanceDate . ' 00:00:00'
            : (!empty($checkIn) ? self::combineDateTime($attendanceDate, $checkIn) : null);
        $log->checkout_date = (!$isFullDay && !empty($checkOut))
            ? self::combineDateTime($attendanceDate, $checkOut)
            : null;

        $log->calculated = 0;
        $log->calculated_at = null;

        if (!$log->save(false)) {
            return ['success' => false, 'errors' => $log->errors];
        }

        self::calculateLog($log, self::buildOptionsForLog($log));

        return [
            'success' => true,
            'data' => [
                'id' => $log->id,
                'user_id' => $user->id,
                'attendance_date' => $attendanceDate,
                'check_in_time' => $isFullDay ? null : $checkIn,
                'check_out_time' => $isFullDay ? null : $checkOut,
                'is_full_day' => $isFullDay ? 1 : 0,
                'work_duration' => (float) $log->hour_normal + (float) $log->hour_extra,
            ],
        ];
    }

    // ============================================================
    // _delete
    // ============================================================

    public static function _delete($id)
    {
        User::checkAccess(704);

        $log = UsersLog::findOne($id);
        if (!$log) {
            return ['success' => false, 'message' => 'رکورد یافت نشد'];
        }

        $log->delete();
        return ['success' => true];
    }

    // ============================================================
    // saveRange
    // ============================================================

    public static function saveRange()
    {
        $params = Yii::$app->request->post();

        User::checkAccess(701);

        $userId = $params['user_id'] ?? null;
        $dateFrom = $params['date_from'] ?? null;
        $dateTo = $params['date_to'] ?? null;
        $checkInTime = $params['check_in_time'] ?? null;
        $checkOutTime = $params['check_out_time'] ?? null;
        $isFullDay = !empty($params['is_full_day']);

        if (!$userId || !$dateFrom || !$dateTo) {
            return ['success' => false, 'message' => 'اطلاعات کامل نیست'];
        }

        $user = User::findOne($userId);
        if (!$user || $user->fingerprint_id === null) {
            return ['success' => false, 'message' => 'کاربر دستگاه اثر انگشت ندارد'];
        }

        $dateFromGregorian = Persian::convert_date_to_en($dateFrom);
        $dateToGregorian = Persian::convert_date_to_en($dateTo);

        if (!$dateFromGregorian || !$dateToGregorian) {
            return ['success' => false, 'message' => 'فرمت تاریخ صحیح نیست'];
        }

        $start = new \DateTime($dateFromGregorian);
        $end = new \DateTime($dateToGregorian);

        if ($start > $end) {
            [$start, $end] = [$end, $start];
        }

        $end->modify('+1 day');
        $period = new \DatePeriod($start, new \DateInterval('P1D'), $end);

        $savedCount = 0;
        $errors = [];
        $savedDates = [];

        foreach ($period as $date) {
            $attendanceDate = $date->format('Y-m-d');

            // جمعه و تعطیلات رسمی نباید رکورد حضور و غیاب داشته باشند.
            $holidayInfo = HrmHoliday::checkDate($attendanceDate);
            if (HrmHoliday::isWeekend($attendanceDate) || !empty($holidayInfo['is_holiday'])) {
                continue;
            }

            $exists = UsersLog::find()
                ->where(['user_id' => $user->fingerprint_id])
                ->andWhere([
                    'between',
                    'checkindate',
                    $attendanceDate . ' 00:00:00',
                    $attendanceDate . ' 23:59:59',
                ])
                ->exists();

            if ($exists) {
                $persianDate = Persian::convert_date_to_fa($attendanceDate);
                $errors[] = "تاریخ {$persianDate} قبلاً ثبت شده است";
                continue;
            }

            $log = new UsersLog();
            $log->user_id = $user->fingerprint_id;

            if ($isFullDay) {
                $log->checkindate = $attendanceDate . ' 00:00:00';
            } else {
                if (empty($checkInTime)) {
                    $errors[] = "تاریخ {$attendanceDate}: ساعت ورود الزامی است";
                    continue;
                }
                $log->checkindate = self::combineDateTime($attendanceDate, $checkInTime);
                if (!empty($checkOutTime)) {
                    $log->checkout_date = self::combineDateTime($attendanceDate, $checkOutTime);
                }
            }

            if ($log->save(false)) {
                // ✅ محاسبه فوری
                try {
                    self::calculateLog($log, self::buildOptionsForLog($log));
                } catch (\Throwable $e) {
                    Yii::error('calculateLog after saveRange: ' . $e->getMessage(), 'hrm-attendance');
                }
                $savedCount++;
                $savedDates[] = $attendanceDate;
            } else {
                $errors[] = "خطا در تاریخ {$attendanceDate}";
            }
        }

        return [
            'success' => true,
            'message' => "{$savedCount} روز با موفقیت ثبت شد",
            'errors' => $errors,
            'saved_count' => $savedCount,
            'saved_dates' => $savedDates,
        ];
    }

    // ============================================================
    // bulkEditRange
    // ============================================================

    public static function bulkEditRange()
    {
        $params = Yii::$app->request->post();

        $userId = $params['user_id'] ?? null;
        $dateFrom = $params['date_from'] ?? null;
        $dateTo = $params['date_to'] ?? null;
        $checkInTime = $params['check_in_time'] ?? null;
        $checkOutTime = $params['check_out_time'] ?? null;

        if (!$userId || !$dateFrom || !$dateTo) {
            return ['success' => false, 'message' => 'اطلاعات کامل نیست'];
        }

        $user = User::findOne($userId);
        if (!$user || $user->fingerprint_id === null) {
            return ['success' => false, 'message' => 'کاربر دستگاه اثر انگشت ندارد'];
        }

        $dateFromGregorian = Persian::convert_date_to_en($dateFrom);
        $dateToGregorian = Persian::convert_date_to_en($dateTo);

        $logs = UsersLog::find()
            ->where(['user_id' => $user->fingerprint_id])
            ->andWhere([
                'between',
                'checkindate',
                $dateFromGregorian . ' 00:00:00',
                $dateToGregorian . ' 23:59:59',
            ])
            ->all();

        if (empty($logs)) {
            return ['success' => false, 'message' => 'هیچ رکوردی در این بازه یافت نشد'];
        }

        $updatedCount = 0;
        $errors = [];

        foreach ($logs as $log) {
            $date = substr($log->checkindate, 0, 10);

            if (!empty($checkInTime)) {
                $log->checkindate = self::combineDateTime($date, $checkInTime);
            }
            if (!empty($checkOutTime)) {
                $log->checkout_date = self::combineDateTime($date, $checkOutTime);
            }

            $log->calculated = 0;
            $log->calculated_at = null;

            if ($log->save(false)) {
                try {
                    self::calculateLog($log);
                } catch (\Throwable $e) {
                    Yii::error('calculateLog after bulkEditRange: ' . $e->getMessage(), 'hrm-attendance');
                }
                $updatedCount++;
            } else {
                $errors[] = "خطا در تاریخ {$date}";
            }
        }

        return [
            'success' => true,
            'message' => "{$updatedCount} رکورد با موفقیت ویرایش شد",
            'updated_count' => $updatedCount,
            'errors' => $errors,
        ];
    }

    // ============================================================
    // bulkEditMonthly
    // ============================================================

    public static function bulkEditMonthly()
    {
        $params = Yii::$app->request->post();

        $userId = $params['user_id'] ?? null;
        $month = $params['month'] ?? null;
        $year = $params['year'] ?? null;
        $checkInTime = $params['check_in_time'] ?? null;
        $checkOutTime = $params['check_out_time'] ?? null;

        if (!$userId || !$month || !$year) {
            return ['success' => false, 'message' => 'اطلاعات کامل نیست'];
        }

        $user = User::findOne($userId);
        if (!$user || $user->fingerprint_id === null) {
            return ['success' => false, 'message' => 'کاربر دستگاه اثر انگشت ندارد'];
        }

        $month = (int) $month;
        $year = (int) $year;
        $dateFromFa = sprintf('%04d/%02d/01', $year, $month);
        $lastDay = Persian::get_last_day_of_month($month);
        $dateToFa = sprintf('%04d/%02d/%02d', $year, $month, $lastDay);

        $dateFrom = Persian::convert_date_to_en($dateFromFa);
        $dateTo = Persian::convert_date_to_en($dateToFa);

        $logs = UsersLog::find()
            ->where(['user_id' => $user->fingerprint_id])
            ->andWhere([
                'between',
                'checkindate',
                $dateFrom . ' 00:00:00',
                $dateTo . ' 23:59:59',
            ])
            ->all();

        if (empty($logs)) {
            return ['success' => false, 'message' => 'هیچ رکوردی در این ماه یافت نشد'];
        }

        $updatedCount = 0;
        $errors = [];

        foreach ($logs as $log) {
            $date = substr($log->checkindate, 0, 10);

            if (!empty($checkInTime)) {
                $log->checkindate = self::combineDateTime($date, $checkInTime);
            }
            if (!empty($checkOutTime)) {
                $log->checkout_date = self::combineDateTime($date, $checkOutTime);
            }

            $log->calculated = 0;
            $log->calculated_at = null;

            if ($log->save(false)) {
                try {
                    self::calculateLog($log);
                } catch (\Throwable $e) {
                    Yii::error('calculateLog after bulkEditMonthly: ' . $e->getMessage(), 'hrm-attendance');
                }
                $updatedCount++;
            } else {
                $errors[] = "خطا در تاریخ {$date}";
            }
        }

        return [
            'success' => true,
            'message' => "{$updatedCount} رکورد با موفقیت ویرایش شد",
            'updated_count' => $updatedCount,
            'errors' => $errors,
        ];
    }

    // ============================================================
    // محاسبات حقوق
    // ============================================================

    public static function getActiveContractByLog(UsersLog $log)
    {
        $date = !empty($log->checkindate) ? substr($log->checkindate, 0, 10) : null;


         $user=User::find()->where(['fingerprint_id'=> $log->user_id])->one();
       

        $query = HrmContract::find()
            
            ->where(['user_id' => $user->id])->one();
          
 return $query;
 
        if ($date) {
            $query->andWhere([
                'or',
                ['and', ['<=', 'contract_from_date', $date], ['>=', 'contract_to_date', $date]],
                ['and', ['<=', 'contract_from_date', $date], ['contract_to_date' => null]],
                ['and', ['contract_from_date' => null], ['>=', 'contract_to_date', $date]],
                ['and', ['contract_from_date' => null], ['contract_to_date' => null]],
            ]);
        }

        return $query->orderBy(['contract_from_date' => SORT_DESC, 'id' => SORT_DESC])->one();
    }

    private static function buildOptionsForLog(UsersLog $log): array
    {     
        $options = [
            'start_time' => self::DEFAULT_START_TIME,
            'end_time' => self::DEFAULT_END_TIME,
            'work_hours' => self::DEFAULT_WORK_HOURS,
            'allowed_entry_time' => null,
            'allowed_exit_time' => null,
            'floating_time_minutes' => 0,
            'allowed_morning_overtime' => null,
            'allowed_evening_overtime' => null,
        ];

        $contract = self::getActiveContractByLog($log);

       
        if (!$contract) {

       
            return $options;
        }

        // ساعت شروع و پایان فقط وقتی از قرارداد استفاده می‌شوند که هر دو معتبر باشند؛
        // در غیر این صورت هر دو مقدار پیش‌فرض 08:00 تا 16:00 باقی می‌مانند.
        if (!empty($contract->work_start_time) && !empty($contract->work_end_time)) {
            $contractStart = substr($contract->work_start_time, 0, 5);
            $contractEnd = substr($contract->work_end_time, 0, 5);
            $startTimestamp = strtotime($contractStart);
            $endTimestamp = strtotime($contractEnd);
      
            if ($startTimestamp !== false && $endTimestamp !== false && $endTimestamp > $startTimestamp) {
                $options['start_time'] = $contractStart;
                $options['end_time'] = $contractEnd;
                $options['work_hours'] = round(($endTimestamp - $startTimestamp) / 3600, 2);
            }
        }
        if (!empty($contract->allowed_entry_time)) {
            $options['allowed_entry_time'] = substr($contract->allowed_entry_time, 0, 5);
        }
        if (!empty($contract->allowed_exit_time)) {
            $options['allowed_exit_time'] = substr($contract->allowed_exit_time, 0, 5);
        }
        $options['floating_time_minutes'] = (int) ($contract->floating_time_minutes ?? 0);
        if (!empty($contract->allowed_morning_overtime)) {
            $options['allowed_morning_overtime'] = substr($contract->allowed_morning_overtime, 0, 5);
        }
        if (!empty($contract->allowed_evening_overtime)) {
            $options['allowed_evening_overtime'] = substr($contract->allowed_evening_overtime, 0, 5);
        }

        return $options;
    }

    /**
     * محاسبه یک رکورد UsersLog
     */
   public static function calculateLog(UsersLog $log, array $options = []): bool
{
    // در صورت عدم ارسال تنظیمات، قرارداد معتبر در تاریخ همان رکورد مبناست.
    $contractOptions = self::buildOptionsForLog($log);
    $options = array_merge($contractOptions, $options);

    $startTime = $options['start_time'] ?? self::DEFAULT_START_TIME;
    $endTime   = $options['end_time']   ?? self::DEFAULT_END_TIME;
    $workHours = (float) ($options['work_hours'] ?? self::DEFAULT_WORK_HOURS);
 
    // ⭐ فیلدهای جدید (اختیاری)
    $allowedEntryTime = $options['allowed_entry_time'] ?? null;   // تایم مجاز ورود
    $allowedExitTime  = $options['allowed_exit_time'] ?? null;    // تایم مجاز خروج
    $floatingMinutes  = (int) ($options['floating_time_minutes'] ?? 0); // شناوری
    $morningOvertime  = $options['allowed_morning_overtime'] ?? null; // اضافه‌کار صبح
    $eveningOvertime  = $options['allowed_evening_overtime'] ?? null; // اضافه‌کار عصر

    $checkIn  = self::extractTime($log->checkindate);
    $checkOut = self::extractTime($log->checkout_date);

    // ===== حالت حضور کامل (marker 00:00) =====
    $isFullDayMarker = ($checkIn === '00:00:00' || $checkIn === '00:00');
    if ($isFullDayMarker) {
        $date = substr((string) $log->checkindate, 0, 10);
        $isFriday = $date && (int) date('N', strtotime($date)) === 5;
        $holidayInfo = $date ? HrmHoliday::checkDate($date) : [];
        $isHoliday = !$isFriday && !empty($holidayInfo['is_holiday']);

        $log->delay_minutes = 0;
        $log->early_leave_minutes = 0;
        $log->hour_normal = $workHours;
        $log->hour_extra = 0;
        $log->is_holiday = $isHoliday ? 1 : 0;
        $log->holiday_hours = $isHoliday ? $workHours : 0;
        $log->calculated = 1;
        $log->calculated_at = date('Y-m-d H:i:s');

        return (bool) $log->save(false, [
            'delay_minutes', 'early_leave_minutes', 'hour_normal', 'hour_extra',
            'is_holiday', 'holiday_hours', 'calculated', 'calculated_at',
        ]);
    }
 
    // ===== کارکرد کل =====
    $workDuration = 0.0;
    if (!empty($checkIn) && !empty($checkOut)) {
        $workDuration = self::calcDuration($checkIn, $checkOut);
    }

    // ===== ⭐ تأخیر (با تایم مجاز ورود + شناوری) =====
    $delayMinutes = 0;
    if (!empty($checkIn)) {
        $entryLimit = $allowedEntryTime ?: $startTime; // اگه allowed خالی بود → startTime
       
    
        $delayMinutes = self::diffMinutes($entryLimit, $checkIn);
        
        if ($delayMinutes < 0) $delayMinutes = 0;
        // ⭐ شناوری کم کن
        $delayMinutes = max(0, $delayMinutes - $floatingMinutes);
        $delayMinutes = min($delayMinutes, (int) ($workHours * 60));
    }
   
    $log->delay_minutes = $delayMinutes;

    // ===== ⭐ تعجیل (با تایم مجاز خروج + شناوری) =====
    $earlyMinutes = 0;
    if (!empty($checkOut)) {
        $exitLimit = $allowedExitTime ?: $endTime; // اگه allowed خالی بود → endTime
        $earlyMinutes = self::diffMinutes($checkOut, $exitLimit);
        if ($earlyMinutes < 0) $earlyMinutes = 0;
        // ⭐ شناوری کم کن
        $earlyMinutes = max(0, $earlyMinutes - $floatingMinutes);
        $earlyMinutes = min($earlyMinutes, (int) ($workHours * 60));
    }

    $log->early_leave_minutes = $earlyMinutes;

    // ===== محاسبه کارکرد عادی و اضافه‌کار بر اساس موظفی قرارداد =====
    // تأخیر و تعجیل جداگانه گزارش می‌شوند و از کارکرد واقعی دوباره کسر نمی‌شوند.
    $workMinutes = (int) round($workDuration * 60);
    $requiredMinutes = max(0, (int) round($workHours * 60));

    $normalMinutes = min($workMinutes, $requiredMinutes);
    $extraMinutes  = max(0, $workMinutes - $requiredMinutes);

    $log->hour_normal = round($normalMinutes / 60, 2);
    $log->hour_extra  = round($extraMinutes / 60, 2);

    // اضافه‌کار از اختلاف کارکرد واقعی و موظفی قابل پرداخت به‌دست می‌آید؛
    // زمان اضافه‌کاری صبح/عصر دوباره به آن افزوده نمی‌شود تا دوباره‌شماری رخ ندهد.

    // ===== تعطیل‌کاری =====
    $date = substr($log->checkindate, 0, 10);
    $dayOfWeek = (int) date('N', strtotime($date));
    $isFriday = ($dayOfWeek === 5);

    $isHoliday = false;
    $holidayHours = 0;
    if (!$isFriday && $date && class_exists(HrmHoliday::class) && HrmHoliday::isHoliday($date)) {
        $isHoliday = true;
        $holidayHours = $log->hour_normal;
    }

    $log->is_holiday = $isHoliday ? 1 : 0;
    $log->holiday_hours = $holidayHours;

    $log->calculated = 1;
    $log->calculated_at = date('Y-m-d H:i:s');

    return (bool) $log->save(false, [
        'delay_minutes',
        'early_leave_minutes',
        'hour_normal',
        'hour_extra',
        'is_holiday',
        'holiday_hours',
        'calculated',
        'calculated_at',
    ]);
}

    /**
     * پیش‌نمایش فیش حقوقی
     */
    public static function getPayrollPreview($fingerprintId, $year = null, $month = null): array
    {
        $summary = self::getMonthlySummary($fingerprintId, $year, $month);
        if (isset($summary['error'])) {
            return ['success' => false, 'message' => $summary['error']];
        }

        $user = User::findOne(['fingerprint_id' => $fingerprintId]);
        if (!$user) {
            return ['success' => false, 'message' => 'کاربر یافت نشد'];
        }

        // قرارداد (۶ مسیر)
        $contract = null;
        $findMethod = null;

        $contract = HrmContract::find()
            ->where(['user_id' => $user->id, 'contract_status' => HrmContract::STATUS_ACTIVE])
            ->orderBy(['id' => SORT_DESC])->one();
        if ($contract) $findMethod = 'user_id + ACTIVE';

        if (!$contract) {
            $contract = HrmContract::find()
                ->where(['user_id' => $user->id])
                ->orderBy(['id' => SORT_DESC])->one();
            if ($contract) $findMethod = 'user_id (any status)';
        }

        if (!$contract && !empty($user->personnel_code)) {
            $contract = HrmContract::find()
                ->where(['personnel_code' => $user->personnel_code, 'contract_status' => HrmContract::STATUS_ACTIVE])
                ->orderBy(['id' => SORT_DESC])->one();
            if ($contract) $findMethod = 'personnel_code + ACTIVE';
        }

        if (!$contract && !empty($user->personnel_code)) {
            $contract = HrmContract::find()
                ->where(['personnel_code' => $user->personnel_code])
                ->orderBy(['id' => SORT_DESC])->one();
            if ($contract) $findMethod = 'personnel_code (any status)';
        }

        if (!$contract && !empty($user->national_id)) {
            $contract = HrmContract::find()
                ->where(['national_code' => $user->national_id, 'contract_status' => HrmContract::STATUS_ACTIVE])
                ->orderBy(['id' => SORT_DESC])->one();
            if ($contract) $findMethod = 'national_code + ACTIVE';
        }

        if (!$contract && !empty($user->national_id)) {
            $contract = HrmContract::find()
                ->where(['national_code' => $user->national_id])
                ->orderBy(['id' => SORT_DESC])->one();
            if ($contract) $findMethod = 'national_code (any status)';
        }

        if (!$contract) {
            return [
                'success' => false,
                'message' => 'قرارداد فعالی برای این پرسنل یافت نشد',
                'debug' => [
                    'user_id' => $user->id,
                    'fingerprint_id' => $user->fingerprint_id,
                    'personnel_code' => $user->personnel_code,
                    'national_id' => $user->national_id,
                ],
                'summary' => $summary,
            ];
        }

        $contractType = 'normal';
        if ((int) $contract->contract_type === HrmContract::TYPE_HOURLY) {
            $contractType = 'hourly';
        } elseif ((int) $contract->contract_type === HrmContract::TYPE_PROJECT) {
            $contractType = 'project';
        }

        $monthDays = Persian::get_last_day_of_month((int) $summary['month']);

        // وام
        $loan = HrmLoan::find()
            ->where(['user_id' => $user->id, 'status' => 0])
            ->orderBy(['id' => SORT_DESC])
            ->one();

        $loanInstallment = 0;
        $loanData = [
            'has_loan' => false,
            'total_amount' => 0,
            'installment_amount' => 0,
            'installment_count' => 0,
            'paid_installments' => 0,
            'remaining_installments' => 0,
            'remaining_amount' => 0,
        ];

        if ($loan) {
            $installmentAmount = (float) ($loan->installment_amount ?? 0);
            $paidCount = (int) ($loan->paid_installments ?? 0);
            $totalCount = (int) ($loan->installment_count ?? 0);
            $totalAmount = (float) ($loan->total_amount ?? 0);

            $loanInstallment = $installmentAmount;
            $loanData = [
                'has_loan' => true,
                'total_amount' => $totalAmount,
                'installment_amount' => $installmentAmount,
                'installment_count' => $totalCount,
                'paid_installments' => $paidCount,
                'remaining_installments' => max(0, $totalCount - $paidCount),
                'remaining_amount' => max(0, $totalAmount - ($paidCount * $installmentAmount)),
            ];
        }

        // مساعده
        $pettyCash = (float) HrmAdvance::find()
            ->where([
                'user_id' => $user->id,
                'status' => 0,
                'year' => $summary['year'],
                'month' => $summary['month'],
            ])
            ->sum('amount');

        $advanceList = HrmAdvance::find()
            ->where([
                'user_id' => $user->id,
                'status' => 0,
                'year' => $summary['year'],
                'month' => $summary['month'],
            ])
            ->asArray()
            ->all();

        // تعدیلات
        $adjustments = HrmAdjustment::find()
            ->where([
                'user_id' => $user->id,
                'status' => 0,
                'year' => $summary['year'],
                'month' => $summary['month'],
            ])
            ->all();

        $bonus = 0;
        $penalty = 0;
        $arrears = 0;
        $companyPurchase = 0;
        $miscDeductions = 0;
        $adjustmentTransport = 0;
        $adjustmentsList = [];

        foreach ($adjustments as $adj) {
            $type = (int) $adj->type;
            $amount = (float) $adj->amount;

            switch ($type) {
                case 1: $bonus += $amount; break;
                case 2: $penalty += $amount; break;
                case 3: $arrears += $amount; break;
                case 4: $companyPurchase += $amount; break;
                case 5: $miscDeductions += $amount; break;
                case 6: $adjustmentTransport += $amount; break;
            }

            $adjustmentsList[] = [
                'id' => $adj->id,
                'type' => $type,
                'type_label' => self::getAdjustmentTypeLabel($type),
                'amount' => $amount,
                'description' => $adj->description,
            ];
        }

        // بازخرید مرخصی
        $vacationBuybackDays = 0;
        try {
            $vacationBuyback = HrmVacationBuyback::find()
                ->where(['user_id' => $user->id])
                ->orderBy(['id' => SORT_DESC])
                ->one();

            if ($vacationBuyback) {
                $vacationBuybackDays = (float) ($vacationBuyback->days_count ?? 0);
            }
        } catch (\Throwable $e) {
            Yii::error('VacationBuyback error: ' . $e->getMessage(), 'hrm-payroll');
            $vacationBuybackDays = 0;
        }

        // مرخصی بدون حقوق
        $unpaidLeaveDays = self::calculateUnpaidLeaveDays($user->id, $summary['year'], $summary['month']);

        // اموال
        $assetsResult = HrmAssetAssignment::getPersonnelAssets($user->id);
        $assetsList = $assetsResult['data'] ?? [];
        $assetsTotalValue = 0;
        foreach ($assetsList as $asset) {
            $assetsTotalValue += (float) ($asset['total_price'] ?? 0);
        }

        // params
        $params = [
            'contract_type' => $contractType,
            'month_days' => $monthDays,

            'base_salary' => (float) ($contract->base_salary ?? 0),
            'housing_allowance' => (float) ($contract->housing_allowance ?? 0),
            'grocery_allowance' => (float) ($contract->welfare_allowance ?? 0),
            'child_allowance' => (float) ($contract->child_allowance ?? 0),
            'monthly_seniority' => (float) ($contract->seniority_allowance ?? 0),
            'management_allowance' => (float) ($contract->responsibility_allowance ?? 0),
            'transport_allowance' => (float) ($contract->transportation_allowance ?? 0) + $adjustmentTransport,
            'performance_bonus' => (float) ($contract->performance_bonus ?? 0),

            'hourly_rate' => (float) ($contract->hourly_salary ?? 0),

            'work_hours' => (float) $summary['total_work_hours'],
            'overtime_hours' => (float) $summary['total_overtime_hours'],
            'special_overtime_hours' => 0,
            'mission_overtime_hours' => 0,
            'friday_hours' => (float) $summary['total_friday_hours'],
            'holiday_hours' => 0,
            'mission_hours' => (float) $summary['total_mission_hours'],
            'delay_hours' => round($summary['total_delay_minutes'] / 60, 2),
            'early_leave_hours' => round($summary['total_early_leave_minutes'] / 60, 2),
            'unauthorized_leave_hours' => 0,
            'absent_hours' => (float) ($summary['total_absent_hours'] ?? 0),
            'unpaid_leave_days' => $unpaidLeaveDays,
            'student_leave_days' => 0,

            'bonus' => $bonus,
            'commission' => 0,
            'receivable_costs' => 0,
            'arrears' => $arrears,
            'vacation_buyback_days' => $vacationBuybackDays,
            'previous_month_balance' => 0,

            'loan_installment' => $loanInstallment,
            'petty_cash' => $pettyCash,
            'company_purchase' => $companyPurchase,
            'misc_deductions' => $miscDeductions + $penalty,

            'overtime_rate' => 1.4,
            'friday_rate' => 1.8,
            'delay_rate' => 1.4,
            'insurance_rate' => 0.07,
            'insurance_multiplier' => 1.1,
        ];

        $result = HrmSalaryCalculator::calculate($params);

        if (!$result['success']) {
            return ['success' => false, 'message' => 'خطا در محاسبه', 'data' => $result];
        }

        return [
            'success' => true,
            'data' => [
                'user' => [
                    'fingerprint_id' => $fingerprintId,
                    'real_user_id' => $user->id,
                    'first_name' => $user->first_name,
                    'last_name' => $user->last_name,
                    'personnel_code' => $user->personnel_code,
                    'national_id' => $user->national_id,
                    'mobile' => $user->phone_number,
                ],

                'contract' => [
                    'id' => $contract->id,
                    'found_by' => $findMethod,
                    'contract_type' => $contractType,
                    'contract_type_label' => $contract->getContractTypeLabel(),
                    'work_start_time' => $contract->work_start_time,
                    'work_end_time' => $contract->work_end_time,
                    'base_salary' => (float) $contract->base_salary,
                    'housing_allowance' => (float) $contract->housing_allowance,
                    'child_allowance' => (float) $contract->child_allowance,
                    'welfare_allowance' => (float) $contract->welfare_allowance,
                    'seniority_allowance' => (float) $contract->seniority_allowance,
                    'performance_bonus' => (float) $contract->performance_bonus,
                    'responsibility_allowance' => (float) $contract->responsibility_allowance,
                    'transportation_allowance' => (float) $contract->transportation_allowance,
                    'total_salary' => (float) $contract->total_salary,
                    'contract_from_date' => $contract->contract_from_date,
                    'contract_to_date' => $contract->contract_to_date,
                ],

                'summary' => $summary,
                'payroll' => $result['data'],

                'loan' => $loanData,

                'petty_cash' => [
                    'total' => $pettyCash,
                    'list' => $advanceList,
                ],

                'adjustments' => [
                    'bonus' => $bonus,
                    'penalty' => $penalty,
                    'arrears' => $arrears,
                    'company_purchase' => $companyPurchase,
                    'misc_deductions' => $miscDeductions,
                    'transport' => $adjustmentTransport,
                    'list' => $adjustmentsList,
                ],

                'vacation_buyback' => [
                    'days' => $vacationBuybackDays,
                    'amount' => $result['data']['earnings']['vacation_buyback'] ?? 0,
                ],

                'unpaid_leave_days' => $unpaidLeaveDays,

                'assets' => [
                    'count' => count($assetsList),
                    'list' => $assetsList,
                    'total_value' => $assetsTotalValue,
                ],
            ],
        ];
    }

   /**
 * محاسبه گروهی روی UsersLog در بازه
 */
public static function calculateRange($from, $to, $userId = null, bool $force = false): array
{
    $query = UsersLog::find()
        ->andWhere(['between', 'checkindate', "$from 00:00:00", "$to 23:59:59"]);

    if (!$force) {
         $query->andWhere(['calculated' => 0]);
           
    }

    if ($userId) {
        $query->andWhere(['user_id' => $userId]);
    }

    $logs = $query->all();

    $success = 0;
    $failed = 0;
    $contractCache = [];

    foreach ($logs as $log) {
        $fingerprintId = $log->user_id;

       
        $contract = self::getActiveContractByLog($log);

        $options = self::buildOptionsForLog($log);

        try {
            if (self::calculateLog($log, $options)) {
                $success++;
            } else {
                $failed++;
            }
        } catch (\Throwable $e) {
            Yii::error('Calculate failed (UsersLog id=' . $log->id . '): ' . $e->getMessage(), 'hrm-attendance');
            $failed++;
        }
    }

    return [
        'total'   => count($logs),
        'success' => $success,
        'failed'  => $failed,
    ];
}

    // ============================================================
    // helpers
    // ============================================================

    private static function extractTime(?string $datetime): ?string
    {
        if (empty($datetime)) return null;
        if (preg_match('/^\d{4}-\d{2}-\d{2}[ T](\d{2}:\d{2})/', $datetime, $m)) {
            return $m[1] . ':00';
        }
        return null;
    }

    private static function combineDateTime(string $date, string $time): string
    {
        if (strlen($time) === 5) $time .= ':00';
        return $date . ' ' . $time;
    }

    private static function calcDuration(string $checkIn, string $checkOut): float
    {
        $in = strtotime($checkIn);
        $out = strtotime($checkOut);
        if ($in === false || $out === false) return 0;
        if ($out < $in) $out += 86400;
        $diff = ($out - $in) / 3600;
        if ($diff < 0 || $diff > 24) return 0;
        return round($diff, 2);
    }

    private static function formatDuration($hours): string
    {
        if (empty($hours) || $hours <= 0) return "00:00";
        $h = floor($hours);
        $m = round(($hours - $h) * 60);
        if ($m >= 60) { $h++; $m = 0; }
        return sprintf("%02d:%02d", $h, $m);
    }

    private static function diffMinutes(string $fromTime, string $toTime): int
    {
        $from = strtotime($fromTime);
        $to = strtotime($toTime);
        if ($from === false || $to === false) return 0;
        return (int) round(($to - $from) / 60);
    }

    /**
     * محاسبه گروهی (از کنترلر/کرانجاب)
     */
    public static function calculate()
    {
        $params = Yii::$app->request->post();
        if (empty($params)) {
            $params = Yii::$app->request->get();
        }

        $from = $params['date_from'] ?? null;
        $to = $params['date_to'] ?? null;
        $userId = $params['user_id'] ?? null;

        if (empty($from) || empty($to)) {
            $todayFa = Persian::convert_date_to_fa(date('Y-m-d'));
            [$jy, $jm, $jd] = explode('/', $todayFa);
            $jm = (int) $jm;
            $lastDay = Persian::get_last_day_of_month($jm);
            $fromFa = sprintf('%04d/%02d/01', $jy, $jm);
            $toFa = sprintf('%04d/%02d/%02d', $jy, $jm, $lastDay);
            $from = Persian::convert_date_to_en($fromFa);
            $to = Persian::convert_date_to_en($toFa);
        }

        if (!$from || !$to) {
            return ['success' => false, 'message' => 'بازه تاریخ (date_from / date_to) الزامی است'];
        }

        $result = self::calculateRange($from, $to, $userId);

        return [
            'success' => true,
            'message' => "محاسبه انجام شد: {$result['success']} موفق، {$result['failed']} ناموفق",
            'data' => $result,
        ];
    }

    /**
     * محاسبه روزهای مرخصی بدون حقوق در ماه
     */
    private static function calculateUnpaidLeaveDays($userId, $year, $month): float
    {
        $lastDay = Persian::get_last_day_of_month((int) $month);
        $fromFa = sprintf('%04d/%02d/01', $year, $month);
        $toFa = sprintf('%04d/%02d/%02d', $year, $month, $lastDay);

        $from = Persian::convert_date_to_en($fromFa);
        $to = Persian::convert_date_to_en($toFa);

        $vacations = HrmVacation::find()
            ->alias('v')
            ->innerJoin(['t' => HrmVacationType::tableName()], 't.id = v.vacation_type_id')
            ->where(['v.user_id' => $userId, 'v.status' => HrmVacation::STATUS_APPROVED])
            ->andWhere(['t.is_paid' => 0])
            ->andWhere(['<=', 'v.date_from', $to])
            ->andWhere(['>=', 'v.date_to', $from])
            ->all();

        $totalDays = 0;
        foreach ($vacations as $vacation) {
            $vFrom = max(strtotime($vacation->date_from), strtotime($from));
            $vTo = min(strtotime($vacation->date_to), strtotime($to));
            if ($vTo >= $vFrom) {
                $days = (int) floor(($vTo - $vFrom) / 86400) + 1;
                $totalDays += $days;
            }
        }

        return (float) $totalDays;
    }

    /**
     * برچسب نوع تعدیل
     */
    private static function getAdjustmentTypeLabel(int $type): string
    {
        $types = [
            1 => 'پاداش',
            2 => 'جریمه',
            3 => 'معوقه',
            4 => 'خرید از شرکت',
            5 => 'کسور متفرقه',
            6 => 'کمک ایاب و ذهاب',
        ];
        return $types[$type] ?? 'نامشخص';
    }
}