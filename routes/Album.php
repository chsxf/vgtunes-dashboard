<?php

declare(strict_types=1);

use Analytics\TimeFrame;
use chsxf\MFX\Attributes\PreRouteCallback;
use chsxf\MFX\Attributes\RequiredRequestMethod;
use chsxf\MFX\Attributes\Route;
use chsxf\MFX\DataValidator;
use chsxf\MFX\DataValidator\FieldType;
use chsxf\MFX\DataValidator\Filters\ExistsInDB;
use chsxf\MFX\DataValidator\Filters\In;
use chsxf\MFX\DataValidator\Filters\IsJson;
use chsxf\MFX\HttpStatusCodes;
use chsxf\MFX\RequestMethod;
use chsxf\MFX\RequestResult;
use chsxf\MFX\Routers\BaseRouteProvider;
use chsxf\MFX\StringTools;
use PlatformHelpers\PlatformHelperFactory;
use PlatformHelpers\SteamGamePlatformHelper;
use RouteHelpers\AlbumRouteHelpers;

final class Album extends BaseRouteProvider
{
    use AlbumRouteHelpers;

    private const array SEARCH_QUERY_PARAMS_ADD = [
        self::CALLBACK_FIELD => '/Album/add',
        self::TITLE_PREFIX_FIELD => 'Add New Album',
        self::BACK_URL_FIELD => '/Album/show',
        self::ALLOW_BULK_SELECTION => false
    ];

    #[Route, RequiredRequestMethod(RequestMethod::GET), RequiredRequestMethod(RequestMethod::POST)]
    public function add(): RequestResult
    {
        $reqService = $this->serviceProvider->getRequestService();
        $sessionService = $this->serviceProvider->getSessionService();

        $isPost = $reqService->getRequestMethod() == RequestMethod::POST;

        if ($reqService->getRequestMethod() == RequestMethod::GET) {
            if (!empty($_REQUEST['new'])) {
                $sessionService->unsetInSession(self::SESS_ALBUM_DATA, self::SESS_BULK_SELECTION);
                $searchQueryParams = array_merge(self::SEARCH_QUERY_PARAMS_ADD, [self::ALLOW_BULK_SELECTION => true]);
                return RequestResult::buildRedirectRequestResult('/Album/searchPlatform', $searchQueryParams);
            }
        }

        if ($isPost || !empty($_GET[self::CONTINUE_WITH_BULK_SELECTION])) {
            $platformPins = [];
            if ($isPost) {
                $additionData = $_POST;
            } else {
                if (empty($sessionService[self::SESS_BULK_SELECTION])) {
                    return RequestResult::buildStatusRequestResult(HttpStatusCodes::badRequest);
                }
                if (empty($sessionService[self::SESS_BULK_SELECTION][self::BULK_SELECTION_DATA]) || !is_array($sessionService[self::SESS_BULK_SELECTION][self::BULK_SELECTION_DATA])) {
                    return RequestResult::buildStatusRequestResult(HttpStatusCodes::internalServerError);
                }

                $bulkData = $sessionService[self::SESS_BULK_SELECTION];
                $platformPins = $bulkData[self::BULK_PINS] ?? [];

                $additionData = [];
                parse_str($bulkData[self::BULK_SELECTION_DATA][0], $additionData);
            }

            $validator = self::createSearchResultValidator();
            if (!$validator->validate($additionData)) {
                return RequestResult::buildStatusRequestResult();
            }

            $decodedArtists = json_decode($validator[self::ARTISTS_FIELD]);

            if (isset($sessionService[self::SESS_ALBUM_DATA][self::FUNCTION]) && $sessionService[self::SESS_ALBUM_DATA][self::FUNCTION] == __FUNCTION__) {
                $sessionAlbumData = $sessionService[self::SESS_ALBUM_DATA];
                $sessionAlbumData[self::INSTANCES_FIELD][$validator[self::PLATFORM_FIELD]] = self::createInstanceEntry($validator, $decodedArtists);
                if ($validator[self::PLATFORM_FIELD] == Platform::deezer->value) {
                    $sessionAlbumData[self::COVER_URL_FIELD] = $validator[self::COVER_URL_FIELD];
                }
            } else {
                $initialPlatform = Platform::from($validator[self::PLATFORM_FIELD]);
                $helper = PlatformHelperFactory::get($initialPlatform, $this->serviceProvider);
                $platformAlbumDetails = $helper->getAlbumDetails($validator[self::PLATFORM_ID_FIELD]);
                if ($platformAlbumDetails === false) {
                    return RequestResult::buildStatusRequestResult(HttpStatusCodes::internalServerError);
                }

                $title = $validator[self::TITLE_FIELD];
                $artists = $decodedArtists;
                if ($platformAlbumDetails !== null) {
                    $title = $platformAlbumDetails->title;
                    $artists = $platformAlbumDetails->artists;
                }

                $sessionAlbumData = [
                    self::FUNCTION => __FUNCTION__,
                    self::TITLE_FIELD => $title,
                    self::ARTISTS_FIELD => $artists,
                    self::COVER_URL_FIELD => $validator[self::COVER_URL_FIELD],
                    self::INSTANCES_FIELD => [
                        $validator[self::PLATFORM_FIELD] => self::createInstanceEntry($validator, $decodedArtists, overrides: [self::TITLE_FIELD => $title])
                    ]
                ];

                if ($validator[self::PLATFORM_FIELD] == Platform::steamGame->value) {
                    $heroCapsuleUrl = SteamGamePlatformHelper::getHeroCapsuleUrl($validator[self::PLATFORM_ID_FIELD], time());
                    if ($heroCapsuleUrl !== null) {
                        $sessionAlbumData[self::COVER_URL_FIELD] = $heroCapsuleUrl;
                    }
                }
            }

            foreach (Platform::PLATFORMS as $platformCase => $_) {
                $platform = Platform::from($platformCase);
                if (!array_key_exists($platform->value, $sessionAlbumData[self::INSTANCES_FIELD])) {
                    if (array_key_exists($platform->value, $platformPins)) {
                        $sessionAlbumData[self::INSTANCES_FIELD][$platform->value] = [
                            self::PLATFORM_ID_FIELD => $platformPins[$platform->value],
                            self::DATA_STATUS => AlbumDataStatus::new
                        ];
                    } else {
                        $helper = PlatformHelperFactory::get($platform, $this->serviceProvider);
                        if (!empty($helper->autoSearchEnabled)) {
                            if (($exactMatch = $helper->searchExactMatch($sessionAlbumData[self::TITLE_FIELD], $sessionAlbumData[self::ARTISTS_FIELD])) !== null) {
                                $exactMatch[self::DATA_STATUS] = AlbumDataStatus::new;
                                $sessionAlbumData[self::INSTANCES_FIELD][$platform->value] = $exactMatch;
                            } else {
                                $sessionAlbumData[self::INSTANCES_FIELD][$platform->value] = [self::DATA_STATUS => AlbumDataStatus::unknown];
                            }
                        }
                    }
                }
            }

            $sessionService[self::SESS_ALBUM_DATA] = $sessionAlbumData;
            return RequestResult::buildRedirectRequestResult('/Album/show');
        }

        return RequestResult::buildStatusRequestResult(HttpStatusCodes::badRequest);
    }

