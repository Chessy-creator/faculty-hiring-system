<?php
/** Shared Philippine-time bounds for new and revised recruitment appointments. */
final class RecruitmentSchedulePolicy {
    public const START = '06:00';
    public const CLOSE = '18:00';
    public const ACTIVITY_MINUTES = 60;
    public const TRANSITION_MINUTES = 15;

    private static function timezone(): DateTimeZone { return new DateTimeZone('Asia/Manila'); }

    public static function parse(string $input): DateTimeImmutable {
        $input = trim($input);
        $format = str_contains($input, 'T') ? '!Y-m-d\TH:i' : (strlen($input) === 19 ? '!Y-m-d H:i:s' : '!Y-m-d H:i');
        $dt = DateTimeImmutable::createFromFormat($format, $input, self::timezone());
        $expected = ltrim($format, '!');
        if (!$dt || $dt->format($expected) !== $input) throw new RuntimeException('Enter a valid recruitment date and time.');
        return $dt;
    }

    public static function assertValid(string $input, int $minutes = self::ACTIVITY_MINUTES): void {
        $dt = self::parse($input);
        if ($dt <= new DateTimeImmutable('now', self::timezone())) throw new RuntimeException('Choose a future recruitment date and time. Past dates and elapsed time slots are unavailable.');
        $start = $dt->format('H:i');
        if ($start < self::START || $dt->modify('+'.$minutes.' minutes')->format('Y-m-d H:i') > $dt->format('Y-m-d').' '.self::CLOSE) {
            throw new RuntimeException('Recruitment activities must take place between 6:00 AM and 6:00 PM (Philippine time), including the full activity duration.');
        }
        if ((int)$dt->format('i') % 15 !== 0 || (int)$dt->format('s') !== 0) throw new RuntimeException('Choose a time in 15-minute increments.');
    }
}
