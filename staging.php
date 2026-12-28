<?php
if (!defined('ABSPATH')) exit;

// Change sessions (docs/agentic-operator-plan.md): Orima stages a chain of
// edits, shows them on a preview link, then publishes or undoes the whole
// chain at once.
//
// Staging never writes to a post. Each request names the whole chain; the
// connector applies it to an in-memory copy of each post and its metadata,
// checking every change's `before` against the copy as the earlier changes
// left it. Fields are the ones the guarded write accepts: title, excerpt,
// content, seo_title, seo_description and slot:<builder>:<slot>. Slot edits go
// through orima_connector_builder_slot_result(), so a staged edit is
// normalized exactly as the live write will normalize it.
//
// A preview stores the staged fields of each touched post (an overlay) under a
// random-looking token with an expiry. The post's public URL with
// ?orima_stage=<token> shows the published post with that overlay, to anyone
// holding the link, until it expires or the session is discarded. The token
// names one post and one staged revision; it never shows drafts, other posts
// or later revisions.
//
// Publishing and undo are one recoverable operation each: one operation key,
// one receipt in the orima_operations table, one transaction across every
// touched post. A replayed key returns the first receipt and writes nothing.

// Builders whose sections can be staged and previewed. A builder joins this
// list when its preview renders the staged builder data; until then its
// sections stay editable through the review queue only.
//   gutenberg: blocks live in post_content, which the preview overlays.
//   elementor: widgets live in _elementor_data, which Elementor reads with
//   get_post_meta and the preview overlays. Elementor's element cache holds
//   rendered widget HTML, so the preview reads it as empty and Elementor
//   renders the staged widgets. Its CSS comes from design settings, not text,
//   so the published CSS stays valid for a staged text edit. A preview request
//   never writes the staged keys or the builder's caches back to the post.
function orima_connector_stage_builders() {
    return ['gutenberg', 'elementor'];
}

// How long a preview link works.
function orima_connector_stage_ttl() {
    return 2 * DAY_IN_SECONDS;
}

function orima_connector_stage_field_valid($field) {
    return in_array($field, ['title', 'excerpt', 'content', 'seo_title', 'seo_description'], true)
        || orima_connector_parse_slot_field($field) !== null;
}

function orima_connector_stage_session_valid($session) {
    return is_string($session) && preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $session);
}

// Session names come from the client. Bind both the storage key and the link
// to the authenticated editor, even when two editors send identical requests.
function orima_connector_preview_session($request) {
    $owner = get_current_user_id();
    if (!$owner || !(current_user_can('edit_posts') || current_user_can('edit_pages'))) {
        return new WP_Error('orima_forbidden', 'You cannot manage previews.', ['status' => 403]);
    }
    $session = $request->get_param('session');
    if (!orima_connector_stage_session_valid($session)) return orima_connector_stage_invalid();
    // The colon distinguishes owned keys from legacy session names in VARCHAR(64).
    return 'u:' . substr(hash('sha256', $owner . ':' . $session), 0, 62);
}

function orima_connector_preview_permission($request) {
    $session = orima_connector_preview_session($request);
    return is_wp_error($session) ? $session : true;
}

// A chain from the request, or null when any change is malformed.
function orima_connector_stage_changes($input, $max = 50) {
    if (!is_array($input) || count($input) > $max || array_values($input) !== $input) return null;
    $list = [];
    foreach ($input as $change) {
        if (!is_array($change)) return null;
        $id = $change['id'] ?? null;
        $type = $change['type'] ?? null;
        $post = $change['post'] ?? null;
        $field = $change['field'] ?? null;
        $before = $change['before'] ?? null;
        $after = $change['after'] ?? null;
        if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]{8,64}$/D', $id) || !in_array($type, ['page', 'post'], true)
            || !is_int($post) || $post < 1 || !orima_connector_stage_field_valid($field)
            || !is_string($before) || !is_string($after) || strlen($before) > 65536 || strlen($after) > 65536) return null;
        $list[] = compact('id', 'type', 'post', 'field', 'before', 'after');
    }
    return $list;
}

function orima_connector_stage_seo_key($field) {
    return orima_connector_seo_key($field === 'seo_title' ? 'title' : 'description');
}

