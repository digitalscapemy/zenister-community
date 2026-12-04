<?php

namespace App\Flows;

/**
 * What set a flow off, in one shape for every trigger. It is stored with
 * the run (`flow_runs.context`), so a run that waits for days carries on
 * with exactly the data it started with.
 *
 * - `variables`: the text that templates can use (`item.title`, ...).
 * - `facts`: what triggers and conditions look at: `channel_id`,
 *   `platform`, `text`, `source_id`, `has_image`, `kind`, `error_class`.
 * - `refs`: IDs the actions work on: `post_id`, `target_id`,
 *   `source_item_id`, `thread_id`, `message_id`, `image_url`.
 * - `chain`: the flows whose work led to this trigger, oldest first. Empty
 *   when a person or a platform started it.
 */
final readonly class TriggerContext
{
    /**
     * @param  array<string, string>  $variables
     * @param  array<string, mixed>  $facts
     * @param  array<string, mixed>  $refs
     * @param  list<string>  $chain
     */
    public function __construct(
        public TriggerType $type,
        public string $key,
        public string $summary,
        public array $variables = [],
        public array $facts = [],
        public array $refs = [],
        public array $chain = [],
        public ?string $subjectKey = null,
    ) {}

    /**
     * How many flows deep the trigger already is.
     */
    public function depth(): int
    {
        return count($this->chain);
    }

    public function fact(string $name): mixed
    {
        return $this->facts[$name] ?? null;
    }

    public function ref(string $name): ?string
    {
        $value = $this->refs[$name] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type->value,
            'key' => $this->key,
            'summary' => $this->summary,
            'variables' => $this->variables,
            'facts' => $this->facts,
            'refs' => $this->refs,
            'chain' => $this->chain,
            'subject_key' => $this->subjectKey,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            TriggerType::from((string) $data['type']),
            (string) $data['key'],
            (string) ($data['summary'] ?? ''),
            array_map(fn ($value) => (string) $value, (array) ($data['variables'] ?? [])),
            (array) ($data['facts'] ?? []),
            (array) ($data['refs'] ?? []),
            array_values(array_map(fn ($id) => (string) $id, (array) ($data['chain'] ?? []))),
            isset($data['subject_key']) ? (string) $data['subject_key'] : null,
        );
    }
}
