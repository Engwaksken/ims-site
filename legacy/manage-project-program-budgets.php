<?php
declare(strict_types=1);
require_once __DIR__.'/includes/config.php';require_once __DIR__.'/includes/currency.php';check_login();require_once __DIR__.'/includes/activity-requests.php';aer_ensure_schema($conn);require_once __DIR__.'/includes/budget-lines.php';
$role=(string)($_SESSION['role_name']??$_SESSION['role']??'');if(!in_array($role,['Administrator','Finance','Accountant'],true)){http_response_code(403);exit('Finance access required.');}
if(!isset($conn)||!$conn instanceof mysqli){http_response_code(500);exit('Database connection unavailable.');}
if(!bva_ensure_schema($conn)){http_response_code(500);exit('Budget codes are not set up. Ask an administrator to run database/migrations/2026_12_24_budget_vs_actual.sql.');}
if(empty($_SESSION['csrf_token']))$_SESSION['csrf_token']=bin2hex(random_bytes(32));
$currencies=['UGX'=>'Ugandan Shilling','USD'=>'US Dollar','EUR'=>'Euro','GBP'=>'British Pound','KES'=>'Kenyan Shilling','TZS'=>'Tanzanian Shilling','RWF'=>'Rwandan Franc','ETB'=>'Ethiopian Birr','CAD'=>'Canadian Dollar','AUD'=>'Australian Dollar'];
$message='';
$columns=['entity_type','entity_code','budget_code','activity_name','fiscal_year','currency','allocated_amount'];
if(($_GET['template']??'')==='1'){header('Content-Type: text/csv; charset=utf-8');header('Content-Disposition: attachment; filename="project-program-budget-template.csv"');$out=fopen('php://output','wb');fputcsv($out,$columns);fputcsv($out,['Project','PRJ-001','YSA-A-Y1-001','Project manager salary',date('Y'),'UGX','1000000']);fputcsv($out,['Program','PRG-001','ET-C-Y2-012','Demo day venue',date('Y'),'USD','5000']);fclose($out);exit;}

/**
 * Adds or updates one validated budget line. An edit names its line; an import
 * updates the line with the same code, or the same description and year.
 * $before = bva_compute() lines from before the save. Returns the line id.
 */
