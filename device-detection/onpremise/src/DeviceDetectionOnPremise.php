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

namespace fiftyone\pipeline\devicedetection;

use fiftyone\pipeline\core\BasicListEvidenceKeyFilter;
use fiftyone\pipeline\core\FlowData;
use fiftyone\pipeline\engines\DataKeyedCache;
use fiftyone\pipeline\engines\Engine;

class DeviceDetectionOnPremise extends Engine
{
    public string $dataKey = 'device';
    public \EngineHashSwig $engine;

    /**
     * The component the match metrics belong to, which the data set does
     * not hold, so getComponents adds it after the data set's components.
     */
    public const METRICS_COMPONENT = 'Metrics';

    /**
     * The category of the match metrics, written as the specification
     * writes it.
     */
    public const METRICS_CATEGORY = 'Device Metrics';

    /**
     * The match metrics, which the results give rather than the data set.
     */
    private const METRIC_PROPERTIES = [
        'matchednodes' => [
            'name' => 'MatchedNodes',
            'type' => 'Integer',
            'dataFiles' => ['Lite', 'Premium', 'Enterprise', 'TAC'],
            'description' => Constants::MATCHED_NODES_DESCRIPTION,
            'defaultValue' => 0,
            'category' => self::METRICS_CATEGORY,
            'component' => self::METRICS_COMPONENT,
            'isList' => false,
            'available' => true
        ],
        'difference' => [
            'name' => 'Difference',
            'type' => 'Integer',
            'dataFiles' => ['Lite', 'Premium', 'Enterprise', 'TAC'],
            'description' => Constants::DIFFERENCE_DESCRIPTION,
            'defaultValue' => 0,
            'category' => self::METRICS_CATEGORY,
            'component' => self::METRICS_COMPONENT,
            'isList' => false,
            'available' => true
        ],
        'drift' => [
            'name' => 'Drift',
            'type' => 'Integer',
            'dataFiles' => ['Lite', 'Premium', 'Enterprise', 'TAC'],
            'description' => Constants::DRIFT_DESCRIPTION,
            'defaultValue' => 0,
            'category' => self::METRICS_CATEGORY,
            'component' => self::METRICS_COMPONENT,
            'isList' => false,
            'available' => true
        ],
        'deviceid' => [
            'name' => 'DeviceId',
            'type' => 'String',
            'dataFiles' => ['Lite', 'Premium', 'Enterprise', 'TAC'],
            'description' => Constants::DEVICE_ID_DESCRIPTION,
            'defaultValue' => '0-0-0-0',
            'category' => self::METRICS_CATEGORY,
            'component' => self::METRICS_COMPONENT,
            'isList' => false,
            'available' => true
        ],
        'useragents' => [
            'name' => 'UserAgents',
            'type' => 'Array',
            'dataFiles' => ['Lite', 'Premium', 'Enterprise', 'TAC'],
            'description' => Constants::USER_AGENTS_DESCRIPTION,
            'defaultValue' => [],
            'category' => self::METRICS_CATEGORY,
            'component' => self::METRICS_COMPONENT,
            'isList' => true,
            'available' => true
        ],
        'iterations' => [
            'name' => 'Iterations',
            'type' => 'Integer',
            'dataFiles' => ['Lite', 'Premium', 'Enterprise', 'TAC'],
            'description' => Constants::ITERATIONS_DESCRIPTION,
            'defaultValue' => 0,
            'category' => self::METRICS_CATEGORY,
            'component' => self::METRICS_COMPONENT,
            'isList' => false,
            'available' => true
        ],
        'method' => [
            'name' => 'Method',
            'type' => 'String',
            'dataFiles' => ['Lite', 'Premium', 'Enterprise', 'TAC'],
            'description' => Constants::METHOD_DESCRIPTION,
            'defaultValue' => 'NONE',
            'values' => ['NONE', 'PERFORMANCE', 'COMBINED', 'PREDICTIVE'],
            'category' => self::METRICS_CATEGORY,
            'component' => self::METRICS_COMPONENT,
            'isList' => false,
            'available' => true
        ]
    ];

    /**
     * @var array<string>
     */
    private array $evidenceKeys;

    /**
     * The filter for $evidenceKeys, made when it is first asked for. It is
     * null again when those keys are read again.
     */
    private ?BasicListEvidenceKeyFilter $evidenceKeyFilter = null;

