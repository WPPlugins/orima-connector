<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/images.php';

// Page builder adapters edit one text slot inside a builder's own storage.
// Every adapter function here is pure so it can be tested without WordPress.
//   slots($post, $metadata)                               -> list of slots, or null when the data cannot be read
//   replace($post, $metadata, $slot, $expected, $value)   -> ['meta' => [key => value], 'post_content' => ?string],
//                                                            'conflict' or 'missing'
// caches: meta keys a write deletes so the builder rebuilds them. rendered
// (optional): the caches that hold rendered text, which a staged preview skips.

function orima_connector_builder_adapters() {
    return [
        'elementor' => [
            'name' => 'Elementor',
            'slots' => 'orima_connector_elementor_slots',
            'replace' => 'orima_connector_elementor_replace',
            // Render caches Elementor rebuilds from _elementor_data on the next view.
            'caches' => ['_elementor_css', '_elementor_element_cache', '_elementor_page_assets'],
            // Caches that hold rendered widget text. A preview of staged data
            // reads them as empty, so Elementor renders the staged widgets.
            'rendered' => ['_elementor_element_cache'],
        ],
        'gutenberg' => [
            'name' => 'Block editor',
            'slots' => 'orima_connector_gutenberg_slots',
            'replace' => 'orima_connector_gutenberg_replace',
            'caches' => [],
        ],
        'bricks' => [
            'name' => 'Bricks',
            'slots' => 'orima_connector_bricks_slots',
            'replace' => 'orima_connector_bricks_replace',
            // Bricks keeps no render cache in post meta; its CSS files don't hold text.
            'caches' => [],
        ],
        'divi' => [
            'name' => 'Divi',
            'slots' => 'orima_connector_divi_slots',
            'replace' => 'orima_connector_divi_replace',
            // Divi's static CSS (et-cache files, et_core_page_resource_* and the
            // _et_dynamic_cached_* meta) is built from module design settings and
            // shortcode names, not module text, so a text edit leaves it valid.
            'caches' => [],
        ],
    ];
}

function orima_connector_meta_value($metadata, $key) {
    foreach ($metadata as $row) if ($row['meta_key'] === $key) return (string)$row['meta_value'];
    return null;
}

// Page builders Orima recognizes, with the constant each defines when active.
// A page built with one that has no adapter is builder-managed and read-only.
function orima_connector_builder_signatures() {
    return [
        'elementor' => ['name' => 'Elementor', 'constant' => 'ELEMENTOR_VERSION'],
        'bricks' => ['name' => 'Bricks', 'constant' => 'BRICKS_VERSION'],
        'beaver' => ['name' => 'Beaver Builder', 'constant' => 'FL_BUILDER_VERSION'],
        'divi' => ['name' => 'Divi', 'constant' => 'ET_BUILDER_VERSION'],
        'wpbakery' => ['name' => 'WPBakery', 'constant' => 'WPB_VC_VERSION'],
        'oxygen' => ['name' => 'Oxygen', 'constant' => 'CT_VERSION'],
        'breakdance' => ['name' => 'Breakdance', 'constant' => '__BREAKDANCE_VERSION'],
    ];
}

// Meta keys that mark a page as built with each builder. Inventory reads only these.
function orima_connector_builder_meta_keys() {
    return ['_elementor_edit_mode', '_elementor_data', '_bricks_editor_mode', '_bricks_page_content_2', '_fl_builder_enabled',
        '_et_pb_use_builder', '_wpb_vc_js_status', 'ct_builder_shortcodes', '_ct_builder_json', '_breakdance_data'];
}

function orima_connector_meta_filled($metadata, $key) {
    $value = orima_connector_meta_value($metadata, $key);
    return $value !== null && !in_array(trim($value), ['', '[]', '{}', 'null', 'a:0:{}'], true);
}

function orima_connector_builder_detect($metadata) {
    if (orima_connector_meta_value($metadata, '_elementor_edit_mode') === 'builder' || orima_connector_meta_filled($metadata, '_elementor_data')) return 'elementor';
    if (orima_connector_meta_value($metadata, '_bricks_editor_mode') === 'bricks' || orima_connector_meta_filled($metadata, '_bricks_page_content_2')) return 'bricks';
    if (orima_connector_meta_value($metadata, '_fl_builder_enabled') === '1') return 'beaver';
    if (orima_connector_meta_value($metadata, '_et_pb_use_builder') === 'on') return 'divi';
    if (orima_connector_meta_value($metadata, '_wpb_vc_js_status') === 'true') return 'wpbakery';
    if (orima_connector_meta_filled($metadata, 'ct_builder_shortcodes') || orima_connector_meta_filled($metadata, '_ct_builder_json')) return 'oxygen';
    if (orima_connector_meta_filled($metadata, '_breakdance_data')) return 'breakdance';
    return null;
}

