<?php
declare(strict_types=1);

use EducationERP\Core\Accounting\CashFlowStatementPolicy;

return static function (callable $assert): void {
    $result = CashFlowStatementPolicy::classifyJournal([
        ['flow_category'=>'cash','debit_amount'=>'150.00','credit_amount'=>'0.00'],
        ['flow_category'=>'operating','debit_amount'=>'0.00','credit_amount'=>'100.00'],
        ['flow_category'=>'financing','debit_amount'=>'0.00','credit_amount'=>'50.00'],
    ]);
    $assert($result === ['operating'=>10000,'investing'=>0,'financing'=>5000,'unclassified'=>0], 'Cash inflow must be allocated to counterpart classifications.');
    $outflow = CashFlowStatementPolicy::classifyJournal([
        ['flow_category'=>'cash','debit_amount'=>'0.00','credit_amount'=>'75.00'],
        ['flow_category'=>'investing','debit_amount'=>'75.00','credit_amount'=>'0.00'],
    ]);
    $assert($outflow['investing'] === -7500, 'Cash outflow must be negative.');
    $unknown = CashFlowStatementPolicy::classifyJournal([
        ['flow_category'=>'cash','debit_amount'=>'20.00','credit_amount'=>'0.00'],
        ['flow_category'=>'','debit_amount'=>'0.00','credit_amount'=>'20.00'],
    ]);
    $assert($unknown['unclassified'] === 2000, 'Unclassified counterpart movement must remain visible.');
    $excluded = CashFlowStatementPolicy::classifyJournal([
        ['flow_category'=>'cash','debit_amount'=>'0.00','credit_amount'=>'10.00'],
        ['flow_category'=>'excluded','debit_amount'=>'10.00','credit_amount'=>'0.00'],
    ]);
    $assert($excluded['unclassified'] === -1000, 'Excluded counterpart accounts must not hide cash movement from reconciliation.');
    $transfer = CashFlowStatementPolicy::classifyJournal([
        ['flow_category'=>'cash','debit_amount'=>'100.00','credit_amount'=>'100.00'],
    ]);
    $assert(array_sum($transfer) === 0, 'Cash-to-cash transfers with no net movement must not affect net cash.');
    $rejected = false;
    try { CashFlowStatementPolicy::validateClassification('unknown'); } catch (InvalidArgumentException) { $rejected = true; }
    $assert($rejected, 'Unknown classifications must be rejected.');
};
