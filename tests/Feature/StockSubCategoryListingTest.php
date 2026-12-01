<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Business;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductStock;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StockSubCategoryListingTest extends TestCase
{
    use RefreshDatabase;

    public function test_category_filters_include_legacy_children_and_show_current_branch_stock(): void
    {
        [$business, $branch, $user] = $this->createActiveTenant();

        $category = Category::create([
            'business_id' => $business->id,
            'name' => 'Hardware',
            'slug' => 'hardware',
            'parent_id' => null,
            'is_active' => true,
        ]);

        $topLevelOnlyCategory = Category::create([
            'business_id' => $business->id,
            'name' => 'Standalone Stock',
            'slug' => 'standalone-stock',
            'parent_id' => null,
            'is_active' => true,
        ]);

        $subCategory = Category::create([
            'business_id' => $business->id,
            'name' => 'Routers',
            'slug' => 'routers',
            'parent_id' => $category->id,
            'is_active' => true,
        ]);

        Category::create([
            'business_id' => $business->id,
            'name' => 'Switches',
            'slug' => 'switches',
            'parent_id' => $category->id,
            'is_active' => true,
        ]);

        $subCategoryProduct = $this->createProduct($business, $subCategory, 'RTR-001', 'SN-RTR-001');
        ProductStock::create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'product_id' => $subCategoryProduct->id,
            'location' => 'main',
            'quantity' => 3,
        ]);

        $topLevelProduct = $this->createProduct($business, $topLevelOnlyCategory, 'TOP-001', 'SN-TOP-001');
        ProductStock::create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'product_id' => $topLevelProduct->id,
            'location' => 'main',
            'quantity' => 7,
        ]);

        $soldProduct = $this->createProduct($business, $subCategory, 'SOLD-001', 'SN-SOLD-001');
        ProductStock::create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'product_id' => $soldProduct->id,
            'location' => 'main',
            'quantity' => 0,
        ]);
        $otherBranch = Branch::create([
            'business_id' => $business->id, 'name' => 'Other Branch', 'code' => 'OTHER',
        ]);
        ProductStock::create([
            'business_id' => $business->id,
            'branch_id' => $otherBranch->id,
            'product_id' => $soldProduct->id,
            'location' => 'other',
            'quantity' => 1,
        ]);

        $this->actingAs($user)->get(route('products', ['category_id' => $subCategory->id]))
            ->assertOk()
            ->assertViewHas('products', function ($products) use ($subCategoryProduct, $soldProduct) {
                $rows = $products->getCollection()->keyBy('id');
                return $rows->count() === 2
                    && (int) $rows[$subCategoryProduct->id]->stock_on_hand === 3
                    && (int) $rows[$soldProduct->id]->stock_on_hand === 0;
            })
            ->assertSee('SN-RTR-001')
            ->assertDontSee('SN-TOP-001')
            ->assertSee('SN-SOLD-001');

        $this->get(route('products', ['category_id' => $category->id]))
            ->assertOk()
            ->assertViewHas('products', fn ($products) => $products->getCollection()->pluck('id')->sort()->values()->all()
                === collect([$subCategoryProduct->id, $soldProduct->id])->sort()->values()->all());

        $this->get(route('products'))->assertOk()->assertSee('SN-SOLD-001');

        $subCategoryProduct->stocks()->where('branch_id', $branch->id)->update(['quantity' => 0]);
        $this->get(route('products', ['category_id' => $subCategory->id]))
            ->assertOk()
            ->assertViewHas('products', fn ($products) => $products->count() === 2
                && $products->every(fn ($product) => (int) $product->stock_on_hand === 0));

        $this->get(route('products', ['category_id' => $topLevelOnlyCategory->id]))
            ->assertOk()
            ->assertViewHas('products', fn ($products) => $products->count() === 1
                && (int) $products->first()->id === $topLevelProduct->id
                && (int) $products->first()->stock_on_hand === 7);
    }

    public function test_stock_navigation_opens_live_balances_and_preserves_period_access(): void
    {
        [, , $user] = $this->createActiveTenant();
        $this->actingAs($user)->get('/stock')->assertRedirect(route('stock-control.index'));
        $this->get(route('stock-control.index'))->assertOk()->assertViewIs('pages.stock_control.index')->assertSee('Stock balances');
        $this->get(route('stock-control.periods.index'))->assertOk()->assertSee('Stock periods')->assertSee(route('stock-control.index'), false);
        $this->get(route('home'))->assertOk()->assertSee(route('stock-control.index'), false);
    }

    public function test_live_catalogue_includes_old_new_inactive_and_unstocked_products_with_location_isolation(): void
    {
        [$business, $branch, $user] = $this->createActiveTenant();
        $category = Category::create(['business_id' => $business->id, 'name' => 'Kits', 'slug' => 'kits', 'is_active' => true]);
        $old = $this->createProduct($business, $category, 'MINI-V1', 'OLD-SERIAL');
        $old->forceFill(['name' => 'Mini Kit', 'created_at' => '2026-11-01 12:00:00'])->save();
        $new = $this->createProduct($business, $category, 'MINI-V2', 'NEW-SERIAL');
        $new->forceFill(['name' => 'Mini Kit', 'created_at' => '2026-11-26 12:00:00'])->save();
        $inactive = $this->createProduct($business, $category, 'INACTIVE', 'INACTIVE-SERIAL');
        $inactive->update(['is_active' => false]);
        $unstocked = $this->createProduct($business, $category, 'NO-STOCK', 'NO-STOCK-SERIAL');
        foreach ([[$old, 'main', 3], [$old, 'warehouse', 7], [$new, 'main', 4], [$inactive, 'main', 2]] as [$product, $location, $quantity]) {
            ProductStock::create(['business_id' => $business->id, 'branch_id' => $branch->id, 'product_id' => $product->id, 'location' => $location, 'quantity' => $quantity]);
        }
        $otherBranch = Branch::create(['business_id' => $business->id, 'name' => 'Other branch', 'code' => 'SECOND']);
        ProductStock::create(['business_id' => $business->id, 'branch_id' => $otherBranch->id, 'product_id' => $old->id, 'location' => 'main', 'quantity' => 50]);
        [$foreignBusiness, $foreignBranch] = $this->createActiveTenant();
        $foreign = Product::create(['business_id' => $foreignBusiness->id, 'name' => 'Foreign product', 'sku' => 'FOREIGN', 'price' => 100, 'is_active' => true]);
        ProductStock::create(['business_id' => $foreignBusiness->id, 'branch_id' => $foreignBranch->id, 'product_id' => $foreign->id, 'location' => 'private-warehouse', 'quantity' => 90]);

        $this->actingAs($user)->withSession(['branch_id' => $branch->id])->get(route('stock-control.index'))
            ->assertOk()->assertDontSee('Foreign product')->assertDontSee('private-warehouse')
            ->assertViewHas('rows', function ($rows) use ($old, $new, $inactive, $unstocked) {
                $products = $rows->getCollection()->keyBy('id');
                return $products->count() === 4 && (int) $products[$old->id]->on_hand === 10
                    && (int) $products[$new->id]->on_hand === 4 && (int) $products[$inactive->id]->on_hand === 2
                    && (int) $products[$unstocked->id]->on_hand === 0;
            })->assertViewHas('totals', fn ($totals) => (int) $totals->products === 4 && (int) $totals->units === 16);
        $this->get(route('stock-control.index', ['location' => 'warehouse']))->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->count() === 4 && (int) $rows->firstWhere('id', $old->id)->on_hand === 7)
            ->assertViewHas('totals', fn ($totals) => (int) $totals->units === 7);
        $this->get(route('stock-control.index', ['location' => 'main']))->assertOk()
            ->assertViewHas('totals', fn ($totals) => (int) $totals->units === 9);
        $this->get(route('stock-control.index', ['status' => 'out']))->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->count() === 1 && $rows->first()->id === $unstocked->id);
        $this->withSession(['branch_id' => $otherBranch->id])->get(route('stock-control.index'))->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->count() === 4 && (int) $rows->firstWhere('id', $old->id)->on_hand === 50)
            ->assertViewHas('totals', fn ($totals) => (int) $totals->units === 50);
        $this->assertDatabaseCount('products', 5);
        $this->assertDatabaseHas('product_stocks', ['product_id' => $old->id, 'location' => 'warehouse', 'quantity' => 7]);
    }

    public function test_registration_stock_adjustment_and_sale_use_the_same_catalogue_record(): void
    {
        [$business, $branch, $user] = $this->createActiveTenant();
        $category = Category::create(['business_id' => $business->id, 'name' => 'Devices', 'slug' => 'devices', 'is_active' => true]);
        $this->actingAs($user)->post(route('products.store'), [
            'name' => 'New Device', 'category_id' => $category->id, 'cost' => 50, 'price' => 100,
            'stock' => 3, 'stock_location' => 'main', 'is_active' => 1,
        ])->assertSessionHasNoErrors()->assertRedirect(route('products'));
        $product = Product::where('business_id', $business->id)->sole();
        $this->get(route('stock-control.index'))->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->count() === 1 && $rows->first()->id === $product->id && (int) $rows->first()->on_hand === 3);
        $adjustment = ['operation_token' => (string) \Illuminate\Support\Str::uuid(), 'product_id' => $product->id,
            'location' => 'warehouse', 'mode' => 'add', 'quantity' => 2, 'expected_quantity' => 0, 'reason' => 'Opening balance'];
        $this->post(route('stock-control.adjust.store'), $adjustment)->assertSessionHasNoErrors();
        $this->post(route('stock-control.adjust.store'), $adjustment)->assertSessionHasNoErrors();
        $this->get(route('stock-control.index'))->assertOk()->assertViewHas('totals', fn ($totals) => (int) $totals->units === 5);
        $this->openTestShift($user);
        $this->get(route('sale'))->assertOk()->assertViewHas('products', fn ($products) => $products->contains('id', $product->id));
        $this->post(route('sale.store'), ['items' => [['product_id' => $product->id, 'quantity' => 1]], 'method' => 'cash'])
            ->assertSessionHasNoErrors();
        $sale = \App\Models\Sale::sole();
        $this->get(route('sale.receipt', $sale))->assertOk()->assertSee('New Device');
        $this->get(route('products.show', $product))->assertOk();
        $this->get(route('stock-control.index'))->assertOk()->assertViewHas('totals', fn ($totals) => (int) $totals->units === 4);
        $this->assertDatabaseCount('products', 1);
        $this->assertDatabaseHas('product_stocks', ['product_id' => $product->id, 'branch_id' => $branch->id, 'location' => 'main', 'quantity' => 2]);
        $this->assertDatabaseHas('product_stocks', ['product_id' => $product->id, 'branch_id' => $branch->id, 'location' => 'warehouse', 'quantity' => 2]);
    }

    public function test_catalogue_audit_is_read_only_repeatable_and_uses_the_nairobi_cutoff(): void
    {
        [$business, $branch] = $this->createActiveTenant();
        $category = Category::create(['business_id' => $business->id, 'name' => 'Kits', 'slug' => 'audit-kits']);
        $old = $this->createProduct($business, $category, 'V1', 'V1-SERIAL');
        $old->forceFill(['created_at' => '2026-11-24 20:59:59'])->save();
        $new = $this->createProduct($business, $category, 'V2', 'V2-SERIAL');
        $new->forceFill(['created_at' => '2026-11-24 21:00:00'])->save();
        ProductStock::create(['business_id' => $business->id, 'branch_id' => $branch->id, 'product_id' => $old->id, 'location' => 'main', 'quantity' => 3]);
        $before = \Illuminate\Support\Facades\DB::table('product_stocks')->get()->toJson();
        $reports = [];
        for ($i = 0; $i < 2; $i++) {
            $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('catalogue:audit', ['--business' => $business->id]));
            $reports[] = json_decode(\Illuminate\Support\Facades\Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        }
        $this->assertSame($reports[0], $reports[1]);
        $this->assertSame(2, $reports[0]['products']);
        $this->assertSame(1, $reports[0]['older_products']);
        $this->assertSame(1, $reports[0]['newer_products']);
        $this->assertSame(1, $reports[0]['products_without_stock_rows']);
        $this->assertSame([], $reports[0]['duplicate_candidates']['sku']);
        $this->assertSame([$old->id, $new->id], $reports[0]['duplicate_candidates']['name'][0]['product_ids']);
        $this->assertSame(0, $reports[0]['planned_data_changes']);
        $this->assertSame($before, \Illuminate\Support\Facades\DB::table('product_stocks')->get()->toJson());
        $this->assertDatabaseCount('products', 2);
        $this->artisan('catalogue:audit', ['--business' => $business->id, '--since' => '2026-02-30'])->assertFailed();
    }

    public function test_branch_stock_index_migration_retries_preserve_rows_and_rollback_refuses_to_merge(): void
    {
        [$business, $branch] = $this->createActiveTenant();
        $category = Category::create(['business_id' => $business->id, 'name' => 'Kits', 'slug' => 'index-kits']);
        $product = $this->createProduct($business, $category, 'INDEX', 'INDEX-SERIAL');
        ProductStock::create(['business_id' => $business->id, 'branch_id' => $branch->id, 'product_id' => $product->id, 'location' => 'main', 'quantity' => 3]);
        $migration = require database_path('migrations/2026_12_01_180000_scope_product_stock_uniqueness_to_branch.php');
        $before = \Illuminate\Support\Facades\DB::table('product_stocks')->get()->toJson();
        $migration->down();
        $migration->up();
        $migration->up();
        $this->assertSame($before, \Illuminate\Support\Facades\DB::table('product_stocks')->get()->toJson());
        $other = Branch::create(['business_id' => $business->id, 'name' => 'Second', 'code' => 'SECOND']);
        ProductStock::create(['business_id' => $business->id, 'branch_id' => $other->id, 'product_id' => $product->id, 'location' => 'main', 'quantity' => 7]);
        try {
            $migration->down();
            $this->fail('Rollback must refuse to merge separate branch balances.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('separate branch balances', $exception->getMessage());
        }
        $this->assertSame(2, \Illuminate\Support\Facades\DB::table('product_stocks')->count());
        $this->assertSame(10, (int) \Illuminate\Support\Facades\DB::table('product_stocks')->sum('quantity'));
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasIndex('product_stocks', 'product_stocks_product_branch_location_unique'));
        try {
            ProductStock::create(['business_id' => $business->id, 'branch_id' => $branch->id, 'product_id' => $product->id, 'location' => 'main', 'quantity' => 99]);
            $this->fail('The same branch and location must not have duplicate balances.');
        } catch (\Illuminate\Database\UniqueConstraintViolationException $exception) {
            $this->assertSame(2, \Illuminate\Support\Facades\DB::table('product_stocks')->count());
        }
    }

    private function createProduct(Business $business, Category $category, string $sku, string $serialNumber): Product
    {
        return Product::create([
            'business_id' => $business->id,
            'name' => $category->name . ' Product',
            'sku' => $sku,
            'serial_number' => $serialNumber,
            'category_id' => $category->id,
            'cost' => 1000,
            'price' => 1500,
            'stock_alert' => 1,
            'recorded_at' => now()->toDateString(),
            'is_active' => true,
        ]);
    }

    private function createActiveTenant(): array
    {
        $business = Business::create([
            'name' => 'Test Business',
            'slug' => 'test-business-' . uniqid(),
            'billing_email' => 'owner@example.com',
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

        $user = User::factory()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'role' => User::ROLE_OWNER,
        ]);

        return [$business, $branch, $user];
    }
}
