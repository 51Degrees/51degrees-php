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

namespace fiftyone\pipeline\agentsignature;

use fiftyone\pipeline\agentsignature\Http\CurlHttpClient;
use fiftyone\pipeline\agentsignature\Http\HttpClient;
use fiftyone\pipeline\agentsignature\Keys\AddressCheck;
use fiftyone\pipeline\agentsignature\Keys\AgentCard;
use fiftyone\pipeline\agentsignature\Keys\CardRegistry;
use fiftyone\pipeline\agentsignature\Keys\DirectoryCache;
use fiftyone\pipeline\agentsignature\Keys\DirectoryFetcher;
use fiftyone\pipeline\agentsignature\Parsing\SfItem;
use fiftyone\pipeline\agentsignature\Parsing\SignatureAgentEntry;
use fiftyone\pipeline\agentsignature\Parsing\SignatureCandidate;
use fiftyone\pipeline\agentsignature\Parsing\StructuredFieldParser;
use fiftyone\pipeline\agentsignature\Parsing\StructuredFieldSerializer;
use fiftyone\pipeline\agentsignature\Verification\RequestScheme;
use fiftyone\pipeline\agentsignature\Verification\SignatureBase;
use fiftyone\pipeline\agentsignature\Verification\SignatureVerifier;
use fiftyone\pipeline\core\AspectPropertyValue;
use fiftyone\pipeline\core\BasicListEvidenceKeyFilter;
use fiftyone\pipeline\core\EvidenceKeyFilter;
use fiftyone\pipeline\core\FlowData;
use fiftyone\pipeline\core\FlowElement;
use fiftyone\pipeline\core\Pipeline;

/**
 * Reads the Signature, Signature-Input and Signature-Agent headers that an
 * automated agent sends under the IETF Web Bot Auth protocol, checks the
 * signature against a key the agent publishes, and reports what it proves
 * in the agent-signature data.
 *
 * The element writes only its own data.
 *
 * Settings, by name in any letter case, where periods are whole
 * milliseconds: CacheSize, CacheLifetime, NegativeCacheLifetime,
 * WaitBudget, FetchTimeout, ClockSkew, MaxLifetime, Registry (an address
 * or a list of them), AllowLegacySignatureAgent, AllowInlineDirectory,
 * TrustForwardedEvidence, FixedScheme (http or https, the scheme every
 * request to the site has), MaxResponseBytes and LookupPhpPath (the PHP
 * command-line binary the element's own client looks names up with), and
 * in code HttpClient (an
 * HttpClient), Clock (a callable giving the time in seconds) and Cache (a
 * PSR-16 cache). AgentSignatureElementBuilder sets each of them.
 *
 * Key directories are cached for as long as the element is in use. PHP
 * keeps nothing between requests, so where the Pipeline is built on every
 * request, every request fetches the directory again, unless a PSR-16
 * cache is supplied, which keeps them between requests. A request waits for
 * a fetch for the wait budget, and a fetch that has not finished then is
 * carried on by the next request that uses the same element. Each registry
 * and its cards are kept for an hour in the same way, and one that cannot
 * be fetched is tried again after it. Only the card Properties are affected.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md
 */
class AgentSignatureElement extends FlowElement
{
    private const SETTINGS = [
        'cachesize', 'cachelifetime', 'negativecachelifetime', 'waitbudget',
        'fetchtimeout', 'clockskew', 'maxlifetime', 'registry',
        'allowlegacysignatureagent', 'allowinlinedirectory',
        'trustforwardedevidence', 'fixedscheme', 'maxresponsebytes', 'lookupphppath',
        'httpclient', 'clock', 'cache',
    ];

    private const ACCEPTED_HEADERS = [
        Constants::SIGNATURE,
        Constants::SIGNATURE_INPUT,
        Constants::SIGNATURE_AGENT,
        Constants::HOST,
        Constants::PROTOCOL,
    ];

    public string $dataKey = Constants::ELEMENT_DATA_KEY;

    private bool $trustForwardedEvidence;
    private ?string $fixedScheme;
    private bool $allowLegacySignatureAgent;
    private bool $allowInlineDirectory;
    private int $clockSkewMs;
    private int $maxLifetimeMs;
    private int $waitBudgetMs;

    /**
     * The hrtime, in nanoseconds, at which the wait budget of the request
     * being processed ends, which its directory and card waits share.
     */
    private ?int $waitEnd = null;

    private EvidenceKeyFilter $evidenceKeyFilter;

    /** @var array<CardRegistry> */
    private array $registries;
    /** @var callable(): float */
    private $clock;
    private DirectoryCache $cache;
    private DirectoryFetcher $fetcher;

    /** @var array<string> Registries named in the settings that are not read */
    private array $ignoredRegistries = [];
    /** @var array<string, bool> */
    private array $sharedSecretKeysLogged = [];
    /** When the first of those key ids was added, from hrtime in nanoseconds */
    private int $sharedSecretKeysSince = 0;
    /** @var array<string, bool> */
    private array $pendingLogged = [];
    /** When the first of those directories was added, from hrtime in nanoseconds */
    private int $pendingSince = 0;
    /** @var array<int|string, null|array<string, Parsing\SfMember>> The dictionary read from each header of the request in hand, by the header's text */
    private array $dictionaries = [];
    /** Makes the texts of the log entries about a request */
    private LogTexts $texts;
    /** @var null|false|string The scheme of the request in hand, false until it is needed */
    private $scheme = false;
    /** @var array<string, string> Each covered header of the request in hand without the space around it, by its name */
    private array $trimmed = [];
    /** @var null|false|string The authority of the request in hand, false until it is needed */
    private $authority = false;
    /** @var null|array<string, AspectPropertyValue> */
    private static ?array $absent = null;
    /** @var null|array<string, AspectPropertyValue> */
    private static ?array $passedOn = null;

