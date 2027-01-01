-- Undo of the 2027_01_01 finance and attendance migrations. NOTHING IS DELETED: the tables are set aside under
-- another name, so every refund, payment, decision and punch can be brought back.
-- 1. Put the earlier program files back first (otherwise the pages make new, empty tables).
-- 2. Make a database backup, then run this file.
-- To bring everything back: rename rb_20270101_X to X again and deploy the new files.
-- Purchases that were waiting for Finance keep the status 'Under Review' and go on in the earlier process.
-- Concept notes sent after the change keep their steps; the earlier program handles them the same way.

RENAME TABLE
    fin_settings TO rb_20270101_fin_settings,
    fin_gates TO rb_20270101_fin_gates,
    fin_gate_actions TO rb_20270101_fin_gate_actions,
    fin_files TO rb_20270101_fin_files,
    fin_comments TO rb_20270101_fin_comments,
    fin_refunds TO rb_20270101_fin_refunds,
    fin_refund_items TO rb_20270101_fin_refund_items,
    fin_receipts TO rb_20270101_fin_receipts,
    fin_receipt_items TO rb_20270101_fin_receipt_items,
    fin_receipt_checks TO rb_20270101_fin_receipt_checks,
    fin_refund_payments TO rb_20270101_fin_refund_payments,
    att_settings TO rb_20270101_att_settings,
    att_log TO rb_20270101_att_log,
    att_schedules TO rb_20270101_att_schedules,
    att_assignments TO rb_20270101_att_assignments,
    att_people TO rb_20270101_att_people,
    att_imports TO rb_20270101_att_imports,
    att_raw TO rb_20270101_att_raw,
    att_events TO rb_20270101_att_events,
    att_days TO rb_20270101_att_days,
    att_exits TO rb_20270101_att_exits,
    att_corrections TO rb_20270101_att_corrections,
    att_reports TO rb_20270101_att_reports,
    att_report_rows TO rb_20270101_att_report_rows,
    att_advisories TO rb_20270101_att_advisories;

DELETE p FROM menu_role_permissions p JOIN menu_items m ON m.menu_id = p.menu_id WHERE m.page IN ('staff-refunds', 'finance-approvals', 'staff-attendance');
DELETE FROM menu_items WHERE page IN ('staff-refunds', 'finance-approvals', 'staff-attendance');
