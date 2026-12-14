<?php
// Lightweight WordPress/Polylang harness; not a replacement for staging integration tests.
define('ABSPATH', __DIR__ . '/');
$GLOBALS['routes'] = [];
$GLOBALS['hooks'] = [];
$GLOBALS['registered_meta'] = [];
$GLOBALS['posts_fixture'] = [];
$GLOBALS['pll_relations'] = [];
$GLOBALS['pll_save_calls'] = [];
$GLOBALS['pll_set_calls'] = [];
$GLOBALS['pll_set_drop_lock_at'] = null;
$GLOBALS['page_link_change'] = null;
$GLOBALS['overlap_map'] = null;
$GLOBALS['overlap_result'] = null;
$GLOBALS['denied_edit_ids'] = [];
$GLOBALS['is_admin'] = true;
$GLOBALS['assertions'] = 0;
$GLOBALS['current_user_id'] = 1;
$GLOBALS['pll_languages'] = ['en', 'zh', 'ko', 'id', 'es', 'fr', 'vi', 'th', 'ja', 'ar', 'sw'];

class Test_WPDB {
    public $prefix = 'wp_';
    public $dbname = 'test_db';
    public $connection_id = 1;
    public $locks = [];
    public $force_busy = false;
    public $unsupported = false;
    public $drop_lock_during_save = false;
    public $force_owner_mismatch = false;
    public $get_row_calls = 0;
    public function prepare($query, ...$args) { return ['query' => $query, 'args' => $args]; }
    public function get_var($prepared) {
        if (!is_array($prepared) || !isset($prepared['query'])) return null;
        $name = $prepared['args'][0] ?? '';
        if (strpos($prepared['query'], 'GET_LOCK') !== false) {
            if ($this->unsupported) return null;
            $owner = $this->locks[$name] ?? null;
            if ($this->force_busy || (null !== $owner && $owner !== $this->connection_id)) return 0;
            $this->locks[$name] = $this->connection_id;
            return 1;
        }
        if (strpos($prepared['query'], 'RELEASE_LOCK') !== false) {
            if (!isset($this->locks[$name]) || $this->locks[$name] !== $this->connection_id) return 0;
            unset($this->locks[$name]);
            return 1;
        }
        return null;
    }
    public function get_row($prepared) {
        if ($this->unsupported || !is_array($prepared) || strpos($prepared['query'] ?? '', 'IS_USED_LOCK') === false) return null;
        $this->get_row_calls++;
        $row = (object) ['connection_id' => $this->connection_id];
        preg_match_all('/IS_USED_LOCK\\(%s\\) AS (lock_owner(?:_\\d+)?)/', $prepared['query'], $matches, PREG_SET_ORDER);
        foreach ($matches as $i => $match) {
            $name = $prepared['args'][$i] ?? '';
            $owner = $this->locks[$name] ?? 0;
            if ($owner && $this->force_owner_mismatch) $owner = 999;
            $row->{$match[1]} = $owner;
        }
        return $row;
    }
}
$GLOBALS['wpdb'] = new Test_WPDB();

class WP_Error {
    private $code;
    private $data;
    public function __construct($code, $message = '', $data = null) { $this->code = $code; $this->data = $data; }
    public function get_error_code() { return $this->code; }
    public function get_error_data() { return $this->data; }
}
class WP_REST_Response {
    public $data;
    public $status;
    public function __construct($data = null, $status = 200) { $this->data = $data; $this->status = $status; }
}
class Test_Request {
    private $params;
    public function __construct($params) { $this->params = $params; }
    public function get_param($key) { return $this->params[$key] ?? null; }
}