    /**
     * @param array<string, mixed> $settings the settings above, by name in
     *   any letter case
     * @throws \InvalidArgumentException a setting is not one the element
     *   has, or its value is out of range
     */
    public function __construct(array $settings = [])
    {
        parent::__construct();

        $values = [];
        foreach ($settings as $name => $value) {
            $lower = strtolower((string) $name);
            if (!in_array($lower, self::SETTINGS, true)) {
                throw new \InvalidArgumentException(sprintf(
                    Messages::SETTING_UNKNOWN,
                    $name,
                    'CacheSize, CacheLifetime, NegativeCacheLifetime, WaitBudget, FetchTimeout, ' .
                        'ClockSkew, MaxLifetime, Registry, AllowLegacySignatureAgent, ' .
                        'AllowInlineDirectory, TrustForwardedEvidence, FixedScheme, MaxResponseBytes, LookupPhpPath, ' .
                        'HttpClient, Clock and Cache'
                ));
            }
            $values[$lower] = $value;
        }

        $cacheSize = self::count($values, 'cachesize', 'CacheSize', Constants::DEFAULT_CACHE_SIZE);
        $cacheLifetime = self::period($values, 'cachelifetime', 'CacheLifetime', Constants::DEFAULT_CACHE_LIFETIME_MS);
        $negativeLifetime = self::period($values, 'negativecachelifetime', 'NegativeCacheLifetime', Constants::DEFAULT_NEGATIVE_CACHE_LIFETIME_MS);
        $this->waitBudgetMs = self::period($values, 'waitbudget', 'WaitBudget', Constants::DEFAULT_WAIT_BUDGET_MS);
        $fetchTimeout = self::period($values, 'fetchtimeout', 'FetchTimeout', Constants::DEFAULT_FETCH_TIMEOUT_MS);
        $this->clockSkewMs = self::period($values, 'clockskew', 'ClockSkew', Constants::DEFAULT_CLOCK_SKEW_MS);
        $this->maxLifetimeMs = self::period($values, 'maxlifetime', 'MaxLifetime', Constants::DEFAULT_MAX_LIFETIME_MS);
        $maxResponseBytes = self::count($values, 'maxresponsebytes', 'MaxResponseBytes', Constants::DEFAULT_MAX_RESPONSE_BYTES);
        $this->allowLegacySignatureAgent = self::flag($values, 'allowlegacysignatureagent', 'AllowLegacySignatureAgent', Constants::DEFAULT_ALLOW_LEGACY_SIGNATURE_AGENT);
        $this->allowInlineDirectory = self::flag($values, 'allowinlinedirectory', 'AllowInlineDirectory', Constants::DEFAULT_ALLOW_INLINE_DIRECTORY);
        $this->trustForwardedEvidence = self::flag($values, 'trustforwardedevidence', 'TrustForwardedEvidence', Constants::DEFAULT_TRUST_FORWARDED_EVIDENCE);

        $fixedScheme = $values['fixedscheme'] ?? null;
        if (!in_array($fixedScheme, [null, 'http', 'https'], true)) {
            throw new \InvalidArgumentException(sprintf(Messages::SETTING_TYPE, 'FixedScheme', 'http or https, in lower case'));
        }
        $this->fixedScheme = $fixedScheme;

        $lookupPhpPath = $values['lookupphppath'] ?? null;
        if ($lookupPhpPath !== null && !is_string($lookupPhpPath)) {
            throw new \InvalidArgumentException(sprintf(Messages::SETTING_TYPE, 'LookupPhpPath', 'the path of a PHP command-line binary'));
        }
        $lookupCommand = CurlHttpClient::lookupCommand($lookupPhpPath);
        if ($lookupPhpPath !== null && $lookupCommand === false) {
            throw new \InvalidArgumentException(sprintf(Messages::SETTING_TYPE, 'LookupPhpPath', 'the path of a PHP command-line binary that can be run'));
        }
        $client = $values['httpclient'] ?? new CurlHttpClient(null, null, null, $lookupCommand);
        if (!$client instanceof HttpClient) {
            throw new \InvalidArgumentException(sprintf(Messages::SETTING_TYPE, 'HttpClient', 'an ' . HttpClient::class));
        }
        $clock = $values['clock'] ?? static fn (): float => microtime(true);
        if (!is_callable($clock)) {
            throw new \InvalidArgumentException(sprintf(Messages::SETTING_TYPE, 'Clock', 'a callable that gives the time in seconds'));
        }
        $this->clock = static fn (): float => (float) $clock();
        $shared = $values['cache'] ?? null;
        if ($shared !== null && !$shared instanceof \Psr\SimpleCache\CacheInterface) {
            throw new \InvalidArgumentException(sprintf(Messages::SETTING_TYPE, 'Cache', 'a PSR-16 cache, a Psr\\SimpleCache\\CacheInterface'));
        }

        $registries = $values['registry'] ?? [];
        if (is_string($registries)) {
            $registries = array_values(array_filter(array_map('trim', explode(',', $registries)), static fn (string $value): bool => $value !== ''));
        }
        if (!is_array($registries)) {
            throw new \InvalidArgumentException(sprintf(Messages::SETTING_TYPE, 'Registry', 'an address or a list of addresses'));
        }
        // One that is given twice is read once.
        $registryUrls = [];
        foreach ($registries as $registry) {
            if (is_string($registry) && AddressCheck::isSafe($registry)) {
                $registryUrls[$registry] = $registry;
            } else {
                $this->ignoredRegistries[] = is_string($registry) ? $registry : gettype($registry);
            }
        }

        $log = fn (string $level, string $message) => $this->log($level, $message);
        $this->texts = new LogTexts();
        $this->fetcher = new DirectoryFetcher($this->clock, $log, $shared, texts: $this->texts);
        $this->cache = new DirectoryCache(
            $this->fetcher,
            $client,
            $cacheSize,
            $cacheLifetime,
            $negativeLifetime,
            $this->waitBudgetMs,
            $fetchTimeout,
            $maxResponseBytes,
            '51Degrees-Pipeline-AgentSignature/4',
            $shared
        );
        // Remembers the cards it warned of apart from what a request names.
        $cardFetcher = new DirectoryFetcher($this->clock, $log, $shared, DirectoryFetcher::WARNED_REGISTRY_CARDS);
        $this->registries = array_map(fn (string $url): CardRegistry => new CardRegistry($url, $cardFetcher, $this->cache, $log), array_values($registryUrls));

        $keys = [];
        foreach (self::ACCEPTED_HEADERS as $name) {
            $keys[] = 'header.' . $name;
        }
        foreach ([Constants::REQUEST_METHOD, Constants::REQUEST_PATH, Constants::REQUEST_QUERY] as $name) {
            $keys[] = 'server.' . $name;
        }
        // The query keys are accepted and not listed, as a front server sends
        // the header and never has to learn the query form.
        $unlisted = [];
        // Where forwarded Evidence is not trusted, two of them only say
        // whether a signature was passed on.
        $passedOn = ['query.' . Constants::SIGNATURE, 'query.' . Constants::SIGNATURE_INPUT];
        if ($this->trustForwardedEvidence) {
            $passedOn = [];
            foreach (array_merge(self::ACCEPTED_HEADERS, [Constants::REQUEST_METHOD, Constants::REQUEST_PATH, Constants::REQUEST_QUERY]) as $name) {
                $unlisted[] = 'query.' . $name;
            }
        }
        // What settles the scheme describes how the request reached this
        // server, so it is not listed either. Vary names the gateway's headers
        // where they count. With a fixed scheme none is read.
        $isSchemeRead = $this->fixedScheme === null;
        if ($isSchemeRead) {
            array_push($unlisted, RequestScheme::CONNECTION_KEY, ...RequestScheme::GATEWAY_KEYS);
        }
        $this->evidenceKeyFilter = new BasicListEvidenceKeyFilter(
            $keys,
            array_merge($unlisted, $passedOn),
            $isSchemeRead && $this->trustForwardedEvidence ? RequestScheme::GATEWAY_KEYS : []
        );
        // A core from another release can ignore the unlisted keys, and what
        // they hold would then not be read. A signature that was passed on is
        // then reported as none, which needs no refusal.
        foreach ($unlisted as $key) {
            if (!$this->evidenceKeyFilter->filterEvidenceKey($key)) {
                throw new \LogicException(Messages::CORE_VERSION);
            }
        }

        foreach (self::PROPERTIES as $name => $type) {
            $this->properties[strtolower($name)] = [
                'name' => $name,
                'type' => $type,
                'category' => 'Agent Signature',
                'available' => true,
                'isList' => false,
            ];
        }
    }

