<?php

namespace Assistant\Module\Common\Controller;

use Assistant\Module\Common\Extension\MusicClassifier\MusicClassifierException;
use Assistant\Module\Common\Extension\MusicClassifier\MusicClassifierService;
use Assistant\Module\Track\Extension\TrackService;
use Fig\Http\Message\StatusCodeInterface;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;

final readonly class MusicClassifierController
{
    public function __construct(
        private MusicClassifierService $musicClassifierService,
        private TrackService $trackService,
    ) {
    }

    public function get(ServerRequest $request, Response $response): ResponseInterface
    {
        $pathname = $request->getAttribute('pathname');
        $track = $this->trackService->createFromFile($pathname);

        if (!$track) {
            return $response
                ->withJson([ 'message' => sprintf('Track "%s" does not exist.', $pathname) ])
                ->withStatus(StatusCodeInterface::STATUS_NOT_FOUND);
        }

        try {
            $result = $this->musicClassifierService->analyze($track->getFile());
        } catch (MusicClassifierException $e) {
            return $response
                ->withJson([ 'message' => $e->getMessage() ])
                ->withStatus(StatusCodeInterface::STATUS_INTERNAL_SERVER_ERROR);
        }

        return $response->withJson($result->getResult());
    }
}
