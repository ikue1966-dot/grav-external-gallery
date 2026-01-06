<?php
namespace Grav\Plugin;

use Grav\Common\Plugin;
use Grav\Common\Cache;
use Grav\Common\Page\Page;
use Grav\Common\Yaml;

class ExternalGalleryPlugin extends Plugin
{
    protected int $thumbMinPerRequest = PHP_INT_MAX;
    private string $shareHost  = 'https://carraway.spdns.de';
    private string $shareToken = '';
    private string $webdavPath = '';

    private int $thumbWidth = 450;
    private int $thumbJpegQuality = 82;

    private int $previewMax = 2000;
    private int $previewJpegQuality = 86;

    private int $listCacheSeconds = 600;
    private int $thumbRefreshSeconds = 86400;

    // nur wie viele Thumbs pro Request NEU erzeugt werden
    private int $thumbBatchPerRequest = 30;

    // maximal wie lange pro Request Thumbs generiert werden dürfen (Sekunden)
    private float $thumbTimeBudgetSeconds = 20.0;

    private string $scope = '';

    // Public placeholder under /images/… (verlässlich auslieferbar)
    private string $placeholderPublicUrl = '/images/external-gallery/placeholder.jpg';

    public static function getSubscribedEvents(): array
    {
        return [
            'onPluginsInitialized' => ['onPluginsInitialized', 0],
        ];
    }

    public function onPluginsInitialized(): void
    {
        if ($this->isAdmin()) {
            $this->enable([
                'onAdminTwigVariables' => ['onAdminTwigVariables', 0],
            ]);
            return;
        }

        if ($this->config->get('plugins.external-gallery.enabled', true) !== true) {
            return;
        }

        $this->enable([
            'onTwigSiteVariables' => ['onTwigSiteVariables', 0],
            'onPagesInitialized'  => ['onPagesInitialized', 0],
        ]);
    }

    /**
     * Admin: read-only history markdown (Anzeige)
     */
public function onAdminTwigVariables(): void
{
    $root = $this->getGravRoot();
    $file = $root . '/user/config/external-gallery-history.yaml';

    $history = [];
    if (is_file($file)) {
        try {
            $cfg = Yaml::parseFile($file);
            $history = $cfg['history'] ?? [];
            if (!is_array($history)) $history = [];
        } catch (\Throwable $e) {
            $history = [];
        }
    }

    // neueste zuerst
    $history = array_reverse($history);

    $rows = [];

    foreach ($history as $h) {
        $title = (string)($h['title'] ?? '');
        $page  = (string)($h['page'] ?? '');
        $host  = (string)($h['nc_host'] ?? '');
        $token = (string)($h['nc_token'] ?? '');
        $path  = (string)($h['nc_path'] ?? '');
        $ts    = (string)($h['timestamp'] ?? '');

        // --- Datum + Veranstaltungsname aus Titel ziehen ---
        $date = '';
        $event = $title;

        if (preg_match('/\b(20\d{2})-(\d{2})-(\d{2})\b\s*(.*)$/', $title, $m)) {
            $date  = sprintf('%02d.%02d.%04d', (int)$m[3], (int)$m[2], (int)$m[1]);
            $event = trim($m[4]) ?: $title;
        }

        // --- Token kurz darstellen ---
        $tokenShort = '';
        if ($token !== '') {
            $tokenShort = substr($token, 0, 6) . '…' . substr($token, -4);
        }

        // --- Bildanzahl (best effort aus map.json) ---
        $imageCount = null;
        if ($host && $token) {
            $scope = substr(md5(rtrim($host, '/') . '|' . $token . '|' . $path), 0, 12);
            $mapFs = $root . '/cache/external-gallery/' . $scope . '/map.json';

            if (is_file($mapFs)) {
                $map = json_decode((string)@file_get_contents($mapFs), true);
                if (is_array($map)) {
                    $imageCount = count($map);
                }
            }
        }

        // Views (Admin-seitig erstmal leer)
        $views = null;

        $rows[] = [
            'event'        => $event,
            'date'         => $date,
            'page'         => $page,
            'token_short'  => $tokenShort,
            'token_full'   => $token,
            'host'         => $host,
            'path'         => $path,
            'timestamp'    => $ts,
            'image_count'  => $imageCount,
            'views'        => $views,
        ];
        $this->grav['twig']->twig_vars['external_gallery_history_html'] = $this->renderHistoryHtmlTable($rows);
    }

    // 👉 DAS ist entscheidend für das Twig-Template im Admin
    $this->grav['twig']->twig_vars['external_gallery_history_rows'] = $rows;
}
private function renderHistoryHtmlTable(array $rows): string
{
    if (!$rows) {
        return '<div class="notice secondary">Noch keine Historie vorhanden.</div>';
    }

    $esc = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    $html = '<div class="table-responsive"><table class="table">';
    $html .= '<thead><tr>'
          .  '<th>Veranstaltung</th>'
          .  '<th>Datum</th>'
          .  '<th>Token</th>'
          .  '<th>Bilder</th>'
          .  '<th>Views</th>'
          .  '</tr></thead><tbody>';

    foreach ($rows as $r) {
        $event = $esc($r['event'] ?? '');
        $date  = $esc($r['date'] ?? '–');
        $tokenShort = $esc($r['token_short'] ?? '–');
        $tokenFull  = $esc($r['token_full'] ?? '');
        $imgCount   = $r['image_count'] ?? null;
        $views      = $r['views'] ?? null;

        $imgCountOut = ($imgCount === null) ? '–' : $esc($imgCount);
        $viewsOut    = ($views === null) ? '–' : $esc($views);

        $page = trim((string)($r['page'] ?? ''));
        $pageLine = $page ? '<div style="opacity:.7;font-size:12px;">' . $esc($page) . '</div>' : '';

        $html .= '<tr>'
              .  '<td><strong>' . $event . '</strong>' . $pageLine . '</td>'
              .  '<td>' . ($date !== '' ? $date : '–') . '</td>'
              .  '<td title="' . $tokenFull . '">' . ($tokenShort !== '' ? $tokenShort : '–') . '</td>'
              .  '<td>' . $imgCountOut . '</td>'
              .  '<td>' . $viewsOut . '</td>'
              .  '</tr>';
    }

    $html .= '</tbody></table></div>';
    return $html;
}

