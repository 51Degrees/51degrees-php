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

namespace fiftyone\pipeline\ipintelligence;

// Pull in the SWIG generated wrapper for the IP intelligence native engine.
// The wrapper is generated per PHP major version under on-premise/src/phpN.
$fiftyoneIpiSwigWrapper = __DIR__ . '/../on-premise/src/php' . explode('.', PHP_VERSION)[0] . '/FiftyOneDegreesIpIntelligenceEngine.php';
if (file_exists($fiftyoneIpiSwigWrapper)) {
    include_once $fiftyoneIpiSwigWrapper;
}

use fiftyone\pipeline\core\BasicListEvidenceKeyFilter;
use fiftyone\pipeline\core\FlowData;
use fiftyone\pipeline\engines\DataKeyedCache;
use fiftyone\pipeline\engines\Engine;

/**
 * The on-premise IP intelligence engine uses a local data file (.ipi) to
 * generate a set of properties about an IP address supplied as evidence.
 * It wraps the native IpIntelligenceEngineModule produced by SWIG from
 * 51degrees-cxx.
 *
 * Mirrors DeviceDetectionOnPremise in device-detection/onpremise and
 * IpIntelligenceOnPremise in 51degrees-python.
 */
class IpIntelligenceOnPremise extends Engine
{
    /**
     * Settings that only apply when this class builds its own engine.
     *
     * @var array<string>
     */
    private const ENGINE_SETTINGS = ['performanceProfile', 'restrictedProperties', 'concurrency'];

    /**
     * The highest port a client IP value can carry.
     */
    private const MAX_PORT = 65535;

    /**
     * The prefixes of the client IP keys, in the order they are tried.
     */
    private const CLIENT_IP_PREFIXES = ['query.', 'server.'];

    public string $dataKey = Constants::ELEMENT_DATA_KEY;

    public $engine;

    /**
     * The tier of each data file, as getProduct() and the property metadata
     * name them.
     */
    private const DATA_TIERS = ['IPIV4Asn', 'IPIV4Lite', 'IPIV4Enterprise'];

    /**
     * The synthetic properties added by this engine. The IP address supplied
     * as evidence is echoed back in the results (ip-intelligence-dotnet
     * parity).
     */
    private const METRIC_PROPERTIES = [
        'ip' => [
            'name' => 'Ip',
            'type' => 'IpAddress',
            'datafiles' => self::DATA_TIERS,
            'category' => 'Network',
            'description' => Constants::IP_DESCRIPTION,
            'component' => 'Network'
        ],
        'ipv6' => [
            'name' => 'IpV6',
            'type' => 'IpAddress',
            'datafiles' => self::DATA_TIERS,
            'category' => 'Network',
            'description' => Constants::IPV6_DESCRIPTION,
            'component' => 'Network'
        ]
    ];

    private $config;

    /**
     * @var array<string>
     */
    private array $evidenceKeys = [];

    /**
     * The filter for $evidenceKeys, made when it is first asked for. It is
     * null again when those keys are read again.
     */
    private ?BasicListEvidenceKeyFilter $evidenceKeyFilter = null;

    /**
     * A position given for a name the engine was not created with, which
     * the native code reads as a property the data set does not have.
     */
    private const NO_POSITION = -1;

    /**
     * Each name the engine was built with, keyed by the lowercase name, as
     * the engine gives it.
     *
     * @var null|array<string, string>
     */
    private ?array $requiredNames = null;

    /**
     * The position of each name the engine was built with, keyed by the
     * lowercase name, being its index in those names. Every read of a value
     * goes by it.
     *
     * @var null|array<string, int>
     */
    private ?array $positions = null;

    /**
     * The name, type and category of each property read so far, keyed by
     * the lowercase name.
     *
     * @var array<string, array<string, string>>
     */
    private array $readProperties = [];

    /**
     * Shared with each result made from the data set in use, or null when
     * there is none.
     */
    private ?DataSetProperties $dataSetProperties = null;