function orima_connector_builder_name($builder) {
    return orima_connector_builder_signatures()[$builder]['name'] ?? 'a page builder';
}

function orima_connector_builder_managed($metadata) {
    return orima_connector_builder_detect($metadata) !== null;
}

// How a page's text can be edited: one section at a time through an adapter,
// as one body (block editor or classic), or not at all.
// $divi5: post_content holds Divi 5 blocks, which are read-only.
function orima_connector_page_format($metadata, $blocks, $divi5 = false) {
    $builder = orima_connector_builder_detect($metadata);
    if ($divi5 && ($builder === null || $builder === 'divi')) return ['builder' => 'divi', 'editing' => 'read_only'];
    if ($builder !== null) return ['builder' => $builder, 'editing' => isset(orima_connector_builder_adapters()[$builder]) ? 'sections' : 'read_only'];
    return $blocks ? ['builder' => 'gutenberg', 'editing' => 'sections'] : ['builder' => 'classic', 'editing' => 'body'];
}

// $active: builder ids whose plugin or theme is active. $pages: rows with ID,
// post_type, post_title, post_status, blocks (bool), divi5 (bool, optional) and metadata.
function orima_connector_builder_inventory($active, $pages) {
    $list = [];
    $counts = [];
    foreach ($pages as $page) {
        $format = orima_connector_page_format($page['metadata'], $page['blocks'], !empty($page['divi5']));
        $counts[$format['builder']] = ($counts[$format['builder']] ?? 0) + 1;
        $list[] = ['id' => (int)$page['ID'], 'type' => $page['post_type'], 'title' => (string)$page['post_title'],
            'status' => $page['post_status']] + $format;
    }
    $builders = [];
    $names = ['gutenberg' => 'Block editor', 'classic' => 'Classic editor'];
    foreach (orima_connector_builder_signatures() as $id => $signature) $names[$id] = $signature['name'];
    foreach ($names as $id => $name) {
        $on = in_array($id, $active, true);
        if (!$on && empty($counts[$id])) continue;
        $builders[] = ['id' => $id, 'name' => $name, 'active' => $on, 'pages' => $counts[$id] ?? 0,
            'editing' => $id === 'classic' ? 'body' : (isset(orima_connector_builder_adapters()[$id]) ? 'sections' : 'read_only')];
    }
    return ['builders' => $builders, 'pages' => $list];
}

function orima_connector_parse_slot_field($field) {
    if (!is_string($field) || !preg_match('/^slot:([a-z]+):([A-Za-z0-9_.\/-]{1,160})$/D', $field, $match)) return null;
    return ['builder' => $match[1], 'slot' => $match[2]];
}

// A JSON reader that remembers where each string sits, so one value can be
// replaced while every other byte of the stored document stays as it was.
function orima_connector_json_scan($json) {
    if (!is_string($json)) return null;
    $pos = 0;
    try {
        $node = orima_connector_json_node($json, $pos, 0);
        $pos += strspn($json, " \t\n\r", $pos);
    } catch (UnexpectedValueException $error) {
        return null;
    }
    return $pos === strlen($json) ? $node : null;
}