function add_action($hook, $callback, $priority = 10, $accepted_args = 1) { $GLOBALS['hooks'][$hook][] = [$callback, $priority, $accepted_args]; }
function add_filter($hook, $callback, $priority = 10, $accepted_args = 1) {}
function register_rest_route($namespace, $route, $args) { $GLOBALS['routes'][$namespace . $route] = $args; return true; }
function run_hook($hook, ...$args) { foreach ($GLOBALS['hooks'][$hook] ?? [] as [$callback]) $callback(...$args); }
function current_user_can($capability, $object_id = null) {
    if ('manage_options' === $capability) return $GLOBALS['is_admin'];
    if ('edit_post' === $capability) return !in_array((int) $object_id, $GLOBALS['denied_edit_ids'], true);
    return false;
}
function get_current_user_id() { return $GLOBALS['current_user_id']; }
function pll_languages_list($args = []) { return $GLOBALS['pll_languages']; }
function pll_default_language($field = 'slug') { return 'en'; }
function get_post($post_id) {
    if (!isset($GLOBALS['posts_fixture'][$post_id])) return null;
    $post = $GLOBALS['posts_fixture'][$post_id];
    return (object) ['ID' => (int) $post_id, 'post_type' => $post['post_type'] ?? 'post', 'post_status' => $post['status'] ?? 'draft'];
}
function get_post_status($post_id) { return $GLOBALS['posts_fixture'][$post_id]['status'] ?? false; }
function is_wp_error($value) { return $value instanceof WP_Error; }
function wp_get_post_status($post_id) { return $GLOBALS['posts_fixture'][$post_id]['status'] ?? false; }
function pll_get_post_language($post_id, $field = 'slug') { return $GLOBALS['posts_fixture'][$post_id]['lang'] ?? false; }
function pll_set_post_language($post_id, $language) {
    $GLOBALS['pll_set_calls'][] = [(int) $post_id, $language];
    $GLOBALS['posts_fixture'][$post_id]['lang'] = $language;
    if (is_array($GLOBALS['page_link_change']) && count($GLOBALS['pll_set_calls']) === $GLOBALS['page_link_change']['call']) {
        $change = $GLOBALS['page_link_change'];
        $GLOBALS['pll_relations'][$change['post_id']] = $change['relation'];
    }
    if (count($GLOBALS['pll_set_calls']) === $GLOBALS['pll_set_drop_lock_at']) $GLOBALS['wpdb']->locks = [];
}
function pll_get_post_translations($post_id) {
    if (isset($GLOBALS['pll_relations'][$post_id])) return $GLOBALS['pll_relations'][$post_id];
    $lang = pll_get_post_language($post_id, 'slug');
    return $lang ? [$lang => (int) $post_id] : [];
}
function pll_save_post_translations($translations) {
    $GLOBALS['pll_save_calls'][] = $translations;
    if (is_array($GLOBALS['overlap_map'])) {
        $overlap = $GLOBALS['overlap_map'];
        $GLOBALS['overlap_map'] = null;
        $original_connection = $GLOBALS['wpdb']->connection_id;
        $GLOBALS['wpdb']->connection_id = 2;
        $GLOBALS['overlap_result'] = Hermes_Polylang_Auto_Link::link_group(new Test_Request([
            'source_post_id' => $overlap['source_post_id'],
            'translations' => $overlap['translations'],
        ]));
        $GLOBALS['wpdb']->connection_id = $original_connection;
    }
    if ($GLOBALS['wpdb']->drop_lock_during_save) $GLOBALS['wpdb']->locks = [];
    foreach ($translations as $lang => $id) $GLOBALS['pll_relations'][$id] = $translations;
}
function assert_true($condition, $message) {
    $GLOBALS['assertions']++;
    if (!$condition) throw new RuntimeException($message);
}
function reset_fixtures() {
    $GLOBALS['posts_fixture'] = [];
    $GLOBALS['pll_relations'] = [];
    $GLOBALS['pll_save_calls'] = [];
    $GLOBALS['pll_set_calls'] = [];
    $GLOBALS['pll_set_drop_lock_at'] = null;
    $GLOBALS['page_link_change'] = null;
    $GLOBALS['overlap_map'] = null;
    $GLOBALS['overlap_result'] = null;
    $GLOBALS['denied_edit_ids'] = [];
    $GLOBALS['is_admin'] = true;
    $GLOBALS['current_user_id'] = 1;
    $GLOBALS['wpdb']->locks = [];
    $GLOBALS['wpdb']->force_busy = false;
    $GLOBALS['wpdb']->unsupported = false;
    $GLOBALS['wpdb']->drop_lock_during_save = false;
    $GLOBALS['wpdb']->force_owner_mismatch = false;
    $GLOBALS['wpdb']->get_row_calls = 0;
}
function add_post($id, $lang, $status = 'publish', $type = 'post') {
    $GLOBALS['posts_fixture'][$id] = ['status' => $status, 'lang' => $lang, 'post_type' => $type];
}
function complete_map($source_id) {
    $map = [];
    foreach ($GLOBALS['pll_languages'] as $offset => $lang) $map[$lang] = $source_id + $offset;
    ksort($map, SORT_STRING);
    return $map;
}
function add_complete_group($source_id, $draft_language = null) {
    $map = complete_map($source_id);
    foreach ($map as $lang => $id) add_post($id, $lang, $lang === $draft_language ? 'draft' : 'publish');
    return $map;
}
function add_complete_page_group($source_id, $initial_language = 'en') {
    $map = complete_map($source_id);
    foreach ($map as $id) add_post($id, $initial_language, 'publish', 'page');
    return $map;
}
function call_link($source_id, $translations) {
    return Hermes_Polylang_Auto_Link::link_group(new Test_Request([
        'source_post_id' => $source_id,
        'translations' => $translations,
    ]));
}
function call_link_page($source_id, $translations) {
    return Hermes_Polylang_Auto_Link::link_page_group(new Test_Request([
        'source_page_id' => $source_id,
        'translations' => $translations,
    ]));
}

