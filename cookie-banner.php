<?php
if (!defined('ABSPATH')) exit;

function orima_connector_cookie_banner_response($request) {
    if ($request->get_method() === 'GET') {
        return new WP_REST_Response(['enabled' => is_array(get_option('orima_connector_cookie_banner', null))], 200, ['Cache-Control' => 'private, no-store']);
    }
    $params = $request->get_json_params();
    if (!is_array($params) || !array_key_exists('config', $params)) {
        return new WP_Error('orima_invalid_cookie_banner', 'Send the cookie banner configuration.', ['status' => 400]);
    }
    $config = $params['config'];
    if ($config === null) {
        delete_option('orima_connector_cookie_banner');
    } elseif (is_array($config) && is_int($config['version'] ?? null) && $config['version'] >= 1 &&
        $config['version'] <= 999 && strlen(wp_json_encode($config)) <= 12000) {
        update_option('orima_connector_cookie_banner', $config, true);
    } else {
        return new WP_Error('orima_invalid_cookie_banner', 'Send a valid cookie banner configuration.', ['status' => 400]);
    }
    $saved = get_option('orima_connector_cookie_banner', null);
    if ($saved !== $config) return new WP_Error('orima_cookie_banner_write', 'WordPress could not save the cookie banner.', ['status' => 503]);
    return new WP_REST_Response(['enabled' => is_array($saved)], 200, ['Cache-Control' => 'private, no-store']);
}

add_action('wp_enqueue_scripts', function () {
    $config = get_option('orima_connector_cookie_banner', null);
    if (!is_array($config)) return;
    $json = wp_json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    if ($json === false) return;
    wp_enqueue_script('orima-consent', 'https://orima.tech/assets/orima-consent.js', [], null, ['strategy' => 'defer']);
    wp_add_inline_script('orima-consent', 'window.orimaConsentConfig=' . $json . ';', 'before');
}, 0);
