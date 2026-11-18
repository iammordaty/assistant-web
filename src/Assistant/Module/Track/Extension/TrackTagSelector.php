<?php

namespace Assistant\Module\Track\Extension;

use Assistant\Module\Common\Extension\MusicClassifier\MusicClassifierResult;
use Assistant\Module\Common\Extension\MusicClassifier\MusicClassifierTag;

/** Wybiera tagi Music Classifier wyświetlane na stronie utworu. */
final readonly class TrackTagSelector
{
    public function __construct(private array $parameters)
    {
    }

    /**
     * Zwraca tagi pogrupowane według typu, w grupie według malejącego dopasowania.
     * Typ, którego analiza się nie powiodła, ma wartość null; typ bez pewnych tagów jest pomijany.
     *
     * @return array<string, MusicClassifierTag[]|null>
     */
    public function __invoke(MusicClassifierResult $result): array
    {
        $rawResult = $result->getResult();
        $errors = $result->getErrors();
        $skippedTags = $this->parameters['skipped_tags'];
        $tagGroups = [];

        $filterByMinScore = static fn (float $minScore) => static fn (array $tags): array => (
            array_filter($tags, static fn (MusicClassifierTag $tag): bool => $tag->getScore() >= $minScore)
        );

        $limitTags = static fn (int $limit) => static fn (array $tags): array => (
            array_slice($tags, 0, $limit, preserve_keys: true)
        );

        $sortByScore = static function (array $tags): array {
            uasort(
                $tags,
                static fn (MusicClassifierTag $a, MusicClassifierTag $b): int =>
                    $b->getScore() <=> $a->getScore(),
            );

            return $tags;
        };

        foreach ($this->parameters['tags'] as $type => $typeParameters) {
            if (isset($errors[$type])) {
                $tagGroups[$type] = null;

                continue;
            }

            $tags = [];
            $typeTags = $rawResult[$type] ?? [];

            foreach ($typeTags as $rawTag) {
                if (in_array($rawTag['id'], $skippedTags)) {
                    continue;
                }

                $tags[$rawTag['id']] = $this->createTag($rawTag, $type);
            }

            $tags = $tags
                |> $filterByMinScore($typeParameters['min_score'])
                |> $sortByScore
                |> $limitTags($typeParameters['limit']);

            if (!$tags) {
                continue;
            }

            foreach (array_keys($tags) as $id) {
                $skippedTags[] = $id;
            }

            $tagGroups[$type] = array_values($tags);
        }

        return $tagGroups;
    }

    private function createTag(array $rawTag, string $type): MusicClassifierTag
    {
        if ($type === MusicClassifierTag::TYPE_MIREX) {
            $name = str_replace('cluster', 'Cluster ', $rawTag['id']);

            return new MusicClassifierTag($name, $type, $rawTag['score'], $rawTag['label']);
        }

        return new MusicClassifierTag($rawTag['label'], $type, $rawTag['score']);
    }
}
