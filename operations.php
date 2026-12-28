<?php
if (!defined('ABSPATH')) exit;

function orima_connector_operation_table() {
    global $wpdb;
    return $wpdb->prefix . 'orima_operations';
}

function orima_connector_transactional_tables($tables) {
    global $wpdb;
    foreach ($tables as $table) {
        $engine = $wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table));
        if (strtoupper((string)$engine) !== 'INNODB') return false;
    }
    return true;
}

function orima_connector_operation_installation() {
    global $wpdb;
    $table = orima_connector_operation_table();
    if (!orima_connector_transactional_tables([$wpdb->posts, $wpdb->postmeta])) return null;
    if (!orima_connector_transactional_tables([$table])) {
        $charset = $wpdb->get_charset_collate();
        if ($wpdb->query("CREATE TABLE IF NOT EXISTS `$table` (
            operation_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
            payload_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            post_id BIGINT UNSIGNED NOT NULL,
            receipt LONGBLOB
        ) ENGINE=InnoDB $charset") === false) return null;
        if (!orima_connector_transactional_tables([$table])) return null;
    }
    // Keep the identity with the receipts and let concurrent initializers keep the first UUID.
    $installation = $wpdb->get_var("SELECT receipt FROM `$table` WHERE operation_key = 'installation'");
    if ($wpdb->last_error) return null;
    if ($installation === null) {
        if ($wpdb->query($wpdb->prepare("INSERT INTO `$table` (operation_key, payload_hash, post_id, receipt)
            VALUES ('installation', '', 0, %s) ON DUPLICATE KEY UPDATE operation_key = operation_key", wp_generate_uuid4())) === false) return null;
        $installation = $wpdb->get_var("SELECT receipt FROM `$table` WHERE operation_key = 'installation'");
    }
    return is_string($installation) ? $installation : null;
}

add_action('rest_api_init', function () {
    $permission = function ($request) { return current_user_can('edit_post', (int)$request->get_param('id')); };
    register_rest_route('orima/v2', '/operations', [
        'methods' => 'POST',
        'permission_callback' => $permission,
        'callback' => 'orima_connector_submit_operation',
    ]);
    register_rest_route('orima/v2', '/operations/(?P<operation_key>[a-f0-9]{32})', [
        'methods' => 'GET',
        'permission_callback' => 'orima_connector_lookup_permission',
        'callback' => 'orima_connector_lookup_operation',
    ]);
});

function orima_connector_submit_operation($request) {
    $key = $request->get_param('operation_key');
    $installation = orima_connector_operation_installation();
    if (!$installation || $request->get_param('installation') !== $installation) {
        return new WP_Error('orima_installation_mismatch', 'The original recoverable WordPress installation is unavailable.', ['status' => 409]);
    }
    if (!is_string($key) || !preg_match('/^[a-f0-9]{32}$/D', $key)) {
        return new WP_Error('orima_invalid_operation', 'Choose a valid operation key.', ['status' => 400]);
    }
    $payload = [];
    foreach (['type', 'id', 'field', 'expected', 'value', 'seo_plugin'] as $param) $payload[$param] = $request->get_param($param);
    $guard = $request->get_param('source_guard');
    if ($guard !== null) {
        if (!is_string($guard) || !preg_match('/^[a-f0-9]{64}$/D', $guard) || $payload['type'] !== 'page' || $payload['field'] !== 'seo_description') {
            return new WP_Error('orima_invalid_source', 'Choose a valid page revision.', ['status' => 400]);
        }
        $payload['source_guard'] = $guard;
    }
    $hash = hash('sha256', serialize($payload));
    return orima_connector_write_field($request, compact('installation', 'key', 'hash', 'guard'));
}

function orima_connector_lookup_permission($request) {
    $id = (int)$request->get_param('id');
    if ($id < 1 || !current_user_can('edit_post', $id)) return false;
    // The indexed post is only the first post of a staged operation.
    $result = orima_connector_read_operation($request);
    return is_wp_error($result) ? $result : true;
}

function orima_connector_lookup_operation($request) {
    $installation = orima_connector_operation_installation();
    if (!$installation || $request->get_param('installation') !== $installation) {
        return new WP_Error('orima_installation_mismatch', 'The original recoverable WordPress installation is unavailable.', ['status' => 409]);
    }
    return orima_connector_read_operation($request);
}

function orima_connector_read_operation($request) {
    global $wpdb;
    $key = $request->get_url_params()['operation_key'];
    $id = (int)$request->get_param('id');
    $table = orima_connector_operation_table();
    $receipt = $wpdb->get_var($wpdb->prepare("SELECT receipt FROM `$table` WHERE operation_key = %s AND post_id = %d", $key, $id));
    if ($wpdb->last_error) return new WP_Error('orima_receipt_unavailable', 'WordPress could not read its operation receipt.', ['status' => 503]);
    if ($receipt === null) return new WP_Error('orima_receipt_missing', 'WordPress has no receipt for this operation.', ['status' => 404]);
    return orima_connector_operation_response($receipt);
}

function orima_connector_operation_response($json) {
    $receipt = json_decode($json, true);
    if (!is_array($receipt)) return new WP_Error('orima_receipt_unavailable', 'WordPress could not read its operation receipt.', ['status' => 503]);
    // Lookups, retries and verification share the same receipt table. Check
    // current access on the actual stored data before any route returns it.
    if ((array_key_exists('posts', $receipt) || isset($receipt['session'])) && !orima_connector_stage_receipt_allowed($receipt)) {
        return new WP_Error('orima_forbidden', 'You cannot check this operation.', ['status' => 403]);
    }
    // Older site-operator receipts have a post status but no field modification time.
    $site = ($receipt['scope'] ?? null) === 'site'
        || (isset($receipt['post_status']) && !isset($receipt['modified_gmt']) && !isset($receipt['action']));
    if ($site && !orima_site_admin()) return new WP_Error('orima_forbidden', 'You cannot check this site operation.', ['status' => 403]);
    return new WP_REST_Response($receipt, 200, ['Cache-Control' => 'private, no-store']);
}

function orima_connector_reserve_operation($operation, $id) {
    global $wpdb;
    $table = orima_connector_operation_table();
    if ($wpdb->query($wpdb->prepare("INSERT INTO `$table` (operation_key, payload_hash, post_id) VALUES (%s, %s, %d)
        ON DUPLICATE KEY UPDATE operation_key = operation_key", $operation['key'], $operation['hash'], $id)) === false) throw new RuntimeException();
    $row = $wpdb->get_row($wpdb->prepare("SELECT payload_hash, receipt FROM `$table` WHERE operation_key = %s FOR UPDATE", $operation['key']), ARRAY_A);
    if (!$row || $wpdb->last_error) throw new RuntimeException();
    if (!hash_equals($row['payload_hash'], $operation['hash'])) {
        return new WP_Error('orima_operation_mismatch', 'This operation key belongs to a different write.', ['status' => 409]);
    }
    return $row['receipt'] === null ? null : orima_connector_operation_response($row['receipt']);
}

function orima_connector_commit_operation($operation, $id, $receipt) {
    global $wpdb;
    $table = orima_connector_operation_table();
    $json = wp_json_encode($receipt + ['operation_key' => $operation['key'], 'installation' => $operation['installation'], 'id' => $id]);
    // Refuse to record a definite outcome if a hook or a reconnect ended the transaction.
    if ($wpdb->query('RELEASE SAVEPOINT orima_operation') === false) throw new RuntimeException();
    if ($json === false || $wpdb->update($table, ['receipt' => $json, 'post_id' => $id], ['operation_key' => $operation['key']]) !== 1) throw new RuntimeException();
    if ($wpdb->query('COMMIT') === false) throw new RuntimeException();
    return orima_connector_operation_response($json);
}
