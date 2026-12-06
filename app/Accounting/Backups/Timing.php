<?php

namespace App\Accounting\Backups;

use Carbon\CarbonImmutable;

class Timing
{
    public static function next(object $settings, CarbonImmutable $after): CarbonImmutable
    {
        $after = $after->setTimezone('Europe/Istanbul');
        [$hour, $minute] = explode(':', $settings->send_time);
        $candidate = $after->startOfDay()->setTime((int) $hour, (int) $minute);
        if ($settings->frequency === 'monthly') {
            $candidate = $candidate->day(min($settings->monthday, $candidate->daysInMonth));
            if ($candidate->lessThanOrEqualTo($after)) {
                $candidate = $candidate->startOfMonth()->addMonth()->day(min($settings->monthday, $candidate->startOfMonth()->addMonth()->daysInMonth))->setTime((int) $hour, (int) $minute);
            }
        } elseif ($settings->frequency === 'weekly') {
            $candidate = $candidate->addDays(($settings->weekday - $candidate->dayOfWeekIso + 7) % 7);
            if ($candidate->lessThanOrEqualTo($after)) {
                $candidate = $candidate->addWeek();
            }
        } else {
            if ($candidate->lessThanOrEqualTo($after)) {
                $candidate = $candidate->addDays($settings->frequency === 'custom' ? $settings->interval_days : 1);
            }
        }

        return $candidate;
    }
}
