<?php

declare(strict_types=1);

use chsxf\MFX\Attributes\AnonymousRoute;
use chsxf\MFX\Attributes\RequiredRequestMethod;
use chsxf\MFX\Attributes\Route;
use chsxf\MFX\HttpStatusCodes;
use chsxf\MFX\RequestMethod;
use chsxf\MFX\RequestResult;
use chsxf\MFX\Routers\BaseRouteProvider;

final class JsonGenerator extends BaseRouteProvider
{
    // Both tokens are HMAC'd with this fixed context before being passed to hash_equals() so that
    // the two operands always share the same length: hash_equals() returns false immediately on
    // differing lengths, which may leak the length of the known string (see the note in the PHP
    // documentation for hash_equals()). This value is not a secret, and it is not a validity window:
    // changing it does not rotate or expire the generator key, it only changes the digest domain.
    private const TOKEN_MAC_CONTEXT = 'normalizing';

    #[Route, AnonymousRoute, RequiredRequestMethod(RequestMethod::GET)]
    public function generate(): RequestResult
    {
        if (!$this->serviceProvider->getAuthenticationService()->hasAuthenticatedUser()) {
            $validToken = $this->serviceProvider->getConfigService()->getValue('generator.key');
            $receivedToken = trim($_SERVER['HTTP_VGTUNES_TOKEN'] ?? '');
            if (empty($receivedToken) || ($decodedToken = base64_decode($receivedToken, true)) === false) {
                return RequestResult::buildJSONRequestResult([], statusCode: HttpStatusCodes::unauthorized);
            }

            // Fixed-length digests, see TOKEN_MAC_CONTEXT
            $validHash = hash_hmac('sha256', $validToken, self::TOKEN_MAC_CONTEXT);
            $decodedHash = hash_hmac('sha256', $decodedToken, self::TOKEN_MAC_CONTEXT);
            if (!hash_equals($validHash, $decodedHash)) {
                return RequestResult::buildJSONRequestResult([], statusCode: HttpStatusCodes::unauthorized);
            }
        }

        $dbService = $this->serviceProvider->getDatabaseService();
        $dbConn = $dbService->open();

        $sql = "SELECT * FROM `artists` ORDER BY `name` ASC";
        $artists = $dbConn->getIndexed($sql, 'id', \PDO::FETCH_ASSOC);

        $sql = "SELECT `id` FROM `albums` WHERE `status` = 'removed'";
        $removedAlbumIds = $dbConn->getColumn($sql);
        if (empty($removedAlbumIds)) {
            $removedAlbumIds = [0];
        }
        $removedAlbumMarks = implode(',', array_pad([], count($removedAlbumIds), '?'));

        $sql = "SELECT * FROM `albums` WHERE `id` NOT IN ({$removedAlbumMarks}) ORDER BY `title` ASC";
        $albums = $dbConn->getIndexed($sql, 'id', \PDO::FETCH_ASSOC, $removedAlbumIds);
        $albums = array_map(function ($album) use ($artists) {
            $album['artists'] = [];
            $album['instances'] = [];
            unset($album['id']);
            return $album;
        }, $albums);

        $sql = "SELECT * FROM `album_instances` WHERE `album_id` NOT IN ({$removedAlbumMarks})";
        $instances = $dbConn->get($sql, \PDO::FETCH_ASSOC, $removedAlbumIds);
        foreach ($instances as $instance) {
            $albums[$instance['album_id']]['instances'][$instance['platform']] = $instance['platform_id'];
        }

        $sql = "SELECT * FROM `album_artists` WHERE `album_id` NOT IN ({$removedAlbumMarks}) ORDER BY `artist_order` ASC";
        $albumArtists = $dbConn->get($sql, \PDO::FETCH_ASSOC, $removedAlbumIds);
        foreach ($albumArtists as $albumArtist) {
            $albums[$albumArtist['album_id']]['artists'][] = $artists[$albumArtist['artist_id']]['slug'];
        }

        $remappedArtists = [];
        foreach ($artists as $artist) {
            $remappedArtists[$artist['slug']] = $artist['name'];
        }

        if (empty($_GET['raw'])) {
            $this->serviceProvider->getRequestService()->setAttachmentHeaders('dashboard-export.json', 'application/json');
        }

        $result = [
            'albums' => array_values($albums),
            'artists' => $remappedArtists
        ];
        return RequestResult::buildJSONRequestResult(json_encode($result), true);
    }
}
