<?php

namespace Antijante\ProductsList;

use Antijante\ProductsList\Mcp\Operations;
use Antijante\ProductsList\Rest\ActionsController;
use Antijante\ProductsList\Rest\VariationsBatchController;
use WP_Error;

/**
 * The Catalog as Abilities API abilities, for a site's MCP server
 * (`meta.mcp.public`): preview and apply a field edit, the row actions,
 * the variations batch, and the change log's batches with their undo.
 *
 * A thin layer: every ability dispatches the plugin's own REST routes
 * (Mcp\Operations), so permissions, the concurrency guard, the
 * extensions' save hooks, the log and the revert are the Catalog page's.
 * Writes are logged with the source `mcp`. Writes on more than one item
 * take `dry_run`, true unless set to false. One call takes at most
 * `Operations::maxIds()` ids (100: one wc/v3 batch, one revert chunk).
 */
final class Abilities implements Module
{
    public const CATEGORY = 'antijante-products-list';

    public function register(): void
    {
        // Without the Abilities API (WordPress before 6.9 and no package) there is nothing to register with.
        if (! function_exists('wp_register_ability')) {
            return;
        }

        add_action('wp_abilities_api_categories_init', [self::class, 'registerCategory']);
        add_action('wp_abilities_api_init', [self::class, 'registerAbilities']);
    }

    public static function registerCategory(): void
    {
        wp_register_ability_category(self::CATEGORY, [
            'label' => __('Products catalog', 'antijante-products-list'),
            'description' => __('Edit products and variations as the Catalog does, run its row actions, and read and undo its change log.', 'antijante-products-list'),
        ]);
    }

    /** @return list<string> */
    public static function names(): array
    {
        return array_map(static fn (string $name): string => self::CATEGORY.'/'.$name, [
            'preview-edit', 'apply-edit', 'run-action', 'batch-variations', 'list-batches', 'get-batch', 'undo-batch',
        ]);
    }

