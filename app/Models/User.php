<?php

namespace App\Models;

use App\Enums\EmployeeRole;
use Carbon\CarbonInterface;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'store_id',
        'employee_code',
        'name',
        'email',
        'password',
        'role',
        'is_active',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => EmployeeRole::class,
            'is_active' => 'boolean',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function apiTokens(): HasMany
    {
        return $this->hasMany(ApiToken::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class, 'employee_id');
    }

    public function isManager(): bool
    {
        return $this->role === EmployeeRole::Manager;
    }

    /**
     * Create a new Bearer API token and return the plaintext secret once.
     */
    public function issueToken(
        string $name = 'api',
        ?array $abilities = null,
        ?CarbonInterface $expiresAt = null,
        ?string $plainTextToken = null,
    ): string {
        $plainText = $plainTextToken ?? Str::random(48);

        $this->apiTokens()->create([
            'name' => $name,
            'token' => hash('sha256', $plainText),
            'abilities' => $abilities,
            'expires_at' => $expiresAt,
        ]);

        return $plainText;
    }
}
