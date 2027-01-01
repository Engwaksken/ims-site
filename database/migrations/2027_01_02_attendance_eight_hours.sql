-- A full working day is 8 worked hours (break not included), no longer the first proposal of 4.
-- Changes only schedules still on 4 hours whose day is long enough. HR then confirms the policy again.
-- Verified reports are saved copies and do not change. Safe to run again. The page makes the same change by itself.
-- Undo: UPDATE att_schedules SET min_minutes = 240 WHERE min_minutes = 480;
--       ALTER TABLE att_schedules ALTER min_minutes SET DEFAULT 240;
--       (keep the full_day_minutes row, or the change is made again)

ALTER TABLE `att_schedules` ALTER `min_minutes` SET DEFAULT 480;

UPDATE `att_settings` SET `setting_value` = ''
WHERE `setting_key` = 'policy_confirmed'
  AND (SELECT COUNT(*) FROM (SELECT 1 FROM `att_settings` WHERE `setting_key` = 'full_day_minutes') d) = 0
  AND EXISTS (SELECT 1 FROM `att_schedules` WHERE `min_minutes` = 240 AND MOD(TIME_TO_SEC(`end_time`) - TIME_TO_SEC(`start_time`) + 86400, 86400) / 60 - `break_minutes` >= 480);

UPDATE `att_schedules` SET `min_minutes` = 480
WHERE `min_minutes` = 240
  AND MOD(TIME_TO_SEC(`end_time`) - TIME_TO_SEC(`start_time`) + 86400, 86400) / 60 - `break_minutes` >= 480
  AND NOT EXISTS (SELECT 1 FROM `att_settings` WHERE `setting_key` = 'full_day_minutes');

INSERT IGNORE INTO `att_settings` (`setting_key`, `setting_value`) VALUES ('full_day_minutes', '480');
