<?php

use Assistant\Module\Collection\Extension\Autocomplete\TrackAutocompleteService;
use Assistant\Module\Collection\Task\CleanerTask;
use Assistant\Module\Track\Task\RenameTrackTask;
use Assistant\Module\Collection\Task\IndexerTask;
use Assistant\Module\Collection\Extension\Reader\DirectoryReader;
use Assistant\Module\Collection\Extension\Reader\FileReader;
use Assistant\Module\Collection\Extension\Reader\FileReaderFacade;
use Assistant\Module\Collection\Extension\Reader\IncomingFileReader;
use Assistant\Module\Collection\Extension\Reader\MetadataParser\MetadataParser;
use Assistant\Module\Collection\Extension\Reader\ReaderFacade;
use Assistant\Module\Common\Extension\Breadcrumbs\Breadcrumbs;
use Assistant\Module\Common\Extension\Breadcrumbs\BreadcrumbsBuilder;
use Assistant\Module\Common\Extension\Config;
use Assistant\Module\Common\Extension\GetId3\Adapter as Id3Adapter;
use Assistant\Module\Common\Extension\LogView;
use Assistant\Module\Common\Extension\Messages;
use Assistant\Module\Common\Extension\MusicClassifier\MusicClassifierService;
use Assistant\Module\Common\Extension\Pagerfanta\PagerfantaTwigRuntimeLoaderFactory;
use Assistant\Module\Common\Extension\RouteResolver;
use Assistant\Module\Common\Extension\SimilarTracksCollection\SimilarTracksCollectionService;
use Assistant\Module\Common\Extension\SlugifyService;
use Assistant\Module\Common\Extension\Twig\DurationTwigExtension;
use Assistant\Module\Common\Extension\Twig\IntlMessageFormatterTwigExtension;
use Assistant\Module\Common\Repository\LogRepository;
use Assistant\Module\Directory\Extension\DirectoryService;
use Assistant\Module\Directory\Repository\DirectoryRepository;
use Assistant\Module\Mix\Extension\MixService;
use Assistant\Module\Mix\Repository\MixRepository;
use Assistant\Module\Search\Extension\Service\DirectorySearchService;
use Assistant\Module\Search\Extension\Service\RandomTrackListGenerator;
use Assistant\Module\Search\Extension\Service\TrackSearchService;
use Assistant\Module\Track\Extension\BeatportTrackMetadataSuggestionsService;
use Assistant\Module\Track\Extension\Similarity\Similarity;
use Assistant\Module\Track\Extension\Similarity\SimilarityBuilder;
use Assistant\Module\Track\Extension\TrackFilenameSuggestion;
use Assistant\Module\Track\Extension\TrackLocationArbiter;
use Assistant\Module\Track\Extension\TrackService;
use Assistant\Module\Track\Extension\TrackTagSelector;
use Assistant\Module\Track\Repository\TrackRepository;
use Assistant\Module\Track\Repository\TrackStatsRepository;
use gfaugere\Monolog\Formatter\ColoredLineFormatter;
use MongoDB\Client as MongoDBClient;
use Monolog\Handler\ErrorLogHandler;
use Monolog\Handler\MongoDBHandler;
use Monolog\Logger;
use Pagerfanta\Twig\Extension\PagerfantaExtension;
use Psr\Container\ContainerInterface as Container;
use Psr\Log\LoggerInterface;
use Slim\App;
use Slim\Views\Twig;
use Twig\Extension\DebugExtension as TwigDebugExtension;
use Twig\Extra\String\StringExtension;

use function DI\autowire;
use function DI\create;

