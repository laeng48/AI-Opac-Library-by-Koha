<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Env;
use App\Repositories\KohaSyncRepository;
use DOMDocument;
use DOMElement;
use DOMNodeList;
use DOMXPath;
use RuntimeException;

class KohaSyncService
{
    private readonly string $adapter;
    private readonly string $baseUrl;
    private readonly string $apiKey;
    private readonly string $clientId;
    private readonly string $clientSecret;
    private readonly string $username;
    private readonly string $password;
    private readonly bool $verifySsl;
    private readonly int $timeoutSeconds;

    /** @var (callable(string, string, array<int, string>, ?string): array{ok: bool, status_code: int, body: string, headers?: array<string, string>, error: ?string})|null */
    private $httpFetcher;

    /**
     * @param array<string, mixed> $config
     * @param (callable(string, string, array<int, string>, ?string): array{ok: bool, status_code: int, body: string, headers?: array<string, string>, error: ?string})|null $httpFetcher
     */
    public function __construct(
        private readonly KohaSyncRepository $repository,
        private readonly ?AiClientService $aiClientService = null,
        array $config = [],
        ?callable $httpFetcher = null
    ) {
        $this->adapter = strtolower((string) ($config['adapter'] ?? Env::getString('ILS_ADAPTER', 'koha')));
        $this->baseUrl = rtrim((string) ($config['base_url'] ?? Env::getString('ILS_BASE_URL', '')), '/');
        $this->apiKey = (string) ($config['api_key'] ?? Env::getString('ILS_API_KEY', ''));
        $this->clientId = (string) ($config['client_id'] ?? Env::getString('ILS_CLIENT_ID', ''));
        $this->clientSecret = (string) ($config['client_secret'] ?? Env::getString('ILS_CLIENT_SECRET', ''));
        $this->username = (string) ($config['username'] ?? Env::getString('ILS_USERNAME', ''));
        $this->password = (string) ($config['password'] ?? Env::getString('ILS_PASSWORD', ''));
        $this->verifySsl = isset($config['verify_ssl']) ? (bool) $config['verify_ssl'] : Env::getBool('ILS_VERIFY_SSL', true);
        $this->timeoutSeconds = max(5, isset($config['timeout_seconds']) ? (int) $config['timeout_seconds'] : Env::getInt('ILS_TIMEOUT_SECONDS', 30));
        $this->httpFetcher = $httpFetcher;
    }

    /**
     * Whether Koha REST API base URL is configured in environment.
     */
    public function isKohaConfigured(): bool
    {
        return $this->adapter === 'koha' && $this->baseUrl !== '';
    }

    /**
     * Validate an OAI-PMH endpoint URL against SSRF and non-HTTP schemes.
     *
     * @return array{valid: bool, error: ?string}
     */
    public function validateOaiPmhUrl(string $url): array
    {
        $trimmed = trim($url);
        if ($trimmed === '') {
            return ['valid' => false, 'error' => 'OAI-PMH URL is required.'];
        }
        if (strlen($trimmed) > 2048) {
            return ['valid' => false, 'error' => 'OAI-PMH URL is too long (max 2048 characters).'];
        }
        if (filter_var($trimmed, FILTER_VALIDATE_URL) === false) {
            return ['valid' => false, 'error' => 'Invalid OAI-PMH URL format.'];
        }

        $parsed = parse_url($trimmed);
        if (!is_array($parsed)) {
            return ['valid' => false, 'error' => 'Unable to parse OAI-PMH URL.'];
        }

        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return ['valid' => false, 'error' => 'OAI-PMH URL must use http:// or https:// scheme.'];
        }

        $host = strtolower(trim((string) ($parsed['host'] ?? ''), '[]'));
        if ($host === '') {
            return ['valid' => false, 'error' => 'OAI-PMH URL must include a valid host.'];
        }

        // Block known cloud metadata hostnames
        $blockedHosts = [
            'metadata.google.internal',
            'metadata.goog',
            'metadata',
            'instance-data',
            '169.254.169.254',
            '169.254.170.2',
            '100.100.100.200',
            'fd00:ec2::254',
            '0.0.0.0',
            '::',
        ];
        if (in_array($host, $blockedHosts, true)) {
            return ['valid' => false, 'error' => 'OAI-PMH URL host is blocked for security (cloud metadata / reserved address).'];
        }

        // Block obfuscated integer/hex/octal IPv4 literals (e.g. 2852039166, 0xa9fea9fe, 0251.0376.0251.0376)
        if (preg_match('/^(0x[0-9a-f]+|\d+)$/i', $host) === 1) {
            return ['valid' => false, 'error' => 'Numeric/hex IP host notation is not allowed.'];
        }