// Loads a post into the staged states once: its row, its metadata rows, and
// which columns, meta keys and builders the chain changed.
function orima_connector_stage_load(&$states, $id, $lock = false) {
    global $wpdb;
    if (array_key_exists($id, $states)) return;
    $post = $lock
        ? $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID = %d FOR UPDATE", $id), ARRAY_A)
        : $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID = %d", $id), ARRAY_A);
    if ($wpdb->last_error) throw new RuntimeException('Could not read post.');
    $states[$id] = $post ? ['post' => $post, 'meta' => orima_connector_post_metadata($id, $lock), 'columns' => [], 'keys' => [], 'builders' => []] : null;
}

// A field's value in a staged state, or null when the slot is not on the page.
function orima_connector_stage_read($state, $field) {
    $slot = orima_connector_parse_slot_field($field);
    if ($slot) {
        $found = orima_connector_builder_slot($state['post'], $state['meta'], $slot['builder'], $slot['slot']);
        return $found ? $found['value'] : null;
    }
    if (strpos($field, 'seo_') === 0) return (string)orima_connector_meta_value($state['meta'], orima_connector_stage_seo_key($field));
    return (string)$state['post']['post_' . $field];
}

function orima_connector_stage_set_meta(&$state, $key, $value) {
    $state['keys'][$key] = true;
    foreach ($state['meta'] as $index => $row) {
        if ($row['meta_key'] === $key) { $state['meta'][$index]['meta_value'] = $value; return; }
    }
    $state['meta'][] = ['meta_key' => $key, 'meta_value' => $value];
}

// Applies one change to a staged state. Returns ['value' => saved value] or an
// outcome: conflict, slot_missing, builder_managed, unchanged or unsupported.
function orima_connector_stage_apply(&$state, $change) {
    $field = $change['field'];
    $current = orima_connector_stage_read($state, $field);
    if ($current === null) return 'slot_missing';
    if ($current !== $change['before']) return 'conflict';
    $slot = orima_connector_parse_slot_field($field);
    if ($slot) {
        if (!in_array($slot['builder'], orima_connector_stage_builders(), true)) return 'unsupported';
        $result = orima_connector_builder_slot_result($state['post'], $state['meta'], $slot, $change['before'], $change['after']);
        if (!is_array($result)) return $result === 'missing' ? 'slot_missing' : 'conflict';
        foreach ($result['meta'] as $key => $stored) orima_connector_stage_set_meta($state, $key, $stored);
        if ($result['post_content'] !== null) {
            $state['post']['post_content'] = $result['post_content'];
            $state['columns']['post_content'] = true;
        }
        $state['builders'][$slot['builder']] = true;
    } elseif (strpos($field, 'seo_') === 0) {
        orima_connector_stage_set_meta($state, orima_connector_stage_seo_key($field), sanitize_text_field($change['after']));
    } else {
        if ($field === 'content' && orima_connector_builder_detect($state['meta']) !== null) return 'builder_managed';
        $state['post']['post_' . $field] = $field === 'title' ? sanitize_text_field($change['after']) : wp_kses_post($change['after']);
        $state['columns']['post_' . $field] = true;
    }
    $saved = orima_connector_stage_read($state, $field);
    if ($saved === null) return 'slot_missing';
    return $saved === $change['before'] ? 'unchanged' : ['value' => $saved];
}

// Applies a chain to the live posts in memory. Returns outcome "ok" with each
// change's saved value and the staged states, or the first failing outcome
// and the change it belongs to.
function orima_connector_stage_evaluate($changes, &$states) {
    $values = [];
    foreach ($changes as $change) {
        $id = $change['post'];
        orima_connector_stage_load($states, $id);
        $failure = ['change' => $change['id']];
        $state = $states[$id];
        if (!$state || $state['post']['post_type'] !== $change['type']) return ['outcome' => 'missing'] + $failure;
        if (!current_user_can('edit_post', $id)) return ['outcome' => 'forbidden'] + $failure;
        // Sessions change what visitors see. Drafts, private and protected posts stay out of them.
        if ($state['post']['post_status'] !== 'publish' || $state['post']['post_password'] !== '') return ['outcome' => 'not_public'] + $failure;
        $result = orima_connector_stage_apply($states[$id], $change);
        if (!is_array($result)) return ['outcome' => $result] + $failure;
        $values[] = ['id' => $change['id'], 'value' => $result['value']];
    }
    return ['outcome' => 'ok', 'changes' => $values];
}

