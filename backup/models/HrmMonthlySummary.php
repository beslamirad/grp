<?php

namespace frontend\modules\hq\models;

use Yii;
use yii\db\ActiveRecord;
use yii\data\ActiveDataProvider;

class HrmMonthlySummary extends ActiveRecord
{
    const STATUS_DRAFT = 0;
    const STATUS_FINAL = 1;

    public static function tableName()
    {
        return 'hrm_monthly_summary';
    }

    public function rules()
    {
        return [
            [['user_id', 'year', 'month', 'month_name', 'date_from', 'date_from_persian', 'date_to', 'date_to_persian'], 'required'],
            [['user_id', 'year', 'month', 'work_days_count', 'vacation_days_count', 'mission_days_count', 'absent_days_count', 'holiday_days_count', 'status'], 'integer'],
            [['total_work_hours', 'total_vacation_hours', 'total_mission_hours', 'total_absent_hours', 'total_overtime_hours'], 'number'],
            [['date_from', 'date_to', 'created_at', 'updated_at'], 'safe'],
            [['month_name'], 'string', 'max' => 20],
            [['date_from_persian', 'date_to_persian'], 'string', 'max' => 10],
            [['user_id', 'year', 'month'], 'unique', 'targetAttribute' => ['user_id', 'year', 'month'], 'message' => 'این ماه برای این کاربر قبلاً ثبت شده است'],
        ];
    }

    public function attributeLabels()
    {
        return [
            'id' => 'شناسه',
            'user_id' => 'پرسنل',
            'year' => 'سال',
            'month' => 'ماه',
            'month_name' => 'نام ماه',
            'date_from' => 'تاریخ شروع',
            'date_from_persian' => 'تاریخ شروع (شمسی)',
            'date_to' => 'تاریخ پایان',
            'date_to_persian' => 'تاریخ پایان (شمسی)',
            'total_work_hours' => 'ساعت کارکرد',
            'total_vacation_hours' => 'ساعت مرخصی',
            'total_mission_hours' => 'ساعت ماموریت',
            'total_absent_hours' => 'ساعت غیبت',
            'total_overtime_hours' => 'ساعت اضافه کار',
            'work_days_count' => 'روزهای کاری',
            'vacation_days_count' => 'روزهای مرخصی',
            'mission_days_count' => 'روزهای ماموریت',
            'absent_days_count' => 'روزهای غیبت',
            'holiday_days_count' => 'روزهای تعطیل',
            'status' => 'وضعیت',
            'created_at' => 'تاریخ ثبت',
            'updated_at' => 'تاریخ ویرایش',
        ];
    }

    // ============== روابط ==============

    public function getUser()
    {
        return $this->hasOne(User::class, ['id' => 'user_id']);
    }

    // ============== متدهای API ==============