    private const PROPERTIES = [
        'AgentSignature' => 'String',
        'AgentSignatureReason' => 'String',
        'AgentSignatureAgent' => 'String',
        'AgentSignatureKeyId' => 'String',
        'AgentSignatureAlgorithm' => 'String',
        'AgentSignatureCreated' => 'DateTime',
        'AgentSignatureExpires' => 'DateTime',
        'AgentSignatureNonce' => 'String',
        'AgentSignaturePurpose' => 'String',
        'AgentSignatureName' => 'String',
        'AgentSignatureProductToken' => 'String',
        'AgentSignatureCardUrl' => 'String',
    ];

    public function getEvidenceKeyFilter(): EvidenceKeyFilter
    {
        return $this->evidenceKeyFilter;
    }

    /**
     * How many key directory fetches the element has started.
     */
    public function fetchCount(): int
    {
        return $this->cache->fetchCount();
    }

    /**
     * How many key directory fetches the element holds unfinished.
     */
    public function unfinishedFetchCount(): int
    {
        return $this->cache->unfinishedCount();
    }

    /**
     * Ends every fetch that has not finished. Pipeline::close calls it. An
     * element that is used again afterwards starts the fetches it needs.
     */
    public function close(): void
    {
        $this->cache->close();
        foreach ($this->registries as $registry) {
            $registry->close();
        }
    }

    public function onRegistration(Pipeline $pipeline): void
    {
        foreach ($this->ignoredRegistries as $registry) {
            self::write($pipeline, 'warning', sprintf(Messages::LOG_REGISTRY_IGNORED, Messages::loggable(AddressCheck::shown($registry))));
        }
    }

    public function processInternal(FlowData $flowData): void
    {
        $this->endExpiredFetches();
        $this->scheme = false;
        $this->authority = false;
        // Nearly every request has no signature, so that is tested before
        // anything is parsed, and answered from values made once.
        $prefix = 'header.';
        if ($this->trustForwardedEvidence &&
            (self::signatureHeader($flowData, 'query.' . Constants::SIGNATURE) !== null ||
                self::signatureHeader($flowData, 'query.' . Constants::SIGNATURE_INPUT) !== null)) {
            $prefix = 'query.';
        }
        $signature = self::signatureHeader($flowData, $prefix . Constants::SIGNATURE);
        $input = self::signatureHeader($flowData, $prefix . Constants::SIGNATURE_INPUT);
        if ($signature === null && $input === null) {
            // Where forwarded Evidence is trusted, one that was passed on has
            // been found above and is checked below.
            $flowData->setElementData(new AgentSignatureData(
                $this,
                self::wasPassedOn($flowData) ? self::passedOn() : self::absent()
            ));

            return;
        }

        $this->texts->begin($flowData);
        try {
            $outcome = $this->evaluate($flowData, $prefix, $signature, $input);
        } finally {
            $this->texts->end();
            $this->dictionaries = [];
            $this->trimmed = [];
            $this->authority = false;
        }
        $flowData->setElementData(new AgentSignatureData($this, self::values($outcome)));
    }