// The staged fields of one post, as the preview shows them, and the builders
// whose data they change.
function orima_connector_stage_overlay($state) {
    $overlay = ['columns' => [], 'meta' => [], 'builders' => array_keys($state['builders'])];
    foreach (array_keys($state['columns']) as $column) $overlay['columns'][$column] = $state['post'][$column];
    foreach (array_keys($state['keys']) as $key) $overlay['meta'][$key] = orima_connector_meta_value($state['meta'], $key);
    return $overlay;
}

function orima_connector_stage_rest($data) {
    return new WP_REST_Response($data, 200, ['Cache-Control' => 'private, no-store']);
}

function orima_connector_stage_invalid() {
    return new WP_Error('orima_invalid_stage', 'Choose a valid change session and staged changes.', ['status' => 400]);
}

function orima_connector_stage_unavailable() {
    return new WP_Error('orima_stage_unavailable', 'WordPress could not stage these changes.', ['status' => 503]);
}

function orima_connector_stage_table_name() {
    global $wpdb;
    return $wpdb->prefix . 'orima_stages';
}

function orima_connector_stage_table() {
    global $wpdb;
    static $ready = null;
    $table = orima_connector_stage_table_name();
    if ($ready === null) {
        $charset = $wpdb->get_charset_collate();
        $ready = $wpdb->query("CREATE TABLE IF NOT EXISTS `$table` (
            token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
            session VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            revision INT UNSIGNED NOT NULL,
            post_id BIGINT UNSIGNED NOT NULL,
            overlay LONGTEXT NOT NULL,
            expires_at BIGINT UNSIGNED NOT NULL,
            KEY session (session),
            KEY expires_at (expires_at)
        ) $charset") !== false;
    }
    return $ready ? $table : null;
}

// The key behind preview tokens. add_option keeps the first value when two
// requests create it at once.
function orima_connector_stage_secret() {
    $secret = get_option('orima_connector_stage_secret');
    if (!is_string($secret) || strlen($secret) < 64) {
        add_option('orima_connector_stage_secret', bin2hex(random_bytes(32)), '', 'no');
        $secret = get_option('orima_connector_stage_secret');
    }
    return is_string($secret) && strlen($secret) >= 64 ? $secret : null;
}

add_action('rest_api_init', function () {
    $editor = function () { return current_user_can('edit_posts') || current_user_can('edit_pages'); };
    register_rest_route('orima/v5', '/stage', ['methods' => 'POST', 'permission_callback' => $editor, 'callback' => 'orima_connector_stage_response']);
    register_rest_route('orima/v5', '/previews', ['methods' => 'POST', 'permission_callback' => 'orima_connector_preview_permission', 'callback' => 'orima_connector_stage_preview_response']);
    register_rest_route('orima/v5', '/previews/discard', ['methods' => 'POST', 'permission_callback' => 'orima_connector_preview_permission', 'callback' => 'orima_connector_stage_discard']);
    register_rest_route('orima/v5', '/stage-operations', ['methods' => 'POST', 'permission_callback' => $editor, 'callback' => 'orima_connector_stage_operation']);
    register_rest_route('orima/v5', '/stage-operations/(?P<operation_key>[a-f0-9]{32})/verification', [
        'methods' => 'POST', 'permission_callback' => $editor, 'callback' => 'orima_connector_stage_verification',
    ]);
});

