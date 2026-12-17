<?php

declare(strict_types=1);

namespace EducationERP\\Core\\Analytics;

use InvalidArgumentException;

final class AnalyticsReportPolicy
{
    public const REPORTS = [
        'students' => ['label' => 'Student enrollment register', 'permission' => 'student.records.view'],
        'student_attendance' => ['label' => 'Student attendance summary', 'permission' => 'attendance.view'],
        'fee_collections' => ['label' => 'Fee collection summary', 'permission' => 'admission.finance.view'],
        'staff_attendance' => ['label' => 'Staff attendance summary', 'permission' => 'staff.attendance.view'],
        'payroll' => ['label' => 'Finalized payroll register', 'permission' => 'staff.payroll.view'],
    ];

    public static function validateReport(string $report): string
    {
        if (!isset(self::REPORTS[$report])) {
            throw new InvalidArgumentException('Select a valid analytics report.');
        }
        return $report;
    }

    public static function validateDateRange(string $from, string $to, ?string $today = null): array
    {
        $today ??= gmdate('Y-m-d');
        foreach ([$from, $to, $today] as $date) {
            $parsed = \\DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            if (!$parsed || $parsed->format('Y-m-d') !== $date) {
                throw new InvalidArgumentException('Enter valid report dates.');
            }
        }
        if ($from < '2000-01-01' || $from > $to || $to > $today) {
            throw new InvalidArgumentException('The report date range is invalid or includes future dates.');
        }
        return ['from' => $from, 'to' => $to];
    }
}