    private function evaluate(FlowData $flowData, string $prefix, ?string $signatureHeader, ?string $inputHeader): AgentSignatureOutcome
    {
        $outcome = new AgentSignatureOutcome();
        $input = $inputHeader === null ? null : $this->dictionary($inputHeader);
        $signature = $signatureHeader === null || $input === null
            ? null
            : $this->dictionary($signatureHeader);
        if ($input === null || $signature === null) {
            return $outcome->fail(Constants::STATUS_INVALID, Constants::REASON_MALFORMED, Messages::NO_VALUE_MALFORMED);
        }
        $candidates = SignatureCandidate::build($input, $signature);
        if ($candidates === null) {
            return $outcome->fail(Constants::STATUS_INVALID, Constants::REASON_MALFORMED, Messages::NO_VALUE_MALFORMED);
        }

        $agents = null;
        $agentHeader = self::signatureHeader($flowData, $prefix . Constants::SIGNATURE_AGENT);
        if ($agentHeader !== null) {
            $agents = SignatureAgentEntry::parse($agentHeader, $this->allowLegacySignatureAgent, fn (string $header): ?array => $this->dictionary($header));
            if ($agents === null) {
                return $outcome->fail(Constants::STATUS_INVALID, Constants::REASON_MALFORMED, Messages::NO_VALUE_MALFORMED);
            }
            if ($agents !== []) {
                $outcome->agent = $agents[0]->value;
            }
        }

        // Each signature tagged web-bot-auth is checked on its own, up to a
        // bound. The first that verifies answers, and otherwise the first
        // tagged signature's outcome is reported.
        // The request waits for one wait budget in all, across every
        // signature, directory, and card, counted from here.
        $this->waitEnd = hrtime(true) + $this->waitBudgetMs * 1000000;
        $first = null;
        $checked = 0;
        foreach ($candidates as $candidate) {
            if (!$candidate->webBotAuth) {
                continue;
            }
            if ($checked >= Constants::MAX_SIGNATURES_CHECKED) {
                break;
            }
            ++$checked;
            $attempt = new AgentSignatureOutcome();
            $attempt->agent = $outcome->agent;
            $result = $this->evaluateCandidate($flowData, $prefix, $candidate, $agents ?? [], $attempt);
            if ($result->status === Constants::STATUS_VERIFIED) {
                return $this->withRegistryCard($result);
            }
            $first = $first ?? $result;
        }
        if ($first !== null) {
            return $this->withRegistryCard($first);
        }

        return $outcome->fail(Constants::STATUS_INVALID, Constants::REASON_TAG_MISMATCH, Messages::NO_VALUE_WRONG_TAG);
    }

