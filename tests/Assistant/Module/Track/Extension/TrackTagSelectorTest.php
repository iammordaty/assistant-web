<?php

namespace Assistant\Module\Track\Extension;

use Assistant\Module\Common\Extension\MusicClassifier\MusicClassifierResult;
use Assistant\Module\Common\Extension\MusicClassifier\MusicClassifierTag;
use PHPUnit\Framework\TestCase;

final class TrackTagSelectorTest extends TestCase
{
    private const array TAGS = [
        MusicClassifierTag::TYPE_GENRE => [ 'limit' => 3, 'min_score' => 0.1 ],
        MusicClassifierTag::TYPE_MIREX => [ 'limit' => 3, 'min_score' => 0.1 ],
        MusicClassifierTag::TYPE_MOOD => [ 'limit' => 3, 'min_score' => 0.1 ],
        MusicClassifierTag::TYPE_INSTRUMENT => [ 'limit' => 3, 'min_score' => 0.1 ],
        MusicClassifierTag::TYPE_TAG => [ 'limit' => 3, 'min_score' => 0.1 ],
    ];

    private const array SKIPPED_TAGS = [ 'bass', 'dance', 'electronic', 'house', 'synthesizer' ];

    /**
     * Odpowiedź API dla „Gorgon City & Interplanetary Criminal - Contact [Extended]”
     * (rescan-log-singles-2026.txt), skrócona do cech istotnych dla tagów
     */
    public function testTagsAreGroupedByTypeInConfiguredOrder(): void
    {
        self::assertSame(
            [
                'genre' => [ 'Speed Garage', 'Trance', 'Tech Trance' ],
                'mood' => [ 'Energetic' ],
                'instrument' => [ 'Sampler', 'Drum Machine' ],
            ],
            $this->tagNames($this->select($this->contactResponse())),
        );
    }

    public function testTagKeepsTypeAndScore(): void
    {
        $tagGroups = $this->select($this->contactResponse());

        self::assertEquals(new MusicClassifierTag('Speed Garage', 'genre', 0.3281), $tagGroups['genre'][0]);
    }

    /** Nazwą klastra MIREX jest jego numer, a opisem etykieta z API */
    public function testMirexClusterIsNamedByNumber(): void
    {
        $label = 'Passionate, Rousing, Confident, Boisterous, Rowdy';

        $tagGroups = $this->select($this->response(
            genres: [ self::tag('techno', 'Techno', 0.4) ],
            mood: [ self::tag('happy', 'Happy', 0.9) ],
            mirex: [ self::tag('cluster1', $label, 0.2813) ],
        ));

        self::assertSame([ 'genre', 'mirex', 'mood' ], array_keys($tagGroups));
        self::assertEquals([ new MusicClassifierTag('Cluster 1', 'mirex', 0.2813, $label) ], $tagGroups['mirex']);
    }

    /** Każdy typ daje najwyżej tyle tagów, ile wynosi jego limit */
    public function testTypeTagsAreLimited(): void
    {
        $tagGroups = $this->select($this->response(
            mood: [
                self::tag('happy', 'Happy', 0.9),
                self::tag('party', 'Party', 0.8),
                self::tag('summer', 'Summer', 0.7),
                self::tag('love', 'Love', 0.6),
            ],
        ));

        self::assertSame([ 'mood' => [ 'Happy', 'Party', 'Summer' ] ], $this->tagNames($tagGroups));
    }

    /** Kolejność z API nie ma znaczenia: limit obejmuje tagi o najlepszym dopasowaniu */
    public function testTagsAreSortedByScoreBeforeLimit(): void
    {
        $tagGroups = $this->select($this->response(
            mood: [
                self::tag('love', 'Love', 0.6),
                self::tag('happy', 'Happy', 0.9),
                self::tag('summer', 'Summer', 0.7),
                self::tag('party', 'Party', 0.8),
            ],
        ));

        self::assertSame([ 'mood' => [ 'Happy', 'Party', 'Summer' ] ], $this->tagNames($tagGroups));
    }

    /** Gatunek i tag „Hip Hop” mają ten sam identyfikator, więc zostaje wystąpienie wcześniejszego typu */
    public function testRepeatedLabelKeepsTheEarlierType(): void
    {
        $tagGroups = $this->select($this->response(
            genres: [ self::tag('hiphop', 'Hip Hop', 0.4) ],
            tags: [ self::tag('hiphop', 'Hip Hop', 0.6) ],
        ));

        self::assertSame([ 'genre' => [ 'Hip Hop' ] ], $this->tagNames($tagGroups));
    }

