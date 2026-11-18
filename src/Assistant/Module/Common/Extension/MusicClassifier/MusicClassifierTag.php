<?php

namespace Assistant\Module\Common\Extension\MusicClassifier;

final readonly class MusicClassifierTag
{
    public const string TYPE_GENRE = 'genre';
    public const string TYPE_MOOD = 'mood';
    public const string TYPE_INSTRUMENT = 'instrument';
    public const string TYPE_TAG = 'tags';

    public function __construct(
        private string $name,
        private string $type,
        private float $score,
    ) {
    }

    public function getName(): string
    {
        return $this->name;
    }

    /** genre, mood, instrument albo tags */
    public function getType(): string
    {
        return $this->type;
    }

    /** Siła dopasowania tagu do utworu (0–1), porównywalna tylko w obrębie jednego typu */
    public function getScore(): float
    {
        return $this->score;
    }
}