require __DIR__ . '/../polylang-auto-linker.php';
run_hook('rest_api_init');
$route = $GLOBALS['routes']['hermes-polylang/v1/link'] ?? null;
assert_true(is_array($route) && 'POST' === $route['methods'], 'an authenticated POST link route must be registered');
$page_route = $GLOBALS['routes']['hermes-polylang/v1/link-page'] ?? null;
assert_true(is_array($page_route) && 'POST' === $page_route['methods'], 'an authenticated POST page-link route must be registered');
assert_true(isset($page_route['args']['source_page_id']) && isset($page_route['args']['translations']), 'page-link route must require a page ID and explicit language map');
assert_true(is_callable($page_route['callback']), 'page-link route must register a callable implementation');
assert_true(Hermes_Polylang_Auto_Link::authorize_request() === true, 'administrator may call the route');
$GLOBALS['is_admin'] = false;
assert_true(Hermes_Polylang_Auto_Link::authorize_request() === false, 'non-admin may not call the route');
$GLOBALS['is_admin'] = true;

reset_fixtures();
$page_map = add_complete_page_group(3101);
$response = call_link_page(3101, $page_map);
assert_true($response instanceof WP_REST_Response && 200 === $response->status, 'a complete published page group should link successfully');
assert_true($response->data['linked'] === true && $response->data['translations'] === $page_map, 'page response must echo the verified language-to-page map');
assert_true(count($GLOBALS['pll_save_calls']) === 1 && $GLOBALS['pll_save_calls'][0] === $page_map, 'the page route must save the explicit map through Polylang');
assert_true(count($GLOBALS['pll_set_calls']) === count($page_map) - 1, 'the page route must assign target languages for default-language singleton pages');
foreach ($page_map as $language => $page_id) {
    assert_true('page' === get_post($page_id)->post_type && $language === pll_get_post_language($page_id), 'each mapped page must have the requested language');
}
$response = call_link_page(3101, $page_map);
assert_true($response instanceof WP_REST_Response && true === $response->data['already_linked'], 'repeating the same page-link request must be idempotent');
assert_true(count($GLOBALS['pll_save_calls']) === 1 && count($GLOBALS['pll_set_calls']) === count($page_map) - 1, 'an idempotent request must not rewrite relations or languages');

