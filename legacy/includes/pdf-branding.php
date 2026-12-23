<?php
declare(strict_types=1);

/**
 * Load a report's HTML with room for the logo that ims_brand_pdf() draws afterwards, so the
 * logo sits above the title on every page. Use it instead of loadHtml() for a branded PDF.
 *
 * $top is the page's top margin in points; the logo ends 50pt from the top of the page.
 */
function ims_pdf_load(object $pdf, string $html, float $top = 60.0): void
{
    // The html rule covers reports whose own "* { margin: 0 }" would undo the page margin.
    $css = '<style>@page { margin-top: ' . $top . 'pt; } html { margin-top: ' . $top . 'pt !important; }</style>';
    $at = stripos($html, '</head>');
    $pdf->loadHtml($at === false ? $css . $html : substr_replace($html, $css, $at, 0), 'UTF-8');

    // Where the page text starts, and how its first line (the title) is aligned: the logo follows both.
    $place = new stdClass();
    $place->left = null;
    $place->centred = null;
    $GLOBALS['IMS_PDF_PLACE'] = [spl_object_id($pdf) => $place];
    $pdf->setCallbacks([['event' => 'begin_frame', 'f' => static function ($frame) use ($place): void {
        if ($place->centred !== null) {
            return;
        }
        $node = $frame->get_node();
        if ($node->nodeName === 'body' && $place->left === null) {
            $place->left = (float)$frame->get_content_box()['x'];
        } elseif ($node->nodeName === '#text' && trim((string)$node->nodeValue) !== '') {
            $place->centred = $frame->get_style()->text_align === 'center';
        }
    }]]);
}

/**
 * Apply the organisation logo and a subtle logo watermark to a rendered Dompdf document.
 *
 * $partnerLogos (from pl_pdf_logos() in partner-logos.php) adds partner logos on
 * every page at their set position: header_left (beside the organisation logo),
 * header_right, footer_left, footer_center or footer_right, in list order.
 */