function mpb_store(mysqli $conn, array $row, array $before, int $editor): int
{
    $name = $row['code'] !== '' ? $row['code'] : $row['activity'];
    $byCode = $byName = 0;
    $stmt = $conn->prepare('SELECT budget_line_id, entity_type, entity_id, activity_name, fiscal_year, budget_code FROM project_program_budget_lines
        WHERE (budget_code IS NOT NULL AND budget_code = ?) OR (entity_type = ? AND entity_id = ? AND activity_name = ? AND fiscal_year = ?) FOR UPDATE');
    $stmt->bind_param('ssisi', $row['code'], $row['entity'], $row['id'], $row['activity'], $row['year']);
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $found) {
        if ($row['code'] !== '' && $found['budget_code'] === $row['code']) {
            $byCode = (int)$found['budget_line_id'];
        }
        if ($found['entity_type'] === $row['entity'] && (int)$found['entity_id'] === $row['id'] && (int)$found['fiscal_year'] === $row['year']
            && mb_strtolower($found['activity_name']) === mb_strtolower($row['activity'])) {
            $byName = (int)$found['budget_line_id'];
        }
    }
    $stmt->close();
    // Only an import updates a line it matches; the Add form must never overwrite one.
    $id = $row['line'] ?: ($row['add'] ? 0 : ($byCode ?: $byName));
    if ($byCode && $byCode !== $id) {
        throw new RuntimeException('Budget code ' . $row['code'] . ' is already used by another line.');
    }
    if ($byName && $byName !== $id) {
        throw new RuntimeException('"' . $row['activity'] . '" already has a budget line for ' . $row['year'] . '. Use a different description.');
    }
    if (!$id) {
        $stmt = $conn->prepare("INSERT INTO project_program_budget_lines (entity_type, entity_id, budget_code, activity_name, fiscal_year, currency, allocated_amount, updated_by) VALUES (?, ?, NULLIF(?, ''), ?, ?, ?, ?, ?)");
        $stmt->bind_param('sissisdi', $row['entity'], $row['id'], $row['code'], $row['activity'], $row['year'], $row['currency'], $row['amount'], $editor);
        if (!$stmt->execute()) {
            throw new RuntimeException('Budget line ' . $name . ' could not be saved.');
        }
        return (int)$conn->insert_id;
    }

    // Vouchers find a line by its code and concept notes by its description and year,
    // and every amount on it is in its currency: none of these may change once used.
    $old = $before[$id] ?? null;
    if (!$old && $row['line']) {
        throw new RuntimeException('That budget line no longer exists.');
    }
    if ($old) {
        if ($old['entity_type'] !== $row['entity'] || (int)$old['entity_id'] !== $row['id']) {
            throw new RuntimeException('Budget line ' . $name . ' belongs to another project or program.');
        }
        $hasVouchers = in_array('Voucher', array_column($old['entries']['expenses'], 'source'), true);
        if ($row['code'] !== '' && (string)$old['budget_code'] !== '' && $row['code'] !== $old['budget_code'] && $hasVouchers) {
            throw new RuntimeException('Payment vouchers already quote ' . $old['budget_code'] . ', so its code cannot change.');
        }
        if ((mb_strtolower($old['activity_name']) !== mb_strtolower($row['activity']) || (int)$old['fiscal_year'] !== $row['year']) && $old['note_count'] > 0) {
            throw new RuntimeException('Approved concept notes use "' . $old['activity_name'] . '" (' . $old['fiscal_year'] . '), so its description and year cannot change.');
        }
        if ($old['currency'] !== $row['currency'] && ($old['entries']['revisions'] || $old['entries']['expenses'])) {
            throw new RuntimeException('Budget line ' . $name . ' already has revisions or expenses in ' . $old['currency'] . ', so its currency cannot change.');
        }
    }
    $stmt = $conn->prepare("UPDATE project_program_budget_lines SET budget_code = COALESCE(NULLIF(?, ''), budget_code), activity_name = ?, fiscal_year = ?, currency = ?, allocated_amount = ?, updated_by = ? WHERE budget_line_id = ?");
    $stmt->bind_param('ssisdii', $row['code'], $row['activity'], $row['year'], $row['currency'], $row['amount'], $editor, $id);
    if (!$stmt->execute()) {
        throw new RuntimeException('Budget line ' . $name . ' could not be saved.');
    }
    return $id;
}

