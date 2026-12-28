<?php
if (!defined('ABSPATH')) exit;

// Image slots swap the picture a page builder element shows for another image
// from the media library. A slot's value is the image URL; writing a URL that
// is not an image attachment in the library is refused.
//   image_slots($builder, $post, $metadata)  -> slots of kind 'Image' with the attachment id
//   image_replace(..., $resolve)             -> like an adapter's replace; $resolve($url) -> ['id' => int, 'url' => string] | null

// Older Orima servers reject unknown slot kinds, so the slots route lists images only when asked.
function orima_connector_page_slots($builder, $post, $metadata, $images = true) {
    $adapters = orima_connector_builder_adapters();
    if (!isset($adapters[$builder])) return null;
    $slots = call_user_func($adapters[$builder]['slots'], $post, $metadata);
    if ($slots === null || !$images) return $slots;
    $images = orima_connector_image_map($builder, $post, $metadata) ?? [];
    foreach ($images as $id => $image) {
        $slots[] = ['id' => $id, 'element' => $image['element'], 'kind' => 'Image', 'label' => 'Image', 'html' => false,
            'value' => $image['url'], 'attachment' => $image['attachment']];
    }
    return $slots;
}

function orima_connector_image_map($builder, $post, $metadata) {
    if ($builder === 'elementor') return orima_connector_elementor_image_map(orima_connector_meta_value($metadata, '_elementor_data'));
    if ($builder === 'gutenberg') return orima_connector_gutenberg_image_map((string)($post['post_content'] ?? ''));
    return null;
}

// Elementor image widgets keep settings.image = {"id": 9, "url": "..."}.
function orima_connector_elementor_image_map($json) {
    $tree = $json === null ? null : orima_connector_json_scan($json);
    if (!$tree || $tree['type'] !== 'array') return null;
    $images = [];
    $seen = [];
    $walk = function ($elements) use (&$walk, &$images, &$seen) {
        foreach ($elements as $element) {
            if ($element['type'] !== 'object') continue;
            $id = orima_connector_json_get($element, ['id']);
            if (!$id || $id['type'] !== 'string' || !preg_match('/^[A-Za-z0-9]{1,64}$/D', $id['value'])) continue;
            $id = $id['value'];
            $seen[$id] = ($seen[$id] ?? 0) + 1;
            if ((orima_connector_json_get($element, ['elType'])['value'] ?? null) === 'widget') {
                if (orima_connector_json_get($element, ['templateID']) || (orima_connector_json_get($element, ['widgetType'])['value'] ?? null) !== 'image' ||
                    orima_connector_json_get($element, ['settings', '__dynamic__', 'image'])) continue;
                $url = orima_connector_json_get($element, ['settings', 'image', 'url']);
                $attachment = orima_connector_json_get($element, ['settings', 'image', 'id']);
                if (($url['type'] ?? null) !== 'string' || trim($url['value']) === '' || !$attachment) continue;
                $number = $attachment['type'] === 'string' && preg_match('/^[1-9][0-9]{0,18}$/D', $attachment['value']) ? (int)$attachment['value']
                    : ($attachment['type'] === 'scalar' && is_int($attachment['value']) && $attachment['value'] > 0 ? $attachment['value'] : null);
                if ($number === null) continue;
                $images[$id . '.image'] = ['element' => $id, 'url' => $url['value'], 'attachment' => $number,
                    'url_at' => [$url['start'], $url['end']], 'id_at' => [$attachment['start'], $attachment['end']], 'id_string' => $attachment['type'] === 'string'];
                continue;
            }
            $children = orima_connector_json_get($element, ['elements']);
            if (($children['type'] ?? null) === 'array') $walk($children['items']);
        }
    };
    $walk($tree['items']);
    return array_filter($images, function ($image) use ($seen) { return $seen[$image['element']] === 1; });
}

