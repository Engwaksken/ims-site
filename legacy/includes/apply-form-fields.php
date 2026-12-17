<?php
declare(strict_types=1);

/*
| Inputs of a custom application form, shared by the public form
| (apply-form.php) and the staff edit page (edit-application.php).
| Styles: public/css/apply-form.css. Behaviour: public/js/apply-form.js.
*/

function af_e(mixed $v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

/**
 * The input for one question.
 * $posted / $postedOther: raw f[] / f_other[] values; $draftFiles: files already stored.
 */
function af_input(array $q, array $posted, array $postedOther = [], array $draftFiles = []): string
{
    $id = $q['id'];
    $ph = ' placeholder="' . af_e(apf_placeholder($q)) . '"';
    $name = 'f[' . $id . ']';
    $req = !empty($q['required']) ? ' required' : '';
    $val = $posted[$id] ?? null;
    $scalar = is_array($val) ? '' : (string)$val;
    $describedBy = ($q['help'] ?? '') !== '' ? ' aria-describedby="h_' . $id . '"' : '';
    $otherVal = af_e($postedOther[$id] ?? '');

    switch ($q['type']) {
        case 'short_text':
            if (apf_is_nin($q)) {
                return '<input type="text" class="af-input af-input--short af-input--nin" id="i_' . $id . '" name="' . $name . '" value="' . af_e($scalar) . '"'
                    . $ph . ' maxlength="14" autocapitalize="characters" autocomplete="off" spellcheck="false" data-check="nin"' . $req . $describedBy . '>';
            }
            $max = !empty($q['max_length']) ? ' maxlength="' . (int)$q['max_length'] . '"' : '';
            $words = !empty($q['max_words']) ? ' data-max-words="' . (int)$q['max_words'] . '"' : '';
            return '<input type="text" class="af-input" id="i_' . $id . '" name="' . $name . '" value="' . af_e($scalar) . '"' . $ph . $req . $max . $words . $describedBy . '>'
                . (!empty($q['max_words']) ? '<div class="af-words" data-for="i_' . $id . '"></div>' : '');

        case 'paragraph':
            $words = !empty($q['max_words']) ? ' data-max-words="' . (int)$q['max_words'] . '"' : '';
            return '<textarea class="af-input" rows="4" id="i_' . $id . '" name="' . $name . '"' . $ph . $req . $words . $describedBy . '>' . af_e($scalar) . '</textarea>'
                . (!empty($q['max_words']) ? '<div class="af-words" data-for="i_' . $id . '"></div>' : '');

        case 'email':
            return '<input type="email" class="af-input" id="i_' . $id . '" name="' . $name . '" value="' . af_e($scalar) . '" autocomplete="email"' . $ph . $req . $describedBy . '>';

        case 'phone':
            return '<input type="tel" class="af-input" id="i_' . $id . '" name="' . $name . '" value="' . af_e($scalar) . '" autocomplete="tel" inputmode="tel" maxlength="20" data-check="phone"' . $ph . $req . $describedBy . '>';

        case 'number':
            if (apf_is_year($q)) {
                $h = '<select class="af-input af-input--short" id="i_' . $id . '" name="' . $name . '"' . $req . $describedBy . '><option value="">Select year</option>';
                for ($y = (int)date('Y'); $y >= apf_year_min(); $y--) {
                    $h .= '<option' . ($scalar === (string)$y ? ' selected' : '') . '>' . $y . '</option>';
                }
                return $h . '</select>';
            }
            return '<input type="text" inputmode="decimal" class="af-input af-input--short" id="i_' . $id . '" name="' . $name . '" value="' . af_e($scalar) . '" pattern="-?[0-9][0-9,]*(\.[0-9]+)?"' . $ph . $req . $describedBy . '>';

        case 'date':
            if (apf_is_dob($q)) {
                // Day / month / year dropdowns (posted as f_date[id][...]).
                [$y, $m, $d] = array_pad(explode('-', $scalar, 3), 3, '');
                $base = 'f_date[' . $id . ']';
                $h = '<div class="af-dob" role="group" aria-labelledby="l_' . $id . '">';
                $h .= '<select class="af-input" id="i_' . $id . '" name="' . $base . '[d]" aria-label="Day"' . $req . $describedBy . '><option value="">Day</option>';
                for ($i = 1; $i <= 31; $i++) {
                    $h .= '<option value="' . $i . '"' . ((int)$d === $i ? ' selected' : '') . '>' . $i . '</option>';
                }
                $h .= '</select><select class="af-input" name="' . $base . '[m]" aria-label="Month"' . $req . '><option value="">Month</option>';
                for ($i = 1; $i <= 12; $i++) {
                    $h .= '<option value="' . $i . '"' . ((int)$m === $i ? ' selected' : '') . '>' . date('F', mktime(0, 0, 0, $i, 1)) . '</option>';
                }
                $h .= '</select><select class="af-input" name="' . $base . '[y]" aria-label="Year"' . $req . '><option value="">Year</option>';
                $thisYear = (int)date('Y');
                for ($i = $thisYear; $i >= $thisYear - 100; $i--) {
                    $h .= '<option value="' . $i . '"' . ((int)$y === $i ? ' selected' : '') . '>' . $i . '</option>';
                }
                return $h . '</select></div>';
            }
            return '<input type="date" class="af-input af-input--short" id="i_' . $id . '" name="' . $name . '" value="' . af_e($scalar) . '"' . $req . $describedBy . '>';

        case 'dropdown':
            if (apf_is_region_district($q)) {
                return af_region_district($q, $scalar, $req, $describedBy, $otherVal);
            }
            $h = '<select class="af-input" id="i_' . $id . '" name="' . $name . '"' . $req . $describedBy . ' data-has-other="' . (!empty($q['other']) ? '1' : '0') . '"><option value="">' . af_e(apf_placeholder($q)) . '</option>';
            foreach ($q['options'] ?? [] as $opt) {
                $h .= '<option' . ($scalar === $opt ? ' selected' : '') . '>' . af_e($opt) . '</option>';
            }
            if (!empty($q['other'])) {
                $h .= '<option value="__other__"' . ($scalar === '__other__' ? ' selected' : '') . '>Other</option>';
            }
            $h .= '</select>';
            if (!empty($q['other'])) {
                $h .= '<input type="text" class="af-input af-other" name="f_other[' . $id . ']" value="' . $otherVal . '" placeholder="Please specify" aria-label="Other, please specify">';
            }
            return $h;

        case 'single':
        case 'multi':
            $multi = $q['type'] === 'multi';
            $chosen = $multi ? (is_array($val) ? array_map('strval', $val) : []) : [$scalar];
            $h = '<div class="af-choices' . (count($q['options'] ?? []) > 6 ? ' af-choices--cols' : '') . '" role="' . ($multi ? 'group' : 'radiogroup') . '" aria-labelledby="l_' . $id . '">';
            $inputName = $multi ? $name . '[]' : $name;
            $type = $multi ? 'checkbox' : 'radio';
            foreach ($q['options'] ?? [] as $opt) {
                $h .= '<label class="af-choice"><input type="' . $type . '" name="' . $inputName . '" value="' . af_e($opt) . '"'
                    . (in_array($opt, $chosen, true) ? ' checked' : '') . (!$multi ? $req : '') . '> <span>' . af_e($opt) . '</span></label>';
            }
            if (!empty($q['other'])) {
                $h .= '<label class="af-choice af-choice--other"><input type="' . $type . '" name="' . $inputName . '" value="__other__"'
                    . (in_array('__other__', $chosen, true) ? ' checked' : '') . (!$multi ? $req : '') . '> <span>Other:</span>'
                    . '<input type="text" class="af-input af-other" name="f_other[' . $id . ']" value="' . $otherVal . '" aria-label="Other, please specify"></label>';
            }
            return $h . '</div>';

        case 'scale':
            $max = (int)($q['scale_max'] ?? 5);
            $h = '<div class="af-scale" role="radiogroup" aria-labelledby="l_' . $id . '">';
            $h .= '<span class="af-scale-label">' . af_e($q['scale_min_label'] ?? '') . '</span>';
            for ($i = 1; $i <= $max; $i++) {
                $h .= '<label class="af-scale-point"><span>' . $i . '</span><input type="radio" name="' . $name . '" value="' . $i . '"' . ($scalar === (string)$i ? ' checked' : '') . $req . '></label>';
            }
            return $h . '<span class="af-scale-label">' . af_e($q['scale_max_label'] ?? '') . '</span></div>';

        case 'group':
            $h = '<div class="af-group">';
            foreach (($q['rows'] ?? []) as $i => $row) {
                $rowVal = is_array($val) ? (string)($val[$i] ?? '') : '';
                $h .= '<label class="af-group-row"><span>' . af_e($row) . '</span><input type="text" class="af-input" name="' . $name . '[' . $i . ']" value="' . af_e($rowVal) . '"' . $ph . $req . '></label>';
            }
            return $h . '</div>';

        case 'file':
            $kept = $draftFiles[$id] ?? null;
            $keptHtml = '';
            if (is_array($kept) && !empty($kept['path'])) {
                $keptHtml = '<div class="af-kept"><i class="fas fa-paperclip" aria-hidden="true"></i> Saved: <a href="' . af_e(ims_upload_url((string)$kept['path'])) . '" target="_blank" rel="noopener">'
                    . af_e((string)($kept['name'] ?? 'file')) . '</a> <span>(choose a new file to replace it)</span></div>';
                $req = ''; // already provided
            }
            return $keptHtml . '<input type="file" class="af-input" id="i_' . $id . '" name="file_' . $id . '"' . $req . $describedBy . '>'
                . '<div class="af-hint">Max ' . af_e(app_upload_format_bytes(app_upload_limit_bytes())) . '. If the page shows an error, attach the file again.</div>';

        case 'consent':
            return '<div class="af-consent">' . ($q['body'] ?? '') . '</div>'
                . '<label class="af-choice af-choice--consent"><input type="checkbox" name="' . $name . '" value="1"' . ($scalar !== '' ? ' checked' : '') . $req . '> <span>I agree</span></label>';
    }

    return '';
}

/*
 * District dropdown with a Region dropdown before it. The district list is
 * grouped by region; apply-form.js shows only the chosen region's districts
 * (without JavaScript the grouped list still works).
 */
function af_region_district(array $q, string $value, string $req, string $describedBy, string $otherVal): string
{
    $id = $q['id'];
    $groups = [];
    foreach ($q['options'] ?? [] as $opt) {
        $region = apf_district_region((string)$opt);
        $groups[$region !== '' ? $region : 'Other districts'][] = (string)$opt;
    }
    $ordered = [];
    foreach (array_merge(array_keys(apf_uganda_regions()), ['Other districts']) as $region) {
        if (!empty($groups[$region])) {
            $ordered[$region] = $groups[$region];
        }
    }
    $chosen = '';
    foreach ($ordered as $region => $list) {
        if (in_array($value, $list, true)) {
            $chosen = $region;
        }
    }

    $h = '<div class="af-region-district">';
    $h .= '<label class="af-sub"><span>Region</span><select class="af-input" name="f_region[' . $id . ']" data-region-for="i_' . $id . '"><option value="">Select region</option>';
    foreach (array_keys($ordered) as $region) {
        $h .= '<option value="' . af_e($region) . '"' . ($region === $chosen ? ' selected' : '') . '>' . af_e($region) . ($region === 'Other districts' ? '' : ' Region') . '</option>';
    }
    $h .= '</select></label>';
    $h .= '<label class="af-sub"><span>District</span><select class="af-input" id="i_' . $id . '" name="f[' . $id . ']" data-answer="1" data-region-select="1"'
        . $req . $describedBy . ' data-has-other="' . (!empty($q['other']) ? '1' : '0') . '"><option value="">' . af_e(apf_placeholder($q)) . '</option>';
    foreach ($ordered as $region => $list) {
        $h .= '<optgroup label="' . af_e($region) . '">';
        foreach ($list as $opt) {
            $h .= '<option' . ($value === $opt ? ' selected' : '') . '>' . af_e($opt) . '</option>';
        }
        $h .= '</optgroup>';
    }
    if (!empty($q['other'])) {
        $h .= '<option value="__other__"' . ($value === '__other__' ? ' selected' : '') . '>Other</option>';
    }
    $h .= '</select></label></div>';
    if (!empty($q['other'])) {
        $h .= '<input type="text" class="af-input af-other" name="f_other[' . $id . ']" value="' . $otherVal . '" placeholder="Please specify" aria-label="Other, please specify">';
    }

    return $h;
}