  public static function get_all()
{
   // User::checkAccess(702);

    $params = Yii::$app->request->get();
    $perPage = isset($params['per-page']) ? (int) $params['per-page'] : 10;
    $page = isset($params['page']) ? (int) $params['page'] : 1;

    $query = self::find()
        ->with(['user'])
        ->orderBy(['year' => SORT_DESC, 'month' => SORT_DESC]);

    // ============== فیلتر بر اساس user_id ==============
    if (!empty($params['user_id'])) {
        $query->andWhere(['user_id' => $params['user_id']]);
    }

    // ============== فیلتر بر اساس سال (شمسی) ==============
    if (!empty($params['year'])) {
        $query->andWhere(['year' => Persian::p2e($params['year'])]);
    }

    // ============== فیلتر بر اساس ماه ==============
    if (!empty($params['month'])) {
        $query->andWhere(['month' => $params['month']]);
    }

    // ============== فیلتر بر اساس وضعیت ==============
    if (isset($params['status']) && $params['status'] !== '') {
        $query->andWhere(['status' => $params['status']]);
    }

    // ============== فیلتر بر اساس کد پرسنلی ==============
    if (!empty($params['personnel_code'])) {
        $userIds = User::find()
            ->where(['like', 'personnel_code', $params['personnel_code']])
            ->select('id')
            ->column();
        if (!empty($userIds)) {
            $query->andWhere(['user_id' => $userIds]);
        } else {
            $query->andWhere('1=0');
        }
    }

    // ============== فیلتر بر اساس کد ملی ==============
    if (!empty($params['national_code'])) {
        $userIds = HrmPersonnelBasic::find()
            ->where(['like', 'national_code', $params['national_code']])
            ->select('user_id')
            ->column();
        if (!empty($userIds)) {
            $query->andWhere(['user_id' => $userIds]);
        } else {
            $query->andWhere('1=0');
        }
    }

    // ============== فیلتر بر اساس گروه کاری ==============
    if (!empty($params['workgroup_id'])) {
        $userIds = HrmWorkgroupPersonel::find()
            ->where(['workgroup_id' => $params['workgroup_id'], 'status' => 1])
            ->select('user_id')
            ->column();
        if (!empty($userIds)) {
            $query->andWhere(['user_id' => $userIds]);
        } else {
            $query->andWhere('1=0');
        }
    }

    $totalCount = $query->count();
    $models = $query
        ->offset(($page - 1) * $perPage)
        ->limit($perPage)
        ->asArray()
        ->all();

    foreach ($models as &$model) {
        $model['user'] = User::find()->where(['id' => $model['user_id']])->asArray()->one();
    }

    return [
        'pages' => ceil($totalCount / $perPage),
        'totalCount' => $totalCount,
        'data' => $models,
    ];
}
    public static function _view($id)
    {
       // User::checkAccess(702);

        $model = self::find()
            ->with(['user'])
            ->where(['id' => $id])
            ->asArray()
            ->one();

        if (!$model) {
            return ['success' => false, 'message' => 'رکورد یافت نشد'];
        }

        $model['user'] = User::find()->where(['id' => $model['user_id']])->asArray()->one();

        return ['success' => true, 'data' => $model];
    }

