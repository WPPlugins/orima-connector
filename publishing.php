<?php
if (!defined('ABSPATH')) exit;

function orima_connector_publication_storage() {
    global $wpdb;
    return orima_connector_transactional_tables([
        $wpdb->terms, $wpdb->term_taxonomy, $wpdb->term_relationships, $wpdb->options,
    ]);
}

function orima_connector_post_metadata($id, $lock = false) {
    global $wpdb;
    $rows = $lock
        ? $wpdb->get_results($wpdb->prepare("SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d ORDER BY meta_id FOR UPDATE", $id), ARRAY_A)
        : $wpdb->get_results($wpdb->prepare("SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d ORDER BY meta_id", $id), ARRAY_A);
    if ($wpdb->last_error) throw new RuntimeException('Could not read post metadata.');
    return $rows;
}

function orima_connector_post_snapshot($id, $lock = false) {
    global $wpdb;
    $post = $lock
        ? $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID = %d FOR UPDATE", $id), ARRAY_A)
        : $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID = %d", $id), ARRAY_A);
    if ($wpdb->last_error) throw new RuntimeException('Could not read post.');
    if (!$post) return null;
    $meta = orima_connector_post_metadata($id, $lock);
    $terms = $lock
        ? $wpdb->get_results($wpdb->prepare("SELECT term_taxonomy_id, term_order FROM {$wpdb->term_relationships} WHERE object_id = %d ORDER BY term_taxonomy_id FOR UPDATE", $id), ARRAY_A)
        : $wpdb->get_results($wpdb->prepare("SELECT term_taxonomy_id, term_order FROM {$wpdb->term_relationships} WHERE object_id = %d ORDER BY term_taxonomy_id", $id), ARRAY_A);
    if ($wpdb->last_error) throw new RuntimeException('Could not read post terms.');
    $reviewMeta = array_values(array_filter($meta, function ($row) {
        // Viewing a post can generate Elementor render caches and WordPress edit locks.
        return !in_array($row['meta_key'], ['_edit_last', '_edit_lock', '_elementor_css', '_elementor_element_cache',
            '_elementor_page_assets', '_elementor_controls_usage', '_elementor_oembed_cache',
            '_elementor_global_class_usage_indexed', '_elementor_global_class_usage_indexed_preview',
            '_elementor_used_global_class', '_elementor_used_global_class_preview'], true);
    }));
    return [
        'post' => $post,
        'builder' => orima_connector_builder_managed($meta),
        'revision' => hash('sha256', serialize([$post, $reviewMeta, $terms])),
    ];
}

function orima_connector_preview_url($id, $revision, $view = null) {
    $args = ['p' => $id, 'preview' => 'true', 'orima_revision' => $revision];
    if ($view !== null) $args['orima_view'] = $view;
    return add_query_arg($args, home_url('/'));
}

add_action('rest_api_init', function () {
    $authenticated = function () { return get_current_user_id() > 0; };
    register_rest_route('orima/v3', '/publications', [
        'methods' => 'POST', 'permission_callback' => $authenticated,
        'callback' => 'orima_connector_publication_operation',
    ]);
    register_rest_route('orima/v3', '/publications/(?P<operation_key>[a-f0-9]{32})', [
        'methods' => 'GET', 'permission_callback' => $authenticated,
        'callback' => 'orima_connector_publication_lookup',
    ]);
    register_rest_route('orima/v3', '/post/(?P<id>[1-9][0-9]*)', [
        'methods' => 'GET',
        'permission_callback' => function ($request) { return current_user_can('edit_post', (int)$request['id']); },
        'callback' => 'orima_connector_publication_snapshot',
    ]);
    register_rest_field(['post', 'page'], 'orima_content_owner', [
        'get_callback' => function ($post) {
            return orima_connector_builder_detect(orima_connector_post_metadata((int)$post['id'])) ?? 'wordpress';
        },
        'schema' => ['type' => 'string', 'context' => ['edit']],
    ]);
});

