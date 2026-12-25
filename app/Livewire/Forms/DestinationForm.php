<?php

namespace App\Livewire\Forms;

use App\Enums\HttpMethod;
use App\Models\Destination;
use App\Rules\PublicUrl;
use Illuminate\Validation\Rule;
use Livewire\Form;

class DestinationForm extends Form
{
    /**
     * Headers the gateway sets itself, which custom headers may not replace.
     */
    private const RESERVED_HEADERS = 'host|content-type|content-length|transfer-encoding|connection|webhook-id|webhook-timestamp|webhook-signature';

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
            'name' => ['required', 'string', 'max:255'],
            'url' => ['bail', 'required', 'string', 'max:2048', 'url:http,https', new PublicUrl],
            'http_method' => ['required', Rule::enum(HttpMethod::class)],
            'timeout_seconds' => ['required', 'integer', 'between:1,30'],
            'max_attempts' => ['required', 'integer', 'between:1,'.(count(config('gateway.retry_schedule')) + 1)],
            'rate_limit_per_second' => ['nullable', 'integer', 'min:1'],
            'headers' => ['array', 'max:20'],
            'headers.*.name' => ['required', 'string', 'max:255', 'distinct:ignore_case', 'regex:/^[A-Za-z0-9._-]+$/', 'not_regex:/^('.self::RESERVED_HEADERS.')$/i'],
            'headers.*.value' => ['required_without:headers.*.original', 'nullable', 'string', 'max:4096', 'not_regex:/[\r\n]/'],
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
