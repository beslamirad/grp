<?php
// frontend/modules/hq/models/HrmHoliday.php

namespace frontend\modules\hq\models;

use Yii;
use yii\db\ActiveRecord;

class HrmHoliday extends ActiveRecord
{
    const API_BASE_URL = 'https://lab1.avisapp.dev/calendar';

    private static $cache = [];

    public static function tableName()
    {
        return 'hrm_holidays';
    }

    public function rules()
    {
        return [
            [['date', 'title'], 'required'],
            [['date'], 'date', 'format' => 'php:Y-m-d'],
            [['title'], 'string', 'max' => 255],
            [['is_active', 'is_weekend', 'synced_from_api'], 'integer'],
            [['date_persian', 'created_at'], 'safe'],
            ['date', 'unique'],
        ];
    }

    public function attributeLabels()
    {
        return [
            'id' => 'شناسه',
            'date' => 'تاریخ (میلادی)',
            'date_persian' => 'تاریخ (شمسی)',
            'title' => 'عنوان',
            'is_weekend' => 'جمعه',
            'is_active' => 'فعال',
            'synced_from_api' => 'همگام‌شده با API',
            'created_at' => 'تاریخ ثبت',
        ];
    }

    // ============================================================
    // ===== API: دریافت تعطیلات =====
    // ============================================================

    private static function fetchFromApi(array $params = []): ?array
    {
        $query = http_build_query($params);
        $url = self::API_BASE_URL . '/holidays' . ($query ? '?' . $query : '');

        try {
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 10,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => false,
                CURLOPT_HTTPHEADER => ['Accept: application/json'],
            ]);
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($httpCode !== 200 || !$response) {
                Yii::error("Holiday API error (HTTP $httpCode): $url", 'hrm-holiday');
                return null;
            }

            $json = json_decode($response, true);
            if (($json['status'] ?? '') !== 'ok') {
                Yii::error("Holiday API status not ok: $response", 'hrm-holiday');
                return null;
            }

