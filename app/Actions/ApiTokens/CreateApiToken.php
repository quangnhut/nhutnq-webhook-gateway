<?php

namespace App\Actions\ApiTokens;

use App\Actions\Audit\RecordAudit;
use App\Enums\ApiAbility;
use App\Models\PersonalAccessToken;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\NewAccessToken;

class CreateApiToken
{
    public function __construct(private RecordAudit $recordAudit) {}

    /**
     * Create a token that acts for the user in the team. Its plain text is only in the returned value.
     *
     * @param  list<ApiAbility>  $abilities
     */
    public function handle(User $user, Team $team, string $name, array $abilities): NewAccessToken
    {
        return DB::transaction(function () use ($user, $team, $name, $abilities) {
            $plainTextToken = $user->generateTokenString();

            /** @var PersonalAccessToken $token */
            $token = $user->tokens()->create([
                'name' => $name,
                'token' => hash('sha256', $plainTextToken),
                'abilities' => array_map(fn (ApiAbility $ability) => $ability->value, $abilities),
                'team_id' => $team->id,
            ]);

            $this->recordAudit->handle($user, $team->id, 'api_token.created', $token, [
                'name' => $name,
                'abilities' => $token->abilities,
            ]);

            return new NewAccessToken($token, $token->getKey().'|'.$plainTextToken);
        });
    }
}
