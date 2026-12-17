<?php
declare(strict_types=1);

use EducationERP\Core\Accounting\AccountingReportExportPolicy;

return static function (callable $assert): void {
    foreach (['trial_balance','income_statement','balance_sheet'] as $report) {
        $assert(AccountingReportExportPolicy::report($report)===$report,'Supported accounting report must be retained.');
    }
    foreach (['','unknown','../balance_sheet','income'] as $report) {
        $rejected=false;
        try { AccountingReportExportPolicy::report($report); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Unsupported accounting report must be rejected.');
    }
    foreach (['=1+1',' +SUM(A1:A2)','@cmd','-1+1',"\t=1+1"] as $value) {
        $assert(str_starts_with(AccountingReportExportPolicy::safeText($value),"'"),'Spreadsheet formula-like text must be neutralized.');
    }
    $assert(AccountingReportExportPolicy::safeText('School fees')==='School fees','Ordinary text must remain unchanged.');
};