function orima_connector_json_node($json, &$pos, $depth) {
    if ($depth > 256) throw new UnexpectedValueException();
    $pos += strspn($json, " \t\n\r", $pos);
    $char = $json[$pos] ?? '';
    if ($char === '"') {
        $start = $pos;
        $i = $pos + 1;
        while (true) {
            $i += strcspn($json, "\"\\", $i);
            if (!isset($json[$i])) throw new UnexpectedValueException();
            if ($json[$i] === '\\') { $i += 2; continue; }
            break;
        }
        $pos = $i + 1;
        $value = json_decode(substr($json, $start, $pos - $start));
        if (!is_string($value)) throw new UnexpectedValueException();
        return ['type' => 'string', 'value' => $value, 'start' => $start, 'end' => $pos];
    }
    if ($char === '{' || $char === '[') {
        $object = $char === '{';
        $items = [];
        $pos++;
        $pos += strspn($json, " \t\n\r", $pos);
        if (($json[$pos] ?? '') === ($object ? '}' : ']')) { $pos++; return ['type' => $object ? 'object' : 'array', 'items' => $items]; }
        while (true) {
            if ($object) {
                $key = orima_connector_json_node($json, $pos, $depth + 1);
                if ($key['type'] !== 'string') throw new UnexpectedValueException();
                $pos += strspn($json, " \t\n\r", $pos);
                if (($json[$pos] ?? '') !== ':') throw new UnexpectedValueException();
                $pos++;
                $items[$key['value']] = orima_connector_json_node($json, $pos, $depth + 1);
            } else {
                $items[] = orima_connector_json_node($json, $pos, $depth + 1);
            }
            $pos += strspn($json, " \t\n\r", $pos);
            $next = $json[$pos] ?? '';
            $pos++;
            if ($next === ',') continue;
            if ($next === ($object ? '}' : ']')) return ['type' => $object ? 'object' : 'array', 'items' => $items];
            throw new UnexpectedValueException();
        }
    }
    if (preg_match('/\G(?:-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][+-]?\d+)?|true|false|null)/', $json, $match, 0, $pos)) {
        $start = $pos;
        $pos += strlen($match[0]);
        return ['type' => 'scalar', 'value' => json_decode($match[0]), 'start' => $start, 'end' => $pos];
    }
    throw new UnexpectedValueException();
}

function orima_connector_json_get($node, $path) {
    foreach ($path as $key) {
        if (!in_array($node['type'] ?? null, ['object', 'array'], true) || !array_key_exists($key, $node['items'])) return null;
        $node = $node['items'][$key];
    }
    return $node;
}

// Widget settings Orima edits. Each entry is [kind, allows HTML].
function orima_connector_elementor_settings() {
    $box = ['title_text' => ['Heading', true], 'description_text' => ['Paragraph', true]];
    return [
        'heading' => ['title' => ['Heading', true]],
        'text-editor' => ['editor' => ['Paragraph', true]],
        'button' => ['text' => ['Button text', false]],
        'icon-box' => $box,
        'image-box' => $box,
        'call-to-action' => ['title' => ['Heading', true], 'description' => ['Paragraph', true]],
        'image' => ['image.alt' => ['Image alt', false]],
    ];
}

// Slots keyed by slot id, with the byte offsets of their JSON strings.
function orima_connector_elementor_slot_map($json) {
    $tree = orima_connector_json_scan($json);
    if (!$tree || $tree['type'] !== 'array') return null;
    $known = orima_connector_elementor_settings();
    $slots = [];
    $seen = [];
    $walk = function ($elements) use (&$walk, &$slots, &$seen, $known) {
        foreach ($elements as $element) {
            if ($element['type'] !== 'object') continue;
            $id = orima_connector_json_get($element, ['id']);
            if (!$id || $id['type'] !== 'string' || !preg_match('/^[A-Za-z0-9]{1,64}$/D', $id['value'])) continue;
            $id = $id['value'];
            $seen[$id] = ($seen[$id] ?? 0) + 1;
            $type = orima_connector_json_get($element, ['elType']);
            $widget = orima_connector_json_get($element, ['widgetType']);
            $template = orima_connector_json_get($element, ['templateID']);
            if (($type['value'] ?? null) === 'widget') {
                // Global widgets and unknown widget types are left alone.
                if ($template || ($widget['type'] ?? null) !== 'string' || !isset($known[$widget['value']])) continue;
                foreach ($known[$widget['value']] as $setting => [$kind, $html]) {
                    $path = explode('.', $setting);
                    if (orima_connector_json_get($element, ['settings', '__dynamic__', $path[0]])) continue;
                    $node = orima_connector_json_get($element, array_merge(['settings'], $path));
                    if (($node['type'] ?? null) !== 'string' || trim($node['value']) === '') continue;
                    $slots[$id . '.' . $setting] = ['element' => $id, 'kind' => $kind, 'html' => $html,
                        'value' => $node['value'], 'start' => $node['start'], 'end' => $node['end']];
                }
                continue;
            }
            $children = orima_connector_json_get($element, ['elements']);
            if (($children['type'] ?? null) === 'array') $walk($children['items']);
        }
    };
    $walk($tree['items']);
    // An element id that appears twice cannot name one slot.
    return array_filter($slots, function ($slot) use ($seen) { return $seen[$slot['element']] === 1; });
}

