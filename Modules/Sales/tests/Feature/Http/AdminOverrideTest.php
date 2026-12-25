<?php

namespace Modules\Sales\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Models\JournalLine;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\CRM\Models\Customer;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\Warehouse;
use Modules\Sales\Models\Collection;
use Modules\Sales\Models\Delivery;
use Modules\Sales\Models\Invoice;
use Modules\Sales\Models\ReturnRecord;
use Modules\Sales\Models\SalesOrder;
use Modules\Sales\Models\SalesOrderLine;
use Tests\Concerns\EnsuresLedgerAccounts;
use Tests\TestCase;

/**
 * The administrator can edit and delete the sales chain (order, invoice, delivery, collection, return) in any state,
 * and everything the document did is undone with it: stock back in its batches, the books reversed, what the customer
 * owes restored. Everyone else keeps the old locks.
 *
 * The sale used throughout: 4 cartons at 100 + 10% VAT = 440 on credit, costing 50 a carton (200), from a warehouse
 * holding 10 cartons.
 */
class AdminOverrideTest extends TestCase
{
    use EnsuresLedgerAccounts, RefreshDatabase;

    private Tenant $tenant;

    private Warehouse $warehouse;

    private Customer $customer;

    private Product $product;

    private InventoryBatch $batch;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->warehouse = Warehouse::factory()->recycle($this->tenant)->create();
        $this->customer = Customer::factory()->recycle($this->tenant)->create(['credit_limit' => 100000, 'balance' => 0]);
        $this->product = Product::factory()->recycle($this->tenant)->create(['tax_pct' => 10]);
        $this->batch = InventoryBatch::factory()->recycle([$this->tenant, $this->product, $this->warehouse])->withQtyCartons(10)->create(['cost_per_carton' => 50]);
        $this->ensureLedgerAccounts($this->tenant);
        $this->admin = $this->user('Administrator');
        Sanctum::actingAs($this->admin);
    }

    // --- collections ---------------------------------------------------------------------------------------------

    public function test_deleting_a_collection_undoes_what_it_did_to_the_invoice_the_customer_and_the_books(): void
    {
        [$order, $invoice] = $this->sale();
        $collectionId = $this->collect($invoice, 200);
        $this->assertSame('240.00', $this->customer->fresh()->balance);
        $this->assertSame('200.00', $this->balanceOf('1110'));

        $this->deleteJson("/api/v1/collections/{$collectionId}")->assertNoContent();

        $this->assertNull(Collection::query()->find($collectionId));
        $this->assertDatabaseHas('invoices', ['id' => $invoice, 'paid' => '0.00', 'balance' => '440.00', 'status' => 'outstanding']);
        $this->assertSame('440.00', $this->customer->fresh()->balance);
        $this->assertSame('0.00', $this->balanceOf('1110'));
        $this->assertSame('440.00', $this->balanceOf('1200'));
        $this->assertLedgerNetsToZero($collectionId);
    }

    public function test_deleting_a_pending_collection_takes_the_money_out_of_the_held_account(): void
    {
        [$order, $invoice] = $this->sale();
        $rep = $this->repOf($order);
        Sanctum::actingAs($rep);
        $collectionId = $this->collect($invoice, 100);
        $this->assertSame('100.00', $this->balanceOf('1130'));
        Sanctum::actingAs($this->admin);

        $this->deleteJson("/api/v1/collections/{$collectionId}")->assertNoContent();

        $this->assertSame('0.00', $this->balanceOf('1130'));
        $this->assertSame('440.00', $this->balanceOf('1200'));
        $this->assertSame('0.00', $this->balanceOf('1110'));
        $this->assertDatabaseHas('invoices', ['id' => $invoice, 'paid' => '0.00', 'balance' => '440.00']);
        $this->assertLedgerNetsToZero($collectionId);
    }

    public function test_a_collection_confirmed_after_being_held_is_fully_reversed_when_deleted(): void
    {
        [$order, $invoice] = $this->sale();
        Sanctum::actingAs($this->repOf($order));
        $collectionId = $this->collect($invoice, 100);
        Sanctum::actingAs($this->user('Accountant'));
        $this->postJson("/api/v1/collections/{$collectionId}/confirm")->assertOk();
        Sanctum::actingAs($this->admin);

        $this->deleteJson("/api/v1/collections/{$collectionId}")->assertNoContent();

        $this->assertSame('0.00', $this->balanceOf('1130'));
        $this->assertSame('0.00', $this->balanceOf('1110'));
        $this->assertSame('440.00', $this->balanceOf('1200'));
        $this->assertLedgerNetsToZero($collectionId);
    }

    public function test_deleting_a_rejected_collection_only_removes_it(): void
    {
        [$order, $invoice] = $this->sale();
        Sanctum::actingAs($this->repOf($order));
        $collectionId = $this->collect($invoice, 100);
        Sanctum::actingAs($this->user('Accountant'));
        $this->postJson("/api/v1/collections/{$collectionId}/reject", ['reason' => 'Never arrived'])->assertOk();
        $entries = JournalEntry::query()->where('ref', $collectionId)->count();
        Sanctum::actingAs($this->admin);

        $this->deleteJson("/api/v1/collections/{$collectionId}")->assertNoContent();

        $this->assertSame($entries, JournalEntry::query()->where('ref', $collectionId)->count(), 'nothing new is posted: it was undone already');
        $this->assertSame('440.00', $this->balanceOf('1200'));
        $this->assertSame('440.00', $this->customer->fresh()->balance);
        $this->assertLedgerNetsToZero($collectionId);
    }

    public function test_only_the_administrator_may_delete_a_collection(): void
    {
        [$order, $invoice] = $this->sale();
        $collectionId = $this->collect($invoice, 100);

        foreach (['Accountant', 'Owner', 'Sales Manager'] as $role) {
            Sanctum::actingAs($this->user($role));
            $this->deleteJson("/api/v1/collections/{$collectionId}")->assertForbidden();
        }

        $this->assertNotNull(Collection::query()->find($collectionId));
    }

    // --- returns ---------------------------------------------------------------------------------------------------

    public function test_deleting_a_return_puts_back_what_it_did(): void
    {
        [$order, $invoice, $lineId] = $this->sale();
        $returnId = $this->returnOne($invoice, $lineId);
        $this->assertSame(7, $this->batch->fresh()->qty_cartons);

        $this->deleteJson("/api/v1/returns/{$returnId}")->assertNoContent();

        $this->assertNull(ReturnRecord::query()->find($returnId));
        $this->assertSame(6, $this->batch->fresh()->qty_cartons);
        $this->assertDatabaseHas('invoices', ['id' => $invoice, 'returned_total' => '0.00', 'balance' => '440.00', 'status' => 'outstanding']);
        $this->assertSame('440.00', $this->customer->fresh()->balance);
        $this->assertSame(['1200' => '440.00', '4100' => '400.00', '2300' => '40.00', '5100' => '200.00', '1300' => '-200.00'], $this->balances(['1200', '4100', '2300', '5100', '1300']));
        $this->assertLedgerNetsToZero($returnId);
    }

    public function test_deleting_a_return_on_a_paid_invoice_takes_the_customers_credit_away(): void
    {
        [$order, $invoice, $lineId] = $this->sale();
        $this->collect($invoice, 440);
        $returnId = $this->returnOne($invoice, $lineId);
        $this->assertSame('110.00', $this->customer->fresh()->credit_balance);

        $this->deleteJson("/api/v1/returns/{$returnId}")->assertNoContent();

        $this->assertSame('0.00', $this->customer->fresh()->credit_balance);
        $this->assertDatabaseCount('customer_credits', 0);
        $this->assertSame('0.00', $this->balanceOf('2500'));
        $this->assertDatabaseHas('invoices', ['id' => $invoice, 'returned_total' => '0.00', 'paid' => '440.00', 'balance' => '0.00', 'status' => 'paid']);
    }

    public function test_a_return_cannot_be_deleted_when_the_stock_it_put_back_is_gone(): void
    {
        [$order, $invoice, $lineId] = $this->sale();
        $returnId = $this->returnOne($invoice, $lineId);
        $this->batch->update(['qty_cartons' => 0]);

        $this->deleteJson("/api/v1/returns/{$returnId}")->assertUnprocessable();

        $this->assertNotNull(ReturnRecord::query()->find($returnId));
        $this->assertDatabaseHas('invoices', ['id' => $invoice, 'returned_total' => '110.00']);
    }

    // --- orders ----------------------------------------------------------------------------------------------------

    public function test_deleting_a_delivered_order_reverses_the_whole_chain(): void
    {
        [$order, $invoice, $lineId] = $this->sale();
        $this->collect($invoice, 200);
        $this->returnOne($invoice, $lineId);

        $this->deleteJson("/api/v1/sales-orders/{$order}")->assertNoContent();

        $this->assertNull(SalesOrder::query()->find($order));
        $this->assertDatabaseCount('deliveries', 0);
        $this->assertDatabaseCount('collections', 0);
        $this->assertDatabaseCount('returns', 0);
        $this->assertDatabaseHas('invoices', ['id' => $invoice, 'status' => 'void', 'so_id' => null]);
        $this->assertSame(10, $this->batch->fresh()->qty_cartons);
        $this->assertSame('0.00', $this->customer->fresh()->balance);
        $this->assertSame('0.00', $this->customer->fresh()->credit_balance);
        $this->assertSame(array_fill_keys(['1110', '1200', '1300', '2300', '2500', '4100', '5100'], '0.00'), $this->balances(['1110', '1200', '1300', '2300', '2500', '4100', '5100']));
        $this->assertLedgerNetsToZero($order);
        $this->assertLedgerNetsToZero($invoice);
    }

    public function test_deleting_an_invoiced_order_that_is_not_delivered_puts_its_stock_back(): void
    {
        $order = $this->orderThroughTheWarehouse(4);
        $this->putJson("/api/v1/sales-orders/{$order}/status", ['status' => 'invoiced'])->assertOk();
        $this->assertSame(6, $this->batch->fresh()->qty_cartons);

        $this->deleteJson("/api/v1/sales-orders/{$order}")->assertNoContent();

        $this->assertSame(10, $this->batch->fresh()->qty_cartons);
        $this->assertSame('0.00', $this->balanceOf('1200'));
        $this->assertSame('0.00', $this->balanceOf('1300'));
        $this->assertSame('0.00', $this->customer->fresh()->balance);
    }

    public function test_other_roles_still_cannot_delete_or_edit_an_order_that_has_moved_on(): void
    {
        [$order] = $this->sale();
        $rep = $this->repOf($order);
        $manager = $this->user('Sales Manager');
        $manager->givePermissionTo('sales-orders.delete');

        Sanctum::actingAs($rep);
        $this->putJson("/api/v1/sales-orders/{$order}", ['notes' => 'hello'])->assertUnprocessable();
        $this->deleteJson("/api/v1/sales-orders/{$order}")->assertForbidden();

        Sanctum::actingAs($manager);
        $this->deleteJson("/api/v1/sales-orders/{$order}")->assertUnprocessable();

        $this->assertNotNull(SalesOrder::query()->find($order));
        $this->assertSame(6, $this->batch->fresh()->qty_cartons);
    }

    public function test_editing_a_delivered_order_reissues_the_invoice_and_moves_stock_and_books_with_it(): void
    {
        [$order, $oldInvoice] = $this->sale();

        $response = $this->putJson("/api/v1/sales-orders/{$order}", ['lines' => [$this->line(2)]])
            ->assertOk()
            ->assertJsonPath('data.status', 'delivered')
            ->assertJsonPath('data.readiness', 'ready');

        $this->assertSame('delivered', $response->json('data.status'));
        $this->assertDatabaseHas('invoices', ['id' => $oldInvoice, 'status' => 'void']);
        $invoices = Invoice::query()->where('so_id', $order)->where('status', '!=', 'void')->get();
        $this->assertCount(1, $invoices);
        $this->assertSame('220.00', $invoices->first()->total);
        $this->assertSame(8, $this->batch->fresh()->qty_cartons);
        $this->assertSame('220.00', $this->customer->fresh()->balance);
        $this->assertSame(['1200' => '220.00', '4100' => '200.00', '2300' => '20.00', '5100' => '100.00', '1300' => '-100.00'], $this->balances(['1200', '4100', '2300', '5100', '1300']));
        $this->assertSame('delivered', Delivery::query()->where('so_id', $order)->value('status'));
    }

    public function test_editing_an_order_that_was_invoiced_but_not_delivered_keeps_it_invoiced(): void
    {
        $order = $this->orderThroughTheWarehouse(4);
        $this->putJson("/api/v1/sales-orders/{$order}/status", ['status' => 'invoiced'])->assertOk();

        $this->putJson("/api/v1/sales-orders/{$order}", ['lines' => [$this->line(3)]])->assertOk()->assertJsonPath('data.status', 'invoiced');

        $this->assertSame(7, $this->batch->fresh()->qty_cartons);
        $this->assertSame('330.00', $this->customer->fresh()->balance);
        $this->assertSame(0, Delivery::query()->where('so_id', $order)->count());
    }

    public function test_raising_the_quantity_of_an_invoiced_order_sends_it_back_to_the_warehouse_instead_of_invoicing_it_again(): void
    {
        $order = $this->orderThroughTheWarehouse(1);
        $this->putJson("/api/v1/sales-orders/{$order}/status", ['status' => 'invoiced'])->assertOk();
        $oldInvoice = Invoice::query()->where('so_id', $order)->value('id');

        $this->putJson("/api/v1/sales-orders/{$order}", ['lines' => [$this->line(2)]])
            ->assertOk()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.readiness', 'pending');

        // The sale is reversed as always: the invoice void, the stock back, nothing owed and nothing booked.
        $this->assertDatabaseHas('invoices', ['id' => $oldInvoice, 'status' => 'void']);
        $this->assertSame(0, Invoice::query()->where('so_id', $order)->where('status', '!=', 'void')->count());
        $this->assertSame(10, $this->batch->fresh()->qty_cartons);
        $this->assertSame('0.00', $this->customer->fresh()->balance);
        $this->assertSame('0.00', $this->balanceOf('1200'));
        $this->assertSame(['pending'], SalesOrderLine::query()->where('so_id', $order)->pluck('fulfilment_status')->all());

        // Nothing is invoiced until the warehouse has said the new quantity is ready ...
        $this->putJson("/api/v1/sales-orders/{$order}/status", ['status' => 'invoiced'])->assertUnprocessable();

        // ... and then the order is invoiced for it, the way any order is.
        $this->postJson("/api/v1/order-preparations/{$order}/ready")->assertOk();
        $this->putJson("/api/v1/sales-orders/{$order}/status", ['status' => 'invoiced'])->assertOk();

        $this->assertSame('220.00', Invoice::query()->where('so_id', $order)->where('status', '!=', 'void')->value('total'));
        $this->assertSame(8, $this->batch->fresh()->qty_cartons);
    }

    public function test_only_the_items_that_grew_or_changed_go_back_to_the_warehouse(): void
    {
        $other = Product::factory()->recycle($this->tenant)->create(['tax_pct' => 10]);
        InventoryBatch::factory()->recycle([$this->tenant, $other, $this->warehouse])->withQtyCartons(10)->create(['cost_per_carton' => 50]);
        $otherLine = fn (int $qty) => ['product_id' => $other->id, 'warehouse_id' => $this->warehouse->id, 'qty' => $qty, 'unit' => 'Carton', 'unit_price' => 100];

        $order = $this->postJson('/api/v1/sales-orders', [
            'customer_id' => $this->customer->id, 'order_date' => '2026-12-15', 'payment_method_id' => null, 'lines' => [$this->line(2), $otherLine(2)],
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/order-preparations/{$order}/ready")->assertOk();
        $this->putJson("/api/v1/sales-orders/{$order}/status", ['status' => 'invoiced'])->assertOk();

        // The first item is cut to 1 (the warehouse has nothing more to say about less), the second grows to 3.
        $this->putJson("/api/v1/sales-orders/{$order}", ['lines' => [$this->line(1), $otherLine(3)]])->assertOk()->assertJsonPath('data.status', 'draft');

        $status = SalesOrderLine::query()->where('so_id', $order)->pluck('fulfilment_status', 'product_id');
        $this->assertSame('ready', $status[$this->product->id]);
        $this->assertSame('pending', $status[$other->id]);
    }

    public function test_raising_the_quantity_of_a_collected_order_is_refused_and_changes_nothing(): void
    {
        [$order, $invoice] = $this->sale();
        $this->collect($invoice, 200);

        $this->putJson("/api/v1/sales-orders/{$order}", ['lines' => [$this->line(5)]])->assertUnprocessable();

        $this->assertDatabaseHas('invoices', ['id' => $invoice, 'status' => 'partial', 'paid' => '200.00']);
        $this->assertSame(1, Collection::query()->where('invoice_id', $invoice)->count());
        $this->assertSame(6, $this->batch->fresh()->qty_cartons);
        $this->assertSame(1, Invoice::query()->where('so_id', $order)->count());
        $this->assertSame('delivered', Delivery::query()->where('so_id', $order)->value('status'));
    }

    public function test_editing_a_collected_order_takes_the_same_payments_again_on_the_new_invoice(): void
    {
        [$order, $oldInvoice] = $this->sale();
        $this->collect($oldInvoice, 200);

        $this->putJson("/api/v1/sales-orders/{$order}", ['lines' => [$this->line(3)]])->assertOk();

        $invoice = Invoice::query()->where('so_id', $order)->where('status', '!=', 'void')->firstOrFail();
        $this->assertSame('330.00', $invoice->total);
        $this->assertSame('200.00', $invoice->paid);
        $this->assertSame('130.00', $invoice->balance);
        $this->assertSame('partial', $invoice->status);
        $this->assertSame('130.00', $this->customer->fresh()->balance);
        $this->assertSame('200.00', $this->balanceOf('1110'));
        $this->assertSame(1, Collection::query()->where('invoice_id', $invoice->id)->count());
        $this->assertSame(0, Collection::query()->where('invoice_id', $oldInvoice)->count());
    }

    public function test_a_collection_still_waiting_for_finance_is_still_waiting_after_the_order_is_edited(): void
    {
        [$order, $oldInvoice] = $this->sale();
        Sanctum::actingAs($this->repOf($order));
        $this->collect($oldInvoice, 200);
        Sanctum::actingAs($this->admin);

        $this->putJson("/api/v1/sales-orders/{$order}", ['lines' => [$this->line(3)]])->assertOk();

        $collection = Collection::query()->whereHas('invoice', fn ($q) => $q->where('so_id', $order)->where('status', '!=', 'void'))->firstOrFail();
        $this->assertSame('pending', $collection->status);
        $this->assertSame('200.00', $this->balanceOf('1130'));
        $this->assertSame('0.00', $this->balanceOf('1110'));
    }

    public function test_an_edit_that_leaves_the_order_worth_less_than_was_collected_changes_nothing(): void
    {
        [$order, $oldInvoice] = $this->sale();
        $this->collect($oldInvoice, 400);

        $this->putJson("/api/v1/sales-orders/{$order}", ['lines' => [$this->line(2)]])->assertUnprocessable();

        $this->assertDatabaseHas('invoices', ['id' => $oldInvoice, 'status' => 'partial', 'total' => '440.00', 'paid' => '400.00']);
        $this->assertSame(1, Collection::query()->where('invoice_id', $oldInvoice)->count());
        $this->assertSame(6, $this->batch->fresh()->qty_cartons);
        $this->assertSame('40.00', $this->customer->fresh()->balance);
        $this->assertSame(1, Invoice::query()->where('so_id', $order)->count());
    }

    public function test_an_order_with_returns_cannot_be_edited_until_they_are_deleted(): void
    {
        [$order, $invoice, $lineId] = $this->sale();
        $returnId = $this->returnOne($invoice, $lineId);

        $this->putJson("/api/v1/sales-orders/{$order}", ['lines' => [$this->line(2)]])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Delete the returns made against this order before changing its items.');
        $this->assertDatabaseHas('invoices', ['id' => $invoice, 'status' => 'outstanding']);

        $this->deleteJson("/api/v1/returns/{$returnId}")->assertNoContent();
        $this->putJson("/api/v1/sales-orders/{$order}", ['lines' => [$this->line(2)]])->assertOk();
    }

    public function test_changing_only_a_note_on_a_delivered_order_touches_nothing_else(): void
    {
        [$order, $invoice] = $this->sale();
        $entries = JournalEntry::query()->count();

        $this->putJson("/api/v1/sales-orders/{$order}", ['notes' => 'Left with the guard', 'delivery_date' => '2026-12-30'])
            ->assertOk()->assertJsonPath('data.notes', 'Left with the guard');

        $this->assertSame($entries, JournalEntry::query()->count());
        $this->assertDatabaseHas('invoices', ['id' => $invoice, 'status' => 'outstanding']);
        $this->assertSame(6, $this->batch->fresh()->qty_cartons);
    }

    // --- deliveries and invoices -----------------------------------------------------------------------------------

    public function test_the_administrator_cancels_a_delivery_even_though_money_was_collected(): void
    {
        [$order, $invoice] = $this->sale();
        $this->collect($invoice, 200);
        $deliveryId = Delivery::query()->where('so_id', $order)->value('id');

        $this->postJson("/api/v1/deliveries/{$deliveryId}/cancel", ['reason' => 'Customer refused'])->assertOk();

        $this->assertDatabaseCount('collections', 0);
        $this->assertDatabaseHas('invoices', ['id' => $invoice, 'status' => 'void']);
        $this->assertSame(10, $this->batch->fresh()->qty_cartons);
        $this->assertSame('0.00', $this->customer->fresh()->balance);
        $this->assertSame('0.00', $this->balanceOf('1110'));
        $this->assertSame('cancelled', SalesOrder::query()->find($order)->status);
    }

    public function test_the_accountant_still_cannot_cancel_a_delivery_with_collections(): void
    {
        [$order, $invoice] = $this->sale();
        $this->collect($invoice, 200);
        $deliveryId = Delivery::query()->where('so_id', $order)->value('id');
        Sanctum::actingAs($this->user('Accountant'));

        $this->postJson("/api/v1/deliveries/{$deliveryId}/cancel")->assertUnprocessable();

        $this->assertDatabaseCount('collections', 1);
        $this->assertSame(6, $this->batch->fresh()->qty_cartons);
    }

    public function test_the_administrator_voids_an_invoice_whose_goods_left_and_money_came_in(): void
    {
        [$order, $invoice] = $this->sale();
        $this->collect($invoice, 200);

        $this->postJson("/api/v1/invoices/{$invoice}/void")->assertOk()->assertJsonPath('data.status', 'void');

        $this->assertDatabaseCount('collections', 0);
        $this->assertSame(10, $this->batch->fresh()->qty_cartons);
        $this->assertSame('0.00', $this->customer->fresh()->balance);
        $this->assertSame(['1110' => '0.00', '1200' => '0.00', '4100' => '0.00', '5100' => '0.00', '1300' => '0.00'], $this->balances(['1110', '1200', '4100', '5100', '1300']));
    }

    // --- helpers ---------------------------------------------------------------------------------------------------

    private function user(string $role): User
    {
        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole($role);

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    private function line(int $qty): array
    {
        return ['product_id' => $this->product->id, 'warehouse_id' => $this->warehouse->id, 'qty' => $qty, 'unit' => 'Carton', 'unit_price' => 100];
    }

    /**
     * A delivered credit sale of 4 cartons (440 with VAT).
     *
     * @return array{0: string, 1: string, 2: string} The order, its invoice and its invoice line.
     */
    private function sale(): array
    {
        $order = $this->postJson('/api/v1/sales-orders/deliver', [
            'customer_id' => $this->customer->id, 'order_date' => '2026-12-15', 'payment_method_id' => null, 'lines' => [$this->line(4)],
        ])->assertCreated()->json('data.id');

        $invoice = $this->getJson("/api/v1/sales-orders/{$order}/invoices")->json('data.0.id');

        return [$order, $invoice, $this->getJson("/api/v1/invoices/{$invoice}/lines")->json('data.0.id')];
    }

    /**
     * An order placed the ordinary way and prepared by the warehouse, not yet invoiced.
     */
    private function orderThroughTheWarehouse(int $qty): string
    {
        $order = $this->postJson('/api/v1/sales-orders', [
            'customer_id' => $this->customer->id, 'order_date' => '2026-12-15', 'payment_method_id' => null, 'lines' => [$this->line($qty)],
        ])->assertCreated()->json('data.id');

        $this->postJson("/api/v1/order-preparations/{$order}/ready")->assertOk();

        return $order;
    }

    private function repOf(string $orderId): User
    {
        $rep = $this->user('Sales Rep');
        SalesOrder::query()->whereKey($orderId)->update(['sales_rep_id' => $rep->id]);
        $this->customer->update(['sales_rep_id' => $rep->id]);

        return $rep;
    }

    private function collect(string $invoiceId, float $amount): string
    {
        return $this->postJson("/api/v1/invoices/{$invoiceId}/collect", ['amount' => $amount, 'payment_method_id' => $this->paymentMethodId($this->tenant)])
            ->assertCreated()->json('data.id');
    }

    private function returnOne(string $invoiceId, string $lineId): string
    {
        return $this->postJson("/api/v1/invoices/{$invoiceId}/returns", ['type' => 'Sales Return', 'restocked' => true, 'lines' => [['line_id' => $lineId, 'qty' => 1]]])
            ->assertCreated()->json('data.0.id');
    }

    /**
     * Everything posted under this reference adds up to nothing on every account: what the document did to the books
     * has been undone (the entries it posted and the ones that took them back).
     */
    private function assertLedgerNetsToZero(string $ref): void
    {
        $net = JournalLine::query()
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.ref', $ref)
            ->selectRaw('journal_lines.account_code, sum(journal_lines.debit) - sum(journal_lines.credit) as net')
            ->groupBy('journal_lines.account_code')
            ->pluck('net', 'account_code');

        $this->assertNotEmpty($net, "nothing was ever posted under {$ref}");

        foreach ($net as $code => $amount) {
            $this->assertSame(0.0, round((float) $amount, 2), "account {$code} still carries {$amount} from {$ref}");
        }
    }

    private function balanceOf(string $code): string
    {
        return Account::query()->where('tenant_id', $this->tenant->id)->where('code', $code)->firstOrFail()->balance;
    }

    /**
     * @param  array<int, string>  $codes
     * @return array<string, string>
     */
    private function balances(array $codes): array
    {
        return collect($codes)->mapWithKeys(fn (string $code) => [$code => $this->balanceOf($code)])->all();
    }
}
