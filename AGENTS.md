# AGENTS.md

This file provides guidance to AI agents when working with code in this repository.

## Project Overview

"Assistant" — a private, self-hosted web-based music collection management tool for personal home DJ-ing and music library management. It is used exclusively for individual home use and allows browsing, searching, and organizing a personal music library; finding similar tracks via audio similarity (Musly) and metadata analysis (BPM, key, genre, year); editing ID3 tags; extracting audio features (Music Classifier API); retrieving track information from Beatport; and building and rearranging DJ mixes.

The project is developed and maintained as a personal application, not as a commercial product or multi-user service. Solutions should prioritize clarity, maintainability, and modern software engineering practices. Code should be clean, elegant, easy to understand, and structured in a way that supports future development and experimentation.

Performance is important, but it is a secondary priority. Prefer readable and robust implementations over premature optimization. Optimize only when there is a demonstrated need or measurable bottleneck.

## Agent Operating Principles

- Prefer modifying existing code over introducing new abstractions.
- Do not introduce new frameworks, libraries, or architectural patterns without explicit instruction.
- Follow existing module boundaries strictly (no cross-module shortcuts).
- Keep changes minimal and localized unless a refactor is explicitly requested.
- When in doubt: align with existing patterns in the same module.
- Never load or analyze entire files unless necessary — prefer targeted reads.
- Never propose refactors of unrelated code.

## Tech Stack

- **Backend:** PHP 8.5, Slim Framework 4 (PSR-15), PHP-DI (autowiring)
- **Frontend:** Twig 3, jQuery/Bootstrap 5/Tabler (general), React 19 (Mix module), esbuild
- **Database:** MongoDB (native PHP extension)
- **CLI:** Symfony Console 5.3
- **Infrastructure:** Docker (PHP-FPM, Nginx, MongoDB, music-classifier, music-similarity services)

## Commands

### Build frontend

```bash
yarn build # production build → public/js/mix.dist.js
yarn watch # dev watch mode with source maps
```

### Run tests

```bash
./vendor/bin/phpunit
./vendor/bin/phpunit tests/path/To/TestFile.php
```

### Run CLI tasks

```bash
php bin/console.php <command>
```

Key commands:
- AudioDataCalculatorTask
- IndexerTask
- CleanerTask
- CollectionAnalysisTask
- SimilarTracksCollectionReIndexerTask

### Docker

```bash
docker-compose up
```

- Docker is the default development environment.
- Do not assume local PHP/Node installations.
- External services (similarity, classifier) must be treated as network dependencies.

### Dependencies

```bash
composer install
yarn install
```

## Architecture

### Entry Points

- **Web:** `public/index.php`
- **CLI:** `bin/console.php`

### Configuration (`config/`)

- `config.inc` — app settings
- `container.inc` — DI definitions
- `routes.inc` — route definitions
- `middleware.inc` — middleware stack
- `tasks.inc` — CLI commands

### Module Structure (`src/Assistant/Module/`)

All source lives under `src/Assistant/` and follows Composer autoloading (PSR-4 unless explicitly stated otherwise).

Modules:

- Collection
- Track
- Mix
- Search
- Directory
- Dashboard
- Common

Layering:

Controller → Service → Repository

## Key Subsystems

### Track Similarity

Multi-provider system combining Musly audio similarity with metadata matching.

The track page shows it as "Powiązane utwory". The panel has presets (`RelatedTracksMode`: similar, lift, energy boost, cool down, mood/style/pulse switch, reset; keys 1–8) above the providers. A preset fills the form with its providers and a target computed on the server (`SimilarityBuilder::getPresets()`: tempo in percent, Camelot step, target scale, half/double-time); the form is the only source of providers and target values, and the preset sent with it contributes only its weights and tolerances (`config.inc`, `Similarity::class['modes']`). Every track page starts with "Podobne". The `Favorite` provider is a filter only (favorites in the query, no score). The `IndexedPeriod` provider relates tracks added to the collection in nearby months (both `Singles` and `Other`), widening its window until enough candidates match.

### Audio Data