function orima_connector_elementor_slots($post, $metadata) {
    $json = orima_connector_meta_value($metadata, '_elementor_data');
    $map = $json === null ? null : orima_connector_elementor_slot_map($json);
    if ($map === null) return null;
    $slots = [];
    foreach ($map as $id => $slot) {
        $slots[] = ['id' => $id, 'element' => $slot['element'], 'kind' => $slot['kind'], 'label' => $slot['kind'],
            'html' => $slot['html'], 'value' => $slot['value']];
    }
    return $slots;
}

function orima_connector_elementor_replace($post, $metadata, $slot_id, $expected, $value) {
    $json = orima_connector_meta_value($metadata, '_elementor_data');
    $map = $json === null ? null : orima_connector_elementor_slot_map($json);
    if (!$map || !isset($map[$slot_id])) return 'missing';
    $slot = $map[$slot_id];
    if ($slot['value'] !== $expected) return 'conflict';
    // Match Elementor's own wp_json_encode() output for the new string.
    $encoded = json_encode($value);
    if (!is_string($encoded)) return 'conflict';
    $result = ['meta' => ['_elementor_data' => substr($json, 0, $slot['start']) . $encoded . substr($json, $slot['end'])], 'post_content' => null];
    // Elementor mirrors its text into post_content for search and feeds. Keep
    // that copy in step when the old text appears there exactly once.
    $content = (string)($post['post_content'] ?? '');
    if ($expected !== '' && substr_count($content, $expected) === 1) $result['post_content'] = str_replace($expected, $value, $content);
    return $result;
}

// Element settings Orima edits in Bricks. Each entry is [slot suffix, kind, allows HTML].
function orima_connector_bricks_settings() {
    return [
        'heading' => ['text' => ['text', 'Heading', true]],
        'text' => ['text' => ['text', 'Paragraph', true]],
        'text-basic' => ['text' => ['text', 'Paragraph', true]],
        'button' => ['text' => ['text', 'Button text', false]],
        'icon-box' => ['content' => ['content', 'Paragraph', true]],
        'image' => ['altText' => ['image.alt', 'Image alt', false]],
    ];
}

function orima_connector_bricks_plain($value) {
    if (is_object($value)) return false;
    if (is_array($value)) { foreach ($value as $item) if (!orima_connector_bricks_plain($item)) return false; }
    return true;
}

// Bricks stores its elements as one serialized PHP array, a flat list in page
// order. The document is only edited when serializing it again gives back the
// stored bytes, so a write changes the chosen string and nothing else.
function orima_connector_bricks_document($metadata) {
    $raw = orima_connector_meta_value($metadata, '_bricks_page_content_2');
    if ($raw === null || !preg_match('/^a:\d+:\{/', $raw)) return null;
    $elements = @unserialize($raw, ['allowed_classes' => false]);
    if (!is_array($elements) || array_values($elements) !== $elements || !orima_connector_bricks_plain($elements) || serialize($elements) !== $raw) return null;
    return $elements;
}

// Slots keyed by slot id, with the element's index in the stored list.
function orima_connector_bricks_slot_map($elements) {
    $known = orima_connector_bricks_settings();
    $seen = [];
    foreach ($elements as $element) if (is_array($element) && is_string($element['id'] ?? null)) $seen[$element['id']] = ($seen[$element['id']] ?? 0) + 1;
    $slots = [];
    foreach ($elements as $index => $element) {
        if (!is_array($element)) continue;
        $id = $element['id'] ?? null;
        $name = $element['name'] ?? null;
        // Global elements and component instances keep their settings elsewhere.
        if (!is_string($id) || !preg_match('/^[A-Za-z0-9]{1,64}$/D', $id) || $seen[$id] !== 1 || isset($element['global']) || isset($element['cid'])) continue;
        if (!is_string($name) || !isset($known[$name]) || !is_array($element['settings'] ?? null)) continue;
        foreach ($known[$name] as $setting => [$suffix, $kind, $html]) {
            $value = $element['settings'][$setting] ?? null;
            if (!is_string($value) || trim($value) === '') continue;
            // Dynamic data tags such as {post_title} are filled in when the page renders.
            if (preg_match('/\{[a-z_][^{}\s]*\}/i', $value)) continue;
            $slots[$id . '.' . $suffix] = ['element' => $id, 'index' => $index, 'setting' => $setting, 'kind' => $kind, 'html' => $html, 'value' => $value];
        }
    }
    return $slots;
}