    /**
     * Each name the engine was built with, keyed by the lowercase name, as
     * the engine gives it.
     *
     * @var null|array<string, string>
     */
    private ?array $requiredNames = null;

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

    public function __construct()
    {
        // List of pipelines the flowElement has been added to
        $this->pipelines = [];

        if (!extension_loaded('FiftyOneDegreesHashEngine')) {
            throw new \Exception(Messages::EXTENSION_NOT_LOADED);
        }

        // The on-premise Hash engine for PHP can only run with the in-memory
        // MaxPerformance profile. PHP is normally run under a process manager
        // (Apache MPM prefork, php-fpm) that forks the worker process. Any other
        // profile keeps the data file open and shares those file handles across
        // the fork, which corrupts detection (see issue #38). The engine is
        // always built in memory, so any other configured profile is a mistake
        // that is rejected here with a clear exception rather than being
        // silently ignored.
        $performanceProfile = ini_get('FiftyOneDegreesHashEngine.performance_profile');
        if ($performanceProfile !== false
            && $performanceProfile !== ''
            && strcasecmp($performanceProfile, 'MaxPerformance') !== 0) {
            throw new \Exception(sprintf(Messages::PERFORMANCE_PROFILE_ERROR, $performanceProfile));
        }

        $this->engine = self::startupEngine();

        $requiredProperties = self::startupSetting(
            'FiftyOneDegreesHashEngine.required_properties'
        );

        if ($requiredProperties) {
            $this->setRestrictedProperties(explode(',', $requiredProperties));
        }

        // PHP constructs this class on every request, while the native
        // engine is built once, when PHP starts. So the table of every
        // property is built when it is first read (see __get), and a read
        // looks up only its own property (see findProperty).
        unset($this->properties);

        $this->readEvidenceKeys();

        parent::__construct(...func_get_args());
    }

    /**
     * The tier of the data file in use, such as Lite or Enterprise, which a
     * missing property message compares with the data files the property
     * is present in.
     */
    public function getDataSourceTier(): string
    {
        return $this->engine->getProduct();
    }

    /**
     * The Evidence keys the data file in use accepts, as the engine gives
     * them, in lower case.
     */
    public function getEvidenceKeyFilter(): BasicListEvidenceKeyFilter
    {
        return $this->evidenceKeyFilter ??= new BasicListEvidenceKeyFilter($this->evidenceKeys);
    }

    public function processInternal(FlowData $flowData): void
    {
        // Make evidence collection
        $evidence = $flowData->evidence->getAll();

        $evidenceInternal = new \EvidenceDeviceDetectionSwig();

        foreach ($evidence as $key => $value) {
            if ($this->filterEvidenceKey($key) && is_string($value)) {
                // Evidence keys ignore letter case, and the native code
                // finds the prefix in lower case only, so the key is
                // lowered. It matches the field in any case.
                $evidenceInternal->set(strtolower($key), $value);
            }
        }

        $result = $this->engine->process($evidenceInternal);

        $data = new SwigData($this, $result);

        $flowData->setElementData($data);
    }

    /**
     * Add a cache to an engine.
     *
     * @param null|\fiftyone\pipeline\engines\DataKeyedCache $cache Cache with get and set methods
     * @throws \Exception
     */
    public function setCache(?DataKeyedCache $cache): void
    {
        throw new \Exception(Messages::CACHE_ERROR);
    }

    /**
     * Makes the engine use a new data file, in one of two ways.
     * 1. refreshData() reloads the data file the engine was built from,
     * once that file has been replaced on disk.
     * 2. refreshData($fileName) loads the data file at that path.
     *
     * A data file held in memory cannot be passed to the engine from PHP,
     * so giving a length throws an exception that says to use one of the
     * two forms above. A data file the engine cannot use throws an
     * exception, and the engine goes on with the data it had.
     *
     * @param null|string $fileName_or_data Path of the new data file, or
     *   null to reload the file the engine was built from
     * @param null|int $length Not supported, and throws when given
     * @throws \Exception
     */
    public function refreshData(?string $fileName_or_data = null, ?int $length = null): void
    {
        if ($length !== null) {
            throw new \Exception(Messages::REFRESH_FROM_MEMORY);
        }

        // Results already made keep the properties of their own data set,
        // which are read before the native engine moves to the new one.
        $kept = $this->dataSetProperties === null
            ? null
            : $this->getProperties();

        if ($fileName_or_data === null) {
            $this->engine->refreshData();
        } else {
            $this->engine->refreshData($fileName_or_data);
        }
        if ($kept !== null) {
            $this->dataSetProperties->keep($kept);
            $this->dataSetProperties = null;
        }

        // The metadata and the accepted Evidence follow the new data set.
        unset($this->properties);
        $this->requiredNames = null;
        $this->readProperties = [];
        $this->readEvidenceKeys();
    }

