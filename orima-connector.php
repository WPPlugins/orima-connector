<?php
/**
 * Plugin Name: Orima Connector
 * Description: Connects your site to Orima, an AI website manager: permission-checked SEO, content, publishing and security routes, used with an application password and your approval.
 * Version: 1.18.1
 * Requires at least: 5.6
 * Requires PHP: 7.4
 * Author: Orima
 * Author URI: https://orima.tech/
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: orima-connector
 */
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/builders.php';
require_once __DIR__ . '/operations.php';
require_once __DIR__ . '/publishing.php';
require_once __DIR__ . '/staging.php';
require_once __DIR__ . '/experiments.php';
require_once __DIR__ . '/variants.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/site-verification.php';
require_once __DIR__ . '/cookie-banner.php';
if (is_file(__DIR__ . '/code-fixes.php')) require_once __DIR__ . '/code-fixes.php';
require_once __DIR__ . '/site-operator.php';

function orima_connector_seo_plugin() {
    if (defined('WPSEO_VERSION')) return 'yoast';
    if (defined('RANK_MATH_VERSION')) return 'rank-math';
    return 'orima';
}

function orima_connector_seo_key($field) {
    $keys = [
        'yoast' => ['title' => '_yoast_wpseo_title', 'description' => '_yoast_wpseo_metadesc'],
        'rank-math' => ['title' => 'rank_math_title', 'description' => 'rank_math_description'],
        'orima' => ['title' => '_orima_seo_title', 'description' => '_orima_seo_description'],
    ];
    return $keys[orima_connector_seo_plugin()][$field];
}

add_action('rest_api_init', function () {
    register_rest_route('orima/v1', '/security', [
        'methods' => 'GET',
        'permission_callback' => function () {
            return current_user_can(is_multisite() ? 'manage_network_options' : 'manage_options');
        },
        'callback' => 'orima_connector_security',
    ]);
    register_rest_route('orima/v1', '/status', [
        'methods' => 'GET',
        'permission_callback' => function () { return current_user_can('edit_posts') || current_user_can('edit_pages'); },
        'callback' => function () {
            $installation = orima_connector_operation_installation();
            $publishing = $installation && orima_connector_publication_storage();
            $post_caps = get_post_type_object('post')->cap;
            return [
                'version' => '1.18.1',
                'seo_plugin' => orima_connector_seo_plugin(),
                'features' => array_merge($installation ? ['conditional_write', 'recoverable_write_v1', 'scheduled_seo_guard_v1', 'builder_slots_v1', 'block_slots_v1', 'bricks_slots_v1', 'builder_inventory_v1', 'variants_v1', 'site_verification_v1', 'image_slots_v1', 'divi_slots_v1', 'bing_verification_v1', 'staging_v1', 'elementor_staging_v1', 'site_operator_v1'] : ['conditional_write', 'builder_inventory_v1', 'variants_v1', 'site_verification_v1', 'bing_verification_v1'],
                    $publishing ? ['draft_create_v1', 'post_publish_v1'] : [], ['cookie_banner_v1'],
                    $installation && orima_site_code_fixes_available() && function_exists('sodium_crypto_sign_verify_detached') ? ['code_fixes_v1'] : []),
                'code_fixes' => orima_site_code_fixes_available() && orima_site_code_enabled() && orima_site_file_mods_allowed(),
                'operation_installation' => $installation,
                'publishing_blocked' => $publishing ? null : 'Publishing needs InnoDB core tables and a writable InnoDB connector receipt table.',
                'can_create_draft' => $publishing && current_user_can($post_caps->create_posts),
                'can_publish_posts' => $publishing && current_user_can($post_caps->publish_posts),
            ];
        },
    ]);
    register_rest_route('orima/v1', '/site-verification', [
        'methods' => ['GET', 'POST'],
        'permission_callback' => function () { return current_user_can('manage_options'); },
        'callback' => 'orima_connector_site_verification_response',
    ]);
    register_rest_route('orima/v1', '/cookie-banner', [
        'methods' => ['GET', 'POST'],
        'permission_callback' => function () { return current_user_can('manage_options'); },
        'callback' => 'orima_connector_cookie_banner_response',
    ]);
    register_rest_route('orima/v1', '/write', [
        'methods' => 'POST',
        'permission_callback' => function ($request) {
            return current_user_can('edit_post', (int)$request->get_param('id'));
        },
        'callback' => 'orima_connector_conditional_write',
    ]);
    register_rest_route('orima/v4', '/slots/(?P<id>[1-9][0-9]*)', [
        'methods' => 'GET',
        'permission_callback' => function ($request) { return current_user_can('edit_post', (int)$request['id']); },
        'callback' => 'orima_connector_builder_slots_response',
    ]);
    register_rest_route('orima/v4', '/media', [
        'methods' => 'GET',
        'permission_callback' => function () { return current_user_can('upload_files'); },
        'callback' => 'orima_connector_media_response',
    ]);
    register_rest_route('orima/v4', '/builders', [
        'methods' => 'GET',
        'permission_callback' => function () { return current_user_can('edit_posts') || current_user_can('edit_pages'); },
        'callback' => 'orima_connector_builder_inventory_response',
    ]);
    foreach (['title', 'description'] as $field) {
        register_rest_field(['post', 'page'], 'orima_seo_' . $field, [
            'get_callback' => function ($post) use ($field) { return (string)get_post_meta($post['id'], orima_connector_seo_key($field), true); },
            'update_callback' => function ($value, $post) use ($field) {
                if (!current_user_can('edit_post', $post->ID)) return new WP_Error('orima_forbidden', 'You cannot edit this item.', ['status' => 403]);
                update_post_meta($post->ID, orima_connector_seo_key($field), sanitize_text_field($value));
                return true;
            },
            'schema' => ['type' => 'string', 'context' => ['view', 'edit']],
        ]);
    }
});

