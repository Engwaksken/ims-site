<?php

require_once 'includes/config.php';
require_once __DIR__ . '/includes/participant-import.php';

check_role(['Administrator', 'Programs Lead', 'MEAL Lead', 'Project Officer']);

// Opened from a project's or program's participants: fill that one in.
$project_id = (int)($_GET['project'] ?? $_GET['project_id'] ?? 0);
$program_id = (int)($_GET['program'] ?? $_GET['program_id'] ?? 0);

$targets = pti_targets($conn);
$context = null;
foreach ($targets as $target) {
    if ($project_id > 0 ? ($target['type'] === 'project' && $target['id'] === $project_id)
                        : ($program_id > 0 && $target['type'] === 'program' && $target['id'] === $program_id)) {
        $context = $target;
        break;
    }
}

$of_type = static fn(string $type): array => array_values(array_filter($targets, static fn(array $t): bool => $t['type'] === $type));
$projects = $of_type('project');
$programs = $of_type('program');
$ref = static fn(?array $t, string $fallback): string => $t ? ($t['code'] !== '' ? $t['code'] : $t['name']) : $fallback;

// Samples show a project by code, a program by code and one by its name.
$sample_links = $context
    ? array_fill(0, 3, [ucfirst($context['type']), $ref($context, '')])
    : [
        ['Project', $ref($projects[0] ?? null, 'PROJECT-CODE')],
        ['Program', $ref($programs[0] ?? null, 'PROGRAM-CODE')],
        ['Project', $projects[0]['name'] ?? 'Project name'],
    ];

$file_suffix = $context ? '_' . trim((string)preg_replace('/[^A-Za-z0-9]+/', '-', $ref($context, '')), '-') : '';
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="participants_template' . $file_suffix . '_' . date('Y-m-d') . '.csv"');

$output = fopen('php://output', 'w');
fwrite($output, "\xEF\xBB\xBF"); // UTF-8 BOM for Excel

fputcsv($output, array_values(pti_columns()));

[$john, $jane, $bob] = pti_sample_emails();
fputcsv($output, ['John', 'Doe', 'Male', ...$sample_links[0], '1990-05-15', '+256700000001', $john, 'Kampala', 'Central', 'Nakawa', 'University', 'Software Developer', 'Example Tech Ltd', 'No', '']);
fputcsv($output, ['Jane', 'Smith', 'Female', ...$sample_links[1], '1995-08-20', '+256700000002', $jane, 'Wakiso', 'Kira', 'Namugongo', 'Secondary', 'Trader', '', 'No', '']);
fputcsv($output, ['Bob', 'Johnson', 'Male', ...$sample_links[2], '1988-12-10', '+256700000003', $bob, 'Mukono', 'Mukono TC', 'Seeta', 'Tertiary', 'Mechanic', 'Example Garage', 'Yes', 'Physical']);

// The import skips every line whose first cell starts with NOTE: or LIST:.
$notes = [
    'INSTRUCTIONS: replace the sample rows above with your participants. Lines starting with NOTE: or LIST: are ignored.',
    'NOTE: Columns marked with * are required',
    'NOTE: Gender - Male, Female or Other',
    'NOTE: Project or Program - write Project or Program',
    'NOTE: Project/Program Name or Code - the exact name or the code, as in the list below. The code is safest.',
    'NOTE: To add one person to two projects or programs, give them two rows with the same name and phone',
    'NOTE: Date of Birth - YYYY-MM-DD (e.g. 1990-05-15)',
    'NOTE: Phone - +256700000000',
    'NOTE: Education Level - None, Primary, Secondary, Tertiary or University',
    'NOTE: Company - where the participant works or the business they own (optional)',
    'NOTE: Is PWD - Yes or No. If Yes, give the Disability Type (e.g. Visual, Physical, Hearing)',
];
fputcsv($output, ['']);
foreach ($notes as $note) {
    fputcsv($output, [$note]);
}

// Type and code sit under the columns they are copied into.
fputcsv($output, ['']);
fputcsv($output, ['LIST: Projects and programs you can use', '', '', 'Type', 'Code', 'Name']);
foreach ($context ? [$context] : $targets as $target) {
    fputcsv($output, ['LIST:', '', '', ucfirst($target['type']), $target['code'], $target['name']]);
}

fclose($output);
exit();
