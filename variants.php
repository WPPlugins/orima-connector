<?php
/*
 * Serves A/B test variants on posts and pages. Orima's own code.
 *
 * A test lives in the post meta _orima_experiment and changes one field: the
 * headline (the post title in the main loop) or the text inside an
 * [orima_test]original[/orima_test] shortcode, for example a call to action.
 *
 * Visitors are identified by a random first-party cookie, orima_vid, which is
 * set only when the site's consent tool reports consent through the WP Consent
 * API (category "statistics", filterable). Without consent a visitor sees the
 * original and is not counted in the test. Withdrawing consent deletes the
 * cookie. Assignment uses orima_experiments_assign() from experiments.php, so a
 * visitor gets the same variant as app/experiments/assign.js would give them.
 *
 * Both versions are served at the same URL, and the canonical URL is the plain
 * permalink. Pages with a running test are not cached.
 */
if (!defined('ABSPATH')) exit;

const ORIMA_VARIANTS_COOKIE = 'orima_vid';
const ORIMA_VARIANTS_META = '_orima_experiment';

// The running test on a page, or null. Stored as JSON so the REST field round-trips exactly.
function orima_variants_config($post_id) {
    $raw = get_post_meta((int) $post_id, ORIMA_VARIANTS_META, true);
    $config = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
    $config = is_array($config) ? orima_variants_sanitize($config) : null;
    return is_array($config) ? $config : null;
}

// Validates a test from the REST field. Returns the clean test or a message.
function orima_variants_sanitize($value) {
    if (!is_array($value)) return 'Send a test object.';
    $key = isset($value['key']) ? (string) $value['key'] : '';
    if (!preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $key)) return 'The test key must be lowercase letters, digits and dashes.';
    $field = isset($value['field']) ? $value['field'] : '';
    if (!in_array($field, ['title', 'block'], true)) return 'The field must be title or block.';
    $variants = isset($value['variants']) && is_array($value['variants']) ? array_values($value['variants']) : [];
    if (count($variants) < 1 || count($variants) > 9) return 'Send between 1 and 9 variants.';
    foreach ($variants as $i => $text) {
        if (!is_string($text)) return 'Each variant must be text.';
        $text = trim(preg_replace('/\s+/u', ' ', wp_strip_all_tags($text)));
        if ($text === '' || mb_strlen($text) > 300) return 'Each variant needs 1 to 300 characters.';
        $variants[$i] = $text;
    }
    $coverage = isset($value['coverage']) ? $value['coverage'] : 1;
    if (!is_int($coverage) && !is_float($coverage) || $coverage < 0 || $coverage > 1) return 'Coverage must be between 0 and 1.';
    $namespace = null;
    if (isset($value['namespace'])) {
        $ns = $value['namespace'];
        if (!is_array($ns) || count($ns) !== 3 || !is_string($ns[0]) || !preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $ns[0])
            || !is_numeric($ns[1]) || !is_numeric($ns[2]) || $ns[1] < 0 || $ns[2] > 1 || $ns[1] >= $ns[2]) {
            return 'The namespace must be [name, start, end] with 0 <= start < end <= 1.';
        }
        $namespace = [$ns[0], (float) $ns[1], (float) $ns[2]];
    }
    $status = isset($value['status']) ? $value['status'] : 'running';
    if (!in_array($status, ['running', 'paused'], true)) return 'The status must be running or paused.';
    return ['key' => $key, 'field' => $field, 'variants' => $variants, 'coverage' => (float) $coverage,
        'namespace' => $namespace, 'status' => $status];
}

function orima_variants_has_consent() {
    $category = apply_filters('orima_experiments_consent_category', 'statistics');
    $consent = function_exists('wp_has_consent') ? (bool) wp_has_consent($category) : false;
    return (bool) apply_filters('orima_experiments_has_consent', $consent);
}

/*
 * What one request gets. $cookie is the current orima_vid value, $preview an
 * editor's ?orima_variant=, $new_id the ID to set when there is none yet.
 * cookie is 'set', 'delete' or null. counted is true only when the tag should
 * report this visit as part of the test.
 */
function orima_variants_decide($config, $cookie, $consent, $preview = null, $new_id = null) {
    $valid = is_string($cookie) && preg_match('/^[a-f0-9]{32}$/', $cookie);
    $state = ['variant' => 0, 'counted' => false, 'visitor' => '', 'cookie' => null];
    if (!$consent) {
        if ($cookie !== null && $cookie !== '') $state['cookie'] = 'delete';
    } else {
        $state['visitor'] = $valid ? $cookie : (string) $new_id;
        if (!$valid) $state['cookie'] = 'set';
    }
    if (!$config) return $state;
    $count = 1 + count($config['variants']);
    if ($preview !== null) {
        $state['variant'] = $preview >= 0 && $preview < $count ? (int) $preview : 0;
        return $state;
    }
    if ($config['status'] !== 'running' || $state['visitor'] === '') return $state;
    $variant = orima_experiments_assign($config['key'], $state['visitor'], $count, $config['coverage'], null, $config['namespace']);
    $state['variant'] = max(0, $variant);
    $state['counted'] = $variant >= 0;
    return $state;
}

