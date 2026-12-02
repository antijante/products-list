<?php

namespace Antijante\ProductsList\Mcp;

use Antijante\ProductsList\Actions\Action;
use Antijante\ProductsList\Bootstrap;
use Antijante\ProductsList\ListMode;
use Antijante\ProductsList\Log\BatchState;
use Antijante\ProductsList\Log\Logger;
use Antijante\ProductsList\Log\Recorder;
use Antijante\ProductsList\Log\Revert;
use Antijante\ProductsList\Plugin;
use Antijante\ProductsList\Registry;
use Antijante\ProductsList\Rest\ActionsController;
use Antijante\ProductsList\Rest\Concurrency;
use Antijante\ProductsList\Rest\Saves;
use Antijante\ProductsList\Rest\VariationsBatchController;
use WP_Error;
use WP_REST_Request;

/**
 * What the abilities do, as a client of the plugin's own REST routes.
 *
 * Every write is dispatched (`rest_do_request`) to the route the Catalog
 * app writes through, with the headers the app sends: list mode, a batch
 * id and the source `mcp`. So a write gets the same permission checks,
 * concurrency guard, extension save hooks (`antijante_products_list/save`),
 * change log and undo as an edit made on the Catalog page, and nothing
 * here writes a product itself. Reads of the log go through the log
 * routes. The previews read the stored values with the log's own reader
 * (`Recorder::snapshot()`), which is what the log compares a save against.
 *
 * A call that is refused (an unknown field, an id that is not a product,
 * one the user may not edit, more ids than the cap) is refused whole,
 * before anything is dispatched.
 */
final class Operations
{
    public const SOURCE = 'mcp';

    /**
     * Ids one call takes at most. One call is then one wc/v3 batch request
     * (WooCommerce's batch limit, 100), one page of the list (100) and one
     * revert chunk (`Revert::CHUNK`, 100), so undo-batch can put back any
     * batch the abilities made in one call. `maxIds()` follows sites that
     * lower any of these.
     */
    public const MAX_IDS = 100;

    /** Run-action names and the action handler plus args behind each. Never `delete`. */
    public const ACTIONS = [
        'publish' => ['publish', []],
        'draft' => ['draft', []],
        'feature' => ['feature', ['featured' => true]],
        'unfeature' => ['feature', ['featured' => false]],
        'duplicate' => ['duplicate', []],
        'trash' => ['trash', []],
        'restore' => ['restore', []],
    ];

    /** Query params the list's filters may not set: paging and the response shape are the ability's. */
    public const RESERVED_FILTER_KEYS = ['page', 'per_page', 'offset', '_fields', '_embed', '_envelope', '_locale', '_method', 'context'];

    /** wc/v3 keys an edit may not carry: the object's identity and kind are not edits. */
    public const RESERVED_CHANGE_KEYS = ['type', 'date_created', 'date_created_gmt'];

    public static function maxIds(): int
    {
        return self::limit([
            (int) apply_filters('woocommerce_rest_batch_items_limit', VariationsBatchController::LIMIT, 'products'),
            (int) apply_filters('woocommerce_rest_batch_items_limit', VariationsBatchController::LIMIT, 'variations'),
            Revert::chunk(),
            Bootstrap::PER_PAGE_MAX,
        ]);
    }

    /**
     * The smallest of the caps, at most MAX_IDS and at least 1. Pure.
     *
     * @param  array<int, int>  $caps
     */
    public static function limit(array $caps): int
    {
        return max(1, min(self::MAX_IDS, ...array_map('intval', $caps ?: [self::MAX_IDS])));
    }

