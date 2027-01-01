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

// Run by ResultsAfterRefreshTests in a PHP of its own with no extension, as
// it declares stand-ins for the classes the extension has. It detects a
// User-Agent, refreshes the engine to a data set with other properties,
// detects it again, and prints, as JSON, what each Flow Data then gives for
// each property. The argument is the autoloader.

use fiftyone\pipeline\core\FlowData;
use fiftyone\pipeline\core\PipelineBuilder;
use fiftyone\pipeline\devicedetection\DeviceDetectionOnPremise;

require $argv[1];

/**
 * A list, or a collection of property metadata.
 */
class StandInList
{
    private array $items;

    public function __construct(array $items)
    {
        $this->items = $items;
    }

    public function size(): int
    {
        return count($this->items);
    }

    public function getSize(): int
    {
        return count($this->items);
    }

    public function get(int $index)
    {
        return array_values($this->items)[$index];
    }

    public function getByIndex(int $index)
    {
        return $this->get($index);
    }

    public function getByKey(string $key)
    {
        return $this->items[$key] ?? null;
    }
}

class StandInProperty
{
    private string $name;

    public function __construct(string $name)
    {
        $this->name = $name;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getType(): string
    {
        return 'string';
    }

    public function getCategory(): string
    {
        return 'Device';
    }

    public function getDescription(): string
    {
        return $this->name . ' of the device';
    }

    public function getDataFilesWherePresent(): StandInList
    {
        return new StandInList(['Enterprise']);
    }

    public function getAvailable(): bool
    {
        return true;
    }

    public function getIsList(): bool
    {
        return false;
    }
}

class StandInMetaData
{
    private array $names;

    public function __construct(array $names)
    {
        $this->names = $names;
    }

    public function getProperties(): StandInList
    {
        $properties = [];
        foreach ($this->names as $name) {
            $properties[$name] = new StandInProperty($name);
        }

        return new StandInList($properties);
    }

    public function getComponentForProperty(StandInProperty $property): StandInProperty
    {
        return new StandInProperty('Hardware');
    }
}

class StandInValue
{
    private ?string $value;

    public function __construct(?string $value)
    {
        $this->value = $value;
    }

    public function hasValue(): bool
    {
        return $this->value !== null;
    }

    public function getValue(): ?string
    {
        return $this->value;
    }

    public function getNoValueMessage(): string
    {
        return 'No value in this data set.';
    }
}

class StandInResults
{
    private array $values;

    public function __construct(array $values)
    {
        $this->values = $values;
    }

    public function getValueAsString(string $name): StandInValue
    {
        return new StandInValue($this->values[$name] ?? null);
    }
}

class EvidenceDeviceDetectionSwig
{
    public function set(string $key, string $value): void
    {
    }
}

/**
 * Uses one data set until refreshData(), and then the other. A result holds
 * the values of the data set it was made from, as a native one does.
 */
class EngineHashSwig
{
    private array $dataSets = [
        ['HardwareVendor' => 'Example', 'PlatformName' => 'First'],
        ['PlatformName' => 'Second', 'BrowserName' => 'Browser'],
    ];

    public function getKeys(): StandInList
    {
        return new StandInList(['header.user-agent']);
    }

    public function getRequiredProperties(): StandInList
    {
        return new StandInList(array_keys($this->dataSets[0]));
    }

    public function getMetaData(): StandInMetaData
    {
        return new StandInMetaData(array_keys($this->dataSets[0]));
    }

    public function process(EvidenceDeviceDetectionSwig $evidence): StandInResults
    {
        return new StandInResults($this->dataSets[0]);
    }

    public function refreshData(?string $fileName = null): void
    {
        $this->dataSets = array_reverse($this->dataSets);
    }
}

// The constructor needs the extension, so the engine is set up here as the
// constructor sets it up.
$engine = (new ReflectionClass(DeviceDetectionOnPremise::class))
    ->newInstanceWithoutConstructor();
$engine->engine = new EngineHashSwig();
(function (): void {
    unset($this->properties);
    $this->readEvidenceKeys();
})->call($engine);

$pipeline = (new PipelineBuilder([
    'addJavaScriptBuilder' => false,
    'useSetHeaderProperties' => false,
]))->add($engine)->build();

$read = static function (FlowData $flowData): array {
    $read = [];
    foreach (['HardwareVendor', 'PlatformName', 'BrowserName'] as $name) {
        $read[$name] = ['isset' => isset($flowData->device->{$name})];
        foreach (['get', 'getValueAsString'] as $method) {
            try {
                $value = $flowData->device->{$method}($name);
                $read[$name][$method] = $value->hasValue
                    ? $value->value
                    : $value->noValueMessage;
            } catch (Exception $e) {
                $read[$name][$method] = 'missing';
            }
        }
    }

    return $read;
};

$first = $pipeline->createFlowData();
$second = $pipeline->createFlowData();
try {
    $first->evidence->set('header.user-agent', 'Example');
    $second->evidence->set('header.user-agent', 'Example');
    $first->process();
    $engine->refreshData();
    $second->process();
    $printed = ['first' => $read($first), 'second' => $read($second)];
    $engine->refreshData();
    $printed['firstAgain'] = $read($first);
    $printed['secondAgain'] = $read($second);
    echo json_encode($printed);
} finally {
    $first->close();
    $second->close();
    $pipeline->close();
}