    #[Route, RequiredRequestMethod(RequestMethod::POST)]
    public function edit(array $params): RequestResult
    {
        $sessionService = $this->serviceProvider->getSessionService();

        $dbService = $this->serviceProvider->getDatabaseService();
        $dbConn = $dbService->open();

        $queryValidator = self::createQueryValidator($dbConn);
        if (!$queryValidator->validate($params)) {
            return RequestResult::buildStatusRequestResult(HttpStatusCodes::badRequest);
        }

        $albumId = intval($queryValidator['0']);
        try {
            self::getSavedAlbumDetails($dbConn, $this->serviceProvider->getConfigService(), $albumId);
        } catch (Exception) {
            return RequestResult::buildStatusRequestResult(HttpStatusCodes::badRequest);
        }

        $validator = self::createSearchResultValidator();
        if (!$validator->validate($_POST)) {
            return RequestResult::buildStatusRequestResult(HttpStatusCodes::badRequest);
        }

        $decodedArtists = json_decode($validator[self::ARTISTS_FIELD]);

        if (
            isset($sessionService[self::SESS_ALBUM_DATA])
            && $sessionService[self::SESS_ALBUM_DATA][self::FUNCTION] == __FUNCTION__
            && !empty($sessionService[self::SESS_ALBUM_DATA][self::ALBUM_ID])
            && $sessionService[self::SESS_ALBUM_DATA][self::ALBUM_ID] == $albumId
        ) {
            $sessionAlbumData = $sessionService[self::SESS_ALBUM_DATA];
            $sessionAlbumData[self::INSTANCES_FIELD][$validator[self::PLATFORM_FIELD]] = self::createInstanceEntry($validator, $decodedArtists);
        } else {
            $sessionAlbumData = [
                self::FUNCTION => __FUNCTION__,
                self::ALBUM_ID => $albumId,
                self::INSTANCES_FIELD => [
                    $validator[self::PLATFORM_FIELD] => self::createInstanceEntry($validator, $decodedArtists)
                ]
            ];
        }

        $sessionService[self::SESS_ALBUM_DATA] = $sessionAlbumData;

        $redirectUrl = "/Album/show/{$albumId}";
        return RequestResult::buildRedirectRequestResult($redirectUrl);
    }