    /**
     * Turn the ability's `changes` into one wc/v3 item body. A key is a
     * wc/v3 product key (`Recorder::CORE_KEYS`, `inventory_delta`), a
     * top-level key an extension writes under (`Saves::writeKeys()`, such
     * as `i18n`), or the id of an editable declared field (Registry), which
     * is written at its `writePath` as the Catalog's quick edit does. Pure:
     * the keys and fields are passed in.
     *
     * @param  array<string, mixed>  $changes
     * @param  array<int, string>  $writeKeys
     * @param  array<int, array<string, mixed>>  $fields  normalised field definitions
     * @return array{ok: true, body: array<string, mixed>}|array{ok: false, code: string, message: string, allowed: array<int, string>}
     */
    public static function body(array $changes, array $writeKeys, array $fields): array
    {
        $core = array_values(array_diff(array_merge(Recorder::CORE_KEYS, [Recorder::INVENTORY_DELTA]), self::RESERVED_CHANGE_KEYS));
        $byId = [];

        foreach ($fields as $field) {
            if (! empty($field['editable']) && isset($field['id'])) {
                $byId[(string) $field['id']] = $field;
            }
        }

        $allowed = array_values(array_unique(array_merge($core, $writeKeys, array_keys($byId))));
        $body = [];
        $unknown = [];

        if ($changes === []) {
            return ['ok' => false, 'code' => 'wc_products_list_no_changes', 'message' => 'No changes given.', 'allowed' => $allowed];
        }

        foreach ($changes as $key => $value) {
            $key = (string) $key;

            if (in_array($key, $core, true) || in_array($key, $writeKeys, true)) {
                $body = self::merge($body, [$key => $value]);

                continue;
            }

            if (isset($byId[$key])) {
                $path = (string) ($byId[$key]['writePath'] ?? '') ?: (string) ($byId[$key]['path'] ?? $key);
                $body = self::merge($body, self::nest(explode('.', $path), $value));

                continue;
            }

            $unknown[] = $key;
        }

        if ($unknown !== []) {
            return [
                'ok' => false,
                'code' => 'wc_products_list_unknown_field',
                'message' => sprintf('Not a field the Catalog edits: %s.', implode(', ', $unknown)),
                'allowed' => $allowed,
            ];
        }

        return ['ok' => true, 'body' => $body];
    }

    /**
     * The list's query params from the ability's `filters`: a key (or the
     * part before `[`, as in `antijante_i18n[lang]`) must be one the
     * products route takes or a declared filter sends. Pure.
     *
     * @param  array<string, mixed>  $filters
     * @param  array<int, string>  $allowed
     * @return array{ok: true, params: array<string, mixed>}|array{ok: false, code: string, message: string, allowed: array<int, string>}
     */
    public static function filterParams(array $filters, array $allowed): array
    {
        $allowed = array_values(array_diff($allowed, self::RESERVED_FILTER_KEYS));
        $params = [];
        $unknown = [];

        foreach ($filters as $key => $value) {
            $key = (string) $key;
            $top = explode('[', $key, 2)[0];

            if (! in_array($top, $allowed, true)) {
                $unknown[] = $key;

                continue;
            }

            if ($top !== $key && preg_match_all('/\[([^\]]*)\]/', $key, $matches) > 0) {
                // `antijante_i18n[lang]` as PHP would parse the query string.
                $params = self::merge($params, self::nest(array_merge([$top], $matches[1]), $value));
            } else {
                $params = self::merge($params, [$key => $value]);
            }
        }

        if ($unknown !== []) {
            return ['ok' => false, 'code' => 'wc_products_list_unknown_filter', 'message' => sprintf('Not a filter of the list: %s.', implode(', ', $unknown)), 'allowed' => $allowed];
        }

        return ['ok' => true, 'params' => $params];
    }

    /**
     * @param  array<int, string>  $segments
     * @return array<string, mixed>
     */
    private static function nest(array $segments, mixed $value): array
    {
        foreach (array_reverse($segments) as $segment) {
            $value = [$segment => $value];
        }

        return $value;
    }

    /**
     * Deep merge of nested string-keyed arrays; a list or scalar on the
     * right replaces what is on the left.
     *
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     * @return array<string, mixed>
     */
    private static function merge(array $a, array $b): array
    {
        foreach ($b as $key => $value) {
            if (is_array($value) && ! array_is_list($value) && is_array($a[$key] ?? null) && ! array_is_list($a[$key])) {
                $a[$key] = self::merge($a[$key], $value);
            } else {
                $a[$key] = $value;
            }
        }

        return $a;
    }

