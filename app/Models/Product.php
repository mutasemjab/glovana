<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Activitylog\LogOptions;
class Product extends Model
{
    use HasFactory,LogsActivity;
      
    protected $guarded = [];

    protected $appends = ['name', 'description', 'specification','is_favourite','avg_rating', 'total_ratings'];

    /**
     * Signed warehouse movements less units promised to orders. Delivery
     * replaces the reservation with an outbound voucher in one transaction.
     */
    public static function availableQuantities()
    {
        $movements = DB::table('voucher_products as vp')
            ->join('note_vouchers as v', 'v.id', '=', 'vp.note_voucher_id')
            ->selectRaw('vp.product_id, CASE WHEN v.type = 1 THEN vp.quantity ELSE -CAST(vp.quantity AS SIGNED) END AS units')
            ->whereIn('v.type', [1, 2]);
        $reservations = DB::table('order_products as op')
            ->join('orders as o', 'o.id', '=', 'op.order_id')
            ->whereNotIn('o.order_status', [5, 6])
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('note_vouchers as issued')
                ->whereColumn('issued.order_id', 'o.id')->where('issued.type', 2))
            ->selectRaw('op.product_id, -1 * CAST(op.quantity AS SIGNED) AS units');

        return DB::query()->fromSub($movements->unionAll($reservations), 'inventory')
            ->selectRaw('product_id, SUM(units) AS total_quantity')->groupBy('product_id');
    }

    public function scopeInStock($query, int $quantity = 1)
    {
        return $query->whereIn('products.id', static::availableQuantities()
            ->select('product_id')->havingRaw('SUM(units) >= ?', [$quantity]));
    }

    public function ratings()
    {
        return $this->hasMany(ProductRating::class);
    }

    public function getAvgRatingAttribute()
    {
        return round($this->ratings()->avg('rating') ?? 0, 2);
    }

    public function getTotalRatingsAttribute()
    {
        return $this->ratings()->count();
    }

     public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function products()
    {
        return $this->hasMany(Product::class);
    }

    public function images()
    {
        return $this->hasMany(ProductImage::class);
    }

      public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logAll() // Log all attributes since you're using $guarded = []
            ->logOnlyDirty() // Only log changed attributes
            ->dontSubmitEmptyLogs() // Don't log if nothing changed
            ->dontLogIfAttributesChangedOnly(['updated_at']) // Don't log if only updated_at changed
            ->setDescriptionForEvent(fn(string $eventName) => "Products {$eventName}")
            ->useLogName('products'); // Custom log name for filtering
    }

    public function getIsFavouriteAttribute()
    {
        if (!auth()->check()) {
            return false;
        }
        
        return $this->favourites()->where('user_id', auth()->id())->exists();
    }

    public function favourites()
    {
        return $this->hasMany(ProductFavourite::class, 'product_id');
    }

    // Add the relationship in Product model if not already exists
    public function favouritedBy()
    {
        return $this->belongsToMany(User::class, 'product_favourites', 'product_id', 'user_id');
    }

    
    public function getNameAttribute()
    {
        $lang = request()->header('Accept-Language') ?? App::getLocale();
        return $lang === 'ar' ? $this->name_ar : $this->name_en;
    }

    public function getDescriptionAttribute()
    {
        $lang = request()->header('Accept-Language') ?? App::getLocale();
        return $lang === 'ar' ? $this->description_ar : $this->description_en;
    }

    public function getSpecificationAttribute()
    {
        $lang = request()->header('Accept-Language') ?? App::getLocale();
        return $lang === 'ar' ? $this->specification_ar : $this->specification_en;
    }

   

}
