<?php

namespace Antijante\ProductsList\Tests\Integration;

use Antijante\ProductsList\Abilities;
use Antijante\ProductsList\Log\Table;
use WP_Error;

/**
 * The abilities (src/Abilities.php): the Catalog's routes driven from an
 * MCP client. Writes go through the same save, log and revert as the app.
 */
class AbilitiesTest extends TestCase
{
    public function set_up(): void
    {
        parent::set_up();

        if (! function_exists('wp_get_ability')) {
            $this->markTestSkipped('No Abilities API in this WordPress.');
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>|WP_Error
     */
    private function ability(string $name, array $input): array|WP_Error
    {
        $ability = wp_get_ability(Abilities::CATEGORY.'/'.$name);
        $this->assertNotNull($ability, $name.' is registered');

        return $ability->execute($input);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function logRows(string $batchId): array
    {
        global $wpdb;

        $table = Table::name();

        return $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE batch_id = %s ORDER BY id ASC", $batchId), ARRAY_A); // phpcs:ignore
    }

    public function test_every_ability_is_public_with_annotations_and_closed_input(): void
    {
        foreach (Abilities::names() as $name) {
            $ability = wp_get_ability($name);
            $this->assertNotNull($ability, $name);

            $meta = $ability->get_meta();
            $this->assertTrue($meta['mcp']['public'], $name);
            $this->assertSame(['readonly', 'destructive', 'idempotent'], array_keys($meta['annotations']), $name);
            $this->assertFalse($ability->get_input_schema()['additionalProperties'], $name);
            $this->assertNotEmpty($ability->get_output_schema()['properties'], $name);
        }

        $this->assertTrue(wp_get_ability(Abilities::CATEGORY.'/run-action')->get_meta()['annotations']['destructive']);
        $this->assertTrue(wp_get_ability(Abilities::CATEGORY.'/preview-edit')->get_meta()['annotations']['readonly']);
    }

    public function test_preview_writes_nothing_and_apply_is_a_logged_mcp_batch_that_undo_puts_back(): void
    {
        $a = $this->simpleProduct(['regular_price' => '10']);
        $b = $this->simpleProduct(['regular_price' => '20']);
        $ids = [$a->get_id(), $b->get_id()];

        $preview = $this->ability('preview-edit', ['ids' => $ids, 'changes' => ['regular_price' => '15']]);
        $this->assertTrue($preview['dry_run']);
        $this->assertSame(2, $preview['count']);
        $this->assertSame(['field' => 'regular_price', 'before' => '10', 'after' => '15', 'changes' => true], $preview['items'][0]['fields'][0]);
        $this->assertSame('10', wc_get_product($a->get_id())->get_regular_price());

        // dry_run defaults to true.
        $this->assertTrue($this->ability('apply-edit', ['ids' => $ids, 'changes' => ['regular_price' => '15']])['dry_run']);
        $this->assertSame('10', wc_get_product($a->get_id())->get_regular_price());

        $applied = $this->ability('apply-edit', ['ids' => $ids, 'changes' => ['regular_price' => '15'], 'dry_run' => false]);
        $this->assertFalse($applied['dry_run']);
        $this->assertSame('mcp', $applied['source']);
        $this->assertSame(2, $applied['count']);
        $this->assertSame('15', wc_get_product($a->get_id())->get_regular_price());
        $this->assertSame(['regular_price', '20', '15', 'ok'], array_values(array_intersect_key($applied['items'][1]['fields'][0], array_flip(['field', 'before', 'after', 'status']))));

        $rows = $this->logRows($applied['batch_id']);
        $this->assertCount(2, $rows);
        $this->assertSame(['mcp', 'mcp'], array_column($rows, 'source'));

        $batches = $this->ability('list-batches', ['source' => 'mcp']);
        $this->assertSame($applied['batch_id'], $batches['batches'][0]['batch_id']);

        $batch = $this->ability('get-batch', ['batch_id' => $applied['batch_id']]);
        $this->assertSame(2, $batch['total']);
        $this->assertSame(['10', '15'], [$batch['changes'][0]['before'], $batch['changes'][0]['after']]);

        $plan = $this->ability('undo-batch', ['batch_id' => $applied['batch_id']]);
        $this->assertTrue($plan['dry_run']);
        $this->assertSame(2, $plan['would_revert']);
        $this->assertSame('15', wc_get_product($a->get_id())->get_regular_price());

        $undone = $this->ability('undo-batch', ['batch_id' => $applied['batch_id'], 'dry_run' => false]);
        $this->assertSame(2, $undone['count']);
        $this->assertSame('10', wc_get_product($a->get_id())->get_regular_price());
        $this->assertSame('20', wc_get_product($b->get_id())->get_regular_price());
    }

    public function test_a_second_undo_is_refused_and_leaves_no_empty_batch(): void
    {
        $product = $this->simpleProduct(['regular_price' => '10']);
        $applied = $this->ability('apply-edit', ['ids' => [$product->get_id()], 'changes' => ['regular_price' => '15'], 'dry_run' => false]);
        $this->assertSame(1, $this->ability('undo-batch', ['batch_id' => $applied['batch_id'], 'dry_run' => false])['count']);

        $before = $this->ability('list-batches', ['source' => 'revert'])['total'];
        $again = $this->ability('undo-batch', ['batch_id' => $applied['batch_id'], 'dry_run' => false]);

        $this->assertWPError($again);
        $this->assertSame('nothing_to_undo', $again->get_error_code());
        $this->assertSame($before, $this->ability('list-batches', ['source' => 'revert'])['total']);
        $this->assertSame('10', wc_get_product($product->get_id())->get_regular_price());
    }

    public function test_undo_leaves_an_item_changed_since_as_it_is(): void
    {
        $product = $this->simpleProduct(['regular_price' => '10']);
        $applied = $this->ability('apply-edit', ['ids' => [$product->get_id()], 'changes' => ['regular_price' => '15'], 'dry_run' => false]);

        $product = wc_get_product($product->get_id());
        $product->set_regular_price('17');
        $product->save();

        $plan = $this->ability('undo-batch', ['batch_id' => $applied['batch_id']]);
        $this->assertSame(1, $plan['left_alone']);
        $this->assertTrue($plan['items'][0]['fields'][0]['changed_since']);

        $this->ability('undo-batch', ['batch_id' => $applied['batch_id'], 'dry_run' => false]);
        $this->assertSame('17', wc_get_product($product->get_id())->get_regular_price());
    }

    public function test_a_refused_call_writes_nothing(): void
    {
        $product = $this->simpleProduct(['regular_price' => '10']);
        global $wpdb;
        $before = (int) $wpdb->get_var('SELECT COUNT(*) FROM '.Table::name()); // phpcs:ignore

        $unknown = $this->ability('apply-edit', ['ids' => [$product->get_id()], 'changes' => ['regular_price' => '1', 'no_such_field' => 'x'], 'dry_run' => false]);
        $this->assertWPError($unknown);
        $this->assertSame('wc_products_list_unknown_field', $unknown->get_error_code());

        $notAProduct = $this->ability('apply-edit', ['ids' => [$product->get_id(), self::factory()->post->create()], 'changes' => ['regular_price' => '1'], 'dry_run' => false]);
        $this->assertWPError($notAProduct);

        $tooMany = $this->ability('apply-edit', ['ids' => range(1, 101), 'changes' => ['regular_price' => '1'], 'dry_run' => false]);
        $this->assertWPError($tooMany);

        $delete = $this->ability('run-action', ['action' => 'delete', 'ids' => [$product->get_id()], 'dry_run' => false]);
        $this->assertWPError($delete);

        $this->assertSame('10', wc_get_product($product->get_id())->get_regular_price());
        $this->assertSame('publish', get_post_status($product->get_id()));
        $this->assertSame($before, (int) $wpdb->get_var('SELECT COUNT(*) FROM '.Table::name())); // phpcs:ignore
    }

    public function test_run_action_previews_then_changes_status_both_ways(): void
    {
        $product = $this->simpleProduct();

        $preview = $this->ability('run-action', ['action' => 'draft', 'ids' => [$product->get_id()]]);
        $this->assertSame(['status', 'publish', 'draft', true], [$preview['items'][0]['field'], $preview['items'][0]['before'], $preview['items'][0]['after'], $preview['items'][0]['changes']]);
        $this->assertSame('publish', get_post_status($product->get_id()));

        $draft = $this->ability('run-action', ['action' => 'draft', 'ids' => [$product->get_id()], 'dry_run' => false]);
        $this->assertSame('draft', get_post_status($product->get_id()));
        $this->assertSame(['publish', 'draft'], [$draft['items'][0]['before'], $draft['items'][0]['after']]);

        $this->ability('run-action', ['action' => 'publish', 'ids' => [$product->get_id()], 'dry_run' => false]);
        $this->assertSame('publish', get_post_status($product->get_id()));

        $this->ability('run-action', ['action' => 'trash', 'ids' => [$product->get_id()], 'dry_run' => false]);
        $this->assertSame('trash', get_post_status($product->get_id()));
        $this->ability('run-action', ['action' => 'restore', 'ids' => [$product->get_id()], 'dry_run' => false]);
        $this->assertSame('publish', get_post_status($product->get_id()));
    }

    public function test_batch_variations_takes_every_variation_of_a_parent(): void
    {
        $parent = $this->variableProduct(['38', '39']);

        $preview = $this->ability('batch-variations', ['parents' => [$parent->get_id()], 'changes' => ['regular_price' => '33']]);
        $this->assertSame(2, count($preview['items']));

        $applied = $this->ability('batch-variations', ['parents' => [$parent->get_id()], 'changes' => ['regular_price' => '33'], 'dry_run' => false]);
        $this->assertSame('mcp', $applied['source']);

        foreach ($parent->get_children() as $id) {
            $this->assertSame('33', wc_get_product($id)->get_regular_price());
        }

        $refused = $this->ability('batch-variations', ['ids' => [$parent->get_id()], 'changes' => ['regular_price' => '1'], 'dry_run' => false]);
        $this->assertWPError($refused);
    }

    public function test_writes_need_the_catalogs_capabilities(): void
    {
        $product = $this->simpleProduct();
        $this->actAs('editor');

        $this->assertWPError(wp_get_ability(Abilities::CATEGORY.'/apply-edit')->execute(['ids' => [$product->get_id()], 'changes' => ['regular_price' => '1'], 'dry_run' => false]));
        $this->assertWPError(wp_get_ability(Abilities::CATEGORY.'/list-batches')->execute([]));
    }
}
