-- My Tasks: a start date for tasks of several days, and the weekly plan's share of longer or repeating tasks.
-- legacy/includes/task-reminders.php adds these by itself on first use; this file is for setting them up beforehand.
ALTER TABLE employee_tasks
    ADD COLUMN IF NOT EXISTS start_date DATE NULL,
    ADD COLUMN IF NOT EXISTS part_of INT UNSIGNED NULL;

CREATE INDEX IF NOT EXISTS idx_employee_tasks_part_of ON employee_tasks (part_of);