function orima_connector_publication_snapshot($request) {
    $id = (int)$request['id'];
    $snapshot = orima_connector_post_snapshot($id);
    if (!$snapshot || $snapshot['post']['post_type'] !== 'post') {
        return new WP_Error('orima_missing_post', 'This WordPress post was not found.', ['status' => 404]);
    }
    $post = $snapshot['post'];
    $status = $post['post_status'];
    $revision = $snapshot['revision'];
    $preview = $status === 'draft' && !$snapshot['builder'] && $post['post_password'] === '';
    return new WP_REST_Response([
        'id' => $id, 'revision' => $revision, 'status' => $status, 'builder' => $snapshot['builder'],
        'protected' => $post['post_password'] !== '', 'can_publish' => current_user_can(get_post_type_object('post')->cap->publish_posts),
        'title' => $post['post_title'], 'excerpt' => $post['post_excerpt'], 'content' => $post['post_content'],
        'desktop' => $preview ? orima_connector_preview_url($id, $revision, 'desktop') : null,
        'mobile' => $preview ? orima_connector_preview_url($id, $revision, 'mobile') : null,
    ], 200, ['Cache-Control' => 'private, no-store']);
}

add_action('template_redirect', function () {
    if (!isset($_GET['orima_revision'])) return;
    nocache_headers();
    header('Cache-Control: private, no-store, max-age=0');
    header('X-Robots-Tag: noindex, nofollow');
    header('Referrer-Policy: no-referrer');
    header('X-Frame-Options: SAMEORIGIN');
    // Read-only preview links, checked against a strict pattern and the user's edit_post capability below.
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $revision = sanitize_text_field(wp_unslash($_GET['orima_revision']));
    $id = (int)get_query_var('p');
    $view = isset($_GET['orima_view']) ? sanitize_text_field(wp_unslash($_GET['orima_view'])) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    if (!$id || !is_string($revision) || !preg_match('/^[a-f0-9]{64}$/D', $revision)
        || ($view !== null && !in_array($view, ['desktop', 'mobile'], true))) {
        wp_die('Choose a valid Orima preview.', 'Preview unavailable', ['response' => 400]);
    }
    if (!is_user_logged_in()) {
        wp_safe_redirect(wp_login_url(orima_connector_preview_url($id, $revision, $view)));
        exit;
    }
    if (!current_user_can('edit_post', $id)) wp_die('You need permission to edit this draft.', 'Preview unavailable', ['response' => 403]);
    $snapshot = orima_connector_post_snapshot($id);
    if (!$snapshot || $snapshot['post']['post_type'] !== 'post' || $snapshot['post']['post_status'] !== 'draft'
        || $snapshot['builder'] || $snapshot['post']['post_password'] !== '' || !hash_equals($snapshot['revision'], $revision)) {
        wp_die('The WordPress draft changed. Refresh the preview in Orima.', 'Preview expired', ['response' => 409]);
    }
    if (!is_singular('post') || get_queried_object_id() !== $id) {
        wp_die('WordPress could not render this draft.', 'Preview unavailable', ['response' => 404]);
    }
    if ($view === null) {
        remove_action('template_redirect', 'redirect_canonical');
        return; // Let the active theme and Elementor render the native post preview.
    }
    $width = $view === 'desktop' ? 1280 : 390;
    $height = $view === 'desktop' ? 850 : 844;
    $label = ucfirst($view) . ' preview';
    header('Content-Type: text/html; charset=UTF-8');
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; frame-src 'self'; frame-ancestors 'none'");
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<title>' . esc_html($label) . '</title>';
    echo '<style>body{margin:16px;font:16px system-ui,sans-serif;background:#f2f3f5;color:#1d2327}h1{font-size:18px}iframe{display:block;border:1px solid #a8adb3;background:white}</style>';
    echo '<h1>' . esc_html($label) . ' (' . (int)$width . ' × ' . (int)$height . ')</h1>';
    echo '<iframe title="WordPress draft" src="' . esc_url(orima_connector_preview_url($id, $revision)) . '" width="' . (int)$width . '" height="' . (int)$height . '"></iframe></html>';
    exit;
}, 0);

