<?php

namespace Modules\Inventory\Tests\Unit\Support;

use Modules\Inventory\Support\BatchQuantity;
use PHPUnit\Framework\TestCase;

class BatchQuantityTest extends TestCase
{
    public function test_total_counts_loose_packs_on_top_of_whole_cartons(): void
    {
        $this->assertSame(47750, BatchQuantity::total(238, 150, 200));
        $this->assertSame(0, BatchQuantity::total(0, 0, 200));
    }

    public function test_split_returns_whole_cartons_and_the_loose_remainder(): void
    {
        $this->assertSame(['cartons' => 238, 'packs' => 150], BatchQuantity::split(47750, 200));
        $this->assertSame(['cartons' => 240, 'packs' => 0], BatchQuantity::split(48000, 200));
        $this->assertSame(['cartons' => 0, 'packs' => 199], BatchQuantity::split(199, 200));
    }

    public function test_a_carton_of_one_pack_never_leaves_a_remainder(): void
    {
        $this->assertSame(['cartons' => 7, 'packs' => 0], BatchQuantity::split(7, 1));
    }
}