reset_fixtures();
$page_map = add_complete_page_group(3151);
$GLOBALS['pll_set_drop_lock_at'] = 1;
$response = call_link_page(3151, $page_map);
assert_true($response instanceof WP_Error && 'hermes_pll_lock_lost' === $response->get_error_code(), 'lock loss during page language assignment must stop the request');
assert_true(count($GLOBALS['pll_set_calls']) === 1 && empty($GLOBALS['pll_save_calls']), 'the route must not continue assigning pages or link the group after losing its lock');

reset_fixtures();
$page_map = add_complete_page_group(3161);
$GLOBALS['page_link_change'] = [
    'call' => 1,
    'post_id' => $page_map['zh'],
    'relation' => ['zh' => $page_map['zh'], 'fr' => 9999],
];
$response = call_link_page(3161, $page_map);
assert_true($response instanceof WP_Error && 'hermes_pll_existing_group_conflict' === $response->get_error_code(), 'the route must detect an external translation-group edit made during language assignment');
assert_true(empty($GLOBALS['pll_save_calls']), 'the route must not overwrite an external translation-group edit');

reset_fixtures();
$page_map = add_complete_page_group(3201);
$GLOBALS['wpdb']->drop_lock_during_save = true;
$response = call_link_page(3201, $page_map);
assert_true($response instanceof WP_REST_Response && 200 === $response->status, 'a completed page group must be confirmed by readback if the database lock is lost during save');
assert_true($response->data['linked'] === true && $response->data['translations'] === $page_map && pll_get_post_translations($page_map['en']) === $page_map, 'readback must match the complete explicit page map');

reset_fixtures();
$page_map = add_complete_page_group(3301);
$wrong_type_id = 3401;
add_post($wrong_type_id, 'zh', 'publish', 'post');
$page_map['zh'] = $wrong_type_id;
$response = call_link_page(3301, $page_map);
assert_true($response instanceof WP_Error && 'hermes_pll_invalid_page' === $response->get_error_code(), 'the page route must reject a mapped standard post');
assert_true(empty($GLOBALS['pll_save_calls']) && empty($GLOBALS['pll_set_calls']), 'invalid page groups must not mutate language or translation state');

reset_fixtures();
$page_map = add_complete_page_group(3501);
$GLOBALS['pll_relations'][$page_map['zh']] = ['en' => 3499, 'zh' => $page_map['zh']];
$response = call_link_page(3501, $page_map);
assert_true($response instanceof WP_Error && 'hermes_pll_page_language_conflict' === $response->get_error_code(), 'the page route must not reassign a page already linked in a different language group');
assert_true(empty($GLOBALS['pll_save_calls']) && empty($GLOBALS['pll_set_calls']), 'a conflicting page group must fail before mutation');

reset_fixtures();
$page_map = add_complete_page_group(3601);
unset($page_map['zh']);
$response = call_link_page(3601, $page_map);
assert_true($response instanceof WP_Error && 'hermes_pll_incomplete_group' === $response->get_error_code(), 'the page route must require every configured language');

reset_fixtures();
$page_map = add_complete_page_group(3701);
$GLOBALS['denied_edit_ids'] = [$page_map['ja']];
$response = call_link_page(3701, $page_map);
assert_true($response instanceof WP_Error && 'hermes_pll_forbidden_page' === $response->get_error_code(), 'the caller must be able to edit every mapped page');
assert_true(empty($GLOBALS['pll_save_calls']) && empty($GLOBALS['pll_set_calls']), 'an edit-permission failure must happen before mutation');

reset_fixtures();
$page_map = add_complete_page_group(3801);
$GLOBALS['wpdb']->force_busy = true;
$response = call_link_page(3801, $page_map);
assert_true($response instanceof WP_Error && 'hermes_pll_group_busy' === $response->get_error_code(), 'a busy site lock must prevent page language or relation writes');
assert_true(empty($GLOBALS['pll_save_calls']) && empty($GLOBALS['pll_set_calls']), 'a busy page-link request must not mutate state');

