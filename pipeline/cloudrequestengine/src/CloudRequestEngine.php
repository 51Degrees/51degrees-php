<?php
/* *********************************************************************
 * This Original Work is copyright of 51 Degrees Mobile Experts Limited.
 * Copyright 2027 51 Degrees Mobile Experts Limited, Davidson House,
 * Forbury Square, Reading, Berkshire, United Kingdom RG1 3EU.
 *
 * This Original Work is licensed under the European Union Public Licence
 * (EUPL) v.1.2 and is subject to its terms as set out below.
 *
 * If a copy of the EUPL was not distributed with this file, You can obtain
 * one at https://opensource.org/licenses/EUPL-1.2.
 *
 * The 'Compatible Licences' set out in the Appendix to the EUPL (as may be
 * amended by the European Commission) shall be deemed incompatible for
 * the purposes of the Work and the provisions of the compatibility
 * clause in Article 5 of the EUPL shall not apply.
 *
 * If using the Work as, or as part of, a network application, by
 * including the attribution notice(s) required under Article 5 of the EUPL
 * in the end user terms of the application under an appropriate heading,
 * such notice(s) shall fulfill the requirements of that article.
 * ********************************************************************* */

declare(strict_types=1);

namespace fiftyone\pipeline\cloudrequestengine;

use fiftyone\pipeline\core\BasicListEvidenceKeyFilter;
use fiftyone\pipeline\core\Constants as CoreConstants;
use fiftyone\pipeline\core\ElementData;
use fiftyone\pipeline\core\Evidence;
use fiftyone\pipeline\core\FlowData;
use fiftyone\pipeline\core\LicenseKey;
use fiftyone\pipeline\core\Pipeline;
use fiftyone\pipeline\engines\Engine;

/**
 * Engine that makes a call to the 51Degrees cloud service. Returns raw JSON
 * as a "json-response" property under the "cloud-response" dataKey.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/cloud-request-engine.md
 */
class CloudRequestEngine extends Engine
{
    public string $dataKey = Constants::DATA_KEY;

    /**
     * @var array<string>
     */
    public array $deprecatedDataKeys = [Constants::DEPRECATED_DATA_KEY];

    /**
     * The metadata of the Element Data's one Property.
     *
     * @var array<string, array<string, mixed>>
     */
    public array $properties = [
        Constants::JSON_RESPONSE_PROPERTY => [
            'name' => Constants::JSON_RESPONSE_PROPERTY,
            'type' => 'string',
            'description' => 'The raw JSON response body from the HTTP request.',
        ],
    ];

    // Default base url
    public string $baseURL;
    public ?string $cloudRequestOrigin;

    /**
     * @var array<string, array<string, array<string, bool|string>>>
     */
    public array $flowElementProperties = [];
    public string $resourceKey = '';
    public string $licenseKey = '';

    /**
     * The fully qualified names of the properties each request asks for.
     *
     * @var array<string>
     */
    public array $requestedProperties;

    // Set once the requested properties have been compared with an answer.
    private bool $notCoveredReported = false;

    // Set once a read by the Property's deprecated name has been logged.
    private bool $deprecatedPropertyReported = false;

    // Set while the base URL came from the deprecated environment
    // variable and that has yet to be logged.
    private bool $oldEndPointVariableToReport = false;

    /**
     * @var array<string>
     */
    private array $evidenceKeys = [];
    private bool $evidenceKeysLoaded = false;

    /**
     * The keys of Constants::HOW_IT_ARRIVED_KEYS that $evidenceKeys lists,
     * worked out when a request first needs them.
     *
     * @var null|array<string>
     */
    private ?array $howItArrivedListed = null;

    /**
     * The keys of the filter, worked out when one first needs them.
     *
     * @var null|array<string>
     */
    private ?array $acceptedKeys = null;

    /**
     * The header that carries cookies, where the cloud service lists it,
     * worked out with $acceptedKeys.
     *
     * @var array<string>
     */
    private array $cookieHeaderKeys = [];

    /**
     * The names of $evidenceKeys, without their prefixes and in lower case,
     * as the keys of an array, worked out when a cache first needs them.
     *
     * @var null|array<string, int>
     */
    private ?array $listedNames = null;
    // The failure of a fetch made for the filter, which processInternal
    // reports rather than fetching again.
    private ?\Throwable $evidenceKeysFailure = null;
    // Set once the accessible properties have been obtained.
    private bool $propertiesLoaded = false;
    // Set while the last request for the accessible properties failed.
    private bool $propertiesRequestFailed = false;
    private HttpClient $httpClient;
    private HumanConfidenceTransactions $humanConfidenceTransactions;
    /**
     * The values of the request being processed that messages withhold,
     * being every humanconfidence and transaction it carries, under any key,
     * and the transaction kept for its page.
     *
     * @var array<string>
     */
    private array $secretsInFlight = [];

    /**
     * The transactions kept for the page of each Flow Data still in use,
     * sent or not, by the Flow Data's object id. Static, as every engine uses
     * the same ones.
     *
     * @var array<int, array{0: \WeakReference<FlowData>, 1: array<string>}>
     */
    private static array $transactionsKept = [];

    /**
     * The last text the values were left out of, with what they were left
     * out with.
     *
     * @var null|array{0: HiddenText, 1: string}
     */
    private static ?array $lastSearched = null;

    /** The object id of the Flow Data whose JSON call was last made. */
    private ?int $requestMadeFor = null;

    /**
     * Why the sealed result of the Flow Data the engine last made its call
     * for is not in that call, as its id and the reason, or null.
     *
     * @var null|array{0: int, 1: null|string}
     */
    private ?array $sealedResultNotSentFor = null;

    /**
     * Warnings to log once the engine is added to a pipeline, which has the
     * logger.
     *
     * @var array<string>
     */
    private array $pendingWarnings = [];

    /**
     * Settings should contain a resourceKey, a licenseKey or both,
     * and optionally:
     * 1) requestedProperties, the fully qualified names of the properties
     *    to ask for, as an array or one comma separated string. Required
     *    with a licenseKey on its own. Beside a resourceKey the cloud
     *    service adds them to the properties the resource key carries.
     * 2) a cloudEndPoint, the address of the cloud service. When it is
     *    blank, the _51DEGREES_CLOUD_ENDPOINT environment variable is
     *    used, then the deprecated FOD_CLOUD_API_URL with a warning, and
     *    when both are blank, the default address. Blank means unset,
     *    empty or only whitespace.
     * 3) a cloudRequestOrigin to use when sending requests to cloud.
     * 4) discoveryResults, what getDiscoveryResults() gave after an earlier
     *    build with the same keys and cloudEndPoint, so that the engine
     *    asks the cloud service for nothing when it is built.
     *
     * Without discoveryResults the engine asks the cloud service for its
     * accessible properties and its accepted Evidence keys when it is
     * built. A 4xx answer, such as for a resource key the cloud service
     * does not accept, is thrown. Any other failure, 429 (Too Many
     * Requests) included, is logged as a warning once the engine is in a
     * pipeline, and the request is made again when the engine is first
     * used.
     *
     * The timeoutSeconds setting is the timeout of each request to the
     * cloud service, 2 seconds unless set. A given httpClient keeps its own
     * timeout unless the setting is given.
     *
     * The humanConfidenceTransactions setting keeps the transaction of each
     * page that asks for Human Confidence, and must be the one the pages
     * were made with. Unless set, it is one that keeps them in the default
     * folder.
     *
     * @param array{
     *     resourceKey?: string,
     *     licenseKey?: string,
     *     requestedProperties?: array<string>|string,
     *     timeoutSeconds?: float|int|string,
     *     cloudEndPoint?: string,
     *     cloudRequestOrigin?: string,
     *     discoveryResults?: array<string, mixed>,
     *     httpClient?: \fiftyone\pipeline\cloudrequestengine\HttpClient,
     *     humanConfidenceTransactions?: \fiftyone\pipeline\cloudrequestengine\HumanConfidenceTransactions
     * } $settings
     * @throws \fiftyone\pipeline\cloudrequestengine\CloudRequestException
     *   for a 4xx answer other than 429 to a discovery request
     * @throws \Exception for keys, requested properties or discovery
     *   results the engine cannot be built with
     */
    public function __construct(array $settings)
    {
        $this->resourceKey = self::keySetting($settings['resourceKey'] ?? null);
        $this->licenseKey = self::keySetting($settings['licenseKey'] ?? null);
        $this->requestedProperties = self::propertyNames($settings['requestedProperties'] ?? null);
        $this->refuseInvalidCredentials();

        $this->baseURL = self::cloudAddress(
            $settings['cloudEndPoint'] ?? null,
            $this->oldEndPointVariableToReport
        );

        $this->httpClient = $settings['httpClient'] ?? new HttpClient();
        $timeoutSeconds = self::timeoutSetting($settings['timeoutSeconds'] ?? null);
        if ($timeoutSeconds !== null) {
            $this->httpClient->setTimeoutSeconds($timeoutSeconds);
        }
        $this->cloudRequestOrigin = $settings['cloudRequestOrigin'] ?? null;
        $this->humanConfidenceTransactions = $settings['humanConfidenceTransactions']
            ?? new HumanConfidenceTransactions();

        parent::__construct();

        if (isset($settings['discoveryResults'])) {
            $this->useDiscoveryResults($settings['discoveryResults']);
        } else {
            $this->discover();
        }
    }

