<?php
if (!defined('ABSPATH')) exit;
// Site operator (Orima Connector 1.18.0, site_operator_v1 and code_fixes_v1): what Orima's site
// agent needs to look after a whole WordPress site, not only page text.
//
// Reads (orima/v6, site administrators only): an inventory of the site (theme, plugins, post types
// with their entries per status, reading settings, caching, widgets), the entries of any post type
// in every status, where a text appears across the site, the theme and plugin code, a code search
// and the end of the PHP error log.
//
// Writes go through orima/v6/operations with the same operation receipts as field writes, so a
// retried write never runs twice and every change can be undone from its receipt:
//   status            one entry's publication status (publish, draft, pending, private, future)
//   text:content      one exact snippet in an entry's content (not page builder data)
//   text:widget:<widget id>:<key>, text:theme_mod:<name>, text:option:blogname|blogdescription
//                     one exact snippet in a widget, a Customizer setting or the site title
//   code:<name>.<php|css|js>   one fix file, only when code-fixes.php is installed (see that file)
// Every applied write clears the known page caches so visitors see it.

const ORIMA_SITE_STATUSES = ['publish', 'draft', 'pending', 'private', 'future'];

function orima_site_admin() {
    return current_user_can(is_multisite() ? 'manage_network_options' : 'manage_options');
}

add_action('rest_api_init', function () {
    $admin = 'orima_site_admin';
    $routes = [
        '/site' => ['GET', 'orima_site_inventory_response'],
        '/entries' => ['GET', 'orima_site_entries_response'],
        '/find' => ['GET', 'orima_site_find_response'],
        '/field' => ['GET', 'orima_site_field_response'],
        '/code' => ['GET', 'orima_site_code_response'],
        '/code-search' => ['GET', 'orima_site_code_search_response'],
        '/errors' => ['GET', 'orima_site_errors_response'],
        '/cache-purge' => ['POST', 'orima_site_cache_purge_response'],
        '/operations' => ['POST', 'orima_site_submit_operation'],
        '/operations/(?P<operation_key>[a-f0-9]{32})' => ['GET', 'orima_site_lookup_operation'],
    ];
    foreach ($routes as $route => [$method, $callback]) {
        register_rest_route('orima/v6', $route, ['methods' => $method, 'permission_callback' => $admin, 'callback' => $callback]);
    }
});

// Code fixes live in code-fixes.php, which the WordPress.org build leaves out.
function orima_site_code_fixes_available() {
    return defined('ORIMA_CONNECTOR_CODE_FIXES');
}

function orima_site_code_field($field) {
    return orima_site_code_fixes_available() ? orima_site_parse_code_field($field) : null;
}

function orima_site_response($data, $status = 200) {
    return new WP_REST_Response($data, $status, ['Cache-Control' => 'private, no-store']);
}

// ---- Inventory -----------------------------------------------------------------------------

// Post types an owner manages in wp-admin, without WordPress's internal ones.
function orima_site_post_types() {
    $skip = ['attachment', 'revision', 'nav_menu_item', 'custom_css', 'customize_changeset', 'oembed_cache', 'user_request',
        'wp_global_styles', 'wp_font_family', 'wp_font_face', 'wp_navigation'];
    $types = [];
    foreach (get_post_types(['show_ui' => true], 'objects') as $slug => $object) {
        if (in_array($slug, $skip, true)) continue;
        $types[$slug] = $object;
    }
    return $types;
}

function orima_site_cache_plugins() {
    $known = [
        'litespeed' => [defined('LSCWP_V'), 'LiteSpeed Cache'],
        'wp-rocket' => [function_exists('rocket_clean_domain'), 'WP Rocket'],
        'w3tc' => [function_exists('w3tc_flush_all'), 'W3 Total Cache'],
        'wp-super-cache' => [function_exists('wp_cache_clear_cache'), 'WP Super Cache'],
        'wp-fastest-cache' => [class_exists('WpFastestCache'), 'WP Fastest Cache'],
        'sg-optimizer' => [function_exists('sg_cachepress_purge_cache'), 'SiteGround Optimizer'],
        'cache-enabler' => [class_exists('Cache_Enabler'), 'Cache Enabler'],
        'breeze' => [class_exists('Breeze_PurgeCache'), 'Breeze'],
        'autoptimize' => [class_exists('autoptimizeCache'), 'Autoptimize'],
        'wp-optimize' => [class_exists('WP_Optimize'), 'WP-Optimize'],
        'hummingbird' => [class_exists('\\Hummingbird\\WP_Hummingbird'), 'Hummingbird'],
    ];
    $found = [];
    foreach ($known as $id => [$active, $name]) if ($active) $found[] = ['id' => $id, 'name' => $name];
    return $found;
}