    /** Pomijane tagi nie trafiają na stronę utworu ani nie zajmują limitu typu */
    public function testSkippedTagsAreOmitted(): void
    {
        $tagGroups = $this->select($this->response(
            instruments: [
                self::tag('synthesizer', 'Synthesizer', 0.9),
                self::tag('piano', 'Piano', 0.5),
            ],
        ));

        self::assertSame([ 'instrument' => [ 'Piano' ] ], $this->tagNames($tagGroups));
    }

    public function testNoTagsWhenNothingIsConfident(): void
    {
        $tagGroups = $this->select($this->response(
            genres: [ self::tag('techno', 'Techno', 0.05) ],
            instruments: [ self::tag('piano', 'Piano', 0.09) ],
        ));

        self::assertSame([], $tagGroups);
    }

    /** Próg dopasowania dotyczy tylko swojego typu */
    public function testMinScoreIsAppliedPerType(): void
    {
        $tags = self::TAGS;
        $tags[MusicClassifierTag::TYPE_MOOD]['min_score'] = 0.5;

        $tagGroups = $this->select(
            $this->response(
                genres: [ self::tag('techno', 'Techno', 0.3) ],
                mood: [ self::tag('dark', 'Dark', 0.3) ],
            ),
            $tags,
        );

        self::assertSame([ 'genre' => [ 'Techno' ] ], $this->tagNames($tagGroups));
    }

    /** Typ, którego analiza się nie powiodła, ma wartość null, a pozostałe typy są wybierane normalnie */
    public function testFailedTypeIsMarkedAsNull(): void
    {
        $tagGroups = $this->select($this->response(
            genres: [ self::tag('techno', 'Techno', 0.4) ],
            errors: [ [ 'analyzer' => 'mood', 'message' => 'Essentia exception' ] ],
        ));

        self::assertSame([ 'genre' => [ 'Techno' ], 'mood' => null ], $this->tagNames($tagGroups));
    }

    private function select(array $response, array $tags = self::TAGS): array
    {
        $selector = new TrackTagSelector([ 'tags' => $tags, 'skipped_tags' => self::SKIPPED_TAGS ]);

        return $selector(MusicClassifierResult::fromResponse($response));
    }

    private function tagNames(array $tagGroups): array
    {
        return array_map(
            static fn (?array $tags): ?array => $tags === null
                ? null
                : array_map(static fn (MusicClassifierTag $tag): string => $tag->getName(), $tags),
            $tagGroups,
        );
    }

    private function contactResponse(): array
    {
        return $this->response(
            genres: [
                self::tag('speedgarage', 'Speed Garage', 0.3281),
                self::tag('trance', 'Trance', 0.2022),
                self::tag('house', 'House', 0.198),
                self::tag('techtrance', 'Tech Trance', 0.1371),
                self::tag('ukgarage', 'UK Garage', 0.1097),
            ],
            mood: [
                self::tag('energetic', 'Energetic', 0.3099),
            ],
            instruments: [
                self::tag('synthesizer', 'Synthesizer', 0.8377),
                self::tag('bass', 'Bass', 0.4374),
                self::tag('sampler', 'Sampler', 0.3051),
                self::tag('drummachine', 'Drum Machine', 0.2309),
            ],
            tags: [
                self::tag('electronic', 'Electronic', 0.8038),
                self::tag('dance', 'Dance', 0.6079),
                self::tag('house', 'House', 0.2994),
            ],
        );
    }

    /** Element listy z API: identyfikator, nazwa wyświetlana i dopasowanie */
    private static function tag(string $id, string $label, float $score): array
    {
        return [ 'id' => $id, 'label' => $label, 'score' => $score ];
    }

    private function response(
        array $genres = [],
        array $mood = [],
        array $instruments = [],
        array $tags = [],
        array $mirex = [],
        array $errors = [],
    ): array {
        $response = [
            'audio_md5' => '0ea476e3977df9c064003ab22927828e',
            'bpm' => [ 'value' => 136.0, 'confidence' => 2.7273 ],
            'key' => [ 'value' => 'F# minor', 'confidence' => 0.6188 ],
            'genre' => $genres,
            'mirex' => $mirex,
            'mood' => $mood,
            'instrument' => $instruments,
            'tags' => $tags,
        ];

        // music-classifier dodaje klucz errors tylko wtedy, gdy któryś analizator zawiódł
        return $errors ? $response + [ 'errors' => $errors ] : $response;
    }
}
