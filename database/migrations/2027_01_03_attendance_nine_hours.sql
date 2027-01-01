-- A full working day is 9 hours with the lunch break, 08:00 to 17:00. Run after 2027_01_02_attendance_eight_hours.sql.
-- Changes only schedules on 8 hours whose day is at least 9 hours long. HR then confirms the policy again.
-- Verified reports are saved copies and do not change. Safe to run again. The page makes the same change by itself.
-- Undo: UPDATE att_schedules SET min_minutes = 480 WHERE min_minutes = 540;
--       ALTER TABLE att_schedules ALTER min_minutes SET DEFAULT 480;
--       and choose "Is taken off the hours" for the lunch break under Staff Attendance > Settings > Policy.

ALTER TABLE `att_schedules` ALTER `min_minutes` SET DEFAULT 540;

UPDATE `att_settings` SET `setting_value` = ''
WHERE `setting_key` = 'policy_confirmed'
  AND (SELECT COUNT(*) FROM (SELECT 1 FROM `att_settings` WHERE `setting_key` = 'full_day_minutes' AND `setting_value` = '540') d) = 0
  AND EXISTS (SELECT 1 FROM `att_schedules` WHERE `min_minutes` = 480 AND MOD(TIME_TO_SEC(`end_time`) - TIME_TO_SEC(`start_time`) + 86400, 86400) / 60 >= 540);

UPDATE `att_schedules` SET `min_minutes` = 540
WHERE `min_minutes` = 480
  AND MOD(TIME_TO_SEC(`end_time`) - TIME_TO_SEC(`start_time`) + 86400, 86400) / 60 >= 540
  AND NOT EXISTS (SELECT 1 FROM `att_settings` WHERE `setting_key` = 'full_day_minutes' AND `setting_value` = '540');

INSERT INTO `att_settings` (`setting_key`, `setting_value`) VALUES ('full_day_minutes', '540') ON DUPLICATE KEY UPDATE `setting_value` = '540';
