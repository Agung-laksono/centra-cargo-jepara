<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'email', 'password', 'phone', 'role', 'avatar_url', 'warehouse_id', 'expedition_id'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use \App\Traits\BelongsToExpedition, HasFactory, HasRoles, Notifiable;

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function driver()
    {
        return $this->hasOne(Driver::class);
    }

    public function isWarehouseStaff(): bool
    {
        return in_array($this->role, ['GUDANG', 'STAFF'], true);
    }

    public function isDropWarehouseStaff(): bool
    {
        return $this->isWarehouseStaff() && $this->warehouse !== null && $this->warehouse->isDrop();
    }

    public function isMainWarehouseStaff(): bool
    {
        return $this->isWarehouseStaff() && ($this->warehouse === null || $this->warehouse->isMain());
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }
}