function orima_site_inventory() {
    if (!function_exists('get_plugins')) require_once ABSPATH . 'wp-admin/includes/plugin.php';
    $theme = wp_get_theme();
    $active = (array)get_option('active_plugins', []);
    $plugins = [];
    foreach (get_plugins() as $file => $data) {
        $plugins[] = ['file' => $file, 'name' => (string)$data['Name'], 'version' => (string)$data['Version'], 'active' => in_array($file, $active, true) || is_plugin_active($file)];
    }
    $types = [];
    foreach (orima_site_post_types() as $slug => $object) {
        $counts = (array)wp_count_posts($slug);
        $row = ['type' => $slug, 'label' => (string)$object->labels->name, 'public' => (bool)$object->public,
            'has_archive' => (bool)$object->has_archive, 'counts' => []];
        foreach (ORIMA_SITE_STATUSES as $status) $row['counts'][$status] = (int)($counts[$status] ?? 0);
        $types[] = $row;
    }
    $sidebars = [];
    foreach ((array)get_option('sidebars_widgets', []) as $sidebar => $widgets) {
        if ($sidebar === 'array_version' || !is_array($widgets)) continue;
        $sidebars[$sidebar] = array_values(array_filter($widgets, 'is_string'));
    }
    return [
        'wordpress' => ['version' => get_bloginfo('version'), 'php' => PHP_VERSION, 'multisite' => is_multisite(),
            'home' => home_url('/'), 'language' => get_locale(), 'timezone' => wp_timezone_string()],
        'site' => ['title' => get_bloginfo('name'), 'tagline' => get_bloginfo('description')],
        'theme' => ['name' => $theme->get('Name'), 'slug' => $theme->get_stylesheet(), 'version' => $theme->get('Version'),
            'parent' => $theme->parent() ? $theme->get_template() : null, 'block_theme' => function_exists('wp_is_block_theme') && wp_is_block_theme()],
        'plugins' => $plugins,
        'post_types' => $types,
        'reading' => ['show_on_front' => get_option('show_on_front'), 'page_on_front' => (int)get_option('page_on_front'),
            'page_for_posts' => (int)get_option('page_for_posts'), 'posts_per_page' => (int)get_option('posts_per_page'),
            'search_engines_allowed' => get_option('blog_public') === '1' || (int)get_option('blog_public') === 1],
        'permalinks' => (string)get_option('permalink_structure'),
        'caching' => ['plugins' => orima_site_cache_plugins(), 'page_cache' => defined('WP_CACHE') && WP_CACHE,
            'object_cache' => wp_using_ext_object_cache()],
        'debug' => ['debug' => defined('WP_DEBUG') && WP_DEBUG, 'log' => orima_site_error_log() !== null],
        'widgets' => $sidebars,
        'code_fixes' => orima_site_code_fixes_available() ? orima_site_code_fixes_inventory() : ['enabled' => false, 'allowed' => false, 'files' => [], 'available' => false],
    ];
}

function orima_site_inventory_response() {
    return orima_site_response(orima_site_inventory());
}

// ---- Entries -------------------------------------------------------------------------------