    #[Route, RequiredRequestMethod(RequestMethod::POST)]
    public function removePlatform(): RequestResult
    {
        $dbService = $this->serviceProvider->getDatabaseService();
        $dbConn = $dbService->open();

        $validator = new DataValidator();
        $validator->createField(self::ALBUM_ID, FieldType::POSITIVE_INTEGER, required: false)
            ->addFilter(new ExistsInDB('albums', 'id', $dbConn));
        $validator->createField(self::PLATFORM_FIELD, FieldType::TEXT)
            ->addFilter(new In(array_keys(Platform::PLATFORMS)));

        if (!$validator->validate($_POST)) {
            return RequestResult::buildStatusRequestResult(HttpStatusCodes::badRequest);
        }

        $albumId = $validator->getFieldValue(self::ALBUM_ID, true);
        $platform = $validator[self::PLATFORM_FIELD];
        $isNew = empty($albumId);

        $sessionService = $this->serviceProvider->getSessionService();
        if (isset($sessionService[self::SESS_BULK_SELECTION][self::BULK_PINS][$platform])) {
            $bulkData = $sessionService[self::SESS_BULK_SELECTION];
            $bulkPins = $bulkData[self::BULK_PINS];
            unset($bulkPins[$platform]);
            $bulkData[self::BULK_PINS] = $bulkPins;
            $sessionService[self::SESS_BULK_SELECTION] = $bulkData;
        }

        if ($isNew) {
            $sessionService = $this->serviceProvider->getSessionService();
            if (!isset($sessionService[self::SESS_ALBUM_DATA])) {
                return RequestResult::buildStatusRequestResult(HttpStatusCodes::badRequest);
            }

            $sessionAlbumData = $sessionService[self::SESS_ALBUM_DATA];
            unset($sessionAlbumData[self::INSTANCES_FIELD][$validator[self::PLATFORM_FIELD]]);
            $sessionService[self::SESS_ALBUM_DATA] = $sessionAlbumData;

            return RequestResult::buildRedirectRequestResult('/Album/show');
        } else {
            $sql = "DELETE FROM `album_instances` WHERE `album_id` = ? AND `platform` = ?";
            if ($dbConn->exec($sql, $albumId, $platform) === false) {
                return RequestResult::buildStatusRequestResult(HttpStatusCodes::badRequest);
            }
            return RequestResult::buildRedirectRequestResult("/Album/show/{$albumId}");
        }
    }

