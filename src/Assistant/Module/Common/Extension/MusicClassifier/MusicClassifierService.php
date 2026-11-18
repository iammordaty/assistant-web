<?php

namespace Assistant\Module\Common\Extension\MusicClassifier;

use Assistant\Module\Common\Extension\Config;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use JsonException;
use Monolog\Logger;
use SplFileInfo;

final readonly class MusicClassifierService
{
    private function __construct(private ClientInterface $client, private Logger $logger)
    {
    }

    public static function create(Config $config, Logger $logger): self
    {
        return new self(new Client($config->get(self::class)), $logger);
    }

    public function analyze(SplFileInfo $track): MusicClassifierResult
    {
        try {
            $response = $this->client->request('GET', 'process', [
                'query' => [ 'pathname' => $track->getPathname() ],
            ]);

            $rawResult = json_decode($response->getBody()->getContents(), true, flags: JSON_THROW_ON_ERROR);
        } catch (GuzzleException|JsonException $e) {
            throw new MusicClassifierException($e->getMessage(), previous: $e);
        }

        $result = MusicClassifierResult::fromResponse($rawResult);

        if ($result->getErrors()) {
            $this->logger->warning('Music classifier returned a partial result', [
                'pathname' => $track->getPathname(),
                'errors' => $result->getErrors(),
            ]);
        }

        return $result;
    }
}
