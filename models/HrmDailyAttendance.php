<?php
// frontend/modules/hq/models/HrmDailyAttendance.php

namespace frontend\modules\hq\models;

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

 

private static function diffMinutes(string $fromTime, string $toTime): int
{
    $from = strtotime($fromTime);
    $to = strtotime($toTime);
    if ($from === false || $to === false) return 0;
    return (int) round(($to - $from) / 60);
}
    // ============================================================
    // get_all
    // ============================================================
    public static function get_all()
    {
        User::checkAccess(702);

        $params = Yii::$app->request->get();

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
            Yii::error('calculateRange in get_all: ' . $e->getMessage(), 'hrm-attendance');
        }

        $perPage = (int) ($params['per-page'] ?? 10);
        $page    = max(1, (int) ($params['page'] ?? 1));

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

        $contractsMap = self::loadContractsForUsers($users);

        $data = [];
        $debugErrors = [];
        foreach ($logs as $log) {
            $user = $users[(int) $log['user_id']] ?? null;
            if (!$user) {
                $debugErrors[] = "user not found for log id={$log['id']}, user_id={$log['user_id']}";
                continue;
            }
            $contract = $contractsMap[(int) $user->id] ?? null;
            try {
                $data[] = self::logToRow($log, $user, $contract);
            } catch (\Throwable $e) {
                $debugErrors[] = "logToRow failed (log id={$log['id']}): " . $e->getMessage()
                    . " @ " . $e->getFile() . ":" . $e->getLine();
                Yii::error('logToRow failed (log id=' . $log['id'] . '): ' . $e->getMessage(), 'hrm-attendance');
            }
        }

        return [
            'pages'      => (int) ceil($totalCount / $perPage),
            'totalCount' => $totalCount,
            'data'       => $data,
            'debug_errors' => $debugErrors,
        ];
    }

    private static function loadContractsForUsers(array $users): array
    {
        $userIds = array_map(fn($u) => (int) $u->id, $users);
        if (empty($userIds)) return [];

        $contracts = HrmContract::find()
            ->where(['in', 'user_id', $userIds])
            ->andWhere(['contract_status' => HrmContract::STATUS_ACTIVE])
            ->orderBy(['id' => SORT_DESC])
            ->all();

        $map = [];
        foreach ($contracts as $c) {
            if (!isset($map[(int) $c->user_id])) {
                $map[(int) $c->user_id] = $c;
            }
        }

        return $map;
    }

    private static function logToRow(array $log, User $user, ?HrmContract $contract = null): array
    {
        $checkIn  = self::extractTime($log['checkindate'] ?? null);
        $checkOut = self::extractTime($log['checkout_date'] ?? null);

        $attendanceDate = !empty($log['checkindate'])
            ? substr($log['checkindate'], 0, 10)
            : null;

        $normalHours = (float) ($log['hour_normal'] ?? 0);
        $extraHours  = (float) ($log['hour_extra'] ?? 0);

        $workDuration = $normalHours + $extraHours;
        $overtime     = $extraHours;
        $delayMinutes = (int) ($log['delay_minutes'] ?? 0);
        $earlyLeave   = (int) ($log['early_leave_minutes'] ?? 0);

        if (empty($log['calculated']) && $normalHours <= 0 && !empty($checkIn) && !empty($checkOut)) {
            $raw = self::calcDuration($checkIn, $checkOut);
            $d   = max(0, self::diffMinutes(self::DEFAULT_START_TIME, $checkIn));
            $e   = max(0, self::diffMinutes($checkOut, self::DEFAULT_END_TIME));
            $pay = max(0, (int) (self::DEFAULT_WORK_HOURS * 60) - $d - $e);

            $normalHours  = min((int) round($raw * 60), $pay) / 60;
            $extraHours   = max(0, (int) round($raw * 60) - $pay) / 60;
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

        $personnelCode = $user->fingerprint_id !== null
            ? (string) $user->fingerprint_id
            : ($user->personnel_code ?? null);

        // ⭐ ساعت‌های قرارداد (اگر خالی بود، پیش‌فرض)
        $contractStartTime = self::DEFAULT_START_TIME;
        $contractEndTime   = self::DEFAULT_END_TIME;
        $allowedEntryTime  = null;
        $allowedExitTime   = null;
        $floatingMinutes   = 0;

        if ($contract) {
            if (!empty($contract->work_start_time)) {
                $contractStartTime = substr($contract->work_start_time, 0, 5);
            }
            if (!empty($contract->work_end_time)) {
                $contractEndTime = substr($contract->work_end_time, 0, 5);
            }
            if (!empty($contract->allowed_entry_time)) {
                $allowedEntryTime = substr($contract->allowed_entry_time, 0, 5);
            }
            if (!empty($contract->allowed_exit_time)) {
                $allowedExitTime = substr($contract->allowed_exit_time, 0, 5);
            }
            if (!empty($contract->floating_time_minutes)) {
                $floatingMinutes = (int) $contract->floating_time_minutes;
            }
        }

        return [
            'id' => $log['id'],
            'user_id' => $user->id,
            'user' => [
                'id' => $user->id,
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'personnel_code' => $personnelCode,
                'national_code' => null,
                'fingerprint_id' => $user->fingerprint_id,
            ],
            'attendance_date' => $attendanceDate,
            'attendance_date_persian' => $attendanceDate
                ? Persian::convert_date_to_fa($attendanceDate) : null,

            // ⭐ ۴ فیلد جدید
            'contract_start_time' => $contractStartTime,
            'check_in_time' => $checkIn,
            'contract_end_time' => $contractEndTime,
            'check_out_time' => $checkOut,

            'allowed_entry_time' => $allowedEntryTime,
            'allowed_exit_time' => $allowedExitTime,
            'floating_time_minutes' => $floatingMinutes,
            'has_contract' => $contract !== null,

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
            'special_overtime' => (float) ($log['special_overtime_hours'] ?? 0),
            'special_overtime_formatted' => self::formatDuration((float) ($log['special_overtime_hours'] ?? 0)),
            'mission_overtime' => (float) ($log['mission_overtime_hours'] ?? 0),
            'mission_overtime_formatted' => self::formatDuration((float) ($log['mission_overtime_hours'] ?? 0)),
            'unauthorized_exit' => $unauthorizedExit,
            'custom_added' => $log['custom_added'] ?? 0,
            'is_from_device' => true,
            'calculated' => (int) ($log['calculated'] ?? 0),
            'created_at' => $log['created_at'] ?? $attendanceDate,
            'updated_at' => $log['updated_at'] ?? $attendanceDate,
            'last_date' => ($log['created_at'] ?? $log['updated_at']) ?? $attendanceDate,
        ];
    }

    private static function getAttendanceStatus(float $workDuration, ?string $checkIn, ?string $checkOut): array
    {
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

    public static function getMonthlySummary($fingerprintId, $year = null, $month = null): array
    {
        if (empty($year) || empty($month)) {
            $todayFa = Persian::convert_date_to_fa(date('Y-m-d'));
            [$jy, $jm] = explode('/', $todayFa);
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
            $logsByDate[$date][] = $log;
        }

        $totalWorkHours = 0.0;
        $totalOvertimeHours = 0.0;
        $totalDelayMinutes = 0;
        $totalEarlyLeaveMinutes = 0;
        $totalFridayHours = 0.0;
        $totalHolidayHours = 0.0;
        $totalSpecialOvertimeHours = 0.0;
        $totalMissionOvertimeHours = 0.0;
        $totalMissionHours = 0.0;
        $totalAbsentHours = 0.0;
        $workDaysCount = 0;
        $presentDaysCount = 0;
        $absentDaysCount = 0;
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
            $totalHolidayHours += (float) ($bestLog->holiday_hours ?? 0);
            $totalSpecialOvertimeHours += (float) ($bestLog->special_overtime_hours ?? 0);
            $totalMissionOvertimeHours += (float) ($bestLog->mission_overtime_hours ?? 0);
            $totalMissionHours += (float) ($bestLog->mission_hours ?? 0);
            $totalAbsentHours += (float) ($bestLog->absent_hours ?? 0);

            if ($normal > 0) $workDaysCount++;

            $isFriday = (int) date('N', strtotime($date)) === 5;
            if ($isFriday && $normal > 0) {
                $totalFridayHours += $normal;
            }

            $hasCheckIn = !empty($bestLog->checkindate)
                && substr($bestLog->checkindate, 11, 8) !== '00:00:00';
            if ($hasCheckIn) {
                $presentDaysCount++;
            } else {
                $absentDaysCount++;
            }

            $debugLogs[] = [
                'date' => $date,
                'chosen_log_id' => $bestLog->id,
                'all_log_ids' => array_map(fn($l) => $l->id, $dayLogs),
                'hour_normal' => $normal,
                'hour_extra' => $extra,
                'delay_minutes' => $delay,
                'early_leave_minutes' => $early,
                'holiday_hours' => (float) ($bestLog->holiday_hours ?? 0),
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
                $days = (int) floor(($mTo - $mFrom) / 86400) + 1;
                $missionDays += $days;
                $missionHours += $days * self::DEFAULT_WORK_HOURS;
                $debugMissions[] = [
                    'id' => $mission->id,
                    'overlap_days' => $days,
                    'hours' => $days * self::DEFAULT_WORK_HOURS,
                ];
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
                $days = (int) floor(($vTo - $vFrom) / 86400) + 1;
                $vacationDays += $days;
                $vacationHours += $days * self::DEFAULT_WORK_HOURS;
                $debugVacations[] = [
                    'id' => $vacation->id,
                    'overlap_days' => $days,
                    'hours' => $days * self::DEFAULT_WORK_HOURS,
                ];
            }
        }

        $totalMissionHours += $missionHours;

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
            'total_holiday_hours' => round($totalHolidayHours, 2),
            'total_special_overtime_hours' => round($totalSpecialOvertimeHours, 2),
            'total_mission_overtime_hours' => round($totalMissionOvertimeHours, 2),
            'total_mission_hours' => round($totalMissionHours, 2),
            'total_absent_hours' => round($totalAbsentHours, 2),

            'work_days_count' => $workDaysCount,
            'present_days_count' => $presentDaysCount,
            'absent_days_count' => $absentDaysCount,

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
    // ===== ⭐ در calculateLog =====
public static function calculateLog(UsersLog $log, array $options = []): bool
{
    // ⭐ اول از options (که از قرارداد اومده)
    $startTime = $options['start_time'] ?? self::DEFAULT_START_TIME;
    $endTime   = $options['end_time']   ?? self::DEFAULT_END_TIME;
    $workHours = (float) ($options['work_hours'] ?? self::DEFAULT_WORK_HOURS);

    // ⭐ اگه start_time خالی بود (نه از قرارداد)، پیش‌فرض
    if (empty($startTime)) $startTime = self::DEFAULT_START_TIME;
    if (empty($endTime)) $endTime = self::DEFAULT_END_TIME;

  
}

    public static function _view($id)
    {
        User::checkAccess(702);

        $model = self::find()
            ->with(['user'])
            ->where(['id' => $id])
            ->asArray()
            ->one();

        if (!$model) {
            return ['success' => false, 'message' => 'رکورد یافت نشد'];
        }

        $user = User::find()->where(['id' => $model['user_id']])->asArray()->one();
        $model['user'] = $user;
        $model['attendance_date_persian'] = Persian::convert_date_to_fa($model['attendance_date']);

        if (!empty($model['workgroup_ids'])) {
            $model['workgroup_ids'] = json_decode($model['workgroup_ids'], true);
        } else {
            $model['workgroup_ids'] = [];
        }

        return ['success' => true, 'data' => $model];
    }

    public static function _save($id = null)
    {
        $params = Yii::$app->request->post();

        if (!$id) {
            User::checkAccess(701);
            $model = new self();
        } else {
            User::checkAccess(703);
            $model = self::findOne($id);
            if (!$model) {
                return ['success' => false, 'message' => 'رکورد یافت نشد'];
            }
        }

        // اگر تاریخ شمسی ارسال شده، به میلادی تبدیل کن
        if (!empty($params['attendance_date_persian']) && empty($params['attendance_date'])) {
            $params['attendance_date'] = Persian::convert_date_to_en($params['attendance_date_persian']);
        }

        // تبدیل workgroup_ids به JSON
        if (!empty($params['workgroup_ids']) && is_array($params['workgroup_ids'])) {
            $params['workgroup_ids'] = json_encode($params['workgroup_ids']);
        } else {
            $params['workgroup_ids'] = null;
        }

        // محاسبه خودکار مدت کارکرد
        if (!empty($params['check_in_time']) && !empty($params['check_out_time'])) {
            $checkIn = strtotime($params['check_in_time']);
            $checkOut = strtotime($params['check_out_time']);
            $diff = ($checkOut - $checkIn) / 3600;
            $params['work_duration'] = round($diff, 2);

            if ($diff > 8) {
                $params['overtime'] = round($diff - 8, 2);
            }
        }

        // اگر حضور کامل باشه، ساعت‌ها رو صفر کن
        if (!empty($params['is_full_day']) && $params['is_full_day'] == 1) {
            $params['check_in_time'] = null;
            $params['check_out_time'] = null;
            $params['work_duration'] = 0;
            $params['overtime'] = 0;
            $params['delay_minutes'] = 0;
            $params['early_leave_minutes'] = 0;
        }

        // تنظیم تاریخ شمسی
        if (!empty($params['attendance_date'])) {
            $params['attendance_date_persian'] = Persian::convert_date_to_fa($params['attendance_date']);
        }

        if ($model->load($params, '') && $model->save()) {

            // ===== ثبت لاگ در users_logs =====
            // فقط برای حالت‌هایی که ساعت ورود/خروج دارد (نه حضور کامل)
            if (empty($params['is_full_day']) || $params['is_full_day'] != 1) {
                self::logToUsersLogs(
                    $model->user_id,
                    $model->attendance_date,   // Y-m-d
                    $model->check_in_time,     // H:i یا H:i:s
                    $model->check_out_time
                );
            }

            return ['success' => true, 'data' => $model];
        }

        return ['success' => false, 'errors' => $model->errors];
    }

    public static function saveRange()
    {
        $params = Yii::$app->request->post();

        User::checkAccess(701);

        $userId = $params['user_id'] ?? null;
        $workgroupIds = $params['workgroup_ids'] ?? [];
        $dateFrom = $params['date_from'] ?? null;
        $dateTo = $params['date_to'] ?? null;
        $isFullDay = $params['is_full_day'] ?? 0;
        $checkInTime = $params['check_in_time'] ?? null;
        $checkOutTime = $params['check_out_time'] ?? null;
        $description = $params['description'] ?? null;

        if (!$userId || !$dateFrom || !$dateTo) {
            return ['success' => false, 'message' => 'اطلاعات کامل نیست'];
        }

        // تبدیل تاریخ‌های شمسی به میلادی
        $dateFromGregorian = Persian::convert_date_to_en($dateFrom);
        $dateToGregorian = Persian::convert_date_to_en($dateTo);

        if (!$dateFromGregorian || !$dateToGregorian) {
            return ['success' => false, 'message' => 'فرمت تاریخ صحیح نیست'];
        }

        $start = new \DateTime($dateFromGregorian);
        $end = new \DateTime($dateToGregorian);

        if ($start > $end) {
            $temp = $start;
            $start = $end;
            $end = $temp;
        }

        $end->modify('+1 day');
        $interval = new \DateInterval('P1D');
        $period = new \DatePeriod($start, $interval, $end);

        $savedCount = 0;
        $errors = [];
        $savedDates = [];

        // تبدیل workgroup_ids به JSON
        $workgroupIdsJson = !empty($workgroupIds) ? json_encode($workgroupIds) : null;

        foreach ($period as $date) {
            $attendanceDate = $date->format('Y-m-d');

            $dayOfWeek = $date->format('N');
            $isHoliday = ($dayOfWeek == 5);

            $exists = self::find()
                ->where(['user_id' => $userId, 'attendance_date' => $attendanceDate])
                ->exists();

            if ($exists) {
                $persianDate = Persian::convert_date_to_fa($attendanceDate);
                $errors[] = "تاریخ {$persianDate} قبلاً ثبت شده است";
                continue;
            }

            $model = new self();
            $model->user_id = $userId;
            $model->workgroup_ids = $workgroupIdsJson;
            $model->attendance_date = $attendanceDate;
            $model->attendance_date_persian = Persian::convert_date_to_fa($attendanceDate);
            $model->is_full_day = $isFullDay;
            $model->is_holiday = $isHoliday ? 1 : 0;
            $model->check_in_time = $isFullDay ? null : $checkInTime;
            $model->check_out_time = $isFullDay ? null : $checkOutTime;
            $model->description = $description;
            $model->source = self::SOURCE_MANUAL;

            if ($model->save()) {
                $savedCount++;
                $savedDates[] = $attendanceDate;

                // ===== ثبت لاگ در users_logs =====
                if (empty($isFullDay) || $isFullDay != 1) {
                    self::logToUsersLogs(
                        $model->user_id,
                        $model->attendance_date,
                        $model->check_in_time,
                        $model->check_out_time
                    );
                }
            } else {
                $errors[] = "خطا در ثبت تاریخ " . Persian::convert_date_to_fa($attendanceDate) . ": " . json_encode($model->errors);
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

    public static function _delete($id)
    {
        User::checkAccess(704);

        $model = self::findOne($id);
        if (!$model) {
            return ['success' => false, 'message' => 'رکورد یافت نشد'];
        }

        $model->delete();
        return ['success' => true];
    }

    /**
     * ویرایش دسته‌ای رنج تاریخ
     */
    public static function bulkEditRange()
    {
        $params = Yii::$app->request->post();

        $userId = $params['user_id'] ?? null;
        $dateFrom = $params['date_from'] ?? null;
        $dateTo = $params['date_to'] ?? null;
        $isFullDay = $params['is_full_day'] ?? 0;
        $checkInTime = $params['check_in_time'] ?? null;
        $checkOutTime = $params['check_out_time'] ?? null;
        $description = $params['description'] ?? null;

        if (!$userId || !$dateFrom || !$dateTo) {
            return ['success' => false, 'message' => 'اطلاعات کامل نیست'];
        }

        // پیدا کردن رکوردهای محدوده تاریخ
        $records = self::find()
            ->where(['user_id' => $userId])
            ->andWhere(['between', 'attendance_date', $dateFrom, $dateTo])
            ->all();

        if (empty($records)) {
            return ['success' => false, 'message' => 'هیچ رکوردی در این بازه یافت نشد'];
        }

        $updatedCount = 0;
        $errors = [];

        foreach ($records as $record) {
            // به‌روزرسانی فیلدها
            $record->is_full_day = $isFullDay;
            $record->description = $description ?? $record->description;

            if ($isFullDay == 1) {
                $record->check_in_time = null;
                $record->check_out_time = null;
                $record->work_duration = 0;
                $record->overtime = 0;
                $record->delay_minutes = 0;
                $record->early_leave_minutes = 0;
            } else {
                if ($checkInTime !== null) {
                    $record->check_in_time = $checkInTime;
                }
                if ($checkOutTime !== null) {
                    $record->check_out_time = $checkOutTime;
                }

                // محاسبه مجدد مدت کارکرد
                if (!empty($record->check_in_time) && !empty($record->check_out_time)) {
                    $checkIn = strtotime($record->check_in_time);
                    $checkOut = strtotime($record->check_out_time);
                    $diff = ($checkOut - $checkIn) / 3600;
                    $record->work_duration = round($diff, 2);

                    if ($diff > 8) {
                        $record->overtime = round($diff - 8, 2);
                    } else {
                        $record->overtime = 0;
                    }
                }
            }

            if ($record->save()) {
                $updatedCount++;

                // ===== ثبت/به‌روزرسانی لاگ در users_logs =====
                if (empty($record->is_full_day)) {
                    self::logToUsersLogs(
                        $record->user_id,
                        $record->attendance_date,
                        $record->check_in_time,
                        $record->check_out_time
                    );
                }
            } else {
                $errors[] = "خطا در ویرایش تاریخ " . $record->attendance_date . ": " . json_encode($record->errors);
            }
        }

        return [
            'success' => true,
            'message' => "{$updatedCount} رکورد با موفقیت ویرایش شد",
            'updated_count' => $updatedCount,
            'errors' => $errors,
        ];
    }

    /**
     * ویرایش دسته‌ای ماهانه
     */
    public static function bulkEditMonthly()
    {
        $params = Yii::$app->request->post();

        $userId = $params['user_id'] ?? null;
        $month = $params['month'] ?? null;
        $year = $params['year'] ?? null;
        $isFullDay = $params['is_full_day'] ?? 0;
        $checkInTime = $params['check_in_time'] ?? null;
        $checkOutTime = $params['check_out_time'] ?? null;
        $description = $params['description'] ?? null;

        if (!$userId || !$month || !$year) {
            return ['success' => false, 'message' => 'اطلاعات کامل نیست'];
        }

        // دریافت روزهای ماه
        $daysInMonth = cal_days_in_month(CAL_GREGORIAN, $month, $year);
        $dateFrom = "{$year}/{$month}/01";
        $dateTo = "{$year}/{$month}/{$daysInMonth}";

        // پیدا کردن رکوردهای ماه
        $records = self::find()
            ->where(['user_id' => $userId])
            ->andWhere(['between', 'attendance_date', Persian::convert_date_to_en($dateFrom),  Persian::convert_date_to_en($dateTo)])
            ->all();

        if (empty($records)) {
            return ['success' => false, 'message' => 'هیچ رکوردی در این ماه یافت نشد'];
        }

        $updatedCount = 0;
        $errors = [];

        foreach ($records as $record) {
            $record->is_full_day = $isFullDay;
            $record->description = $description ?? $record->description;

            if ($isFullDay == 1) {
                $record->check_in_time = null;
                $record->check_out_time = null;
                $record->work_duration = 0;
                $record->overtime = 0;
                $record->delay_minutes = 0;
                $record->early_leave_minutes = 0;
            } else {
                if ($checkInTime !== null) {
                    $record->check_in_time = $checkInTime;
                }
                if ($checkOutTime !== null) {
                    $record->check_out_time = $checkOutTime;
                }

                if (!empty($record->check_in_time) && !empty($record->check_out_time)) {
                    $checkIn = strtotime($record->check_in_time);
                    $checkOut = strtotime($record->check_out_time);
                    $diff = ($checkOut - $checkIn) / 3600;
                    $record->work_duration = round($diff, 2);

                    if ($diff > 8) {
                        $record->overtime = round($diff - 8, 2);
                    } else {
                        $record->overtime = 0;
                    }
                }
            }

            if ($record->save()) {
                $updatedCount++;

                // ===== ثبت/به‌روزرسانی لاگ در users_logs =====
                if (empty($record->is_full_day)) {
                    self::logToUsersLogs(
                        $record->user_id,
                        $record->attendance_date,
                        $record->check_in_time,
                        $record->check_out_time
                    );
                }
            } else {
                $errors[] = "خطا در ویرایش تاریخ " . $record->attendance_date . ": " . json_encode($record->errors);
            }
        }

        return [
            'success' => true,
            'message' => "{$updatedCount} رکورد با موفقیت ویرایش شد",
            'updated_count' => $updatedCount,
            'errors' => $errors,
        ];
    }

    // ===== تابع کمکی برای تبدیل ساعت به فرمت ساعت:دقیقه =====
    private static function formatDuration($hours)
    {
        if (empty($hours) || $hours <= 0) {
            return "00:00";
        }

        $h = floor($hours);
        $m = round(($hours - $h) * 60);

        if ($m >= 60) {
            $h += 1;
            $m = 0;
        }

        return sprintf("%02d:%02d", $h, $m);
    }

    // ============================================================
    // ===== ثبت لاگ در جدول users_logs =====
    // ============================================================

    /**
     * ثبت یا به‌روزرسانی لاگ در جدول users_logs
     * فقط برای کاربرانی که در جدول users:
     *   - fingerprint_id = 1
     *   - add_fingerid = 1
     *
     * @param int    $userId          شناسه کاربر (user.id)
     * @param string $attendanceDate  تاریخ حضور (Y-m-d میلادی)
     * @param string $checkIn         ساعت ورود (H:i یا H:i:s یا null)
     * @param string $checkOut        ساعت خروج (H:i یا H:i:s یا null)
     * @return bool
     */
    private static function logToUsersLogs($userId, $attendanceDate, $checkIn, $checkOut)
    {
        if (empty($checkIn) && empty($checkOut)) {
            return false;
        }

        if (empty($attendanceDate) || empty($userId)) {
            return false;
        }

        // ===== شرط: fingerprint_id = 1 و add_fingerid = 1 =====
        $user = User::find()
            ->where(['id' => $userId])
            ->andWhere(['fingerprint_id' => 1])
            ->andWhere(['add_fingerid' => 1])
            ->one();

        if (!$user) {
            return false;
        }

        $checkInFull  = self::combineDateAndTime($attendanceDate, $checkIn);
        $checkOutFull = self::combineDateAndTime($attendanceDate, $checkOut);

        if ($checkInFull === null && $checkOutFull === null) {
            return false;
        }

        // ===== جستجوی لاگ موجود برای همان کاربر و همان روز =====
        $log = UsersLog::find()
            ->where(['user_id' => $userId])
            ->andWhere(['between', 'checkindate',
                $attendanceDate . ' 00:00:00',
                $attendanceDate . ' 23:59:59',
            ])
            ->one();

        if ($log) {
            // به‌روزرسانی
            if ($checkInFull !== null)  $log->checkindate   = $checkInFull;
            if ($checkOutFull !== null) $log->checkout_date = $checkOutFull;
        } else {
            // ایجاد جدید
            $log = new UsersLog();
            $log->user_id        = $userId;
            $log->checkindate    = $checkInFull;
            $log->checkout_date  = $checkOutFull;
            $log->hour_normal    = null;
            $log->hour_extra     = null;
            $log->delay_minutes  = 0;
            $log->extra_minutes  = 0;
            $log->branch_id      = null;
            $log->daily_report_id = null;
            $log->company_id     = null;
            $log->daily_report_activity_id = null;
        }

        return $log->save(false);
    }

    /**
     * ترکیب تاریخ (Y-m-d) و ساعت (H:i یا H:i:s) → Y-m-d H:i:s
     * اگر ساعت از قبل datetime کامل باشد، همان را برمی‌گرداند.
     * اگر ساعت خالی باشد، null برمی‌گرداند.
     *
     * @param string $date تاریخ (Y-m-d)
     * @param string $time ساعت (H:i یا H:i:s یا Y-m-d H:i:s یا null)
     * @return string|null
     */
    private static function combineDateAndTime($date, $time)
    {
        if (empty($time)) {
            return null;
        }

        // اگر از قبل datetime کامل است
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $time)) {
            return $time;
        }

        // اگر فقط ساعت است (H:i یا H:i:s)
        if (preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $time)) {
            $time = strlen($time) === 5 ? $time . ':00' : $time;
            return $date . ' ' . $time;
        }

        return null;
    }
}