<?php

namespace App\Models;

use App\Concerns\BelongsToTeam;
use App\Enums\DestinationStatus;
use App\Enums\HttpMethod;
use Database\Factories\DestinationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property int $team_id
 * @property string $name
 * @property string $url
 * @property HttpMethod $http_method
 * @property array<string, string>|null $custom_headers
 * @property string $signing_secret
 * @property string|null $previous_signing_secret
 * @property int $timeout_seconds
 * @property int $max_attempts
 * @property int|null $rate_limit_per_second
 * @property DestinationStatus $status
 * @property int $consecutive_failures
 * @property Carbon|null $circuit_opened_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Team $team
 * @property-read Collection<int, Connection> $connections
 * @property-read Collection<int, Delivery> $deliveries
 */
#[Fillable(['name', 'url', 'http_method', 'custom_headers', 'timeout_seconds', 'max_attempts', 'rate_limit_per_second', 'status'])]
#[Hidden(['custom_headers', 'signing_secret', 'previous_signing_secret'])]
class Destination extends Model
{
    /** @use HasFactory<DestinationFactory> */
    use BelongsToTeam, HasFactory, HasUlids;

    /**
     * Generate a new signing secret: "whsec_" followed by 32 random bytes in base64.
     */
    public static function newSigningSecret(): string
    {
        return 'whsec_'.base64_encode(random_bytes(32));
    }

    /**
     * Get the connections that route events to this destination.
     *
     * @return HasMany<Connection, $this>
     */
    public function connections(): HasMany
    {
        return $this->hasMany(Connection::class);
    }

    /**
     * Get the deliveries made to this destination.
     *
     * @return HasMany<Delivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(Delivery::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'http_method' => HttpMethod::class,
            'custom_headers' => 'encrypted:array',
            'signing_secret' => 'encrypted',
            'previous_signing_secret' => 'encrypted',
            'status' => DestinationStatus::class,
            'circuit_opened_at' => 'datetime',
        ];
    }
}