function orima_connector_bricks_slots($post, $metadata) {
    $elements = orima_connector_bricks_document($metadata);
    if ($elements === null) return null;
    $slots = [];
    foreach (orima_connector_bricks_slot_map($elements) as $id => $slot) {
        $slots[] = ['id' => $id, 'element' => $slot['element'], 'kind' => $slot['kind'], 'label' => $slot['kind'],
            'html' => $slot['html'], 'value' => $slot['value']];
    }
    return $slots;
}

function orima_connector_bricks_replace($post, $metadata, $slot_id, $expected, $value) {
    $elements = orima_connector_bricks_document($metadata);
    $map = $elements === null ? null : orima_connector_bricks_slot_map($elements);
    if (!$map || !isset($map[$slot_id])) return 'missing';
    $slot = $map[$slot_id];
    if ($slot['value'] !== $expected) return 'conflict';
    $elements[$slot['index']]['settings'][$slot['setting']] = $value;
    $result = ['meta' => ['_bricks_page_content_2' => serialize($elements)], 'post_content' => null];
    // Keep a text copy in post_content in step when the old text appears there exactly once.
    $content = (string)($post['post_content'] ?? '');
    if ($expected !== '' && substr_count($content, $expected) === 1) $result['post_content'] = str_replace($expected, $value, $content);
    return $result;
}

// Divi 4 saves a layout as et_pb_* shortcodes in post_content, sometimes wrapped
// in a wp:divi/placeholder block. Divi 5 saves blocks such as wp:divi/section
// with nested JSON settings per breakpoint and state; those pages are read-only.
function orima_connector_divi5_layout($content) {
    return strpos(str_replace('<!-- wp:divi/placeholder', '', (string)$content), '<!-- wp:divi/') !== false;
}

// Module settings Orima edits in Divi 4. Each entry is [slot suffix, kind,
// allows HTML]; the '' key is the module body between its opening and closing tag.
function orima_connector_divi_modules() {
    return [
        'et_pb_text' => ['' => ['text', 'Paragraph', true]],
        'et_pb_button' => ['button_text' => ['button_text', 'Button text', false]],
        'et_pb_blurb' => ['title' => ['title', 'Heading', false], '' => ['text', 'Paragraph', true]],
        'et_pb_image' => ['alt' => ['image.alt', 'Image alt', false]],
        'et_pb_heading' => ['title' => ['title', 'Heading', false]],
    ];
}

// Divi writes ", [, \ and ] in attribute values as %22, %91, %92 and %93, so
// they can't end the attribute or the shortcode.
function orima_connector_divi_decode($raw) {
    return strtr($raw, ['%22' => '"', '%91' => '[', '%92' => '\\', '%93' => ']']);
}

function orima_connector_divi_encode($value) {
    return strtr($value, ['"' => '%22', '[' => '%91', '\\' => '%92', ']' => '%93']);
}

// name="value" pairs with the byte offset of each value, or null when the
// attributes use any other form.
function orima_connector_divi_attributes($text, $offset) {
    $attributes = [];
    $pos = 0;
    while (preg_match('/\G\s+([a-z0-9_-]+)="([^"]*)"/', $text, $match, PREG_OFFSET_CAPTURE, $pos)) {
        if (isset($attributes[$match[1][0]])) return null;
        $attributes[$match[1][0]] = [$match[2][0], $offset + $match[2][1]];
        $pos = $match[0][1] + strlen($match[0][0]);
    }
    return trim(substr($text, $pos)) === '' ? $attributes : null;
}

