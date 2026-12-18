#!/usr/bin/env python3
"""Static consistency checks for the versioned MariaDB migration set.

This does not replace executing migrations on MariaDB 10.11+.
"""
from __future__ import annotations

import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
MIGRATIONS = ROOT / "database" / "migrations"
EXPECTED_TABLES = {
    "000_create_migration_registry.sql": 1,
    "001_create_platform_organization_auth.sql": 11,
    "002_platform_tenant_settings_and_auth_security.sql": 13,
    "003_academic_foundation.sql": 13,
    "004_student_identity_and_enrollment.sql": 11,
    "005_admission_management.sql": 22,
    "006_fees_and_financial_transactions.sql": 12,
    "007_system_infrastructure.sql": 12,
    "008_admin_academic_permissions.sql": 0,
    "009_admission_application_permissions.sql": 0,
    "010_admission_document_permissions.sql": 0,
    "011_admission_finance_and_enrollment.sql": 0,
    "012_admission_refund_workflow.sql": 1,
    "013_admission_concession_approval.sql": 2,
    "014_admission_recurring_installments.sql": 1,
    "015_student_records_permissions.sql": 0,
    "016_student_attendance.sql": 2,
    "017_examinations_and_results.sql": 3,
    "018_timetable_management.sql": 1,
    "019_student_parent_portal.sql": 1,
    "020_student_fee_management.sql": 0,
    "021_staff_directory.sql": 1,
    "022_staff_attendance.sql": 2,
    "023_staff_leave_management.sql": 2,
    "024_staff_holiday_calendar.sql": 1,
    "025_staff_leave_entitlements.sql": 1,
    "026_staff_payroll.sql": 3,
    "027_staff_payroll_payments.sql": 1,
    "028_staff_attendance_payroll_deductions.sql": 1,
    "029_library_catalogue_circulation.sql": 3,
    "030_transport_management_foundation.sql": 5,
    "031_student_transport_allocations.sql": 2,
    "032_transport_fees_and_collections.sql": 3,
    "033_vehicle_maintenance_and_compliance.sql": 2,
    "034_transport_registers_and_reports.sql": 0,
    "035_inventory_management.sql": 8,
    "036_hostel_management.sql": 7,
    "037_hostel_visitor_management.sql": 1,
    "038_canteen_mess_management.sql": 5,
    "039_accounting_ledger_foundation.sql": 3,
    "040_accounting_source_integration.sql": 2,
    "041_bank_reconciliation.sql": 3,
    "042_bank_reconciliation_allocations.sql": 1,
    "043_payroll_accrual_accounting.sql": 2,
    "044_accounting_year_end_closing.sql": 1,
    "045_canteen_order_payment_settlement.sql": 1,
    "046_inventory_supplier_payment_settlement.sql": 1,
    "047_inventory_supplier_invoice_register.sql": 1,
    "048_inventory_supplier_invoice_gst_details.sql": 0,
    "049_inventory_supplier_invoice_input_gst_credit.sql": 0,
    "050_student_certificate_register.sql": 1,
    "051_canteen_meal_subscriptions_attendance.sql": 2,
    "052_announcements_and_in_app_notifications.sql": 1,
    "053_external_notification_delivery.sql": 2,
    "054_inventory_supplier_invoice_payment_allocations.sql": 1,
    "055_accounting_cash_flow_classifications.sql": 1,
    "056_audited_payroll_payment_reversals.sql": 1,
    "057_payroll_reversal_source_event_state.sql": 0,
    "058_student_certificate_revocation_permission.sql": 0,
    "059_canteen_refunds_and_reconciliation.sql": 0,
    "060_hostel_resident_outpasses.sql": 1,
    "061_hostel_incident_register.sql": 1,
    "062_hostel_roll_call_and_curfew.sql": 2,
    "063_hostel_maintenance_register.sql": 1,
    "064_hostel_room_inspections.sql": 2,
    "065_hostel_inspection_maintenance_links.sql": 1,
    "066_gst_return_workpapers.sql": 2,
    "067_tds_deductions_challans_returns.sql": 4,
    "068_pf_contributions_challans_ecr.sql": 4,
    "069_esi_contributions_challans_returns.sql": 4,
    "070_professional_tax_deductions_challans_returns.sql": 4,
    "071_student_homework_assignments.sql": 1,
    "072_homework_submissions_attachments_grading.sql": 2,
    "073_student_parent_leave_absence_requests.sql": 1,
    "074_staff_profile_change_requests.sql": 1,
    "075_communication_delivery_monitoring.sql": 1,
}