    /**
     * @param array<SignatureAgentEntry> $agents
     */
    private function evaluateCandidate(FlowData $flowData, string $prefix, SignatureCandidate $candidate, array $agents, AgentSignatureOutcome $outcome): AgentSignatureOutcome
    {
        $outcome->keyId = $candidate->keyId;
        $outcome->nonce = $candidate->nonce;
        $outcome->algorithm = $candidate->algorithm;

        if (SignatureBase::hasRepeatedIdentifier($candidate->coveredComponents)) {
            return $outcome->fail(Constants::STATUS_INVALID, Constants::REASON_MALFORMED, Messages::NO_VALUE_MALFORMED);
        }
        foreach (['created', 'expires'] as $name) {
            $time = $candidate->{$name};
            if ($time !== null) {
                if ($time < Constants::MIN_UNIX_SECONDS || $time > Constants::MAX_UNIX_SECONDS) {
                    return $outcome->fail(Constants::STATUS_INVALID, Constants::REASON_MALFORMED, Messages::NO_VALUE_MALFORMED);
                }
                $outcome->{$name} = $time;
            }
        }
        if ($candidate->created === null || $candidate->expires === null ||
            $candidate->keyId === null || $candidate->keyId === '') {
            return $outcome->fail(Constants::STATUS_INVALID, Constants::REASON_MISSING_PARAMETER, Messages::NO_VALUE_NOT_SENT);
        }
        $timeFailure = $this->checkTimes($candidate->created, $candidate->expires);
        if ($timeFailure !== null) {
            return $outcome->fail(Constants::STATUS_INVALID, $timeFailure, Messages::NO_VALUE_NOT_SENT);
        }
        $agent = self::findAgent($candidate, $agents);
        if ($agent === null) {
            return $outcome->fail(Constants::STATUS_UNVERIFIED, Constants::REASON_NO_AGENT, Messages::NO_VALUE_NO_AGENT);
        }
        $outcome->agent = $agent->value;
        // A card in a registry could describe an agent whose keys are
        // published, so the registries that are due are read from here on.
        if ($agent->inlineDirectory === null && $agent->type !== Constants::AGENT_TYPE_CIMD) {
            foreach ($this->registries as $registry) {
                $registry->startIfDue();
            }
        }
        if ($agent->inlineDirectory !== null && !$this->allowInlineDirectory) {
            return $outcome->fail(Constants::STATUS_UNVERIFIED, Constants::REASON_INLINE_DIRECTORY, Messages::NO_VALUE_INLINE_DIRECTORY);
        }
        if (!self::coversTheRequest($candidate)) {
            return $outcome->fail(Constants::STATUS_INVALID, Constants::REASON_UNBOUND_SIGNATURE, Messages::NO_VALUE_UNBOUND);
        }
        $base = null;
        $built = $this->buildBase($flowData, $prefix, $candidate, '', $base);
        if ($built === SignatureBase::TOO_LARGE) {
            return $outcome->fail(Constants::STATUS_UNVERIFIED, Constants::REASON_BASE_TOO_LARGE, Messages::NO_VALUE_NOT_SENT);
        }
        if ($built !== SignatureBase::BUILT) {
            return $outcome->fail(Constants::STATUS_UNVERIFIED, Constants::REASON_COMPONENT_UNAVAILABLE, Messages::NO_VALUE_NOT_SENT);
        }

        $entry = $this->cache->lookup($agent, $this->waitEnd);
        if ($entry === null) {
            if ($this->cache->lastLookupRefused()) {
                $this->log('debug', sprintf(Messages::LOG_FETCH_LIMIT, $this->texts->text((string) $agent->keyUrl)->loggable(), Constants::MAX_UNFINISHED_FETCHES));
            } else {
                $this->logPending((string) $agent->keyUrl);
            }

            return $outcome->fail(Constants::STATUS_TIMEOUT, Constants::REASON_DIRECTORY_PENDING, Messages::NO_VALUE_NOT_SENT);
        }
        if (!$entry->success || $entry->directory === null) {
            return $outcome->fail(Constants::STATUS_UNVERIFIED, Constants::REASON_DIRECTORY_UNAVAILABLE, Messages::NO_VALUE_NOT_SENT);
        }
        $outcome->directoryWasRead = true;
        $outcome->purpose = $entry->directory->purpose;
        if ($entry->card !== null) {
            $this->applyCard($outcome, $entry->card);
        } else {
            $outcome->cardKeyUrl = $agent->keyUrl;
        }

        $key = $entry->directory->findKey($candidate->keyId);
        if ($key === null) {
            return $outcome->fail(Constants::STATUS_INVALID, Constants::REASON_UNKNOWN_KEY, Messages::NO_VALUE_NOT_SENT);
        }
        if (!$key->isValidAt($candidate->created)) {
            return $outcome->fail(Constants::STATUS_INVALID, Constants::REASON_KEY_EXPIRED, Messages::NO_VALUE_NOT_SENT);
        }
        [$algorithm, $supported] = SignatureVerifier::resolveAlgorithm($key, $candidate->algorithm);
        $outcome->algorithm = $algorithm;
        if (!$supported) {
            $this->reportUnsupportedAlgorithm($algorithm, $candidate->keyId);

            return $outcome->fail(Constants::STATUS_UNVERIFIED, Constants::REASON_UNSUPPORTED_ALGORITHM, Messages::NO_VALUE_NOT_SENT);
        }
        if (!SignatureVerifier::verify($algorithm, $key, (string) $base, $candidate->signature)) {
            // The specification's rules for rebuilding the signature base
            // give the reason.
            if (self::isTargetUriOpen($flowData, $prefix, $candidate) &&
                ($this->buildBase($flowData, $prefix, $candidate, '?', $base) !== SignatureBase::BUILT ||
                    SignatureVerifier::verify($algorithm, $key, (string) $base, $candidate->signature))) {
                return $outcome->fail(Constants::STATUS_UNVERIFIED, Constants::REASON_COMPONENT_UNAVAILABLE, Messages::NO_VALUE_NOT_SENT);
            }

            return $outcome->fail(Constants::STATUS_INVALID, Constants::REASON_SIGNATURE_MISMATCH, Messages::NO_VALUE_NOT_SENT);
        }
        $outcome->status = Constants::STATUS_VERIFIED;
        $outcome->reason = Constants::REASON_VERIFIED;
        // Only a directory a signature has verified with is kept in the
        // shared cache.
        $this->cache->confirm($agent, $entry);

        return $outcome;
    }

    /**
     * Builds the signature base of a signature from the Evidence under the
     * prefix, as SignatureBase::build does.
     *
     * @param string $emptyQuery given to resolveDerived()
     */
    private function buildBase(FlowData $flowData, string $prefix, SignatureCandidate $candidate, string $emptyQuery, ?string &$base): int
    {
        return SignatureBase::build(
            $candidate->coveredComponents,
            $candidate->signatureParams,
            fn (string $name, SfItem $component): ?string => $this->resolveComponent($flowData, $prefix, $name, $component, $emptyQuery),
            $base
        );
    }

    private static function isTargetUriOpen(FlowData $flowData, string $prefix, SignatureCandidate $candidate): bool
    {
        if (self::evidence($flowData, self::requestLinePrefix($prefix) . Constants::REQUEST_QUERY) !== '') {
            return false;
        }
        foreach ($candidate->coveredComponents as $component) {
            if ($component->value === '@target-uri') {
                return true;
            }
        }

        return false;
    }

    /**
     * The prefix of the request line's Evidence, for a signature that came
     * under the prefix given.
     */
    private static function requestLinePrefix(string $prefix): string
    {
        return $prefix === 'header.' ? 'server.' : $prefix;
    }