    public static function registerAbilities(): void
    {
        $max = Operations::MAX_IDS;
        $object = static fn (array $properties, array $required = []): array => ['type' => 'object', 'properties' => $properties ?: new \stdClass, 'additionalProperties' => false] + ($required ? ['required' => $required] : ['default' => []]);
        $meta = static fn (bool $readonly, bool $destructive, bool $idempotent): array => [
            'mcp' => ['public' => true],
            'annotations' => ['readonly' => $readonly, 'destructive' => $destructive, 'idempotent' => $idempotent],
        ];
        $value = ['type' => ['string', 'null'], 'description' => 'As the change log stores it: text, numbers as text, true/false, lists and objects as JSON; null for none.'];
        $ids = ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1], 'minItems' => 1, 'maxItems' => $max];
        $batchId = ['type' => 'string', 'pattern' => '^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-4[0-9a-fA-F]{3}-[89abAB][0-9a-fA-F]{3}-[0-9a-fA-F]{12}$', 'description' => 'A batch id (UUID) from list-batches or a write.'];
        $dryRun = ['type' => 'boolean', 'default' => true, 'description' => 'True (the default): say what would change and write nothing. False: write.'];
        $changes = [
            'type' => 'object',
            'minProperties' => 1,
            'description' => 'Field => new value. Keys: wc/v3 product keys (regular_price, sale_price, sku, status, stock_quantity, inventory_delta, categories as [{id}], description, ...), the keys extensions write under (such as i18n: {"i18n": {"sv": {"name": "..."}}}), or the id of a field the Catalog declares (written where its quick edit writes it). An unknown key refuses the call and lists the keys this site takes.',
        ];
        $filters = [
            'type' => 'object',
            'description' => 'The list\'s own query params, as the Catalog page sends them to GET /wc/v3/products (tab, category, search_name_or_sku, stock_status, has_variations, the extensions\' filter params such as "antijante_i18n[lang]"). Lists products, never variations. More matches than the cap refuses the call.',
        ];
        $field = $object(['field' => ['type' => 'string'], 'before' => $value, 'after' => $value, 'changes' => ['type' => 'boolean'], 'status' => ['type' => 'string'], 'changed_since' => ['type' => 'boolean']]);
        $item = $object([
            'id' => ['type' => 'integer'], 'type' => ['type' => 'string', 'enum' => ['product', 'variation']], 'parent_id' => ['type' => 'integer'],
            'name' => ['type' => 'string'], 'status' => ['type' => 'string'], 'ok' => ['type' => 'boolean'], 'code' => ['type' => 'string'], 'message' => ['type' => 'string'],
            'changes' => ['type' => 'integer', 'description' => 'Fields that change (would change, on a dry run).'],
            'fields' => ['type' => 'array', 'items' => $field],
        ]);
        $editOutput = $object([
            'dry_run' => ['type' => 'boolean'],
            'batch_id' => ['type' => 'string', 'description' => 'The batch (UUID) the write was logged under; for undo-batch.'],
            'short_id' => ['type' => 'string', 'description' => 'The start of the batch id, as History shows it.'],
            'source' => ['type' => 'string'],
            'count' => ['type' => 'integer', 'description' => 'Items changed (that would change, on a dry run).'],
            'failed' => ['type' => 'integer'],
            'max_ids' => ['type' => 'integer'],
            'items' => ['type' => 'array', 'items' => $item],
        ]);
        $editInput = static fn (bool $withDryRun, bool $parents) => $object(array_filter([
            'ids' => $ids + ['description' => $parents ? 'Variation ids.' : 'Product or variation ids.'],
            'filters' => $parents ? null : $filters,
            'parents' => $parents ? $ids + ['description' => 'Product ids: every variation of these products (not in the Trash).'] : null,
            'changes' => $changes,
            'dry_run' => $withDryRun ? $dryRun : null,
        ]), ['changes']);

        $canEdit = static fn (): bool => Operations::canEdit();
        $canVariations = static fn (): bool => (new VariationsBatchController)->permission() === true;
        $canAct = static fn (): bool => current_user_can(Plugin::capability());
        $canLog = static fn (): bool => current_user_can(Plugin::logCapability());

        self::ability('preview-edit', __('Preview a catalog edit', 'antijante-products-list'), sprintf('What an edit would change on products or variations, per item and field, before and after, as the change log would record it. Writes nothing. Give ids or the list\'s filters (at most %d items), and changes. Use before apply-edit.', $max), $editInput(false, false), $editOutput, [self::class, 'previewEdit'], $canEdit, $meta(true, false, true));

        self::ability('apply-edit', __('Apply a catalog edit', 'antijante-products-list'), sprintf('Set fields on products or variations through the Catalog\'s own save, as one batch in the change log (source mcp). dry_run is true unless set to false, and then answers as preview-edit. Returns the batch id and each field\'s before and after; undo-batch puts it back. At most %d items.', $max), $editInput(true, false), $editOutput, [self::class, 'applyEdit'], $canEdit, $meta(false, false, false));

        self::ability('batch-variations', __('Edit variations in a batch', 'antijante-products-list'), sprintf('Set fields on variations of any number of products in one write, through the Catalog\'s variations batch (source mcp). Give variation ids, or parents for every variation of those products. dry_run is true unless set to false. At most %d variations.', $max), $editInput(true, true), $editOutput, [self::class, 'batchVariations'], $canVariations, $meta(false, false, false));

        self::ability('run-action', __('Run a catalog action', 'antijante-products-list'), 'A row action of the Catalog on listed ids: publish, draft, feature, unfeature, duplicate (a draft copy), trash or restore. Never a permanent delete. dry_run is true unless set to false. Destructive: trash takes products off the shop (restore brings them back), draft unpublishes them. Each action takes as many ids per call as the Catalog sends (duplicate 5, trash 20, others 100). Not undone by undo-batch for trash, restore and duplicate.', $object([
            'action' => ['type' => 'string', 'enum' => array_keys(Operations::ACTIONS)],
            'ids' => $ids,
            'dry_run' => $dryRun,
        ], ['action', 'ids']), $object([
            'dry_run' => ['type' => 'boolean'],
            'action' => ['type' => 'string'],
            'batch_id' => ['type' => 'string'],
            'short_id' => ['type' => 'string'],
            'count' => ['type' => 'integer'],
            'max_ids' => ['type' => 'integer'],
            'items' => ['type' => 'array', 'items' => $object([
                'id' => ['type' => 'integer'], 'type' => ['type' => 'string'], 'parent_id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'status' => ['type' => 'string'],
                'ok' => ['type' => 'boolean'], 'code' => ['type' => 'string'], 'message' => ['type' => 'string'],
                'field' => ['type' => 'string'], 'before' => $value, 'after' => $value + ['description' => 'For duplicate: the new copy\'s id after the run.'],
                'changes' => ['type' => 'boolean'], 'changed' => ['type' => 'integer'],
            ])],
        ]), [self::class, 'runAction'], $canAct, $meta(false, true, false));

        $batch = $object([
            'batch_id' => ['type' => 'string'], 'short_id' => ['type' => 'string'], 'source' => ['type' => 'string'],
            'user' => $object(['id' => ['type' => 'integer'], 'name' => ['type' => 'string']]),
            'created_at' => ['type' => 'string'], 'created_at_gmt' => ['type' => 'string'],
            'summary' => ['type' => ['string', 'null']], 'actions' => ['type' => 'array', 'items' => ['type' => 'string']], 'fields' => ['type' => 'array', 'items' => ['type' => 'string']],
            'objects' => ['type' => 'integer'], 'products' => ['type' => 'integer'], 'variations' => ['type' => 'integer'], 'rows' => ['type' => 'integer'],
            'errors' => ['type' => 'integer'], 'skipped' => ['type' => 'integer'],
            'state' => ['type' => ['string', 'null'], 'description' => 'running, interrupted, or null when closed.'],
            'revertable' => ['type' => 'boolean'], 'reverts' => ['type' => ['string', 'null'], 'description' => 'The batch this one undid.'],
            'reverted_by' => ['type' => ['string', 'null'], 'description' => 'The batch that undid this one.'],
        ]);

        self::ability('list-batches', __('List catalog change batches', 'antijante-products-list'), 'The change log\'s batches, newest first: one per edit, action or undo, with source (quick, bulk, action, extension, revert, i18n, mcp), who, when, how many items and fields, and whether it is closed, revertable or undone. Use get-batch for the values.', $object([
            'source' => ['type' => 'string', 'enum' => ListMode::SOURCES],
            'user' => ['type' => 'integer', 'minimum' => 1],
            'since' => ['type' => 'string', 'description' => 'Site-local date or date and time, such as 2026-12-01.'],
            'until' => ['type' => 'string'],
            'search' => ['type' => 'string', 'description' => 'Batches that touched a product whose name matches.'],
            'page' => ['type' => 'integer', 'minimum' => 1, 'default' => 1],
            'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20],
        ]), $object(['total' => ['type' => 'integer'], 'pages' => ['type' => 'integer'], 'batches' => ['type' => 'array', 'items' => $batch]]), [self::class, 'listBatches'], $canLog, $meta(true, false, true));

        self::ability('get-batch', __('Get a catalog change batch', 'antijante-products-list'), 'The field changes of one batch of the change log, oldest first: item, field, before and after, and whether each was written, failed or left out (and why).', $object([
            'batch_id' => $batchId,
            'page' => ['type' => 'integer', 'minimum' => 1, 'default' => 1],
            'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 100],
        ], ['batch_id']), $object([
            'batch_id' => ['type' => 'string'], 'total' => ['type' => 'integer'], 'pages' => ['type' => 'integer'],
            'changes' => ['type' => 'array', 'items' => $object([
                'id' => ['type' => 'integer'], 'object_id' => ['type' => 'integer'], 'object_type' => ['type' => 'string'], 'parent_id' => ['type' => 'integer'], 'name' => ['type' => 'string'],
                'action' => ['type' => 'string'], 'source' => ['type' => 'string'], 'field' => ['type' => 'string'], 'before' => $value, 'after' => $value,
                'status' => ['type' => 'string', 'enum' => ['ok', 'error', 'skipped']], 'message' => ['type' => 'string'], 'created_at' => ['type' => 'string'], 'user' => ['type' => 'string'],
            ])],
        ]), [self::class, 'getBatch'], $canLog, $meta(true, false, true));

        self::ability('undo-batch', __('Undo a catalog change batch', 'antijante-products-list'), sprintf('Put back the fields one batch changed, through the change log\'s own revert, as one new batch (source revert). An item changed again since the batch is left as it is, as History does. dry_run is true unless set to false: it lists each field now and what it would go back to. A batch of trash, restore or duplicate, of more than one user, or of more than %d items is refused, and so is one with nothing left to put back (already undone, or every item changed since: nothing_to_undo).', $max), $object([
            'batch_id' => $batchId,
            'dry_run' => $dryRun,
        ], ['batch_id']), $object([
            'dry_run' => ['type' => 'boolean'],
            'batch_id' => ['type' => 'string'],
            'revert_batch_id' => ['type' => 'string'],
            'short_id' => ['type' => 'string'],
            'source' => ['type' => 'string'],
            'revertable' => ['type' => 'boolean'],
            'reasons' => ['type' => 'array', 'items' => ['type' => 'string']],
            'objects' => ['type' => 'integer'],
            'would_revert' => ['type' => 'integer'],
            'left_alone' => ['type' => 'integer'],
            'reverted_by' => ['type' => ['string', 'null']],
            'count' => ['type' => 'integer'],
            'failed' => ['type' => 'integer'],
            'items' => ['type' => 'array', 'items' => $item],
        ]), [self::class, 'undoBatch'], $canLog, $meta(false, false, false));
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $output
     * @param  array<string, mixed>  $meta
     */
    private static function ability(string $name, string $label, string $description, array $input, array $output, callable $execute, callable $permission, array $meta): void
    {
        wp_register_ability(self::CATEGORY.'/'.$name, [
            'label' => $label,
            'description' => $description,
            'category' => self::CATEGORY,
            'input_schema' => $input,
            'output_schema' => $output,
            'execute_callback' => $execute,
            'permission_callback' => $permission,
            'meta' => $meta,
        ]);
    }

    /**
     * @param  mixed  $input
     * @return array<string, mixed>|WP_Error
     */
    public static function previewEdit($input = []): array|WP_Error
    {
        return self::edit((array) $input, ['product', 'variation'], true);
    }

    /**
     * @param  mixed  $input
     * @return array<string, mixed>|WP_Error
     */
    public static function applyEdit($input = []): array|WP_Error
    {
        $input = (array) $input;

        return self::edit($input, ['product', 'variation'], ($input['dry_run'] ?? true) !== false);
    }

    /**
     * @param  mixed  $input
     * @return array<string, mixed>|WP_Error
     */
    public static function batchVariations($input = []): array|WP_Error
    {
        $input = (array) $input;

        return self::edit($input, ['variation'], ($input['dry_run'] ?? true) !== false);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<int, string>  $kinds
     * @return array<string, mixed>|WP_Error
     */
    private static function edit(array $input, array $kinds, bool $dryRun): array|WP_Error
    {
        $body = Operations::editBody($input);

        if (is_wp_error($body)) {
            return $body;
        }

        $ids = Operations::resolve($input, $kinds);

        if (is_wp_error($ids)) {
            return $ids;
        }

        if ($dryRun) {
            $items = Operations::preview(array_merge($ids['products'], $ids['variations']), $body);

            return [
                'dry_run' => true,
                'count' => count(array_filter($items, static fn (array $item): bool => $item['changes'] > 0)),
                'max_ids' => Operations::maxIds(),
                'items' => $items,
            ];
        }

        return Operations::apply($ids, $body) + ['max_ids' => Operations::maxIds()];
    }

    /**
     * @param  mixed  $input
     * @return array<string, mixed>|WP_Error
     */
    public static function runAction($input = []): array|WP_Error
    {
        $input = (array) $input;
        $name = (string) ($input['action'] ?? '');
        $action = Operations::action($name);

        if (is_wp_error($action)) {
            return $action;
        }

        [$handler, $args] = $action;
        $max = min(Operations::maxIds(), Bootstrap::actionBatchSize($handler->id()));
        $parsed = ActionsController::parseIds($input['ids'] ?? null, $max);

        if (! $parsed['ok']) {
            return new WP_Error($parsed['code'], $parsed['message'], ['max' => $max]);
        }

        $items = Operations::actionPreview($name, $handler, $parsed['ids'], $args);

        if (($input['dry_run'] ?? true) !== false) {
            return [
                'dry_run' => true,
                'action' => $name,
                'count' => count(array_filter($items, static fn (array $item): bool => $item['ok'] && $item['changes'])),
                'max_ids' => $max,
                'items' => $items,
            ];
        }

        $refused = array_values(array_filter($items, static fn (array $item): bool => ! $item['ok']));

        if ($refused !== []) {
            return new WP_Error('wc_products_list_forbidden', sprintf('Refused for %s: %s. Nothing was changed.', implode(', ', array_column($refused, 'id')), (string) $refused[0]['message']), ['ids' => array_column($refused, 'id')]);
        }

        return Operations::runAction($name, $handler, $parsed['ids'], $args) + ['max_ids' => $max];
    }

    /**
     * @param  mixed  $input
     * @return array<string, mixed>|WP_Error
     */
    public static function listBatches($input = []): array|WP_Error
    {
        $input = (array) $input;
        $params = array_intersect_key($input, array_flip(['source', 'user', 'since', 'until', 'search'])) + [
            'page' => (int) ($input['page'] ?? 1),
            'per_page' => (int) ($input['per_page'] ?? 20),
        ];
        $result = Operations::dispatch('GET', '/wc-products-list/v1/log/batches', $params);

        if (is_wp_error($result)) {
            return $result;
        }

        $batches = [];

        foreach ((array) ($result['data']['items'] ?? []) as $batch) {
            $batches[] = [
                'batch_id' => (string) $batch['batch_id'],
                'short_id' => substr((string) $batch['batch_id'], 0, 8),
                'source' => (string) $batch['source'],
                'user' => ['id' => (int) ($batch['user']['id'] ?? 0), 'name' => (string) ($batch['user']['name'] ?? '')],
                'created_at' => (string) $batch['created_at'],
                'created_at_gmt' => (string) $batch['created_at_gmt'],
                'summary' => isset($batch['summary']) ? (string) $batch['summary'] : null,
                'actions' => array_map('strval', (array) $batch['actions']),
                'fields' => array_map('strval', (array) $batch['fields']),
                'objects' => (int) $batch['objects'],
                'products' => (int) $batch['products'],
                'variations' => (int) $batch['variations'],
                'rows' => (int) $batch['rows'],
                'errors' => (int) $batch['errors'],
                'skipped' => (int) $batch['skipped'],
                'state' => isset($batch['state']) ? (string) $batch['state'] : null,
                'revertable' => (bool) $batch['revertable'],
                'reverts' => isset($batch['reverts']) ? (string) $batch['reverts'] : null,
                'reverted_by' => isset($batch['reverted_by']['batch_id']) ? (string) $batch['reverted_by']['batch_id'] : null,
            ];
        }

        return ['total' => (int) ($result['data']['total'] ?? 0), 'pages' => (int) ($result['data']['totalPages'] ?? 0), 'batches' => $batches];
    }

    /**
     * @param  mixed  $input
     * @return array<string, mixed>|WP_Error
     */
    public static function getBatch($input = []): array|WP_Error
    {
        $input = (array) $input;
        $batchId = (string) ($input['batch_id'] ?? '');

        if (! ListMode::isBatchId(strtolower($batchId))) {
            return new WP_Error('wc_products_list_batch_not_found', 'Give the whole batch id (a UUID).');
        }

        $result = Operations::dispatch('GET', '/wc-products-list/v1/log', [
            'batch' => $batchId,
            'page' => (int) ($input['page'] ?? 1),
            'per_page' => (int) ($input['per_page'] ?? 100),
        ]);

        if (is_wp_error($result)) {
            return $result;
        }

        $total = (int) ($result['data']['total'] ?? 0);

        if ($total === 0) {
            return new WP_Error('wc_products_list_batch_not_found', 'No such batch.');
        }

        $rows = (array) ($result['data']['items'] ?? []);
        usort($rows, static fn (array $a, array $b): int => ((int) $a['id']) <=> ((int) $b['id']));

        return [
            'batch_id' => $batchId,
            'total' => $total,
            'pages' => (int) ($result['data']['totalPages'] ?? 1),
            'changes' => array_map(static fn (array $row): array => [
                'id' => (int) $row['id'],
                'object_id' => (int) $row['object_id'],
                'object_type' => (string) $row['object_type'],
                'parent_id' => (int) $row['parent_id'],
                'name' => (string) $row['object_name'],
                'action' => (string) $row['action'],
                'source' => (string) $row['source'],
                'field' => (string) $row['field'],
                'before' => $row['old_value'],
                'after' => $row['new_value'],
                'status' => (string) $row['status'],
                'message' => (string) $row['message'],
                'created_at' => (string) $row['created_at'],
                'user' => (string) ($row['user']['name'] ?? ''),
            ], $rows),
        ];
    }

    /**
     * @param  mixed  $input
     * @return array<string, mixed>|WP_Error
     */
    public static function undoBatch($input = []): array|WP_Error
    {
        $input = (array) $input;
        $batchId = (string) ($input['batch_id'] ?? '');

        if (! ListMode::isBatchId(strtolower($batchId))) {
            return new WP_Error('wc_products_list_batch_not_found', 'Give the whole batch id (a UUID).');
        }

        return ($input['dry_run'] ?? true) !== false ? Operations::undoPreview($batchId) : Operations::undo($batchId);
    }
}
