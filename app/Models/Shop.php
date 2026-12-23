<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Shop extends Model
{
    use SoftDeletes, HasFactory;
    protected $fillable = [
        'admin_id', 
        'slug', 
        'shop_name', 
        'accepted_payment_methods',
        'logo', 
        'cover_image',
        'theme_color', 
        'business_email', 
        'map_location',
        'contact_no', 
        'address',  
        'is_open',
        'opening_hours',
        // 'is_featured', 
        // 'rating',
        'social_links',
        'meta_title', 
        'description', 
        'meta_description',
        'latitude', 
        'longitude',];

    protected $casts = [ 'social_links' => 'array',
                        'opening_hours' => 'array',
                        'commission_rate' => 'float',
                        'balance' => 'float',
                        'total_earnings' => 'float',
                        'total_withdrawn' => 'float',
                        'accepted_payment_methods' => 'array',
                        'is_featured' => 'boolean',
                        'is_open' => 'boolean',
                        'rating' => 'float',
                        'reviews_count' => 'integer',
                        
                        
            ];

    public function owner(){
        return $this->belongsTo(Admin::class, 'admin_id');
    }
    public function canAcceptOrders(): bool
    {
        return $this->status === 'active'
            && $this->owner?->canManageBusiness() === true;
    }
    public function categories(){
        return $this->belongsToMany(Category::class, 'category_shop')->withTimestamps();
    }
    public function scopeNear($query, $latitude, $longitude, $radiusInKm = 10)
     {
             $haversine = "(6371 * acos(cos(radians(?)) * cos(radians(latitude)) 
                  * cos(radians(longitude) - radians(?)) 
                  + sin(radians(?)) * sin(radians(latitude))))";

            return $query->selectRaw("*,{$haversine} AS distance", [$latitude, $longitude, $latitude])
                 ->whereRaw("{$haversine} < ?", [$latitude, $longitude, $latitude, $radiusInKm])
                 ->orderBy('distance');
    }
    public function products()
    {
        return $this->belongsToMany(Product::class, 'shop_products')
                    ->using(ShopProduct::class) // Binds it to your custom Pivot class setup
                    ->withPivot([
                        'price', 
                        'sale_price', 
                        'stock', 
                        'min_order', 
                        'max_order', 
                        'local_image', 
                        'last_stock_update', 
                        'is_available',
                        'sale_start',
                        'sale_end'
                    ])
                    ->wherePivotNull('deleted_at') // Exclude soft-deleted pivot records
                    ->withTimestamps();
    }
    public function cartItems()
    {
        return $this->hasMany(CartItem::class);
    }
    public function payoutRequests()
    {
        return $this->hasMany(PayoutRequest::class);
    }
    public function shopProducts()
    {
        return $this->hasMany(ShopProduct::class);
    }
    public function orders()
    {
        return $this->hasMany(Order::class);
    }
    public function supportedPaymentMethods(): array
    {
        return $this->accepted_payment_methods ?? ['not_supported'];
    }

    public function acceptsPaymentMethod(string $method): bool
    {
        return in_array($method, $this->supportedPaymentMethods(), true);
    }
    public function supportsOnlineCheckout(): bool
    {
        $methods = $this->supportedPaymentMethods();

        return in_array('esewa', $methods, true)
            || in_array('khalti', $methods, true);
    }

    public function supportsCodCheckout(): bool
    {
        return in_array(
            'cod',
            $this->supportedPaymentMethods(),
            true
        );
    }

    public function supportsCheckoutGroup(string $group): bool
    {
        return match ($group) {
            'online' => $this->supportsOnlineCheckout(),
            'cod' => $this->supportsCodCheckout(),
            default => false,
        };
    }
    public function reviews()
    {
        return $this->hasMany(Review::class);
    }
    //
}