    /**
     * Frontend endpoints:
     *  - ?extpreview=<id> : preview jpg (max 2000) for overlay
     *  - ?extdl=<id>      : raw download
     */
    public function onPagesInitialized(): void
    {
        $uri = $this->grav['uri'];

        $previewId = method_exists($uri, 'query') ? $uri->query('extpreview') : null;
        $dlId      = method_exists($uri, 'query') ? $uri->query('extdl') : null;

        if (!$previewId && method_exists($uri, 'param')) {
            $previewId = $previewId ?: $uri->param('extpreview');
            $dlId      = $dlId      ?: $uri->param('extdl');
        }

        if ($previewId) {
            $this->handlePreviewRequest((string)$previewId);
            exit;
        }
        if ($dlId) {
            $this->handleDownloadRequest((string)$dlId);
            exit;
        }
    }

    private function handlePreviewRequest(string $id): void
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $id)) {
            $this->sendText(400, 'Bad Request');
            return;
        }

        $this->loadConfigFromCurrentPage();
        if ($this->shareToken === '') {
            $this->sendText(404, 'Not Found');
            return;
        }

        $this->scope = substr(md5($this->shareHost . '|' . $this->shareToken . '|' . $this->webdavPath), 0, 12);

        $root = $this->getGravRoot();
        $baseCache = $root . '/cache/external-gallery/' . $this->scope;

        $mapFs     = $baseCache . '/map.json';
        $origDirFs = $baseCache . '/originals';
        $prevDirFs = $baseCache . '/previews';

        $this->ensureDir($origDirFs);
        $this->ensureDir($prevDirFs);

        if (!is_file($mapFs)) {
            $this->sendText(404, 'Not Found');
            return;
        }

        $map  = json_decode((string)@file_get_contents($mapFs), true);
        $name = is_array($map) ? ($map[$id] ?? null) : null;
        if (!$name || !is_string($name)) {
            $this->sendText(404, 'Not Found');
            return;
        }

        $previewFs = $prevDirFs . '/' . $id . '.jpg';
        if (is_file($previewFs) && filesize($previewFs) > 0) {
            $this->sendJpegFile($previewFs, 86400);
            return;
        }

        $origFs = $origDirFs . '/' . $id . '_' . $this->safeFileName($name);
        $webdavUrl = rtrim($this->shareHost, '/') . '/public.php/webdav/';
        $path = ltrim($this->webdavPath, '/');

        if (!is_file($origFs) || filesize($origFs) === 0) {
            if (!$this->downloadViaWebdav($webdavUrl, $path, $name, $origFs)) {
                $this->sendText(404, 'Not Found');
                return;
            }
        }

        if (!$this->createJpegPreview($origFs, $previewFs, $this->previewMax, $this->previewJpegQuality)) {
            $this->sendText(500, 'Preview generation failed');
            return;
        }

        $this->sendJpegFile($previewFs, 86400);
    }

    private function handleDownloadRequest(string $id): void
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $id)) {
            $this->sendText(400, 'Bad Request');
            return;
        }

        $this->loadConfigFromCurrentPage();
        if ($this->shareToken === '') {
            $this->sendText(404, 'Not Found');
            return;
        }

        $this->scope = substr(md5($this->shareHost . '|' . $this->shareToken . '|' . $this->webdavPath), 0, 12);

        $root = $this->getGravRoot();
        $mapFs = $root . '/cache/external-gallery/' . $this->scope . '/map.json';
        if (!is_file($mapFs)) {
            $this->sendText(404, 'Not Found');
            return;
        }

        $map  = json_decode((string)@file_get_contents($mapFs), true);
        $name = is_array($map) ? ($map[$id] ?? null) : null;
        if (!$name || !is_string($name)) {
            $this->sendText(404, 'Not Found');
            return;
        }

        $webdavUrl = rtrim($this->shareHost, '/') . '/public.php/webdav/';
        $path = ltrim($this->webdavPath, '/');

        $url = rtrim($webdavUrl, '/') . '/' . ltrim($path, '/');
        $url = rtrim($url, '/') . '/' . rawurlencode($name);

        $resp = $this->curlRequest($url, 'GET', null, [
            'Authorization: Basic ' . base64_encode($this->shareToken . ':'),
        ]);

        if ($resp['ok'] !== true || empty($resp['body'])) {
            $this->sendText(404, 'Not Found');
            return;
        }

        $ctype = $resp['headers']['content-type'] ?? $this->guessContentType($name);
        $filename = $this->safeDownloadName($name);

        header('Content-Type: ' . $ctype);
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store, max-age=0');

        echo $resp['body'];
    }

    public function onTwigSiteVariables(): void
    {
        $this->loadConfigFromCurrentPage();

        if ($this->shareToken === '') {
            $this->grav['twig']->twig_vars['external_gallery_images'] = [];
            return;
        }

        $this->scope = substr(md5($this->shareHost . '|' . $this->shareToken . '|' . $this->webdavPath), 0, 12);

        $root = $this->getGravRoot();

        // Ensure placeholder exists (public)
        $placeholderFs = $root . $this->placeholderPublicUrl;
        $this->ensureDir(dirname($placeholderFs));
        $this->ensurePlaceholderJpeg($placeholderFs);

        $thumbDirFs = $root . '/images/external-gallery/' . $this->scope . '/thumbs';
        $origDirFs  = $root . '/cache/external-gallery/' . $this->scope . '/originals';
        $mapFs      = $root . '/cache/external-gallery/' . $this->scope . '/map.json';
        $metaFs     = $root . '/cache/external-gallery/' . $this->scope . '/meta.json';

        $this->ensureDir($thumbDirFs);
        $this->ensureDir($origDirFs);
        $this->ensureDir(dirname($mapFs));
        $this->ensureDir(dirname($metaFs));

        $webdavUrl = rtrim($this->shareHost, '/') . '/public.php/webdav/';
        $path = ltrim($this->webdavPath, '/');

        /** @var Cache $cache */
        $cache = $this->grav['cache'];
        $cacheKey = 'ext_gallery_list_' . md5($this->shareHost . '|' . $this->shareToken . '|' . $path);

        $items = $cache->fetch($cacheKey);
        if (!is_array($items)) {
            $items = $this->listImagesWebdav($webdavUrl, $path);
            $cache->save($cacheKey, $items, $this->listCacheSeconds);
        }

        // Share title -> heading/date in Twig
        $shareTitle = $this->fetchShareTitle();
        $this->grav['twig']->twig_vars['external_gallery_title_raw'] = $shareTitle;
        $this->grav['twig']->twig_vars['external_gallery_title_parts'] = $this->parseTitleDate($shareTitle);

        // Write history (only if token/host/path changed)
        $this->appendHistoryIfChanged($shareTitle);

        // Map: id -> filename
        $map = [];
        foreach ($items as $it) {
            if (!empty($it['name'])) {
                $id = md5($this->scope . '|' . $it['name']);
                $map[$id] = $it['name'];
            }
        }
        @file_put_contents($mapFs, json_encode($map));

        $meta = is_file($metaFs) ? (json_decode((string)@file_get_contents($metaFs), true) ?: []) : [];
        if (!is_array($meta)) $meta = [];

        $images = [];
        $generatedThisRequest = 0;
        $thumbGenStart = microtime(true);
        $thumbGenAllowed = true;

        foreach ($items as $it) {
            $name = $it['name'] ?? '';
            if (!$name) continue;

            $id = md5($this->scope . '|' . $name);

            $thumbFs  = $thumbDirFs . '/' . $id . '.jpg';
            $thumbUrl = '/images/external-gallery/' . $this->scope . '/thumbs/' . $id . '.jpg';

            // Always show something
            $thumbToUse = is_file($thumbFs) ? $thumbUrl : $this->placeholderPublicUrl;

            // decide whether we generate thumb (but not required for display)
            $needThumb = true;
            if (is_file($thumbFs)) {
                $age = time() - (int)filemtime($thumbFs);
                if ($age < $this->thumbRefreshSeconds) $needThumb = false;
            }
// Zeitbudget erreicht? -> nur stoppen, wenn Mindestanzahl Thumbs erzeugt wurde
if ($thumbGenAllowed && (microtime(true) - $thumbGenStart) > $this->thumbTimeBudgetSeconds) {
    if ($generatedThisRequest >= $this->thumbMinPerRequest) {
        $thumbGenAllowed = false;
    }
}


            if ($needThumb && $thumbGenAllowed && $generatedThisRequest < $this->thumbBatchPerRequest) {
                $origFs = $origDirFs . '/' . $id . '_' . $this->safeFileName($name);

                if ($this->downloadViaWebdav($webdavUrl, $path, $name, $origFs)) {
                    $dims = $this->getImageDimsRespectingExif($origFs);
                    if ($dims) $meta[$id] = ['w' => (int)$dims['w'], 'h' => (int)$dims['h']];

                    $this->createJpegThumb($origFs, $thumbFs, $this->thumbWidth, $this->thumbJpegQuality);
                    $generatedThisRequest++;

                    if (is_file($thumbFs) && filesize($thumbFs) > 0) {
                        $thumbToUse = $thumbUrl;
                    }
                }
            }

            // ratio fallback
            $tw = null; $th = null;
            if (is_file($thumbFs)) {
                $tinfo = @getimagesize($thumbFs);
                if ($tinfo) { $tw = (int)$tinfo[0]; $th = (int)$tinfo[1]; }
            } else {
                $pinfo = @getimagesize($placeholderFs);
                if ($pinfo) { $tw = (int)$pinfo[0]; $th = (int)$pinfo[1]; }
            }

            $w = isset($meta[$id]['w']) ? (int)$meta[$id]['w'] : null;
            $h = isset($meta[$id]['h']) ? (int)$meta[$id]['h'] : null;

            $images[] = [
                'id'     => $id,
                'name'   => $name,
                'thumb'  => $thumbToUse,
                'width'  => $w,
                'height' => $h,
                'tw'     => $tw,
                'th'     => $th,
                'mtime'  => $it['mtime'] ?? null,
            ];
        }

        @file_put_contents($metaFs, json_encode($meta));

        // Progress info for template (thumbnails/previews generation)
        try {
            $total = count($images);
            $ready = 0;
            foreach ($images as $img) {
                if (($img['thumb'] ?? '') !== $this->placeholderPublicUrl) {
                    $ready++;
                }
            }
            $elapsed = microtime(true) - $thumbGenStart;
            $percent = $total > 0 ? round(($ready * 100.0) / $total, 1) : 100.0;

            $this->grav['twig']->twig_vars['external_gallery_progress'] = [
                'total' => $total,
                'thumbs_ready' => $ready,
                'thumbs_missing' => max(0, $total - $ready),
                'generated_this_request' => (int)$generatedThisRequest,
                'time_budget_seconds' => (float)$this->thumbTimeBudgetSeconds,
                'batch_limit' => (int)$this->thumbBatchPerRequest,
                'time_elapsed_seconds' => round($elapsed, 3),
                'generation_stopped' => !$thumbGenAllowed,
                'is_complete' => ($total === 0) ? true : ($ready >= $total),
                'percent' => $percent,
            ];
        } catch (\Throwable $e) {
            $this->grav['twig']->twig_vars['external_gallery_progress'] = [
                'total' => count($images),
                'thumbs_ready' => 0,
                'thumbs_missing' => count($images),
                'generated_this_request' => (int)$generatedThisRequest,
                'time_budget_seconds' => (float)$this->thumbTimeBudgetSeconds,
                'batch_limit' => (int)$this->thumbBatchPerRequest,
                'time_elapsed_seconds' => 0.0,
                'generation_stopped' => true,
                'is_complete' => false,
                'percent' => 0.0,
            ];
        }

        $this->grav['twig']->twig_vars['external_gallery_images'] = $images;
    }

    private function loadConfigFromCurrentPage(): void
    {
        $this->shareHost  = 'https://carraway.spdns.de';
        $this->shareToken = '';
        $this->webdavPath = '';

        $page = $this->grav['page'] ?? null;
        if (!$page instanceof Page) return;

        $h = $page->header();
        if (!$h) return;

        $host  = $h->nc_host  ?? null;
        $token = $h->nc_token ?? null;
        $path  = $h->nc_path  ?? null;

        if (!empty($host)) {
            $host = preg_replace('#^https?://#i', '', trim((string)$host));
            $this->shareHost = 'https://' . $host;
        }
       	$minp = $h->thumb_min_per_request ?? null;
        if ($minp !== null && is_numeric($minp)) {
            $m = (int)$minp;
            if ($m < 0) $m = 0;
            $this->thumbMinPerRequest = ($m > 0) ? (int) $m : PHP_INT_MAX;

        }

        if (!empty($token)) {
            $t = trim((string)$token);
            $t = preg_replace('#^https?://[^/]+/s/#i', '', $t);
            $t = preg_replace('#^/s/#i', '', $t);
            $t = preg_replace('#^s/#i', '', $t);
            $t = ltrim($t, '/');
            $this->shareToken = $t;
        }

        if (!empty($path)) {
            $this->webdavPath = trim((string)$path);
        }

        // Optional overrides from page frontmatter (safe defaults)
        $batch = $h->thumb_batch_per_request ?? $h->thumbBatchPerRequest ?? null;
        if ($batch !== null && is_numeric($batch)) {
            $b = (int)$batch;
            if ($b < 0) $b = 0;
            $this->thumbBatchPerRequest = $b;
        }

        $budget = $h->thumb_time_budget_seconds ?? $h->thumbTimeBudgetSeconds ?? null;
        if ($budget !== null && is_numeric($budget)) {
            $s = (float)$budget;
            if ($s < 1) $s = 1.0;
            if ($s > 120) $s = 120.0; // guard rails
            $this->thumbTimeBudgetSeconds = $s;
        }
    }

    /**
     * Actually save history to /user/config/external-gallery-history.yaml
     * Only append if host/token/path differs from last entry.
     */
    private function appendHistoryIfChanged(string $shareTitle): void
    {
        try {
            $file = $this->getGravRoot() . '/user/config/external-gallery-history.yaml';

            $data = ['history' => []];
            if (is_file($file)) {
                $parsed = Yaml::parseFile($file);
                if (is_array($parsed)) $data = $parsed;
            }

            if (!isset($data['history']) || !is_array($data['history'])) {
                $data['history'] = [];
            }

            $last = end($data['history']);

            $current = [
                'timestamp' => date('Y-m-d H:i:s'),
                'nc_host'   => preg_replace('#^https?://#i', '', $this->shareHost),
                'nc_token'  => $this->shareToken,
                'nc_path'   => $this->webdavPath,
                'page'      => ($this->grav['page'] instanceof Page) ? $this->grav['page']->route() : '',
                'title'     => $shareTitle,
            ];

            $changed = true;
            if (is_array($last)) {
                $changed =
                    (($last['nc_host'] ?? '') !== $current['nc_host']) ||
                    (($last['nc_token'] ?? '') !== $current['nc_token']) ||
                    (($last['nc_path'] ?? '') !== $current['nc_path']);
            }

            if ($changed) {
                $data['history'][] = $current;
                @file_put_contents($file, Yaml::dump($data, 4));
            }
        } catch (\Throwable $e) {
            // never break page rendering because of history
            $this->grav['log']->warning('external-gallery: cannot write history: ' . $e->getMessage());
        }
    }

    private function ensurePlaceholderJpeg(string $file): void
    {
        if (is_file($file) && filesize($file) > 0) return;

        // If GD is not available, just skip (will still not break, but placeholder may be missing)
        if (!function_exists('imagecreatetruecolor') || !function_exists('imagejpeg')) return;

        $w = 600; $h = 450;
        $img = imagecreatetruecolor($w, $h);
        $bg  = imagecolorallocate($img, 235, 235, 235);
        imagefilledrectangle($img, 0, 0, $w, $h, $bg);

        $txt = imagecolorallocate($img, 160, 160, 160);
        imagestring($img, 5, 20, 20, 'Loading...', $txt);

        @imagejpeg($img, $file, 85);
        imagedestroy($img);
    }

    private function listImagesWebdav(string $webdavUrl, string $webdavPath): array
    {
        $target = rtrim($webdavUrl, '/') . '/' . ltrim($webdavPath, '/');

        $xmlBody = <<<XML
<?xml version="1.0"?>
<d:propfind xmlns:d="DAV:">
  <d:prop>
    <d:displayname/>
    <d:resourcetype/>
    <d:getlastmodified/>
  </d:prop>
</d:propfind>
XML;

        $resp = $this->curlRequest($target, 'PROPFIND', $xmlBody, [
            'Depth: 1',
            'Content-Type: application/xml; charset=utf-8',
            'Authorization: Basic ' . base64_encode($this->shareToken . ':'),
        ]);

        if ($resp['ok'] !== true) return [];

        $doc = new \DOMDocument();
        if (!@$doc->loadXML($resp['body'])) return [];

        $xpath = new \DOMXPath($doc);
        $xpath->registerNamespace('d', 'DAV:');

        $items = [];
        foreach ($xpath->query('//d:response') as $respNode) {
            $nameNode = $xpath->query('.//d:displayname', $respNode)->item(0);
            $name = $nameNode ? trim($nameNode->nodeValue) : '';
            if ($name === '') continue;

            $isCollection = $xpath->query('.//d:resourcetype/d:collection', $respNode)->length > 0;
            if ($isCollection) continue;

            if (!preg_match('/\.(jpe?g|png|webp|gif)$/i', $name)) continue;

            $lmNode = $xpath->query('.//d:getlastmodified', $respNode)->item(0);
            $lastModified = $lmNode ? trim($lmNode->nodeValue) : '';
            $mtime = $lastModified ? strtotime($lastModified) : null;

            $items[] = ['name' => $name, 'mtime' => $mtime];
        }

        usort($items, fn($a, $b) => strcasecmp($a['name'], $b['name']));
        return $items;
    }

    private function downloadViaWebdav(string $webdavUrl, string $webdavPath, string $fileName, string $destFs): bool
    {
        $url = rtrim($webdavUrl, '/') . '/' . ltrim($webdavPath, '/');
        $url = rtrim($url, '/') . '/' . rawurlencode($fileName);

        $resp = $this->curlRequest($url, 'GET', null, [
            'Authorization: Basic ' . base64_encode($this->shareToken . ':'),
        ]);

        if ($resp['ok'] !== true || ($resp['body'] ?? '') === '') return false;

        $ctype = strtolower($resp['headers']['content-type'] ?? '');
        if ($ctype && str_contains($ctype, 'text/html')) return false;

        @file_put_contents($destFs, $resp['body']);
        return is_file($destFs) && filesize($destFs) > 0;
    }

    private function getImageDimsRespectingExif(string $file): ?array
    {
        $info = @getimagesize($file);
        if (!$info || empty($info[0]) || empty($info[1])) return null;

        $w = (int)$info[0];
        $h = (int)$info[1];

        $mime = $info['mime'] ?? '';
        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
            $exif = @exif_read_data($file);
            if (!empty($exif['Orientation'])) {
                $ori = (int)$exif['Orientation'];
                if (in_array($ori, [5, 6, 7, 8], true)) {
                    [$w, $h] = [$h, $w];
                }
            }
        }
        return ['w' => $w, 'h' => $h];
    }

    private function applyExifRotationIfNeeded($img, string $srcFs)
    {
        if (!function_exists('exif_read_data') || !function_exists('imagerotate')) return $img;
        $exif = @exif_read_data($srcFs);
        if (empty($exif['Orientation'])) return $img;

        $ori = (int)$exif['Orientation'];
        if ($ori === 3) return imagerotate($img, 180, 0);
        if ($ori === 6) return imagerotate($img, -90, 0);
        if ($ori === 8) return imagerotate($img, 90, 0);
        return $img;
    }

    private function createJpegThumb(string $srcFs, string $destFs, int $targetW, int $quality): void
    {
        if (!is_file($srcFs) || filesize($srcFs) === 0) return;

        $info = @getimagesize($srcFs);
        if (!$info || empty($info[0]) || empty($info[1])) return;

        $mime = $info['mime'] ?? '';
        $src = null;

        switch ($mime) {
            case 'image/jpeg': $src = @imagecreatefromjpeg($srcFs); break;
            case 'image/png':  $src = @imagecreatefrompng($srcFs);  break;
            case 'image/webp': if (function_exists('imagecreatefromwebp')) $src = @imagecreatefromwebp($srcFs); break;
            case 'image/gif':  $src = @imagecreatefromgif($srcFs);  break;
        }
        if (!$src) return;

        if ($mime === 'image/jpeg') $src = $this->applyExifRotationIfNeeded($src, $srcFs);

        $w = imagesx($src); $h = imagesy($src);
        if ($w <= 0 || $h <= 0) { imagedestroy($src); return; }

        $newW = min($targetW, $w);
        $newH = (int)round($h * ($newW / $w));

        $dst = imagecreatetruecolor($newW, $newH);
        $white = imagecolorallocate($dst, 255, 255, 255);
        imagefilledrectangle($dst, 0, 0, $newW, $newH, $white);

        imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $w, $h);
        @imagejpeg($dst, $destFs, $quality);

        imagedestroy($src);
        imagedestroy($dst);
    }

    private function createJpegPreview(string $srcFs, string $destFs, int $maxDim, int $quality): bool
    {
        if (!is_file($srcFs) || filesize($srcFs) === 0) return false;

        $info = @getimagesize($srcFs);
        if (!$info || empty($info[0]) || empty($info[1])) return false;

        $mime = $info['mime'] ?? '';
        $src = null;

        switch ($mime) {
            case 'image/jpeg': $src = @imagecreatefromjpeg($srcFs); break;
            case 'image/png':  $src = @imagecreatefrompng($srcFs);  break;
            case 'image/webp': if (function_exists('imagecreatefromwebp')) $src = @imagecreatefromwebp($srcFs); break;
            case 'image/gif':  $src = @imagecreatefromgif($srcFs);  break;
        }
        if (!$src) return false;

        if ($mime === 'image/jpeg') $src = $this->applyExifRotationIfNeeded($src, $srcFs);

        $w = imagesx($src); $h = imagesy($src);
        if ($w <= 0 || $h <= 0) { imagedestroy($src); return false; }

        $long = max($w, $h);
        $scale = ($long > $maxDim) ? ($maxDim / $long) : 1.0;

        $newW = (int)round($w * $scale);
        $newH = (int)round($h * $scale);

        $dst = imagecreatetruecolor($newW, $newH);
        $white = imagecolorallocate($dst, 255, 255, 255);
        imagefilledrectangle($dst, 0, 0, $newW, $newH, $white);

        imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $w, $h);
        $ok = @imagejpeg($dst, $destFs, $quality);

        imagedestroy($src);
        imagedestroy($dst);

        return (bool)$ok;
    }

    private function curlRequest(string $url, string $method, ?string $body, array $headers): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_HTTPHEADER     => $headers,
        ]);

        if ($method !== 'GET' && $body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $resp = curl_exec($ch);
        $errNo = curl_errno($ch);
        $err = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);

        if ($resp === false) {
            return ['ok'=>false,'status'=>0,'headers'=>[],'body'=>'','error'=>"curl errno=$errNo $err"];
        }

        $rawHeaders = substr($resp, 0, $headerSize);
        $respBody   = substr($resp, $headerSize);

        $parsedHeaders = $this->parseHeaders($rawHeaders);

        $ok = ($status >= 200 && $status < 300) || ($method === 'PROPFIND' && $status === 207);

        return ['ok'=>$ok,'status'=>$status,'headers'=>$parsedHeaders,'body'=>$respBody,'error'=>$errNo ? "curl errno=$errNo $err" : ''];
    }

    private function parseHeaders(string $raw): array
    {
        $out = [];
        $lines = preg_split("/\r\n|\n|\r/", $raw);
        foreach ($lines as $line) {
            $pos = strpos($line, ':');
            if ($pos === false) continue;
            $k = strtolower(trim(substr($line, 0, $pos)));
            $v = trim(substr($line, $pos + 1));
            if ($k !== '') $out[$k] = $v;
        }
        return $out;
    }

    private function guessContentType(string $file): string
    {
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        return match ($ext) {
            'jpg','jpeg' => 'image/jpeg',
            'png'        => 'image/png',
            'webp'       => 'image/webp',
            'gif'        => 'image/gif',
            default      => 'application/octet-stream',
        };
    }

    private function ensureDir(string $dir): void
    {
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
    }

    private function safeFileName(string $name): string
    {
        $base = basename($name);
        $base = preg_replace('/[^A-Za-z0-9._-]+/', '_', $base);
        return $base ?: 'file';
    }

    private function safeDownloadName(string $name): string
    {
        $base = basename($name);
        $base = preg_replace('/[^\pL\pN._-]+/u', '_', $base);
        if ($base === '' || $base === '.' || $base === '..') $base = 'download';
        return $base;
    }

    private function sendText(int $code, string $text): void
    {
        http_response_code($code);
        header('Content-Type: text/plain; charset=utf-8');
        echo $text;
    }

    private function sendJpegFile(string $file, int $maxAge): void
    {
        header('Content-Type: image/jpeg');
        header('Cache-Control: public, max-age=' . $maxAge);
        header('X-Content-Type-Options: nosniff');
        readfile($file);
    }

    private function getGravRoot(): string
    {
        return defined('GRAV_ROOT') ? rtrim(GRAV_ROOT, '/') : rtrim($this->grav['paths']['root'], '/');
    }

    private function fetchShareTitle(): string
    {
        $url = rtrim($this->shareHost, '/') . '/s/' . $this->shareToken;
        $resp = $this->curlRequest($url, 'GET', null, []);

        if ($resp['ok'] !== true || empty($resp['body'])) return '';

        $html = (string)$resp['body'];

        if (preg_match('/property=["\']og:title["\']\s+content=["\']([^"\']+)["\']/i', $html, $m)) {
            return trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        if (preg_match('/<title>\s*(.*?)\s*<\/title>/is', $html, $m)) {
            $t = trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $t = preg_replace('/\s*[-–]\s*Nextcloud.*$/i', '', $t);
            return trim($t);
        }
        return '';
    }

    private function parseTitleDate(string $raw): array
    {
        $raw = trim((string)$raw);
        $year = null; $month = null; $day = null; $title = $raw;

        if (preg_match('/\b(19\d{2}|20\d{2})-(\d{2})-(\d{2})\b\s*(.*)$/', $raw, $m)) {
            $year=(int)$m[1]; $month=(int)$m[2]; $day=(int)$m[3];
            $title = trim($m[4]) ?: $raw;
        } elseif (preg_match('/\b(19\d{2}|20\d{2})\b\s*(.*)$/', $raw, $m)) {
            $year=(int)$m[1];
            $title = trim($m[2]) ?: $raw;
        }

        $dateStr = '';
        if ($year && $month && $day) $dateStr = sprintf('%02d.%02d.%04d', $day, $month, $year);
        elseif ($year) $dateStr = sprintf('01.01.%04d', $year);

        return ['raw'=>$raw,'year'=>$year,'title'=>$title,'date_str'=>$dateStr];
    }
}