    /**
     * Dispatch one request to a REST route from inside this process.
     *
     * @param  array<string, mixed>  $params  query params of a GET, body params otherwise
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $query  query params of a write
     * @return array{data: mixed, headers: array<string, mixed>}|WP_Error
     */
    public static function dispatch(string $method, string $route, array $params = [], array $headers = [], array $query = []): array|WP_Error
    {
        $request = new WP_REST_Request($method, $route);

        foreach ($headers as $name => $value) {
            $request->set_header($name, $value);
        }

        if ($method === 'GET') {
            $request->set_query_params($params);
        } else {
            $request->set_body_params($params);
            $request->set_query_params($query);
        }

        $response = rest_do_request($request);

        if ($response->is_error()) {
            $error = $response->as_error();

            return $error instanceof WP_Error ? $error : new WP_Error('wc_products_list_failed', 'The request failed.');
        }

        return ['data' => $response->get_data(), 'headers' => $response->get_headers()];
    }

    /**
     * The headers of an app write, under the given batch.
     *
     * @return array<string, string>
     */
    private static function writeHeaders(string $batchId, int $planned = 0): array
    {
        return [ListMode::HEADER => '1', ListMode::BATCH_HEADER => $batchId, ListMode::SOURCE_HEADER => self::SOURCE]
            + ($planned > 0 ? [BatchState::PLANNED_HEADER => (string) $planned] : []);
    }

    /**
     * The ids a call is about: `ids` as given, the products the list
     * shows for `filters`, or (`parents`) every variation of these
     * products. Each is checked to be a product or variation (as
     * `$kinds` allows) the user may edit.
     *
     * @param  array<string, mixed>  $input
     * @param  array<int, string>  $kinds  'product', 'variation'
     * @return array{products: array<int, int>, variations: array<int, int>}|WP_Error
     */
    public static function resolve(array $input, array $kinds, string $cap = 'edit_post'): array|WP_Error
    {
        $max = self::maxIds();
        $given = array_filter([isset($input['ids']), isset($input['filters']), isset($input['parents'])]);

        if (count($given) !== 1) {
            return new WP_Error('wc_products_list_invalid_ids', 'Give exactly one of ids, filters or parents.');
        }

        if (isset($input['filters'])) {
            $ids = self::idsForFilters((array) $input['filters'], $max);
        } elseif (isset($input['parents'])) {
            $ids = self::variationsOf($input['parents'], $max);
        } else {
            $parsed = ActionsController::parseIds($input['ids'], $max);
            $ids = $parsed['ok'] ? $parsed['ids'] : new WP_Error($parsed['code'], $parsed['message'], ['max' => $max]);
        }

        if (is_wp_error($ids)) {
            return $ids;
        }

        _prime_post_caches($ids, false, false);

        $resolved = ['products' => [], 'variations' => []];
        $wrong = [];
        $forbidden = [];

        foreach ($ids as $id) {
            $post = get_post($id);
            $kind = match ($post?->post_type) {
                'product' => 'product',
                'product_variation' => 'variation',
                default => null,
            };

            if ($kind === null || ! in_array($kind, $kinds, true)) {
                $wrong[] = $id;
            } elseif (! current_user_can($cap, $id)) {
                $forbidden[] = $id;
            } else {
                $resolved[$kind === 'product' ? 'products' : 'variations'][] = $id;
            }
        }

        if ($wrong !== []) {
            return new WP_Error('wc_products_list_invalid_ids', sprintf('Not a %s: %s. Nothing was changed.', implode(' or ', $kinds), implode(', ', $wrong)), ['ids' => $wrong]);
        }

        if ($forbidden !== []) {
            return new WP_Error('wc_products_list_forbidden', sprintf('You are not allowed to change: %s. Nothing was changed.', implode(', ', $forbidden)), ['ids' => $forbidden]);
        }

        return $resolved;
    }