        // Check literal IPv4 / IPv6 addresses for link-local / cloud metadata / unspecified ranges
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if ($this->isBlockedIpAddress($host)) {
                return ['valid' => false, 'error' => 'OAI-PMH URL points to a blocked link-local, metadata, or reserved IP address.'];
            }
        }

        return ['valid' => true, 'error' => null];
    }

    /**
     * Execute an incremental Koha sync run (Koha REST API or OAI-PMH).
     *
     * @param array{
     *     mode?: ?string,
     *     trigger_type?: string,
     *     triggered_by?: ?int,
     *     since?: ?string,
     *     dry_run?: bool,
     *     max_pages?: int,
     *     per_page?: int,
     *     max_records?: int,
     *     oai_pmh_url?: ?string
     * } $options
     * @return array{ok: bool, run: array<string, mixed>, error: ?string}
     */
    public function runSync(array $options = []): array
    {
        $settings = $this->repository->getSettings();
        $mode = strtolower(trim((string) ($options['mode'] ?? $settings['sync_mode'] ?? 'koha_rest')));
        if (!in_array($mode, ['koha_rest', 'oai_pmh'], true)) {
            $mode = 'koha_rest';
        }

        $triggerType = strtolower(trim((string) ($options['trigger_type'] ?? 'manual')));
        if (!in_array($triggerType, ['manual', 'scheduled'], true)) {
            $triggerType = 'manual';
        }

        $triggeredBy = isset($options['triggered_by']) && is_numeric($options['triggered_by'])
            ? (int) $options['triggered_by']
            : null;

        $dryRun = !empty($options['dry_run']);
        $autoSuppress = ($settings['auto_suppress_deleted'] ?? '1') === '1';
        $maxPages = max(1, min(1000, (int) ($options['max_pages'] ?? 200)));
        $perPage = max(1, min(200, (int) ($options['per_page'] ?? 100)));
        $maxRecords = max(0, (int) ($options['max_records'] ?? 0));

        $rawSince = isset($options['since']) && is_string($options['since']) ? trim($options['since']) : '';
        if ($rawSince === '' && !empty($settings['last_successful_sync_at'])) {
            $rawSince = trim((string) $settings['last_successful_sync_at']);
        }
        $sinceNormalized = $this->normalizeSinceTimestamp($rawSince);

        $runId = $this->repository->createRun($mode, $triggerType, $triggeredBy, $sinceNormalized);

        $counts = [
            'fetched' => 0,
            'inserted' => 0,
            'updated' => 0,
            'suppressed' => 0,
            'failed' => 0,
        ];
        $summary = [
            'mode' => $mode,
            'dry_run' => $dryRun,
            'auto_suppress_deleted' => $autoSuppress,
            'since' => $sinceNormalized,
            'pages_processed' => 0,
            'ai_reindex_triggered' => false,
            'sample_errors' => [],
        ];

        try {
            if ($mode === 'oai_pmh') {
                $overrideOaiUrl = isset($options['oai_pmh_url']) && is_string($options['oai_pmh_url'])
                    ? trim($options['oai_pmh_url'])
                    : '';
                $oaiUrl = $overrideOaiUrl !== '' ? $overrideOaiUrl : trim((string) ($settings['oai_pmh_url'] ?? ''));
                $urlCheck = $this->validateOaiPmhUrl($oaiUrl);
                if (!$urlCheck['valid']) {
                    throw new RuntimeException($urlCheck['error'] ?? 'Invalid OAI-PMH endpoint URL.');
                }
                $prefix = trim((string) ($settings['oai_metadata_prefix'] ?? 'marcxml'));
                if ($prefix === '' || preg_match('/^[a-zA-Z0-9_-]{1,50}$/', $prefix) !== 1) {
                    $prefix = 'marcxml';
                }

                $this->syncViaOaiPmh($oaiUrl, $prefix, $sinceNormalized, $autoSuppress, $dryRun, $maxPages, $maxRecords, $counts, $summary);
            } else {
                if (!$this->isKohaConfigured() && $this->httpFetcher === null) {
                    throw new RuntimeException('Koha REST API (ILS_BASE_URL) is not configured.');
                }
                $this->syncViaKohaRest($sinceNormalized, $autoSuppress, $dryRun, $maxPages, $perPage, $maxRecords, $counts, $summary);
            }

            if (!$dryRun) {
                $this->repository->saveSettings([
                    'last_successful_sync_at' => date('Y-m-d H:i:s'),
                ]);

                if (($counts['inserted'] + $counts['updated'] + $counts['suppressed']) > 0) {
                    $summary['ai_reindex_triggered'] = $this->triggerBestEffortAiReindex($counts);
                }
            }

            $this->repository->finishRun($runId, 'completed', $counts, null, $summary);
            $run = $this->repository->getRunById($runId) ?? [
                'id' => $runId,
                'status' => 'completed',
                'sync_mode' => $mode,
                'fetched_count' => $counts['fetched'],
                'inserted_count' => $counts['inserted'],
                'updated_count' => $counts['updated'],
                'suppressed_count' => $counts['suppressed'],
                'failed_count' => $counts['failed'],
                'summary' => $summary,
            ];

            return [
                'ok' => true,
                'run' => $run,
                'error' => null,
            ];
        } catch (\Throwable $e) {
            $errMsg = $e->getMessage();
            $this->repository->finishRun($runId, 'failed', $counts, $errMsg, $summary);
            $run = $this->repository->getRunById($runId) ?? [
                'id' => $runId,
                'status' => 'failed',
                'sync_mode' => $mode,
                'error_message' => $errMsg,
                'fetched_count' => $counts['fetched'],
                'inserted_count' => $counts['inserted'],
                'updated_count' => $counts['updated'],
                'suppressed_count' => $counts['suppressed'],
                'failed_count' => $counts['failed'],
                'summary' => $summary,
            ];

            return [
                'ok' => false,
                'run' => $run,
                'error' => $errMsg,
            ];
        }
    }

    /**
     * Parse a Koha REST API biblio record (standard JSON or MARC-in-JSON) into normalized biblio fields.
     *
     * @param array<string, mixed> $raw
     * @return array{suppressed: bool, ils_biblio_id: string, record: array<string, mixed>}
     */
    public function parseKohaRestBiblio(array $raw): array
    {
        $isMarcInJson = isset($raw['fields']) && is_array($raw['fields']);
        $parsedMarc = $isMarcInJson ? $this->parseMarcInJsonFields($raw['fields']) : [];

        $ilsId = trim((string) (
            $raw['biblio_id']
            ?? $raw['biblionumber']
            ?? $parsedMarc['ils_biblio_id']
            ?? ''
        ));

        $suppressed = !empty($raw['opac_suppressed'])
            || !empty($raw['suppressed'])
            || !empty($raw['deleted'])
            || (isset($raw['status']) && strtolower((string) $raw['status']) === 'deleted')
            || !empty($parsedMarc['opac_suppressed']);

        $controlNumber = trim((string) (
            $raw['control_number']
            ?? $parsedMarc['control_number']
            ?? ($ilsId !== '' ? 'KOHA-' . $ilsId : '')
        ));

        $title = trim((string) ($raw['title'] ?? $parsedMarc['title'] ?? ''));
        $subtitle = $this->firstNonEmpty([$raw['subtitle'] ?? null, $parsedMarc['subtitle'] ?? null]);
        $author = $this->firstNonEmpty([$raw['author'] ?? null, $parsedMarc['author'] ?? null]);
        $isbn = $this->cleanIsbn($this->firstNonEmpty([$raw['isbn'] ?? null, $parsedMarc['isbn'] ?? null]));
        $publisher = $this->firstNonEmpty([$raw['publisher'] ?? null, $parsedMarc['publisher'] ?? null]);
        $pubYear = $this->extractYear(
            $raw['publication_year']
            ?? $raw['copyright_date']
            ?? $raw['pub_year']
            ?? $parsedMarc['pub_year']
            ?? null
        );
        $edition = $this->firstNonEmpty([$raw['edition_statement'] ?? null, $raw['edition'] ?? null, $parsedMarc['edition'] ?? null]);
        $callNumber = $this->firstNonEmpty([$raw['call_number'] ?? null, $raw['callnumber'] ?? null, $parsedMarc['call_number'] ?? null]);
        $abstract = $this->firstNonEmpty([$raw['abstract'] ?? null, $raw['notes'] ?? null, $parsedMarc['abstract'] ?? null]);
        $language = $this->firstNonEmpty([$raw['language'] ?? null, $parsedMarc['language'] ?? null]);
        $itemType = $this->firstNonEmpty([$raw['item_type'] ?? null, $raw['itemtype'] ?? null, $parsedMarc['item_type'] ?? null]) ?? 'BOOK';
        $branchCode = $this->firstNonEmpty([$raw['branch_code'] ?? null, $parsedMarc['branch_code'] ?? null]);
        $shelvingLocation = $this->firstNonEmpty([$raw['shelving_location'] ?? null, $parsedMarc['shelving_location'] ?? null]);
        $coverUrl = $this->firstNonEmpty([$raw['cover_url'] ?? null, $parsedMarc['cover_url'] ?? null]);

        $subjects = is_array($raw['subjects'] ?? null)
            ? $raw['subjects']
            : ($parsedMarc['subjects'] ?? []);
        $additionalAuthors = is_array($raw['additional_authors'] ?? null)
            ? $raw['additional_authors']
            : ($parsedMarc['additional_authors'] ?? []);

        return [
            'suppressed' => $suppressed,
            'ils_biblio_id' => $ilsId !== '' ? $ilsId : $controlNumber,
            'record' => [
                'control_number' => $controlNumber,
                'ils_biblio_id' => $ilsId !== '' ? $ilsId : null,
                'isbn' => $isbn,
                'title' => $title,
                'subtitle' => $subtitle,
                'author' => $author,
                'additional_authors' => $additionalAuthors,
                'publisher' => $publisher,
                'pub_year' => $pubYear,
                'edition' => $edition,
                'call_number' => $callNumber,
                'subjects' => $subjects,
                'abstract' => $abstract,
                'language' => $language,
                'item_type' => $itemType,
                'branch_code' => $branchCode,
                'shelving_location' => $shelvingLocation,
                'cover_url' => $coverUrl,
                'raw_marc_json' => $raw,
            ],
        ];
    }

    /**
     * Safely parse an OAI-PMH ListRecords XML response (strict XXE protection).
     *
     * @return array{
     *     records: list<array{deleted: bool, identifier: string, ils_biblio_id: string, record: ?array<string, mixed>}>,
     *     resumption_token: ?string,
     *     no_records_match: bool
     * }
     */
    public function parseOaiPmhResponse(string $xml): array
    {
        $trimmed = trim($xml);
        if ($trimmed === '') {
            throw new RuntimeException('Empty OAI-PMH XML response.');
        }

        // Strict XXE defense: reject DOCTYPE and ENTITY declarations before XML parsing
        if (preg_match('/<!\s*(DOCTYPE|ENTITY)\b/i', $trimmed) === 1) {
            throw new RuntimeException('Unsafe OAI-PMH XML rejected: DOCTYPE/ENTITY declarations are forbidden.');
        }

        $prevUseInternalErrors = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            $dom = new DOMDocument('1.0', 'UTF-8');
            $dom->resolveExternals = false;
            $dom->substituteEntities = false;
            $loaded = $dom->loadXML($trimmed, LIBXML_NONET | LIBXML_NOCDATA | LIBXML_NOBLANKS);
            if (!$loaded) {
                $errors = libxml_get_errors();
                $firstErr = $errors !== [] ? trim($errors[0]->message) : 'Malformed XML';
                throw new RuntimeException('Invalid OAI-PMH XML: ' . $firstErr);
            }

            $xpath = new DOMXPath($dom);

            // Check OAI-PMH <error> element (namespace-agnostic via local-name())
            $errorNodes = $xpath->evaluate('//*[local-name()="error"]');
            if ($errorNodes instanceof DOMNodeList && $errorNodes->length > 0) {
                /** @var DOMElement $errEl */
                $errEl = $errorNodes->item(0);
                $code = trim($errEl->getAttribute('code'));
                $msg = trim($errEl->textContent);
                if (strcasecmp($code, 'noRecordsMatch') === 0) {
                    return [
                        'records' => [],
                        'resumption_token' => null,
                        'no_records_match' => true,
                    ];
                }
                throw new RuntimeException(sprintf('OAI-PMH error (%s): %s', $code !== '' ? $code : 'unknown', $msg));
            }

            $records = [];
            $recordNodes = $xpath->evaluate('//*[local-name()="ListRecords"]/*[local-name()="record"]');
            if ($recordNodes instanceof DOMNodeList) {
                foreach ($recordNodes as $recordNode) {
                    if (!$recordNode instanceof DOMElement) {
                        continue;
                    }
                    $headerNodes = $xpath->evaluate('./*[local-name()="header"]', $recordNode);
                    $headerEl = ($headerNodes instanceof DOMNodeList && $headerNodes->length > 0 && $headerNodes->item(0) instanceof DOMElement)
                        ? $headerNodes->item(0)
                        : null;

                    $isDeleted = $headerEl !== null && strtolower(trim($headerEl->getAttribute('status'))) === 'deleted';
                    $identifier = '';
                    if ($headerEl !== null) {
                        $idNodes = $xpath->evaluate('./*[local-name()="identifier"]', $headerEl);
                        if ($idNodes instanceof DOMNodeList && $idNodes->length > 0 && $idNodes->item(0) !== null) {
                            $identifier = trim($idNodes->item(0)->textContent);
                        }
                    }

                    $ilsIdFromIdentifier = $this->extractIlsIdFromOaiIdentifier($identifier);

                    if ($isDeleted) {
                        $records[] = [
                            'deleted' => true,
                            'identifier' => $identifier,
                            'ils_biblio_id' => $ilsIdFromIdentifier,
                            'record' => null,
                        ];
                        continue;
                    }

                    $parsedBiblio = $this->parseOaiMetadataElement($xpath, $recordNode, $ilsIdFromIdentifier, $identifier);
                    $resolvedIlsId = (string) ($parsedBiblio['ils_biblio_id'] ?? $ilsIdFromIdentifier);
                    $records[] = [
                        'deleted' => !empty($parsedBiblio['opac_suppressed']),
                        'identifier' => $identifier,
                        'ils_biblio_id' => $resolvedIlsId,
                        'record' => $parsedBiblio,
                    ];
                }
            }

            $resumptionToken = null;
            $tokenNodes = $xpath->evaluate('//*[local-name()="ListRecords"]/*[local-name()="resumptionToken"]');
            if ($tokenNodes instanceof DOMNodeList && $tokenNodes->length > 0 && $tokenNodes->item(0) !== null) {
                $tok = trim($tokenNodes->item(0)->textContent);
                if ($tok !== '') {
                    $resumptionToken = $tok;
                }
            }

            return [
                'records' => $records,
                'resumption_token' => $resumptionToken,
                'no_records_match' => false,
            ];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prevUseInternalErrors);
        }
    }

    /**
     * @param array<string, int> $counts
     * @param array<string, mixed> $summary
     */
    private function syncViaKohaRest(
        ?string $sinceNormalized,
        bool $autoSuppress,
        bool $dryRun,
        int $maxPages,
        int $perPage,
        int $maxRecords,
        array &$counts,
        array &$summary
    ): void {
        $apiBase = $this->resolveApiBase();
        $bearer = $this->httpFetcher === null ? $this->resolveKohaBearerToken($apiBase) : null;

        for ($page = 1; $page <= $maxPages; $page++) {
            $queryParams = [
                '_page' => $page,
                '_per_page' => $perPage,
            ];
            if ($sinceNormalized !== null) {
                $isoSince = str_replace(' ', 'T', $sinceNormalized);
                $queryParams['q'] = json_encode(['timestamp' => ['>=' => $isoSince]], JSON_UNESCAPED_SLASHES);
            }

            $url = $apiBase . '/biblios?' . http_build_query($queryParams);
            $headers = ['Accept: application/json'];
            if ($bearer !== null && $bearer !== '') {
                $headers[] = 'Authorization: Bearer ' . $bearer;
            }

            $res = $this->performHttp('GET', $url, $headers);

            // Refresh OAuth2 token once on 401
            if (
                !$res['ok']
                && $res['status_code'] === 401
                && $this->httpFetcher === null
                && $this->clientId !== ''
                && $this->clientSecret !== ''
            ) {
                $bearer = $this->resolveKohaBearerToken($apiBase, true);
                if ($bearer !== null) {
                    $headers = ['Accept: application/json', 'Authorization: Bearer ' . $bearer];
                    $res = $this->performHttp('GET', $url, $headers);
                }
            }

            // Older Koha versions (e.g. 21.11 / 22.05) do not expose GET /api/v1/biblios list endpoint (404),
            // but DO expose GET /api/v1/items and GET /api/v1/biblios/{biblio_id}. Automatically fall back.
            if (!$res['ok'] && $page === 1 && $res['status_code'] === 404) {
                $this->syncViaKohaRestItemsFallback(
                    $apiBase,
                    $bearer,
                    $sinceNormalized,
                    $autoSuppress,
                    $dryRun,
                    $maxPages,
                    $perPage,
                    $maxRecords,
                    $counts,
                    $summary
                );
                return;
            }

            if (!$res['ok']) {
                throw new RuntimeException('Koha REST API request failed: ' . ($res['error'] ?? ('HTTP ' . $res['status_code'])));
            }

            $decoded = json_decode($res['body'], true);
            if (!is_array($decoded)) {
                throw new RuntimeException('Koha REST API returned invalid JSON payload.');
            }

            // Support either plain array [...] or wrapped { items: [...] }
            $items = array_is_list($decoded)
                ? $decoded
                : (is_array($decoded['items'] ?? null) ? $decoded['items'] : []);

            $summary['pages_processed'] = $page;
            if ($items === []) {
                break;
            }

            foreach ($items as $rawItem) {
                if (!is_array($rawItem)) {
                    $counts['failed']++;
                    continue;
                }
                $counts['fetched']++;

                try {
                    $parsed = $this->parseKohaRestBiblio($rawItem);
                    if ($parsed['suppressed']) {
                        if ($autoSuppress && $parsed['ils_biblio_id'] !== '') {
                            if ($dryRun) {
                                $counts['suppressed']++;
                            } elseif ($this->repository->suppressBiblioByIlsId($parsed['ils_biblio_id'])) {
                                $counts['suppressed']++;
                            }
                        }
                        continue;
                    }

                    if ($dryRun) {
                        $counts['updated']++;
                    } else {
                        $action = $this->repository->upsertSyncedBiblio($parsed['record']);
                        if ($action === 'inserted') {
                            $counts['inserted']++;
                        } else {
                            $counts['updated']++;
                        }
                    }
                } catch (\Throwable $recEx) {
                    $counts['failed']++;
                    if (count($summary['sample_errors']) < 10) {
                        $summary['sample_errors'][] = $recEx->getMessage();
                    }
                }

                if ($maxRecords > 0 && $counts['fetched'] >= $maxRecords) {
                    $summary['truncated_by_limit'] = true;
                    return;
                }
            }

            if (count($items) < $perPage) {
                break;
            }
        }
    }

    /**
     * Fallback for Koha REST API versions that lack GET /api/v1/biblios:
     * discovers updated/recent biblio_ids via GET /api/v1/items, then fetches
     * each unique biblio via GET /api/v1/biblios/{biblio_id} (MARC-in-JSON / JSON).
     *
     * @param array<string, int> $counts
     * @param array<string, mixed> $summary
     */
    private function syncViaKohaRestItemsFallback(
        string $apiBase,
        ?string $bearer,
        ?string $sinceNormalized,
        bool $autoSuppress,
        bool $dryRun,
        int $maxPages,
        int $perPage,
        int $maxRecords,
        array &$counts,
        array &$summary
    ): void {
        $summary['rest_strategy'] = 'items_then_biblio';
        $seenBiblioIds = [];

        for ($page = 1; $page <= $maxPages; $page++) {
            $queryParams = [
                '_page' => $page,
                '_per_page' => $perPage,
                '_order_by' => '-item_id',
            ];
            if ($sinceNormalized !== null) {
                $isoSince = str_replace(' ', 'T', $sinceNormalized);
                $queryParams['q'] = json_encode(['timestamp' => ['>=' => $isoSince]], JSON_UNESCAPED_SLASHES);
            }

            $itemsUrl = $apiBase . '/items?' . http_build_query($queryParams);
            $headers = ['Accept: application/json'];
            if ($bearer !== null && $bearer !== '') {
                $headers[] = 'Authorization: Bearer ' . $bearer;
            }

            $itemsRes = $this->performHttp('GET', $itemsUrl, $headers);
            if (!$itemsRes['ok']) {
                throw new RuntimeException('Koha REST API /items request failed: ' . ($itemsRes['error'] ?? ('HTTP ' . $itemsRes['status_code'])));
            }

            $decodedItems = json_decode($itemsRes['body'], true);
            if (!is_array($decodedItems)) {
                throw new RuntimeException('Koha REST API /items returned invalid JSON payload.');
            }

            $items = array_is_list($decodedItems)
                ? $decodedItems
                : (is_array($decodedItems['items'] ?? null) ? $decodedItems['items'] : []);

            $summary['pages_processed'] = $page;
            if ($items === []) {
                break;
            }

            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $biblioId = trim((string) ($item['biblio_id'] ?? $item['biblionumber'] ?? ''));
                if ($biblioId === '' || isset($seenBiblioIds[$biblioId])) {
                    continue;
                }
                $seenBiblioIds[$biblioId] = true;

                $biblioUrl = $apiBase . '/biblios/' . rawurlencode($biblioId);
                $biblioHeaders = ['Accept: application/marc-in-json'];
                if ($bearer !== null && $bearer !== '') {
                    $biblioHeaders[] = 'Authorization: Bearer ' . $bearer;
                }
                $biblioRes = $this->performHttp('GET', $biblioUrl, $biblioHeaders);

                // Fallback to application/json if MARC-in-JSON is not accepted
                if (!$biblioRes['ok'] && in_array($biblioRes['status_code'], [406, 415], true)) {
                    $jsonHeaders = ['Accept: application/json'];
                    if ($bearer !== null && $bearer !== '') {
                        $jsonHeaders[] = 'Authorization: Bearer ' . $bearer;
                    }
                    $biblioRes = $this->performHttp('GET', $biblioUrl, $jsonHeaders);
                }

                $counts['fetched']++;

                if (!$biblioRes['ok']) {
                    if ($biblioRes['status_code'] === 404 && $autoSuppress) {
                        if ($dryRun) {
                            $counts['suppressed']++;
                        } elseif ($this->repository->suppressBiblioByIlsId($biblioId)) {
                            $counts['suppressed']++;
                        }
                    } else {
                        $counts['failed']++;
                        if (count($summary['sample_errors']) < 10) {
                            $summary['sample_errors'][] = sprintf('Biblio %s: %s', $biblioId, $biblioRes['error'] ?? ('HTTP ' . $biblioRes['status_code']));
                        }
                    }
                    if ($maxRecords > 0 && $counts['fetched'] >= $maxRecords) {
                        $summary['truncated_by_limit'] = true;
                        return;
                    }
                    continue;
                }

                $rawBiblio = json_decode($biblioRes['body'], true);
                if (!is_array($rawBiblio)) {
                    $counts['failed']++;
                    if (count($summary['sample_errors']) < 10) {
                        $summary['sample_errors'][] = sprintf('Biblio %s: invalid JSON payload', $biblioId);
                    }
                    continue;
                }
                if (!isset($rawBiblio['biblio_id']) && !isset($rawBiblio['biblionumber'])) {
                    $rawBiblio['biblio_id'] = $biblioId;
                }

                try {
                    $parsed = $this->parseKohaRestBiblio($rawBiblio);
                    if ($parsed['suppressed']) {
                        if ($autoSuppress && $parsed['ils_biblio_id'] !== '') {
                            if ($dryRun) {
                                $counts['suppressed']++;
                            } elseif ($this->repository->suppressBiblioByIlsId($parsed['ils_biblio_id'])) {
                                $counts['suppressed']++;
                            }
                        }
                    } elseif ($dryRun) {
                        $counts['updated']++;
                    } else {
                        $action = $this->repository->upsertSyncedBiblio($parsed['record']);
                        if ($action === 'inserted') {
                            $counts['inserted']++;
                        } else {
                            $counts['updated']++;
                        }
                    }
                } catch (\Throwable $recEx) {
                    $counts['failed']++;
                    if (count($summary['sample_errors']) < 10) {
                        $summary['sample_errors'][] = $recEx->getMessage();
                    }
                }

                if ($maxRecords > 0 && $counts['fetched'] >= $maxRecords) {
                    $summary['truncated_by_limit'] = true;
                    return;
                }
            }

            if (count($items) < $perPage) {
                break;
            }
        }
    }

    /**
     * @param array<string, int> $counts
     * @param array<string, mixed> $summary
     */
    private function syncViaOaiPmh(
        string $oaiBaseUrl,
        string $metadataPrefix,
        ?string $sinceNormalized,
        bool $autoSuppress,
        bool $dryRun,
        int $maxPages,
        int $maxRecords,
        array &$counts,
        array &$summary
    ): void {
        $resumptionToken = null;
        $separator = str_contains($oaiBaseUrl, '?') ? '&' : '?';

        for ($page = 1; $page <= $maxPages; $page++) {
            if ($resumptionToken !== null) {
                $url = $oaiBaseUrl . $separator . http_build_query([
                    'verb' => 'ListRecords',
                    'resumptionToken' => $resumptionToken,
                ]);
            } else {
                $params = [
                    'verb' => 'ListRecords',
                    'metadataPrefix' => $metadataPrefix,
                ];
                if ($sinceNormalized !== null) {
                    $params['from'] = gmdate('Y-m-d\TH:i:s\Z', strtotime($sinceNormalized) ?: time());
                }
                $url = $oaiBaseUrl . $separator . http_build_query($params);
            }

            $res = $this->performHttp('GET', $url, ['Accept: application/xml, text/xml']);
            if (!$res['ok']) {
                throw new RuntimeException('OAI-PMH request failed: ' . ($res['error'] ?? ('HTTP ' . $res['status_code'])));
            }

            $parsedPage = $this->parseOaiPmhResponse($res['body']);
            $summary['pages_processed'] = $page;

            if ($parsedPage['no_records_match']) {
                break;
            }

            foreach ($parsedPage['records'] as $entry) {
                $counts['fetched']++;

                try {
                    if ($entry['deleted']) {
                        if ($autoSuppress && $entry['ils_biblio_id'] !== '') {
                            if ($dryRun) {
                                $counts['suppressed']++;
                            } elseif ($this->repository->suppressBiblioByIlsId($entry['ils_biblio_id'])) {
                                $counts['suppressed']++;
                            }
                        }
                    } elseif (!is_array($entry['record'])) {
                        $counts['failed']++;
                    } elseif ($dryRun) {
                        $counts['updated']++;
                    } else {
                        $action = $this->repository->upsertSyncedBiblio($entry['record']);
                        if ($action === 'inserted') {
                            $counts['inserted']++;
                        } else {
                            $counts['updated']++;
                        }
                    }
                } catch (\Throwable $recEx) {
                    $counts['failed']++;
                    if (count($summary['sample_errors']) < 10) {
                        $summary['sample_errors'][] = $recEx->getMessage();
                    }
                }

                if ($maxRecords > 0 && $counts['fetched'] >= $maxRecords) {
                    $summary['truncated_by_limit'] = true;
                    return;
                }
            }

            $resumptionToken = $parsedPage['resumption_token'];
            if ($resumptionToken === null || $resumptionToken === '') {
                break;
            }
        }
    }

    /**
     * Parse MARC-in-JSON `fields` array into normalized biblio metadata.
     *
     * @param array<int|string, mixed> $fields
     * @return array<string, mixed>
     */
    private function parseMarcInJsonFields(array $fields): array
    {
        $controlNumber = '';
        $ilsBiblioId = '';
        $isbn = null;
        $title = '';
        $subtitle = null;
        $author = null;
        $additionalAuthors = [];
        $publisher = null;
        $pubYear = null;
        $edition = null;
        $callNumber = null;
        $subjects = [];
        $abstract = null;
        $language = null;
        $itemType = null;
        $branchCode = null;
        $shelvingLocation = null;
        $opacSuppressed = false;

        foreach ($fields as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            foreach ($entry as $tag => $value) {
                $tagStr = str_pad((string) $tag, 3, '0', STR_PAD_LEFT);
                if (is_string($value)) {
                    if ($tagStr === '001' && $controlNumber === '') {
                        $controlNumber = trim($value);
                    } elseif ($tagStr === '008' && strlen($value) >= 38 && $language === null) {
                        $lang = trim(substr($value, 35, 3));
                        if ($lang !== '' && $lang !== '|||') {
                            $language = $lang;
                        }
                    }
                    continue;
                }

                if (!is_array($value) || !is_array($value['subfields'] ?? null)) {
                    continue;
                }

                $subs = $this->collectMarcInJsonSubfields($value['subfields']);
                $this->applyMarcDatafield(
                    $tagStr,
                    $subs,
                    $ilsBiblioId,
                    $isbn,
                    $title,
                    $subtitle,
                    $author,
                    $additionalAuthors,
                    $publisher,
                    $pubYear,
                    $edition,
                    $callNumber,
                    $subjects,
                    $abstract,
                    $language,
                    $itemType,
                    $branchCode,
                    $shelvingLocation,
                    $opacSuppressed
                );
            }
        }

        return [
            'control_number' => $controlNumber !== '' ? $controlNumber : ($ilsBiblioId !== '' ? 'KOHA-' . $ilsBiblioId : ''),
            'ils_biblio_id' => $ilsBiblioId !== '' ? $ilsBiblioId : ($controlNumber !== '' ? $controlNumber : null),
            'isbn' => $isbn,
            'title' => $title,
            'subtitle' => $subtitle,
            'author' => $author,
            'additional_authors' => array_values(array_unique($additionalAuthors)),
            'publisher' => $publisher,
            'pub_year' => $pubYear,
            'edition' => $edition,
            'call_number' => $callNumber,
            'subjects' => array_values(array_unique($subjects)),
            'abstract' => $abstract,
            'language' => $language,
            'item_type' => $itemType ?? 'BOOK',
            'branch_code' => $branchCode,
            'shelving_location' => $shelvingLocation,
            'opac_suppressed' => $opacSuppressed,
        ];
    }

    /**
     * @param array<int, mixed> $subfields
     * @return array<string, list<string>>
     */
    private function collectMarcInJsonSubfields(array $subfields): array
    {
        $map = [];
        foreach ($subfields as $sf) {
            if (!is_array($sf)) {
                continue;
            }
            foreach ($sf as $code => $val) {
                $c = strtolower((string) $code);
                $v = trim((string) $val);
                if ($v !== '') {
                    $map[$c][] = $v;
                }
            }
        }
        return $map;
    }

    /**
     * Parse MARCXML or Dublin Core metadata from an OAI-PMH `<record>` element.
     *
     * @return array<string, mixed>
     */
    private function parseOaiMetadataElement(
        DOMXPath $xpath,
        DOMElement $recordNode,
        string $ilsIdFallback,
        string $oaiIdentifier
    ): array {
        $controlNumber = '';
        $ilsBiblioId = '';
        $isbn = null;
        $title = '';
        $subtitle = null;
        $author = null;
        $additionalAuthors = [];
        $publisher = null;
        $pubYear = null;
        $edition = null;
        $callNumber = null;
        $subjects = [];
        $abstract = null;
        $language = null;
        $itemType = null;
        $branchCode = null;
        $shelvingLocation = null;
        $opacSuppressed = false;
        $rawFields = [];

        $controlFields = $xpath->evaluate('.//*[local-name()="metadata"]//*[local-name()="controlfield"]', $recordNode);
        if ($controlFields instanceof DOMNodeList) {
            foreach ($controlFields as $cf) {
                if (!$cf instanceof DOMElement) {
                    continue;
                }
                $tag = str_pad(trim($cf->getAttribute('tag')), 3, '0', STR_PAD_LEFT);
                $val = trim($cf->textContent);
                $rawFields[] = [$tag => $val];
                if ($tag === '001' && $controlNumber === '') {
                    $controlNumber = $val;
                } elseif ($tag === '008' && strlen($val) >= 38 && $language === null) {
                    $lang = trim(substr($val, 35, 3));
                    if ($lang !== '' && $lang !== '|||') {
                        $language = $lang;
                    }
                }
            }
        }

        $dataFields = $xpath->evaluate('.//*[local-name()="metadata"]//*[local-name()="datafield"]', $recordNode);
        $hasMarcDatafields = $dataFields instanceof DOMNodeList && $dataFields->length > 0;
        if ($hasMarcDatafields) {
            foreach ($dataFields as $df) {
                if (!$df instanceof DOMElement) {
                    continue;
                }
                $tag = str_pad(trim($df->getAttribute('tag')), 3, '0', STR_PAD_LEFT);
                $subs = [];
                $rawSubfields = [];
                $subNodes = $xpath->evaluate('./*[local-name()="subfield"]', $df);
                if ($subNodes instanceof DOMNodeList) {
                    foreach ($subNodes as $sn) {
                        if (!$sn instanceof DOMElement) {
                            continue;
                        }
                        $code = strtolower(trim($sn->getAttribute('code')));
                        $text = trim($sn->textContent);
                        if ($code !== '' && $text !== '') {
                            $subs[$code][] = $text;
                            $rawSubfields[] = [$code => $text];
                        }
                    }
                }
                $rawFields[] = [
                    $tag => [
                        'ind1' => $df->getAttribute('ind1'),
                        'ind2' => $df->getAttribute('ind2'),
                        'subfields' => $rawSubfields,
                    ],
                ];

                $this->applyMarcDatafield(
                    $tag,
                    $subs,
                    $ilsBiblioId,
                    $isbn,
                    $title,
                    $subtitle,
                    $author,
                    $additionalAuthors,
                    $publisher,
                    $pubYear,
                    $edition,
                    $callNumber,
                    $subjects,
                    $abstract,
                    $language,
                    $itemType,
                    $branchCode,
                    $shelvingLocation,
                    $opacSuppressed
                );
            }
        } else {
            // Fallback: Dublin Core (oai_dc)
            $dcMap = [];
            $dcNodes = $xpath->evaluate('.//*[local-name()="metadata"]//*[namespace-uri()="http://purl.org/dc/elements/1.1/"]', $recordNode);
            if ($dcNodes instanceof DOMNodeList) {
                foreach ($dcNodes as $dn) {
                    if (!$dn instanceof DOMElement) {
                        continue;
                    }
                    $local = strtolower($dn->localName);
                    $val = trim($dn->textContent);
                    if ($val !== '') {
                        $dcMap[$local][] = $val;
                    }
                }
            }
            $title = $dcMap['title'][0] ?? '';
            $author = $dcMap['creator'][0] ?? null;
            if (isset($dcMap['creator']) && count($dcMap['creator']) > 1) {
                $additionalAuthors = array_slice($dcMap['creator'], 1);
            }
            $publisher = $dcMap['publisher'][0] ?? null;
            $pubYear = isset($dcMap['date'][0]) ? $this->extractYear($dcMap['date'][0]) : null;
            $subjects = $dcMap['subject'] ?? [];
            $abstract = $dcMap['description'][0] ?? null;
            $language = $dcMap['language'][0] ?? null;
            $rawFields = ['oai_dc' => $dcMap];
        }

        $resolvedIlsId = $ilsBiblioId !== '' ? $ilsBiblioId : $ilsIdFallback;
        if ($controlNumber === '') {
            $controlNumber = $resolvedIlsId !== '' ? ('KOHA-' . $resolvedIlsId) : $oaiIdentifier;
        }

        return [
            'control_number' => $controlNumber,
            'ils_biblio_id' => $resolvedIlsId !== '' ? $resolvedIlsId : null,
            'isbn' => $isbn,
            'title' => $title,
            'subtitle' => $subtitle,
            'author' => $author,
            'additional_authors' => array_values(array_unique($additionalAuthors)),
            'publisher' => $publisher,
            'pub_year' => $pubYear,
            'edition' => $edition,
            'call_number' => $callNumber,
            'subjects' => array_values(array_unique($subjects)),
            'abstract' => $abstract,
            'language' => $language,
            'item_type' => $itemType ?? 'BOOK',
            'branch_code' => $branchCode,
            'shelving_location' => $shelvingLocation,
            'opac_suppressed' => $opacSuppressed,
            'raw_marc_json' => [
                'oai_identifier' => $oaiIdentifier,
                'fields' => $rawFields,
            ],
        ];
    }

    /**
     * Map a MARC21 datafield + subfields into normalized biblio properties.
     *
     * @param array<string, list<string>> $subs
     * @param list<string> $additionalAuthors
     * @param list<string> $subjects
     */
    private function applyMarcDatafield(
        string $tag,
        array $subs,
        string &$ilsBiblioId,
        ?string &$isbn,
        string &$title,
        ?string &$subtitle,
        ?string &$author,
        array &$additionalAuthors,
        ?string &$publisher,
        ?int &$pubYear,
        ?string &$edition,
        ?string &$callNumber,
        array &$subjects,
        ?string &$abstract,
        ?string &$language,
        ?string &$itemType,
        ?string &$branchCode,
        ?string &$shelvingLocation,
        bool &$opacSuppressed
    ): void {
        switch ($tag) {
            case '020':
                if ($isbn === null && isset($subs['a'][0])) {
                    $isbn = $this->cleanIsbn($subs['a'][0]);
                }
                break;
            case '041':
                if ($language === null && isset($subs['a'][0])) {
                    $language = substr(trim($subs['a'][0]), 0, 20);
                }
                break;
            case '050':
            case '082':
            case '090':
                if ($callNumber === null && isset($subs['a'][0])) {
                    $callNumber = trim($subs['a'][0] . (isset($subs['b'][0]) ? ' ' . $subs['b'][0] : ''));
                }
                break;
            case '100':
            case '110':
            case '111':
                if ($author === null && isset($subs['a'][0])) {
                    $author = rtrim(trim($subs['a'][0]), ' ,./:');
                }
                break;
            case '245':
                if ($title === '' && isset($subs['a'][0])) {
                    $title = rtrim(trim($subs['a'][0]), ' /:=;');
                }
                if ($subtitle === null && isset($subs['b'][0])) {
                    $subtitle = rtrim(trim($subs['b'][0]), ' /:=;');
                }
                break;
            case '250':
                if ($edition === null && isset($subs['a'][0])) {
                    $edition = rtrim(trim($subs['a'][0]), ' /');
                }
                break;
            case '260':
            case '264':
                if ($publisher === null && isset($subs['b'][0])) {
                    $publisher = rtrim(trim($subs['b'][0]), ' ,;:/');
                }
                if ($pubYear === null && isset($subs['c'][0])) {
                    $pubYear = $this->extractYear($subs['c'][0]);
                }
                break;
            case '520':
                if ($abstract === null && isset($subs['a'][0])) {
                    $abstract = trim($subs['a'][0]);
                }
                break;
            case '600':
            case '610':
            case '650':
            case '651':
            case '655':
                if (isset($subs['a'][0])) {
                    $subj = rtrim(trim($subs['a'][0]), ' .');
                    if ($subj !== '') {
                        $subjects[] = $subj;
                    }
                }
                break;
            case '700':
            case '710':
                if (isset($subs['a'][0])) {
                    $add = rtrim(trim($subs['a'][0]), ' ,./:');
                    if ($add !== '') {
                        $additionalAuthors[] = $add;
                    }
                }
                break;
            case '942':
                if ($itemType === null && isset($subs['c'][0])) {
                    $itemType = trim($subs['c'][0]);
                }
                if (isset($subs['n'][0]) && in_array(strtolower(trim($subs['n'][0])), ['1', 'true', 'yes'], true)) {
                    $opacSuppressed = true;
                }
                break;
            case '952':
                if ($branchCode === null && isset($subs['a'][0])) {
                    $branchCode = trim($subs['a'][0]);
                } elseif ($branchCode === null && isset($subs['b'][0])) {
                    $branchCode = trim($subs['b'][0]);
                }
                if ($shelvingLocation === null && isset($subs['c'][0])) {
                    $shelvingLocation = trim($subs['c'][0]);
                }
                if ($callNumber === null && isset($subs['o'][0])) {
                    $callNumber = trim($subs['o'][0]);
                }
                if ($itemType === null && isset($subs['y'][0])) {
                    $itemType = trim($subs['y'][0]);
                }
                break;
            case '999':
                if (isset($subs['c'][0]) && trim($subs['c'][0]) !== '') {
                    $ilsBiblioId = trim($subs['c'][0]);
                }
                break;
        }
    }

    /**
     * Best-effort notification to Python AI service (never fails the sync run).
     *
     * @param array<string, int> $counts
     */
    private function triggerBestEffortAiReindex(array $counts): bool
    {
        if ($this->aiClientService === null) {
            return false;
        }
        try {
            $health = $this->aiClientService->checkHealth();
            if (empty($health['ok'])) {
                return false;
            }
            $res = $this->aiClientService->request('POST', '/internal/index/sync-notify', [
                'source' => 'koha_auto_sync',
                'inserted' => $counts['inserted'] ?? 0,
                'updated' => $counts['updated'] ?? 0,
                'suppressed' => $counts['suppressed'] ?? 0,
            ], 3, 1);
            return !empty($res['ok']);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param array<int, string> $headers
     * @return array{ok: bool, status_code: int, body: string, headers?: array<string, string>, error: ?string}
     */
    private function performHttp(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        if ($this->httpFetcher !== null) {
            return ($this->httpFetcher)($method, $url, $headers, $body);
        }

        if (!extension_loaded('curl')) {
            return ['ok' => false, 'status_code' => 0, 'body' => '', 'error' => 'ext-curl not loaded'];
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'status_code' => 0, 'body' => '', 'error' => 'Failed to initialize cURL'];
        }

        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_CONNECTTIMEOUT => min(10, $this->timeoutSeconds),
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => $this->verifySsl,
            CURLOPT_SSL_VERIFYHOST => $this->verifySsl ? 2 : 0,
            CURLOPT_FOLLOWLOCATION => false,
        ];

        $hasAuthHeader = false;
        foreach ($headers as $h) {
            if (stripos($h, 'Authorization:') === 0) {
                $hasAuthHeader = true;
                break;
            }
        }
        if (!$hasAuthHeader && $this->username !== '') {
            $opts[CURLOPT_USERPWD] = $this->username . ':' . $this->password;
        }
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }

        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $err = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno !== 0 || !is_string($raw)) {
            return [
                'ok' => false,
                'status_code' => 0,
                'body' => '',
                'error' => sprintf('cURL error (%d): %s', $errno, $err),
            ];
        }

        if ($code >= 200 && $code < 300) {
            return [
                'ok' => true,
                'status_code' => $code,
                'body' => $raw,
                'error' => null,
            ];
        }

        return [
            'ok' => false,
            'status_code' => $code,
            'body' => $raw,
            'error' => 'HTTP ' . $code,
        ];
    }

    private function resolveApiBase(): string
    {
        if ($this->baseUrl === '') {
            return 'http://koha.local/api/v1';
        }
        return str_ends_with(strtolower($this->baseUrl), '/api/v1')
            ? $this->baseUrl
            : ($this->baseUrl . '/api/v1');
    }

    private function resolveKohaBearerToken(string $apiBase, bool $forceRefresh = false): ?string
    {
        if ($this->apiKey !== '') {
            return $this->apiKey;
        }
        if ($this->clientId === '' || $this->clientSecret === '') {
            return null;
        }

        $cacheFile = rtrim(sys_get_temp_dir(), '/\\')
            . DIRECTORY_SEPARATOR
            . 'opac_koha_oauth_' . hash('sha256', $apiBase . '|' . $this->clientId) . '.json';

        if (!$forceRefresh && is_file($cacheFile)) {
            $cachedRaw = @file_get_contents($cacheFile);
            if (is_string($cachedRaw)) {
                $cached = json_decode($cachedRaw, true);
                if (
                    is_array($cached)
                    && is_string($cached['access_token'] ?? null)
                    && $cached['access_token'] !== ''
                    && (int) ($cached['expires_at'] ?? 0) > (time() + 60)
                ) {
                    return $cached['access_token'];
                }
            }
        }

        if (!extension_loaded('curl')) {
            return null;
        }

        $ch = curl_init($apiBase . '/oauth/token');
        if ($ch === false) {
            return null;
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query([
                'grant_type' => 'client_credentials',
                'client_id' => $this->clientId,
                'client_secret' => $this->clientSecret,
            ]),
            CURLOPT_CONNECTTIMEOUT => min(5, $this->timeoutSeconds),
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Content-Type: application/x-www-form-urlencoded',
            ],
            CURLOPT_SSL_VERIFYPEER => $this->verifySsl,
            CURLOPT_SSL_VERIFYHOST => $this->verifySsl ? 2 : 0,
            CURLOPT_FOLLOWLOCATION => false,
        ]);

        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno !== 0 || !is_string($raw) || $code < 200 || $code >= 300) {
            return null;
        }

        $decoded = json_decode($raw, true);
        $token = is_array($decoded) && is_string($decoded['access_token'] ?? null)
            ? trim($decoded['access_token'])
            : '';
        if ($token === '') {
            return null;
        }

        $expiresIn = max(120, (int) ($decoded['expires_in'] ?? 3600));
        @file_put_contents($cacheFile, json_encode([
            'access_token' => $token,
            'expires_at' => time() + $expiresIn,
        ]));
        @chmod($cacheFile, 0600);

        return $token;
    }

    private function isBlockedIpAddress(string $ip): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return true;
        }

        if (strlen($packed) === 4) {
            $long = ip2long($ip);
            if ($long === false) {
                return true;
            }
            $uLong = (int) sprintf('%u', $long);
            // 169.254.0.0/16 (link-local & AWS/GCP/Azure metadata)
            if (($uLong & 0xFFFF0000) === 0xA9FE0000) {
                return true;
            }
            // 0.0.0.0/8 (unspecified)
            if (($uLong & 0xFF000000) === 0x00000000) {
                return true;
            }
            // 100.100.100.200 (Alibaba Cloud metadata)
            if ($ip === '100.100.100.200') {
                return true;
            }
            return false;
        }

        // IPv6 checks
        $lower = strtolower($ip);
        // IPv4-mapped IPv6 e.g. ::ffff:169.254.169.254
        if (preg_match('/::ffff:(\d+\.\d+\.\d+\.\d+)$/i', $lower, $m) === 1) {
            return $this->isBlockedIpAddress($m[1]);
        }
        // Unspecified ::
        if ($packed === str_repeat("\0", 16)) {
            return true;
        }
        // Link-local fe80::/10
        $firstByte = ord($packed[0]);
        $secondByte = ord($packed[1]);
        if ($firstByte === 0xFE && ($secondByte & 0xC0) === 0x80) {
            return true;
        }
        // AWS IPv6 IMDS fd00:ec2::254
        if ($packed === @inet_pton('fd00:ec2::254')) {
            return true;
        }

        return false;
    }

    private function extractIlsIdFromOaiIdentifier(string $identifier): string
    {
        $clean = trim($identifier);
        if ($clean === '') {
            return '';
        }
        if (str_contains($clean, ':')) {
            $parts = explode(':', $clean);
            $last = trim((string) end($parts));
            if ($last !== '') {
                return $last;
            }
        }
        return $clean;
    }

    private function normalizeSinceTimestamp(string $raw): ?string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        $ts = strtotime($trimmed);
        if ($ts === false) {
            return null;
        }
        return date('Y-m-d H:i:s', $ts);
    }

    /**
     * @param list<mixed> $candidates
     */
    private function firstNonEmpty(array $candidates): ?string
    {
        foreach ($candidates as $c) {
            if ($c === null) {
                continue;
            }
            $s = trim((string) $c);
            if ($s !== '') {
                return $s;
            }
        }
        return null;
    }

    private function cleanIsbn(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        if (preg_match('/([0-9Xx-]{10,17})/', $trimmed, $m) === 1) {
            return substr(trim($m[1], '-'), 0, 64);
        }
        return mb_substr($trimmed, 0, 64);
    }

    private function extractYear(mixed $raw): ?int
    {
        if ($raw === null) {
            return null;
        }
        if (is_int($raw)) {
            return ($raw >= 1000 && $raw <= 2999) ? $raw : null;
        }
        if (preg_match('/(\d{4})/', (string) $raw, $m) === 1) {
            $yr = (int) $m[1];
            return ($yr >= 1000 && $yr <= 2999) ? $yr : null;
        }
        return null;
    }
}