    /**
     * Each property of the data set that is not available, keyed by the
     * lowercase name. Built with the table of every available property.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $excludedProperties = [];

    /**
     * Uses the engine the extension builds once, when PHP starts, from the
     * FiftyOneDegreesIpIntelligenceEngine.* php.ini settings. Set
     * FiftyOneDegreesIpIntelligenceEngine.data_file to the .ipi data file and
     * pass no settings. That engine always holds the whole data file in
     * memory, so a performance_profile ini setting other than
     * Constants::STARTUP_PERFORMANCE_PROFILE is rejected, as are
     * ENGINE_SETTINGS.
     *
     * @param array<string, mixed> $settings
     *   dataFile            - (optional, command-line tools only) path to
     *                         an .ipi data file to build a new engine from,
     *                         in place of the one built when PHP starts.
     *                         Each construction opens the data file again
     *                         and reads as much of it into memory as the
     *                         performance profile asks for, the whole file
     *                         with MaxPerformance. A web server constructs
     *                         this class in every request, so under any SAPI
     *                         other than 'cli' the setting is refused with an
     *                         exception.
     *   performanceProfile  - (optional, with dataFile) one of
     *                         Constants::PERFORMANCE_PROFILES, defaulting to
     *                         Constants::DEFAULT_PERFORMANCE_PROFILE.
     *   restrictedProperties- (optional, with dataFile) list of properties
     *                         to populate, as an array or as one
     *                         comma-separated string.
     *   concurrency         - (optional, with dataFile) expected concurrent
     *                         accesses.
     * @throws \Exception
     */
    public function __construct(array $settings = [])
    {
        $this->pipelines = [];

        if (!extension_loaded('FiftyOneDegreesIpIntelligenceEngine')) {
            throw new \Exception(Messages::EXTENSION_NOT_LOADED);
        }

        // Reusing the global engine lets a long-running SAPI avoid re-opening
        // a multi-gigabyte data file on every request.
        $dataFile = $settings['dataFile'] ?? null;
        if ($dataFile === null && function_exists('ipi_engine_get') && \ipi_engine_get() !== null) {
            // The global engine is always built with MaxPerformance (see
            // on-premise/ipi-php.i), so another php.ini profile is a mistake
            // and is refused rather than ignored.
            $startupProfile = ini_get('FiftyOneDegreesIpIntelligenceEngine.performance_profile');
            if ($startupProfile !== false
                && $startupProfile !== ''
                && strcasecmp($startupProfile, Constants::STARTUP_PERFORMANCE_PROFILE) !== 0) {
                throw new \Exception(sprintf(Messages::PERFORMANCE_PROFILE_ERROR, $startupProfile));
            }

            // Only a setting with an actual value counts: callers commonly pass
            // options straight through as ['performanceProfile' => $profile ?? null],
            // where a null supplies nothing to apply.
            $supplied = array_keys(array_filter($settings, static fn ($value) => $value !== null));
            $rejected = array_values(array_intersect(self::ENGINE_SETTINGS, $supplied));
            if ($rejected !== []) {
                throw new \Exception(sprintf(Messages::GLOBAL_ENGINE_SETTINGS_REJECTED, implode(', ', $rejected)));
            }

            $this->engine = \ipi_engine_get();
            $this->initEngineMetaData();
            parent::__construct();

            return;
        }

        if (!$dataFile) {
            throw new \Exception(Messages::NO_STARTUP_ENGINE);
        }

        // Only a command-line tool builds its engine once for its whole run.
        if (PHP_SAPI !== 'cli') {
            throw new \Exception(Messages::DATA_FILE_SETTING_REFUSED);
        }

        if (substr($dataFile, -strlen(Constants::DATA_FILE_EXTENSION)) !== Constants::DATA_FILE_EXTENSION) {
            throw new \Exception(sprintf(Messages::DATA_FILE_EXTENSION_ERROR, Constants::DATA_FILE_EXTENSION));
        }

        if (!file_exists($dataFile)) {
            throw new \Exception(sprintf(Messages::DATA_FILE_NOT_FOUND, $dataFile));
        }

        $performanceProfile = $settings['performanceProfile'] ?? Constants::DEFAULT_PERFORMANCE_PROFILE;
        if (!in_array($performanceProfile, Constants::PERFORMANCE_PROFILES, true)) {
            throw new \Exception(sprintf(
                Messages::INVALID_PERFORMANCE_PROFILE,
                $performanceProfile,
                implode(', ', Constants::PERFORMANCE_PROFILES)
            ));
        }

        $restrictedProperties = $settings['restrictedProperties'] ?? [];
        // A configuration file gives a list as one comma-separated string.
        if (is_string($restrictedProperties)) {
            $restrictedProperties = array_values(array_filter(
                array_map('trim', explode(',', $restrictedProperties)),
                static fn (string $name): bool => $name !== ''
            ));
        }
        $concurrency = $settings['concurrency'] ?? null;

        // Build the required properties configuration.
        $propertiesVector = new \FiftyOneDegreesIpiVectorStringSwig();
        foreach ($restrictedProperties as $property) {
            $propertiesVector->push($property);
        }
        if (!empty($restrictedProperties)) {
            $this->setRestrictedProperties($restrictedProperties);
        }
        $propertiesConfig =
            new \FiftyOneDegreesIpiRequiredPropertiesConfigSwig($propertiesVector);

        // Assemble the engine configuration.
        $this->config = new \FiftyOneDegreesIpiConfigIpiSwig();
        $this->applyPerformanceProfile($this->config, $performanceProfile);
        // Do not prefix evidence keys with http_.
        $this->config->setUseUpperPrefixHeaders(false);
        if ($concurrency !== null) {
            $this->config->setConcurrency((int) $concurrency);
        }

        // Build the native engine.
        $this->engine = new \FiftyOneDegreesIpiEngineIpiSwig(
            $dataFile,
            $this->config,
            $propertiesConfig
        );

        $this->initEngineMetaData();

        parent::__construct();
    }