    /**
     * The product ids the Catalog lists for these filters (list mode, so
     * its own params and the extensions' query filters apply). More than
     * `$max` matches is refused: narrow the filters.
     *
     * @param  array<string, mixed>  $filters
     * @return array<int, int>|WP_Error
     */
    public static function idsForFilters(array $filters, int $max): array|WP_Error
    {
        $parsed = self::filterParams($filters, self::filterKeys());

        if (! $parsed['ok']) {
            return new WP_Error($parsed['code'], $parsed['message'], ['allowed' => $parsed['allowed']]);
        }

        $result = self::dispatch('GET', '/wc/v3/products', ['tab' => 'all'] + $parsed['params'] + ['per_page' => $max, 'page' => 1, '_fields' => 'id'], [ListMode::HEADER => '1']);

        if (is_wp_error($result)) {
            return $result;
        }

        $total = (int) ($result['headers']['X-WP-Total'] ?? 0);
        $ids = array_values(array_filter(array_map(static fn ($row): int => is_array($row) ? (int) ($row['id'] ?? 0) : 0, (array) $result['data'])));

        if ($ids === []) {
            return new WP_Error('wc_products_list_no_ids', 'No product matches these filters.');
        }

        if ($total > $max) {
            return new WP_Error('wc_products_list_too_many_ids', sprintf('%d products match; one call takes at most %d. Narrow the filters.', $total, $max), ['total' => $total, 'max' => $max]);
        }

        return $ids;
    }

    /**
     * The keys `filters` may use: the GET params of `/wc/v3/products`
     * (wc/v3's own and the list's, `ListQuery`) and the params the
     * declared filters send.
     *
     * @return array<int, string>
     */
    public static function filterKeys(): array
    {
        $keys = [];

        foreach ((array) (rest_get_server()->get_routes()['/wc/v3/products'] ?? []) as $handler) {
            if (is_array($handler) && ! empty($handler['methods']['GET'])) {
                $keys = array_merge($keys, array_keys((array) ($handler['args'] ?? [])));
            }
        }

        foreach (Registry::filters() as $filter) {
            $params = $filter['param'] !== null ? [$filter['param']] : [];

            foreach ($filter['options'] as $option) {
                $params = array_merge($params, array_keys((array) $option['params']));
            }

            foreach ($params as $param) {
                $keys[] = explode('[', (string) $param, 2)[0];
            }
        }

        return array_values(array_unique(array_map('strval', $keys)));
    }

    /**
     * Every variation of these products (any status but the Trash).
     *
     * @return array<int, int>|WP_Error
     */
    private static function variationsOf(mixed $parents, int $max): array|WP_Error
    {
        $parsed = ActionsController::parseIds($parents, $max);

        if (! $parsed['ok']) {
            return new WP_Error($parsed['code'], $parsed['message']);
        }

        $ids = get_posts([
            'post_type' => 'product_variation',
            'post_parent__in' => $parsed['ids'],
            'post_status' => ['publish', 'private', 'draft', 'pending', 'future'],
            'fields' => 'ids',
            'numberposts' => $max + 1,
            'orderby' => ['post_parent' => 'ASC', 'menu_order' => 'ASC', 'ID' => 'ASC'],
            'suppress_filters' => true,
        ]);
        $ids = array_map('intval', $ids);

        if ($ids === []) {
            return new WP_Error('wc_products_list_no_ids', 'These products have no variations.');
        }

        if (count($ids) > $max) {
            return new WP_Error('wc_products_list_too_many_ids', sprintf('These products have more than %d variations; one call takes at most %d.', $max, $max), ['max' => $max]);
        }

        return $ids;
    }

    /**
     * The edit's body, or the refusal.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>|WP_Error
     */
    public static function editBody(array $input): array|WP_Error
    {
        $changes = $input['changes'] ?? [];
        $parsed = self::body(is_array($changes) ? $changes : [], Saves::writeKeys(), Registry::fields());

        if (! $parsed['ok']) {
            return new WP_Error($parsed['code'], $parsed['message'], ['allowed' => $parsed['allowed']]);
        }

        return $parsed['body'];
    }

    /**
     * What an edit would change, per item and field: the stored value
     * (as the log stores it) and the value sent. Writes nothing.
     *
     * @param  array<int, int>  $ids
     * @param  array<string, mixed>  $body
     * @return array<int, array<string, mixed>>
     */
    public static function preview(array $ids, array $body): array
    {
        $paths = Recorder::paths($body);
        $after = Recorder::attempted($body, $paths);
        $items = [];

        foreach ($ids as $id) {
            $product = wc_get_product($id);

            if (! $product instanceof \WC_Product) {
                continue;
            }

            $before = Recorder::snapshot($product, $paths);
            $fields = [];

            foreach ($paths as $path) {
                $fields[] = [
                    'field' => $path,
                    'before' => $before[$path] ?? null,
                    'after' => $after[$path] ?? null,
                    'changes' => ! Concurrency::same($before[$path] ?? null, $after[$path] ?? null),
                ];
            }

            $items[] = self::object($product) + [
                'ok' => true,
                'changes' => count(array_filter($fields, static fn (array $field): bool => $field['changes'])),
                'fields' => $fields,
            ];
        }

        return $items;
    }