// POST orima/v5/stage {changes, reads}: checks a chain and reads fields in
// the state it leaves. Nothing is written.
function orima_connector_stage_response($request) {
    $changes = orima_connector_stage_changes($request->get_param('changes'));
    $reads = $request->get_param('reads') ?? [];
    if ($changes === null || !is_array($reads) || count($reads) > 20 || array_values($reads) !== $reads) return orima_connector_stage_invalid();
    foreach ($reads as $read) {
        if (!is_array($read) || !in_array($read['type'] ?? null, ['page', 'post'], true) || !is_int($read['post'] ?? null)
            || $read['post'] < 1 || !orima_connector_stage_field_valid($read['field'] ?? null)) return orima_connector_stage_invalid();
    }
    try {
        $states = [];
        $result = orima_connector_stage_evaluate($changes, $states);
        if ($result['outcome'] !== 'ok') return orima_connector_stage_rest($result);
        $values = [];
        foreach ($reads as $read) {
            orima_connector_stage_load($states, $read['post']);
            $state = $states[$read['post']];
            if ($state && !current_user_can('edit_post', $read['post'])) {
                return new WP_Error('orima_forbidden', 'You cannot read this item.', ['status' => 403]);
            }
            $value = $state && $state['post']['post_type'] === $read['type'] ? orima_connector_stage_read($state, $read['field']) : null;
            $values[] = ['type' => $read['type'], 'post' => $read['post'], 'field' => $read['field'], 'value' => $value];
        }
        return orima_connector_stage_rest($result + ['values' => $values]);
    } catch (Throwable $error) {
        return orima_connector_stage_unavailable();
    }
}

// POST orima/v5/previews {session, revision, changes}: stores the staged
// fields of each touched post and returns one preview link per post. The
// session's earlier previews stop working. The same input gives the same
// links with a later expiry.
function orima_connector_stage_preview_response($request) {
    global $wpdb;
    $session = orima_connector_preview_session($request);
    if (is_wp_error($session)) return $session;
    $revision = $request->get_param('revision');
    $changes = orima_connector_stage_changes($request->get_param('changes'));
    if (!$changes || !is_int($revision) || $revision !== count($changes)) return orima_connector_stage_invalid();
    $table = orima_connector_stage_table();
    $secret = orima_connector_stage_secret();
    if (!$table || !$secret) return orima_connector_stage_unavailable();
    try {
        $states = [];
        $result = orima_connector_stage_evaluate($changes, $states);
        if ($result['outcome'] !== 'ok') return orima_connector_stage_rest($result);
        $now = time();
        $expires = $now + orima_connector_stage_ttl();
        if ($wpdb->query($wpdb->prepare("DELETE FROM `$table` WHERE session = %s OR expires_at < %d", $session, $now)) === false) throw new RuntimeException();
        $pages = [];
        foreach (array_values(array_unique(array_column($changes, 'post'))) as $id) {
            $state = $states[$id];
            $overlay = wp_json_encode(orima_connector_stage_overlay($state));
            if (!is_string($overlay)) throw new RuntimeException();
            $token = hash_hmac('sha256', implode('|', [$session, $revision, $id, hash('sha256', $overlay)]), $secret);
            $row = ['token_hash' => hash('sha256', $token), 'session' => $session, 'revision' => $revision, 'post_id' => $id,
                'overlay' => $overlay, 'expires_at' => $expires];
            if ($wpdb->insert($table, $row) === false) throw new RuntimeException();
            $pages[] = ['type' => $state['post']['post_type'], 'post' => $id, 'url' => add_query_arg('orima_stage', $token, get_permalink($id))];
        }
        return orima_connector_stage_rest(['outcome' => 'ok', 'revision' => $revision, 'pages' => $pages, 'expires_at' => $expires]);
    } catch (Throwable $error) {
        return orima_connector_stage_unavailable();
    }
}

// Idempotent discard only affects this user's links, without revealing other users' sessions.
function orima_connector_stage_discard($request) {
    global $wpdb;
    $session = orima_connector_preview_session($request);
    if (is_wp_error($session)) return $session;
    $table = orima_connector_stage_table();
    if (!$table || $wpdb->query($wpdb->prepare("DELETE FROM `$table` WHERE session = %s", $session)) === false) return orima_connector_stage_unavailable();
    return orima_connector_stage_rest(['discarded' => true]);
}