            return $json['data']['holidays'] ?? [];
        } catch (\Throwable $e) {
            Yii::error("Holiday API exception: " . $e->getMessage(), 'hrm-holiday');
            return null;
        }
    }

    // ============================================================
    // ===== چک یک تاریخ =====
    // ============================================================

    /**
     * آیا یک تاریخ (میلادی) تعطیل است؟
     *
     * @param string $date  تاریخ میلادی Y-m-d
     * @return array [
     *   'is_holiday' => bool,
     *   'is_weekend' => bool,
     *   'name' => string|null,
     *   'date_persian' => string|null,
     * ]
     */
    public static function checkDate(string $date): array
    {
        $cacheKey = "date_$date";
        if (isset(self::$cache[$cacheKey])) {
            return self::$cache[$cacheKey];
        }

        // جمعه مستقل از API و دیتابیس همیشه آخر هفته است.
        $weekdayIsWeekend = ((int) date('N', strtotime($date)) === 5);

        // ۱. DB
        $dbRecord = self::find()
            ->where(['date' => $date, 'is_active' => 1])
            ->asArray()
            ->one();

        if ($dbRecord) {
            $result = [
                'is_holiday' => true,
                'is_weekend' => $weekdayIsWeekend || (bool) $dbRecord['is_weekend'],
                'name' => $dbRecord['title'],
                'date_persian' => $dbRecord['date_persian'],
            ];
            self::$cache[$cacheKey] = $result;
            return $result;
        }

        // ۲. اگر جمعه باشد نیازی به API نیست.
        if ($weekdayIsWeekend) {
            $result = [
                'is_holiday' => false,
                'is_weekend' => true,
                'name' => 'جمعه',
                'date_persian' => Persian::convert_date_to_fa($date),
            ];
            self::$cache[$cacheKey] = $result;
            return $result;
        }

        // ۳. API
        $datePersian = Persian::convert_date_to_fa($date);
        $holidays = self::fetchFromApi(['from' => $datePersian, 'to' => $datePersian]);

        if ($holidays === null) {
            return [
                'is_holiday' => false,
                'is_weekend' => $weekdayIsWeekend,
                'name' => null,
                'date_persian' => $datePersian,
            ];
        }

        foreach ($holidays as $h) {
            if ($h['date_gregorian'] === $date) {
                $result = [
                    'is_holiday' => true,
                    'is_weekend' => (bool) $h['is_weekend'],
                    'name' => $h['name'],
                    'date_persian' => $h['date'],
                ];
                self::$cache[$cacheKey] = $result;
                self::saveFromApi($h);
                return $result;
            }
        }

        $result = [
            'is_holiday' => false,
            'is_weekend' => false,
            'name' => null,
            'date_persian' => $datePersian,
        ];
        self::$cache[$cacheKey] = $result;
        return $result;
    }

    // ============================================================
    // ===== چک یک بازه =====
    // ============================================================

    public static function getHolidaysInRange(string $from, string $to): array
    {
        $cacheKey = "range_{$from}_{$to}";
        if (isset(self::$cache[$cacheKey])) {
            return self::$cache[$cacheKey];
        }

        $fromPersian = Persian::convert_date_to_fa($from);
        $toPersian = Persian::convert_date_to_fa($to);

        // ۱. DB
        $dbRecords = self::find()
            ->where(['between', 'date', $from, $to])
            ->andWhere(['is_active' => 1])
            ->asArray()
            ->all();

        $result = [];
        foreach ($dbRecords as $r) {
            $result[$r['date']] = [
                'is_weekend' => (bool) $r['is_weekend'],
                'name' => $r['title'],
                'date_persian' => $r['date_persian'],
            ];
        }

        // جمعه‌ها را حتی در صورت قطع بودن API در خروجی نگه می‌داریم.
        $cursor = new \DateTime($from);
        $last = new \DateTime($to);
        while ($cursor <= $last) {
            $date = $cursor->format('Y-m-d');
            if ((int) $cursor->format('N') === 5 && !isset($result[$date])) {
                $result[$date] = [
                    'is_weekend' => true,
                    'name' => 'جمعه',
                    'date_persian' => Persian::convert_date_to_fa($date),
                ];
            }
            $cursor->modify('+1 day');
        }

        // ۲. API
        $apiHolidays = self::fetchFromApi([
            'from' => $fromPersian,
            'to' => $toPersian,
            'include_weekend' => '1',
        ]);

        if ($apiHolidays !== null) {
            foreach ($apiHolidays as $h) {
                $dateGregorian = $h['date_gregorian'];
                $result[$dateGregorian] = [
                    'is_weekend' => (bool) $h['is_weekend'],
                    'name' => $h['name'],
                    'date_persian' => $h['date'],
                ];

                if (!isset($result[$dateGregorian])) {
                    self::saveFromApi($h);
                }
            }
        }

        self::$cache[$cacheKey] = $result;
        return $result;
    }

    // ============================================================
    // ===== متدهای ساده =====
    // ============================================================

    public static function isHoliday(string $date): bool
    {
        $result = self::checkDate($date);
        return $result['is_holiday'];
    }

    public static function isWeekend(string $date): bool
    {
        $dayOfWeek = (int) date('N', strtotime($date));
        if ($dayOfWeek === 5) {
            return true;
        }

        $result = self::checkDate($date);
        return $result['is_weekend'] || $dayOfWeek === 5;
    }

    // ============================================================
    // ===== ذخیره از API =====
    // ============================================================

    private static function saveFromApi(array $holiday): void
    {
        try {
            $existing = self::find()
                ->where(['date' => $holiday['date_gregorian']])
                ->exists();

            if ($existing) {
                return;
            }

            $model = new self();
            $model->date = $holiday['date_gregorian'];
            $model->date_persian = $holiday['date'];
            $model->title = $holiday['name'];
            $model->is_weekend = !empty($holiday['is_weekend']) ? 1 : 0;
            $model->is_active = 1;
            $model->synced_from_api = 1;
            $model->save(false);
        } catch (\Throwable $e) {
            Yii::error("Failed to save holiday: " . $e->getMessage(), 'hrm-holiday');
        }
    }

    // ============================================================
    // ===== همگام‌سازی یک سال =====
    // ============================================================

    public static function syncYear(int $year): array
    {
        $holidays = self::fetchFromApi(['year' => $year, 'include_weekend' => '1']);

        if ($holidays === null) {
            return ['synced' => 0, 'failed' => 1, 'message' => 'خطا در دریافت از API'];
        }

        $synced = 0;
        $failed = 0;

        foreach ($holidays as $h) {
            try {
                $existing = self::find()
                    ->where(['date' => $h['date_gregorian']])
                    ->one();

                if (!$existing) {
                    $existing = new self();
                    $existing->date = $h['date_gregorian'];
                }

                $existing->date_persian = $h['date'];
                $existing->title = $h['name'];
                $existing->is_weekend = !empty($h['is_weekend']) ? 1 : 0;
                $existing->is_active = 1;
                $existing->synced_from_api = 1;

                if ($existing->save(false)) {
                    $synced++;
                } else {
                    $failed++;
                }
            } catch (\Throwable $e) {
                $failed++;
            }
        }

        return ['synced' => $synced, 'failed' => $failed];
    }
}