<?php

namespace App\Actions\ApiTokens;

use App\Actions\Audit\RecordAudit;
use App\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class RevokeApiToken
{
    public function __construct(private RecordAudit $recordAudit) {}

    public function handle(PersonalAccessToken $token, User $user): void
    {
        DB::transaction(function () use ($token, $user) {
            $token->delete();

            $this->recordAudit->handle($user, $token->team_id, 'api_token.revoked', $token, ['name' => $token->name]);
        });
    }
}