    #[Route, RequiredRequestMethod(RequestMethod::POST)]
    public function replaceMetaData(): RequestResult
    {
        $dbService = $this->serviceProvider->getDatabaseService();
        $dbConn = $dbService->open();

        $validator = new DataValidator();
        $validator->createField(self::ALBUM_ID, FieldType::POSITIVE_INTEGER, required: false)
            ->addFilter(new ExistsInDB('albums', 'id', $dbConn));
        $validator->createField(self::PLATFORM_FIELD, FieldType::TEXT)
            ->addFilter(new In(array_keys(Platform::PLATFORMS)));

        if (!$validator->validate($_POST)) {
            return RequestResult::buildStatusRequestResult(HttpStatusCodes::badRequest);
        }

        $albumId = $validator->getFieldValue(self::ALBUM_ID, true);
        $platform = Platform::from($validator[self::PLATFORM_FIELD]);
        $isNew = empty($albumId);

        if ($isNew) {
            $sessionService = $this->serviceProvider->getSessionService();
            if (!isset($sessionService[self::SESS_ALBUM_DATA])) {
                return RequestResult::buildStatusRequestResult(HttpStatusCodes::badRequest);
            }

            $sessionAlbumData = $sessionService[self::SESS_ALBUM_DATA];
            if (!isset($sessionAlbumData[self::INSTANCES_FIELD][$platform->value][self::PLATFORM_ID_FIELD])) {
                return RequestResult::buildStatusRequestResult(HttpStatusCodes::badRequest);
            }

            $platformId = $sessionAlbumData[self::INSTANCES_FIELD][$platform->value][self::PLATFORM_ID_FIELD];
            try {
                $helper = PlatformHelperFactory::get($platform, $this->serviceProvider);
                $albumDetails = $helper->getAlbumDetails($platformId);
            } catch (Exception $e) {
                trigger_error($e->getMessage());
                return RequestResult::buildStatusRequestResult(HttpStatusCodes::internalServerError);
            }

            $sessionService[self::SESS_ALBUM_DATA] = [
                self::TITLE_FIELD => $albumDetails->title,
                self::ARTISTS_FIELD => $albumDetails->artists
            ] + $sessionAlbumData;

            return RequestResult::buildRedirectRequestResult("/Album/show");
        } else {
            $sql = "SELECT `platform_id` FROM `album_instances` WHERE `album_id` = ? AND `platform` = ?";
            $platformId = $dbConn->getValue($sql, $albumId, $platform->value);
            if ($platformId === false) {
                return RequestResult::buildStatusRequestResult(HttpStatusCodes::badRequest);
            }

            $sql = "SELECT `artist_id`, `artist_order` FROM `album_artists` WHERE `album_id` = ? ORDER BY `artist_order` ASC";
            $orderedArtistList = $dbConn->get($sql, \PDO::FETCH_ASSOC, $albumId);
            if ($orderedArtistList === false) {
                return RequestResult::buildStatusRequestResult(HttpStatusCodes::badRequest);
            }
            $artistIds = array_map(fn(array $item) => $item['artist_id'], $orderedArtistList);

            try {
                $helper = PlatformHelperFactory::get($platform, $this->serviceProvider);
                $albumDetails = $helper->getAlbumDetails($platformId);

                $dbConn->beginTransaction();

                $newArtistIds = [];
                foreach ($albumDetails->artists as $artist) {
                    $newArtistIds[] = Artist::getOrCreateArtistId($dbConn, $artist);
                }

                $potentialArtistsToRemove = [];
                foreach ($artistIds as $artistId) {
                    if (!in_array($artistId, $newArtistIds)) {
                        $potentialArtistsToRemove[] = $artistId;
                    }
                }

                $artistsToRemove = [];
                if (!empty($potentialArtistsToRemove)) {
                    foreach ($potentialArtistsToRemove as $artistId) {
                        $sql = "SELECT COUNT(*) FROM `album_artists` WHERE `album_id` != ? AND `artist_id` = ?";
                        $countOtherAlbums = $dbConn->getValue($sql, $albumId, $artistId);
                        if ($countOtherAlbums === false) {
                            return RequestResult::buildStatusRequestResult(HttpStatusCodes::internalServerError);
                        }

                        if ($countOtherAlbums == 0) {
                            $artistsToRemove[] = $artistId;
                        }
                    }
                }

                $sql = "DELETE FROM `album_artists` WHERE `album_id` = ?";
                if (!$dbConn->exec($sql, $albumId)) {
                    return RequestResult::buildStatusRequestResult(HttpStatusCodes::internalServerError);
                }

                if (!empty($artistsToRemove)) {
                    $inParts = implode(',', array_pad([], count($artistsToRemove), '?'));
                    $sql = "DELETE FROM `artists` WHERE `id` IN ({$inParts})";
                    if (!$dbConn->exec($sql, $artistsToRemove)) {
                        return RequestResult::buildStatusRequestResult(HttpStatusCodes::internalServerError);
                    }
                }

                $inParts = implode(', ', array_pad([], count($newArtistIds), '(?,?,?)'));
                $sql = "INSERT INTO `album_artists` VALUES {$inParts}";
                $values = [];
                $order = 0;
                foreach ($newArtistIds as $artistId) {
                    $values[] = $albumId;
                    $values[] = $artistId;
                    $values[] = ++$order;
                }
                if (!$dbConn->exec($sql, $values)) {
                    return RequestResult::buildStatusRequestResult(HttpStatusCodes::internalServerError);
                }

                $sql = "UPDATE `albums` SET `title` = ? WHERE `id` = ?";
                if (!$dbConn->exec($sql, $albumDetails->title, $albumId)) {
                    return RequestResult::buildStatusRequestResult(HttpStatusCodes::internalServerError);
                }

                $dbConn->commit();
            } catch (Exception $e) {
                $dbConn->rollBack();
                trigger_error($e->getMessage());
                return RequestResult::buildStatusRequestResult(HttpStatusCodes::internalServerError);
            }

            return RequestResult::buildRedirectRequestResult("/Album/show/{$albumId}");
        }
    }