def validate_lexical_structure(sql: str, filename: str) -> list[str]:
    errors: list[str] = []
    depth = 0
    quote = None
    line_comment = False
    block_comment = False
    escaped = False
    tick = chr(96)

    index = 0
    while index < len(sql):
        char = sql[index]
        next_char = sql[index + 1] if index + 1 < len(sql) else ""

        if line_comment:
            if char == "\n":
                line_comment = False
            index += 1
            continue

        if block_comment:
            if char == "*" and next_char == "/":
                block_comment = False
                index += 2
            else:
                index += 1
            continue

        if quote is not None:
            if escaped:
                escaped = False
            elif char == "\\" and quote != tick:
                escaped = True
            elif char == quote:
                if next_char == quote:
                    index += 2
                    continue
                quote = None
            index += 1
            continue

        if char == "-" and next_char == "-" and (index + 2 >= len(sql) or sql[index + 2].isspace()):
            line_comment = True
            index += 2
            continue
        if char == "#":
            line_comment = True
            index += 1
            continue
        if char == "/" and next_char == "*":
            block_comment = True
            index += 2
            continue
        if char in ("'", '"', tick):
            quote = char
        elif char == "(":
            depth += 1
        elif char == ")":
            depth -= 1
            if depth < 0:
                errors.append(f"{filename}: closing parenthesis without matching opening parenthesis")
                depth = 0
        index += 1

    if quote is not None:
        errors.append(f"{filename}: unterminated quoted string or identifier")
    if block_comment:
        errors.append(f"{filename}: unterminated block comment")
    if depth != 0:
        errors.append(f"{filename}: unbalanced parentheses (depth={depth})")
    return errors


def main() -> int:
    errors: list[str] = []
    all_tables: list[str] = []
    all_references: list[tuple[str, str]] = []

    for filename, expected_count in EXPECTED_TABLES.items():
        path = MIGRATIONS / filename
        if not path.is_file():
            errors.append(f"Missing migration file: {filename}")
            continue

        sql = path.read_text(encoding="utf-8")
        errors.extend(validate_lexical_structure(sql, filename))
        tables = re.findall(
            r"CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?\s+([A-Za-z0-9_]+)",
            sql,
            flags=re.IGNORECASE,
        )
        references = re.findall(
            r"\bREFERENCES\s+([A-Za-z0-9_]+)\b",
            sql,
            flags=re.IGNORECASE,
        )
        engine_count = len(re.findall(r"ENGINE\s*=\s*InnoDB", sql, flags=re.IGNORECASE))

        if len(tables) != expected_count:
            errors.append(f"{filename}: expected {expected_count} tables, found {len(tables)}")
        if engine_count != len(tables):
            errors.append(f"{filename}: every table must explicitly use InnoDB")
        if re.search(r"ON\s+DELETE\s+CASCADE", sql, flags=re.IGNORECASE):
            errors.append(f"{filename}: cascading deletes are not permitted")
        if re.search(r"\b(DROP\s+TABLE|TRUNCATE\s+TABLE)\b", sql, flags=re.IGNORECASE):
            errors.append(f"{filename}: destructive table statements are not permitted")

        all_tables.extend(tables)
        all_references.extend((filename, table) for table in references)
        print(f"CHECK {filename}: {len(tables)} tables, {len(references)} foreign-key references")

    duplicates = sorted({name for name in all_tables if all_tables.count(name) > 1})
    if duplicates:
        errors.append("Duplicate table definitions: " + ", ".join(duplicates))

    table_set = set(all_tables)
    missing = sorted({target for _, target in all_references if target not in table_set})
    if missing:
        errors.append("Foreign keys reference unknown tables: " + ", ".join(missing))

    print(f"TOTAL TABLES: {len(all_tables)}")
    print(f"TOTAL FOREIGN-KEY REFERENCES: {len(all_references)}")
    if errors:
        for error in errors:
            print(f"ERROR: {error}", file=sys.stderr)
        return 1

    print("STATIC MIGRATION CHECKS PASSED (MariaDB execution is still required).")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