BPM, key, genre and tag extraction by the Music Classifier API (`GET /process?pathname=`, the `music-classifier` service). `MusicClassifierService` calls it on demand; results live only in the classifier's cache (keyed by audio MD5), never in MongoDB or on disk. Track pages render the tags synchronously from `TrackService::getTags()`, selected by `TrackTagSelector`. The API returns a separate list per tag type (the `MusicClassifierTag::TYPE_*` values are the response keys). Each tag has a stable `id` (lowercase letters and digits, the same for one feature across types, e.g. `hiphop`) and a canonical display `label` (Title Case, acronyms kept), which the app renders as is (except `mirex`, whose label is a long list of moods: `TrackTagSelector` names the tag `Cluster 1`–`Cluster 5` after its `id` and keeps the label as the tag description; the page shows a tooltip only for tags with a description); `skipped_tags` and deduplication across types use the `id`. Scores of different types are not comparable, so tags are picked per type according to the `TrackTagSelector` config (`tags`: display order, limit and minimum score per type; `skipped_tags`) and returned grouped by type, each group rendered separately on the page. A failure of a single analyzer does not reject the response: `MusicClassifierResult` keeps the other results (`getBpm()`/`getMusicalKey()` return null for a failed analyzer, `getErrors()` lists failures), `MusicClassifierService` logs a warning, `TrackTagSelector` marks a failed tag type as `null` and the track page shows which types could not be determined. Target state: tags of collection tracks stored in `Track::tags` and read from MongoDB, and the first analysis triggered by an inotify-driven Symfony task that also fills the Beatport suggestions cache for incoming tracks.

The indexer (`IndexerTask`) is the guarantee that tracks entering the collection meet the collection criteria, including complete audio data. Besides its existing validation, it always has the Music Classifier recompute the audio MD5 from the file: when the MD5 matches the cached results, the track is indexed; otherwise the indexer waits until all analyzers are computed or fails with an error. A track without complete audio data must not reach the collection.

Incoming flow: when a new MP3 lands in the incoming directory, Huginn triggers `track:calculate-audio-data` (`AudioDataCalculatorTask`), which has the Music Classifier compute the audio MD5 and all analyzers, so the classifier cache is complete; about two minutes later Huginn opens the incoming track page to fill the suggestions cache. Moving a track to the collection is a manual decision that takes days rather than minutes (some tracks are never moved, which is an accepted cost of computing their data), so by the time the indexer runs, the audio MD5 matches complete cached results.

### Mix Frontend

React 19 app with hooks:
- useMixApi
- useKeyboardShortcuts
- useDragReorder

## Collection Filesystem Structure

The music library lives under `collection.root_dir` (`/collection`). Only three directories matter to the app (configured in `config/config.inc`); everything else under root (Albums, Compilations, Sets, `@eaDir`, etc.) must be ignored.

- **`/collection/_new`** — incoming (`collection.incoming_dir`). Newly bought/added tracks not yet part of the collection: awaiting tag fixes, renaming, and DB indexing. Treat as a queue.
- **`/collection/_new/_zrobione`** — ready (`collection.ready_dir`). Transitional "done" folder inside incoming, holding tracks already processed (tags fixed / renamed) and ready for further handling. When a track is renamed with the "mark as ready" flag, `TrackRenameService` prepends this dir's basename to the target path, moving the file here. Not indexed as part of the collection.
- **`/collection/Other`** — indexed. **Single tracks** already in the collection (one track picked from an album/single/EP — never a whole release). Same `<Year>/<Month No> <Month Name>` nesting as `Singles`, but **no `Artist/Release` directories** — that is all "flat" means here: `Other/<Year>/<Month No> <Month Name>/Artist - Track.mp3` (no track numbers). A handful of older entries sit one level shallower, in a year-only bucket such as `Other/- 2006/` (the leading dash is stripped by `IndexedDate`); treat those as legacy, not as the norm.
- **`/collection/Singles`** — indexed. **Whole releases** (single/EP/maxi/remix pack, 1..N tracks). Nested structure:

```
Singles/<Year>/<Month No> <Month Name>/<Artist>/<Release>/<Artist> - <Track No> - <Title 1>.mp3
Singles/<Year>/<Month No> <Month Name>/<Artist>/<Release>/<Artist> - <Track No> - <Title 2>.mp3
Singles/<Year>/<Month No> <Month Name>/<Artist>/<Release>/<Artist> - <Track No> - <Title 3>.mp3
# ...

# or

Singles/<Year>/<Month No> <Month Name>/<Artist>/<Release>/<Track No>. <Artist 1> - <Title 1>.mp3
Singles/<Year>/<Month No> <Month Name>/<Artist>/<Release>/<Track No>. <Artist 1> feat. <Artist 2> - <Title 2>.mp3
Singles/<Year>/<Month No> <Month Name>/<Artist>/<Release>/<Track No>. <Artist 1> feat. <Artist 3> - <Title 3>.mp3
# ...

# where Month No is as 1-based, zero-padded month number, Month No - lowercased month full name in polish, ie:
# 01. styczeń
# 04. kwiecień
# 09. wrzesień
# 12. grudzień
```

Two equally valid filename formats in `Singles`. Neither is a fallback or an exception —
which one applies is decided by **sort order inside the release directory**: the track number must
sit wherever it keeps files in the same order as on the real release (CD, vinyl, digital single).

- **Single artist across the whole release** — the artist does not affect sorting, so the number
  goes in the middle: `Artist - NN - Title.mp3` (track number mandatory).
- **Artist varies within the release** (various artists, "X vs. Y", collaborations) — the artist
  name would break the order, so the number leads: `NN. Artist - Title.mp3`.

```
Singles/2009/08. sierpień/Hardy Hard/Hardy Hard presents The Silver Surfer 2003/
    Hardy Hard - 01 - The Silver Surfer 2003 [DJ Kadozer Short Mix].mp3
    Hardy Hard - 02 - The Silver Surfer 2003 [Original Short Mix].mp3

Singles/2013/04. kwiecień/David Guetta vs. The Egg/Love Don't Let Me Go (Walking Away)/
    01. David Guetta vs. The Egg - Love Don't Let Me Go (Walking Away) [Famous Radio Edit].mp3
    03. The Egg - Walking Away [Tocadisco's Acid Walk Mix].mp3
```

In the second layout the release directory (`David Guetta vs. The Egg`) **cannot be rebuilt from a
single track's metadata** — track 03 has artist `The Egg`, and the model has no album-artist
concept. That is why renaming in that layout changes the filename only and leaves the release
directory untouched.

### Location rules & gotchas

- Location type is resolved by `TrackLocationArbiter` against `collection.indexed_dirs` / `incoming_dir` / `ready_dir`, **not** by `root_dir` (a path under root but outside indexed dirs is `UNSUPPORTED`, not in-collection). `LocationKind` is a **pure classification** enum. The filename patterns live in the `FilenameFormat` enum, picking one is `FilenameFormatSuggester`'s job (suggestion only), and turning a chosen format into a real path is `TrackRenameService`'s.
- `ready_dir` is nested inside `incoming_dir`, so the arbiter checks it **first** (most-specific wins) and maps it to `LocationKind::READY`, distinct from `INCOMING`. `isInIncoming()` is true for both (physically under incoming, both outside the collection); `isReady()` is the precise predicate for "in `ready_dir`". Use `isReady()` (not `isInIncoming()`) when selecting processed files to promote into the collection, so raw incoming files are not swept in.
- The same track may exist both as a single in `Other` and as part of a full release in `Singles` — always consider the directory context.
- **There is NO letter directory** (e.g. `Singles/A/...`). Any older comment/test implying a `<letter>` segment is wrong; the segment two levels above the file is `Year/Month`.
- **`Singles`/`Other`, `<Year>` and `<Month>` are immutable during a rename.** `TrackRenameService::baseDirFor()` climbs one directory level per `/` in the chosen format and **never goes above the `Year/Month` dir** (`TrackLocationArbiter::getDateDir()`); outside the collection the boundary is `incoming_dir` / `ready_dir`. That single rule reproduces every layout: a format with two slashes rebuilds `Artist/Release` under `Year/Month`, a format with none renames the file where it already sits — which is exactly why the various-artists layout leaves the release directory alone.
- The `Year/Month` segment is **positional relative to the file** and its name is preserved verbatim. It is never derived from metadata and never relocated when the artist changes. Do not "fix" it to compute anything from the artist; that would corrupt the real `Year/Month` structure.
- **The write layer never guesses the format** — it is always an explicit input (`UpdateTrackCommand::$format`, CLI `track:rename --format`). Recognising the current layout happens only in `FilenameFormatSuggester`, to preselect a choice the user sees and can override. A wrong suggestion is self-correcting; a wrong silent rename is not.
- **Every action that changes the filesystem must suggest as much as possible and force nothing.** Releases that escape the rules do exist and have to be nameable by hand, so each rename entry point also offers a manual target path.
- A track is a **single** (→ `Singles`) when Beatport reports `release.trackCount === 1 && trackNumber === 1`; otherwise it is one track off an album or compilation (→ `Other`). **No data → `Other`.** This is a domain rule about where a track belongs; **no code implements it yet** — `FilenameFormatSuggester` currently keys only off `LocationKind` and the existing filename, because nothing in the app moves a track between `Singles` and `Other`.
- **Never move files between incoming and the collection.** Incoming is a separate world (it can be reorganised straight from Finder without affecting anything else); no rename flow crosses that boundary.

