<?php
declare(strict_types=1);

/**
 * Where a notification leads: ['page?id=1', 'Open request'], or null when it
 * has no page of its own. Used by the bell in header.php and notifications.php.
 *
 * @return array{0:string,1:string}|null
 */
function ims_notification_link(?string $type, int $id): ?array
{
    $plain = [
        'appointment'     => ['appointments', 'Open appointments'],
        'employee_task'   => ['my-tasks', 'Open my tasks'],
        'leave'           => ['leave', 'Open leave'],
        'monthly_report_home' => ['monthly-reports', 'Open monthly reports'],
        'monthly_report_team' => ['monthly-reports?view=team', 'Open my team'],
        'pm_week_home'    => ['weekly-plans', 'Open weekly plans'],
        'pm_week_team'    => ['weekly-plans?view=team', 'Open my team'],
        'pm_dashboard'    => ['dashboard', 'Open dashboard'],
        'pm_round'        => ['quarterly-appraisals', 'Open quarterly appraisals'],
        'portfolio'       => ['portfolio', 'Open portfolio'],
        'hr_policy'       => ['my-hr', 'Open My HR Docs'],
        'hr_reminder'     => ['my-hr', 'Open My HR Docs'],
        'job_application' => ['recruitment', 'Open recruitment'],
        'attendance'      => ['staff-attendance', 'Open my attendance'],
        'attendance_advice' => ['staff-attendance', 'Open my attendance'],
        'attendance_correction' => ['staff-attendance?view=corrections', 'Open corrections'],
        'attendance_import' => ['staff-attendance?view=import', 'Open imports'],
        'file_watch'      => ['settings?tab=security', 'Review the files'],
        'account_deletion' => ['settings?tab=privacy', 'Open deletion requests'],
    ];
    $withId = [
        'it_support'             => ['it-support?id=', 'Open request'],
        'safeguarding_case'      => ['safeguarding?view=case&id=', 'Open case'],
        'requisition'            => ['requisitions?id=', 'Open petty cash request'],
        'esign'                  => ['esign?id=', 'Open document'],
        'event_registration'     => ['event-confirm?rid=', 'Confirm attendance'],
        'hr_interview'           => ['interview-scorecard?id=', 'Open scorecard'],
        'hr_recruitment'         => ['recruitment?view=interviews&job_id=', 'Open recruitment'],
        'activity_event_request' => ['activity-event-requests?id=', 'Open request'],
        'asset_request'          => ['manage_procurement?tab=assets&review=', 'Open asset request'],
        'purchase_request'       => ['manage_procurement?tab=purchases#pr-', 'Open purchase request'],
        'payment_voucher'        => ['payment-voucher?approve=', 'Open payment vouchers'],
        'app_comm_batch'         => ['application-communications?batch_id=', 'Open communication'],
        'app_comm_scope'         => ['application-communications?opportunity_id=', 'Open opportunity'],
        'application_review'     => ['review-applicant?id=', 'Open review'],
        'enquiry'                => ['enquiries?id=', 'Open enquiry'],
        'figures_funding'        => ['organization-figures?tab=funding&line=', 'Open figures'],
        'figures_risks'          => ['organization-figures?tab=risks&line=', 'Open figures'],
        'figures_finance'        => ['organization-figures?tab=finance&line=', 'Open figures'],
        'member_payment'         => ['view-payment?id=', 'Open payment'],
        'kpi'                    => ['view-kpi?id=', 'Open KPI'],
        'monthly_report'         => ['monthly-reports?view=report&id=', 'Open monthly report'],
        'pm_week'                => ['weekly-plans?view=read&id=', 'Open weekly plan'],
        'pm_plan'                => ['plans?plan=', 'Open plan'],
        'pm_action'              => ['action-tracker?id=', 'Open action'],
        'pm_change'              => ['plans?view=changes#change-', 'Open change'],
        'performance_appraisal'  => ['view-appraisal?id=', 'Open appraisal'],
    ];
    $type = trim((string)$type);

    // Refunds, purchases and concept notes in finance approval; "_talk" opens the internal discussion.
    if ($id > 0 && preg_match('/^fin_(refund|purchase|concept)(_talk)?$/', $type, $m)) {
        $page = ['refund' => 'staff-refunds?id=', 'purchase' => 'finance-approvals?type=purchase&id=', 'concept' => 'activity-event-requests?id='][$m[1]];
        return [$page . $id . (isset($m[2]) ? '#discussion' : ''), isset($m[2]) ? 'Open discussion' : 'Open request'];
    }

    if (isset($plain[$type])) {
        return $plain[$type];
    }

    return $id > 0 && isset($withId[$type]) ? [$withId[$type][0] . $id, $withId[$type][1]] : null;
}
