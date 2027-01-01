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

namespace fiftyone\pipeline\core;

/**
 * An instance of EvidenceKeyFilter that uses a simple array of keys
 * Evidence not using these keys is filtered out.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/features/advertize-accepted-evidence.md
 */
class BasicListEvidenceKeyFilter extends EvidenceKeyFilter
{
    /**
     * @var array<string>
     */
    private array $list;

    /**
     * @var array<string>
     */
    private array $unlisted = [];

    /**
     * @var null|array<int|string, true> Every key this filter keeps, in lower
     *   case, made when the first key is checked
     */
    private ?array $accepted = null;

    /**
     * @param array<string> $list An array of keys to keep
     * @param array<string> $unlisted More keys to keep, which are part of the
     *   ETag and are not published in the list
     * @param array<string> $varyKeys Those of them that the Vary header
     *   names, for setVaryKeys. A key that is not in $unlisted is left out
     */
    public function __construct(array $list, array $unlisted = [], array $varyKeys = [])
    {
        $this->list = $list;
        $this->unlisted = $unlisted;
        if (count($varyKeys) > 0) {
            $accepted = array_map('strtolower', $unlisted);
            $this->setVaryKeys(array_values(array_filter(
                $varyKeys,
                static fn (string $key): bool => in_array(strtolower($key), $accepted, true)
            )));
        }
    }

    /**
     * @param string $key key to check in the filter
     * @return bool is this key in the filter's keys list, or accepted
     *   without being in it?
     */
    public function filterEvidenceKey(string $key): bool
    {
        $this->accepted ??= array_fill_keys(
            array_map('strtolower', array_merge(array_values($this->list), array_values($this->unlisted))),
            true
        );

        return isset($this->accepted[strtolower($key)]);
    }

    /**
     * Get the internal list of evidence keys in this filter.
     *
     * @return array<string> evidence keys
     */
    public function getList(): array
    {
        return $this->list;
    }
}