// The request's test state, set on template_redirect.
function orima_variants_state($set = null) {
    static $state = null;
    if ($set !== null) $state = $set === false ? null : $set;
    return $state;
}

function orima_variants_start() {
    if (is_admin() || !is_singular(['post', 'page'])) return;
    $post_id = (int) get_queried_object_id();
    $config = orima_variants_config($post_id);
    $consent = orima_variants_has_consent();
    $cookie = isset($_COOKIE[ORIMA_VARIANTS_COOKIE]) ? sanitize_text_field(wp_unslash($_COOKIE[ORIMA_VARIANTS_COOKIE])) : null;
    $preview = isset($_GET['orima_variant']) && current_user_can('edit_post', $post_id) ? (int) $_GET['orima_variant'] : null;
    if (!$config && ($consent || $cookie === null)) return;
    $state = orima_variants_decide($config, $cookie, $consent, $preview, bin2hex(random_bytes(16)));
    if ($state['cookie'] !== null && !headers_sent()) {
        $set = $state['cookie'] === 'set';
        setcookie(ORIMA_VARIANTS_COOKIE, $set ? $state['visitor'] : '', [
            'expires' => $set ? time() + 180 * DAY_IN_SECONDS : time() - YEAR_IN_SECONDS,
            'path' => defined('COOKIEPATH') && COOKIEPATH ? COOKIEPATH : '/',
            'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax',
        ]);
    }
    if (!$config) return;
    if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
    nocache_headers();
    if (!headers_sent()) header('Vary: Cookie', false);
    orima_variants_state(['post' => $post_id, 'config' => $config] + $state);
}
add_action('template_redirect', 'orima_variants_start', 1);

function orima_variants_text($field) {
    $state = orima_variants_state();
    if (!$state || $state['config']['field'] !== $field || $state['variant'] < 1) return null;
    return $state['config']['variants'][$state['variant'] - 1];
}

function orima_variants_title($title, $id = 0) {
    $state = orima_variants_state();
    if (!$state || (int) $id !== $state['post'] || !in_the_loop() || !is_main_query()) return $title;
    $text = orima_variants_text('title');
    return $text === null ? $title : esc_html($text);
}
add_filter('the_title', 'orima_variants_title', 20, 2);

function orima_variants_shortcode($atts, $content = '') {
    $text = orima_variants_text('block');
    return $text === null ? wp_kses_post(do_shortcode((string) $content)) : esc_html($text);
}

// Both versions share one URL, so the canonical is the plain permalink.
function orima_variants_canonical($url) {
    $state = orima_variants_state();
    if (!$state) return $url;
    $permalink = get_permalink($state['post']);
    return $permalink ? $permalink : $url;
}
add_filter('get_canonical_url', 'orima_variants_canonical', 20);
add_filter('wpseo_canonical', 'orima_variants_canonical', 20);
add_filter('rank_math/frontend/canonical', 'orima_variants_canonical', 20);

// The Orima tag, printed when the site has a tag key. Counted test visits carry the test and variant.
function orima_variants_tag_markup($key, $state, $origin = 'https://orima.tech') {
    if (!is_string($key) || !preg_match('/^[a-f0-9]{32}$/', $key)) return '';
    $attrs = ' defer src="' . esc_url(rtrim($origin, '/') . '/assets/orima-tag.js') . '" data-key="' . esc_attr($key) . '"';
    if ($state && $state['counted']) {
        $attrs .= ' data-experiment="' . esc_attr($state['config']['key']) . '" data-variant="' . (int) $state['variant'] . '"';
    }
    return '<script' . $attrs . '></script>' . "\n";
}

add_action('wp_head', function () {
    echo wp_kses(orima_variants_tag_markup(get_option('orima_tag_key', ''), orima_variants_state(), apply_filters('orima_tag_origin', 'https://orima.tech')),
        ['script' => ['defer' => true, 'src' => true, 'data-key' => true, 'data-experiment' => true, 'data-variant' => true]]);
}, 1);

add_action('init', function () {
    add_shortcode('orima_test', 'orima_variants_shortcode');
    register_setting('orima_connector', 'orima_tag_key', [
        'type' => 'string', 'default' => '', 'show_in_rest' => true,
        'sanitize_callback' => function ($value) {
            $value = strtolower(trim((string) $value));
            return preg_match('/^[a-f0-9]{32}$/', $value) ? $value : '';
        },
    ]);
});

add_action('rest_api_init', function () {
    register_rest_field(['post', 'page'], 'orima_experiment', [
        'get_callback' => function ($post) { return orima_variants_config($post['id']); },
        'update_callback' => function ($value, $post) {
            if (!current_user_can('edit_post', $post->ID)) return new WP_Error('orima_forbidden', 'You cannot edit this item.', ['status' => 403]);
            if ($value === null) { delete_post_meta($post->ID, ORIMA_VARIANTS_META); return true; }
            $config = orima_variants_sanitize($value);
            if (!is_array($config)) return new WP_Error('orima_invalid_experiment', $config, ['status' => 400]);
            update_post_meta($post->ID, ORIMA_VARIANTS_META, wp_slash(wp_json_encode($config)));
            return true;
        },
        'schema' => ['type' => ['object', 'null'], 'context' => ['edit']],
    ]);
});