    #[Route, RequiredRequestMethod(RequestMethod::GET)]
    public function searchPlatform(): RequestResult
    {
        if (!empty($_REQUEST[self::ALLOW_BULK_SELECTION])) {
            $scripts = $this->serviceProvider->getScriptService();
            $scripts->add("js/platform-bulk-selection.js", defer: true);
        }

        $previousSearches = json_decode($_COOKIE[self::PREVIOUS_SEARCHES] ?? '[]', true) ?? [];
        $nextPageStartAt = null;

        $searchResults = null;
        $hasQuery = !empty(trim($_GET[self::QUERY_FIELD] ?? ''));
        $validator = self::createSearchPageValidator(null, 0);
        if ($validator->validate($_GET, silent: !$hasQuery)) {
            if ($hasQuery) {
                $searchQuery = $validator[self::QUERY_FIELD];

                if (count($previousSearches) >= 10) {
                    $previousSearches = array_slice($previousSearches, 1);
                }
                $previousSearches = array_filter($previousSearches, fn($item) => strcasecmp($item, $searchQuery) != 0);
                $previousSearches[] = $searchQuery;
                setcookie(self::PREVIOUS_SEARCHES, json_encode($previousSearches), time() + 86400 * 30, '/Album/searchPlatform');

                try {
                    $platform = Platform::from($validator[self::PLATFORM_FIELD] ?? Platform::deezer->value);
                    $platformHelper = PlatformHelperFactory::get($platform, $this->serviceProvider);

                    $searchStartAt = $platformHelper->supportsPagination() ? intval($validator[self::START_AT_FIELD]) : null;
                    $searchResults = $platformHelper->search($searchQuery, $searchStartAt);

                    if (!empty($searchResults)) {
                        $dbService = $this->serviceProvider->getDatabaseService();
                        $dbConn = $dbService->open();

                        $queryMarks = implode(',', array_pad([], count($searchResults), '?'));
                        $values = array_merge([$platformHelper->getPlatform()->value], array_map(fn($result) => $result->platform_id, $searchResults));

                        $sql = "SELECT `platform_id` FROM `album_instances` WHERE `platform` = ? AND `platform_id` IN ({$queryMarks})";
                        $existingPlatformId = $dbConn->getColumn($sql, $values);
                        if ($existingPlatformId === false) {
                            throw new ErrorException('An error has occured while querying the database');
                        }

                        foreach ($searchResults as $result) {
                            $result->existsInDatabase = in_array($result->platform_id, $existingPlatformId);
                            if (!$result->existsInDatabase) {
                                $sql = "SELECT `id` FROM `albums` WHERE `title` = ? LIMIT 1";
                                if (($duplicateAlbumResult = $dbConn->get($sql, \PDO::FETCH_ASSOC, $result->title)) === false) {
                                    throw new ErrorException('An error has occured while querying the database');
                                }
                                if (!empty($duplicateAlbumResult)) {
                                    $result->potentialDuplicate = $duplicateAlbumResult[0]['id'];
                                }
                            }
                        }

                        if ($platformHelper->supportsPagination()) {
                            $nextPageStartAt = $platformHelper->nextPageStart();
                        }
                    }
                } catch (Exception $e) {
                    trigger_error($e->getMessage());
                    return RequestResult::buildStatusRequestResult(HttpStatusCodes::internalServerError);
                }
            }
        }

        array_walk($previousSearches, function (&$search, $key) use ($validator) {
            $search = [
                'query' => $search,
                'validator' => self::createPreviousSearchValidator($validator, $search)
            ];
        });
        $previousSearches = array_reverse($previousSearches);

        $requestData = [
            'validator' => $validator,
            'search_result_validator' => self::createSearchResultValidator($validator[self::PLATFORM_FIELD]),
            'search_results' => $searchResults,
            'title_prefix' => $_REQUEST[self::TITLE_PREFIX_FIELD] ?? null,
            'callback' => $_REQUEST[self::CALLBACK_FIELD] ?? null,
            'previous_searches' => $previousSearches,
            self::ALLOW_BULK_SELECTION => false
        ];
        if (!empty($_REQUEST[self::ALLOW_BULK_SELECTION])) {
            $requestData[self::ALLOW_BULK_SELECTION] = true;
            $requestData['bulk_selection_validator'] = self::createBulkSelectionValidator();
        }
        if ($nextPageStartAt !== null) {
            $requestData['next_page_validator'] = self::createSearchPageValidator($validator, $nextPageStartAt);
        }
        if (!empty($_REQUEST[self::BACK_URL_FIELD])) {
            $requestData[self::BACK_URL_FIELD] = $_REQUEST[self::BACK_URL_FIELD];
        }

        return new RequestResult(data: $requestData);
    }

    #[Route, RequiredRequestMethod(RequestMethod::POST)]
    public function initBulkAddition(array &$firstAdditionData): RequestResult
    {
        $validator = new DataValidator();
        $validator->createField(self::BULK_SELECTION_FIELD, FieldType::TEXT, required: true)
            ->addFilter(new IsJson());
        if (!$validator->validate($_POST)) {
            return RequestResult::buildStatusRequestResult(HttpStatusCodes::badRequest);
        }

        $bulkSelectionData = json_decode($validator[self::BULK_SELECTION_FIELD]);

        $sortableBulkSelectionData = array_map(function ($item) {
            parse_str($item, $output);
            return $output;
        }, $bulkSelectionData);
        usort($sortableBulkSelectionData, fn($itemA, $itemB) => strcmp($itemA['title'], $itemB['title']));
        $bulkSelectionData = array_map(fn($item) => http_build_query($item), $sortableBulkSelectionData);

        $sessionService = $this->serviceProvider->getSessionService();
        $sessionService->setInSession([
            self::SESS_BULK_SELECTION => [
                self::BULK_SELECTION_DATA => $bulkSelectionData,
                self::BULK_PINS => []
            ]
        ]);

        $redirectUrl = sprintf("/Album/add?%s=1", self::CONTINUE_WITH_BULK_SELECTION);
        return RequestResult::buildRedirectRequestResult($redirectUrl);
    }

