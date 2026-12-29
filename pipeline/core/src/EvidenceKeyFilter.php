<?php
/* *********************************************************************
 * This Original Work is copyright of 51 Degrees Mobile Experts Limited.
 * Copyright 2026 51 Degrees Mobile Experts Limited, Davidson House,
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

namespace fiftyone\pipeline\core;

/**
 * An evidence key filter is added to a FlowElement
 * It tells the Pipeline which evidence it is interested in
 * This can be used to determine whether a request can be cached
 * Or to filter out evidence not needed by any element in a Pipeline
 * This base class is always extended for a specific filter type.
 *
 * @property callable $filterEvidenceKey
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/features/advertize-accepted-evidence.md
 */
class EvidenceKeyFilter
{
    /**
     * @var null|callable
     */
    private $_filterEvidenceKey;

    /**
     * @var array<string>
     */
    private array $varyKeys = [];

    /**
     * @param mixed $value
     */
    public function __set(string $name, $value): void
    {
        if ($name === 'filterEvidenceKey') {
            $this->_filterEvidenceKey = $value;
        }
    }

    /**
     * Set the headers that the Vary header names for this filter whether or
     * not a request has them. A filter that is a function has no list to read
     * them from, and a filter made from a list calls this itself.
     *
     * @param array<string> $keys Evidence keys, such as header.host
     */
    public function setVaryKeys(array $keys): void
    {
        $this->varyKeys = $keys;
    }

    /**
     * The headers given to setVaryKeys.
     *
     * @return array<string> Evidence keys
     */
    public function getVaryKeys(): array
    {
        return $this->varyKeys;
    }

    /**
     * Filter Evidence from an object.
     *
     * @param array<string, int|string> $evidenceKeyObject Evidence dictionary contents
     * @return array<string, int|string> Filtered evidence dictionary contents
     */
    public function filterEvidence(array $evidenceKeyObject): array
    {
        $filtered = [];

        foreach ($evidenceKeyObject as $key => $value) {
            if ($this->filterEvidenceKey($key)) {
                $filtered[$key] = $value;
            }
        }

        return $filtered;
    }

    /**
     * Check whether a property key should be in the filtered evidence. The
     * filter function is given the key in lower case, because Evidence keys
     * ignore letter case.
     *
     * @param string $key Property name
     * @return bool Should this be filtered out or not?
     */
    public function filterEvidenceKey(string $key): bool
    {
        if ($this->_filterEvidenceKey) {
            return call_user_func($this->_filterEvidenceKey, strtolower($key));
        }

        return true;
    }
}
