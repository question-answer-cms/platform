<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

use InvalidArgumentException;

/**
 * Immutable provenance metadata stored alongside an AI-generated draft (AI-004).
 */
final readonly class AiProvenance
{
    /**
     * @var list<string>
     */
    public array $retrievedSourceIds;

    /**
     * @param list<string> $retrievedSourceIds
     */
    public function __construct(
        public string $providerId,
        public string $model,
        public int $generatedAt,
        array $retrievedSourceIds = [],
    ) {
        if (trim($this->providerId) === '' || trim($this->model) === '') {
            throw new InvalidArgumentException('Provenance requires non-empty providerId and model.');
        }

        if ($this->generatedAt <= 0) {
            throw new InvalidArgumentException('Provenance generatedAt must be a positive UNIX timestamp.');
        }

        $cleanIds = [];
        foreach ($retrievedSourceIds as $id) {
            $trimmed = trim($id);
            if ($trimmed !== '') {
                $cleanIds[] = $trimmed;
            }
        }

        $cleanIds = array_values(array_unique($cleanIds));
        sort($cleanIds, SORT_STRING);
        $this->retrievedSourceIds = $cleanIds;
    }

    /**
     * @return array{provider_id: string, model: string, generated_at: int, retrieved_source_ids: list<string>}
     */
    public function toArray(): array
    {
        return [
            'provider_id' => $this->providerId,
            'model' => $this->model,
            'generated_at' => $this->generatedAt,
            'retrieved_source_ids' => $this->retrievedSourceIds,
        ];
    }
}