    /**
     * Logs, as warnings through the logger of the first pipeline the
     * engine is added to, that the base URL came from the deprecated
     * environment variable, and anything the engine had to warn about
     * while it was built. Each engine logs these once, so a site that
     * builds its pipeline in every request logs them in every request.
     */
    public function onRegistration(Pipeline $pipeline): void
    {
        if ($this->oldEndPointVariableToReport) {
            $this->oldEndPointVariableToReport = false;
            $pipeline->log('warning', sprintf(
                Constants::MESSAGE_ENDPOINT_VARIABLE_DEPRECATED,
                Constants::FOD_CLOUD_API_URL,
                Constants::CLOUD_ENDPOINT_VARIABLE
            ));
        }

        $warnings = $this->pendingWarnings;
        $this->pendingWarnings = [];
        foreach ($warnings as $warning) {
            $pipeline->log('warning', $warning);
        }
    }

    /**
     * The discovery results, being the accessible properties and the
     * accepted Evidence keys, which depend only on the keys and the cloud
     * endpoint. Pass them as the discoveryResults setting to build an
     * engine with the same keys and endpoint without asking the cloud
     * service. They hold no key, and can be stored as JSON. Null until
     * both have been obtained.
     *
     * @return null|array{credentials: string, evidenceKeys: array<string>, accessibleProperties: array<string, array<string, array<string, mixed>>>}
     */
    public function getDiscoveryResults(): ?array
    {
        if (!$this->propertiesLoaded || !$this->evidenceKeysLoaded) {
            return null;
        }

        return [
            'credentials' => $this->credentialsHash(),
            'evidenceKeys' => $this->evidenceKeys,
            'accessibleProperties' => $this->flowElementProperties,
        ];
    }

    /**
     * Whether the accessible properties have been obtained, so that
     * flowElementProperties lists every product the keys give.
     */
    public function propertiesLoaded(): bool
    {
        return $this->propertiesLoaded;
    }

    /**
     * Whether the accessible properties have not been obtained because the
     * last request for them failed.
     */
    public function propertiesRequestFailed(): bool
    {
        return !$this->propertiesLoaded && $this->propertiesRequestFailed;
    }

    /**
     * The Evidence the engine accepts, being the evidence keys the cloud
     * service lists that a request can carry, the page scripts' answers, and
     * the sealed Human Confidence result with its page id, as
     * {@see CloudRequestEvidenceKeyFilter} says. The keys are asked for when
     * the engine is built. Where that failed, they are asked for again the first time
     * they are needed, which is when the first Evidence is set, so that the
     * Evidence the cloud service uses is kept. A failed request leaves the
     * list empty, and processInternal reports the failure.
     */
    public function getEvidenceKeyFilter(): BasicListEvidenceKeyFilter
    {
        if (!$this->evidenceKeysLoaded && $this->evidenceKeysFailure === null) {
            try {
                $this->loadEvidenceKeys();
            } catch (\Throwable $e) {
                $this->evidenceKeysFailure = $e;
            }
        }

        if ($this->acceptedKeys === null) {
            $this->acceptedKeys = array_values(array_filter(
                $this->evidenceKeys,
                static fn ($key): bool => !self::isNeverSent((string) $key)
            ));
            $this->cookieHeaderKeys = array_values(array_intersect(
                [Constants::COOKIE_HEADER_KEY],
                array_map('strtolower', $this->evidenceKeys)
            ));
        }

        $filter = new CloudRequestEvidenceKeyFilter($this->acceptedKeys);
        // Evidence holds each cookie by its name, and a browser sends them
        // all in one header.
        $filter->setVaryKeys($this->cookieHeaderKeys);

        return $filter;
    }