    /**
     * The accepted evidence keys, being each client IP header of the data
     * file under the query and the server prefix, in the order getKeys()
     * gives them. One value is looked up, chosen as clientIpsFromEvidence
     * says.
     */
    public function getEvidenceKeyFilter(): BasicListEvidenceKeyFilter
    {
        return $this->evidenceKeyFilter ??= new BasicListEvidenceKeyFilter($this->evidenceKeys);
    }

    public function processInternal(FlowData $flowData): void
    {
        if ($this->engine === null) {
            throw new \Exception(Messages::ENGINE_CLOSED);
        }

        [$ipv4, $ipv6] = $this->getClientIps($flowData);

        // Look up the supplied client IP directly via the engine's string
        // overload. We deliberately do NOT build an EvidenceIpi map: the
        // native EvidenceBase derives from std::map but adds virtual methods,
        // which shifts the std::map sub-object off offset zero, and the SWIG
        // PHP binding does not adjust the pointer when dispatching the
        // inherited map setter - inserting into it corrupts memory. IP
        // intelligence is a single-IP lookup, so the process(ipAddress)
        // overload is both safe and the natural API here.
        $lookupIp = $ipv4 ?? $ipv6 ?? '';

        $result = $this->engine->process($lookupIp);

        $data = new SwigData($this, $result, $ipv4, $ipv6);

        $flowData->setElementData($data);
    }

    /**
     * Release the native engine this element built from its dataFile
     * setting. Its data is freed once no results read from it are still
     * held, so close every FlowData it processed as well. The shared global
     * engine belongs to the extension and stays loaded. Closing the Pipeline
     * closes the element.
     */
    public function close(): void
    {
        $this->engine = null;
    }

    /**
     * The on-premise engine manages its own internal cache and does not
     * support an external cache.
     *
     * @throws \Exception
     */
    public function setCache(?DataKeyedCache $cache): void
    {
        throw new \Exception(Messages::CACHE_ERROR);
    }

    /**
     * Ask the engine to start using the specified data file for lookups.
     *
     * @param null|string $fileName Path to a new data file, or null to
     *   reload the existing one from disk.
     */
    public function refreshData(?string $fileName = null): void
    {
        // Results already made keep the properties of their own data set,
        // which are read before the native engine moves to the new one.
        $kept = $this->dataSetProperties === null
            ? null
            : $this->getProperties();

        if ($fileName === null) {
            $this->engine->refreshData();
        } else {
            $this->engine->refreshData($fileName);
        }
        if ($kept !== null) {
            $this->dataSetProperties->keep($kept);
            $this->dataSetProperties = null;
        }

        // The metadata follows the new data file. The positions do not, as
        // the native engine keeps the names it was created with.
        $this->initEngineMetaData();
    }

    /**
     * The product (data tier) of the loaded data file. Used by the missing
     * property service.
     */
    public function getProduct(): string
    {
        return $this->engine->getProduct();
    }

