<?php

namespace App\Livewire\Forms;

use App\Models\Destination;
use App\Rules\DestinationRules;
use Illuminate\Validation\Rule;
use Livewire\Form;

class DestinationForm extends Form
{
    public ?Destination $destination = null;

    public string $name = '';

    public string $url = '';

    public string $http_method = 'POST';

    public int $timeout_seconds = 10;

    public int $max_attempts = 7;

    public ?int $rate_limit_per_second = null;

    /**
     * Custom header rows. Stored values are never sent to the page: a row loaded from
     * the database has its name in "original" and a blank value, which keeps the stored value.
     *
     * @var array<int, array{name: string, value: string, original: ?string}>
     */
    public array $headers = [];

    /**
     * Fill the form from an existing destination.
     */
    public function setDestination(Destination $destination): void
    {
        $this->destination = $destination;
        $this->name = $destination->name;
        $this->url = $destination->url;
        $this->http_method = $destination->http_method->value;
        $this->timeout_seconds = $destination->timeout_seconds;
        $this->max_attempts = $destination->max_attempts;
        $this->rate_limit_per_second = $destination->rate_limit_per_second;
        $this->headers = collect(array_keys($destination->custom_headers ?? []))
            ->map(fn (string $name) => ['name' => $name, 'value' => '', 'original' => $name])
            ->all();
    }

    /**
     * Add an empty header row.
     */
    public function addHeader(): void
    {
        $this->headers[] = ['name' => '', 'value' => '', 'original' => null];
    }

    /**
     * Remove a header row.
     */
    public function removeHeader(int $index): void
    {
        unset($this->headers[$index]);
        $this->headers = array_values($this->headers);
    }

    /**
     * Validate the form and return the attributes to save.
     *
     * @return array<string, mixed>
     */
    public function attributesToSave(): array
    {
        /** @var array{name: string, url: string, http_method: string, timeout_seconds: int, max_attempts: int, rate_limit_per_second: ?int, headers?: list<array{name: string, value: ?string, original: ?string}>} $validated */
        $validated = $this->validate();

        $stored = $this->destination->custom_headers ?? [];
        $headers = [];

        foreach ($validated['headers'] ?? [] as $row) {
            $headers[$row['name']] = blank($row['value']) ? $stored[$row['original']] : $row['value'];
        }

        unset($validated['headers']);
        $validated['custom_headers'] = $headers === [] ? null : $headers;

        return $validated;
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        return [
            ...DestinationRules::fields(),
            'headers' => ['array', 'max:'.DestinationRules::MAX_HEADERS],
            'headers.*.name' => [...DestinationRules::headerName(), 'distinct:ignore_case'],
            'headers.*.value' => ['required_without:headers.*.original', 'nullable', ...DestinationRules::headerValue()],
            'headers.*.original' => ['nullable', Rule::in(array_keys($this->destination->custom_headers ?? []))],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            'headers.*.name.not_regex' => __('The gateway sets this header itself.'),
        ];
    }
}