function orima_site_entries_response($request) {
    $type = (string)$request->get_param('type');
    $types = orima_site_post_types();
    if (!isset($types[$type])) return new WP_Error('orima_invalid_type', 'Choose a post type from the site overview.', ['status' => 400]);
    $status = (string)($request->get_param('status') ?: 'any');
    if ($status !== 'any' && !in_array($status, ORIMA_SITE_STATUSES, true)) return new WP_Error('orima_invalid_status', 'Choose a valid status.', ['status' => 400]);
    $page = max(1, min(100, (int)$request->get_param('page')));
    $query = new WP_Query(['post_type' => $type, 'post_status' => $status === 'any' ? ORIMA_SITE_STATUSES : $status,
        'posts_per_page' => 50, 'paged' => $page, 's' => (string)$request->get_param('search'), 'orderby' => 'modified', 'order' => 'DESC',
        'no_found_rows' => false, 'ignore_sticky_posts' => true]);
    $items = [];
    foreach ($query->posts as $post) {
        $items[] = ['id' => (int)$post->ID, 'type' => $post->post_type, 'title' => (string)$post->post_title, 'status' => $post->post_status,
            'date' => mysql_to_rfc3339($post->post_date_gmt !== '0000-00-00 00:00:00' ? $post->post_date_gmt : $post->post_date),
            'modified' => mysql_to_rfc3339($post->post_modified_gmt), 'password' => $post->post_password !== '',
            'link' => (string)get_permalink($post->ID), 'builder' => orima_connector_builder_detect(orima_connector_post_metadata($post->ID))];
    }
    return orima_site_response(['type' => $type, 'page' => $page, 'total' => (int)$query->found_posts, 'items' => $items]);
}

// ---- Text locations ------------------------------------------------------------------------

function orima_site_parse_text_field($field) {
    if ($field === 'text:content') return ['kind' => 'content'];
    if (preg_match('/^text:widget:([a-z0-9_-]{1,60})-([0-9]{1,6}):([A-Za-z0-9_-]{1,60})$/D', $field, $m)) return ['kind' => 'widget', 'base' => $m[1], 'n' => (int)$m[2], 'key' => $m[3]];
    if (preg_match('/^text:theme_mod:([A-Za-z0-9_\-\[\]]{1,100})$/D', $field, $m)) return ['kind' => 'theme_mod', 'name' => $m[1]];
    if (preg_match('/^text:option:(blogname|blogdescription)$/D', $field, $m)) return ['kind' => 'option', 'name' => $m[1]];
    return null;
}

// The current text of a location, or null when it is missing or not text.
function orima_site_text_read($location, $type, $id) {
    switch ($location['kind']) {
        case 'content':
            $post = get_post($id);
            return $post && $post->post_type === $type ? (string)$post->post_content : null;
        case 'widget':
            $all = get_option('widget_' . $location['base']);
            $value = is_array($all) ? ($all[$location['n']][$location['key']] ?? null) : null;
            return is_string($value) ? $value : null;
        case 'theme_mod':
            $value = get_theme_mod($location['name'], null);
            return is_string($value) ? $value : null;
        case 'option':
            return (string)get_option($location['name']);
    }
    return null;
}

function orima_site_text_store($location, $type, $id, $text) {
    switch ($location['kind']) {
        case 'content':
            $saved = wp_update_post(wp_slash(['ID' => $id, 'post_content' => $text]), true);
            if (is_wp_error($saved) || !$saved) throw new RuntimeException();
            return;
        case 'widget':
            $name = 'widget_' . $location['base'];
            $all = get_option($name);
            $all[$location['n']][$location['key']] = $text;
            update_option($name, $all);
            return;
        case 'theme_mod':
            set_theme_mod($location['name'], $text);
            return;
        case 'option':
            update_option($location['name'], $text);
            return;
    }
    throw new RuntimeException();
}

