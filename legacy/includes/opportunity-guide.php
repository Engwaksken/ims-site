<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| OPPORTUNITY GUIDE
|--------------------------------------------------------------------------
| An optional guide link (PDF, video, Google Doc / Slides, web page...) set by
| staff on the create / edit opportunity forms and shown embedded to
| applicants, after Required Documents on the Details step of
| /submit-application.
|
| Columns: application_opportunities.guide_heading, guide_url
| (migration 2026_12_17_opportunity_guide.sql; also added lazily on save).
*/

if (!defined('OPP_GUIDE_DEFAULT_HEADING')) {
    define('OPP_GUIDE_DEFAULT_HEADING', 'Application Guide');
}

if (!function_exists('opp_guide_ensure_schema')) {
    function opp_guide_ensure_schema(mysqli $conn): bool
    {
        static $ready = null;
        if ($ready !== null) {
            return $ready;
        }

        $columns = ['guide_heading' => 'VARCHAR(255) NULL DEFAULT NULL', 'guide_url' => 'VARCHAR(2048) NULL DEFAULT NULL'];

        try {
            foreach ($columns as $column => $definition) {
                $r = $conn->query("SHOW COLUMNS FROM `application_opportunities` LIKE '{$column}'");
                if ($r && $r->num_rows === 0
                    && $conn->query("ALTER TABLE `application_opportunities` ADD COLUMN `{$column}` {$definition}") === false) {
                    error_log("opportunity guide: could not add {$column}: " . $conn->error);
                    return $ready = false;
                }
            }
            return $ready = true;
        } catch (Throwable $e) {
            error_log('opportunity guide schema: ' . $e->getMessage());
            return $ready = false;
        }
    }

    /**
     * Clean a pasted guide link. Accepts a web address or a full <iframe>
     * embed code (its src is used). Returns '' when empty, null when invalid.
     */
    function opp_guide_clean_url(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        if (stripos($value, '<iframe') !== false) {
            if (!preg_match('/<iframe\b[^>]*?\ssrc\s*=\s*(["\'])(.*?)\1/is', $value, $m)) {
                return null;
            }
            $value = trim(html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }

        if (str_starts_with($value, '//')) {
            $value = 'https:' . $value;
        } elseif (!preg_match('#^[a-z][a-z0-9+.\-]*:#i', $value)) {
            $value = 'https://' . $value;
        }

        $value = str_replace(' ', '%20', $value);
        $host = (string)(parse_url($value, PHP_URL_HOST) ?: '');

        if (!preg_match('#^https?://#i', $value)
            || preg_match('/[\x00-\x20<>"\']/', $value)
            || !str_contains($host, '.')
            || strlen($value) > 2048) {
            return null;
        }

        return $value;
    }

    function opp_guide_save(mysqli $conn, int $opportunityId, string $heading, string $url): bool
    {
        if (!opp_guide_ensure_schema($conn)) {
            return false;
        }

        try {
            $heading = mb_substr(trim($heading), 0, 255);
            $heading = $heading !== '' ? $heading : OPP_GUIDE_DEFAULT_HEADING;
            $urlOrNull = $url !== '' ? $url : null;

            $stmt = $conn->prepare('UPDATE application_opportunities SET guide_heading = ?, guide_url = ? WHERE opportunity_id = ? LIMIT 1');
            if (!$stmt) {
                return false;
            }
            $stmt->bind_param('ssi', $heading, $urlOrNull, $opportunityId);
            $ok = $stmt->execute();
            $stmt->close();
            return $ok;
        } catch (Throwable $e) {
            error_log('opportunity guide save: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * How to show a link inside the page.
     *
     * @return array{kind: string, src: string} kind: video-frame, frame, image, video or link (cannot be embedded)
     */
    function opp_guide_embed(string $url): array
    {
        $parts = parse_url($url) ?: [];
        $host = preg_replace('/^(www|m)\./', '', strtolower((string)($parts['host'] ?? ''))) ?? '';
        $path = (string)($parts['path'] ?? '');
        parse_str((string)($parts['query'] ?? ''), $query);
        $q = static fn(string $key): string => is_string($query[$key] ?? null) ? $query[$key] : '';
        $idPattern = '/^[A-Za-z0-9_-]+$/';

        // Browsers block plain http content inside an https page.
        if (strtolower((string)($parts['scheme'] ?? '')) !== 'https') {
            return ['kind' => 'link', 'src' => $url];
        }

        if (in_array($host, ['youtube.com', 'music.youtube.com', 'youtube-nocookie.com', 'youtu.be'], true)) {
            $id = '';
            if ($host === 'youtu.be') {
                $id = explode('/', trim($path, '/'))[0];
            } elseif (preg_match('#^/(?:embed|shorts|live|v)/([A-Za-z0-9_-]+)#', $path, $m) && $m[1] !== 'videoseries') {
                $id = $m[1];
            } elseif ($q('v') !== '') {
                $id = $q('v');
            }

            if (preg_match($idPattern, $id)) {
                $start = $q('t') !== '' ? $q('t') : $q('start');
                $seconds = 0;
                if (preg_match('/^(?:(\d+)h)?(?:(\d+)m)?(?:(\d+)s?)?$/', $start, $m)) {
                    $seconds = (int)($m[1] ?? 0) * 3600 + (int)($m[2] ?? 0) * 60 + (int)($m[3] ?? 0);
                }
                return ['kind' => 'video-frame', 'src' => 'https://www.youtube-nocookie.com/embed/' . $id . '?rel=0' . ($seconds > 0 ? '&start=' . $seconds : '')];
            }
            if (preg_match($idPattern, $q('list'))) {
                return ['kind' => 'video-frame', 'src' => 'https://www.youtube-nocookie.com/embed/videoseries?list=' . $q('list')];
            }
            return ['kind' => 'link', 'src' => $url]; // channels and search pages refuse framing
        }

        if ($host === 'vimeo.com' && preg_match('#/(\d+)(?:/([a-z0-9]+))?/?$#i', $path, $m)) {
            $hash = $m[2] ?? $q('h');
            return ['kind' => 'video-frame', 'src' => 'https://player.vimeo.com/video/' . $m[1] . ($hash !== '' ? '?h=' . rawurlencode($hash) : '')];
        }
        if ($host === 'player.vimeo.com') {
            return ['kind' => 'video-frame', 'src' => $url];
        }

        if ($host === 'loom.com' && preg_match('#^/(?:share|embed)/([A-Za-z0-9_-]+)#', $path, $m)) {
            return ['kind' => 'video-frame', 'src' => 'https://www.loom.com/embed/' . $m[1]];
        }

        if ($host === 'drive.google.com') {
            $key = $q('resourcekey') !== '' ? '?resourcekey=' . rawurlencode($q('resourcekey')) : '';
            if (preg_match('#/folders/([A-Za-z0-9_-]+)#', $path, $m)) {
                return ['kind' => 'frame', 'src' => 'https://drive.google.com/embeddedfolderview?id=' . $m[1] . '#list'];
            }
            if (preg_match('#/file/(?:u/\d+/)?d/([A-Za-z0-9_-]+)#', $path, $m)) {
                return ['kind' => 'frame', 'src' => 'https://drive.google.com/file/d/' . $m[1] . '/preview' . $key];
            }
            if (in_array($path, ['/open', '/uc'], true) && preg_match($idPattern, $q('id'))) {
                return ['kind' => 'frame', 'src' => 'https://drive.google.com/file/d/' . $q('id') . '/preview' . $key];
            }
        }

        if ($host === 'docs.google.com') {
            // "Publish to web" links.
            if (preg_match('#^/(document|spreadsheets|presentation)/(?:u/\d+/)?d/e/([A-Za-z0-9_-]+)#', $path, $m)) {
                $tail = match ($m[1]) {
                    'document' => '/pub?embedded=true',
                    'spreadsheets' => '/pubhtml?widget=true&headers=false',
                    default => '/embed',
                };
                return ['kind' => $m[1] === 'presentation' ? 'video-frame' : 'frame', 'src' => 'https://docs.google.com/' . $m[1] . '/d/e/' . $m[2] . $tail];
            }
            if (preg_match('#^/(document|spreadsheets|presentation)/(?:u/\d+/)?d/([A-Za-z0-9_-]+)#', $path, $m)) {
                return $m[1] === 'presentation'
                    ? ['kind' => 'video-frame', 'src' => 'https://docs.google.com/presentation/d/' . $m[2] . '/embed']
                    : ['kind' => 'frame', 'src' => 'https://docs.google.com/' . $m[1] . '/d/' . $m[2] . '/preview'];
            }
        }

        if ($host === 'canva.com' && preg_match('#^(/design/[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)?)/(?:view|watch|edit)#', $path, $m)) {
            return ['kind' => 'video-frame', 'src' => 'https://www.canva.com' . $m[1] . '/view?embed'];
        }

        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg'], true)) {
            return ['kind' => 'image', 'src' => $url];
        }
        if (in_array($ext, ['mp4', 'webm', 'ogv', 'mov', 'm4v'], true)) {
            return ['kind' => 'video', 'src' => $url];
        }
        if (in_array($ext, ['doc', 'docx', 'ppt', 'pptx', 'xls', 'xlsx'], true)) {
            return ['kind' => 'frame', 'src' => 'https://view.officeapps.live.com/op/embed.aspx?src=' . rawurlencode($url)];
        }

        return ['kind' => 'frame', 'src' => $url];
    }

    function opp_guide_heading(array $opportunity): string
    {
        return trim((string)($opportunity['guide_heading'] ?? '')) ?: OPP_GUIDE_DEFAULT_HEADING;
    }

    /** Embedded guide plus an "open in new tab" link; '' when none is set. */
    function opp_guide_html(array $opportunity): string
    {
        $url = opp_guide_clean_url((string)($opportunity['guide_url'] ?? ''));
        if ($url === null || $url === '') {
            return '';
        }

        $esc = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $title = $esc(opp_guide_heading($opportunity));
        $embed = opp_guide_embed($url);
        $src = $esc($embed['src']);

        $base = 'display:block;width:100%;max-width:100%;border:1px solid #e2e8f0;border-radius:12px;background:#f8fafc;';
        $media = match ($embed['kind']) {
            'image' => '<img src="' . $src . '" alt="' . $title . '" loading="lazy" style="' . $base . 'height:auto">',
            'video' => '<video src="' . $src . '" controls preload="metadata" style="' . $base . 'max-height:75vh"></video>',
            'video-frame', 'frame' => '<iframe src="' . $src . '" title="' . $title . '" loading="lazy" allowfullscreen'
                . ' allow="autoplay; encrypted-media; picture-in-picture; fullscreen"'
                . ' referrerpolicy="strict-origin-when-cross-origin" style="' . $base
                . ($embed['kind'] === 'video-frame' ? 'aspect-ratio:16/9;height:auto' : 'height:min(75vh,720px);min-height:420px') . '"></iframe>',
            default => '',
        };

        $note = $media === '' ? '' : '<span style="color:#64748b">Guide not showing?</span> ';

        return '<div class="opp-guide">' . $media
            . '<p style="margin:10px 0 0;font-size:14px">' . $note
            . '<a href="' . $esc($url) . '" target="_blank" rel="noopener noreferrer" style="font-weight:700">'
            . '<i class="fas fa-arrow-up-right-from-square" aria-hidden="true"></i> Open the guide in a new tab</a></p></div>';
    }
}
