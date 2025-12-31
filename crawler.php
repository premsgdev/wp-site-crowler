<?php

declare(strict_types=1);

const BATCH_SIZE = 20;
const TIMEOUT    = 10;
const MAX_LINKS  = 1000; 

$redis = new Redis();
$redis->connect('redis', 6379);

$config   = json_decode(file_get_contents(__DIR__ . '/urls.json'), true);
$websites = $config['urls'] ?? [];

@mkdir(__DIR__ . '/reports', 0777, true);

$pluginBaselineFile = __DIR__ . '/plugin-baseline.json';

$pluginBaselineVersions = [];

if (file_exists($pluginBaselineFile)) {
    $pluginBaselineVersions = json_decode(
        file_get_contents($pluginBaselineFile),
        true
    ) ?? [];
}

/**
 * Fetch a URL and return response details
 */
function fetch(string $url): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT        => TIMEOUT,
        CURLOPT_USERAGENT      => 'WP Diagnostic Crawler',
    ]);

    $html   = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error  = curl_error($ch);

    return [
        'html'   => is_string($html) ? $html : null,
        'status' => $status,
        'error'  => $error ?: null,
    ];
}

/**
 * Detect WordPress & version
 */
function detectWordPress(?string $html): array
{
    if (!$html) {
        return [
            'is_wordpress' => false,
            'version'      => null,
            'is_outdated'  => null,
        ];
    }
    if (str_contains($html, 'wp-content') || str_contains($html, 'wp-includes')) {
        preg_match('/content="WordPress\s*([0-9.]+)"/i', $html, $m);
        $version = $m[1] ?? null;

        return [
            'is_wordpress' => true,
            'version'      => $version,
            'is_outdated'  => $version ? version_compare($version, '6.4', '<') : null,
        ];
    }

    return [
        'is_wordpress' => false,
        'version'      => null,
        'is_outdated'  => null,
    ];
}

function detectPlugins(?string $html, array $baselineVersions): array
{
    if (!$html) {
        return [
            'detected' => [],
            'warnings' => []
        ];
    }

    preg_match_all(
        '#/wp-content/plugins/([^/]+)/#i',
        $html,
        $matches
    );

    $plugins  = [];
    $warnings = [];

    foreach (array_unique($matches[1]) as $plugin) {

        $version   = null;
        $outdated  = null;
        $evidence  = "/wp-content/plugins/$plugin/";

        // Try extracting version from query string
        if (preg_match(
            '#/wp-content/plugins/' . preg_quote($plugin, '#') . '/[^"\']+\?ver=([0-9.]+)#i',
            $html,
            $v
        )) {
            $version = $v[1];

            if (isset($baselineVersions[$plugin])) {
                $outdated = version_compare(
                    $version,
                    $baselineVersions[$plugin],
                    '<'
                );
            }
        } else {
            $warnings[] = "Plugin '{$plugin}' detected without version info";
        }

        if ($version === null && isset($baselineVersions[$plugin])) {
            $warnings[] = "Cannot verify version for '{$plugin}', baseline exists";
        }

        $plugins[] = [
            'name'        => $plugin,
            'version'     => $version,
            'is_outdated' => $outdated,
            'baseline'    => $baselineVersions[$plugin] ?? null,
            'evidence'    => $evidence
        ];
    }

    return [
        'detected' => $plugins,
        'warnings' => array_values(array_unique($warnings))
    ];
}


/**
 * Site-level diagnostics
 */
function detectSiteIssues(string $html, int $status): array
{
    $issues = [];

    if ($status === 200 && trim($html) === '') {
        $issues[] = 'White Screen of Death (empty response)';
    }

    if (str_contains($html, 'Error establishing a database connection')) {
        $issues[] = 'Database connection error';
    }

    if (str_contains($html, 'Briefly unavailable for scheduled maintenance')) {
        $issues[] = 'Maintenance mode stuck';
    }

    if (preg_match('/Parse error|Fatal error|syntax error/i', $html)) {
        $issues[] = 'PHP error displayed on page';
    }

    // Missing CSS / JS detection (very basic but effective)
    if (
        str_contains($html, '<html') &&
        !str_contains($html, '<link') &&
        !str_contains($html, '<script')
    ) {
        $issues[] = 'Unstyled / missing assets (possible mixed content or config issue)';
    }

    return $issues;
}