/** bva_compute() lines, each with the number of approved concept notes on it. */
function mpb_lines(mysqli $conn): array
{
    $data = bva_compute($conn);
    foreach ($data['lines'] as &$line) {
        $line['note_count'] = 0;
    }
    unset($line);
    foreach ($data['notes'] as $note) {
        $data['lines'][$note['line_id']]['note_count']++;
    }
    return $data['lines'];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals((string)$_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(419);
        exit('Invalid form token.');
    }
    $action = (string)($_POST['action'] ?? '');
    $incoming = [];
    if ($action === 'save') {
        $row = ['line' => (int)($_POST['budget_line_id'] ?? 0), 'budget_code' => ''];
        foreach (['entity_type', 'entity_code', 'activity_name', 'fiscal_year', 'currency', 'allocated_amount'] as $field) {
            $row[$field] = trim((string)($_POST[$field] ?? ''));
        }
        // The code is put together from its parts; without a number the next free one is used.
        $prefix = bva_clean_code((string)($_POST['code_prefix'] ?? ''));
        $letter = bva_clean_code((string)($_POST['code_category'] ?? ''));
        $projectYear = (int)($_POST['code_year'] ?? 0);
        $number = (int)($_POST['code_number'] ?? 0);
        if ($prefix === '' || !isset(bva_categories($conn)[$letter]) || $projectYear < 1 || $projectYear > 99 || $number < 0 || $number > 9999) {
            $message = 'Give the budget code: prefix, category and project year.';
        } else {
            $row['budget_code'] = $number ? "$prefix-$letter-Y$projectYear-" . str_pad((string)$number, 3, '0', STR_PAD_LEFT) : bva_next_code($conn, $prefix, $letter, $projectYear);
            $incoming[] = $row;
        }
    } elseif ($action === 'import') {
        $file = $_FILES['budget_file'] ?? null;
        if (!$file || $file['error'] !== UPLOAD_ERR_OK || strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION)) !== 'csv') {
            $message = 'Choose a valid CSV file.';
        } else {
            $fh = fopen((string)$file['tmp_name'], 'rb');
            $headers = $fh ? fgetcsv($fh) : false;
            $headers = is_array($headers) ? array_map(static fn($v): string => strtolower(trim((string)$v, " \t\n\r\0\x0B\xEF\xBB\xBF")), $headers) : [];
            // Files made with the older template have no budget_code column.
            if ($headers !== $columns && $headers !== array_values(array_diff($columns, ['budget_code']))) {
                $message = 'CSV headers must be: ' . implode(',', $columns) . '.';
            } else {
                while (($cells = fgetcsv($fh)) !== false) {
                    if ($cells === [null]) {
                        continue;
                    }
                    if (count($cells) !== count($headers)) {
                        $message = 'A CSV row has the wrong number of columns.';
                        break;
                    }
                    $incoming[] = array_combine($headers, array_map('trim', $cells)) + ['budget_code' => '', 'line' => 0];
                    if (count($incoming) > 1000) {
                        $message = 'The upload limit is 1,000 rows.';
                        break;
                    }
                }
            }
            if ($fh) {
                fclose($fh);
            }
        }
    } else {
        $message = 'Unknown budget action.';
    }
    if ($message === '' && !$incoming) {
        $message = 'No budget rows were provided.';
    }

    $validated = [];
    foreach ($message === '' ? $incoming : [] as $row) {
        $code = bva_clean_code($row['budget_code']);
        $year = filter_var($row['fiscal_year'], FILTER_VALIDATE_INT);
        $currency = strtoupper($row['currency']);
        $amount = filter_var(str_replace(',', '', $row['allocated_amount']), FILTER_VALIDATE_FLOAT);
        if (!in_array($row['entity_type'], ['Project', 'Program'], true) || $row['entity_code'] === '' || $row['activity_name'] === '' || mb_strlen($row['activity_name']) > 255
            || $year === false || $year < 2000 || $year > 2100 || !isset($currencies[$currency]) || $amount === false || $amount < 0) {
            $message = 'A budget row has invalid values. Nothing was saved.';
            break;
        }
        if ($code !== '' && !preg_match(BVA_CODE_PATTERN, $code)) {
            $message = 'Budget code ' . $code . ' is not in the format YSA-A-Y1-001. Nothing was saved.';
            break;
        }
        $isProject = $row['entity_type'] === 'Project';
        $find = $conn->prepare($isProject ? 'SELECT project_id id FROM projects WHERE project_code=? LIMIT 1' : 'SELECT id FROM programs WHERE program_code=? LIMIT 1');
        $find->bind_param('s', $row['entity_code']);
        $find->execute();
        $found = $find->get_result()->fetch_assoc();
        $find->close();
        if (!$found) {
            $message = 'Unknown ' . $row['entity_type'] . ' code ' . $row['entity_code'] . '. Nothing was saved.';
            break;
        }
        $validated[] = ['line' => (int)$row['line'], 'add' => $action === 'save' && !$row['line'], 'code' => $code, 'entity' => $row['entity_type'], 'id' => (int)$found['id'], 'activity' => $row['activity_name'],
            'year' => (int)$year, 'currency' => $currency, 'amount' => (float)$amount];
    }

    if ($message === '' && $validated) {
        $conn->begin_transaction();
        try {
            $before = mpb_lines($conn);
            $saved = [];
            foreach ($validated as $row) {
                $saved[] = mpb_store($conn, $row, $before, (int)$_SESSION['user_id']);
            }
            $after = bva_compute($conn)['lines'];
            foreach ($saved as $id) {
                if (isset($before[$id]) && $after[$id]['current'] < $before[$id]['current'] && $after[$id]['remaining'] < 0) {
                    throw new RuntimeException(($after[$id]['budget_code'] ?: $after[$id]['activity_name']) . ' cannot go below its expenses and commitments ('
                        . $after[$id]['currency'] . ' ' . number_format($after[$id]['revised'], 2) . ').');
                }
            }
            $conn->commit();
            $message = count($validated) . ' budget line(s) saved.';
        } catch (Throwable $e) {
            $conn->rollback();
            error_log('manage-project-program-budgets: ' . $e->getMessage());
            $message = $e instanceof RuntimeException ? $e->getMessage() : 'Budget save failed. No rows were saved.';
        }
    }
}
$projects=$conn->query('SELECT project_code code,project_name name FROM projects ORDER BY project_name');$programs=$conn->query('SELECT program_code code,program_name name FROM programs ORDER BY program_name');
$rows=array_values(bva_compute($conn)['lines']);$categories=bva_categories($conn);
// The code prefix already used by each project/program, offered on new lines.
$prefixes=[];foreach($rows as $row)if($parts=bva_code_parts((string)$row['budget_code']))$prefixes[$row['entity_type'].'|'.$row['entity_code']]=$parts[0];
// Headline totals in USD: UGX lines are converted at the System Settings rate; other currencies get their own card.
$fxRate=ims_usd_ugx_rate($conn);$counts=['lines'=>count($rows),'USD_allocated'=>0.0,'USD_committed'=>0.0];$byCurrency=[];foreach($rows as $row){$c=strtoupper((string)$row['currency']);$alloc=ims_convert_amount($row['current'],$c,'USD',$fxRate);$comm=ims_convert_amount($row['revised'],$c,'USD',$fxRate);if($alloc===null){$byCurrency[$c]=($byCurrency[$c]??0)+$row['current'];continue;}$counts['USD_allocated']+=$alloc;$counts['USD_committed']+=(float)$comm;}
// A failed modal form reopens that modal with its message and the values entered.
$messageOk=(bool)preg_match('/budget line\(s\) saved\.$/',$message);$mpbModal='';$mpbValues=[];
if($_SERVER['REQUEST_METHOD']==='POST'&&$message!==''&&!$messageOk){$postedAction=(string)($_POST['action']??'');$mpbModal=$postedAction==='save'?'budgetModal':($postedAction==='import'?'importModal':'');if($postedAction==='save')foreach(['budget_line_id','entity_type','entity_code','code_prefix','code_category','code_year','code_number','activity_name','fiscal_year','currency','allocated_amount'] as $field)$mpbValues[$field]=(string)($_POST[$field]??'');}
$page_title='Manage Project/Program Budgets';require_once __DIR__.'/includes/header.php';function mpb_h($v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
?>
<style>
.mpb{max-width:1320px;margin:0 auto;padding:24px;display:grid;grid-template-columns:minmax(0,1fr);gap:22px;color:var(--ink-900)}
.mpb-card{background:var(--surface-card);border:1px solid var(--border);border-radius:var(--radius-lg);padding:22px;box-shadow:var(--shadow-sm)}
.mpb-actions{display:flex;flex-wrap:wrap;gap:12px;align-items:center}.mpb form{display:flex;flex-wrap:wrap;align-items:end;gap:14px;margin:14px 0}.mpb label{display:grid;gap:6px;flex:1 1 190px;font-weight:600;color:var(--ink-700)}
.mpb input,.mpb select{min-height:42px;padding:9px 12px;border:1px solid var(--border);border-radius:var(--radius-sm);background:var(--surface-card);color:var(--ink-900);font:inherit}.mpb button,.mpb .mpb-button{min-height:42px;padding:9px 16px;border:0;border-radius:var(--radius-sm);background:var(--brand-600);color:var(--ink-0);text-decoration:none;font-weight:600;cursor:pointer;display:inline-flex;align-items:center;justify-content:center}.mpb button:hover,.mpb .mpb-button:hover{background:var(--brand-700)}
.mpb-table-wrap{overflow:auto}.mpb table{width:100%;min-width:960px;border-collapse:collapse}.mpb th,.mpb td{padding:12px;border-bottom:1px solid var(--border);text-align:left;color:var(--ink-700)}.mpb th{background:var(--surface-hover);color:var(--ink-900);text-transform:uppercase;font-size:.8rem}.mpb .note{color:var(--ink-400)}.mpb-modal{margin:auto;width:min(900px,calc(100vw - 24px));max-height:90vh;overflow:auto;padding:24px;border:1px solid var(--border);border-radius:var(--radius-lg);background:var(--surface-card);color:var(--ink-900);box-shadow:var(--shadow-xl)}.mpb-modal::backdrop{background:rgba(13,17,23,.58)}.mpb-modal-head{display:flex;justify-content:space-between;align-items:center;gap:12px}.mpb-modal-head button{background:var(--surface-hover);color:var(--ink-900)}
.mpb th.num,.mpb td.num{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}.mpb td.num small{display:block;color:var(--ink-400);font-size:.72rem;font-weight:600;letter-spacing:.04em}.mpb-negative{color:var(--red-fg,#b42318)!important}
.mpb-burn{display:grid;gap:5px;min-width:110px}.mpb-burn span{font-weight:700;font-variant-numeric:tabular-nums;color:var(--ink-900)}.mpb-burn-track{height:6px;border-radius:999px;background:var(--surface-hover);overflow:hidden}.mpb-burn-fill{display:block;height:100%;border-radius:inherit;background:var(--green-fg,#12805c)}.mpb-burn.is-warn .mpb-burn-fill{background:var(--amber-fg,#c27803)}.mpb-burn.is-over .mpb-burn-fill{background:var(--red-fg,#b42318)}
.mpb-code{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px}.mpb-code .mpb-hint{grid-column:1/-1}
/* Standard modal form */
.mpb .mpb-modal{width:min(640px,calc(100vw - 32px));padding:0;overflow:hidden;display:none}.mpb .mpb-modal[open]{display:flex;flex-direction:column}
.mpb-modal .mpb-modal-head{padding:18px 24px;border-bottom:1px solid var(--border)}.mpb-modal-head h2{margin:0;font-size:1.15rem}.mpb-modal-head .note{margin:4px 0 0;font-size:.85rem}
.mpb-modal .mpb-modal-head button{min-height:34px;width:34px;padding:0;font-size:1.25rem;line-height:1;background:transparent;color:var(--ink-500)}.mpb-modal .mpb-modal-head button:hover{background:var(--surface-hover);color:var(--ink-900)}
.mpb .mpb-form{display:flex;flex-direction:column;align-items:stretch;flex-wrap:nowrap;margin:0;gap:0;min-height:0}.mpb-form-body{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px 18px;padding:20px 24px;overflow:auto}
.mpb-form-body label{flex:none;align-content:start;gap:6px;font-size:.875rem;min-width:0}.mpb-form-body .mpb-span{grid-column:1/-1}.mpb-form-body input,.mpb-form-body select{width:100%;min-height:40px;padding:8px 12px;font-size:.92rem}.mpb-form-body input:focus,.mpb-form-body select:focus{outline:none;border-color:var(--brand-600);box-shadow:0 0 0 3px color-mix(in srgb,var(--brand-600) 18%,transparent)}
.mpb-form-alert{padding:12px 14px;border:1px solid #f1b8b2;border-left:4px solid var(--red-fg,#b42318);border-radius:var(--radius-sm);background:var(--red-bg,#fdf0ef);color:var(--red-fg,#9b2c2c);font-size:.9rem;font-weight:600;line-height:1.45}
.mpb-form-body .mpb-hint{font-size:.78rem;font-weight:400;color:var(--ink-400)}.mpb-req{color:var(--red-fg,#b42318)}
.mpb-form-foot{display:flex;justify-content:flex-end;gap:10px;padding:14px 24px;border-top:1px solid var(--border);background:var(--surface-hover)}.mpb-form-foot a.mpb-button{margin-right:auto}.mpb .mpb-form-foot .mpb-secondary{background:var(--surface-card);color:var(--ink-900);border:1px solid var(--border)}
@media(max-width:700px){.mpb-code{grid-template-columns:repeat(2,minmax(0,1fr))}.mpb{padding:0;gap:14px}.mpb-card{padding:16px}.mpb-actions>*{width:100%}.mpb-form-body{grid-template-columns:1fr;padding:16px}.mpb-form-body .mpb-span{grid-column:auto}.mpb-modal .mpb-modal-head,.mpb-form-foot{padding:14px 16px}.mpb-form-foot>*{flex:1}}
</style>
<div class="mpb"><h1>Manage Project/Program Budgets</h1><?php if($message!==''&&$mpbModal===''):?><div class="alert <?=$messageOk?'alert-success':'alert-danger'?>" role="status"><?=mpb_h($message)?></div><?php endif;?>
<div class="stats-grid reports-stats"><div class="stat-card"><div class="stat-icon bg-blue"><i class="fas fa-list" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Budget Lines</span><span class="stat-value"><?=number_format(count($rows))?></span></div></div><div class="stat-card"><div class="stat-icon bg-green"><i class="fas fa-coins" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Budget (USD)</span><span class="stat-value"><?=number_format($counts['USD_allocated'],2)?></span></div></div><div class="stat-card"><div class="stat-icon bg-amber"><i class="fas fa-hand-holding-dollar" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Revised Actuals (USD)</span><span class="stat-value"><?=number_format($counts['USD_committed'],2)?></span></div></div><div class="stat-card"><div class="stat-icon bg-teal"><i class="fas fa-wallet" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Remaining Budget (USD)</span><span class="stat-value"><?=number_format($counts['USD_allocated']-$counts['USD_committed'],2)?></span></div></div><?php foreach($byCurrency as $currency=>$amount):?><div class="stat-card"><div class="stat-icon bg-purple"><i class="fas fa-money-bill-wave" aria-hidden="true"></i></div><div class="stat-info"><span class="stat-label">Budget (<?=mpb_h($currency)?>)</span><span class="stat-value"><?=number_format($amount,2)?></span></div></div><?php endforeach;?></div>
<section class="mpb-card"><h2>Budget management</h2><p class="note">Add a new budget line, update an existing allocation, or import multiple lines with a CSV file. Revised actuals are expenses plus approved LPOs and concept notes, converted at 1 USD = <?=number_format($fxRate,2)?> UGX (System Settings) where currencies differ.</p><div class="mpb-actions"><button type="button" data-mpb-open="budgetModal" data-mpb-new>Add budget line</button><button type="button" class="mpb-button" data-mpb-open="importModal">Import budget lines</button><a class="mpb-button" href="manage-project-program-budgets?template=1">Download CSV template</a><a class="mpb-button" href="budget-vs-actual">Budget vs Actual</a></div></section>
<dialog class="mpb-modal" id="budgetModal" aria-labelledby="budgetModalTitle"><div class="mpb-modal-head"><div><h2 id="budgetModalTitle">Add or update a budget line</h2><p class="note">Later changes to the budget go under Revise budget on the Budget vs Actual page, so the original amount is kept.</p></div><button type="button" data-mpb-close aria-label="Close"><i class="fas fa-times" aria-hidden="true"></i></button></div><form method="post" id="budgetForm" class="mpb-form"><input type="hidden" name="csrf_token" value="<?=mpb_h($_SESSION['csrf_token'])?>"><input type="hidden" name="action" value="save"><input type="hidden" name="budget_line_id" value="0"><div class="mpb-form-body"><?php if($mpbModal==='budgetModal'):?><div class="mpb-form-alert mpb-span" role="alert"><?=mpb_h($message)?></div><?php endif;?><label><span class="mpb-label">Entity type <span class="mpb-req" aria-hidden="true">*</span></span><select name="entity_type" required autofocus><option>Project</option><option>Program</option></select></label><label><span class="mpb-label">Fiscal year <span class="mpb-req" aria-hidden="true">*</span></span><input required name="fiscal_year" type="number" min="2000" max="2100" value="<?=date('Y')?>"></label><label class="mpb-span"><span class="mpb-label">Project/program code <span class="mpb-req" aria-hidden="true">*</span></span><select name="entity_code" required><option value="">Select code</option><?php if($projects)while($r=$projects->fetch_assoc()):?><option data-entity="Project" value="<?=mpb_h($r['code'])?>"><?=mpb_h($r['code'])?> - <?=mpb_h($r['name'])?></option><?php endwhile;?><?php if($programs)while($r=$programs->fetch_assoc()):?><option data-entity="Program" value="<?=mpb_h($r['code'])?>"><?=mpb_h($r['code'])?> - <?=mpb_h($r['name'])?></option><?php endwhile;?></select></label><div class="mpb-span mpb-code"><label><span class="mpb-label">Code prefix <span class="mpb-req" aria-hidden="true">*</span></span><input required name="code_prefix" maxlength="12" pattern="[A-Za-z][A-Za-z0-9]+" placeholder="YSA"></label><label><span class="mpb-label">Category <span class="mpb-req" aria-hidden="true">*</span></span><select name="code_category" required><option value="">Select</option><?php foreach($categories as $letter=>$label):?><option value="<?=mpb_h($letter)?>"><?=mpb_h($letter)?> - <?=mpb_h($label)?></option><?php endforeach;?></select></label><label><span class="mpb-label">Project year <span class="mpb-req" aria-hidden="true">*</span></span><input required name="code_year" type="number" min="1" max="99" value="1"></label><label><span class="mpb-label">Number</span><input name="code_number" type="number" min="1" max="9999" placeholder="Next"></label><span class="mpb-hint">Budget code: <strong id="mpbCode"></strong>. Leave the number empty to use the next one. Add categories on the Budget vs Actual page.</span></div><label class="mpb-span"><span class="mpb-label">Description <span class="mpb-req" aria-hidden="true">*</span></span><input required name="activity_name" maxlength="255" placeholder="e.g. Stakeholder workshop"><span class="mpb-hint">Use the workplan activity name when concept notes will be raised for this line.</span></label><label><span class="mpb-label">Currency <span class="mpb-req" aria-hidden="true">*</span></span><select name="currency" required><?php foreach($currencies as $code=>$label):?><option value="<?=mpb_h($code)?>"><?=mpb_h($code)?> - <?=mpb_h($label)?></option><?php endforeach;?></select></label><label><span class="mpb-label">Original budget <span class="mpb-req" aria-hidden="true">*</span></span><input required name="allocated_amount" type="number" min="0" step="0.01" placeholder="0.00"><span class="mpb-hint">Cannot be reduced below expenses and commitments.</span></label></div><div class="mpb-form-foot"><button type="button" class="mpb-secondary" data-mpb-close>Cancel</button><button type="submit">Save budget line</button></div></form></dialog>
<dialog class="mpb-modal" id="importModal" aria-labelledby="importModalTitle"><div class="mpb-modal-head"><div><h2 id="importModalTitle">Import budget lines</h2><p class="note">Up to 1,000 rows; all rows are validated before anything is saved.</p></div><button type="button" data-mpb-close aria-label="Close"><i class="fas fa-times" aria-hidden="true"></i></button></div><form method="post" enctype="multipart/form-data" class="mpb-form"><input type="hidden" name="csrf_token" value="<?=mpb_h($_SESSION['csrf_token'])?>"><input type="hidden" name="action" value="import"><div class="mpb-form-body"><?php if($mpbModal==='importModal'):?><div class="mpb-form-alert mpb-span" role="alert"><?=mpb_h($message)?></div><?php endif;?><label class="mpb-span"><span class="mpb-label">Budget CSV <span class="mpb-req" aria-hidden="true">*</span></span><input type="file" name="budget_file" accept=".csv,text/csv" required autofocus><span class="mpb-hint">Required columns: entity_type, entity_code, budget_code, activity_name (description), fiscal_year, currency, allocated_amount (original budget).</span></label></div><div class="mpb-form-foot"><a class="mpb-button mpb-secondary" href="manage-project-program-budgets?template=1">Download template</a><button type="button" class="mpb-secondary" data-mpb-close>Cancel</button><button type="submit">Upload and import</button></div></form></dialog>
<section class="mpb-card"><h2>Budget lines</h2><div class="mpb-table-wrap"><table<?= sd_list('budget_line') ?>><thead><tr><th>Budget code</th><th>Project/program</th><th>Description</th><th>Year</th><th class="num">Original Budget</th><th class="num">Revisions</th><th class="num">Current Budget</th><th class="num">Revised Actuals</th><th class="num">Remaining Budget</th><th>YTD Variance</th><th></th></tr></thead><tbody><?php if(!$rows):?><tr><td colspan="11">No budget lines found.</td></tr><?php endif;?><?php foreach($rows as $r):$burn=$r['variance']??($r['revised']>0?100.0:0.0);$burnClass=$burn>100?' is-over':($burn>=80?' is-warn':'');$parts=bva_code_parts((string)$r['budget_code']);?><tr<?= sd_row('budget_line', $r) ?>><td style="white-space:nowrap"><a href="budget-vs-actual?line=<?=(int)$r['budget_line_id']?>"><strong><?=mpb_h($r['budget_code']?:'No code')?></strong></a></td><td><strong><?=mpb_h($r['entity_type'])?> <?=mpb_h($r['entity_code']??'')?></strong><br><?=mpb_h($r['entity_name']??'')?></td><td><?=mpb_h($r['activity_name'])?></td><td><?=$r['fiscal_year']?></td><td class="num"><?=number_format($r['original'],2)?><small><?=mpb_h($r['currency'])?></small></td><td class="num"><?=number_format($r['revisions'],2)?></td><td class="num"><?=number_format($r['current'],2)?></td><td class="num"><?=number_format($r['revised'],2)?></td><td class="num<?=$r['remaining']<0?' mpb-negative':''?>"><?=number_format($r['remaining'],2)?></td><td><div class="mpb-burn<?=$burnClass?>" title="<?=number_format($r['revised'],2)?> of <?=number_format($r['current'],2)?> <?=mpb_h($r['currency'])?>"><span><?=number_format($burn,1)?>%</span><div class="mpb-burn-track" role="progressbar" aria-label="YTD variance" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?=round(min($burn,100),1)?>"><i class="mpb-burn-fill" style="width:<?=round(min($burn,100),1)?>%"></i></div></div></td><td><button type="button" class="mpb-edit" data-values="<?=mpb_h(json_encode(['budget_line_id'=>(int)$r['budget_line_id'],'entity_type'=>$r['entity_type'],'entity_code'=>(string)$r['entity_code'],'code_prefix'=>$parts[0]??($prefixes[$r['entity_type'].'|'.$r['entity_code']]??''),'code_category'=>$parts[1]??'','code_year'=>$parts[2]??1,'code_number'=>$parts[3]??'','activity_name'=>$r['activity_name'],'fiscal_year'=>$r['fiscal_year'],'currency'=>$r['currency'],'allocated_amount'=>$r['allocated_amount']],JSON_INVALID_UTF8_SUBSTITUTE))?>">Edit</button></td></tr><?php endforeach;?></tbody></table></div></section></div>
<script>
const budgetModal=document.getElementById('budgetModal'),budgetForm=document.getElementById('budgetForm'),typeSelect=budgetForm.querySelector('[name="entity_type"]'),codeSelect=budgetForm.querySelector('[name="entity_code"]');
function filterCodes(){for(const option of codeSelect.options)if(option.value)option.hidden=option.dataset.entity!==typeSelect.value;}
typeSelect.addEventListener('change',filterCodes);filterCodes();
document.querySelectorAll('[data-mpb-open]').forEach(button=>button.addEventListener('click',()=>document.getElementById(button.dataset.mpbOpen).showModal()));document.querySelectorAll('[data-mpb-close]').forEach(button=>button.addEventListener('click',()=>button.closest('dialog').close()));
const mpbPrefixes=<?=json_encode((object)$prefixes,JSON_HEX_TAG|JSON_HEX_AMP|JSON_INVALID_UTF8_SUBSTITUTE)?>,mpbField=name=>budgetForm.querySelector('[name="'+name+'"]');
function fillBudgetForm(values){for(const [name,value] of Object.entries(values)){const field=mpbField(name);if(!field)continue;field.value=value;if(name==='entity_type')filterCodes();}showBudgetCode();}
function showBudgetCode(){const number=mpbField('code_number').value;document.getElementById('mpbCode').textContent=(mpbField('code_prefix').value.trim().toUpperCase()||'...')+'-'+(mpbField('code_category').value||'...')+'-Y'+(mpbField('code_year').value||'...')+'-'+(number?number.padStart(3,'0'):'next');}
budgetForm.addEventListener('input',showBudgetCode);showBudgetCode();
codeSelect.addEventListener('change',()=>{const prefix=mpbPrefixes[typeSelect.value+'|'+codeSelect.value];if(prefix&&!mpbField('code_prefix').value)mpbField('code_prefix').value=prefix;showBudgetCode();});
document.querySelector('[data-mpb-new]').addEventListener('click',()=>{budgetForm.reset();mpbField('budget_line_id').value='0';filterCodes();showBudgetCode();});
document.querySelectorAll('.mpb-edit').forEach(button=>button.addEventListener('click',()=>{fillBudgetForm(JSON.parse(button.dataset.values));budgetModal.showModal();}));
const mpbModalId=<?=json_encode($mpbModal)?>,mpbValues=<?=json_encode((object)$mpbValues,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT)?>;
if(mpbModalId){const dialog=document.getElementById(mpbModalId);if(mpbModalId==='budgetModal'){fillBudgetForm(mpbValues);}dialog.showModal();dialog.querySelector('.mpb-form-alert')?.scrollIntoView({block:'nearest'});dialog.addEventListener('close',()=>dialog.querySelector('.mpb-form-alert')?.remove(),{once:true});}
</script>
<?php require_once __DIR__.'/includes/footer.php'; ?>