// Slots keyed by slot id, with the byte offsets of their text in post_content.
// A slot is named by its shortcode's position, like a block, so a module added
// or moved in Divi makes the expected value check fail.
function orima_connector_divi_slot_map($content) {
    if (orima_connector_divi5_layout($content)) return null;
    // The tag grammar of WordPress's shortcode parser, for Divi's tags only.
    $pattern = '/\[(?:\/(et_pb_[a-z0-9_]+)|(et_pb_[a-z0-9_]+)(?![\w-])([^\]\/]*(?:\/(?!\])[^\]\/]*)*?)(\/)?)\]/';
    if (!preg_match_all($pattern, $content, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL)) return null;
    $known = orima_connector_divi_modules();
    $map = [];
    $stack = [];
    $unmatched = [];
    $index = 0;
    foreach ($found as $match) {
        $start = $match[0][1];
        $end = $start + strlen($match[0][0]);
        // [[et_pb_text]] is an escaped shortcode that prints as text.
        if ($start > 0 && $content[$start - 1] === '[') return null;
        if ($match[1][0] !== null) {
            $at = null;
            for ($i = count($stack) - 1; $i >= 0; $i--) if ($stack[$i]['name'] === $match[1][0]) { $at = $i; break; }
            // A closing tag without an opening tag prints as text.
            if ($at === null) continue;
            while (count($stack) > $at + 1) $unmatched[] = array_pop($stack);
            orima_connector_divi_leaf($map, array_pop($stack), $content, $start, $known);
            continue;
        }
        $index++;
        $parent = $stack ? $stack[count($stack) - 1] : null;
        $attributes = orima_connector_divi_attributes($match[3][0], $match[3][1]);
        $module = ['name' => $match[2][0], 'index' => $index, 'start' => $start, 'end' => $end, 'attributes' => $attributes,
            // Global modules keep their settings in the Divi library, for the module and everything inside it.
            'global' => ($parent['global'] ?? false) || isset($attributes['global_module']) || isset($attributes['global_parent']),
            'nested' => in_array($match[2][0], array_column($stack, 'name'), true)];
        if ($match[4][0] !== null) orima_connector_divi_leaf($map, $module, $content, $end, $known);
        else $stack[] = $module;
    }
    $unmatched = array_merge($unmatched, $stack);
    // WordPress pairs an unclosed opening tag with the next closing tag of that
    // name, so later modules of the same name can't be told apart.
    return array_filter($map, function ($slot) use ($unmatched) {
        foreach ($unmatched as $open) if ($open['name'] === $slot['name'] && $open['start'] < $slot['tag']) return false;
        return true;
    });
}

function orima_connector_divi_leaf(&$map, $module, $content, $close, $known) {
    if ($module['global'] || $module['nested'] || $module['attributes'] === null || !isset($known[$module['name']])) return;
    $element = 'm' . $module['index'];
    foreach ($known[$module['name']] as $attribute => [$suffix, $kind, $html]) {
        if ($attribute === '') {
            $start = $module['end'];
            $raw = (string)substr($content, $start, $close - $start);
            // A body with other shortcodes in it is not one piece of text.
            if ($close <= $start || strpbrk($raw, '[]') !== false || trim(wp_strip_all_tags($raw)) === '') continue;
            $value = $raw;
        } else {
            if (!isset($module['attributes'][$attribute])) continue;
            [$raw, $start] = $module['attributes'][$attribute];
            $value = orima_connector_divi_decode($raw);
            // WordPress unescapes backslashes in attributes and blanks ones with
            // unclosed tags, so only values Divi itself would write are edited.
            if (orima_connector_divi_encode($value) !== $raw || strpos($raw, '<') !== false || trim($value) === '') continue;
        }
        // Dynamic content is filled in when the page renders.
        if (strpos($raw, '@ET-DC@') !== false) continue;
        $map[$element . '.' . $suffix] = ['element' => $element, 'name' => $module['name'], 'tag' => $module['start'], 'kind' => $kind,
            'html' => $html, 'attribute' => $attribute !== '', 'value' => $value, 'start' => $start, 'end' => $start + strlen($raw)];
    }
}

function orima_connector_divi_slots($post, $metadata) {
    $map = orima_connector_divi_slot_map((string)($post['post_content'] ?? ''));
    if ($map === null) return null;
    $slots = [];
    foreach ($map as $id => $slot) {
        $slots[] = ['id' => $id, 'element' => $slot['element'], 'kind' => $slot['kind'], 'label' => $slot['kind'],
            'html' => $slot['html'], 'value' => $slot['value']];
    }
    return $slots;
}

function orima_connector_divi_replace($post, $metadata, $slot_id, $expected, $value) {
    $content = (string)($post['post_content'] ?? '');
    $map = orima_connector_divi_slot_map($content);
    if (!$map || !isset($map[$slot_id])) return 'missing';
    $slot = $map[$slot_id];
    if ($slot['value'] !== $expected) return 'conflict';
    if ($slot['attribute']) {
        $stored = orima_connector_divi_encode($value);
        // Text that already contains Divi's codes would read back differently.
        if (orima_connector_divi_decode($stored) !== $value || strpos($value, '<') !== false) return 'conflict';
    } else {
        // Brackets would open or close shortcodes; a comment could end the placeholder block.
        if (strpbrk($value, '[]') !== false || strpos($value, '<!--') !== false) return 'conflict';
        $stored = $value;
    }
    return ['meta' => [], 'post_content' => substr($content, 0, $slot['start']) . $stored . substr($content, $slot['end'])];
}

