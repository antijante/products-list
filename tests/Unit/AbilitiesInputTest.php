<?php

namespace Antijante\ProductsList\Tests\Unit;

use Antijante\ProductsList\Mcp\Operations;
use PHPUnit\Framework\TestCase;

/**
 * What the abilities accept: the edit's keys, the list's filters and the
 * cap on ids per call.
 */
class AbilitiesInputTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $fields = [
        ['id' => 'i18n:se.name', 'editable' => true, 'path' => 'i18n.se.name.value', 'writePath' => 'i18n.se.name'],
        ['id' => 'shop_note', 'editable' => true, 'path' => 'shop.note', 'writePath' => null],
        ['id' => 'shown_only', 'editable' => false, 'path' => 'shown_only', 'writePath' => null],
    ];

    public function test_core_keys_extension_keys_and_declared_fields_make_one_body(): void
    {
        $parsed = Operations::body([
            'regular_price' => '189',
            'i18n' => ['fi' => ['name' => 'Saapas']],
            'i18n:se.name' => 'Saga',
            'shop_note' => 'Hi',
            'inventory_delta' => -2,
        ], ['i18n', 'shop'], $this->fields);

        $this->assertTrue($parsed['ok']);
        $this->assertSame([
            'regular_price' => '189',
            'i18n' => ['fi' => ['name' => 'Saapas'], 'se' => ['name' => 'Saga']],
            'shop' => ['note' => 'Hi'],
            'inventory_delta' => -2,
        ], $parsed['body']);
    }

    public function test_unknown_reserved_and_read_only_keys_refuse_the_whole_edit(): void
    {
        foreach (['nope', 'type', 'id', '_wcpl_expect', 'shown_only', 'meta_data'] as $key) {
            $parsed = Operations::body(['regular_price' => '1', $key => 'x'], ['i18n'], $this->fields);

            $this->assertFalse($parsed['ok'], $key);
            $this->assertSame('wc_products_list_unknown_field', $parsed['code']);
            $this->assertStringContainsString($key, $parsed['message']);
            $this->assertContains('i18n', $parsed['allowed']);
            $this->assertContains('i18n:se.name', $parsed['allowed']);
        }

        $this->assertSame('wc_products_list_no_changes', Operations::body([], [], [])['code']);
    }

    public function test_meta_data_only_when_an_integration_writes_under_it(): void
    {
        $parsed = Operations::body(['meta_data' => [['key' => '_x', 'value' => '1']]], ['meta_data'], []);

        $this->assertTrue($parsed['ok']);
        $this->assertSame([['key' => '_x', 'value' => '1']], $parsed['body']['meta_data']);
    }

    public function test_filters_take_the_list_params_and_bracketed_extension_params(): void
    {
        $parsed = Operations::filterParams([
            'tab' => 'publish',
            'antijante_i18n[lang]' => 'sv',
            'antijante_i18n[status]' => 'missing',
        ], ['tab', 'category', 'antijante_i18n', 'per_page']);

        $this->assertTrue($parsed['ok']);
        $this->assertSame(['tab' => 'publish', 'antijante_i18n' => ['lang' => 'sv', 'status' => 'missing']], $parsed['params']);

        $refused = Operations::filterParams(['per_page' => 500, 'nope' => 1], ['tab', 'per_page']);
        $this->assertFalse($refused['ok']);
        $this->assertSame('wc_products_list_unknown_filter', $refused['code']);
        $this->assertStringContainsString('per_page', $refused['message']);
        $this->assertStringContainsString('nope', $refused['message']);
    }

    public function test_ids_per_call_follow_the_smallest_cap(): void
    {
        $this->assertSame(100, Operations::MAX_IDS);
        $this->assertSame(100, Operations::limit([100, 100, 100]));
        $this->assertSame(40, Operations::limit([100, 40, 100]));
        $this->assertSame(100, Operations::limit([500]));
        $this->assertSame(1, Operations::limit([0]));
    }

    public function test_run_action_never_offers_a_permanent_delete(): void
    {
        $this->assertArrayNotHasKey('delete', Operations::ACTIONS);
        $this->assertSame(['publish', 'draft', 'feature', 'unfeature', 'duplicate', 'trash', 'restore'], array_keys(Operations::ACTIONS));
    }
}
