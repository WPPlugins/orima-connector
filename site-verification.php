<?php
if (!defined('ABSPATH')) exit;

// Orima stores the website's IndexNow key and Google's and Bing's site
// verification codes here. WordPress then answers /<key>.txt and prints the meta tag, so
// owners don't upload files or edit their theme.
const ORIMA_CONNECTOR_VERIFICATION_FIELDS = [
    'indexnow_key' => '/^[a-f0-9]{32}$/D',
    'google_site_verification' => '/^[A-Za-z0-9_+\/=-]{1,200}$/D',
    'bing_site_verification' => '/^[A-Za-z0-9]{8,64}$/D',
];

function orima_connector_site_verification() {
    $values = [];
    foreach (ORIMA_CONNECTOR_VERIFICATION_FIELDS as $field => $pattern) {
        $value = get_option('orima_connector_' . $field, '');
        $values[$field] = is_string($value) && preg_match($pattern, $value) ? $value : null;
    }
    return $values;
}

// POST sets or, with null, removes a value. Fields that are left out stay as they are.
function orima_connector_site_verification_response($request) {
    if ($request->get_method() === 'POST') {
        $params = $request->get_json_params();
        if (!is_array($params)) return new WP_Error('orima_invalid_verification', 'Send the values as JSON.', ['status' => 400]);
        foreach (ORIMA_CONNECTOR_VERIFICATION_FIELDS as $field => $pattern) {
            if (!array_key_exists($field, $params)) continue;
            $value = $params[$field];
            if ($value !== null && (!is_string($value) || !preg_match($pattern, $value))) {
                return new WP_Error('orima_invalid_verification', 'Choose a valid IndexNow key or Google or Bing verification code.', ['status' => 400]);
            }
        }
        foreach (array_keys(ORIMA_CONNECTOR_VERIFICATION_FIELDS) as $field) {
            if (!array_key_exists($field, $params)) continue;
            if ($params[$field] === null) delete_option('orima_connector_' . $field);
            else update_option('orima_connector_' . $field, $params[$field], true);
        }
    }
    return new WP_REST_Response(orima_connector_site_verification(), 200, ['Cache-Control' => 'private, no-store']);
}

// The key file's body for a request path, or null for every other path.
function orima_connector_indexnow_key_file($path) {
    $key = orima_connector_site_verification()['indexnow_key'];
    return $key !== null && $path === '/' . $key . '.txt' ? $key : null;
}

add_action('init', function () {
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) return;
    $body = orima_connector_indexnow_key_file(wp_parse_url(sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'] ?? '')), PHP_URL_PATH));
    if ($body === null) return;
    status_header(200);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Robots-Tag: noindex');
    echo esc_html($body);
    exit;
}, 0);

function orima_connector_google_verification_tag() {
    $code = orima_connector_site_verification()['google_site_verification'];
    return $code === null ? '' : '<meta name="google-site-verification" content="' . esc_attr($code) . '" />' . "\n";
}

function orima_connector_bing_verification_tag() {
    $code = orima_connector_site_verification()['bing_site_verification'];
    return $code === null ? '' : '<meta name="msvalidate.01" content="' . esc_attr($code) . '" />' . "\n";
}

add_action('wp_head', function () {
    echo wp_kses(orima_connector_google_verification_tag() . orima_connector_bing_verification_tag(), ['meta' => ['name' => true, 'content' => true]]);
}, 1);
