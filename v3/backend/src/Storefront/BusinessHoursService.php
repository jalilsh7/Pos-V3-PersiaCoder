<?php
declare(strict_types=1);

namespace PersiaCoder\PosV3\Storefront;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PersiaCoder\PosV3\Auth\BusinessScope;
use PersiaCoder\PosV3\Http\HttpException;

/**
 * Branch-local opening policy. POS and storefront schedules are independent.
 * Missing schedules and missing weekdays are treated as closed.
 */
final readonly class BusinessHoursService
{
    private const CHANNELS = ['pos', 'storefront'];

    public function __construct(private PDO $connection) {}

    public function show(BusinessScope $scope): array
    {
        $branchId = $this->branchId($scope);
        $statement = $this->connection->prepare(
            'SELECT weekly_schedule FROM pos_branch_business_hours
             WHERE business_id = :business_id AND branch_id = :branch_id LIMIT 1'
        );
        $statement->execute(['business_id' => $scope->businessId, 'branch_id' => $branchId]);
        $raw = $statement->fetchColumn();
        $weekly = is_string($raw) ? json_decode($raw, true) : [];
        if (!is_array($weekly)) $weekly = [];

        $exceptions = $this->connection->prepare(
            'SELECT channel_code, local_date, is_closed, windows_json, note
             FROM pos_branch_business_hour_exceptions
             WHERE business_id = :business_id AND branch_id = :branch_id
               AND local_date >= CURRENT_DATE - INTERVAL 1 DAY
             ORDER BY local_date ASC'
        );
        $exceptions->execute(['business_id' => $scope->businessId, 'branch_id' => $branchId]);

        $items = [];
        foreach ($exceptions->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $windows = json_decode((string) $row['windows_json'], true);
            $items[] = [
                'channel' => (string) $row['channel_code'],
                'date' => (string) $row['local_date'],
                'is_closed' => (bool) $row['is_closed'],
                'windows' => is_array($windows) ? $windows : [],
                'note' => $row['note'] === null ? null : (string) $row['note'],
            ];
        }

        return ['weekly_schedule' => $weekly, 'exceptions' => $items];
    }

    public function saveWeekly(BusinessScope $scope, array $schedule): array
    {
        $branchId = $this->branchId($scope);
        $normalized = $this->normalizeSchedule($schedule);
        $json = json_encode($normalized, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $statement = $this->connection->prepare(
            'INSERT INTO pos_branch_business_hours (business_id, branch_id, weekly_schedule)
             VALUES (:business_id, :branch_id, :schedule)
             ON DUPLICATE KEY UPDATE weekly_schedule = VALUES(weekly_schedule)'
        );
        $statement->execute([
            'business_id' => $scope->businessId,
            'branch_id' => $branchId,
            'schedule' => $json,
        ]);
        return ['weekly_schedule' => $normalized];
    }

    public function saveException(BusinessScope $scope, array $payload): array
    {
        $branchId = $this->branchId($scope);
        $channel = $payload['channel'] ?? null;
        $date = $payload['date'] ?? null;
        $closed = $payload['is_closed'] ?? false;
        $note = $payload['note'] ?? null;
        if (!is_string($channel) || !in_array($channel, self::CHANNELS, true)
            || !is_string($date) || !self::validDate($date)
            || !is_bool($closed)
            || ($note !== null && (!is_string($note) || self::unicodeLength($note) > 240))) {
            throw new HttpException(422, 'invalid_business_hours_exception', 'اطلاعات تعطیلی یا ساعت استثنایی معتبر نیست.');
        }
        $windows = $closed ? [] : self::normalizeWindows($payload['windows'] ?? null);
        $statement = $this->connection->prepare(
            'INSERT INTO pos_branch_business_hour_exceptions
                (business_id, branch_id, channel_code, local_date, is_closed, windows_json, note)
             VALUES (:business_id, :branch_id, :channel, :local_date, :is_closed, :windows, :note)
             ON DUPLICATE KEY UPDATE is_closed = VALUES(is_closed),
               windows_json = VALUES(windows_json), note = VALUES(note)'
        );
        $statement->execute([
            'business_id' => $scope->businessId,
            'branch_id' => $branchId,
            'channel' => $channel,
            'local_date' => $date,
            'is_closed' => $closed ? 1 : 0,
            'windows' => json_encode($windows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'note' => $note,
        ]);
        return ['channel' => $channel, 'date' => $date, 'is_closed' => $closed, 'windows' => $windows, 'note' => $note];
    }

    public function setOverride(BusinessScope $scope, array $payload): array
    {
        $branchId = $this->branchId($scope);
        $channel = $payload['channel'] ?? null;
        $state = $payload['state'] ?? null;
        $minutes = $payload['duration_minutes'] ?? null;
        if (!is_string($channel) || !in_array($channel, self::CHANNELS, true)
            || !is_string($state) || !in_array($state, ['open', 'closed'], true)
            || !is_int($minutes) || $minutes < 1 || $minutes > 1440) {
            throw new HttpException(422, 'invalid_business_hours_override', 'وضعیت یا مدت اعتبار تغییر موقت ساعات کاری معتبر نیست.');
        }
        $statement = $this->connection->prepare(
            'INSERT INTO pos_branch_business_hour_overrides
                (business_id, branch_id, channel_code, state_code, starts_at, expires_at)
             VALUES (:business_id, :branch_id, :channel, :state, UTC_TIMESTAMP(3),
                     DATE_ADD(UTC_TIMESTAMP(3), INTERVAL ' . $minutes . ' MINUTE))
             ON DUPLICATE KEY UPDATE state_code = VALUES(state_code),
               starts_at = VALUES(starts_at), expires_at = VALUES(expires_at)'
        );
        $statement->execute([
            'business_id' => $scope->businessId,
            'branch_id' => $branchId,
            'channel' => $channel,
            'state' => $state,
        ]);
        return ['channel' => $channel, 'state' => $state, 'duration_minutes' => $minutes];
    }

    /** Returns true only when the requested channel is open at the current instant. */
    public function isOpen(BusinessScope $scope, string $channel): bool
    {
        $branchId = $this->branchId($scope);
        if (!in_array($channel, self::CHANNELS, true)) return false;

        $override = $this->connection->prepare(
            'SELECT state_code FROM pos_branch_business_hour_overrides
             WHERE business_id = :business_id AND branch_id = :branch_id
               AND channel_code = :channel
               AND starts_at <= UTC_TIMESTAMP(3) AND expires_at > UTC_TIMESTAMP(3)
             LIMIT 1'
        );
        $override->execute(['business_id' => $scope->businessId, 'branch_id' => $branchId, 'channel' => $channel]);
        $overrideState = $override->fetchColumn();
        if (is_string($overrideState)) return $overrideState === 'open';

        $timezoneQuery = $this->connection->prepare(
            'SELECT COALESCE(NULLIF(br.timezone, ""), b.timezone)
             FROM pos_branches br INNER JOIN pos_businesses b ON b.id = br.business_id
             WHERE br.id = :branch_id AND br.business_id = :business_id LIMIT 1'
        );
        $timezoneQuery->execute(['branch_id' => $branchId, 'business_id' => $scope->businessId]);
        $timezoneName = $timezoneQuery->fetchColumn();
        if (!is_string($timezoneName) || $timezoneName === '') return false;
        try {
            $timezone = new DateTimeZone($timezoneName);
        } catch (\Throwable) {
            return false;
        }
        $localNow = new DateTimeImmutable('now', $timezone);
        $localDate = $localNow->format('Y-m-d');
        $localTime = $localNow->format('H:i:s');

        $exception = $this->connection->prepare(
            'SELECT is_closed, windows_json FROM pos_branch_business_hour_exceptions
             WHERE business_id = :business_id AND branch_id = :branch_id
               AND channel_code = :channel AND local_date = :local_date LIMIT 1'
        );
        $exception->execute([
            'business_id' => $scope->businessId, 'branch_id' => $branchId,
            'channel' => $channel, 'local_date' => $localDate,
        ]);
        $exceptionRow = $exception->fetch(PDO::FETCH_ASSOC);
        if (is_array($exceptionRow)) {
            if ((int) $exceptionRow['is_closed'] === 1) return false;
            $windows = json_decode((string) $exceptionRow['windows_json'], true);
            return self::timeIsWithin(is_array($windows) ? $windows : [], $localTime);
        }

        $scheduleQuery = $this->connection->prepare(
            'SELECT weekly_schedule FROM pos_branch_business_hours
             WHERE business_id = :business_id AND branch_id = :branch_id LIMIT 1'
        );
        $scheduleQuery->execute(['business_id' => $scope->businessId, 'branch_id' => $branchId]);
        $raw = $scheduleQuery->fetchColumn();
        $schedule = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($schedule)) return false;
        $windows = $schedule[$channel][(int) $localNow->format('N')] ?? [];
        return self::timeIsWithin(is_array($windows) ? $windows : [], $localTime);
    }

    private function normalizeSchedule(array $schedule): array
    {
        $result = ['pos' => [], 'storefront' => []];
        foreach (self::CHANNELS as $channel) {
            $days = $schedule[$channel] ?? [];
            if (!is_array($days)) {
                throw new HttpException(422, 'invalid_weekly_schedule', 'ساختار ساعات هفتگی معتبر نیست.');
            }
            foreach ($days as $day => $windows) {
                if (!is_string((string) $day) && !is_int($day)) continue;
                $dayNumber = filter_var((string) $day, FILTER_VALIDATE_INT);
                if ($dayNumber === false || $dayNumber < 1 || $dayNumber > 7) {
                    throw new HttpException(422, 'invalid_weekly_schedule', 'شماره روز هفته باید بین ۱ تا ۷ باشد.');
                }
                $result[$channel][(string) $dayNumber] = self::normalizeWindows($windows);
            }
            ksort($result[$channel], SORT_NUMERIC);
        }
        return $result;
    }

    private static function normalizeWindows(mixed $windows): array
    {
        if (!is_array($windows) || count($windows) > 4) {
            throw new HttpException(422, 'invalid_business_hours_windows', 'برای هر روز حداکثر چهار بازه زمانی معتبر است.');
        }
        $normalized = [];
        foreach ($windows as $window) {
            if (!is_array($window) || !is_string($window['open'] ?? null)
                || !is_string($window['close'] ?? null)
                || !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/', $window['open'])
                || !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/', $window['close'])
                || $window['open'] >= $window['close']) {
                throw new HttpException(422, 'invalid_business_hours_windows', 'بازه زمانی باید از ساعت شروع تا پایان همان روز باشد.');
            }
            $normalized[] = ['open' => $window['open'], 'close' => $window['close']];
        }
        usort($normalized, static fn(array $a, array $b): int => strcmp($a['open'], $b['open']));
        for ($i = 1; $i < count($normalized); $i++) {
            if ($normalized[$i]['open'] < $normalized[$i - 1]['close']) {
                throw new HttpException(422, 'overlapping_business_hours_windows', 'بازه‌های زمانی یک روز نباید هم‌پوشانی داشته باشند.');
            }
        }
        return $normalized;
    }

    private static function timeIsWithin(array $windows, string $time): bool
    {
        foreach ($windows as $window) {
            if (is_array($window) && is_string($window['open'] ?? null)
                && is_string($window['close'] ?? null)
                && $time >= $window['open'] . ':00' && $time < $window['close'] . ':00') {
                return true;
            }
        }
        return false;
    }

    private function branchId(BusinessScope $scope): int
    {
        if ($scope->branchId === null || $scope->branchId < 1) {
            throw new HttpException(400, 'branch_context_required', 'ابتدا شعبه فعال را انتخاب کنید.');
        }
        return $scope->branchId;
    }

    private static function unicodeLength(string $value): int
    {
        $count = preg_match_all('/./us', $value);
        return $count === false ? PHP_INT_MAX : $count;
    }

    private static function validDate(string $date): bool
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) return false;
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        return $parsed !== false
            && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
            && $parsed->format('Y-m-d') === $date;
    }
}
