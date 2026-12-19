<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class ProviderType extends Model
{
    use HasFactory, LogsActivity;

    protected $guarded = [];
    protected $casts = [
        'lat' => 'float',
        'lng' => 'float',
        'price_per_hour' => 'float',
        'is_vip' => 'boolean',


    ];

    protected $appends = ['is_favourite', 'avg_rating'];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logAll() // Log all attributes since you're using $guarded = []
            ->logOnlyDirty() // Only log changed attributes
            ->dontSubmitEmptyLogs() // Don't log if nothing changed
            ->dontLogIfAttributesChangedOnly(['updated_at']) // Don't log if only updated_at changed
            ->setDescriptionForEvent(fn(string $eventName) => "ProviderType {$eventName}")
            ->useLogName('ProviderType'); // Custom log name for filtering
    }

    public function getIsFavouriteAttribute()
    {
        if (!auth()->check()) {
            return false;
        }

        if (array_key_exists('viewer_favourite_exists', $this->attributes)) {
            return (bool) $this->viewer_favourite_exists;
        }
        return $this->favourites()->where('user_id', auth()->id())->exists();
    }

    public function favourites()
    {
        return $this->hasMany(ProviderFavourite::class, 'provider_type_id');
    }

    public function favouritedBy()
    {
        return $this->belongsToMany(User::class, 'provider_favourites', 'provider_type_id', 'user_id');
    }

    // Relationships
    public function provider()
    {
        return $this->belongsTo(Provider::class);
    }

    public function type()
    {
        return $this->belongsTo(Type::class);
    }

    public function services()
    {
        return $this->hasMany(ProviderServiceType::class);
    }

    public function providerServices()
    {
        return $this->hasMany(ProviderService::class);
    }

    public function ratings()
    {
        return $this->hasMany(ProviderRating::class);
    }

    public function getAvgRatingAttribute()
    {
        // Lazy load safety: if ratings relation already loaded, use it
        if ($this->relationLoaded('ratings')) {
            return round($this->ratings->avg('rating') ?? 0, 1);
        }

        if (array_key_exists('ratings_avg_rating', $this->attributes)) {
            return round($this->ratings_avg_rating ?? 0, 1);
        }

        // Otherwise, fetch average directly from DB for performance
        return round($this->ratings()->avg('rating') ?? 0, 1);
    }

    public function images()
    {
        return $this->hasMany(ProviderImage::class);
    }

    public function galleries()
    {
        return $this->hasMany(ProviderGallery::class);
    }

    public function availabilities()
    {
        return $this->hasMany(ProviderAvailability::class);
    }

    public function unavailabilities()
    {
        return $this->hasMany(ProviderUnavailability::class);
    }

    public function appointments()
    {
        return $this->hasMany(Appointment::class);
    }

    public function discounts()
    {
        return $this->hasMany(Discount::class);
    }

    /**
     * Get active discounts
     */
    public function activeDiscounts()
    {
        return $this->hasMany(Discount::class)->active()->current();
    }

    /**
     * Check if provider type has active discounts
     */
    public function hasActiveDiscounts()
    {
        return $this->activeDiscounts()->exists();
    }

    /**
     * Get current hourly price with discount applied
     */
    public function getCurrentHourlyPrice()
    {
        $pricingService = new \App\Services\PricingService();
        return $pricingService->getDiscountedHourlyPrice($this->id);
    }

    /**
     * Get current service prices with discounts applied
     */
    public function getCurrentServicePrices()
    {
        $pricingService = new \App\Services\PricingService();
        return $pricingService->getAllDiscountedServicePrices($this->id);
    }

    // Accessors
    public function getIsVipAttribute($value): bool
    {
        // Database values are 1 = VIP and 2 = regular; keep the API boolean.
        return (int) $value === 1;
    }

    public function getStatusTextAttribute()
    {
        return $this->status == 1 ? 'On' : 'Off';
    }

    public function getActivateTextAttribute()
    {
        return $this->activate == 1 ? 'Active' : 'Inactive';
    }

    public function getIsVipTextAttribute()
    {
        return $this->is_vip == 1 ? 'VIP' : 'Regular';
    }

    public function vipSubscriptions()
    {
        return $this->hasMany(VipSubscription::class);
    }

    public function activeVipSubscription()
    {
        return $this->hasOne(VipSubscription::class)->active();
    }

    public function getIsCurrentlyVipAttribute()
    {
        return $this->activeVipSubscription()->exists();
    }

    public function canAcceptBooking(string $appointmentType): bool
    {
        return (int) $this->activate === 1
            && (int) $this->provider->activate === 1
            && ($appointmentType !== 'instant' || $this->type->supportsInstant())
            && ((int) $this->status === 1
                || ($appointmentType === 'scheduled'
                    && $this->type->booking_type === 'hourly'
                    && (int) $this->status === 2));
    }

    public function scopeWithListingStatus($query)
    {
        $available = static::availableForInstantBooking()->select('provider_types.id');
        $query->addSelect('provider_types.*')
            ->selectRaw('provider_types.id IN (' . $available->toSql() . ') AS instant_available', $available->getBindings())
            ->withExists('activeVipSubscription')
            ->withAvg('ratings', 'rating');

        if ($userId = auth()->id()) {
            $query->withExists(['favourites as viewer_favourite_exists' => fn ($favourites) => $favourites->where('user_id', $userId)]);
        }
        return $query;
    }

    public function scopeAvailableForInstantBooking($query)
    {
        return $query->where('status', 1)
            ->whereHas('type', fn ($query) => $query->instantBookable())
            ->whereDoesntHave('provider.providerTypes', fn ($profiles) => $profiles
                ->whereHas('type', fn ($type) => $type->instantBookable())
                ->whereHas('appointments', fn ($query) => $query->overlapping(now(), now()->addHours(Appointment::INSTANT_LEAD_HOURS + 1))));
    }
}