    /**
     * @return array{id: int, type: string, parent_id: int, name: string, status: string}
     */
    private static function object(\WC_Product $product): array
    {
        return [
            'id' => $product->get_id(),
            'type' => $product instanceof \WC_Product_Variation ? 'variation' : 'product',
            'parent_id' => (int) $product->get_parent_id(),
            'name' => (string) $product->get_name(),
            'status' => (string) $product->get_status(),
        ];
    }

    /**
     * Write an edit as the Catalog does: products in one
     * `POST /wc/v3/products/batch`, variations in one
     * `POST /wc-products-list/v1/variations/batch`, under one new batch
     * with source `mcp`, which is closed after. Returns what the log
     * recorded for it.
     *
     * @param  array{products: array<int, int>, variations: array<int, int>}  $ids
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public static function apply(array $ids, array $body): array
    {
        $batchId = wp_generate_uuid4();
        $routes = array_filter([
            '/wc/v3/products/batch' => $ids['products'],
            '/wc-products-list/v1/variations/batch' => $ids['variations'],
        ]);
        // Two requests are one batch: it stays open between them until it is closed (contracts §3.6).
        $planned = count($routes) > 1 ? count($ids['products']) + count($ids['variations']) : 0;
        $errors = [];

        foreach ($routes as $route => $routeIds) {
            $update = array_map(static fn (int $id): array => ['id' => $id] + $body, $routeIds);
            $result = self::dispatch('POST', $route, ['update' => $update], self::writeHeaders($batchId, $planned), ['fields' => 'id']);

            if (is_wp_error($result)) {
                foreach ($routeIds as $id) {
                    $errors[$id] = ['code' => (string) $result->get_error_code(), 'message' => $result->get_error_message()];
                }

                continue;
            }

            foreach ((array) (($result['data']['update'] ?? null) ?: []) as $row) {
                if (is_array($row) && isset($row['error']) && is_array($row['error'])) {
                    $errors[(int) ($row['id'] ?? 0)] = ['code' => (string) ($row['error']['code'] ?? 'error'), 'message' => (string) ($row['error']['message'] ?? '')];
                }
            }
        }

        self::dispatch('POST', '/wc-products-list/v1/log/batch/'.$batchId.'/close', [], self::writeHeaders($batchId));

        return self::written($batchId, array_merge($ids['products'], $ids['variations']), $errors);
    }

    /**
     * What a batch wrote, per object and field, from its log rows.
     *
     * @param  array<int, int>  $ids  the objects to report, in this order
     * @param  array<int, array{code: string, message: string}>  $errors
     * @return array<string, mixed>
     */
    public static function written(string $batchId, array $ids, array $errors = []): array
    {
        $rows = self::logRows($batchId);
        $byId = [];

        foreach (is_wp_error($rows) ? [] : $rows as $row) {
            $id = (int) $row['object_id'];

            if ($row['status'] === Logger::STATUS_ERROR) {
                $errors[$id] ??= ['code' => 'error', 'message' => (string) $row['message']];
            }

            if ($row['field'] === '') {
                if ($row['status'] === Logger::STATUS_SKIPPED) {
                    $errors[$id] ??= ['code' => 'skipped', 'message' => (string) $row['message']];
                }

                continue;
            }

            $byId[$id][] = [
                'field' => (string) $row['field'],
                'before' => $row['old_value'],
                'after' => $row['new_value'],
                'status' => (string) $row['status'],
            ];
        }

        $items = [];

        foreach ($ids as $id) {
            $product = wc_get_product($id);
            $fields = $byId[$id] ?? [];
            $item = ($product instanceof \WC_Product ? self::object($product) : ['id' => $id, 'type' => 'product', 'parent_id' => 0, 'name' => '', 'status' => ''])
                + ['ok' => ! isset($errors[$id]), 'changes' => count(array_filter($fields, static fn (array $field): bool => $field['status'] === Logger::STATUS_OK)), 'fields' => $fields];

            if (isset($errors[$id])) {
                $item['code'] = $errors[$id]['code'];
                $item['message'] = $errors[$id]['message'];
            }

            $items[] = $item;
        }

        return [
            'dry_run' => false,
            'batch_id' => $batchId,
            'short_id' => substr($batchId, 0, 8),
            'source' => self::SOURCE,
            'count' => count(array_filter($items, static fn (array $item): bool => $item['changes'] > 0)),
            'failed' => count(array_filter($items, static fn (array $item): bool => ! $item['ok'])),
            'items' => $items,
        ];
    }

