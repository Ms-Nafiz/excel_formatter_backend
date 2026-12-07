<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Crypt;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'easyebilling_url',
        'easyebilling_email',
        'easyebilling_password',
        'easyebilling_is_default',
    ];

    /**
     * The attributes that should be hidden for serialization.
     */
    protected $hidden = [
        'password',
        'remember_token',
        'easyebilling_password',
    ];

    /**
     * The attributes that should be cast.
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'easyebilling_is_default' => 'boolean',
    ];

    /**
     * Encrypt EasyEBilling password before persisting.
     */
    public function setEasyebillingPasswordAttribute(?string $value): void
    {
        if ($value === null || $value === '') {
            $this->attributes['easyebilling_password'] = null;
            return;
        }

        $this->attributes['easyebilling_password'] = Crypt::encryptString($value);
    }

    /**
     * Safely decrypt stored EasyEBilling password.
     */
    public function getDecryptedEasyebillingPassword(): ?string
    {
        $raw = $this->attributes['easyebilling_password'] ?? null;
        if (empty($raw)) {
            return null;
        }

        try {
            return Crypt::decryptString($raw);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Check whether this user has personal EasyEBilling credentials configured.
     */
    public function hasEasyebillingCredentials(): bool
    {
        return !empty($this->easyebilling_email) && !empty($this->getDecryptedEasyebillingPassword());
    }

    public function processedFiles()
    {
        return $this->hasMany(ProcessedFile::class);
    }

    public function isAdmin(): bool
    {
        return ($this->role ?? 'user') === 'admin';
    }

    public function isAuthority(): bool
    {
        return ($this->role ?? 'user') === 'authority';
    }

    public function isUser(): bool
    {
        return ($this->role ?? 'user') === 'user';
    }
}