    /**
     * Reads the Evidence keys the data set in use accepts from the engine.
     */
    private function readEvidenceKeys(): void
    {
        $evidences = $this->engine->getKeys();
        $evidenceKeysList = [];
        for ($i = 0; $i < $evidences->size(); ++$i) {
            $evidence = strtolower($evidences->get($i));
            $evidence = str_replace('http_', '', $evidence);
            $evidence = str_replace('http_x-', '', $evidence);
            $evidenceKeysList[] = $evidence;
        }
        $this->evidenceKeys = $evidenceKeysList;
        $this->evidenceKeyFilter = null;
    }

    /**
     * The components of the data set, each with its name, its id, the id
     * of its default profile and the names of its properties, followed by
     * the Metrics component, which holds the match metrics. Keyed by the
     * lowercase name.
     *
     * @return array<string, array{name: string, componentId: ?int,
     *     defaultProfileId: ?int, properties: array<string>}>
     */
    public function getComponents(): array
    {
        $metaData = $this->engine->getMetaData();
        $native = $metaData->getComponents();
        $components = [];
        for ($i = 0; $i < $native->getSize(); ++$i) {
            $component = $native->getByIndex($i);
            $properties = $metaData->getPropertiesForComponent($component);
            $names = [];
            for ($j = 0; $j < $properties->getSize(); ++$j) {
                $names[] = $properties->getByIndex($j)->getName();
            }
            $default = $metaData->getDefaultProfileForComponent($component);
            $components[strtolower($component->getName())] = [
                'name' => $component->getName(),
                'componentId' => $component->getComponentIdAsInt(),
                'defaultProfileId' => $default === null ? null : $default->getProfileId(),
                'properties' => $names
            ];
        }
        $components[strtolower(self::METRICS_COMPONENT)] = [
            'name' => self::METRICS_COMPONENT,
            'componentId' => null,
            'defaultProfileId' => null,
            'properties' => array_values(array_column(self::METRIC_PROPERTIES, 'name'))
        ];

        return $components;
    }

    /**
     * Every profile in the data set, each with its id and the name of its
     * component. A data set holds many profiles, so they are read from
     * native code one at a time as the caller iterates.
     *
     * @return \Generator<int, array{profileId: int, component: string}>
     */
    public function getProfiles(): \Generator
    {
        $metaData = $this->engine->getMetaData();
        $profiles = $metaData->getProfiles();
        for ($i = 0; $i < $profiles->getSize(); ++$i) {
            $profile = $profiles->getByIndex($i);
            yield [
                'profileId' => $profile->getProfileId(),
                'component' => $metaData->getComponentForProfile($profile)->getName()
            ];
        }
    }

    /**
     * Every value in the data set, each with its name, the name of its
     * property, its description and its URL. A data set holds many values,
     * so they are read from native code one at a time as the caller
     * iterates.
     *
     * @return \Generator<int, array{name: string, property: string,
     *     description: string, url: string}>
     */
    public function getValues(): \Generator
    {
        $metaData = $this->engine->getMetaData();
        $values = $metaData->getValues();
        for ($i = 0; $i < $values->getSize(); ++$i) {
            $value = $values->getByIndex($i);
            yield [
                'name' => $value->getName(),
                'property' => $metaData->getPropertyForValue($value)->getName(),
                'description' => $value->getDescription(),
                'url' => $value->getUrl()
            ];
        }
    }