function orima_connector_conditional_write($request) {
    return orima_connector_write_field($request);
}

function orima_connector_write_field($request, $operation = null) {
    global $wpdb;
    $id = $request->get_param('id');
    $type = $request->get_param('type');
    $field = $request->get_param('field');
    $expected = $request->get_param('expected');
    $value = $request->get_param('value');
    $slot = orima_connector_parse_slot_field($field);
    if (!is_int($id) || $id < 1 || !in_array($type, ['post', 'page'], true) || !(in_array($field, ['title', 'excerpt', 'content', 'seo_title', 'seo_description'], true) || $slot) || !is_string($expected) || !is_string($value)) {
        return new WP_Error('orima_invalid_write', 'Choose a valid item, field and text values.', ['status' => 400]);
    }
    // Page builder slots are only written with a recoverable operation receipt.
    if ($slot && !$operation) return new WP_Error('orima_invalid_write', 'Page sections need a recoverable write.', ['status' => 400]);
    if (!$operation && !orima_connector_transactional_tables([$wpdb->posts, $wpdb->postmeta])) return new WP_Error('orima_unsafe_storage', 'Conditional writes require transactional InnoDB posts and postmeta tables.', ['status' => 503]);
    $reconnect_retries = null;
    if ($operation) {
        // wpdb can otherwise retry a failed mutation on a new connection outside the transaction.
        $reconnect_retries = $wpdb->reconnect_retries;
        $wpdb->reconnect_retries = 0;
    }
    try {
        if ($wpdb->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') === false || $wpdb->query('START TRANSACTION') === false) {
            return new WP_Error('orima_transaction_failed', 'WordPress could not start a safe write.', ['status' => 503]);
        }
        if ($operation) {
            if ($wpdb->query('SAVEPOINT orima_operation') === false) throw new RuntimeException();
            $replay = orima_connector_reserve_operation($operation, $id);
            if ($replay !== null) {
                $wpdb->query('ROLLBACK');
                return $replay;
            }
        }
        $post = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID = %d FOR UPDATE", $id), ARRAY_A);
        if ($wpdb->last_error) throw new RuntimeException();
        if (!$post || $post['post_type'] !== $type) {
            if ($operation) return orima_connector_commit_operation($operation, $id, ['outcome' => 'missing']);
            $wpdb->query('ROLLBACK');
            return new WP_Error('orima_missing_post', 'This WordPress item was not found.', ['status' => 404]);
        }
        $guard = $operation['guard'] ?? null;
        if ($guard !== null && ($post['post_status'] !== 'publish' || $post['post_password'] !== '' ||
            !hash_equals($guard, hash('sha256', serialize([$post['post_title'], $post['post_excerpt'], $post['post_content'], $post['post_name']]))))) {
            return orima_connector_commit_operation($operation, $id, ['outcome' => 'conflict']);
        }
        $meta = strpos($field, 'seo_') === 0;
        if ($operation && $meta && $request->get_param('seo_plugin') !== orima_connector_seo_plugin()) {
            return orima_connector_commit_operation($operation, $id, ['outcome' => 'provider_changed']);
        }
        if ($wpdb->query($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d FOR UPDATE", $id)) === false) throw new RuntimeException();
        $builder = $field === 'content' ? orima_connector_builder_detect(orima_connector_post_metadata($id, true)) : null;
        if ($builder !== null) {
            if ($operation) return orima_connector_commit_operation($operation, $id, ['outcome' => 'builder_managed']);
            $wpdb->query('ROLLBACK');
            $name = orima_connector_builder_name($builder);
            return new WP_Error('orima_builder_managed', "This content is managed in $name. Review it in the $name editor.", ['status' => 409]);
        }
        if ($slot) {
            $read = function () use ($wpdb, $id, $slot) {
                $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID = %d", $id), ARRAY_A);
                if ($wpdb->last_error) throw new RuntimeException();
                $found = orima_connector_builder_slot($row, orima_connector_post_metadata($id), $slot['builder'], $slot['slot']);
                return $found ? $found['value'] : null;
            };
        } else {
            $key = $meta ? orima_connector_seo_key(substr($field, 4) === 'title' ? 'title' : 'description') : 'post_' . $field;
            $read = function () use ($wpdb, $id, $meta, $key) {
                // $key is post_title, post_excerpt, post_content or post_name, chosen from the validated field.
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
                return $meta ? (string)$wpdb->get_var($wpdb->prepare("SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id LIMIT 1", $id, $key)) : (string)$wpdb->get_var($wpdb->prepare("SELECT $key FROM {$wpdb->posts} WHERE ID = %d", $id));
            };
        }
        $current = $read();
        if ($wpdb->last_error) throw new RuntimeException();
        if ($current === null) return orima_connector_commit_operation($operation, $id, ['outcome' => 'slot_missing']);
        if ($current !== $expected) {
            if ($operation) return orima_connector_commit_operation($operation, $id, ['outcome' => 'conflict']);
            $wpdb->query('ROLLBACK');
            return new WP_Error('orima_write_conflict', 'This field changed before the write.', ['status' => 409, 'current' => $current]);
        }
        clean_post_cache($id);
        $after_commit = null;
        if ($slot) {
            $outcome = orima_connector_write_builder_slot($post, $slot, $expected, $value);
            if ($outcome !== true) return orima_connector_commit_operation($operation, $id, ['outcome' => $outcome === 'missing' ? 'slot_missing' : 'conflict']);
            $after_commit = 'orima_connector_builder_after_commit';
        } elseif ($meta) update_post_meta($id, $key, wp_slash(sanitize_text_field($value)));
        else {
            $saved = wp_update_post(wp_slash(['ID' => $id, $key => $value]), true);
            if (is_wp_error($saved) || !$saved) throw new RuntimeException();
        }
        if ($wpdb->last_error) throw new RuntimeException();
        $saved_value = $read();
        $saved_post = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID = %d", $id), ARRAY_A);
        if (!$saved_post || $wpdb->last_error) throw new RuntimeException();
        if ($operation) {
            $receipt = [
                'outcome' => $saved_value === $expected && $saved_value !== $value ? 'unchanged' : 'saved',
                'value' => $saved_value,
                'before_modified' => mysql_to_rfc3339($post['post_modified_gmt']),
                'modified_gmt' => mysql_to_rfc3339($saved_post['post_modified_gmt']),
                'title' => $saved_post['post_title'],
                'link' => (string)get_permalink($id),
                'post_status' => $saved_post['post_status'],
                'completed_at' => time(),
            ];
            $result = orima_connector_commit_operation($operation, $id, $receipt);
            clean_post_cache($id);
            if ($after_commit) call_user_func($after_commit, $slot['builder'], $id);
            return $result;
        }
        $data = ['id' => $id, 'title' => ['raw' => $saved_post['post_title']], 'excerpt' => ['raw' => $saved_post['post_excerpt']], 'content' => ['raw' => $saved_post['post_content']], 'modified_gmt' => $saved_post['post_modified_gmt'], 'link' => get_permalink($id), 'status' => $saved_post['post_status']];
        if ($meta) $data['orima_' . $field] = $saved_value;
        if ($wpdb->query('COMMIT') === false) throw new RuntimeException();
        clean_post_cache($id);
        return $data;
    } catch (Throwable $error) {
        $wpdb->query('ROLLBACK');
        clean_post_cache($id);
        return new WP_Error('orima_write_failed', 'WordPress could not safely save this field.', ['status' => 503]);
    } finally {
        if ($operation) $wpdb->reconnect_retries = $reconnect_retries;
    }
}

// Writes one builder slot inside the caller's open transaction. Hooks are not
// run here, so nothing can commit the transaction early.
function orima_connector_write_builder_slot($post, $slot, $expected, $value) {
    global $wpdb;
    $id = (int)$post['ID'];
    $adapter = orima_connector_builder_adapters()[$slot['builder']];
    $metadata = orima_connector_post_metadata($id);
    $result = orima_connector_builder_slot_result($post, $metadata, $slot, $expected, $value);
    if (!is_array($result)) return $result;
    foreach ($result['meta'] as $key => $stored) {
        $meta_id = $wpdb->get_var($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id LIMIT 1", $id, $key));
        if ($wpdb->last_error || !$meta_id || $wpdb->update($wpdb->postmeta, ['meta_value' => $stored], ['meta_id' => (int)$meta_id]) === false) throw new RuntimeException();
    }
    $columns = ['post_modified' => current_time('mysql'), 'post_modified_gmt' => current_time('mysql', true)];
    if ($result['post_content'] !== null) $columns['post_content'] = $result['post_content'];
    if ($wpdb->update($wpdb->posts, $columns, ['ID' => $id]) === false) throw new RuntimeException();
    foreach ($adapter['caches'] as $cache) {
        if ($wpdb->delete($wpdb->postmeta, ['post_id' => $id, 'meta_key' => $cache]) === false) throw new RuntimeException();
    }
    clean_post_cache($id);
    return true;
}

// What one slot edit stores, without writing it: ['meta' => [...], 'post_content' => ?string],
// 'conflict' or 'missing'. The guarded write and staging both use it, so a
// staged edit is normalized exactly as the live write normalizes it.
function orima_connector_builder_slot_result($post, $metadata, $slot, $expected, $value) {
    $adapter = orima_connector_builder_adapters()[$slot['builder']] ?? null;
    $current = $adapter ? orima_connector_builder_slot($post, $metadata, $slot['builder'], $slot['slot']) : null;
    if (!$current) return 'missing';
    if ($current['kind'] === 'Image') {
        return orima_connector_image_replace($slot['builder'], $post, $metadata, $slot['slot'], $expected, $value, 'orima_connector_media_image');
    }
    $value = $current['html'] ? wp_kses_post($value) : sanitize_text_field($value);
    return call_user_func($adapter['replace'], $post, $metadata, $slot['slot'], $expected, $value);
}

function orima_connector_builder_after_commit($builder, $id) {
    if ($builder !== 'elementor' || !class_exists('\\Elementor\\Plugin') || empty(\Elementor\Plugin::$instance->files_manager)) return;
    try { \Elementor\Plugin::$instance->files_manager->clear_cache(); } catch (Throwable $error) { /* Elementor rebuilds its CSS on the next view. */ }
}

function orima_connector_builder_slots_response($request) {
    global $wpdb;
    $id = (int)$request['id'];
    $post = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID = %d", $id), ARRAY_A);
    if ($wpdb->last_error) return new WP_Error('orima_slots_unavailable', 'WordPress could not read this page.', ['status' => 503]);
    if (!$post || !in_array($post['post_type'], ['post', 'page'], true)) return new WP_Error('orima_missing_post', 'This WordPress item was not found.', ['status' => 404]);
    $metadata = orima_connector_post_metadata($id);
    $builder = orima_connector_slot_builder($post, $metadata);
    $adapters = orima_connector_builder_adapters();
    $slots = $builder && isset($adapters[$builder]) ? orima_connector_page_slots($builder, $post, $metadata, $request->get_param('images') === '1') : null;
    $list = [];
    foreach ($slots ?? [] as $slot) {
        $list[] = ['field' => 'slot:' . $builder . ':' . $slot['id'], 'element' => $slot['element'], 'kind' => $slot['kind'],
            'label' => $slot['label'], 'html' => $slot['html'], 'value' => $slot['value']];
    }
    return new WP_REST_Response([
        'id' => $id, 'type' => $post['post_type'], 'builder' => $builder ?? 'wordpress',
        'supported' => $slots !== null, 'slots' => $list,
        'revision' => hash('sha256', serialize([$post['post_modified_gmt'], $list])),
    ], 200, ['Cache-Control' => 'private, no-store']);
}

function orima_connector_document_title($title) {
    if (orima_connector_seo_plugin() !== 'orima' || !is_singular(['post', 'page'])) return $title;
    $value = get_post_meta(get_queried_object_id(), '_orima_seo_title', true);
    return $value !== '' ? esc_html($value) : $title;
}
add_filter('pre_get_document_title', 'orima_connector_document_title', 20);
add_filter('document_title', 'orima_connector_document_title', 20);
add_action('wp_head', function () {
    if (orima_connector_seo_plugin() !== 'orima' || !is_singular(['post', 'page'])) return;
    $value = get_post_meta(get_queried_object_id(), '_orima_seo_description', true);
    if ($value !== '') echo '<meta name="description" content="' . esc_attr($value) . '" />' . "\n";
});