    /**
     * Every log row of a batch, oldest first (`GET /log`, paged).
     *
     * @return array<int, array<string, mixed>>|WP_Error
     */
    public static function logRows(string $batchId): array|WP_Error
    {
        $rows = [];
        $page = 1;

        do {
            $result = self::dispatch('GET', '/wc-products-list/v1/log', ['batch' => $batchId, 'per_page' => 100, 'page' => $page]);

            if (is_wp_error($result)) {
                return $result;
            }

            $items = (array) ($result['data']['items'] ?? $result['data'] ?? []);
            $rows = array_merge($rows, array_values(array_filter($items, 'is_array')));
            $pages = (int) ($result['headers']['X-WP-TotalPages'] ?? $result['data']['pages'] ?? 1);
            $page++;
        } while ($page <= $pages && $page <= 50);

        usort($rows, static fn (array $a, array $b): int => ((int) $a['id']) <=> ((int) $b['id']));

        return $rows;
    }

    /**
     * A run-action's handler id and args, or the refusal.
     *
     * @return array{0: Action, 1: array<string, mixed>}|WP_Error
     */
    public static function action(string $name): array|WP_Error
    {
        if (! isset(self::ACTIONS[$name])) {
            return new WP_Error('wc_products_list_unknown_action', sprintf('Unknown action "%s". Permanent delete is not offered here; use trash.', $name));
        }

        [$handlerId, $args] = self::ACTIONS[$name];
        $handler = ActionsController::handlers()[$handlerId] ?? null;

        if ($handler === null) {
            return new WP_Error('wc_products_list_unknown_action', sprintf('This site has no "%s" action.', $name));
        }

        return [$handler, $args];
    }

    /**
     * The ids for an action, each checked with the handler's own rules
     * (`appliesTo()`, `can()`). Ids it would refuse are listed per item.
     *
     * @param  array<int, int>  $ids
     * @param  array<string, mixed>  $args
     * @return array<int, array<string, mixed>>
     */
    public static function actionPreview(string $name, Action $handler, array $ids, array $args): array
    {
        _prime_post_caches($ids, false, false);
        $items = [];

        foreach ($ids as $id) {
            $product = wc_get_product($id);

            if (! $product instanceof \WC_Product) {
                $items[] = ['id' => $id, 'type' => 'product', 'parent_id' => 0, 'name' => '', 'status' => '', 'ok' => false, 'code' => 'not_found', 'message' => 'No such product.', 'field' => '', 'before' => null, 'after' => null, 'changes' => false];

                continue;
            }

            $isVariation = $product instanceof \WC_Product_Variation;
            $applies = $handler->appliesTo();
            [$field, $before, $after] = self::actionChange($name, $product, $args);
            $item = self::object($product) + ['ok' => true, 'field' => $field, 'before' => $before, 'after' => $after, 'changes' => $name === 'duplicate' || ! Concurrency::same($before, $after)];

            if (($applies === 'product' && $isVariation) || ($applies === 'variation' && ! $isVariation)) {
                $item = ['ok' => false, 'code' => 'not_applicable', 'message' => $isVariation ? 'This action does not apply to variations.' : 'This action only applies to variations.', 'changes' => false] + $item;
            } elseif (! $handler->can($product)) {
                $item = ['ok' => false, 'code' => 'forbidden', 'message' => 'You are not allowed to do this to this product.', 'changes' => false] + $item;
            } elseif ($name === 'restore' && $before !== 'trash') {
                $item = ['ok' => true, 'code' => 'unchanged', 'message' => 'The product is not in the trash.', 'changes' => false] + $item;
            }

            $items[] = $item;
        }

        return $items;
    }