reset_fixtures();
$page_map = add_complete_page_group(3901);
$GLOBALS['is_admin'] = false;
$response = call_link_page(3901, $page_map);
assert_true($response instanceof WP_Error && 'hermes_pll_forbidden' === $response->get_error_code(), 'a non-administrator must not link pages');
assert_true(empty($GLOBALS['pll_save_calls']) && empty($GLOBALS['pll_set_calls']), 'unauthorized page-link calls must not mutate state');

reset_fixtures();
$map = add_complete_group(1001);
$response = call_link(1001, $map);
assert_true($response instanceof WP_REST_Response && 200 === $response->status, 'a full valid group should return HTTP 200');
assert_true($response->data['linked'] === true && $response->data['translations'] === $map, 'response must echo the verified language-to-post map');
assert_true(count($GLOBALS['pll_save_calls']) === 1 && $GLOBALS['pll_save_calls'][0] === $map, 'the plugin must call Polylang with the explicit map');
assert_true($GLOBALS['wpdb']->get_row_calls === 2, 'a new translation group should check site-lock ownership only before and after save');
assert_true(empty($GLOBALS['wpdb']->locks), 'the site lock must release after successful linking');

$response = call_link(1001, $map);
assert_true($response instanceof WP_REST_Response && count($GLOBALS['pll_save_calls']) === 1, 'repeating the same request must be idempotent');

reset_fixtures();
$partial = ['en' => 1101, 'zh' => 1102];
add_post(1101, 'en'); add_post(1102, 'zh');
$response = call_link(1101, $partial);
assert_true($response instanceof WP_Error && 'hermes_pll_incomplete_group' === $response->get_error_code(), 'partial language maps must be rejected');

reset_fixtures();
$map = add_complete_group(1151);
$map['zh'] = true;
$response = call_link(1151, $map);
assert_true($response instanceof WP_Error && 'hermes_pll_invalid_post_id' === $response->get_error_code(), 'boolean IDs must not coerce into numeric post IDs');

reset_fixtures();
$map = add_complete_group(1161);
$map['zh'] = 1.0;
$response = call_link(1161, $map);
assert_true($response instanceof WP_Error && 'hermes_pll_invalid_post_id' === $response->get_error_code(), 'floating-point IDs must not coerce into numeric post IDs');

reset_fixtures();
$map = complete_map(1201);
foreach ($map as $lang => $id) add_post($id, $lang);
$response = call_link(9999, $map);
assert_true($response instanceof WP_Error && 'hermes_pll_invalid_source' === $response->get_error_code(), 'source ID must be the existing default-language post');

reset_fixtures();
$map = add_complete_group(1301, 'zh');
$response = call_link(1301, $map);
assert_true($response instanceof WP_Error && 'hermes_pll_unpublished_post' === $response->get_error_code(), 'all translations must be published before linking');

reset_fixtures();
$map = add_complete_group(1401);
$GLOBALS['posts_fixture'][1402]['lang'] = 'ko';
$response = call_link(1401, $map);
assert_true($response instanceof WP_Error && 'hermes_pll_language_mismatch' === $response->get_error_code(), 'post language must match the map key');

reset_fixtures();
$map = add_complete_group(1501);
$map['zh'] = $map['en'];
$response = call_link(1501, $map);
assert_true($response instanceof WP_Error && 'hermes_pll_duplicate_post' === $response->get_error_code(), 'the same post ID cannot represent two languages');

reset_fixtures();
$map = add_complete_group(9001);
add_post(9102, 'fr'); // outside the 9001 fixture group range
$GLOBALS['pll_relations'][9001] = ['en' => 9001, 'fr' => 9102];
$GLOBALS['pll_relations'][9102] = ['en' => 9001, 'fr' => 9102];
$response = call_link(9001, $map);
assert_true($response instanceof WP_Error && 'hermes_pll_existing_group_conflict' === $response->get_error_code(), 'the route must not overwrite an outside translation group');

reset_fixtures();
$map = add_complete_group(1701);
$GLOBALS['denied_edit_ids'] = [1702]; // fr member of the 1701 fixture group (stub ID)
$response = call_link(1701, $map);
assert_true($response instanceof WP_Error && 'hermes_pll_forbidden_post' === $response->get_error_code(), 'caller must be able to edit every member');

