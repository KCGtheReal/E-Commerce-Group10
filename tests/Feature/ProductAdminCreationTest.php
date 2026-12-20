<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Filament\Resources\ProductResource\Pages\CreateProduct;
use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ProductAdminCreationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'role' => UserRole::Admin,
            'email' => 'admin@reset.store',
        ]);

        $this->category = Category::create([
            'name' => 'Tees & Tops',
            'slug' => 'tees-tops',
            'is_active' => true,
        ]);
    }

    public function test_admin_can_create_product_with_only_minimal_fields(): void
    {
        $this->actingAs($this->admin, 'admin');

        $component = Livewire::test(CreateProduct::class)
            ->fillForm([
                'category_id' => $this->category->id,
                'name' => 'Black Man',
                'base_price_cents' => 100000,
            ]);

        $images = $component->get('data.images');
        $imageKey = array_key_first($images);
        $component->set("data.images.{$imageKey}.image_url", 'https://cdn.example.com/black-man.jpg');

        $component->call('create')
            ->assertHasNoFormErrors();

        $product = Product::where('name', 'Black Man')->firstOrFail();
        $this->assertSame('black-man', $product->slug);
        $this->assertSame('RST-BLACK-MAN', $product->sku_prefix);
        $this->assertSame('Black Man', $product->description);
        $this->assertSame(100000, $product->base_price_cents);

        $this->assertCount(1, $product->variants);
        $variant = $product->variants->first();
        $this->assertSame('M', $variant->size);
        $this->assertSame('Black', $variant->color);
        $this->assertSame('#111111', $variant->color_code);
        $this->assertSame(100000, $variant->price_cents);
        $this->assertSame(10, $variant->stock_quantity);
        $this->assertStringStartsWith('RST-BLACK-MAN-M-BLA', $variant->sku);

        $this->assertCount(1, $product->images);
        $this->assertTrue($product->images->first()->is_primary);
        $this->assertSame('https://cdn.example.com/black-man.jpg', $product->images->first()->image_url);
    }

    public function test_duplicate_product_name_and_quick_add_sizes_generate_unique_slugs_and_skus(): void
    {
        $this->actingAs($this->admin, 'admin');

        Product::create([
            'category_id' => $this->category->id,
            'name' => 'Black Man',
            'slug' => 'black-man',
            'sku_prefix' => 'RST-BLACK-MAN',
            'description' => 'First item',
            'base_price_cents' => 100000,
            'is_published' => true,
        ]);

        $component = Livewire::test(CreateProduct::class)
            ->fillForm([
                'category_id' => $this->category->id,
                'name' => 'Black Man',
                'base_price_cents' => 120000,
            ]);

        $images = $component->get('data.images');
        $imageKey = array_key_first($images);
        $component->set("data.images.{$imageKey}.image_url", 'https://cdn.example.com/black-man-2.jpg');

        $component->callFormComponentAction('variants', 'addStandardSizes')
            ->call('create')
            ->assertHasNoFormErrors();

        $product = Product::where('slug', 'black-man-2')->firstOrFail();
        $this->assertCount(4, $product->variants);
        $this->assertEqualsCanonicalizing(['S', 'M', 'L', 'XL'], $product->variants->pluck('size')->all());
        $this->assertCount(4, $product->variants->pluck('sku')->unique());
        $this->assertTrue($product->variants->every(fn ($v) => $v->price_cents === 120000));
    }

    public function test_admin_can_edit_existing_product_without_losing_khmer_or_slug_fields(): void
    {
        $this->actingAs($this->admin, 'admin');

        $product = Product::create([
            'category_id' => $this->category->id,
            'name' => 'Original Tee',
            'name_km' => 'អាវដើម',
            'slug' => 'custom-original-tee',
            'sku_prefix' => 'RST-CUSTOM-01',
            'tagline' => 'Heavy cotton',
            'tagline_km' => 'កប្បាសក្រាស់',
            'description' => 'Detailed description',
            'base_price_cents' => 80000,
            'is_published' => true,
        ]);

        Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->fillForm(['base_price_cents' => 95000])
            ->call('save')
            ->assertHasNoFormErrors();

        $product->refresh();
        $this->assertSame('custom-original-tee', $product->slug);
        $this->assertSame('RST-CUSTOM-01', $product->sku_prefix);
        $this->assertSame('អាវដើម', $product->name_km);
        $this->assertSame('កប្បាសក្រាស់', $product->tagline_km);
        $this->assertSame(95000, $product->base_price_cents);
    }
}