/**
 * Extract internal links
 */
function extractLinks(string $html, string $base, string $domain): array
{
    preg_match_all('/href=["\'](.*?)["\']/', $html, $matches);

    $links = [];

    foreach ($matches[1] as $link) {
        if (str_starts_with($link, '/')) {
            $link = rtrim($base, '/') . $link;
        }

        $host = parse_url($link, PHP_URL_HOST);
        if ($host === $domain) {
            $links[] = strtok($link, '#');
        }
    }

    return array_unique($links);
}

/* ===================== MAIN LOOP ===================== */

foreach ($websites as $site) {

    echo PHP_EOL . "Crawling: $site" . PHP_EOL;
    echo str_repeat('-', 60) . PHP_EOL;

    $domain = parse_url($site, PHP_URL_HOST);
    $redis->del("visited:$domain");

    $home = fetch($site);

    $report = [
        'site'       => $site,
        'crawled_at' => date(DATE_ATOM),
        'wordpress'  => detectWordPress($home['html'] ?? null),
        'site_status'=> [
            'status'        => $home['status'],
            'error'         => $home['error'] || $home['status'] >= 400,
            'error_message' => $home['error'] ?: ($home['status'] >= 400 ? "HTTP {$home['status']}" : null),
            'diagnostics'   => detectSiteIssues($home['html'] ?? '', $home['status']),
        ],
        'links' => []
    ];

    $report['plugins'] = detectPlugins($home['html'], $pluginBaselineVersions);

    // 🚨 Entire site broken → write report and stop
    if ($report['site_status']['error']) {
        echo "[SITE BROKEN] {$report['site_status']['error_message']}" . PHP_EOL;
        file_put_contents(
            __DIR__ . "/reports/{$domain}-report.json",
            json_encode($report, JSON_PRETTY_PRINT)
        );
        continue;
    }

    $queue = extractLinks($home['html'], $site, $domain);

    while ($queue && count($report['links']) < MAX_LINKS) {

        $batch = array_splice($queue, 0, BATCH_SIZE);
        $multi = curl_multi_init();
        $map   = [];

        foreach ($batch as $url) {
            if ($redis->sIsMember("visited:$domain", $url)) {
                continue;
            }

            $redis->sAdd("visited:$domain", $url);

            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT        => TIMEOUT,
            ]);

            curl_multi_add_handle($multi, $ch);
            $map[spl_object_id($ch)] = $url;
        }

        do {
            curl_multi_exec($multi, $active);
            curl_multi_select($multi);
        } while ($active);

        foreach (curl_multi_get_handles($multi) as $ch) {

            $url    = $map[spl_object_id($ch)];
            $html   = curl_multi_getcontent($ch);
            $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error  = curl_error($ch);

            echo ($error || $status >= 400 ? '[BROKEN] ' : '[OK] ') . $url . PHP_EOL;

            $report['links'][] = [
                'url'           => $url,
                'status'        => $status,
                'error'         => $error ? true : ($status >= 400),
                'error_message' => $error ?: null,
            ];

            if ($status < 400 && $html) {
                $queue = array_merge(
                    $queue,
                    extractLinks($html, $site, $domain)
                );
            }

            curl_multi_remove_handle($multi, $ch);
        }

        curl_multi_close($multi);
        gc_collect_cycles();
    }

    if (count($report['links']) >= MAX_LINKS) {
        $report['site_status']['diagnostics'][] =
            'Massive link sprawl detected (possible malware injection)';
    }

    file_put_contents(
        __DIR__ . "/reports/{$domain}-report.json",
        json_encode($report, JSON_PRETTY_PRINT)
    );
}
