<?php

namespace Tests\Unit;

use App\Services\Notifications\NotificationTemplateRenderer;
use Tests\TestCase;

class NotificationTemplateRendererTest extends TestCase
{
    private function render(string $template, array $rows, ?string $groupBy = null, bool $html = true): string
    {
        return app(NotificationTemplateRenderer::class)
            ->render($template, $rows, array_keys($rows[0] ?? []), $groupBy, [], $html);
    }

    private function poRows(): array
    {
        return [
            ['PO_NUMBER' => 'PO-1', 'VENDOR' => 'Acme', 'ITEM' => 'Paper', 'QTY' => '10'],
            ['PO_NUMBER' => 'PO-1', 'VENDOR' => 'Acme', 'ITEM' => 'Pens', 'QTY' => '5'],
            ['PO_NUMBER' => 'PO-2', 'VENDOR' => 'Globex', 'ITEM' => 'Chairs', 'QTY' => '2'],
        ];
    }

    public function test_rows_block_repeats_per_row_and_counts(): void
    {
        $out = $this->render('<p>[[ _row_count ]] items</p><ul>[[ ROWS ]]<li>[[ _row_number ]]. [[ ITEM ]]</li>[[ ENDROWS ]]</ul>', $this->poRows());

        $this->assertSame('<p>3 items</p><ul><li>1. Paper</li><li>2. Pens</li><li>3. Chairs</li></ul>', $out);
    }

    public function test_groups_with_nested_rows(): void
    {
        $template = '<p>[[ _group_count ]] POs</p>[[ GROUPS ]]<h3>[[ PO_NUMBER ]] - [[ VENDOR ]] ([[ _row_count ]])</h3>[[ ROWS ]]<i>[[ ITEM ]] x[[ QTY ]]</i>[[ ENDROWS ]][[ ENDGROUPS ]]';

        $this->assertSame(
            '<p>2 POs</p><h3>PO-1 - Acme (2)</h3><i>Paper x10</i><i>Pens x5</i><h3>PO-2 - Globex (1)</h3><i>Chairs x2</i>',
            $this->render($template, $this->poRows(), 'po_number'),
        );
    }

    public function test_table_row_with_markers_in_cells_repeats_the_whole_row(): void
    {
        // The shape a WYSIWYG editor keeps: markers inside cells, group markers in paragraphs.
        $template = '<p>[[ GROUPS ]]</p><table><tbody><tr><th>Item</th></tr><tr><td>[[ ROWS ]][[ ITEM ]]</td><td>[[ QTY ]][[ ENDROWS ]]</td></tr></tbody></table><p>[[ ENDGROUPS ]]</p>';

        $out = $this->render($template, $this->poRows(), 'PO_NUMBER');

        $this->assertSame(
            '<table><tbody><tr><th>Item</th></tr><tr><td>Paper</td><td>10</td></tr><tr><td>Pens</td><td>5</td></tr></tbody></table>'
            .'<table><tbody><tr><th>Item</th></tr><tr><td>Chairs</td><td>2</td></tr></tbody></table>',
            $out,
        );
    }

    public function test_table_tag_escapes_values_and_aligns_numbers(): void
    {
        $out = $this->render('[[ TABLE ITEM, qty ]]', [['ITEM' => '<b>x</b>', 'QTY' => '3']]);

        $this->assertStringContainsString('<th style="border:1px solid #d1d5db;padding:6px 8px;background:#f3f4f6;text-align:left;">ITEM</th>', $out);
        $this->assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $out);
        $this->assertStringContainsString('text-align:right;">3</td>', $out);
        $this->assertStringNotContainsString('<b>x</b>', $out);
    }

    public function test_values_are_escaped_and_never_re_evaluated(): void
    {
        $rows = [['NAME' => '<script>x</script>', 'NOTE' => '[[ SECRET ]]', 'SECRET' => 'hidden']];

        $out = $this->render('[[ ROWS ]][[ NAME ]] [[ NOTE ]][[ ENDROWS ]] | [[ NOTE ]]', $rows);

        $this->assertSame('&lt;script&gt;x&lt;/script&gt; [[ SECRET ]] | [[ SECRET ]]', $out);
    }

    public function test_plain_text_and_case_insensitive_names(): void
    {
        $this->assertSame('3 docs for Bob & Co', $this->render('[[ _row_count ]] docs for [[ name ]]', [
            ['NAME' => 'Bob & Co'], ['NAME' => 'Bob & Co'], ['NAME' => 'Bob & Co'],
        ], null, false));
    }

    public function test_conditionals_inside_and_around_blocks(): void
    {
        $rows = [['ITEM' => 'A', 'URGENT' => 'Y'], ['ITEM' => 'B', 'URGENT' => 'N']];

        $out = $this->render("[[ IF ITEM ]]<ul>[[ ROWS ]]<li>[[ ITEM ]][[ IF URGENT == 'Y' ]]!![[ ENDIF ]]</li>[[ ENDROWS ]]</ul>[[ ENDIF ]]", $rows);

        $this->assertSame('<ul><li>A!!</li><li>B</li></ul>', $out);
    }
}