    private function checkTimes(int $created, int $expires): ?string
    {
        $now = ($this->clock)();
        $skew = $this->clockSkewMs / 1000;
        if ($created - $skew > $now) {
            return Constants::REASON_NOT_YET_VALID;
        }
        if ($expires + $skew < $now) {
            return Constants::REASON_EXPIRED;
        }
        if ($this->maxLifetimeMs > 0 && ($expires - $created) * 1000 > $this->maxLifetimeMs) {
            return Constants::REASON_EXPIRED;
        }

        return null;
    }

    private static function coversTheRequest(SignatureCandidate $candidate): bool
    {
        foreach ($candidate->coveredComponents as $component) {
            if ($component->value === '@authority' || $component->value === '@target-uri') {
                return true;
            }
        }

        return false;
    }

    /**
     * The Signature-Agent member the signature covers, or null.
     *
     * @param array<SignatureAgentEntry> $agents
     */
    private static function findAgent(SignatureCandidate $candidate, array $agents): ?SignatureAgentEntry
    {
        if ($agents === []) {
            return null;
        }
        foreach ($candidate->coveredComponents as $component) {
            if ($component->value !== Constants::SIGNATURE_AGENT) {
                continue;
            }
            $label = $component->stringParameter('key');
            if ($label === null && array_key_exists('key', $component->parameters)) {
                // A key that is not a String names no member.
                return null;
            }
            if ($label === null) {
                return count($agents) === 1 ? $agents[0] : null;
            }
            foreach ($agents as $agent) {
                if ($agent->label === $label) {
                    return $agent;
                }
            }

            return null;
        }

        return null;
    }

    /**
     * The value of a covered component, or null where it cannot be rebuilt.
     * It comes from the accepted Evidence under the prefix the signature
     * came from, and from the scheme that RequestScheme settles.
     */
    private function resolveComponent(FlowData $flowData, string $prefix, string $name, SfItem $component, string $emptyQuery): ?string
    {
        // The element rewrites no value, as sf, bs and tr ask, and a request
        // is signed without a related request, which req names.
        if ($name === '' || $component->hasParameter('req') ||
            $component->hasParameter('sf') || $component->hasParameter('bs') ||
            $component->hasParameter('tr')) {
            return null;
        }
        if ($name[0] === '@') {
            return $this->resolveDerived($flowData, $prefix, $name, $emptyQuery);
        }
        if (!in_array(strtolower($name), self::ACCEPTED_HEADERS, true)) {
            return null;
        }
        $header = self::evidence($flowData, $prefix . strtolower($name));
        if ($header === null) {
            return null;
        }
        $label = $component->stringParameter('key');
        if ($label === null && array_key_exists('key', $component->parameters)) {
            // A key that is not a String names no member to rebuild.
            return null;
        }
        if ($label !== null) {
            $dictionary = $this->dictionary($header);
            if ($dictionary === null || !isset($dictionary[$label])) {
                return null;
            }
            try {
                return StructuredFieldSerializer::member($dictionary[$label]);
            } catch (\InvalidArgumentException $e) {
                return null;
            }
        }

        return $this->trimmed[strtolower($name)] ??= trim($header, SignatureBase::WHITESPACE);
    }

    /**
     * The dictionary a header holds, or null where it cannot be read. Each
     * header is read once for the request.
     *
     * @return null|array<string, Parsing\SfMember>
     */
    private function dictionary(string $header): ?array
    {
        if (!array_key_exists($header, $this->dictionaries)) {
            $this->dictionaries[$header] = StructuredFieldParser::parseDictionary($header);
        }

        return $this->dictionaries[$header];
    }

    /**
     * The scheme the signature under the prefix is checked with, settled
     * once for the request, or null where it is not known.
     */
    private function scheme(FlowData $flowData, string $prefix): ?string
    {
        if ($this->scheme === false) {
            // A forwarded signature describes a request made to another
            // server, so nothing about the request to this one settles its
            // scheme.
            $this->scheme = $prefix === 'query.'
                ? RequestScheme::named($flowData->evidence->get($prefix . Constants::PROTOCOL))
                : RequestScheme::of(
                    [$flowData->evidence, 'get'],
                    $this->fixedScheme,
                    $this->trustForwardedEvidence
                );
        }

        return $this->scheme;
    }

    /**
     * The authority of the request the signature under the prefix describes,
     * worked out once for the request, or null where there is none.
     */
    private function authority(FlowData $flowData, string $prefix): ?string
    {
        if ($this->authority === false) {
            $this->authority = SignatureBase::authority(
                self::evidence($flowData, $prefix . Constants::HOST),
                $this->scheme($flowData, $prefix)
            );
        }

        return $this->authority;
    }

    private function resolveDerived(FlowData $flowData, string $prefix, string $name, string $emptyQuery): ?string
    {
        $scheme = $this->scheme($flowData, $prefix);
        $line = self::requestLinePrefix($prefix);
        switch ($name) {
            case '@authority':
                return $this->authority($flowData, $prefix);
            case '@scheme':
                return $scheme;
            case '@method':
                $method = self::evidence($flowData, $line . Constants::REQUEST_METHOD);

                return $method === null || $method === '' ? null : $method;
            case '@path':
                $path = self::evidence($flowData, $line . Constants::REQUEST_PATH);

                return $path === null ? null : ($path === '' ? '/' : $path);
            case '@query':
                $query = self::evidence($flowData, $line . Constants::REQUEST_QUERY);

                return $query === null ? null : '?' . $query;
            case '@target-uri':
                $path = self::evidence($flowData, $line . Constants::REQUEST_PATH);
                $query = self::evidence($flowData, $line . Constants::REQUEST_QUERY);
                $authority = $this->authority($flowData, $prefix);
                if ($scheme === null || $authority === null || $path === null || $query === null) {
                    return null;
                }

                return $scheme . '://' . $authority . ($path === '' ? '/' : $path) .
                    ($query === '' ? $emptyQuery : '?' . $query);
            default:
                return null;
        }
    }