    // ============== محاسبه عملکرد ماهانه ==============
    public static function calculate()
    {
        $params = Yii::$app->request->post();
        $userId = (int) ($params['user_id'] ?? 0);
        $year = (int) Persian::p2e($params['year'] ?? 0);
        $month = (int) Persian::p2e($params['month'] ?? 0);

        if (!$userId || !$year || $month < 1 || $month > 12) {
            return ['success' => false, 'message' => 'اطلاعات کامل نیست: user_id, year, month الزامی است'];
        }

        $user = User::findOne($userId);
        if (!$user) {
            return ['success' => false, 'message' => 'کاربر یافت نشد'];
        }
        if (empty($user->fingerprint_id)) {
            return ['success' => false, 'message' => 'کد دستگاه اثر انگشت کاربر ثبت نشده است'];
        }

        $lastDay = Persian::get_last_day_of_month($month);
        $monthFrom = Persian::convert_date_to_en(sprintf('%04d/%02d/01', $year, $month));
        $monthTo = Persian::convert_date_to_en(sprintf('%04d/%02d/%02d', $year, $month, $lastDay));

        $dateFrom = $params['date_from'] ?? $monthFrom;
        $dateTo = $params['date_to'] ?? $monthTo;
        $dateFrom = self::normalizeDate($dateFrom);
        $dateTo = self::normalizeDate($dateTo);

        if (!$dateFrom || !$dateTo || $dateFrom > $dateTo) {
            return ['success' => false, 'message' => 'بازه تاریخ صحیح نیست'];
        }

        // بازه سفارشی به محدوده همان ماه محدود می‌شود.
        $dateFrom = max($dateFrom, $monthFrom);
        $dateTo = min($dateTo, $monthTo);
        if ($dateFrom > $dateTo) {
            return ['success' => false, 'message' => 'بازه انتخابی داخل ماه موردنظر نیست'];
        }

        $summary = HrmDailyAttendance::getMonthlySummary($user->fingerprint_id, $year, $month);
        if (isset($summary['error'])) {
            return ['success' => false, 'message' => $summary['error']];
        }

        // برای بازه سفارشی، ارقام از ابتدا با لاگ‌های همان بازه محاسبه می‌شوند.
        if ($dateFrom !== $monthFrom || $dateTo !== $monthTo) {
            $summary = self::calculateAttendanceForRange($user, $dateFrom, $dateTo);
        }

        $existing = self::find()
            ->where(['user_id' => $userId, 'year' => $year, 'month' => $month])
            ->one();

        if ($existing && (int) $existing->status === self::STATUS_FINAL) {
            return ['success' => false, 'message' => 'خلاصه این ماه نهایی شده و قابل محاسبه مجدد نیست'];
        }

        $model = $existing ?: new self();
        $model->user_id = $userId;
        $model->year = $year;
        $model->month = $month;
        $model->month_name = self::getMonthName($month);
        $model->date_from = $dateFrom;
        $model->date_from_persian = trim(Persian::convert_date_to_fa($dateFrom));
        $model->date_to = $dateTo;
        $model->date_to_persian = trim(Persian::convert_date_to_fa($dateTo));
        $model->total_work_hours = (float) ($summary['total_work_hours'] ?? 0);
        $model->total_vacation_hours = (float) ($summary['total_vacation_hours'] ?? 0);
        $model->total_mission_hours = (float) ($summary['total_mission_hours'] ?? 0);
        $model->total_absent_hours = (float) ($summary['total_absent_hours'] ?? 0);
        $model->total_overtime_hours = (float) ($summary['total_overtime_hours'] ?? 0);
        $model->work_days_count = (int) ($summary['work_days_count'] ?? 0);
        $model->vacation_days_count = (int) ($summary['vacation_days_count'] ?? 0);
        $model->mission_days_count = (int) ($summary['mission_days_count'] ?? 0);
        $model->absent_days_count = (int) ($summary['absent_days_count'] ?? 0);
        $model->holiday_days_count = self::countHolidays($dateFrom, $dateTo);
        $model->status = self::STATUS_DRAFT;

        if (!$model->save()) {
            return ['success' => false, 'errors' => $model->errors];
        }

        return [
            'success' => true,
            'data' => $model,
            'summary' => [
                'total_work_hours' => (float) $model->total_work_hours,
                'total_vacation_hours' => (float) $model->total_vacation_hours,
                'total_mission_hours' => (float) $model->total_mission_hours,
                'total_absent_hours' => (float) $model->total_absent_hours,
                'total_overtime_hours' => (float) $model->total_overtime_hours,
                'work_days' => (int) $model->work_days_count,
                'vacation_days' => (int) $model->vacation_days_count,
                'mission_days' => (int) $model->mission_days_count,
                'absent_days' => (int) $model->absent_days_count,
                'holiday_days' => (int) $model->holiday_days_count,
            ],
        ];
    }

