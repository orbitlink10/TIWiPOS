<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Business;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductStock;
use App\Models\Sale;
use App\Models\Subscription;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class TenantSalesIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_sales_history_and_receipts_are_isolated_per_business(): void
    {
        [$firstBusiness, $firstBranch, $firstOwner] = $this->createActiveTenant('Alpha Retail', 'alpha@example.com');
        [$secondBusiness, $secondBranch, $secondOwner] = $this->createActiveTenant('Beta Stores', 'beta@example.com');

        $firstProduct = $this->createProductWithStock($firstBusiness->id, $firstBranch->id, 'alpha');
        $secondProduct = $this->createProductWithStock($secondBusiness->id, $secondBranch->id, 'beta');

        $this->openTestShift($firstOwner);
        $this->actingAs($firstOwner)->post(route('sale.store'), [
            'items' => [
                ['product_id' => $firstProduct->id, 'quantity' => 1],
            ],
            'method' => 'cash',
            'customer_name' => 'Alpha Customer',
            'apply_tax' => 0,
        ])->assertRedirect();

        $this->travel(1)->seconds();

        $this->openTestShift($secondOwner);
        $this->actingAs($secondOwner)->post(route('sale.store'), [
            'items' => [
                ['product_id' => $secondProduct->id, 'quantity' => 1],
            ],
            'method' => 'mobile',
            'customer_name' => 'Beta Customer',
            'apply_tax' => 0,
        ])->assertRedirect();

        $firstSale = Sale::withoutGlobalScopes()
            ->where('business_id', $firstBusiness->id)
            ->latest('id')
            ->firstOrFail();

        $secondSale = Sale::withoutGlobalScopes()
            ->where('business_id', $secondBusiness->id)
            ->latest('id')
            ->firstOrFail();

        $firstHistory = $this->actingAs($firstOwner)->get(route('sales.index'));
        $firstHistory->assertOk();
        $firstHistory->assertSee($firstSale->sale_number);
        $firstHistory->assertDontSee($secondSale->sale_number);

        $secondHistory = $this->actingAs($secondOwner)->get(route('sales.index'));
        $secondHistory->assertOk();
        $secondHistory->assertSee($secondSale->sale_number);
        $secondHistory->assertDontSee($firstSale->sale_number);

        $this->actingAs($firstOwner)
            ->get(route('sale.receipt', $secondSale))
            ->assertNotFound();
    }

    public function test_sale_creation_rejects_products_from_another_business(): void
    {
        [$firstBusiness, $firstBranch, $firstOwner] = $this->createActiveTenant('Gamma Retail', 'gamma@example.com');
        [$secondBusiness, $secondBranch] = $this->createActiveTenant('Delta Stores', 'delta@example.com');

        $foreignProduct = $this->createProductWithStock($secondBusiness->id, $secondBranch->id, 'foreign');

        $this->openTestShift($firstOwner);
        $response = $this->actingAs($firstOwner)
            ->from(route('sale'))
            ->post(route('sale.store'), [
                'items' => [
                    ['product_id' => $foreignProduct->id, 'quantity' => 1],
                ],
                'method' => 'cash',
                'apply_tax' => 0,
            ]);

        $response->assertRedirect(route('sale'));
        $response->assertSessionHasErrors('items.0.product_id');

        $this->assertDatabaseMissing('sales', [
            'business_id' => $firstBusiness->id,
        ]);
    }

    public function test_product_creation_rejects_category_and_supplier_from_another_business(): void
    {
        [$firstBusiness, , $firstOwner] = $this->createActiveTenant('Catalog One', 'catalog-one@example.com');
        [$secondBusiness] = $this->createActiveTenant('Catalog Two', 'catalog-two@example.com');

        $foreignParentCategory = Category::create([
            'business_id' => $secondBusiness->id,
            'name' => 'Foreign Category',
            'slug' => 'foreign-category',
            'parent_id' => null,
            'is_active' => true,
        ]);

        $foreignCategory = Category::create([
            'business_id' => $secondBusiness->id,
            'name' => 'Foreign Sub-Category',
            'slug' => 'foreign-sub-category',
            'parent_id' => $foreignParentCategory->id,
            'is_active' => true,
        ]);

        $foreignSupplier = Supplier::create([
            'business_id' => $secondBusiness->id,
            'name' => 'Foreign Supplier',
            'is_active' => true,
        ]);

        $response = $this->actingAs($firstOwner)
            ->from(route('products.create'))
            ->post(route('products.store'), [
                'name' => 'Tenant Scoped Product',
                'sku' => 'TENANT-' . Str::upper(Str::random(6)),
                'serial_number' => 'SERIAL-' . Str::upper(Str::random(8)),
                'category_id' => $foreignCategory->id,
                'supplier_id' => $foreignSupplier->id,
                'cost' => 100,
                'price' => 150,
                'stock' => 1,
                'is_active' => 1,
            ]);

        $response->assertRedirect(route('products.create'));
        $response->assertSessionHasErrors(['category_id', 'supplier_id']);

        $this->assertDatabaseMissing('products', [
            'name' => 'Tenant Scoped Product',
            'business_id' => $firstBusiness->id,
        ]);
    }

    public function test_sale_rejects_repeated_serials_and_serial_quantities_above_one(): void
    {
        [$business, $branch, $owner] = $this->createActiveTenant('Serial Retail', 'serial@example.com');
        $product = $this->createProductWithStock($business->id, $branch->id, 'serial');
        $otherProduct = $this->createProductWithStock($business->id, $branch->id, 'other-serial');
        $otherProduct->update(['serial_number' => strtolower($product->serial_number)]);
        $this->openTestShift($owner);

        foreach ([
            [['product_id' => $product->id, 'quantity' => 2]],
            [['product_id' => $product->id, 'quantity' => 1], ['product_id' => $product->id, 'quantity' => 1]],
            [['product_id' => $product->id, 'quantity' => 1], ['product_id' => $otherProduct->id, 'quantity' => 1]],
        ] as $items) {
            $this->actingAs($owner)->post(route('sale.store'), ['items' => $items, 'method' => 'cash'])
                ->assertSessionHasErrors('items');
        }

        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseHas('product_stocks', ['product_id' => $product->id, 'quantity' => 10]);
    }

    public function test_sold_serial_cannot_be_sold_again_even_in_another_branch(): void
    {
        [$business, $branch, $owner] = $this->createActiveTenant('Sold Serial', 'sold@example.com');
        $product = $this->createProductWithStock($business->id, $branch->id, 'sold');
        $this->openTestShift($owner);
        $data = ['items' => [['product_id' => $product->id, 'quantity' => 1]], 'method' => 'cash'];
        $this->actingAs($owner)->post(route('sale.store'), $data)->assertSessionHasNoErrors();
        $sale = Sale::firstOrFail();
        $this->put(route('sales.update', $sale), $data)->assertSessionHasNoErrors();
        $this->post(route('sale.store'), $data)->assertSessionHasErrors('items');

        $otherBranch = Branch::create(['business_id' => $business->id, 'name' => 'Other', 'code' => 'OTHER']);
        ProductStock::create(['business_id' => $business->id, 'branch_id' => $otherBranch->id,
            'product_id' => $product->id, 'location' => 'main', 'quantity' => 5]);
        $otherCashier = User::factory()->create(['business_id' => $business->id, 'branch_id' => $otherBranch->id, 'role' => 'cashier']);
        $this->openTestShift($otherCashier);
        $this->post(route('sale.store'), $data)
            ->assertSessionHasErrors('items');
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseHas('product_stocks', ['product_id' => $product->id, 'branch_id' => $branch->id, 'quantity' => 9]);
    }

    public function test_edit_cannot_reuse_a_sold_serial_or_increase_serial_quantity(): void
    {
        [$business, $branch, $owner] = $this->createActiveTenant('Edit Serial', 'edit-serial@example.com');
        $product = $this->createProductWithStock($business->id, $branch->id, 'first');
        $other = $this->createProductWithStock($business->id, $branch->id, 'second');
        $this->openTestShift($owner);
        foreach ([$product, $other] as $unit) {
            $this->actingAs($owner)->post(route('sale.store'), [
                'items' => [['product_id' => $unit->id, 'quantity' => 1]], 'method' => 'cash',
            ])->assertSessionHasNoErrors();
        }
        $sale = Sale::latest('id')->firstOrFail();
        foreach ([[$product, 1], [$other, 2]] as [$unit, $quantity]) {
            $this->put(route('sales.update', $sale), [
                'items' => [['product_id' => $unit->id, 'quantity' => $quantity]], 'method' => 'cash',
            ])->assertSessionHasErrors('items');
        }
        $this->assertDatabaseCount('sale_items', 2);
        $this->assertDatabaseHas('product_stocks', ['product_id' => $other->id, 'quantity' => 9]);
    }

    public function test_deleting_sale_restores_stock_and_removes_payment_and_items(): void
    {
        [$business, $branch, $owner] = $this->createActiveTenant('Delete Retail', 'delete@example.com');
        $product = $this->createProductWithStock($business->id, $branch->id, 'delete');
        $product->update(['serial_number' => null]);
        $this->openTestShift($owner);
        $this->actingAs($owner)->post(route('sale.store'), [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'method' => 'cash',
        ])->assertRedirect();
        $sale = Sale::firstOrFail();
        $this->assertDatabaseHas('product_stocks', ['product_id' => $product->id, 'quantity' => 8]);
        $this->get(route('sales.index'))->assertSee(route('sales.destroy', $sale), false);
        $this->delete(route('sales.destroy', $sale))->assertRedirect(route('sales.index'));
        $this->assertDatabaseMissing('sales', ['id' => $sale->id]);
        $this->assertDatabaseMissing('sale_items', ['sale_id' => $sale->id]);
        $this->assertDatabaseMissing('payments', ['sale_id' => $sale->id]);
        $this->assertDatabaseMissing('stock_movements', ['reference_type' => 'sale', 'reference_id' => $sale->id]);
        $this->assertDatabaseHas('product_stocks', ['product_id' => $product->id, 'branch_id' => $branch->id, 'quantity' => 10]);
        $this->delete(route('sales.destroy', $sale))->assertNotFound();
        $this->assertDatabaseHas('product_stocks', ['product_id' => $product->id, 'quantity' => 10]);
    }

    public function test_deleting_sale_is_restricted_to_authorized_tenant_users(): void
    {
        [$business, $branch, $owner] = $this->createActiveTenant('Protected Retail', 'protected@example.com');
        [, , $otherOwner] = $this->createActiveTenant('Other Retail', 'other@example.com');
        $product = $this->createProductWithStock($business->id, $branch->id, 'protected');
        $this->openTestShift($owner);
        $this->actingAs($owner)->post(route('sale.store'), [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'method' => 'cash',
        ])->assertRedirect();
        $sale = Sale::firstOrFail();
        $this->actingAs($otherOwner)->delete(route('sales.destroy', $sale))->assertNotFound();
        $cashier = User::factory()->create([
            'business_id' => $business->id, 'branch_id' => $branch->id, 'role' => 'cashier',
        ]);
        $this->actingAs($cashier)->delete(route('sales.destroy', $sale))->assertForbidden();
        $this->assertDatabaseHas('sales', ['id' => $sale->id]);
        $this->assertDatabaseHas('product_stocks', ['product_id' => $product->id, 'quantity' => 9]);
    }

    private function createActiveTenant(string $name, string $billingEmail): array
    {
        $business = Business::create([
            'name' => $name,
            'slug' => str($name)->slug() . '-' . Str::lower(Str::random(6)),
            'billing_email' => $billingEmail,
            'status' => 'active',
            'subscription_status' => 'active',
            'current_period_start' => now()->toDateString(),
            'current_period_end' => now()->addMonth()->toDateString(),
        ]);

        $branch = Branch::create([
            'business_id' => $business->id,
            'name' => 'Main Branch',
            'code' => 'MAIN',
            'is_default' => true,
        ]);

        Subscription::create([
            'business_id' => $business->id,
            'plan' => 'standard',
            'interval' => 'monthly',
            'status' => 'active',
            'amount' => 0,
            'currency' => 'KES',
            'period_start' => now()->toDateString(),
            'period_end' => now()->addMonth()->toDateString(),
            'grace_until' => now()->addDays(3),
            'last_payment_at' => now(),
        ]);

        $owner = User::factory()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'role' => User::ROLE_OWNER,
            'is_active' => true,
        ]);

        return [$business, $branch, $owner];
    }

    private function createProductWithStock(int $businessId, int $branchId, string $prefix): Product
    {
        $token = Str::upper(Str::random(8));

        $product = Product::create([
            'business_id' => $businessId,
            'name' => ucfirst($prefix) . ' Product ' . $token,
            'sku' => $prefix . '-SKU-' . $token,
            'serial_number' => $prefix . '-SER-' . $token,
            'cost' => 50,
            'price' => 100,
            'stock_alert' => 0,
            'is_active' => true,
        ]);

        ProductStock::create([
            'business_id' => $businessId,
            'branch_id' => $branchId,
            'product_id' => $product->id,
            'location' => 'main',
            'quantity' => 10,
        ]);

        return $product;
    }
}