    /**
     * The tier of the data file in use, which a missing property message
     * compares with the data files the property is present in.
     */
    public function getDataSourceTier(): string
    {
        return $this->getProduct();
    }

    /**
     * Builds the table of every available property when it is first
     * read.
     *
     * @return mixed
     * @throws \Exception
     */
    public function &__get(string $name)
    {
        if ($name === 'properties') {
            $this->properties = $this->buildProperties();

            return $this->properties;
        }

        trigger_error(
            sprintf('Undefined property: %s::$%s', static::class, $name),
            E_USER_WARNING
        );
        $none = null;

        return $none;
    }

    /**
     * The metadata a read needs of a property, holding at least its name
     * and type, or null when the engine has no available property of that
     * name. Until the table of every property is built, a property the
     * engine was built with is looked up on its own in native code, so a
     * request pays only for the properties it reads.
     *
     * @return null|array<string, mixed>
     * @throws \Exception
     */
    public function findProperty(string $name): ?array
    {
        $key = strtolower($name);
        if (isset($this->properties)) {
            return $this->properties[$key] ?? null;
        }
        if (isset(self::METRIC_PROPERTIES[$key])) {
            return self::METRIC_PROPERTIES[$key];
        }
        if (!isset($this->readProperties[$key])) {
            $property = $this->lookUpProperty($key);
            if ($property === null) {
                // Not a property the engine was built with, so the table
                // says whether the data set has it. Reading the table here
                // builds it through __get, where the isset above does not,
                // so an __isset on this class would make this line answer
                // null with nothing built.
                return $this->properties[$key] ?? null;
            }
            $this->readProperties[$key] = $property;
        }

        return $this->readProperties[$key];
    }

    /**
     * The properties of the data set in use, for results made from it.
     *
     * @internal
     */
    public function getDataSetProperties(): DataSetProperties
    {
        return $this->dataSetProperties ??= new DataSetProperties();
    }

    /**
     * A property of the data set the engine was not created with, such as
     * one only a later data file has.
     *
     * @return null|array<string, mixed>
     * @throws \Exception
     */
    public function getExcludedProperty(string $propertyName): ?array
    {
        // The two tables are built together.
        $this->getProperties();

        return $this->excludedProperties[strtolower($propertyName)] ?? null;
    }

    /**
     * The position a value of the property is read at, being the index of
     * its name in the names the engine was built with, or -1 for any other
     * name, which the native code reads as a property the data set does not
     * have. Reading by position saves the native code a lookup of the name.
     *
     * @throws \Exception
     */
    public function getPosition(string $name): int
    {
        if ($this->positions === null) {
            $this->requiredNames();
        }

        return $this->positions[strtolower($name)] ?? self::NO_POSITION;
    }

    private function applyPerformanceProfile($config, string $profile): void
    {
        switch ($profile) {
            case 'LowMemory':
                $config->setLowMemory();
                break;
            case 'MaxPerformance':
                $config->setMaxPerformance();
                break;
            case 'Balanced':
                $config->setBalanced();
                break;
            case 'BalancedTemp':
                $config->setBalancedTemp();
                break;
            case 'HighPerformance':
                $config->setHighPerformance();
                break;
        }
    }

    /**
     * The name, type and category of an available property the engine was
     * built with, from native code, or null for any other name.
     *
     * @return null|array<string, string>
     * @throws \Exception
     */
    private function lookUpProperty(string $key): ?array
    {
        $this->assertOpen();
        $name = $this->requiredNames()[$key] ?? null;
        if ($name === null) {
            return null;
        }
        $property = $this->engine->getMetaData()->getProperties()
            ->getByKey($name);
        if ($property === null || !$property->getAvailable()) {
            return null;
        }

        return [
            'name' => $property->getName(),
            'type' => $property->getType(),
            'category' => $property->getCategory()
        ];
    }