    #[Route, RequiredRequestMethod(RequestMethod::GET), PreRouteCallback('GlobalCallbacks::googleChartsPreRouteCallback')]
    public function show(array $params): RequestResult
    {
        $sessionService = $this->serviceProvider->getSessionService();
        $configService = $this->serviceProvider->getConfigService();

        $scripts = $this->serviceProvider->getScriptService();
        $scripts->add('js/album-manual-edit.js');

        $isSavedAlbum = !empty($params);

        $albumId = null;
        $albumDetails = null;
        if ($isSavedAlbum) {
            $albumId = intval($params[0]);

            $dbService = $this->serviceProvider->getDatabaseService();
            $dbConn = $dbService->open();

            try {
                $albumDetails = self::getSavedAlbumDetails($dbConn, $configService, $albumId);
            } catch (Exception) {
            }
        }

        if (isset($sessionService[self::SESS_ALBUM_DATA])) {
            $sessData = $sessionService[self::SESS_ALBUM_DATA];
            if ($sessData[self::FUNCTION] == 'add' && !$isSavedAlbum) {
                $albumDetails = $sessionService[self::SESS_ALBUM_DATA];
            } else if ($sessData[self::FUNCTION] == 'edit' && $sessData[self::ALBUM_ID] == $albumId) {
                $albumDetails[self::INSTANCES_FIELD] = array_merge($albumDetails[self::INSTANCES_FIELD], $sessData[self::INSTANCES_FIELD]);
                $albumDetails[self::NEW_DATA] = true;
            }
        }
        $albumDetails[self::NEW_DATA] ??= false;

        if (empty($albumDetails)) {
            return RequestResult::buildStatusRequestResult();
        }

        array_walk($albumDetails[self::INSTANCES_FIELD], function (&$instance, $platform) {
            if (!empty($instance[self::PLATFORM_ID_FIELD])) {
                $platformEnum = Platform::from($platform);
                $helper = PlatformHelperFactory::get($platformEnum, $this->serviceProvider);
                $instance['url'] = $helper->getLookUpURL($instance[self::PLATFORM_ID_FIELD]);
            }
        });

        $requestResultData = [
            'is_new' => !$isSavedAlbum,
            'album_details' => $albumDetails,
            'sanitized_title' => PlatformAlbum::cleanupAlbumTitle($albumDetails['title']),
            'platforms' => Platform::PLATFORMS,
            'search_query_params' => $isSavedAlbum ? self::createEditSearchQueryParams($albumId) : self::SEARCH_QUERY_PARAMS_ADD,
            'commit_url' => $isSavedAlbum ? "/Album/commit/{$albumId}" : "/Album/commit",
            'platform_pins' => array_keys($sessionService[self::SESS_BULK_SELECTION][self::BULK_PINS] ?? [])
        ];

        if ($isSavedAlbum) {
            $analyticsConfig = $configService->getValue('analytics');
            if (!empty($analyticsConfig['enabled'])) {
                $this->serviceProvider->getScriptService()->add('/js/timeFrameSelector.js', defer: true);

                $validator = TimeFrame::buildAnalyticsTimeFrameSelectorValidator();
                $validator->validate($_GET, silent: true);

                $timeFrame = TimeFrame::tryFrom(intval($validator->getFieldValue(TimeFrame::TIMEFRAME_FIELD, true))) ?? TimeFrame::lastDays7;

                $url = "{$analyticsConfig['endpoint']}/DataExport.queryPage?";
                $queryParams = [
                    'days' => $timeFrame->value,
                    'domain' => $analyticsConfig['domain'],
                    'path' => "/albums/{$albumDetails['slug']}/"
                ];
                $url .= http_build_query($queryParams);

                $requestResultData['analytics'] = [
                    'access_key' => $analyticsConfig['access_key'],
                    'graphDataURL' => $url,
                    'validator' => $validator,
                    'hAxisTitle' => $timeFrame === TimeFrame::realtime ? 'Time' : 'Date'
                ];
            }
        }

        return new RequestResult(data: $requestResultData);
    }