    /**
     * Fills the card Properties of the outcome the request reports from
     * the registries, once every signature's directory has been waited
     * for. It waits only for what is left of the wait budget, and where
     * that runs out the card Properties have no value. A card never changes
     * the outcome's status.
     */
    private function withRegistryCard(AgentSignatureOutcome $outcome): AgentSignatureOutcome
    {
        if ($outcome->cardKeyUrl !== null) {
            $card = $this->findCardInRegistries($outcome->cardKeyUrl);
            if ($card !== null) {
                $this->applyCard($outcome, $card);
            }
        }

        return $outcome;
    }

    private function applyCard(AgentSignatureOutcome $outcome, AgentCard $card): void
    {
        $outcome->name = $card->clientName;
        $outcome->productToken = $card->productToken;
        $outcome->cardUrl = $card->clientId;
        if ($outcome->purpose === null || $outcome->purpose === '') {
            $outcome->purpose = $card->purpose;
        }
    }

    /**
     * The card a configured registry lists for a key address, from the first
     * registry that has one. A request waits only for a registry that is
     * being read, no longer than the end of its wait budget, and a read it
     * leaves unfinished is carried on by the next one that waits for a card,
     * however much later. Each registry and each card has the fetch timeout
     * to itself, which counts only the time requests wait on it, and with no
     * wait budget also part of the time between them.
     */
    private function findCardInRegistries(string $keyUrl): ?AgentCard
    {
        // The card gets only what is left of the request's wait budget,
        // which process() sets before any signature is checked.
        $end = $this->waitEnd ?? hrtime(true);
        // With no wait budget set no request has any time, so each one takes
        // one read one step on without a wait.
        $canWait = $this->waitBudgetMs === 0 || hrtime(true) < $end;
        foreach ($this->registries as $registry) {
            $waits = $canWait && $registry->isReading();
            $card = $registry->find($keyUrl, $waits ? $end : null);
            if ($card !== null) {
                return $card;
            }
            $canWait = $canWait && (!$waits || hrtime(true) < $end);
        }

        return null;
    }

    /**
     * Ends each fetch of an agent's keys that has passed its time limit. It
     * starts again when it is next needed. The read of a registry carries on
     * with its request, however long that was left.
     */
    private function endExpiredFetches(): void
    {
        $this->cache->dropExpired();
    }

    private function reportUnsupportedAlgorithm(string $algorithm, ?string $keyId): void
    {
        if ($algorithm !== Constants::ALGORITHM_HMAC_SHA256) {
            return;
        }
        $first = $this->rememberOnce($this->sharedSecretKeysLogged, $this->sharedSecretKeysSince, (string) $keyId);
        $this->log($first ? 'warning' : 'debug', sprintf(Messages::LOG_SHARED_SECRET, $algorithm, $this->texts->text((string) $keyId)->loggable()));
    }

    private function logPending(string $keyUrl): void
    {
        $message = sprintf(Messages::LOG_DIRECTORY_PENDING, $this->texts->text($keyUrl)->loggable(), $this->waitBudgetMs);
        $first = $this->rememberOnce($this->pendingLogged, $this->pendingSince, $keyUrl);
        $this->log($first ? 'warning' : 'debug', $message);
    }

    /**
     * Adds a key to those warned of, giving true the first time and false
     * afterwards, or once there are MAX_LOGGED_KEYS of them. They are
     * forgotten WARNED_RESET_MINUTES after the first of them. A digest of
     * each is kept, which has one size however long the key is.
     *
     * @param array<string, bool> $keys
     */
    private function rememberOnce(array &$keys, int &$since, string $key): bool
    {
        $now = hrtime(true);
        if ($keys === [] || $now - $since >= Constants::WARNED_RESET_MINUTES * 60 * 1000000000) {
            $keys = [];
            $since = $now;
        }
        $digest = hash('sha256', $key);
        if (count($keys) >= Constants::MAX_LOGGED_KEYS || isset($keys[$digest])) {
            return false;
        }
        $keys[$digest] = true;

        return true;
    }

    private function log(string $level, string $message): void
    {
        foreach ($this->pipelines as $pipeline) {
            self::write($pipeline, $level, $message);
        }
    }

    /**
     * Writes a message to a Pipeline's log. Every message of the element is
     * written here. The application supplies the logger, and one that throws
     * leaves the request its answer and the Pipeline built.
     */
    private static function write(Pipeline $pipeline, string $level, string $message): void
    {
        try {
            $pipeline->log($level, $message);
        } catch (\Throwable $e) {
            // The logger failed, so there is nowhere to log it.
        }
    }

    /**
     * The value of a signature header as text, or null where it is not
     * there. A value of nothing but spaces and tabs is not there either,
     * because a structured field with no members is not sent at all.
     *
     * @see https://www.rfc-editor.org/rfc/rfc9651#section-3.2
     */
    private static function signatureHeader(FlowData $flowData, string $key): ?string
    {
        $value = self::evidence($flowData, $key);

        return $value === null || trim($value, SignatureBase::WHITESPACE) === '' ? null : $value;
    }

    /**
     * The Evidence value as text, or null where it is not there.
     */
    private static function evidence(FlowData $flowData, string $key): ?string
    {
        $value = $flowData->evidence->get($key);

        return is_string($value) || is_int($value) ? (string) $value : null;
    }