    /**
     * The Evidence the engine accepts, without the sealed Human Confidence
     * result and its page id. A request with a sealed result never reaches the
     * cache, and the cloud service is never sent the page id or a blank result.
     *
     * @return array<string, mixed>
     */
    public function filterEvidence(FlowData $flowData): array
    {
        return array_filter(
            parent::filterEvidence($flowData),
            static fn ($key): bool => !CloudRequestEvidenceKeyFilter::isRedeemKey((string) $key),
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * Processing function for the CloudRequestEngine
     * Makes a request to the cloud service with the supplied resource key
     * and evidence and returns a JSON object that is then parsed by cloud engines
     * placed later in the pipeline.
     *
     * @throws \Exception when the request to the cloud service, or the
     *   request for the Evidence keys it accepts, fails, with the keys
     *   masked
     */
    public function processInternal(FlowData $flowData): void
    {
        $this->requestMadeFor = null;
        $this->sealedResultNotSentFor = null;
        if (!$this->propertiesLoaded) {
            $this->flowElementProperties = $this->getEngineProperties();
        }

        if (!$this->evidenceKeysLoaded) {
            $failure = $this->evidenceKeysFailure;
            $this->evidenceKeysFailure = null;
            if ($failure !== null) {
                // Each Pipeline the engine is in gets an update.
                $this->updatePropertyList();

                throw $failure;
            }
            $this->loadEvidenceKeys();
        }

        // A resource key names the route. A license key on its own has no
        // resource key to put there, so it uses the route that takes none.
        $url = $this->resourceKey !== ''
            ? $this->baseURL . $this->resourceKey . '.json?'
            : $this->baseURL . Constants::LICENSE_DATA_PATH;

        // The keys go in the body, the license key never in the URL. They
        // and the list are set after the evidence, so evidence cannot
        // replace them.
        $sealedResult = SealedHumanConfidence::in($flowData);
        // Every humanconfidence and transaction, under any key, is withheld
        // from messages.
        $withheldValues = $this->withheldValues($flowData);
        $fields = $this->getContent($flowData);
        $requested = $this->requestedProperties;
        $transaction = null;
        $sealedResultNotSent = null;
        if ($sealedResult !== null) {
            $sealedResultNotSent = $this->redeemFields($flowData, $fields, $requested, $transaction);
        } elseif (SealedHumanConfidence::elsewhereIn($flowData)) {
            self::leaveOutUnredeemable($fields);
        } else {
            self::leaveOutBlank($fields);
        }
        if ($this->resourceKey !== '') {
            $fields[Constants::RESOURCE_PARAMETER] = $this->resourceKey;
        }
        if ($this->licenseKey !== '') {
            $fields[Constants::LICENSE_PARAMETER] = $this->licenseKey;
        }
        if (count($requested) > 0) {
            $fields[Constants::VALUES_PARAMETER] = implode(',', $requested);
        }

        $content = http_build_query($fields);

        if ($transaction !== null) {
            self::hold($flowData, $transaction);
            $withheldValues[] = $transaction;
        }
        $this->secretsInFlight = $withheldValues;
        $this->requestMadeFor = spl_object_id($flowData);
        $this->sealedResultNotSentFor = [spl_object_id($flowData), $sealedResultNotSent];
        try {
            $result = $this->request('POST', $url, $content);
        } finally {
            $this->secretsInFlight = [];
        }

        $data = new CloudRequestData(
            $this,
            $result,
            $sealedResult !== null && $sealedResultNotSent === null,
            $sealedResultNotSent
        );

        $flowData->setElementData($data);

        // The configured list alone, so a name added for a sealed result
        // is never reported.
        $this->reportPropertiesNotCovered($flowData, $result);
    }

    /**
     * Processes as any Engine does, the cache included, except for a
     * request that goes to the cloud service whatever the cache holds,
     * which is neither served from the cache nor stored in it. That is a
     * request that {@see CloudRequestEngine::bypassesCache()} says belongs to
     * one visitor, and one that carries a sealed Human Confidence result,
     * which redeems once, a transaction, or a challenge, under any key, or
     * that has a transaction kept for its page.
     *
     * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/features/caching.md#values-created-for-one-request
     *
     * @throws \Exception as processInternal does
     */
    public function process(FlowData $flowData): void
    {
        $this->holdTransaction($flowData);
        if (implode('', $this->withheldValues($flowData)) !== ''
            || (isset($flowData->evidence) && self::bypassesCache($flowData->evidence))
        ) {
            $this->processInternal($flowData);

            return;
        }

        parent::process($flowData);
    }

    /**
     * Whether the engine made its JSON call for the Flow Data, whether or
     * not the call succeeded.
     *
     * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/features/human-confidence.md#where-the-sealed-result-is-not-redeemed
     */
    public function requestMadeFor(FlowData $flowData): bool
    {
        return $this->requestMadeFor === spl_object_id($flowData);
    }

    /**
     * Why the sealed result of the Flow Data was not in the engine's call,
     * where the engine made the call for it, being no License Key or no
     * transaction kept for its page, or null where it was in the call or
     * no call was made. Kept so that a call that then fails still gives
     * the earlier reason.
     *
     * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/features/human-confidence.md#where-the-sealed-result-is-not-redeemed
     */
    public function sealedResultNotSentFor(FlowData $flowData): ?string
    {
        if ($this->sealedResultNotSentFor === null ||
            $this->sealedResultNotSentFor[0] !== spl_object_id($flowData)
        ) {
            return null;
        }

        return $this->sealedResultNotSentFor[1];
    }

    /**
     * Makes the fields of a call that carries a sealed result into the
     * fields that redeem it, and gives why the call does not hold the
     * sealed result, or null where it does.
     *
     * No transaction from the request goes in the call, under either name,
     * and nor does the page id, which only the package uses. The sealed
     * result goes in only with a License Key, as the remote server redeems
     * nothing without one, and only with the transaction kept for the
     * request's page id, which goes in as transaction. Where no transaction
     * is kept for the page, as when the request has no page id, an unknown
     * one, or one whose transaction was taken or has expired, the sealed
     * result is left out and reads Medium. In a subclass whose filter does not
     * accept query.humanconfidence, and where no other element does, the sealed
     * result is not in the fields, so the transaction stays kept and nothing
     * redeems the sealed result.
     * A call that holds the sealed result names derived.HumanConfidence and
     * derived.HumanConfidenceSource.
     *
     * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/features/human-confidence.md#redeeming-through-the-json-call
     *
     * @param array<string, int|string> $fields The call's fields so far
     * @param array<string> $requested The requested properties of this call
     * @param null|string $transaction Set to the transaction the call holds
     */
    private function redeemFields(
        FlowData $flowData,
        array &$fields,
        array &$requested,
        ?string &$transaction
    ): ?string {
        $transaction = null;
        // The kept transaction is taken only where it is sent with the
        // sealed result, so a request without a License Key, or one whose
        // sealed result no element in the Pipeline accepts, leaves it for
        // the page.
        $sealedResult = SealedHumanConfidence::in($flowData);
        $sealedResultInFields = false;
        foreach ($fields as $name => $value) {
            if (
                strcasecmp((string) $name, SealedHumanConfidence::FIELD) === 0 &&
                (string) $value === $sealedResult
            ) {
                $sealedResultInFields = true;
            }
        }
        if ($this->licenseKey !== '' && $sealedResultInFields) {
            $transaction = $this->fromTransactions('take', SealedHumanConfidence::pageIn($flowData));
        }
        foreach (array_keys($fields) as $name) {
            $name = (string) $name;
            if (
                SealedHumanConfidence::isTransactionField($name) ||
                strcasecmp($name, SealedHumanConfidence::PAGE_FIELD) === 0 ||
                ($transaction === null && strcasecmp($name, SealedHumanConfidence::FIELD) === 0)
            ) {
                unset($fields[$name]);
            }
        }
        if ($this->licenseKey === '') {
            return SealedHumanConfidence::MESSAGE_NO_LICENSE_KEY;
        }
        if (!$sealedResultInFields) {
            return SealedHumanConfidence::MESSAGE_NOTHING_REDEEMS;
        }
        if ($transaction === null) {
            return SealedHumanConfidence::MESSAGE_NO_TRANSACTION;
        }

        $fields[SealedHumanConfidence::TRANSACTION_FIELD] = $transaction;
        foreach (SealedHumanConfidence::REQUESTED_PROPERTIES as $property) {
            $named = false;
            foreach ($requested as $name) {
                $named = $named || strcasecmp($name, $property) === 0;
            }
            if (!$named) {
                $requested[] = $property;
            }
        }

        return null;
    }

    /**
     * The transaction kept for the page id, or null where none is kept. The
     * store's take() gives it once, so it redeems once, and its peek()
     * leaves it kept. Both are private, and the engine calls them in the
     * store's own scope.
     *
     * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/features/human-confidence.md#what-a-package-never-exposes
     */
    private function fromTransactions(string $method, ?string $pageId): ?string
    {
        $call = \Closure::bind(
            static fn (HumanConfidenceTransactions $store, ?string $id): ?string => $store->{$method}($id),
            null,
            HumanConfidenceTransactions::class
        );

        return $call($this->humanConfidenceTransactions, $pageId);
    }

    /**
     * Holds the transaction kept for the page of the Flow Data for as long as
     * the Flow Data is in use, as the store lets it go once it is taken.
     */
    private function holdTransaction(FlowData $flowData): void
    {
        self::$transactionsKept = array_filter(
            self::$transactionsKept,
            static fn (array $kept): bool => $kept[0]->get() !== null
        );
        $transaction = $this->fromTransactions('peek', SealedHumanConfidence::pageIn($flowData));
        if ($transaction !== null) {
            self::hold($flowData, $transaction);
        }
    }

    /** Holds a transaction with the others of the Flow Data. */
    private static function hold(FlowData $flowData, string $transaction): void
    {
        $id = spl_object_id($flowData);
        $held = self::$transactionsKept[$id][1] ?? [];
        if (!in_array($transaction, $held, true)) {
            self::$transactionsKept[$id] = [\WeakReference::create($flowData), array_merge($held, [$transaction])];
        }
    }

    /**
     * What messages withhold besides the License Key, whether or not it is
     * sent, being every humanconfidence and transaction in the Evidence,
     * under any key, and each transaction kept for the page by a Cloud
     * Request Engine in the Pipeline, with or without a sealed result.
     *
     * @return array<string>
     */
    private function withheldValues(FlowData $flowData): array
    {
        $kept = self::$transactionsKept[spl_object_id($flowData)] ?? null;

        $values = array_merge(
            SealedHumanConfidence::valuesIn($flowData),
            $kept !== null && $kept[0]->get() === $flowData ? $kept[1] : []
        );
        $page = SealedHumanConfidence::pageIn($flowData);
        $elements = isset($flowData->pipeline) ? $flowData->pipeline->flowElements : [];
        foreach (array_merge([$this], $elements) as $element) {
            if ($element instanceof self) {
                $values[] = (string) $element->fromTransactions('peek', $page);
            }
        }

        return $values;
    }

    /**
     * The text of a log entry about an error of any element, with the
     * License Key, and every humanconfidence and transaction of the request,
     * sent or not, left out. A fixed text takes its place where they can't
     * be read.
     *
     * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/features/human-confidence.md
     */
    public function errorLogText(string $text, ?FlowData $flowData): string
    {
        try {
            if ($flowData === null) {
                return $this->hiddenText([])->hide($text);
            }
            $hidden = $this->hiddenText($this->withheldValues($flowData));
            if (self::$lastSearched !== [$hidden, $text]) {
                self::$lastSearched = [$hidden, $hidden->hide($text)];
            }

            return self::$lastSearched[1];
        } catch (\Throwable $e) {
            return SealedHumanConfidence::MESSAGE_NOT_LOGGED;
        }
    }

    /**
     * Leaves humanconfidence, and any transaction or challenge, out of a
     * call whose request holds a humanconfidence under a key other than
     * query.humanconfidence. Only that key carries a sealed result, so the
     * value is never redeemed, and never with a transaction the request
     * chose.
     *
     * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/features/human-confidence.md#redeeming-through-the-json-call
     *
     * @param array<string, int|string> $fields The call's fields so far
     */
    private static function leaveOutUnredeemable(array &$fields): void
    {
        foreach (array_keys($fields) as $name) {
            $name = (string) $name;
            if (
                SealedHumanConfidence::isTransactionField($name) ||
                strcasecmp($name, SealedHumanConfidence::FIELD) === 0
            ) {
                unset($fields[$name]);
            }
        }
    }

    /**
     * Leaves a humanconfidence that is empty, only white space, or a list out
     * of a call. It carries no sealed result, so the call is otherwise made as
     * for a request without one, and no kept transaction is taken.
     *
     * @param array<string, mixed> $fields The call's fields so far
     */
    private static function leaveOutBlank(array &$fields): void
    {
        foreach ($fields as $name => $value) {
            if (
                strcasecmp((string) $name, SealedHumanConfidence::FIELD) === 0 &&
                (!is_scalar($value) || SealedHumanConfidence::isBlank((string) $value))
            ) {
                unset($fields[$name]);
            }
        }
    }

    /**
     * Whether a request goes to the cloud service whatever the cache holds,
     * and its answer is not stored. The session id, the sequence, the JA4
     * and the HTTP/2 settings each belong to one visitor, so a response to a
     * request carrying one is made for that visitor alone. A request
     * carrying any of {@see Constants::UNCACHED_EVIDENCE_NAMES}, under any
     * prefix and in any letter case, therefore bypasses the cache. Any other request is cached unless
     * its response is made for one visitor, as
     * {@see CloudRequestEngine::holdsValueForOneRequest()} decides.
     */
    public static function bypassesCache(Evidence $evidence): bool
    {
        foreach (array_keys($evidence->getAllIncludingUnaccepted()) as $key) {
            $parts = explode('.', (string) $key, 2);
            $name = strtolower($parts[1] ?? $parts[0]);
            if (in_array($name, Constants::UNCACHED_EVIDENCE_NAMES, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a response was made for one visitor, so is neither stored in
     * the cache nor served from it. That is a response with a top-level
     * member named fodid, which holds a 51Did; a browserderived member that
     * holds a JavaScript Property with a value, which the browser runs once
     * for that visitor; or a member whose humanconfidence is a
     * sealed result, as {@see CloudRequestEngine::isSealedHumanConfidence()}
     * decides. Names are matched in any letter case.
     *
     * A Property of browserderived is a JavaScript Property where the
     * response's javascriptProperties list names it, as browserderived.<name>
     * in any letter case, or where the accessible Properties give it the
     * JavaScript type, the name matched in any letter case. Where neither
     * names it, any non-empty browserderived Property counts, which can only
     * refuse to cache. A Property the accessible Properties give another type
     * is not JavaScript, so it does not stop caching. No Property is named
     * here.
     */
    protected function holdsValueForOneRequest(ElementData $data): bool
    {
        $json = json_decode((string) CloudRequestData::jsonResponseOf($data), true);

        if (!is_array($json)) {
            return false;
        }

        $listed = self::browserDerivedJavaScriptNames($json);
        $types = $this->browserDerivedPropertyTypes();

        foreach ($json as $member => $value) {
            $name = strtolower((string) $member);
            if ($name === 'fodid') {
                return true;
            }
            if (!is_array($value)) {
                continue;
            }
            if ($name === 'browserderived'
                && self::holdsJavaScriptValue($value, $listed, $types)
            ) {
                return true;
            }
            foreach ($value as $property => $propertyValue) {
                if (strtolower((string) $property) === SealedHumanConfidence::VALUE_PROPERTY
                    && self::isSealedHumanConfidence($propertyValue)
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The lower case names of the Properties of browserderived the response's
     * javascriptProperties list names as JavaScript Properties, as
     * browserderived.<name> in any letter case. An empty set where the
     * response names none.
     *
     * @param array<mixed> $json the decoded cloud response
     * @return array<string, true> a set of lower case Property names
     */
    private static function browserDerivedJavaScriptNames(array $json): array
    {
        $names = [];
        foreach ($json as $member => $value) {
            if (strtolower((string) $member) !== 'javascriptproperties'
                || !is_array($value)
            ) {
                continue;
            }
            foreach ($value as $entry) {
                if (!is_string($entry)) {
                    continue;
                }
                $parts = explode('.', $entry, 2);
                if (count($parts) === 2
                    && strtolower($parts[0]) === 'browserderived'
                ) {
                    $names[strtolower($parts[1])] = true;
                }
            }
        }

        return $names;
    }

    /**
     * The type of each browserderived Property the accessible Properties
     * give, keyed by lower case name and valued by lower case type. An empty
     * map where the Resource Key has no browserderived product or the
     * property list has not been read.
     *
     * @return array<string, string> lower case name to lower case type
     */
    private function browserDerivedPropertyTypes(): array
    {
        $types = [];
        $properties = $this->flowElementProperties['browserderived'] ?? null;
        if (!is_array($properties)) {
            return $types;
        }
        foreach ($properties as $name => $meta) {
            if (!is_array($meta)) {
                continue;
            }
            $type = $meta['type'] ?? $meta['Type'] ?? null;
            if (is_string($type)) {
                $types[strtolower((string) $name)] = strtolower($type);
            }
        }

        return $types;
    }

    /**
     * Whether an element of the response holds a JavaScript Property with a
     * value. A Property is JavaScript where the javascriptProperties list
     * names it or the accessible Properties give it the JavaScript type;
     * where neither names it, a non-empty Property counts, which can only
     * refuse to cache. A Property given another type does not count. A
     * <name>nullreason member reports a missing value, so it is not a value
     * of its own.
     *
     * @param array<mixed> $element the member of the response
     * @param array<string, true> $listed the javascriptProperties names
     * @param array<string, string> $types the accessible Property types
     */
    private static function holdsJavaScriptValue(array $element, array $listed, array $types): bool
    {
        foreach ($element as $property => $value) {
            $name = strtolower((string) $property);
            if (substr($name, -10) === 'nullreason' || !self::hasValue($value)) {
                continue;
            }
            if (isset($listed[$name])) {
                return true;
            }
            $type = $types[$name] ?? null;
            if ($type === null || $type === 'javascript') {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a Property value from the response holds a value, being a value
     * that is not null, not a blank string, and not an empty array.
     *
     * @param mixed $value
     */
    private static function hasValue($value): bool
    {
        if ($value === null) {
            return false;
        }
        if (is_string($value)) {
            return preg_match(Constants::BLANK_PATTERN, $value) !== 1;
        }
        if (is_array($value)) {
            return $value !== [];
        }

        return true;
    }

    /**
     * Whether a HumanConfidence Value from a response is a sealed result,
     * being text that is not blank and is not one of
     * {@see Constants::HUMAN_CONFIDENCE_VALUES} in any letter case. The
     * route a call takes decides whether the service seals the Value, so a
     * sealed result can be Passive or Active, and HumanConfidenceSource says
     * nothing about it.
     *
     * @param mixed $value The member's humanconfidence.
     */
    public static function isSealedHumanConfidence($value): bool
    {
        if (!is_string($value)) {
            return false;
        }
        foreach (Constants::HUMAN_CONFIDENCE_VALUES as $published) {
            if (strcasecmp($value, $published) === 0) {
                return false;
            }
        }

        return preg_match(Constants::BLANK_PATTERN, $value) !== 1;
    }

    /**
     * Logs, as a warning through the logger of the first pipeline the
     * engine is added to, that its Element Data was read by the Property's
     * deprecated name. Each engine logs it once. CloudRequestData calls it.
     */
    public function reportDeprecatedProperty(): void
    {
        if ($this->deprecatedPropertyReported || count($this->pipelines) === 0) {
            return;
        }

        $this->deprecatedPropertyReported = true;
        $this->pipelines[0]->log('warning', sprintf(
            Constants::MESSAGE_PROPERTY_DEPRECATED,
            Constants::DEPRECATED_JSON_RESPONSE_PROPERTY,
            Constants::JSON_RESPONSE_PROPERTY
        ));
    }

    /**
     * Generate the Content to send in the POST request. One name under
     * several prefixes is sent once, with the value of the prefix that
     * evidence.md ranks highest, being query, header, cookie, server,
     * fiftyone and location, then any other prefix alphabetically. The
     * groups are added lowest precedence first, so a later value replaces
     * an earlier one, and a replacement by a key other than a query key
     * is raised as a warning.
     *
     * Only the Evidence that usageSharingMayShare allows goes in, being
     * the Evidence that usage sharing shares or that an element in the
     * Pipeline accepts. A header or a 51D_ cookie goes in whether or not the
     * cloud service lists it, because what the service uses changes over
     * time. Constants::HOW_IT_ARRIVED_KEYS go in only where it lists them.
     * The reserved names, and any value under the web request view's key,
     * are left out by addQueryData. The view itself is never in the
     * Evidence values.
     *
     * @return array<string, int|string>
     */
    public function getContent(FlowData $flowData): array
    {
        $queryData = [];

        $evidence = $this->sendableEvidence($flowData);

        // The warning about conflicting Evidence withholds these.
        $before = $this->secretsInFlight;
        $this->secretsInFlight = $this->withheldValues($flowData);
        try {
            // Add the other evidence lowest precedence first.
            $queryData = $this->addQueryData($queryData, $evidence, $this->getSelectedEvidence($evidence, Constants::EVIDENCE_OTHER));
            // Add cookie evidence.
            $queryData = $this->addQueryData($queryData, $evidence, $this->getSelectedEvidence($evidence, Constants::EVIDENCE_COOKIE_PREFIX));
            // Add header evidence.
            $queryData = $this->addQueryData($queryData, $evidence, $this->getSelectedEvidence($evidence, Constants::EVIDENCE_HTTPHEADER_PREFIX));

            // Add query evidence.
            return $this->addQueryData($queryData, $evidence, $this->getSelectedEvidence($evidence, Constants::EVIDENCE_QUERY_PREFIX));
        } finally {
            $this->secretsInFlight = $before;
        }
    }

    /**
     * The Evidence the engine sends, before addQueryData leaves out the
     * reserved names. The Referer header goes as the specification says.
     *
     * @return array<string, mixed>
     */
    private function sendableEvidence(FlowData $flowData): array
    {
        $evidence = [];
        foreach ($flowData->evidence->getAllIncludingUnaccepted() as $key => $value) {
            if (self::usageSharingMayShare($flowData, (string) $key) && $this->isListedWhereItMustBe((string) $key)) {
                $evidence[$key] = self::isNamed(strtolower((string) $key), Constants::REFERER_HEADER_KEY)
                    ? self::withoutQueryOrFragment($value)
                    : $value;
            }
        }

        return $evidence;
    }

    /**
     * The address without its query and fragment.
     *
     * @param mixed $value
     */
    private static function withoutQueryOrFragment($value): string
    {
        $texts = [];
        $list = [$value];
        array_walk_recursive($list, static function ($each) use (&$texts): void {
            if (is_scalar($each) || (is_object($each) && method_exists($each, '__toString'))) {
                $texts[] = (string) $each;
            }
        });
        $text = implode(', ', $texts);

        return substr($text, 0, strcspn($text, '?#'));
    }

    /**
     * The Evidence a result is cached by, being each value the engine sends
     * whose name the cloud service lists or starts with 51D_, and each value
     * whose key the engine's filter accepts. A listed value that is never
     * sent, such as the request path, takes no part. Nor do the sealed Human
     * Confidence and its page.
     *
     * @return array<string, mixed>
     */
    protected function cacheEvidence(FlowData $flowData): array
    {
        // Asks for the evidence keys where the engine doesn't have them yet.
        $filter = $this->getEvidenceKeyFilter();

        return array_filter(
            $this->sendableEvidence($flowData),
            fn ($key): bool => !CloudRequestEvidenceKeyFilter::isRedeemKey((string) $key) &&
                ($this->isCachedBy(self::nameOf((string) $key)) ||
                    $filter->filterEvidenceKey((string) $key)),
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * Whether a value sent under a name, in lower case, is one a result is
     * cached by.
     */
    private function isCachedBy(string $name): bool
    {
        if (in_array($name, Constants::RESERVED_EVIDENCE_SUFFIXES, true) ||
            $name === strtolower(SealedHumanConfidence::PAGE_FIELD)) {
            return false;
        }
        if ($this->listedNames === null) {
            $this->listedNames = array_flip(array_map([self::class, 'nameOf'], $this->evidenceKeys));
        }

        return isset($this->listedNames[$name]) || strncmp($name, '51d_', 4) === 0;
    }

    /**
     * The name of an Evidence key, without its prefix and in lower case.
     */
    private static function nameOf(string $key): string
    {
        $parts = explode(Constants::EVIDENCE_SEPERATOR, strtolower($key), 2);

        return $parts[1] ?? $parts[0];
    }

    /**
     * Whether a key is one the request carries whatever the cloud service
     * lists, or one of Constants::HOW_IT_ARRIVED_KEYS that it does list.
     */
    private function isListedWhereItMustBe(string $key): bool
    {
        $lower = strtolower($key);

        if (!in_array($lower, Constants::HOW_IT_ARRIVED_KEYS, true)) {
            return true;
        }
        if ($this->howItArrivedListed === null) {
            $this->howItArrivedListed = array_intersect(Constants::HOW_IT_ARRIVED_KEYS, array_map('strtolower', $this->evidenceKeys));
        }

        return in_array($lower, $this->howItArrivedListed, true);
    }

    /**
     * Whether the request may carry the Evidence under $key, which it may
     * where usage sharing could share it, whatever the Usage Sharing
     * Element's configuration and whether or not the Pipeline has one, or
     * where an element in the Pipeline accepts it. Keys are compared
     * without regard to letter case.
     *
     * - A header may go, apart from Constants::COOKIE_HEADER_KEY, which
     *   never goes as the whole key or after a dot.
     * - Constants::REQUEST_METHOD_HEADER_KEY never goes, and nor do the keys
     *   in the core package's Constants::EVIDENCE_NEVER_PASSED_ON.
     * - Constants::CREDENTIAL_HEADER_KEYS never go, as the whole key or after
     *   a dot.
     * - A cookie may go where its name starts with 51D_.
     * - A query value may go where its name starts with 51D_ or an element
     *   in the Pipeline accepts it.
     * - The names in Constants::NEVER_SHARED_EVIDENCE_NAMES never go.
     * - The names in Constants::ACCEPTED_ONLY_EVIDENCE_NAMES go only where
     *   an element in the Pipeline accepts the key.
     * - Evidence under any other prefix may go.
     *
     * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/cloud-request-engine.md#processing
     */
    private static function usageSharingMayShare(FlowData $flowData, string $key): bool
    {
        $lower = strtolower($key);
        if (self::isNeverShared($lower)) {
            return false;
        }
        foreach (Constants::ACCEPTED_ONLY_EVIDENCE_NAMES as $name) {
            if (
                self::isNamed($lower, $name) &&
                !$flowData->pipeline->getEvidenceKeyFilter()->filterEvidenceKey($key)
            ) {
                return false;
            }
        }
        if ($lower !== SealedHumanConfidence::EVIDENCE && self::isNamed($lower, SealedHumanConfidence::FIELD)) {
            return false;
        }

        $parts = explode(Constants::EVIDENCE_SEPERATOR, $lower, 2);
        if (count($parts) !== 2) {
            return true;
        }
        [$prefix, $name] = $parts;
        $named51D = strncmp($name, Constants::ANSWER_NAME_START, strlen(Constants::ANSWER_NAME_START)) === 0;
        if ($prefix === Constants::EVIDENCE_COOKIE_PREFIX) {
            return $named51D;
        }
        if ($prefix === Constants::EVIDENCE_QUERY_PREFIX) {
            // The Engine is an element of the Pipeline, so a key the cloud
            // service lists is accepted here too.
            return $named51D ||
                $flowData->pipeline->getEvidenceKeyFilter()->filterEvidenceKey($key);
        }

        return true;
    }

    /**
     * Whether usage sharing leaves out a lower case Evidence key.
     */
    private static function isNeverShared(string $lower): bool
    {
        if (
            self::isNamed($lower, Constants::COOKIE_HEADER_KEY) ||
            $lower === Constants::REQUEST_METHOD_HEADER_KEY ||
            in_array($lower, CoreConstants::EVIDENCE_NEVER_PASSED_ON, true)
        ) {
            return true;
        }
        foreach (array_merge(Constants::CREDENTIAL_HEADER_KEYS, Constants::NEVER_SHARED_EVIDENCE_NAMES) as $name) {
            if (self::isNamed($lower, $name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the request leaves out the Evidence under a key.
     */
    private static function isNeverSent(string $key): bool
    {
        $lower = strtolower($key);
        if (self::isNeverShared($lower)) {
            return true;
        }
        if (strpos($lower, Constants::EVIDENCE_COOKIE_PREFIX . Constants::EVIDENCE_SEPERATOR) === 0) {
            return !CloudRequestEvidenceKeyFilter::isAnswerKey($key);
        }

        return !CloudRequestEvidenceKeyFilter::isRedeemKey($key) && in_array(
            self::nameOf($key),
            array_merge(
                Constants::RESERVED_EVIDENCE_SUFFIXES,
                [SealedHumanConfidence::FIELD, strtolower(SealedHumanConfidence::PAGE_FIELD)]
            ),
            true
        );
    }

    /**
     * Whether a lower case Evidence key is the name given, as the whole key
     * or after a dot.
     */
    private static function isNamed(string $lower, string $name): bool
    {
        return $lower === $name ||
            substr($lower, -strlen($name) - 1) === Constants::EVIDENCE_SEPERATOR . $name;
    }

    /**
     * Add query data to the evidence.
     *
     * @param array<string, string> $queryData The destination Array to add query data to
     * @param array<string, int|string> $allEvidence All evidence in the flow data. This is used to report which evidence keys are conflicting
     * @param array<string, int|string> $evidence Evidence to add to the query Data
     * @return array<string, int|string>
     */
    public function addQueryData(array $queryData, array $allEvidence, array $evidence): array
    {
        foreach ($evidence as $evidenceKey => $evidenceValue) {
            // Split at the first dot only, as the .NET engine does, because
            // some evidence names have dots of their own, for example
            // 'query.id.usage', which is sent as 'id.usage'.
            $evidenceKeyParts = explode(Constants::EVIDENCE_SEPERATOR, $evidenceKey, 2);
            $prefix = strtolower($evidenceKeyParts[0]);
            // end() rather than [1], because a key with no dot at all
            // splits into one part and that part is both the prefix and
            // the name, which is what the .NET engine does with it too. The
            // name keeps the letter case of the key, as .NET sends it.
            $suffix = (string) end($evidenceKeyParts);

            // Evidence never supplies the request's own fields, a value
            // under the web request view's key is never one to send, and the
            // Human Confidence page id is for the browser, under any prefix.
            if (
                strtolower((string) $evidenceKey) === Evidence::HTTP_REQUEST_KEY ||
                in_array(strtolower($suffix), Constants::RESERVED_EVIDENCE_SUFFIXES, true) ||
                strcasecmp($suffix, SealedHumanConfidence::PAGE_FIELD) === 0
            ) {
                continue;
            }

            // Evidence keys ignore letter case, so a name already added in
            // other letters is the same name, and the later, higher
            // precedence value replaces it under its own spelling.
            $existing = null;
            foreach (array_keys($queryData) as $name) {
                if (strcasecmp((string) $name, $suffix) === 0) {
                    $existing = $name;

                    break;
                }
            }

            // Check and add the evidence to the query parameters.
            if ($existing === null) {
                $queryData[$suffix] = $evidenceValue;
            } else {
                // The queryParameter exists already.

                // Get the conflicting Evidence keys and then log a warning that
                // names them, if the evidence prefix is not query. Otherwise, a
                // warning is not needed as query evidence is expected
                // to overwrite any existing evidence with the same suffix.
                if (strcmp($prefix, Constants::EVIDENCE_QUERY_PREFIX) !== 0) {
                    $conflicts = [];

                    foreach (array_keys($allEvidence) as $key) {
                        if (strcasecmp((string) $key, (string) $evidenceKey) !== 0
                            && stripos((string) $key, $suffix) !== false) {
                            $conflicts[] = $key;
                        }
                    }
                    if (count($conflicts) > 0) {
                        // The warning has no value of its own. The License Key
                        // and the values SealedHumanConfidence withholds are
                        // left out of the keys too.
                        trigger_error(
                            $this->hiddenText(array_merge(
                                $this->secretsInFlight,
                                SealedHumanConfidence::valuesUnder($allEvidence)
                            ))->hide(sprintf(Constants::WARNING_MESSAGE, $evidenceKey) . "'" . implode("', '", $conflicts) . "'"),
                            E_USER_WARNING
                        );
                    }
                }

                // Replace the existing field, name and value, so the name
                // sent is the winning key's.
                unset($queryData[$existing]);
                $queryData[$suffix] = $evidenceValue;
            }
        }

        return $queryData;
    }

    /**
     * Get evidence with specified prefix.
     *
     * @param array<string, int|string> $evidence All evidence in the flow data
     * @param string $type Required evidence key prefix
     * @return array<string, int|string>
     */
    public function getSelectedEvidence(array $evidence, string $type): array
    {
        $selectedEvidence = [];
        if (strcmp($type, Constants::EVIDENCE_OTHER) == 0) {
            foreach ($evidence as $key => $value) {
                if (
                    !$this->keyHasPrefix($key, Constants::EVIDENCE_QUERY_PREFIX) &&
                    !$this->keyHasPrefix($key, Constants::EVIDENCE_HTTPHEADER_PREFIX) &&
                    !$this->keyHasPrefix($key, Constants::EVIDENCE_COOKIE_PREFIX)
                ) {
                    $selectedEvidence[$key] = $value;
                }
            }
            // Lowest precedence first, so the value added last wins.
            uksort($selectedEvidence, function ($a, $b): int {
                return self::compareOtherKeys((string) $b, (string) $a);
            });
        } else {
            foreach ($evidence as $key => $value) {
                if ($this->keyHasPrefix($key, $type)) {
                    $selectedEvidence[$key] = $value;
                }
            }
        }

        return $selectedEvidence;
    }

    /**
     * Check that the key of a KeyValuePair has the given prefix.
     *
     * @param string $itemKey Key to check
     * @param string $prefix The prefix to check for
     * @return bool true if the key has the prefix
     */
    public function keyHasPrefix(string $itemKey, string $prefix): bool
    {
        $key = explode(Constants::EVIDENCE_SEPERATOR, $itemKey);

        return strcasecmp($key[0], $prefix) === 0;
    }

    /**
     * Get properties for cloud engines from the cloud service.
     *
     * @return array<string, string|array<string, array<string, bool|string>>>
     * @throws \Exception the error the request for the properties raised,
     *   with the keys masked
     */
    public function getEngineProperties(): array
    {
        try {
            $flowElementProperties = $this->requestEngineProperties();
        } catch (\Throwable $e) {
            $this->propertiesRequestFailed = true;

            throw $e;
        }

        $this->flowElementProperties = $flowElementProperties;
        $this->propertiesLoaded = true;
        $this->propertiesRequestFailed = false;

        return $flowElementProperties;
    }

    /**
     * Asks the cloud service for the accessible properties, keyed by Data
     * Key and then by lower case property name.
     *
     * @return array<string, array<string, array<string, bool|string>>>
     */
    private function requestEngineProperties(): array
    {
        // Get properties for all engines. A license key goes in the body of
        // a POST rather than in the URL, so it stays out of anything that
        // names the URL. A resource key on its own goes in the query string.

        $propertiesURL = $this->baseURL . 'accessibleProperties';

        if ($this->licenseKey === '') {
            $properties = $this->request(
                'GET',
                $propertiesURL . '?resource=' . $this->resourceKey
            );
        } else {
            $credentials = [];
            if ($this->resourceKey !== '') {
                $credentials[Constants::RESOURCE_PARAMETER] = $this->resourceKey;
            }
            $credentials[Constants::LICENSE_PARAMETER] = $this->licenseKey;
            $properties = $this->request(
                'POST',
                $propertiesURL,
                http_build_query($credentials)
            );
        }

        $properties = json_decode($properties, true);

        $properties = $this->lowerCaseArrayKeys($properties);

        $flowElementProperties = [];

        // Change indexes to be by name
        foreach ($properties['products'] as $dataKey => $elementProperties) {
            foreach ($elementProperties['properties'] as $index => $meta) {
                $flowElementProperties[$dataKey][strtolower($meta['name'])] = $meta;
            }
        }

        return $flowElementProperties;
    }

    /**
     * Asks the cloud service for the accessible properties and the
     * accepted Evidence keys. A 4xx answer other than 429 is thrown, as the
     * same keys can never succeed. Any other failure, such as a request that could not be
     * made, a 429 or 5xx answer or an answer that could not be read, is
     * logged as a warning, and the request is made again when the engine is
     * first used. A 429 says the service is limiting requests for now
     * (RFC 6585 section 4), so it passes as a 5xx does.
     *
     * @throws \fiftyone\pipeline\cloudrequestengine\CloudRequestException
     */
    private function discover(): void
    {
        try {
            $this->getEngineProperties();
        } catch (\Throwable $e) {
            $this->deferDiscovery('accessible properties', $e);
        }

        try {
            $this->loadEvidenceKeys();
        } catch (\Throwable $e) {
            $this->deferDiscovery('accepted Evidence keys', $e);
        }
    }

    /**
     * Throws a 4xx answer other than 429 to a discovery request, and warns
     * of any other failure, leaving the request to be made on first use.
     * The warning shows only the last characters of the resource key, as
     * the failure's message can hold the address it was sent to.
     *
     * @throws \fiftyone\pipeline\cloudrequestengine\CloudRequestException
     */
    private function deferDiscovery(string $asked, \Throwable $failure): void
    {
        if (
            $failure instanceof CloudRequestException &&
            $failure->httpStatusCode >= Constants::HTTP_CLIENT_ERROR_MIN &&
            $failure->httpStatusCode < Constants::HTTP_SERVER_ERROR_MIN &&
            $failure->httpStatusCode !== Constants::HTTP_TOO_MANY_REQUESTS
        ) {
            throw $failure;
        }

        $message = $failure->getMessage();
        if ($this->resourceKey !== '') {
            $message = str_replace(
                $this->resourceKey,
                LicenseKey::mask($this->resourceKey),
                $message
            );
        }

        $this->warn(sprintf(
            Constants::MESSAGE_DISCOVERY_DEFERRED,
            $asked,
            $message
        ));
    }

    /**
     * Uses the discovery results getDiscoveryResults() gave, refusing
     * anything else and results made for other keys or another endpoint.
     *
     * @param mixed $results
     * @throws \Exception
     */
    private function useDiscoveryResults($results): void
    {
        if (
            !is_array($results) ||
            !is_string($results['credentials'] ?? null) ||
            !is_array($results['evidenceKeys'] ?? null) ||
            !is_array($results['accessibleProperties'] ?? null)
        ) {
            throw new \Exception(Constants::MESSAGE_DISCOVERY_RESULTS_NOT_A_COPY);
        }
        foreach ($results['evidenceKeys'] as $key) {
            if (!is_string($key)) {
                throw new \Exception(Constants::MESSAGE_DISCOVERY_RESULTS_NOT_A_COPY);
            }
        }
        if (!hash_equals($this->credentialsHash(), $results['credentials'])) {
            throw new \Exception(Constants::MESSAGE_DISCOVERY_RESULTS_OTHER_CREDENTIALS);
        }

        $this->evidenceKeys = array_values($results['evidenceKeys']);
        $this->acceptedKeys = null;
        $this->howItArrivedListed = null;
        $this->listedNames = null;
        $this->evidenceKeysLoaded = true;
        $this->flowElementProperties = $results['accessibleProperties'];
        $this->propertiesLoaded = true;
    }

    /**
     * Stands for the cloud endpoint and the keys in the discovery results,
     * so that results made for others are refused, without holding a key.
     */
    private function credentialsHash(): string
    {
        return hash(
            'sha256',
            $this->baseURL . "\n" . $this->resourceKey . "\n" . $this->licenseKey
        );
    }

    /**
     * Logs a warning through the logger of the first pipeline the engine
     * is in, or once it is added to one.
     */
    private function warn(string $message): void
    {
        if (count($this->pipelines) > 0) {
            $this->pipelines[0]->log('warning', $message);

            return;
        }

        $this->pendingWarnings[] = $message;
    }

    /**
     * Logs each entry of the warnings array in a response as a warning.
     *
     * @param array<string> $warnings
     */
    private function logCloudWarnings(array $warnings): void
    {
        foreach ($warnings as $warning) {
            $this->warn(sprintf(
                Constants::MESSAGE_CLOUD_WARNING,
                $this->maskLicenseKeys((string) $warning)
            ));
        }
    }

    /**
     * The entries of the warnings array in a successful response. Most
     * responses have none, so only one that names the array is decoded.
     *
     * @return array<string>
     */
    private static function warningsIn(string $body): array
    {
        if (stripos($body, '"warnings"') === false) {
            return [];
        }

        $json = json_decode($body, true, 512, JSON_BIGINT_AS_STRING);
        if (!is_array($json) || !isset($json['warnings']) || !is_array($json['warnings'])) {
            return [];
        }

        $warnings = [];
        foreach ($json['warnings'] as $warning) {
            $warnings[] = is_scalar($warning)
                ? (string) $warning
                : (string) json_encode($warning);
        }

        return $warnings;
    }

    /**
     * Fetch the evidence keys the cloud service lists, and give each Pipeline
     * the engine is in an update.
     */
    private function loadEvidenceKeys(): void
    {
        $this->evidenceKeys = $this->getEvidenceKeys();
        $this->acceptedKeys = null;
        $this->howItArrivedListed = null;
        $this->listedNames = null;
        $this->evidenceKeysLoaded = true;
        $this->updatePropertyList();
    }

    /**
     * Internal function for getting evidence keys used by cloud engines.
     *
     * @return array<string> List of keys
     */
    private function getEvidenceKeys(): array
    {
        $evidenceKeyRequest = $this->request('GET', $this->baseURL . 'evidencekeys');

        return json_decode($evidenceKeyRequest, true);
    }

    /**
     * Makes a request to the cloud service, logging each entry of the
     * warnings array in its response as a warning. The cloud service's
     * text can name the license key it was sent, so each of this engine's
     * license keys is masked in the warnings, and in the message and errors
     * of any error the request raises.
     *
     * @throws \Exception the error the request raised, with the keys masked
     */
    private function request(string $type, string $url, ?string $content = null): string
    {
        try {
            try {
                $body = $this->httpClient->makeCloudRequest(
                    $type,
                    $url,
                    $content,
                    $this->cloudRequestOrigin
                );
            } catch (CloudRequestException $e) {
                $this->logCloudWarnings($e->warnings);

                throw $e;
            }
            $this->logCloudWarnings(self::warningsIn($body));

            // The key is hidden in the whole answer, and the values that the
            // log entries of the request withhold are withheld in the reasons.
            if (implode('', $this->secretsInFlight) !== '') {
                $body = SealedHumanConfidence::hideInNullReasons($body, $this->hiddenText($this->secretsInFlight));
            }

            return $this->hideLicenseKeysInAnswer($body);
        } catch (\Throwable $e) {
            $hidden = $this->hiddenText($this->secretsInFlight);
            if ($e instanceof CloudRequestException) {
                $e->errors = $hidden->hideInArray($e->errors);
                $e->warnings = $hidden->hideInArray($e->warnings);
                $e->responseHeaders = $hidden->keysOnly()->hideInArray($e->responseHeaders);
                $hidden->cleanTrace($e);
            }

            // An exception of the site's own client or logger is thrown again
            // with its message and its stack trace hidden, and with everything
            // else in it as it was.
            $finished = false;
            $hidden->clean($e, $finished);
            if ($finished) {
                self::$lastSearched = [$hidden, $e->getMessage()];
            }

            throw $e;
        }
    }

    /**
     * The text with this engine's License Key hidden, and each of several
     * keys joined in it. Every humanconfidence and transaction of the request
     * being processed, under any key, is withheld.
     *
     * Each is replaced whole, however the text writes it, and so is a key the
     * HTTP client masked to its last characters. A run of 12 or more
     * characters taken from one of them is replaced too, in any letter case,
     * as {@see HiddenText} finds it.
     *
     * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/features/human-confidence.md#what-a-package-never-exposes
     */
    private function maskLicenseKeys(string $text): string
    {
        return $this->hiddenText($this->secretsInFlight)->hide($text);
    }

    /**
     * Leaves the License Key, and the values of the request being made, out
     * of what var_dump() and print_r() show.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        $shown = get_object_vars($this);
        $shown['licenseKey'] = $this->licenseKey === '' ? '' : '(hidden)';
        unset($shown['secretsInFlight']);

        return $shown;
    }

    /**
     * The names of the fields to serialize. A cache keeps the values of a
     * result, so while the set method of an engine's cache runs, the keys this
     * engine was built with and what belongs to one request are left out. At
     * any other time every field is kept. The method has no return type, so
     * that a subclass can declare its own without one.
     *
     * @return array<string>
     */
    public function __sleep()
    {
        $fields = array_keys((array) $this);
        // An older version of the engines package has no isWritingToCache().
        if (!method_exists($this, 'isWritingToCache') || !self::isWritingToCache()) {
            return $fields;
        }
        $private = "\0" . self::class . "\0";

        return array_values(array_diff($fields, ['resourceKey', 'licenseKey',
            $private . 'secretsInFlight', $private . 'evidenceKeysFailure']));
    }

    /**
     * What leaves the License Key of each Cloud Request Engine in the
     * Pipeline, and the other values given, out of a text. Each engine's
     * License Key is found before the values.
     *
     * @param array<string> $values
     */
    private function hiddenText(array $values): HiddenText
    {
        $licenseKeys = HiddenText::licenseKeys($this->licenseKey);
        foreach ($this->pipelines as $pipeline) {
            foreach ($pipeline->flowElements as $element) {
                if ($element instanceof self && $element !== $this) {
                    $licenseKeys = array_merge($licenseKeys, HiddenText::licenseKeys($element->licenseKey));
                }
            }
        }

        return SealedHumanConfidence::hiddenText($values, $licenseKeys);
    }

    /**
     * The JSON answer with the License Key, and each key of several, left
     * out of every string in it, member names included, at any depth and in
     * any letter case. A string or a number with nothing left out stays as the
     * cloud service sent it.
     *
     * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/features/human-confidence.md
     */
    private function hideLicenseKeysInAnswer(string $json): string
    {
        return (new HiddenText(HiddenText::licenseKeys($this->licenseKey)))->hideInJson($json);
    }

    /**
     * Internal helper method to lowercase keys returned from the
     * cloud service.
     *
     * @param array<int|string, array<string, mixed>|string> $arr
     * @return array<int|string, array<string, mixed>|string>
     */
    private function lowerCaseArrayKeys(array $arr): array
    {
        return array_map(function ($item) {
            if (is_array($item)) {
                $item = $this->lowerCaseArrayKeys($item);
            }

            return $item;
        }, array_change_key_case($arr));
    }

    /**
     * Compares the requested properties with an answer and logs, once, the
     * names the answer left out. The cloud service drops a property the keys
     * do not cover without naming it, so only the engine can notice. A
     * property present but null counts as answered, because its nullreason
     * says why it has no value. The answer cannot change while the keys and
     * the list stay the same, so one comparison is enough.
     */
    private function reportPropertiesNotCovered(FlowData $flowData, string $result): void
    {
        if ($this->notCoveredReported || count($this->requestedProperties) === 0) {
            return;
        }

        $answer = json_decode($result, true);
        if (!is_array($answer)) {
            return;
        }

        $this->notCoveredReported = true;

        // The cloud service lower-cases the names in its answer.
        $answer = array_change_key_case($answer);
        $notCovered = [];
        foreach ($this->requestedProperties as $name) {
            $parts = explode(Constants::EVIDENCE_SEPERATOR, strtolower($name), 2);
            $section = $answer[$parts[0]] ?? null;
            if (
                count($parts) < 2 ||
                !is_array($section) ||
                !array_key_exists($parts[1], array_change_key_case($section))
            ) {
                $notCovered[] = $name;
            }
        }

        // Without a license key, a property no licence grants is answered
        // as null with its reason, so a name left out is not a property.
        if (count($notCovered) > 0) {
            $flowData->pipeline->log('warning', sprintf(
                $this->licenseKey === ''
                    ? Constants::MESSAGE_NOT_PROPERTIES
                    : Constants::MESSAGE_PROPERTIES_NOT_COVERED,
                implode(', ', $notCovered)
            ));
        }
    }

    /**
     * The address of the cloud service, ending with a slash. The
     * cloudEndPoint setting comes first, then the
     * _51DEGREES_CLOUD_ENDPOINT environment variable, then the deprecated
     * FOD_CLOUD_API_URL, then the default. A value that is absent, empty or
     * only whitespace counts as blank and passes to the next, and any other
     * value is used as given.
     *
     * @param string|null $setting The cloudEndPoint setting
     * @param bool $fromOldVariable Set when the address came from the
     *   deprecated variable, so its use can be reported
     */
    private static function cloudAddress(?string $setting, bool &$fromOldVariable): string
    {
        $address = $setting ?? '';
        if (trim($address) === '') {
            $address = (string) getenv(Constants::CLOUD_ENDPOINT_VARIABLE);
        }
        if (trim($address) === '') {
            $address = (string) getenv(Constants::FOD_CLOUD_API_URL);
            $fromOldVariable = trim($address) !== '';
        }
        if (trim($address) === '') {
            $address = Constants::BASE_URL_DEFAULT;
        }

        return substr($address, -1) === '/' ? $address : $address . '/';
    }

    /**
     * A key setting as given, or empty when it is absent, empty or only
     * whitespace, which all count as absent.
     *
     * @param mixed $value
     */
    private static function keySetting($value): string
    {
        $key = (string) ($value ?? '');

        return trim($key) === '' ? '' : $key;
    }

    /**
     * The timeoutSeconds setting in seconds, or null when it is absent or
     * empty.
     *
     * @param mixed $value
     * @throws \InvalidArgumentException when the value is not a number
     *   greater than 0
     */
    private static function timeoutSetting($value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_numeric($value) || (float) $value <= 0) {
            throw new \InvalidArgumentException(sprintf(
                Constants::MESSAGE_TIMEOUT_NOT_POSITIVE,
                var_export($value, true)
            ));
        }

        return (float) $value;
    }

    /**
     * The requested properties setting as trimmed names, leaving out empty
     * ones.
     *
     * @param null|array<string>|string $value an array of names or one comma separated string
     * @return array<string>
     */
    private static function propertyNames($value): array
    {
        if ($value === null) {
            return [];
        }
        $names = [];
        foreach (is_string($value) ? explode(',', $value) : $value as $name) {
            $name = trim((string) $name);
            if ($name !== '') {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * Refuses the two combinations the cloud service refuses on every
     * request, so a deployment sees one error when the engine is built
     * rather than a failure on each request.
     */
    private function refuseInvalidCredentials(): void
    {
        if ($this->resourceKey === '' && $this->licenseKey === '') {
            throw new \Exception(Constants::MESSAGE_NO_CREDENTIAL);
        }
        if ($this->resourceKey === '' && count($this->requestedProperties) === 0) {
            throw new \Exception(Constants::MESSAGE_LICENSE_KEY_NEEDS_PROPERTIES);
        }
    }

    /**
     * Compares two Evidence keys that are not query, header or cookie
     * Evidence by precedence. server, fiftyone and location come first, in
     * the order evidence.md lists them, then any other prefix
     * alphabetically, all ignoring letter case.
     *
     * @param string $a the first Evidence key
     * @param string $b the second Evidence key
     * @return int negative where $a has the higher precedence
     */
    private static function compareOtherKeys(string $a, string $b): int
    {
        $prefixA = strtolower(explode(Constants::EVIDENCE_SEPERATOR, $a, 2)[0]);
        $prefixB = strtolower(explode(Constants::EVIDENCE_SEPERATOR, $b, 2)[0]);
        $byRank = self::otherPrefixRank($prefixA) - self::otherPrefixRank($prefixB);
        if ($byRank !== 0) {
            return $byRank;
        }
        $byPrefix = strcmp($prefixA, $prefixB);
        if ($byPrefix !== 0) {
            return $byPrefix;
        }

        return strcasecmp($a, $b);
    }

    /**
     * The rank of a lower case prefix that is not query, header or cookie,
     * where a lower rank wins.
     *
     * @param string $prefix the prefix in lower case
     * @return int the rank
     */
    private static function otherPrefixRank(string $prefix): int
    {
        $rank = array_search($prefix, Constants::OTHER_PREFIX_PRECEDENCE, true);

        return $rank === false
            ? count(Constants::OTHER_PREFIX_PRECEDENCE)
            : (int) $rank;
    }
}