    #[Route, RequiredRequestMethod(RequestMethod::POST)]
    public function commit(array $params): RequestResult
    {
        $sessionService = $this->serviceProvider->getSessionService();
        if (!isset($sessionService[self::SESS_ALBUM_DATA])) {
            return RequestResult::buildStatusRequestResult();
        }

        $dbService = $this->serviceProvider->getDatabaseService();
        $dbConn = $dbService->open();

        $dbConn->beginTransaction();

        try {
            $sessionAlbumData = $sessionService[self::SESS_ALBUM_DATA];

            if ($sessionAlbumData[self::FUNCTION] == 'add') {
                $hasAtLeastOnePlatformId = false;
                foreach ($sessionAlbumData[self::INSTANCES_FIELD] as $platform => $instanceData) {
                    if (!empty($instanceData) && $instanceData[self::DATA_STATUS] != AlbumDataStatus::unknown) {
                        $hasAtLeastOnePlatformId = true;
                        break;
                    }
                }
                if (!$hasAtLeastOnePlatformId) {
                    throw new Exception('At least one platform ID must be filled in');
                }

                $artistsIds = [];
                foreach ($sessionAlbumData[self::ARTISTS_FIELD] as $artist) {
                    $artistsIds[] = Artist::getOrCreateArtistId($dbConn, $artist);
                }

                $slug = null;
                while ($slug === null) {
                    $candidateSlug = StringTools::generateRandomString(8, StringTools::CHARSET_ALPHANUMERIC_LC);
                    $sql = 'SELECT COUNT(`id`) FROM `albums` WHERE `slug` = ?';
                    $count = $dbConn->getValue($sql, $candidateSlug);
                    if ($count === false || $count === null) {
                        throw new Exception('A database error has occured');
                    }

                    if ($count == 0) {
                        $slug = $candidateSlug;
                    }
                }

                $featureFlags = ['bandcamp', 'steam', 'multi_artists'];

                $sql = 'INSERT INTO `albums` (`slug`, `title`, `feature_flags`) VALUE (?, ?, ?)';
                if (!$dbConn->exec($sql, $slug, $sessionAlbumData[self::TITLE_FIELD], implode(',', $featureFlags))) {
                    throw new Exception('A database error has occured');
                }
                $albumId = $dbConn->lastInsertId();

                $currentOrder = 1;
                foreach ($artistsIds as $artistId) {
                    $sql = "INSERT INTO `album_artists` VALUE (?, ?, ?)";
                    if ((!$dbConn->exec($sql, $albumId, $artistId, $currentOrder))) {
                        throw new Exception('A database error has occured');
                    }
                    $currentOrder++;
                }

                foreach ($sessionAlbumData[self::INSTANCES_FIELD] as $platform => $instanceData) {
                    if (!empty($instanceData) && $instanceData[self::DATA_STATUS] != AlbumDataStatus::unknown) {
                        $sql = "INSERT INTO `album_instances` (`album_id`, `platform`, `platform_id`, `availability`, `last_availability_check`) 
                                    VALUE (?, ?, ?, 'available', CURRENT_TIMESTAMP())";
                        if (!$dbConn->exec($sql, $albumId, $platform, $instanceData[self::PLATFORM_ID_FIELD])) {
                            throw new Exception('A database error has occured');
                        }
                    }
                }

                CoverProcessor::storeAlbumCovers($this->serviceProvider, $slug, $sessionAlbumData[self::COVER_URL_FIELD], false);

                if (!empty($sessionService[self::SESS_BULK_SELECTION][self::BULK_SELECTION_DATA]) && is_array($sessionService[self::SESS_BULK_SELECTION][self::BULK_SELECTION_DATA])) {
                    $bulkData = $sessionService[self::SESS_BULK_SELECTION];
                    if (count($bulkData[self::BULK_SELECTION_DATA]) > 1) {
                        $bulkData[self::BULK_SELECTION_DATA] = array_slice($bulkData[self::BULK_SELECTION_DATA], 1);
                        $sessionService[self::SESS_BULK_SELECTION] = $bulkData;
                    } else {
                        $sessionService->unsetInSession(self::SESS_BULK_SELECTION);
                    }
                }

                trigger_notif("The album has been successfully added with the slug '{$slug}'");
            } else if ($sessionAlbumData[self::FUNCTION] == 'edit') {
                $validator = self::createQueryValidator($dbConn);
                if (!$validator->validate($params, silent: true)) {
                    throw new Exception("Missing or invalid album Id");
                }

                $albumId = $validator['0'];
                if ($sessionAlbumData[self::ALBUM_ID] != $albumId) {
                    throw new Exception("Inconsistent album Id");
                }

                foreach ($sessionAlbumData[self::INSTANCES_FIELD] as $platform => $instanceData) {
                    if (!empty($instanceData) && $instanceData[self::DATA_STATUS] != AlbumDataStatus::unknown) {
                        switch ($instanceData[self::DATA_STATUS]) {
                            case AlbumDataStatus::new:
                                $sql = "INSERT INTO `album_instances` (`album_id`, `platform`, `platform_id`, `availability`, `last_availability_check`)
                                            VALUE (?, ?, ?, 'available', CURRENT_TIMESTAMP()) 
                                            ON DUPLICATE KEY UPDATE `platform_id` = ?, `availability` = 'available', `last_availability_check` = CURRENT_TIMESTAMP()";
                                if (!$dbConn->exec($sql, $albumId, $platform, $instanceData[self::PLATFORM_ID_FIELD], $instanceData[self::PLATFORM_ID_FIELD])) {
                                    throw new Exception('A database error has occured');
                                }
                                break;

                            case AlbumDataStatus::removed:
                                $sql = 'DELETE FROM `album_instances` WHERE `album_id` = ? AND `platform` = ?';
                                if (!$dbConn->exec($sql, $albumId, $platform)) {
                                    throw new Exception('A database error has occured');
                                }
                                break;
                        }
                    }
                }

                trigger_notif("The album has been successfully edited");
            }

            $dbConn->commit();
            $sessionService->unsetInSession(self::SESS_ALBUM_DATA);
            return RequestResult::buildRedirectRequestResult("/Album/show/{$albumId}");
        } catch (Exception $e) {
            $dbConn->rollBack();
            trigger_error($e->getMessage());
            return RequestResult::buildRedirectRequestResult("/Album/show");
        }
    }