// Writes the changed columns and meta keys of one staged post inside the
// caller's transaction. Columns and builder data are written directly, as
// slot writes are; SEO meta goes through update_post_meta, as the guarded
// write does, so SEO plugins see it.
function orima_connector_stage_write($id, $state) {
    global $wpdb;
    $adapters = orima_connector_builder_adapters();
    foreach (array_keys($state['keys']) as $key) {
        $value = orima_connector_meta_value($state['meta'], $key);
        if (in_array($key, [orima_connector_stage_seo_key('seo_title'), orima_connector_stage_seo_key('seo_description')], true)) {
            update_post_meta($id, $key, wp_slash($value));
            continue;
        }
        $meta_id = $wpdb->get_var($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id LIMIT 1", $id, $key));
        if ($wpdb->last_error) throw new RuntimeException();
        $saved = $meta_id ? $wpdb->update($wpdb->postmeta, ['meta_value' => $value], ['meta_id' => (int)$meta_id])
            : $wpdb->insert($wpdb->postmeta, ['post_id' => $id, 'meta_key' => $key, 'meta_value' => $value]);
        if ($saved === false) throw new RuntimeException();
    }
    $columns = [];
    foreach (array_keys($state['columns']) as $column) $columns[$column] = $state['post'][$column];
    $columns += ['post_modified' => current_time('mysql'), 'post_modified_gmt' => current_time('mysql', true)];
    if ($wpdb->update($wpdb->posts, $columns, ['ID' => $id]) === false) throw new RuntimeException();
    foreach (array_keys($state['builders']) as $builder) {
        foreach ($adapters[$builder]['caches'] ?? [] as $cache) {
            if ($wpdb->delete($wpdb->postmeta, ['post_id' => $id, 'meta_key' => $cache]) === false) throw new RuntimeException();
        }
    }
    clean_post_cache($id);
}

// Whether every staged column and meta key reads back from the database as staged.
function orima_connector_stage_saved($id, $state) {
    $fresh = [];
    orima_connector_stage_load($fresh, $id);
    if (!$fresh[$id]) return false;
    foreach (array_keys($state['columns']) as $column) if ((string)$fresh[$id]['post'][$column] !== (string)$state['post'][$column]) return false;
    foreach (array_keys($state['keys']) as $key) {
        if (orima_connector_meta_value($fresh[$id]['meta'], $key) !== orima_connector_meta_value($state['meta'], $key)) return false;
    }
    return true;
}

function orima_connector_stage_receipt_allowed($receipt) {
    if (empty($receipt['posts']) || !is_array($receipt['posts'])) return false;
    foreach ($receipt['posts'] as $id) {
        if (!is_int($id) || $id < 1 || !current_user_can('edit_post', $id)) return false;
    }
    return true;
}

function orima_connector_stage_replay($response) {
    if (is_wp_error($response)) return $response;
    $receipt = $response->get_data();
    if (!in_array($receipt['action'] ?? null, ['publish', 'undo'], true)) {
        return new WP_Error('orima_operation_mismatch', 'This operation key belongs to a different write.', ['status' => 409]);
    }
    return $response;
}

// POST orima/v5/stage-operations {operation_key, installation, action,
// session, revision, reference, seo_plugin, changes}: publishes a staged chain
// (action publish) or restores the values a publish replaced (action undo,
// with the inverse chain and the publish's operation key as reference). All or
// nothing, with one receipt. A replayed key returns that receipt.
function orima_connector_stage_operation($request) {
    global $wpdb;
    $installation = orima_connector_operation_installation();
    if (!$installation || $request->get_param('installation') !== $installation) {
        return new WP_Error('orima_installation_mismatch', 'The original recoverable WordPress installation is unavailable.', ['status' => 409]);
    }
    $key = $request->get_param('operation_key');
    $action = $request->get_param('action');
    $session = $request->get_param('session');
    $revision = $request->get_param('revision');
    $reference = $request->get_param('reference');
    $changes = orima_connector_stage_changes($request->get_param('changes'));
    if (!is_string($key) || !preg_match('/^[a-f0-9]{32}$/D', $key) || !in_array($action, ['publish', 'undo'], true)
        || !orima_connector_stage_session_valid($session) || !$changes || !is_int($revision) || $revision < 1 || $revision > 50
        || ($action === 'publish' ? ($reference !== null || $revision !== count($changes)) : (!is_string($reference) || !preg_match('/^[a-f0-9]{32}$/D', $reference)))) {
        return orima_connector_stage_invalid();
    }
    // The SEO provider is checked, not hashed, so a retry after a provider change still returns the first receipt.
    $hash = hash('sha256', serialize(['stage', $action, $session, $revision, $reference, $changes]));
    $operation = ['installation' => $installation, 'key' => $key, 'hash' => $hash, 'guard' => null];
    $posts = array_values(array_unique(array_column($changes, 'post')));
    $receipt = ['action' => $action, 'actor' => get_current_user_id(), 'session' => $session, 'revision' => $revision,
        'reference' => $reference, 'posts' => $posts, 'completed_at' => time()];
    $reconnect = $wpdb->reconnect_retries;
    $wpdb->reconnect_retries = 0;
    $states = [];
    try {
        if ($wpdb->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') === false || $wpdb->query('START TRANSACTION') === false
            || $wpdb->query('SAVEPOINT orima_operation') === false) throw new RuntimeException();
        $replay = orima_connector_reserve_operation($operation, $posts[0]);
        if ($replay !== null) {
            $wpdb->query('ROLLBACK');
            return orima_connector_stage_replay($replay);
        }
        $seo = (bool)array_filter($changes, function ($change) { return strpos($change['field'], 'seo_') === 0; });
        if ($seo && $request->get_param('seo_plugin') !== orima_connector_seo_plugin()) {
            return orima_connector_commit_operation($operation, $posts[0], $receipt + ['outcome' => 'provider_changed']);
        }
        // Lock every touched post in id order, so two operations can't deadlock.
        $order = $posts;
        sort($order);
        foreach ($order as $id) orima_connector_stage_load($states, $id, true);
        $result = orima_connector_stage_evaluate($changes, $states);
        if ($result['outcome'] !== 'ok') return orima_connector_commit_operation($operation, $posts[0], $receipt + $result);
        if ($wpdb->query('SAVEPOINT orima_stage_write') === false) throw new RuntimeException();
        foreach ($posts as $id) orima_connector_stage_write($id, $states[$id]);
        foreach ($posts as $id) {
            if (!orima_connector_stage_saved($id, $states[$id])) {
                if ($wpdb->query('ROLLBACK TO SAVEPOINT orima_stage_write') === false) throw new RuntimeException();
                foreach ($posts as $cleaned) clean_post_cache($cleaned);
                return orima_connector_commit_operation($operation, $posts[0], $receipt + ['outcome' => 'changed_on_save', 'change' => null]);
            }
        }
        $links = [];
        foreach ($posts as $id) $links[] = ['post' => $id, 'link' => (string)get_permalink($id)];
        $response = orima_connector_commit_operation($operation, $posts[0], $receipt + ['outcome' => 'saved', 'changes' => $result['changes'],
            'links' => $links, 'seo_plugin' => orima_connector_seo_plugin()]);
        foreach ($posts as $id) {
            clean_post_cache($id);
            foreach (array_keys($states[$id]['builders']) as $builder) orima_connector_builder_after_commit($builder, $id);
        }
        return $response;
    } catch (Throwable $error) {
        $wpdb->query('ROLLBACK');
        foreach ($posts as $id) clean_post_cache($id);
        return new WP_Error('orima_write_failed', 'WordPress could not safely save these changes.', ['status' => 503]);
    } finally {
        $wpdb->reconnect_retries = $reconnect;
    }
}

// POST orima/v5/stage-operations/<key>/verification {installation, verification}:
// records what Orima found on the public pages after a publish or undo. The
// first answer stays, so a replayed operation reports what was first seen.
function orima_connector_stage_verification($request) {
    global $wpdb;
    $installation = orima_connector_operation_installation();
    if (!$installation || $request->get_param('installation') !== $installation) {
        return new WP_Error('orima_installation_mismatch', 'The original recoverable WordPress installation is unavailable.', ['status' => 409]);
    }
    $verification = $request->get_param('verification');
    if (!in_array($verification, ['verified', 'mismatch', 'unavailable'], true)) return orima_connector_stage_invalid();
    $table = orima_connector_operation_table();
    $key = $request['operation_key'];
    $json = $wpdb->get_var($wpdb->prepare("SELECT receipt FROM `$table` WHERE operation_key = %s", $key));
    if ($wpdb->last_error) return new WP_Error('orima_receipt_unavailable', 'WordPress could not read its operation receipt.', ['status' => 503]);
    $receipt = is_string($json) ? json_decode($json, true) : null;
    if (!is_array($receipt) || !in_array($receipt['action'] ?? null, ['publish', 'undo'], true) || ($receipt['outcome'] ?? null) !== 'saved') {
        return new WP_Error('orima_receipt_missing', 'WordPress has no receipt for this operation.', ['status' => 404]);
    }
    if (!orima_connector_stage_receipt_allowed($receipt)) return new WP_Error('orima_forbidden', 'You cannot check this operation.', ['status' => 403]);
    if (!isset($receipt['verification'])) {
        $next = wp_json_encode($receipt + ['verification' => $verification]);
        // Compare and set: a concurrent first answer wins.
        if ($wpdb->query($wpdb->prepare("UPDATE `$table` SET receipt = %s WHERE operation_key = %s AND receipt = %s", $next, $key, $json)) === false) {
            return new WP_Error('orima_receipt_unavailable', 'WordPress could not save the verification.', ['status' => 503]);
        }
        $json = $wpdb->get_var($wpdb->prepare("SELECT receipt FROM `$table` WHERE operation_key = %s", $key));
        if ($wpdb->last_error || !is_string($json)) return new WP_Error('orima_receipt_unavailable', 'WordPress could not read its operation receipt.', ['status' => 503]);
    }
    return orima_connector_operation_response($json);
}

// The public preview. parse_request runs before the main query, so the
// overlay is in place when the query loads the post.
add_action('parse_request', 'orima_connector_stage_preview_begin', 0);
add_action('template_redirect', 'orima_connector_stage_preview_guard', 0);

function orima_connector_stage_preview_begin($wp = null) {
    global $wpdb, $orima_connector_stage_preview;
    // Previews are pages; the REST API never shows staged fields.
    if (!isset($_GET['orima_stage']) || !empty($wp->query_vars['rest_route'])) return;
    $orima_connector_stage_preview = ['error' => 'This preview expired. Ask Orima for a new one.', 'status' => 410];
    // The 64-character token is the credential for this read-only preview; it is checked below.
    $token = sanitize_text_field(wp_unslash($_GET['orima_stage'])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
        $orima_connector_stage_preview = ['error' => 'Choose a valid Orima preview.', 'status' => 400];
        return;
    }
    $table = orima_connector_stage_table_name();
    // Links created before ownership was recorded cannot be safely revoked by an editor.
    $row = $wpdb->get_row($wpdb->prepare("SELECT post_id, overlay FROM `$table` WHERE token_hash = %s AND expires_at > %d AND session LIKE %s",
        hash('sha256', $token), time(), 'u:%'), ARRAY_A);
    if (!$row || $wpdb->last_error) return;
    $overlay = json_decode($row['overlay'], true);
    if (!is_array($overlay) || !is_array($overlay['columns'] ?? null) || !is_array($overlay['meta'] ?? null)) return;
    $overlay['columns'] = array_intersect_key($overlay['columns'], array_flip(['post_title', 'post_excerpt', 'post_content']));
    $adapters = orima_connector_builder_adapters();
    $builders = array_intersect(is_array($overlay['builders'] ?? null) ? $overlay['builders'] : [], orima_connector_stage_builders());
    $hidden = [];
    $kept = array_keys($overlay['meta']);
    foreach ($builders as $builder) {
        $hidden = array_merge($hidden, $adapters[$builder]['rendered'] ?? []);
        $kept = array_merge($kept, $adapters[$builder]['caches'] ?? []);
    }
    $orima_connector_stage_preview = ['post' => (int)$row['post_id'], 'overlay' => $overlay,
        'hidden' => array_values(array_diff($hidden, array_keys($overlay['meta']))), 'kept' => array_values(array_unique($kept))];
    add_filter('the_posts', 'orima_connector_stage_preview_posts', 0);
    add_filter('the_title', 'orima_connector_stage_preview_title', 0, 2);
    add_filter('get_post_metadata', 'orima_connector_stage_preview_meta', 0, 4);
    foreach (['add', 'update', 'delete'] as $action) add_filter("{$action}_post_metadata", 'orima_connector_stage_preview_write', 0, 3);
    add_filter('wpseo_title', 'orima_connector_stage_preview_yoast_title', 99);
    add_filter('wpseo_metadesc', 'orima_connector_stage_preview_yoast_description', 99);
    add_filter('show_admin_bar', '__return_false');
    // Page caches that honor it (WP Rocket, W3 Total Cache, LiteSpeed) skip this response.
    if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
}

function orima_connector_stage_preview_current($id = null) {
    global $orima_connector_stage_preview;
    $preview = $orima_connector_stage_preview;
    if (!is_array($preview) || !isset($preview['post'])) return null;
    return $id === null || (int)$id === $preview['post'] ? $preview : null;
}

function orima_connector_stage_preview_posts($posts) {
    $preview = orima_connector_stage_preview_current();
    if (!$preview || !is_array($posts)) return $posts;
    foreach ($posts as $post) {
        if (!is_object($post) || (int)$post->ID !== $preview['post']) continue;
        foreach ($preview['overlay']['columns'] as $column => $value) $post->$column = $value;
    }
    return $posts;
}

function orima_connector_stage_preview_title($title, $id = 0) {
    $preview = orima_connector_stage_preview_current($id);
    return $preview && isset($preview['overlay']['columns']['post_title']) ? esc_html($preview['overlay']['columns']['post_title']) : $title;
}

function orima_connector_stage_preview_meta($value, $id, $key, $single) {
    $preview = orima_connector_stage_preview_current($id);
    if (!$preview || !is_string($key)) return $value;
    if (array_key_exists($key, $preview['overlay']['meta'])) return [$preview['overlay']['meta'][$key]];
    // A rendered cache of the live data reads as empty, so the builder renders the staged data.
    if (in_array($key, $preview['hidden'] ?? [], true)) return $single ? [''] : [];
    return $value;
}

// Rendering a preview must not store staged data or caches built from it on
// the live post: writes to the staged keys and the builder's caches are skipped.
function orima_connector_stage_preview_write($check, $id, $key) {
    $preview = orima_connector_stage_preview_current($id);
    if (!$preview || !is_string($key) || !in_array($key, $preview['kept'] ?? [], true)) return $check;
    return false;
}

function orima_connector_stage_preview_yoast($key, $value) {
    $preview = orima_connector_stage_preview_current();
    if (!$preview || !isset($preview['overlay']['meta'][$key])) return $value;
    $staged = $preview['overlay']['meta'][$key];
    $text = function_exists('wpseo_replace_vars') ? wpseo_replace_vars($staged, get_post($preview['post'])) : $staged;
    return $key === '_yoast_wpseo_title' ? esc_html($text) : esc_attr($text);
}

function orima_connector_stage_preview_yoast_title($value) { return orima_connector_stage_preview_yoast('_yoast_wpseo_title', $value); }
function orima_connector_stage_preview_yoast_description($value) { return orima_connector_stage_preview_yoast('_yoast_wpseo_metadesc', $value); }

// Answers before the theme renders: an expired or foreign link shows nothing
// of the staged revision, and a valid one is never cached or indexed.
function orima_connector_stage_preview_guard() {
    global $orima_connector_stage_preview;
    if (!isset($_GET['orima_stage'])) return;
    nocache_headers();
    header('Cache-Control: private, no-store, max-age=0');
    header('X-Robots-Tag: noindex, nofollow');
    // The token is in the URL, so it must not leak to other sites through the Referer header.
    header('Referrer-Policy: no-referrer');
    $preview = $orima_connector_stage_preview;
    if (!is_array($preview) || isset($preview['error'])) {
        wp_die(esc_html($preview['error'] ?? 'This preview expired.'), esc_html('Preview unavailable'), ['response' => (int)($preview['status'] ?? 410)]);
    }
    $post = get_post($preview['post']);
    if (!$post || $post->post_status !== 'publish' || $post->post_password !== '') {
        wp_die('This page is no longer published.', 'Preview unavailable', ['response' => 404]);
    }
    if (!is_singular() || get_queried_object_id() !== $preview['post']) {
        wp_die('This preview link belongs to another page.', 'Preview unavailable', ['response' => 404]);
    }
    remove_action('template_redirect', 'redirect_canonical');
}
