<?php

namespace frontend\modules\hq\models;

use Yii;

/**
 * Attendance rows behind the daily-report "timesheet" tab.
 *
 * This table is NOT owned by the hq module: a fingerprint device writes one
 * row per person per working day. The hq module only stamps
 * `daily_report_id` / `daily_report_activity_id` / `company_id` on the rows a
 * supervisor picked, which is why all three are nullable — an unassigned log
 * row is the normal state.
 *
 * Issue 4: the timesheet belongs to the REPORT, not to an activity — it is
 * written once per day in the first tab, so `daily_report_id` is the owner
 * and `daily_report_activity_id` stays NULL.
 * Issue 5: `user_id` holds `user.id`, never `contact.id`.
 */
class UsersLog extends DailyReportLine
{
    public static function tableName()
    {
        return 'users_logs';
    }

    /** Issue 4: the timesheet row hangs from the report itself */
    protected function reportScoped(): bool
    {
        return true;
    }

    public function rules()
    {
        return array_merge($this->activityRules(), [
            [['user_id'], 'required'],
            [['user_id', 'daily_report_id', 'branch_id', 'delay_minutes', 'extra_minutes'], 'integer'],
            [['hour_normal', 'hour_extra'], 'number', 'min' => 0],
            [['checkindate', 'checkout_date'], 'validateDatetime'],
            // Issue 5: the person behind a log row is a system user
            [['user_id'], 'exist', 'targetClass' => User::class, 'targetAttribute' => 'id', 'message' => 'کاربر انتخاب‌شده یافت نشد'],
        ]);
    }

    /**
     * The device writes `Y-m-d H:i:s`; the manual form sends `Y-m-d H:i`.
     * Both are accepted so a typed-in row is not rejected for its seconds.
     */
    public function validateDatetime($attribute)
    {
        $value = $this->$attribute;

        if ($value === null || $value === '') {
            return;
        }

        if (!preg_match('/^\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2}(:\d{2})?)?$/', (string) $value)) {
            $this->addError($attribute, 'تاریخ و ساعت باید به صورت YYYY-MM-DD HH:MM باشد');
        }
    }

    /** Date part of the row, used to bucket logs by day */
    public function getLogDate()
    {
        if (!$this->checkindate) {
            return null;
        }

        return substr((string) $this->checkindate, 0, 10);
    }

    /** Issue 5: a log row belongs to a system user, not to a contact */
    public function getUser()
    {
        return $this->hasOne(User::class, ['id' => 'user_id']);
    }

    public function attributeLabels()
    {
        return [
            'user_id' => 'کاربر',
            'checkindate' => 'ساعت ورود',
            'checkout_date' => 'ساعت خروج',
            'hour_normal' => 'ساعت عادی',
            'hour_extra' => 'ساعت اضافه',
            'delay_minutes' => 'تاخیر (دقیقه)',
            'extra_minutes' => 'اضافه (دقیقه)',
            'branch_id' => 'شعبه',
        ];
    }

    /**
     * The global attendance list behind the sidebar route (permission 709).
     *
     * `user_id` points at user.id (issue 5), so each returned row carries a
     * resolved `person` name — fetched for the requested page only. Newest
     * check-in first; SQL-level pagination because the table grows every
     * working day.
     */
    public static function all_logs(): array
    {
        $params = Yii::$app->request->getQueryParams();

        $perPage = max(1, (int) ($params['per-page'] ?? 10));
        $page = max(1, (int) ($params['page'] ?? 1));

        $query = self::find();

        if (!empty($params['user_id'])) {
            $query->andWhere(['user_id' => (int) $params['user_id']]);
        }

        // One comma-joined param from the range date picker — the accounting
        // items pattern (`from,to`), both ends inclusive.
        if (!empty($params['checkindate'])) {
            $range = explode(',', $params['checkindate']);

            if (count($range) == 2) {
                $start = date('Y-m-d', strtotime($range[0])) . ' 00:00:00';
                $end = date('Y-m-d', strtotime($range[1])) . ' 23:59:59';
                $query->andWhere(['between', 'checkindate', $start, $end]);
            }
        }

        $totalCount = (int) $query->count();

        $rows = $query
            ->orderBy(['checkindate' => SORT_DESC, 'id' => SORT_DESC])
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->asArray()
            ->all();

        $rows = self::attachNames($rows);

        return [
            'success' => true,
            'pages' => max(1, (int) ceil($totalCount / $perPage)),
            'totalCount' => $totalCount,
            'data' => $rows,
        ];
    }

