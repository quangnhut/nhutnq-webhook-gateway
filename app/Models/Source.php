<?php

namespace App\Models;

use App\Concerns\BelongsToTeam;
use App\Enums\SourceVerifier;
use Database\Factories\SourceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property string $id
 * @property int $team_id
 * @property string $name
 * @property string $ingest_token
 * @property SourceVerifier $verifier
 * @property string|null $verifier_secret
 * @property string|null $idempotency_header
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Team $team
 * @property-read Collection<int, Connection> $connections
 * @property-read Collection<int, Event> $events
 */
#[Fillable(['name', 'verifier', 'verifier_secret', 'idempotency_header', 'is_active'])]
#[Hidden(['ingest_token', 'verifier_secret'])]
class Source extends Model
{
    /** @use HasFactory<SourceFactory> */
    use BelongsToTeam, HasFactory, HasUlids;

    /**
     * Generate a new secret ingest token.
     */
    public static function newIngestToken(): string
    {
        return Str::random(40);
    }

    /**
     * Get the URL that providers send this source's webhooks to.
     */
    public function ingestUrl(): string
    {
        return route('ingest', ['token' => $this->ingest_token]);
    }

    /**
     * Get the connections that route this source's events.
     *
     * @return HasMany<Connection, $this>
     */
    public function connections(): HasMany
    {
        return $this->hasMany(Connection::class);
    }

    /**
     * Get the events received by this source.
     *
     * @return HasMany<Event, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(Event::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'verifier' => SourceVerifier::class,
            'verifier_secret' => 'encrypted',
            'is_active' => 'boolean',
        ];
    }
}
