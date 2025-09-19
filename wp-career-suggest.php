<?php

/**

 * Plugin Name: WP Career Suggest

 * Version: 1.5.3

 */

if (!defined('ABSPATH')) exit;
 

add_action('wp_enqueue_scripts', function () {

    wp_enqueue_style(

        'career-suggest-css',

        plugins_url('assets/css/suggest.css', __FILE__),

        [],

        '1.5.3'

    );

    $assetVersion = file_exists(__DIR__ . '/assets/js/suggest.js')

        ? (string) filemtime(__DIR__ . '/assets/js/suggest.js')

        : '1.5.3';

    wp_enqueue_script(

        'career-suggest-js',

        plugins_url('assets/js/suggest.js', __FILE__),

        [],

        $assetVersion,

        true

    );

    wp_localize_script('career-suggest-js', 'CareerSuggestCfg', [

        'endpoint' => rest_url('career-suggest/v1/suggest'),

        'nonce' => wp_create_nonce('wp_rest'),

        'limit' => 8

    ]);

});



add_action('rest_api_init', function () {

    register_rest_route('career-suggest/v1', '/suggest', [

        'methods' => 'GET',

        'permission_callback' => '__return_true',

        'args' => [

            'q' => ['required' => true, 'type' => 'string'],

            'limit' => ['required' => false, 'type' => 'integer'],

            'type' => ['required' => false, 'type' => 'string']

        ],

        'callback' => 'career_suggest_handle'

    ]);

});





function career_suggest_handle(\WP_REST_Request $request) {

    $timeStart = microtime(true);

    $queryString = (string)$request->get_param('q');

    $limit = (int)($request->get_param('limit') ?: 8);

    $requestedType = (string)($request->get_param('type') ?: '');

    $normalizedQuery = career_suggest_normalize($queryString);

    if ($normalizedQuery === '') return new \WP_REST_Response([], 200);

    if ($requestedType !== '' && !in_array($requestedType, ['city','region'], true)) return new \WP_REST_Response(['error' => 'invalid type'], 400);



    $index = career_suggest_locations_index();

    if (empty($index) || !isset($index['items'], $index['prefixMap'])) return new \WP_REST_Response([], 200);



    $items = $index['items'];

    $queryLength = strlen($normalizedQuery);

    $prefixLength = $queryLength >= 3 ? 3 : ($queryLength >= 2 ? 2 : 1);

    $prefixKey = substr($normalizedQuery, 0, $prefixLength);

    $candidateIds = isset($index['prefixMap'][$prefixLength][$prefixKey]) ? $index['prefixMap'][$prefixLength][$prefixKey] : [];



    $prefixMatches = [];

    foreach ($candidateIds as $candidateId) {

        if (!isset($items[$candidateId])) continue;

        $entry = $items[$candidateId];

        if ($requestedType !== '' && $entry['kind'] !== $requestedType) continue;

        $keys = $entry['keys'];

        $hasPrefix = false;

        foreach ($keys as $normalizedKey) {

            if (career_suggest_starts_with($normalizedKey, $normalizedQuery)) { $hasPrefix = true; break; }

        }

        if ($hasPrefix) $prefixMatches[] = $entry;

    }



    if (!empty($prefixMatches)) {

        usort($prefixMatches, function ($a, $b) {

            return strcmp($a['normalizedLabel'], $b['normalizedLabel']);

        });

        $ranked = array_map(function ($entry) { return ['entry' => $entry]; }, $prefixMatches);

    } else {

        $fuzzyMatches = [];

        foreach ($items as $entry) {

            if ($requestedType !== '' && $entry['kind'] !== $requestedType) continue;

            $bestScore = null;

            $bestKey = null;

            foreach ($entry['keys'] as $normalizedKey) {

                $roughThreshold = career_suggest_threshold($normalizedQuery, $normalizedKey);

                if (abs(strlen($normalizedKey) - $queryLength) > $roughThreshold) continue;

                $score = levenshtein($normalizedQuery, $normalizedKey);

                if ($score > $roughThreshold) continue;

                if ($bestScore === null || $score < $bestScore) { $bestScore = $score; $bestKey = $normalizedKey; }

            }

            if ($bestScore !== null) $fuzzyMatches[] = ['entry' => $entry, 'score' => $bestScore, 'key' => $bestKey];

        }

        usort($fuzzyMatches, function ($a, $b) {

            if ($a['score'] === $b['score']) return strcmp($a['key'], $b['key']);

            return $a['score'] <=> $b['score'];

        });

        $ranked = $fuzzyMatches;

    }



    $result = [];

    $seen = [];

    foreach ($ranked as $row) {

        $entry = $row['entry'];

        $dedupeKey = $entry['normalizedLabel'] . '|' . $entry['kind'];

        if (isset($seen[$dedupeKey])) continue;

        $seen[$dedupeKey] = true;

        $payload = ['value' => $entry['label'], 'kind' => $entry['kind']];

        if ($entry['regionName'] !== '') $payload['regionName'] = $entry['regionName'];

        $result[] = $payload;

        if (count($result) >= max(1, min($limit, 20))) break;

    }



    $elapsedMs = round((microtime(true) - $timeStart) * 1000, 1);

    error_log("career-suggest: q='{$normalizedQuery}' type='{$requestedType}' limit={$limit} items=" . count($items) . " candidates=" . count($candidateIds) . " result=" . count($result) . " ms={$elapsedMs}");

    return new \WP_REST_Response($result, 200);

}





