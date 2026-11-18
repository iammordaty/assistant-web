<?php

namespace Assistant\Module\Common\Extension\MusicClassifier;

final readonly class MusicClassifierResult
{
    private function __construct(
        private string $audioMd5,
        private ?float $bpm,
        private ?string $musicalKey,
        private array $rawResult,
    ) {
    }

    /** Awaria pojedynczego analizatora nie odrzuca odpowiedzi: jego wynik jest pusty, a błąd dostępny w getErrors() */
    public static function fromResponse(array $rawResult): self
    {
        $bpm = $rawResult['bpm']['value'] ?? null;

        return new self(
            $rawResult['audio_md5'],
            $bpm !== null ? round($bpm, 1) : null,
            $rawResult['key']['value'] ?? null,
            $rawResult,
        );
    }

    public function getAudioMd5(): string
    {
        return $this->audioMd5;
    }

    /** null, gdy analiza tempa się nie powiodła */
    public function getBpm(): ?float
    {
        return $this->bpm;
    }

    /** null, gdy analiza tonacji się nie powiodła */
    public function getMusicalKey(): ?string
    {
        return $this->musicalKey;
    }

    public function getResult(): array
    {
        return $this->rawResult;
    }

    /**
     * Błędy analizatorów, które zawiodły
     *
     * @return array<string, string> nazwa analizatora => komunikat błędu
     */
    public function getErrors(): array
    {
        return array_column($this->rawResult['errors'] ?? [], 'message', 'analyzer');
    }
}