    /**
     * The field an action changes and its value now and after.
     *
     * @param  array<string, mixed>  $args
     * @return array{0: string, 1: ?string, 2: ?string}
     */
    public static function actionChange(string $name, \WC_Product $product, array $args): array
    {
        $status = (string) $product->get_status();

        return match ($name) {
            'feature', 'unfeature' => ['featured', Recorder::serialize($product->get_featured()), Recorder::serialize((bool) ($args['featured'] ?? true))],
            'duplicate' => ['duplicate', null, 'a draft copy'],
            'trash' => ['status', $status, 'trash'],
            'restore' => ['status', $status, $status === 'trash' ? ((string) get_post_meta($product->get_id(), '_wp_trash_meta_status', true) ?: 'draft') : $status],
            default => ['status', $status, $name],
        };
    }

    /**
     * Run an action through `POST /actions/{id}`, under a new batch.
     *
     * @param  array<int, int>  $ids
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public static function runAction(string $name, Action $handler, array $ids, array $args): array|WP_Error
    {
        $before = array_column(self::actionPreview($name, $handler, $ids, $args), null, 'id');
        $batchId = wp_generate_uuid4();
        $result = self::dispatch('POST', '/wc-products-list/v1/actions/'.$handler->id(), ['ids' => $ids, 'args' => $args, 'fields' => 'id,status,featured'], self::writeHeaders($batchId));

        if (is_wp_error($result)) {
            return $result;
        }

        $items = [];

        foreach ((array) ($result['data']['results'] ?? []) as $row) {
            $id = (int) ($row['id'] ?? 0);
            $product = wc_get_product($id);
            $after = $product instanceof \WC_Product ? self::actionChange($name, $product, $args)[1] : null;
            $item = [
                'id' => $id,
                'name' => (string) ($before[$id]['name'] ?? ''),
                'ok' => (bool) ($row['ok'] ?? false),
                'field' => (string) ($before[$id]['field'] ?? ''),
                'before' => $name === 'duplicate' ? null : ($before[$id]['before'] ?? null),
                'after' => $name === 'duplicate' ? (isset($row['data']['new_id']) ? (string) $row['data']['new_id'] : null) : $after,
                'changed' => (int) ($row['changed'] ?? 0),
            ];

            if (isset($row['code'])) {
                $item['code'] = (string) $row['code'];
                $item['message'] = (string) ($row['message'] ?? '');
            }

            $items[] = $item;
        }

        return [
            'dry_run' => false,
            'action' => $name,
            'batch_id' => (string) ($result['data']['batch_id'] ?? $batchId),
            'short_id' => substr((string) ($result['data']['batch_id'] ?? $batchId), 0, 8),
            'count' => count(array_filter($items, static fn (array $item): bool => $item['changed'] > 0)),
            'items' => $items,
        ];
    }

    /**
     * What an undo of the batch would put back, and what it would leave
     * as it is: the batch's plan (`GET /log/batch/{id}`), the revert's
     * own dry run (`GET /log/batch/{id}/check`) and the batch's rows
     * grouped the way `Revert::plan()` groups them. Writes nothing.
     *
     * @return array<string, mixed>|WP_Error
     */
    public static function undoPreview(string $batchId): array|WP_Error
    {
        $plan = self::dispatch('GET', '/wc-products-list/v1/log/batch/'.$batchId);

        if (is_wp_error($plan)) {
            return $plan;
        }

        $plan = (array) $plan['data'];
        $objects = (int) ($plan['objects'] ?? 0);
        $chunk = Revert::chunk();
        $check = $objects > 0 && $objects <= $chunk ? self::dispatch('GET', '/wc-products-list/v1/log/batch/'.$batchId.'/check') : null;
        $changed = is_array($check) ? array_column((array) ($check['data']['items'] ?? []), null, 'id') : [];
        $rows = self::logRows($batchId);

        if (is_wp_error($rows)) {
            return $rows;
        }

        $revertPlan = Revert::plan($rows);
        $items = [];
        $byObject = $revertPlan['products'];

        foreach ($revertPlan['variations'] as $byId) {
            $byObject += $byId;
        }

        foreach ($byObject as $id => $fields) {
            $product = wc_get_product((int) $id);
            $current = $product instanceof \WC_Product ? Recorder::snapshot($product, array_keys($fields)) : [];
            $left = isset($changed[$id]) ? (array) $changed[$id]['fields'] : [];
            $list = [];

            foreach ($fields as $field => $old) {
                $list[] = ['field' => (string) $field, 'before' => $current[$field] ?? null, 'after' => $old, 'changed_since' => in_array($field, $left, true)];
            }

            $items[] = ($product instanceof \WC_Product ? self::object($product) : ['id' => (int) $id, 'type' => 'product', 'parent_id' => 0, 'name' => '', 'status' => ''])
                + ['ok' => $left === [], 'fields' => $list];

            if ($left !== []) {
                $items[array_key_last($items)] += [
                    'code' => 'conflict',
                    'message' => isset($changed[$id]) && $changed[$id]['already_reverted'] !== [] ? 'Already put back by an earlier undo.' : 'Changed again since the batch; an undo leaves it as it is.',
                ];
            }
        }

        $reasons = [];

        if (empty($plan['revertable'])) {
            $reasons[] = (int) ($plan['users'] ?? 1) > 1 ? 'The batch holds changes by more than one user.' : 'The batch has no field changes an undo can put back (trash, restore, duplicate and delete have their own way back).';
        }

        if ($objects > $chunk) {
            $reasons[] = sprintf('The batch changed %d items; an undo here takes at most %d. Use History in the Catalog.', $objects, $chunk);
        }

        return [
            'dry_run' => true,
            'batch_id' => $batchId,
            'revertable' => $reasons === [],
            'reasons' => $reasons,
            'objects' => $objects,
            'would_revert' => count(array_filter($items, static fn (array $item): bool => $item['ok'])),
            'left_alone' => count(array_filter($items, static fn (array $item): bool => ! $item['ok'])),
            'reverted_by' => isset($plan['reverted_by']['batch_id']) ? (string) $plan['reverted_by']['batch_id'] : null,
            'items' => $items,
        ];
    }

