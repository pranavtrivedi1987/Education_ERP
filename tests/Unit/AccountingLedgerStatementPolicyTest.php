<?php
declare(strict_types=1);

use EducationERP\Core\Accounting\AccountingLedgerStatementPolicy;

return static function (callable $assert): void {
    $valid=AccountingLedgerStatementPolicy::filters('42','2026-04-01','2026-04-30');
    $assert($valid===['account_id'=>42,'from'=>'2026-04-01','to'=>'2026-04-30'],'Valid ledger filters must be normalized.');
    foreach ([['0','2026-04-01','2026-04-30'],['abc','2026-04-01','2026-04-30'],['42','2026-04-31','2026-04-30'],['42','2026-05-01','2026-04-30']] as [$account,$from,$to]) {
        $rejected=false;
        try { AccountingLedgerStatementPolicy::filters($account,$from,$to); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Invalid ledger filters must be rejected.');
    }
    $assert(AccountingLedgerStatementPolicy::signedCents('125.50')===12550,'Positive ledger balances must preserve cents.');
    $assert(AccountingLedgerStatementPolicy::signedCents('-25.75')===-2575,'Negative ledger balances must preserve sign and cents.');
    $assert(AccountingLedgerStatementPolicy::runningBalance(10000,'asset',2500,500)===12000,'Asset balances must increase on debit and decrease on credit.');
    $assert(AccountingLedgerStatementPolicy::runningBalance(10000,'liability',500,2500)===12000,'Liability balances must increase on credit and decrease on debit.');
    $assert(AccountingLedgerStatementPolicy::runningBalance(10000,'expense',2500,500)===12000,'Expense balances must be debit-normal.');
    $assert(AccountingLedgerStatementPolicy::formatBalance(12550,'asset')==='125.50 Dr','Debit-normal balances must display Dr.');
    $assert(AccountingLedgerStatementPolicy::formatBalance(-2575,'asset')==='25.75 Cr','Negative debit-normal balances must display Cr.');
    $assert(AccountingLedgerStatementPolicy::formatBalance(12550,'income')==='125.50 Cr','Credit-normal balances must display Cr.');
    $assert(AccountingLedgerStatementPolicy::safeCsvText('=1+1')==="'=1+1",'Spreadsheet formulas must be neutralized.');
    $assert(AccountingLedgerStatementPolicy::safeCsvText('Regular narration')==='Regular narration','Ordinary CSV text must remain unchanged.');
};