    /**
     * Each name the engine was built with, keyed by the lowercase name, as
     * the engine gives it, which for a property the data set has is the
     * data set's spelling. Built with the positions the first time either
     * is needed, and kept through a data refresh, because the native engine
     * keeps the names it was built with, so they must never be taken from a
     * later data set.
     *
     * @return array<string, string>
     * @throws \Exception
     */
    private function requiredNames(): array
    {
        if ($this->requiredNames === null) {
            $this->assertOpen();
            $names = [];
            $positions = [];
            $required = $this->engine->getRequiredProperties();
            $count = $required->size();
            for ($i = 0; $i < $count; ++$i) {
                $name = $required->get($i);
                $key = strtolower($name);
                // A name given twice keeps its first position, as in the
                // native code.
                $names[$key] ??= $name;
                $positions[$key] ??= $i;
            }
            $this->requiredNames = $names;
            $this->positions = $positions;
        }

        return $this->requiredNames;
    }

    /**
     * Metadata needs the engine, so once it is closed only what was already
     * looked up can be read.
     *
     * @throws \Exception
     */
    private function assertOpen(): void
    {
        if ($this->engine === null) {
            throw new \Exception(Messages::ENGINE_CLOSED);
        }
    }

    private function initEngineMetaData(): void
    {
        // Build the evidence key list from the native engine.
        $evidences = $this->engine->getKeys();
        $evidenceKeysList = [];
        for ($i = 0; $i < $evidences->size(); ++$i) {
            $evidenceKeysList[] = strtolower($evidences->get($i));
        }
        $this->evidenceKeys = $evidenceKeysList;
        $this->evidenceKeyFilter = null;

        // PHP constructs this class on every request, so the table of every
        // property is built when it is first read (see __get), and a read
        // looks up only its own property (see findProperty). Each follows
        // the data file in use. The names and positions do not (see
        // requiredNames).
        unset($this->properties);
        $this->readProperties = [];
    }

    /**
     * The table of every available property in the data set, and the echoed
     * addresses, keyed by the lowercase name.
     *
     * @return array<string, array<string, mixed>>
     * @throws \Exception
     */
    private function buildProperties(): array
    {
        $this->assertOpen();
        // The positions are taken with the table, so that a read the table
        // answers needs no engine, as the read goes to the results.
        $this->requiredNames();
        $propertiesInternal = $this->engine->getMetaData()->getProperties();
        $properties = [];
        $this->excludedProperties = [];
        for ($i = 0; $i < $propertiesInternal->getSize(); ++$i) {
            $property = $propertiesInternal->getByIndex($i);
            $metaData = [
                'name' => $property->getName(),
                'type' => $property->getType(),
                'datafiles' => SwigHelpers::vectorToArray($property->getDataFilesWherePresent()),
                'category' => $property->getCategory(),
                'description' => $property->getDescription(),
                'component' => $this->getComponentName($property)
            ];
            $key = strtolower($metaData['name']);
            if ($property->getAvailable()) {
                $properties[$key] = $metaData;
            } else {
                $this->excludedProperties[$key] = $metaData + ['available' => false];
            }
        }

        foreach (self::METRIC_PROPERTIES as $name => $property) {
            $properties[$name] = $property;
        }

        return $properties;
    }

    private function getComponentName($property): string
    {
        return $this->engine->getMetaData()->getComponentForProperty($property)->getName();
    }

    /**
     * The client IP address to look up, chosen from the evidence in the
     * engine's order.
     *
     * @return array{0: null|string, 1: null|string}
     */
    private function getClientIps(FlowData $flowData): array
    {
        return self::clientIpsFromEvidence(
            $flowData->evidence->getAll(),
            $this->evidenceKeys
        );
    }

