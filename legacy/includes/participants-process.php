<?php
require_once 'config.php';
require_once __DIR__ . '/participant-import.php';

check_role(['Administrator', 'Programs Lead', 'MEAL Lead', 'Project Officer']);

// Handle Add Beneficiary
if (isset($_POST['add_participant'])) {
    $first_name = sanitize_input($_POST['first_name']);
    $last_name = sanitize_input($_POST['last_name']);
    $gender = sanitize_input($_POST['gender']);
    $date_of_birth = !empty($_POST['date_of_birth']) ? sanitize_input($_POST['date_of_birth']) : null;
    $phone = sanitize_input($_POST['phone']);
    $email = sanitize_input($_POST['email']);
    $district = sanitize_input($_POST['district']);
    $subcounty = sanitize_input($_POST['subcounty']);
    $village = sanitize_input($_POST['village']);
    $education_level = sanitize_input($_POST['education_level']);
    $occupation = sanitize_input($_POST['occupation']);
    $is_pwd = isset($_POST['is_pwd']) ? 1 : 0;
    $disability_type = $is_pwd ? sanitize_input($_POST['disability_type']) : null;
    
    // Get linking information (from dropdown selections)
    $link_project_id = !empty($_POST['link_project_id']) ? intval($_POST['link_project_id']) : 0;
    $link_program_id = !empty($_POST['link_program_id']) ? intval($_POST['link_program_id']) : 0;
    
    // Get context for return navigation
    $context_return_project = !empty($_POST['context_return_project']) ? intval($_POST['context_return_project']) : 0;
    $context_return_program = !empty($_POST['context_return_program']) ? intval($_POST['context_return_program']) : 0;
    
    // Validate required fields
    if (empty($first_name) || empty($last_name) || empty($gender)) {
        send_notification($_SESSION['user_id'], 'First name, last name, and gender are required', 'danger');
        $redirect = $context_return_project ? "../participants?project=$context_return_project" : ($context_return_program ? "../participants?program=$context_return_program" : "../participants");
        header("Location: $redirect");
        exit();
    }
    
    // Validate date of birth if provided
    if ($date_of_birth) {
        $dob_timestamp = strtotime($date_of_birth);
        $today = strtotime('today');
        if ($dob_timestamp > $today) {
            send_notification($_SESSION['user_id'], 'Date of birth cannot be in the future', 'danger');
            $redirect = $context_return_project ? "../participants?project=$context_return_project" : ($context_return_program ? "../participants?program=$context_return_program" : "../participants");
            header("Location: $redirect");
            exit();
        }
    }
    
    // Check for duplicate beneficiary (same name and phone)
    if (!empty($phone)) {
        $check_stmt = $conn->prepare("SELECT beneficiary_id FROM beneficiaries WHERE first_name = ? AND last_name = ? AND phone = ?");
        $check_stmt->bind_param("sss", $first_name, $last_name, $phone);
        $check_stmt->execute();
        $check_result = $check_stmt->get_result();
        
        if ($check_result->num_rows > 0) {
            send_notification($_SESSION['user_id'], 'A Participant with this name and phone number already exists', 'warning');
            $redirect = $context_return_project ? "../participants?project=$context_return_project" : ($context_return_program ? "../participants?program=$context_return_program" : "../participants");
            header("Location: $redirect");
            exit();
        }
    }
    
    $stmt = $conn->prepare("INSERT INTO beneficiaries (first_name, last_name, gender, date_of_birth, phone, email, district, subcounty, village, education_level, occupation, is_pwd, pwd_type) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->bind_param("sssssssssssss", $first_name, $last_name, $gender, $date_of_birth, $phone, $email, $district, $subcounty, $village, $education_level, $occupation, $is_pwd, $disability_type);
    
    if ($stmt->execute()) {
        $new_beneficiary_id = $stmt->insert_id;
        $company_saved = pti_save_company($conn, (int)$new_beneficiary_id, sanitize_input($_POST['company'] ?? ''), true);
        $linked_to = [];
        
        // Link to project if link_project_id is selected
        if ($link_project_id > 0) {
            $project_check = $conn->query("SELECT project_id, project_name, project_code FROM projects WHERE project_id = $link_project_id");
            if ($project_check->num_rows > 0) {
                $project_data = $project_check->fetch_assoc();
                
                // Check if beneficiary is already linked to this project
                $link_check = $conn->query("SELECT * FROM project_beneficiaries WHERE project_id = $link_project_id AND beneficiary_id = $new_beneficiary_id");
                
                if ($link_check->num_rows == 0) {
                    $link_stmt = $conn->prepare("INSERT INTO project_beneficiaries (project_id, beneficiary_id, participation_type, status, enrollment_date) VALUES (?, ?, 'Other', 'Active', NOW())");
                    $link_stmt->bind_param("ii", $link_project_id, $new_beneficiary_id);
                    
                    if ($link_stmt->execute()) {
                        log_action($_SESSION['user_id'], 'Link Participant to Project', 'project_participants', $link_stmt->insert_id, "Linked beneficiary $new_beneficiary_id ($first_name $last_name) to project $link_project_id");
                        $linked_to[] = "project '{$project_data['project_code']}'";
                    }
                }
            }
        }
        
        // Link to program if link_program_id is selected
        if ($link_program_id > 0) {
            $program_check = $conn->query("SELECT id, program_name, program_code FROM programs WHERE id = $link_program_id");
            if ($program_check->num_rows > 0) {
                $program_data = $program_check->fetch_assoc();
                
                // Check if beneficiary is already linked to this program
                $link_check = $conn->query("SELECT * FROM programs_beneficiaries WHERE program_id = $link_program_id AND beneficiary_id = $new_beneficiary_id");
                
                if ($link_check->num_rows == 0) {
                    $link_stmt = $conn->prepare("INSERT INTO programs_beneficiaries (program_id, beneficiary_id, status, enrollment_date) VALUES (?, ?, 'Active', NOW())");
                    $link_stmt->bind_param("ii", $link_program_id, $new_beneficiary_id);
                    
                    if ($link_stmt->execute()) {
                        log_action($_SESSION['user_id'], 'Link Participant to Program', 'programs_participants', $link_stmt->insert_id, "Linked beneficiary $new_beneficiary_id ($first_name $last_name) to program $link_program_id");
                        $linked_to[] = "program '{$program_data['program_code']}'";
                    }
                }
            }
        }
        
        // Generate success message
        if (count($linked_to) > 0) {
            $link_message = " and linked to " . implode(" and ", $linked_to);
            send_notification($_SESSION['user_id'], "Participant added successfully{$link_message}", 'success');
        } else {
            send_notification($_SESSION['user_id'], 'Participant added successfully', 'success');
        }
        if (!$company_saved) {
            send_notification($_SESSION['user_id'], 'Participant added, but the company could not be saved', 'warning');
        }
        
        log_action($_SESSION['user_id'], 'Add Participant', 'participants', $new_beneficiary_id, "Added Participant: $first_name $last_name");
    } else {
        send_notification($_SESSION['user_id'], 'Error adding participant: ' . $conn->error, 'danger');
    }
    
    $redirect = $context_return_project ? "../participants?project=$context_return_project" : ($context_return_program ? "../participants?program=$context_return_program" : "../participants");
    header("Location: $redirect");
    exit();
}

// Handle Edit Beneficiary
if (isset($_POST['edit_beneficiary'])) {
    $beneficiary_id = intval($_POST['beneficiary_id']);
    $first_name = sanitize_input($_POST['first_name']);
    $last_name = sanitize_input($_POST['last_name']);
    $gender = sanitize_input($_POST['gender']);
    $date_of_birth = !empty($_POST['date_of_birth']) ? sanitize_input($_POST['date_of_birth']) : null;
    $phone = sanitize_input($_POST['phone']);
    $email = sanitize_input($_POST['email']);
    $district = sanitize_input($_POST['district']);
    $subcounty = sanitize_input($_POST['subcounty']);
    $village = sanitize_input($_POST['village']);
    $education_level = sanitize_input($_POST['education_level']);
    $occupation = sanitize_input($_POST['occupation']);
    $is_pwd = isset($_POST['is_pwd']) ? 1 : 0;
    $disability_type = $is_pwd ? sanitize_input($_POST['disability_type']) : null;
    
    // Get context for return navigation
    $context_return_project = !empty($_POST['context_return_project']) ? intval($_POST['context_return_project']) : 0;
    $context_return_program = !empty($_POST['context_return_program']) ? intval($_POST['context_return_program']) : 0;
    
    // Validate required fields
    if (empty($first_name) || empty($last_name) || empty($gender)) {
        send_notification($_SESSION['user_id'], 'First name, last name, and gender are required', 'danger');
        $redirect = $context_return_project ? "../participants?project=$context_return_project&edit=$beneficiary_id" : ($context_return_program ? "../participants?program=$context_return_program&edit=$beneficiary_id" : "../participants?edit=$beneficiary_id");
        header("Location: $redirect");
        exit();
    }
    
    // Validate date of birth if provided
    if ($date_of_birth) {
        $dob_timestamp = strtotime($date_of_birth);
        $today = strtotime('today');
        if ($dob_timestamp > $today) {
            send_notification($_SESSION['user_id'], 'Date of birth cannot be in the future', 'danger');
            $redirect = $context_return_project ? "../participants?project=$context_return_project&edit=$beneficiary_id" : ($context_return_program ? "../participants?program=$context_return_program&edit=$beneficiary_id" : "../participants?edit=$beneficiary_id");
            header("Location: $redirect");
            exit();
        }
    }
    
    require_once __DIR__ . '/event-people-sync.php';
    $previous_email = ev_people_current_email($conn, 'beneficiaries', 'beneficiary_id', (int)$beneficiary_id);

    $stmt = $conn->prepare("UPDATE beneficiaries SET first_name = ?, last_name = ?, gender = ?, date_of_birth = ?, phone = ?, email = ?, district = ?, subcounty = ?, village = ?, education_level = ?, occupation = ?, is_pwd = ?, pwd_type = ? WHERE beneficiary_id = ?");
    $stmt->bind_param("sssssssssssisi", $first_name, $last_name, $gender, $date_of_birth, $phone, $email, $district, $subcounty, $village, $education_level, $occupation, $is_pwd, $disability_type, $beneficiary_id);
    
    if ($stmt->execute()) {
        $company_saved = !isset($_POST['company']) || pti_save_company($conn, $beneficiary_id, sanitize_input($_POST['company']));
        // Event attendance sheets show the corrected name / email too.
        ev_sync_beneficiary_registrations($conn, (int)$beneficiary_id, $previous_email);
        log_action($_SESSION['user_id'], 'Edit Participant', 'participants', $beneficiary_id, "Updated participant: $first_name $last_name");
        send_notification(
            $_SESSION['user_id'],
            $company_saved ? 'Participant updated successfully' : 'Participant updated, but the company could not be saved',
            $company_saved ? 'success' : 'warning'
        );
    } else {
        send_notification($_SESSION['user_id'], 'Error updating participant: ' . $conn->error, 'danger');
    }
    
    // Check if should redirect to details page
    if (isset($_POST['redirect_to_details']) && $_POST['redirect_to_details'] == '1') {
        header("Location: ../participant-details?id=$beneficiary_id");
        exit();
    }
    
    $redirect = $context_return_project ? "../participants?project=$context_return_project" : ($context_return_program ? "../participants?program=$context_return_program" : "../participants");
    header("Location: $redirect");
    exit();
}

// Handle CSV Upload
if (isset($_POST['upload_csv'])) {
    $project_id = !empty($_POST['project_id']) ? intval($_POST['project_id']) : 0;
    $program_id = !empty($_POST['program_id']) ? intval($_POST['program_id']) : 0;
    
    if (!isset($_FILES['csv_file']) || $_FILES['csv_file']['error'] != UPLOAD_ERR_OK) {
        send_notification($_SESSION['user_id'], 'Please select a valid CSV file', 'danger');
        $redirect = $project_id ? "../participants?project=$project_id" : ($program_id ? "../participants?program=$program_id" : "../participants");
        header("Location: $redirect");
        exit();
    }
    
    $file = $_FILES['csv_file'];
    
    // Validate file type
    $file_ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if ($file_ext != 'csv') {
        send_notification($_SESSION['user_id'], 'Only CSV files are allowed', 'danger');
        $redirect = $project_id ? "../participants?project=$project_id" : ($program_id ? "../participants?program=$program_id" : "../participants");
        header("Location: $redirect");
        exit();
    }
    
    // Read CSV file
    $handle = fopen($file['tmp_name'], 'r');
    if ($handle === false) {
        send_notification($_SESSION['user_id'], 'Error reading CSV file', 'danger');
        $redirect = $project_id ? "../participants?project=$project_id" : ($program_id ? "../participants?program=$program_id" : "../participants");
        header("Location: $redirect");
        exit();
    }
    
    // Rows that name no project or program use the one this page was opened for.
    $targets = pti_targets($conn);
    $context_target = null;
    foreach ($targets as $target) {
        if (($project_id > 0 && $target['type'] === 'project' && $target['id'] === $project_id)
            || ($project_id === 0 && $program_id > 0 && $target['type'] === 'program' && $target['id'] === $program_id)) {
            $context_target = $target;
            break;
        }
    }

    $success_count = 0;
    $linked_existing = 0;
    $linked_by_target = [];
    $error_count = 0;
    $errors = [];
    $row_number = 1; // the heading row, so numbers match the spreadsheet
    
    // Skip BOM if present
    if (fread($handle, 3) !== "\xEF\xBB\xBF") {
        rewind($handle);
    }
    
    // Excel saves CSV with semicolons on some computers
    $data_start = ftell($handle);
    $first_line = (string)fgets($handle);
    $delimiter = substr_count($first_line, ';') > substr_count($first_line, ',') ? ';' : ',';
    fseek($handle, $data_start);
    
    // Read header row: it says which column is which
    $header_map = pti_header_map(fgetcsv($handle, 0, $delimiter) ?: []);
    if ($header_map === null) {
        fclose($handle);
        send_notification($_SESSION['user_id'], 'The first row must contain the template headings (First Name, Last Name, Gender...). Download the template and try again.', 'danger');
        $redirect = $project_id ? "../participants?project=$project_id" : ($program_id ? "../participants?program=$program_id" : "../participants");
        header("Location: $redirect");
        exit();
    }
    if (!isset($header_map['link_name']) && !$context_target) {
        fclose($handle);
        send_notification($_SESSION['user_id'], 'This file has no "Project/Program Name or Code" column. Download the new template, fill in the project or program for each participant and upload it again.', 'danger');
        header("Location: ../participants");
        exit();
    }
    
    // Process data rows
    while (($data = fgetcsv($handle, 0, $delimiter)) !== false) {
        $row_number++;
        $cell = static fn(string $key): string => isset($header_map[$key]) ? sanitize_input($data[$header_map[$key]] ?? '') : '';
        
        // Skip empty rows
        if (trim(implode('', $data)) === '') {
            continue;
        }
        
        // Skip the template's instructions, its project list and its sample people
        // ("- " lines and the last three are from the older template)
        if (preg_match('/^(NOTE:|LIST:|INSTRUCTIONS:|VALID VALUES:|DELETE THE SAMPLE|- )/i', trim((string)($data[0] ?? '')))
            || in_array(strtolower($cell('email')), pti_sample_emails(), true)) {
            continue;
        }
        
        $first_name = $cell('first_name');
        $last_name = $cell('last_name');
        $gender = ucfirst(strtolower($cell('gender')));
        $date_of_birth = $cell('date_of_birth') ?: null;
        $phone = $cell('phone');
        $email = $cell('email');
        $district = $cell('district');
        $subcounty = $cell('subcounty');
        $village = $cell('village');
        $education_level = $cell('education_level');
        $occupation = $cell('occupation');
        $company = $cell('company');
        $is_pwd_text = strtolower($cell('is_pwd'));
        $disability_type = $cell('disability_type');
        $link_type = $cell('link_type');
        $link_name = $cell('link_name');
        
        // Validate required fields
        if (empty($first_name)) {
            $errors[] = "Row $row_number: First name is required";
            $error_count++;
            continue;
        }
        
        if (empty($last_name)) {
            $errors[] = "Row $row_number: Last name is required";
            $error_count++;
            continue;
        }
        
        if (empty($gender)) {
            $errors[] = "Row $row_number: Gender is required";
            $error_count++;
            continue;
        }
        
        // Validate gender
        $valid_genders = ['Male', 'Female', 'Other'];
        if (!in_array($gender, $valid_genders)) {
            $errors[] = "Row $row_number: Invalid gender '$gender'. Must be: " . implode(', ', $valid_genders);
            $error_count++;
            continue;
        }
        
        // Validate date of birth if provided
        if ($date_of_birth) {
            $dob_timestamp = strtotime($date_of_birth);
            if ($dob_timestamp === false) {
                $errors[] = "Row $row_number: Invalid date format '$date_of_birth'. Use YYYY-MM-DD";
                $error_count++;
                continue;
            }
            $today = strtotime('today');
            if ($dob_timestamp > $today) {
                $errors[] = "Row $row_number: Date of birth cannot be in the future";
                $error_count++;
                continue;
            }
        }
        
        // Validate education level if provided
        if ($education_level && !in_array($education_level, ['None', 'Primary', 'Secondary', 'Tertiary', 'University'])) {
            $errors[] = "Row $row_number: Invalid education level '$education_level'";
            $error_count++;
            continue;
        }
        
        // Which project or program is this participant for?
        if ($context_target && $link_name === '') {
            $target = $context_target;
        } else {
            [$target, $problem] = pti_resolve($targets, $link_type, $link_name);
            if (!$target) {
                $errors[] = "Row $row_number: $problem";
                $error_count++;
                continue;
            }
        }
        $target_label = $target['type'] . ' ' . ($target['code'] !== '' ? $target['code'] : $target['name']);
        
        // Convert PWD text to boolean
        $is_pwd = in_array($is_pwd_text, ['yes', 'y', '1', 'true']) ? 1 : 0;
        
        // Check for duplicate (same name and phone)
        if (!empty($phone)) {
            $check_stmt = $conn->prepare("SELECT beneficiary_id FROM beneficiaries WHERE first_name = ? AND last_name = ? AND phone = ?");
            $check_stmt->bind_param("sss", $first_name, $last_name, $phone);
            $check_stmt->execute();
            $check_result = $check_stmt->get_result();
            
            // Already registered: add them to this project or program, not a second time
            if ($existing = $check_result->fetch_assoc()) {
                $link_result = pti_link($conn, $target, (int)$existing['beneficiary_id']);
                pti_save_company($conn, (int)$existing['beneficiary_id'], $company, true);
                if ($link_result === 'linked') {
                    $linked_existing++;
                    $linked_by_target[$target_label] = ($linked_by_target[$target_label] ?? 0) + 1;
                } else {
                    $errors[] = $link_result === 'already'
                        ? "Row $row_number: $first_name $last_name with phone $phone is already in $target_label"
                        : "Row $row_number: $first_name $last_name is registered but could not be linked to $target_label";
                    $error_count++;
                }
                continue;
            }
        }
        
        // Insert beneficiary
        try {
            $stmt = $conn->prepare("INSERT INTO beneficiaries (first_name, last_name, gender, date_of_birth, phone, email, district, subcounty, village, education_level, occupation, is_pwd, pwd_type) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->bind_param("sssssssssssss", $first_name, $last_name, $gender, $date_of_birth, $phone, $email, $district, $subcounty, $village, $education_level, $occupation, $is_pwd, $disability_type);
            
            if ($stmt->execute()) {
                $new_beneficiary_id = $stmt->insert_id;
                
                $success_count++;
                if (!pti_save_company($conn, (int)$new_beneficiary_id, $company, true)) {
                    $errors[] = "Row $row_number: $first_name $last_name was added but the company could not be saved";
                    $error_count++;
                }
                if (pti_link($conn, $target, (int)$new_beneficiary_id) === 'failed') {
                    $errors[] = "Row $row_number: $first_name $last_name was added but could not be linked to $target_label";
                    $error_count++;
                } else {
                    $linked_by_target[$target_label] = ($linked_by_target[$target_label] ?? 0) + 1;
                }
            } else {
                $errors[] = "Row $row_number: Database error - " . $conn->error;
                $error_count++;
            }
        } catch (Exception $e) {
            $errors[] = "Row $row_number: " . $e->getMessage();
            $error_count++;
        }
    }
    
    fclose($handle);
    
    // Say what was added and where
    $done = [];
    if ($success_count > 0) {
        $done[] = "$success_count new " . ($success_count === 1 ? 'participant' : 'participants') . ' added';
    }
    if ($linked_existing > 0) {
        $done[] = "$linked_existing already registered and now linked";
    }
    $summary = implode(', ', $done);
    if ($linked_by_target) {
        $places = [];
        foreach ($linked_by_target as $label => $count) {
            $places[] = "$label ($count)";
        }
        $summary .= '. Linked to: ' . implode(', ', $places);
    }
    log_action($_SESSION['user_id'], 'CSV Bulk Upload', 'participants', 0, 'CSV upload: ' . ($summary ?: 'nothing added') . "; $error_count failed");
    
    $error_summary = implode('<br>', array_slice($errors, 0, 5));
    if (count($errors) > 5) {
        $error_summary .= '<br>... and ' . (count($errors) - 5) . ' more errors';
    }
    if ($summary !== '' && $error_count === 0) {
        send_notification($_SESSION['user_id'], "Import finished: $summary", 'success');
    } elseif ($summary !== '') {
        send_notification($_SESSION['user_id'], "Import finished: $summary<br>$error_count " . ($error_count === 1 ? 'row' : 'rows') . " with a problem:<br>$error_summary", 'warning');
    } else {
        send_notification($_SESSION['user_id'], $errors ? "CSV import failed:<br>$error_summary" : 'No participants found in this file. Fill in the template below its headings and upload it again.', 'danger');
    }
    
    $redirect = $project_id ? "../participants?project=$project_id" : ($program_id ? "../participants?program=$program_id" : "../participants");
    header("Location: $redirect");
    exit();
}

// Handle Delete Beneficiary
if (isset($_POST['delete_beneficiary']) && ims_allowed('participants.delete', ['Administrator'], 'Delete participants')) {
    $beneficiary_id = intval($_POST['beneficiary_id']);
    
    // Get context for return navigation
    $context_return_project = !empty($_POST['context_return_project']) ? intval($_POST['context_return_project']) : 0;
    $context_return_program = !empty($_POST['context_return_program']) ? intval($_POST['context_return_program']) : 0;
    
    // Get beneficiary name for logging
    $beneficiary_result = $conn->query("SELECT first_name, last_name FROM beneficiaries WHERE beneficiary_id = $beneficiary_id");
    $beneficiary_data = $beneficiary_result->fetch_assoc();
    $beneficiary_name = ($beneficiary_data['first_name'] ?? '') . ' ' . ($beneficiary_data['last_name'] ?? '');
    
    // Check if beneficiary is linked to any projects or programs
    $project_check = $conn->query("SELECT COUNT(*) as count FROM project_beneficiaries WHERE beneficiary_id = $beneficiary_id");
    $project_count = $project_check->fetch_assoc()['count'];
    
    $program_check = $conn->query("SELECT COUNT(*) as count FROM programs_beneficiaries WHERE beneficiary_id = $beneficiary_id");
    $program_count = $program_check->fetch_assoc()['count'];
    
    $total_count = $project_count + $program_count;
    
    if ($total_count > 0) {
        $message = "Cannot delete participant. They are linked to $project_count project(s) and $program_count program(s). Remove them from all projects and programs first.";
        send_notification($_SESSION['user_id'], $message, 'danger');
    } else {
        if ($conn->query("DELETE FROM beneficiaries WHERE beneficiary_id = $beneficiary_id")) {
            log_action($_SESSION['user_id'], 'Delete Participant', 'participants', $beneficiary_id, "Deleted Participant: $beneficiary_name");
            send_notification($_SESSION['user_id'], 'Participant deleted successfully', 'success');
        } else {
            send_notification($_SESSION['user_id'], 'Error deleting participant: ' . $conn->error, 'danger');
        }
    }
    
    $redirect = $context_return_project ? "../participants?project=$context_return_project" : ($context_return_program ? "../participants?program=$context_return_program" : "../participants");
    header("Location: $redirect");
    exit();
}

// If no valid action, redirect to beneficiaries page
$project_id = !empty($_GET['project']) ? intval($_GET['project']) : 0;
$program_id = !empty($_GET['program']) ? intval($_GET['program']) : 0;
$redirect = $project_id ? "../participants?project=$project_id" : ($program_id ? "../participants?program=$program_id" : "../participants");
header("Location: $redirect");
exit();
?>