function career_suggest_normalize(string $text): string {

    $text = trim($text);

    if ($text === '') return '';

    $text = mb_strtolower($text, 'UTF-8');

    if (function_exists('transliterator_transliterate')) $text = transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $text);

    $text = preg_replace('/[^a-z0-9\s-]/', '', $text);

    $text = preg_replace('/\s+/', ' ', $text);

    return trim($text);

}



function career_suggest_threshold(string $query, string $key): int {

    $referenceLength = max(strlen($query), strlen($key));

    if ($referenceLength <= 4) $factor = 0.75;

    elseif ($referenceLength <= 8) $factor = 0.65;

    else $factor = 0.60;

    $minimumAbsolute = 2;

    return max($minimumAbsolute, (int) floor($referenceLength * $factor));

}



function career_suggest_starts_with(string $text, string $prefix): bool {

    if (function_exists('str_starts_with')) return str_starts_with($text, $prefix);

    $prefixLength = strlen($prefix);

    if ($prefixLength === 0) return true;

    return strncmp($text, $prefix, $prefixLength) === 0;

}



function career_suggest_locations_index(): array {

    static $staticCache = null;
     
    if (is_array($staticCache)) return $staticCache;


    $filePath = wp_normalize_path(plugin_dir_path(__FILE__) . 'data/greece_data.json');

    if (!file_exists($filePath) || !is_readable($filePath)) return [];



    $fileMtime = @filemtime($filePath) ?: 0;

    $fileSize = @filesize($filePath) ?: 0;

    $fingerprint = md5($filePath . '|' . $fileMtime . '|' . $fileSize);

    $transientKey = 'career_suggest_index_' . $fingerprint;



    $cached = get_transient($transientKey);

    if (is_array($cached) && isset($cached['items'], $cached['prefixMap'])) {


        $staticCache = $cached;
        error_log("transient cache");

        return $cached;

    }



    $content = file_get_contents($filePath);

    if ($content === false) return [];

    if (strncmp($content, "\xEF\xBB\xBF", 3) === 0) $content = substr($content, 3);



    $decodeFlags = defined('JSON_INVALID_UTF8_SUBSTITUTE') ? JSON_INVALID_UTF8_SUBSTITUTE : 0;

    $raw = json_decode($content, true, 512, $decodeFlags);

    if (json_last_error() !== JSON_ERROR_NONE || !is_array($raw)) return [];



    $items = [];

    $prefixMap1 = [];

    $prefixMap2 = [];

    $prefixMap3 = [];



    foreach ($raw as $row) {

        $label = isset($row['label']) ? (string)$row['label'] : '';

        $kind = isset($row['kind']) ? (string)$row['kind'] : '';

        if ($label === '' || $kind === '') continue;

        $regionName = isset($row['regionName']) ? (string)$row['regionName'] : '';

        $aliases = isset($row['aliases']) && is_array($row['aliases']) ? $row['aliases'] : [];

        $keys = array_values(array_unique(array_filter(array_map('career_suggest_normalize', array_merge([$label], $aliases)))));

        if (empty($keys)) continue;



        $normalizedLabel = career_suggest_normalize($label);

        $id = count($items);

        $items[$id] = [

            'label' => $label,

            'normalizedLabel' => $normalizedLabel,

            'kind' => $kind,

            'regionName' => $regionName,

            'keys' => $keys

        ];



        foreach ($keys as $k) {

            if ($k === '') continue;

            $p1 = substr($k, 0, 1);

            $p2 = substr($k, 0, 2);

            $p3 = substr($k, 0, 3);

            if ($p1 !== '') $prefixMap1[$p1][] = $id;

            if ($p2 !== '') $prefixMap2[$p2][] = $id;

            if ($p3 !== '') $prefixMap3[$p3][] = $id;

        }

    }



    foreach ($prefixMap1 as $k => $list) $prefixMap1[$k] = array_values(array_unique($list));

    foreach ($prefixMap2 as $k => $list) $prefixMap2[$k] = array_values(array_unique($list));

    foreach ($prefixMap3 as $k => $list) $prefixMap3[$k] = array_values(array_unique($list));



    $index = [

        'items' => $items,

        'prefixMap' => [

            1 => $prefixMap1,

            2 => $prefixMap2,

            3 => $prefixMap3

        ]

    ];



    set_transient($transientKey, $index, 30 * DAY_IN_SECONDS);

    $staticCache = $index;

    return $index;

}
add_action('admin_footer', function() {
    $screen = get_current_screen();
      
    if ($screen && $screen->id === 'wp-jobsearch_page_jobsearch-location-sett-editor') {
       	 ?>
        <script type="text/javascript">
        jQuery(document).ready(function($){
            
            $('.reset-loc-btn-wrap').prepend(
                '<a href="javascript:void(0)" class="jobsearch-btn sync-locations-btn" style="margin-right:5px; background-color:#0073aa;">Sync Locations</a>'
            );

	      // Click handler
            $(document).on('click', '.sync-locations-btn', function(e){
                e.preventDefault();

                $.post(ajaxurl, { action: 'sync_locations_json' }, function(response){
                    alert(response.data.message); 

                });
            });
        });
        </script>
        <?php
        error_log('Sync Locations button added before Data recovery link');
    }
});