// Where a text appears across the site: entry content of every post type, widgets, Customizer
// settings and the site title. Entries managed by a page builder, and other post meta, are
// listed as places to look but can't be edited as text here.
function orima_site_find_response($request) {
    global $wpdb;
    $text = trim((string)$request->get_param('text'));
    if (mb_strlen($text) < 3 || mb_strlen($text) > 200) return new WP_Error('orima_invalid_text', 'Search for 3 to 200 characters.', ['status' => 400]);
    $found = [];
    $excerpt = function ($haystack) use ($text) {
        $at = mb_stripos($haystack, $text);
        if ($at === false) return null;
        $start = max(0, $at - 120);
        return mb_substr($haystack, $start, mb_strlen($text) + 240);
    };
    $types = array_keys(orima_site_post_types());
    $like = '%' . $wpdb->esc_like($text) . '%';
    $in = implode(',', array_fill(0, count($types), '%s'));
    $statuses = implode(',', array_fill(0, count(ORIMA_SITE_STATUSES), '%s'));
    $rows = $types ? $wpdb->get_results($wpdb->prepare("SELECT ID, post_type, post_title, post_status, post_content FROM {$wpdb->posts}
        WHERE post_type IN ($in) AND post_status IN ($statuses) AND post_content LIKE %s ORDER BY post_modified_gmt DESC LIMIT 40",
        array_merge($types, ORIMA_SITE_STATUSES, [$like])), ARRAY_A) : [];
    foreach ($rows ?: [] as $row) {
        $builder = orima_connector_builder_detect(orima_connector_post_metadata((int)$row['ID']));
        $found[] = ['field' => $builder ? null : 'text:content', 'type' => $row['post_type'], 'id' => (int)$row['ID'],
            'label' => $row['post_title'] !== '' ? $row['post_title'] : $row['post_type'] . ' ' . $row['ID'], 'status' => $row['post_status'],
            'builder' => $builder, 'excerpt' => $excerpt($row['post_content'])];
    }
    $meta = $wpdb->get_results($wpdb->prepare("SELECT m.post_id, m.meta_key, p.post_type, p.post_title, p.post_status FROM {$wpdb->postmeta} m
        JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_value LIKE %s AND p.post_type <> 'revision' LIMIT 20", $like), ARRAY_A);
    foreach ($meta ?: [] as $row) {
        $found[] = ['field' => null, 'type' => $row['post_type'], 'id' => (int)$row['post_id'], 'label' => $row['post_title'],
            'status' => $row['post_status'], 'meta_key' => $row['meta_key'], 'excerpt' => null];
    }
    $widgets = $wpdb->get_col("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'widget\\_%'");
    foreach ($widgets ?: [] as $name) {
        $all = get_option($name);
        if (!is_array($all)) continue;
        foreach ($all as $n => $instance) {
            if (!is_int($n) || !is_array($instance)) continue;
            foreach ($instance as $key => $value) {
                if (!is_string($value) || !is_string($key) || ($snippet = $excerpt($value)) === null) continue;
                $field = 'text:widget:' . substr($name, 7) . '-' . $n . ':' . $key;
                $found[] = ['field' => orima_site_parse_text_field($field) ? $field : null, 'type' => 'site', 'id' => 1,
                    'label' => 'Widget ' . substr($name, 7) . '-' . $n, 'excerpt' => $snippet];
            }
        }
    }
    foreach ((array)get_theme_mods() as $name => $value) {
        if (!is_string($value) || !is_string($name) || ($snippet = $excerpt($value)) === null) continue;
        $field = 'text:theme_mod:' . $name;
        $found[] = ['field' => orima_site_parse_text_field($field) ? $field : null, 'type' => 'site', 'id' => 1,
            'label' => 'Customizer setting ' . $name, 'excerpt' => $snippet];
    }
    foreach (['blogname' => 'Site title', 'blogdescription' => 'Tagline'] as $name => $label) {
        $snippet = $excerpt((string)get_option($name));
        if ($snippet !== null) $found[] = ['field' => 'text:option:' . $name, 'type' => 'site', 'id' => 1, 'label' => $label, 'excerpt' => $snippet];
    }
    return orima_site_response(['text' => $text, 'locations' => array_slice($found, 0, 80)]);
}

// The current value of a status, text or code field, as the operation compares it.
function orima_site_field_value($type, $id, $field) {
    if ($field === 'status') {
        $post = get_post($id);
        return $post && $post->post_type === $type ? $post->post_status : null;
    }
    if ($location = orima_site_parse_text_field($field)) {
        if (($location['kind'] === 'content') === ($type === 'site')) return null;
        if ($type === 'site' && $id !== 1) return null;
        return orima_site_text_read($location, $type, $id);
    }
    if ($code = orima_site_code_field($field)) {
        if ($type !== 'site' || $id !== 1) return null;
        return orima_site_code_value($code);
    }
    return null;
}

function orima_site_field_response($request) {
    $id = (int)$request->get_param('id');
    $value = orima_site_field_value((string)$request->get_param('type'), $id, (string)$request->get_param('field'));
    if ($value === null) return new WP_Error('orima_missing_field', 'This field was not found on the site.', ['status' => 404]);
    return orima_site_response(['value' => $value]);
}

// ---- Code ----------------------------------------------------------------------------------

const ORIMA_SITE_CODE_TYPES = ['php', 'js', 'mjs', 'css', 'scss', 'json', 'html', 'htm', 'twig', 'txt', 'md', 'xml', 'svg', 'pot', 'po', 'ini', 'yml', 'yaml'];

// The API names are virtual. Themes can live in several registered directories,
// including separate roots for the active child theme and its parent.
function orima_site_theme_directories() {
    $dirs = [];
    foreach (wp_get_themes() as $slug => $theme) $dirs[$slug] = $theme->get_stylesheet_directory();
    $dirs[get_template()] = get_template_directory();
    $dirs[get_stylesheet()] = get_stylesheet_directory();
    return $dirs;
}

// Resolve a virtual path under its own configured root. Never follow a child
// symlink out of that root, or let a different root's prefix pass the check.
function orima_site_code_path($path) {
    if (!is_string($path) || strlen($path) > 400 || preg_match('/[\x00-\x1f:\\\\]|(^|\/)\.|\/\//', $path)) return null;
    $path = trim($path, '/');
    $roots = ['plugins' => WP_PLUGIN_DIR, 'mu-plugins' => WPMU_PLUGIN_DIR];
    if (strpos($path, 'themes/') === 0) {
        foreach (orima_site_theme_directories() as $slug => $dir) $roots['themes/' . $slug] = $dir;
    }
    foreach ($roots as $prefix => $dir) {
        if ($path !== $prefix && strpos($path, "$prefix/") !== 0) continue;
        if (!is_string($dir) || $dir === '' || !is_dir($dir)) return null;
        $base = realpath($dir);
        if (!$base) return null;
        $base = wp_normalize_path($base);
        $full = realpath($base . substr($path, strlen($prefix)));
        if (!$full || !is_readable($full)) return null;
        $full = wp_normalize_path($full);
        return $full === $base || strpos($full, "$base/") === 0 ? $full : null;
    }
    return null;
}

function orima_site_code_readable($file) {
    $name = strtolower(basename($file));
    if ($name[0] === '.' || preg_match('/(^|[-_.])(env|secret|secrets|credentials?|keys?|password|passwords)([-_.]|$)/', $name)) return false;
    return in_array(pathinfo($name, PATHINFO_EXTENSION), ORIMA_SITE_CODE_TYPES, true);
}

function orima_site_code_response($request) {
    $path = $request->get_param('path');
    $path = is_string($path) ? trim($path, '/') : '';
    if ($path === 'themes') {
        $entries = [];
        foreach (orima_site_theme_directories() as $slug => $dir) {
            if (is_dir($dir)) $entries[] = ['name' => (string)$slug, 'kind' => 'folder'];
        }
        return orima_site_response(['path' => $path, 'kind' => 'folder', 'entries' => $entries]);
    }
    $full = orima_site_code_path($path);
    if ($full === null) return new WP_Error('orima_invalid_path', 'Choose a path under themes, plugins or mu-plugins.', ['status' => 400]);
    if (is_dir($full)) {
        $entries = [];
        foreach (scandir($full) ?: [] as $name) {
            if ($name === '.' || $name === '..' || $name[0] === '.') continue;
            $child = "$full/$name";
            if (is_link($child)) continue;
            if (is_dir($child)) $entries[] = ['name' => $name, 'kind' => 'folder'];
            elseif (orima_site_code_readable($child)) $entries[] = ['name' => $name, 'kind' => 'file', 'size' => (int)filesize($child)];
            if (count($entries) >= 300) break;
        }
        return orima_site_response(['path' => $path, 'kind' => 'folder', 'entries' => $entries]);
    }
    if (!is_file($full) || !orima_site_code_readable($full)) return new WP_Error('orima_unreadable', 'Orima only reads code and text files.', ['status' => 403]);
    $size = (int)filesize($full);
    $content = (string)file_get_contents($full, false, null, 0, 262144);
    return orima_site_response(['path' => $path, 'kind' => 'file', 'size' => $size, 'truncated' => $size > 262144, 'content' => $content]);
}

// The code that runs on this site: the theme (and its parent), active plugins and mu-plugins.
function orima_site_code_roots() {
    $roots = ['themes/' . get_stylesheet(), 'themes/' . get_template()];
    foreach ((array)get_option('active_plugins', []) as $file) {
        $dir = dirname($file);
        $roots[] = 'plugins/' . ($dir === '.' ? $file : $dir);
    }
    if (is_dir(WPMU_PLUGIN_DIR)) $roots[] = 'mu-plugins';
    return array_values(array_unique($roots));
}

function orima_site_code_search_response($request) {
    $query = (string)$request->get_param('query');
    if (strlen($query) < 3 || strlen($query) > 200) return new WP_Error('orima_invalid_query', 'Search for 3 to 200 characters.', ['status' => 400]);
    $within = $request->get_param('path') ?? '';
    if (!is_string($within)) return new WP_Error('orima_invalid_path', 'Choose a code path.', ['status' => 400]);
    $within = trim($within, '/');
    if ($within === 'themes') {
        $roots = [];
        foreach (orima_site_theme_directories() as $slug => $dir) $roots[] = 'themes/' . $slug;
    } else {
        $roots = $within === '' ? orima_site_code_roots() : [$within];
    }
    $matches = []; $files = 0; $bytes = 0; $complete = true;
    foreach ($roots as $prefix) {
        $root = orima_site_code_path($prefix);
        if ($root === null) {
            if ($within !== '' && $within !== 'themes') return new WP_Error('orima_invalid_path', 'Choose a path under themes, plugins or mu-plugins.', ['status' => 400]);
            $complete = false;
            continue;
        }
        $list = is_file($root) ? [new SplFileInfo($root)] : new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            function ($file) {
                return !$file->isLink() && $file->getFilename()[0] !== '.' && !in_array($file->getFilename(), ['node_modules', 'vendor'], true);
            }), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
        foreach ($list as $file) {
            $path = str_replace('\\', '/', $file->getPathname());
            if (!$file->isFile() || !orima_site_code_readable($path) || $file->getSize() > 524288 || preg_match('/\.min\.(js|css)$/', $path)) continue;
            if (++$files > 4000 || ($bytes += $file->getSize()) > 41943040) { $complete = false; break 2; }
            $lines = @file($path);
            foreach ($lines ?: [] as $number => $line) {
                if (stripos($line, $query) === false) continue;
                $matches[] = ['path' => $prefix . substr($path, strlen($root)), 'line' => $number + 1, 'text' => mb_substr(trim($line), 0, 240)];
                if (count($matches) >= 60) { $complete = false; break 3; }
            }
        }
    }
    return orima_site_response(['query' => $query, 'matches' => $matches, 'complete' => $complete]);
}

function orima_site_error_log() {
    $candidates = [];
    if (defined('WP_DEBUG_LOG') && is_string(WP_DEBUG_LOG) && WP_DEBUG_LOG !== '') $candidates[] = WP_DEBUG_LOG;
    // WordPress configures PHP's error_log for both default and custom debug logs.
    $ini = ini_get('error_log');
    if (is_string($ini) && $ini !== '' && $ini !== 'syslog') $candidates[] = $ini;
    foreach ($candidates as $file) if (is_file($file) && is_readable($file)) return $file;
    return null;
}

// The end of the PHP error log, with e-mail and IP addresses removed.
function orima_site_errors_response() {
    $file = orima_site_error_log();
    if ($file === null) return orima_site_response(['available' => false, 'lines' => [],
        'note' => 'No PHP error log is written. Logging can be switched on with WP_DEBUG_LOG in wp-config.php.']);
    $size = (int)filesize($file);
    $tail = (string)file_get_contents($file, false, null, max(0, $size - 65536));
    $lines = array_slice(array_values(array_filter(explode("\n", $tail), 'strlen')), -80);
    $lines = array_map(function ($line) {
        $line = preg_replace('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', '[email]', $line);
        $line = preg_replace('/\b\d{1,3}(\.\d{1,3}){3}\b/', '[ip]', $line);
        return mb_substr($line, 0, 500);
    }, $lines);
    return orima_site_response(['available' => true, 'modified' => gmdate('c', (int)filemtime($file)), 'lines' => $lines]);
}

// ---- Cache ---------------------------------------------------------------------------------

function orima_site_purge_caches() {
    $done = [];
    $try = function ($id, $callback) use (&$done) { try { $callback(); $done[] = $id; } catch (Throwable $error) { /* Best effort. */ } };
    if (defined('LSCWP_V')) $try('litespeed', function () { do_action('litespeed_purge_all'); });
    if (function_exists('rocket_clean_domain')) $try('wp-rocket', 'rocket_clean_domain');
    if (function_exists('w3tc_flush_all')) $try('w3tc', 'w3tc_flush_all');
    if (function_exists('wp_cache_clear_cache')) $try('wp-super-cache', 'wp_cache_clear_cache');
    if (class_exists('WpFastestCache')) $try('wp-fastest-cache', function () { do_action('wpfc_clear_all_cache', true); });
    if (function_exists('sg_cachepress_purge_cache')) $try('sg-optimizer', 'sg_cachepress_purge_cache');
    if (class_exists('Cache_Enabler')) $try('cache-enabler', function () { do_action('cache_enabler_clear_complete_cache'); });
    if (class_exists('Breeze_PurgeCache')) $try('breeze', function () { do_action('breeze_clear_all_cache'); });
    if (class_exists('autoptimizeCache')) $try('autoptimize', function () { autoptimizeCache::clearall(); });
    if (class_exists('\\Elementor\\Plugin') && !empty(\Elementor\Plugin::$instance->files_manager)) $try('elementor-css', function () { \Elementor\Plugin::$instance->files_manager->clear_cache(); });
    $try('object-cache', 'wp_cache_flush');
    return $done;
}

function orima_site_cache_purge_response() {
    return orima_site_response(['purged' => orima_site_purge_caches()]);
}

// ---- Operations ----------------------------------------------------------------------------

function orima_site_lookup_operation($request) {
    return orima_connector_lookup_operation($request);
}

function orima_site_submit_operation($request) {
    global $wpdb;
    $key = $request->get_param('operation_key');
    $installation = orima_connector_operation_installation();
    if (!$installation || $request->get_param('installation') !== $installation) {
        return new WP_Error('orima_installation_mismatch', 'The original recoverable WordPress installation is unavailable.', ['status' => 409]);
    }
    if (!is_string($key) || !preg_match('/^[a-f0-9]{32}$/D', $key)) return new WP_Error('orima_invalid_operation', 'Choose a valid operation key.', ['status' => 400]);
    $payload = [];
    foreach (['type', 'id', 'field', 'expected', 'value'] as $param) $payload[$param] = $request->get_param($param);
    ['type' => $type, 'id' => $id, 'field' => $field, 'expected' => $expected, 'value' => $value] = $payload;
    $code = orima_site_code_field($field);
    $text = orima_site_parse_text_field($field);
    $valid = is_int($id) && $id > 0 && is_string($type) && preg_match('/^[a-z0-9_-]{1,20}$/D', $type) && is_string($expected) && is_string($value) &&
        ($field === 'status' ? $type !== 'site' && in_array($value, ORIMA_SITE_STATUSES, true) :
        ($text ? ($text['kind'] === 'content') !== ($type === 'site') && $expected !== '' && strlen($expected) <= 5000 && strlen($value) <= 5000 :
        ($code && $type === 'site' && $id === 1)));
    if (!$valid) return new WP_Error('orima_invalid_write', 'Choose a valid item, field and values.', ['status' => 400]);
    if ($type !== 'site' && !current_user_can('edit_post', $id)) return new WP_Error('orima_forbidden', 'You cannot edit this item.', ['status' => 403]);
    if ($code && ($refusal = orima_site_code_write_refusal($request, $installation, $key, $field, $expected, $value))) return $refusal;
    $operation = ['installation' => $installation, 'key' => $key, 'hash' => hash('sha256', serialize($payload))];
    $reconnect = $wpdb->reconnect_retries;
    $wpdb->reconnect_retries = 0;
    try {
        if ($wpdb->query('START TRANSACTION') === false || $wpdb->query('SAVEPOINT orima_operation') === false) throw new RuntimeException();
        $replay = orima_connector_reserve_operation($operation, $id);
        if ($replay !== null) { $wpdb->query('ROLLBACK'); return $replay; }
        $current = orima_site_field_value($type, $id, $field);
        if ($current === null) return orima_connector_commit_operation($operation, $id, ['scope' => 'site', 'outcome' => 'missing']);
        if ($text) $receipt = orima_site_apply_text($text, $type, $id, $current, $expected, $value);
        elseif ($code) $receipt = orima_site_apply_code($code, $current, $expected, $value);
        else $receipt = orima_site_apply_status($type, $id, $current, $expected, $value);
        if ($receipt['outcome'] === 'saved') $receipt['caches'] = orima_site_purge_caches();
        $post = $type === 'site' ? null : get_post($id);
        $receipt += ['scope' => 'site', 'title' => $post ? (string)$post->post_title : (string)get_bloginfo('name'),
            'link' => $post ? (string)get_permalink($post->ID) : home_url('/'), 'post_status' => $post ? $post->post_status : '', 'completed_at' => time()];
        return orima_connector_commit_operation($operation, $id, $receipt);
    } catch (Throwable $error) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('orima_write_failed', 'WordPress could not safely make this change.', ['status' => 503]);
    } finally {
        $wpdb->reconnect_retries = $reconnect;
    }
}