    /**
     * Whether another server passed a signature on in the query Evidence.
     * This looks for the tag's text only. Neither value is parsed, and anyone
     * can send both, so it says nothing about the sender.
     */
    private static function wasPassedOn(FlowData $flowData): bool
    {
        // An ordinary request does not have the input, so it is looked at
        // first.
        $input = self::signatureHeader($flowData, 'query.' . Constants::SIGNATURE_INPUT);

        return $input !== null &&
            self::signatureHeader($flowData, 'query.' . Constants::SIGNATURE) !== null &&
            strpos($input, Constants::TAG_WEB_BOT_AUTH) !== false;
    }

    /**
     * The values of a request with a signature another server passed on,
     * where forwarded Evidence is not trusted, made once.
     *
     * @return array<string, AspectPropertyValue>
     */
    private static function passedOn(): array
    {
        if (self::$passedOn === null) {
            self::$passedOn = self::values((new AgentSignatureOutcome())->fail(
                Constants::STATUS_UNVERIFIED,
                Constants::REASON_FORWARDED_NOT_TRUSTED,
                Messages::NO_VALUE_PASSED_ON
            ));
        }

        return self::$passedOn;
    }

    /**
     * The values of a request with no signature headers, made once.
     *
     * @return array<string, AspectPropertyValue>
     */
    private static function absent(): array
    {
        if (self::$absent === null) {
            $none = new AspectPropertyValue(Messages::NO_VALUE_ABSENT);
            $noCard = new AspectPropertyValue(Messages::NO_VALUE_NO_CARD);
            self::$absent = [
                Constants::PROPERTY_STATUS => new AspectPropertyValue(null, Constants::STATUS_ABSENT),
                Constants::PROPERTY_REASON => new AspectPropertyValue(null, Constants::REASON_NO_SIGNATURE),
                Constants::PROPERTY_AGENT => $none,
                Constants::PROPERTY_KEY_ID => $none,
                Constants::PROPERTY_ALGORITHM => $none,
                Constants::PROPERTY_CREATED => $none,
                Constants::PROPERTY_EXPIRES => $none,
                Constants::PROPERTY_NONCE => $none,
                Constants::PROPERTY_PURPOSE => new AspectPropertyValue(Messages::NO_VALUE_PURPOSE_NOT_READ),
                Constants::PROPERTY_NAME => $noCard,
                Constants::PROPERTY_PRODUCT_TOKEN => $noCard,
                Constants::PROPERTY_CARD_URL => $noCard,
            ];
        }

        return self::$absent;
    }

    /**
     * @return array<string, AspectPropertyValue>
     */
    private static function values(AgentSignatureOutcome $outcome): array
    {
        $missing = $outcome->missingMessage;
        $text = static fn (?string $value): AspectPropertyValue => $value === null || $value === ''
            ? new AspectPropertyValue($missing)
            : new AspectPropertyValue(null, $value);
        $time = static fn (?int $value): AspectPropertyValue => $value === null
            ? new AspectPropertyValue($missing)
            : new AspectPropertyValue(null, new \DateTimeImmutable('@' . $value));
        $card = static fn (?string $value): AspectPropertyValue => $value === null || $value === ''
            ? new AspectPropertyValue(Messages::NO_VALUE_NO_CARD)
            : new AspectPropertyValue(null, $value);

        return [
            Constants::PROPERTY_STATUS => new AspectPropertyValue(null, $outcome->status),
            Constants::PROPERTY_REASON => new AspectPropertyValue(null, $outcome->reason),
            Constants::PROPERTY_AGENT => $text($outcome->agent),
            Constants::PROPERTY_KEY_ID => $text($outcome->keyId),
            Constants::PROPERTY_ALGORITHM => $text($outcome->algorithm),
            Constants::PROPERTY_CREATED => $time($outcome->created),
            Constants::PROPERTY_EXPIRES => $time($outcome->expires),
            Constants::PROPERTY_NONCE => $text($outcome->nonce),
            Constants::PROPERTY_PURPOSE => $outcome->purpose === null || $outcome->purpose === ''
                ? new AspectPropertyValue($outcome->directoryWasRead
                    ? Messages::NO_VALUE_PURPOSE_NOT_STATED
                    : Messages::NO_VALUE_PURPOSE_NOT_READ)
                : new AspectPropertyValue(null, $outcome->purpose),
            Constants::PROPERTY_NAME => $card($outcome->name),
            Constants::PROPERTY_PRODUCT_TOKEN => $card($outcome->productToken),
            Constants::PROPERTY_CARD_URL => $card($outcome->cardUrl),
        ];
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function count(array $values, string $key, string $name, int $default): int
    {
        if (!array_key_exists($key, $values)) {
            return $default;
        }
        $value = $values[$key];
        if (is_string($value) && ctype_digit($value)) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < 1) {
            throw new \InvalidArgumentException(sprintf(Messages::SETTING_COUNT, $name));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function period(array $values, string $key, string $name, int $default): int
    {
        if (!array_key_exists($key, $values)) {
            return $default;
        }
        $value = $values[$key];
        if (is_string($value) && ctype_digit($value)) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < 0 || $value > Constants::MAXIMUM_PERIOD_MS) {
            throw new \InvalidArgumentException(sprintf(Messages::SETTING_PERIOD, $name, Constants::MAXIMUM_PERIOD_MS));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function flag(array $values, string $key, string $name, bool $default): bool
    {
        if (!array_key_exists($key, $values)) {
            return $default;
        }
        $value = $values[$key];
        if (is_string($value)) {
            $lower = strtolower($value);
            if ($lower === 'true' || $lower === 'false') {
                return $lower === 'true';
            }
        }
        if (!is_bool($value)) {
            throw new \InvalidArgumentException(sprintf(Messages::SETTING_BOOLEAN, $name));
        }

        return $value;
    }
}
