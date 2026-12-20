<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\ProductResource\Pages;
use App\Models\Product;
use App\Models\ProductVariant;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Str;

class ProductResource extends Resource
{
    protected static ?string $model = Product::class;

    protected static ?string $navigationIcon = 'heroicon-o-squares-2x2';

    protected static ?string $navigationGroup = 'Catalog & Inventory';

    protected static ?int $navigationSort = 1;

    public static function getNavigationBadge(): ?string
    {
        $lowStock = ProductVariant::where('stock_quantity', '<=', 5)->count();

        return $lowStock > 0 ? "{$lowStock} low" : null;
    }

    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'danger';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Variants with critical or low inventory';
    }

    /**
     * Generate a URL-safe unique slug from the product name.
     */
    public static function generateUniqueSlug(string $name, ?int $ignoreProductId = null): string
    {
        $base = Str::slug($name);
        if ($base === '') {
            $base = 'product';
        }

        $candidate = $base;
        $counter = 2;

        while (
            Product::query()
                ->where('slug', $candidate)
                ->when($ignoreProductId, fn ($query) => $query->whereKeyNot($ignoreProductId))
                ->exists()
        ) {
            $candidate = "{$base}-{$counter}";
            $counter++;
        }

        return $candidate;
    }

    /**
     * Generate a clean uppercase SKU prefix from the product name.
     */
    public static function generateSkuPrefix(string $name): string
    {
        $slug = Str::upper(Str::slug($name));
        if ($slug === '') {
            return 'RST-ITEM';
        }

        $compact = Str::limit($slug, 14, '');
        $compact = trim($compact, '-');

        return 'RST-'.($compact !== '' ? $compact : 'ITEM');
    }

    /**
     * Generate a unique variant SKU from prefix, size, and color.
     *
     * @param  array<int, string>  $usedSkus
     */
    public static function generateUniqueVariantSku(
        string $prefix,
        string $size,
        string $color,
        array $usedSkus = [],
        ?int $ignoreVariantId = null
    ): string {
        $cleanPrefix = trim(Str::upper(preg_replace('/[^A-Za-z0-9\-]+/', '-', $prefix) ?? ''), '-');
        if ($cleanPrefix === '') {
            $cleanPrefix = 'RST';
        }

        $cleanSize = Str::upper(trim($size)) ?: 'M';
        $colorSlug = Str::upper(Str::slug($color));
        $colorAbbr = substr(str_replace('-', '', $colorSlug), 0, 3) ?: 'DEF';

        $base = "{$cleanPrefix}-{$cleanSize}-{$colorAbbr}";
        $candidate = $base;
        $counter = 2;

        while (
            in_array($candidate, $usedSkus, true) ||
            ProductVariant::query()
                ->where('sku', $candidate)
                ->when($ignoreVariantId, fn ($query) => $query->whereKeyNot($ignoreVariantId))
                ->exists()
        ) {
            $candidate = "{$base}-{$counter}";
            $counter++;
        }

        return $candidate;
    }

    /**
     * Auto-fill optional/derived product, variant, and image fields before validation.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function normalizeSubmissionData(array $data, ?Product $record = null): array
    {
        $name = trim((string) ($data['name'] ?? ''));

        if (blank($data['slug'] ?? null) && $name !== '') {
            $data['slug'] = static::generateUniqueSlug($name, $record?->id);
        }

        if ((blank($data['sku_prefix'] ?? null) || ($record === null && ($data['sku_prefix'] ?? '') === 'RST')) && $name !== '') {
            $data['sku_prefix'] = static::generateSkuPrefix($name);
        }

        if (blank($data['description'] ?? null) && $name !== '') {
            $data['description'] = $name;
        }

        $prefix = (string) ($data['sku_prefix'] ?? 'RST');
        $basePrice = is_numeric($data['base_price_cents'] ?? null) && (int) $data['base_price_cents'] > 0
            ? (int) $data['base_price_cents']
            : 100000;

        if (! empty($data['images']) && is_array($data['images'])) {
            $hasPrimary = collect($data['images'])->contains(fn ($img) => ! empty($img['is_primary']));
            $order = 0;

            foreach ($data['images'] as $key => $image) {
                $data['images'][$key]['sort_order'] = $order;
                if (! $hasPrimary && $order === 0) {
                    $data['images'][$key]['is_primary'] = true;
                }
                $order++;
            }
        }

        if (! empty($data['variants']) && is_array($data['variants'])) {
            $usedSkus = [];

            foreach ($data['variants'] as $key => $variant) {
                $size = trim((string) ($variant['size'] ?? '')) ?: 'M';
                $color = trim((string) ($variant['color'] ?? '')) ?: 'Black';
                $colorCode = trim((string) ($variant['color_code'] ?? '')) ?: '#111111';
                $price = is_numeric($variant['price_cents'] ?? null) && (int) $variant['price_cents'] > 0
                    ? (int) $variant['price_cents']
                    : $basePrice;
                $stock = is_numeric($variant['stock_quantity'] ?? null)
                    ? (int) $variant['stock_quantity']
                    : 10;

                $variantId = isset($variant['id']) && is_numeric($variant['id']) ? (int) $variant['id'] : null;
                $sku = trim((string) ($variant['sku'] ?? ''));

                if ($sku === '' || in_array($sku, $usedSkus, true)) {
                    $sku = static::generateUniqueVariantSku($prefix, $size, $color, $usedSkus, $variantId);
                }

                $usedSkus[] = $sku;

                $data['variants'][$key]['size'] = $size;
                $data['variants'][$key]['color'] = $color;
                $data['variants'][$key]['color_code'] = $colorCode;
                $data['variants'][$key]['price_cents'] = $price;
                $data['variants'][$key]['stock_quantity'] = $stock;
                $data['variants'][$key]['sku'] = $sku;
            }
        }

        return $data;
    }

    /**
     * Sync auto-generated variant SKUs in live form state when product name/prefix changes.
     */
    protected static function syncVariantSkusInForm(Get $get, Set $set, string $prefix): void
    {
        $variants = $get('variants');
        if (! is_array($variants)) {
            return;
        }

        $usedSkus = [];
        foreach ($variants as $key => $variant) {
            $existingSku = trim((string) ($variant['sku'] ?? ''));
            $isAutoSku = $existingSku === '' || str_starts_with($existingSku, 'RST-');

            $size = (string) ($variant['size'] ?? 'M');
            $color = (string) ($variant['color'] ?? 'Black');

            if ($isAutoSku) {
                $newSku = static::generateUniqueVariantSku($prefix, $size, $color, $usedSkus);
                $variants[$key]['sku'] = $newSku;
                $usedSkus[] = $newSku;
            } else {
                $usedSkus[] = $existingSku;
            }
        }

        $set('variants', $variants);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Group::make()
                    ->schema([
                        Forms\Components\Section::make('1. Product Essentials')
                            ->description('Just pick a category, enter a product name, and set a price on the right.')
                            ->schema([
                                Forms\Components\Select::make('category_id')
                                    ->label('Category')
                                    ->relationship('category', 'name')
                                    ->required()
                                    ->searchable()
                                    ->preload(),

                                Forms\Components\TextInput::make('name')
                                    ->label('Product Name (English)')
                                    ->placeholder('e.g. Heavyweight Boxy Tee')
                                    ->required()
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(function (?string $state, Get $get, Set $set, string $operation): void {
                                        if ($operation !== 'create' || blank($state)) {
                                            return;
                                        }

                                        $set('slug', static::generateUniqueSlug($state));

                                        $currentPrefix = (string) ($get('sku_prefix') ?? 'RST');
                                        if ($currentPrefix === 'RST' || str_starts_with($currentPrefix, 'RST-')) {
                                            $newPrefix = static::generateSkuPrefix($state);
                                            $set('sku_prefix', $newPrefix);
                                            static::syncVariantSkusInForm($get, $set, $newPrefix);
                                        }
                                    }),

                                Forms\Components\Textarea::make('description')
                                    ->label('Description (Optional)')
                                    ->placeholder('Describe fabric, fit, or care... Leave blank to auto-use the product name.')
                                    ->rows(2)
                                    ->columnSpanFull(),
                            ])->columns(2),

                        Forms\Components\Section::make('2. Product Images')
                            ->schema([
                                Forms\Components\Repeater::make('images')
                                    ->relationship()
                                    ->hiddenLabel()
                                    ->orderColumn('sort_order')
                                    ->schema([
                                        Forms\Components\TextInput::make('image_url')
                                            ->label('Image URL / Path')
                                            ->placeholder('https://...')
                                            ->required()
                                            ->columnSpan(3),

                                        Forms\Components\Toggle::make('is_primary')
                                            ->label('Cover Photo')
                                            ->default(true)
                                            ->inline(false)
                                            ->columnSpan(1),
                                    ])
                                    ->columns(4)
                                    ->addActionLabel('+ Add another image')
                                    ->defaultItems(1),
                            ]),

                        Forms\Components\Section::make('3. Sizes & Stock (Variants)')
                            ->description('One default variant is pre-filled for you, or click Quick Add S–XL.')
                            ->schema([
                                Forms\Components\Repeater::make('variants')
                                    ->relationship()
                                    ->label('Variants List')
                                    ->hintAction(
                                        Forms\Components\Actions\Action::make('addStandardSizes')
                                            ->label('+ Quick Add S, M, L, XL')
                                            ->color('primary')
                                            ->action(function (Get $get, Set $set): void {
                                                $variants = $get('variants') ?? [];
                                                $prefix = (string) ($get('sku_prefix') ?: static::generateSkuPrefix((string) ($get('name') ?? '')));
                                                $price = is_numeric($get('base_price_cents')) && (int) $get('base_price_cents') > 0
                                                    ? (int) $get('base_price_cents')
                                                    : 100000;

                                                $existingSizes = collect($variants)->pluck('size')->all();
                                                $usedSkus = collect($variants)->pluck('sku')->filter()->values()->all();

                                                foreach (['S', 'M', 'L', 'XL'] as $size) {
                                                    if (in_array($size, $existingSizes, true)) {
                                                        continue;
                                                    }
                                                    $sku = static::generateUniqueVariantSku($prefix, $size, 'Black', $usedSkus);
                                                    $usedSkus[] = $sku;

                                                    $variants[Str::uuid()->toString()] = [
                                                        'size' => $size,
                                                        'color' => 'Black',
                                                        'color_code' => '#111111',
                                                        'stock_quantity' => 10,
                                                        'price_cents' => $price,
                                                        'sku' => $sku,
                                                    ];
                                                }

                                                $set('variants', $variants);
                                            })
                                    )
                                    ->schema([
                                        Forms\Components\Select::make('size')
                                            ->options([
                                                'XS' => 'XS',
                                                'S' => 'S',
                                                'M' => 'M',
                                                'L' => 'L',
                                                'XL' => 'XL',
                                                'XXL' => 'XXL',
                                                'OS' => 'One Size',
                                            ])
                                            ->default('M')
                                            ->required()
                                            ->live()
                                            ->afterStateUpdated(function (?string $state, Get $get, Set $set): void {
                                                $prefix = (string) ($get('../../sku_prefix') ?: 'RST');
                                                $color = (string) ($get('color') ?: 'Black');
                                                $currentSku = (string) ($get('sku') ?? '');
                                                if ($currentSku === '' || str_starts_with($currentSku, 'RST')) {
                                                    $set('sku', static::generateUniqueVariantSku($prefix, (string) ($state ?: 'M'), $color));
                                                }
                                            }),

                                        Forms\Components\TextInput::make('color')
                                            ->label('Color Name')
                                            ->default('Black')
                                            ->placeholder('e.g. Black')
                                            ->required()
                                            ->live(onBlur: true)
                                            ->afterStateUpdated(function (?string $state, Get $get, Set $set): void {
                                                $prefix = (string) ($get('../../sku_prefix') ?: 'RST');
                                                $size = (string) ($get('size') ?: 'M');
                                                $currentSku = (string) ($get('sku') ?? '');
                                                if ($currentSku === '' || str_starts_with($currentSku, 'RST')) {
                                                    $set('sku', static::generateUniqueVariantSku($prefix, $size, (string) ($state ?: 'Black')));
                                                }
                                            }),

                                        Forms\Components\ColorPicker::make('color_code')
                                            ->label('Color Swatch')
                                            ->default('#111111'),

                                        Forms\Components\TextInput::make('stock_quantity')
                                            ->label('Stock Qty')
                                            ->numeric()
                                            ->default(10)
                                            ->required(),

                                        Forms\Components\TextInput::make('price_cents')
                                            ->label('Price (៛ KHR)')
                                            ->numeric()
                                            ->default(fn (Get $get): int => is_numeric($get('../../base_price_cents')) && (int) $get('../../base_price_cents') > 0
                                                ? (int) $get('../../base_price_cents')
                                                : 100000)
                                            ->required()
                                            ->prefix('៛'),

                                        Forms\Components\TextInput::make('sku')
                                            ->label('Variant SKU')
                                            ->placeholder('Auto-generated')
                                            ->required()
                                            ->unique(ProductVariant::class, 'sku', ignoreRecord: true),
                                    ])
                                    ->columns(3)
                                    ->addActionLabel('+ Add size / color')
                                    ->defaultItems(1),
                            ]),

                        Forms\Components\Section::make('Optional: Khmer Translation, Taglines & URL/SKU')
                            ->description('Auto-filled for you. Open only if you want Khmer text, a short tagline, or a custom URL slug.')
                            ->collapsed()
                            ->schema([
                                Forms\Components\TextInput::make('name_km')
                                    ->label('Name (Khmer)'),

                                Forms\Components\TextInput::make('slug')
                                    ->label('URL Slug')
                                    ->helperText('Auto-generated from product name (e.g. black-man).')
                                    ->required()
                                    ->unique(Product::class, 'slug', ignoreRecord: true),

                                Forms\Components\TextInput::make('sku_prefix')
                                    ->label('SKU Prefix')
                                    ->helperText('Auto-generated code prefix (e.g. RST-BLACK-MAN).')
                                    ->required()
                                    ->default('RST'),

                                Forms\Components\TextInput::make('tagline')
                                    ->label('Tagline (English)')
                                    ->placeholder('Optional 1-line card subtitle'),

                                Forms\Components\TextInput::make('tagline_km')
                                    ->label('Tagline (Khmer)'),

                                Forms\Components\Textarea::make('description_km')
                                    ->label('Description (Khmer)')
                                    ->rows(2)
                                    ->columnSpanFull(),
                            ])->columns(2),
                    ])->columnSpan(['lg' => 2]),

                Forms\Components\Group::make()
                    ->schema([
                        Forms\Components\Section::make('Pricing')
                            ->schema([
                                Forms\Components\TextInput::make('base_price_cents')
                                    ->label('Base Price (៛ KHR)')
                                    ->prefix('៛')
                                    ->placeholder('e.g. 100000')
                                    ->required()
                                    ->numeric()
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(function (?string $state, ?string $old, Get $get, Set $set): void {
                                        if (! is_numeric($state) || (int) $state <= 0) {
                                            return;
                                        }
                                        $newPrice = (int) $state;
                                        $oldPrice = is_numeric($old) ? (int) $old : 100000;
                                        $variants = $get('variants');
                                        if (! is_array($variants)) {
                                            return;
                                        }
                                        foreach ($variants as $key => $variant) {
                                            $vPrice = $variant['price_cents'] ?? null;
                                            if (blank($vPrice) || (int) $vPrice === 100000 || (int) $vPrice === $oldPrice) {
                                                $variants[$key]['price_cents'] = $newPrice;
                                            }
                                        }
                                        $set('variants', $variants);
                                    })
                                    ->helperText('Price in Cambodian Riel (៛). Syncs to variants automatically.'),

                                Forms\Components\TextInput::make('compare_at_price_cents')
                                    ->label('Original Price (Optional)')
                                    ->prefix('៛')
                                    ->numeric()
                                    ->helperText('Optional strike-through price to show a discount.'),
                            ]),

                        Forms\Components\Section::make('Visibility')
                            ->schema([
                                Forms\Components\Toggle::make('is_published')
                                    ->label('Published on Storefront')
                                    ->default(true),

                                Forms\Components\Toggle::make('is_featured')
                                    ->label('Featured on Home'),

                                Forms\Components\Toggle::make('is_new_arrival')
                                    ->label('New Arrival Badge'),

                                Forms\Components\Toggle::make('is_best_seller')
                                    ->label('Best Seller Badge'),
                            ]),
                    ])->columnSpan(['lg' => 1]),
            ])->columns(3);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\ImageColumn::make('primary_image_url')
                    ->label('Image'),

                Tables\Columns\TextColumn::make('name')
                    ->label('Name')
                    ->searchable()
                    ->sortable()
                    ->description(fn (Product $record): ?string => $record->name_km),

                Tables\Columns\TextColumn::make('category.name')
                    ->label('Category')
                    ->sortable(),

                Tables\Columns\TextColumn::make('base_price_cents')
                    ->label('Price')
                    ->formatStateUsing(fn ($state) => number_format((float) $state, 0).' ៛')
                    ->sortable(),

                Tables\Columns\TextColumn::make('variants_count')
                    ->counts('variants')
                    ->label('Variants'),

                Tables\Columns\IconColumn::make('is_published')
                    ->boolean()
                    ->label('Active'),

                Tables\Columns\IconColumn::make('is_featured')
                    ->boolean()
                    ->label('Featured'),

                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('category_id')
                    ->relationship('category', 'name')
                    ->label('Category'),

                Tables\Filters\TernaryFilter::make('is_published')
                    ->label('Published Status'),

                Tables\Filters\TernaryFilter::make('is_featured')
                    ->label('Featured Status'),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListProducts::route('/'),
            'create' => Pages\CreateProduct::route('/create'),
            'edit' => Pages\EditProduct::route('/{record}/edit'),
        ];
    }
}