function orima_site_apply_status($type, $id, $current, $expected, $value) {
    if ($current !== $expected) return ['outcome' => 'conflict'];
    if ($current === $value) return ['outcome' => 'unchanged', 'value' => $current];
    $post_type = get_post_type_object($type);
    if ($value === 'publish' && (!$post_type || !current_user_can($post_type->cap->publish_posts))) return ['outcome' => 'forbidden'];
    if ($value === 'publish') wp_publish_post($id);
    else {
        $saved = wp_update_post(['ID' => $id, 'post_status' => $value], true);
        if (is_wp_error($saved) || !$saved) throw new RuntimeException();
    }
    clean_post_cache($id);
    $saved = get_post_status($id);
    return ['outcome' => $saved === $value ? 'saved' : 'changed_on_save', 'value' => (string)$saved];
}

// Replaces one exact snippet, which must appear exactly once in the location.
function orima_site_apply_text($location, $type, $id, $current, $expected, $value) {
    if ($location['kind'] === 'content' && orima_connector_builder_detect(orima_connector_post_metadata($id, true)) !== null) return ['outcome' => 'builder_managed'];
    $count = substr_count($current, $expected);
    if ($count === 0) return ['outcome' => 'conflict'];
    if ($count > 1) return ['outcome' => 'ambiguous'];
    $html = $location['kind'] === 'content' || preg_match('/<[a-z!\/]/i', $current);
    $clean = $html ? wp_kses_post($value) : sanitize_textarea_field($value);
    if ($location['kind'] === 'option') $clean = sanitize_text_field($value);
    $next = str_replace($expected, $clean, $current);
    orima_site_text_store($location, $type, $id, $next);
    if ($location['kind'] === 'content') clean_post_cache($id);
    $saved = orima_site_text_read($location, $type, $id);
    if ($saved === null || ($clean !== '' && strpos($saved, $clean) === false)) throw new RuntimeException();
    return ['outcome' => 'saved', 'value' => $clean];
}