    /**
     * Chooses one client IP value, as the Choosing the IP address section of
     * the IP Intelligence specification says, and gives its address as
     * [ipv4, null] or [null, ipv6]. Only the keys the engine accepts are
     * read, every query key before every server key, each in the order of
     * the engine's keys, which list the data file's client IP headers in
     * priority order. The first value that addressInValue reads is chosen,
     * whatever its family, so a value that is not read does not hide one
     * under a later key. The native code chooses in the same way when it is
     * given Evidence.
     *
     * An IPv4-mapped IPv6 address such as ::ffff:8.8.8.8 counts as the IPv4
     * address it carries, so it is reported as Ip and looked up as 8.8.8.8.
     * See the Address forms section of the IP Intelligence specification.
     *
     * @param array<string, mixed> $evidence
     * @param array<string> $keys The engine's keys, as getKeys() gives them
     * @return array{0: ?string, 1: ?string} [ipv4, ipv6]
     */
    private static function clientIpsFromEvidence(array $evidence, array $keys): array
    {
        // Evidence keys ignore letter case and arrive in the letters they
        // were first set with, so every key is lowered before it is read.
        // A key given twice in other letters is then one key holding its
        // last value, as Evidence holds it.
        $lowered = [];
        foreach ($evidence as $key => $value) {
            $lowered[strtolower((string) $key)] = $value;
        }

        foreach (self::CLIENT_IP_PREFIXES as $prefix) {
            foreach ($keys as $key) {
                $key = strtolower($key);
                if (strncmp($key, $prefix, strlen($prefix)) !== 0
                    || !is_scalar($lowered[$key] ?? null)
                ) {
                    continue;
                }
                $address = self::addressInValue((string) $lowered[$key]);
                if ($address === null) {
                    continue;
                }
                if (self::isIpv4($address)) {
                    return [$address, null];
                }
                $mapped = self::ipv4MappedAddress($address);

                return $mapped !== null ? [$mapped, null] : [null, $address];
            }
        }

        return [null, null];
    }

    /**
     * The address a client IP value holds, or null when the whole value is
     * not one of the forms the Reading the client IP value section of the
     * IP Intelligence specification accepts. Those are an IPv4 or IPv6
     * address, an IPv4 address with a port, and an IPv6 address in brackets
     * with or without a port. The port is dropped. Nothing is trimmed, and
     * a zone index is refused rather than stripped.
     */
    private static function addressInValue(string $value): ?string
    {
        if (strncmp($value, '[', 1) === 0) {
            $close = strpos($value, ']');
            if ($close === false) {
                return null;
            }
            $address = substr($value, 1, $close - 1);
            $after = substr($value, $close + 1);
            if ($after !== '' && !self::isPort($after)) {
                return null;
            }

            return self::isIpv6($address) ? $address : null;
        }
        if (self::isIpv4($value) || self::isIpv6($value)) {
            return $value;
        }
        $colon = strrpos($value, ':');
        if ($colon !== false
            && self::isIpv4(substr($value, 0, $colon))
            && self::isPort(substr($value, $colon))
        ) {
            return substr($value, 0, $colon);
        }

        return null;
    }

    /**
     * Whether the text is an IPv4 address in dotted decimal form with no
     * leading zero in any part, which is what filter_var accepts. The
     * character check keeps out anything around the address.
     */
    private static function isIpv4(string $text): bool
    {
        return strspn($text, '0123456789.') === strlen($text)
            && filter_var($text, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
    }

    /**
     * Whether the text is an IPv6 address in a text form of RFC 4291
     * section 2.2. The character check refuses a zone index, which
     * follows a percent sign.
     */
    private static function isIpv6(string $text): bool
    {
        return strspn($text, '0123456789abcdefABCDEF:.') === strlen($text)
            && filter_var($text, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
    }

    /**
     * Whether the text is a colon followed by a port, being one or more
     * digits for a number from 0 to 65535.
     */
    private static function isPort(string $text): bool
    {
        if (strncmp($text, ':', 1) !== 0) {
            return false;
        }
        $digits = substr($text, 1);
        if ($digits === '' || strspn($digits, '0123456789') !== strlen($digits)) {
            return false;
        }
        $number = ltrim($digits, '0');

        return strlen($number) <= strlen((string) self::MAX_PORT)
            && (int) $number <= self::MAX_PORT;
    }

    /**
     * The IPv4 address inside an IPv4-mapped IPv6 address, or null when the
     * address is not one. PHP has no call for this, so the 16 bytes are
     * checked by hand: ten zero bytes, two 0xff bytes, then the IPv4 address
     * (RFC 4291 section 2.5.5.2). The deprecated ::a.b.c.d form and the
     * 64:ff9b::/96 translation prefix are not mapped addresses and stay IPv6.
     */
    private static function ipv4MappedAddress(string $ipv6): ?string
    {
        $bytes = inet_pton($ipv6);
        if ($bytes === false || strlen($bytes) !== 16) {
            return null;
        }
        if (substr($bytes, 0, 12) !== "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") {
            return null;
        }
        $ipv4 = inet_ntop(substr($bytes, 12));
        return $ipv4 === false ? null : $ipv4;
    }
}