    #[Route, RequiredRequestMethod(RequestMethod::GET)]
    public function pin(): RequestResult
    {
        $sessionService = $this->serviceProvider->getSessionService();
        if (!isset($sessionService[self::SESS_BULK_SELECTION])) {
            return RequestResult::buildStatusRequestResult(HttpStatusCodes::badRequest);
        }

        $queryValidator = self::createBulkPinValidator(true);
        if (!$queryValidator->validate($_GET)) {
            return RequestResult::buildStatusRequestResult(HttpStatusCodes::badRequest);
        }

        $bulkSessionData = $sessionService[self::SESS_BULK_SELECTION];
        $bulkSessionData[self::BULK_PINS] = [
            $queryValidator[self::PLATFORM_FIELD] => $queryValidator[self::PLATFORM_ID_FIELD]
        ] + $bulkSessionData[self::BULK_PINS];
        $sessionService[self::SESS_BULK_SELECTION] = $bulkSessionData;
        return RequestResult::buildRedirectRequestResult();
    }

    #[Route, RequiredRequestMethod(RequestMethod::GET)]
    public function unpin(): RequestResult
    {
        $sessionService = $this->serviceProvider->getSessionService();
        if (!isset($sessionService[self::SESS_BULK_SELECTION])) {
            return RequestResult::buildStatusRequestResult(HttpStatusCodes::badRequest);
        }

        $queryValidator = self::createBulkPinValidator(false);
        if (!$queryValidator->validate($_GET)) {
            return RequestResult::buildStatusRequestResult(HttpStatusCodes::badRequest);
        }

        $bulkSessionData = $sessionService[self::SESS_BULK_SELECTION];
        unset($bulkSessionData[self::BULK_PINS][$queryValidator[self::PLATFORM_FIELD]]);
        $sessionService[self::SESS_BULK_SELECTION] = $bulkSessionData;
        return RequestResult::buildRedirectRequestResult();
    }

    #[Route, RequiredRequestMethod(RequestMethod::GET)]
    public function remove(array $params): RequestResult
    {
        $dbService = $this->serviceProvider->getDatabaseService();
        $dbConn = $dbService->open();

        $queryValidator = self::createQueryValidator($dbConn);
        if (!$queryValidator->validate($params)) {
            return RequestResult::buildStatusRequestResult(HttpStatusCodes::badRequest);
        }

        $sql = "UPDATE `albums` SET `status` = 'removed' WHERE `id` = ?";
        if (!$dbConn->exec($sql, $queryValidator['0'])) {
            return RequestResult::buildStatusRequestResult(HttpStatusCodes::internalServerError);
        }

        return RequestResult::buildRedirectRequestResult();
    }

    #[Route, RequiredRequestMethod(RequestMethod::GET)]
    public function updateCover(array $params): RequestResult
    {
        $dbService = $this->serviceProvider->getDatabaseService();
        $dbConn = $dbService->open();

        $queryValidator = self::createQueryValidator($dbConn);
        if (!$queryValidator->validate($params)) {
            return RequestResult::buildStatusRequestResult(HttpStatusCodes::badRequest);
        }

        $albumId = $queryValidator['0'];
        $sql = "SELECT `slug` FROM `albums` WHERE `id` = ?";
        $slug = $dbConn->getValue($sql, $albumId);
        if ($slug === false) {
            return RequestResult::buildStatusRequestResult(HttpStatusCodes::internalServerError);
        }

        $sql = "SELECT `platform`, `platform_id` FROM `album_instances` WHERE `album_id` = ?";
        $instances = $dbConn->getPairs($sql, $albumId);
        if ($instances === false) {
            return RequestResult::buildStatusRequestResult(HttpStatusCodes::internalServerError);
        }

        $preferedPlatformOrder = [Platform::deezer, Platform::appleMusic, Platform::spotify, Platform::tidal];
        if (!empty($instances)) {
            foreach ($preferedPlatformOrder as $platform) {
                $platformId = $instances[$platform->value] ?? false;
                if ($platformId === false) {
                    continue;
                }

                try {
                    $helper = PlatformHelperFactory::get($platform, $this->serviceProvider);
                    $albumDetails = $helper->getAlbumDetails($platformId);
                    CoverProcessor::storeAlbumCovers($this->serviceProvider, $slug, $albumDetails->cover_url, true);
                    break;
                } catch (Exception $e) {
                    return RequestResult::buildStatusRequestResult(HttpStatusCodes::internalServerError);
                }
            }
        }

        return RequestResult::buildRedirectRequestResult();
    }
}