    /**
     * Builds the table of every property when it is first read.
     *
     * @return mixed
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
     * The metadata a read needs of a property, holding at least its name,
     * type and category, or null when the engine has no property of that
     * name. Until the table of every property is built, a property the
     * engine was built with is looked up on its own in native code, so a
     * request pays only for the properties it reads.
     *
     * @return null|array<string, mixed>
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
     * The name, type and category of a property the engine was built with,
     * from native code, or null for any other name.
     *
     * @return null|array<string, string>
     */
    private function lookUpProperty(string $key): ?array
    {
        $name = $this->requiredNames()[$key] ?? null;
        if ($name === null) {
            return null;
        }
        $property = $this->engine->getMetaData()->getProperties()
            ->getByKey($name);
        if ($property === null) {
            return null;
        }

        return [
            'name' => $property->getName(),
            'type' => $this->getPropertyType($property),
            'category' => $property->getCategory()
        ];
    }

    /**
     * Each name the engine was built with, keyed by the lowercase name, as
     * the engine gives it, which for a property the data set has is the
     * data set's spelling.
     *
     * @return array<string, string>
     */
    private function requiredNames(): array
    {
        if ($this->requiredNames === null) {
            $this->requiredNames = [];
            $required = $this->engine->getRequiredProperties();
            $count = $required->size();
            for ($i = 0; $i < $count; ++$i) {
                $name = $required->get($i);
                $this->requiredNames[strtolower($name)] ??= $name;
            }
        }

        return $this->requiredNames;
    }

    /**
     * The table of every property in the data set, and the match metrics,
     * keyed by the lowercase name.
     *
     * @return array<string, array<string, mixed>>
     */
    private function buildProperties(): array
    {
        $propertiesInternal = $this->engine->getMetaData()->getProperties();

        $properties = [];
        for ($i = 0; $i < $propertiesInternal->getSize(); ++$i) {
            $property = $propertiesInternal->getByIndex($i);
            $properties[strtolower($property->getName())] = [
                'name' => $property->getName(),
                'type' => $this->getPropertyType($property),
                'dataFiles' => SwigHelpers::vectorToArray($property->getDataFilesWherePresent()),
                'category' => $property->getCategory(),
                'description' => $property->getDescription(),
                'available' => $property->getAvailable(),
                'isList' => $property->getIsList(),
                'component' => $this->getComponentName($property)
            ];
        }

        foreach (self::METRIC_PROPERTIES as $name => $property) {
            $properties[$name] = $property;
        }

        return $properties;
    }

    /**
     * The value a setting had when PHP started, which is the value the
     * start-up engine was built with. ini_get gives the value for this
     * request, which a per-directory setting or ini_set can change after the
     * engine was built.
     */
    private static function startupSetting(string $name): string
    {
        $value = get_cfg_var($name);

        return is_string($value) ? $value : '';
    }

    /**
     * The engine the extension built when PHP started. PHP starts without
     * one when the data file setting names no file the engine can be built
     * from, and then the exception says why and which setting to set.
     *
     * @throws \Exception
     */
    private static function startupEngine(): \EngineHashSwig
    {
        $engine = \FiftyOneDegreesHashEngine::engine_get();
        if ($engine !== null) {
            return $engine;
        }

        // The value PHP started with, which is the extension's default when
        // php.ini leaves the setting out. ini_get_all finds an extension by
        // the lower case name PHP keeps it under.
        $settings = ini_get_all('fiftyonedegreeshashengine');
        $dataFile = (string) (
            $settings[Constants::DATA_FILE_SETTING]['global_value'] ?? ''
        );
        $configured = self::startupSetting(Constants::DATA_FILE_SETTING);
        if ($dataFile !== '' && file_exists($dataFile)) {
            $reason = sprintf(Messages::DATA_FILE_NOT_LOADED, $dataFile);
        } elseif ($configured !== '') {
            $reason = sprintf(Messages::DATA_FILE_MISSING, $configured);
        } else {
            $reason = Messages::DATA_FILE_NOT_SET;
        }

        throw new \Exception(sprintf(Messages::NO_ENGINE, $reason));
    }

    private function getComponentName($property)
    {
        $component = $this->engine->getMetaData()->getComponentForProperty($property);

        return $component->getName();
    }

    private function getPropertyType($property): string
    {
        switch ($property->getType()) {
            case 'string': 
                return 'String';
            case 'int': 
                return 'Integer';
            case 'bool': 
                return 'Boolean';
            case 'double': 
                return 'Double';
            case 'javascript': 
                return 'JavaScript';
            case 'string[]': 
                return 'Array';
            default: 
                return 'String';
        }
    }
}