add_action('wp_ajax_sync_locations_json', function() {
    global $wpdb;

    
    $normalize = function($text) {
        if (function_exists('transliterator_transliterate')) {
            return transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $text);
        }
        return strtolower($text);
    };

    
    $generateAliases = function($name) use ($normalize) {
        $latin = $normalize($name);
        $aliases = [$latin];
        $aliases[] = str_replace(
            ['ch','th','ps','y','gk','ou'],
            ['h','t','ps','i','g','u'],
            $latin
        );
        $aliases[] = preg_replace('/[^a-z]/', '', $latin);
        return array_values(array_unique($aliases));
    };

    $transients = $wpdb->get_results("
        SELECT option_name FROM {$wpdb->options}
        WHERE option_name LIKE '_transient_career_suggest_index_%'
    ", ARRAY_A);
    if ($transients) {
        foreach ($transients as $t) {
            $key = str_replace('_transient_', '', $t['option_name']);
            delete_transient($key);
        }
    }

    $data = [];

    // --- Fetch Regions ---
    $regions = $wpdb->get_results("
        SELECT DISTINCT states.state_name
        FROM {$wpdb->prefix}jobsearch_countries jc
        INNER JOIN {$wpdb->prefix}jobsearch_states states 
            ON jc.cntry_id = states.cntry_id
        WHERE jc.name = 'Ελλάδα'
    ", ARRAY_A);

    foreach ($regions as $row) {
        $region = $row['state_name'];
        $data[] = [
            'label'   => $region,
            'kind'    => 'region',
            'aliases' => $generateAliases($region)
        ];
    }

    // --- Fetch Cities ---
    $cities = $wpdb->get_results("
        SELECT jci.city_name, states.state_name
        FROM {$wpdb->prefix}jobsearch_countries jc
        INNER JOIN {$wpdb->prefix}jobsearch_cities jci 
            ON jc.cntry_id = jci.cntry_id
        INNER JOIN {$wpdb->prefix}jobsearch_states states 
            ON states.state_id = jci.state_id
        WHERE jc.name = 'Ελλάδα'
    ", ARRAY_A);

    foreach ($cities as $row) {
        $city   = $row['city_name'];
        $region = $row['state_name'];
        $data[] = [
            'label'      => $city,
            'kind'       => 'city',
            'regionName' => $region,
            'aliases'    => $generateAliases($city)
        ];
    }

    
    $folder = plugin_dir_path(__FILE__) . 'data';
    if (!is_dir($folder)) {
        mkdir($folder, 0777, true);
    }

    $filePath = $folder . '/greece_data.json';
    $json_data = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    file_put_contents($filePath, $json_data);

       wp_send_json_success([
        'message' => "JSON file created successfully",
        'file'    => $filePath,
        'count'   => count($data)
    ]);
});