return static fn (string $baseDir, array $config): array => [
    Config::class => create()->constructor($config),

    DirectoryReader::class => autowire(),

    DirectoryRepository::class => function (Container $container): DirectoryRepository {
        $storage = $container->get(Config::class)->get('storage');

        $client = new MongoDBClient($storage['connection_uri']);
        $database = $client->selectDatabase($storage['database']);

        $repository = DirectoryRepository::factory($database);

        return $repository;
    },

    DirectoryService::class => autowire(),

    DirectorySearchService::class => autowire(),

    FileReader::class => function (Container $container): FileReader {
        $metadataParserParams = $container->get(Config::class)->get('track_metadata_parser');

        $fileReader = new FileReader(
            $container->get(Id3Adapter::class),
            new MetadataParser($metadataParserParams),
            $container->get(SlugifyService::class),
        );

        return $fileReader;
    },

    FileReaderFacade::class => autowire(),

    IncomingFileReader::class => function (Container $container): IncomingFileReader {
        $metadataParserParams = $container->get(Config::class)->get('track_metadata_parser');

        $fileReader = new IncomingFileReader(
            $container->get(Id3Adapter::class),
            new MetadataParser($metadataParserParams),
            $container->get(SlugifyService::class),
        );

        return $fileReader;
    },

    Id3Adapter::class => create(),

    Messages::class => create(),

    IndexerTask::class => fn (Container $container): IndexerTask => IndexerTask::factory($container),

    CleanerTask::class => fn (Container $container): CleanerTask => CleanerTask::factory($container),

    RenameTrackTask::class => fn (Container $container): RenameTrackTask => RenameTrackTask::factory($container),

    Logger::class => function (Container $container): LoggerInterface {
        $storage = $container->get(Config::class)->get('storage');

        $handlers = [
            new MongoDBHandler(
                new MongoDBClient($storage['connection_uri']),
                $storage['database'],
                LogRepository::COLLECTION_NAME
            ),
            (new ErrorLogHandler(level: Logger::INFO))->setFormatter(new ColoredLineFormatter(
                '[%datetime%] [%level_name%] %message% %context%',
                'H:i:s',
                false,
                true,
                [
                    Logger::DEBUG => "\033[0;37m",
                    Logger::INFO => "\033[0;37m",
                    Logger::NOTICE => "\033[0;33m",
                    Logger::WARNING => "\033[1;33m",
                    Logger::ERROR => "\033[0;31m",
                    Logger::CRITICAL => "\033[1;31m",
                    Logger::ALERT => "\033[4;41m",
                    Logger::EMERGENCY => "\033[4;41m",
                ]
            )),
        ];

        return new Logger('assistant-logger', $handlers);
    },

    LogRepository::class => function (Container $container): LogRepository {
        $storage = $container->get(Config::class)->get('storage');

        $client = new MongoDBClient($storage['connection_uri']);
        $database = $client->selectDatabase($storage['database']);

        $repository = LogRepository::factory($database);

        return $repository;
    },

    LogView::class => autowire(),

    MixRepository::class => function (Container $container): MixRepository {
        $storage = $container->get(Config::class)->get('storage');

        $client = new MongoDBClient($storage['connection_uri']);
        $database = $client->selectDatabase($storage['database']);

        $repository = MixRepository::factory($database);

        return $repository;
    },

    MixService::class => autowire(),

    Breadcrumbs::class => autowire(),

    BreadcrumbsBuilder::class => autowire(),

    ReaderFacade::class => autowire(),

    RouteResolver::class => function (Container $container): RouteResolver {
        $routeParser = $container->get(App::class)->getRouteCollector()->getRouteParser();
        $urlResolver = new RouteResolver($routeParser);

        return $urlResolver;
    },

    SimilarityBuilder::class => function (Container $container): SimilarityBuilder {
        $parameters = $container->get(Config::class)->get(Similarity::class);

        return new SimilarityBuilder(
            $container->get(TrackSearchService::class),
            $container->get(SimilarTracksCollectionService::class),
            $parameters['providers_parameters'],
            $parameters['providers_weights'],
            $parameters['min_similarity_value'],
            $parameters['max_tracks'],
            $parameters['modes'],
        );
    },

    SimilarTracksCollectionService::class => autowire(),

    SlugifyService::class => create(),

    TrackAutocompleteService::class => autowire(),

    TrackFilenameSuggestion::class => autowire(),

    TrackLocationArbiter::class => autowire(),

    BeatportTrackMetadataSuggestionsService::class => autowire(),

    MusicClassifierService::class => function (Container $container): MusicClassifierService {
        $musicClassifierService = MusicClassifierService::create(
            $container->get(Config::class),
            $container->get(Logger::class),
        );

        return $musicClassifierService;
    },

    TrackTagSelector::class => function (Container $container): TrackTagSelector {
        $parameters = $container->get(Config::class)->get(TrackTagSelector::class);

        return new TrackTagSelector($parameters);
    },

    TrackRepository::class => function (Container $container): TrackRepository {
        $storage = $container->get(Config::class)->get('storage');

        $client = new MongoDBClient($storage['connection_uri']);
        $database = $client->selectDatabase($storage['database']);

        $repository = TrackRepository::factory($database);

        return $repository;
    },

    RandomTrackListGenerator::class => autowire(),

    TrackSearchService::class => autowire(),

    TrackService::class => autowire(),

    TrackStatsRepository::class => function (Container $container): TrackStatsRepository {
        $storage = $container->get(Config::class)->get('storage');

        $client = new MongoDBClient($storage['connection_uri']);
        $database = $client->selectDatabase($storage['database']);

        $repository = TrackStatsRepository::factory($database);

        return $repository;
    },

    Twig::class => function (Container $container) use ($baseDir): Twig {
        $paths = [
            'common' => $baseDir . '/src/Assistant/Module/Common/Resources/templates/',
            'dashboard' => $baseDir . '/src/Assistant/Module/Dashboard/Resources/templates/',
            'directory' => $baseDir . '/src/Assistant/Module/Directory/Resources/templates/',
            'mix' => $baseDir . '/src/Assistant/Module/Mix/Resources/templates/',
            'search' => $baseDir . '/src/Assistant/Module/Search/Resources/templates/',
            'track' => $baseDir . '/src/Assistant/Module/Track/Resources/templates/',
        ];

        $settings = [
            'debug' => true,
            'strict_variables' => true,
        ];

        $view = Twig::create($paths, $settings);

        $view->addExtension(DurationTwigExtension::factory());
        $view->addExtension(new IntlMessageFormatterTwigExtension());
        $view->addExtension(new PagerfantaExtension());
        $view->addExtension(new StringExtension()); // do |u.truncate()
        $view->addExtension(new TwigDebugExtension());

        $pagerfantaRuntimeLoader = PagerfantaTwigRuntimeLoaderFactory::createRuntimeLoader($container);
        $view->addRuntimeLoader($pagerfantaRuntimeLoader);

        return $view;
    },
];
