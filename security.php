<?php
if (!defined('ABSPATH')) exit;

function orima_connector_security() {
    global $wp_version, $wp_local_package;
    require_once ABSPATH . '/wp-admin/includes/plugin.php';
    $plugins = [];
    foreach (get_plugins() as $file => $plugin) {
        $slug = strpos($file, '/') === false ? basename($file, '.php') : explode('/', $file, 2)[0];
        $plugins[] = ['slug' => $slug, 'version' => $plugin['Version']];
    }
    $themes = [];
    foreach (wp_get_themes() as $slug => $theme) {
        $themes[] = ['slug' => $slug, 'version' => $theme->get('Version')];
    }
    $locale = $wp_local_package ?? 'en_US';
    $response = rest_ensure_response([
        'core' => ['slug' => 'wordpress', 'version' => $wp_version, 'locale' => $locale],
        'plugins' => $plugins,
        'themes' => $themes,
        'integrity' => orima_connector_core_integrity($wp_version, $locale),
    ]);
    $response->header('Cache-Control', 'private, no-store');
    return $response;
}

function orima_connector_core_integrity($version, $locale) {
    $unavailable = ['status' => 'unavailable'];
    $url = 'https://api.wordpress.org/core/checksums/1.0/?' . http_build_query(['version' => $version, 'locale' => $locale]);
    $response = wp_safe_remote_get($url, ['timeout' => 3, 'redirection' => 0, 'limit_response_size' => 1048576]);
    if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) return $unavailable;
    $manifest = json_decode(wp_remote_retrieve_body($response), true);
    if (!is_array($manifest['checksums'] ?? null)) return $unavailable;
    $expected = [];
    foreach ($manifest['checksums'] as $path => $hash) {
        if (!preg_match('~^wp-(admin|includes)/(?:[^/]+/)*[^/]+$~D', $path)) continue;
        if (preg_match('~(?:^|/)\.{1,2}(?:/|$)|[\\\\\x00-\x1f\x7f]~', $path) ||
            !is_string($hash) || !preg_match('/^[a-f0-9]{32}$/D', $hash)) return $unavailable;
        $expected[$path] = $hash;
    }
    if (!isset($expected['wp-admin/index.php'], $expected['wp-includes/version.php'])) return $unavailable;

    $paths = ['wp-admin', 'wp-includes'];
    $findings = [];
    $total = 0;
    $visited = 0;
    $deadline = microtime(true) + 3;
    $record = function ($path, $kind) use (&$findings, &$total) {
        $total++;
        if (count($findings) < 100) $findings[] = ['path' => $path, 'kind' => $kind];
    };
    while ($paths) {
        if (++$visited > 12000 || microtime(true) > $deadline) return $unavailable;
        $path = array_pop($paths);
        $file = ABSPATH . '/' . $path;
        if (is_link($file)) {
            $record($path, isset($expected[$path]) ? 'modified' : 'unknown');
        } elseif (is_dir($file)) {
            $children = @scandir($file);
            if ($children === false) return $unavailable;
            foreach (array_reverse($children) as $child) {
                if ($child !== '.' && $child !== '..') $paths[] = $path . '/' . $child;
            }
            continue;
        } elseif (isset($expected[$path])) {
            // A package file should be a regular file of bounded size.
            $size = is_file($file) ? @filesize($file) : false;
            if ($size === false || $size > 16777216 || @md5_file($file) !== $expected[$path]) $record($path, 'modified');
        } elseif (file_exists($file)) {
            $record($path, 'unknown');
        }
        unset($expected[$path]);
    }
    foreach ($expected as $path => $hash) $record($path, 'missing');
    return ['status' => 'checked', 'total' => $total, 'findings' => $findings];
}