function ims_brand_pdf(object $pdf, array $partnerLogos = []): void
{
    if (!method_exists($pdf, 'getCanvas')) {
        return;
    }

    // Prefer the uploaded site logo. JPEGs work even on servers without PHP GD.
    $publicRoot = dirname(__DIR__, 2) . '/public';
    $branding = $GLOBALS['IMS_SITE_BRANDING'] ?? [];
    $logo = $publicRoot . '/images/logo-pdf.jpg';
    $siteLogo = (string)($branding['logo'] ?? '');
    $logoQuery = [];
    parse_str((string)(parse_url($siteLogo, PHP_URL_QUERY) ?? ''), $logoQuery);
    $logoFile = (string)($logoQuery['file'] ?? '');
    if (preg_match('/\A[a-f0-9]{32}\.(png|jpe?g|webp)\z/i', $logoFile, $matches)) {
        $customLogo = $publicRoot . '/uploads/site-branding/' . $logoFile;
        $extension = strtolower($matches[1]);
        if (is_file($customLogo) && (in_array($extension, ['jpg','jpeg'], true) || extension_loaded('gd'))) {
            $logo = $customLogo;
        }
    }
    if (!is_file($logo)) {
        error_log('PDF branding: public/images/logo-pdf.jpg was not found.');
        $logo = '';
    }
    if ($logo === '' && $partnerLogos === []) {
        return;
    }
    $dimensions = $logo !== '' ? @getimagesize($logo) : false;
    $aspectRatio = is_array($dimensions) && !empty($dimensions[0]) && !empty($dimensions[1])
        ? (float)$dimensions[0] / (float)$dimensions[1]
        : 3.0;

    // Partner logos grouped by position, each with its width / height ratio.
    $partnerGroups = [];
    foreach ($partnerLogos as $partner) {
        $file = (string)($partner['file'] ?? '');
        $size = $file !== '' && is_file($file) ? @getimagesize($file) : false;
        if (!is_array($size) || empty($size[0]) || empty($size[1])) {
            continue;
        }
        $partnerGroups[(string)($partner['position'] ?? 'header_right')][] = [$file, (float)$size[0] / (float)$size[1]];
    }

    $place = $GLOBALS['IMS_PDF_PLACE'][spl_object_id($pdf)] ?? null;
    $logoLeft = $place !== null && $place->left !== null ? max(16.0, (float)$place->left) : 28.0;
    // Partner logos beside it need the fixed left / right layout.
    $logoCentred = $place !== null && $place->centred === true
        && empty($partnerGroups['header_left']) && empty($partnerGroups['header_right']);

    $canvas = $pdf->getCanvas();
    $canvas->page_script(static function ($pageNumber, $pageCount, $canvas) use ($logo, $aspectRatio, $partnerGroups, $logoLeft, $logoCentred): void {
        $pageWidth = $canvas->get_width();
        $pageHeight = $canvas->get_height();
        $watermarkWidth = min(320.0, 170.0 * $aspectRatio);
        $watermarkHeight = $watermarkWidth / $aspectRatio;
        $headerWidth = min(120.0, 34.0 * $aspectRatio);
        $headerHeight = $headerWidth / $aspectRatio;

        if ($logo !== '') {
            try {
                // Keep the watermark light enough that report content remains readable.
                $canvas->set_opacity(0.075);
                $canvas->image($logo, ($pageWidth - $watermarkWidth) / 2, ($pageHeight - $watermarkHeight) / 2, $watermarkWidth, $watermarkHeight, 'normal');
                $canvas->set_opacity(1.0);

                // A compact header mark is repeated on every page.
                $canvas->image($logo, $logoCentred ? ($pageWidth - $headerWidth) / 2 : $logoLeft, 16, $headerWidth, $headerHeight, 'normal');
            } catch (\Throwable $error) {
                // An unavailable image extension must not make an otherwise valid report fail.
                error_log('PDF logo could not be embedded: ' . $error->getMessage());
            }
        }

        if ($partnerGroups === []) {
            return;
        }
        $gap = 10.0;
        // Fit a row of logos of one height into $maxWidth, shrinking the height if needed.
        $layout = static function (array $items, float $height, float $maxWidth, float $maxEach) use ($gap): array {
            $widths = array_map(static fn($i) => min($maxEach, $height * $i[1]), $items);
            $total = array_sum($widths) + $gap * max(0, count($items) - 1);
            $scale = $total > $maxWidth && $total > 0 ? $maxWidth / $total : 1.0;
            $sized = [];
            foreach ($items as $k => [$file, $ratio]) {
                $w = $widths[$k] * $scale;
                $sized[] = [$file, $w, $w / $ratio];
            }
            return [$sized, $total * $scale];
        };
        $draw = static function (array $sized, float $x, float $yCentre) use ($canvas, $gap): void {
            foreach ($sized as [$file, $w, $h]) {
                try {
                    $canvas->image($file, $x, $yCentre - $h / 2, $w, $h, 'normal');
                } catch (\Throwable $error) {
                    error_log('PDF partner logo could not be embedded: ' . $error->getMessage());
                }
                $x += $w + $gap;
            }
        };

        $margin = 28.0;
        $headerCentre = 16.0 + 15.0;
        $footerCentre = $pageHeight - 20.0;
        $orgRight = $logo !== '' ? $logoLeft + $headerWidth + 14.0 : $margin;
        $headerRoom = max(80.0, ($pageWidth - $orgRight - $margin) / 2 - $gap);
        $footerRoom = ($pageWidth - 2 * $margin) / 3 - $gap;

        if (!empty($partnerGroups['header_left'])) {
            [$sized] = $layout($partnerGroups['header_left'], 28.0, $headerRoom, 110.0);
            $draw($sized, $orgRight, $headerCentre);
        }
        if (!empty($partnerGroups['header_right'])) {
            [$sized, $width] = $layout($partnerGroups['header_right'], 28.0, $headerRoom, 110.0);
            $draw($sized, $pageWidth - $margin - $width, $headerCentre);
        }
        foreach (['footer_left', 'footer_center', 'footer_right'] as $position) {
            if (empty($partnerGroups[$position])) {
                continue;
            }
            [$sized, $width] = $layout($partnerGroups[$position], 18.0, $footerRoom, 90.0);
            $x = match ($position) {
                'footer_left' => $margin,
                'footer_center' => ($pageWidth - $width) / 2,
                default => $pageWidth - $margin - $width,
            };
            $draw($sized, $x, $footerCentre);
        }
    });
}
