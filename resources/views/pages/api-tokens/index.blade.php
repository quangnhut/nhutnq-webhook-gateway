<?php

use App\Actions\ApiTokens\CreateApiToken;
use App\Actions\ApiTokens\RevokeApiToken;
use App\Enums\ApiAbility;
use App\Models\PersonalAccessToken;
use App\Support\CurrentTeam;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('API tokens')] class extends Component {
    public string $name = '';

    /** @var array<int, string> */
    public array $abilities = ['read'];

    /**
     * A new token's plain text, shown once right after it was created. Cleared on the next request.
     */
    public ?string $plainTextToken = null;

    public function mount(CurrentTeam $currentTeam): void
    {
        Gate::authorize('manage', [PersonalAccessToken::class, $currentTeam->get()]);
    }

    public function hydrate(): void
    {
        $this->plainTextToken = null;
    }

    public function create(CurrentTeam $currentTeam, CreateApiToken $createApiToken): void
    {
        Gate::authorize('manage', [PersonalAccessToken::class, $currentTeam->get()]);

        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'abilities' => ['required', 'array', 'min:1'],
            'abilities.*' => ['string', Rule::enum(ApiAbility::class)],
        ]);

        $abilities = array_map(ApiAbility::from(...), array_values(array_unique($validated['abilities'])));

        $this->plainTextToken = $createApiToken->handle(Auth::user(), $currentTeam->get(), $validated['name'], $abilities)->plainTextToken;
        $this->reset('name', 'abilities');
        unset($this->tokens);
    }

    public function revoke(int $tokenId, CurrentTeam $currentTeam, RevokeApiToken $revokeApiToken): void
    {
        $token = PersonalAccessToken::query()->where('team_id', $currentTeam->id())->findOrFail($tokenId);

        Gate::authorize('delete', $token);

        $revokeApiToken->handle($token, Auth::user());
        unset($this->tokens);

        Flux::toast(text: __('Token revoked.'));
    }

    /**
     * @return Collection<int, PersonalAccessToken>
     */
    #[Computed]
    public function tokens(): Collection
    {
        return PersonalAccessToken::query()
            ->where('team_id', app(CurrentTeam::class)->id())
            ->with('tokenable')
            ->latest()
            ->get();
    }
}; ?>

<section class="w-full max-w-3xl space-y-6">
    <div>
        <flux:heading size="xl" level="1">{{ __('API tokens') }}</flux:heading>
        <flux:subheading>{{ __('Tokens act for the person who created them, in this team only, with the abilities you choose.') }}</flux:subheading>
    </div>

    @if ($plainTextToken)
        <flux:callout variant="warning" icon="key" data-test="new-api-token">
            <flux:callout.heading>{{ __('Copy the token now') }}</flux:callout.heading>
            <flux:callout.text>{{ __('It is shown only once. Send it as a bearer token: Authorization: Bearer <token>.') }}</flux:callout.text>
            <div class="mt-3 space-y-3">
                <flux:input :value="$plainTextToken" readonly copyable />
                <flux:button size="sm" wire:click="$refresh">{{ __('I have saved it') }}</flux:button>
            </div>
        </flux:callout>
    @endif

    <form wire:submit="create" class="space-y-4 rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
        <flux:input wire:model="name" :label="__('Name')" placeholder="CI replays" required data-test="api-token-name-input" />

        <flux:checkbox.group wire:model="abilities" :label="__('Abilities')">
            @foreach (ApiAbility::cases() as $ability)
                <flux:checkbox :value="$ability->value" :label="$ability->value" :description="$ability->description()" />
            @endforeach
        </flux:checkbox.group>

        <flux:button variant="primary" type="submit" data-test="create-api-token-button">{{ __('Create token') }}</flux:button>
    </form>

    @if ($this->tokens->isEmpty())
        <flux:text>{{ __('No tokens yet.') }}</flux:text>
    @else
        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('Name') }}</flux:table.column>
                <flux:table.column>{{ __('Owner') }}</flux:table.column>
                <flux:table.column>{{ __('Abilities') }}</flux:table.column>
                <flux:table.column>{{ __('Last used') }}</flux:table.column>
                <flux:table.column />
            </flux:table.columns>

            <flux:table.rows>
                @foreach ($this->tokens as $token)
                    <flux:table.row :key="$token->id" data-test="api-token-row">
                        <flux:table.cell>{{ $token->name }}</flux:table.cell>
                        <flux:table.cell>{{ $token->tokenable?->name ?? '—' }}</flux:table.cell>
                        <flux:table.cell>{{ implode(', ', $token->abilities) }}</flux:table.cell>
                        <flux:table.cell>{{ $token->last_used_at?->diffForHumans() ?? __('never') }}</flux:table.cell>
                        <flux:table.cell align="end">
                            <flux:button size="sm" variant="ghost" wire:click="revoke({{ $token->id }})" wire:confirm="{{ __('Revoke this token? Requests that use it stop working at once.') }}" data-test="revoke-api-token-button">
                                {{ __('Revoke') }}
                            </flux:button>
                        </flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
    @endif
</section>