function orima_connector_publication_receipt($json) {
    $receipt = json_decode($json, true);
    if (!is_array($receipt) || isset($receipt['posts']) || isset($receipt['session']) || !in_array($receipt['action'] ?? null, ['draft', 'publish', 'return'], true)) {
        return new WP_Error('orima_receipt_missing', 'WordPress has no receipt for this publication operation.', ['status' => 404]);
    }
    if (!current_user_can('edit_post', $receipt['id']) && (int)$receipt['actor'] !== get_current_user_id()) {
        return new WP_Error('orima_forbidden', 'You cannot check this post operation.', ['status' => 403]);
    }
    return orima_connector_operation_response($json);
}

function orima_connector_publication_lookup($request) {
    global $wpdb;
    $installation = orima_connector_operation_installation();
    if (!$installation || $request->get_param('installation') !== $installation) {
        return new WP_Error('orima_installation_mismatch', 'The original recoverable WordPress installation is unavailable.', ['status' => 409]);
    }
    $table = orima_connector_operation_table();
    $json = $wpdb->get_var($wpdb->prepare("SELECT receipt FROM `$table` WHERE operation_key = %s", $request['operation_key']));
    if ($wpdb->last_error) return new WP_Error('orima_receipt_unavailable', 'WordPress could not read its operation receipt.', ['status' => 503]);
    return orima_connector_publication_receipt($json ?? '');
}

