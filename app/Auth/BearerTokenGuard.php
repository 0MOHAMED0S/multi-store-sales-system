<?php

namespace App\Auth;

use App\Models\ApiToken;
use Illuminate\Auth\GuardHelpers;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Http\Request;

class BearerTokenGuard implements Guard
{
    use GuardHelpers;

    private ?ApiToken $currentAccessToken = null;

    private ?int $resolvedRequestId = null;

    private bool $usingForcedUser = false;

    public function __construct(
        UserProvider $provider,
        private Request $request,
    ) {
        $this->provider = $provider;
    }

    public function user(): ?Authenticatable
    {
        $requestId = spl_object_id($this->request);
        $plainTextToken = $this->request->bearerToken();

        // Allow actingAs() in tests when no Bearer token header overrides it.
        if ($this->usingForcedUser && ($plainTextToken === null || $plainTextToken === '')) {
            return $this->user;
        }

        if ($this->user !== null && $this->resolvedRequestId === $requestId) {
            return $this->user;
        }

        $this->user = null;
        $this->currentAccessToken = null;
        $this->resolvedRequestId = $requestId;
        $this->usingForcedUser = false;

        if ($plainTextToken === null || $plainTextToken === '') {
            return null;
        }

        $tokenRecord = ApiToken::query()
            ->with('user.store')
            ->where('token', hash('sha256', $plainTextToken))
            ->first();

        if ($tokenRecord === null || $tokenRecord->isExpired() || $tokenRecord->user === null) {
            return null;
        }

        // Throttle last_used_at updates to avoid row-lock contention under burst load.
        if ($tokenRecord->last_used_at === null || $tokenRecord->last_used_at->lt(now()->subMinutes(5))) {
            $tokenRecord->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        $this->currentAccessToken = $tokenRecord;
        $this->user = $tokenRecord->user;

        return $this->user;
    }

    public function setUser(Authenticatable $user): static
    {
        $this->user = $user;
        $this->currentAccessToken = null;
        $this->usingForcedUser = true;
        $this->resolvedRequestId = spl_object_id($this->request);

        return $this;
    }

    public function setRequest(Request $request): static
    {
        $this->request = $request;
        $this->currentAccessToken = null;
        $this->resolvedRequestId = null;

        if (! $this->usingForcedUser) {
            $this->user = null;
        }

        return $this;
    }

    public function validate(array $credentials = []): bool
    {
        if (! isset($credentials['token']) || ! is_string($credentials['token'])) {
            return false;
        }

        return ApiToken::query()
            ->where('token', hash('sha256', $credentials['token']))
            ->where(function ($query): void {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->exists();
    }

    public function currentAccessToken(): ?ApiToken
    {
        $this->user();

        return $this->currentAccessToken;
    }
}