    /**
     * Undo a batch through `POST /log/batch/{id}/revert`, never forced:
     * items changed again since are left as they are, as History does
     * until somebody says "Revert anyway".
     *
     * @return array<string, mixed>|WP_Error
     */
    public static function undo(string $batchId): array|WP_Error
    {
        $preview = self::undoPreview($batchId);

        if (is_wp_error($preview)) {
            return $preview;
        }

        if (! $preview['revertable']) {
            return new WP_Error('wc_products_list_not_revertable', implode(' ', $preview['reasons']));
        }

        // Everything already put back, or changed again since: a revert would
        // write nothing and only leave an empty batch in History.
        if ($preview['would_revert'] === 0) {
            return new WP_Error('nothing_to_undo', $preview['reverted_by'] !== null ? 'This batch has already been undone; nothing is left to put back.' : 'Every item in this batch has changed since; an undo would put nothing back.');
        }

        $result = self::dispatch('POST', '/wc-products-list/v1/log/batch/'.$batchId.'/revert', ['fields' => 'id'], [ListMode::HEADER => '1']);

        if (is_wp_error($result)) {
            return $result;
        }

        $revertId = (string) ($result['data']['batch_id'] ?? '');
        $errors = [];

        foreach ((array) ($result['data']['results'] ?? []) as $row) {
            if (is_array($row) && empty($row['ok'])) {
                $errors[(int) ($row['id'] ?? 0)] = ['code' => (string) ($row['code'] ?? 'error'), 'message' => (string) ($row['message'] ?? '')];
            }
        }

        $written = self::written($revertId, array_column($preview['items'], 'id'), $errors);

        return [
            'dry_run' => false,
            'batch_id' => $batchId,
            'revert_batch_id' => $revertId,
            'short_id' => substr($revertId, 0, 8),
            'source' => 'revert',
            'count' => $written['count'],
            'failed' => $written['failed'],
            'items' => $written['items'],
        ];
    }

    /** Who may write a batch of products as the list does: the list capability and wc/v3's batch check. */
    public static function canEdit(): bool
    {
        return current_user_can(Plugin::capability())
            && wc_rest_check_post_permissions('product', 'batch')
            && wc_rest_check_post_permissions('product_variation', 'batch');
    }
}