function orima_connector_publication_operation($request) {
    global $wpdb;
    $installation = orima_connector_operation_installation();
    if (!$installation || $request['installation'] !== $installation || !orima_connector_publication_storage()) {
        return new WP_Error('orima_unsafe_storage', 'The original installation and InnoDB publishing tables are required.', ['status' => 409]);
    }
    $key = $request['operation_key'];
    $action = $request['action'];
    $id = $request['id'];
    $revision = $request['revision'];
    $data = $request['document'];
    $creating = $action === 'draft';
    if (!is_string($key) || !preg_match('/^[a-f0-9]{32}$/D', $key) || !is_int($id)
        || !in_array($action, ['draft', 'publish', 'return'], true)
        || ($creating ? ($id !== 0 || $revision !== '') : ($id < 1 || !is_string($revision) || !preg_match('/^[a-f0-9]{64}$/D', $revision)))) {
        return new WP_Error('orima_invalid_operation', 'Choose a valid post operation.', ['status' => 400]);
    }
    if ($creating) {
        if (!is_array($data) || count($data) !== 3) return new WP_Error('orima_invalid_document', 'Choose a structured draft.', ['status' => 400]);
        foreach (['title' => 180, 'excerpt' => 1200, 'content' => 20000] as $field => $limit) {
            if (!is_string($data[$field] ?? null) || trim($data[$field]) === '' || strlen($data[$field]) > $limit) {
                return new WP_Error('orima_invalid_document', 'Choose a structured draft within the field limits.', ['status' => 400]);
            }
        }
        if (wp_kses($data['content'], ['p' => [], 'a' => ['href' => true]], ['https']) !== $data['content']
            || strpbrk($data['title'] . $data['excerpt'], '<>[') !== false || strpos($data['content'], '[') !== false) {
            return new WP_Error('orima_invalid_document', 'Use plain text and the supported paragraph and link markup.', ['status' => 400]);
        }
    } elseif ($data !== null) {
        return new WP_Error('orima_invalid_document', 'A status change accepts only the approved WordPress revision.', ['status' => 400]);
    }
    $hash = hash('sha256', serialize([$action, $id, $revision, $data]));
    $operation = compact('installation', 'key', 'hash');
    $receipt = ['action' => $action, 'actor' => get_current_user_id(), 'expected_revision' => $revision, 'completed_at' => time()];
    $reconnect = $wpdb->reconnect_retries;
    $wpdb->reconnect_retries = 0;
    try {
        if ($wpdb->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') === false
            || $wpdb->query('START TRANSACTION') === false
            || $wpdb->query('SAVEPOINT orima_operation') === false) throw new RuntimeException();
        $replay = orima_connector_reserve_operation($operation, $id);
        if ($replay !== null) {
            $wpdb->query('ROLLBACK');
            return is_wp_error($replay) ? $replay : orima_connector_publication_receipt(wp_json_encode($replay->get_data()));
        }
        $before = null;
        $url = '';
        $post_caps = get_post_type_object('post')->cap;
        if ($creating) {
            if (!current_user_can($post_caps->create_posts)) return orima_connector_commit_operation($operation, 0, $receipt + ['outcome' => 'forbidden']);
        } else {
            $before = orima_connector_post_snapshot($id, true);
            if (!$before || $before['post']['post_type'] !== 'post') {
                return orima_connector_commit_operation($operation, $id, $receipt + ['outcome' => 'missing']);
            }
            clean_post_cache($id);
            if (!current_user_can('edit_post', $id) || !current_user_can($post_caps->publish_posts)) {
                return orima_connector_commit_operation($operation, $id, $receipt + ['outcome' => 'forbidden']);
            }
            if ($before['builder']) return orima_connector_commit_operation($operation, $id, $receipt + ['outcome' => 'builder_managed']);
            $expectedStatus = $action === 'publish' ? 'draft' : 'publish';
            if ($before['post']['post_status'] !== $expectedStatus || $before['post']['post_password'] !== ''
                || !hash_equals($before['revision'], $revision)) {
                return orima_connector_commit_operation($operation, $id, $receipt + ['outcome' => 'conflict']);
            }
            if ($action === 'return') $url = (string)get_permalink($id);
        }
        $status = $action === 'publish' ? 'publish' : 'draft';
        // Keep the reserved key if a save hook changes the approved text or status.
        if ($wpdb->query('SAVEPOINT orima_publication_write') === false) throw new RuntimeException();
        if ($creating) {
            $saved = wp_insert_post(wp_slash([
                'post_type' => 'post', 'post_status' => 'draft', 'post_author' => get_current_user_id(),
                'post_title' => $data['title'], 'post_excerpt' => $data['excerpt'], 'post_content' => $data['content'],
                'comment_status' => 'closed', 'ping_status' => 'closed',
            ]), true);
        } else {
            $saved = wp_update_post(['ID' => $id, 'post_status' => $status], true);
        }
        if (is_wp_error($saved) || !$saved || $wpdb->last_error) throw new RuntimeException();
        $snapshot = orima_connector_post_snapshot($saved, true);
        if (!$snapshot) throw new RuntimeException();
        $post = $snapshot['post'];
        $changed = $snapshot['builder'] || $post['post_type'] !== 'post' || $post['post_status'] !== $status || $post['post_password'] !== '';
        foreach (['post_title', 'post_excerpt', 'post_content'] as $field) {
            if ($before !== null && $before['post'][$field] !== $post[$field]) $changed = true;
        }
        if ($changed) {
            if ($wpdb->query('ROLLBACK TO SAVEPOINT orima_publication_write') === false) throw new RuntimeException();
            clean_post_cache($saved);
            return orima_connector_commit_operation($operation, $id, $receipt + ['outcome' => 'changed_on_save']);
        }
        if ($action === 'publish') $url = (string)get_permalink($saved);
        $result = orima_connector_commit_operation($operation, $saved, $receipt + [
            'outcome' => 'saved', 'revision' => $snapshot['revision'], 'status' => $status, 'url' => $url,
        ]);
        clean_post_cache($saved);
        return $result;
    } catch (Throwable $error) {
        $wpdb->query('ROLLBACK');
        if (!empty($saved) && !is_wp_error($saved)) clean_post_cache($saved);
        return new WP_Error('orima_write_failed', 'WordPress could not confirm a safe post operation.', ['status' => 503]);
    } finally {
        $wpdb->reconnect_retries = $reconnect;
    }
}