// The adapter that owns a page's sections: its page builder, else the block
// editor when post_content holds blocks.
function orima_connector_slot_builder($post, $metadata) {
    $builder = orima_connector_builder_detect($metadata);
    if ($builder !== null) return $builder;
    $content = (string)($post['post_content'] ?? '');
    if (orima_connector_divi5_layout($content)) return 'divi';
    return strpos($content, '<!-- wp:') !== false ? 'gutenberg' : null;
}

function orima_connector_builder_slot($post, $metadata, $builder, $slot_id) {
    $adapters = orima_connector_builder_adapters();
    if (!isset($adapters[$builder]) || orima_connector_slot_builder($post, $metadata) !== $builder) return null;
    $slots = orima_connector_page_slots($builder, $post, $metadata);
    foreach ($slots ?? [] as $slot) if ($slot['id'] === $slot_id) return $slot;
    return null;
}

function orima_connector_active_builders() {
    $active = class_exists('Classic_Editor') ? ['classic'] : ['gutenberg'];
    foreach (orima_connector_builder_signatures() as $id => $signature) if (defined($signature['constant'])) $active[] = $id;
    return $active;
}

// The builder behind each of the 100 most recently changed pages and posts the user can edit.
function orima_connector_builder_inventory_response() {
    global $wpdb;
    // Same test as orima_connector_divi5_layout().
    $rows = $wpdb->get_results("SELECT ID, post_type, post_title, post_status, post_content LIKE '%<!-- wp:%' AS blocks,
        REPLACE(post_content, '<!-- wp:divi/placeholder', '') LIKE '%<!-- wp:divi/%' AS divi5 FROM {$wpdb->posts}
        WHERE post_type IN ('page', 'post') AND post_status IN ('publish', 'future', 'draft', 'pending', 'private')
        ORDER BY post_modified_gmt DESC LIMIT 100", ARRAY_A);
    if ($wpdb->last_error) return new WP_Error('orima_builders_unavailable', 'WordPress could not list its pages.', ['status' => 503]);
    $rows = array_values(array_filter($rows, function ($row) { return current_user_can('edit_post', (int)$row['ID']); }));
    $metadata = [];
    if ($rows) {
        $ids = array_map('intval', array_column($rows, 'ID'));
        $keys = orima_connector_builder_meta_keys();
        $id_marks = implode(',', array_fill(0, count($ids), '%d'));
        $key_marks = implode(',', array_fill(0, count($keys), '%s'));
        // The first 64 bytes are enough to tell an empty builder document from a real one.
        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- only %d and %s placeholders are interpolated.
        $meta = $wpdb->get_results($wpdb->prepare("SELECT post_id, meta_key, LEFT(meta_value, 64) AS meta_value FROM {$wpdb->postmeta}
            WHERE post_id IN ($id_marks) AND meta_key IN ($key_marks) ORDER BY meta_id", array_merge($ids, $keys)), ARRAY_A);
        if ($wpdb->last_error) return new WP_Error('orima_builders_unavailable', 'WordPress could not list its pages.', ['status' => 503]);
        foreach ($meta as $row) $metadata[(int)$row['post_id']][] = ['meta_key' => $row['meta_key'], 'meta_value' => $row['meta_value']];
    }
    $pages = array_map(function ($row) use ($metadata) {
        return ['metadata' => $metadata[(int)$row['ID']] ?? [], 'blocks' => (bool)$row['blocks'], 'divi5' => (bool)$row['divi5']] + $row;
    }, $rows);
    return new WP_REST_Response(orima_connector_builder_inventory(orima_connector_active_builders(), $pages), 200, ['Cache-Control' => 'private, no-store']);
}

// The block editor stores blocks in post_content between <!-- wp:name {attrs} -->
// and <!-- /wp:name --> comments. A slot is named by its block's position, so a
// block inserted or moved in WordPress makes the expected value check fail.
function orima_connector_gutenberg_slot_map($content) {
    // The delimiter grammar of WordPress's own block parser.
    $pattern = '/<!--\s+(\/)?wp:([a-z][a-z0-9_-]*\/)?([a-z][a-z0-9_-]*)\s+({(?:(?:[^}]+|}+(?=})|(?!}\s+\/?-->).)*+)?}\s+)?(\/)?-->/s';
    $count = preg_match_all($pattern, $content, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
    if (!$count) return null;
    $map = [];
    $stack = [];
    $index = 0;
    foreach ($found as $match) {
        $name = ($match[2][0] ?? 'core/') . $match[3][0];
        $start = $match[0][1];
        $end = $start + strlen($match[0][0]);
        if ($match[1][0] !== null) {
            $open = array_pop($stack);
            if (!$open || $open['name'] !== $name) return null;
            if (!$open['parent']) orima_connector_gutenberg_leaf($map, $open, substr($content, $open['end'], $start - $open['end']), $open['end']);
            if ($stack) $stack[count($stack) - 1]['parent'] = true;
            continue;
        }
        $index++;
        if ($stack) $stack[count($stack) - 1]['parent'] = true;
        if (($match[5][0] ?? null) !== null) continue;
        $stack[] = ['name' => $name, 'index' => $index, 'attrs' => (string)($match[4][0] ?? ''), 'end' => $end, 'parent' => false];
    }
    return $stack ? null : $map;
}

function orima_connector_gutenberg_leaf(&$map, $block, $html, $offset) {
    // Bound blocks show values from post meta or another source, not this markup.
    if (strpos($block['attrs'], '"bindings"') !== false) return;
    $element = 'b' . $block['index'];
    $text = [
        'core/heading' => ['Heading', '/^\s*<(h[1-6])\b[^>]*>(.*)<\/\1>\s*$/s', true],
        'core/paragraph' => ['Paragraph', '/^\s*<(p)\b[^>]*>(.*)<\/p>\s*$/s', true],
        'core/button' => ['Button text', '/^\s*<div\b[^>]*>\s*<(a|button)\b[^>]*>([^<]*)<\/\1>\s*<\/div>\s*$/s', false],
    ];
    if (isset($text[$block['name']])) {
        [$kind, $pattern, $markup] = $text[$block['name']];
        if (!preg_match($pattern, $html, $match, PREG_OFFSET_CAPTURE) || trim(wp_strip_all_tags($match[2][0])) === '') return;
        $raw = $match[2][0];
        $map[$element . '.text'] = ['element' => $element, 'kind' => $kind, 'html' => $markup, 'attribute' => false,
            'value' => $markup ? $raw : html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'start' => $offset + $match[2][1], 'end' => $offset + $match[2][1] + strlen($raw)];
    } elseif ($block['name'] === 'core/image') {
        if (preg_match_all('/<img\b[^>]*>/i', $html, $images, PREG_OFFSET_CAPTURE) !== 1) return;
        $tag = $images[0][0][0];
        if (!preg_match('/\salt="([^"]*)"/', $tag, $alt, PREG_OFFSET_CAPTURE)) return;
        $start = $offset + $images[0][0][1] + $alt[1][1];
        $map[$element . '.image.alt'] = ['element' => $element, 'kind' => 'Image alt', 'html' => false, 'attribute' => true,
            'value' => html_entity_decode($alt[1][0], ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'start' => $start, 'end' => $start + strlen($alt[1][0])];
    }
}

function orima_connector_gutenberg_slots($post, $metadata) {
    $map = orima_connector_gutenberg_slot_map((string)($post['post_content'] ?? ''));
    if ($map === null) return null;
    $slots = [];
    foreach ($map as $id => $slot) {
        $slots[] = ['id' => $id, 'element' => $slot['element'], 'kind' => $slot['kind'], 'label' => $slot['kind'],
            'html' => $slot['html'], 'value' => $slot['value']];
    }
    return $slots;
}

function orima_connector_gutenberg_replace($post, $metadata, $slot_id, $expected, $value) {
    $content = (string)($post['post_content'] ?? '');
    $map = orima_connector_gutenberg_slot_map($content);
    if (!$map || !isset($map[$slot_id])) return 'missing';
    $slot = $map[$slot_id];
    if ($slot['value'] !== $expected) return 'conflict';
    // Inline markup only, so the new text cannot close its block or open another.
    if ($slot['html'] && preg_match('/<!--|<\/?(?:p|h[1-6]|div|figure|section|article|ul|ol|li|table|blockquote|pre|hr)\b/i', $value)) return 'conflict';
    $stored = $slot['html'] ? $value : htmlspecialchars($value, $slot['attribute'] ? ENT_QUOTES : ENT_NOQUOTES, 'UTF-8');
    return ['meta' => [], 'post_content' => substr($content, 0, $slot['start']) . $stored . substr($content, $slot['end'])];
}