## Data Flow

Controllers → Services → Repositories/Extensions → Response (Twig/JSON)

### Error Handling

- Services throw domain-specific exceptions.
- Controllers map exceptions to HTTP responses.
- Never return partially valid data structures.

## Coding Conventions

### PHP

- Use `final readonly class` where possible.
- Use typed constants.
- DI via PHP-DI autowiring.
- Follow PER Coding Style 3.0.
- Avoid redundant comments.

### Comments & Documentation

- Comments and docs must describe the **current** state of the code, never the history of changes.
- Do not document previous implementations (what changed, what was removed, how it used to work). That belongs in Git.
- When a comment is warranted, explain **why** the code exists, its purpose, and any assumptions or constraints — not what is already obvious from the code.
- Remove comments that merely restate what the code plainly does.

### Immutability & DTOs

- Domain models are immutable.
- DTOs may be mutable if used for transport.
- No domain logic in DTOs.
- Never expose BSON structures outside repositories.

## API Contracts

- Avoid duplicate identifiers.
- Shape responses in DTO `toJson()` methods.
- Prefer fixing API over adding frontend null checks.
- API must be structurally stable.
- Use explicit flags instead of implicit meaning.

## React (Mix Module)

- Use hooks for logic separation.
- Keep components presentational when possible.
- Avoid global state.
- Use dedicated API hooks.
- Do not duplicate backend logic.

## Slim Framework

- Use `$request->getAttribute()` for route params.
- Invalid params → redirect, not 404.
- Register static routes before dynamic.

## Twig Templates

- Use `{% include ... only %}` to isolate scope.

## Testing

- Unit test services with logic.
- Avoid testing trivial controllers.
- Use fixtures for MongoDB instead of mocking BSON.

## Naming

- Update all layers when renaming.
- Avoid generic names (`data`, `item`, etc.).
- Avoid unnecessary abbreviations.

## Adding New Features

1. Identify module
2. Add/extend:
    - Controller
    - Service
    - Repository
3. Update DI container
4. Update routes
5. Update DTOs (if API)
6. Update UI (Twig/React)

## Common Pitfalls

- MongoDB returns BSON types — convert explicitly.
- Do not add aggregation stages with null values.
- Perform data enrichment at processing time, not rendering.
- Avoid key collisions when spreading arrays.
- Avoid heavy computations in HTTP lifecycle.
- Avoid synchronous external calls in user-facing endpoints.
- Ensure backward compatibility for MongoDB schema.

## Token Efficiency

- Do not re-read files unnecessarily.
- Do not re-run commands without reason.
- Batch edits into single operations.
- Avoid unnecessary summaries.