    private static function normalizeDate($date): ?string
    {
        if (empty($date)) return null;
        $date = trim((string) Persian::p2e($date));
        if (preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $date)) return $date;
        $converted = Persian::convert_date_to_en($date);
        return preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', (string) $converted) ? $converted : null;
    }

    private static function calculateAttendanceForRange(User $user, string $from, string $to): array
    {
        $logs = UsersLog::find()
            ->where(['user_id' => $user->fingerprint_id])
            ->andWhere(['between', 'checkindate', $from . ' 00:00:00', $to . ' 23:59:59'])
            ->orderBy(['checkindate' => SORT_ASC])
            ->all();

        $byDate = [];
        foreach ($logs as $log) {
            $date = substr((string) $log->checkindate, 0, 10);
            if (!isset($byDate[$date]) || (float) $log->hour_normal > (float) $byDate[$date]->hour_normal) {
                $byDate[$date] = $log;
            }
        }

        $work = $overtime = $absentHours = 0.0;
        $workDays = $absentDays = 0;
        foreach ($byDate as $date => $log) {
            $normal = (float) ($log->hour_normal ?? 0);
            $extra = (float) ($log->hour_extra ?? 0);
            $work += $normal;
            $overtime += $extra;
            if ($normal > 0) $workDays++;
            $absentHours += max(0, (float) ($log->absent_hours ?? 0));
            $absentDays += (int) ceil(max(0, (float) ($log->absent_days ?? 0)));
        }
        $vacation = self::sumApprovedDateRanges(HrmVacation::class, $user->id, $from, $to);
        $mission = self::sumApprovedDateRanges(HrmMission::class, $user->id, $from, $to);

        return [
            'total_work_hours' => round($work, 2),
            'total_overtime_hours' => round($overtime, 2),
            'total_absent_hours' => round($absentHours, 2),
            'absent_days_count' => $absentDays,
            'work_days_count' => $workDays,
            'total_vacation_hours' => $vacation['hours'],
            'vacation_days_count' => $vacation['days'],
            'total_mission_hours' => $mission['hours'],
            'mission_days_count' => $mission['days'],
        ];
    }

    private static function sumApprovedDateRanges(string $class, int $userId, string $from, string $to): array
    {
        $records = $class::find()
            ->where(['user_id' => $userId, 'status' => $class::STATUS_APPROVED])
            ->andWhere(['<=', 'date_from', $to])
            ->andWhere(['>=', 'date_to', $from])
            ->all();

        $days = 0;
        $hours = 0.0;
        $holidayMap = HrmHoliday::getHolidaysInRange($from, $to);
        foreach ($records as $record) {
            $start = max(strtotime($record->date_from), strtotime($from));
            $end = min(strtotime($record->date_to), strtotime($to));
            if ($start === false || $end === false || $end < $start) continue;

            $cursor = new \DateTime(date('Y-m-d', $start));
            $last = new \DateTime(date('Y-m-d', $end));
            while ($cursor <= $last) {
                $date = $cursor->format('Y-m-d');
                $isFriday = (int) $cursor->format('N') === 5;
                $isHoliday = isset($holidayMap[$date]) && empty($holidayMap[$date]['is_weekend']);
                if (!$isFriday && !$isHoliday) {
                    $days++;
                    $hours += HrmDailyAttendance::getContractWorkHoursForSummary($userId, $date);
                }
                $cursor->modify('+1 day');
            }
        }
        return ['days' => $days, 'hours' => round($hours, 2)];
    }

    private static function countHolidays(string $from, string $to): int
    {
        $count = 0;
        $holidayMap = HrmHoliday::getHolidaysInRange($from, $to);
        $cursor = new \DateTime($from);
        $last = new \DateTime($to);
        while ($cursor <= $last) {
            $date = $cursor->format('Y-m-d');
            if ((int) $cursor->format('N') === 5 || isset($holidayMap[$date])) $count++;
            $cursor->modify('+1 day');
        }
        return $count;
    }

    public static function finalize($id)
    {
       // User::checkAccess(703);

        $model = self::findOne($id);
        if (!$model) {
            return ['success' => false, 'message' => 'رکورد یافت نشد'];
        }

        $model->status = self::STATUS_FINAL;
        $model->save();

        return ['success' => true, 'data' => $model];
    }

    public static function _delete($id)
    {
       // User::checkAccess(704);

        $model = self::findOne($id);
        if (!$model) {
            return ['success' => false, 'message' => 'رکورد یافت نشد'];
        }

        $model->delete();
        return ['success' => true];
    }

    // ============== توابع کمکی ==============

    private static function getMonthName($month)
    {
        $months = [
            1 => 'فروردین', 2 => 'اردیبهشت', 3 => 'خرداد',
            4 => 'تیر', 5 => 'مرداد', 6 => 'شهریور',
            7 => 'مهر', 8 => 'آبان', 9 => 'آذر',
            10 => 'دی', 11 => 'بهمن', 12 => 'اسفند'
        ];
        return $months[$month] ?? 'نامشخص';
    }

    private static function getMonthDays($month, $year)
    {
        if ($month <= 6) {
            return 31;
        } elseif ($month <= 11) {
            return 30;
        } else {
            // اسفند - چک کردن کبیسه
            $isLeap = self::isLeapYear($year);
            return $isLeap ? 30 : 29;
        }
    }

    private static function isLeapYear($year)
    {
        // محاسبه کبیسه بودن سال شمسی
        $mod = $year % 33;
        return in_array($mod, [1, 5, 9, 13, 17, 22, 26, 30]);
    }
}