    /**
     * The name and the real `user.id` behind every row's `user_id`, resolved
     * for the whole page in one batch.
     *
     * Issue 5 (revised): `users_logs.user_id` is what the FINGERPRINT device
     * printed — `user.fingerprint_id` — while the app's own rows carry a real
     * `user.id`. So the device number is asked first (a user.id of the same
     * number never wins) and `user.id` fills what it left, exactly like
     * `TimesheetService::byDate()` has always done; the timesheet tab, the
     * preview, the excel export and req 04's manpower pool now all spell the
     * same person the same way.
     *
     * `person_user_id` is the id req 04 stores in `daily_report_manpower.
     * person_id` — null when the number answers for nobody, so a row nobody
     * can be named never enters the pool (and never blocks a report either).
     *
     * @param array $rows rows carrying `user_id`
     * @return array the same rows, each with `person`, `person_user_id` and
     *     `person_position` (the سمت behind `user.position_id`, req 08)
     */
    public static function attachNames(array $rows): array
    {
        $ids = [];

        foreach ($rows as $row) {
            $value = $row['user_id'] ?? null;

            if ($value !== null && $value !== '') {
                $ids[(string) $value] = (int) $value;
            }
        }

        $people = self::resolveUsers($ids);

        foreach ($rows as &$row) {
            $key = (string) ($row['user_id'] ?? '');
            $person = ($key === '' || $key === '0') ? null : ($people[$key] ?? $people['id:' . $key] ?? null);

            $name = $person ? trim((string) ($person['first_name'] ?? '') . ' ' . (string) ($person['last_name'] ?? '')) : null;
            $row['person'] = ($name === null || $name === '') ? null : $name;
            $row['person_user_id'] = $person ? (int) $person['id'] : null;
            // req 08: the pool's سمت — resolved from `user.position_id`, so the
            // manpower dialog can feed its position select from this report's
            // own timesheet (null = the person holds no position)
            $row['person_position'] = $person ? ($person['position_id'] ?? null) : null;
        }
        unset($row);

        return $rows;
    }

    /**
     * req 04: the resolved `user.id`s stamped onto ONE report's timesheet —
     * the pool a manpower person may be picked from.
     *
     * @param int|string $reportId
     * @return int[] real user ids, no id twice
     */
    public static function poolOf($reportId): array
    {
        $rows = self::attachNames(
            self::find()->select(['id', 'user_id'])->where(['daily_report_id' => (int) $reportId])->asArray()->all()
        );

        $pool = [];

        foreach ($rows as $row) {
            if (!empty($row['person_user_id'])) {
                $pool[(int) $row['person_user_id']] = (int) $row['person_user_id'];
            }
        }

        return array_values($pool);
    }

    /**
     * The one place that turns raw `users_logs.user_id` values into users:
     * `fingerprint_id` first (ORDER BY id ASC, so a duplicated number answers
     * with the same lowest user every time), then `user.id` for the rows the
     * app wrote itself.
     *
     * @param array $ids raw ids keyed by their own string form
     * @return array<string, array> keyed by the fingerprint number and by
     *     `id:<user.id>` for what the fingerprint left
     */
    public static function resolveUsers(array $ids): array
    {
        if (!$ids) {
            return [];
        }

        $people = [];

        $found = User::find()
            ->select(['id', 'first_name', 'last_name', 'position_id', 'fingerprint_id'])
            ->where(['fingerprint_id' => array_values($ids)])
            ->orderBy(['id' => SORT_ASC])
            ->asArray()
            ->all();

        foreach ($found as $person) {
            $key = (string) $person['fingerprint_id'];

            if (!isset($people[$key])) {
                $people[$key] = $person;
            }
        }

        $leftover = [];

        foreach ($ids as $key => $id) {
            if (!isset($people[$key])) {
                $leftover[] = $id;
            }
        }

        if ($leftover) {
            $found = User::find()
                ->select(['id', 'first_name', 'last_name', 'position_id'])
                ->where(['id' => $leftover])
                ->orderBy(['id' => SORT_ASC])
                ->asArray()
                ->all();

            foreach ($found as $person) {
                $people['id:' . $person['id']] = $person;
            }
        }

        return $people;
    }
}
