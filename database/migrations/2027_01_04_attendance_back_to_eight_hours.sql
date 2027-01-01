-- The ED confirmed 8 worked hours a day: 08:00 to 17:00 without the lunch break.
-- Takes back 2027_01_03_attendance_nine_hours.sql where it ran. Run last; it changes nothing where 9 hours was never set.
-- HR then confirms the policy again. Verified reports do not change. Safe to run again. The page makes the same change by itself.
-- Undo: UPDATE att_schedules SET min_minutes = 540 WHERE min_minutes = 480;
--       and choose "Is part of the working day" for the lunch break under Staff Attendance > Settings > Policy.

ALTER TABLE `att_schedules` ALTER `min_minutes` SET DEFAULT 480;

UPDATE `att_schedules` SET `min_minutes` = 480
WHERE `min_minutes` = 540
  AND MOD(TIME_TO_SEC(`end_time`) - TIME_TO_SEC(`start_time`) + 86400, 86400) / 60 - `break_minutes` >= 480
  AND EXISTS (SELECT 1 FROM `att_settings` WHERE `setting_key` = 'full_day_minutes' AND `setting_value` = '540');

UPDATE `att_settings` SET `setting_value` = ''
WHERE `setting_key` IN ('policy_confirmed')
  AND (SELECT COUNT(*) FROM (SELECT 1 FROM `att_settings` WHERE `setting_key` = 'full_day_minutes' AND `setting_value` = '540') d) = 1;

DELETE FROM `att_settings`
WHERE `setting_key` = 'count_break'
  AND (SELECT COUNT(*) FROM (SELECT 1 FROM `att_settings` WHERE `setting_key` = 'full_day_minutes' AND `setting_value` = '540') d) = 1;

UPDATE `att_settings` SET `setting_value` = '480' WHERE `setting_key` = 'full_day_minutes' AND `setting_value` = '540';