// core/image blocks: <!-- wp:image {"id":9,...} --> <figure><img src="..." class="wp-image-9"/></figure>.
// Blocks are numbered like the text slots, so b4.image and b4.image.alt name the same block.
function orima_connector_gutenberg_image_map($content) {
    $pattern = '/<!--\s+(\/)?wp:([a-z][a-z0-9_-]*\/)?([a-z][a-z0-9_-]*)\s+({(?:(?:[^}]+|}+(?=})|(?!}\s+\/?-->).)*+)?}\s+)?(\/)?-->/s';
    $count = preg_match_all($pattern, $content, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
    if (!$count) return null;
    $images = [];
    $stack = [];
    $index = 0;
    foreach ($found as $match) {
        $name = ($match[2][0] ?? 'core/') . $match[3][0];
        $start = $match[0][1];
        $end = $start + strlen($match[0][0]);
        if ($match[1][0] !== null) {
            $open = array_pop($stack);
            if (!$open || $open['name'] !== $name) return null;
            if ($name === 'core/image' && !$open['parent']) {
                $image = orima_connector_gutenberg_image($open, substr($content, $open['end'], $start - $open['end']), $open['end']);
                if ($image) $images['b' . $open['index'] . '.image'] = $image;
            }
            if ($stack) $stack[count($stack) - 1]['parent'] = true;
            continue;
        }
        $index++;
        if ($stack) $stack[count($stack) - 1]['parent'] = true;
        if (($match[5][0] ?? null) !== null) continue;
        $stack[] = ['name' => $name, 'index' => $index, 'attrs' => (string)($match[4][0] ?? ''), 'attrs_at' => $match[4][1] ?? null,
            'end' => $end, 'parent' => false];
    }
    return $stack ? null : $images;
}

function orima_connector_gutenberg_image($block, $html, $offset) {
    if (strpos($block['attrs'], '"bindings"') !== false || $block['attrs_at'] === null) return null;
    if (preg_match_all('/"id"\s*:\s*([1-9][0-9]{0,18})\b/', $block['attrs'], $ids, PREG_OFFSET_CAPTURE) !== 1) return null;
    if (preg_match_all('/<img\b[^>]*>/i', $html, $tags, PREG_OFFSET_CAPTURE) !== 1) return null;
    $tag = $tags[0][0][0];
    $tag_at = $offset + $tags[0][0][1];
    $attachment = (int)$ids[1][0][0];
    if (!preg_match('/\ssrc="([^"]+)"/', $tag, $src, PREG_OFFSET_CAPTURE)) return null;
    if (preg_match_all('/\bwp-image-([1-9][0-9]{0,18})\b/', $tag, $classes, PREG_OFFSET_CAPTURE) !== 1 || (int)$classes[1][0][0] !== $attachment) return null;
    return ['element' => 'b' . $block['index'], 'attachment' => $attachment,
        'url' => html_entity_decode($src[1][0], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        'edits' => [
            [$block['attrs_at'] + $ids[1][0][1], strlen($ids[1][0][0]), 'id'],
            [$tag_at + $src[1][1], strlen($src[1][0]), 'url'],
            [$tag_at + $classes[1][0][1], strlen($classes[1][0][0]), 'id'],
        ]];
}

// Replaces the image of one slot with the library image at $value.
function orima_connector_image_replace($builder, $post, $metadata, $slot_id, $expected, $value, $resolve) {
    $map = orima_connector_image_map($builder, $post, $metadata);
    if (!$map || !isset($map[$slot_id])) return 'missing';
    $image = $map[$slot_id];
    if ($image['url'] !== $expected) return 'conflict';
    $next = is_string($value) && preg_match('#^https?://[^\s"<>\\\\]+$#D', $value) ? call_user_func($resolve, $value) : null;
    if (!is_array($next) || !is_int($next['id'] ?? null) || $next['id'] < 1 || !is_string($next['url'] ?? null) ||
        !preg_match('#^https?://[^\s"<>\\\\]+$#D', $next['url'])) return 'conflict';
    if ($builder === 'elementor') {
        $json = orima_connector_meta_value($metadata, '_elementor_data');
        $id = $image['id_string'] ? json_encode((string)$next['id']) : (string)$next['id'];
        $edits = [[$image['url_at'][0], $image['url_at'][1] - $image['url_at'][0], json_encode($next['url'])],
            [$image['id_at'][0], $image['id_at'][1] - $image['id_at'][0], $id]];
        return ['meta' => ['_elementor_data' => orima_connector_apply_edits($json, $edits)], 'post_content' => null];
    }
    $content = (string)($post['post_content'] ?? '');
    $edits = array_map(function ($edit) use ($next) {
        return [$edit[0], $edit[1], $edit[2] === 'id' ? (string)$next['id'] : htmlspecialchars($next['url'], ENT_QUOTES, 'UTF-8')];
    }, $image['edits']);
    return ['meta' => [], 'post_content' => orima_connector_apply_edits($content, $edits)];
}

// $edits: [offset, length, replacement], applied from the end so offsets stay valid.
function orima_connector_apply_edits($text, $edits) {
    usort($edits, function ($a, $b) { return $b[0] <=> $a[0]; });
    foreach ($edits as [$at, $length, $replacement]) $text = substr($text, 0, $at) . $replacement . substr($text, $at + $length);
    return $text;
}

// An image attachment in the media library, found by its full-size URL.
function orima_connector_media_image($url) {
    $id = attachment_url_to_postid($url);
    if (!$id || !wp_attachment_is_image($id) || get_post_status($id) === 'trash') return null;
    $full = wp_get_attachment_url($id);
    return is_string($full) && $full !== '' ? ['id' => (int)$id, 'url' => $full] : null;
}

function orima_connector_media_item($id) {
    $url = wp_get_attachment_url($id);
    if (!is_string($url) || $url === '') return null;
    $meta = wp_get_attachment_metadata($id);
    return ['id' => (int)$id, 'url' => $url, 'title' => (string)get_the_title($id),
        'alt' => (string)get_post_meta($id, '_wp_attachment_image_alt', true),
        'width' => (int)($meta['width'] ?? 0), 'height' => (int)($meta['height'] ?? 0),
        'mime' => (string)get_post_mime_type($id), 'uploaded' => (string)get_post_field('post_date_gmt', $id)];
}

// Image attachments, newest first, 30 a page; search matches title, caption and file name.
function orima_connector_media_response($request) {
    $search = $request->get_param('search');
    $page = $request->get_param('page');
    $include = $request->get_param('include');
    $page = is_numeric($page) && (int)$page >= 1 && (int)$page <= 100 ? (int)$page : 1;
    $args = ['post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => 'image', 'posts_per_page' => 30,
        'paged' => $page, 'orderby' => 'date', 'order' => 'DESC', 'fields' => 'ids', 'no_found_rows' => false];
    if (is_string($search) && trim($search) !== '') $args['s'] = substr(trim($search), 0, 100);
    if (is_string($include) && preg_match('/^[1-9][0-9]{0,18}$/D', $include)) $args['post__in'] = [(int)$include];
    $query = new WP_Query($args);
    $items = array_values(array_filter(array_map('orima_connector_media_item', $query->posts)));
    return new WP_REST_Response(['items' => $items, 'total' => (int)$query->found_posts, 'page' => $page], 200, ['Cache-Control' => 'private, no-store']);
}