reset_fixtures();
$map = add_complete_group(1801);
$GLOBALS['is_admin'] = false;
$response = call_link(1801, $map);
assert_true($response instanceof WP_Error && 'hermes_pll_forbidden' === $response->get_error_code(), 'non-admin call must be rejected');

reset_fixtures();
$map = add_complete_group(1901);
$GLOBALS['wpdb']->force_busy = true;
$response = call_link(1901, $map);
assert_true($response instanceof WP_Error && 'hermes_pll_group_busy' === $response->get_error_code(), 'busy site lock must return a retryable conflict: ' . ($response instanceof WP_Error ? $response->get_error_code() : get_class($response)));
assert_true(count($GLOBALS['pll_save_calls']) === 0, 'busy lock must not write');

reset_fixtures();
$map_a = add_complete_group(9004);
$map_b = add_complete_group(2051);
$GLOBALS['overlap_map'] = ['source_post_id' => 2051, 'translations' => $map_b];
$response = call_link(9004, $map_a);
assert_true($response instanceof WP_REST_Response, 'first group should complete while holding the site linker lock');
assert_true($GLOBALS['overlap_result'] instanceof WP_Error && 'hermes_pll_group_busy' === $GLOBALS['overlap_result']->get_error_code(), 'the site lock must serialize even disjoint concurrent groups');
assert_true(count($GLOBALS['pll_save_calls']) === 1, 'a concurrent request must not save during another link operation');

reset_fixtures();
$map = add_complete_group(2001);
$GLOBALS['wpdb']->unsupported = true;
$response = call_link(2001, $map);
assert_true($response instanceof WP_Error && 'hermes_pll_lock_unavailable' === $response->get_error_code(), 'unsupported lock backend must fail closed');
assert_true(count($GLOBALS['pll_save_calls']) === 0, 'unsupported lock backend must not write');

reset_fixtures();
$map = add_complete_group(2101);
$GLOBALS['wpdb']->drop_lock_during_save = true;
$response = call_link(2101, $map);
assert_true($response instanceof WP_REST_Response && 200 === $response->status, 'a completed post group must be confirmed by readback if the database lock is lost during save');
assert_true($response->data['linked'] === true && $response->data['translations'] === $map && pll_get_post_translations($map['en']) === $map, 'post readback must match the complete explicit map');
assert_true(empty($GLOBALS['wpdb']->locks), 'lost connection must not retain a lock');

reset_fixtures();
$map_a = add_complete_group(9005);
$map_b = complete_map(2301);
$map_b['zh'] = $map_a['zh'];
ksort($map_b, SORT_STRING);
foreach ($map_b as $lang => $id) if ($id !== $map_a['zh']) add_post($id, $lang);
$GLOBALS['overlap_map'] = ['source_post_id' => 2301, 'translations' => $map_b];
$response = call_link(9005, $map_a);
assert_true($response instanceof WP_REST_Response, 'first complete group should succeed');
assert_true($GLOBALS['overlap_result'] instanceof WP_Error && 'hermes_pll_group_busy' === $GLOBALS['overlap_result']->get_error_code(), 'the site lock must serialize groups that share a post across separate connections');
assert_true(count($GLOBALS['pll_save_calls']) === 1, 'blocked overlapping group must not write a second relationship map');

reset_fixtures();
$map = add_complete_group(2401);
$GLOBALS['wpdb']->force_owner_mismatch = true;
$response = call_link(2401, $map);
assert_true($response instanceof WP_Error && 'hermes_pll_lock_lost' === $response->get_error_code(), 'failed batched ownership check must fail closed before writing');
assert_true(empty($GLOBALS['pll_save_calls']), 'ownership mismatch must not save a translation group');
assert_true(empty($GLOBALS['wpdb']->locks), 'locks held during an ownership mismatch must be released');

echo "PASS: {$GLOBALS['assertions']} assertions\n";
